<?php
/**
 * SQLite-backed wpdb fixture for conversation storage smoke tests.
 *
 * @package AgentsAPI\Tests
 */

define( 'DB_ENGINE', 'sqlite' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MINUTE_IN_SECONDS', 60 );

function wp_next_scheduled( string $hook ): int|false {
	return $GLOBALS['row_store_cron'][ $hook ] ?? false;
}

function wp_schedule_single_event( int $timestamp, string $hook ): bool {
	$GLOBALS['row_store_cron'][ $hook ] = $timestamp;
	return true;
}

class WP_Error {
	public function __construct( private string $code, private string $message, private mixed $data = null ) {}

	public function get_error_message(): string {
		return $this->message;
	}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_data(): mixed {
		return $this->data;
	}
}

if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite(): bool { return false; }
}

function get_option( string $name, $default = false ) {
	return $GLOBALS['row_store_options'][ $name ] ?? $default;
}

function update_option( string $name, $value, $autoload = null ): bool {
	$GLOBALS['row_store_options'][ $name ] = $value;
	return true;
}

function delete_option( string $name ): bool {
	unset( $GLOBALS['row_store_options'][ $name ] );
	return true;
}

/** Translate only the WordPress schema and metadata operations; run the store SQL in SQLite. */
class wpdb {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $last_error = '';
	public array $writes = array();
	public array $reads = array();
	public PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->sqliteCreateFunction( 'GREATEST', 'max', 2 );
		$this->pdo->exec( 'CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT)' );
	}

	public function get_blog_prefix(): string {
		return $this->prefix;
	}

	public function get_charset_collate(): string {
		return '';
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( string $sql, ...$args ): string {
		return preg_replace_callback(
			'/%[ids]/',
			function ( array $match ) use ( &$args ): string {
				$value = array_shift( $args );
				return match ( $match[0] ) {
					'%i' => '`' . $value . '`',
					'%d' => (string) (int) $value,
					default => $this->pdo->quote( (string) $value ),
				};
			},
			$sql
		);
	}

	public function query( string $sql ): int|false {
		$this->writes[] = $sql;
		$this->last_error = '';
		if ( str_contains( $sql, 'ON DUPLICATE KEY UPDATE' ) ) {
			$key = match ( true ) {
				str_contains( $sql, '`wp_agents_api_channels`' ) => 'connector, external_id',
				str_contains( $sql, '`wp_agents_api_channel_participants`' ) => 'channel_id, external_user_id',
				str_contains( $sql, '`wp_agents_api_thread_follows`' ) => 'session_id, user_id',
				str_contains( $sql, '`wp_agents_api_mentions`' ) => 'session_id, message_key, user_id',
				str_contains( $sql, '`wp_agents_api_conversation_members`' ) => 'scope_type, scope_id, member',
				str_contains( $sql, '`wp_agents_api_conversation_pauses`' ) => 'scope_type, scope_id',
				str_contains( $sql, '`wp_agents_api_channel_invite_uses`' ) => 'invite_id, user_id',
				str_contains( $sql, '`wp_agents_api_access_grants`' ) => 'agent_id, user_id, audience_id, workspace_id',
				default => 'option_name',
			};
			$sql = str_replace( 'ON DUPLICATE KEY UPDATE', "ON CONFLICT($key) DO UPDATE SET", $sql );
			$sql = preg_replace( '/VALUES\(([a-z_]+)\)/', 'excluded.$1', $sql );
		}
		try {
			return $this->pdo->exec( 'START TRANSACTION' === $sql ? 'BEGIN' : $sql );
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return false;
		}
	}

	public function insert( string $table, array $data ): int|false {
		$values = implode( ', ', array_map( fn ( $value ): string => $this->pdo->quote( (string) $value ), $data ) );
		return $this->query( "INSERT INTO `$table` (" . implode( ', ', array_keys( $data ) ) . ") VALUES ($values)" );
	}

	public function get_results( string $sql, string $format ): array {
		$this->reads[] = $sql;
		$this->last_error = '';
		if ( preg_match( '/^SHOW COLUMNS FROM (`\w+`) LIKE (.+)$/', $sql, $matches ) ) {
			$sql = "SELECT name, trim(dflt_value, char(39)) AS `Default` FROM pragma_table_info({$this->pdo->quote( trim( $matches[1], '`' ) )}) WHERE name = {$matches[2]}";
		}
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC );
	}

	public function get_var( string $sql ): ?string {
		if ( preg_match( '/^SHOW TABLES LIKE (.+)$/', $sql, $matches ) ) {
			return $this->pdo->query( "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE {$matches[1]} ESCAPE '\\'" )->fetchColumn() ?: null;
		}
		return $this->get_col( $sql )[0] ?? null;
	}

	public function get_col( string $sql ): array {
		if ( str_starts_with( $sql, 'SELECT option_name FROM ' ) && str_contains( $sql, ' LIKE ' ) ) {
			$sql .= " ESCAPE '\\'";
		}
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_COLUMN );
	}
}

function dbDelta( string $sql ): void {
	$db = $GLOBALS['wpdb'];
	preg_match( '/CREATE TABLE (\w+) \(\n(.+)\n\)/s', $sql, $parts );
	$table = $parts[1];
	$columns = array();
	foreach ( explode( "\n", $parts[2] ) as $line ) {
		$line = rtrim( trim( $line ), ',' );
		if ( preg_match( '/^(UNIQUE )?KEY (\w+) (\(.+\))$/', $line, $key ) ) {
			$index_columns = preg_replace( '/\b(\w+)\(\d+\)/', '$1', $key[3] ); // SQLite indexes the full text column.
			$indexes[] = "CREATE {$key[1]}INDEX IF NOT EXISTS {$table}_{$key[2]} ON $table {$index_columns}";
		} elseif ( ! str_starts_with( $line, 'PRIMARY KEY' ) ) {
			$columns[] = str_replace( array( 'bigint(20) unsigned NOT NULL AUTO_INCREMENT', 'bigint(20) unsigned', ' BINARY' ), array( 'INTEGER PRIMARY KEY AUTOINCREMENT', 'INTEGER', '' ), $line );
		}
	}
	$db->pdo->exec( "CREATE TABLE IF NOT EXISTS $table (" . implode( ', ', $columns ) . ')' );
	$existing = $db->pdo->query( "SELECT name FROM pragma_table_info('$table')" )->fetchAll( PDO::FETCH_COLUMN );
	foreach ( $columns as $definition ) {
		$name = explode( ' ', $definition, 2 )[0];
		if ( ! in_array( $name, $existing, true ) ) {
			$db->pdo->exec( "ALTER TABLE $table ADD COLUMN $definition" );
		}
	}
	foreach ( $indexes ?? array() as $index ) {
		$db->pdo->exec( $index );
	}
}


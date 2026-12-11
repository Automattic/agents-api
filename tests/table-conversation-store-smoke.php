<?php
/**
 * Exercise threaded sessions and row migration against SQLite.
 *
 * @package AgentsAPI
 */

require_once __DIR__ . '/agents-api-smoke-helpers.php';
agents_api_smoke_require_module();

use AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

if ( ! extension_loaded( 'pdo_sqlite' ) ) {
	echo "SKIP table-conversation-store-smoke: pdo_sqlite is not available.\n";
	return;
}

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
	public function __construct( private string $code, private string $message ) {}

	public function get_error_code(): string {
		return $this->code;
	}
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
		$this->pdo->exec( 'CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT)' );
	}

	public function get_charset_collate(): string {
		return '';
	}

	public function esc_like( string $text ): string {
		return $text;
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
		$sql = str_replace( 'ON DUPLICATE KEY UPDATE', 'ON CONFLICT(option_name) DO UPDATE SET', $sql );
		try {
			return $this->pdo->exec( 'START TRANSACTION' === $sql ? 'BEGIN' : $sql );
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return false;
		}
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
			return $this->pdo->query( "SELECT name FROM sqlite_master WHERE type = 'table' AND name = {$matches[1]}" )->fetchColumn() ?: null;
		}
		throw new RuntimeException( 'Unexpected metadata query: ' . $sql );
	}
}

function dbDelta( string $sql ): void {
	$db = $GLOBALS['wpdb'];
	preg_match( '/CREATE TABLE (\w+) \(\n(.+)\n\)/s', $sql, $parts );
	$table = $parts[1];
	$columns = array();
	foreach ( explode( "\n", $parts[2] ) as $line ) {
		$line = rtrim( $line, ',' );
		if ( preg_match( '/^(UNIQUE )?KEY (\w+) (\(.+\))$/', $line, $key ) ) {
			$indexes[] = "CREATE {$key[1]}INDEX IF NOT EXISTS {$table}_{$key[2]} ON $table {$key[3]}";
		} elseif ( ! str_starts_with( $line, 'PRIMARY KEY' ) ) {
			$columns[] = str_replace( array( 'bigint(20) unsigned NOT NULL AUTO_INCREMENT', 'bigint(20) unsigned' ), array( 'INTEGER PRIMARY KEY AUTOINCREMENT', 'INTEGER' ), $line );
		}
	}
	$db->pdo->exec( "CREATE TABLE IF NOT EXISTS $table (" . implode( ', ', $columns ) . ')' );
	foreach ( $indexes ?? array() as $index ) {
		$db->pdo->exec( $index );
	}
}

$failures = array();
$passes   = 0;
$assert   = static function ( $expected, $actual, string $label ) use ( &$failures, &$passes ): void {
	agents_api_smoke_assert_equals( $expected, $actual, $label, $failures, $passes );
};
$GLOBALS['wpdb'] = new wpdb();
$db        = $GLOBALS['wpdb'];
$store     = new WP_Agent_Table_Conversation_Store( $db );
$space     = WP_Agent_Workspace_Scope::from_parts( 'site', '1' );
$assert( true, $store->maybe_install_schema(), 'install session and message schemas' );
$parent    = $store->create_session( $space, 1, 'agent', array(), 'chat', 'group:23' );
$child     = $store->create_session( $space, 1, 'agent', array(), 'chat', 'group:23', $parent );
$store->create_session( $space, 1, 'agent', array(), 'chat', 'group:24', $parent );
$store->create_session( $space, 2, 'agent', array(), 'chat', 'group:23', $parent );

$cost = array();
foreach ( array( 0, 150 ) as $size ) {
	$seed = array();
	for ( $i = 0; $i < $size; ++$i ) {
		$seed[] = array( 'id' => 'seed-' . $i, 'role' => 'user', 'content' => "line $i" );
	}
	$assert( true, $store->update_session( $child, $seed ), "seed $size messages through the whole-transcript path" );
	$before = $db->pdo->query( 'SELECT row_id, envelope FROM ' . $store->messages_table_name() )->fetchAll();
	$db->writes = array();
	$db->reads  = array();
	$item = array( 'id' => 'opaque/reply', 'role' => 'assistant', 'type' => 'text', 'content' => 'new', 'metadata' => array( 'a' => 1 ) );
	$assert( true, $store->append_messages( $child, array( $item ) ), "append after $size messages" );
	$cost[] = array( count( $db->reads ), array_map( static fn ( string $sql ): string => explode( ' ', $sql )[0], $db->writes ) );
	$after = $db->pdo->query( 'SELECT row_id, envelope FROM ' . $store->messages_table_name() . ' ORDER BY sequence' )->fetchAll();
	$assert( $before, array_slice( $after, 0, $size ), 'append leaves all earlier rows untouched' );
	$assert( array( 'messages' => array( $item ), 'next_cursor' => null ), $store->read_messages( $child, $size, 1 ), 'range read returns the stable item ID' );
}
$assert( array( 1, array( 'START', 'UPDATE', 'INSERT', 'COMMIT' ) ), $cost[0], 'append uses one message INSERT and one summary update' );
$assert( $cost[0], $cost[1], 'append query cost is independent of transcript size' );
$page = $store->read_messages( $child, 0, 100 );
$assert( 100, $page['next_cursor'], 'a nonterminal read returns a continuation cursor' );
$transcript = array_merge( $seed, array( $item ) );
$assert( $transcript, $store->get_session( $child )['messages'], 'whole transcript spans multiple pages' );
$before = $db->pdo->query( 'SELECT row_id, envelope FROM ' . $store->messages_table_name() . ' ORDER BY sequence' )->fetchAll();
$db->writes = array();
$transcript[] = array( 'role' => 'user', 'content' => 'follow-up' );
$assert( true, $store->update_session( $child, $transcript ), 'whole-transcript update appends a single new item' );
$assert( array( 'START', 'UPDATE', 'INSERT', 'UPDATE', 'COMMIT' ), array_map( static fn ( string $sql ): string => explode( ' ', $sql )[0], $db->writes ), 'whole-transcript append uses one INSERT and no DELETE' );
$assert( $before, $db->pdo->query( 'SELECT row_id, envelope FROM ' . $store->messages_table_name() . ' ORDER BY sequence LIMIT 151' )->fetchAll(), 'whole-transcript append preserves old rows' );

$db->reads = array();
$list = $store->list_sessions( $space, 1, array( 'agent_slug' => 'agent', 'scope' => 'group:23', 'parent_session_id' => $parent ) );
$assert( array( $child ), array_column( $list, 'session_id' ), 'scope and parent filters intersect with ownership' );
$assert( false, array_key_exists( 'messages', $list[0] ), 'list never includes transcripts' );
$assert( 152, $list[0]['message_count'], 'list includes the updated count' );
$assert( 1, count( $db->reads ), 'list reads only session summaries' );
$plan = $db->pdo->query( 'EXPLAIN QUERY PLAN ' . $db->reads[0] )->fetchAll( PDO::FETCH_ASSOC );
$assert( true, str_contains( $plan[0]['detail'], 'USING INDEX' ), 'filtered listing uses an index' );

$db->writes = array();
$transcript[] = $item;
$assert( true, $store->update_session( $child, $transcript ), 'whole-transcript append also accepts a boundary without an incoming ID' );
$assert( array( 'START', 'UPDATE', 'INSERT', 'UPDATE', 'COMMIT' ), array_map( static fn ( string $sql ): string => explode( ' ', $sql )[0], $db->writes ), 'an unkeyed boundary still uses the append path' );
$transcript[0]['content'] = 'edited even though the ID did not change';
$assert( true, $store->update_session( $child, $transcript ), 'a same-length edit remains a replacement' );
$assert( $transcript[0], $store->read_messages( $child, 0, 1 )['messages'][0], 'the edit is persisted' );

// Simulate an upgrade with legacy transcripts in a table with all new columns
// already present, as they would be just after dbDelta.
$db->pdo->exec( 'ALTER TABLE ' . $store->table_name() . " ADD COLUMN messages longtext NOT NULL DEFAULT ''" );
$legacy = array( array( 'id' => 'original-item', 'role' => 'tool', 'type' => 'tool_result', 'content' => '<s>\\</s>', 'metadata' => array( 'count' => 1.0 ), 'extension' => array( 'null' => null ) ), array( 'role' => 'assistant', 'content' => array( 'nested' ) ), false );
$db->query( $db->prepare( 'UPDATE %i SET messages = %s WHERE session_id = %s', $store->table_name(), wp_json_encode( $legacy, JSON_PRESERVE_ZERO_FRACTION ), $parent ) );
$db->query( $db->prepare( 'UPDATE %i SET messages = %s WHERE session_id = %s', $store->table_name(), '[broken', $child ) );
$db->pdo->exec( "UPDATE {$store->table_name()} SET messages = '[]' WHERE id IN (3, 4)" );
$assert( true, $store->install_schema(), 'legacy column does not block schema installation' );
$assert( wp_json_encode( $legacy, JSON_PRESERVE_ZERO_FRACTION ), $db->pdo->query( 'SELECT messages FROM ' . $store->table_name() . ' WHERE id = 1' )->fetchColumn(), 'schema install leaves legacy transcript alone' );
add_filter( 'agents_api_enable_default_conversation_store', static fn() => 'table' );
$store->schedule_legacy_transcript_migration();
$hook = WP_Agent_Table_Conversation_Store::ROW_MIGRATION_HOOK;
$assert( true, false !== wp_next_scheduled( $hook ), 'the backlog is scheduled, not drained by the request' );
$assert( true, '' !== $store->create_session( $space, 1 ), 'new sessions work during rollout' );
$restored = $store->get_session( $parent )['messages'];
$assert( true, ! empty( $restored[1]['id'] ), 'migration assigns stable IDs to unkeyed messages' );
unset( $restored[1]['id'] );
$assert( $legacy, $restored, 'legacy item data, order and identity are preserved before the first batch' );
$assert( true, $store->append_messages( $parent, array( $item ) ), 'legacy session can append before the first batch' );
$assert( array( 'messages' => array( $item ), 'next_cursor' => null ), $store->read_messages( $parent, 3 ), 'append follows the original legacy items' );
$before = $db->pdo->query( 'SELECT row_id, envelope FROM ' . $store->messages_table_name() . ' WHERE session_id = 1 ORDER BY sequence' )->fetchAll();
$assert( array( 'migrated' => 1, 'done' => false ), $store->migrate_legacy_transcripts( 1 ), 'first batch commits one session and leaves the column' );
$assert( 2, get_option( 'agents_api_session_messages_migration' ), 'first batch checkpoints the last committed session' );
$db->pdo->exec( "INSERT INTO wp_options VALUES ('agents_api_session_messages_migration_lease', '" . ( time() + 600 ) . ":other', 'no')" );
$assert( array( 'migrated' => 0, 'done' => false ), $store->migrate_legacy_transcripts(), 'a second worker does not drain under a live lease' );
$db->pdo->exec( "UPDATE wp_options SET option_value = '1000000000:expired'" );
unset( $GLOBALS['row_store_cron'][ $hook ] );
do_action( $hook );
$assert( false, wp_next_scheduled( $hook ), 'cron resumes at the checkpoint and stops scheduling on completion' );
$assert( $before, $db->pdo->query( 'SELECT row_id, envelope FROM ' . $store->messages_table_name() . ' WHERE session_id = 1 ORDER BY sequence' )->fetchAll(), 'on-access migration rows are not recopied' );
$assert( '[broken', $db->pdo->query( 'SELECT envelope FROM ' . $store->messages_table_name() . ' WHERE sequence = 0' )->fetchColumn(), 'undecodable legacy bytes are retained' );
$assert( 'agents_conversation_transcript_undecodable', $store->get_session( $child )['messages_error'], 'corruption is not mistaken for an empty transcript' );
$assert( array(), $db->get_results( "SHOW COLUMNS FROM `{$store->table_name()}` LIKE 'messages'", ARRAY_A ), 'legacy column is gone' );
$assert( array( 'migrated' => 0, 'done' => true ), $store->migrate_legacy_transcripts(), 'a completed migration is a no-op' );

agents_api_smoke_finish( 'table conversation store', $failures, $passes );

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
			return $this->pdo->query( "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE {$matches[1]} ESCAPE '\\'" )->fetchColumn() ?: null;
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
$assert( array( 'remaining' => 0, 'legacy_column' => false ), $store->legacy_transcript_status(), 'inspection works before schema installation' );
$assert( false, $store->table_exists(), 'inspection does not install the sessions table' );
$assert( true, $store->maybe_install_schema(), 'install session and message schemas' );
$assert( '4', get_option( WP_Agent_Table_Conversation_Store::SCHEMA_VERSION_OPTION ), 'SQLite records v4 without FULLTEXT' );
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
$assert( array( 2, array( 'START', 'UPDATE', 'UPDATE', 'INSERT', 'COMMIT' ) ), $cost[0], 'append locks the summary, reads existing IDs once, then updates the count and inserts' );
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

$assert( array(), $store->search_messages( $space, 1, '  ' ), 'blank query does not list messages' );
$assert( 20, count( $store->search_messages( $space, 1, 'line' ) ), 'search defaults to twenty hits' );
$assert( 100, count( $store->search_messages( $space, 1, 'line', array( 'limit' => 101 ) ) ), 'search caps the page size' );
$first = $store->search_messages( $space, 1, 'line', array( 'limit' => 1 ) );
$second = $store->search_messages( $space, 1, 'line', array( 'limit' => 1, 'offset' => 1 ) );
$assert( array_merge( $first, $second ), $store->search_messages( $space, 1, 'line', array( 'limit' => 2 ) ), 'search paginates deterministically' );
$assert( array(), $store->search_messages( $space, 2, 'line' ), 'same workspace, different user cannot find messages' );
$assert( array(), $store->search_messages( WP_Agent_Workspace_Scope::from_parts( 'site', '2' ), 1, 'line' ), 'same user, different workspace cannot find messages' );
$assert( array(), $store->search_messages( $space, 1, 'line', array( 'context' => 'channel' ) ), 'search filters the session context' );
$assert( array(), $store->search_messages( $space, 1, 'line', array( 'agent_slug' => 'other' ) ), 'search filters the session agent' );
$assert( array(), $store->search_messages( $space, 1, 'line', array( 'until' => '2000-01-01 00:00:00' ) ), 'search filters on message timestamp' );
$assert( array(), $store->search_messages( $space, 1, 'line', array( 'since' => '9999-01-01 00:00:00' ) ), 'search honors the lower date bound' );
$assert( array(), $store->search_messages( $space, 1, 'lin_' ), 'LIKE underscore is literal' );
$assert( array(), $store->search_messages( $space, 1, 'lin%' ), 'LIKE percent is literal' );
$special = 'path\\with "café" and 100%_!';
$special_session = $store->create_session( $space, 1 );
$assert( true, $store->append_messages( $special_session, array( array( 'id' => 'special', 'role' => 'user', 'content' => $special ) ) ), 'seed JSON-escaped content' );
$special_hits = $store->search_messages( $space, 1, $special );
$assert( array( 'special' ), array_column( $special_hits, 'item_id' ), 'LIKE handles JSON escapes and literal wildcard characters' );
$assert( array( $special ), array_column( $special_hits, 'snippet' ), 'snippets decode JSON strings for display' );
$store->delete_session( $special_session );
$store->update_title( $child, 'Meeting notes 100%' );
$by_title = $store->search_messages( $space, 1, 'notes 100%', array( 'limit' => 1 ) );
$assert( 'Meeting notes 100%', $by_title[0]['snippet'] ?? null, 'title-only search excerpts the title' );
$store->update_title( $child, '' );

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
$db->query( $db->prepare( 'UPDATE %i SET messages = %s WHERE id IN (3, 4)', $store->table_name(), wp_json_encode( $legacy, JSON_PRESERVE_ZERO_FRACTION ) ) );
$assert( true, $store->install_schema(), 'legacy column does not block schema installation' );
$assert( wp_json_encode( $legacy, JSON_PRESERVE_ZERO_FRACTION ), $db->pdo->query( 'SELECT messages FROM ' . $store->table_name() . ' WHERE id = 1' )->fetchColumn(), 'schema install leaves legacy transcript alone' );
add_filter( 'agents_api_enable_default_conversation_store', static fn() => 'table' );
update_option( WP_Agent_Table_Conversation_Store::MIGRATION_OPTION, 'done' ); // The separate CPT migration is out of scope here.
$hook  = WP_Agent_Table_Conversation_Store::ROW_MIGRATION_HOOK;
$owner = 'host';
add_filter( 'agents_api_conversation_store_migration_owner', static function () use ( &$owner ): string {
	return $owner;
} );
$db->writes = array();
do_action( 'init' );
$assert( false, wp_next_scheduled( $hook ), 'host-owned migration schedules nothing on init' );
do_action( $hook );
$assert( array( 'remaining' => 4, 'legacy_column' => true ), $store->legacy_transcript_status(), 'a previously queued cron drain cannot act under host ownership' );

$restored = $store->get_session( $parent );
$expected = $legacy;
$expected[1]['id'] = hash( 'sha256', $parent . ':1' );
$assert( $expected, $restored['messages'], 'legacy reads preserve item data and derive stable IDs' );
$assert( 3, $restored['message_count'], 'full legacy reads report the actual message count' );
$assert( array( 'messages' => array( $expected[0] ), 'next_cursor' => 1 ), $store->read_messages( $parent, 0, 1 ), 'legacy reads return a continuation cursor' );
$assert( array( 'messages' => array_slice( $expected, 1 ), 'next_cursor' => null ), $store->read_messages( $parent, 1, 2 ), 'legacy pages use the same item IDs as a full read' );
$assert( 'agents_conversation_transcript_undecodable', $store->read_messages( $child )->get_error_code(), 'a malformed legacy transcript still reports corruption' );
$assert( array(), $db->writes, 'legacy inspection and reads issue no writes' );
$assert( wp_json_encode( $legacy, JSON_PRESERVE_ZERO_FRACTION ), $db->pdo->query( 'SELECT messages FROM ' . $store->table_name() . ' WHERE id = 1' )->fetchColumn(), 'legacy reads leave the source unchanged' );
$assert( 0, (int) $db->pdo->query( 'SELECT COUNT(*) FROM ' . $store->messages_table_name() . ' WHERE session_id = 1' )->fetchColumn(), 'legacy reads do not create message rows' );
$assert( true, '' !== $store->create_session( $space, 1 ), 'new sessions work during rollout' );

$update_id = $db->pdo->query( 'SELECT session_id FROM ' . $store->table_name() . ' WHERE id = 3' )->fetchColumn();
$db->pdo->exec( "CREATE TRIGGER reject_reply BEFORE INSERT ON {$store->messages_table_name()} WHEN NEW.item_id = 'opaque/reply' BEGIN SELECT RAISE(ABORT, 'test failure'); END" );
$assert( false, $store->update_session( $update_id, array( $item ) ), 'failed update rolls back conversion' );
$assert( false, $store->append_messages( $parent, array( $item ) ), 'failed append rolls back conversion' );
$assert( array( 'remaining' => 4, 'legacy_column' => true ), $store->legacy_transcript_status(), 'failed writes retain their legacy values' );
$assert( 0, (int) $db->pdo->query( 'SELECT COUNT(*) FROM ' . $store->messages_table_name() . ' WHERE session_id IN (1, 3)' )->fetchColumn(), 'failed writes leave no converted rows' );
$db->pdo->exec( 'DROP TRIGGER reject_reply' );
$assert( true, $store->update_session( $update_id, array( $item ) ), 'a complete legacy update replaces the source directly' );
$assert( array( $item ), $store->get_session( $update_id )['messages'], 'the caller transcript is stored in rows' );
$assert( array( 1, 2, 4 ), $db->pdo->query( 'SELECT id FROM ' . $store->table_name() . ' WHERE LENGTH(messages) > 0 ORDER BY id' )->fetchAll( PDO::FETCH_COLUMN ), 'update clears only its own legacy value' );
$assert( true, $store->append_messages( $parent, array( $legacy[0] ) ), 'duplicate-only legacy append succeeds' );
$assert( array( 1, 2, 4 ), $db->pdo->query( 'SELECT id FROM ' . $store->table_name() . ' WHERE LENGTH(messages) > 0 ORDER BY id' )->fetchAll( PDO::FETCH_COLUMN ), 'duplicate-only append does not convert the legacy transcript' );
$assert( true, $store->append_messages( $parent, array( $legacy[0], $item ) ), 'legacy session skips existing IDs and appends new items before the first batch' );
$assert( array_merge( $expected, array( $item ) ), $store->get_session( $parent )['messages'], 'append preserves the original items and their IDs' );
$assert( array( 2, 4 ), $db->pdo->query( 'SELECT id FROM ' . $store->table_name() . ' WHERE LENGTH(messages) > 0 ORDER BY id' )->fetchAll( PDO::FETCH_COLUMN ), 'append clears only its own legacy value' );

$db->pdo->exec( "INSERT INTO wp_options VALUES ('agents_api_session_messages_migration_lease', '" . ( time() + 600 ) . ":other', 'no')" );
$assert( array( 'migrated' => 0, 'remaining' => 2, 'complete' => false ), $store->migrate_legacy_transcripts( 1 ), 'a second worker does not drain under a live lease' );
$db->pdo->exec( "UPDATE wp_options SET option_value = '1000000000:expired'" );
$assert( array( 'migrated' => 0, 'remaining' => 2, 'complete' => false ), $store->migrate_legacy_transcripts( 0 ), 'a zero limit moves no sessions' );
$assert( array( 'migrated' => 1, 'remaining' => 1, 'complete' => false ), $store->migrate_legacy_transcripts( 1 ), 'the host batch migrates at most one session' );
$assert( array( 'remaining' => 1, 'legacy_column' => true ), $store->legacy_transcript_status(), 'partial migration retains the column' );
$host_session = $db->pdo->query( 'SELECT session_id FROM ' . $store->table_name() . ' WHERE id = 4' )->fetchColumn();
$before_migration = $store->get_session( $host_session );
$assert( array( 'migrated' => 1, 'remaining' => 0, 'complete' => true ), $store->migrate_legacy_transcripts( 1 ), 'the final host batch removes the empty column' );
$assert( $before_migration, $store->get_session( $host_session ), 'the runner preserves a legacy session and its item IDs' );
$assert( '[broken', $db->pdo->query( 'SELECT envelope FROM ' . $store->messages_table_name() . ' WHERE sequence = 0' )->fetchColumn(), 'undecodable legacy bytes are retained' );
$assert( 'agents_conversation_transcript_undecodable', $store->get_session( $child )['messages_error'], 'corruption is not mistaken for an empty transcript' );
$assert( array(), $db->get_results( "SHOW COLUMNS FROM `{$store->table_name()}` LIKE 'messages'", ARRAY_A ), 'legacy column is gone' );
$assert( array( 'remaining' => 0, 'legacy_column' => false ), $store->legacy_transcript_status(), 'host inspection reports completion' );
$assert( array( 'migrated' => 0, 'remaining' => 0, 'complete' => true ), $store->migrate_legacy_transcripts( 1 ), 'a completed migration is a no-op' );

// Standalone installs keep the background drain.
$owner = 'agents-api';
$db->pdo->exec( 'ALTER TABLE ' . $store->table_name() . " ADD COLUMN messages longtext NOT NULL DEFAULT ''" );
$db->pdo->exec( "UPDATE {$store->table_name()} SET messages = '[]' WHERE id = 4" );
$assert( true, $store->install_schema(), 'standalone upgrade detects the legacy column' );
do_action( 'init' );
$assert( true, false !== wp_next_scheduled( $hook ), 'standalone init schedules the drain' );
$assert( array( 'remaining' => 1, 'legacy_column' => true ), $store->legacy_transcript_status(), 'standalone init does not drain the backlog' );
unset( $GLOBALS['row_store_cron'][ $hook ] );
do_action( $hook );
$assert( array( 'remaining' => 0, 'legacy_column' => false ), $store->legacy_transcript_status(), 'standalone cron drains and drops the column' );
$assert( false, wp_next_scheduled( $hook ), 'standalone cron stops scheduling after completion' );

$replay_session = $store->create_session( $space, 1 );
$a              = array( 'id' => 'a', 'content' => 'first' );
$b              = array( 'id' => 'b', 'content' => 'second' );
$c              = array( 'id' => 'c', 'content' => 'third' );
$d              = array( 'id' => 'd', 'content' => 'keep this version' );
$unkeyed        = array( 'content' => 'unkeyed' );
$steps          = array(
	'seed'           => array( array( $a, $b ), array( $a, $b ) ),
	'overlap'        => array( array( array( 'id' => 'b', 'content' => 'replayed' ), $c ), array( $a, $b, $c ) ),
	'repeat in page' => array( array( $d, array( 'id' => 'd', 'content' => 'discard this version' ) ), array( $a, $b, $c, $d ) ),
	'first unkeyed'  => array( array( $unkeyed ), array( $a, $b, $c, $d, $unkeyed ) ),
	'second unkeyed' => array( array( $unkeyed ), array( $a, $b, $c, $d, $unkeyed, $unkeyed ) ),
	'all duplicates' => array( array( $a, $b, $c, $d ), array( $a, $b, $c, $d, $unkeyed, $unkeyed ) ),
);
foreach ( $steps as $label => list( $incoming, $expected ) ) {
	$db->writes = array();
	$assert( true, $store->append_messages( $replay_session, $incoming ), "$label: append succeeds" );
	if ( 'all duplicates' === $label ) {
		$lock_sql = $db->prepare( 'UPDATE %i SET message_count = message_count WHERE session_id = %s', $store->table_name(), $replay_session );
		$assert( array( 'START TRANSACTION', $lock_sql, 'COMMIT' ), $db->writes, 'duplicate-only replay only takes the summary lock' );
	}
	$session = $store->get_session( $replay_session );
	$actual  = $session['messages'] ?? array();
	foreach ( $actual as &$message ) {
		if ( $message['content'] === $unkeyed['content'] ) {
			unset( $message['id'] ); // The table store still assigns IDs to unkeyed items.
		}
	}
	unset( $message );
	$assert( $expected, $actual, "$label: transcript preserves first deliveries and order" );
	$assert( count( $expected ), $session['message_count'] ?? null, "$label: count reflects only inserted items" );
}

agents_api_smoke_finish( 'table conversation store', $failures, $passes );

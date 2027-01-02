<?php
/**
 * MariaDB integration coverage for the opt-in table conversation store.
 *
 * Boots a real WordPress against the integration database (installed into the
 * `aatbl_` table prefix), installs the sessions table through dbDelta, and
 * exercises the store contract, the single-UPDATE lock across two independent
 * connections, parity with the CPT store's return shapes, and the
 * posts-to-table migration (including the WP-CLI command).
 *
 * Requires AGENTS_API_WP_ROOT and AGENTS_API_DB_* environment variables.
 *
 * @package AgentsAPI\Tests
 */

// phpcs:disable -- CLI integration harness.

$wp_root = rtrim( (string) getenv( 'AGENTS_API_WP_ROOT' ), '/' );
if ( '' === $wp_root || ! is_file( $wp_root . '/wp-settings.php' ) ) {
	fwrite( STDERR, "AGENTS_API_WP_ROOT must point to a WordPress checkout.\n" );
	exit( 1 );
}
// A drop-in can store data outside the test database, and this test installs WordPress afresh.
if ( is_file( $wp_root . '/wp-config.php' ) || is_file( $wp_root . '/wp-content/db.php' ) ) {
	fwrite( STDERR, "AGENTS_API_WP_ROOT must be a bare WordPress checkout, not a site: this test reinstalls WordPress.\n" );
	exit( 1 );
}
if ( ! function_exists( 'pcntl_fork' ) ) {
	fwrite( STDERR, "pcntl is required for two-connection integration tests.\n" );
	exit( 1 );
}

define( 'ABSPATH', $wp_root . '/' );
define( 'DB_NAME', (string) getenv( 'AGENTS_API_DB_NAME' ) );
define( 'DB_USER', (string) getenv( 'AGENTS_API_DB_USER' ) );
define( 'DB_PASSWORD', (string) getenv( 'AGENTS_API_DB_PASSWORD' ) );
define( 'DB_HOST', (string) getenv( 'AGENTS_API_DB_HOST' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_INSTALLING', true );
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_SITEURL', 'http://example.org' );
define( 'WP_HOME', 'http://example.org' );
define( 'DISABLE_WP_CRON', true );

$table_prefix = 'aatbl_';

$_SERVER['HTTP_HOST']       = 'example.org';
$_SERVER['SERVER_NAME']     = 'example.org';
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';

require ABSPATH . 'wp-settings.php';

add_filter( 'pre_http_request', static fn() => new WP_Error( 'http_blocked', 'No HTTP in integration tests.' ) );

function wp_new_blog_notification( $blog_title, $blog_url, $user_id, $password ) {
	unset( $blog_title, $blog_url, $user_id, $password );
}

require_once ABSPATH . 'wp-admin/includes/upgrade.php';

global $wpdb;
foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_prefix ) . '%' ) ) as $existing_table ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $existing_table ) );
}
wp_cache_flush();
wp_install( 'Agents API Integration', 'admin', 'admin@example.org', true, '', 'password' );

// Load the Agents API classes from the generated runtime classmap.
$agents_api_classmap = require __DIR__ . '/../bootstrap/classmap.php';
spl_autoload_register(
	static function ( string $symbol ) use ( $agents_api_classmap ): void {
		$file = $agents_api_classmap[ strtolower( $symbol ) ] ?? null;
		if ( null !== $file ) {
			require_once __DIR__ . '/../' . $file;
		}
	}
);

/** Captures WP-CLI output so the migrate command can run in-process. */
class WP_CLI {
	/** @var array<int,string> */
	public static array $lines = array();

	public static function add_command( string $name, $callable, array $args = array() ): bool {
		unset( $name, $callable, $args );
		return true;
	}
	public static function log( string $message ): void {
		self::$lines[] = $message;
	}
	public static function success( string $message ): void {
		self::$lines[] = 'Success: ' . $message;
	}
	public static function warning( string $message ): void {
		self::$lines[] = 'Warning: ' . $message;
	}
	public static function error( string $message, $exit = true ): void {
		unset( $exit );
		self::$lines[] = 'Error: ' . $message;
		throw new RuntimeException( $message );
	}
}

// The real backend selection: the CLI migrates only into the active store.
require_once __DIR__ . '/../src/Connectors/functions-agents-a2a-tasks.php';
require_once __DIR__ . '/../src/Connectors/functions-agents-chat-routing.php';
require_once __DIR__ . '/../src/Transcripts/register-default-conversation-store.php';
require_once __DIR__ . '/../src/Transcripts/register-agents-conversation-session-abilities.php';
require_once __DIR__ . '/../src/Transcripts/register-agents-channel-abilities.php';
require_once __DIR__ . '/../src/Transcripts/register-agents-member-abilities.php';
require_once __DIR__ . '/../src/Registry/register-agents.php';

use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Invite_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Lock;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Member_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Pause_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store_Migrator;
use AgentsAPI\Core\Database\Chat\WP_Agent_Cpt_Conversation_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Principal_Conversation_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Sessions_CLI_Command;
use AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

function integration_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'FAILED: ' . $message );
	}
	echo "  PASS {$message}\n";
}

/**
 * Run a worker in two forked processes, each with its own connection.
 *
 * Children exit with SIGKILL so their shutdown does not close the parent's
 * inherited database socket.
 *
 * @return array<int,array<string,mixed>>
 */
function integration_pair( callable $worker ): array {
	$dir = sys_get_temp_dir() . '/agents-api-table-race-' . bin2hex( random_bytes( 6 ) );
	mkdir( $dir, 0700 );
	$pids = array();
	for ( $index = 0; $index < 2; ++$index ) {
		$pid = pcntl_fork();
		if ( 0 === $pid ) {
			// WordPress functions in the worker must not read replies from the parent's connection.
			$GLOBALS['wpdb'] = integration_connection();
			file_put_contents( $dir . '/ready-' . $index, '1' );
			while ( ! is_file( $dir . '/go' ) ) {
				usleep( 1000 );
			}
			try {
				$result = $worker( $index );
			} catch ( Throwable $error ) {
				$result = array( 'exception' => $error->getMessage() );
			}
			file_put_contents( $dir . '/result-' . $index, json_encode( $result ) );
			if ( function_exists( 'posix_kill' ) ) {
				posix_kill( posix_getpid(), SIGKILL );
			}
			exit( 0 );
		}
		$pids[] = $pid;
	}
	$deadline = microtime( true ) + 10;
	while ( ( ! is_file( $dir . '/ready-0' ) || ! is_file( $dir . '/ready-1' ) ) && microtime( true ) < $deadline ) {
		usleep( 1000 );
	}
	touch( $dir . '/go' );
	foreach ( $pids as $pid ) {
		pcntl_waitpid( $pid, $status );
	}
	$results = array();
	for ( $index = 0; $index < 2; ++$index ) {
		$decoded   = json_decode( (string) @file_get_contents( $dir . '/result-' . $index ), true );
		$results[] = is_array( $decoded ) ? $decoded : array();
	}
	foreach ( glob( $dir . '/*' ) ?: array() as $file ) {
		unlink( $file );
	}
	rmdir( $dir );
	return $results;
}

function integration_connection(): wpdb {
	$db = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$db->set_prefix( $GLOBALS['table_prefix'] );
	return $db;
}

/** @param array<string,mixed> $session */
function integration_without_volatile( array $session ): array {
	unset( $session['session_id'], $session['created_at'], $session['updated_at'], $session['last_activity_at'] );
	ksort( $session );
	return $session;
}

echo "table-conversation-store-integration\n";

$store     = new WP_Agent_Table_Conversation_Store();
$table     = $store->table_name();
$workspace = WP_Agent_Workspace_Scope::from_parts( 'site', '42' );

echo "\n[1] Schema installs through dbDelta with a stored version:\n";
integration_assert( 'aatbl_agents_api_sessions' === $table, 'table name is the per-site prefix + agents_api_sessions' );
integration_assert( ! $store->table_exists(), 'table does not exist before the table backend is selected' );
// v3 used the same table DDL, without the separately managed FULLTEXT index.
dbDelta( $store->schema_sql() );
dbDelta( $store->messages_schema_sql() );
update_option( WP_Agent_Table_Conversation_Store::SCHEMA_VERSION_OPTION, '3' );
$search_id = $store->create_session( $workspace, 71, 'search-agent' );
$search_messages = array(
	array( 'id' => 'older', 'role' => 'user', 'content' => 'bookkeeper archive', 'created_at' => '2025-01-01T00:00:00Z' ),
	array( 'id' => 'newer', 'role' => 'assistant', 'content' => str_repeat( 'z', 210 ) . ' Bookkeeper notes', 'created_at' => '2025-01-02T00:00:00Z' ),
);
integration_assert( $store->append_messages( $search_id, $search_messages ), 'seed existing v3 message rows' );
$legacy_hits = $store->search_messages( $workspace, 71, 'bookkeep' );
integration_assert( array( 'newer', 'older' ) === array_column( $legacy_hits, 'item_id' ), 'without the index LIKE finds a partial word' );
integration_assert( $store->maybe_install_schema(), 'maybe_install_schema upgrades the existing store' );
integration_assert( $store->table_exists( $store->follows_table_name() ), 'upgrade adds the thread follows table' );
integration_assert( WP_Agent_Table_Conversation_Store::SCHEMA_VERSION === get_option( WP_Agent_Table_Conversation_Store::SCHEMA_VERSION_OPTION ), 'schema version option recorded' );
$indexes = array_unique( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), 2 ) );
sort( $indexes );
integration_assert( array( 'PRIMARY', 'agent_scope_updated', 'owner_agent_scope_updated', 'owner_scope_created', 'owner_scope_updated', 'parent_origin_item', 'parent_session_id', 'session_id', 'source_post_id' ) === array_values( $indexes ), 'session summary and lookup indexes exist' );
$redelta = dbDelta( $store->schema_sql() );
integration_assert( array() === $redelta, 'a second dbDelta pass is a no-op' );
$index = $wpdb->get_row( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $store->messages_table_name(), 'message_content' ) );
integration_assert( 'FULLTEXT' === ( $index->Index_type ?? null ) && 'content' === $index->Column_name, 'v4 added a FULLTEXT content index' );
integration_assert( $store->install_schema(), 'reinstalling with a FULLTEXT index is safe' );
$hits = $store->search_messages( $workspace, 71, 'bookkeeper' );
integration_assert( array( 'newer', 'older' ) === array_column( $hits, 'item_id' ), 'FULLTEXT searches the existing messages after upgrade' );
integration_assert( $hits[0]['score'] > 0 && 2 === $hits[0]['sequence'] && str_contains( $hits[0]['snippet'], 'Bookkeeper' ) && strlen( $hits[0]['snippet'] ) < 210, 'hit has a score, sequence, and a bounded excerpt near the match' );
integration_assert( array( $hits[1] ) === $store->search_messages( $workspace, 71, 'bookkeeper', array( 'limit' => 1, 'offset' => 1 ) ), 'FULLTEXT results support offset pagination' );
integration_assert( array() === $store->search_messages( $workspace, 71, 'bookkeep' ), 'natural language mode does not treat a partial word as a match' );
integration_assert( array() === $store->search_messages( $workspace, 72, 'bookkeeper' ), 'FULLTEXT does not return another user’s messages' );
$second_search_id = $store->create_session( $workspace, 71, 'other-agent', array(), 'channel' );
integration_assert( $store->append_messages( $second_search_id, array( $search_messages[0] ) ), 'seed another matching session for the same owner' );
$matching_sessions = array_column( $store->search_messages( $workspace, 71, 'bookkeeper' ), 'session_id' );
integration_assert( in_array( $search_id, $matching_sessions, true ) && in_array( $second_search_id, $matching_sessions, true ), 'FULLTEXT searches across sessions' );
$audience_search_owner = array( 'type' => 'audience', 'key' => '71' );
$audience_search_id = $store->create_session_for_owner( $workspace, $audience_search_owner, 'search-agent' );
integration_assert( $store->append_messages( $audience_search_id, array( $search_messages[0] ) ), 'seed a non-user principal with the same key as the user' );
integration_assert( array( $audience_search_id ) === array_column( $store->search_messages_for_owner( $workspace, $audience_search_owner, 'bookkeeper' ), 'session_id' ), 'principal search isolates owner types with identical keys' );
integration_assert( ! in_array( $audience_search_id, array_column( $store->search_messages( $workspace, 71, 'bookkeeper' ), 'session_id' ), true ), 'user search excludes non-user messages' );
integration_assert( $store->update_title( $search_id, 'Accounting Review' ), 'set a title for title-only search' );
$title_hits = $store->search_messages( $workspace, 71, 'accounting', array( 'limit' => 1 ) );
integration_assert( 'Accounting Review' === ( $title_hits[0]['snippet'] ?? null ), 'title matches do not require a FULLTEXT content match' );

$cli_id = $store->create_session( WP_Agent_Workspace_Scope::from_parts( 'site', (string) get_current_blog_id() ), 1, 'search-agent' );
integration_assert( $store->append_messages( $cli_id, $search_messages ), 'seed messages in the CLI user’s default workspace' );
$cli_store = static fn() => $store;
add_filter( 'wp_agent_conversation_store', $cli_store );
wp_set_current_user( 1 );
( new WP_Agent_Sessions_CLI_Command() )->search( array( 'bookkeeper' ), array( 'agent' => 'search-agent', 'limit' => '1' ) );
$cli_hits = json_decode( end( WP_CLI::$lines ), true );
integration_assert( array( $cli_id ) === array_column( $cli_hits, 'session_id' ), 'CLI prints JSON hits scoped to the selected user and site' );
wp_set_current_user( 0 );
remove_filter( 'wp_agent_conversation_store', $cli_store );
WP_CLI::$lines = array();

echo "\n[2] Implements the canonical contracts:\n";
integration_assert( $store instanceof WP_Agent_Principal_Conversation_Store, 'implements WP_Agent_Principal_Conversation_Store' );
integration_assert( $store instanceof WP_Agent_Conversation_Lock, 'implements WP_Agent_Conversation_Lock' );

echo "\n[3] Create / get / update / title / delete:\n";
$session_id = $store->create_session( $workspace, 7, 'demo-agent', array( 'k' => 'v', 'token_id' => 99 ), 'chat' );
integration_assert( 1 === preg_match( '/^[0-9a-f-]{36}$/', $session_id ), 'create_session returns a uuid' );
$session = $store->get_session( $session_id );
integration_assert( is_array( $session ) && $session_id === $session['session_id'], 'get_session round-trips the id' );
integration_assert( 'site' === $session['workspace_type'] && '42' === $session['workspace_id'], 'workspace preserved' );
integration_assert( 'user' === $session['owner_type'] && '7' === $session['owner_key'] && 7 === $session['user_id'], 'int user delegates to the user owner' );
integration_assert( 'demo-agent' === $session['agent_slug'] && 'chat' === $session['context'] && 'chat' === $session['mode'], 'agent slug, context and mode preserved' );
integration_assert( '' === $session['title'] && array() === $session['messages'], 'title and messages start empty' );
integration_assert( array( 'k' => 'v', 'token_id' => 99 ) === $session['metadata'], 'metadata preserved' );
integration_assert( null === $session['provider_response_id'] && null === $session['last_read_at'] && null === $session['expires_at'], 'nullable fields start null' );
integration_assert( 1 === preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $session['created_at'] ), 'created_at is a GMT datetime' );

$messages = array(
	array( 'id' => 'item-1', 'role' => 'user', 'content' => 'see <a href="x">link</a> & "quotes" C:\\0dir' ),
	array( 'id' => 'item-2', 'role' => 'tool', 'content' => '{"html":"<p class=\\"n\\">ok</p>"}' ),
);
integration_assert( $store->update_session( $session_id, $messages, array( 'k' => 'v2' ), 'anthropic', 'claude', 'resp_1' ), 'update_session returns true' );
$session = $store->get_session( $session_id );
integration_assert( $messages === $session['messages'], 'messages round-trip byte-for-byte' );
integration_assert( array( 'k' => 'v2' ) === $session['metadata'], 'metadata replaced' );
integration_assert( 'anthropic' === $session['provider'] && 'claude' === $session['model'] && 'resp_1' === $session['provider_response_id'], 'provider continuity persisted' );
$store->update_session( $session_id, $messages, array( 'k' => 'v3' ) );
$session = $store->get_session( $session_id );
integration_assert( 'anthropic' === $session['provider'] && 'claude' === $session['model'] && 'resp_1' === $session['provider_response_id'], 'empty provider/model and null response id keep stored values' );
integration_assert( false === $store->update_session( 'missing', array() ), 'update_session on a missing session returns false' );
integration_assert( $store->update_title( $session_id, 'My <b>session</b> "quoted"' ), 'update_title returns true' );
integration_assert( $store->update_title( $session_id, 'My <b>session</b> "quoted"' ), 'update_title with an unchanged title still returns true' );
integration_assert( 'My <b>session</b> "quoted"' === $store->get_session( $session_id )['title'], 'title persisted verbatim' );
integration_assert( false === $store->update_title( 'missing', 'x' ), 'update_title on a missing session returns false' );
integration_assert( $store->delete_session( $session_id ), 'delete_session returns true' );
integration_assert( null === $store->get_session( $session_id ), 'session gone after delete' );
integration_assert( $store->delete_session( $session_id ), 'delete is idempotent' );
integration_assert( null === $store->get_session( '' ), 'empty session id is not found' );

echo "\n[4] Owner principals and list scoping:\n";
$audience = array( 'type' => 'audience', 'key' => 'browser:one' );
$aud_id   = $store->create_session_for_owner( $workspace, $audience, 'demo-agent' );
$aud      = $store->get_session( $aud_id );
integration_assert( 'audience' === $aud['owner_type'] && 'browser:one' === $aud['owner_key'] && 0 === $aud['user_id'], 'audience owner is first-class with user_id 0' );
$default_owner = $store->get_session( $store->create_session_for_owner( $workspace, array() ) );
integration_assert( 'user' === $default_owner['owner_type'] && '0' === $default_owner['owner_key'], 'missing owner normalizes to user 0' );
$u1 = $store->create_session( $workspace, 7, 'demo-agent', array(), 'chat' );
$u2 = $store->create_session( $workspace, 7, 'other-agent', array(), 'chat' );
$u3 = $store->create_session( $workspace, 7, 'demo-agent', array(), 'channel' );
$store->create_session( $workspace, 8, 'demo-agent' );
$store->create_session( WP_Agent_Workspace_Scope::from_parts( 'site', '43' ), 7, 'demo-agent' );
$user7 = $store->list_sessions( $workspace, 7 );
integration_assert( array( $u3, $u2, $u1 ) === array_column( $user7, 'session_id' ), 'list returns only the owner\'s workspace sessions, newest first' );
integration_assert( ! array_key_exists( 'messages', $user7[0] ), 'list omits messages by default' );
integration_assert( array( $u3, $u1 ) === array_column( $store->list_sessions( $workspace, 7, array( 'agent_slug' => 'demo-agent' ) ), 'session_id' ), 'agent_slug filter' );
integration_assert( array( $u3 ) === array_column( $store->list_sessions( $workspace, 7, array( 'context' => 'channel' ) ), 'session_id' ), 'context filter' );
integration_assert( array( $u2 ) === array_column( $store->list_sessions( $workspace, 7, array( 'limit' => 1, 'offset' => 1 ) ), 'session_id' ), 'limit and offset' );
integration_assert( array( $aud_id ) === array_column( $store->list_sessions_for_owner( $workspace, $audience ), 'session_id' ), 'audience owner sees only its session' );

echo "\n[5] Recent pending session:\n";
$pending = $store->get_recent_pending_session( $workspace, 7, 600, 'chat' );
integration_assert( is_array( $pending ) && $u2 === $pending['session_id'], 'newest empty session in the context is pending' );
integration_assert( null === $store->get_recent_pending_session( $workspace, 7, 600, 'missing-context' ), 'other contexts are not matched' );
$store->update_session( $u2, array( array( 'role' => 'user', 'content' => 'x' ) ) );
integration_assert( null === $store->get_recent_pending_session( $workspace, 7, 600, 'chat' ), 'a non-empty unlocked newest session is not pending' );
$lock = $store->acquire_session_lock( $u2, 300 );
integration_assert( $u2 === ( $store->get_recent_pending_session( $workspace, 7, 600, 'chat' )['session_id'] ?? null ), 'a locked non-empty session is pending' );
$store->release_session_lock( $u2, (string) $lock );
$token_session = $store->create_session( $workspace, 9, 'demo-agent', array( 'token_id' => 5 ) );
integration_assert( $token_session === ( $store->get_recent_pending_session( $workspace, 9, 600, 'chat', 5 )['session_id'] ?? null ), 'token_id filter matches' );
integration_assert( null === $store->get_recent_pending_session( $workspace, 9, 600, 'chat', 6 ), 'token_id filter excludes other tokens' );
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_gmt = %s WHERE session_id = %s', $table, gmdate( 'Y-m-d H:i:s', time() - 3600 ), $token_session ) );
integration_assert( null === $store->get_recent_pending_session( $workspace, 9, 600, 'chat', 5 ), 'sessions older than the window are not pending' );
$damaged_id = $store->create_session( $workspace, 10 );
$store->append_messages( $damaged_id, array( array( 'role' => 'user', 'content' => 'old' ) ) );
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET envelope = %s WHERE session_id = (SELECT id FROM %i WHERE session_id = %s)', $store->messages_table_name(), '[{"role":"user"', $table, $damaged_id ) );
$damaged = $store->get_session( $damaged_id );
integration_assert( array_key_exists( 'messages', $damaged ) && null === $damaged['messages'], 'undecodable transcript has null messages' );
integration_assert( 'agents_conversation_transcript_undecodable' === ( $damaged['messages_error'] ?? null ), 'undecodable transcript carries messages_error' );
integration_assert( null === $store->get_recent_pending_session( $workspace, 10 ), 'an undecodable transcript is never treated as pending-empty' );

echo "\n[6] Lock acquire / contend / release / expiry:\n";
$lock_id = $store->create_session( $workspace, 7 );
$token   = $store->acquire_session_lock( $lock_id, 300 );
integration_assert( is_string( $token ) && '' !== $token, 'acquire returns a token on a free session' );
integration_assert( null === $store->acquire_session_lock( $lock_id, 300 ), 'second acquire loses while the lock is active' );
integration_assert( false === $store->release_session_lock( $lock_id, 'wrong-token' ), 'release with a wrong token fails' );
integration_assert( false === $store->release_session_lock( $lock_id, '' ), 'release with an empty token fails' );
integration_assert( $store->release_session_lock( $lock_id, (string) $token ), 'release with the right token succeeds' );
integration_assert( false === $store->release_session_lock( $lock_id, (string) $token ), 'a second release of the same token fails' );
$token2 = $store->acquire_session_lock( $lock_id, 300 );
integration_assert( is_string( $token2 ), 'reacquire after release succeeds' );
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET lock_expires_at = %d WHERE session_id = %s', $table, time() - 10, $lock_id ) );
$token3 = $store->acquire_session_lock( $lock_id, 300 );
integration_assert( is_string( $token3 ) && $token3 !== $token2, 'an expired lock is taken over' );
integration_assert( false === $store->release_session_lock( $lock_id, (string) $token2 ), 'the expired holder cannot release the new lock' );
integration_assert( null === $store->acquire_session_lock( 'missing', 300 ), 'acquire on a missing session returns null' );
integration_assert( false === $store->release_session_lock( 'missing', (string) $token3 ), 'release on a missing session returns false' );

$race_id = $store->create_session( $workspace, 7 );
$race    = integration_pair(
	static function ( int $index ) use ( $race_id ): array {
		unset( $index );
		$child_store = new WP_Agent_Table_Conversation_Store( integration_connection() );
		return array( 'token' => $child_store->acquire_session_lock( $race_id, 300 ) );
	}
);
integration_assert( 1 === count( array_filter( array_column( $race, 'token' ) ) ), 'two connections racing for one lock: exactly one wins' );
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET lock_expires_at = %d WHERE session_id = %s', $table, time() - 10, $race_id ) );
$expired_race = integration_pair(
	static function ( int $index ) use ( $race_id ): array {
		unset( $index );
		$child_store = new WP_Agent_Table_Conversation_Store( integration_connection() );
		return array( 'token' => $child_store->acquire_session_lock( $race_id, 300 ) );
	}
);
integration_assert( 1 === count( array_filter( array_column( $expired_race, 'token' ) ) ), 'two connections racing to reclaim an expired lock: exactly one wins' );

$shared_id = $store->create_session( $workspace, 7 );
$store->append_messages( $shared_id, array( array( 'id' => 'draft', 'role' => 'assistant', 'content' => 'Draft' ) ) );
$shared = integration_pair(
	static function ( int $index ) use ( $shared_id ): array {
		$child_store = new WP_Agent_Table_Conversation_Store( integration_connection() );
		$written     = 0;
		for ( $step = 1; $step <= 50; ++$step ) {
			$written += (int) ( 0 === $index
				? $child_store->update_message( $shared_id, array( 'id' => 'draft', 'role' => 'assistant', 'content' => 'Edit ' . $step ) )
				: $child_store->append_messages( $shared_id, array( array( 'id' => 'reply-' . $step, 'role' => 'assistant', 'content' => 'Reply ' . $step ) ) ) );
		}
		return array( 'written' => $written );
	}
);
$shared_messages = $store->get_session( $shared_id )['messages'];
integration_assert( array( 50, 50 ) === array_column( $shared, 'written' ) && 51 === count( $shared_messages ) && 'Edit 50' === $shared_messages[0]['content'], 'one agent editing its reply keeps every reply another agent adds meanwhile' );

$thread_owner = array( 'type' => 'channel', 'key' => '7' );
$thread_main  = $store->create_session_for_owner( $workspace, $thread_owner );
integration_assert( $store->append_messages( $thread_main, array( array( 'id' => 'start', 'role' => 'user', 'content' => 'Start here' ) ) ), 'seed a message to start a thread from' );
$thread_race = integration_pair(
	static function ( int $index ) use ( $workspace, $thread_owner, $thread_main ): array {
		$thread = ( new WP_Agent_Table_Conversation_Store( integration_connection() ) )->get_or_create_message_thread( $workspace, $thread_owner, $thread_main, 'start', 'Title ' . $index, follower_id: $index + 1 );
		return array( 'id' => is_wp_error( $thread ) ? $thread->get_error_message() : $thread['session_id'], 'messages' => is_wp_error( $thread ) ? 0 : count( $thread['messages'] ) );
	}
);
$linked = $store->with_message_threads( $thread_main, $store->get_session( $thread_main )['messages'] )[0]['thread']['session_id'];
integration_assert( array_fill( 0, 2, array( 'id' => $linked, 'messages' => 1 ) ) === $thread_race, 'two connections starting a thread from one message get the same thread' );
integration_assert( '1' === $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE parent_session_id = %s', $table, $thread_main ) ), 'the losing connection leaves no thread behind' );
integration_assert( '1' === $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $store->follows_table_name() ) ), 'only the winning creator follows the thread' );

integration_assert( $store->append_messages( $thread_main, array( array(
	'id'       => 'rename-origin',
	'role'     => 'user',
	'content'  => "@review-agent, Please review\n" . str_repeat( 'these release notes ', 8 ),
	'metadata' => array( 'mentions' => array( array( 'type' => 'agent', 'id' => 'review-agent' ) ) ),
) ) ), 'seed a long thread opener with an agent mention' );
$rename_thread = $store->get_or_create_message_thread( $workspace, $thread_owner, $thread_main, 'rename-origin', '' );
integration_assert( ! is_wp_error( $rename_thread ) && str_starts_with( $rename_thread['title'], 'Please review ' ) && str_ends_with( $rename_thread['title'], '…' ), 'thread title is clipped and drops the leading mention' );
$rename_id    = $rename_thread['session_id'];
$rename_store = static fn() => $store;
add_filter( 'wp_agent_conversation_store', $rename_store );
$rename_run = WP_Agent_Chat_Run_Control::start_run( 'rename-run', $rename_id, array( '_claim_token' => 'rename-claim' ), $workspace, $thread_owner );
integration_assert( ! is_wp_error( $rename_run ), 'claim the message thread' );
$rename = static fn( string $name ) => WP_Agent_Chat_Run_Control::append_run_events( 'rename-run', 'rename-claim', array( array( 'type' => 'rename', 'message' => $name ) ), $workspace );
integration_assert( ! is_wp_error( $rename( 'Release review' ) ) && 'Release review' === $store->get_session( $rename_id, false )['title'], 'rename replaces the generated thread title' );
integration_assert( $store->update_title( $rename_id, 'My release notes' ), 'set a person’s chosen title' );
integration_assert( ! is_wp_error( $rename( 'Later runtime name' ) ) && 'My release notes' === $store->get_session( $rename_id, false )['title'], 'second rename preserves the chosen title' );
remove_filter( 'wp_agent_conversation_store', $rename_store );

echo "\nChannel deletion in batches:\n";
$channels = new WP_Agent_Channel_Store();
$members  = new WP_Agent_Conversation_Member_Store();
$pauses   = new WP_Agent_Conversation_Pause_Store();
$invites  = new WP_Agent_Channel_Invite_Store();
integration_assert( $channels->install_schema() && $members->install_schema() && $pauses->maybe_install_schema() && $invites->install_schema(), 'install channel-related tables' );
$direct_race = integration_pair(
	static function ( int $index ): array {
		$pair  = array( 'user:71', 'user:72' );
		$store = new WP_Agent_Channel_Store();
		$row   = $store->open_direct_channel( $pair[ $index ], $pair[ 1 - $index ] );
		return array( 'id' => $row['id'] ?? null, 'external_id' => $row['external_id'] ?? null );
	}
);
$direct_id = $direct_race[0]['id'] ?? null;
integration_assert( is_int( $direct_id ) && $direct_race[0] === $direct_race[1], 'two connections opening opposite sides get the same direct channel' );
$direct_count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE connector = '' AND external_id = %s", $channels->table_name(), $direct_race[0]['external_id'] ) );
integration_assert( '1' === (string) $direct_count, 'the concurrent open stores only one channel row' );
$channel = $channels->create_native_channel( 'Delete me', 'channel', null, 'members', 7 );
$channel_id = $channel['id'];
$delete_owner = array( 'type' => 'channel', 'key' => (string) $channel_id );
$main_id = $store->get_or_create_main_session( $workspace, $delete_owner )['session_id'];
$thread_id = $store->create_session_for_owner( $workspace, $delete_owner, parent_session_id: $main_id, follower_id: 7 );
$other_workspace = WP_Agent_Workspace_Scope::from_parts( 'site', 'another-workspace' );
for ( $i = 0; $i < 99; ++$i ) {
	$last_id = $store->create_session_for_owner( $other_workspace, $delete_owner );
	if ( '' === $last_id ) {
		throw new RuntimeException( 'Could not seed a conversation in another workspace.' );
	}
}
$scoped_sessions = array( $main_id, $thread_id, $last_id );

// Exercise the membership join, workspace filtering and paging on MariaDB.
$table_backend = static fn() => 'table';
add_filter( 'agents_api_enable_default_conversation_store', $table_backend );
$reader = WP_Agent_Execution_Principal::user_session( 1, 'demo-agent' );
$shared_chat = $store->create_session( $workspace, 7 );
foreach ( array( ...$scoped_sessions, $shared_chat ) as $id ) {
	integration_assert( $members->update( 'session', $id, 'user:1', array() ), 'seed a direct membership for the reader' );
}
integration_assert( 1 === $wpdb->update( $table, array( 'created_gmt' => '2000-01-01 00:00:00' ), array( 'session_id' => $shared_chat ) ), 'make the shared chat older than the thread' );
$added_page = static fn( int $offset ): array => array_column( $store->list_added_sessions( $workspace, $reader, array( 'limit' => 1, 'offset' => $offset ) ), 'session_id' );
integration_assert( array( $thread_id ) === $added_page( 0 ) && array( $shared_chat ) === $added_page( 1 ) && array() === $added_page( 2 ), 'direct memberships page newest first across owners, excluding main and other workspaces' );
integration_assert( $members->update( 'channel', (string) $channel_id, 'user:1', array() ) && array( $shared_chat ) === $added_page( 0 ), 'readable channel exclusion happens before applying the page limit' );
integration_assert( $store->delete_session( $shared_chat ) && array() === $added_page( 0 ), 'a deleted conversation is not listed even if its membership row remains' );
$members->delete_scope( 'session', $shared_chat );
remove_filter( 'agents_api_enable_default_conversation_store', $table_backend );
foreach ( array( 'channel' => array( (string) $channel_id ), 'session' => $scoped_sessions ) as $type => $ids ) {
	foreach ( $ids as $id ) {
		integration_assert( $members->update( $type, $id, 'user:7', array() ) && $pauses->pause( array( 'type' => $type, 'id' => $id ), 7 ), 'seed member and pause at each scope' );
	}
}
integration_assert( $store->append_messages( $main_id, $messages ) && $store->append_messages( $thread_id, $messages ), 'seed both transcripts' );
integration_assert( $channels->record_participant( $channel_id, 'wp:7' ), 'seed a participant' );
$invite = $invites->create( $channel_id, array(), '', '', 7, time() + 3600 );
integration_assert( null !== $invite && $invites->record_use( $invite['invite']['id'], 7 ), 'seed an invite and its use' );
$message_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $store->messages_table_name() ) );
$follow_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $store->follows_table_name() ) );

// Fail the second batch: the first must remain committed, and the channel must remain retryable.
integration_assert( false !== $wpdb->query( $wpdb->prepare( "CREATE TRIGGER fail_channel_delete BEFORE DELETE ON %i FOR EACH ROW BEGIN IF OLD.session_id = %s THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test interruption'; END IF; END", $table, $last_id ) ), 'install the interruption trigger' );
$previous_errors = $wpdb->suppress_errors( true );
$interrupted = $store->delete_channel( $channel_id );
$wpdb->suppress_errors( $previous_errors );
integration_assert( is_wp_error( $interrupted ) && null !== $channels->get_channel( $channel_id ) && null === $store->get_session( $main_id, false ) && null !== $store->get_session( $last_id, false ), 'an interrupted delete commits earlier batches and keeps the channel' );
$wpdb->query( 'DROP TRIGGER fail_channel_delete' );
integration_assert( true === $store->delete_channel( $channel_id ) && null === $channels->get_channel( $channel_id ), 'retry removes the remaining data and finally the channel' );
integration_assert( '' === $store->create_session_for_owner( $workspace, $delete_owner ), 'a stale channel owner cannot create a new session' );
integration_assert( '0' === $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE owner_type = %s AND owner_key = %s', $table, 'channel', (string) $channel_id ) ), 'all channel sessions across workspaces are gone' );
integration_assert( $message_count - 2 * count( $messages ) === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $store->messages_table_name() ) ) && $follow_count - 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $store->follows_table_name() ) ), 'only the deleted sessions’ messages and follows are gone' );
foreach ( array( $members, $pauses ) as $scoped_store ) {
	integration_assert( '0' === $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE (scope_type = 'channel' AND scope_id = %s) OR (scope_type = 'session' AND scope_id IN (%s, %s, %s))", $scoped_store->table_name(), (string) $channel_id, ...$scoped_sessions ) ), 'channel and session scope rows are gone' );
}
integration_assert( null === $invites->get( $invite['invite']['id'] ) && ! $invites->has_used( $invite['invite']['id'], 7 ) && ! $channels->has_participant( $channel_id, array( 'wp:7' ) ), 'invites, invite uses and participants are gone' );

echo "\n[7] Parity with the CPT store's return shapes:\n";
WP_Agent_Cpt_Conversation_Store::register_post_type();
$cpt          = new WP_Agent_Cpt_Conversation_Store();
$parity_space = WP_Agent_Workspace_Scope::from_parts( 'site', 'parity' );
$parity_owner = array( 'type' => 'audience', 'key' => 'browser:parity' );
$cpt_id       = $cpt->create_session_for_owner( $parity_space, $parity_owner, 'demo-agent', array( 'a' => 1 ), 'chat' );
$tbl_id       = $store->create_session_for_owner( $parity_space, $parity_owner, 'demo-agent', array( 'a' => 1 ), 'chat' );
integration_assert( integration_without_volatile( $cpt->get_session( $cpt_id ) ) === integration_without_volatile( $store->get_session( $tbl_id ) ), 'fresh sessions match the CPT shape' );
integration_assert( array_keys( $cpt->get_session( $cpt_id ) ) === array_keys( $store->get_session( $tbl_id ) ), 'session keys appear in the same order' );
$cpt_pending = $cpt->get_recent_pending_session_for_owner( $parity_space, $parity_owner );
$tbl_pending = $store->get_recent_pending_session_for_owner( $parity_space, $parity_owner );
integration_assert( integration_without_volatile( $cpt_pending ) === integration_without_volatile( $tbl_pending ), 'pending lookups match' );
foreach ( array( $cpt, $store ) as $parity_store ) {
	$parity_id = $parity_store === $cpt ? $cpt_id : $tbl_id;
	$parity_store->update_session( $parity_id, $messages, array( 'b' => 2 ), 'openai', 'gpt', 'resp_x' );
	// Plain text: the CPT store's titles pass through save-time KSES, the table stores titles verbatim.
	$parity_store->update_title( $parity_id, 'Parity title' );
}
integration_assert( integration_without_volatile( $cpt->get_session( $cpt_id ) ) === integration_without_volatile( $store->get_session( $tbl_id ) ), 'updated sessions match the CPT shape' );
$cpt_list = array_map( 'integration_without_volatile', $cpt->list_sessions_for_owner( $parity_space, $parity_owner ) );
$tbl_list = array_map( 'integration_without_volatile', $store->list_sessions_for_owner( $parity_space, $parity_owner ) );
integration_assert( $cpt_list === $tbl_list, 'list results match' );
$cpt->delete_session( $cpt_id );

echo "\n[8] Migration from CPT rows:\n";
$migrate_space = WP_Agent_Workspace_Scope::from_parts( 'network', 'migrate' );
$m_user        = $cpt->create_session( $migrate_space, 7, 'demo-agent', array( 'token_id' => 12, 'k' => 'v' ), 'chat' );
$cpt->update_session( $m_user, $messages, array( 'k' => 'v2' ), 'anthropic', 'claude', 'resp_m' );
$cpt->update_title( $m_user, 'Migrated <title> & "quotes"' );
$m_aud   = $cpt->create_session_for_owner( $migrate_space, array( 'type' => 'audience', 'key' => 'browser:m' ), 'demo-agent', array(), 'channel' );
$m_bad   = $cpt->create_session( $migrate_space, 8 );
$m_ready = $cpt->create_session( $migrate_space, 9 );

$post_id_for = static function ( string $session_id ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_agents_api_session_id' AND meta_value = %s", $session_id ) );
};
// Backdate one post so timestamp preservation is observable.
$wpdb->update( $wpdb->posts, array( 'post_date' => '2024-01-02 03:04:05', 'post_date_gmt' => '2024-01-02 03:04:05', 'post_modified' => '2024-02-03 04:05:06', 'post_modified_gmt' => '2024-02-03 04:05:06' ), array( 'ID' => $post_id_for( $m_aud ) ) );
// Damage one transcript so undecodable rows are copied as-is.
$wpdb->update( $wpdb->posts, array( 'post_content' => '[{"role":"user"' ), array( 'ID' => $post_id_for( $m_bad ) ) );
clean_post_cache( $post_id_for( $m_aud ) );
clean_post_cache( $post_id_for( $m_bad ) );

// Simulate a previous run that copied a session but stopped before deleting its post.
$ready_post = $post_id_for( $m_ready );
$ready_exp  = $cpt->export_session_post( $ready_post );
integration_assert( $store->import_session( $ready_exp['session'], $ready_exp['raw_messages'], $ready_exp['token_id'], $ready_post ), 'pre-copied session imported with its source post id' );

$before = array();
foreach ( array( $m_user, $m_aud, $m_bad, $m_ready ) as $migrated_id ) {
	$before[ $migrated_id ] = $cpt->get_session( $migrated_id );
}
$post_count = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s", WP_Agent_Cpt_Conversation_Store::POST_TYPE ) );
integration_assert( 4 === $post_count(), 'four session posts exist before migration' );

$migrator = new WP_Agent_Conversation_Store_Migrator( $cpt, $store );
$dry      = $migrator->migrate_posts_to_table( true );
integration_assert( 4 === $dry['found'] && 3 === $dry['copied'] && 1 === $dry['skipped'] && 0 === $dry['deleted'] && 0 === $dry['failed'], 'dry run counts 3 to copy and 1 already copied' );
integration_assert( 4 === $post_count() && null === $store->get_session( $m_user ), 'dry run writes nothing' );

wp_installing( false ); // The harness boots with WP_INSTALLING; the automatic migration skips installs.
\AgentsAPI\Core\Database\Chat\agents_api_migrate_conversation_session_posts();
integration_assert( 4 === $post_count() && false === get_option( WP_Agent_Table_Conversation_Store::MIGRATION_OPTION ), 'the automatic migration waits while the table store is not active' );

try {
	( new WP_Agent_Sessions_CLI_Command() )->migrate( array(), array( 'from' => 'posts', 'to' => 'table' ) );
	$refused = false;
} catch ( RuntimeException $error ) {
	$refused = str_contains( $error->getMessage(), 'not this site\'s active conversation store' );
}
integration_assert( $refused && 4 === $post_count(), 'the CLI refuses to migrate while the table store is not active' );

add_filter( 'agents_api_enable_default_conversation_store', static fn() => 'table' );
WP_CLI::$lines = array();
( new WP_Agent_Sessions_CLI_Command() )->migrate( array(), array( 'from' => 'posts', 'to' => 'table' ) );
integration_assert( in_array( 'Found: 4', WP_CLI::$lines, true ) && in_array( 'Copied: 3', WP_CLI::$lines, true ) && in_array( 'Skipped (already copied): 1', WP_CLI::$lines, true ) && in_array( 'Deleted posts: 4', WP_CLI::$lines, true ) && in_array( 'Failed: 0', WP_CLI::$lines, true ), 'wp agents sessions migrate prints counts' );
integration_assert( 0 === $post_count(), 'every migrated post is deleted' );
foreach ( $before as $migrated_id => $expected ) {
	$copy = $store->get_session( $migrated_id );
	ksort( $expected );
	if ( is_array( $copy ) ) {
		ksort( $copy );
	}
	integration_assert( $expected === $copy, "session {$migrated_id} copied with identical fields" );
}
integration_assert( '2024-01-02 03:04:05' === $store->get_session( $m_aud )['created_at'] && '2024-02-03 04:05:06' === $store->get_session( $m_aud )['updated_at'], 'timestamps preserved' );
integration_assert( 'agents_conversation_transcript_undecodable' === ( $store->get_session( $m_bad )['messages_error'] ?? null ), 'undecodable transcript stays undecodable' );
integration_assert( 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE session_id = %s AND token_id = 12 AND source_post_id IS NOT NULL', $table, $m_user ) ), 'token id and source post id recorded on the row' );

WP_CLI::$lines = array();
( new WP_Agent_Sessions_CLI_Command() )->migrate( array(), array( 'from' => 'posts', 'to' => 'table' ) );
integration_assert( in_array( 'Found: 0', WP_CLI::$lines, true ) && in_array( 'Copied: 0', WP_CLI::$lines, true ), 're-running the migration is a no-op' );

integration_assert( 'done' === get_option( WP_Agent_Table_Conversation_Store::MIGRATION_OPTION ), 'a clean CLI run marks the migration done' );

echo "\n[9] Automatic batched migration once the table store is active:\n";
delete_option( WP_Agent_Table_Conversation_Store::MIGRATION_OPTION );
$auto = array(
	$cpt->create_session( $migrate_space, 21 ),
	$cpt->create_session( $migrate_space, 22 ),
	$cpt->create_session( $migrate_space, 23 ),
);
$cpt->update_session( $auto[0], $messages );
$auto_before = $cpt->get_session( $auto[0] );
\AgentsAPI\Core\Database\Chat\agents_api_migrate_conversation_session_posts( 2 );
integration_assert( 1 === $post_count() && is_numeric( get_option( WP_Agent_Table_Conversation_Store::MIGRATION_OPTION ) ), 'the first batch moves two posts and records its cursor' );
\AgentsAPI\Core\Database\Chat\agents_api_migrate_conversation_session_posts( 2 );
integration_assert( 0 === $post_count() && 'done' === get_option( WP_Agent_Table_Conversation_Store::MIGRATION_OPTION ), 'a short batch moves the rest and marks the migration done' );
$auto_copy = $store->get_session( $auto[0] );
ksort( $auto_before );
ksort( $auto_copy );
integration_assert( $auto_before === $auto_copy && null !== $store->get_session( $auto[2] ), 'automatically migrated sessions are identical' );
$cpt->create_session( $migrate_space, 24 );
\AgentsAPI\Core\Database\Chat\agents_api_migrate_conversation_session_posts( 2 );
integration_assert( 1 === $post_count(), 'once done, the automatic migration does no work' );

try {
	( new WP_Agent_Sessions_CLI_Command() )->migrate( array(), array( 'from' => 'table', 'to' => 'posts' ) );
	$rejected = false;
} catch ( RuntimeException $error ) {
	$rejected = str_contains( $error->getMessage(), 'Only --from=posts --to=table' );
}
integration_assert( $rejected, 'unsupported directions are rejected' );

foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_prefix ) . '%' ) ) as $existing_table ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $existing_table ) );
}
echo "\nAll table conversation store integration assertions passed.\n";

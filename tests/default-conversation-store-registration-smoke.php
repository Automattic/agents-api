<?php
/**
 * Registration smoke for the built-in default conversation stores.
 *
 * Drives register-default-conversation-store.php through a small priority-aware
 * hook shim and asserts which store (if any) `wp_agent_conversation_store`
 * resolves to for each `agents_api_enable_default_conversation_store` value,
 * that the post type is registered only for 'posts', that the table schema is
 * installed only for 'table', and that a host store still wins.
 *
 * Run with: php tests/default-conversation-store-registration-smoke.php
 *
 * @package AgentsAPI\Tests
 */

// phpcs:disable -- CLI smoke harness.

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

$failures = array();
$passes   = 0;

echo "default-conversation-store-registration-smoke\n";

/* ------------------------- priority-aware hook shim ------------------------- */

$GLOBALS['__hooks']      = array();
$GLOBALS['__post_types'] = array();
$GLOBALS['__options']    = array();
$GLOBALS['__dbdelta']    = array();
$GLOBALS['__tables']     = array();

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['__hooks'][ $hook ][ $priority ][] = array( $callback, $accepted_args );
	return true;
}
function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	return add_filter( $hook, $callback, $priority, $accepted_args );
}
function remove_all_filters( string $hook ): void {
	unset( $GLOBALS['__hooks'][ $hook ] );
}
function apply_filters( string $hook, $value, ...$args ) {
	$callbacks = $GLOBALS['__hooks'][ $hook ] ?? array();
	ksort( $callbacks );
	foreach ( $callbacks as $priority_callbacks ) {
		foreach ( $priority_callbacks as $entry ) {
			$value = $entry[0]( ...array_slice( array_merge( array( $value ), $args ), 0, max( 1, $entry[1] ) ) );
		}
	}
	return $value;
}
function do_action( string $hook, ...$args ): void {
	apply_filters( $hook, null, ...$args );
}
function __( string $text, string $domain = 'default' ): string {
	unset( $domain );
	return $text;
}
function register_post_type( string $post_type, array $args = array() ) {
	$GLOBALS['__post_types'][ $post_type ] = $args;
	return (object) array( 'name' => $post_type );
}
function get_option( string $name, $default = false ) {
	return $GLOBALS['__options'][ $name ] ?? $default;
}
function update_option( string $name, $value, $autoload = null ): bool {
	unset( $autoload );
	$GLOBALS['__options'][ $name ] = $value;
	return true;
}
function wp_json_encode( $data, int $options = 0, int $depth = 512 ) {
	return json_encode( $data, $options, $depth );
}
function dbDelta( $queries = '', $execute = true ): array {
	unset( $execute );
	$GLOBALS['__dbdelta'][] = $queries;
	if ( preg_match( '/CREATE TABLE (\S+)/', (string) $queries, $match ) ) {
		$GLOBALS['__tables'][ $match[1] ] = true;
	}
	return array();
}

/** Minimal wpdb: only what schema installation and an empty migration touch. */
class wpdb {
	public string $prefix = 'wp_';
	public string $posts  = 'wp_posts';
	public function get_col( string $query ): array {
		unset( $query );
		return array();
	}
	public function get_results( string $query, string $format ): array {
		unset( $format );
		// dbDelta() above installs every column.
		return str_contains( $query, 'SHOW COLUMNS' ) ? array( array( 'Field' => 'main_session_id' ) ) : array();
	}
	public function get_charset_collate(): string {
		return 'DEFAULT CHARACTER SET utf8mb4';
	}
	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}
	public function prepare( string $query, ...$args ): string {
		return vsprintf( str_replace( array( '%s', '%i' ), array( "'%s'", '`%s`' ), $query ), $args );
	}
	public function get_var( string $query ) {
		foreach ( array_keys( $GLOBALS['__tables'] ) as $table ) {
			if ( str_contains( stripslashes( $query ), "'" . $table . "'" ) ) {
				return $table;
			}
		}
		return null;
	}
}
$GLOBALS['wpdb'] = new wpdb();

require_once __DIR__ . '/../src/Workspace/class-wp-agent-workspace-scope.php';
require_once __DIR__ . '/../src/Transcripts/class-wp-agent-conversation-store.php';
require_once __DIR__ . '/../src/Transcripts/class-wp-agent-principal-conversation-store.php';
require_once __DIR__ . '/../src/Transcripts/class-wp-agent-named-conversation-store.php';
require_once __DIR__ . '/../src/Transcripts/class-wp-agent-conversation-lock.php';
require_once __DIR__ . '/../src/Transcripts/class-wp-agent-searchable-conversation-store.php';
require_once __DIR__ . '/../src/Transcripts/class-wp-agent-principal-searchable-conversation-store.php';
require_once __DIR__ . '/../src/Transcripts/class-wp-agent-conversation-summary-store.php';
require_once __DIR__ . '/../src/Transcripts/class-wp-agent-cpt-conversation-store.php';
require_once __DIR__ . '/../src/Transcripts/class-wp-agent-table-conversation-store.php';
require_once __DIR__ . '/../src/Transcripts/class-wp-agent-conversation-store-migrator.php';
require_once __DIR__ . '/../src/Transcripts/class-wp-agent-channel-store.php';
require_once __DIR__ . '/../src/Transcripts/register-default-conversation-store.php';
require_once __DIR__ . '/../src/Transcripts/class-wp-agent-response-policy.php';
require_once __DIR__ . '/../src/Transcripts/class-wp-agent-conversation-member-store.php';

use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Cpt_Conversation_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Member_Store;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

function smoke_assert( $expected, $actual, string $name, array &$failures, int &$passes ): void {
	if ( $expected === $actual ) {
		++$passes;
		echo "  PASS {$name}\n";
		return;
	}
	$failures[] = $name;
	echo "  FAIL {$name}\n";
	echo '    expected: ' . var_export( $expected, true ) . "\n";
	echo '    actual:   ' . var_export( $actual, true ) . "\n";
}

/**
 * Select a backend, fire init, and resolve the store.
 *
 * @param mixed $selection Filter return value.
 * @return array{store:mixed,post_type:bool}
 */
function smoke_resolve( $selection ): array {
	remove_all_filters( 'agents_api_enable_default_conversation_store' );
	add_filter( 'agents_api_enable_default_conversation_store', static fn() => $selection );
	$GLOBALS['__post_types'] = array();
	do_action( 'init' );
	return array(
		'store'     => apply_filters( 'wp_agent_conversation_store', null, WP_Agent_Workspace_Scope::from_parts( 'site', '1' ) ),
		'post_type' => isset( $GLOBALS['__post_types'][ WP_Agent_Cpt_Conversation_Store::POST_TYPE ] ),
	);
}

$defaults = $GLOBALS['__hooks']['wp_agent_conversation_store'];
echo "\n[1] Nothing without an agent or a selection:\n";
$resolved = smoke_resolve( false );
smoke_assert( null, $resolved['store'], 'false registers no store', $failures, $passes );
smoke_assert( false, $resolved['post_type'], 'false registers no post type', $failures, $passes );
remove_all_filters( 'agents_api_enable_default_conversation_store' );
smoke_assert( null, apply_filters( 'wp_agent_conversation_store', null ), 'an unfiltered install registers no store', $failures, $passes );
smoke_assert( null, smoke_resolve( 'bogus' )['store'], 'an unknown backend registers no store', $failures, $passes );
smoke_assert( null, smoke_resolve( true )['store'], 'true registers no store', $failures, $passes );
smoke_assert( null, smoke_resolve( 1 )['store'], 'other truthy values register no store', $failures, $passes );

echo "\n[2] 'posts' selects the CPT store:\n";
foreach ( array( "'posts'" => 'posts' ) as $label => $selection ) {
	$resolved = smoke_resolve( $selection );
	smoke_assert( WP_Agent_Cpt_Conversation_Store::class, is_object( $resolved['store'] ) ? get_class( $resolved['store'] ) : null, "{$label} resolves the CPT store", $failures, $passes );
	smoke_assert( true, $resolved['post_type'], "{$label} registers the post type", $failures, $passes );
}
remove_all_filters( 'agents_api_enable_default_conversation_store' );
add_filter( 'agents_api_enable_default_conversation_store', static fn () => 'posts' );
$members = new WP_Agent_Conversation_Member_Store( $GLOBALS['wpdb'] );
smoke_assert( false, WP_Agent_Conversation_Member_Store::enabled(), 'the member store stays dormant without the table backend', $failures, $passes );
smoke_assert( 'always', $members->resolve( array( array( 'type' => 'session', 'id' => 's1' ) ), 'bot' )[0]['policy']['respond'] ?? null, 'a dormant member store still resolves the 1:1 default', $failures, $passes );
smoke_assert( array(), $GLOBALS['__dbdelta'], 'no schema is installed for false or posts', $failures, $passes );

echo "\n[3] 'table' selects the table store and installs its schema:\n";
$resolved = smoke_resolve( 'table' );
smoke_assert( WP_Agent_Table_Conversation_Store::class, is_object( $resolved['store'] ) ? get_class( $resolved['store'] ) : null, "'table' resolves the table store", $failures, $passes );
smoke_assert( false, $resolved['post_type'], "'table' does not register the post type", $failures, $passes );
smoke_assert( 6, count( $GLOBALS['__dbdelta'] ), 'dbDelta installs the session, message, follow, mention, channel, and participant tables', $failures, $passes );
smoke_assert( true, isset( $GLOBALS['__tables']['wp_agents_api_channels'], $GLOBALS['__tables']['wp_agents_api_channel_participants'] ), 'channel tables use the site prefix', $failures, $passes );
smoke_assert( true, str_contains( (string) ( $GLOBALS['__dbdelta'][0] ?? '' ), 'CREATE TABLE wp_agents_api_sessions (' ), 'schema targets {prefix}agents_api_sessions', $failures, $passes );
smoke_assert( false, (bool) preg_match( '/\b(COMMENT|ENGINE)\b/i', (string) ( $GLOBALS['__dbdelta'][0] ?? '' ) ), 'schema has no COMMENT or ENGINE clauses', $failures, $passes );
smoke_assert( WP_Agent_Table_Conversation_Store::SCHEMA_VERSION, get_option( WP_Agent_Table_Conversation_Store::SCHEMA_VERSION_OPTION ), 'schema version option stored', $failures, $passes );
smoke_resolve( 'table' );
smoke_assert( 6, count( $GLOBALS['__dbdelta'] ), 'schemas are not reinstalled once their versions match', $failures, $passes );
smoke_assert( 'done', get_option( WP_Agent_Table_Conversation_Store::MIGRATION_OPTION ), 'with no session posts left, the automatic migration marks itself done', $failures, $passes );

echo "\n[4] A host store at the default priority still wins:\n";
$host = new class() implements WP_Agent_Conversation_Store {
	public function create_session( WP_Agent_Workspace_Scope $workspace, int $user_id, string $agent_slug = '', array $metadata = array(), string $context = 'chat', string $scope = '', ?string $parent_session_id = null ): string {
		return 'host';
	}
	public function list_sessions( WP_Agent_Workspace_Scope $workspace, int $user_id, array $args = array() ): array {
		return array();
	}
	public function read_messages( string $session_id, int $cursor = 0, int $limit = 50 ): array|\WP_Error|null {
		$session = $this->get_session( $session_id );
		return null === $session ? null : array( 'messages' => array_slice( $session['messages'] ?? array(), $cursor, $limit ), 'next_cursor' => null );
	}

	public function append_messages( string $session_id, array $messages ): bool {
		return false;
	}

	public function get_session( string $session_id, bool $include_messages = true ): ?array {
		return null;
	}
	public function update_session( string $session_id, array $messages, array $metadata = array(), string $provider = '', string $model = '', ?string $provider_response_id = null ): bool {
		return true;
	}
	public function delete_session( string $session_id ): bool {
		return true;
	}
	public function get_recent_pending_session( WP_Agent_Workspace_Scope $workspace, int $user_id, int $seconds = 600, string $context = 'chat', ?int $token_id = null ): ?array {
		return null;
	}
	public function update_title( string $session_id, string $title ): bool {
		return true;
	}
};
add_filter( 'wp_agent_conversation_store', static fn( $store ) => $host );
foreach ( array( "'posts'" => 'posts', "'table'" => 'table' ) as $label => $selection ) {
	smoke_assert( $host, smoke_resolve( $selection )['store'], "host store wins over {$label}", $failures, $passes );
}
$GLOBALS['__hooks']['wp_agent_conversation_store'] = array( 5 => $GLOBALS['__hooks']['wp_agent_conversation_store'][5] );
add_filter( 'wp_agent_conversation_store', static fn( $store ) => $host, 1 );
smoke_assert( $host, smoke_resolve( 'table' )['store'], 'an earlier host store is not replaced by the fallback', $failures, $passes );

echo "\n[4b] A site with agents saves conversations without selecting a store:\n";
function did_action( string $hook ): int {
	return 'init' === $hook ? 1 : 0;
}
class WP_Agents_Registry {
	public static array $agents = array();
	public static function get_instance(): self {
		return new self();
	}
	public function get_all_registered(): array {
		return self::$agents;
	}
}
remove_all_filters( 'agents_api_enable_default_conversation_store' );
$agents = array( 'bot' => (object) array() );
$cases  = array(
	'no agents'                      => array( array(), null, null, null, '' ),
	'agents'                         => array( $agents, null, null, WP_Agent_Table_Conversation_Store::class, 'table' ),
	'agents, turned off'             => array( $agents, false, null, null, '' ),
	'agents, posts selected'         => array( $agents, 'posts', null, WP_Agent_Cpt_Conversation_Store::class, 'posts' ),
	'agents, host store if none set' => array( $agents, null, static fn( $store ) => $store ?? $host, get_class( $host ), '' ),
);
foreach ( $cases as $label => list( $registered, $selection, $host_filter, $class, $backend ) ) {
	WP_Agents_Registry::$agents = $registered;
	remove_all_filters( 'agents_api_enable_default_conversation_store' );
	if ( null !== $selection ) {
		add_filter( 'agents_api_enable_default_conversation_store', static fn() => $selection );
	}
	$GLOBALS['__hooks']['wp_agent_conversation_store'] = $defaults;
	if ( null !== $host_filter ) {
		add_filter( 'wp_agent_conversation_store', $host_filter, 20 );
	}
	$store = apply_filters( 'wp_agent_conversation_store', null );
	smoke_assert( $class, is_object( $store ) ? get_class( $store ) : null, "{$label}: store", $failures, $passes );
	smoke_assert( $backend, AgentsAPI\Core\Database\Chat\agents_api_default_conversation_store_backend(), "{$label}: backend", $failures, $passes );
}
$GLOBALS['__hooks']['wp_agent_conversation_store'] = $defaults;

echo "\n[5] Session posts are not reachable through post capabilities:\n";
smoke_resolve( 'posts' );
$type = $GLOBALS['__post_types'][ WP_Agent_Cpt_Conversation_Store::POST_TYPE ];
foreach ( array( 'read', 'create_posts', 'edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts' ) as $primitive ) {
	smoke_assert( 'do_not_allow', $type['capabilities'][ $primitive ] ?? null, "session post type refuses {$primitive}", $failures, $passes );
}
smoke_assert( WP_Agent_Cpt_Conversation_Store::POST_TYPE, $type['capability_type'], 'session post type has its own capability type', $failures, $passes );
smoke_assert( array( false, false, false ), array( $type['can_export'] ?? null, $type['show_in_rest'], $type['public'] ), 'session post type stays out of exports, REST and public queries', $failures, $passes );

class WP_Post {
	public function __construct( public int $ID, public string $post_type ) {}
}
function get_post( $post = null ) {
	return $post instanceof WP_Post ? $post : ( $GLOBALS['__smoke_posts'][ (int) $post ] ?? null );
}
$GLOBALS['__smoke_posts'] = array(
	1 => new WP_Post( 1, WP_Agent_Cpt_Conversation_Store::POST_TYPE ),
	2 => new WP_Post( 2, 'post' ),
);
// The mapping also applies while the post type is not registered.
foreach ( array( 'posts', 'table', '' ) as $backend ) {
	smoke_resolve( $backend );
	foreach ( array( 'read_post', 'edit_post', 'delete_post', 'publish_post' ) as $meta_cap ) {
		smoke_assert( array( 'do_not_allow' ), apply_filters( 'map_meta_cap', array( 'edit_others_posts' ), $meta_cap, 7, array( 1 ) ), "{$meta_cap} is refused for a session post with backend '{$backend}'", $failures, $passes );
	}
}
smoke_assert( array( 'do_not_allow' ), apply_filters( 'map_meta_cap', array( 'edit_others_posts' ), 'edit_post', 7, array( $GLOBALS['__smoke_posts'][1] ) ), 'a post object is mapped like its ID', $failures, $passes );
smoke_assert( array( 'edit_others_posts' ), apply_filters( 'map_meta_cap', array( 'edit_others_posts' ), 'edit_post', 7, array( 2 ) ), 'other post types keep their capabilities', $failures, $passes );
smoke_assert( array( 'edit_posts' ), apply_filters( 'map_meta_cap', array( 'edit_posts' ), 'edit_posts', 7, array() ), 'primitive capabilities are unchanged', $failures, $passes );

if ( $failures ) {
	echo "\nFAILED: " . count( $failures ) . " default conversation store registration assertions failed.\n";
	exit( 1 );
}

echo "\nAll {$passes} default conversation store registration assertions passed.\n";

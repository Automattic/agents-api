<?php
/**
 * Grant, use and revoke agent access on a site with only Agents API.
 *
 * @package AgentsAPI\Tests
 */

// phpcs:disable -- Standalone smoke harness.
require_once __DIR__ . '/agents-api-smoke-helpers.php';

if ( ! extension_loaded( 'pdo_sqlite' ) ) {
	echo "SKIP default-access-store-smoke: pdo_sqlite is not available.\n";
	return;
}

require_once __DIR__ . '/fixtures/conversation-sqlite.php';

defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
const ALICE = 1; // Site administrator.
const BOB   = 2;
const CAROL = 3;

class WP_User {
	public string $user_email = 'person@example.com';
	public function __construct( public int $ID ) {}
	public function add_cap( string $cap ): void {}
}
class WP_Ability {
	public function __construct( private array $args ) {}
	public function execute( $input = null ) {
		return $this->args['permission_callback']( $input ) ? $this->args['execute_callback']( $input ) : new WP_Error( 'permission_denied', '' );
	}
}
class WP_Role {
	public function has_cap( string $cap ): bool { return 'read' === $cap; }
}
function get_role( string $role ): WP_Role { return new WP_Role(); }
function get_userdata( int $id ): WP_User { return new WP_User( $id ); }
function user_can( $user, string $cap ): bool { return 'read' === $cap || ALICE === ( $user instanceof WP_User ? $user->ID : $user ); }
function current_user_can( string $cap ): bool {
	$user = get_current_user_id();
	return apply_filters( 'user_has_cap', array( $cap => user_can( $user, $cap ) ), array( $cap ), array( $cap, $user ) )[ $cap ];
}
function get_current_user_id(): int { return $GLOBALS['smoke_user'] ?? 0; }
function is_user_member_of_blog( int $id ): bool { return true; }
function site_url( string $path ): string { return "https://example.com/$path"; }
function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
function wp_has_ability( string $name ): bool { return isset( $GLOBALS['smoke_abilities'][ $name ] ); }
function wp_register_ability( string $name, array $args ): void { $GLOBALS['smoke_abilities'][ $name ] = $args; }
function wp_get_ability( string $name ): ?WP_Ability { return wp_has_ability( $name ) ? new WP_Ability( $GLOBALS['smoke_abilities'][ $name ] ) : null; }
function wp_is_serving_rest_request(): bool { return ! defined( 'WP_CLI' ); }
function rest_get_authenticated_app_password() { return null; }
function wp_generate_uuid4(): string { return bin2hex( random_bytes( 16 ) ); }

agents_api_smoke_require_module();

$GLOBALS['wpdb'] = new class() extends wpdb {
	public bool $broken = false;
	public function query( string $sql ): int|false { return $this->broken ? false : parent::query( $sql ); }
	public function get_results( string $sql, string $format ): array {
		if ( ! $this->broken ) {
			return parent::get_results( $sql, $format );
		}
		$this->last_error = 'Server has gone away';
		return array();
	}
};
add_action( 'wp_agents_api_init', static fn () => wp_register_agent( 'helper', array( 'label' => 'Helper' ) ) );
add_filter( 'agents_api_enable_default_conversation_store', static fn () => 'table' );
update_option( AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store::MIGRATION_OPTION, 'done' );
do_action( 'init' );
do_action( 'wp_abilities_api_init' );

$failures = array();
$passes   = 0;
$assert   = static function ( $expected, $actual, string $label ) use ( &$failures, &$passes ): void {
	agents_api_smoke_assert_equals( $expected, $actual, $label, $failures, $passes );
};
$as       = static function ( int $user, string $name, array $input = array() ) {
	$GLOBALS['smoke_user'] = $user;
	$result                = wp_get_ability( "agents/$name" )->execute( $input );
	return $result instanceof WP_Error ? $result->get_error_code() : $result;
};
$can_chat = static fn ( int $user, array $scope = array() ): bool => $as( $user, 'can-access-agent', array( 'agent' => 'helper' ) + $scope )['can_chat'];
$bob      = array( 'agent' => 'helper', 'user_id' => BOB );
$carol    = array( 'agent' => 'helper', 'user_id' => CAROL );
$table    = static fn () => $GLOBALS['wpdb']->get_var( "SHOW TABLES LIKE 'wp_agents_api_access_grants'" );

// Grant, revoke and list, which must all be refused.
$refused = array_fill( 0, 3, 'permission_denied' );
$manage  = static fn ( int $user ): array => array( $as( $user, 'grant-agent-access', $bob ), $as( $user, 'revoke-agent-access', $bob ), $as( $user, 'list-agent-users', $bob ) );
// Run as a principal the host resolved for the request.
$through = static function ( AgentsAPI\AI\WP_Agent_Execution_Principal $principal, callable $callback ) {
	add_filter( 'agents_api_execution_principal', $resolve = static fn () => $principal );
	try {
		return $callback();
	} finally {
		remove_filter( 'agents_api_execution_principal', $resolve );
	}
};

$assert( array( false, $refused, $refused ), array( $can_chat( BOB ), $manage( BOB ), $manage( 0 ) ), 'an empty store allows a subscriber and a visitor nothing' );
foreach ( array( 'agent_token' => 'an agent token', 'runtime' => 'a runtime', 'system' => 'a system run' ) as $source => $who ) {
	$principal = new AgentsAPI\AI\WP_Agent_Execution_Principal( ALICE, 'helper', $source, 'rest', 'agent_token' === $source ? 7 : null );
	$assert( $refused, $through( $principal, static fn () => $manage( ALICE ) ), "$who acting for an administrator is refused" );
}
$session = static fn ( array $caps ) => AgentsAPI\AI\WP_Agent_Execution_Principal::user_session( ALICE, '__wordpress_user__', 'rest', array(), null, null, new WP_Agent_Capability_Ceiling( ALICE, $caps ) );
$assert( $refused, $through( $session( array( 'read' ) ), static fn () => $manage( ALICE ) ), "and so is an administrator whose principal's ceiling leaves out manage_options" );

$GLOBALS['smoke_user'] = ALICE;
$chat                  = AgentsAPI\AI\WP_Agent_Execution_Principal::user_session( ALICE, 'helper', 'chat' );
foreach ( array( 'grant-agent-access', 'revoke-agent-access', 'list-agent-users' ) as $name ) {
	$call   = static function () use ( $name, $bob, $chat ) {
		$result = AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher::dispatch_for_model( "agents/$name", $bob, 'tool_executor', 'helper', $chat );
		return is_wp_error( $result ) ? $result->get_error_code() : $result;
	};
	$assert( array( 'permission_denied', 'permission_denied' ), array( $call(), $through( $chat, $call ) ), "a model's $name call in an administrator's chat is refused" );
}
$deny = static fn (): bool => false;
add_filter( 'agents_access_permission', $deny );
$assert( $refused, $manage( ALICE ), 'the agents_access_permission filter can refuse an administrator' );
remove_filter( 'agents_access_permission', $deny );
$assert( array( 'users' => array() ), $through( $session( array( 'manage_options' ) ), static fn () => $as( ALICE, 'list-agent-users', $bob ) ), 'a ceiling with manage_options lets an administrator list' );
$assert( null, $table(), 'and none of this creates a table' );

$store   = WP_Agent_Access::get_store();
$granted = $as( ALICE, 'grant-agent-access', $bob )['grant'];
$assert( array( 'viewer', ALICE, true ), array( $granted['role'], $granted['granted_by_user_id'], null !== $granted['granted_at'] ), 'a site administrator without a grant gives Bob access, and the grant says who and when' );
$as( ALICE, 'grant-agent-access', $bob + array( 'role' => 'operator' ) );
$assert( array( BOB => 'operator' ), array_column( $as( ALICE, 'list-agent-users', $bob )['users'], 'role', 'user_id' ), 'granting again updates the role, and the administrator lists it' );
$access = $as( ALICE, 'can-access-agent', array( 'agent' => 'helper' ) );
$assert( array( false, true ), array( $access['allowed'], $access['can_chat'] ), 'can-access-agent still reports the role check alone in allowed' );
$assert( array( true, false, false ), array( $can_chat( BOB ), $can_chat( BOB, array( 'workspace_id' => 'site:2' ) ), $can_chat( CAROL ) ), 'Bob can chat outside a workspace, and Carol cannot' );
$assert( 'permission_denied', $as( BOB, 'grant-agent-access', $carol ), 'Bob cannot pass access on' );

$GLOBALS['wpdb']->broken = true;
$assert( false, $can_chat( BOB ), 'a database error means no access' );
$assert( array_fill( 0, 3, 'agents_access_store_failed' ), array( $as( ALICE, 'grant-agent-access', $carol ), $as( ALICE, 'revoke-agent-access', $bob ), $as( ALICE, 'list-agent-users', $bob ) ), 'and a failed change is reported' );
$GLOBALS['wpdb']->broken = false;

$assert( array( 'revoked' => true ), $as( ALICE, 'revoke-agent-access', $bob ), 'the administrator revokes it' );
$assert( false, $can_chat( BOB ), 'and Bob cannot chat' );

$channel = $as( ALICE, 'create-channel', array( 'name' => 'team', 'agent' => 'helper' ) )['channel']['id'];
$offer   = array( 'channel_id' => $channel, 'agents' => array( 'helper' ) );
$assert( $offer, $as( CAROL, 'accept-invite', array( 'token' => $as( ALICE, 'create-invite', $offer )['token'] ) ), 'Carol accepts an invite naming the agent' );
$assert( true, $can_chat( CAROL ), 'and can chat with it' );

add_filter( 'agents_api_can_create_channel', static fn (): bool => true );
foreach ( array( 'deleted_user', 'remove_user_from_blog' ) as $hook ) {
	$as( ALICE, 'grant-agent-access', $carol + array( 'role' => 'operator', 'workspace_id' => null ) );
	$store->grant_access( new WP_Agent_Access_Grant( 'helper', CAROL, 'operator', 'site:2' ) );
	$as( ALICE, 'update-member', array( 'scope' => array( 'type' => 'channel', 'id' => $channel ), 'member' => 'user:' . CAROL, 'operation' => 'set' ) );
	$as( ALICE, 'update-member', array( 'scope' => array( 'type' => 'channel', 'id' => $channel ), 'member' => 'user:' . BOB, 'operation' => 'set' ) );
	$own      = $as( CAROL, 'create-channel', array( 'name' => 'own' ) )['channel']['id'];
	$channels = static fn ( int $user ): array => array_column( $as( $user, 'list-channels' )['channels'], 'id' );
	$add_self = array( 'scope' => array( 'type' => 'channel', 'id' => $own ), 'member' => 'user:' . CAROL, 'operation' => 'set' );
	$before   = array( count( $channels( CAROL ) ), $as( CAROL, 'update-member', $add_self ) );
	do_action( $hook, CAROL );
	$assert( array( array( 2, array( 'success' => true ) ), array(), 'permission_denied', array( $channel ) ), array( $before, $channels( CAROL ), $as( CAROL, 'update-member', $add_self ), $channels( BOB ) ), "$hook takes away the person's channels, including managing one they created, and nobody else's" );
	$assert( array( false, false, true ), array( $can_chat( CAROL ), $can_chat( CAROL, array( 'workspace_id' => 'site:2' ) ), is_array( $as( ALICE, 'list-agent-users', $bob ) ) ), "$hook removes only that person's grants" );
}

$store->grant_access( new WP_Agent_Access_Grant( 'helper', 0, 'operator', null, null, null, null, array(), 'audience:public' ) );
$assert( true, $can_chat( 0 ), 'an audience grant lets a visitor chat' );
$assert( array( true, false ), array( $store->revoke_audience_access( 'helper', 'audience:public' ), $can_chat( 0 ) ), 'until it is revoked' );

define( 'WP_CLI', true );
$assert( array( true, true, true, 'permission_denied' ), array( $as( ALICE, 'grant-agent-access', $bob )['granted'], is_array( $as( ALICE, 'list-agent-users', $bob ) ), $as( ALICE, 'revoke-agent-access', $bob )['revoked'], $as( BOB, 'list-agent-users', $bob ) ), 'an administrator manages access with WP-CLI, and a subscriber cannot' );

add_filter( 'agents_api_enable_default_store', $off = static fn ( bool $enabled, string $name ): bool => 'access' !== $name && $enabled );
$assert( null, WP_Agent_Access::get_store(), 'a site can turn the default off' );
remove_filter( 'agents_api_enable_default_store', $off );
$host = new WP_Agent_Table_Access_Store();
add_filter( 'wp_agent_access_store', static fn ( $found ) => $found instanceof WP_Agent_Access_Store ? $found : $host );
$assert( $host, apply_filters( 'wp_agent_access_store', null ), 'a host store wins even when it defers to an existing one' );

agents_api_smoke_finish( 'default-access-store', $failures, $passes );

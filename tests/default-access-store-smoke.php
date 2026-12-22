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
class WP_Role {
	public function has_cap( string $cap ): bool { return 'read' === $cap; }
}
function get_role( string $role ): WP_Role { return new WP_Role(); }
function get_userdata( int $id ): WP_User { return new WP_User( $id ); }
function user_can( $user, string $cap ): bool { return 'read' === $cap || ALICE === ( $user instanceof WP_User ? $user->ID : $user ); }
function current_user_can( string $cap ): bool { return user_can( get_current_user_id(), $cap ); }
function get_current_user_id(): int { return $GLOBALS['smoke_user'] ?? 0; }
function is_user_member_of_blog( int $id ): bool { return true; }
function site_url( string $path ): string { return "https://example.com/$path"; }
function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
function wp_has_ability( string $name ): bool { return isset( $GLOBALS['smoke_abilities'][ $name ] ); }
function wp_register_ability( string $name, array $args ): void { $GLOBALS['smoke_abilities'][ $name ] = $args; }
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
	$ability               = $GLOBALS['smoke_abilities'][ "agents/$name" ];
	$result                = $ability['permission_callback']( $input ) ? $ability['execute_callback']( $input ) : new WP_Error( 'permission_denied', '' );
	return $result instanceof WP_Error ? $result->get_error_code() : $result;
};
$can_chat = static fn ( int $user, array $scope = array() ): bool => $as( $user, 'can-access-agent', array( 'agent' => 'helper' ) + $scope )['can_chat'];
$bob      = array( 'agent' => 'helper', 'user_id' => BOB );
$carol    = array( 'agent' => 'helper', 'user_id' => CAROL );
$table    = static fn () => $GLOBALS['wpdb']->get_var( "SHOW TABLES LIKE 'wp_agents_api_access_grants'" );

$assert( array( false, 'permission_denied', 'permission_denied' ), array( $can_chat( BOB ), $as( BOB, 'grant-agent-access', $bob ), $as( ALICE, 'grant-agent-access', $bob ) ), 'an empty store allows nobody new' );
$assert( null, $table(), 'and creates no table' );

$store = WP_Agent_Access::get_store();
$store->grant_access( new WP_Agent_Access_Grant( 'helper', ALICE, 'admin' ) );
$granted = $as( ALICE, 'grant-agent-access', $bob )['grant'];
$assert( array( 'viewer', ALICE, true ), array( $granted['role'], $granted['granted_by_user_id'], null !== $granted['granted_at'] ), 'an agent admin grants Bob access, and the grant says who and when' );
$as( ALICE, 'grant-agent-access', $bob + array( 'role' => 'operator' ) );
$assert( array( 'admin', 'operator' ), array_column( $as( ALICE, 'list-agent-users', $bob )['users'], 'role' ), 'granting again updates the role' );
$assert( array( true, false, false ), array( $can_chat( BOB ), $can_chat( BOB, array( 'workspace_id' => 'site:2' ) ), $can_chat( CAROL ) ), 'Bob can chat outside a workspace, and Carol cannot' );
$assert( 'permission_denied', $as( BOB, 'grant-agent-access', $carol ), 'Bob cannot pass access on' );

$GLOBALS['wpdb']->broken = true;
$assert( false, $can_chat( BOB ), 'a database error means no access' );
$GLOBALS['wpdb']->broken = false;
$allow = static fn (): bool => true;
add_filter( 'agents_access_permission', $allow );
$GLOBALS['wpdb']->broken = true;
$assert( array_fill( 0, 3, 'agents_access_store_failed' ), array( $as( ALICE, 'grant-agent-access', $carol ), $as( ALICE, 'revoke-agent-access', $bob ), $as( ALICE, 'list-agent-users', $bob ) ), 'and a failed change is reported' );
$GLOBALS['wpdb']->broken = false;
remove_filter( 'agents_access_permission', $allow );

$assert( array( 'revoked' => true ), $as( ALICE, 'revoke-agent-access', $bob ), 'the admin revokes it' );
$assert( false, $can_chat( BOB ), 'and Bob cannot chat' );

$channel = $as( ALICE, 'create-channel', array( 'name' => 'team', 'agent' => 'helper' ) )['channel']['id'];
$offer   = array( 'channel_id' => $channel, 'agents' => array( 'helper' ) );
$assert( $offer, $as( CAROL, 'accept-invite', array( 'token' => $as( ALICE, 'create-invite', $offer )['token'] ) ), 'Carol accepts an invite naming the agent' );
$assert( true, $can_chat( CAROL ), 'and can chat with it' );

foreach ( array( 'deleted_user', 'remove_user_from_blog' ) as $hook ) {
	$as( ALICE, 'grant-agent-access', $carol + array( 'role' => 'operator', 'workspace_id' => null ) );
	$store->grant_access( new WP_Agent_Access_Grant( 'helper', CAROL, 'operator', 'site:2' ) );
	do_action( $hook, CAROL );
	$assert( array( false, false, true ), array( $can_chat( CAROL ), $can_chat( CAROL, array( 'workspace_id' => 'site:2' ) ), is_array( $as( ALICE, 'list-agent-users', $bob ) ) ), "$hook removes only that person's grants" );
}

$store->grant_access( new WP_Agent_Access_Grant( 'helper', 0, 'operator', null, null, null, null, array(), 'audience:public' ) );
$assert( true, $can_chat( 0 ), 'an audience grant lets a visitor chat' );
$assert( array( true, false ), array( $store->revoke_audience_access( 'helper', 'audience:public' ), $can_chat( 0 ) ), 'until it is revoked' );

add_filter( 'agents_api_enable_default_store', $off = static fn ( bool $enabled, string $name ): bool => 'access' !== $name && $enabled );
$assert( null, WP_Agent_Access::get_store(), 'a site can turn the default off' );
remove_filter( 'agents_api_enable_default_store', $off );
$host = new WP_Agent_Table_Access_Store();
add_filter( 'wp_agent_access_store', static fn ( $found ) => $found instanceof WP_Agent_Access_Store ? $found : $host );
$assert( $host, apply_filters( 'wp_agent_access_store', null ), 'a host store wins even when it defers to an existing one' );

agents_api_smoke_finish( 'default-access-store', $failures, $passes );

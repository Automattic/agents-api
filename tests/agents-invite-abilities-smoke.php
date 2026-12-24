<?php
/**
 * Invite people to a channel and its agents through the registered abilities.
 *
 * @package AgentsAPI\Tests
 */

// phpcs:disable -- Standalone smoke harness.
require_once __DIR__ . '/agents-api-smoke-helpers.php';

if ( ! extension_loaded( 'pdo_sqlite' ) ) {
	echo "SKIP agents-invite-abilities-smoke: pdo_sqlite is not available.\n";
	return;
}

require_once __DIR__ . '/fixtures/conversation-sqlite.php';

defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
const ALICE = 1; // Administrator.
const BOB   = 2; // Author.
const CAROL = 3; // Subscriber.
const DAVE  = 4; // Has an account, but no role on this site.
const ERIN  = 5; // Administrator until demoted.
const FRANK = 6; // Customer: subscriber who was never added to the team.
$GLOBALS['smoke_user']  = 0;
$GLOBALS['smoke_roles'] = array( ALICE => 'administrator', BOB => 'author', CAROL => 'subscriber', DAVE => '', ERIN => 'administrator', FRANK => 'subscriber' );
$GLOBALS['smoke_added'] = array();
$GLOBALS['smoke_caps']  = array(
	'administrator' => array( 'read', 'edit_posts', 'manage_options', 'promote_users' ),
	'author'        => array( 'read', 'edit_posts' ),
	'subscriber'    => array( 'read' ),
);

class WP_Role {
	public function __construct( private string $name ) {}
	public function has_cap( string $cap ): bool { return in_array( $cap, $GLOBALS['smoke_caps'][ $this->name ], true ); }
}
class WP_User {
	public string $user_email;
	public array $allcaps;
	public function __construct( public int $ID ) {
		$this->user_email = "user$ID@example.com";
		$this->allcaps    = $GLOBALS['smoke_added'][ $ID ] ?? array();
	}
	public function remove_cap( string $cap ): void { unset( $GLOBALS['smoke_added'][ $this->ID ][ $cap ] ); }
	public function add_cap( string $cap ): void { $GLOBALS['smoke_added'][ $this->ID ][ $cap ] = true; }
	public function set_role( string $role ): void { $GLOBALS['smoke_roles'][ $this->ID ] = $role; }
}
function get_role( string $role ): ?WP_Role { return isset( $GLOBALS['smoke_caps'][ $role ] ) ? new WP_Role( $role ) : null; }
function get_userdata( int $id ) { return isset( $GLOBALS['smoke_roles'][ $id ] ) ? new WP_User( $id ) : false; }
function user_can( $user, string $cap ): bool {
	$role = $GLOBALS['smoke_roles'][ $user instanceof WP_User ? $user->ID : $user ] ?? '';
	$caps = array_fill_keys( $GLOBALS['smoke_caps'][ $role ] ?? array(), true ) + ( $GLOBALS['smoke_added'][ $user instanceof WP_User ? $user->ID : $user ] ?? array() );
	return apply_filters( 'user_has_cap', $caps )[ $cap ] ?? false;
}
function current_user_can( string $cap ): bool { return user_can( get_current_user_id(), $cap ); }
function get_current_user_id(): int { return $GLOBALS['smoke_user']; }
function is_user_member_of_blog( int $id ): bool { return true; }
function site_url( string $path ): string { return "https://example.com/$path"; }
function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
function get_users( array $args ): array { return array_map( static fn ( $id ) => new WP_User( $id ), array_keys( array_filter( $GLOBALS['smoke_added'], static fn ( $caps ) => isset( $caps[ $args['capability'] ] ) ) ) ); }
function wp_is_serving_rest_request(): bool { return true; }
function rest_get_authenticated_app_password() { return null; }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function is_multisite(): bool { return false; }
function is_email( string $email ) { return str_contains( $email, '@' ) ? $email : false; }
function wp_has_ability( string $name ): bool { return isset( $GLOBALS['smoke_abilities'][ $name ] ); }
function wp_register_ability( string $name, array $args ): void { $GLOBALS['smoke_abilities'][ $name ] = $args; }
function wp_generate_uuid4(): string { return bin2hex( random_bytes( 16 ) ); }
function sanitize_key( string $key ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $key ) ); }

agents_api_smoke_require_module();

use AgentsAPI\AI\WP_Agent_Execution_Principal;

$grants = new class() implements WP_Agent_Access_Store {
	public array $grants = array();
	public function grant_access( WP_Agent_Access_Grant $grant ): WP_Agent_Access_Grant { return $this->grants[ $grant->agent_id . $grant->user_id ] = $grant; }
	public function revoke_access( string $agent_id, int $user_id, ?string $workspace_id = null ): bool { unset( $this->grants[ $agent_id . $user_id ] ); return true; }
	public function get_access( string $agent_id, int $user_id, ?string $workspace_id = null ): ?WP_Agent_Access_Grant { return $this->grants[ $agent_id . $user_id ] ?? null; }
	public function get_agent_ids_for_user( int $user_id, ?string $minimum_role = null, ?string $workspace_id = null ): array { return array(); }
	public function get_users_for_agent( string $agent_id, ?string $workspace_id = null ): array { return array(); }
};
add_filter( 'wp_agent_access_store', static fn () => $grants );
$GLOBALS['wpdb'] = new wpdb();
add_action( 'wp_agents_api_init', static function (): void {
	wp_register_agent( 'helper', array( 'label' => 'Helper' ) );
	wp_register_agent( 'other', array( 'label' => 'Other' ) );
	wp_register_agent( 'greeter', array( 'label' => 'Greeter', 'human_facing' => true ) );
} );
add_filter( 'agents_api_enable_default_conversation_store', static fn () => 'table' );
update_option( AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store::MIGRATION_OPTION, 'done' );
do_action( 'init' );
do_action( 'wp_abilities_api_init' );

$as = static function ( int $user, string $name, array $input = array() ) {
	$GLOBALS['smoke_user'] = $user;
	$ability               = $GLOBALS['smoke_abilities'][ "agents/$name" ];
	$result                = $ability['permission_callback']( $input ) ? $ability['execute_callback']( $input ) : new WP_Error( 'permission_denied', '' );
	return $result instanceof WP_Error ? $result->get_error_code() : $result;
};
$failures = array();
$passes   = 0;
$assert   = static function ( $expected, $actual, string $label ) use ( &$failures, &$passes ): void {
	agents_api_smoke_assert_equals( $expected, $actual, $label, $failures, $passes );
};
$channels = static fn ( int $user ): array => array_column( $as( $user, 'list-channels' )['channels'], 'id' );
$create   = static fn ( int $user, string $name ): int => $as( $user, 'create-channel', array( 'name' => $name, 'agent' => 'helper' ) )['channel']['id'];
$team     = $create( ALICE, 'team' );
$private  = $create( ALICE, 'private' );
$open     = $as( ALICE, 'create-channel', array( 'name' => 'everyone', 'visibility' => 'site' ) )['channel']['id'];
$assert( array( array( $open ), array() ), array( $channels( BOB ), $channels( FRANK ) ), 'an open channel is for the team, not every account' );
$offer    = array( 'channel_id' => $team, 'agents' => array( 'helper' ) );

foreach ( array(
	'someone who does not manage the channel' => array( BOB, array( 'agents' => array() ), 'agents_invite_forbidden' ),
	'an agent'                                => array( ALICE, array( 'principal' => WP_Agent_Execution_Principal::agent_token( ALICE, 'helper', 7 ) ), 'permission_denied' ),
	'a visitor'                               => array( 0, array(), 'permission_denied' ),
	'an unknown agent'                        => array( ALICE, array( 'agents' => array( 'nope' ) ), 'agents_invite_unknown_agent' ),
	'a role that manages the site'            => array( ALICE, array( 'role' => 'administrator' ), 'agents_invite_invalid_role' ),
) as $label => list( $user, $input, $error ) ) {
	$assert( $error, $as( $user, 'create-invite', $input + $offer ), "refused: $label" );
}

$token = $as( ALICE, 'create-invite', $offer )['token'];
$assert( false, str_contains( implode( $GLOBALS['wpdb']->writes ), $token ), 'the token is never stored' );
$assert( 1, count( $as( ALICE, 'list-invites', $offer )['invites'] ), 'a pending invite is listed' );
$assert( array(), $channels( CAROL ), 'Carol sees no channel before accepting' );
$assert( $offer, $as( CAROL, 'accept-invite', array( 'token' => $token ) ), 'Carol accepts' );
$assert( array( $open, $team ), $channels( CAROL ), 'she sees the invited channel and the open one' );
$assert( array( 'helper' . CAROL ), array_keys( $grants->grants ), 'she has access to the invited agent only' );
$assert( 'operator', $grants->grants[ 'helper' . CAROL ]->role, 'her access is enough to chat' );
$assert( 1, count( $as( ALICE, 'list-invites', $offer )['invites'] ), 'a used link is still listed' );
$assert( $offer, $as( CAROL, 'accept-invite', array( 'token' => $token ) ), 'accepting twice succeeds for the same person' );
$assert( $offer, $as( BOB, 'accept-invite', array( 'token' => $token ) ), 'the link works for more than one person' );
$as( ALICE, 'update-member', array( 'scope' => array( 'type' => 'channel', 'id' => (string) $team ), 'operation' => 'remove', 'member' => 'user:' . CAROL ) );
$assert( 'agents_invite_invalid', $as( CAROL, 'accept-invite', array( 'token' => $token ) ), 'a used link does not restore removed access' );
$assert( 'agents_invite_role_needs_email', $as( ALICE, 'create-invite', $offer + array( 'role' => 'author' ) ), 'a link adds only subscribers' );
$emailed = $as( ALICE, 'create-invite', $offer + array( 'email' => 'user4@example.com', 'role' => 'author' ) );
$assert( array( 'author', $offer ), array( $emailed['invite']['role'], $as( DAVE, 'accept-invite', array( 'token' => $emailed['token'] ) ) ), 'an email invite can carry another role' );
$assert( 'agents_invite_invalid', $as( BOB, 'accept-invite', array( 'token' => $emailed['token'] ) ), 'and works once' );
$GLOBALS['smoke_roles'][ DAVE ] = '';

$accept = static fn ( int $user, array $created ) => $as( $user, 'accept-invite', array( 'token' => $created['token'] ) );
$assert( 'agents_invite_wrong_account', $accept( BOB, $as( ALICE, 'create-invite', $offer + array( 'email' => 'user3@example.com' ) ) ), 'an invite for one address refuses another' );
$cancelled = $as( ALICE, 'create-invite', $offer );
$assert( 'agents_invite_forbidden', $as( BOB, 'cancel-invite', $cancelled['invite'] ), 'only a channel manager cancels' );
$as( ALICE, 'cancel-invite', $cancelled['invite'] );
$assert( 'agents_invite_invalid', $accept( BOB, $cancelled ), 'a cancelled invite fails' );
$expired = $as( ALICE, 'create-invite', $offer );
$GLOBALS['wpdb']->query( "UPDATE wp_agents_api_channel_invites SET expires_gmt = '2020-01-01 00:00:00' WHERE id = {$expired['invite']['id']}" );
$assert( 'agents_invite_invalid', $accept( BOB, $expired ), 'an expired invite fails' );

$erins = array( 'channel_id' => $create( ERIN, 'erin' ) ) + $offer;
$sent  = $as( ERIN, 'create-invite', $erins );
$GLOBALS['smoke_roles'][ ERIN ] = 'author';
$assert( 'agents_invite_invalid', $accept( BOB, $sent ), 'an invite fails once its sender lost the right to send it' );
$assert( 'agents_invite_forbidden', $as( ERIN, 'create-invite', $erins ), 'a channel creator cannot offer an agent they do not manage' );
$channel_only = $as( ERIN, 'create-invite', array( 'agents' => array() ) + $erins );
$assert( 'agents_invite_needs_site_account', $accept( DAVE, $channel_only ), 'only someone who can add people brings in a new person' );
$accept( FRANK, $channel_only );
$assert( array( $erins['channel_id'] ), $channels( FRANK ), 'and only they put someone on the team' );

$grants->grant_access( WP_Agent_Access_Grant::from_array( array( 'agent_id' => 'helper', 'user_id' => BOB, 'role' => 'admin' ) ) );
$accept( BOB, $as( ALICE, 'create-invite', $offer ) );
$assert( array( 'author', 'admin' ), array( $GLOBALS['smoke_roles'][ BOB ], $grants->grants[ 'helper' . BOB ]->role ), 'existing access is never lowered' );
$accept( DAVE, $as( ALICE, 'create-invite', $offer ) );
$assert( array( 'subscriber', array( $open, $team ) ), array( $GLOBALS['smoke_roles'][ DAVE ], $channels( DAVE ) ), 'someone new to the site joins as a subscriber' );

$can      = static fn ( int $user, string $agent, string $role = 'operator' ): bool => $as( $user, 'can-access-agent', array( 'agent' => $agent, 'minimum_role' => $role ) )['allowed'];
$everyone = array( 'agents' => array( '*' ) ) + $offer;
ksort( $everyone );
$everyone = array_reverse( $everyone );
$assert( 'agents_invite_forbidden', $as( ERIN, 'create-invite', array( 'channel_id' => $erins['channel_id'] ) + $everyone ), 'only a site administrator offers all agents' );
$assert( false, $can( DAVE, 'greeter' ), 'an invite to one agent gives no access to another' );
$assert( $everyone, $accept( DAVE, $as( ALICE, 'create-invite', $everyone ) ), 'Dave accepts an invite to all agents' );
$assert( array( true, false, false ), array( $can( DAVE, 'greeter' ), $can( DAVE, 'greeter', 'admin' ), $can( DAVE, 'other' ) ), 'he can chat with agents meant for people, and manages none' );
$assert( array( DAVE ), array_column( $as( ALICE, 'list-agent-users', array( 'agent' => '*' ) )['users'], 'user_id' ), 'administrators see who has all agents' );
$all = array( 'agent' => '*', 'user_id' => DAVE, 'role' => 'operator' );
$assert( 'permission_denied', $as( DAVE, 'grant-agent-access', array( 'user_id' => FRANK ) + $all ), 'having all agents does not let him give them away' );
$assert( array( true, false ), array( $as( ALICE, 'revoke-agent-access', $all )['revoked'], $can( DAVE, 'greeter' ) ), 'an administrator takes it away' );
$as( ALICE, 'grant-agent-access', $all );
$assert( true, $can( DAVE, 'greeter' ), 'and gives it back' );

// A host sends its own invites, and says when the person has joined the site.
$GLOBALS['smoke_roles'][7] = 'subscriber';
$hosted   = array( 'email' => 'User7@example.com', 'send_email' => true ) + $offer;
$delivery = true;
$withdrawn = array();
add_filter( 'agents_api_deliver_invite', static function () use ( &$delivery ) { return $delivery; } );
add_action( 'agents_api_invite_cancelled', static function ( array $invite ) use ( &$withdrawn ): void { $withdrawn[] = $invite['email']; } );
$join = static fn (): int => AgentsAPI\Core\Database\Chat\agents_accept_invites_by_email( new WP_User( 7 ) );
$sent = $as( ALICE, 'create-invite', $hosted );
$assert( array( true, '' ), array( $sent['email_sent'], $sent['url'] ), 'the host sends the invite in place of this site' );
$as( ALICE, 'cancel-invite', $sent['invite'] );
$assert( array( array( 'User7@example.com' ), 0, array() ), array( $withdrawn, $join(), $channels( 7 ) ), 'the host hears of a cancelled invite, which gives nothing' );
$as( ALICE, 'create-invite', $hosted );
$assert( array( 1, array( $open, $team ), true ), array( $join(), $channels( 7 ), isset( $grants->grants['helper7'] ) ), 'joining the site brings the invited channel and agent' );
$as( ALICE, 'update-member', array( 'scope' => array( 'type' => 'channel', 'id' => (string) $team ), 'operation' => 'remove', 'member' => 'user:7' ) );
$assert( array( 0, array( $open ) ), array( $join(), $channels( 7 ) ), 'joining again restores nothing' );
$open_invites = static fn (): int => count( $as( ALICE, 'list-invites', $offer )['invites'] );
$before       = $open_invites();
$delivery     = new WP_Error( 'host_refused', '' );
$assert( array( 'host_refused', $before ), array( $as( ALICE, 'create-invite', $hosted ), $open_invites() ), 'an invite the host cannot send is withdrawn' );

agents_api_smoke_finish( 'agents-invite-abilities', $failures, $passes );

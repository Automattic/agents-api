<?php
/**
 * Approve, reject and refuse actions through the abilities, with only Agents API active.
 *
 * @package AgentsAPI\Tests
 */

// phpcs:disable -- Standalone smoke harness.
require_once __DIR__ . '/agents-api-smoke-helpers.php';

if ( ! extension_loaded( 'pdo_sqlite' ) ) {
	echo "SKIP default-approvals-smoke: pdo_sqlite is not available.\n";
	return;
}

require_once __DIR__ . '/fixtures/conversation-sqlite.php';

const ADMIN = 1;
const ALICE = 2; // Raises the actions.
const BOB   = 3;
$GLOBALS['smoke_user'] = 0;
class WP_Filter_Sentinel {}
/** The parts of core's execute() that matter here, in the same order. */
class WP_Ability {
	public function __construct( private string $name, private array $args ) {}
	public function normalize_input( $input ) { return $input; }
	public function validate_input( $input ) { return true; }
	public function check_permissions( $input ) { return ( $this->args['permission_callback'] )( $input ); }
	public function execute( $input = null ) {
		$sentinel = new WP_Filter_Sentinel();
		$pre      = apply_filters( 'wp_pre_execute_ability', $sentinel, $this->name, $input, $this );
		if ( $pre !== $sentinel ) {
			return $pre;
		}
		return true === $this->check_permissions( $input ) ? ( $this->args['execute_callback'] )( $input ) : new WP_Error( 'ability_invalid_permissions', '' );
	}
}
function get_current_user_id(): int { return $GLOBALS['smoke_user']; }
function current_user_can( string $cap ): bool { return ADMIN === $GLOBALS['smoke_user']; }
function wp_has_ability( string $name ): bool { return isset( $GLOBALS['smoke_abilities'][ $name ] ); }
function wp_get_ability( string $name ): ?WP_Ability { return $GLOBALS['smoke_abilities'][ $name ] ?? null; }
function wp_register_ability( string $name, array $args ): void { $GLOBALS['smoke_abilities'][ $name ] = new WP_Ability( $name, $args ); }
function wp_is_serving_rest_request(): bool { return true; }
function rest_get_authenticated_app_password() { return null; }
$GLOBALS['wp_rest_auth_cookie'] = true;

agents_api_smoke_require_module();

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Lifecycle_Bridge;
use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Handler;
use AgentsAPI\AI\WP_Agent_Execution_Principal;

$GLOBALS['wpdb'] = new wpdb();
WP_Agent_Ability_Lifecycle_Bridge::register();
do_action( 'wp_abilities_api_init' );

$published = array();
$during    = null;
wp_register_ability( 'demo/publish', array(
	'permission_callback' => static fn(): bool => BOB !== get_current_user_id(),
	'execute_callback'    => static function ( array $input ) use ( &$published, &$during ) {
		$published[] = $input['post'];
		if ( $during ) {
			$during( $input );
		}
		return 'broken' === $input['post'] ? new WP_Error( 'disk_full', 'Disk full.' ) : array( 'published' => $input['post'] );
	},
) );
$decide = array( 'summary' => 'Publish a post', 'preview' => 'A post', 'created_at' => gmdate( 'c' ) );
$kind   = 'publish';
$expiry = null;
add_filter( 'agents_api_ability_pre_execute_decision', static function ( $decision, $name, $input ) use ( $decide, &$kind, &$expiry ) {
	return 'demo/publish' === $name ? $decide + array( 'action_id' => 'publish-' . $input['post'], 'kind' => $kind, 'expires_at' => $expiry ) : $decision;
}, 10, 3 );

$as = static function ( int $user, string $name, array $input = array() ) {
	$GLOBALS['smoke_user'] = $user;
	$result                = wp_get_ability( $name )->execute( $input );
	return $result instanceof WP_Error ? $result->get_error_code() : $result;
};
$raise  = static fn( string $post ) => $as( ALICE, 'demo/publish', array( 'post' => $post ) );
$answer = static fn( int $user, string $id, string $decision = 'accepted' ) => $as( $user, 'agents/resolve-pending-action', array( 'action_id' => $id, 'decision' => $decision ) );
$get    = static fn( string $id, int $user = ADMIN ) => $as( $user, 'agents/get-pending-action', array( 'action_id' => $id, 'include_resolved' => true ) )['action'];
$ids    = static fn( int $user, array $filters = array() ): array => array_column( $as( $user, 'agents/list-pending-actions', array( 'filters' => $filters ) )['actions'], 'action_id' );
$failures = array();
$passes   = 0;
$assert   = static function ( $expected, $actual, string $label ) use ( &$failures, &$passes ): void {
	agents_api_smoke_assert_equals( $expected, $actual, $label, $failures, $passes );
};

$assert( array( array(), null ), array( $ids( ADMIN ), $get( 'none' ) ), 'reads are empty before anything is saved' );
$assert( null, $GLOBALS['wpdb']->get_var( "SHOW TABLES LIKE 'wp_agents_api_pending_actions'" ), 'and create no table' );

$raised = $raise( 'one' );
$assert( array( 'approval_required', 'user:' . ALICE ), array( $raised['type'], $raised['payload']['creator'] ), 'a gated call waits for approval' );
$assert( array(), $published, 'and does not run' );
$assert( array( array( 'publish-one' ), array( 'publish-one' ), array() ), array( $ids( ADMIN ), $ids( ALICE ), $ids( BOB ) ), 'the person it was raised for and a manager see it' );
$assert( null, $get( 'publish-one', BOB ), 'someone else cannot read it' );
$assert( 'agents_pending_action_not_found', $answer( BOB, 'publish-one' ), 'or decide it' );
$assert( 'ability_invalid_permissions', $answer( 0, 'publish-one' ), 'nor can a visitor' );

$principal = null;
add_filter( 'agents_api_execution_principal', static function ( $resolved ) use ( &$principal ) { return $principal ?? $resolved; } );
$principal = WP_Agent_Execution_Principal::agent_token( ADMIN, 'helper', 7 );
$assert( 'agents_pending_action_not_found', $answer( ADMIN, 'publish-one' ), 'an agent acting for a manager cannot decide' );
$principal = null;

$second = null;
$during = static function () use ( &$second, &$during, $answer ): void {
	$during = null;
	$second = array( $answer( ADMIN, 'publish-one' ), wp_get_ability( 'demo/publish' )->execute( array( 'post' => 'nested' ) )['type'] );
};
$assert( array( 'published' => 'one' ), $answer( ALICE, 'publish-one' )['result'], 'accepting runs the ability with the stored input' );
$assert( array( 'agents_pending_action_already_resolved', 'approval_required' ), $second, 'a second person accepting meanwhile, or another call inside it, does not run' );
$assert( array( 'agents_pending_action_already_resolved', array( 'one' ) ), array( $answer( ALICE, 'publish-one' ), $published ), 'it is applied once' );
$done = $get( 'publish-one' );
$assert( array( 'accepted', 'user:' . ALICE, array( 'published' => 'one' ) ), array( $done['status'], $done['resolver'], $done['resolution_result'] ), 'the outcome is kept' );

$raise( 'two' );
$answer( ALICE, 'publish-two', 'rejected' );
$assert( array( 'rejected', array( 'one' ) ), array( $get( 'publish-two' )['status'], $published ), 'rejecting applies nothing' );

$raise( 'broken' );
$assert( 'agents_pending_action_apply_failed', $answer( ALICE, 'publish-broken' ), 'a failed apply is reported' );
$assert( array( 'failed', 'Disk full.' ), array( $get( 'publish-broken' )['status'], $get( 'publish-broken' )['resolution_error'] ), 'and recorded as failed with its error' );

$expiry = '2020-01-01T00:00:00Z';
$raise( 'late' );
$assert( array( 'agents_pending_action_expired', 'expired' ), array( $answer( ALICE, 'publish-late' ), $get( 'publish-late' )['status'] ), 'an expired action cannot be accepted' );
$expiry = null;

$GLOBALS['smoke_user'] = BOB;
wp_get_ability( 'demo/publish' )->execute( array( 'post' => 'bobs' ) );
$assert( 'agents_pending_action_forbidden', $answer( BOB, 'publish-bobs' ), 'the ability still checks permission' );
$assert( 'pending', $get( 'publish-bobs' )['status'], 'and the action waits for someone who has it' );

$handler = new class() implements WP_Agent_Pending_Action_Handler {
	public array $handled = array();
	public function can_resolve_pending_action( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, array $payload = array(), array $context = array() ): bool { return ALICE === get_current_user_id(); }
	public function handle_pending_action( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, array $payload = array(), array $context = array() ): mixed {
		$this->handled[] = $decision->value();
		$receipt         = $context['receipt'];
		return array( $receipt->consume( 'custom', $action->get_apply_input() ), $receipt->consume( 'custom', $action->get_apply_input() ) );
	}
};
$GLOBALS['smoke_user'] = ALICE;
apply_filters( 'wp_agent_pending_action_store', null )->store( WP_Agent_Pending_Action::from_array( $decide + array( 'action_id' => 'custom-1', 'kind' => 'custom', 'apply_input' => array( 'n' => 1 ) ) ) );
$assert( array( 'agents_pending_action_no_handler', 'pending' ), array( $answer( ALICE, 'custom-1' ), $get( 'custom-1' )['status'] ), 'an unknown kind stays pending' );
add_filter( 'wp_agent_pending_action_handlers', static fn( array $handlers ): array => $handlers + array( 'custom' => $handler ) );
$assert( array( 'agents_pending_action_forbidden', false ), array( $answer( ADMIN, 'custom-1' ), in_array( 'custom-1', $ids( ADMIN ), true ) ), 'a handler can refuse a manager' );
$assert( array( array( true, false ), array( 'accepted' ) ), array( $answer( ALICE, 'custom-1' )['result'], $handler->handled ), 'a handler applies its kind with a one-time receipt' );

$before    = $published;
$connected = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new class() extends wpdb { public function insert( string $table, array $data ): int|false { return false; } };
$assert( array( 'agents_approval_not_saved', $before ), array( $raise( 'unsaved' ), $published ), 'when saving fails the call gets an error and does not run' );
$GLOBALS['wpdb'] = $connected;

$host = new class() implements AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Store {
	public function store( WP_Agent_Pending_Action $action ): bool { return true; }
	public function get( string $action_id, bool $include_resolved = false ): ?WP_Agent_Pending_Action { return null; }
	public function list( array $filters = array() ): array { return array(); }
	public function summary( array $filters = array() ): array { return array(); }
	public function record_resolution( string $action_id, WP_Agent_Approval_Decision $decision, string $resolver, $result = null, ?string $error = null, array $metadata = array() ): bool { return true; }
	public function expire( ?string $before = null ): int { return 0; }
	public function delete( string $action_id ): bool { return true; }
};
add_filter( 'wp_agent_pending_action_store', $defer = static fn( $found ) => $found ?? $host );
$assert( array( $host, null ), array( apply_filters( 'wp_agent_pending_action_store', null ), apply_filters( 'wp_agent_pending_action_resolver', null ) ), 'a host store wins even when it defers to an existing one' );
remove_filter( 'wp_agent_pending_action_store', $defer );

add_filter( 'agents_api_enable_default_store', static fn( $enabled, $name ) => 'approvals' === $name ? false : $enabled, 10, 2 );
$assert( array( 'agents_pending_action_no_store', 'agents_pending_action_no_resolver', 'ability_invalid_permissions' ), array( $as( ADMIN, 'agents/list-pending-actions' ), $answer( ADMIN, 'publish-bobs' ), $as( ALICE, 'agents/list-pending-actions' ) ), 'a site can opt out' );
$assert( array( 'agents_approval_no_store', $before ), array( $raise( 'nowhere' ), $published ), 'without a store the call gets an error and does not run' );

agents_api_smoke_finish( 'default approvals', $failures, $passes );

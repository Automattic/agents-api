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
$GLOBALS['smoke_people'] = array( ADMIN, ALICE, BOB );
class WP_Filter_Sentinel {}
/** The parts of core's execute() that matter here, in the same order. */
class WP_Ability {
	public function __construct( private string $name, private array $args ) {}
	public function get_input_schema(): array { return array(); }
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
function user_can( int $user, string $cap ): bool { return ADMIN === $user || 'read' === $cap; }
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
use AgentsAPI\AI\Tools\WP_Agent_Ability_Tool_Executor;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Member_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Sessions;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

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

// The conversation an action was raised in. Alice owns it, Bob joined it, Carol did not.
const CAROL = 4;
add_filter( 'agents_api_enable_default_conversation_store', static fn() => 'table' );
$sessions = WP_Agent_Conversation_Sessions::get_store();
$site     = WP_Agent_Workspace_Scope::from_parts( 'site', 'default' );
$room     = $sessions->create_session( $site, ALICE, 'helper' );
$members  = new WP_Agent_Conversation_Member_Store();
$members->maybe_install_schema();
$members->update( 'session', $room, 'user:' . BOB, array() );
$in_room  = static function ( string $post, array $context ) use ( $as ) {
	$GLOBALS['smoke_user'] = ALICE;
	$principal             = WP_Agent_Execution_Principal::user_session( ALICE, 'helper' );
	( new WP_Agent_Ability_Tool_Executor() )->executeWP_Agent_Tool_Call( array( 'tool_name' => 'demo/publish', 'parameters' => array( 'post' => $post ) ), array( 'ability' => 'demo/publish' ), $context + array( 'principal' => $principal ) );
};
$in_room( 'here', array( 'session_id' => $room ) );
$in_room( 'elsewhere', array() );
$here = array( 'session_id' => $room );
$assert( array( $room, null ), array( $get( 'publish-here' )['session_id'], $get( 'publish-elsewhere' )['session_id'] ), 'an action keeps the conversation its call came from' );
$assert( array( array( 'publish-here' ), array( 'publish-here' ), array( 'publish-here' ), array(), array() ), array( $ids( ALICE, $here ), $ids( BOB, $here ), $ids( ADMIN, $here ), $ids( CAROL, $here ), $ids( BOB, array( 'session_id' => 'unknown' ) ) ), 'everyone in the conversation, and a manager, sees it there' );
$assert( array( 1, 0 ), array( $as( BOB, 'agents/summary-pending-actions', array( 'filters' => $here ) )['total'], $as( CAROL, 'agents/summary-pending-actions', array( 'filters' => $here ) )['total'] ), 'and the count follows the same rule' );
$assert( array( array( 'accepted', 'rejected' ), array( 'accepted', 'rejected' ), array(), null ), array( $get( 'publish-here', ALICE )['allowed_decisions'], $get( 'publish-here', ADMIN )['allowed_decisions'], $get( 'publish-here', BOB )['allowed_decisions'], $get( 'publish-here', CAROL ) ), 'each reader is told what they may decide' );
$assert( 'agents_pending_action_not_found', $answer( BOB, 'publish-here' ), 'being in the conversation does not allow deciding' );
$assert( array( 'rejected' ), $get( 'publish-bobs', BOB )['allowed_decisions'], 'someone who may not run the ability can only reject' );
$answer( ALICE, 'publish-here', 'rejected' );
$assert( array(), $get( 'publish-here', ALICE )['allowed_decisions'], 'and nothing is left to decide afterwards' );

// The decision joins the conversation as a message from whoever made it.
$said = static fn(): array => array_map( static fn( array $message ): array => array( $message['content'], $message['metadata']['author_id'] ), $sessions->get_session( $room )['messages'] );
$in_room( 'later', array( 'session_id' => $room ) );
$token = $sessions->acquire_session_lock( $room );
$answer( ADMIN, 'publish-later' );
$declined = array( 'Declined: Publish a post', (string) ALICE );
$assert( array( $declined ), $said(), 'a decision is recorded, but not while an agent is answering' );
$sessions->release_session_lock( $room, $token );
do_action( 'agents_api_record_pending_action_decision', 'publish-later', 2 );
do_action( 'agents_api_record_pending_action_decision', 'publish-later', 3 );
$assert( array( $declined, array( 'Approved: Publish a post', (string) ADMIN ) ), $said(), 'it is recorded once the agent is done, and only once' );

// Announcements. Each saved change fires one, and a callback that throws changes nothing.
$store = apply_filters( 'wp_agent_pending_action_store', null );
$heard = array();
foreach ( array( 'stored', 'resolved', 'expired' ) as $event ) {
	add_action( 'wp_agent_pending_action_' . $event, static function ( WP_Agent_Pending_Action $action, ?WP_Agent_Approval_Decision $decision = null, ?string $resolver = null ) use ( &$heard, $event ) {
		$heard[] = array_filter( array( $event, $action->get_action_id(), $action->get_status(), $decision?->value(), $resolver, $action->get_resolution_result(), $action->get_resolution_error() ) );
		throw new RuntimeException( 'Callback failed.' );
	}, 10, 3 );
}
$listen = static function ( callable $change ) use ( &$heard ): array {
	$heard  = array();
	$result = $change();
	return array( $result, array_map( 'array_values', $heard ) );
};
$propose = static fn( string $id, array $fields = array() ): bool => $store->store( WP_Agent_Pending_Action::from_array( $fields + $decide + array( 'action_id' => $id, 'kind' => 'task', 'apply_input' => array(), 'creator' => 'user:' . ALICE ) ) );
$tasks   = new class() implements WP_Agent_Pending_Action_Handler {
	public function can_resolve_pending_action( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, array $payload = array(), array $context = array() ): bool { return 'locked' !== $action->get_action_id(); }
	public function handle_pending_action( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, array $payload = array(), array $context = array() ): mixed { return 'handled'; }
};
add_filter( 'wp_agent_pending_action_handlers', static fn( array $handlers ): array => $handlers + array( 'task' => $tasks ) );

$user = 'user:' . ALICE;
$lost = null;
$race = static function () use ( &$during, &$lost, $answer ): void {
	$during = null;
	$lost   = $answer( ADMIN, 'publish-race', 'rejected' );
};
$past = array( 'expires_at' => '2020-01-01T00:00:00Z' );
foreach ( array(
	'saving'                             => array( static fn() => $raise( 'race' )['type'], 'approval_required', array( array( 'stored', 'publish-race', 'pending' ) ) ),
	'accepting, with a losing rejection' => array( static function () use ( &$during, $race, $answer ) { $during = $race; return $answer( ALICE, 'publish-race' )['result']; }, array( 'published' => 'race' ), array( array( 'resolved', 'publish-race', 'accepted', 'accepted', $user, array( 'published' => 'race' ) ) ) ),
	'deciding again'                     => array( static fn() => $answer( ALICE, 'publish-race' ), 'agents_pending_action_already_resolved', array() ),
	'saving a duplicate'                 => array( static fn() => $propose( 'publish-race' ), false, array() ),
	'a failed apply'                     => array( static function () use ( $raise, $answer, &$heard ) { $GLOBALS['wpdb']->query( "DELETE FROM wp_agents_api_pending_actions WHERE action_id = 'publish-broken'" ); $raise( 'broken' ); $heard = array(); return $answer( ALICE, 'publish-broken' ); }, 'agents_pending_action_apply_failed', array( array( 'resolved', 'publish-broken', 'failed', 'accepted', $user, 'Disk full.' ) ) ),
	'rejecting without a handler'        => array( static function () use ( $raise, $answer, &$heard ) { $raise( 'no' ); $heard = array(); return $answer( ALICE, 'publish-no', 'rejected' )['result']; }, null, array( array( 'resolved', 'publish-no', 'rejected', 'rejected', $user ) ) ),
	'rejecting with a handler'           => array( static function () use ( $propose, $answer, &$heard ) { $propose( 'task-no' ); $heard = array(); return $answer( ALICE, 'task-no', 'rejected' )['result']; }, 'handled', array( array( 'resolved', 'task-no', 'rejected', 'rejected', $user, 'handled' ) ) ),
	'recording on the store'             => array( static function () use ( $propose, $store, &$heard ) { $propose( 'direct' ); $heard = array(); return $store->record_resolution( 'direct', WP_Agent_Approval_Decision::accepted(), 'cli:1', 'done' ); }, true, array( array( 'resolved', 'direct', 'accepted', 'accepted', 'cli:1', 'done' ) ) ),
	'expiring several'                   => array( static function () use ( $propose, $store, $past, &$heard ) { $propose( 'late-1', $past ); $propose( 'late-2', $past ); $heard = array(); return array( $store->expire(), $store->expire() ); }, array( 2, 0 ), array( array( 'expired', 'late-1', 'expired' ), array( 'expired', 'late-2', 'expired' ) ) ),
	'expiring on a read'                 => array( static function () use ( $propose, $get, $past, &$heard ) { $propose( 'late-3', $past ); $heard = array(); return array( $get( 'late-3' )['status'], $get( 'late-3' )['status'] ); }, array( 'expired', 'expired' ), array( array( 'expired', 'late-3', 'expired' ) ) ),
) as $label => list( $change, $result, $events ) ) {
	$assert( array( $result, $events ), $listen( $change ), $label . ' is announced once per saved change' );
}
$assert( 'agents_pending_action_already_resolved', $lost, 'the losing rejection is refused' );

$propose( 'stuck' );
$claim = $store->claim( 'stuck', 'applying', $user );
$GLOBALS['wpdb']->query( "UPDATE wp_agents_api_pending_actions SET resolved_at = '2020-01-01 00:00:00' WHERE action_id = 'stuck'" );
list( $late, $events ) = $listen( static fn() => array( $store->expire(), $store->finish( $claim, 'accepted' ) ) );
$assert( array( array( 0, false ), 1, 'failed' ), array( $late, count( $events ), $events[0][2] ), 'an apply that timed out is announced as failed, for good' );

// Who may decide.
$rule = null;
add_filter( 'agents_pending_action_can_resolve', static function ( $allowed ) use ( &$rule ) { return $rule ?? $allowed; } );
$agent  = WP_Agent_Execution_Principal::agent_token( ADMIN, 'helper', 7 );
$system = new WP_Agent_Execution_Principal( 0, 'reviewer', 'system', 'cron', owner_type: 'system', owner_key: 'review' );
$nobody = WP_Agent_Execution_Principal::audience( 'public', 'reviewer' );
$hidden = 'agents_pending_action_not_found';
foreach ( array(
	'an agent is refused by default'                    => array( null, $agent, ADMIN, 'task', array(), $hidden, null ),
	'the filter allows an agent'                        => array( true, $agent, ADMIN, 'task', array(), 'handled', 'token:7' ),
	'and a system task with nobody signed in'           => array( true, $system, 0, 'task', array(), 'handled', 'system:review' ),
	'and another person'                                => array( true, null, BOB, 'task', array(), 'handled', 'user:' . BOB ),
	'but only with true'                                => array( 1, $agent, ADMIN, 'task', array(), $hidden, null ),
	'never an unidentified actor'                       => array( true, $nobody, 0, 'task', array(), $hidden, null ),
	'nor the agent that staged the action'              => array( true, $agent, ADMIN, 'task', array( 'agent' => 'helper' ), 'agents_pending_action_self_resolution_forbidden', null ),
	'nor another actor for a held call'                 => array( true, $agent, ADMIN, 'publish', array(), $hidden, null ),
	'the filter refuses a manager'                      => array( false, null, ADMIN, 'task', array(), $hidden, null ),
	'the handler still refuses someone the filter allows' => array( true, $agent, ADMIN, 'locked', array(), 'agents_pending_action_forbidden', null ),
) as $label => list( $rule, $principal, $current, $case, $fields, $expected, $resolver ) ) {
	$id = 'locked' === $case ? 'locked' : 'case-' . md5( $label );
	$GLOBALS['smoke_user'] = ALICE;
	'publish' === $case
		? $store->store_ability_call( WP_Agent_Pending_Action::from_array( $decide + array( 'action_id' => $id, 'kind' => 'publish', 'apply_input' => array( 'post' => 'held' ) ) ), 'demo/publish' )
		: $propose( $id, $fields );
	add_filter( 'agents_pending_action_permission', $open = static fn(): bool => true );
	$result = $answer( $current, $id );
	remove_filter( 'agents_pending_action_permission', $open );
	$saved = $store->get( $id, true );
	$assert( array( $expected, $resolver, null === $resolver ? 'pending' : 'accepted' ), array( $result['result'] ?? $result, $saved->get_resolver(), $saved->get_status() ), $label );
}
$rule = $principal = null;
$assert( false, in_array( 'held', $published, true ), 'and the held call did not run' );

// Import.
$old = static fn( string $id, string $status, array $fields = array() ): array => WP_Agent_Pending_Action::from_array( $fields + array( 'action_id' => $id, 'kind' => 'task', 'summary' => 'Old', 'preview' => 'Old', 'apply_input' => array( 'n' => 1.0 ), 'agent' => 'mover', 'workspace' => array( 'workspace_type' => 'site', 'workspace_id' => '9' ), 'status' => $status, 'created_at' => '2021-01-01T00:00:00+02:00', 'expires_at' => '2099-01-01T00:00:00Z', 'metadata' => array( 'from' => 'elsewhere' ) ) )->to_array();
$ended = array( 'creator' => 'token:3', 'resolver' => 'token:4', 'resolved_at' => '2021-01-02T00:00:00.5Z', 'expires_at' => '2021-02-01T00:00:00Z', 'resolution_metadata' => array( 'ip' => 'x' ) );
$GLOBALS['smoke_user'] = ADMIN;
foreach ( array(
	$old( 'old-pending', 'pending' ),
	$old( 'old-applying', 'applying' ),
	$old( 'old-accepted', 'accepted', $ended + array( 'resolution_result' => array( 'total' => 2.0 ) ) ),
	$old( 'old-failed', 'failed', $ended ),
	$old( 'old-rejected', 'rejected', $ended + array( 'resolution_error' => 'No.' ) ),
	$old( 'old-expired', 'expired', array( 'resolver' => null ) + $ended ),
	$old( 'old-deleted', 'deleted', $ended ),
) as $row ) {
	$changed = WP_Agent_Pending_Action::from_array( array( 'summary' => 'Changed' ) + $row );
	$assert(
		array( array( true, false ), array(), $row ),
		array( ...$listen( static fn() => array( $store->import( WP_Agent_Pending_Action::from_array( $row ) ), $store->import( $changed ) ) ), $store->get( $row['action_id'], true )->to_array() ),
		'importing ' . $row['action_id'] . ' twice keeps the first as it was, silently'
	);
}
$GLOBALS['wpdb']->query( "UPDATE wp_agents_api_pending_actions SET resolved_at = '2020-01-01 00:00:00' WHERE action_id = 'old-applying'" );
$assert( array( 'failed', 'system' ), array( $get( 'old-applying' )['status'], $get( 'old-applying' )['resolver'] ), 'an imported apply that never reports back times out too' );
$assert( array( 'agents_pending_action_already_resolved', 'handled', 'user:' . ADMIN ), array( $answer( ADMIN, 'old-accepted' ), $answer( ADMIN, 'old-pending' )['result'], $get( 'old-pending' )['resolver'] ), 'an imported pending action can be decided, a resolved one cannot' );

// Having actions approved instead of being asked.
$options = array();
function get_user_option( string $name, int $user ) { return $GLOBALS['options'][ $user ][ $name ] ?? false; }
function update_user_option( int $user, string $name, $value ): void { $GLOBALS['options'][ $user ][ $name ] = $value; }
function get_userdata( int $id ): object|false { return in_array( $id, $GLOBALS['smoke_people'], true ) ? (object) array( 'ID' => $id ) : false; }
function get_users( array $args ): array { return array_keys( $GLOBALS['options'] ); }
function get_user_meta( int $id, string $key, bool $single ) { return get_user_option( substr( $key, 3 ), $id ); }
$as_agent = static function ( int $user, string $ability, array $input, ?WP_Agent_Execution_Principal $principal = null ) {
	$GLOBALS['smoke_user'] = $user;
	$result                = AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher::dispatch_for_model( $ability, $input, 'tool_executor', 'helper', $principal ?? WP_Agent_Execution_Principal::user_session( $user, 'helper' ) );
	return $result instanceof WP_Error ? $result->get_error_code() : $result;
};
$mode   = static fn( int $user, string $mode, string $agent = '' ) => $as( $user, 'agents/set-approval-mode', array( 'mode' => $mode, 'agent' => $agent ) );
$always = false;
$choice = null;
add_filter( 'agents_api_ability_pre_execute_decision', static function ( $decision ) use ( &$always ) { return $always && is_array( $decision ) ? $decision + array( 'metadata' => array( 'always_ask' => true ) ) : $decision; }, 20 );
add_filter( 'agents_api_approval_mode', static function ( $mode ) use ( &$choice ) { return $choice ?? $mode; } );
$assert( array( array( 'mode' => 'ask', 'source' => 'default' ), array( 'mode' => 'approve' ), array( 'mode' => 'approve' ) ), array( $as( ALICE, 'agents/get-approval-mode' ), $mode( ALICE, 'approve' ), $mode( BOB, 'approve' ) ), 'people are asked until they choose otherwise' );
$heard = array();
$assert( array( 'published' => 'auto' ), $as_agent( ALICE, 'demo/publish', array( 'post' => 'auto' ) ), 'then the call returns its result' );
$saved = $get( 'publish-auto' );
$assert( array( 'accepted', $user, true, false ), array( $saved['status'], $saved['resolver'], $saved['automatic'], $get( 'publish-race' )['automatic'] ), 'and is kept as approved automatically for that person' );
$connector = new WP_Agent_Execution_Principal( ALICE, 'helper', 'user', 'chat', actor_type: 'discord', actor_key: '42' );
foreach ( array(
	'someone else is still asked'                    => array( ADMIN, null, null, false, null ),
	'so is a guest talking through their agent'      => array( ALICE, null, $connector, false, null ),
	'and anyone who may not run it'                  => array( BOB, null, null, false, null ),
	'an action can always ask'                       => array( ALICE, null, null, true, 'approve' ),
	'a host can decide to ask'                       => array( ALICE, null, null, false, 'ask' ),
	'a mode for one agent wins over the one for all' => array( ALICE, 'ask', null, false, null ),
) as $label => list( $who, $for_helper, $principal_used, $always, $choice ) ) {
	if ( $for_helper ) {
		$mode( $who, $for_helper, 'helper' );
	}
	$post = md5( $label );
	$assert( array( 'approval_required', 'pending' ), array( $as_agent( $who, 'demo/publish', array( 'post' => $post ), $principal_used )['type'] ?? null, $get( 'publish-' . $post )['status'] ), $label );
}
$always = false;
$choice = null;
$mode( ALICE, 'approve', 'helper' );
$outside = AgentsAPI\AI\Approvals\WP_Agent_Pending_Action::from_array( array( 'action_id' => 'outside', 'kind' => 'demo/publish', 'summary' => 'Publish', 'preview' => array( 'post' => 'outside' ), 'apply_input' => array( 'post' => 'outside' ), 'agent' => 'helper', 'creator' => $user, 'created_at' => gmdate( 'c' ) ) );
$assert( true, AgentsAPI\AI\Approvals\agents_get_pending_action_store()->store( $outside ), 'a runtime saves its own action' );
$assert( null, AgentsAPI\AI\Approvals\agents_maybe_approve_pending_action( $outside, $connector ), 'and says when a guest asked for it' );
$assert( 'pending', $get( 'outside' )['status'], 'so it waits' );
$propose( 'task-own' );
wp_register_ability( 'demo/held-by-plugin', array( 'label' => 'Held', 'description' => 'Held', 'category' => 'demo', 'permission_callback' => static fn(): bool => true, 'execute_callback' => static fn() => AgentsAPI\AI\Approvals\agents_get_pending_action_store()->get( 'task-own' )->to_approval_envelope() ) );
$choice = 'approve';
$assert( 'handled', $as_agent( ALICE, 'demo/held-by-plugin', array() ), 'an ability that holds its own action is settled too' );
$assert( array( 'published' => 'hosted' ), $as_agent( ADMIN, 'demo/publish', array( 'post' => 'hosted' ) ), 'and a host can decide to approve' );
$GLOBALS['wpdb']->query( "DELETE FROM wp_agents_api_pending_actions WHERE action_id = 'publish-broken'" );
$assert( array( 'agents_pending_action_apply_failed', 'failed' ), array( $as_agent( ADMIN, 'demo/publish', array( 'post' => 'broken' ) ), $get( 'publish-broken' )['status'] ), 'a failure is reported to the agent, not asked about' );
$choice = null;
$options = array();

// An agent's mode is the default for people who haven't chosen one.
// Let the registry initialize without running unrelated site migrations.
$GLOBALS['__agents_api_smoke_done']['init'] = 1;
$registry    = WP_Agents_Registry::get_instance();
$registry->register( 'helper' );
$agent_scope = array( 'scope' => 'agent', 'agent' => 'helper' );
$helper      = array( 'agent' => 'helper' );
$read_mode   = static fn( int $who, array $input ) => $as( $who, 'agents/get-approval-mode', $input );
$write_mode  = static fn( int $who, array $input, string $mode = 'approve' ) => $as( $who, 'agents/set-approval-mode', $input + array( 'mode' => $mode ) );
$approval_option = 'agents_api_agent_approval_mode_helper';
update_option( $approval_option, 'approve', false ); // The 0.99.0 format.
$everyone_approves = array( 'mode' => 'approve', 'rules' => array( array( 'mode' => 'approve' ) ) );
$assert( array( $everyone_approves, array( 'mode' => 'approve', 'source' => 'agent' ) ), array( $read_mode( ADMIN, $agent_scope ), $read_mode( ALICE, $helper + array( 'tool' => 'demo/publish' ) ) ), 'a scalar from 0.99.0 applies to everyone and everything' );
$assert( array( 'mode' => 'approve' ), $write_mode( ADMIN, $agent_scope ), 'an admin sets the default for the agent' );
$result = $as_agent( ALICE, 'demo/publish', array( 'post' => 'agent-default' ) );
$saved  = $get( 'publish-agent-default' );
$assert( array( array( 'published' => 'agent-default' ), 'accepted', $user, true ), array( $result, $saved['status'], $saved['resolver'], $saved['automatic'] ), 'the agent default applies a held change as the person' );
$assert( array( 'ability_invalid_permissions', 'ability_invalid_permissions' ), array( $write_mode( ALICE, $agent_scope, 'ask' ), $read_mode( ALICE, $agent_scope ) ), 'a person without agent admin access cannot write or read the agent setting directly' );
foreach ( array( $helper, $agent_scope ) as $scope_input ) {
	$assert( array( 'ability_invalid_permissions', 'ability_invalid_permissions' ), array( $as_agent( ADMIN, 'agents/set-approval-mode', $scope_input + array( 'mode' => 'ask' ) ), $as_agent( ADMIN, 'agents/get-approval-mode', $scope_input ) ), 'a model cannot write or read approval mode in ' . ( $scope_input['scope'] ?? 'person' ) . ' scope' );
}
foreach ( array( 'missing-agent' => 'agents_approval_mode_unknown_agent', '' => 'ability_invalid_permissions' ) as $slug => $error ) {
	$input = array( 'scope' => 'agent', 'agent' => $slug );
	$assert( array( $error, $error ), array( $write_mode( ADMIN, $input ), $read_mode( ADMIN, $input ) ), 'agent scope requires a registered agent' );
}
$mode( ALICE, 'ask' );
$assert( array( 'mode' => 'ask', 'source' => 'person' ), $read_mode( ALICE, $helper ), 'a personal choice for all agents wins over the agent setting' );
$mode( ALICE, 'approve' );
$mode( ALICE, 'ask', 'helper' );
foreach ( array(
	'person-asks'   => array( ALICE, false ),
	'person-denied' => array( BOB, false ),
	'always-asks'   => array( ADMIN, true ),
) as $post => list( $who, $always ) ) {
	$assert( array( 'approval_required', 'pending' ), array( $as_agent( $who, 'demo/publish', array( 'post' => $post ) )['type'] ?? null, $get( 'publish-' . $post )['status'] ), $post . ' still leaves the action waiting with an agent default of approve' );
}
$always = false;
$options = array();
$tool     = array( 'tool' => 'demo/publish' );
$person   = array( 'person' => ALICE );
$levels   = array( $person + $tool, $tool, $person, array() );
foreach ( array(
	'person and tool'              => array( array( 'approve', 'ask', 'ask', 'ask' ), null, array( 'mode' => 'approve', 'source' => 'agent' ) ),
	'tool for everyone'            => array( array( null, 'approve', 'ask', 'ask' ), null, array( 'mode' => 'approve', 'source' => 'agent' ) ),
	'person'                       => array( array( null, null, 'approve', 'ask' ), null, array( 'mode' => 'approve', 'source' => 'agent' ) ),
	'everyone'                     => array( array( null, null, null, 'approve' ), null, array( 'mode' => 'approve', 'source' => 'agent' ) ),
	'no setting'                   => array( array( null, null, null, null ), null, array( 'mode' => 'ask', 'source' => 'default' ) ),
	'own ask overrides both keys'  => array( array( 'approve', null, null, null ), 'ask', array( 'mode' => 'ask', 'source' => 'person' ) ),
	'own ask overrides the tool'   => array( array( null, 'approve', null, null ), 'ask', array( 'mode' => 'ask', 'source' => 'person' ) ),
	'own ask overrides the person' => array( array( null, null, 'approve', null ), 'ask', array( 'mode' => 'ask', 'source' => 'person' ) ),
	'own ask overrides everyone'   => array( array( null, null, null, 'approve' ), 'ask', array( 'mode' => 'ask', 'source' => 'person' ) ),
	'tool ask overrides own approve' => array( array( null, 'ask', null, 'approve' ), 'approve', array( 'mode' => 'ask', 'source' => 'agent' ) ),
	'named tool ask wins a tie'     => array( array( 'ask', null, null, null ), null, array( 'mode' => 'ask', 'source' => 'agent' ), 'approve' ),
	'own tool ask wins a tie'       => array( array( 'approve', null, null, null ), null, array( 'mode' => 'ask', 'source' => 'person' ), 'ask' ),
) as $label => $case ) {
	list( $modes, $personal, $expected ) = $case;
	delete_option( $approval_option );
	$write_mode( ALICE, $helper, $personal ?? 'default' );
	$write_mode( ALICE, $helper + $tool, $case[3] ?? 'default' );
	foreach ( $modes as $index => $setting ) {
		if ( null !== $setting ) {
			$write_mode( ADMIN, $agent_scope + $levels[ $index ], $setting );
		}
	}
	$assert( $expected, $read_mode( ALICE, $helper + $tool ), $label );
}

$write_mode( ALICE, $helper + $tool, 'default' );
$write_mode( ADMIN, $agent_scope + $tool, 'ask' );
$write_mode( ADMIN, $agent_scope, 'ask' );
$write_mode( ADMIN, $agent_scope + $person + $tool );
$assert( array( 'published' => 'held-tool' ), $as_agent( ALICE, 'demo/publish', array( 'post' => 'held-tool' ) ), 'a held call uses the stored ability name, not its kind' );
$write_mode( ADMIN, $agent_scope + array( 'tool' => 'host/publish' ) );
$write_mode( ALICE, $helper, 'default' );
$propose( 'tagged-tool', $helper + array( 'metadata' => array( 'tool' => 'host/publish' ), 'apply_input' => array( 'tool' => 'model/publish' ) ) );
$GLOBALS['smoke_user'] = ALICE;
$named = null;
add_filter( 'agents_api_approval_mode', $name_tool = static function ( $mode, $action, $person, $tool ) use ( &$named ) { $named = $tool; return $mode; }, 10, 4 );
$assert( array( 'result' => 'handled' ), AgentsAPI\AI\Approvals\agents_maybe_approve_pending_action( $store->get( 'tagged-tool' ) ), 'a kind uses the stored host tool, not the kind or call input' );
$assert( 'host/publish', $named, 'and a host that looks up the mode itself is told the tool' );
remove_filter( 'agents_api_approval_mode', $name_tool );
$write_mode( ADMIN, $agent_scope + $person + $tool, 'default' );
$assert( array( 'mode' => 'ask', 'rules' => array( $tool + array( 'mode' => 'ask' ), array( 'mode' => 'ask' ), array( 'tool' => 'host/publish', 'mode' => 'approve' ) ) ), $read_mode( ADMIN, $agent_scope ), 'default removes exactly one agent rule' );
$write_mode( ALICE, $helper, 'approve' );
$personal_tool = array( 'tool' => 'personal/publish' );
$write_mode( ALICE, $helper + $personal_tool, 'ask' );
$assert( array( 'mode' => 'ask', 'source' => 'person' ), $read_mode( ALICE, $helper + $personal_tool ), 'a matching personal tool choice applies' );
$write_mode( ALICE, $helper + $personal_tool, 'default' );
$assert( array( 'mode' => 'approve', 'source' => 'person' ), $read_mode( ALICE, $helper + $personal_tool ), 'removing a personal tool setting leaves the personal agent setting' );
$assert( 'agents_approval_mode_invalid_person', $write_mode( ADMIN, $agent_scope + array( 'person' => 999 ) ), 'a named person must exist' );

$rules_at_limit = array_map( static fn( int $n ): array => array( 'tool' => 'tool-' . $n, 'mode' => 'ask' ), range( 1, 500 ) );
update_option( $approval_option, $rules_at_limit, false );
$assert( 'agents_approval_mode_rule_limit', $write_mode( ADMIN, $agent_scope + $tool ), 'adding a 501st rule is refused' );
$assert( array( 'mode' => 'approve' ), $write_mode( ADMIN, $agent_scope + array( 'tool' => 'tool-500' ) ), 'replacing a rule at the limit is allowed' );

update_option( $approval_option, array( $person + array( 'mode' => 'approve' ), array( 'mode' => 'ask' ) ), false );
$GLOBALS['smoke_people'] = array( ADMIN, BOB );
$assert( 'ask', AgentsAPI\AI\Approvals\agents_get_approval_mode( ALICE, 'helper' ), 'a deleted user cannot use their old approval rules or personal choices' );
// The SQLite fixture keeps the option values in memory but can enumerate these option names.
$GLOBALS['wpdb']->insert( 'wp_options', array( 'option_name' => $approval_option ) );
do_action( 'deleted_user', ALICE );
$assert( array( array( 'mode' => 'ask' ) ), get_option( $approval_option ), 'deleting the account physically removes only its rules' );
$GLOBALS['smoke_people'][] = ALICE;

$mode( ALICE, 'approve' );
$write_mode( ALICE, $helper + $tool, 'ask' );
$registry->unregister( 'helper' );
do_action( 'wp_agent_deleted', 'helper' );
$registry->register( 'helper' );
$assert( array( array( 'mode' => 'ask', 'rules' => array() ), array( 'mode' => 'ask', 'source' => 'default' ), array( 'mode' => 'approve', 'source' => 'person' ) ), array( $read_mode( ADMIN, $agent_scope ), $read_mode( ADMIN, $helper ), $read_mode( ALICE, $helper + $tool ) ), 'deleting the agent clears its rules and named personal choices but not choices for all agents' );
$options = array();

// A host whose agent runs as one account names who asked.
$asker = ALICE;
add_filter( 'agents_pending_action_person', $name_asker = static function ( $person ) use ( &$asker ) { return $asker; } );
$as_agent( ADMIN, 'demo/publish', array( 'post' => 'for-alice' ) );
$assert( array( true, 'user:' . ALICE, array( 'accepted', 'rejected' ) ), array( in_array( 'publish-for-alice', $ids( ALICE ), true ), $get( 'publish-for-alice', ALICE )['creator'], $get( 'publish-for-alice', ALICE )['allowed_decisions'] ), 'the action is raised for the person the host names' );
$asker = BOB;
$as_agent( ADMIN, 'demo/publish', array( 'post' => 'for-bob' ) );
$assert( array( 'rejected' ), $get( 'publish-for-bob', BOB )['allowed_decisions'], 'whose own permissions still apply' );
$asker = 'user:' . ALICE;
$as_agent( ADMIN, 'demo/publish', array( 'post' => 'for-nobody' ) );
$assert( 'user:' . ADMIN, $get( 'publish-for-nobody', ADMIN )['creator'], 'and anything but a user ID changes nothing' );
remove_filter( 'agents_pending_action_person', $name_asker );

$before    = $published;
$connected = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new class() extends wpdb { public function insert( string $table, array $data ): int|false { return false; } };
$assert( array( 'agents_approval_not_saved', $before ), array( $raise( 'unsaved' ), $published ), 'when saving fails the call gets an error and does not run' );
$GLOBALS['wpdb']->pdo = $connected->pdo;
$unsaved = apply_filters( 'wp_agent_pending_action_store', null )->import( WP_Agent_Pending_Action::from_array( $old( 'unsaved', 'pending' ) ) );
$assert( 'agents_pending_action_not_imported', is_wp_error( $unsaved ) ? $unsaved->get_error_code() : $unsaved, 'and a failed import is not reported as already present' );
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

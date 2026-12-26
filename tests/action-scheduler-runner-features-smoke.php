<?php
/**
 * Pure-PHP smoke test for the opt-in Action Scheduler runner features.
 *
 * Run with: php tests/action-scheduler-runner-features-smoke.php
 *
 * Covers:
 *   1. Both features are off by default: `action_scheduler_run_queue` and
 *      `shutdown` callbacks are untouched after `action_scheduler_init`.
 *   2. When enabled, the run-queue callback is the retry wrapper, and a second
 *      init does not stack it.
 *   3. The wrapper retries a deadlock RuntimeException and succeeds, and
 *      rethrows a non-deadlock exception immediately.
 *   4. With dispatch enabled, the shutdown dispatch fires once with due actions
 *      and is skipped while the `async-request-runner` lock is held.
 *   5. An async dispatch is refused unless a due pending action is unclaimed,
 *      and an incoming refusal is kept without a query.
 *   6. Per-blog re-evaluation: disabling on another blog restores the default.
 *   7. Dead-process claim recovery registers no callback unless enabled, and its
 *      own suite (action-scheduler-claim-recovery-smoke.php) passes.
 *
 * @package AgentsAPI\Tests
 */

defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );

$failures = array();
$passes   = 0;

echo "action-scheduler-runner-features-smoke\n";

$GLOBALS['__filters'] = array();
$GLOBALS['__blog_id'] = 1;
$GLOBALS['__policy']  = array();

function smoke_callback_id( $cb ): string {
	if ( is_array( $cb ) ) {
		return ( is_object( $cb[0] ) ? spl_object_hash( $cb[0] ) : (string) $cb[0] ) . '::' . $cb[1];
	}
	if ( $cb instanceof Closure ) {
		return spl_object_hash( $cb );
	}
	return (string) $cb;
}
function add_filter( string $hook, callable $cb, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['__filters'][ $hook ][ $priority ][ smoke_callback_id( $cb ) ] = array( $cb, $accepted_args );
	return true;
}
function add_action( string $hook, callable $cb, int $priority = 10, int $accepted_args = 1 ): bool {
	return add_filter( $hook, $cb, $priority, $accepted_args );
}
function remove_action( string $hook, $cb, int $priority = 10 ): bool {
	$id = smoke_callback_id( $cb );
	if ( isset( $GLOBALS['__filters'][ $hook ][ $priority ][ $id ] ) ) {
		unset( $GLOBALS['__filters'][ $hook ][ $priority ][ $id ] );
		return true;
	}
	return false;
}
function has_action( string $hook, $cb = false ) {
	$id = false === $cb ? null : smoke_callback_id( $cb );
	foreach ( $GLOBALS['__filters'][ $hook ] ?? array() as $priority => $bucket ) {
		if ( null === $id && ! empty( $bucket ) ) {
			return true;
		}
		if ( null !== $id && isset( $bucket[ $id ] ) ) {
			return $priority;
		}
	}
	return false;
}
function remove_filter( string $hook, $cb, int $priority = 10 ): bool {
	return remove_action( $hook, $cb, $priority );
}
function has_filter( string $hook, $cb = false ) {
	return has_action( $hook, $cb );
}
function apply_filters( string $hook, $value, ...$args ) {
	$cbs = $GLOBALS['__filters'][ $hook ] ?? array();
	ksort( $cbs );
	foreach ( $cbs as $bucket ) {
		foreach ( $bucket as $entry ) {
			$value = call_user_func_array( $entry[0], array_slice( array_merge( array( $value ), $args ), 0, max( 1, $entry[1] ) ) );
		}
	}
	return $value;
}
function do_action( string $hook, ...$args ): void {
	$cbs = $GLOBALS['__filters'][ $hook ] ?? array();
	ksort( $cbs );
	foreach ( $cbs as $bucket ) {
		foreach ( $bucket as $entry ) {
			call_user_func_array( $entry[0], array_slice( $args, 0, $entry[1] ) );
		}
	}
}
function absint( $value ): int {
	return abs( (int) $value );
}
function get_current_blog_id(): int {
	return (int) $GLOBALS['__blog_id'];
}
function is_admin(): bool {
	return false;
}

// Minimal Action Scheduler doubles (public API surface only).
class ActionScheduler_Store {
	const STATUS_PENDING = 'pending';
	const STATUS_RUNNING = 'in-progress';
	/** Pending actions: claim_id 0 means unclaimed, offset is seconds from now. */
	public $pending = array(
		array(
			'claim_id' => 0,
			'offset'   => -60,
		),
	);
	public $queries = 0;
	public function has_pending_actions_due(): bool {
		// Like Action Scheduler: claimed actions count too.
		return array() !== $this->matching( array( 'date' => as_get_datetime_object() ) );
	}
	public function query_actions( $query = array(), $query_type = 'select' ) {
		++$this->queries;
		$ids = $this->matching( $query );
		return 'count' === $query_type ? (string) count( $ids ) : $ids;
	}
	private function matching( array $query ): array {
		$ids = array();
		foreach ( $this->pending as $id => $action ) {
			if ( isset( $query['date'] ) && time() + $action['offset'] > $query['date']->getTimestamp() ) {
				continue;
			}
			if ( isset( $query['claimed'] ) && $query['claimed'] !== ( 0 !== $action['claim_id'] ) ) {
				continue;
			}
			$ids[] = (string) ( $id + 1 );
		}
		return $ids;
	}
}
class ActionScheduler_Lock_Double {
	public $locked = array();
	public function is_locked( string $type ): bool {
		return ! empty( $this->locked[ $type ] );
	}
	public function set( string $type ): bool {
		$this->locked[ $type ] = true;
		return true;
	}
}
class ActionScheduler_QueueRunner {
	private static $instance;
	public $script = array();
	public $calls  = 0;
	public $at_max = false;
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}
	public function run( $context = 'WP Cron' ) {
		++$this->calls;
		$next = array_shift( $this->script );
		if ( $next instanceof Throwable ) {
			throw $next;
		}
		return null === $next ? 0 : (int) $next;
	}
	public function has_maximum_concurrent_batches(): bool {
		return $this->at_max;
	}
}
class ActionScheduler {
	public static $store;
	public static $lock;
	public static function is_initialized(): bool {
		return true;
	}
	public static function store() {
		return self::$store;
	}
	public static function lock() {
		return self::$lock;
	}
	public static function runner() {
		return ActionScheduler_QueueRunner::instance();
	}
}
class ActionScheduler_AsyncRequest_QueueRunner {
	public static $dispatches = 0;
	public function __construct( ActionScheduler_Store $store ) {
		unset( $store );
	}
	public function maybe_dispatch(): void {
		// Mirrors Action Scheduler's allow() gate.
		$allow = ! ActionScheduler::runner()->has_maximum_concurrent_batches() && ActionScheduler::store()->has_pending_actions_due();
		if ( ! apply_filters( 'action_scheduler_allow_async_request_runner', $allow ) ) {
			return;
		}
		++self::$dispatches;
	}
}
ActionScheduler::$store = new ActionScheduler_Store();
ActionScheduler::$lock  = new ActionScheduler_Lock_Double();

function as_get_datetime_object(): DateTime {
	return new DateTime( 'now', new DateTimeZone( 'UTC' ) );
}
function as_get_scheduled_actions( array $query = array(), string $return_format = 'ids' ) {
	unset( $query, $return_format );
	return array();
}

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

require_once __DIR__ . '/../src/Workflows/interface-wp-agent-workflow-branch-executor.php';
require_once __DIR__ . '/../src/Workflows/class-wp-agent-workflow-action-scheduler-bridge.php';
require_once __DIR__ . '/../src/Workflows/class-wp-agent-workflow-action-scheduler-branch-executor.php';
require_once __DIR__ . '/../src/Workflows/class-wp-agent-action-scheduler-runner-policy.php';
require_once __DIR__ . '/../src/Workflows/class-wp-agent-action-scheduler-runner-features.php';
require_once __DIR__ . '/../src/Workflows/class-wp-agent-process-identity.php';
require_once __DIR__ . '/../src/Workflows/class-wp-agent-action-scheduler-claim-recovery.php';
require_once __DIR__ . '/../src/Workflows/register-action-scheduler-runner-policy.php';

use AgentsAPI\AI\Workflows\WP_Agent_Action_Scheduler_Runner_Features;
use AgentsAPI\AI\Workflows\WP_Agent_Action_Scheduler_Runner_Policy;

add_filter(
	'agents_api_action_scheduler_runner_policy',
	static function ( $policy, $blog_id ) {
		return array_merge( $policy, $GLOBALS['__policy'][ $blog_id ] ?? array() );
	},
	10,
	2
);

$runner   = ActionScheduler_QueueRunner::instance();
$default  = array( $runner, 'run' );
$wrapper  = array( WP_Agent_Action_Scheduler_Runner_Features::class, 'run_queue_with_retry' );
$dispatch = array( WP_Agent_Action_Scheduler_Runner_Features::class, 'dispatch_on_shutdown' );

$allow      = array( WP_Agent_Action_Scheduler_Runner_Features::class, 'allow_async_runner' );
$allow_hook = 'action_scheduler_allow_async_request_runner';

$unclaimed_due = array(
	'claim_id' => 0,
	'offset'   => -60,
);
$claimed_due   = array(
	'claim_id' => 7,
	'offset'   => -60,
);
$future        = array(
	'claim_id' => 0,
	'offset'   => 3600,
);

// Action Scheduler registers its default queue-runner callback on init.
add_action( 'action_scheduler_run_queue', $default );
$run_queue_count = static function (): int {
	$n = 0;
	foreach ( $GLOBALS['__filters']['action_scheduler_run_queue'] ?? array() as $bucket ) {
		$n += count( $bucket );
	}
	return $n;
};

// 1. Off by default.
smoke_assert( false, WP_Agent_Action_Scheduler_Runner_Policy::base_policy()['async_dispatch_outside_admin'], 'default: async_dispatch_outside_admin is false', $failures, $passes );
smoke_assert( false, WP_Agent_Action_Scheduler_Runner_Policy::base_policy()['retry_transient_claim_deadlocks'], 'default: retry_transient_claim_deadlocks is false', $failures, $passes );
do_action( 'action_scheduler_init' );
smoke_assert( 10, has_action( 'action_scheduler_run_queue', $default ), 'default: AS run callback untouched', $failures, $passes );
smoke_assert( false, has_action( 'action_scheduler_run_queue', $wrapper ), 'default: no retry wrapper registered', $failures, $passes );
smoke_assert( false, has_action( 'shutdown', $dispatch ), 'default: no shutdown dispatch registered', $failures, $passes );
smoke_assert( false, has_filter( $allow_hook, $allow ), 'default: no async allow callback registered', $failures, $passes );
ActionScheduler::$store->pending = array( $claimed_due );
( new ActionScheduler_AsyncRequest_QueueRunner( ActionScheduler::$store ) )->maybe_dispatch();
smoke_assert( 1, ActionScheduler_AsyncRequest_QueueRunner::$dispatches, 'default: AS dispatch behavior unchanged with only claimed due actions', $failures, $passes );
ActionScheduler::$store->pending = array( $unclaimed_due );
smoke_assert( false, WP_Agent_Action_Scheduler_Runner_Features::maybe_dispatch_async_runner(), 'default: direct dispatch call is a no-op', $failures, $passes );

// 2. Enabled (truthy string values are normalized as booleans).
$GLOBALS['__policy'][1] = array(
	'async_dispatch_outside_admin'    => true,
	'retry_transient_claim_deadlocks' => '1',
);
smoke_assert( true, WP_Agent_Action_Scheduler_Runner_Policy::retry_transient_claim_deadlocks(), 'enabled: string "1" normalizes to true', $failures, $passes );
smoke_assert( 1, WP_Agent_Action_Scheduler_Runner_Policy::base_policy()['concurrent_batches'], 'enabled: int keys still normalized', $failures, $passes );
do_action( 'action_scheduler_init' );
do_action( 'action_scheduler_init' );
smoke_assert( false, has_action( 'action_scheduler_run_queue', $default ), 'enabled: default AS run callback removed', $failures, $passes );
smoke_assert( 10, has_action( 'action_scheduler_run_queue', $wrapper ), 'enabled: run-queue callback is the wrapper', $failures, $passes );
smoke_assert( 1, $run_queue_count(), 'enabled: second init does not stack wrappers', $failures, $passes );
smoke_assert( 10, has_action( 'shutdown', $dispatch ), 'enabled: shutdown dispatch registered', $failures, $passes );
smoke_assert( 100, has_filter( $allow_hook, $allow ), 'enabled: async allow callback registered', $failures, $passes );

// 3. Retry semantics.
$runner->calls  = 0;
$runner->script = array( new RuntimeException( 'Deadlock found when trying to get lock; try restarting transaction' ), 7 );
$result         = 'ok';
try {
	WP_Agent_Action_Scheduler_Runner_Features::run_queue_with_retry( 'WP Cron' );
} catch ( Throwable $e ) {
	$result = $e->getMessage();
}
smoke_assert( 'ok', $result, 'retry: deadlock retried and run succeeds', $failures, $passes );
smoke_assert( 2, $runner->calls, 'retry: run invoked twice', $failures, $passes );

$runner->calls  = 0;
$runner->script = array( new RuntimeException( 'Lock wait timeout exceeded; try restarting transaction' ), 3 );
do_action( 'action_scheduler_run_queue', 'Async Request' );
smoke_assert( 2, $runner->calls, 'retry: lock-wait timeout retried through the hook', $failures, $passes );

$runner->calls  = 0;
$runner->script = array( new RuntimeException( 'Something else broke' ), 1 );
$caught         = null;
try {
	WP_Agent_Action_Scheduler_Runner_Features::run_queue_with_retry( 'WP Cron' );
} catch ( RuntimeException $e ) {
	$caught = $e->getMessage();
}
smoke_assert( 'Something else broke', $caught, 'retry: non-deadlock exception rethrown', $failures, $passes );
smoke_assert( 1, $runner->calls, 'retry: non-deadlock exception not retried', $failures, $passes );

$ok = true;
for ( $attempt = 1; $attempt <= 4; $attempt++ ) {
	$delay = WP_Agent_Action_Scheduler_Runner_Features::backoff_delay_ms( $attempt );
	$base  = WP_Agent_Action_Scheduler_Runner_Features::BASE_DELAY_MS * ( 2 ** ( $attempt - 1 ) );
	$ok    = $ok && $delay >= $base && $delay <= $base + WP_Agent_Action_Scheduler_Runner_Features::BASE_DELAY_MS;
}
smoke_assert( true, $ok, 'retry: backoff is exponential with bounded jitter', $failures, $passes );
smoke_assert( 5, WP_Agent_Action_Scheduler_Runner_Features::MAX_ATTEMPTS, 'retry: bounded to 5 attempts', $failures, $passes );

// 4. Shutdown dispatch.
ActionScheduler_AsyncRequest_QueueRunner::$dispatches = 0;
$due_action                                           = ActionScheduler::$store->pending;
ActionScheduler::$store->pending                      = array();
do_action( 'shutdown' );
smoke_assert( 0, ActionScheduler_AsyncRequest_QueueRunner::$dispatches, 'dispatch: skipped without due actions', $failures, $passes );
smoke_assert( true, ActionScheduler::$lock->is_locked( 'async-request-runner' ), 'dispatch: lock taken before the due-actions query, like AS', $failures, $passes );

ActionScheduler::$lock->locked = array();
ActionScheduler::$store->pending = $due_action;
$runner->at_max                = true;
do_action( 'shutdown' );
smoke_assert( 0, ActionScheduler_AsyncRequest_QueueRunner::$dispatches, 'dispatch: skipped at concurrent-batch ceiling', $failures, $passes );

ActionScheduler::$lock->locked = array();
$runner->at_max                = false;
do_action( 'shutdown' );
smoke_assert( 1, ActionScheduler_AsyncRequest_QueueRunner::$dispatches, 'dispatch: fires once with due actions', $failures, $passes );
smoke_assert( true, ActionScheduler::$lock->is_locked( 'async-request-runner' ), 'dispatch: async-request-runner lock set', $failures, $passes );

do_action( 'shutdown' );
smoke_assert( 1, ActionScheduler_AsyncRequest_QueueRunner::$dispatches, 'dispatch: skipped while lock is held', $failures, $passes );

// 5. Async dispatches need an unclaimed due action.
$store      = ActionScheduler::$store;
$dispatches = static function ( array $pending ) use ( $store ): int {
	$store->pending                                       = $pending;
	ActionScheduler_AsyncRequest_QueueRunner::$dispatches = 0;
	// Action Scheduler's own chain: handle() calls maybe_dispatch() directly.
	( new ActionScheduler_AsyncRequest_QueueRunner( $store ) )->maybe_dispatch();
	return ActionScheduler_AsyncRequest_QueueRunner::$dispatches;
};
smoke_assert( 0, $dispatches( array( $claimed_due, $claimed_due, $claimed_due ) ), 'allow: AS chain refused when all due actions are claimed', $failures, $passes );
smoke_assert( 0, $dispatches( array( $claimed_due, $future ) ), 'allow: unclaimed future action does not count as claimable', $failures, $passes );
smoke_assert( 1, $dispatches( array( $claimed_due, $unclaimed_due ) ), 'allow: one unclaimed due action is enough', $failures, $passes );

$store->pending                = array( $claimed_due );
ActionScheduler::$lock->locked = array();
ActionScheduler_AsyncRequest_QueueRunner::$dispatches = 0;
do_action( 'shutdown' );
smoke_assert( 0, ActionScheduler_AsyncRequest_QueueRunner::$dispatches, 'allow: shutdown dispatch refused when all due actions are claimed', $failures, $passes );

// Incoming true with only future actions: refused by the callback itself.
$store->pending = array( $future );
smoke_assert( false, apply_filters( $allow_hook, true ), 'allow: only future actions are refused', $failures, $passes );

$store->pending = array( $unclaimed_due );
$store->queries = 0;
smoke_assert( false, apply_filters( $allow_hook, false ), 'allow: incoming false stays false', $failures, $passes );
smoke_assert( 0, $store->queries, 'allow: incoming false runs no query', $failures, $passes );

// Switched to a blog with the feature off, before any re-init there.
$store->pending       = array( $claimed_due );
$GLOBALS['__blog_id'] = 2;
smoke_assert( true, apply_filters( $allow_hook, true ), 'allow: unchanged on a switched blog with the feature off', $failures, $passes );
$GLOBALS['__blog_id'] = 1;

// 6. Per-blog re-evaluation: blog 2 has the features off, so init restores defaults.
$GLOBALS['__blog_id'] = 2;
do_action( 'action_scheduler_init' );
smoke_assert( 10, has_action( 'action_scheduler_run_queue', $default ), 'blog 2: default AS run callback restored', $failures, $passes );
smoke_assert( false, has_action( 'action_scheduler_run_queue', $wrapper ), 'blog 2: wrapper removed', $failures, $passes );
smoke_assert( false, has_action( 'shutdown', $dispatch ), 'blog 2: shutdown dispatch removed', $failures, $passes );
smoke_assert( false, has_filter( $allow_hook, $allow ), 'blog 2: async allow callback removed', $failures, $passes );

// 7. Dead-process claim recovery.
$recovery       = AgentsAPI\AI\Workflows\WP_Agent_Action_Scheduler_Claim_Recovery::class;
$recovery_hooks = array(
	'action_scheduler_before_process_queue'   => 'recover',
	'action_scheduler_claim_actions_order_by' => 'record_claim',
	'action_scheduler_before_execute'         => 'disown_foreign_execution',
	'action_scheduler_after_process_queue'    => 'forget_finished_claims',
	'shutdown'                                => 'forget_finished_claims',
);
$recovery_count = static function () use ( $recovery, $recovery_hooks ): int {
	$n = 0;
	foreach ( $recovery_hooks as $hook => $method ) {
		$n += false === has_filter( $hook, array( $recovery, $method ) ) ? 0 : 1;
	}
	return $n;
};
smoke_assert( false, WP_Agent_Action_Scheduler_Runner_Policy::base_policy()['recover_dead_process_claims'], 'claim recovery: off by default', $failures, $passes );
smoke_assert( 0, $recovery_count(), 'claim recovery: no hooks while off', $failures, $passes );
$GLOBALS['__policy'][2] = array( 'recover_dead_process_claims' => true );
do_action( 'action_scheduler_init' );
smoke_assert( 5, $recovery_count(), 'claim recovery: hooks registered when enabled', $failures, $passes );
$GLOBALS['__policy'][2] = array();
do_action( 'action_scheduler_init' );
smoke_assert( 0, $recovery_count(), 'claim recovery: hooks removed when disabled again', $failures, $passes );

// Its behavior needs a store shared between processes, so it has its own file.
passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/action-scheduler-claim-recovery-smoke.php' ), $recovery_exit );
smoke_assert( 0, $recovery_exit, 'claim recovery: behavior suite passes', $failures, $passes );

// No reflection on Action Scheduler internals.
$source = (string) file_get_contents( __DIR__ . '/../src/Workflows/class-wp-agent-action-scheduler-runner-features.php' );
smoke_assert( false, (bool) preg_match( '/Reflection(Property|Class)/', $source ), 'no ReflectionProperty / ReflectionClass use', $failures, $passes );

echo "Passed: {$passes}, Failed: " . count( $failures ) . "\n";
exit( count( $failures ) > 0 ? 1 : 0 );

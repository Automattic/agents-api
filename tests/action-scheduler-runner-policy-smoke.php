<?php
/**
 * Pure-PHP smoke test for the single Action Scheduler runner-policy owner.
 *
 * Run with: php tests/action-scheduler-runner-policy-smoke.php
 *
 * Covers:
 *   1. Base policy only: effective values equal the consumer base policy.
 *   2. Base policy plus in-flight branch work: headroom added and capped, batch
 *      size clamped to 1, reaper periods at least the branch reaper window.
 *   3. Multisite-style blog switch: two blog ids with different base policies
 *      yield different effective values.
 *
 * @package AgentsAPI\Tests
 */

defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );

$failures = array();
$passes   = 0;

echo "action-scheduler-runner-policy-smoke\n";

$GLOBALS['__filters'] = array();
$GLOBALS['__blog_id'] = 1;

function add_filter( string $hook, callable $cb, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['__filters'][ $hook ][ $priority ][] = array( $cb, $accepted_args );
}
function add_action( string $hook, callable $cb, int $priority = 10, int $accepted_args = 1 ): void {
	add_filter( $hook, $cb, $priority, $accepted_args );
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
function absint( $value ): int {
	return abs( (int) $value );
}
function get_current_blog_id(): int {
	return (int) $GLOBALS['__blog_id'];
}
function switch_to_blog( int $blog_id ): void {
	$GLOBALS['__blog_id'] = $blog_id;
}

if ( ! class_exists( '\ActionScheduler_Store' ) ) {
	class ActionScheduler_Store {
		const STATUS_PENDING  = 'pending';
		const STATUS_RUNNING  = 'in-progress';
		const STATUS_COMPLETE = 'complete';
		const STATUS_FAILED   = 'failed';
	}
}

$GLOBALS['__as_actions'] = array();
function as_get_scheduled_actions( array $query = array(), string $return_format = 'ids' ) {
	unset( $return_format );
	$hook     = (string) ( $query['hook'] ?? '' );
	$statuses = (array) ( $query['status'] ?? array() );
	$per_page = isset( $query['per_page'] ) ? (int) $query['per_page'] : PHP_INT_MAX;
	$matched  = array();
	foreach ( $GLOBALS['__as_actions'] as $id => $action ) {
		if ( $action['hook'] === $hook && in_array( $action['status'], $statuses, true ) ) {
			$matched[] = $id + 1;
			if ( count( $matched ) >= $per_page ) {
				break;
			}
		}
	}
	return $matched;
}
function smoke_seed( string $hook, string $status, int $count ): void {
	for ( $i = 0; $i < $count; $i++ ) {
		$GLOBALS['__as_actions'][] = array(
			'hook'   => $hook,
			'status' => $status,
		);
	}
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
require_once __DIR__ . '/../src/Workflows/register-workflow-branch-executor.php';

use AgentsAPI\AI\Workflows\WP_Agent_Action_Scheduler_Runner_Policy;
use AgentsAPI\AI\Workflows\WP_Agent_Workflow_Action_Scheduler_Branch_Executor;

$branch_hook = WP_Agent_Workflow_Action_Scheduler_Branch_Executor::BRANCH_HOOK;
$resume_hook = WP_Agent_Workflow_Action_Scheduler_Branch_Executor::RESUME_HOOK;
$max         = WP_Agent_Workflow_Action_Scheduler_Branch_Executor::MAX_BRANCH_CONCURRENCY;
$reaper      = WP_Agent_Action_Scheduler_Runner_Policy::DEFAULT_BRANCH_REAPER_WINDOW;

/** Effective values as Action Scheduler would read them (AS defaults as incoming). */
$effective = static function (): array {
	return array(
		'concurrent_batches' => (int) apply_filters( 'action_scheduler_queue_runner_concurrent_batches', 1 ),
		'batch_size'         => (int) apply_filters( 'action_scheduler_queue_runner_batch_size', 25 ),
		'time_limit'         => (int) apply_filters( 'action_scheduler_queue_runner_time_limit', 30 ),
		'failure_period'     => (int) apply_filters( 'action_scheduler_failure_period', 300 ),
		'timeout_period'     => (int) apply_filters( 'action_scheduler_timeout_period', 300 ),
	);
};

// 0. No consumer policy: no-op on the runner knobs, reaper window applied.
$GLOBALS['__as_actions'] = array();
smoke_assert(
	array(
		'concurrent_batches' => 1,
		'batch_size'         => 25,
		'time_limit'         => 30,
		'failure_period'     => $reaper,
		'timeout_period'     => $reaper,
	),
	$effective(),
	'no consumer policy: AS defaults pass through (periods extended to the reaper window)',
	$failures,
	$passes
);

// Consumer base policies, per blog (Data Machine-style settings on blog 1).
$policies = array(
	1 => array(
		'concurrent_batches' => 3,
		'batch_size'         => 25,
		'time_limit'         => 60,
		'failure_period'     => 7200,
		'timeout_period'     => 7200,
	),
	2 => array(
		'concurrent_batches' => 2,
		'batch_size'         => 10,
		'time_limit'         => 45,
		'failure_period'     => 600,
		'timeout_period'     => 600,
	),
	3 => array(
		'concurrent_batches' => 0,
		'batch_size'         => 'lots',
		'time_limit'         => -5,
		'failure_period'     => null,
		'timeout_period'     => '900',
	),
);
add_filter(
	'agents_api_action_scheduler_runner_policy',
	static function ( $policy, $blog_id ) use ( $policies ) {
		return isset( $policies[ $blog_id ] ) ? array_merge( $policy, $policies[ $blog_id ] ) : $policy;
	},
	10,
	2
);

// 1. Base policy only.
switch_to_blog( 1 );
$GLOBALS['__as_actions'] = array();
smoke_assert( $policies[1], $effective(), 'base only: effective values equal the base policy', $failures, $passes );
smoke_assert( 60, \AgentsAPI\AI\Workflows\WP_Agent_Action_Scheduler_Runner_Policy::positive_int( apply_filters( 'action_scheduler_queue_runner_time_limit', 30 ), 30 ), 'base only: time-limit reader sees the base policy', $failures, $passes );

// 2. Base plus in-flight branch work.
smoke_seed( $branch_hook, ActionScheduler_Store::STATUS_RUNNING, 2 );
smoke_seed( $branch_hook, ActionScheduler_Store::STATUS_PENDING, 3 );
$values = $effective();
smoke_assert( 5, $values['concurrent_batches'], 'in-flight: concurrent_batches raised above base 3 to 5 in-flight branches', $failures, $passes );
smoke_assert( 1, $values['batch_size'], 'in-flight: batch_size clamped to 1', $failures, $passes );
smoke_assert( 60, $values['time_limit'], 'in-flight: time_limit stays at base', $failures, $passes );
smoke_assert( 7200, $values['failure_period'], 'in-flight: failure_period keeps a base longer than the reaper window', $failures, $passes );

smoke_seed( $branch_hook, ActionScheduler_Store::STATUS_PENDING, $max * 2 );
smoke_seed( $resume_hook, ActionScheduler_Store::STATUS_PENDING, 1 );
smoke_assert( $max + 1, $effective()['concurrent_batches'], 'in-flight: branch headroom capped at MAX_BRANCH_CONCURRENCY plus additive resume slot', $failures, $passes );

switch_to_blog( 2 );
$values = $effective();
smoke_assert( $reaper, $values['failure_period'], 'in-flight: failure_period raised to at least the reaper window', $failures, $passes );
smoke_assert( $reaper, $values['timeout_period'], 'in-flight: timeout_period raised to at least the reaper window', $failures, $passes );
smoke_assert( 1, $values['batch_size'], 'in-flight: batch_size clamp overrides a lower base too', $failures, $passes );

// 3. Multisite-style blog switch with no workload in flight.
$GLOBALS['__as_actions'] = array();
switch_to_blog( 1 );
$blog_one = $effective();
switch_to_blog( 2 );
$blog_two = $effective();
smoke_assert( 3, $blog_one['concurrent_batches'], 'blog 1: concurrent_batches from blog 1 base', $failures, $passes );
smoke_assert( 2, $blog_two['concurrent_batches'], 'blog 2: concurrent_batches from blog 2 base', $failures, $passes );
smoke_assert( 25, $blog_one['batch_size'], 'blog 1: batch_size from blog 1 base', $failures, $passes );
smoke_assert( 10, $blog_two['batch_size'], 'blog 2: batch_size from blog 2 base', $failures, $passes );
smoke_assert( 60, $blog_one['time_limit'], 'blog 1: time_limit from blog 1 base', $failures, $passes );
smoke_assert( 45, $blog_two['time_limit'], 'blog 2: time_limit from blog 2 base', $failures, $passes );
smoke_assert( true, $blog_one !== $blog_two, 'blog switch: different base policies yield different effective values', $failures, $passes );

// Invalid values fall back to defaults.
switch_to_blog( 3 );
smoke_assert(
	array(
		'concurrent_batches' => 1,
		'batch_size'         => 25,
		'time_limit'         => 30,
		'failure_period'     => $reaper,
		'timeout_period'     => $reaper,
	),
	$effective(),
	'invalid base values (non-positive / non-numeric) fall back to defaults',
	$failures,
	$passes
);

echo "Passed: {$passes}, Failed: " . count( $failures ) . "\n";
exit( count( $failures ) > 0 ? 1 : 0 );

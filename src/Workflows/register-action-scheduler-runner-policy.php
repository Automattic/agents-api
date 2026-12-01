<?php
/**
 * Single registration point for Agents API's Action Scheduler runner policy.
 *
 * This is the ONLY file in Agents API that adds callbacks to Action Scheduler's
 * queue-runner and reaper filters:
 *
 *   - `action_scheduler_queue_runner_concurrent_batches`
 *   - `action_scheduler_queue_runner_batch_size`
 *   - `action_scheduler_queue_runner_time_limit`
 *   - `action_scheduler_failure_period`
 *   - `action_scheduler_timeout_period`
 *
 * Every callback delegates to {@see WP_Agent_Action_Scheduler_Runner_Policy},
 * which composes the consumer's base policy
 * (`agents_api_action_scheduler_runner_policy`, resolved per call for the current
 * blog) with the workflow executor's in-flight workload adjustments. Consumers
 * should supply a base policy instead of hooking these filters directly, so the
 * two sides compose rather than overwrite each other.
 *
 * Registered UNCONDITIONALLY (not gated on Action Scheduler being available):
 * these filters only fire from inside Action Scheduler's own queue runner and
 * QueueCleaner, so they are inert on a no-AS install, and registering at load
 * avoids a plugin-load-order race where AS loading after agents-api would leave
 * the filters unregistered. The policy class itself loads lazily on first call.
 *
 * @package AgentsAPI
 * @since   0.6.0
 */

namespace AgentsAPI\AI\Workflows;

defined( 'ABSPATH' ) || exit;

/**
 * Return the runner-policy class name, loading it when no autoloader is present.
 *
 * @return class-string<WP_Agent_Action_Scheduler_Runner_Policy>
 */
function agents_api_action_scheduler_runner_policy_class(): string {
	if ( ! class_exists( WP_Agent_Action_Scheduler_Runner_Policy::class ) ) {
		require_once __DIR__ . '/class-wp-agent-action-scheduler-runner-policy.php';
	}
	return WP_Agent_Action_Scheduler_Runner_Policy::class;
}

/**
 * Read the effective queue-runner time limit the way Action Scheduler does
 * (through its filter chain), for callers that size their own claim windows.
 *
 * @return int Seconds; Action Scheduler's default (30) when the value is not positive.
 */
function agents_api_runner_policy_time_limit(): int {
	$policy = agents_api_action_scheduler_runner_policy_class();
	return $policy::positive_int(
		apply_filters( 'action_scheduler_queue_runner_time_limit', $policy::DEFAULTS['time_limit'] ),
		$policy::DEFAULTS['time_limit']
	);
}

// Runner knobs at priority 100 so the composed value runs after most direct
// callers; reaper windows at priority 20. Both unchanged from the previous
// registrations in register-workflow-branch-executor.php.
add_filter(
	'action_scheduler_queue_runner_concurrent_batches',
	static function ( $batches ) {
		return agents_api_action_scheduler_runner_policy_class()::concurrent_batches( $batches );
	},
	100
);
add_filter(
	'action_scheduler_queue_runner_batch_size',
	static function ( $batch_size ) {
		return agents_api_action_scheduler_runner_policy_class()::batch_size( $batch_size );
	},
	100
);
add_filter(
	'action_scheduler_queue_runner_time_limit',
	static function ( $time_limit ) {
		return agents_api_action_scheduler_runner_policy_class()::time_limit( $time_limit );
	},
	100
);
add_filter(
	'action_scheduler_failure_period',
	static function ( $period ) {
		return agents_api_action_scheduler_runner_policy_class()::failure_period( $period );
	},
	20
);
add_filter(
	'action_scheduler_timeout_period',
	static function ( $period ) {
		return agents_api_action_scheduler_runner_policy_class()::timeout_period( $period );
	},
	20
);

<?php
/**
 * Pure-PHP smoke test for canonical task execution abilities.
 *
 * Run with: php tests/task-execution-smoke.php
 *
 * @package AgentsAPI\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

$failures = array();
$passes   = 0;

echo "task-execution-smoke\n";

require_once __DIR__ . '/agents-api-smoke-helpers.php';

$GLOBALS['__agents_api_smoke_abilities']  = array();
$GLOBALS['__agents_api_smoke_categories'] = array();
$GLOBALS['__agents_api_smoke_options']    = array();

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): array { return $this->data; }
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( string $capability ): bool {
		return ! empty( $GLOBALS['__agents_api_smoke_caps'][ $capability ] );
	}
} else {
	add_filter(
		'user_has_cap',
		static function ( array $allcaps ): array {
			$allcaps['manage_options'] = true;
			return $allcaps;
		}
	);
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int {
		return (int) ( $GLOBALS['__agents_api_smoke_user_id'] ?? 0 );
	}
}

if ( ! function_exists( 'wp_has_ability_category' ) ) {
	function wp_has_ability_category( string $category ): bool {
		return isset( $GLOBALS['__agents_api_smoke_categories'][ $category ] );
	}
}

if ( ! function_exists( 'wp_register_ability_category' ) ) {
	function wp_register_ability_category( string $category, array $args ): void {
		$GLOBALS['__agents_api_smoke_categories'][ $category ] = $args;
	}
}

if ( ! function_exists( 'wp_has_ability' ) ) {
	function wp_has_ability( string $ability ): bool {
		return isset( $GLOBALS['__agents_api_smoke_abilities'][ $ability ] );
	}
}

if ( ! function_exists( 'wp_register_ability' ) ) {
	function wp_register_ability( string $ability, array $args ): void {
		$GLOBALS['__agents_api_smoke_abilities'][ $ability ] = $args;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $option, $default = false ) {
		return $GLOBALS['__agents_api_smoke_options'][ $option ] ?? $default;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $option, $value, $autoload = null ): bool {
		unset( $autoload );
		$GLOBALS['__agents_api_smoke_options'][ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'add_option' ) ) {
	function add_option( string $option, $value = '', $deprecated = '', $autoload = 'yes' ): bool {
		unset( $deprecated, $autoload );
		if ( isset( $GLOBALS['__agents_api_smoke_options'][ $option ] ) ) {
			return false;
		}
		$GLOBALS['__agents_api_smoke_options'][ $option ] = $value;
		return true;
	}
}

/**
 * Resolve a registered ability's output schema in either backend.
 *
 * @param string $ability Ability slug.
 * @return array Output schema, or empty array when unavailable.
 */
function task_execution_smoke_output_schema( string $ability ): array {
	if ( isset( $GLOBALS['__agents_api_smoke_abilities'][ $ability ]['output_schema'] ) ) {
		return (array) $GLOBALS['__agents_api_smoke_abilities'][ $ability ]['output_schema'];
	}

	if ( function_exists( 'wp_get_ability' ) ) {
		$resolved = wp_get_ability( $ability );
		if ( null !== $resolved ) {
			return (array) $resolved->get_output_schema();
		}
	}

	return array();
}

agents_api_smoke_require_module();

do_action( 'wp_abilities_api_categories_init' );
do_action( 'wp_abilities_api_init' );

$GLOBALS['__agents_api_smoke_caps']    = array( 'read' => true );
$GLOBALS['__agents_api_smoke_user_id'] = 123;
$task_read_permission                  = 'AgentsAPI\AI\Tasks\agents_task_read_permission';
$task_run_permission                   = 'AgentsAPI\AI\Tasks\agents_run_task_permission';
$task_cancel_permission                = 'AgentsAPI\AI\Tasks\agents_cancel_task_run_permission';

agents_api_smoke_assert_equals( true, call_user_func( $task_read_permission, array( 'session_id' => 'task-session-1', 'run_id' => 'task-run-1' ) ), 'read-only user can read task run status', $failures, $passes );
agents_api_smoke_assert_equals( false, call_user_func( $task_run_permission, array( 'task' => array( 'id' => 'task-1' ), 'session_id' => 'task-session-1', 'run_id' => 'task-run-1' ) ), 'read-only user cannot queue task run by id alone', $failures, $passes );
agents_api_smoke_assert_equals( false, call_user_func( $task_cancel_permission, array( 'session_id' => 'task-session-1', 'run_id' => 'task-run-1' ) ), 'read-only user cannot cancel task run by id alone', $failures, $passes );
agents_api_smoke_assert_equals( false, call_user_func( $task_run_permission, array( 'task' => array( 'id' => 'task-1' ), 'session_id' => 'task-session-1', 'run_id' => 'task-run-1', 'session_owner' => array( 'type' => 'user', 'key' => '123' ) ) ), 'session_owner input alone does not permit a task run', $failures, $passes );
$allow_run_task = static fn( bool $allowed, array $input ): bool => $allowed || 'task-host-approved' === ( $input['task']['id'] ?? '' );
add_filter( 'agents_run_task_permission', $allow_run_task, 10, 2 );
agents_api_smoke_assert_equals( true, call_user_func( $task_run_permission, array( 'task' => array( 'id' => 'task-host-approved' ) ) ), 'host filter can permit a task run', $failures, $passes );
agents_api_smoke_assert_equals( false, call_user_func( $task_cancel_permission, array( 'session_id' => 'task-session-1', 'run_id' => 'task-run-1', 'session_owner' => array( 'type' => 'user', 'key' => '123' ) ) ), 'self-asserted owner cannot cancel a run with no stored owner', $failures, $passes );
$GLOBALS['__agents_api_smoke_caps']['manage_options'] = true;
agents_api_smoke_assert_equals( true, call_user_func( $task_run_permission, array( 'task' => array( 'id' => 'task-1' ), 'session_id' => 'task-session-1', 'run_id' => 'task-run-1' ) ), 'manager can queue task run without owner claim', $failures, $passes );
agents_api_smoke_assert_equals( true, call_user_func( $task_cancel_permission, array( 'session_id' => 'task-session-1', 'run_id' => 'task-run-1' ) ), 'manager can cancel task run without owner claim', $failures, $passes );

agents_api_smoke_assert_equals( true, wp_has_ability( AgentsAPI\AI\Tasks\AGENTS_RUN_TASK_ABILITY ), 'run-task ability registers', $failures, $passes );
agents_api_smoke_assert_equals( true, wp_has_ability( AgentsAPI\AI\Tasks\AGENTS_LIST_EXECUTION_TARGETS_ABILITY ), 'list-execution-targets ability registers', $failures, $passes );
agents_api_smoke_assert_equals( true, wp_has_ability( AgentsAPI\AI\Tasks\AGENTS_GET_TASK_RUN_ABILITY ), 'get-task-run ability registers', $failures, $passes );
agents_api_smoke_assert_equals( true, wp_has_ability( AgentsAPI\AI\Tasks\AGENTS_CANCEL_TASK_RUN_ABILITY ), 'cancel-task-run ability registers', $failures, $passes );

$no_executor = AgentsAPI\AI\Tasks\agents_run_task(
	array(
		'task' => array(
			'id'           => 'task-no-executor',
			'instructions' => 'Do something generic.',
		),
	)
);
agents_api_smoke_assert_equals( true, $no_executor instanceof WP_Error, 'no executor returns typed error', $failures, $passes );
agents_api_smoke_assert_equals( 'agents_task_no_handler', $no_executor->get_error_code(), 'no executor error code is typed', $failures, $passes );

$captured_input  = array();
$captured_target = array();
add_filter(
	'wp_agent_execution_targets',
	static function ( array $targets ): array {
		$targets[] = array(
			'id'               => 'fake-executor',
			'label'            => 'Fake Executor',
			'kind'             => 'test',
			'capabilities'     => array( 'test.run', 'artifacts.reference' ),
			'resource_classes' => array( 'generic', 'test' ),
			'metadata'         => array( 'provider' => 'smoke' ),
		);
		return $targets;
	}
);
add_filter(
	'wp_agent_task_handler',
	static function ( $handler, array $input, array $target ) use ( &$captured_input, &$captured_target ) {
		if ( null !== $handler ) {
			return $handler;
		}

		$captured_input  = $input;
		$captured_target = $target;
		return static function ( array $runtime_input, array $runtime_target ): array {
			return array(
				'run_id'            => 'executor-controlled-run',
				'session_id'        => 'executor-controlled-session',
				'executor_id'       => 'executor-controlled-id',
				'owner'             => array( 'type' => 'user', 'key' => '456' ),
				'status'            => 'succeeded',
				'execution_metrics' => array(
					'environment'         => 'test',
					'wall_time_ms'        => '42',
					'startup_time_ms'     => 7,
					'tool_call_count'     => 2,
					'per_tool_timings_ms' => array( 'inspect' => '11' ),
					'payload_bytes_in'    => 100,
					'payload_bytes_out'   => 200,
					'artifact_bytes'      => 300,
					'quality_signals'     => array( 'confidence' => 'high' ),
					'raw_refs'            => array(
						array(
							'id'   => 'metrics-raw-1',
							'type' => 'trace',
						),
					),
				),
				'artifact_refs'     => array(
					array(
						'id'   => 'artifact-1',
						'type' => 'log',
					),
				),
				'diagnostics'       => array( 'summary' => 'ok' ),
				'events'            => array(
					array(
						'id'   => 'evt-1',
						'type' => 'completed',
					),
				),
				'provenance'        => array( 'source' => 'fake', 'api_key' => 'secret-key' ),
				'output'            => array( 'answer' => 'done', 'token' => 'secret-token' ),
				'metadata'          => array( 'token' => 'secret-token', 'safe' => 'yes' ),
			);
		};
	},
	10,
	3
);

$targets = AgentsAPI\AI\Tasks\agents_list_execution_targets(
	array(
		'resource_class'        => 'test',
		'required_capabilities' => array( 'test.run' ),
	)
);
agents_api_smoke_assert_equals( 'fake-executor', $targets['targets'][0]['id'] ?? null, 'list-execution-targets filters registered target', $failures, $passes );

$result = AgentsAPI\AI\Tasks\agents_run_task(
	array(
		'task'      => array(
			'id'           => 'task-1',
			'instructions' => 'Run the fake task.',
		),
		'placement' => array(
			'preferred_target'      => 'fake-executor',
			'resource_class'        => 'test',
			'required_capabilities' => array( 'test.run' ),
		),
	)
);
agents_api_smoke_assert_equals( 'agents-api/task-input/v1', $captured_input['schema'] ?? null, 'run-task normalizes task input schema', $failures, $passes );
agents_api_smoke_assert_equals( 'agents-api/execution-placement/v1', $captured_input['placement']['schema'] ?? null, 'run-task normalizes placement schema', $failures, $passes );
agents_api_smoke_assert_equals( 'fake-executor', $captured_target['id'] ?? null, 'run-task dispatches selected target', $failures, $passes );
agents_api_smoke_assert_equals( 'agents-api/task-result/v1', $result['schema'] ?? null, 'run-task returns result envelope schema', $failures, $passes );
agents_api_smoke_assert_equals( 'succeeded', $result['status'] ?? null, 'run-task normalizes task result status', $failures, $passes );
agents_api_smoke_assert_equals( 'fake-executor', $result['executor_id'] ?? null, 'run-task preserves executor id', $failures, $passes );
agents_api_smoke_assert_equals( $captured_input['run_id'] ?? null, $result['run_id'] ?? null, 'executor cannot replace canonical run id', $failures, $passes );
agents_api_smoke_assert_equals( $captured_input['session_id'] ?? null, $result['session_id'] ?? null, 'executor cannot replace canonical session id', $failures, $passes );
agents_api_smoke_assert_equals( 'object', task_execution_smoke_output_schema( AgentsAPI\AI\Tasks\AGENTS_RUN_TASK_ABILITY )['properties']['execution_metrics']['type'] ?? null, 'run-task result schema allows execution metrics', $failures, $passes );
agents_api_smoke_assert_equals( 'agents-api/execution-metrics/v1', $result['execution_metrics']['schema'] ?? null, 'run-task normalizes execution metrics schema', $failures, $passes );
agents_api_smoke_assert_equals( 'test', $result['execution_metrics']['environment'] ?? null, 'run-task preserves metrics environment', $failures, $passes );
agents_api_smoke_assert_equals( 'fake-executor', $result['execution_metrics']['executor_id'] ?? null, 'run-task fills metrics executor id', $failures, $passes );
agents_api_smoke_assert_equals( 42, $result['execution_metrics']['wall_time_ms'] ?? null, 'run-task normalizes metrics wall time', $failures, $passes );
agents_api_smoke_assert_equals( 11, $result['execution_metrics']['per_tool_timings_ms']['inspect'] ?? null, 'run-task normalizes per-tool timing metrics', $failures, $passes );
agents_api_smoke_assert_equals( 'artifact-1', $result['artifact_refs'][0]['id'] ?? null, 'run-task preserves artifact refs', $failures, $passes );

$dispatched_run = AgentsAPI\AI\Tasks\WP_Agent_Task_Run_Control::get_run( $result['run_id'] );
agents_api_smoke_assert_equals( 'user', $dispatched_run['owner']['type'] ?? null, 'run-task binds run to authenticated principal type', $failures, $passes );
agents_api_smoke_assert_equals( '123', $dispatched_run['owner']['key'] ?? null, 'run-task binds run to authenticated principal id', $failures, $passes );

$stored = AgentsAPI\AI\Tasks\agents_get_task_run(
	array(
		'session_id' => $result['session_id'],
		'run_id'     => $result['run_id'],
	)
);
agents_api_smoke_assert_equals( 'succeeded', $stored['status'] ?? null, 'get-task-run reads stored normalized result', $failures, $passes );
agents_api_smoke_assert_equals( 'agents-api/execution-metrics/v1', $stored['execution_metrics']['schema'] ?? null, 'get-task-run preserves stored metrics schema', $failures, $passes );
agents_api_smoke_assert_equals( 300, $stored['execution_metrics']['artifact_bytes'] ?? null, 'get-task-run preserves stored metrics artifact bytes', $failures, $passes );
agents_api_smoke_assert_equals( 'metrics-raw-1', $stored['execution_metrics']['raw_refs'][0]['id'] ?? null, 'get-task-run preserves stored metrics raw refs', $failures, $passes );
agents_api_smoke_assert_equals( 'secret-token', $stored['metadata']['token'] ?? null, 'manager get-task-run keeps full operator metadata', $failures, $passes );

$GLOBALS['__agents_api_smoke_caps']['manage_options'] = false;
$observer_stored = AgentsAPI\AI\Tasks\agents_get_task_run(
	array(
		'session_id' => $result['session_id'],
		'run_id'     => $result['run_id'],
	)
);
agents_api_smoke_assert_equals( 'yes', $observer_stored['metadata']['safe'] ?? null, 'observer get-task-run preserves safe metadata', $failures, $passes );
agents_api_smoke_assert_equals( '[redacted]', $observer_stored['metadata']['token'] ?? null, 'observer get-task-run redacts metadata secrets', $failures, $passes );
agents_api_smoke_assert_equals( true, $observer_stored['provenance']['redacted'] ?? false, 'observer get-task-run redacts provenance', $failures, $passes );
agents_api_smoke_assert_equals( true, $observer_stored['output']['redacted'] ?? false, 'observer get-task-run redacts output', $failures, $passes );
$GLOBALS['__agents_api_smoke_caps']['manage_options'] = true;

AgentsAPI\AI\Tasks\WP_Agent_Task_Run_Control::start_run( 'task-run-cancel', 'task-session-cancel', 'fake-executor' );
$cancelled = AgentsAPI\AI\Tasks\agents_cancel_task_run(
	array(
		'session_id' => 'task-session-cancel',
		'run_id'     => 'task-run-cancel',
	)
);
agents_api_smoke_assert_equals( 'cancelling', $cancelled['status'] ?? null, 'cancel-task-run marks running runs as cancelling', $failures, $passes );
agents_api_smoke_assert_equals( true, $cancelled['cancelled'] ?? null, 'cancel-task-run reports cancellation accepted', $failures, $passes );

// Ownership is authorized against the run's stored owner, not client-asserted input.
$GLOBALS['__agents_api_smoke_caps']['manage_options'] = false;
$GLOBALS['__agents_api_smoke_user_id']                = 123;
AgentsAPI\AI\Tasks\WP_Agent_Task_Run_Control::start_run( 'task-run-owned', 'task-session-owned', 'fake-executor', array(), array( 'type' => 'user', 'key' => '123' ) );

agents_api_smoke_assert_equals( true, call_user_func( $task_cancel_permission, array( 'session_id' => 'task-session-owned', 'run_id' => 'task-run-owned' ) ), 'stored owner can cancel their own run', $failures, $passes );

$owner_read = AgentsAPI\AI\Tasks\agents_get_task_run( array( 'session_id' => 'task-session-owned', 'run_id' => 'task-run-owned' ) );
agents_api_smoke_assert_equals( 'task-run-owned', $owner_read['run_id'] ?? null, 'stored owner can read their own run', $failures, $passes );

// A different read user cannot cancel or read another principal's run, even with a self-asserted owner claim.
$GLOBALS['__agents_api_smoke_user_id'] = 456;
agents_api_smoke_assert_equals( false, call_user_func( $task_cancel_permission, array( 'session_id' => 'task-session-owned', 'run_id' => 'task-run-owned', 'session_owner' => array( 'type' => 'user', 'key' => '456' ) ) ), 'non-owner read user cannot cancel another principal run', $failures, $passes );

$duplicate = AgentsAPI\AI\Tasks\agents_run_task(
	array(
		'task'          => array( 'id' => 'task-duplicate-run' ),
		'session_id'    => 'task-session-owned',
		'run_id'        => 'task-run-owned',
		'session_owner' => array( 'type' => 'user', 'key' => '456' ),
		'placement'     => array( 'preferred_target' => 'fake-executor' ),
	)
);
agents_api_smoke_assert_equals( 'agents_task_run_already_started', $duplicate instanceof WP_Error ? $duplicate->get_error_code() : null, 'duplicate run id is rejected before executor dispatch', $failures, $passes );
$still_owned = AgentsAPI\AI\Tasks\WP_Agent_Task_Run_Control::get_run( 'task-run-owned' );
agents_api_smoke_assert_equals( '123', $still_owned['owner']['key'] ?? null, 'duplicate run id cannot replace stored owner', $failures, $passes );

$concurrent_run_id = 'task-run-concurrent-claim';
$GLOBALS['__agents_api_smoke_options']['agents_api_task_run_control_claim_' . md5( $concurrent_run_id )] = 'claimed-by-another-request';
$concurrent_loser = AgentsAPI\AI\Tasks\WP_Agent_Task_Run_Control::start_run( $concurrent_run_id, 'task-session-concurrent', 'fake-executor', array(), array( 'type' => 'user', 'key' => '456' ) );
agents_api_smoke_assert_equals( 'agents_task_run_already_started', $concurrent_loser instanceof WP_Error ? $concurrent_loser->get_error_code() : null, 'atomic run claim admits only the winning request', $failures, $passes );
agents_api_smoke_assert_equals( null, AgentsAPI\AI\Tasks\WP_Agent_Task_Run_Control::get_run( $concurrent_run_id ), 'losing atomic claim does not overwrite task state', $failures, $passes );

$cross_read = AgentsAPI\AI\Tasks\agents_get_task_run( array( 'session_id' => 'task-session-owned', 'run_id' => 'task-run-owned' ) );
agents_api_smoke_assert_equals( true, $cross_read instanceof WP_Error, 'non-owner read user cannot read another principal run', $failures, $passes );
agents_api_smoke_assert_equals( 'agents_task_run_not_found', $cross_read->get_error_code(), 'cross-principal read fails closed with generic not_found', $failures, $passes );

// Managers still bypass ownership for both read and cancel.
$GLOBALS['__agents_api_smoke_caps']['manage_options'] = true;
agents_api_smoke_assert_equals( true, call_user_func( $task_cancel_permission, array( 'session_id' => 'task-session-owned', 'run_id' => 'task-run-owned' ) ), 'manager can cancel any stored run', $failures, $passes );
$manager_read = AgentsAPI\AI\Tasks\agents_get_task_run( array( 'session_id' => 'task-session-owned', 'run_id' => 'task-run-owned' ) );
agents_api_smoke_assert_equals( 'task-run-owned', $manager_read['run_id'] ?? null, 'manager can read any stored run', $failures, $passes );
$GLOBALS['__agents_api_smoke_user_id'] = 123;

$external_status_handler = static function ( $handler, array $input ): callable {
	unset( $handler );
	return static function () use ( $input ): array {
		return array(
			'run_id'      => $input['run_id'],
			'session_id'  => $input['session_id'],
			'executor_id' => 'external-executor',
			'status'      => 'running',
			'owner'       => array( 'type' => 'user', 'key' => '123' ),
		);
	};
};
add_filter( 'wp_agent_task_run_status_handler', $external_status_handler, 10, 2 );
$GLOBALS['__agents_api_smoke_caps']['manage_options'] = false;
$external_owner_read = AgentsAPI\AI\Tasks\agents_get_task_run( array( 'session_id' => 'external-session', 'run_id' => 'external-run' ) );
agents_api_smoke_assert_equals( 'external-run', $external_owner_read['run_id'] ?? null, 'external status backend owner can read their run', $failures, $passes );
agents_api_smoke_assert_equals( true, call_user_func( $task_cancel_permission, array( 'session_id' => 'external-session', 'run_id' => 'external-run' ) ), 'external status backend owner can cancel their run', $failures, $passes );
$GLOBALS['__agents_api_smoke_user_id'] = 456;
$external_cross_read = AgentsAPI\AI\Tasks\agents_get_task_run( array( 'session_id' => 'external-session', 'run_id' => 'external-run' ) );
agents_api_smoke_assert_equals( 'agents_task_run_not_found', $external_cross_read instanceof WP_Error ? $external_cross_read->get_error_code() : null, 'external status backend rejects cross-principal reads', $failures, $passes );
agents_api_smoke_assert_equals( false, call_user_func( $task_cancel_permission, array( 'session_id' => 'external-session', 'run_id' => 'external-run' ) ), 'external status backend rejects cross-principal cancellation', $failures, $passes );
$GLOBALS['__agents_api_smoke_user_id']                = 123;
$GLOBALS['__agents_api_smoke_caps']['manage_options'] = true;

add_filter(
	'wp_agent_task_handler',
	static function (): callable {
		return static fn(): string => 'bad-result';
	},
	1,
	3
);

$invalid = AgentsAPI\AI\Tasks\agents_run_task(
	array(
		'task'      => array( 'id' => 'task-invalid-result' ),
		'placement' => array( 'preferred_target' => 'fake-executor' ),
	)
);
agents_api_smoke_assert_equals( true, $invalid instanceof WP_Error, 'invalid executor result returns typed error', $failures, $passes );
agents_api_smoke_assert_equals( 'agents_task_invalid_result', $invalid->get_error_code(), 'invalid executor result error code is typed', $failures, $passes );

agents_api_smoke_finish( 'task execution', $failures, $passes );

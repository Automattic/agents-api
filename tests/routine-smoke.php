<?php
/**
 * Pure-PHP smoke for the Routines substrate.
 *
 * Run with: php tests/routine-smoke.php
 *
 * @package AgentsAPI\Tests
 */

defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );

$failures = array();
$passes   = 0;

echo "routine-smoke\n";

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

function smoke_assert_throws( callable $fn, string $message_substring, string $name, array &$failures, int &$passes ): void {
	try {
		$fn();
	} catch ( \Throwable $e ) {
		if ( false === strpos( $e->getMessage(), $message_substring ) ) {
			$failures[] = $name;
			echo "  FAIL {$name}\n";
			echo '    expected substring: ' . $message_substring . "\n";
			echo '    actual message:     ' . $e->getMessage() . "\n";
			return;
		}
		++$passes;
		echo "  PASS {$name}\n";
		return;
	}
	$failures[] = $name;
	echo "  FAIL {$name} (no exception thrown)\n";
}

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $str ) {
		$str = strtolower( (string) $str );
		$str = preg_replace( '/[^a-z0-9_-]+/', '-', $str ) ?? '';
		return trim( $str, '-' );
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) { return $s; }
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
}
$GLOBALS['smoke_dispatched'] = array();
$GLOBALS['routine_as_calls'] = array();
if ( ! function_exists( 'do_action' ) ) {
	function do_action( string $hook, ...$args ): void {
		// Capturing shim — append every fired hook + its first arg (routines
		// always pass the WP_Agent_Routine object as the only payload). The
		// registry's lifecycle verbs assert on this from section 6 onwards.
		$GLOBALS['smoke_dispatched'][] = array( 'hook' => $hook, 'arg' => $args[0] ?? null );
	}
} elseif ( function_exists( 'add_action' ) ) {
	// Real WordPress: the lifecycle verbs fire real actions, so capture them
	// with real listeners into the same dispatch log the assertions read.
	foreach ( array( 'wp_agent_routine_paused', 'wp_agent_routine_resumed', 'wp_agent_routine_run_now_requested' ) as $routine_lifecycle_hook ) {
		add_action(
			$routine_lifecycle_hook,
			static function ( $routine = null ) use ( $routine_lifecycle_hook ): void {
				$GLOBALS['smoke_dispatched'][] = array( 'hook' => $routine_lifecycle_hook, 'arg' => $routine );
			}
		);
	}
}
if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
	function as_schedule_recurring_action( int $start, int $interval, string $hook, array $args = array(), string $group = '' ): int {
		$GLOBALS['routine_as_calls'][] = array( 'fn' => 'recurring', 'hook' => $hook, 'args' => $args, 'group' => $group, 'interval' => $interval );
		return count( $GLOBALS['routine_as_calls'] );
	}
}
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string(): string {
		return 'America/New_York';
	}
}
if ( ! function_exists( 'as_schedule_single_action' ) ) {
	function as_schedule_single_action( int $start, string $hook, array $args = array(), string $group = '' ): int {
		$GLOBALS['routine_as_calls'][] = array( 'fn' => 'single', 'hook' => $hook, 'args' => $args, 'group' => $group, 'start' => $start );
		return count( $GLOBALS['routine_as_calls'] );
	}
}
if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
	function as_unschedule_all_actions( string $hook, array $args = array(), string $group = '' ): int {
		$GLOBALS['routine_as_calls'][] = array( 'fn' => 'unschedule', 'hook' => $hook, 'args' => $args, 'group' => $group );
		return 1;
	}
}
if ( ! function_exists( 'as_enqueue_async_action' ) ) {
	function as_enqueue_async_action( string $hook, array $args = array(), string $group = '' ): int {
		$GLOBALS['routine_as_calls'][] = array( 'fn' => 'enqueue', 'hook' => $hook, 'args' => $args, 'group' => $group );
		return count( $GLOBALS['routine_as_calls'] );
	}
}

require_once __DIR__ . '/fixtures/load-cron-expression.php';
require_once __DIR__ . '/../src/Routines/class-wp-agent-routine.php';
require_once __DIR__ . '/../src/Routines/class-wp-agent-routine-cron.php';
require_once __DIR__ . '/../src/Routines/class-wp-agent-routine-option-lock.php';
require_once __DIR__ . '/../src/Routines/interface-wp-agent-routine-backend.php';
require_once __DIR__ . '/../src/Routines/class-wp-agent-routine-registry.php';
require_once __DIR__ . '/../src/Routines/class-wp-agent-routine-action-scheduler-bridge.php';

use AgentsAPI\AI\Routines\WP_Agent_Routine;
use AgentsAPI\AI\Routines\WP_Agent_Routine_Action_Scheduler_Bridge;
use AgentsAPI\AI\Routines\WP_Agent_Routine_Registry;

WP_Agent_Routine_Registry::reset();

// 1. Construction with `interval` trigger.
$routine = new WP_Agent_Routine(
	'lunar-monitor',
	array(
		'label'    => 'Lunar Monitor',
		'agent'    => 'commander',
		'interval' => 3600,
		'prompt'   => 'Status check.',
	)
);
smoke_assert( 'lunar-monitor', $routine->get_id(), 'interval routine: id', $failures, $passes );
smoke_assert( 'commander', $routine->get_agent_slug(), 'interval routine: agent', $failures, $passes );
smoke_assert( WP_Agent_Routine::TRIGGER_INTERVAL, $routine->get_trigger_type(), 'interval routine: trigger type', $failures, $passes );
smoke_assert( 3600, $routine->get_interval_seconds(), 'interval routine: seconds', $failures, $passes );
smoke_assert( '', $routine->get_expression(), 'interval routine: expression empty', $failures, $passes );
smoke_assert( 'routine:lunar-monitor', $routine->get_session_id(), 'session_id defaults to routine: prefix + id', $failures, $passes );

// 2. Construction with `expression` trigger.
$cron_routine = new WP_Agent_Routine(
	'nightly-digest',
	array(
		'agent'      => 'commander',
		'expression' => '0 9 * * *',
		'session_id' => 'custom-session',
	)
);
smoke_assert( WP_Agent_Routine::TRIGGER_EXPRESSION, $cron_routine->get_trigger_type(), 'cron routine: trigger type', $failures, $passes );
smoke_assert( '0 9 * * *', $cron_routine->get_expression(), 'cron routine: expression', $failures, $passes );
smoke_assert( 0, $cron_routine->get_interval_seconds(), 'cron routine: interval zero', $failures, $passes );
smoke_assert( 'custom-session', $cron_routine->get_session_id(), 'cron routine: explicit session_id honoured', $failures, $passes );

smoke_assert( 'America/New_York', $cron_routine->get_timezone(), "cron routine: the site's timezone is the default", $failures, $passes );
smoke_assert( '', $routine->get_timezone(), 'interval routine: no timezone', $failures, $passes );

// 3. Validation failures.
foreach (
	array(
		'applies to `expression` routines' => array( 'interval' => 60, 'timezone' => 'UTC' ),
		'is not a known timezone'          => array( 'expression' => '0 9 * * *', 'timezone' => 'Mars/Olympus' ),
		'is not a cron expression'         => array( 'expression' => 'every monday' ),
	) as $message => $args
) {
	smoke_assert_throws( static fn() => new WP_Agent_Routine( 'r', $args + array( 'agent' => 'a' ) ), $message, "rejects: {$message}", $failures, $passes );
}
smoke_assert_throws(
	static fn() => new WP_Agent_Routine( '', array( 'agent' => 'a', 'interval' => 60 ) ),
	'id cannot be empty',
	'rejects empty id',
	$failures,
	$passes
);
smoke_assert_throws(
	static fn() => new WP_Agent_Routine( 'r', array( 'interval' => 60 ) ),
	'must specify an agent slug',
	'rejects missing agent',
	$failures,
	$passes
);
smoke_assert_throws(
	static fn() => new WP_Agent_Routine( 'r', array( 'agent' => 'a' ) ),
	'must specify a trigger',
	'rejects missing trigger',
	$failures,
	$passes
);
smoke_assert_throws(
	static fn() => new WP_Agent_Routine(
		'r',
		array( 'agent' => 'a', 'interval' => 60, 'expression' => '* * * * *' )
	),
	'not both',
	'rejects double trigger',
	$failures,
	$passes
);

// 4. Registry round-trip.
$registered = WP_Agent_Routine_Registry::register(
	'lunar-monitor',
	array( 'agent' => 'commander', 'interval' => 60 )
);
smoke_assert( 'lunar-monitor', $registered->get_id(), 'registry returns the registered routine', $failures, $passes );
smoke_assert( 1, count( WP_Agent_Routine_Registry::all() ), 'registry has one routine', $failures, $passes );

$found = WP_Agent_Routine_Registry::find( 'lunar-monitor' );
smoke_assert( true, $found instanceof WP_Agent_Routine, 'find returns the routine instance', $failures, $passes );
smoke_assert( null, WP_Agent_Routine_Registry::find( 'unknown' ), 'find returns null for unknown id', $failures, $passes );

$dropped = WP_Agent_Routine_Registry::unregister( 'lunar-monitor' );
smoke_assert( true, $dropped, 'unregister returns true on existing id', $failures, $passes );
smoke_assert( 0, count( WP_Agent_Routine_Registry::all() ), 'registry empty after unregister', $failures, $passes );

$missing = WP_Agent_Routine_Registry::unregister( 'never-registered' );
smoke_assert( true, is_object( $missing ) && method_exists( $missing, 'get_error_code' ) && 'not_registered' === $missing->get_error_code(), 'unregister returns WP_Error for unknown id', $failures, $passes );

// 5. Registry rejects invalid args via WP_Error.
$bad = WP_Agent_Routine_Registry::register( 'x', array( 'interval' => 1 ) );
smoke_assert( true, is_object( $bad ) && method_exists( $bad, 'get_error_code' ) && 'invalid_routine' === $bad->get_error_code(), 'registry returns WP_Error on validation failure', $failures, $passes );

// 6. Lifecycle verbs: pause / resume / run_now.
WP_Agent_Routine_Registry::reset();
$GLOBALS['smoke_dispatched'] = array();

WP_Agent_Routine_Registry::register( 'lunar-monitor', array( 'agent' => 'commander', 'interval' => 60 ) );

// Filter helper for the captured dispatch log.
$last_fired = static function ( string $hook ): ?array {
	foreach ( array_reverse( $GLOBALS['smoke_dispatched'] ) as $entry ) {
		if ( $entry['hook'] === $hook ) {
			return $entry;
		}
	}
	return null;
};

// Pause returns true + fires wp_agent_routine_paused with the routine.
$paused_result = WP_Agent_Routine_Registry::pause( 'lunar-monitor' );
smoke_assert( true, $paused_result, 'pause returns true on existing routine', $failures, $passes );
$paused_event = $last_fired( 'wp_agent_routine_paused' );
smoke_assert( true, null !== $paused_event && $paused_event['arg'] instanceof WP_Agent_Routine && 'lunar-monitor' === $paused_event['arg']->get_id(), 'pause fires wp_agent_routine_paused with the routine', $failures, $passes );
smoke_assert( true, null !== WP_Agent_Routine_Registry::find( 'lunar-monitor' ), 'pause keeps the routine in the registry', $failures, $passes );

// Resume returns true + fires wp_agent_routine_resumed.
$resumed_result = WP_Agent_Routine_Registry::resume( 'lunar-monitor' );
smoke_assert( true, $resumed_result, 'resume returns true on existing routine', $failures, $passes );
$resumed_event = $last_fired( 'wp_agent_routine_resumed' );
smoke_assert( true, null !== $resumed_event && $resumed_event['arg'] instanceof WP_Agent_Routine, 'resume fires wp_agent_routine_resumed with the routine', $failures, $passes );

// run_now returns true + fires wp_agent_routine_run_now_requested.
$run_now_result = WP_Agent_Routine_Registry::run_now( 'lunar-monitor' );
smoke_assert( true, $run_now_result, 'run_now returns true on existing routine', $failures, $passes );
$run_now_event = $last_fired( 'wp_agent_routine_run_now_requested' );
smoke_assert( true, null !== $run_now_event && $run_now_event['arg'] instanceof WP_Agent_Routine, 'run_now fires wp_agent_routine_run_now_requested with the routine', $failures, $passes );

// 7. Action Scheduler bridge uses one stable associative args shape.
$GLOBALS['routine_as_calls'] = array();
$scheduled_routine           = new WP_Agent_Routine(
	'daily-check',
	array(
		'agent'    => 'commander',
		'interval' => 300,
	)
);

WP_Agent_Routine_Action_Scheduler_Bridge::instance()->register( $scheduled_routine );
WP_Agent_Routine_Action_Scheduler_Bridge::instance()->unregister( 'daily-check' );
WP_Agent_Routine_Action_Scheduler_Bridge::instance()->run_now( $scheduled_routine );

$args_for_call = static function ( string $fn, int $index ): ?array {
	$matches = array_values( array_filter(
		$GLOBALS['routine_as_calls'],
		static fn( array $call ): bool => $fn === $call['fn']
	) );
	return isset( $matches[ $index ]['args'] ) && is_array( $matches[ $index ]['args'] ) ? $matches[ $index ]['args'] : null;
};

// This harness does not shim as_get_scheduled_actions(), so the bridge's
// idempotency check always finds nothing pending — register() on a
// never-before-seen routine id goes straight to scheduling, with no
// unschedule call at all (the whole point of the idempotent-register fix:
// an unconditional unschedule is no longer part of the happy path). The
// only 'unschedule' call in this sequence is therefore unregister()'s.
$unschedule_calls = array_values( array_filter(
	$GLOBALS['routine_as_calls'],
	static fn( array $call ): bool => 'unschedule' === $call['fn']
) );
smoke_assert( 1, count( $unschedule_calls ), 'exactly one unschedule call total: register() with nothing pending issues none', $failures, $passes );
smoke_assert( array( 'routine_id' => 'daily-check' ), $unschedule_calls[0]['args'] ?? null, 'bridge unregister unschedules by routine_id arg', $failures, $passes );
smoke_assert( array( 'routine_id' => 'daily-check' ), $args_for_call( 'recurring', 0 ), 'bridge register schedules by routine_id arg', $failures, $passes );
smoke_assert( array( 'routine_id' => 'daily-check' ), $args_for_call( 'enqueue', 0 ), 'bridge run_now enqueues by routine_id arg', $failures, $passes );

// All three verbs return WP_Error('not_registered') for unknown ids.
foreach ( array( 'pause', 'resume', 'run_now' ) as $verb ) {
	$result = WP_Agent_Routine_Registry::$verb( 'never-registered' );
	smoke_assert(
		true,
		is_object( $result ) && method_exists( $result, 'get_error_code' ) && 'not_registered' === $result->get_error_code(),
		"{$verb} returns WP_Error('not_registered') for unknown id",
		$failures,
		$passes
	);
}

if ( count( $failures ) > 0 ) {
	echo 'FAIL ' . count( $failures ) . " failures\n";
	exit( 1 );
}
echo "OK {$passes} passed\n";

<?php
/**
 * Pure-PHP smoke test for the recovery of Action Scheduler claims whose process
 * has died (`recover_dead_process_claims`).
 *
 * Run with: php tests/action-scheduler-claim-recovery-smoke.php
 *
 * The Action Scheduler and `$wpdb` doubles keep their state in one locked file,
 * so real child processes (this file, run with a mode argument) can stake
 * claims, be killed, and recover concurrently. The doubles mirror the hook order
 * and status changes of Action Scheduler 4.2.0.
 *
 * @package AgentsAPI\Tests
 */

defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );
defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );

$mode                   = $argv[1] ?? 'main';
$GLOBALS['__db_file']   = $argv[2] ?? (string) tempnam( sys_get_temp_dir(), 'as-claims-' );
$GLOBALS['__filters']   = array();
$GLOBALS['__enabled']   = true;
$GLOBALS['__callbacks'] = array();

/** Run a callback on the shared state under an exclusive lock. */
function smoke_db( callable $callback ) {
	$file = fopen( $GLOBALS['__db_file'], 'c+' );
	flock( $file, LOCK_EX );
	$state  = json_decode( (string) stream_get_contents( $file ), true );
	$state  = is_array( $state ) ? $state : array(
		'options'    => array(),
		'actions'    => array(),
		'logs'       => array(),
		'failed'     => array(),
		'next_claim' => 1,
	);
	$result = $callback( $state );
	rewind( $file );
	ftruncate( $file, 0 );
	fwrite( $file, (string) json_encode( $state ) );
	fflush( $file );
	flock( $file, LOCK_UN );
	fclose( $file );
	return $result;
}
function smoke_state(): array {
	return smoke_db( static fn( &$state ) => $state );
}

function add_filter( string $hook, callable $cb, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['__filters'][ $hook ][ $priority ][] = array( $cb, $accepted_args );
	return true;
}
function add_action( string $hook, callable $cb, int $priority = 10, int $accepted_args = 1 ): bool {
	return add_filter( $hook, $cb, $priority, $accepted_args );
}
function has_filter( string $hook, $cb ) {
	foreach ( $GLOBALS['__filters'][ $hook ] ?? array() as $priority => $bucket ) {
		if ( in_array( $cb, array_column( $bucket, 0 ), true ) ) {
			return $priority;
		}
	}
	return false;
}
function remove_filter( string $hook, $cb, int $priority = 10 ): bool {
	foreach ( $GLOBALS['__filters'][ $hook ][ $priority ] ?? array() as $key => $entry ) {
		if ( $entry[0] === $cb ) {
			unset( $GLOBALS['__filters'][ $hook ][ $priority ][ $key ] );
			return true;
		}
	}
	return false;
}
function apply_filters( string $hook, $value, ...$args ) {
	$buckets = $GLOBALS['__filters'][ $hook ] ?? array();
	ksort( $buckets );
	foreach ( $buckets as $bucket ) {
		foreach ( $bucket as list( $cb, $accepted_args ) ) {
			$value = $cb( ...array_slice( array_merge( array( $value ), $args ), 0, $accepted_args ) );
		}
	}
	return $value;
}
function do_action( string $hook, ...$args ): void {
	$buckets = $GLOBALS['__filters'][ $hook ] ?? array();
	ksort( $buckets );
	foreach ( $buckets as $bucket ) {
		foreach ( $bucket as list( $cb, $accepted_args ) ) {
			$cb( ...array_slice( $args, 0, $accepted_args ) );
		}
	}
}
function wp_json_encode( $value ) {
	return json_encode( $value );
}

/** The options-table calls the feature makes. */
class wpdb {
	public $options = 'wp_options';
	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}
	public function prepare( string $query, ...$args ): string {
		return (string) json_encode( array( $query, $args ) );
	}
	public function get_results( string $query, $output ): array {
		unset( $output );
		list( , $args ) = json_decode( $query, true );
		$prefix         = stripslashes( substr( $args[1], 0, -1 ) );
		$rows           = array();
		foreach ( smoke_state()['options'] as $name => $value ) {
			if ( str_starts_with( $name, $prefix ) ) {
				$rows[] = array(
					'option_name'  => $name,
					'option_value' => $value,
				);
			}
		}
		return $rows;
	}
	public function replace( string $table, array $data ) {
		return smoke_db(
			static function ( &$state ) use ( $data ) {
				$state['options'][ $data['option_name'] ] = $data['option_value'];
				return 1;
			}
		);
	}
	public function update( string $table, array $data, array $where ) {
		return smoke_db(
			static function ( &$state ) use ( $data, $where ) {
				if ( ( $state['options'][ $where['option_name'] ] ?? null ) !== $where['option_value'] ) {
					return 0;
				}
				$state['options'][ $where['option_name'] ] = $data['option_value'];
				return 1;
			}
		);
	}
	public function delete( string $table, array $where ) {
		return smoke_db(
			static function ( &$state ) use ( $where ) {
				$value = $state['options'][ $where['option_name'] ] ?? null;
				if ( null === $value || ( isset( $where['option_value'] ) && $value !== $where['option_value'] ) ) {
					return 0;
				}
				unset( $state['options'][ $where['option_name'] ] );
				return 1;
			}
		);
	}
}
$GLOBALS['wpdb'] = new wpdb();

class ActionScheduler_ActionClaim {
	public function __construct( private $id, private array $action_ids ) {}
	public function get_id() {
		return $this->id;
	}
	public function get_actions(): array {
		return $this->action_ids;
	}
}
class ActionScheduler_Store {
	const STATUS_PENDING = 'pending';
	const STATUS_RUNNING = 'in-progress';
	const STATUS_FAILED  = 'failed';
	public function stake_claim( int $size ): ActionScheduler_ActionClaim {
		$claim_id = smoke_db( static fn( &$state ) => $state['next_claim']++ );
		apply_filters( 'action_scheduler_claim_actions_order_by', 'ORDER BY priority ASC', $claim_id, array() );
		$ids = smoke_db(
			static function ( &$state ) use ( $size, $claim_id ) {
				$ids = array();
				foreach ( $state['actions'] as $id => &$action ) {
					if ( count( $ids ) < $size && 'pending' === $action['status'] && 0 === $action['claim_id'] ) {
						$action['claim_id'] = $claim_id;
						$ids[]              = $id;
					}
				}
				return $ids;
			}
		);
		return new ActionScheduler_ActionClaim( $claim_id, $ids );
	}
	public function release_claim( ActionScheduler_ActionClaim $claim ): void {
		smoke_db(
			static function ( &$state ) use ( $claim ) {
				foreach ( $state['actions'] as &$action ) {
					if ( 'pending' === $action['status'] && (int) $claim->get_id() === $action['claim_id'] ) {
						$action['claim_id'] = 0;
					}
				}
			}
		);
	}
	public function query_actions( array $query ): array {
		$ids = array();
		foreach ( smoke_state()['actions'] as $id => $action ) {
			if ( in_array( $action['status'], (array) $query['status'], true ) && $action['claim_id'] === $query['claimed'] ) {
				$ids[] = (string) $id;
			}
		}
		return $query['per_page'] > 0 ? array_slice( $ids, 0, $query['per_page'] ) : $ids;
	}
	public function get_claim_count(): int {
		$open = array_filter( smoke_state()['actions'], static fn( $action ) => $action['claim_id'] > 0 && in_array( $action['status'], array( 'pending', 'in-progress' ), true ) );
		return count( array_unique( array_column( $open, 'claim_id' ) ) );
	}
	public function get_claim_id( $id ): int {
		return smoke_state()['actions'][ $id ]['claim_id'];
	}
	public function get_date( $id ): DateTime {
		return new DateTime( '@' . smoke_state()['actions'][ $id ]['started'] );
	}
	public function set_status( $id, string $status ): void {
		smoke_db(
			static function ( &$state ) use ( $id, $status ) {
				$state['actions'][ $id ]['status'] = $status;
				if ( 'in-progress' === $status ) {
					$state['actions'][ $id ]['started'] = time();
				}
			}
		);
	}
	public function mark_failure( $id ): void {
		$this->set_status( $id, 'failed' );
	}
}
class ActionScheduler_Logger_Double {
	public function log( $id, $message ): string {
		smoke_db(
			static function ( &$state ) use ( $id, $message ) {
				$state['logs'][] = array( (int) $id, $message );
			}
		);
		return '1';
	}
}
class ActionScheduler {
	public static function is_initialized(): bool {
		return true;
	}
	public static function store(): ActionScheduler_Store {
		static $store = null;
		return $store ??= new ActionScheduler_Store();
	}
	public static function logger(): ActionScheduler_Logger_Double {
		return new ActionScheduler_Logger_Double();
	}
}

/** ActionScheduler_Abstract_QueueRunner::process_action(). */
function smoke_process_action( $id ): void {
	$store = ActionScheduler::store();
	do_action( 'action_scheduler_before_execute', $id, 'test' );
	$store->set_status( $id, 'in-progress' );
	try {
		( $GLOBALS['__callbacks'][ $id ] ?? static fn() => null )();
		do_action( 'action_scheduler_after_execute', $id );
		$store->set_status( $id, 'complete' );
	} catch ( Throwable $error ) {
		$store->mark_failure( $id );
		do_action( 'action_scheduler_failed_execution', $id, $error );
	}
}
/** ActionScheduler_QueueRunner::run(), without the reaper: nothing here is an hour old. */
function smoke_run_queue( int $batch_size = 25 ): int {
	$store     = ActionScheduler::store();
	$processed = 0;
	do_action( 'action_scheduler_before_process_queue' );
	if ( $store->get_claim_count() < 1 ) {
		do {
			$claim = $store->stake_claim( $batch_size );
			foreach ( $claim->get_actions() as $id ) {
				smoke_process_action( $id );
				++$processed;
			}
			$store->release_claim( $claim );
		} while ( array() !== $claim->get_actions() );
	}
	do_action( 'action_scheduler_after_process_queue' );
	return $processed;
}

require_once __DIR__ . '/../src/Workflows/class-wp-agent-action-scheduler-runner-policy.php';
require_once __DIR__ . '/../src/Workflows/class-wp-agent-process-identity.php';
require_once __DIR__ . '/../src/Workflows/class-wp-agent-action-scheduler-claim-recovery.php';

use AgentsAPI\AI\Workflows\WP_Agent_Action_Scheduler_Claim_Recovery as Recovery;
use AgentsAPI\AI\Workflows\WP_Agent_Process_Identity as Process;

add_filter(
	'agents_api_action_scheduler_runner_policy',
	static fn( $policy ) => array( 'recover_dead_process_claims' => $GLOBALS['__enabled'] ) + $policy
);
add_action(
	'action_scheduler_failed_action',
	static function ( $id, $timeout ): void {
		smoke_db(
			static function ( &$state ) use ( $id, $timeout ) {
				$state['failed'][] = array( (int) $id, $timeout );
			}
		);
	},
	10,
	2
);
Recovery::apply( true );

// Child modes.
if ( 'worker' === $mode ) {
	// Hangs inside action 1 until it is killed.
	$GLOBALS['__callbacks'][1] = static function (): void {
		echo "started\n";
		sleep( 60 );
	};
	smoke_run_queue();
	exit( 0 );
}
if ( 'recover' === $mode ) {
	// Start together with the other recoverers.
	usleep( max( 0, (int) ( ( (float) $argv[3] - microtime( true ) ) * 1e6 ) ) );
	Recovery::recover();
	exit( 0 );
}

$failures = array();
$passes   = 0;
$skips    = 0;
function smoke_assert( $expected, $actual, string $name ): void {
	global $failures, $passes;
	if ( $expected === $actual ) {
		++$passes;
		echo "  PASS {$name}\n";
		return;
	}
	$failures[] = $name;
	echo "  FAIL {$name}\n    expected: " . var_export( $expected, true ) . "\n    actual:   " . var_export( $actual, true ) . "\n";
}
function smoke_reset( int $actions = 0 ): void {
	file_put_contents( $GLOBALS['__db_file'], '' );
	$GLOBALS['__callbacks'] = array();
	smoke_db(
		static function ( &$state ) use ( $actions ) {
			for ( $id = 1; $id <= $actions; $id++ ) {
				$state['actions'][ $id ] = array(
					'status'   => 'pending',
					'claim_id' => 0,
					'started'  => 0,
				);
			}
		}
	);
}
/** Action 1 in progress and action 2 pending, both in claim 900 with this record. */
function smoke_stuck_claim( ?string $record, int $running_for = 0 ): void {
	smoke_reset( 2 );
	smoke_db(
		static function ( &$state ) use ( $record, $running_for ) {
			$state['actions'][1] = array(
				'status'   => 'in-progress',
				'claim_id' => 900,
				'started'  => time() - $running_for,
			);
			$state['actions'][2]['claim_id'] = 900;
			if ( null !== $record ) {
				$state['options'][ Recovery::OPTION_PREFIX . 900 ] = $record;
			}
		}
	);
}
function smoke_statuses(): array {
	return array_column( smoke_state()['actions'], 'status' );
}
function smoke_untouched( string $name ): void {
	$before = smoke_state();
	Recovery::recover();
	smoke_assert( $before, smoke_state(), $name );
}
function smoke_spawn( array $args ): array {
	$process = proc_open( array_merge( array( PHP_BINARY, __FILE__ ), $args ), array( 1 => array( 'pipe', 'w' ) ), $pipes );
	return array( $process, $pipes[1] );
}

echo "action-scheduler-claim-recovery-smoke\n";

$me = Process::current();
if ( null === $me ) {
	// Without a readable procfs the feature must do nothing at all.
	smoke_reset( 1 );
	smoke_run_queue();
	smoke_assert( array(), smoke_state()['options'], 'no usable /proc: nothing recorded' );
	unlink( $GLOBALS['__db_file'] );
	echo "SKIP: no readable /proc, so process checks cannot run here.\n";
	exit( count( $failures ) > 0 ? 1 : 0 );
}
$record = static fn( array $changes ): string => (string) json_encode( array_merge( $me, $changes ) );

// 1. Record lifecycle.
smoke_reset( 3 );
$seen                      = array();
$GLOBALS['__callbacks'][1] = static function () use ( &$seen ): void {
	$seen = smoke_state()['options'];
};
$GLOBALS['__callbacks'][2] = static function (): void {
	throw new RuntimeException( 'boom' );
};
smoke_run_queue( 2 );
smoke_assert( array( Recovery::OPTION_PREFIX . 1 => $record( array() ) ), $seen, 'record: one per live claim, holding the owner' );
smoke_assert( array( 'complete', 'failed', 'complete' ), smoke_statuses(), 'record: normal and throwing actions ran' );
smoke_assert( array(), smoke_state()['options'], 'record: removed after normal finish and thrown exception' );

// 2. A live owner is never touched.
smoke_stuck_claim( $record( array() ), 86400 );
smoke_untouched( 'live process: untouched after a day' );
// Process 1 normally belongs to root, so signalling it is a permission error.
$stat = (string) @file_get_contents( '/proc/1/stat' );
$init = Process::state(
	array(
		'pid'   => 1,
		'start' => explode( ' ', substr( $stat, (int) strrpos( $stat, ')' ) + 2 ) )[19] ?? '0',
	) + $me
);
smoke_assert( false, Process::STATE_GONE === $init, 'live process of another user: not gone' );

// 3. Unknown owners keep the reaper window.
foreach (
	array(
		'other host'                 => $record( array( 'host' => 'elsewhere' ) ),
		'same host name, other boot' => $record( array( 'kernel' => 'x' ) ),
		'no record'                  => null,
		'unreadable record'          => '{"pid":',
		'record without start time'  => $record( array( 'start' => null ) ),
		'record with a string pid'   => $record( array( 'pid' => '99999999' ) ),
	) as $name => $value
) {
	smoke_stuck_claim( $value );
	smoke_untouched( "{$name}: untouched" );
}
smoke_stuck_claim( $record( array( 'start' => '1' ) ) );
Process::$proc_dir = '/nonexistent';
smoke_untouched( 'no /proc: untouched, even for a dead owner' );
smoke_reset( 1 );
smoke_run_queue();
smoke_assert( array(), smoke_state()['options'], 'no /proc: nothing recorded' );
Process::$proc_dir = '/proc';

// Records of vanished hosts do not pile up once the reaper closed their claims.
smoke_stuck_claim( $record( array( 'host' => 'elsewhere' ) ) );
ActionScheduler::store()->set_status( 1, 'failed' );
ActionScheduler::store()->set_status( 2, 'complete' );
Recovery::recover();
smoke_assert( array(), smoke_state()['options'], 'other host: record of a closed claim removed' );

// 4. Reused process id, and the recovered outcome.
smoke_stuck_claim( $record( array( 'start' => '1' ) ), 40 );
Recovery::recover();
$state = smoke_state();
smoke_assert( array( 'failed', 'pending' ), smoke_statuses(), 'reused pid: running action failed, pending action kept' );
smoke_assert( 0, $state['actions'][2]['claim_id'], 'reused pid: pending action released' );
smoke_assert( array( 1 ), array_column( $state['failed'], 0 ), 'reused pid: action_scheduler_failed_action fired once' );
smoke_assert( true, $state['failed'][0][1] >= 40 && $state['failed'][0][1] < 60, 'reused pid: hook receives the real running time' );
smoke_assert( true, str_contains( $state['logs'][1][1], "process {$me['pid']} on {$me['host']} died" ), 'reused pid: log says the process died' );
smoke_assert( array(), $state['options'], 'reused pid: record removed' );

// 5. The same process, now on another request.
smoke_stuck_claim( $record( array( 'request' => 'earlier' ) ) );
Recovery::recover();
if ( PHP_ZTS ) {
	smoke_assert( array( 'in-progress', 'pending' ), smoke_statuses(), 'earlier request, threaded PHP: untouched' );
} else {
	smoke_assert( array( 'failed', 'pending' ), smoke_statuses(), 'earlier request of this process: recovered' );
}

// 6. An action run by a process that does not own its claim.
smoke_stuck_claim( $record( array( 'start' => '1' ) ) );
smoke_process_action( 2 );
smoke_assert( array(), smoke_state()['options'], 'foreign execution: owner record dropped' );
smoke_untouched( 'foreign execution: claim left to the reaper' );

// The same, while a recovery is under way.
smoke_stuck_claim( $record( array( 'start' => '1' ) ) );
$racing_wpdb     = new class() extends wpdb {
	public function update( string $table, array $data, array $where ) {
		$won = parent::update( $table, $data, $where );
		parent::delete( $table, array( 'option_name' => $where['option_name'] ) );
		return $won;
	}
};
$plain_wpdb      = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = $racing_wpdb;
Recovery::recover();
$GLOBALS['wpdb'] = $plain_wpdb;
smoke_assert( array( 'in-progress', 'pending' ), smoke_statuses(), 'foreign execution during recovery: nothing failed' );

// 7. Feature off.
$GLOBALS['__enabled'] = false;
smoke_stuck_claim( $record( array( 'start' => '1' ) ) );
smoke_untouched( 'feature off for the current blog: untouched' );
Recovery::apply( false );
smoke_reset( 1 );
$seen                      = null;
$GLOBALS['__callbacks'][1] = static function () use ( &$seen ): void {
	$seen = smoke_state()['options'];
};
smoke_run_queue();
smoke_assert( array(), $seen, 'feature off: no record while an action runs' );
$GLOBALS['__enabled'] = true;
Recovery::apply( true );

// 8. Real processes.
if ( ! function_exists( 'proc_open' ) || ! function_exists( 'posix_kill' ) ) {
	++$skips;
	echo "  SKIP killed-process and concurrency tests: proc_open or posix_kill is unavailable\n";
} else {
	smoke_reset( 3 );
	list( $worker, $out ) = smoke_spawn( array( 'worker', $GLOBALS['__db_file'] ) );
	smoke_assert( "started\n", fgets( $out ), 'killed process: worker is inside its action' );
	smoke_assert( 0, smoke_run_queue(), 'killed process: the queue is blocked while it lives' );
	smoke_assert( array( 'in-progress', 'pending', 'pending' ), smoke_statuses(), 'killed process: nothing recovered while it lives' );
	proc_terminate( $worker, 9 );
	proc_close( $worker );
	$dead = smoke_state();
	smoke_assert( 2, smoke_run_queue(), 'killed process: the next run executes the released actions' );
	smoke_assert( array( 'failed', 'complete', 'complete' ), smoke_statuses(), 'killed process: interrupted action failed, not re-run' );
	smoke_assert( array(), smoke_state()['options'], 'killed process: no record left' );

	file_put_contents( $GLOBALS['__db_file'], (string) json_encode( $dead ) );
	$start      = (string) ( microtime( true ) + 0.5 );
	$recoverers = array();
	for ( $i = 0; $i < 6; $i++ ) {
		$recoverers[] = smoke_spawn( array( 'recover', $GLOBALS['__db_file'], $start ) );
	}
	foreach ( $recoverers as list( $process ) ) {
		proc_close( $process );
	}
	$state = smoke_state();
	smoke_assert( array( 1 ), array_column( $state['failed'], 0 ), 'concurrent recovery: action failed once' );
	smoke_assert( 3, count( $state['logs'] ), 'concurrent recovery: each action logged once' );
	smoke_assert( array(), $state['options'], 'concurrent recovery: no record left' );
}

unlink( $GLOBALS['__db_file'] );
echo "Passed: {$passes}, Failed: " . count( $failures ) . ", Skipped: {$skips}\n";
exit( count( $failures ) > 0 ? 1 : 0 );

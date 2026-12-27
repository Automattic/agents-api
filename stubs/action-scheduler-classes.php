<?php
/**
 * PHPStan stubs for the optional Action Scheduler class surface used by the
 * scoped-drain service. Action Scheduler is an optional runtime dependency (the
 * substrate detects it and no-ops when absent). Its classes are not part of the
 * WordPress core stubs, so the minimal surface the scoped drain touches — the
 * store, the queue runner, the claim, and the queue cleaner — is stubbed here for
 * static analysis. Only the members agents-api actually calls are declared.
 *
 * @see https://actionscheduler.org/
 *
 * phpcs:disable
 */

/**
 * A staked claim over a set of Action Scheduler actions.
 */
class ActionScheduler_ActionClaim {
	/**
	 * @param string         $id         Claim id.
	 * @param array<int,int> $action_ids Claimed action ids.
	 */
	public function __construct( $id, array $action_ids ) {
		unset( $id, $action_ids );
	}

	public function get_id(): string {
		return '';
	}

	/**
	 * @return array<int,int>
	 */
	public function get_actions(): array {
		return array();
	}
}

/**
 * Action Scheduler's persistent action store.
 */
abstract class ActionScheduler_Store {
	const STATUS_COMPLETE = 'complete';
	const STATUS_PENDING  = 'pending';
	const STATUS_RUNNING  = 'in-progress';
	const STATUS_FAILED   = 'failed';

	public static function instance(): ActionScheduler_Store {
		throw new \RuntimeException( 'stub' );
	}

	/** @param int|string $action_id Action id. */
	public function fetch_action( $action_id ): ActionScheduler_Action {
		throw new \RuntimeException( 'stub' );
	}

	/**
	 * @param int                 $max_actions Maximum actions to claim.
	 * @param \DateTime|null      $before_date Claim actions scheduled before this date.
	 * @param array<int,string>   $hooks       Hook scope.
	 * @param string              $group       Group scope.
	 */
	public function stake_claim( int $max_actions = 10, ?\DateTime $before_date = null, array $hooks = array(), string $group = '' ): ActionScheduler_ActionClaim {
		return new ActionScheduler_ActionClaim( '', array() );
	}

	public function release_claim( ActionScheduler_ActionClaim $claim ): void {}

	/** @param int|string $action_id Action id. */
	public function cancel_action( $action_id ): void {}

	/** @param int|string $action_id Action id. */
	public function mark_failure( $action_id ): void {}

	/**
	 * @param int|string $action_id Action id.
	 * @return int|string
	 */
	public function get_claim_id( $action_id ) {
		return 0;
	}

	/** @param int|string $action_id Action id. */
	public function get_date( $action_id ): ?\DateTime {
		return null;
	}

	public function has_pending_actions_due(): bool {
		return false;
	}

	/**
	 * @param array<string,mixed> $query      Query arguments.
	 * @param string              $query_type `select` or `count`.
	 * @return array<int,int|string>|int|string|null
	 */
	public function query_actions( $query = array(), $query_type = 'select' ) {
		return array();
	}
}

/**
 * A stored action's own schedule (recurrence + next-run date). Concrete
 * subclasses in real Action Scheduler include
 * `ActionScheduler_IntervalSchedule` (recurring, `get_recurrence()` returns
 * the interval in seconds) and `ActionScheduler_CronSchedule` (recurring,
 * `get_recurrence()` returns the cron expression); non-recurring schedules
 * return `false` from `is_recurring()`.
 */
abstract class ActionScheduler_Schedule {
	public function is_recurring(): bool {
		return false;
	}

	/** @return int|string|null */
	public function get_recurrence() {
		return null;
	}

	/** Null for an async action, which has no date. */
	public function get_date(): ?DateTime {
		return null;
	}
}

/**
 * The cron parser Action Scheduler bundles.
 */
class CronExpression {
	/**
	 * @param string $expression Cron expression.
	 * @throws InvalidArgumentException When a field can't be read.
	 */
	public static function factory( $expression ): CronExpression {
		throw new \InvalidArgumentException( $expression );
	}

	/** @param int|null $part Field position. */
	public function getExpression( $part = null ): ?string {
		return null;
	}

	/**
	 * @param string|DateTime $current_time       Relative calculation date.
	 * @param int             $nth                Matches to skip.
	 * @param bool            $allow_current_date Whether the date itself may match.
	 * @throws RuntimeException When nothing matches.
	 */
	public function getNextRunDate( $current_time = 'now', $nth = 0, $allow_current_date = false ): DateTime {
		throw new \RuntimeException( 'stub' );
	}
}

class ActionScheduler_Action {
	public function get_hook(): string {
		return '';
	}

	/** @return array<array-key,mixed> */
	public function get_args(): array {
		return array();
	}

	public function get_group(): string {
		return '';
	}

	public function get_schedule(): ActionScheduler_Schedule {
		throw new \RuntimeException( 'stub' );
	}
}

/**
 * Action Scheduler's queue runner (returned by ActionScheduler::runner()).
 */
class ActionScheduler_Abstract_QueueRunner {
	/**
	 * @param int    $action_id Action id.
	 * @param string $context   Execution context label.
	 */
	public function process_action( int $action_id, string $context = '' ): void {}

	public function has_maximum_concurrent_batches(): bool {
		return false;
	}
}

/**
 * Action Scheduler's default queue runner.
 */
class ActionScheduler_QueueRunner extends ActionScheduler_Abstract_QueueRunner {
	public static function instance(): ActionScheduler_QueueRunner {
		return new ActionScheduler_QueueRunner();
	}

	/**
	 * @param string $context Run context.
	 * @return int Number of processed actions.
	 */
	public function run( $context = 'WP Cron' ) {
		return 0;
	}
}

/**
 * Action Scheduler's lock (e.g. the `async-request-runner` throttle).
 */
abstract class ActionScheduler_Lock {
	public function is_locked( string $lock_type ): bool {
		return false;
	}

	public function set( string $lock_type ): bool {
		return true;
	}
}

/**
 * Action Scheduler's async queue-runner loopback request.
 */
class ActionScheduler_AsyncRequest_QueueRunner {
	public function __construct( ActionScheduler_Store $store ) {
		unset( $store );
	}

	public function maybe_dispatch(): void {}
}

/**
 * Action Scheduler's per-action log.
 */
abstract class ActionScheduler_Logger {
	/**
	 * @param string $action_id Action id.
	 * @param string $message   Log message.
	 * @return string
	 */
	public function log( $action_id, $message ) {
		return '';
	}
}

/**
 * Action Scheduler facade.
 */
class ActionScheduler {
	public static function logger(): ActionScheduler_Logger {
		throw new \RuntimeException( 'stub' );
	}

	public static function runner(): ActionScheduler_Abstract_QueueRunner {
		return new ActionScheduler_Abstract_QueueRunner();
	}

	public static function store(): ActionScheduler_Store {
		return ActionScheduler_Store::instance();
	}

	public static function lock(): ActionScheduler_Lock {
		throw new \RuntimeException( 'stub' );
	}

	public static function is_initialized( ?string $function_name = null ): bool {
		return false;
	}
}

/**
 * Resets stale claims / marks abandoned actions failed.
 */
class ActionScheduler_QueueCleaner {
	public function __construct( ?ActionScheduler_Store $store = null, int $batch_size = 20 ) {
		unset( $store, $batch_size );
	}

	/**
	 * @return array<int,int|string>
	 */
	public function reset_timeouts( int $time_limit = 300 ): array {
		return array();
	}

	/**
	 * @return array<int,int|string>
	 */
	public function mark_failures( int $time_limit = 300 ): array {
		return array();
	}
}

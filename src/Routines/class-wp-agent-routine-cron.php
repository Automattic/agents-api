<?php
/**
 * Next occurrence of a cron expression in a timezone.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Routines;

defined( 'ABSPATH' ) || exit;

/**
 * Evaluates cron expressions on a timezone's own clock.
 *
 * Action Scheduler's bundled `CronExpression` is only given UTC dates: with a
 * local one it never reaches `:00` in zones offset by half an hour, and steps
 * back an hour when a clock change repeats one. The wall-clock time is passed
 * as if it were UTC and the match is converted back here.
 *
 * Clock changes follow cron's own convention. A job at set hours runs once per
 * matching date: one in the skipped hour runs an hour later on the clock, and
 * one in the repeated hour runs the first time only. A job whose hour field has
 * a `*` keeps running through the change.
 */
final class WP_Agent_Routine_Cron {

	private const HOUR_FIELD = 1;

	/**
	 * Whether the parser accepts an expression. True without a parser, when
	 * there is also no Action Scheduler to run it.
	 */
	public static function is_valid( string $expression ): bool {
		if ( ! class_exists( '\CronExpression' ) ) {
			return true;
		}
		try {
			\CronExpression::factory( $expression );
			return true;
		} catch ( \InvalidArgumentException $error ) {
			unset( $error );
			return false;
		}
	}

	/**
	 * First occurrence strictly after a moment.
	 *
	 * @param string $expression Cron expression.
	 * @param string $timezone   Timezone name or offset, as `wp_timezone_string()` returns it.
	 * @param int    $after      Unix timestamp.
	 * @return int|null Unix timestamp, or null when the expression can't be read or never matches.
	 */
	public static function next( string $expression, string $timezone, int $after ): ?int {
		if ( ! class_exists( '\CronExpression' ) ) {
			return null;
		}

		try {
			$cron = \CronExpression::factory( $expression );
			$zone = new \DateTimeZone( $timezone );
			return str_contains( (string) $cron->getExpression( self::HOUR_FIELD ), '*' )
				? self::next_elapsed( $cron, $zone, $after )
				: self::next_on_clock( $cron, $zone, $after );
		} catch ( \Exception $error ) {
			unset( $error );
			return null;
		}
	}

	/**
	 * Whether a moment is one of the expression's occurrences.
	 */
	public static function is_occurrence( string $expression, string $timezone, int $timestamp ): bool {
		return self::next( $expression, $timezone, $timestamp - 1 ) === $timestamp;
	}

	/**
	 * Set hours: walk the matching clock times and convert each to a moment.
	 */
	private static function next_on_clock( \CronExpression $cron, \DateTimeZone $zone, int $after ): int {
		// Start early enough to see a time that a clock change moved past $after.
		$wall = $after + self::offset( $zone, $after ) - HOUR_IN_SECONDS;
		do {
			$wall = self::match( $cron, $wall + MINUTE_IN_SECONDS );
			// PHP moves a skipped time forward and picks the first of a repeated one.
			$next = ( new \DateTimeImmutable( gmdate( 'Y-m-d H:i:s', $wall ), $zone ) )->getTimestamp();
		} while ( $next <= $after );

		return $next;
	}

	/**
	 * Any hour: follow elapsed time, one stretch of constant offset at a time.
	 */
	private static function next_elapsed( \CronExpression $cron, \DateTimeZone $zone, int $after ): int {
		$from = $after + MINUTE_IN_SECONDS;
		while ( true ) {
			$offset = self::offset( $zone, $from );
			$next   = self::match( $cron, $from + $offset ) - $offset;
			$change = self::next_change( $zone, $from, $next );
			if ( null === $change ) {
				return $next;
			}
			$from = $change;
		}
	}

	/**
	 * First match at or after the minute holding a wall-clock time given as a
	 * UTC timestamp.
	 */
	private static function match( \CronExpression $cron, int $wall ): int {
		return $cron->getNextRunDate( new \DateTime( '@' . $wall ), 0, true )->getTimestamp();
	}

	private static function offset( \DateTimeZone $zone, int $timestamp ): int {
		return $zone->getOffset( new \DateTimeImmutable( '@' . $timestamp ) );
	}

	/**
	 * First moment after $from, up to $until, when the zone's offset changes.
	 */
	private static function next_change( \DateTimeZone $zone, int $from, int $until ): ?int {
		if ( false === $zone->getLocation() ) {
			return null; // A fixed offset such as +05:30 never changes.
		}
		foreach ( $zone->getTransitions( $from, $until ) as $transition ) {
			if ( self::offset( $zone, $from ) !== $transition['offset'] ) {
				return $transition['ts'];
			}
		}
		return null;
	}
}

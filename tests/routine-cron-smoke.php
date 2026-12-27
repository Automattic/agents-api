<?php
/**
 * Smoke for cron occurrences in a timezone, against Action Scheduler's real
 * cron parser.
 *
 * Run with: php tests/routine-cron-smoke.php
 *
 * @package AgentsAPI\Tests
 */

defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );
defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );

require_once __DIR__ . '/fixtures/load-cron-expression.php';
require_once __DIR__ . '/../src/Routines/class-wp-agent-routine-cron.php';

use AgentsAPI\AI\Routines\WP_Agent_Routine_Cron;

echo "routine-cron-smoke\n";

// name => [ expression, timezone, start, successive occurrences ], in UTC.
// New York changes its clocks at 2027-03-14 07:00 and 2027-11-07 06:00 UTC.
$cases = array(
	'9:00 stays 9:00 when the clocks change'       => array( '0 9 * * 1', 'America/New_York', '2027-03-01 14:00', array( '2027-03-08 14:00', '2027-03-15 13:00' ) ),
	'a skipped time runs an hour later, once'      => array( '30 2 * * *', 'America/New_York', '2027-03-13 07:30', array( '2027-03-14 07:30', '2027-03-15 06:30' ) ),
	'a skipped time is found after the change'     => array( '30 2 * * *', 'America/New_York', '2027-03-14 07:10', array( '2027-03-14 07:30' ) ),
	'a repeated time runs once'                    => array( '30 1 * * *', 'America/New_York', '2027-11-06 05:30', array( '2027-11-07 05:30', '2027-11-08 06:30' ) ),
	'a repeated time does not run from inside it'  => array( '30 1 * * *', 'America/New_York', '2027-11-07 06:10', array( '2027-11-08 06:30' ) ),
	'hourly runs through the skipped hour'         => array( '0 * * * *', 'America/New_York', '2027-03-14 06:00', array( '2027-03-14 07:00', '2027-03-14 08:00' ) ),
	'hourly runs through the repeated hour'        => array( '@hourly', 'America/New_York', '2027-11-07 05:00', array( '2027-11-07 06:00', '2027-11-07 07:00' ) ),
	'every 20 minutes runs in the repeated hour'   => array( '*/20 * * * *', 'America/New_York', '2027-11-07 05:40', array( '2027-11-07 06:00', '2027-11-07 06:20' ) ),
	'a half-hour offset'                           => array( '0 9 * * *', 'Asia/Kolkata', '2027-01-01 00:00', array( '2027-01-01 03:30', '2027-01-02 03:30' ) ),
	'a half-hour clock change'                     => array( '0 9 * * *', 'Australia/Lord_Howe', '2027-04-02 22:00', array( '2027-04-03 22:30' ) ),
	'a site set to an offset'                      => array( '15 * * * *', '+05:45', '2027-01-01 00:00', array( '2027-01-01 00:30', '2027-01-01 01:30' ) ),
	'Monday that is still Sunday in UTC'           => array( '0 8 * * 1', 'Pacific/Auckland', '2027-06-01 00:00', array( '2027-06-06 20:00' ) ),
	'the 1st that is still last month in UTC'      => array( '0 8 1 * *', 'Asia/Tokyo', '2027-02-01 00:00', array( '2027-02-28 23:00', '2027-03-31 23:00' ) ),
	'a start between minutes'                      => array( '* * * * *', 'UTC', '2027-01-01 00:00:59', array( '2027-01-01 00:01' ) ),
	'a yearly run across both clock changes'       => array( '0 * 1 1 *', 'America/New_York', '2027-01-02 12:00', array( '2028-01-01 05:00' ) ),
	'a date that never comes'                      => array( '0 9 31 2 *', 'UTC', '2027-01-01 00:00', array( null ) ),
	'an expression that is not one'                => array( 'every monday', 'UTC', '2027-01-01 00:00', array( null ) ),
);

$failures = 0;
foreach ( $cases as $name => list( $expression, $timezone, $start, $expected ) ) {
	$at     = strtotime( $start . ' UTC' );
	$actual = array();
	foreach ( $expected as $ignored ) {
		$at       = WP_Agent_Routine_Cron::next( $expression, $timezone, $at );
		$actual[] = null === $at ? null : gmdate( 'Y-m-d H:i', $at );
	}
	$ok = $expected === $actual;
	echo $ok ? "  PASS {$name}\n" : "  FAIL {$name}: expected " . json_encode( $expected ) . ', got ' . json_encode( $actual ) . "\n";
	$failures += $ok ? 0 : 1;
}

if ( $failures > 0 ) {
	echo "FAIL {$failures} failures\n";
	exit( 1 );
}
echo 'OK ' . count( $cases ) . " passed\n";

<?php
/**
 * Load the cron parser from the installed Action Scheduler, without the rest
 * of it.
 *
 * @package AgentsAPI\Tests
 */

spl_autoload_register(
	static function ( string $class_name ): void {
		if ( str_starts_with( $class_name, 'CronExpression' ) ) {
			require_once dirname( __DIR__, 2 ) . '/vendor/woocommerce/action-scheduler/lib/cron-expression/' . $class_name . '.php';
		}
	}
);

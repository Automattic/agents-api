<?php
/**
 * Load Agents API for standalone PHPUnit tests.
 *
 * @package AgentsAPI\Tests
 */

require_once dirname( __DIR__ ) . '/agents-api-smoke-helpers.php';
agents_api_smoke_require_module();

if ( ! function_exists( 'user_can' ) ) {
	function user_can(): bool {
		return true;
	}
}

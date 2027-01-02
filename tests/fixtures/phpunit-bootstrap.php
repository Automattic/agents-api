<?php
/**
 * Load Agents API for standalone PHPUnit tests.
 *
 * @package AgentsAPI\Tests
 */

require_once dirname( __DIR__ ) . '/agents-api-smoke-helpers.php';
agents_api_smoke_require_module();

if ( ! function_exists( 'user_can' ) ) {
	/** Every test user can do everything. */
	function user_can(): bool {
		return true;
	}
}

if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	/** Supply unique channel identifiers to the test store. */
	function wp_generate_uuid4(): string {
		return bin2hex( random_bytes( 16 ) );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	/** No logged-in user; tests pass an explicit principal when needed. */
	function get_current_user_id(): int {
		return 0;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	/** The anonymous current user has no capabilities. */
	function current_user_can(): bool {
		return false;
	}
}

<?php
/**
 * Minimal WP-CLI stub for static analysis.
 *
 * @package AgentsAPI
 */

// phpcs:ignoreFile -- Static analysis stub.

class WP_CLI {
	/**
	 * @param string          $name     Command name.
	 * @param callable|string $callable Command implementation.
	 * @param array<string,mixed> $args Registration arguments.
	 * @phpstan-impure
	 */
	public static function add_command( string $name, $callable, array $args = array() ): bool {
		return true;
	}

	/**
	 * @param string   $when     Hook name.
	 * @param callable $callback Callback.
	 */
	public static function add_hook( string $when, callable $callback ): void {}

	public static function log( string $message ): void {}

	public static function success( string $message ): void {}

	public static function warning( string $message ): void {}

	/**
	 * @param string   $message Message.
	 * @param bool|int $exit    Exit code or whether to exit.
	 * @return never
	 */
	public static function error( string $message, $exit = true ): void {
		exit( 1 );
	}
}

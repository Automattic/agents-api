<?php
/**
 * Pure-PHP smoke test for the optional safe execution workspace primitive.
 *
 * Run with: php tests/safe-execution-workspace-smoke.php
 *
 * @package AgentsAPI\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

$failures = array();
$passes   = 0;

echo "safe-execution-workspace-smoke\n";

require_once __DIR__ . '/agents-api-smoke-helpers.php';

$GLOBALS['__agents_api_smoke_abilities']  = array();
$GLOBALS['__agents_api_smoke_categories'] = array();

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): array { return $this->data; }
	}
}

$GLOBALS['__agents_api_smoke_workspace_stub_caps'] = ! function_exists( 'current_user_can' ) && ! function_exists( 'is_multisite' );
$GLOBALS['__agents_api_smoke_multisite']           = false;
$GLOBALS['__agents_api_smoke_super_admin']         = true;

if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite(): bool {
		return (bool) $GLOBALS['__agents_api_smoke_multisite'];
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( string $capability ): bool {
		if ( 'manage_network' === $capability ) {
			return (bool) $GLOBALS['__agents_api_smoke_super_admin'];
		}
		return true;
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

/**
 * Resolve whether an ability is registered, in either backend: the pure-PHP
 * shim records into the smoke global; real WordPress records into the Abilities
 * API registry.
 */
function agents_api_workspace_smoke_has_ability( string $ability ): bool {
	if ( isset( $GLOBALS['__agents_api_smoke_abilities'][ $ability ] ) ) {
		return true;
	}

	return function_exists( 'wp_get_ability' ) && null !== wp_get_ability( $ability );
}

/**
 * Execute a registered ability in either backend.
 *
 * @param string $ability Ability slug.
 * @param array  $input   Ability input payload.
 * @return mixed Ability result.
 */
function agents_api_workspace_smoke_execute( string $ability, array $input ) {
	if ( isset( $GLOBALS['__agents_api_smoke_abilities'][ $ability ]['execute_callback'] ) ) {
		return call_user_func( $GLOBALS['__agents_api_smoke_abilities'][ $ability ]['execute_callback'], $input );
	}

	if ( function_exists( 'wp_get_ability' ) ) {
		$resolved = wp_get_ability( $ability );
		if ( null !== $resolved ) {
			return $resolved->execute( $input );
		}
	}

	return null;
}

function agents_api_workspace_smoke_rm( string $path ): void {
	if ( ! is_dir( $path ) ) {
		return;
	}

	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $iterator as $entry ) {
		$entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
	}
	rmdir( $path );
}

agents_api_smoke_require_module();

$disabled_targets = AgentsAPI\AI\Tasks\agents_execution_targets();
agents_api_smoke_assert_equals( array(), $disabled_targets, 'workspace target is disabled by default', $failures, $passes );
agents_api_smoke_assert_equals( false, agents_api_workspace_smoke_has_ability( 'agents/workspace-prepare' ), 'workspace abilities are not registered before opt-in', $failures, $passes );

$root = sys_get_temp_dir() . '/agents-api-safe-workspace-' . bin2hex( random_bytes( 4 ) );
mkdir( $root, 0755, true );

add_filter( 'agents_api_enable_safe_workspace', static fn(): bool => true );
add_filter( 'agents_api_safe_workspace_root', static fn(): string => $root );

do_action( 'wp_abilities_api_categories_init' );
do_action( 'wp_abilities_api_init' );

$targets = AgentsAPI\AI\Tasks\agents_execution_targets();
agents_api_smoke_assert_equals( 'agents-api/safe-execution-workspace', $targets[0]['id'] ?? '', 'workspace target registers when opted in', $failures, $passes );
agents_api_smoke_assert_equals( true, in_array( 'code.execution.safe-root', $targets[0]['capabilities'] ?? array(), true ), 'workspace target declares safe-root capability', $failures, $passes );
agents_api_smoke_assert_equals( true, $targets[0]['metadata']['isolated_from_site'] ?? false, 'workspace target declares site isolation', $failures, $passes );
agents_api_smoke_assert_equals( true, agents_api_workspace_smoke_has_ability( 'agents/workspace-prepare' ), 'workspace prepare ability registers when opted in', $failures, $passes );
agents_api_smoke_assert_equals( true, agents_api_workspace_smoke_has_ability( 'agents/workspace-write-file' ), 'workspace write ability registers when opted in', $failures, $passes );

$prepare = static fn( array $input ) => agents_api_workspace_smoke_execute( 'agents/workspace-prepare', $input );
$write   = static fn( array $input ) => agents_api_workspace_smoke_execute( 'agents/workspace-write-file', $input );
$read    = static fn( array $input ) => agents_api_workspace_smoke_execute( 'agents/workspace-read-file', $input );
$list    = static fn( array $input ) => agents_api_workspace_smoke_execute( 'agents/workspace-list', $input );

$prepared = call_user_func( $prepare, array( 'handle' => 'site-generation' ) );
agents_api_smoke_assert_equals( true, $prepared['success'] ?? false, 'prepare creates named workspace', $failures, $passes );
agents_api_smoke_assert_equals( true, is_dir( $root . '/site-generation' ), 'workspace directory exists under configured root', $failures, $passes );

$written = call_user_func(
	$write,
	array(
		'handle'  => 'site-generation',
		'path'    => 'artifacts/index.html',
		'content' => '<main>Hello</main>',
	)
);
agents_api_smoke_assert_equals( true, $written['success'] ?? false, 'write stores file inside workspace', $failures, $passes );

$read_result = call_user_func(
	$read,
	array(
		'handle' => 'site-generation',
		'path'   => 'artifacts/index.html',
	)
);
agents_api_smoke_assert_equals( '<main>Hello</main>', $read_result['content'] ?? '', 'read returns written workspace file', $failures, $passes );

$missing_read = call_user_func(
	$read,
	array(
		'handle' => 'site-generation',
		'path'   => 'missing/child.txt',
	)
);
agents_api_smoke_assert_equals( 'agents_workspace_path_not_found', $missing_read instanceof WP_Error ? $missing_read->get_error_code() : '', 'read preserves not-found error for a missing parent', $failures, $passes );

$listed = call_user_func( $list, array() );
agents_api_smoke_assert_equals( 'site-generation', $listed['workspaces'][0]['handle'] ?? '', 'list returns prepared workspace', $failures, $passes );

$traversal = call_user_func(
	$write,
	array(
		'handle'  => 'site-generation',
		'path'    => '../escape.txt',
		'content' => 'nope',
	)
);
agents_api_smoke_assert_equals( true, $traversal instanceof WP_Error, 'write rejects parent traversal', $failures, $passes );
agents_api_smoke_assert_equals( false, file_exists( $root . '/escape.txt' ), 'traversal does not write outside workspace', $failures, $passes );

// Leaf symlink escape (CWE-59 / CWE-367): a symlink planted at the leaf must not
// be followed on write. Without the fix the write is done through the unresolved
// pathname, so file_put_contents() follows a dangling symlink and creates the
// external target outside the isolated workspace root.
$outside = sys_get_temp_dir() . '/agents-api-safe-workspace-outside-' . bin2hex( random_bytes( 4 ) );
mkdir( $outside, 0755, true );
$captured = $outside . '/captured.txt';
symlink( $captured, $root . '/site-generation/leak.txt' );

$symlink_write = call_user_func(
	$write,
	array(
		'handle'  => 'site-generation',
		'path'    => 'leak.txt',
		'content' => 'leaked',
	)
);
agents_api_smoke_assert_equals( true, $symlink_write instanceof WP_Error, 'write rejects a leaf symlink', $failures, $passes );
agents_api_smoke_assert_equals( 'agents_workspace_path_escape', $symlink_write instanceof WP_Error ? $symlink_write->get_error_code() : '', 'write reports a leaf symlink as a path escape', $failures, $passes );
agents_api_smoke_assert_equals( false, file_exists( $captured ), 'write does not follow a leaf symlink outside the workspace', $failures, $passes );

// Leaf symlink escape on read: a planted symlink leaf (even one that resolves
// back inside the workspace) is rejected rather than dereferenced.
file_put_contents( $root . '/site-generation/secret.txt', 'SECRET' );
symlink( 'secret.txt', $root . '/site-generation/alias.txt' );

$symlink_read = call_user_func(
	$read,
	array(
		'handle' => 'site-generation',
		'path'   => 'alias.txt',
	)
);
agents_api_smoke_assert_equals( true, $symlink_read instanceof WP_Error, 'read rejects a leaf symlink', $failures, $passes );
agents_api_smoke_assert_equals( 'agents_workspace_path_escape', $symlink_read instanceof WP_Error ? $symlink_read->get_error_code() : '', 'read reports a leaf symlink as a path escape', $failures, $passes );

agents_api_workspace_smoke_rm( $outside );

// On multisite the workspace root is install-wide, so a per-site administrator
// must not reach it by default; only network administrators may.
if ( $GLOBALS['__agents_api_smoke_workspace_stub_caps'] ) {
	agents_api_smoke_assert_equals( true, AgentsAPI\Core\Workspace\agents_workspace_permission(), 'single-site administrator keeps workspace access', $failures, $passes );

	$GLOBALS['__agents_api_smoke_multisite']   = true;
	$GLOBALS['__agents_api_smoke_super_admin'] = false;
	agents_api_smoke_assert_equals( false, AgentsAPI\Core\Workspace\agents_workspace_permission(), 'multisite site administrator is denied workspace access', $failures, $passes );

	$GLOBALS['__agents_api_smoke_super_admin'] = true;
	agents_api_smoke_assert_equals( true, AgentsAPI\Core\Workspace\agents_workspace_permission(), 'multisite network administrator keeps workspace access', $failures, $passes );

	$GLOBALS['__agents_api_smoke_multisite'] = false;
}

// The site root itself is, by definition, "site-containing" in every backend —
// using ABSPATH avoids assuming the plugin happens to live inside the site tree.
add_filter( 'agents_api_safe_workspace_root', static fn(): string => rtrim( (string) ABSPATH, '/\\' ), 20 );

$blocked_targets = AgentsAPI\AI\Tasks\agents_execution_targets();
agents_api_smoke_assert_equals( array(), $blocked_targets, 'workspace target rejects site-containing root', $failures, $passes );

$blocked_prepare = call_user_func( $prepare, array( 'handle' => 'site-generation' ) );
agents_api_smoke_assert_equals( true, $blocked_prepare instanceof WP_Error, 'prepare rejects site-containing root', $failures, $passes );
agents_api_smoke_assert_equals( 'agents_workspace_root_not_isolated', $blocked_prepare->get_error_code(), 'prepare returns isolated root error code', $failures, $passes );

agents_api_workspace_smoke_rm( $root );

agents_api_smoke_finish( 'safe execution workspace', $failures, $passes );

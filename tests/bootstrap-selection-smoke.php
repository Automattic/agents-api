<?php
/**
 * Exercise copy selection and lazy loading in a fresh PHP process per scenario.
 *
 * @package AgentsAPI\Tests
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput -- Local CLI fixture files and output.
// Without a scenario argument, run every scenario in its own process.
if ( ! isset( $argv[1] ) ) {
	$exit = 0;
	foreach ( array( 'older-first', 'newer-first', 'late' ) as $agents_api_scenario ) {
		passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . $agents_api_scenario, $agents_api_scenario_exit );
		$exit = max( $exit, $agents_api_scenario_exit );
	}
	exit( $exit );
}

require_once __DIR__ . '/agents-api-smoke-helpers.php';
require_once dirname( __DIR__ ) . '/vendor/composer/ClassLoader.php';

$root = dirname( __DIR__ );
$old  = sys_get_temp_dir() . '/agents-api-selection-' . bin2hex( random_bytes( 8 ) );
mkdir( $old . '/src/Registry', 0755, true );
register_shutdown_function(
	static function () use ( $old ): void {
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $old, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $files as $file ) {
			if ( $file->isDir() ) {
				rmdir( $file->getPathname() );
			} else {
				unlink( $file->getPathname() );
			}
		}
		rmdir( $old );
	}
);

// A deliberately incomplete losing copy: even one of its source files loading
// (including through Composer when the winner lacks a symbol) is a regression.
// In the late scenario it is newer, but arrives after the winner has booted.
$scenario        = $argv[1] ?? '';
$fixture_version = 'late' === $scenario ? '9999.0.0' : '0.0.1';
$entry           = (string) file_get_contents( $root . '/agents-api.php' );
file_put_contents( $old . '/agents-api.php', preg_replace( '/Version: [^\r\n]+/', 'Version: ' . $fixture_version, $entry, 1 ) );
mkdir( $old . '/bootstrap' );
copy( $root . '/bootstrap/versions.php', $old . '/bootstrap/versions.php' );
file_put_contents( $old . '/bootstrap/runtime.php', '<?php throw new RuntimeException( "Booted the older runtime" );' );
$old_class = $old . '/src/Registry/class-wp-agent-old-only.php';
file_put_contents( $old_class, '<?php throw new RuntimeException( "Loaded a type from the older copy" );' );

$load_old = static function () use ( $old, $old_class ): void {
	$loader = new Composer\Autoload\ClassLoader();
	$loader->addClassMap(
		array(
			'WP_Agent'          => $old_class,
			'WP_Agent_Old_Only' => $old_class,
		)
	);
	$loader->register( true );
	// Mirror the files-autoloader's package-wide deduplication key.
	$key = array_search( dirname( __DIR__ ) . '/agents-api.php', require dirname( __DIR__ ) . '/vendor/composer/autoload_files.php', true );
	if ( empty( $GLOBALS['__composer_autoload_files'][ $key ] ) ) {
		$GLOBALS['__composer_autoload_files'][ $key ] = true;
		require $old . '/agents-api.php';
	}
};
$load_new = static function () use ( $root ): void {
	require $root . '/agents-api.php';
};

$failures = array();
$passes   = 0;
$expect   = static function ( $expected, $actual, string $message ) use ( &$failures, &$passes ): void {
	agents_api_smoke_assert_equals( $expected, $actual, $message, $failures, $passes );
};

$ready = array();
add_action(
	'agents_api_loaded',
	static function () use ( &$ready ): void {
		$ready[] = array( AGENTS_API_VERSION, AGENTS_API_PATH, AGENTS_API_PLUGIN_FILE, function_exists( 'wp_register_agent' ) );
	}
);

if ( 'late' === $scenario ) {
	do_action( 'plugins_loaded' );
	$load_new();
	$expect( 1, did_action( 'agents_api_loaded' ), 'a first late include boots synchronously' );
	$load_old();
} else {
	if ( 'older-first' === $scenario ) {
		$load_old();
		// The real Composer files loader must register this separate copy too.
		require $root . '/vendor/autoload.php';
	} elseif ( 'newer-first' === $scenario ) {
		$load_new();
		$load_old();
	} else {
		throw new InvalidArgumentException( 'Expected older-first, newer-first or late' );
	}
	$expect( false, defined( 'AGENTS_API_LOADED' ), 'including copies does not boot a runtime' );
	$expect( false, defined( 'AGENTS_API_VERSION' ), 'including copies does not publish a version' );
	$expect( false, function_exists( 'wp_register_agent' ), 'runtime functions are absent before selection' );
	$expect( false, class_exists( 'WP_Agent' ), 'a Composer classmap cannot load a runtime type before selection' );
	$expect( array(), preg_grep( '~^(?:' . preg_quote( $root, '~' ) . '|' . preg_quote( $old, '~' ) . ')/src/~', get_included_files() ), 'including copies loads no runtime source' );
	do_action( 'plugins_loaded' );
}

$version = get_file_data( $root . '/agents-api.php', array( 'version' => 'Version' ) )['version'];
$expect( array( array( $version, $root . '/', $root . '/agents-api.php', true ) ), $ready, 'load action fires once with the selected copy ready' );
$expect( $root . '/src/Registry/register-agents.php', ( new ReflectionFunction( 'wp_register_agent' ) )->getFileName(), 'function comes from the newer copy' );
$boot_files = get_included_files();
$expect( array(), preg_grep( '~/src/[^/]+/(class|interface)-[^/]+\.php$~', $boot_files ), 'boot does not include class or interface files' );

$expect( true, class_exists( 'WP_Agent' ), 'first use autoloads a class from the winner' );
$expect( true, interface_exists( 'AgentsAPI\AI\WP_Agent_Run_Control_Store' ), 'first use autoloads an interface from the winner' );
$expect( $root . '/src/Registry/class-wp-agent.php', ( new ReflectionClass( 'WP_Agent' ) )->getFileName(), 'class comes from the newer copy' );
$expect( 2, count( array_diff( get_included_files(), $boot_files ) ), 'only the requested class and interface are included' );
$expect( false, class_exists( 'WP_Agent_Old_Only' ), 'the losing Composer classmap cannot fill in missing symbols' );
$expect( array(), preg_grep( '~^' . preg_quote( $old, '~' ) . '/src/~', get_included_files() ), 'no runtime source comes from the older copy' );

agents_api_smoke_finish( 'Agents API bootstrap selection', $failures, $passes );

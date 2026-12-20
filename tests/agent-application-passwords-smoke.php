<?php
/**
 * Pure-PHP smoke for agent-scoped application passwords.
 *
 * @package AgentsAPI\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once __DIR__ . '/agents-api-smoke-helpers.php';

class WP {
	public array $query_vars = array();
}
class WP_User {
	public function __construct( public int $ID ) {}
}
class WP_Error {
	public array $errors = array();
	public function __construct( string $code = '', string $message = '', array $data = array() ) {
		if ( '' !== $code ) {
			$this->add( $code, $message, $data );
		}
	}
	public function add( string $code, string $message, array $data = array() ): void { $this->errors[ $code ] = array( $message, $data ); }
	public function has_errors(): bool { return array() !== $this->errors; }
}
class WP_Application_Passwords {
	public static array $store = array();
	public static function get_user_application_passwords( int $user_id ): array { return self::$store[ $user_id ] ?? array(); }
	public static function delete_application_password( int $user_id, string $uuid ): void {
		self::$store[ $user_id ] = array_values( array_filter( self::$store[ $user_id ] ?? array(), static fn( array $item ): bool => $item['uuid'] !== $uuid ) );
	}
	public static function create_new_application_password( int $user_id, array $args ): array {
		$item                      = array(
			'uuid'   => uniqid( 'uuid-', true ),
			'app_id' => $args['app_id'] ?? '',
			'name'   => $args['name'],
		);
		self::$store[ $user_id ][] = $item;
		return array( 'plain-password', $item );
	}
}
function get_userdata( int $user_id ) { return $user_id > 0 ? new WP_User( $user_id ) : false; }
function wp_is_application_passwords_available_for_user( WP_User $user ): bool { return 2 !== $user->ID; }
function sanitize_text_field( string $value ): string { return trim( $value ); }
function wp_unslash( string $value ): string { return stripslashes( $value ); }
function untrailingslashit( string $value ): string { return rtrim( $value, '/\\' ); }
function home_url( string $path ): string { return 'https://example.test' . $path; }
function rest_get_url_prefix(): string { return 'wp-json'; }

agents_api_smoke_require_module();

$passes   = 0;
$failures = array();

// Creation.
WP_Application_Passwords::$store[1] = array(
	array( 'uuid' => 'plain', 'app_id' => '', 'name' => 'Studio' ),
);
[ $password, $item ] = wp_create_agent_application_password( 1, 'Studio' );
agents_api_smoke_assert_equals( array( 'plain-password', AGENTS_API_APPLICATION_PASSWORD_APP_ID, 'Studio' ), array( $password, $item['app_id'], $item['name'] ), 'create returns a password tagged with the agent app_id', $failures, $passes );
wp_create_agent_application_password( 1, 'Studio' );
wp_create_agent_application_password( 1, 'Other client' );
$names = array_map( static fn( array $item ): string => $item['app_id'] . ':' . $item['name'], WP_Application_Passwords::$store[1] );
sort( $names );
agents_api_smoke_assert_equals( array( AGENTS_API_APPLICATION_PASSWORD_APP_ID . ':Other client', AGENTS_API_APPLICATION_PASSWORD_APP_ID . ':Studio', ':Studio' ), $names, 'creating twice with the same name leaves one, other passwords untouched', $failures, $passes );
agents_api_smoke_assert_equals( true, is_wp_error( wp_create_agent_application_password( 2, 'Studio' ) ), 'create returns WP_Error when application passwords are unavailable', $failures, $passes );

// Enforcement.
$authenticate = static function ( array $item, string $uri, array $get = array() ): ?int {
	$_SERVER['REQUEST_URI'] = $uri;
	$_GET                   = $get;
	$error                  = new WP_Error();
	do_action( 'wp_authenticate_application_password_errors', $error, new WP_User( 1 ), $item, 'plain-password' );
	return $error->has_errors() ? $error->errors['agents_api_application_password_out_of_scope'][1]['status'] : null;
};
$plain = array( 'uuid' => 'plain', 'app_id' => '', 'name' => 'Studio' );

$routes = array(
	'/agents-api/v1/agent/x'                                 => null,
	'/wp-abilities/v1/abilities/agents/list-channels/run'    => null,
	'/wp-abilities/v1/abilities/core/get-site-info/run'      => 401,
	'/wp-abilities/v1/abilities'                             => 401,
	'/wp/v2/users/me'                                        => 401,
);
foreach ( $routes as $route => $expected_status ) {
	agents_api_smoke_assert_equals( $expected_status, $authenticate( $item, '/wp-json' . $route ), 'scoped password route check: ' . $route, $failures, $passes );
}

agents_api_smoke_assert_equals( null, $authenticate( $item, '/?rest_route=/agents-api/v1/agent/x', array( 'rest_route' => '/agents-api/v1/agent/x' ) ), 'scoped password allowed on a ?rest_route= agent route', $failures, $passes );
agents_api_smoke_assert_equals( 401, $authenticate( $item, '/?rest_route=/wp/v2/users/me', array( 'rest_route' => '/wp/v2/users/me' ) ), 'scoped password refused on ?rest_route=/wp/v2/users/me', $failures, $passes );
agents_api_smoke_assert_equals( 401, $authenticate( $item, '/wp-json/agents-api/v1/agent/x?rest_route=/wp/v2/users/me', array( 'rest_route' => '/wp/v2/users/me' ) ), 'rest_route query var overrides the pretty path, as in WP::parse_request', $failures, $passes );
agents_api_smoke_assert_equals( 401, $authenticate( $item, '/wp-json/agents-api/v1/agents' ), 'scoped password refused on other agents-api routes', $failures, $passes );
agents_api_smoke_assert_equals( null, $authenticate( $plain, '/wp-json/wp/v2/users/me' ), 'password without the agent app_id is ignored', $failures, $passes );

$GLOBALS['wp']                           = new WP();
$GLOBALS['wp']->query_vars['rest_route'] = '/wp/v2/users/me';
agents_api_smoke_assert_equals( 401, $authenticate( $item, '/wp-json/agents-api/v1/agent/x' ), 'parsed rest_route query var is authoritative', $failures, $passes );
$GLOBALS['wp']->query_vars['rest_route'] = '/agents-api/v1/agent/x';
agents_api_smoke_assert_equals( null, $authenticate( $item, '/wp-json/agents-api/v1/agent/x' ), 'parsed agent rest_route is allowed', $failures, $passes );

define( 'XMLRPC_REQUEST', true );
$GLOBALS['wp']->query_vars['rest_route'] = '/wp-abilities/v1/abilities/agents/list-channels/run';
agents_api_smoke_assert_equals( 401, $authenticate( $item, '/xmlrpc.php' ), 'XML-RPC refusal takes precedence over an allowed REST route', $failures, $passes );
unset( $GLOBALS['wp'] );
agents_api_smoke_assert_equals( 401, $authenticate( $item, '/xmlrpc.php' ), 'scoped password refused on XML-RPC', $failures, $passes );
agents_api_smoke_assert_equals( null, $authenticate( $plain, '/xmlrpc.php' ), 'password without the agent app_id still works on XML-RPC', $failures, $passes );

agents_api_smoke_finish( 'agent application password', $failures, $passes );

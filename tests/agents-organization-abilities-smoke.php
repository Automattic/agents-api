<?php
/**
 * Exercise organization settings through the registered abilities.
 *
 * @package AgentsAPI\Tests
 */

// phpcs:disable -- Standalone smoke harness.
require_once __DIR__ . '/agents-api-smoke-helpers.php';

use AgentsAPI\AI\WP_Agent_Execution_Principal;

class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = array() ) {}
}

function get_option( string $name, mixed $default = false ): mixed { return $GLOBALS['smoke_options'][ $name ] ?? $default; }
function update_option( string $name, mixed $value, ?bool $autoload = null ): bool {
	$GLOBALS['smoke_options'][ $name ] = $value;
	$GLOBALS['smoke_autoload'][ $name ] = $autoload;
	return true;
}
function delete_option( string $name ): bool { unset( $GLOBALS['smoke_options'][ $name ] ); return true; }
function home_url(): string { return 'https://home.test/wp/'; }
function get_current_user_id(): int { return $GLOBALS['smoke_user']; }
function current_user_can( string $cap ): bool { return user_can( get_current_user_id(), $cap ); }
function user_can( int $id, string $cap ): bool {
	$caps = array( 'read' => $id > 0, 'edit_posts' => $id <= 2 && $id > 0, 'manage_options' => 1 === $id );
	return apply_filters( 'user_has_cap', $caps )[ $cap ] ?? false;
}
function wp_has_ability( string $name ): bool { return isset( $GLOBALS['smoke_abilities'][ $name ] ); }
function wp_register_ability( string $name, array $args ): void { $GLOBALS['smoke_abilities'][ $name ] = $args; }

agents_api_smoke_require_module();
do_action( 'wp_abilities_api_init' );

$as = static function ( int $user, string $name, ?array $input = null ) {
	$GLOBALS['smoke_user'] = $user;
	$ability = $GLOBALS['smoke_abilities'][ "agents/$name-organization" ];
	if ( ! $ability['permission_callback']( $input ) ) {
		return 'permission_denied';
	}
	$result = $ability['execute_callback']( $input );
	return $result instanceof WP_Error ? $result->code : $result;
};
$failures = array();
$passes   = 0;
$assert   = static function ( $expected, $actual, string $label ) use ( &$failures, &$passes ): void {
	agents_api_smoke_assert_equals( $expected, $actual, $label, $failures, $passes );
};

$none = array( 'organization' => null );
$assert( $none, $as( 1, 'get' ), 'no organization by default' );
$assert( 'agents_organization_invalid_name', $as( 1, 'update', array( 'sites' => array() ) ), 'creation requires a name' );
$assert(
	array( 'organization' => array( 'name' => 'Studio', 'sites' => array( 'https://other.test' ) ) ),
	$as( 1, 'update', array( 'name' => 'Studio', 'sites' => array( ' https://other.test/ ', home_url(), 'https://other.test' ) ) ),
	'admin creates an organization; references are normalized, deduplicated and exclude home'
);
$assert( array( 'agents_api_organization' => false ), $GLOBALS['smoke_autoload'], 'the setting is not autoloaded' );
$saved = array( 'organization' => array( 'name' => 'Studio', 'sites' => array( 'http://new.test/subsite' ) ) );
$assert( $saved, $as( 1, 'update', array( 'sites' => array( 'http://new.test/subsite/' ) ) ), 'admin changes only sites and keeps the name' );
$assert( 'agents_organization_invalid_site', $as( 1, 'update', array( 'name' => 'Not saved', 'sites' => array( 'https://valid.test', 'ftp://invalid.test' ) ) ), 'invalid URL is rejected' );
$assert( 'agents_organization_invalid_site', $as( 1, 'update', array( 'sites' => array( '' ) ) ), 'a blank site URL is rejected' );
$assert( 'agents_organization_invalid_sites', $as( 1, 'update', array( 'sites' => array_fill( 0, 101, 'https://other.test' ) ) ), 'the 100 URL limit applies before deduplication' );
$assert( $saved, $as( 2, 'get' ), 'team member reads the unchanged organization' );
$assert( 'permission_denied', $as( 2, 'update', $none ), 'team member cannot remove the organization' );
$assert( 'permission_denied', $as( 3, 'get' ), 'signed-in user outside the team cannot read' );

$token_principal = static fn () => WP_Agent_Execution_Principal::agent_token( 1, 'helper', 1 );
add_filter( 'agents_api_execution_principal', $token_principal );
$assert( 'permission_denied', $as( 1, 'update', $none ), 'an agent token cannot update even as an admin' );
remove_filter( 'agents_api_execution_principal', $token_principal );

update_option( 'unrelated_setting', true );
$assert( $none, $as( 1, 'update', $none ), 'admin removes the organization' );
$assert( $none, $as( 1, 'get' ), 'organization stays removed' );
$assert( array( 'unrelated_setting' => true ), $GLOBALS['smoke_options'], 'removing the organization deletes only its option' );
agents_api_smoke_finish( 'agents-organization-abilities', $failures, $passes );

<?php
/**
 * Smoke the upload ability and scoped application-password route check.
 *
 * @package AgentsAPI\Tests
 */

// phpcs:disable -- Standalone smoke harness.
require_once __DIR__ . '/agents-api-smoke-helpers.php';

use AgentsAPI\AI\WP_Agent_Execution_Principal;

class WP_User {
	public function __construct( public int $ID ) {}
}
class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
	public function add( string $code, string $message, array $data ): void { $this->__construct( $code, $message, $data ); }
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}

function get_current_user_id(): int { return $GLOBALS['upload_user']; }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function rest_authorization_required_code(): int { return is_user_logged_in() ? 403 : 401; }
function current_user_can( string $cap ): bool { return 1 === get_current_user_id() && 'upload_files' === $cap; }
function wp_has_ability( string $name ): bool { return isset( $GLOBALS['upload_abilities'][ $name ] ); }
function wp_register_ability( string $name, array $args ): void { $GLOBALS['upload_abilities'][ $name ] = $args; }
function untrailingslashit( string $value ): string { return rtrim( $value, '/\\' ); }
function wp_unslash( string $value ): string { return stripslashes( $value ); }
function home_url( string $path ): string { return 'https://example.test' . $path; }
function rest_get_url_prefix(): string { return 'wp-json'; }
function wp_max_upload_size(): int { return $GLOBALS['upload_limit']; }
function wp_basename( string $path ): string { return basename( $path ); }
function wp_tempnam( string $name ): string {
	return $GLOBALS['upload_temp'] = tempnam( sys_get_temp_dir(), 'agents-upload-' );
}
function wp_delete_file( string $path ): void { unlink( $path ); }
function wp_check_filetype_and_ext( string $path, string $name ): array {
	$real  = mime_content_type( $path );
	$valid = 'png' === pathinfo( $name, PATHINFO_EXTENSION ) && 'image/png' === $real;
	$type  = array(
		'ext'             => $valid ? 'png' : false,
		'type'            => $valid ? $real : false,
		'proper_filename' => false,
	);
	return apply_filters( 'wp_check_filetype_and_ext', $type, $path, $name, null, $real );
}
function wp_handle_sideload(): void {}
function wp_generate_attachment_metadata(): void {}
function media_handle_sideload( array $file, int $parent ): int|WP_Error {
	if ( $GLOBALS['upload_fail'] ) {
		return new WP_Error( 'upload_error', 'Could not move file.' );
	}
	$GLOBALS['uploaded'] = array( $file['name'], file_get_contents( $file['tmp_name'] ), get_current_user_id(), $parent );
	$GLOBALS['uploaded_type'] = $file['type'];
	$GLOBALS['upload_mimes']  = apply_filters( 'upload_mimes', array() );
	$GLOBALS['upload_path']   = sys_get_temp_dir() . '/' . $file['name'];
	rename( $file['tmp_name'], $GLOBALS['upload_path'] );
	return 21;
}
function wp_get_attachment_url( int $id ): string { return 'https://example.test/wp-content/uploads/' . basename( $GLOBALS['upload_path'] ); }
function get_attached_file( int $id ): string { return $GLOBALS['upload_path']; }
function get_post_mime_type( int $id ): string { return $GLOBALS['uploaded_type']; }

agents_api_smoke_require_module();
do_action( 'wp_abilities_api_init' );

$ability   = $GLOBALS['upload_abilities']['agents/upload-file'];
$passes    = 0;
$failures  = array();
$assert    = static function ( $expected, $actual, string $label ) use ( &$failures, &$passes ): void {
	agents_api_smoke_assert_equals( $expected, $actual, $label, $failures, $passes );
};
$upload    = static function ( array $input ) use ( $ability ) {
	$allowed = $ability['permission_callback']( $input );
	$result  = true === $allowed ? $ability['execute_callback']( $input ) : $allowed;
	return is_wp_error( $result ) ? $result->get_error_code() : $result;
};
$input     = array(
	'filename' => '../pixel.png',
	'data'     => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aR1sAAAAASUVORK5CYII=',
);
$bytes     = base64_decode( $input['data'], true );
$success   = array(
	'attachment_id' => 21,
	'url'           => 'https://example.test/wp-content/uploads/pixel.png',
	'filename'      => 'pixel.png',
	'media_type'    => 'image/png',
	'size'          => strlen( $bytes ),
);
$GLOBALS['upload_limit'] = strlen( $bytes );
$GLOBALS['upload_fail']  = false;
$GLOBALS['upload_user']  = 1;

$assert( true, $ability['meta']['show_in_rest'], 'upload is exposed through the Abilities API REST controller' );
$assert( $success, $upload( $input ), 'upload at the exact size limit returns the attachment and its URL' );
$assert( array( 'pixel.png', $bytes, 1, 0 ), $GLOBALS['uploaded'], 'core receives the sanitized name and decoded file as the current user' );
foreach ( array( 0, 2 ) as $user ) {
	$GLOBALS['upload_user'] = $user;
	$assert( 'agents_upload_file_forbidden', $upload( $input ), 'a caller without upload_files cannot upload' );
}
$GLOBALS['upload_user'] = 1;
foreach ( array( WP_Agent_Execution_Principal::agent_token( 1, 'helper', 7 ), WP_Agent_Execution_Principal::audience( 'visitor', 'helper' ) ) as $principal ) {
	$resolve = static fn () => $principal;
	add_filter( 'agents_api_execution_principal', $resolve );
	$assert( 'agents_upload_file_forbidden', $upload( $input ), 'a token cannot borrow the WordPress user’s upload_files' );
	remove_filter( 'agents_api_execution_principal', $resolve );
}

$assert( 'agents_upload_file_invalid_type', $upload( array( 'filename' => 'pixel.svg' ) + $input ), 'a disallowed extension is refused' );
$assert( false, is_file( $GLOBALS['upload_temp'] ), 'a type error cleans up the temporary file' );
$assert( 'agents_upload_file_invalid_type', $upload( array( 'data' => base64_encode( str_repeat( 'not an image', 4 ) ) ) + $input ), 'content not matching the extension is refused' );
$markdown = $upload( array( 'filename' => 'notes.md', 'data' => base64_encode( "# Notes\n" ) ) );
$assert( array( 'notes.md', 'text/markdown' ), array( $markdown['filename'] ?? '', $markdown['media_type'] ?? '' ), 'Markdown is accepted' );
$assert( array( 'md|markdown' => 'text/markdown' ), $GLOBALS['upload_mimes'], 'core allows Markdown during the upload' );
$assert( array(), apply_filters( 'upload_mimes', array() ), 'other uploads keep the site’s allowed types' );
$assert( 'agents_upload_file_invalid_type', $upload( array( 'filename' => 'notes.md', 'data' => $input['data'] ) ), 'binary content named .md is refused' );
$assert( 'agents_upload_file_invalid_data', $upload( array( 'data' => '###' ) + $input ), 'base64 is decoded strictly' );
--$GLOBALS['upload_limit'];
$assert( 'agents_upload_file_too_large', $upload( $input ), 'a payload one byte above the limit is refused' );
$assert( 'agents_upload_file_too_large', $upload( array( 'data' => str_repeat( '#', strlen( $input['data'] ) ) ) + $input ), 'oversized data is refused before base64 decoding' );
++$GLOBALS['upload_limit'];
$GLOBALS['upload_fail'] = true;
$assert( 'agents_upload_file_failed', $upload( $input ), 'a sideload error is returned' );
$assert( false, is_file( $GLOBALS['upload_temp'] ), 'a sideload error cleans up the temporary file' );
$GLOBALS['upload_fail'] = false;

$_SERVER['REQUEST_URI'] = '/wp-json/wp-abilities/v1/abilities/agents/upload-file/run';
$error                  = new WP_Error();
$item                   = array( 'app_id' => AGENTS_API_APPLICATION_PASSWORD_APP_ID );
do_action( 'wp_authenticate_application_password_errors', $error, new WP_User( 1 ), $item, 'plain-password' );
$assert( '', $error->get_error_code(), 'a scoped password is accepted by the upload ability route' );
$assert( $success, $upload( $input ), 'the authenticated user can run the REST-visible ability' );
$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/media';
do_action( 'wp_authenticate_application_password_errors', $error, new WP_User( 1 ), $item, 'plain-password' );
$assert( 'agents_api_application_password_out_of_scope', $error->get_error_code(), 'the same password cannot use the core media route' );

agents_api_smoke_finish( 'upload file ability', $failures, $passes );

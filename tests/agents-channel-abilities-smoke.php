<?php
/**
 * Exercise channel abilities through their registered callbacks and the table stores.
 *
 * @package AgentsAPI\Tests
 */

// phpcs:disable -- Standalone smoke harness.
require_once __DIR__ . '/agents-api-smoke-helpers.php';

if ( ! extension_loaded( 'pdo_sqlite' ) ) {
	echo "SKIP agents-channel-abilities-smoke: pdo_sqlite is not available.\n";
	return;
}

require_once __DIR__ . '/fixtures/conversation-sqlite.php';

function current_user_can( string $cap ): bool {
	return 'read' === $cap || ( 1 === get_current_user_id() && 'agents_record_conversations' === $cap );
}
function get_current_user_id(): int {
	return $GLOBALS['channel_smoke_user'];
}
function wp_has_ability( string $name ): bool {
	return isset( $GLOBALS['channel_smoke_abilities'][ $name ] );
}
function wp_register_ability( string $name, array $args ): void {
	$GLOBALS['channel_smoke_abilities'][ $name ] = $args;
}
function wp_generate_uuid4(): string {
	return bin2hex( random_bytes( 16 ) );
}
function sanitize_key( string $key ): string {
	return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $key ) );
}

agents_api_smoke_require_module();

use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Store;

$GLOBALS['wpdb'] = new wpdb();
$GLOBALS['channel_smoke_user'] = 1;
add_filter( 'agents_api_enable_default_conversation_store', static fn () => 'table' );
add_filter( 'agents_api_identity_links', static fn ( $links, $user ) => $GLOBALS['channel_smoke_links'][ $user ] ?? $links, 10, 2 );
update_option( AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store::MIGRATION_OPTION, 'done' );
do_action( 'init' );
do_action( 'wp_abilities_api_init' );

$run = static function ( string $name, array $input = array() ) {
	$ability = $GLOBALS['channel_smoke_abilities'][ 'agents/' . $name ];
	if ( ! $ability['permission_callback']( $input ) ) {
		return new WP_Error( 'permission_denied', 'Ability permission denied.' );
	}
	return $ability['execute_callback']( $input );
};
$failures = array();
$passes = 0;
$assert = static function ( $expected, $actual, string $label ) use ( &$failures, &$passes ): void {
	agents_api_smoke_assert_equals( $expected, $actual instanceof WP_Error ? $actual->get_error_code() : $actual, $label, $failures, $passes );
};
$channel_identity = array( 'connector' => 'discord', 'external_id' => 'room-7' );
$metadata = array( 'topic' => 'Announcements' );
$channel_input = $channel_identity + array( 'name' => 'General', 'parent' => array( 'external_id' => 'server-1' ), 'metadata' => $metadata );
$channel = $run( 'record-channel', $channel_input )['channel'];
$parent = $run( 'get-channel', array( 'id' => $channel['parent_id'] ) )['channel'];
$assert( 'server-1', $parent['external_id'], 'record creates a bare parent on the same connector' );
foreach ( array(
	'bare re-record preserves channel details' => array( '', 'General' ),
	're-record with a name replaces only the name' => array( 'Renamed', 'Renamed' ),
) as $label => list( $input_name, $expected_name ) ) {
	$result = $run( 'record-channel', $channel_identity + array( 'name' => $input_name ) );
	$assert(
		array( $channel['id'], $expected_name, $parent['id'], $metadata ),
		is_array( $result ) ? array( $result['channel']['id'], $result['channel']['name'], $result['channel']['parent_id'], $result['channel']['metadata'] ) : $result,
		$label
	);
}
$owner = array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $channel['id'] ) );
$session = $run( 'create-conversation-session', $owner )['session'];
$assert( 'channel', $session['owner_type'], 'bridge creates a channel-owned session' );
$id = array( 'session_id' => $session['session_id'] );
$message = static fn ( string $author, bool $bot = false ) => array(
	'id' => $author,
	'role' => 'user',
	'content' => 'Hello',
	'created_at' => '2026-01-01T01:02:03Z',
	'metadata' => array( 'author_id' => $author, 'author_display_name' => 'Example', 'author_is_bot' => $bot ),
);
$author = '532385681268408341';
$run( 'append-conversation-session', $id + $owner + array( 'messages' => array( $message( $author ), $message( 'bot', true ) ) ) );
$store = new WP_Agent_Channel_Store();
$assert( true, $store->has_participant( $channel['id'], array( $author ) ), 'append records author' );
$assert( true, $store->has_participant( $channel['id'], array( 'bot' ), false ), 'bot is recorded without granting membership' );
$page = $run( 'list-channels', array( 'limit' => 1 ) );
$assert( $channel['id'], $page['channels'][0]['id'], 'channels with session activity sort first' );
$assert( true, is_string( $page['channels'][0]['last_activity_gmt'] ), 'channel exposes latest session activity' );
$assert( $parent['id'], $run( 'list-channels', array( 'cursor' => $page['next_cursor'], 'limit' => 1 ) )['channels'][0]['id'], 'cursor resumes channel page' );

foreach ( array(
	'linked human' => array( 2, 'discord', $author, true ),
	'no link' => array( 3, '', '', false ),
	'link revoked' => array( 2, '', '', false ),
	'linked bot' => array( 3, 'discord', 'bot', false ),
	'wrong connector' => array( 2, 'slack', $author, false ),
) as $label => list( $user, $connector, $external, $allowed ) ) {
	$GLOBALS['channel_smoke_user'] = $user;
	$GLOBALS['channel_smoke_links'][ $user ] = '' === $connector ? array() : array( array( 'connector' => $connector, 'external_user_id' => $external ) );
	$assert( $allowed ? array( $channel['id'] ) : array(), array_column( $run( 'list-channels' )['channels'], 'id' ), "$label: channel listing" );
	$get = $run( 'get-conversation-session', $id + $owner );
	$assert( $allowed ? $session['session_id'] : 'agents_conversation_session_owner_forbidden', is_array( $get ) ? $get['session']['session_id'] : $get, "$label: session read" );
	$bare = $run( 'get-conversation-session', $id );
	$assert( $allowed ? $session['session_id'] : 'agents_conversation_session_owner_forbidden', is_array( $bare ) ? $bare['session']['session_id'] : $bare, "$label: session read by bare ID" );
}

$GLOBALS['channel_smoke_user'] = 1;
$assert( 'agents_conversation_session_owner_forbidden', $run( 'list-conversation-sessions', array( 'session_owner' => array( 'type' => 'unknown', 'key' => '1' ) ) ), 'unregistered owner denied' );
$assert( 'agents_conversation_session_owner_forbidden', $run( 'delete-conversation-session', $id + $owner ), 'bridge cannot delete a channel session' );
$private = $run( 'create-conversation-session' )['session'];
$private_id = array( 'session_id' => $private['session_id'] );
$run( 'append-conversation-session', $private_id + array( 'messages' => array( $message( 'old-author' ) ) ) );
$assert( 'user', $run( 'get-conversation-session', $private_id )['session']['owner_type'], 'user session remains readable by its owner' );
$GLOBALS['channel_smoke_user'] = 2;
$assert( 'agents_conversation_session_forbidden', $run( 'get-conversation-session', $private_id ), 'another user cannot read user session' );
$assert( 'permission_denied', $run( 'move-conversation-session', $private_id + array( 'channel_id' => $channel['id'] ) ), 'only a recorder can move a session' );
$GLOBALS['channel_smoke_user'] = 1;
$second = $run( 'record-channel', array( 'connector' => 'discord', 'external_id' => 'room-8', 'name' => 'Second' ) )['channel'];
$moved = $run( 'move-conversation-session', $private_id + array( 'channel_id' => $second['id'] ) );
$assert( (string) $second['id'], $moved['session']['owner_key'], 'move changes owner' );
$assert( true, $store->has_participant( $second['id'], array( 'old-author' ) ), 'move backfills existing authors' );
$GLOBALS['channel_smoke_user'] = 2;
$GLOBALS['channel_smoke_links'][2] = array( array( 'connector' => 'discord', 'external_user_id' => 'old-author' ) );
$second_owner = array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $second['id'] ) );
$assert( array( $private['session_id'] ), array_column( $run( 'list-conversation-sessions', $second_owner )['sessions'], 'session_id' ), 'moved session is discoverable through the new owner scope' );
$assert( $private['session_id'], $run( 'append-conversation-session', $private_id + array( 'messages' => array( $message( 'unverified' ) ) ) )['session']['session_id'], 'participants can append' );
$assert( false, $store->has_participant( $second['id'], array( 'unverified' ) ), 'participants cannot grant access with an author claim' );

$GLOBALS['channel_smoke_user'] = 1;
$native = $run( 'record-channel', array( 'connector' => '', 'external_id' => '', 'name' => 'Native' ) )['channel'];
$store->record_participant( $native['id'], 'wp:3' );
$GLOBALS['channel_smoke_user'] = 3;
$assert( $native['id'], $run( 'get-channel', array( 'id' => $native['id'] ) )['channel']['id'], 'native read uses the WP participant ID' );

exit( array() === $failures ? 0 : 1 );

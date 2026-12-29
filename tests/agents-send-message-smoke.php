<?php
/**
 * Exercise agent sends with the registered abilities and the built-in stores.
 *
 * @package AgentsAPI\Tests
 */

// phpcs:disable -- Standalone smoke harness.
require_once __DIR__ . '/agents-api-smoke-helpers.php';

if ( ! extension_loaded( 'pdo_sqlite' ) ) {
	echo "SKIP agents-send-message-smoke: pdo_sqlite is not available.\n";
	return;
}

require_once __DIR__ . '/fixtures/conversation-sqlite.php';

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use AgentsAPI\AI\Tools\WP_Agent_Ability_Tool_Executor;
use AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store;

function get_current_user_id(): int { return $GLOBALS['send_user']; }
function wp_set_current_user( int $id ): void { $GLOBALS['send_user'] = $id; }
function wp_cache_set( string $key, mixed $value, string $group ): void {
	// The fixture reads options from memory; mirror the committed option cache.
	if ( 'options' === $group ) {
		$GLOBALS['row_store_options'][ $key ] = $value;
	}
}
function get_userdata( int $id ): object { return (object) array( 'ID' => $id, 'display_name' => 'Person ' . $id ); }
function user_can( int $id, string $cap ): bool { return $id > 0 && in_array( $cap, array( 'read', 'edit_posts', 'manage_options' ), true ); }
function current_user_can( string $cap ): bool { return user_can( get_current_user_id(), $cap ); }
function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }
function wp_html_excerpt( string $text, int $length, string $more = '' ): string { return strlen( $text ) > $length ? substr( $text, 0, $length ) . $more : $text; }
function sanitize_key( string $key ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $key ) ); }
function wp_generate_uuid4(): string { return bin2hex( random_bytes( 16 ) ); }
function wp_has_ability( string $name ): bool { return isset( $GLOBALS['send_abilities'][ $name ] ); }
function wp_register_ability( string $name, array $args ): void { $GLOBALS['send_abilities'][ $name ] = $args; }
function wp_get_ability( string $name ): ?WP_Ability { return wp_has_ability( $name ) ? new WP_Ability( $GLOBALS['send_abilities'][ $name ] ) : null; }
class WP_Ability {
	public function __construct( private array $args ) {}
	public function execute( array $input ) {
		return ( $this->args['permission_callback'] )( $input ) ? ( $this->args['execute_callback'] )( $input ) : new WP_Error( 'permission_denied', 'Ability permission denied.' );
	}
	public function get_input_schema(): array { return $this->args['input_schema']; }
	public function get_meta(): array { return $this->args['meta'] ?? array(); }
}

agents_api_smoke_require_module();
$GLOBALS['wpdb'] = new class() extends wpdb {
	public function suppress_errors( bool $suppress = true ): bool { return false; }
	public function query( string $sql ): int|false { return parent::query( str_replace( 'INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $sql ) ); }
	public function get_var( string $sql ): ?string { return parent::get_var( preg_replace( '/ FOR UPDATE$/', '', $sql ) ); }
};
wp_set_current_user( 1 );
add_action( 'wp_agents_api_init', static function (): void {
	foreach ( array( 'sender', 'worker' ) as $agent ) {
		wp_register_agent( $agent, array( 'label' => $agent ) );
	}
} );
add_filter( 'agents_api_enable_default_conversation_store', static fn() => 'table' );
add_filter( 'agents_chat_mention_depth_limit', static fn() => 1 );
add_filter( 'agents_chat_permission', static fn( bool $allowed, array $input ): bool => $allowed && ( 'worker' !== ( $input['agent'] ?? null ) || empty( $GLOBALS['send_deny_worker'] ) ), 10, 2 );
update_option( WP_Agent_Table_Conversation_Store::MIGRATION_OPTION, 'done' );
do_action( 'init' );
do_action( 'wp_abilities_api_init' );

$run = static fn( string $name, array $input ) => WP_Agent_Ability_Dispatcher::dispatch( 'agents/' . $name, $input );
$must = static function ( $result ): array {
	if ( is_wp_error( $result ) ) {
		throw new RuntimeException( $result->get_error_code() . ': ' . $result->get_error_message() );
	}
	return $result;
};
$failures = array();
$passes = 0;
$check = static function ( $expected, $actual, string $label ) use ( &$failures, &$passes ): void {
	agents_api_smoke_assert_equals( $expected, is_wp_error( $actual ) ? $actual->get_error_code() : $actual, $label, $failures, $passes );
};
$channel = static fn( string $name, array $args = array() ): array => $must( $run( 'create-channel', array( 'name' => $name ) + $args ) )['channel'];
$origin = $channel( 'Origin', array( 'agent' => 'sender' ) );
$target = $channel( 'Target', array( 'agent' => 'sender', 'members' => array( 'user:2' ), 'threads' => 'existing-only' ) );
$main = static fn( array $channel ): string => $must( $run( 'create-conversation-session', array( 'main' => true, 'session_owner' => array( 'type' => 'channel', 'key' => (string) $channel['id'] ) ) ) )['session']['session_id'];
$origin_id = $main( $origin );
$target_id = $main( $target );
$read = static fn( string $id ): array => $must( $run( 'get-conversation-session', array( 'session_id' => $id ) ) )['session'];
wp_set_current_user( 2 );
$denied = array(
	'person only' => $channel( 'Person only', array( 'members' => array( 'user:1' ) ) ),
	'agent only' => $channel( 'Agent only', array( 'agent' => 'sender' ) ),
);
wp_set_current_user( 1 );
$stop = $channel( 'Hop limit', array( 'agent' => 'worker' ) );
$stop_id = $main( $stop );

$send = static function ( array $turn, array $input, ?string $agent = null ) {
	return WP_Agent_Ability_Dispatcher::dispatch_for_model( 'agents/send-message', $input, WP_Agent_Ability_Dispatcher::CALLER_TOOL_EXECUTOR, $agent ?? $turn['agent'], chat_claim: array(
		'run_id' => $turn['run_id'], 'token' => $turn['_agents_run_claim_token'], 'workspace' => null,
	) );
};
$receipts = array();
$turns = array();
$base = array( 'message' => 'Work on this', 'idempotency_key' => 'task', 'mentions' => array( array( 'type' => 'agent', 'id' => 'worker' ) ) );
$handler = static function ( array $turn ) use ( $send, $base, $denied, $target, $stop_id, &$receipts, &$turns, $check, $origin_id ): array {
	$turns[] = array( $turn['agent'], $turn['session_id'], get_current_user_id(), $turn['principal']['acting_user_id'] ?? null, $turn['allow_only'] ?? null );
	if ( $turn['session_id'] === $origin_id ) {
		$input = array( 'channel_id' => $target['id'], 'start_thread' => true, 'title' => 'Task thread' ) + $base;
		$receipts['wrong agent'] = $send( $turn, $input, 'worker' );
		foreach ( $denied as $label => $channel ) {
			$receipts[ $label ] = $send( $turn, array( 'channel_id' => $channel['id'], 'start_thread' => true, 'idempotency_key' => $label ) + $base );
		}
		$GLOBALS['send_deny_worker'] = true;
		$receipts['mention denied'] = $send( $turn, $input );
		unset( $GLOBALS['send_deny_worker'] );
		wp_set_current_user( 2 );
		$tool = new WP_Agent_Ability_Tool_Executor();
		$result = $tool->executeWP_Agent_Tool_Call( array( 'tool_name' => 'send', 'parameters' => array( 'run_id' => 'model-selected' ) + $input ), array( 'ability' => 'agents/send-message' ), array( 'agent_slug' => 'sender' ) + $turn );
		$receipts['send'] = $result['result'] ?? $result;
		$check( 2, get_current_user_id(), 'send restores the runtime WordPress user' );
		$receipts['repeat'] = $send( $turn, $input );
		$receipts['origin run'] = $turn;
		wp_set_current_user( 1 );
	} else {
		$receipts['hop limit'] = $send( $turn, array( 'session_id' => $stop_id ) + $base );
	}
	return array( 'session_id' => $turn['session_id'], 'reply' => 'Done' );
};
add_filter( 'wp_agent_chat_handler', static fn() => $handler );
$must( $run( 'chat', array( 'session_id' => $origin_id, 'message' => 'Start the task', 'allow_only' => array( 'send' ) ) ) );
foreach ( $denied as $label => $channel ) {
	$check( 'agents_conversation_session_owner_forbidden', $receipts[ $label ], "$label: refused" );
	wp_set_current_user( 'agent only' === $label ? 2 : 1 );
	$check( null, $must( $run( 'get-channel', array( 'id' => $channel['id'] ) ) )['channel']['main_session_id'], "$label: no conversation created" );
}
wp_set_current_user( 1 );
$check( 'agents_send_run_forbidden', $receipts['wrong agent'], 'another agent cannot borrow the run' );
$check( 'agents_send_mention_forbidden', $receipts['mention denied'], 'the original person must be allowed to chat with the mentioned agent' );
$check( 'agents_send_run_forbidden', $send( $receipts['origin run'], array( 'channel_id' => $target['id'] ) + $base ), 'an ended run cannot send' );
$sent = $must( $receipts['send'] );
$thread = $read( $sent['session_id'] );
$check( $target_id, $sent['message_session_id'], 'send posts in the target main conversation' );
$check( $sent, $receipts['repeat'], 'the same key returns the original receipt' );
$check( array( $sent['message_id'] ), array_column( $read( $target_id )['messages'], 'id' ), 'a repeated key posts only once' );
$check( 'Task thread', $thread['title'], 'a send starts a named thread' );
$check( array( 'worker' ), array_column( $sent['responders'], 'agent_slug' ), 'only the mentioned worker answers' );
$check( array( array( 'sender', $origin_id, 1, null, array( 'send' ) ), array( 'worker', $sent['session_id'], 1, 1, array( 'send' ) ) ), $turns, 'worker runs in the thread as the asking person with the original tool limit' );
$check( array(), $receipts['hop limit']['responders'] ?? null, 'the next cross-conversation hop starts no turns' );
$check( 1, count( $read( $stop_id )['messages'] ), 'the hop limit still keeps the post' );
foreach ( array( 1, 2 ) as $viewer ) {
	wp_set_current_user( $viewer );
	$metadata = $read( $sent['session_id'] )['messages'][0]['metadata'];
	$check( 'sender', $metadata['agent_slug'], 'the message author is the agent' );
	$check( 1, $metadata['acting_user_id'], 'the person is recorded separately' );
	$check( false, isset( $metadata['_agents_send_origin'] ), 'private origin metadata never appears directly' );
	$check( 1 === $viewer ? array( 'agent' => 'sender', 'session_id' => $origin_id, 'run_id' => $receipts['origin run']['run_id'] ) : null, $metadata['origin'] ?? null, 'origin follows the reader’s access' );
}
agents_api_smoke_finish( 'agents-send-message-smoke', $failures, $passes );

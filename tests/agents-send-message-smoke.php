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
use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Member_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Pause_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store;

use function AgentsAPI\AI\Connectors\agents_a2a_site_workspace;

function get_current_user_id(): int { return $GLOBALS['send_user']; }
function wp_set_current_user( int $id ): void { $GLOBALS['send_user'] = $id; }
function wp_cache_set( string $key, mixed $value, string $group ): void {
	// The fixture reads options from memory; mirror the committed option cache.
	if ( 'options' === $group ) {
		$GLOBALS['row_store_options'][ $key ] = $value;
	}
}
function get_userdata( int $id ): object { return (object) array( 'ID' => $id, 'display_name' => 'Person ' . $id ); }
function user_can( int $id, string $cap ): bool { return $id > 0 && $id !== ( $GLOBALS['send_revoked_user'] ?? 0 ) && in_array( $cap, array( 'read', 'edit_posts', 'manage_options' ), true ); }
function current_user_can( string $cap ): bool { return user_can( get_current_user_id(), $cap ); }
function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }
function wp_html_excerpt( string $text, int $length, string $more = '' ): string { return strlen( $text ) > $length ? substr( $text, 0, $length ) . $more : $text; }
function sanitize_key( string $key ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $key ) ); }
function wp_generate_uuid4(): string { return bin2hex( random_bytes( 16 ) ); }
function wp_has_ability( string $name ): bool { return isset( $GLOBALS['send_abilities'][ $name ] ); }
function wp_register_ability( string $name, array $args ): void { $GLOBALS['send_abilities'][ $name ] = $args; }
function has_action( string $hook ): bool { return ! empty( $GLOBALS['__agents_api_smoke_actions'][ $hook ] ); }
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
add_filter( 'agents_chat_mention_depth_limit', static fn() => $GLOBALS['send_hops'] ?? 1 );
add_filter( 'agents_chat_send_callback_limit', static fn() => $GLOBALS['send_callback_limit'] ?? 10 );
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

$model = static function ( string $ability, array $turn, array $input, ?string $agent = null ) {
	return WP_Agent_Ability_Dispatcher::dispatch_for_model( 'agents/' . $ability, $input, WP_Agent_Ability_Dispatcher::CALLER_TOOL_EXECUTOR, $agent ?? $turn['agent'], chat_claim: array(
		'run_id' => $turn['run_id'], 'token' => $turn['_agents_run_claim_token'], 'workspace' => null,
	) );
};
// A host whose runtime works outside the loop names the claim itself.
$as_host = static function ( array $turn, callable $do ) {
	$session = static fn(): string => $turn['session_id'];
	$claim = static fn( $current, string $agent, string $session_id ) => array( $turn['agent'], $turn['session_id'] ) === array( $agent, $session_id )
		? array( 'run_id' => $turn['run_id'], 'token' => $turn['_agents_run_claim_token'] ) : $current;
	add_filter( 'agents_api_current_session_id', $session );
	add_filter( 'agents_api_current_chat_claim', $claim, 10, 3 );
	try {
		return $do();
	} finally {
		remove_filter( 'agents_api_current_session_id', $session );
		remove_filter( 'agents_api_current_chat_claim', $claim, 10 );
	}
};
$send = static fn( array $turn, array $input, ?string $agent = null ) => $model( 'send-message', $turn, $input, $agent );
$receipts = array();
$turns = array();
$base = array( 'message' => 'Work on this', 'idempotency_key' => 'task', 'mentions' => array( array( 'type' => 'agent', 'id' => 'worker' ) ) );
$handler = static function ( array $turn ) use ( $send, $base, $denied, $target, $stop_id, &$receipts, &$turns, $check, $origin_id ): array {
	$turns[] = array( $turn['agent'], $turn['session_id'], get_current_user_id(), $turn['principal']['acting_user_id'] ?? null, $turn['allow_only'] ?? null );
	if ( $turn['judge'] ?? false ) {
		$receipts['context'] = $turn['context_sections'];
		return array( 'declined' => true );
	}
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
add_filter( 'wp_agent_chat_handler', static function () use ( &$handler ) { return $handler; } );
$must( $run( 'chat', array( 'session_id' => $origin_id, 'message' => 'Start the task', 'allow_only' => array( 'send' ) ) ) );
foreach ( $denied as $label => $denied_channel ) {
	$check( 'agents_conversation_session_owner_forbidden', $receipts[ $label ], "$label: refused" );
	wp_set_current_user( 'agent only' === $label ? 2 : 1 );
	$check( null, $must( $run( 'get-channel', array( 'id' => $denied_channel['id'] ) ) )['channel']['main_session_id'], "$label: no conversation created" );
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
$check( array( array( 'sender', $origin_id, 1, null, array( 'send' ) ), array( 'worker', $sent['session_id'], 1, 1, array( 'send' ) ), array( 'sender', $origin_id, 1, 1, array( 'send' ) ) ), $turns, 'worker runs in the thread as the asking person with the original tool limit' );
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
wp_set_current_user( 1 );
$check( true, str_contains( $receipts['context'], 'Target / Task thread' ), 'callback context names the target' );
$check( true, str_contains( $receipts['context'], 'worker (completed): Done' ), 'callback context includes the attributed reply' );
$check( true, str_contains( json_encode( $thread['messages'] ), 'mention depth limit' ), 'the blocked send leaves a notice in its origin' );

// Use the same source thread for each kind of send and inspect it before the run replies.
$source_channel = $channel( 'Sent records', array( 'agent' => 'sender', 'members' => array( 'user:2' ) ) );
$source_main = $main( $source_channel );
$must( $run( 'append-conversation-session', array( 'session_id' => $source_main, 'messages' => array( array( 'id' => 'seed', 'role' => 'user', 'content' => 'A thread to send from' ) ) ) ) );
$source_id = $must( $run( 'create-conversation-session', array( 'parent_session_id' => $source_main, 'origin_item_id' => 'seed' ) ) )['session']['session_id'];
$private_target = $channel( 'Private target', array( 'agent' => 'sender', 'threads' => 'existing-only' ) );
$private_target_id = $main( $private_target );
$per_message = $channel( 'Per-message target', array( 'agent' => 'sender', 'threads' => 'per-message' ) );
$per_message_id = $main( $per_message );
$summary = static function () use ( $read, $source_main, $source_channel, $source_id, $run, $must ): array {
	$listed = $must( $run( 'list-conversation-sessions', array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $source_channel['id'] ) ) ) )['sessions'];
	$row = array_column( $listed, null, 'session_id' )[ $source_id ];
	return $read( $source_main )['messages'][0]['thread'] + array( 'listed_count' => $row['message_count'] );
};
$system_saves = 0;
$notifications = array();
add_action( 'agents_api_conversation_messages_saved', static function ( array $event ) use ( &$system_saves, $source_id ): void {
	if ( $source_id === $event['session_id'] && array( 'system' ) === array_column( $event['messages'], 'role' ) ) {
		++$system_saves;
	}
} );
add_action( 'agents_api_conversation_event', static function ( string $type, array $event ) use ( &$notifications ): void {
	$notifications[] = $event['session_id'];
}, 10, 2 );
foreach ( array(
	'plain'       => array( array( 'session_id' => $private_target_id ), $private_target_id, false ),
	'explicit'    => array( array( 'channel_id' => $private_target['id'], 'start_thread' => true ), $private_target_id, true ),
	'per-message' => array( array( 'channel_id' => $per_message['id'], 'mentions' => $base['mentions'] ), $per_message_id, true ),
) as $case => list( $destination, $main_id, $starts_thread ) ) {
	$handler = static function ( array $turn ) use ( $case, $source_id, $destination, $main_id, $starts_thread, $denied, $read, $summary, $send, $must, $check, &$system_saves, &$notifications ): array {
		if ( $turn['session_id'] !== $source_id || ! empty( $turn['_agents_send_callback_for'] ) ) {
			return ! empty( $turn['_agents_send_callback_for'] ) ? array( 'declined' => true ) : array( 'reply' => 'Follow-up' );
		}
		$before = $summary();
		$count = count( $read( $source_id )['messages'] );
		$saves = $system_saves;
		$notifications = array();
		$args = array( 'message' => 'Private destination post', 'idempotency_key' => 'record' );
		$check( 'agents_conversation_session_owner_forbidden', $send( $turn, array( 'channel_id' => $denied['agent only']['id'] ) + $args ), "$case: refused send" );
		$receipt = $must( $send( $turn, $destination + $args ) );
		$check( $receipt, $send( $turn, $destination + $args ), "$case: replay returns receipt" );
		$check( $saves + 1, $system_saves, "$case: only one notice save event" );
		$check( false, in_array( $source_id, $notifications, true ), "$case: no unread notification for the notice" );
		$check( json_encode( $before ), json_encode( $summary() ), "$case: thread preview, count, participants and activity stay the same" );
		$check( $starts_thread, $main_id !== $receipt['session_id'], "$case: receipt identifies the follow-up conversation" );
		$check( true, in_array( $receipt['message_id'], array_column( $read( $receipt['session_id'] )['messages'], 'id' ), true ), "$case: the referenced transcript holds the post" );
		foreach ( array( 1, 2 ) as $viewer ) {
			wp_set_current_user( $viewer );
			$messages = $read( $source_id )['messages'];
			$notice = $messages[ $count ];
			$check( array( $count + 1, 'system', 'Sent a message to another conversation.', false ), array( count( $messages ), $notice['role'], $notice['content'], isset( $notice['metadata']['_agents_sent'] ) ), "$case: one generic, public system item" );
			$expected = 1 === $viewer ? array( 'session_id' => $receipt['session_id'], 'message_id' => $receipt['message_id'], 'run_id' => $turn['run_id'], 'agent' => 'sender' ) : null;
			$check( $expected, $notice['metadata']['sent'] ?? null, "$case: link follows viewer access" );
		}
		wp_set_current_user( 1 );
		return array( 'reply' => 'Source reply' );
	};
	$must( $run( 'chat', array( 'session_id' => $source_id, 'message' => 'Send this' ) ) );
	$check( 'Source reply', $summary()['last_message']['preview'], "$case: the run still appends its own reply" );
}

// Reject only the notice write: the target post and its replayable receipt must survive.
$message_table = ( new WP_Agent_Table_Conversation_Store() )->messages_table_name();
$GLOBALS['wpdb']->pdo->exec( "CREATE TRIGGER reject_sent_notice BEFORE INSERT ON {$message_table} WHEN json_extract(NEW.metadata, '$._agents_sent') IS NOT NULL BEGIN SELECT RAISE(ABORT, 'notice write failed'); END" );
$handler = static function ( array $turn ) use ( $send, $private_target_id, $must, $check, $read, &$system_saves ): array {
	$saves = $system_saves;
	$input = array( 'session_id' => $private_target_id, 'idempotency_key' => 'failed-notice', 'message' => 'Still delivered' );
	$receipt = $must( $send( $turn, $input ) );
	$check( $receipt, $send( $turn, $input ), 'a rejected notice still leaves a replayable receipt' );
	$check( $saves, $system_saves, 'a rejected notice publishes no save event' );
	$check( true, in_array( $receipt['message_id'], array_column( $read( $private_target_id )['messages'], 'id' ), true ), 'a rejected notice does not roll back the target post' );
	return array( 'reply' => 'Sent' );
};
$must( $run( 'chat', array( 'session_id' => $source_id, 'message' => 'Send despite the write failure' ) ) );
$GLOBALS['wpdb']->pdo->exec( 'DROP TRIGGER reject_sent_notice' );

$fake = array( 'session_id' => $private_target_id, 'message_id' => 'fake', 'agent' => 'sender', 'run_id' => 'fake' );
$forged = array_fill_keys( array( '_agents_sent', '_agents_send_origin', 'sent', 'origin' ), $fake );
$must( $run( 'append-conversation-session', array( 'session_id' => $source_id, 'messages' => array( array( 'role' => 'system', 'content' => 'Untrusted metadata', 'metadata' => $forged ) ) ) ) );
$messages = $read( $source_id )['messages'];
$check( array(), array_intersect_key( end( $messages )['metadata'], $forged ), 'public appends cannot forge send links' );

$token_input = static fn( array $turn ): array => array( 'run_id' => $turn['run_id'], 'claim_token' => $turn['_agents_run_claim_token'] );
$finish = static function ( array $turn, string $status = 'completed' ) use ( $run, $must, $token_input ): void {
	if ( 'completed' === $status && 'worker' === $turn['agent'] ) {
		$must( $run( 'append-chat-run-messages', $token_input( $turn ) + array( 'messages' => array( array( 'role' => 'assistant', 'content' => 'A private result' ) ) ) ) );
	}
	$must( $run( 'set-chat-run-status', $token_input( $turn ) + array( 'status' => $status ) ) );
};
foreach ( array(
	'two threads' => array( 'queued', 'queued' ),
	'sender ends last' => array( 'completed', 'completed' ),
	'failed target' => array( 'failed' ),
	'cancelled target' => array( 'cancelled' ),
	'hand-off' => array( 'handoff' ),
	'hand-off to an agent the send also called' => array( 'handoff' ),
	'callback limit' => array( 'repeat' ),
	'no responders' => array( 'none' ),
	'abandoned hold' => array( 'queued' ),
	'busy origin' => array( 'queued' ),
	'busy target' => array( 'queued' ),
	'paused origin' => array( 'queued' ),
	'paused target' => array( 'queued' ),
	'one of two targets paused' => array( 'queued', 'queued' ),
	'asking person loses access' => array( 'queued' ),
) as $case => $modes ) {
	$origin_id = $main( $channel( 'Origin ' . $case, array( 'agent' => 'sender', 'members' => array( 'user:2' ) ) ) );
	$busy_target_id = '';
	if ( 'busy target' === $case ) {
		$busy_channel = $channel( 'Busy Target', array( 'agent' => 'worker' ) );
		$busy_target_id = $main( $busy_channel );
		$must( $run( 'update-member', array( 'scope' => array( 'type' => 'channel', 'id' => (string) $busy_channel['id'] ), 'member' => 'agent:sender', 'operation' => 'set' ) ) );
	}
	$pending = array();
	$callbacks = array();
	$GLOBALS['send_callback_limit'] = 'callback limit' === $case ? 1 : 10;
	$GLOBALS['send_hops'] = 3;
	$handler = static function ( array $turn ) use ( $send, $base, $target, $case, $modes, $origin_id, $busy_target_id, &$pending, &$callbacks, $check, $must, $run, $token_input, $as_host ): array|WP_Error {
		if ( ! empty( $turn['_agents_send_callback_for'] ) ) {
			$callbacks[] = $turn['context_sections'];
			$input = $token_input( $turn ) + array( 'session_id' => $origin_id, 'agent' => 'sender' );
			$check( true, str_contains( $must( $run( 'compose-chat-context', $input ) )['text'], end( $callbacks ) ), "$case: external runtime composes the same replies" );
			wp_set_current_user( 2 );
			$check( true, str_contains( $must( $run( 'compose-chat-context', $input ) )['text'], end( $callbacks ) ), "$case: the runtime's own account composes them too" );
			$check( 2, get_current_user_id(), "$case: composing keeps the current account" );
			wp_set_current_user( 1 );
			$check( false, str_contains( $must( $run( 'compose-chat-context', array_replace( $input, array( 'claim_token' => 'wrong' ) ) ) )['text'], 'Replies to work' ), "$case: callback context needs the run claim" );
			$unnamed = array( 'session_id' => $origin_id, 'agent' => 'sender' );
			$composed = $as_host( $turn, static fn(): array => $must( $run( 'compose-chat-context', $unnamed ) ) );
			$check( array( true, false ), array( str_contains( $composed['text'], end( $callbacks ) ), str_contains( $must( $run( 'compose-chat-context', $unnamed ) )['text'], 'Replies to work' ) ), "$case: a host can name the claimed turn it composes for" );
			$check( array( 0, 1, array( 'send' ) ), array( $turn['_agents_hops'], $turn['principal']['acting_user_id'], $turn['allow_only'] ), "$case: callback restores depth, principal, and tools" );
			if ( 'callback limit' !== $case ) {
				return array( 'declined' => true );
			}
		}
		if ( 'busy target' === $case && $turn['session_id'] === $busy_target_id ) {
			if ( ! isset( $pending['busy'] ) ) {
				$pending['busy'] = $turn;
				return array( 'status' => 'queued' );
			}
			return array( 'reply' => 'A private result' );
		}
		if ( $turn['session_id'] === $origin_id ) {
			if ( 'busy origin' === $case && isset( $pending['worker-0'] ) ) {
				$pending['busy'] = $turn;
				return array( 'status' => 'queued' );
			}
			foreach ( $modes as $index => $mode ) {
				$input = array( 'channel_id' => $target['id'], 'start_thread' => true, 'title' => "$case $index", 'idempotency_key' => "task-$index" ) + $base;
				if ( 'hand-off to an agent the send also called' === $case ) {
					$input['mentions'][] = array( 'type' => 'agent', 'id' => 'sender' );
				}
				if ( 'none' === $mode ) {
					$input['mentions'] = array();
				}
				if ( 'busy target' === $case ) {
					$input = array( 'session_id' => $busy_target_id ) + $base;
				}
				$result = $send( $turn, $input );
				if ( 'failed' !== $mode ) {
					$must( $result );
				}
			}
			if ( 'sender ends last' === $case ) {
				$pending['sender'] = $turn;
				return array( 'status' => 'queued' );
			}
			return array( 'reply' => 'Origin reply' );
		}
		if ( 'sender' === $turn['agent'] ) {
			$pending['handoff'] = $turn;
			return array( 'status' => 'queued' );
		}
		if ( ! empty( $turn['judge'] ) ) {
			return array( 'declined' => true );
		}
		switch ( $modes[0] ) {
			case 'failed':
				return new WP_Error( 'smoke_failed', 'Failed' );
			case 'handoff':
				return array( 'reply' => 'Handing off', 'mentions' => array( array( 'type' => 'agent', 'id' => 'sender' ) ) );
			case 'completed':
			case 'repeat':
				return array( 'reply' => 'A private result' );
			default:
				$pending[ 'worker-' . count( $pending ) ] = $turn;
				return array( 'status' => 'queued' );
		}
	};
	if ( 'busy target' === $case ) {
		$must( $run( 'chat', array( 'session_id' => $busy_target_id, 'message' => 'Unrelated task', 'agent' => 'worker', 'mentions' => $base['mentions'] ) ) );
	}
	$must( $run( 'chat', array( 'session_id' => $origin_id, 'message' => 'Start work', 'agent' => 'sender', 'mentions' => array( array( 'type' => 'agent', 'id' => 'sender' ) ), 'allow_only' => array( 'send' ) ) ) );
	if ( 'busy origin' === $case ) {
		$must( $run( 'chat', array( 'session_id' => $origin_id, 'message' => 'Different work', 'agent' => 'sender', 'mentions' => array( array( 'type' => 'agent', 'id' => 'sender' ) ) ) ) );
	}
	if ( 'abandoned hold' === $case ) {
		// Simulate a process that dies after reserving a hold. Mutate the real option,
		// then let the public status ability drive expiration and completion.
		$state = get_option( 'agents_api_chat_run_control' );
		$sender_id = $pending['worker-0']['_agents_send_origin']['run_id'];
		$state['runs'][ $sender_id ]['_send_waiting']['abandoned'] = time() - 1;
		update_option( 'agents_api_chat_run_control', $state );
	}
	if ( str_contains( $case, 'paused' ) ) {
		$must( $run( 'pause-conversation', array( 'scope' => array( 'type' => 'session', 'id' => 'paused origin' === $case ? $origin_id : $pending['worker-0']['session_id'] ) ) ) );
	}
	// Finishing a turn can start the one that waited for that agent.
	while ( array() !== $pending ) {
		$name = array_key_first( $pending );
		$turn = $pending[ $name ];
		unset( $pending[ $name ] );
		$check( 0, count( $callbacks ), "$case: no callback before $name ends" );
		if ( 'asking person loses access' === $case ) {
			$GLOBALS['send_revoked_user'] = 1;
			wp_set_current_user( 2 );
		}
		$finish( $turn, 'cancelled target' === $case ? 'cancelled' : 'completed' );
		unset( $GLOBALS['send_revoked_user'] );
		wp_set_current_user( 1 );
	}
	$check( in_array( $case, array( 'no responders', 'paused origin', 'paused target', 'asking person loses access' ), true ) ? 0 : 1, count( $callbacks ), "$case: callback count" );
	if ( isset( $callbacks[0] ) ) {
		// Person 2 is in every origin and in Target, but not in Busy Target.
		$check( 'busy target' === $case, str_contains( $callbacks[0], 'Do not repeat private details' ), "$case: warns only when someone can't read the target" );
		if ( str_starts_with( $case, 'hand-off' ) ) {
			$check( 'hand-off' === $case ? 1 : 2, substr_count( $callbacks[0], 'sender (completed)' ), "$case: every turn is reported" );
		}
		foreach ( $modes as $index => $mode ) {
			$check( true, str_contains( $callbacks[0], 'busy target' === $case ? 'Target' : "$case $index" ), "$case: names target $index" );
		}
		if ( 'two threads' === $case ) {
			$check( 2, substr_count( $callbacks[0], 'worker (completed): A private result' ), 'both asynchronous replies appear in the single callback' );
		}
		foreach ( array( 'failed target' => 'worker (failed)', 'cancelled target' => 'worker (cancelled)', 'hand-off' => 'sender (completed)' ) as $which => $text ) {
			if ( $which === $case ) {
				$check( true, str_contains( $callbacks[0], $text ), "$case: context includes $text" );
			}
		}
	}
	$transcript = json_encode( $read( $origin_id )['messages'] );
	$check( false, str_contains( $transcript, 'A private result' ), "$case: no target reply in the origin transcript" );
	if ( 'callback limit' === $case ) {
		$check( true, str_contains( $transcript, 'callback limit was reached' ), 'the callback limit leaves a visible notice' );
	}
}
// Compare the public read and write abilities against the same stored targets.
$channels = new WP_Agent_Channel_Store();
$members = new WP_Agent_Conversation_Member_Store();
$store = new WP_Agent_Table_Conversation_Store();
$private_parent = $denied['agent only'];
$thread_only = $channels->create_native_channel( 'Discovery thread only', 'channel', $private_parent['id'], WP_Agent_Channel_Store::VISIBILITY_MEMBERS, 2 );
$allowed = $channel( 'Discovery Allowed', array( 'agent' => 'sender', 'threads' => 'existing-only' ) );
$bridged = $channels->upsert_channel( 'slack', 'discovery-bridge', 'Discovery bridged' );
$direct = $channels->open_direct_channel( 'agent:sender', 'user:1' );
$must( $run( 'update-member', array( 'scope' => array( 'type' => 'channel', 'id' => (string) $allowed['id'] ), 'member' => 'agent:worker', 'operation' => 'set' ) ) );
$allowed_main = $main( $allowed );
$store->get_or_create_main_session( agents_a2a_site_workspace(), array( 'type' => 'channel', 'key' => (string) $thread_only['id'] ) );
$make_thread = static function ( array $channel, string $name ) use ( $store ): string {
	$id = $store->create_session_for_owner( agents_a2a_site_workspace(), array( 'type' => 'channel', 'key' => (string) $channel['id'] ) );
	$store->update_title( $id, $name );
	return $id;
};
$matrix = array();
foreach ( array(
	'allowed' => array( $allowed, true, true ),
	'person only' => array( $denied['person only'], false, false ),
	'agent only' => array( $denied['agent only'], false, false ),
	'bridged' => array( $bridged, false, false ),
	'direct' => array( $direct, false, false ),
	'thread-only member' => array( $thread_only, false, true ),
) as $label => list( $destination, $channel_allowed, $thread_allowed ) ) {
	$id = $make_thread( $destination, 'Discovery needle ' . $label );
	$matrix[ $label ] = array( $destination['id'], $id, $channel_allowed, $thread_allowed );
}
$members->update( 'channel', (string) $bridged['id'], 'user:1', array() );
$members->update( 'channel', (string) $bridged['id'], 'agent:sender', array() );
$members->update( 'session', $matrix['thread-only member'][1], 'user:1', array() );
$hidden = $make_thread( $thread_only, 'Discovery hidden sibling' );
for ( $i = 0; $i < 51; ++$i ) {
	$latest = $make_thread( $allowed, 'Discovery recent ' . $i );
}
$pauses = new WP_Agent_Conversation_Pause_Store();
$pauses->pause( array( 'type' => 'session', 'id' => $latest ), 1 );
for ( $i = 0; $i < 101; ++$i ) {
	$channel( 'Discovery page ' . $i, array( 'agent' => 'sender' ) );
}
$check( 'permission_denied', $run( 'list-send-targets', array() ), 'discovery needs a runtime claim' );
$handler = static function ( array $turn ) use ( $model, $send, $must, $check, $matrix, $hidden, $allowed, $allowed_main, $private_parent, $latest, $as_host ): array {
	$unnamed = static fn( string $agent ) => WP_Agent_Ability_Dispatcher::dispatch_for_model( 'agents/list-send-targets', array(), WP_Agent_Ability_Dispatcher::CALLER_TOOL_EXECUTOR, $agent );
	$check( array( true, true, true ), $as_host( $turn, static fn(): array => array( isset( $unnamed( 'sender' )['channels'] ), is_wp_error( $unnamed( 'worker' ) ), is_wp_error( $unnamed( '' ) ) ) ), 'a host can name the turn an agent is running, for that agent only' );
	$check( 'permission_denied', $unnamed( 'sender' ), 'a tool call without a claimed turn is refused' );
	$list = static fn( array $input = array() ): array => $must( $model( 'list-send-targets', $turn, $input ) );
	$check( 'agents_send_run_forbidden', $model( 'list-send-targets', $turn, array(), 'worker' ), 'discovery rejects another agent' );
	$check( 'agents_chat_run_claim_forbidden', $model( 'list-send-targets', array_replace( $turn, array( '_agents_run_claim_token' => 'wrong' ) ), array() ), 'discovery rejects a bad claim' );
	wp_set_current_user( 2 );
	$writes = count( $GLOBALS['wpdb']->writes );
	$first_page = $list( array( 'limit' => 100, 'threads' => 50 ) );
	$last_page = $list( array( 'cursor' => $first_page['next_cursor'], 'limit' => 100, 'threads' => 50 ) );
	$groups = array_column( array_merge( $first_page['channels'], $last_page['channels'] ), null, 'channel_id' );
	$check( $writes, count( $GLOBALS['wpdb']->writes ), 'discovery writes nothing' );
	$check( 2, get_current_user_id(), 'discovery restores runtime user' );
	wp_set_current_user( 1 );
	$row = $groups[ $matrix['thread-only member'][0] ];
	$check( array( 'channel_id' => $private_parent['id'] ), $row['parent'], 'unreadable parent name is omitted' );
	$check( null, $row['session_id'], 'thread-only membership does not expose a main session' );
	$check( false, in_array( $hidden, array_column( $row['threads'], 'session_id' ), true ), 'inaccessible sibling is not listed' );
	$check( $allowed_main, $groups[ $allowed['id'] ]['session_id'], 'channel exposes its main session' );
	$check( array( 'sender', 'worker' ), array_column( $groups[ $allowed['id'] ]['agents'], 'slug' ), 'channel agents include the sender' );
	$GLOBALS['send_deny_worker'] = true;
	$page = $list( array( 'search' => 'DISCOVERY ALLOWED' ) );
	unset( $GLOBALS['send_deny_worker'] );
	$row = $page['channels'][0];
	$check( array( $allowed['id'], 10, true ), array( $row['channel_id'], count( $row['threads'] ), $row['has_more_threads'] ), 'case-insensitive channel search and default thread bound' );
	$check( array( array( 'slug' => 'sender', 'label' => 'sender' ) ), $row['agents'], 'chat permission bounds the channel agent list' );
	$check( array( $latest, true ), array( $row['threads'][0]['session_id'], $row['threads'][0]['paused'] ), 'recent paused thread is listed first' );
	$check( array(), $list( array( 'search' => 'discovery allowed', 'threads' => 0 ) )['channels'][0]['threads'], 'zero threads omits thread results' );
	$check( 50, count( $groups[ $allowed['id'] ]['threads'] ), 'thread results are bounded at fifty' );
	foreach ( array( 50 => array(), 100 => array( 'limit' => 100 ) ) as $bound => $input ) {
		$page = $list( $input + array( 'search' => 'discovery page', 'threads' => 0 ) );
		$row = $page['channels'][0];
		$check( array( $bound, true, true, null ), array( count( $page['channels'] ), $page['has_more'], $row['channel_target'], $row['session_id'] ), 'channel page bound and sendable channel without a main session' );
	}
	$first = $list( array( 'search' => 'NEEDLE', 'limit' => 1, 'threads' => 1 ) );
	$next = $list( array( 'search' => 'NEEDLE', 'limit' => 1, 'threads' => 1, 'cursor' => $first['next_cursor'] ) );
	$ids = array_merge( array_column( $first['channels'], 'channel_id' ), array_column( $next['channels'], 'channel_id' ) );
	sort( $ids );
	$expected = array( $allowed['id'], $matrix['thread-only member'][0] );
	sort( $expected );
	$check( array( $expected, true, false ), array( $ids, $first['has_more'], $next['has_more'] ), 'thread title search pages across authorized channel groups' );
	foreach ( $matrix as $label => list( $id, $thread, $channel_allowed, $thread_allowed ) ) {
		// The oldest allowed thread is outside the maximum recent window; find it by title.
		$row = $groups[ $id ] ?? array();
		$thread_ids = array_merge( ...array_map( static fn( array $group ): array => array_column( $group['threads'], 'session_id' ), $list( array( 'search' => 'Discovery needle ' . $label ) )['channels'] ) );
		foreach ( array( 'channel_id' => array( $id, $channel_allowed, $row['channel_target'] ?? false ), 'session_id' => array( $thread, $thread_allowed, in_array( $thread, $thread_ids, true ) ) ) as $field => list( $key, $expected, $listed ) ) {
			$sent = $send( $turn, array( $field => $key, 'message' => 'Discovery probe', 'idempotency_key' => "$label-$field" ) );
			$check( array( $expected, $expected ), array( $listed, ! is_wp_error( $sent ) ), "$label: $field listing matches send" );
		}
	}
	return array( 'reply' => 'Discovered' );
};
$must( $run( 'chat', array( 'session_id' => $origin_id, 'message' => 'Find destinations', 'agent' => 'sender', 'mentions' => array( array( 'type' => 'agent', 'id' => 'sender' ) ) ) ) );
agents_api_smoke_finish( 'agents-send-message-smoke', $failures, $passes );

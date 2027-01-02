<?php
/**
 * Pure-PHP smoke test for claim-bound chat run write abilities.
 *
 * Covers the external-runtime write surface: claim-bound authorization
 * (foreign run rejected, principals never grant), transcript message append
 * and in-place update, event append, status transitions, the input_required
 * round trip, and cancellation visibility.
 *
 * Run with: php tests/chat-run-write-smoke.php
 *
 * @package AgentsAPI\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

$failures = array();
$passes   = 0;

echo "chat-run-write-smoke\n";

require_once __DIR__ . '/agents-api-smoke-helpers.php';

$GLOBALS['__agents_api_smoke_abilities']  = array();
$GLOBALS['__agents_api_smoke_categories'] = array();
$GLOBALS['__agents_api_smoke_options']    = array();

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): array { return $this->data; }
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( string $capability ): bool {
		return ! empty( $GLOBALS['__agents_api_smoke_caps'][ $capability ] );
	}
}

if ( ! function_exists( 'user_can' ) ) {
	function user_can( int $user_id, string $capability ): bool {
		return get_current_user_id() === $user_id && current_user_can( $capability );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int {
		return (int) ( $GLOBALS['__agents_api_smoke_user_id'] ?? 0 );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( string $value ): string {
		return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) );
	}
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

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $option, $default = false ) {
		return $GLOBALS['__agents_api_smoke_options'][ $option ] ?? $default;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $option, $value, $autoload = null ): bool {
		unset( $autoload );
		$GLOBALS['__agents_api_smoke_options'][ $option ] = $value;
		return true;
	}
}

agents_api_smoke_require_module();
require_once __DIR__ . '/class-agents-api-memory-atomic-run-control-store.php';
AgentsAPI\AI\WP_Agent_Run_Control::set_store( new Agents_API_Memory_Atomic_Run_Control_Store() );

/**
 * In-memory conversation store that persists transcripts so append/update
 * writes are observable, mirroring the canonical session-row shape.
 */
final class Agents_API_Memory_Conversation_Store implements AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store {
	/** @var array<string,array<string,mixed>> */
	public array $sessions = array();

	public function seed( string $session_id ): void {
		$this->sessions[ $session_id ] = array(
			'session_id'           => $session_id,
			'workspace_type'       => 'site',
			'workspace_id'         => 'default',
			'owner_type'           => 'user',
			'owner_key'            => '123',
			'user_id'              => 123,
			'agent_slug'           => 'demo-agent',
			'title'                => '',
			'messages'             => array(),
			'metadata'             => array( 'seeded' => true ),
			'provider'             => 'test-provider',
			'model'                => 'test-model',
			'provider_response_id' => null,
			'context'              => 'chat',
		);
	}

	public function create_session( AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope $workspace, int $user_id, string $agent_slug = '', array $metadata = array(), string $context = 'chat', string $scope = '', ?string $parent_session_id = null ): string {
		unset( $workspace, $user_id, $agent_slug, $metadata, $context );
		$session_id = 'session-' . ( count( $this->sessions ) + 1 );
		$this->seed( $session_id );
		return $session_id;
	}

	public function list_sessions( AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope $workspace, int $user_id, array $args = array() ): array {
		unset( $workspace, $user_id, $args );
		return array_values( $this->sessions );
	}

	public function read_messages( string $session_id, int $cursor = 0, int $limit = 50 ): array|\WP_Error|null {
		$session = $this->get_session( $session_id );
		return null === $session ? null : array( 'messages' => array_slice( $session['messages'] ?? array(), $cursor, $limit ), 'next_cursor' => null );
	}

	public function append_messages( string $session_id, array $messages ): bool {
		if ( ! isset( $this->sessions[ $session_id ] ) || 'session-fail' === $session_id ) {
			return false;
		}
		$this->sessions[ $session_id ]['messages'] = array_merge( $this->sessions[ $session_id ]['messages'], $messages );
		return true;
	}

	public function get_session( string $session_id, bool $include_messages = true ): ?array {
		$session = $this->sessions[ $session_id ] ?? null;
		if ( ! $include_messages && null !== $session ) {
			unset( $session['messages'] );
		}
		return $session;
	}

	public function update_session( string $session_id, array $messages, array $metadata = array(), string $provider = '', string $model = '', ?string $provider_response_id = null ): bool {
		if ( ! isset( $this->sessions[ $session_id ] ) ) {
			return false;
		}
		$this->sessions[ $session_id ]['messages']             = $messages;
		$this->sessions[ $session_id ]['metadata']             = $metadata;
		$this->sessions[ $session_id ]['provider']             = $provider;
		$this->sessions[ $session_id ]['model']                = $model;
		$this->sessions[ $session_id ]['provider_response_id'] = $provider_response_id;
		return true;
	}

	public function delete_session( string $session_id ): bool {
		unset( $this->sessions[ $session_id ] );
		return true;
	}

	public function get_recent_pending_session( AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope $workspace, int $user_id, int $seconds = 600, string $context = 'chat', ?int $token_id = null ): ?array {
		unset( $workspace, $user_id, $seconds, $context, $token_id );
		return null;
	}

	public function update_title( string $session_id, string $title ): bool {
		if ( ! isset( $this->sessions[ $session_id ] ) || 'Rejected title' === $title ) {
			return false;
		}
		$this->sessions[ $session_id ]['title'] = $title;
		return true;
	}
}

$conversation_store = new Agents_API_Memory_Conversation_Store();
$conversation_store->seed( 'session-ext' );
add_filter( 'wp_agent_conversation_store', static fn() => $conversation_store );

do_action( 'wp_abilities_api_categories_init' );
do_action( 'wp_abilities_api_init' );

$GLOBALS['__agents_api_smoke_caps']    = array( 'read' => true );
$GLOBALS['__agents_api_smoke_user_id'] = 123;

// --- Registration -----------------------------------------------------------
agents_api_smoke_assert_equals( true, wp_has_ability( AgentsAPI\AI\Connectors\AGENTS_APPEND_CHAT_RUN_MESSAGES_ABILITY ), 'append-messages ability registers', $failures, $passes );
agents_api_smoke_assert_equals( true, wp_has_ability( AgentsAPI\AI\Connectors\AGENTS_UPDATE_CHAT_RUN_MESSAGE_ABILITY ), 'update-message ability registers', $failures, $passes );
agents_api_smoke_assert_equals( true, wp_has_ability( AgentsAPI\AI\Connectors\AGENTS_APPEND_CHAT_RUN_EVENTS_ABILITY ), 'append-events ability registers', $failures, $passes );
agents_api_smoke_assert_equals( true, wp_has_ability( AgentsAPI\AI\Connectors\AGENTS_SET_CHAT_RUN_STATUS_ABILITY ), 'set-status ability registers', $failures, $passes );
agents_api_smoke_assert_equals( true, wp_has_ability( AgentsAPI\AI\Connectors\AGENTS_CLAIM_CHAT_RUN_INPUT_ABILITY ), 'claim-input ability registers', $failures, $passes );
agents_api_smoke_assert_equals( true, in_array( 'pending', AgentsAPI\AI\WP_Agent_Run_Outcome::statuses(), true ), 'run outcome vocabulary includes accepted-pending', $failures, $passes );

// --- agents/chat returns immediately with an accepted-pending run -----------
$captured_claim_token = '';
add_filter(
	'wp_agent_chat_handler',
	static function ( $handler, array $input ) use ( &$captured_claim_token ) {
		unset( $handler, $input );
		return static function ( array $runtime_input ) use ( &$captured_claim_token ): array {
			// An external handler hands the turn (and the run claim) to an
			// out-of-process runtime and returns accepted-pending immediately.
			$captured_claim_token = (string) ( $runtime_input['_agents_run_claim_token'] ?? '' );
			return array(
				'session_id' => $runtime_input['session_id'],
				'run_id'     => $runtime_input['run_id'],
				'reply'      => '',
				'completed'  => false,
				'status'     => 'pending',
			);
		};
	},
	10,
	2
);

$pending = AgentsAPI\AI\Connectors\agents_chat_dispatch(
	array(
		'agent'      => 'demo-agent',
		'message'    => 'Start work',
		'session_id' => 'session-ext',
	)
);

agents_api_smoke_assert_equals( true, is_array( $pending ), 'external dispatch returns the accepted-pending result', $failures, $passes );
agents_api_smoke_assert_equals( 'pending', $pending['status'] ?? null, 'accepted-pending status survives output normalization', $failures, $passes );
agents_api_smoke_assert_equals( true, '' !== $captured_claim_token, 'handler receives the run claim token', $failures, $passes );
$run_id = (string) ( $pending['run_id'] ?? '' );

$GLOBALS['__agents_api_smoke_caps']['manage_options'] = true;
$observed = AgentsAPI\AI\Connectors\agents_get_chat_run( array( 'session_id' => 'session-ext', 'run_id' => $run_id ) );
agents_api_smoke_assert_equals( 'running', $observed['status'] ?? null, 'accepted-pending run stays open (not terminalized by dispatch)', $failures, $passes );
$contending_turn = AgentsAPI\AI\Connectors\agents_chat_run_claimed(
	array( 'agent' => 'demo-agent', 'session_id' => 'session-ext', 'message' => 'Wait for the previous turn' ),
	static fn() => throw new LogicException( 'A second handler must not run before the pending turn finishes.' )
);
agents_api_smoke_assert_equals( 'agents_chat_run_session_busy', $contending_turn instanceof WP_Error ? $contending_turn->get_error_code() : null, 'a pending external turn keeps the same agent from starting again in the session', $failures, $passes );

// --- Claim-bound authorization ----------------------------------------------
$permission = 'AgentsAPI\AI\Connectors\agents_chat_run_write_claim_permission';

agents_api_smoke_assert_equals( true, call_user_func( $permission, array( 'run_id' => $run_id, 'claim_token' => $captured_claim_token ) ), 'valid run claim grants write permission', $failures, $passes );
agents_api_smoke_assert_equals( false, call_user_func( $permission, array( 'run_id' => $run_id, 'claim_token' => 'claim_wrong' ) ), 'wrong claim token is rejected even for managers', $failures, $passes );
agents_api_smoke_assert_equals( false, call_user_func( $permission, array( 'run_id' => $run_id, 'claim_token' => '' ) ), 'empty claim token is rejected', $failures, $passes );
agents_api_smoke_assert_equals(
	false,
	call_user_func(
		$permission,
		array(
			'run_id'      => $run_id,
			'claim_token' => 'claim_wrong',
			'principal'   => array(
				'acting_user_id'     => 123,
				'effective_agent_id' => 'demo-agent',
				'auth_source'        => AgentsAPI\AI\WP_Agent_Execution_Principal::AUTH_SOURCE_RUNTIME,
				'request_context'    => AgentsAPI\AI\WP_Agent_Execution_Principal::REQUEST_CONTEXT_RUNTIME,
			),
		)
	),
	'client-supplied runtime principal never grants write access',
	$failures,
	$passes
);

$conversation_store->seed( 'session-foreign' );
AgentsAPI\AI\WP_Agent_Chat_Run_Control::start_run( 'run-foreign', 'session-foreign', array( '_claim_token' => 'claim_foreign' ), null, array( 'type' => 'user', 'key' => '123' ) );
agents_api_smoke_assert_equals( false, call_user_func( $permission, array( 'run_id' => $run_id, 'claim_token' => 'claim_foreign' ) ), 'another run\'s claim token cannot write a foreign run', $failures, $passes );
$foreign_write = AgentsAPI\AI\Connectors\agents_append_chat_run_messages(
	array(
		'run_id'      => $run_id,
		'claim_token' => 'claim_foreign',
		'messages'    => array( array( 'role' => 'assistant', 'content' => 'stolen write' ) ),
	)
);
agents_api_smoke_assert_equals( true, $foreign_write instanceof WP_Error, 'execute path re-verifies the claim', $failures, $passes );
agents_api_smoke_assert_equals( 'agents_chat_run_claim_forbidden', $foreign_write instanceof WP_Error ? $foreign_write->get_error_code() : null, 'foreign run write fails closed with claim_forbidden', $failures, $passes );
$missing_write = AgentsAPI\AI\Connectors\agents_set_chat_run_status( array( 'run_id' => 'run-missing', 'claim_token' => $captured_claim_token, 'status' => 'completed' ) );
agents_api_smoke_assert_equals( 'agents_chat_run_not_found', $missing_write instanceof WP_Error ? $missing_write->get_error_code() : null, 'unknown run_id reports not found', $failures, $passes );

// --- Message append ----------------------------------------------------------
$appended = AgentsAPI\AI\Connectors\agents_append_chat_run_messages(
	array(
		'run_id'      => $run_id,
		'claim_token' => $captured_claim_token,
		'messages'    => array(
			array( 'role' => 'assistant', 'content' => 'Working on it…' ),
			array(
				'role'     => 'assistant',
				'content'  => 'Ran a tool.',
				'metadata' => array( 'type' => 'tool_call', 'tool_name' => 'demo/tool', 'parameters' => array( 'q' => 1 ), 'turn' => 1 ),
			),
		),
	)
);
agents_api_smoke_assert_equals( 2, $appended['count'] ?? null, 'append writes both messages', $failures, $passes );
agents_api_smoke_assert_equals( $run_id, $appended['run_id'] ?? null, 'append echoes run id', $failures, $passes );
agents_api_smoke_assert_equals( 'session-ext', $appended['session_id'] ?? null, 'append echoes session id', $failures, $passes );
agents_api_smoke_assert_equals( false, $appended['cancelled'] ?? null, 'append reports no cancellation requested', $failures, $passes );
agents_api_smoke_assert_equals( 'demo-agent', $appended['messages'][0]['metadata']['agent_slug'] ?? null, 'claim-bound append attributes the answering agent', $failures, $passes );
$first_message_id = (string) ( $appended['messages'][0]['id'] ?? '' );
agents_api_smoke_assert_equals( true, '' !== $first_message_id, 'appended messages get stable ids', $failures, $passes );
agents_api_smoke_assert_equals( 'tool_call', $appended['messages'][1]['type'] ?? null, 'append normalizes typed envelopes', $failures, $passes );
agents_api_smoke_assert_equals( 2, count( $conversation_store->sessions['session-ext']['messages'] ), 'transcript store observes appended messages', $failures, $passes );
agents_api_smoke_assert_equals( 'Working on it…', $conversation_store->sessions['session-ext']['messages'][0]['content'] ?? null, 'transcript stores appended content', $failures, $passes );
agents_api_smoke_assert_equals( 'test-provider', $conversation_store->sessions['session-ext']['provider'] ?? null, 'append preserves session provider continuity', $failures, $passes );

$bad_append = AgentsAPI\AI\Connectors\agents_append_chat_run_messages( array( 'run_id' => $run_id, 'claim_token' => $captured_claim_token, 'messages' => array() ) );
agents_api_smoke_assert_equals( 'agents_chat_run_invalid_message', $bad_append instanceof WP_Error ? $bad_append->get_error_code() : null, 'empty message list is rejected', $failures, $passes );

// --- Message update (streamed text edited in place) ---------------------------
$updated = AgentsAPI\AI\Connectors\agents_update_chat_run_message(
	array(
		'run_id'      => $run_id,
		'claim_token' => $captured_claim_token,
		'message_id'  => $first_message_id,
		'message'     => array( 'role' => 'assistant', 'content' => 'Done. Here is the summary.' ),
	)
);
agents_api_smoke_assert_equals( $first_message_id, $updated['message']['id'] ?? null, 'update keeps stable message identity', $failures, $passes );
agents_api_smoke_assert_equals( 'Done. Here is the summary.', $conversation_store->sessions['session-ext']['messages'][0]['content'] ?? null, 'update edits the transcript in place', $failures, $passes );
agents_api_smoke_assert_equals( 'Ran a tool.', $conversation_store->sessions['session-ext']['messages'][1]['content'] ?? null, 'update leaves other messages untouched', $failures, $passes );
agents_api_smoke_assert_equals( 2, count( $conversation_store->sessions['session-ext']['messages'] ), 'update does not append', $failures, $passes );

$missing_update = AgentsAPI\AI\Connectors\agents_update_chat_run_message(
	array(
		'run_id'      => $run_id,
		'claim_token' => $captured_claim_token,
		'message_id'  => 'msg_unknown',
		'message'     => array( 'role' => 'assistant', 'content' => 'nope' ),
	)
);
agents_api_smoke_assert_equals( 'agents_chat_run_message_not_found', $missing_update instanceof WP_Error ? $missing_update->get_error_code() : null, 'unknown message_id reports not found', $failures, $passes );

// --- Event append -------------------------------------------------------------
$event_result = AgentsAPI\AI\Connectors\agents_append_chat_run_events(
	array(
		'run_id'      => $run_id,
		'claim_token' => $captured_claim_token,
		'events'      => array(
			array( 'type' => 'tool_call', 'message' => 'Calling demo/tool…', 'metadata' => array( 'tool_name' => 'demo/tool' ) ),
			array( 'type' => 'progress', 'metadata' => array( 'percent' => 50 ) ),
		),
	)
);
agents_api_smoke_assert_equals( 2, $event_result['count'] ?? null, 'event append writes both events', $failures, $passes );
$event_page  = AgentsAPI\AI\Connectors\agents_list_chat_run_events( array( 'session_id' => 'session-ext', 'run_id' => $run_id ) );
$event_types = array_map( static fn( array $event ): string => (string) ( $event['type'] ?? '' ), is_array( $event_page['events'] ?? null ) ? $event_page['events'] : array() );
agents_api_smoke_assert_equals( true, in_array( 'tool_call', $event_types, true ), 'appended events are observable via list-chat-run-events', $failures, $passes );
agents_api_smoke_assert_equals( true, in_array( 'progress', $event_types, true ), 'all appended events page through', $failures, $passes );
agents_api_smoke_assert_equals( true, in_array( 'run_started', $event_types, true ), 'runtime events share the canonical event stream', $failures, $passes );

$bad_event = AgentsAPI\AI\Connectors\agents_append_chat_run_events( array( 'run_id' => $run_id, 'claim_token' => $captured_claim_token, 'events' => array( array( 'metadata' => array() ) ) ) );
agents_api_smoke_assert_equals( 'agents_chat_run_invalid_event', $bad_event instanceof WP_Error ? $bad_event->get_error_code() : null, 'events require a type', $failures, $passes );

// --- Claim-bound session rename ------------------------------------------------
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( string $text ): string {
		return strip_tags( $text );
	}
}

$conversation_store->seed( 'session-rename' );
$conversation_store->append_messages( 'session-rename', array( array( 'role' => 'user', 'content' => "Please\ncheck the latest report." ) ) );
AgentsAPI\AI\WP_Agent_Chat_Run_Control::start_run( 'run-rename', 'session-rename', array( '_claim_token' => 'claim_rename' ) );
foreach ( array(
	'default title replaced' => array( 'Please  check…', "Weekly\nreport", 'claim_rename', 'Weekly report', 2 ),
	'chosen title kept'      => array( 'My notes', 'Weekly report', 'claim_rename', 'My notes', 2 ),
	'blank name ignored'     => array( '', " \n ", 'claim_rename', '', 2 ),
	'wrong claim rejected'   => array( '', 'Weekly report', 'claim_wrong', '', 'agents_chat_run_claim_forbidden' ),
	'write failure ignored'  => array( '', 'Rejected title', 'claim_rename', '', 2 ),
	'long name capped'       => array( '', str_repeat( 'é', 81 ), 'claim_rename', str_repeat( 'é', 80 ), 2 ),
) as $label => list( $title, $name, $token, $expected_title, $expected_result ) ) {
	$conversation_store->sessions['session-rename']['title'] = $title;
	$read_events = static fn() => AgentsAPI\AI\WP_Agent_Chat_Run_Control::list_events( 'run-rename' )['events'] ?? array();
	$before      = count( $read_events() );
	$result      = AgentsAPI\AI\Connectors\agents_append_chat_run_events( array(
		'run_id'      => 'run-rename',
		'claim_token' => $token,
		'events'      => array(
			array( 'type' => 'rename', 'message' => 'Earlier name' ),
			array( 'type' => 'rename', 'message' => $name, 'metadata' => array( 'session_id' => 'session-foreign' ) ),
		),
	) );
	agents_api_smoke_assert_equals( $expected_title, $conversation_store->sessions['session-rename']['title'], $label, $failures, $passes );
	agents_api_smoke_assert_equals( $expected_result, $result instanceof WP_Error ? $result->get_error_code() : ( $result['count'] ?? null ), $label . ': append result', $failures, $passes );
	agents_api_smoke_assert_equals( is_int( $expected_result ) ? array( 'Earlier name', $name ) : array(), array_column( array_slice( $read_events(), $before ), 'message' ), $label . ': recorded events', $failures, $passes );
}
agents_api_smoke_assert_equals( '', $conversation_store->sessions['session-foreign']['title'], 'rename ignores session IDs in event metadata', $failures, $passes );

// --- input_required round trip -------------------------------------------------
$question = AgentsAPI\AI\Connectors\agents_append_chat_run_messages(
	array(
		'run_id'      => $run_id,
		'claim_token' => $captured_claim_token,
		'messages'    => array(
			array(
				'role'     => 'tool',
				'content'  => 'Which branch should I use?',
				'metadata' => array( 'type' => 'input_required' ),
			),
		),
	)
);
agents_api_smoke_assert_equals( 'input_required', $question['messages'][0]['type'] ?? null, 'runtime can emit canonical input_required', $failures, $passes );
agents_api_smoke_assert_equals( 'input_required', $conversation_store->sessions['session-ext']['messages'][2]['type'] ?? null, 'input_required lands in the transcript', $failures, $passes );

$queued = AgentsAPI\AI\Connectors\agents_queue_chat_message(
	array(
		'agent'      => 'demo-agent',
		'session_id' => 'session-ext',
		'run_id'     => $run_id,
		'message'    => 'Use the trunk branch.',
	)
);
agents_api_smoke_assert_equals( 'queued', $queued['status'] ?? null, 'user answer queues against the pending run', $failures, $passes );

$foreign_claim_input = AgentsAPI\AI\Connectors\agents_claim_chat_run_input( array( 'run_id' => $run_id, 'claim_token' => 'claim_foreign' ) );
agents_api_smoke_assert_equals( 'agents_chat_run_claim_forbidden', $foreign_claim_input instanceof WP_Error ? $foreign_claim_input->get_error_code() : null, 'foreign claim cannot drain queued input', $failures, $passes );

$claimed_input = AgentsAPI\AI\Connectors\agents_claim_chat_run_input( array( 'run_id' => $run_id, 'claim_token' => $captured_claim_token ) );
agents_api_smoke_assert_equals( 1, $claimed_input['count'] ?? null, 'runtime claims the queued answer', $failures, $passes );
agents_api_smoke_assert_equals( 'Use the trunk branch.', $claimed_input['messages'][0]['message'] ?? null, 'claimed answer carries the user text', $failures, $passes );
agents_api_smoke_assert_equals( false, isset( $claimed_input['messages'][0]['_owner'] ), 'claimed answer redacts internal owner state', $failures, $passes );
$drained = AgentsAPI\AI\Connectors\agents_claim_chat_run_input( array( 'run_id' => $run_id, 'claim_token' => $captured_claim_token ) );
agents_api_smoke_assert_equals( 0, $drained['count'] ?? null, 'claimed input is drained exactly once', $failures, $passes );

// --- Status transitions ---------------------------------------------------------
$invalid_status = AgentsAPI\AI\Connectors\agents_set_chat_run_status( array( 'run_id' => $run_id, 'claim_token' => $captured_claim_token, 'status' => 'bogus' ) );
agents_api_smoke_assert_equals( 'agents_chat_run_invalid_status', $invalid_status instanceof WP_Error ? $invalid_status->get_error_code() : null, 'status vocabulary is bounded', $failures, $passes );

$suspended = AgentsAPI\AI\Connectors\agents_set_chat_run_status( array( 'run_id' => $run_id, 'claim_token' => $captured_claim_token, 'status' => 'approval_required' ) );
agents_api_smoke_assert_equals( 'approval_required', $suspended['status'] ?? null, 'runtime can suspend a run as approval_required', $failures, $passes );

$completed = AgentsAPI\AI\Connectors\agents_set_chat_run_status( array( 'run_id' => $run_id, 'claim_token' => $captured_claim_token, 'status' => 'completed' ) );
agents_api_smoke_assert_equals( 'completed', $completed['status'] ?? null, 'runtime finalizes its run as completed', $failures, $passes );
$next_turn = AgentsAPI\AI\Connectors\agents_chat_run_claimed(
	array( 'agent' => 'next-agent', 'session_id' => 'session-ext', 'message' => 'Continue the thread' ),
	static fn() => array( 'session_id' => 'session-ext', 'reply' => 'Continuing.', 'completed' => true )
);
agents_api_smoke_assert_equals( 'Continuing.', is_array( $next_turn ) ? $next_turn['reply'] : null, 'a synchronous turn can start after the external turn completes', $failures, $passes );
$observed_final = AgentsAPI\AI\Connectors\agents_get_chat_run( array( 'session_id' => 'session-ext', 'run_id' => $run_id ) );
agents_api_smoke_assert_equals( 'completed', $observed_final['status'] ?? null, 'clients observe the terminal status', $failures, $passes );

$after_terminal = AgentsAPI\AI\Connectors\agents_append_chat_run_messages(
	array(
		'run_id'      => $run_id,
		'claim_token' => $captured_claim_token,
		'messages'    => array( array( 'role' => 'assistant', 'content' => 'late write' ) ),
	)
);
agents_api_smoke_assert_equals( 'agents_chat_run_already_finished', $after_terminal instanceof WP_Error ? $after_terminal->get_error_code() : null, 'terminal runs reject transcript writes', $failures, $passes );
$terminal_events = AgentsAPI\AI\Connectors\agents_append_chat_run_events( array( 'run_id' => $run_id, 'claim_token' => $captured_claim_token, 'events' => array( array( 'type' => 'late' ) ) ) );
agents_api_smoke_assert_equals( 'agents_chat_run_already_finished', $terminal_events instanceof WP_Error ? $terminal_events->get_error_code() : null, 'terminal runs reject event writes', $failures, $passes );
$idempotent_terminal = AgentsAPI\AI\Connectors\agents_set_chat_run_status( array( 'run_id' => $run_id, 'claim_token' => $captured_claim_token, 'status' => 'failed' ) );
agents_api_smoke_assert_equals( 'completed', $idempotent_terminal['status'] ?? null, 'terminal status is sticky (idempotent reads back)', $failures, $passes );

// --- Failure transition ----------------------------------------------------------
$conversation_store->seed( 'session-fail' );
AgentsAPI\AI\WP_Agent_Chat_Run_Control::start_run( 'run-fail', 'session-fail', array( '_claim_token' => 'claim_fail' ), null, array( 'type' => 'user', 'key' => '123' ) );
$failed = AgentsAPI\AI\Connectors\agents_set_chat_run_status( array( 'run_id' => 'run-fail', 'claim_token' => 'claim_fail', 'status' => 'failed' ) );
agents_api_smoke_assert_equals( 'failed', $failed['status'] ?? null, 'runtime finalizes its run as failed', $failures, $passes );

// --- Cancellation visibility ------------------------------------------------------
$conversation_store->seed( 'session-cancel' );
AgentsAPI\AI\WP_Agent_Chat_Run_Control::start_run( 'run-cancel', 'session-cancel', array( '_claim_token' => 'claim_cancel' ), null, array( 'type' => 'user', 'key' => '123' ) );
$cancel_requested = AgentsAPI\AI\Connectors\agents_cancel_chat_run( array( 'session_id' => 'session-cancel', 'run_id' => 'run-cancel' ) );
agents_api_smoke_assert_equals( 'cancelling', $cancel_requested['status'] ?? null, 'owner-side cancel marks the run cancelling', $failures, $passes );

$heartbeat = AgentsAPI\AI\Connectors\agents_set_chat_run_status( array( 'run_id' => 'run-cancel', 'claim_token' => 'claim_cancel', 'status' => 'running' ) );
agents_api_smoke_assert_equals( 'cancelling', $heartbeat['status'] ?? null, 'runtime heartbeat observes cancellation requested', $failures, $passes );
agents_api_smoke_assert_equals( true, $heartbeat['cancelled'] ?? null, 'runtime heartbeat sees the cancelled flag', $failures, $passes );

$cancel_won = AgentsAPI\AI\Connectors\agents_set_chat_run_status( array( 'run_id' => 'run-cancel', 'claim_token' => 'claim_cancel', 'status' => 'completed' ) );
agents_api_smoke_assert_equals( 'cancelled', $cancel_won['status'] ?? null, 'committed cancellation wins over a success claim', $failures, $passes );

$conversation_store->seed( 'session-cancel-honor' );
AgentsAPI\AI\WP_Agent_Chat_Run_Control::start_run( 'run-cancel-honor', 'session-cancel-honor', array( '_claim_token' => 'claim_cancel_honor' ), null, array( 'type' => 'user', 'key' => '123' ) );
AgentsAPI\AI\Connectors\agents_cancel_chat_run( array( 'session_id' => 'session-cancel-honor', 'run_id' => 'run-cancel-honor' ) );
$honored = AgentsAPI\AI\Connectors\agents_set_chat_run_status( array( 'run_id' => 'run-cancel-honor', 'claim_token' => 'claim_cancel_honor', 'status' => 'cancelled' ) );
agents_api_smoke_assert_equals( 'cancelled', $honored['status'] ?? null, 'runtime honors cancellation with an explicit cancelled terminal', $failures, $passes );

// --- Runs a host reserves without agents/chat ------------------------------------
$conversation_store->seed( 'session-host' );
$start      = static fn( array $input = array() ) => AgentsAPI\AI\Connectors\agents_start_chat_run( $input + array( 'agent' => 'demo-agent', 'session_id' => 'session-host' ) );
$set_status = static fn( array $run, string $status, array $input = array() ) => AgentsAPI\AI\Connectors\agents_set_chat_run_status( $input + array( 'run_id' => $run['run_id'], 'claim_token' => $run['claim_token'], 'status' => $status ) );
$task       = static fn( string $id ) => AgentsAPI\Core\Database\Chat\agents_get_task( array( 'agent' => 'demo-agent', 'id' => $id ) );
$state_of   = static function ( string $id ) use ( $task ): string {
	$found = $task( $id );
	return $found instanceof WP_Error ? $found->get_error_code() : $found['status']['state'];
};
$lapse      = static function ( string $id ): void {
	$key   = 'agents_api_chat_run_control';
	$state = AgentsAPI\AI\WP_Agent_Run_Control::state( $key );
	$state['runs'][ $id ]['_lease_until'] = time() - 1;
	AgentsAPI\AI\WP_Agent_Run_Control::save_state( $key, $state );
};

$first = $start( array( 'run_id' => 'host-1' ) );
agents_api_smoke_assert_equals( array( 'host-1', 'running', 'TASK_STATE_WORKING' ), array( $first['run_id'] ?? null, $first['status'] ?? null, $state_of( 'host-1' ) ), 'a started run is a working task under the same id', $failures, $passes );
$busy = $start();
agents_api_smoke_assert_equals( 'agents_chat_run_session_busy', $busy instanceof WP_Error ? $busy->get_error_code() : null, 'a leased run holds its session', $failures, $passes );
$set_status( $first, 'completed', array( 'reply' => 'All done.' ) );
agents_api_smoke_assert_equals( array( 'TASK_STATE_COMPLETED', 'All done.' ), array( $state_of( 'host-1' ), $task( 'host-1' )['artifacts'][0]['parts'][0]['text'] ?? null ), 'the task carries the reply the host reported', $failures, $passes );

$crashed = $start( array( 'run_id' => 'host-2' ) );
$lapse( 'host-2' );
agents_api_smoke_assert_equals( 'TASK_STATE_CANCELED', $state_of( 'host-2' ), 'a lapsed lease ends the run', $failures, $passes );
$paused = $start( array( 'run_id' => 'host-3' ) );
agents_api_smoke_assert_equals( 'running', is_array( $paused ) ? $paused['status'] : $paused->get_error_code(), 'a crashed run does not block its session', $failures, $passes );
agents_api_smoke_assert_equals( 'interrupted', $set_status( $crashed, 'completed' )['status'] ?? null, 'a late write does not revive a lapsed run', $failures, $passes );

$set_status( $paused, 'runtime_tool_pending' );
$lapse( 'host-3' );
agents_api_smoke_assert_equals( 'TASK_STATE_INPUT_REQUIRED', $state_of( 'host-3' ), 'a paused run waits past its lease', $failures, $passes );
$resumed = $start( array( 'run_id' => 'host-3' ) );
agents_api_smoke_assert_equals( array( 'running', false ), array( $resumed['status'] ?? null, ( $resumed['claim_token'] ?? '' ) === $paused['claim_token'] ), 'answering a paused run resumes it under a new claim', $failures, $passes );
$set_status( $resumed, 'runtime_tool_pending' );
$next = $start( array( 'run_id' => 'host-4' ) );
agents_api_smoke_assert_equals( array( 'TASK_STATE_CANCELED', 'TASK_STATE_WORKING' ), array( $state_of( 'host-3' ), $state_of( 'host-4' ) ), 'a new turn ends the run it left paused', $failures, $passes );

$listed = AgentsAPI\Core\Database\Chat\agents_list_tasks( array( 'agent' => 'demo-agent', 'protocolVersion' => '1.0', 'contextId' => 'session-host' ) );
agents_api_smoke_assert_equals( 4, $listed['totalSize'] ?? null, 'list-tasks lists each run as a 1.0 task', $failures, $passes );
AgentsAPI\Core\Database\Chat\agents_cancel_task( array( 'agent' => 'demo-agent', 'id' => 'host-4' ) );
agents_api_smoke_assert_equals( array( true, 'cancelled' ), array( $set_status( $next, 'running' )['cancelled'] ?? null, $set_status( $next, 'completed' )['status'] ?? null ), 'cancel-task reaches the host through its status writes', $failures, $passes );
$GLOBALS['__agents_api_smoke_user_id'] = 456;
agents_api_smoke_assert_equals( 'agents_a2a_task_not_found', $state_of( 'host-1' ), 'another user cannot read the task', $failures, $passes );

// --- Waits and activity use the abilities, not the transcript -----------------
do_action( 'init' );
WP_Agents_Registry::get_instance()->register( 'demo-agent', array( 'label' => 'Demo agent' ) );
$GLOBALS['__agents_api_smoke_user_id'] = 123;
$conversation_store->seed( 'session-wait' );
$scope = array( 'session_id' => 'session-wait', 'agent' => 'demo-agent' );
$call  = static function ( string $name, array $input ) {
	$ability = $GLOBALS['__agents_api_smoke_abilities'][ 'agents/' . $name ];
	return $ability['permission_callback']( $input ) ? $ability['execute_callback']( $input ) : new WP_Error( 'ability_forbidden' );
};
$run   = $call( 'start-chat-run', $scope );
$claim = array_intersect_key( $run, array_flip( array( 'run_id', 'claim_token' ) ) );
$wake   = gmdate( 'Y-m-d\TH:i:s\Z', time() + 900 );
$wait   = $call( 'set-chat-wait', $claim + array( 'wake_at' => $wake, 'reason' => "Checking\nthe build" ) );
$secret = $scope + array( 'wait_token' => $wait['wait_token'] );
$read   = static fn() => $call( 'get-conversation-session', $scope );
$call( 'set-chat-run-activity', $claim + array( 'label' => 'Reading' ) );
$initial = $read();
agents_api_smoke_assert_equals( 'Reading', $initial['session']['activity'][0]['label'] ?? null, 'a claimed run exposes its activity', $failures, $passes );
$call( 'set-chat-run-activity', $claim + array( 'label' => "<b>Checking</b>\nlogs" ) );
$task_activity = $task( $run['run_id'] );
agents_api_smoke_assert_equals( array( 'Checking logs' ), array_column( $task_activity['metadata']['activity'] ?? array(), 'label' ), 'A2A returns the current activity label', $failures, $passes );
$GLOBALS['__agents_api_smoke_caps']['manage_options'] = false;
$visible = $read();
$public_wait = array( 'wait_id' => $wait['wait_id'], 'agent' => 'demo-agent', 'wake_at' => $wake, 'reason' => 'Checking the build' );
agents_api_smoke_assert_equals( array( $public_wait ), $visible['session']['waiting_agents'] ?? null, 'a read-only caller sees the one-line wait without its credential', $failures, $passes );
agents_api_smoke_assert_equals( array( 'Checking logs' ), array_column( $visible['session']['activity'] ?? array(), 'label' ), 'the new activity replaces the old one and is plain text', $failures, $passes );
$control = $scope + array( 'wait_id' => $wait['wait_id'] );
$cancel  = $control + array( 'action' => 'cancel', 'request_id' => 'cancel-1' );
agents_api_smoke_assert_equals( 'ability_forbidden', $call( 'request-chat-wait', $cancel )->get_error_code(), 'read access alone does not allow cancellation', $failures, $passes );
$call( 'set-chat-run-status', $claim + array( 'status' => 'completed' ) );
$after = $read();
agents_api_smoke_assert_equals( array( array( $public_wait ), array() ), array( $after['session']['waiting_agents'] ?? null, $after['session']['activity'] ?? null ), 'the wait survives completion and the activity does not', $failures, $passes );
$GLOBALS['__agents_api_smoke_caps']['manage_options'] = true;
$task_view = $task( $run['run_id'] );
agents_api_smoke_assert_equals( array( array( $public_wait ), array() ), array( $task_view['metadata']['waitingAgents'] ?? null, $task_view['metadata']['activity'] ?? null ), 'A2A returns the same wait and activity fields', $failures, $passes );
$task_list = AgentsAPI\Core\Database\Chat\agents_list_tasks( array( 'agent' => 'demo-agent', 'protocolVersion' => '1.0', 'contextId' => $scope['session_id'] ) );
agents_api_smoke_assert_equals( array( $public_wait ), $task_list['tasks'][0]['metadata']['waitingAgents'] ?? null, 'A2A task lists include the wait', $failures, $passes );
$GLOBALS['__agents_api_smoke_user_id'] = 456;
$GLOBALS['__agents_api_smoke_caps']['manage_options'] = false;
agents_api_smoke_assert_equals( array( true, 'agents_a2a_task_not_found' ), array( is_wp_error( $read() ), $state_of( $run['run_id'] ) ), 'a non-reader gets neither conversation state nor A2A task state', $failures, $passes );
$GLOBALS['__agents_api_smoke_user_id'] = 123;
$GLOBALS['__agents_api_smoke_caps']['manage_options'] = true;
$new_run = $call( 'start-chat-run', $scope );
$new_claim = array_intersect_key( $new_run, array_flip( array( 'run_id', 'claim_token' ) ) );
// Retiring the task row must not retire its wait credential or input mailbox.
$key   = 'agents_api_chat_run_control';
$state = AgentsAPI\AI\WP_Agent_Run_Control::state( $key );
unset( $state['runs'][ $run['run_id'] ], $state['events'][ $run['run_id'] ] );
AgentsAPI\AI\WP_Agent_Run_Control::save_state( $key, $state );
$call( 'set-chat-wait', $secret + array( 'wake_at' => $wake, 'reason' => 'Updated after completion' ) );
agents_api_smoke_assert_equals( 'Updated after completion', $read()['session']['waiting_agents'][0]['reason'] ?? null, 'only the wait credential can update a wait after the run ends', $failures, $passes );

$notifications = array();
$on_input = static function ( array $event ) use ( &$notifications ): void {
	$notifications[] = $event;
};
add_action( 'agents_chat_run_input_queued', $on_input );
$check_now = $control + array( 'action' => 'wake_now', 'request_id' => 'wake-1' );
$call( 'request-chat-wait', $check_now );
$call( 'request-chat-wait', $check_now );
agents_api_smoke_assert_equals( array( 'accepted' => true ), $call( 'request-chat-wait', $cancel ), 'a sender can request cancellation', $failures, $passes );
remove_filter( 'agents_chat_run_input_queued', $on_input );
$foreign_input = $call( 'claim-chat-run-input', $scope + array( 'wait_token' => $new_claim['claim_token'] ) );
agents_api_smoke_assert_equals( 'ability_forbidden', $foreign_input->get_error_code(), 'even a sender with a new run claim cannot drain the wait mailbox', $failures, $passes );
$claimed_events = $call( 'claim-chat-run-input', $secret );
agents_api_smoke_assert_equals( array( 'wake_now', 'cancel' ), array_column( $claimed_events['events'] ?? array(), 'action' ), 'the runtime claims each control once through run input', $failures, $passes );
agents_api_smoke_assert_equals( array( $run['run_id'], $run['run_id'] ), array_column( $notifications, 'run_id' ), 'exactly one notification per request is addressed to the setting run', $failures, $passes );
agents_api_smoke_assert_equals( 0, $call( 'claim-chat-run-input', $secret )['count'] ?? null, 'claimed events are not redelivered', $failures, $passes );
$call( 'set-chat-wait', $secret + array( 'wake_at' => null ) );
$cleared = $read();
agents_api_smoke_assert_equals( array( array(), array() ), array( $cleared['session']['waiting_agents'] ?? null, $cleared['session']['messages'] ?? null ), 'the runtime clears the wait without adding any transcript messages', $failures, $passes );
$lost = $call( 'set-chat-wait', $new_claim + array( 'wake_at' => $wake ) );
$call( 'set-chat-wait', $new_claim + array( 'wake_at' => $wake, 'reason' => 'Replaced' ) );
$stale = $call( 'set-chat-wait', array( 'wait_token' => $lost['wait_token'], 'wake_at' => null ) + $secret );
agents_api_smoke_assert_equals( array( 'Replaced', true ), array( $read()['session']['waiting_agents'][0]['reason'] ?? null, is_wp_error( $stale ) ), 'the agent’s running turn replaces a wait whose credential was lost', $failures, $passes );
$state = AgentsAPI\AI\WP_Agent_Run_Control::state( $key );
foreach ( $state['waits'] as &$stored_wait ) {
	$stored_wait['_expires'] = time() - 1;
}
unset( $stored_wait );
AgentsAPI\AI\WP_Agent_Run_Control::save_state( $key, $state );
agents_api_smoke_assert_equals( array(), $read()['session']['waiting_agents'] ?? null, 'an overdue wait disappears without a runtime write', $failures, $passes );


// Core's REST controller takes an ability as DELETE, input in the URL, when it is destructive and idempotent.
$in_url = array_keys(
	array_filter(
		$GLOBALS['__agents_api_smoke_abilities'],
		static fn( array $ability ): bool => ( isset( $ability['input_schema']['properties']['claim_token'] ) || isset( $ability['input_schema']['anyOf'][0]['properties']['claim_token'] ) ) && ( ! empty( $ability['meta']['annotations']['readonly'] ) || ( ! empty( $ability['meta']['annotations']['destructive'] ) && ! empty( $ability['meta']['annotations']['idempotent'] ) ) )
	)
);
agents_api_smoke_assert_equals( array(), $in_url, 'no ability takes a claim token in the URL', $failures, $passes );

agents_api_smoke_finish( 'chat run write', $failures, $passes );

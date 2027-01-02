<?php
/**
 * Pure-PHP smoke test for the agents/chat ability dispatcher.
 *
 * Run with: php tests/agents-chat-ability-smoke.php
 *
 * @package AgentsAPI\Tests
 */

defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );

$failures = array();
$passes   = 0;

echo "agents-chat-ability-smoke\n";

require_once __DIR__ . '/agents-api-smoke-helpers.php';

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): mixed { return $this->data; }
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( string $cap ): bool {
		unset( $cap );
		return $GLOBALS['__smoke_can'] ?? false;
	}
} else {
	add_filter(
		'user_has_cap',
		static function ( array $allcaps ): array {
			$allcaps['manage_options'] = (bool) ( $GLOBALS['__smoke_can'] ?? false );
			return $allcaps;
		}
	);
}

function smoke_reset_chat_filters(): void {
	$hooks = array(
		'agents_chat_dispatch_failed',
		'agents_chat_permission',
		'agents_chat_runtime_principal_permission',
		'wp_agent_chat_handler',
	);

	foreach ( $hooks as $hook ) {
		if ( function_exists( 'remove_all_filters' ) ) {
			remove_all_filters( $hook );
			continue;
		}

		unset( $GLOBALS['__agents_api_smoke_actions'][ $hook ] );
	}
}

function smoke_assert( $expected, $actual, string $name, array &$failures, int &$passes ): void {
	if ( $expected === $actual ) {
		++$passes;
		echo "  PASS {$name}\n";
		return;
	}
	$failures[] = $name;
	echo "  FAIL {$name}\n";
	echo '    expected: ' . var_export( $expected, true ) . "\n";
	echo '    actual:   ' . var_export( $actual, true ) . "\n";
}

agents_api_smoke_require_module();
require_once __DIR__ . '/class-agents-api-memory-atomic-run-control-store.php';
AgentsAPI\AI\WP_Agent_Run_Control::set_store( new Agents_API_Memory_Atomic_Run_Control_Store() );

$conversation_store = new class() implements AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store {
	public function create_session( AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope $workspace, int $user_id, string $agent_slug = '', array $metadata = array(), string $context = 'chat', string $scope = '', ?string $parent_session_id = null ): string {
		unset( $workspace, $user_id, $agent_slug, $metadata, $context );
		return '';
	}
	public function list_sessions( AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope $workspace, int $user_id, array $args = array() ): array {
		unset( $workspace, $user_id, $args );
		return array();
	}
	public function read_messages( string $session_id, int $cursor = 0, int $limit = 50 ): array|\WP_Error|null {
		$session = $this->get_session( $session_id );
		return null === $session ? null : array( 'messages' => array_slice( $session['messages'] ?? array(), $cursor, $limit ), 'next_cursor' => null );
	}

	public function append_messages( string $session_id, array $messages ): bool {
		return false;
	}

	public function get_session( string $session_id, bool $include_messages = true ): ?array {
		if ( 'runtime-s-1' !== $session_id ) {
			return null;
		}
		return array(
			'session_id'     => $session_id,
			'workspace_type' => 'site',
			'workspace_id'   => 'default',
			'owner_type'     => 'runtime',
			'owner_key'      => 'runtime-session-1',
		);
	}
	public function update_session( string $session_id, array $messages, array $metadata = array(), string $provider = '', string $model = '', ?string $provider_response_id = null ): bool {
		unset( $session_id, $messages, $metadata, $provider, $model, $provider_response_id );
		return true;
	}
	public function delete_session( string $session_id ): bool {
		unset( $session_id );
		return true;
	}
	public function get_recent_pending_session( AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope $workspace, int $user_id, int $seconds = 600, string $context = 'chat', ?int $token_id = null ): ?array {
		unset( $workspace, $user_id, $seconds, $context, $token_id );
		return null;
	}
	public function update_title( string $session_id, string $title ): bool {
		unset( $session_id, $title );
		return true;
	}
};
add_filter( 'wp_agent_conversation_store', static fn() => $conversation_store );

use function AgentsAPI\AI\Connectors\agents_chat_dispatch;
use function AgentsAPI\AI\Connectors\agents_chat_permission;
use function AgentsAPI\AI\Connectors\agents_chat_input_schema;
use function AgentsAPI\AI\Connectors\agents_chat_output_schema;
use function AgentsAPI\AI\Connectors\register_chat_handler;
use function AgentsAPI\AI\Connectors\agents_chat_run_claimed;
use function AgentsAPI\AI\Connectors\agents_chat_jsonrpc_stream;
use function AgentsAPI\AI\Connectors\register_chat_stream_handler;
use const AgentsAPI\AI\Connectors\AGENTS_CHAT_ABILITY;

// ─── Tests ──────────────────────────────────────────────────────────

// 1. Slug constant.
smoke_assert( 'agents/chat', AGENTS_CHAT_ABILITY, 'slug_is_agents_chat', $failures, $passes );

// 2. No handler registered → WP_Error agents_chat_no_handler + observability fires.
// Agents API now ships a default fallback runtime on this filter, so clear it
// first to exercise the dispatcher's genuine no-handler branch in isolation.
smoke_reset_chat_filters();
$dispatch_failures = array();
add_filter( 'agents_chat_dispatch_failed', static function ( $reason, $input ) use ( &$dispatch_failures ) {
	$dispatch_failures[] = array( 'reason' => $reason, 'agent' => $input['agent'] ?? null );
}, 10, 2 );

$result = agents_chat_dispatch( array( 'agent' => 'foo', 'message' => 'hi' ) );
smoke_assert( true, $result instanceof WP_Error, 'no_handler_returns_wp_error', $failures, $passes );
smoke_assert( 'agents_chat_no_handler', $result->get_error_code(), 'no_handler_error_code', $failures, $passes );
smoke_assert( 'no_handler', $dispatch_failures[0]['reason'] ?? 'missing', 'no_handler_fires_dispatch_failed', $failures, $passes );
smoke_assert( 'foo', $dispatch_failures[0]['agent'] ?? 'missing', 'no_handler_observability_includes_input', $failures, $passes );

// Context validation remains ahead of handler selection, matching the public
// dispatch contract before the exact-once boundary was shared with streaming.
smoke_reset_chat_filters();
$handler_selection_calls = 0;
add_filter( 'wp_agent_chat_handler', static function ( $handler ) use ( &$handler_selection_calls ) {
	++$handler_selection_calls;
	return $handler;
} );
$invalid_workspace = agents_chat_dispatch( array( 'agent' => 'foo', 'message' => 'hi', 'workspace' => 'invalid' ) );
smoke_assert( 'agents_chat_run_invalid_workspace', $invalid_workspace instanceof WP_Error ? $invalid_workspace->get_error_code() : '', 'invalid_context_precedes_handler_selection', $failures, $passes );
smoke_assert( 0, $handler_selection_calls, 'invalid_context_skips_handler_selection', $failures, $passes );

// 3. Registered handler is called with the canonical input and its result is returned.
smoke_reset_chat_filters();
$captured = array();
register_chat_handler( static function ( array $input ) use ( &$captured ) {
	$captured = $input;
	return array( 'session_id' => 's-1', 'reply' => 'hello back', 'completed' => true );
} );

$result = agents_chat_dispatch( array(
	'agent'          => 'demo',
	'message'        => 'ping',
	'session_id'     => null,
	'attachments'    => array(),
	'client_context' => array( 'source' => 'connector', 'client_name' => 'cli-relay' ),
) );

smoke_assert( 'demo', $captured['agent'] ?? null, 'handler_received_agent', $failures, $passes );
smoke_assert( 'ping', $captured['message'] ?? null, 'handler_received_message', $failures, $passes );
smoke_assert( 'connector', $captured['client_context']['source'] ?? null, 'handler_received_client_context', $failures, $passes );
smoke_assert( 'hello back', $result['reply'] ?? null, 'handler_result_returned', $failures, $passes );

// 4. Handler returning non-array → WP_Error agents_chat_invalid_result + observability fires.
smoke_reset_chat_filters();
$dispatch_failures2 = array();
add_filter( 'agents_chat_dispatch_failed', static function ( $reason ) use ( &$dispatch_failures2 ) {
	$dispatch_failures2[] = $reason;
}, 10, 2 );
register_chat_handler( static fn( array $i ) => 'not an array' );
$bad = agents_chat_dispatch( array( 'agent' => 'x', 'message' => 'y' ) );
smoke_assert( true, $bad instanceof WP_Error, 'invalid_result_returns_wp_error', $failures, $passes );
smoke_assert( 'agents_chat_invalid_result', $bad->get_error_code(), 'invalid_result_error_code', $failures, $passes );
smoke_assert( 'invalid_result', $dispatch_failures2[0] ?? 'missing', 'invalid_result_fires_dispatch_failed', $failures, $passes );

// 5. Handler returning WP_Error → propagated + observability fires with the error code.
smoke_reset_chat_filters();
$dispatch_failures3 = array();
add_filter( 'agents_chat_dispatch_failed', static function ( $reason ) use ( &$dispatch_failures3 ) {
	$dispatch_failures3[] = $reason;
}, 10, 2 );
register_chat_handler( static fn( array $i ) => new WP_Error( 'agent_blew_up', 'kaboom' ) );
$err = agents_chat_dispatch( array( 'agent' => 'x', 'message' => 'y' ) );
smoke_assert( true, $err instanceof WP_Error, 'handler_wp_error_propagated', $failures, $passes );
smoke_assert( 'agent_blew_up', $err->get_error_code(), 'handler_wp_error_code_preserved', $failures, $passes );
smoke_assert( 'agent_blew_up', $dispatch_failures3[0] ?? 'missing', 'handler_wp_error_fires_dispatch_failed_with_code', $failures, $passes );

// 6. First-handler-wins: second register call doesn't override.
smoke_reset_chat_filters();
register_chat_handler( static fn( array $i ) => array( 'session_id' => 'A', 'reply' => 'first wins' ) );
register_chat_handler( static fn( array $i ) => array( 'session_id' => 'B', 'reply' => 'never reached' ) );
$out = agents_chat_dispatch( array( 'agent' => 'x', 'message' => 'y' ) );
smoke_assert( 'first wins', $out['reply'] ?? null, 'first_handler_wins', $failures, $passes );

// 7. Permission gate: defaults to manage_options, filterable.
$GLOBALS['__smoke_can'] = false;
smoke_assert( false, agents_chat_permission( array() ), 'default_permission_blocks_non_admin', $failures, $passes );
$GLOBALS['__smoke_can'] = true;
smoke_assert( true, agents_chat_permission( array() ), 'default_permission_allows_admin', $failures, $passes );

$GLOBALS['__smoke_can'] = false;
add_filter( 'agents_chat_permission', static fn() => true );
smoke_assert( true, agents_chat_permission( array() ), 'permission_filter_widens_gate', $failures, $passes );

// 8. Schemas exist with the expected required fields.
$in = agents_chat_input_schema();
smoke_assert( array(), $in['required'] ?? array(), 'input_schema_leaves_the_agent_optional', $failures, $passes );
smoke_assert( true, isset( $in['properties']['input_messages'] ), 'input_schema_has_canonical_input_messages', $failures, $passes );
smoke_assert( true, isset( $in['properties']['structured_output']['properties']['schema'] ), 'input_schema_has_structured_output', $failures, $passes );
smoke_assert( true, isset( $in['properties']['client_context'] ), 'input_schema_has_client_context', $failures, $passes );
smoke_assert( array( 'connector', 'bridge', 'rest', 'block', 'peer-agent', 'jsonrpc' ), $in['properties']['client_context']['properties']['source']['enum'] ?? array(), 'client_context_source_enum', $failures, $passes );
smoke_assert( array( 'dm', 'group', 'channel', null ), $in['properties']['client_context']['properties']['room_kind']['enum'] ?? array(), 'client_context_room_kind_enum', $failures, $passes );
smoke_assert( true, isset( $in['properties']['workspace']['properties']['workspace_type'] ), 'input_schema_has_canonical_workspace', $failures, $passes );
smoke_assert( true, isset( $in['properties']['session_owner'] ), 'input_schema_has_session_owner', $failures, $passes );
smoke_assert( true, isset( $in['properties']['session_owner']['properties']['type'] ), 'session_owner_schema_has_type', $failures, $passes );
smoke_assert( true, isset( $in['properties']['session_owner']['properties']['key'] ), 'session_owner_schema_has_key', $failures, $passes );
smoke_assert( true, isset( $in['properties']['attachments'] ), 'input_schema_has_attachments', $failures, $passes );
smoke_assert( true, isset( $in['properties']['tool_policy']['properties']['mode'] ), 'input_schema_has_tool_policy', $failures, $passes );
smoke_assert( true, isset( $in['properties']['allow_only']['items'] ), 'input_schema_has_allow_only', $failures, $passes );
smoke_assert( true, isset( $in['properties']['completion_assertions']['properties']['required_tool_names'] ), 'input_schema_has_completion_assertions', $failures, $passes );
smoke_assert( true, isset( $in['properties']['client_context']['properties']['sender_id'] ), 'client_context_schema_has_sender_id', $failures, $passes );
smoke_assert( true, in_array( 'peer-agent', $in['properties']['client_context']['properties']['source']['enum'] ?? array(), true ), 'client_context_source_allows_peer_agent', $failures, $passes );
smoke_assert( true, isset( $in['properties']['client_context']['properties']['caller_agent'] ), 'client_context_schema_has_caller_agent', $failures, $passes );
smoke_assert( true, isset( $in['properties']['client_context']['properties']['caller_session_id'] ), 'client_context_schema_has_caller_session_id', $failures, $passes );
smoke_assert( true, isset( $in['properties']['client_context']['properties']['peer_agent_call'] ), 'client_context_schema_has_peer_agent_call', $failures, $passes );
smoke_assert( false, isset( $in['properties']['client_context']['properties']['runtime_tools'] ), 'client_context_schema_omits_runtime_tools', $failures, $passes );
smoke_assert( false, isset( $in['properties']['client_context']['properties']['runtime_tool_declarations'] ), 'client_context_schema_omits_runtime_tool_declarations', $failures, $passes );
smoke_assert( false, isset( $in['properties']['client_context']['properties']['runtime_tool_callback'] ), 'client_context_schema_omits_runtime_tool_callback', $failures, $passes );
smoke_assert( false, isset( $in['properties']['client_context']['properties']['context_binding'] ), 'client_context_schema_omits_context_binding_api', $failures, $passes );
smoke_assert( false, isset( $in['properties']['client_context']['properties']['agent_chat_depth'] ), 'client_context_schema_omits_tool_specific_depth', $failures, $passes );
smoke_assert( true, isset( $in['properties']['principal'] ), 'input_schema_has_principal', $failures, $passes );
smoke_assert( true, isset( $in['properties']['principal']['properties']['auth_source'] ), 'principal_schema_has_auth_source', $failures, $passes );

$out_schema = agents_chat_output_schema();
smoke_assert( 'string', $out_schema['properties']['message_session_id']['type'] ?? null, 'output_schema_identifies_the_posting_session', $failures, $passes );
smoke_assert( array( 'session_id' ), $out_schema['required'] ?? array(), 'output_schema_required_fields', $failures, $passes );
smoke_assert( array( 'reply' ), $out_schema['anyOf'][0]['required'] ?? array(), 'output_schema_requires_reply_for_normal_turns', $failures, $passes );
smoke_assert( array( 'queued', 'message_appended', 'responders' ), $out_schema['anyOf'][1]['required'] ?? array(), 'output_schema_accepts_queue_receipt_without_reply', $failures, $passes );
smoke_assert( true, array_key_exists( 'structured_output', $out_schema['properties'] ?? array() ), 'output_schema_has_additive_structured_output', $failures, $passes );
smoke_assert( array( 1 ), $out_schema['properties']['metadata']['properties']['agents_api']['properties']['tool_observability']['properties']['version']['enum'] ?? array(), 'output_schema_documents_tool_observability_v1', $failures, $passes );
smoke_assert( array( 'pending', 'succeeded', 'failed', 'rejected' ), $out_schema['properties']['metadata']['properties']['agents_api']['properties']['tool_observability']['properties']['calls']['items']['properties']['status']['enum'] ?? array(), 'output_schema_documents_tool_statuses', $failures, $passes );
smoke_assert( AgentsAPI\AI\WP_Agent_Run_Outcome::statuses(), $out_schema['properties']['status']['enum'] ?? array(), 'output_schema_documents_canonical_statuses', $failures, $passes );
smoke_assert( array( 'status', 'request_id', 'tool_name', 'tool_call_id', 'parameters', 'run_id', 'timeout_at', 'runtime', 'metadata' ), $out_schema['properties']['runtime_tool_pending']['required'] ?? array(), 'output_schema_requires_canonical_pending_request_fields', $failures, $passes );
smoke_assert( array( AgentsAPI\AI\WP_Agent_Runtime_Tool_Request::STATUS_PENDING ), $out_schema['properties']['runtime_tool_pending']['properties']['status']['enum'] ?? array(), 'output_schema_limits_pending_request_status', $failures, $passes );
smoke_assert( array( 'schema', 'version', 'status', 'completed', 'stop_reason', 'retryable' ), $out_schema['properties']['run_outcome']['required'] ?? array(), 'output_schema_requires_canonical_run_outcome_fields', $failures, $passes );
smoke_assert( array( AgentsAPI\AI\WP_Agent_Run_Outcome::SCHEMA ), $out_schema['properties']['run_outcome']['properties']['schema']['enum'] ?? array(), 'output_schema_limits_run_outcome_schema', $failures, $passes );
smoke_assert( array( AgentsAPI\AI\WP_Agent_Run_Outcome::VERSION ), $out_schema['properties']['run_outcome']['properties']['version']['enum'] ?? array(), 'output_schema_limits_run_outcome_version', $failures, $passes );

// 9. Runtime principal input is normalized before dispatch and has a scoped permission filter.
smoke_reset_chat_filters();
$runtime_principal = AgentsAPI\AI\WP_Agent_Execution_Principal::runtime(
	'runtime-session-1',
	'runtime-local-agent',
	array( 'source' => 'example-runtime' ),
	'workspace:demo',
	'example-runtime-cli',
	array( AgentsAPI\AI\WP_Agent_Execution_Principal::AUDIENCE_CLAIM_RUNTIME_TYPE => 'wordpress-playground' )
)->to_array();
$captured_principal = array();
register_chat_handler( static function ( array $input ) use ( &$captured_principal ) {
	$captured_principal = is_array( $input['principal'] ?? null ) ? $input['principal'] : array();
	return array( 'session_id' => 'runtime-s-1', 'reply' => 'runtime ok', 'completed' => true );
} );
$runtime_result = agents_chat_dispatch( array( 'agent' => 'runtime-local-agent', 'message' => 'go', 'principal' => $runtime_principal ) );
smoke_assert( 'runtime ok', $runtime_result['reply'] ?? null, 'runtime_principal_dispatch_succeeds', $failures, $passes );
smoke_assert( AgentsAPI\AI\WP_Agent_Execution_Principal::AUTH_SOURCE_RUNTIME, $captured_principal['auth_source'] ?? null, 'runtime_principal_normalized_for_handler', $failures, $passes );
smoke_assert( array( 'type' => AgentsAPI\AI\WP_Agent_Execution_Principal::OWNER_TYPE_RUNTIME, 'key' => 'runtime-session-1' ), AgentsAPI\AI\WP_Agent_Execution_Principal::from_array( $captured_principal )->conversation_owner(), 'runtime_principal_preserves_owner', $failures, $passes );

$GLOBALS['__smoke_can'] = false;
smoke_assert( false, agents_chat_permission( array( 'principal' => $runtime_principal ) ), 'runtime_principal_permission_denied_by_default', $failures, $passes );
add_filter( 'agents_chat_runtime_principal_permission', static function ( bool $allowed, AgentsAPI\AI\WP_Agent_Execution_Principal $principal ): bool {
	return $allowed || AgentsAPI\AI\WP_Agent_Execution_Principal::AUTH_SOURCE_RUNTIME === $principal->auth_source;
}, 10, 2 );
smoke_assert( true, agents_chat_permission( array( 'principal' => $runtime_principal ) ), 'runtime_principal_permission_filter_allows', $failures, $passes );

$invalid_principal_result = agents_chat_dispatch( array( 'agent' => 'runtime-local-agent', 'message' => 'go', 'principal' => 'not-object' ) );
smoke_assert( true, $invalid_principal_result instanceof WP_Error, 'invalid_principal_returns_wp_error', $failures, $passes );
smoke_assert( 'agents_chat_invalid_principal', $invalid_principal_result->get_error_code(), 'invalid_principal_error_code', $failures, $passes );

// 10. Per-agent handler routing: scoped handlers coexist and pass through.
// Clear earlier handlers (including the unscoped runtime handler above and the
// default fallback runtime) so only the scoped handlers below are registered.
smoke_reset_chat_filters();
register_chat_handler(
	static fn( array $i ) => array( 'session_id' => 'sa', 'reply' => 'from-alpha', 'completed' => true ),
	10,
	'alpha'
);
register_chat_handler(
	static fn( array $i ) => array( 'session_id' => 'sb', 'reply' => 'from-beta', 'completed' => true ),
	10,
	'beta'
);
AgentsAPI\AI\Connectors\WP_Agent_Default_Chat_Handler::register();
$alpha = agents_chat_dispatch( array( 'agent' => 'alpha', 'message' => 'hi' ) );
$beta  = agents_chat_dispatch( array( 'agent' => 'beta', 'message' => 'hi' ) );
$gamma = agents_chat_dispatch( array( 'agent' => 'gamma', 'message' => 'hi' ) );
smoke_assert( 'from-alpha', $alpha['reply'] ?? null, 'scoped_handler_claims_its_agent', $failures, $passes );
smoke_assert( 'from-beta', $beta['reply'] ?? null, 'second_scoped_handler_coexists', $failures, $passes );
smoke_assert( 'agents_chat_registry_unavailable', $gamma instanceof WP_Error ? $gamma->get_error_code() : '', 'unmatched_agent_reaches_native_fallback', $failures, $passes );

// 11. Exact-once run boundary: a replayed run_id fails closed before the runtime
// re-executes. This is the shared guard both the synchronous dispatcher and the
// JSON-RPC streaming envelope route through (agents_chat_run_claimed).
smoke_reset_chat_filters();
$claimed_calls = 0;
$runtime       = static function ( array $in ) use ( &$claimed_calls ): array {
	++$claimed_calls;
	return array( 'session_id' => '', 'reply' => 'claimed ok', 'completed' => true );
};

$first_claim = agents_chat_run_claimed( array( 'agent' => 'x', 'message' => 'hi', 'run_id' => 'replay-guard-1' ), $runtime );
smoke_assert( false, $first_claim instanceof WP_Error, 'run_claimed_first_turn_succeeds', $failures, $passes );
smoke_assert( 'claimed ok', $first_claim['reply'] ?? null, 'run_claimed_returns_runtime_output', $failures, $passes );
smoke_assert( 'replay-guard-1', $first_claim['run_id'] ?? null, 'run_claimed_preserves_run_id', $failures, $passes );
smoke_assert( 1, $claimed_calls, 'run_claimed_invokes_runtime_once', $failures, $passes );

$replay_claim = agents_chat_run_claimed( array( 'agent' => 'x', 'message' => 'hi', 'run_id' => 'replay-guard-1' ), $runtime );
smoke_assert( true, $replay_claim instanceof WP_Error, 'run_claimed_replay_fails_closed', $failures, $passes );
smoke_assert( 'agents_chat_run_already_started', $replay_claim instanceof WP_Error ? $replay_claim->get_error_code() : '', 'run_claimed_replay_error_code', $failures, $passes );
smoke_assert( 1, $claimed_calls, 'run_claimed_replay_does_not_reinvoke_runtime', $failures, $passes );

$failed_claim = agents_chat_run_claimed(
	array( 'agent' => 'x', 'message' => 'hi', 'run_id' => 'failed-claim-1' ),
	static fn() => new WP_Error( 'runtime_failed', 'Runtime failed.' )
);
$failed_run = AgentsAPI\AI\WP_Agent_Chat_Run_Control::get_run( 'failed-claim-1' );
smoke_assert( true, $failed_claim instanceof WP_Error, 'run_claimed_runtime_error_propagates', $failures, $passes );
smoke_assert( AgentsAPI\AI\WP_Agent_Chat_Run_Control::STATUS_FAILED, $failed_run['status'] ?? null, 'run_claimed_runtime_error_terminalizes_pending_run', $failures, $passes );

$claimed_lock = new class() implements AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Lock {
	public function acquire_session_lock( string $session_id, int $ttl_seconds = 300 ): ?string { unset( $session_id, $ttl_seconds ); return null; }
	public function release_session_lock( string $session_id, string $lock_token ): bool { unset( $session_id, $lock_token ); return false; }
};
$claimed_lock_turns = 0;
$claimed_lock_result = agents_chat_run_claimed(
	array( 'agent' => 'x', 'message' => 'locked', 'run_id' => 'claimed-lock-contention-1' ),
	static function ( array $claimed_input ) use ( $claimed_lock, &$claimed_lock_turns ): array {
		return AgentsAPI\AI\WP_Agent_Conversation_Loop::run(
			array( array( 'role' => 'user', 'content' => 'locked' ) ),
			static function () use ( &$claimed_lock_turns ): array { ++$claimed_lock_turns; return array(); },
			array(
				'run_id'                => $claimed_input['run_id'],
				'transcript_session_id' => 'claimed-lock-session-1',
				'transcript_lock'       => $claimed_lock,
				'context'               => array( '_agents_run_claim_token' => $claimed_input['_agents_run_claim_token'] ),
			)
		);
	}
);
$claimed_lock_run = AgentsAPI\AI\WP_Agent_Chat_Run_Control::get_run( 'claimed-lock-contention-1' );
smoke_assert( false, $claimed_lock_result instanceof WP_Error, 'run_claimed_lock_contention_returns_typed_loop_result', $failures, $passes );
smoke_assert( 'failed', $claimed_lock_result['status'] ?? null, 'run_claimed_lock_contention_result_is_failed', $failures, $passes );
smoke_assert( 'transcript_lock_contention', $claimed_lock_result['failure']['type'] ?? null, 'run_claimed_lock_contention_preserves_busy_type', $failures, $passes );
smoke_assert( true, $claimed_lock_result['failure']['retryable'] ?? false, 'run_claimed_lock_contention_is_retryable', $failures, $passes );
smoke_assert( 0, $claimed_lock_turns, 'run_claimed_lock_contention_starts_no_provider_turn', $failures, $passes );
smoke_assert( 1, count( $claimed_lock_result['messages'] ?? array() ), 'run_claimed_lock_contention_does_not_mutate_transcript', $failures, $passes );
smoke_assert( AgentsAPI\AI\WP_Agent_Chat_Run_Control::STATUS_FAILED, $claimed_lock_run['status'] ?? null, 'run_claimed_lock_contention_terminalizes_preclaim', $failures, $passes );

$canonical_id = agents_chat_run_claimed(
	array( 'agent' => 'runtime-local-agent', 'message' => 'hi', 'session_id' => 'runtime-s-1', 'run_id' => 'claimed-id-1', 'principal' => $runtime_principal ),
	static fn() => array( 'session_id' => 'runtime-s-1', 'reply' => 'ok', 'run_id' => 'runtime-id' )
);
smoke_assert( 'claimed-id-1', $canonical_id['run_id'] ?? null, 'run_claimed_keeps_claimed_run_id_authoritative', $failures, $passes );

// 12. Streaming envelope composition: driving a registered stream handler through
// the same exact-once boundary (as agents_chat_jsonrpc_stream now does) gives the
// streaming runtime the identical replay protection the synchronous path enjoys.
if ( function_exists( 'remove_all_filters' ) ) {
	remove_all_filters( 'wp_agent_chat_stream_handler' );
} else {
	unset( $GLOBALS['__agents_api_smoke_actions']['wp_agent_chat_stream_handler'] );
}
$stream_calls = 0;
register_chat_stream_handler(
	static function ( array $in, callable $emit ) use ( &$stream_calls ): array {
		++$stream_calls;
		$emit( array( 'type' => 'content', 'text' => 'tok' ) );
		return array( 'session_id' => '', 'reply' => 'stream ok', 'completed' => true );
	}
);
$stream_input   = array( 'agent' => 'x', 'message' => 'go', 'run_id' => 'stream-replay-1' );
$stream_handler = apply_filters( 'wp_agent_chat_stream_handler', null, $stream_input );
smoke_assert( true, is_callable( $stream_handler ), 'stream_handler_resolves', $failures, $passes );

$run_streaming = static function ( array $input ) use ( $stream_handler ) {
	return agents_chat_run_claimed(
		$input,
		static function ( array $claimed_input ) use ( $stream_handler ) {
			return call_user_func( $stream_handler, $claimed_input, static function ( array $delta ): void {
				unset( $delta );
			} );
		}
	);
};

$stream_first = $run_streaming( $stream_input );
smoke_assert( 'stream ok', $stream_first['reply'] ?? null, 'stream_first_turn_runs_runtime', $failures, $passes );
smoke_assert( 1, $stream_calls, 'stream_runtime_invoked_once', $failures, $passes );

$stream_replay = $run_streaming( $stream_input );
smoke_assert( true, $stream_replay instanceof WP_Error, 'stream_replay_fails_closed', $failures, $passes );
smoke_assert( 'agents_chat_run_already_started', $stream_replay instanceof WP_Error ? $stream_replay->get_error_code() : '', 'stream_replay_error_code', $failures, $passes );
smoke_assert( 1, $stream_calls, 'stream_replay_does_not_reinvoke_runtime', $failures, $passes );

// 13. Exercise the actual JSON-RPC streaming envelope so the route-to-claim
// wiring, rather than only an equivalent composition, guards the replay.
if ( function_exists( 'remove_all_filters' ) ) {
	remove_all_filters( 'wp_agent_chat_stream_handler' );
} else {
	unset( $GLOBALS['__agents_api_smoke_actions']['wp_agent_chat_stream_handler'] );
}
$jsonrpc_stream_calls = 0;
register_chat_stream_handler(
	static function ( array $in, callable $emit ) use ( &$jsonrpc_stream_calls ): array {
		++$jsonrpc_stream_calls;
		$emit( array( 'type' => 'content', 'text' => 'tok' ) );
		return array( 'session_id' => '', 'reply' => 'stream ok', 'run_id' => $in['run_id'], 'completed' => true );
	}
);
$jsonrpc_stream_input = array( 'agent' => 'x', 'message' => 'go', 'run_id' => 'jsonrpc-stream-replay-1' );
agents_chat_jsonrpc_stream( 'rpc-first', $jsonrpc_stream_input );
agents_chat_jsonrpc_stream( 'rpc-replay', $jsonrpc_stream_input );
$jsonrpc_stream_run = AgentsAPI\AI\WP_Agent_Chat_Run_Control::get_run( 'jsonrpc-stream-replay-1' );
smoke_assert( 1, $jsonrpc_stream_calls, 'jsonrpc_stream_replay_does_not_reinvoke_runtime', $failures, $passes );
smoke_assert( AgentsAPI\AI\WP_Agent_Chat_Run_Control::STATUS_COMPLETED, $jsonrpc_stream_run['status'] ?? null, 'jsonrpc_stream_finalizes_claimed_run', $failures, $passes );

// ─── Done ───────────────────────────────────────────────────────────

if ( $failures ) {
	echo "\nFAILED: " . count( $failures ) . " agents-chat-ability assertions failed.\n";
	exit( 1 );
}

echo "\nAll {$passes} agents-chat-ability assertions passed.\n";

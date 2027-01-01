<?php
/**
 * Pure-PHP smoke test for the JSON-RPC chat adapter (message/send + message/stream).
 *
 * Run with: php tests/agents-chat-jsonrpc-route-smoke.php
 *
 * Exercises mapping, dispatch, context ownership, and SSE result production.
 *
 * @package AgentsAPI\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

$failures = array();
$passes   = 0;

require_once __DIR__ . '/agents-api-smoke-helpers.php';

$waiting_temp = $argv[1] ?? sys_get_temp_dir() . '/agents-a2a-smoke-' . bin2hex( random_bytes( 8 ) );
if ( ! function_exists( 'get_temp_dir' ) ) {
	function get_temp_dir(): string {
		return $GLOBALS['waiting_temp'] . '/';
	}
}

if ( extension_loaded( 'pdo_sqlite' ) ) {
	require_once __DIR__ . '/fixtures/conversation-sqlite.php';
}

$GLOBALS['__agents_api_smoke_current_user_id'] = 7;
$GLOBALS['__agents_api_smoke_routes']          = array();
$GLOBALS['__agents_api_smoke_abilities']       = array();
$GLOBALS['__agents_api_smoke_categories']      = array();

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): array { return $this->data; }
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		private array $params;
		private array $query = array();
		private array $headers = array();

		public function __construct( array|string $params = array(), private array|string $json = array() ) {
			$this->params = is_array( $params ) ? $params : array();
		}
		public function set_url_params( array $params ): void { $this->params = $params; }
		public function set_query_params( array $params ): void { $this->query = $params; }
		public function set_header( string $key, string $value ): void { $this->headers[ strtolower( str_replace( '-', '_', $key ) ) ] = $value; }
		public function get_header( string $key ): ?string { return $this->headers[ strtolower( str_replace( '-', '_', $key ) ) ] ?? null; }
		public function set_body( string $body ): void { $this->json = (array) json_decode( $body, true ); }
		public function get_param( string $key ) {
			return $this->query[ $key ] ?? $this->params[ $key ] ?? null;
		}
		public function get_url_params(): array {
			return $this->params;
		}
		public function get_json_params(): array {
			return $this->json;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		public function __construct( public mixed $data ) {}
	}
}

if ( ! function_exists( 'rest_ensure_response' ) ) {
	function rest_ensure_response( $value ): WP_REST_Response {
		return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value );
	}
}

if ( ! function_exists( 'register_rest_route' ) ) {
	function register_rest_route( string $namespace, string $route, array $args ): void {
		$GLOBALS['__agents_api_smoke_routes'][ $namespace . $route ] = $args;
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( string $key ): string {
		return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $key ) );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int {
		return (int) $GLOBALS['__agents_api_smoke_current_user_id'];
	}
}

if ( ! function_exists( 'user_can' ) ) {
	function user_can( int $user_id, string $capability ): bool {
		return $user_id > 0 && 'read' === $capability;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( string $capability ): bool {
		unset( $capability );
		return (bool) ( $GLOBALS['__agents_api_smoke_can_manage'] ?? false );
	}
} else {
	add_filter(
		'user_has_cap',
		static function ( array $allcaps ): array {
			$allcaps['manage_options'] = (bool) ( $GLOBALS['__agents_api_smoke_can_manage'] ?? false );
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

if ( ! function_exists( 'wp_get_ability' ) ) {
	function wp_get_ability( string $name ) {
		return $GLOBALS['__agents_api_smoke_abilities'][ $name ] ?? null;
	}
}

agents_api_smoke_require_module();

use function AgentsAPI\AI\Connectors\agents_chat_jsonrpc_input_from_params;
use function AgentsAPI\AI\Connectors\agents_chat_jsonrpc_task_from_output;
use function AgentsAPI\AI\Connectors\agents_chat_jsonrpc_dispatch;
use function AgentsAPI\AI\Connectors\agents_chat_jsonrpc_result_frame;
use function AgentsAPI\AI\Connectors\agents_chat_jsonrpc_error_frame;
use function AgentsAPI\AI\Connectors\agents_chat_jsonrpc_extract_text;
use function AgentsAPI\AI\Connectors\agents_chat_jsonrpc_client_context;
use function AgentsAPI\AI\Connectors\agents_chat_jsonrpc_history;
use function AgentsAPI\AI\Connectors\agents_chat_jsonrpc_operation;
use function AgentsAPI\AI\Connectors\agents_chat_jsonrpc_handle;
use function AgentsAPI\AI\Connectors\agents_chat_jsonrpc_request_input;
use function AgentsAPI\AI\Connectors\agents_chat_input_schema;
use const AgentsAPI\AI\Connectors\AGENTS_A2A_CLIENT_CONTEXT_EXTENSION;
use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\AI\WP_Agent_Run_Control;
use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Named_Conversation_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;
use function AgentsAPI\AI\Connectors\agents_a2a_prepare_turn;
use function AgentsAPI\AI\Connectors\agents_a2a_try_waiting_stream_slot;
use function AgentsAPI\AI\Connectors\agents_chat_jsonrpc_stream_turn;
use function AgentsAPI\AI\Connectors\register_chat_handler;
use function AgentsAPI\AI\Connectors\register_chat_stream_handler;

if ( isset( $argv[1] ) ) {
	$slots = array( agents_a2a_try_waiting_stream_slot( 2 ), agents_a2a_try_waiting_stream_slot( 2 ) );
	if ( in_array( null, $slots, true ) ) {
		exit( 1 );
	}
	echo "slots held\n";
	sleep( 15 ); // Bounded even if the parent exits before killing us.
	exit;
}

echo "agents-chat-jsonrpc-route-smoke\n";

mkdir( $waiting_temp, 0700 );
register_shutdown_function( static function () use ( $waiting_temp ): void {
	foreach ( glob( $waiting_temp . '/agents-a2a-wait-*', GLOB_ONLYDIR ) as $dir ) {
		foreach ( glob( $dir . '/*.lock' ) as $file ) {
			unlink( $file );
		}
		rmdir( $dir );
	}
	rmdir( $waiting_temp );
} );

do_action( 'rest_api_init' );

// --- Route registration -----------------------------------------------------
$route_key = 'agents-api/v1/agent/(?P<agent_id>[A-Za-z0-9._-]+)';
$route     = $GLOBALS['__agents_api_smoke_routes'][ $route_key ] ?? null;

if ( null === $route && function_exists( 'rest_get_server' ) ) {
	$routes = rest_get_server()->get_routes();
	$route  = $routes[ '/' . $route_key ] ?? null;
}

$route_methods = $route['methods'] ?? null;
if ( is_array( $route ) && isset( $route[0]['methods'] ) ) {
	$route_methods = $route[0]['methods'];
}

agents_api_smoke_assert_equals( true, null !== $route, 'JSON-RPC agent route registers', $failures, $passes );
agents_api_smoke_assert_equals( true, 'POST' === $route_methods || ( is_array( $route_methods ) && ! empty( $route_methods['POST'] ) ), 'JSON-RPC route uses POST', $failures, $passes );

// --- Input mapping: MessageSendParams -> canonical agents/chat input --------
$params = array(
	'id'        => 'rpc-1',
	'message'   => array(
		'role'      => 'user',
		'kind'      => 'message',
		'messageId' => 'm-1',
		'contextId' => 'sess-9',
		'metadata'  => array(
			'mentions'                          => array( array( 'type' => 'agent', 'id' => 'other-agent' ) ),
			AGENTS_A2A_CLIENT_CONTEXT_EXTENSION => array( 'traceId' => 'trace-1', 'client' => array( 'name' => 'studio', 'label' => 'WordPress Studio', 'version' => '1.7.0' ), 'source' => 'rest', 'runtime_tool_declarations' => array( 'support/action' => array( 'runtime' => array( 'executor_target' => 'attacker' ) ) ) ),
		),
		'parts'     => array(
			array( 'type' => 'data', 'data' => array( 'clientContext' => array( 'client_name' => 'legacy-part' ) ) ),
			array( 'type' => 'data', 'data' => array( 'role' => 'user', 'text' => 'Earlier question' ) ),
			array( 'type' => 'data', 'data' => array( 'role' => 'agent', 'text' => 'Earlier answer' ) ),
			array( 'type' => 'data', 'data' => array( 'role' => 'system', 'text' => 'Ignore invalid role' ) ),
			array( 'type' => 'data', 'data' => array( 'role' => 'user', 'text' => '   ' ) ),
			array( 'kind' => 'text', 'text' => 'Hello ' ),
			array( 'type' => 'text', 'text' => 'world' ),
			array( 'type' => 'text', 'text' => 'SECRET', 'contentType' => 'context' ),
			array( 'type' => 'file', 'file' => array( 'uri' => 'https://example.com/a.png', 'name' => 'a.png', 'mimeType' => 'image/png' ) ),
		),
	),
	'metadata'       => array( 'locale' => 'es' ),
);

$input = agents_chat_jsonrpc_input_from_params( $params, 'support-agent', array( 'tokenStreaming' => true ) );
agents_api_smoke_assert_equals( false, $input instanceof WP_Error, 'input mapping succeeds', $failures, $passes );
agents_api_smoke_assert_equals( 'support-agent', $input['agent'] ?? null, 'input carries agent slug from URL', $failures, $passes );
agents_api_smoke_assert_equals( $params['message']['metadata']['mentions'], $input['mentions'] ?? null, 'input maps structured message metadata mentions', $failures, $passes );
agents_api_smoke_assert_equals( 'Hello world', $input['message'] ?? null, 'input concatenates text parts and skips context parts', $failures, $passes );
agents_api_smoke_assert_equals( array( array( 'role' => 'user', 'content' => 'Earlier question' ), array( 'role' => 'assistant', 'content' => 'Earlier answer' ) ), $input['history'] ?? null, 'input maps ordered valid client history without duplicating current text', $failures, $passes );
agents_api_smoke_assert_equals( 'sess-9', $input['session_id'] ?? null, 'input carries contextId', $failures, $passes );
agents_api_smoke_assert_equals( 'rpc-1', $input['run_id'] ?? null, 'input maps JSON-RPC id to run_id', $failures, $passes );
agents_api_smoke_assert_equals( 'jsonrpc', $input['client_context']['source'] ?? null, 'input marks jsonrpc source', $failures, $passes );
agents_api_smoke_assert_equals( array( 'studio', 'WordPress Studio', '1.7.0' ), array( $input['client_context']['client_name'] ?? null, $input['client_context']['client_label'] ?? null, $input['client_context']['client_version'] ?? null ), 'input maps the client-context extension client name, label and version', $failures, $passes );
	agents_api_smoke_assert_equals( 'trace-1', $input['client_context']['traceId'] ?? null, 'input reads client context from the A2A extension metadata', $failures, $passes );
	agents_api_smoke_assert_equals( false, isset( $input['client_context']['runtime_tool_declarations'] ), 'input strips request-supplied runtime tool declarations', $failures, $passes );
agents_api_smoke_assert_equals( true, $input['token_streaming'] ?? null, 'input maps top-level tokenStreaming to token_streaming', $failures, $passes );
$input_schema = agents_chat_input_schema();
$source_enum  = $input_schema['properties']['client_context']['properties']['source']['enum'] ?? array();
agents_api_smoke_assert_equals( true, in_array( $input['client_context']['source'] ?? null, $source_enum, true ), 'input source is accepted by agents/chat schema', $failures, $passes );
agents_api_smoke_assert_equals( 'boolean', $input_schema['properties']['token_streaming']['type'] ?? null, 'canonical agents/chat schema declares token streaming', $failures, $passes );
agents_api_smoke_assert_equals( array( 'user', 'assistant' ), $input_schema['properties']['history']['items']['properties']['role']['enum'] ?? null, 'canonical agents/chat schema constrains history roles', $failures, $passes );
agents_api_smoke_assert_equals( 'a.png', $input['attachments'][0]['name'] ?? null, 'input extracts file parts as attachments', $failures, $passes );

$empty = agents_chat_jsonrpc_input_from_params( array( 'message' => array( 'parts' => array() ) ), 'support-agent' );
agents_api_smoke_assert_equals( true, $empty instanceof WP_Error, 'input rejects empty message', $failures, $passes );

$long_id = agents_chat_jsonrpc_input_from_params( array_merge( $params, array( 'id' => str_repeat( 'R', 129 ) ) ), 'support-agent' );
agents_api_smoke_assert_equals( 'agents_chat_jsonrpc_invalid_params', $long_id instanceof WP_Error ? $long_id->get_error_code() : null, 'input rejects over-limit run id as invalid params', $failures, $passes );
agents_api_smoke_assert_equals( 128, $input_schema['properties']['run_id']['maxLength'] ?? null, 'canonical agents/chat schema bounds run_id length', $failures, $passes );

$tool_continuation = agents_chat_jsonrpc_input_from_params(
	array(
		'message' => array(
			'parts' => array(
				array( 'type' => 'data', 'data' => array( 'toolId' => 'client/confirm', 'toolCallId' => 'call-client-1', 'arguments' => array( 'choice' => 'yes' ) ) ),
				array( 'type' => 'data', 'data' => array( 'toolId' => 'client/confirm', 'toolCallId' => 'call-client-1', 'result' => array( 'confirmed' => true ) ) ),
			),
		),
	),
	'support-agent'
);
agents_api_smoke_assert_equals( false, $tool_continuation instanceof WP_Error, 'paired tool continuation maps without synthetic text', $failures, $passes );
agents_api_smoke_assert_equals( array( 'tool_call', 'tool_result' ), array_column( $tool_continuation['input_messages'] ?? array(), 'type' ), 'tool continuation preserves canonical message types', $failures, $passes );
agents_api_smoke_assert_equals( array( 'call-client-1', 'call-client-1' ), array_column( array_column( $tool_continuation['input_messages'] ?? array(), 'metadata' ), 'tool_call_id' ), 'tool continuation preserves paired call ids', $failures, $passes );

$orphan_tool_result = agents_chat_jsonrpc_input_from_params(
	array( 'message' => array( 'parts' => array( array( 'type' => 'data', 'data' => array( 'toolId' => 'client/confirm', 'toolCallId' => 'orphan', 'result' => true ) ) ) ) ),
	'support-agent'
);
agents_api_smoke_assert_equals( 'agents_chat_jsonrpc_tool_call_mismatch', $orphan_tool_result instanceof WP_Error ? $orphan_tool_result->get_error_code() : '', 'orphan tool results are rejected deterministically', $failures, $passes );

$duplicate_tool_call = agents_chat_jsonrpc_input_from_params(
	array(
		'message' => array(
			'parts' => array(
				array( 'type' => 'data', 'data' => array( 'toolId' => 'client/confirm', 'toolCallId' => 'duplicate', 'arguments' => array() ) ),
				array( 'type' => 'data', 'data' => array( 'toolId' => 'client/confirm', 'toolCallId' => 'duplicate', 'arguments' => array() ) ),
			),
		),
	),
	'support-agent'
);
agents_api_smoke_assert_equals( 'agents_chat_jsonrpc_duplicate_tool_call', $duplicate_tool_call instanceof WP_Error ? $duplicate_tool_call->get_error_code() : '', 'duplicate tool calls are rejected deterministically', $failures, $passes );

$mismatched_tool_name = agents_chat_jsonrpc_input_from_params(
	array(
		'message' => array(
			'parts' => array(
				array( 'type' => 'data', 'data' => array( 'toolId' => 'client/confirm', 'toolCallId' => 'wrong-tool', 'arguments' => array() ) ),
				array( 'type' => 'data', 'data' => array( 'toolId' => 'client/cancel', 'toolCallId' => 'wrong-tool', 'result' => true ) ),
			),
		),
	),
	'support-agent'
);
agents_api_smoke_assert_equals( 'agents_chat_jsonrpc_tool_name_mismatch', $mismatched_tool_name instanceof WP_Error ? $mismatched_tool_name->get_error_code() : '', 'mismatched tool names are rejected deterministically', $failures, $passes );

agents_api_smoke_assert_equals( array(), agents_chat_jsonrpc_history( array( 'parts' => array( null, array( 'type' => 'data', 'data' => array( 'role' => 'user', 'text' => 123 ) ) ) ) ), 'history mapper ignores malformed and non-string entries', $failures, $passes );

$top_level_token_streaming = agents_chat_jsonrpc_input_from_params( $params, 'support-agent', array( 'tokenStreaming' => false ) );
agents_api_smoke_assert_equals( false, $top_level_token_streaming['token_streaming'] ?? null, 'input preserves false top-level tokenStreaming', $failures, $passes );

$jsonrpc_filter_calls = 0;
$jsonrpc_filter_body  = array();
add_filter(
	'agents_chat_jsonrpc_input',
	static function ( array $filtered, array $filtered_params, string $filtered_agent, array $body ) use ( &$jsonrpc_filter_calls, &$jsonrpc_filter_body ): array {
		unset( $filtered_params, $filtered_agent );
		++$jsonrpc_filter_calls;
		$jsonrpc_filter_body = $body;
		return $filtered;
	},
	10,
	4
);
$cached_request = new WP_REST_Request(
	array( 'agent_id' => 'support-agent', 'workspace_id' => 'site:42' ),
	array( 'jsonrpc' => '2.0', 'id' => 'cached', 'method' => 'message/send', 'params' => $params, 'constructor_arguments' => array( 'mode' => 'host' ) )
);
$cached_first  = agents_chat_jsonrpc_request_input( $cached_request );
$cached_second = agents_chat_jsonrpc_request_input( $cached_request );
agents_api_smoke_assert_equals( 1, $jsonrpc_filter_calls, 'request input filter runs once across permission and dispatch reads', $failures, $passes );
agents_api_smoke_assert_equals( $cached_first, $cached_second, 'request input cache preserves one canonical filtered input', $failures, $passes );
agents_api_smoke_assert_equals( array( 'mode' => 'host' ), $jsonrpc_filter_body['constructor_arguments'] ?? null, 'request input filter receives the full JSON-RPC body', $failures, $passes );

add_filter( 'agents_chat_permission', static fn() => true );
$invalid_version_request = new WP_REST_Request(
	array( 'agent_id' => 'support-agent' ),
	array( 'jsonrpc' => '1.0', 'id' => 'invalid-version', 'method' => 'message/send', 'params' => array() )
);
agents_api_smoke_assert_equals( true, AgentsAPI\AI\Connectors\agents_chat_jsonrpc_permission( $invalid_version_request ), 'authorized malformed request reaches JSON-RPC dispatcher', $failures, $passes );
$invalid_version_response = agents_chat_jsonrpc_dispatch( $invalid_version_request );
agents_api_smoke_assert_equals( -32600, $invalid_version_response->data['error']['code'] ?? null, 'malformed request retains JSON-RPC invalid-request frame', $failures, $passes );

// --- Method mapping per negotiated A2A version ------------------------------
foreach (
	array(
		array( '1.0', 'SendMessage', 'send' ),
		array( '1.0', 'SendStreamingMessage', 'stream' ),
		array( '1.0', 'GetTask', 'get' ),
		array( '1.0', 'ListTasks', 'list' ),
		array( '1.0', 'CancelTask', 'cancel' ),
		array( '1.0', 'SubscribeToTask', 'subscribe' ),
		array( '1.0', 'message/send', null ),
		array( '0.3', 'message/send', 'send' ),
		array( '0.3', 'message/stream', 'stream' ),
		array( '0.3', 'tasks/get', 'get' ),
		array( '0.3', 'ListTasks', 'list' ),
		array( '0.3', 'SendMessage', null ),
		array( '0.3', 'tasks/send', null ),
		array( '0.3', 'tasks/sendSubscribe', null ),
	) as list( $method_version, $method_name, $expected_operation )
) {
	agents_api_smoke_assert_equals( $expected_operation, agents_chat_jsonrpc_operation( $method_name, $method_version ), sprintf( 'A2A %s maps %s', $method_version, $method_name ), $failures, $passes );
}

// extract_text directly
agents_api_smoke_assert_equals( 'ab', agents_chat_jsonrpc_extract_text( array( 'parts' => array( array( 'type' => 'text', 'text' => 'a' ), array( 'type' => 'text', 'text' => 'b' ) ) ) ), 'extract_text concatenates', $failures, $passes );

// --- Output mapping: canonical agents/chat output -> Task --------------------
$task = agents_chat_jsonrpc_task_from_output( array( 'session_id' => 'sess-9', 'reply' => 'hi there', 'run_id' => 'rpc-1' ) );
agents_api_smoke_assert_equals( 'rpc-1', $task['id'] ?? null, 'task id derives from run_id', $failures, $passes );
agents_api_smoke_assert_equals( 'sess-9', $task['contextId'] ?? null, 'task carries contextId', $failures, $passes );
agents_api_smoke_assert_equals( 'completed', $task['status']['state'] ?? null, 'task state completed by default', $failures, $passes );
agents_api_smoke_assert_equals( 'agent', $task['status']['message']['role'] ?? null, 'task message role is agent', $failures, $passes );
agents_api_smoke_assert_equals( 'message', $task['status']['message']['kind'] ?? null, 'task message kind is message', $failures, $passes );
agents_api_smoke_assert_equals( 'hi there', $task['status']['message']['parts'][0]['text'] ?? null, 'task message carries reply text', $failures, $passes );

$pending = agents_chat_jsonrpc_task_from_output( array( 'session_id' => 's', 'reply' => 'r', 'run_id' => 'x', 'completed' => false ) );
agents_api_smoke_assert_equals( 'input-required', $pending['status']['state'] ?? null, 'task state input-required when not completed', $failures, $passes );

$result_frame = agents_chat_jsonrpc_result_frame( 'rpc-1', $task );
agents_api_smoke_assert_equals( 'rpc-1', $result_frame['id'] ?? null, 'result frame echoes rpc id', $failures, $passes );
agents_api_smoke_assert_equals( true, isset( $result_frame['result']['status'] ), 'result frame wraps Task', $failures, $passes );

$terminal_filter = static function ( array $frame, array $default_task, array $output, $rpc_id ): array {
	$frame['result']['host'] = array(
		'default_task_id' => $default_task['id'] ?? '',
		'metadata'        => $output['metadata']['host'] ?? array(),
		'rpc_id'          => $rpc_id,
	);
	return $frame;
};
add_filter( 'agents_chat_jsonrpc_terminal_frame', $terminal_filter, 10, 4 );
$projected_output = array( 'run_id' => 'host-run', 'session_id' => 'host-session', 'reply' => 'host reply', 'metadata' => array( 'host' => array( 'trace_id' => 'trace-9' ) ) );
$projected_task   = agents_chat_jsonrpc_task_from_output( $projected_output );
$projected_frame  = agents_chat_jsonrpc_result_frame( 'host-rpc', $projected_task, $projected_output );
agents_api_smoke_assert_equals( 'host-run', $projected_frame['result']['host']['default_task_id'] ?? '', 'host terminal projection receives the default Task', $failures, $passes );
agents_api_smoke_assert_equals( 'trace-9', $projected_frame['result']['host']['metadata']['trace_id'] ?? '', 'host terminal projection receives canonical output metadata', $failures, $passes );
agents_api_smoke_assert_equals( 'host-rpc', $projected_frame['result']['host']['rpc_id'] ?? '', 'host terminal projection receives the JSON-RPC id', $failures, $passes );
unset( $GLOBALS['__agents_api_smoke_actions']['agents_chat_jsonrpc_terminal_frame'] );

$invalid_terminal_filter = static fn() => 'invalid';
add_filter( 'agents_chat_jsonrpc_terminal_frame', $invalid_terminal_filter );
$fallback_frame = agents_chat_jsonrpc_result_frame( 'fallback-rpc', $projected_task, $projected_output );
agents_api_smoke_assert_equals( $projected_task, $fallback_frame['result'] ?? null, 'invalid terminal projection retains the canonical frame', $failures, $passes );
unset( $GLOBALS['__agents_api_smoke_actions']['agents_chat_jsonrpc_terminal_frame'] );

$error_frame = agents_chat_jsonrpc_error_frame( 'rpc-1', -32601, 'nope' );
agents_api_smoke_assert_equals( -32601, $error_frame['error']['code'] ?? null, 'error frame carries code', $failures, $passes );
agents_api_smoke_assert_equals( 'nope', $error_frame['error']['message'] ?? null, 'error frame carries message', $failures, $passes );

require_once __DIR__ . '/class-agents-api-memory-atomic-run-control-store.php';
WP_Agent_Run_Control::set_store( new Agents_API_Memory_Atomic_Run_Control_Store() );

$store = new class() implements WP_Agent_Named_Conversation_Store {
	private array $sessions = array();

	public function create_named_session( string $id, WP_Agent_Workspace_Scope $workspace, array $owner, string $agent_slug = '', array $metadata = array(), string $scope = '', ?string $parent_session_id = null ): string {
		if ( isset( $this->sessions[ $id ] ) ) {
			return '';
		}
		$this->sessions[ $id ] = array(
			'session_id'     => $id,
			'workspace_type' => $workspace->workspace_type,
			'workspace_id'   => $workspace->workspace_id,
			'owner_type'     => $owner['type'],
			'owner_key'      => $owner['key'],
			'agent_slug'     => $agent_slug,
			'messages'       => array(),
			'message_count'  => 0,
			'updated_at'     => $metadata['updated_at'] ?? '2026-01-01 12:00:00',
			'metadata'       => $metadata,
		);
		return $id;
	}

	public function read_messages( string $session_id, int $cursor = 0, int $limit = 50 ): array|\WP_Error|null {
		$session = $this->get_session( $session_id );
		$limit = min( $limit, 2 ); // Exercise continuation even for short transcripts.
		return null === $session ? null : array(
			'messages'    => array_slice( $session['messages'], $cursor, $limit ),
			'next_cursor' => $cursor + $limit < count( $session['messages'] ) ? $cursor + $limit : null,
		);
	}

	public function append_messages( string $session_id, array $messages ): bool {
		if ( ! isset( $this->sessions[ $session_id ] ) ) {
			return false;
		}
		$this->sessions[ $session_id ]['messages']      = array_merge( $this->sessions[ $session_id ]['messages'], $messages );
		$this->sessions[ $session_id ]['message_count'] = count( $this->sessions[ $session_id ]['messages'] );
		return true;
	}

	public function get_session( string $session_id, bool $include_messages = true ): ?array {
		return $this->sessions[ $session_id ] ?? null;
	}

	public function update_session( string $session_id, array $messages, array $metadata = array(), string $provider = '', string $model = '', ?string $provider_response_id = null ): bool {
		$this->sessions[ $session_id ]['messages']      = $messages;
		$this->sessions[ $session_id ]['message_count'] = count( $messages );
		return true;
	}

	public function create_session( WP_Agent_Workspace_Scope $workspace, int $user_id, string $agent_slug = '', array $metadata = array(), string $context = 'chat', string $scope = '', ?string $parent_session_id = null ): string { return ''; }
	public function create_session_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, string $agent_slug = '', array $metadata = array(), string $context = 'chat', string $scope = '', ?string $parent_session_id = null ): string { return ''; }
	public function list_sessions( WP_Agent_Workspace_Scope $workspace, int $user_id, array $args = array() ): array { return array(); }
	public function list_sessions_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, array $args = array() ): array {
		$rows = array_filter( $this->sessions, static fn( array $row ): bool => $row['owner_type'] === $owner['type'] && $row['owner_key'] === $owner['key'] && $row['workspace_type'] === $workspace->workspace_type && $row['workspace_id'] === $workspace->workspace_id && $row['agent_slug'] === $args['agent_slug'] );
		return array_slice( $rows, $args['offset'], $args['limit'] );
	}
	public function get_recent_pending_session( WP_Agent_Workspace_Scope $workspace, int $user_id, int $seconds = 600, string $context = 'chat', ?int $token_id = null ): ?array { return null; }
	public function get_recent_pending_session_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, int $seconds = 600, string $context = 'chat', ?int $token_id = null ): ?array { return null; }
	public function delete_session( string $session_id ): bool { return false; }
	public function update_title( string $session_id, string $title ): bool { return false; }
};
add_filter( 'wp_agent_conversation_store', static fn() => $store );

$request = static fn( string $method, array $params, string $agent = 'support-agent' ): WP_REST_Request => new WP_REST_Request(
	array( 'agent_id' => $agent ),
	array( 'jsonrpc' => '2.0', 'id' => 'request-1', 'method' => $method, 'params' => $params )
);
$GLOBALS['__agents_api_smoke_abilities']['agents/chat'] = new class() {
	public function execute( array $input ) {
		return AgentsAPI\AI\Connectors\agents_chat_dispatch( $input );
	}
};
$claim = '';
register_chat_handler(
	static function ( array $input ) use ( &$claim ): array {
		$claim = $input['_agents_run_claim_token'];
		return 'Wait for a remote reply' === $input['message']
			? array( 'reply' => '', 'completed' => false, 'status' => 'pending' )
			: array( 'reply' => 'sync reply' );
	}
);

$send = agents_chat_jsonrpc_dispatch( $request( 'message/send', $params ) )->data;
agents_api_smoke_assert_equals( array( 'sess-9', '7', 'sync reply' ), array( $send['result']['contextId'] ?? null, $store->get_session( 'sess-9' )['owner_key'] ?? null, $send['result']['status']['message']['parts'][0]['text'] ?? null ), 'new contextId creates a session owned by the caller', $failures, $passes );

$GLOBALS['__agents_api_smoke_current_user_id'] = 8;
$foreign = agents_chat_jsonrpc_dispatch( $request( 'message/send', array_replace( $params, array( 'id' => 'foreign-run' ) ) ) )->data;
agents_api_smoke_assert_equals( array( -32602, null ), array( $foreign['error']['code'] ?? null, WP_Agent_Chat_Run_Control::get_run( 'foreign-run', null, array( 'type' => 'user', 'key' => '8' ) ) ), 'foreign context is refused before execution', $failures, $passes );
$GLOBALS['__agents_api_smoke_current_user_id'] = 7;

$workspace = AgentsAPI\AI\Connectors\agents_a2a_site_workspace();
$owner     = array( 'type' => 'user', 'key' => '7' );
$store->create_named_session( 'latest', $workspace, $owner, 'support-agent', array( 'updated_at' => '2026-01-02 12:00:00', 'platform' => 'studio' ) );
$store->create_named_session( 'wrong-agent', $workspace, $owner, 'other-agent' );
$store->create_named_session( 'other-user', $workspace, array( 'type' => 'user', 'key' => '8' ), 'support-agent' );
$store->update_session( 'latest', array(
	array( 'role' => 'user', 'content' => 'Earlier question' ),
	array( 'role' => 'tool', 'content' => 'Internal result' ),
	array( 'role' => 'user', 'content' => 'Latest question', 'metadata' => array( 'author_display_name' => 'Reader' ), 'created_at' => '2026-01-02 13:00:00+01:00' ),
	array( 'role' => 'assistant', 'content' => 'Latest answer', 'id' => 'm-4' ),
) );
$list = static fn( array $params ): array => agents_chat_jsonrpc_dispatch( $request( 'ListTasks', $params ) )->data;
$first = $list( array( 'pageSize' => 1 ) )['result'];
$next  = $list( array( 'pageSize' => 1, 'pageToken' => $first['nextPageToken'] ) )['result'];
agents_api_smoke_assert_equals( array( array( 'latest' ), array( 'sess-9' ), 2, 2, 1, '' ), array( array_column( $first['tasks'], 'id' ), array_column( $next['tasks'], 'id' ), $first['totalSize'], $next['totalSize'], $first['pageSize'], $next['nextPageToken'] ), 'ListTasks pages through the caller’s sessions newest first', $failures, $passes );
agents_api_smoke_assert_equals( false, isset( $first['tasks'][0]['history'] ), 'ListTasks omits history by default', $failures, $passes );
foreach ( array( '2026-01-02T12:00:00Z' => array( 'latest' ), '2026-01-02T13:00:00+01:00' => array( 'latest' ), '2026-01-02T12:00:01Z' => array(), '2026-01-01T00:00:00Z' => array( 'latest', 'sess-9' ) ) as $after => $expected ) {
	$since = $list( array( 'statusTimestampAfter' => $after ) )['result'];
	agents_api_smoke_assert_equals( array( $expected, count( $expected ) ), array( array_column( $since['tasks'], 'id' ), $since['totalSize'] ), 'ListTasks statusTimestampAfter is inclusive and timezone-aware: ' . $after, $failures, $passes );
}
$filtered = $list( array( 'contextId' => 'latest', 'historyLength' => 3 ) )['result'];
$task     = $filtered['tasks'][0];
agents_api_smoke_assert_equals( array( 1, 'latest', 'completed', '2026-01-02T12:00:00+00:00', array( 'title' => null, 'source' => 'studio', 'messageCount' => 4, 'activeAgents' => array(), 'nextAgents' => array(), 'waitingAgents' => array(), 'activity' => array() ) ), array( $filtered['totalSize'], $task['contextId'], $task['status']['state'], $task['status']['timestamp'], $task['metadata'] ), 'ListTasks filters and projects the session summary', $failures, $passes );
agents_api_smoke_assert_equals( array( array( 'agent', 'user', 'agent' ), array( '1', '2', 'm-4' ), 'Latest question', array( 'author' => 'Reader', 'createdAt' => '2026-01-02T12:00:00+00:00' ) ), array( array_column( $task['history'], 'role' ), array_column( $task['history'], 'messageId' ), $task['history'][1]['parts'][0]['text'], (array) $task['history'][1]['metadata'] ), 'ListTasks returns the transcript tail with A2A roles and message metadata', $failures, $passes );
agents_api_smoke_assert_equals( array( 'agent' => 'support-agent' ), (array) $task['history'][2]['metadata'], 'ListTasks names the agent that wrote each agent message', $failures, $passes );
$joined = $list( array( 'contextId' => 'wrong-agent', 'historyLength' => 1 ) )['result'];
$turn   = agents_a2a_prepare_turn( agents_chat_jsonrpc_input_from_params( array_replace( $params, array( 'id' => 'join-run', 'message' => array_replace( $params['message'], array( 'contextId' => 'wrong-agent' ) ) ) ), 'support-agent' ) );
agents_api_smoke_assert_equals( array( 1, 'wrong-agent' ), array( $joined['totalSize'], is_array( $turn ) ? $turn['session_id'] : null ), 'another agent can read and continue a context its owner started with a different agent', $failures, $passes );
foreach ( array( 'other-user', 'missing' ) as $hidden_context ) {
	agents_api_smoke_assert_equals( array( 'tasks' => array(), 'nextPageToken' => '', 'pageSize' => 50, 'totalSize' => 0 ), $list( array( 'contextId' => $hidden_context, 'historyLength' => 1 ) )['result'], 'ListTasks hides out-of-scope or nonexistent contexts: ' . $hidden_context, $failures, $passes );
}
do_action( 'wp_abilities_api_init' );
$list_tasks_ability = wp_get_ability( 'agents/list-tasks' );
agents_api_smoke_assert_equals( array( true, true ), array( $list_tasks_ability['meta']['show_in_rest'] ?? null, $list_tasks_ability['meta']['annotations']['readonly'] ?? null ), 'ListTasks ability is exposed as read-only REST', $failures, $passes );

foreach ( array( array( 'pageSize' => 0 ), array( 'historyLength' => -1 ), array( 'contextId' => null ), array( 'pageToken' => 'invalid' ), array( 'statusTimestampAfter' => 'yesterday' ), array( 'statusTimestampAfter' => 1767312000 ) ) as $invalid_params ) {
	$rpc_error     = $list( $invalid_params )['error'] ?? array();
	$ability_error = $list_tasks_ability['execute_callback']( array( 'agent' => 'support-agent' ) + $invalid_params );
	agents_api_smoke_assert_equals( -32602, $rpc_error['code'] ?? null, 'ListTasks rejects invalid ' . array_key_first( $invalid_params ), $failures, $passes );
	agents_api_smoke_assert_equals( $rpc_error['message'] ?? null, is_wp_error( $ability_error ) ? $ability_error->get_error_message() : '', 'ListTasks ability applies the same validation for ' . array_key_first( $invalid_params ), $failures, $passes );
}

add_filter( 'agents_chat_jsonrpc_permission', static fn( bool $allowed, string $agent, WP_REST_Request $request ): bool => $allowed && 'denied' !== $request->get_param( 'client_id' ), 10, 3 );
$denied = $list_tasks_ability['permission_callback']( array( 'agent' => 'support-agent', 'client_id' => 'denied' ) );
agents_api_smoke_assert_equals( 'agents_chat_jsonrpc_forbidden', is_wp_error( $denied ) ? $denied->get_error_code() : null, 'ListTasks ability honors the JSON-RPC permission filter', $failures, $passes );

if ( extension_loaded( 'pdo_sqlite' ) ) {
	$GLOBALS['wpdb'] = new wpdb();
	( new WP_Agent_Table_Conversation_Store() )->install_schema();
	$channels = new WP_Agent_Channel_Store();
	$channels->install_schema();
	add_filter( 'agents_api_enable_default_conversation_store', static fn() => 'table' );
	add_filter( 'agents_api_identity_links', static fn( array $links, int $user_id ): array => 7 === $user_id ? array( array( 'connector' => 'discord', 'external_user_id' => 'member-7' ) ) : $links, 10, 2 );
	$server  = $channels->upsert_channel( 'discord', '9001', 'Community', 'channel', null, array( 'private' => 'server metadata' ) );
	$channel = $channels->upsert_channel( 'discord', '9002', '', 'channel', $server['id'], array( 'private' => 'channel metadata' ) );
	$channels->record_participant( $channel['id'], 'member-7' );
	$channel_owner = array( 'type' => 'channel', 'key' => (string) $channel['id'] );
	$store->create_named_session( 'discord-thread', $workspace, $channel_owner, 'support-agent' );
	$store->create_named_session( 'another-discord-thread', $workspace, $channel_owner, 'support-agent' );

	$expected_channel = array(
		'id'         => (string) $channel['id'],
		'connector'  => 'discord',
		'externalId' => '9002',
		'name'       => null,
		'kind'       => 'channel',
		'parent'     => array(
			'id'         => (string) $server['id'],
			'connector'  => 'discord',
			'externalId' => '9001',
			'name'       => 'Community',
		),
	);
	$GLOBALS['wpdb']->reads = array();
	$tasks = array_column( $list( array() )['result']['tasks'], null, 'id' );
	agents_api_smoke_assert_equals( $expected_channel, $tasks['discord-thread']['metadata']['channel'] ?? null, 'ListTasks projects only display fields for the channel and its parent', $failures, $passes );
	agents_api_smoke_assert_equals( $expected_channel, $tasks['another-discord-thread']['metadata']['channel'] ?? null, 'ListTasks projects the same channel for another thread', $failures, $passes );
	$parent_reads = array_filter( $GLOBALS['wpdb']->reads, static fn( string $sql ): bool => str_contains( $sql, 'WHERE c.id IN (' . $server['id'] . ')' ) );
	agents_api_smoke_assert_equals( 1, count( $parent_reads ), 'ListTasks resolves a shared parent only once per request', $failures, $passes );
	agents_api_smoke_assert_equals( array( 'title' => null, 'source' => 'studio', 'messageCount' => 4, 'activeAgents' => array(), 'nextAgents' => array(), 'waitingAgents' => array(), 'activity' => array() ), $tasks['latest']['metadata'] ?? null, 'ListTasks projects working state for user-owned tasks', $failures, $passes );
	$thread = $list( array( 'contextId' => 'discord-thread' ) )['result']['tasks'][0] ?? null;
	agents_api_smoke_assert_equals( $expected_channel, $thread['metadata']['channel'] ?? null, 'ListTasks projects channel metadata when filtering by context ID', $failures, $passes );

	$list_params = array( 'pageSize' => 4, 'historyLength' => 2 );
	foreach ( array( 7 => 4, 9 => 0 ) as $user_id => $expected_total ) {
		$GLOBALS['__agents_api_smoke_current_user_id'] = $user_id;
		// WordPress 7.0 passes GET query values to the ability as strings.
		$ability_input = array( 'agent' => 'support-agent' ) + array_map( 'strval', $list_params );
		$rpc_request   = $request( 'ListTasks', $list_params );
		agents_api_smoke_assert_equals( true, AgentsAPI\AI\Connectors\agents_chat_jsonrpc_permission( $rpc_request ), 'ListTasks route permits user ' . $user_id, $failures, $passes );
		agents_api_smoke_assert_equals( true, $list_tasks_ability['permission_callback']( $ability_input ), 'ListTasks ability permits user ' . $user_id, $failures, $passes );
		$rpc_result     = agents_chat_jsonrpc_dispatch( $rpc_request )->data['result'];
		$ability_result = $list_tasks_ability['execute_callback']( $ability_input );
		agents_api_smoke_assert_equals( wp_json_encode( $rpc_result ), wp_json_encode( $ability_result ), 'ListTasks ability matches the route result for user ' . $user_id, $failures, $passes );
		$ability_tasks = array_column( $ability_result['tasks'], null, 'id' );
		agents_api_smoke_assert_equals( $expected_total, count( $ability_tasks ), 'ListTasks ability returns only readable tasks for user ' . $user_id, $failures, $passes );
		agents_api_smoke_assert_equals( 7 === $user_id ? $expected_channel : null, $ability_tasks['discord-thread']['metadata']['channel'] ?? null, 'ListTasks ability returns channel metadata only to the participant', $failures, $passes );
	}
	$GLOBALS['__agents_api_smoke_current_user_id'] = 7;
} else {
	echo "  SKIP ListTasks channel metadata and ability parity: pdo_sqlite is not available.\n";
}

$send_queued = $request( 'SendStreamingMessage', array( 'message' => array( 'role' => 'ROLE_USER', 'messageId' => 'queued-message', 'contextId' => 'sess-9', 'parts' => array( array( 'text' => 'Wait for a remote reply' ) ) ) ) );
$send_queued->set_header( 'A2A-Version', '1.0' );
$holder = proc_open( array( PHP_BINARY, __FILE__, $waiting_temp ), array( 1 => array( 'pipe', 'w' ) ), $pipes );
if ( ! is_resource( $holder ) ) {
	throw new RuntimeException( 'Could not start waiting-slot holder.' );
}
add_filter( 'agents_a2a_stream_timeout_seconds', static fn() => 3 );
try {
	stream_set_timeout( $pipes[1], 5 );
	if ( "slots held\n" !== fgets( $pipes[1] ) ) {
		throw new RuntimeException( 'Waiting-slot holder did not acquire both slots.' );
	}
	$frames = array();
	$write  = static function ( array $frame ) use ( &$frames ): void {
		$frames[] = $frame['result']['task'] ?? $frame['result'] ?? $frame;
	};
	$start = microtime( true );
	agents_chat_jsonrpc_handle( $send_queued, $write );
	$queued_id   = $frames[0]['id'] ?? '';
	$queued_task = static fn(): array => agents_chat_jsonrpc_dispatch( $request( 'tasks/get', array( 'id' => $queued_id ) ) )->data['result'] ?? array();
	$before      = $queued_task();
	$subscribe   = $request( 'SubscribeToTask', array( 'id' => $queued_id ) );
	$subscribe->set_header( 'A2A-Version', '1.0' );
	agents_chat_jsonrpc_handle( $subscribe, $write );
	agents_api_smoke_assert_equals( array( array( $queued_id, $queued_id ), 'working', true, $before ), array( array_map( static fn( array $frame ) => $frame['id'] ?? null, $frames ), $before['status']['state'] ?? null, microtime( true ) - $start < 1.5, $queued_task() ), 'at capacity send and subscribe return promptly with just the task and do not change its state', $failures, $passes );
} finally {
	proc_terminate( $holder, 9 );
	fclose( $pipes[1] );
	proc_close( $holder );
}

$frames = array();
agents_chat_jsonrpc_handle(
	$subscribe,
	static function ( array $frame ) use ( &$frames, $queued_id, $claim ): void {
		$frames[] = $frame['result'] ?? $frame;
		// Simulate the off-request runtime appending after the first poll.
		if ( 2 === count( $frames ) ) {
			WP_Agent_Chat_Run_Control::append_run_messages( $queued_id, $claim, array( array( 'role' => 'user', 'content' => 'Wait for a remote reply' ), array( 'role' => 'assistant', 'content' => 'later reply' ) ) );
		}
		if ( 'later reply' === ( $frame['result']['statusUpdate']['status']['message']['parts'][0]['text'] ?? null ) ) {
			WP_Agent_Chat_Run_Control::set_run_status( $queued_id, $claim, 'completed' );
		}
	}
);
$last = end( $frames );
agents_api_smoke_assert_equals( array( 'TASK_STATE_WORKING', 'later reply', 'later reply', 'TASK_STATE_COMPLETED' ), array( $frames[1]['statusUpdate']['status']['state'] ?? null, $frames[2]['statusUpdate']['status']['message']['parts'][0]['text'] ?? null, $frames[3]['artifactUpdate']['artifact']['parts'][0]['text'] ?? null, $last['statusUpdate']['status']['state'] ?? null ), 'after the slot holder is killed, the stream follows the queued run to completion', $failures, $passes );
$get = $queued_task();
agents_api_smoke_assert_equals( array( 'completed', array( 'later reply' ) ), array( $get['status']['state'] ?? null, array_map( static fn( array $message ): string => $message['parts'][0]['text'], $get['history'] ?? array() ) ), 'tasks/get recovers only this run’s reply', $failures, $passes );
$wrong_agent = agents_chat_jsonrpc_dispatch( $request( 'tasks/get', array( 'id' => $queued_id ), 'other-agent' ) )->data;
agents_api_smoke_assert_equals( -32001, $wrong_agent['error']['code'] ?? null, 'tasks/get is bound to the agent endpoint', $failures, $passes );
$GLOBALS['__agents_api_smoke_current_user_id'] = 8;
$foreign_task = agents_chat_jsonrpc_dispatch( $request( 'tasks/get', array( 'id' => $queued_id ) ) )->data;
agents_api_smoke_assert_equals( -32001, $foreign_task['error']['code'] ?? null, 'tasks/get does not expose another principal’s run', $failures, $passes );
$GLOBALS['__agents_api_smoke_current_user_id'] = 7;

register_chat_stream_handler(
	static function ( array $input, callable $emit ): array {
		$emit( array( 'type' => 'content', 'text' => 'Hel' ) );
		$emit( array( 'type' => 'content', 'text' => 'lo' ) );
		return array( 'reply' => 'Hello' );
	}
);
$stream_input = agents_a2a_prepare_turn( agents_chat_jsonrpc_input_from_params( array_replace( $params, array( 'id' => 'stream-run' ) ), 'support-agent' ) );
ob_start();
agents_chat_jsonrpc_stream_turn( 'stream-request', $stream_input, 'AgentsAPI\\AI\\agents_api_emit_sse_json_frame' );
$wire = trim( ob_get_clean() );
$frames = array_map(
	static fn( string $line ): array => str_starts_with( $line, 'data: ' ) ? json_decode( substr( $line, 6 ), true, 512, JSON_THROW_ON_ERROR ) : array(),
	explode( "\n\n", $wire )
);
$results = array_column( $frames, 'result' );
agents_api_smoke_assert_equals(
	array( array( 'task', 'artifact-update', 'artifact-update', 'status-update' ), array( 'stream-request', 'stream-request', 'stream-request', 'stream-request' ), 'Hel', false, 'lo', true, true, 'completed', true ),
	array( array_column( $results, 'kind' ), array_column( $frames, 'id' ), $results[1]['artifact']['parts'][0]['text'] ?? null, $results[1]['append'] ?? null, $results[2]['artifact']['parts'][0]['text'] ?? null, $results[2]['append'] ?? null, $results[2]['lastChunk'] ?? null, $results[3]['status']['state'] ?? null, $results[3]['final'] ?? null ),
	'stream emits spec results with a final status',
	$failures,
	$passes
);

$no_provider  = static fn() => static fn() => new WP_Error( 'no_provider', 'No AI provider is set up.' );
$failed_input = agents_a2a_prepare_turn( agents_chat_jsonrpc_input_from_params( array_replace( $params, array( 'id' => 'failed-run' ) ), 'support-agent' ) );
$frames       = array();
add_filter( 'wp_agent_chat_stream_handler', $no_provider, 99 );
agents_chat_jsonrpc_stream_turn(
	'failed-request',
	$failed_input,
	static function ( array $frame ) use ( &$frames ): void {
		$frames[] = $frame['result'] ?? $frame;
	}
);
remove_filter( 'wp_agent_chat_stream_handler', $no_provider, 99 );
$reason = static fn( array $task ): array => array( $task['status']['state'] ?? null, $task['status']['message']['parts'][0]['text'] ?? null );
$get    = agents_chat_jsonrpc_dispatch( $request( 'tasks/get', array( 'id' => 'failed-run' ) ) )->data['result'] ?? array();
agents_api_smoke_assert_equals( array_fill( 0, 2, array( 'failed', 'No AI provider is set up.' ) ), array( $reason( end( $frames ) ), $reason( $get ) ), 'a failed run says why, in the stream and when read later', $failures, $passes );

// --- A2A 1.0 binding (A2A-Version: 1.0) ---------------------------------------
// One table of client calls; later rows read ids produced by earlier rows.
$a2a = new ArrayObject( array( 'task' => '', 'ctx' => '' ) );
$v1_call = static function ( string $method, array $params, ?string $version ): array {
	$v1_request = new WP_REST_Request( array( 'agent_id' => 'support-agent' ), array( 'jsonrpc' => '2.0', 'id' => 'v1-' . $method, 'method' => $method, 'params' => $params ) );
	if ( null !== $version ) {
		$v1_request->set_header( 'A2A-Version', $version );
	}
	$frames   = array();
	$response = agents_chat_jsonrpc_handle(
		$v1_request,
		static function ( array $frame ) use ( &$frames ): void {
			$frames[] = $frame;
		}
	);
	return null === $response ? array( 'frames' => $frames ) : (array) $response->data;
};
$v1_message = static fn( string $text, array $extra = array() ): array => array(
	'message' => array(
		'role'      => 'ROLE_USER',
		'messageId' => 'msg-' . md5( $text . wp_json_encode( $extra ) ),
		'parts'     => array( array( 'text' => $text ) ),
	) + $extra,
);
// The producer uses the same claim-bound abilities as an external runtime.
$run_ability = static function ( string $name, array $input ) {
	$ability = wp_get_ability( 'agents/' . $name );
	return $ability['permission_callback']( $input ) ? $ability['execute_callback']( $input ) : new WP_Error( 'forbidden', 'Ability permission denied.' );
};
$question_cases = array(
	'question' => array( $owner, array( 'choices' => array( array( 'label' => 'Yes', 'description' => 'Go ahead' ) ), 'multiple' => true, 'allow_text' => true ), 'answered', true,
		array( 'text' => 'Choose', 'choices' => array( array( 'label' => 'Yes', 'description' => 'Go ahead' ) ), 'multiple' => true, 'allow_text' => true, 'max_files' => 0 ) ),
	'actions' => array( $channel_owner ?? $owner, array( 'choices' => array( array( 'label' => 'Yes' ) ) ), 'answered', false,
		array( 'text' => 'Choose', 'choices' => array( array( 'label' => 'Yes' ) ), 'multiple' => false, 'allow_text' => false, 'max_files' => 0 ) ),
	'files' => array( $channel_owner ?? $owner, array( 'max_files' => 2 ), 'cancelled', false,
		array( 'text' => 'Choose', 'choices' => array(), 'multiple' => false, 'allow_text' => false, 'max_files' => 2 ) ),
	'ended' => array( $owner, array( 'choices' => array( array( 'label' => 'Yes' ) ) ), 'cancelled', false,
		array( 'text' => 'Choose', 'choices' => array( array( 'label' => 'Yes' ) ), 'multiple' => false, 'allow_text' => false, 'max_files' => 0 ) ),
	'expired' => array( $owner, array( 'choices' => array( array( 'label' => 'Yes' ) ) ), 'cancelled', false,
		array( 'text' => 'Choose', 'choices' => array( array( 'label' => 'Yes' ) ), 'multiple' => false, 'allow_text' => false, 'max_files' => 0 ) ),
	'invalid' => array( $owner, array( 'choices' => array( array( 'label' => false ) ) ), null, false, null ),
);
foreach ( $question_cases as $case => [ $question_owner, $request, $closed, $via_ability, $expected ] ) {
	$session_id = 'interactive-' . $case;
	$run_id     = 'question-' . $case;
	$parent = 'channel' === $question_owner['type'] ? 'discord-thread' : null;
	$store->create_named_session( $session_id, $workspace, $question_owner, 'support-agent', parent_session_id: $parent );
	$run = $run_ability( 'start-chat-run', array( 'agent' => 'support-agent', 'session_id' => $session_id, 'run_id' => $run_id ) );
	$claim = array( 'run_id' => $run_id, 'claim_token' => $run['claim_token'] );
	$append = $run_ability( 'append-chat-run-messages', $claim + array( 'messages' => array( array(
		'role' => 'assistant', 'type' => 'input_required', 'version' => 1, 'payload' => array( 'input_required' => $request ), 'content' => 'Choose',
	) ) ) );
	$id = $append['messages'][0]['id'];
	$get = static fn(): array => $v1_call( 'GetTask', array( 'id' => $run_id ), '1.0' )['result'] ?? array();
	$read = static fn(): array => $run_ability( 'get-conversation-session', array( 'session_id' => $session_id, 'limit' => 1 ) )['session']['messages'][0] ?? array();
	$question_of = static fn( array $message ): ?array => ( (array) ( $message['metadata'] ?? array() ) )['input_required'] ?? null;
	$open = null === $expected ? null : $expected + array( 'state' => 'open' );
	$task = $get();
	if ( 'channel' === $question_owner['type'] ) {
		$GLOBALS['__agents_api_smoke_current_user_id'] = 8;
		$unreadable = $v1_call( 'SendMessage', $v1_message( 'No access', array( 'taskId' => $run_id ) ), '1.0' );
		$GLOBALS['__agents_api_smoke_current_user_id'] = 7;
		agents_api_smoke_assert_equals( -32001, $unreadable['error']['code'] ?? null, $case . ': a nonmember cannot answer', $failures, $passes );
	}
	agents_api_smoke_assert_equals( array( null === $open ? 'TASK_STATE_WORKING' : 'TASK_STATE_INPUT_REQUIRED', $open, $open ), array( $task['status']['state'] ?? null, $question_of( $task['history'][0] ?? array() ), $question_of( $read() ) ), $case . ': task and session share the normalized question', $failures, $passes );
	if ( null === $open ) {
		agents_api_smoke_assert_equals( 'text', $read()['type'], 'invalid input_required falls back to plain text', $failures, $passes );
		continue;
	}
	$list_question = $v1_call( 'ListTasks', array( 'contextId' => $session_id, 'status' => 'TASK_STATE_INPUT_REQUIRED' ), '1.0' );
	$stream = $v1_call( 'SubscribeToTask', array( 'id' => $run_id ), '1.0' );
	agents_api_smoke_assert_equals( array( $run_id, 'TASK_STATE_INPUT_REQUIRED', $open ), array( $list_question['result']['tasks'][0]['id'] ?? null, $stream['frames'][1]['result']['statusUpdate']['status']['state'] ?? null, $question_of( $stream['frames'][1]['result']['statusUpdate']['status']['message'] ?? array() ) ), $case . ': status filter and stream see input-required', $failures, $passes );
	$send_answer = static fn( string $text ): array => $v1_call( 'SendMessage', $v1_message( $text, array( 'taskId' => $run_id ) ), '1.0' );
	if ( 'answered' === $closed ) {
		$denied_answer = static fn(): bool => false;
		add_filter( 'agents_chat_run_enqueue_permission', $denied_answer );
		agents_api_smoke_assert_equals( true, isset( $send_answer( 'Denied' )['error'] ), $case . ': A2A honors queue permission', $failures, $passes );
		remove_filter( 'agents_chat_run_enqueue_permission', $denied_answer );
		agents_api_smoke_assert_equals( true, isset( $send_answer( str_repeat( 'x', WP_Agent_Chat_Run_Control::MAX_QUEUED_ITEM_BYTES ) )['error'] ), $case . ': A2A honors queue size limits', $failures, $passes );
		// Let a second submission win after the first already read the open question.
		$queued = null;
		$race = static function ( bool $allowed ) use ( &$race, &$queued, $via_ability, $run_ability, $session_id, $run_id, $send_answer, $question_owner ): bool {
			remove_filter( 'agents_chat_run_enqueue_permission', $race );
			$queued = $via_ability
				? $run_ability( 'queue-chat-message', array( 'agent' => 'support-agent', 'session_id' => $session_id, 'run_id' => $run_id, 'message' => 'Yes', 'session_owner' => $question_owner ) )
				: $send_answer( 'Yes' )['result']['task'] ?? array();
			return $allowed;
		};
		add_filter( 'agents_chat_run_enqueue_permission', $race );
		$woken = array();
		$wake  = static function ( array $event ) use ( &$woken ): void {
			$woken[] = array( $event['run_id'], $event['session_id'], $event['agent_slug'], '' !== $event['queued_message_id'] );
		};
		add_action( 'agents_chat_run_input_queued', $wake );
		$loser = $send_answer( 'Lost the race' );
		remove_filter( 'agents_chat_run_enqueue_permission', $race );
		agents_api_smoke_assert_equals( array( $run_id, -32004 ), array( $queued['id'] ?? $queued['run_id'] ?? null, $loser['error']['code'] ?? null ), $case . ': overlapping submissions queue only one answer on the original task', $failures, $passes );
		agents_api_smoke_assert_equals( -32004, $send_answer( 'Duplicate before claim' )['error']['code'] ?? null, $case . ': second answer before claim is refused', $failures, $passes );
		remove_filter( 'agents_chat_run_input_queued', $wake );
		agents_api_smoke_assert_equals( array( array( $run_id, $session_id, 'support-agent', true ) ), $woken, $case . ': only the queued answer announces input for the run', $failures, $passes );
		$claimed = $run_ability( 'claim-chat-run-input', $claim );
		$answer = $get()['history'][1] ?? array();
		agents_api_smoke_assert_equals( array( array( 'Yes' ), 0, 'Yes', '7', $id ), array( array_column( $claimed['messages'], 'message' ), $run_ability( 'claim-chat-run-input', $claim )['count'] ?? null, $answer['parts'][0]['text'] ?? null, $answer['metadata']->author_id ?? null, $answer['metadata']->answer_to ?? null ), $case . ': exactly one answer is claimed and saved with its author', $failures, $passes );
	} elseif ( 'ended' === $case ) {
		$run_ability( 'set-chat-run-status', $claim + array( 'status' => 'completed' ) );
	} elseif ( 'expired' === $case ) {
		$state = WP_Agent_Run_Control::state( 'agents_api_chat_run_control' );
		$state['runs'][ $run_id ]['_lease_until'] = time() - 1;
		WP_Agent_Run_Control::save_state( 'agents_api_chat_run_control', $state );
	} else {
		$run_ability( 'append-chat-run-events', $claim + array( 'events' => array( array( 'type' => 'question_cancelled', 'metadata' => array( 'message_id' => $id ) ) ) ) );
	}
	$rejected = $send_answer( 'Too late' );
	$closed_question = $expected + array( 'state' => $closed );
	agents_api_smoke_assert_equals( array( -32004, $closed_question, $closed_question ), array( $rejected['error']['code'] ?? null, $question_of( $get()['history'][0] ?? array() ), $question_of( $read() ) ), $case . ': a closed question cannot reopen or start a new turn', $failures, $passes );
}

$v1_has_kind = static function ( mixed $value ) use ( &$v1_has_kind ): bool {
	if ( ! is_array( $value ) ) {
		return false;
	}
	foreach ( $value as $key => $item ) {
		if ( 'kind' === $key || $v1_has_kind( $item ) ) {
			return true;
		}
	}
	return false;
};
$v1_cases = array(
	array(
		'label'  => 'SendStreamingMessage without contextId streams task, artifactUpdate chunks, then a completed statusUpdate in a generated context',
		'method' => 'SendStreamingMessage',
		'params' => static fn(): array => $v1_message( 'Hello' ),
		'check'  => static function ( array $response ) use ( $a2a, $v1_has_kind ): array {
			$results     = array_column( $response['frames'] ?? array(), 'result' );
			$task        = $results[0]['task'] ?? array();
			$a2a['task'] = $task['id'] ?? '';
			$a2a['ctx']  = $task['contextId'] ?? '';
			$last        = end( $results );
			return array(
				array_map( 'array_keys', $results ),
				'TASK_STATE_WORKING' === ( $task['status']['state'] ?? null ),
				array( array( 'text' => 'Hel' ) ) === ( $results[1]['artifactUpdate']['artifact']['parts'] ?? null ),
				array( true, true ) === array( $results[2]['artifactUpdate']['append'] ?? null, $results[2]['artifactUpdate']['lastChunk'] ?? null ),
				'TASK_STATE_COMPLETED' === ( $last['statusUpdate']['status']['state'] ?? null ),
				str_ends_with( (string) ( $last['statusUpdate']['status']['timestamp'] ?? '' ), 'Z' ),
				array_key_exists( 'final', $last['statusUpdate'] ?? array() ),
				$v1_has_kind( $results ),
				str_starts_with( $a2a['ctx'], 'ctx_' ),
				array( $a2a['ctx'] ) === array_values( array_unique( array( $a2a['ctx'], $results[1]['artifactUpdate']['contextId'] ?? '', $last['statusUpdate']['contextId'] ?? '' ) ) ),
			);
		},
		'expect' => array( array( array( 'task' ), array( 'artifactUpdate' ), array( 'artifactUpdate' ), array( 'statusUpdate' ) ), true, true, true, true, true, false, false, true, true ),
	),
	array(
		'label'  => 'GetTask recovers the streamed turn with its agent reply',
		'method' => 'GetTask',
		'params' => static fn(): array => array( 'id' => $a2a['task'] ),
		'check'  => static fn( array $response ): array => array(
			$response['result']['id'] ?? null,
			$response['result']['contextId'] ?? null,
			$response['result']['status']['state'] ?? null,
			$response['result']['artifacts'] ?? null,
			isset( $response['result']['status']['message'] ),
			$v1_has_kind( $response['result'] ?? array() ),
		),
		'expect' => static fn(): array => array( $a2a['task'], $a2a['ctx'], 'TASK_STATE_COMPLETED', array( array( 'artifactId' => $a2a['task'] . '-reply', 'parts' => array( array( 'text' => 'Hello' ) ) ) ), false, false ),
	),
	array(
		'label'  => 'SendMessage continues the same context as a new task',
		'method' => 'SendMessage',
		'params' => static fn(): array => $v1_message( 'Second turn', array( 'contextId' => $a2a['ctx'] ) ),
		'check'  => static fn( array $response ): array => array(
			array_keys( $response['result'] ?? array() ),
			$response['result']['task']['contextId'] ?? null,
			$a2a['task'] !== ( $response['result']['task']['id'] ?? $a2a['task'] ),
			$response['result']['task']['status']['state'] ?? null,
			$response['result']['task']['artifacts'][0]['parts'] ?? null,
		),
		'expect' => static fn(): array => array( array( 'task' ), $a2a['ctx'], true, 'TASK_STATE_COMPLETED', array( array( 'text' => 'sync reply' ) ) ),
	),
	array(
		'label'  => 'ListTasks lists each turn in the context under the id GetTask reads',
		'method' => 'ListTasks',
		'params' => static fn(): array => array( 'contextId' => $a2a['ctx'], 'status' => 'TASK_STATE_COMPLETED' ),
		'check'  => static fn( array $response ): array => array(
			count( $response['result']['tasks'] ?? array() ),
			in_array( $a2a['task'], array_column( $response['result']['tasks'] ?? array(), 'id' ), true ),
			$response['result']['tasks'][0]['status']['state'] ?? null,
			array_key_exists( 'artifacts', $response['result']['tasks'][0] ?? array() ),
			$v1_has_kind( $response['result'] ?? array() ),
		),
		'expect' => array( 2, true, 'TASK_STATE_COMPLETED', false, false ),
	),
	array(
		'label'  => 'ListTasks includes history and artifacts on request',
		'method' => 'ListTasks',
		'params' => static fn(): array => array( 'contextId' => $a2a['ctx'], 'historyLength' => 2, 'includeArtifacts' => true, 'pageSize' => 1 ),
		'check'  => static fn( array $response ): array => array(
			array_column( $response['result']['tasks'][0]['history'] ?? array(), 'role' ),
			count( $response['result']['tasks'][0]['artifacts'] ?? array() ),
			$response['result']['nextPageToken'] ?? null,
			$v1_has_kind( $response['result'] ?? array() ),
		),
		'expect' => array( array( 'ROLE_AGENT' ), 1, 'offset:1', false ),
	),
	array(
		'label'  => 'ListTasks status filter excludes other states',
		'method' => 'ListTasks',
		'params' => static fn(): array => array( 'contextId' => $a2a['ctx'], 'status' => 'TASK_STATE_WORKING' ),
		'check'  => static fn( array $response ): array => array( $response['result']['totalSize'] ?? null ),
		'expect' => array( 0 ),
	),
	array(
		'label'  => 'CancelTask refuses a completed task',
		'method' => 'CancelTask',
		'params' => static fn(): array => array( 'id' => $a2a['task'] ),
		'check'  => static fn( array $response ): array => array( $response['error']['code'] ?? null ),
		'expect' => array( -32002 ),
	),
	array(
		'label'  => 'SubscribeToTask refuses a terminal task',
		'method' => 'SubscribeToTask',
		'params' => static fn(): array => array( 'id' => $a2a['task'] ),
		'check'  => static fn( array $response ): array => array( $response['error']['code'] ?? null ),
		'expect' => array( -32004 ),
	),
	array(
		'label'  => 'GetTask reports TaskNotFoundError for an unknown task',
		'method' => 'GetTask',
		'params' => static fn(): array => array( 'id' => 'run_missing' ),
		'check'  => static fn( array $response ): array => array( $response['error']['code'] ?? null ),
		'expect' => array( -32001 ),
	),
	array(
		'label'  => 'SendMessage refuses a message.taskId that references a terminal task',
		'method' => 'SendMessage',
		'params' => static fn(): array => $v1_message( 'Refine', array( 'taskId' => $a2a['task'] ) ),
		'check'  => static fn( array $response ): array => array( $response['error']['code'] ?? null ),
		'expect' => array( -32004 ),
	),
	array(
		'label'   => 'A2A-Version 9.9 gets VersionNotSupportedError',
		'method'  => 'SendMessage',
		'version' => '9.9',
		'params'  => static fn(): array => $v1_message( 'Hello' ),
		'check'   => static fn( array $response ): array => array( $response['error']['code'] ?? null, $response['error']['data'][0]['reason'] ?? null ),
		'expect'  => array( -32009, 'VERSION_NOT_SUPPORTED' ),
	),
	array(
		'label'   => 'A2A-Version 0.3, which the card advertises, selects the 0.3 methods',
		'method'  => 'message/send',
		'version' => '0.3',
		'params'  => static fn(): array => array( 'message' => array( 'role' => 'user', 'parts' => array( array( 'kind' => 'text', 'text' => 'Hello' ) ) ) ),
		'check'   => static fn( array $response ): array => array( $response['result']['kind'] ?? null ),
		'expect'  => array( 'task' ),
	),
	array(
		'label'   => 'Requests without A2A-Version keep the 0.3 methods only',
		'method'  => 'SendMessage',
		'version' => null,
		'params'  => static fn(): array => $v1_message( 'Hello' ),
		'check'   => static fn( array $response ): array => array( $response['error']['code'] ?? null ),
		'expect'  => array( -32601 ),
	),
	array(
		'label'   => 'tasks/send is removed',
		'method'  => 'tasks/send',
		'version' => null,
		'params'  => static fn(): array => $params,
		'check'   => static fn( array $response ): array => array( $response['error']['code'] ?? null ),
		'expect'  => array( -32601 ),
	),
);
foreach ( $v1_cases as $v1_case ) {
	$v1_response = $v1_call( $v1_case['method'], $v1_case['params'](), array_key_exists( 'version', $v1_case ) ? $v1_case['version'] : '1.0' );
	$v1_actual   = $v1_case['check']( $v1_response );
	$v1_expected = is_callable( $v1_case['expect'] ) ? $v1_case['expect']() : $v1_case['expect'];
	agents_api_smoke_assert_equals( $v1_expected, $v1_actual, 'A2A 1.0: ' . $v1_case['label'], $failures, $passes );
}

$url_file     = array( 'uri' => 'https://example.com/écran.png', 'name' => 'écran.png', 'mimeType' => 'image/png' );
$inline_file  = array( 'bytes' => 'aW1hZ2U=', 'name' => 'inline.png', 'mimeType' => 'image/png' );
$legacy_part  = static fn( array $file ): array => array( 'kind' => 'file', 'file' => $file );
$v1_file      = array( 'url' => $url_file['uri'], 'filename' => $url_file['name'], 'mediaType' => $url_file['mimeType'] );
$file_turn    = array();
do_action( 'init' );
WP_Agents_Registry::get_instance()->register( 'support-agent', array( 'label' => 'Support agent' ) );
$file_handler = static function ( array $input ) use ( $store, &$file_turn ): array {
	$file_turn = $input;
	if ( empty( $input['_agents_routed_turn'] ) ) {
		// An external handler owns non-routed transcript writes.
		\AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Events::append( $store, $input['session_id'], array(
			array( 'role' => 'user', 'content' => $input['message'], 'attachments' => $input['attachments'] ),
		), array( 'run_id' => $input['run_id'] ) );
	}
	return array( 'reply' => 'File received', 'completed' => true );
};
register_chat_handler( $file_handler, 1 );
register_chat_stream_handler( $file_handler, 1 );

foreach ( array(
	'0.3' => array( 'message/send', 'message/stream', 'tasks/get', $legacy_part( $url_file ), $legacy_part( $inline_file ) ),
	'1.0' => array( 'SendMessage', 'SendStreamingMessage', 'GetTask', $v1_file, array( 'raw' => $inline_file['bytes'], 'filename' => $inline_file['name'], 'mediaType' => $inline_file['mimeType'] ) ),
) as $version => list( $send_method, $stream_method, $get_method, $url_part, $inline_part ) ) {
	foreach ( array( $send_method, $stream_method ) as $method ) {
		// Use a configured roster on one context to exercise actual routed ingress.
		$routed     = 'SendStreamingMessage' === $method && extension_loaded( 'pdo_sqlite' );
		$context_id = 'files-' . str_replace( '/', '-', $method );
		if ( $routed ) {
			$store->create_named_session( $context_id, $workspace, array( 'type' => 'user', 'key' => '7' ), 'support-agent' );
			$members = new \AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Member_Store();
			$members->maybe_install_schema();
			$members->update( 'session', $context_id, 'agent:support-agent', array( 'respond' => 'always' ) );
		}
		$file_turn = array();
		$v1_call( $method, array( 'message' => array( 'contextId' => $context_id, 'parts' => array( $url_part, $inline_part ) ) ), $version );
		agents_api_smoke_assert_equals( array( '', array( $url_file, $inline_file ), $routed ), array( $file_turn['message'] ?? null, $file_turn['attachments'] ?? null, ! empty( $file_turn['_agents_routed_turn'] ) ), "$method delivers files without text", $failures, $passes );
		$messages = $store->get_session( $context_id )['messages'] ?? array();
		agents_api_smoke_assert_equals( array( array( $url_file ) ), array_column( $messages, 'attachments' ), "$method saves only the URL attachment on the message", $failures, $passes );
		$get        = $v1_call( $get_method, array( 'id' => $file_turn['run_id'] ?? '' ), $version );
		$list_files = $v1_call( 'ListTasks', array( 'contextId' => $context_id, 'historyLength' => 10 ), $version );
		agents_api_smoke_assert_equals( array( array( $url_part ), array( $url_part ) ), array( $get['result']['history'][0]['parts'] ?? null, $list_files['result']['tasks'][0]['history'][0]['parts'] ?? null ), "$method round-trips only the URL file in both history reads", $failures, $passes );
	}
}

$inline_only = $v1_call( 'SendMessage', array( 'message' => array( 'contextId' => 'inline-only', 'parts' => array( array( 'raw' => $inline_file['bytes'] ) ) ) ), '1.0' );
$inline_task = $v1_call( 'GetTask', array( 'id' => $inline_only['result']['task']['id'] ?? '' ), '1.0' );
agents_api_smoke_assert_equals( array( array( array( 'bytes' => $inline_file['bytes'] ) ), array(), array( 'ROLE_AGENT' ) ), array( $file_turn['attachments'], array_column( $store->get_session( 'inline-only' )['messages'] ?? array(), 'attachments' ), array_column( $inline_task['result']['history'] ?? array(), 'role' ) ), 'an inline-only send reaches the handler but does not contribute a file to storage or history', $failures, $passes );

foreach ( array( array(), array( array( 'url' => 'data:text/plain;base64,aW1hZ2U=' ) ), array( array( 'raw' => '!!!' ) ) ) as $parts ) {
	$invalid = $v1_call( 'SendMessage', array( 'message' => array( 'parts' => $parts ) ), '1.0' );
	agents_api_smoke_assert_equals( -32602, $invalid['error']['code'] ?? null, 'empty turns and invalid file-only turns are rejected', $failures, $passes );
}

agents_api_smoke_finish( 'JSON-RPC chat adapter', $failures, $passes );

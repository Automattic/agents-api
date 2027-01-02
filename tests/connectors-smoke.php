<?php
/**
 * Pure-PHP smoke test for WP_Agent_Connector.
 *
 * Run with: php tests/connectors-smoke.php
 *
 * Covers the full pipeline (validate → extract → run_agent → deliver →
 * lifecycle hooks → session persistence) using a fake chat ability and
 * an in-memory option store. No WordPress required.
 *
 * @package AgentsAPI\Tests
 */

defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );

$failures = array();
$passes   = 0;

echo "agents-api-connectors-smoke\n";

// ─── Minimal WP stubs (this test does not load the full bootstrap) ──

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct(
			private string $code = '',
			private string $message = ''
		) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
}

$GLOBALS['__connector_smoke_options']              = array();
$GLOBALS['__connector_smoke_scheduled']            = array();
$GLOBALS['__connector_smoke_abilities']            = array();
$GLOBALS['__connector_smoke_filters']              = array();
$GLOBALS['__connector_smoke_current_ability_slug'] = 'smoke/connector-chat';

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $key, $default = '' ) {
		return $GLOBALS['__connector_smoke_options'][ $key ] ?? $default;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $key, $value, $autoload = null ): bool {
		unset( $autoload );
		$GLOBALS['__connector_smoke_options'][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( string $key ): bool {
		unset( $GLOBALS['__connector_smoke_options'][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( int $timestamp, string $hook, array $args = array() ): bool {
		$GLOBALS['__connector_smoke_scheduled'][] = array(
			'timestamp' => $timestamp,
			'hook'      => $hook,
			'args'      => $args,
		);
		return true;
	}
}

if ( ! function_exists( 'wp_get_ability' ) ) {
	function wp_get_ability( string $name ) {
		return $GLOBALS['__connector_smoke_abilities'][ $name ] ?? null;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook, callable $cb, int $priority = 10, int $accepted_args = 1 ): void {
		unset( $accepted_args );
		$GLOBALS['__connector_smoke_filters'][ $hook ][ $priority ][] = $cb;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value, ...$args ) {
		$callbacks = $GLOBALS['__connector_smoke_filters'][ $hook ] ?? array();
		ksort( $callbacks );
		foreach ( $callbacks as $priority_callbacks ) {
			foreach ( $priority_callbacks as $cb ) {
				$value = call_user_func_array( $cb, array_merge( array( $value ), $args ) );
			}
		}
		return $value;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( string $hook, callable $cb, int $priority = 10, int $accepted_args = 1 ): void {
		add_filter( $hook, $cb, $priority, $accepted_args );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int {
		return (int) ( $GLOBALS['__connector_smoke_user_id'] ?? 0 );
	}
}

if ( ! function_exists( 'wp_set_current_user' ) ) {
	function wp_set_current_user( $id, $name = '' ) {
		unset( $name );
		$GLOBALS['__connector_smoke_user_id'] = (int) $id;
		return null;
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

require_once __DIR__ . '/../src/Connectors/register-agents-chat-ability.php';
require_once __DIR__ . '/../src/Connectors/class-wp-agent-external-message.php';
require_once __DIR__ . '/../src/Connectors/class-wp-agent-connector-session-store.php';
require_once __DIR__ . '/../src/Connectors/class-wp-agent-option-connector-session-store.php';
require_once __DIR__ . '/../src/Connectors/class-wp-agent-connector-session-map.php';
require_once __DIR__ . '/../src/Connectors/class-wp-agent-connector.php';

// Under the real backend, connector session mappings persist as options. Clear
// any left over from a previous run so session-isolation assertions start from
// a clean slate.
if ( isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ) {
	$connector_smoke_wpdb = $GLOBALS['wpdb'];
	$connector_smoke_keys = $connector_smoke_wpdb->get_col(
		"SELECT option_name FROM {$connector_smoke_wpdb->options} WHERE option_name LIKE 'wp_agent_channel_session_%'"
	);
	foreach ( (array) $connector_smoke_keys as $connector_smoke_key ) {
		delete_option( $connector_smoke_key );
	}
}

add_filter(
	'wp_agent_connector_chat_ability',
	static function (): string {
		return (string) $GLOBALS['__connector_smoke_current_ability_slug'];
	},
	1
);

add_filter(
	'pre_schedule_event',
	static function ( $pre, $event ) {
		if ( is_object( $event ) && 'test_connector_handle' === ( $event->hook ?? '' ) ) {
			$GLOBALS['__connector_smoke_scheduled'][] = array(
				'timestamp' => (int) ( $event->timestamp ?? 0 ),
				'hook'      => (string) $event->hook,
				'args'      => (array) ( $event->args ?? array() ),
			);
			return true;
		}

		return $pre;
	},
	10,
	2
);

if ( function_exists( 'wp_register_ability_category' ) && function_exists( 'wp_register_ability' ) ) {
	add_action(
		'wp_abilities_api_categories_init',
		static function (): void {
			if ( ! function_exists( 'wp_has_ability_category' ) || ! wp_has_ability_category( 'smoke' ) ) {
				wp_register_ability_category(
					'smoke',
					array(
						'label'       => 'Smoke',
						'description' => 'Smoke-test abilities.',
					)
				);
			}
		}
	);

	add_action(
		'wp_abilities_api_init',
		static function (): void {
			foreach ( array( 'smoke/connector-chat', 'my-plugin/custom-chat' ) as $slug ) {
				if ( function_exists( 'wp_has_ability' ) && wp_has_ability( $slug ) ) {
					continue;
				}

				wp_register_ability(
					$slug,
					array(
						'label'               => 'Connector Smoke Chat',
						'description'         => 'Delegates connector smoke runs to the current fake ability.',
						'category'            => 'smoke',
						'input_schema'        => array( 'type' => 'object' ),
						'execute_callback'    => static function ( array $input ) use ( $slug ) {
							$ability = $GLOBALS['__connector_smoke_abilities'][ $slug ] ?? null;
							return $ability ? $ability->execute( $input ) : new WP_Error( 'missing_smoke_ability', 'Missing connector smoke ability.' );
						},
						'permission_callback' => static function (): bool {
							return true;
						},
					)
				);
			}
		}
	);

	do_action( 'wp_abilities_api_categories_init' );
	do_action( 'wp_abilities_api_init' );
}

// ─── Fakes ──────────────────────────────────────────────────────────

class Fake_Ability {
	public array $calls = array();
	public function __construct( private mixed $next_result ) {}
	public function execute( array $input ) {
		$this->calls[] = $input;
		return $this->next_result;
	}
}

class Test_Connector extends \AgentsAPI\AI\Connectors\WP_Agent_Connector {

	public string $external_id;
	public array $sent      = array();
	public array $errors    = array();
	public array $lifecycle = array();

	public function __construct( string $external_id, string $agent_slug = 'test-agent' ) {
		parent::__construct( $agent_slug );
		$this->external_id = $external_id;
	}

	public function get_external_id_provider(): string { return 'test-connector'; }
	public function get_external_id(): ?string { return $this->external_id; }
	public function get_client_name(): string { return 'test-connector'; }
	protected function get_job_action(): string { return 'test_connector_handle'; }

	protected function extract_message( array $data ): string {
		return (string) ( $data['text'] ?? '' );
	}

	protected function send_response( string $text ): void {
		$this->sent[] = $text;
	}

	protected function send_error( string $text ): void {
		$this->errors[] = $text;
	}

	protected function on_processing_start(): void { $this->lifecycle[] = 'start'; }
	protected function on_processing_end(): void { $this->lifecycle[] = 'end'; }
	protected function on_complete(): void { $this->lifecycle[] = 'complete'; }
}

// ─── Tests ──────────────────────────────────────────────────────────

// 1. Happy path: chat ability returns reply + session_id.
$happy_ability = new Fake_Ability(
	array( 'reply' => 'Hello from the agent', 'session_id' => 'sess-123', 'completed' => true )
);
$GLOBALS['__connector_smoke_abilities']['smoke/connector-chat'] = $happy_ability;

$ch = new Test_Connector( 'chat-A' );
$ch->handle( array( 'text' => 'hi there' ) );

smoke_assert( array( 'Hello from the agent' ), $ch->sent, 'happy_path_send_response', $failures, $passes );
smoke_assert( array(), $ch->errors, 'happy_path_no_error', $failures, $passes );
smoke_assert( array( 'start', 'end', 'complete' ), $ch->lifecycle, 'happy_path_lifecycle_order', $failures, $passes );
$expected_first_call = array(
	array(
		'agent'          => 'test-agent',
		'message'        => 'hi there',
		'session_id'     => null,
		'attachments'    => array(),
		'client_context' => array(
			'source'                   => 'connector',
			'connector_id'             => 'test-connector',
			'client_name'              => 'test-connector',
			'external_provider'        => 'test-connector',
			'external_conversation_id' => 'chat-A',
			'external_message_id'      => null,
			'sender_id'                => null,
			'room_kind'                => null,
		),
	),
);
smoke_assert( $expected_first_call, $happy_ability->calls, 'happy_path_canonical_chat_payload', $failures, $passes );

$external_message = $ch->build_external_message( 'hi there', array( 'text' => 'hi there' ) );
smoke_assert( true, $external_message instanceof \AgentsAPI\AI\Connectors\WP_Agent_External_Message, 'external_message_value_object_created', $failures, $passes );
smoke_assert( 'connector', $external_message->client_context()['source'], 'external_message_defaults_to_connector_source', $failures, $passes );
smoke_assert(
	array(
		'text'                     => 'hi there',
		'connector_id'             => 'test-connector',
		'external_provider'        => 'test-connector',
		'external_conversation_id' => 'chat-A',
		'external_message_id'      => null,
		'sender_id'                => null,
		'from_self'                => false,
		'room_kind'                => null,
		'attachments'              => array(),
		'raw'                      => array( 'text' => 'hi there' ),
	),
	$external_message->to_array(),
	'external_message_array_shape',
	$failures,
	$passes
);

\AgentsAPI\AI\Connectors\WP_Agent_Connector_Session_Map::set( 'test-connector', 'manual-chat', 'sess-manual', 'test-agent' );
$stored_option_key = 'wp_agent_channel_session_' . md5( 'test-connector:manual-chat:test-agent' );
smoke_assert( 'sess-manual', get_option( $stored_option_key ), 'session_map_preserves_stored_option_key', $failures, $passes );
smoke_assert(
	'sess-manual',
	\AgentsAPI\AI\Connectors\WP_Agent_Connector_Session_Map::get( 'test-connector', 'manual-chat', 'test-agent' ),
	'session_map_static_get_set',
	$failures,
	$passes
);
smoke_assert(
	null,
	\AgentsAPI\AI\Connectors\WP_Agent_Connector_Session_Map::get( 'test-connector', 'manual-chat', 'other-agent' ),
	'session_map_scopes_by_agent',
	$failures,
	$passes
);
\AgentsAPI\AI\Connectors\WP_Agent_Connector_Session_Map::delete( 'test-connector', 'manual-chat', 'test-agent' );
smoke_assert(
	null,
	\AgentsAPI\AI\Connectors\WP_Agent_Connector_Session_Map::get( 'test-connector', 'manual-chat', 'test-agent' ),
	'session_map_static_delete',
	$failures,
	$passes
);

// 1b. Override hooks for attachments / external_message_id / room_kind / source.
class Rich_Connector extends Test_Connector {
	protected function extract_attachments( array $data ): array {
		return array_map( static fn( $a ) => array( 'url' => $a ), (array) ( $data['attachments'] ?? array() ) );
	}
	protected function extract_external_message_id( array $data ): ?string {
		return isset( $data['msg_id'] ) ? (string) $data['msg_id'] : null;
	}
	protected function get_room_kind( array $data ): ?string {
		return $data['room_kind'] ?? null;
	}
	protected function client_context_source(): string {
		return 'bridge';
	}
}
$rich_ability = new Fake_Ability( array( 'reply' => 'rich response' ) );
$GLOBALS['__connector_smoke_abilities']['smoke/connector-chat'] = $rich_ability;
$rich = new Rich_Connector( 'chat-rich' );
$rich->handle( array(
	'text'        => 'check this out',
	'msg_id'      => 'wamid.123',
	'room_kind'   => 'channel',
	'attachments' => array( 'https://example.com/img.jpg' ),
) );
smoke_assert(
	array( array( 'url' => 'https://example.com/img.jpg' ) ),
	$rich_ability->calls[0]['attachments'] ?? null,
	'rich_payload_attachments_extracted',
	$failures,
	$passes
);
smoke_assert( 'wamid.123', $rich_ability->calls[0]['client_context']['external_message_id'] ?? null, 'rich_payload_external_message_id', $failures, $passes );
smoke_assert( 'channel', $rich_ability->calls[0]['client_context']['room_kind'] ?? null, 'rich_payload_room_kind', $failures, $passes );
smoke_assert( 'bridge', $rich_ability->calls[0]['client_context']['source'] ?? null, 'rich_payload_source_overridden', $failures, $passes );
smoke_assert( 'test-connector', $rich_ability->calls[0]['client_context']['connector_id'] ?? null, 'rich_payload_connector_id', $failures, $passes );

$rich->handle( array( 'text' => '', 'attachments' => array( 'https://example.com/img.jpg' ) ) );
smoke_assert( array( '', array( array( 'url' => 'https://example.com/img.jpg' ) ) ), array( $rich_ability->calls[1]['message'] ?? null, $rich_ability->calls[1]['attachments'] ?? null ), 'connector_dispatches_attachment_only_turn', $failures, $passes );

// 1c. Connectors with custom session keys keep that override path.
class Custom_Key_Connector extends Test_Connector {
	protected function session_storage_key(): string {
		return 'custom_session_key_' . $this->external_id;
	}
}
$custom_key_ability = new Fake_Ability( array( 'reply' => 'custom key', 'session_id' => 'sess-custom' ) );
$GLOBALS['__connector_smoke_abilities']['smoke/connector-chat'] = $custom_key_ability;
$custom_key = new Custom_Key_Connector( 'chat-custom' );
$custom_key->handle( array( 'text' => 'use custom key' ) );
smoke_assert( 'sess-custom', get_option( 'custom_session_key_chat-custom' ), 'custom_session_key_override_is_preserved', $failures, $passes );

// 2. Session continuity: second turn passes the stored session_id.
$happy_ability2 = new Fake_Ability(
	array( 'reply' => 'second reply', 'session_id' => 'sess-123', 'completed' => true )
);
$GLOBALS['__connector_smoke_abilities']['smoke/connector-chat'] = $happy_ability2;

$ch2 = new Test_Connector( 'chat-A' );
$ch2->handle( array( 'text' => 'follow-up' ) );

smoke_assert( 'sess-123', $happy_ability2->calls[0]['session_id'] ?? 'missing', 'second_turn_passes_stored_session_id', $failures, $passes );
smoke_assert( 'follow-up', $happy_ability2->calls[0]['message'] ?? 'missing', 'second_turn_message_passed', $failures, $passes );

// 3. Different external_id gets its own session.
$other_ability = new Fake_Ability(
	array( 'reply' => 'reply for B', 'session_id' => 'sess-B-456', 'completed' => true )
);
$GLOBALS['__connector_smoke_abilities']['smoke/connector-chat'] = $other_ability;

$ch3 = new Test_Connector( 'chat-B' );
$ch3->handle( array( 'text' => 'hi' ) );

smoke_assert(
	true,
	array_key_exists( 'session_id', $other_ability->calls[0] ) && null === $other_ability->calls[0]['session_id'],
	'different_external_id_starts_fresh_session',
	$failures,
	$passes
);

// 4. Empty message short-circuits with WP_Error, no agent call.
$null_ability = new Fake_Ability( array( 'reply' => 'should not be called' ) );
$GLOBALS['__connector_smoke_abilities']['smoke/connector-chat'] = $null_ability;

$ch4    = new Test_Connector( 'chat-empty' );
$result = $ch4->handle( array( 'text' => '   ' ) );

smoke_assert( true, $result instanceof WP_Error, 'empty_message_returns_wp_error', $failures, $passes );
smoke_assert( 'empty_message', $result->get_error_code(), 'empty_message_error_code', $failures, $passes );
smoke_assert( array(), $null_ability->calls, 'empty_message_skips_agent', $failures, $passes );

// 5. Ability returns WP_Error → send_error fires.
$error_ability = new Fake_Ability( new WP_Error( 'agent_blew_up', 'something exploded' ) );
$GLOBALS['__connector_smoke_abilities']['smoke/connector-chat'] = $error_ability;

$ch5 = new Test_Connector( 'chat-err' );
$ch5->handle( array( 'text' => 'try this' ) );

smoke_assert( array( 'something exploded' ), $ch5->errors, 'agent_error_routed_to_send_error', $failures, $passes );
smoke_assert( array(), $ch5->sent, 'agent_error_no_response', $failures, $passes );

// 6. Filter overrides the chat ability slug.
$GLOBALS['__connector_smoke_abilities']['my-plugin/custom-chat'] = new Fake_Ability(
	array( 'reply' => 'from custom ability' )
);
$override_filter = static fn( $slug ) => 'my-plugin/custom-chat';
add_filter( 'wp_agent_connector_chat_ability', $override_filter );

$ch6 = new Test_Connector( 'chat-custom' );
$ch6->handle( array( 'text' => 'route me elsewhere' ) );

smoke_assert(
	array( 'from custom ability' ),
	$ch6->sent,
	'filter_overrides_chat_ability_slug',
	$failures,
	$passes
);

// 7. validate() returning 'silent_skip' WP_Error drops the message — no send_error, no agent call.
class Silent_Skip_Connector extends Test_Connector {
	protected function validate( array $data ): ?WP_Error {
		if ( ! empty( $data['from_me'] ) ) {
			return new WP_Error( \AgentsAPI\AI\Connectors\WP_Agent_Connector::SILENT_SKIP_CODE, 'self_message' );
		}
		return null;
	}
}
$silent_ability = new Fake_Ability( array( 'reply' => 'should not be called' ) );
$GLOBALS['__connector_smoke_abilities']['smoke/connector-chat'] = $silent_ability;

$ch_silent = new Silent_Skip_Connector( 'chat-silent' );
$result    = $ch_silent->handle( array( 'text' => 'echo of own reply', 'from_me' => true ) );

smoke_assert( true, $result instanceof WP_Error, 'silent_skip_returns_wp_error', $failures, $passes );
smoke_assert( array(), $ch_silent->errors, 'silent_skip_no_send_error', $failures, $passes );
smoke_assert( array(), $ch_silent->sent, 'silent_skip_no_send_response', $failures, $passes );
smoke_assert( array(), $silent_ability->calls, 'silent_skip_no_agent_call', $failures, $passes );

// 8. receive() schedules an async event by default.
$GLOBALS['__connector_smoke_scheduled'] = array();
$ch7 = new Test_Connector( 'chat-async' );
$ch7->receive( array( 'text' => 'queue me' ) );

smoke_assert( 1, count( $GLOBALS['__connector_smoke_scheduled'] ), 'receive_schedules_one_event', $failures, $passes );
smoke_assert( 'test_connector_handle', $GLOBALS['__connector_smoke_scheduled'][0]['hook'], 'receive_uses_job_action', $failures, $passes );
smoke_assert( array( array( 'text' => 'queue me' ) ), $GLOBALS['__connector_smoke_scheduled'][0]['args'], 'receive_passes_payload', $failures, $passes );

// 9. Connector jobs run under the connector's explicit identity, never the
// ambient logged-in user, and the previous user is restored afterwards.
$identity_ability = new class() {
	public array $user_ids = array();
	public array $calls    = array();
	public function execute( array $input ) {
		$this->calls[]    = $input;
		$this->user_ids[] = get_current_user_id();
		return array( 'reply' => 'ok' );
	}
};
$GLOBALS['__connector_smoke_abilities']['smoke/connector-chat']    = $identity_ability;
$GLOBALS['__connector_smoke_abilities']['my-plugin/custom-chat'] = $identity_ability;
$ch_identity = new Test_Connector( 'chat-identity' );
wp_set_current_user( 0 );
$ch_identity->handle( array( 'text' => 'no ambient user' ) );
wp_set_current_user( 1 );
$ch_identity->handle( array( 'text' => 'ambient administrator' ) );
smoke_assert( array( 0, 0 ), $identity_ability->user_ids, 'connector_job_ignores_ambient_user', $failures, $passes );
smoke_assert( false, array_key_exists( 'principal', $identity_ability->calls[1] ?? array() ), 'connector_job_payload_carries_no_ambient_principal', $failures, $passes );
smoke_assert( 1, get_current_user_id(), 'connector_job_restores_previous_user', $failures, $passes );
wp_set_current_user( 0 );

// ─── Done ───────────────────────────────────────────────────────────

if ( $failures ) {
	echo "\nFAILED: " . count( $failures ) . " connector assertions failed.\n";
	exit( 1 );
}

echo "\nAll {$passes} connector assertions passed.\n";

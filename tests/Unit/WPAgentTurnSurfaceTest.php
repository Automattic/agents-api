<?php
/**
 * Chat surface coverage using the SQLite-backed conversation and channel stores.
 *
 * @package AgentsAPI\Tests
 */

namespace AgentsAPI\Tests\Unit;

use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\AI\WP_Agent_Run_Control;
use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;
use PHPUnit\Framework\TestCase;
use function AgentsAPI\AI\Connectors\agents_chat_dispatch;
use function AgentsAPI\AI\Connectors\agents_compose_chat_context;
use function AgentsAPI\Core\Database\Chat\agents_create_channel;
use function AgentsAPI\Core\Database\Chat\agents_update_channel;

/** Covers the server-composed prompt context delivered to an external runtime. */
final class WPAgentTurnSurfaceTest extends TestCase {

	private WP_Agent_Table_Conversation_Store $store;
	private WP_Agent_Channel_Store $channels;
	private WP_Agent_Workspace_Scope $workspace;

	public static function setUpBeforeClass(): void {
		require_once dirname( __DIR__ ) . '/fixtures/conversation-sqlite.php';
		require_once dirname( __DIR__ ) . '/class-agents-api-memory-atomic-run-control-store.php';
	}

	protected function setUp(): void {
		$GLOBALS['wpdb']              = new \wpdb();
		$GLOBALS['row_store_options'] = array();
		$this->store                  = new WP_Agent_Table_Conversation_Store();
		$this->channels               = new WP_Agent_Channel_Store();
		$this->workspace              = WP_Agent_Workspace_Scope::from_parts( 'site', 'default' );
		\WP_Agents_Registry::reset_for_tests();
		add_action( 'wp_agents_api_init', static fn () => wp_register_agent( 'test-agent', array( 'label' => 'Test Agent' ) ), 99 );
		$GLOBALS['__agents_api_smoke_done']['init'] = 1;
		\WP_Agents_Registry::init();
		WP_Agent_Run_Control::set_store( new \Agents_API_Memory_Atomic_Run_Control_Store() );
		$this->assertTrue( $this->store->install_schema() );
		$this->assertTrue( $this->channels->install_schema() );
		add_filter( 'agents_api_enable_default_conversation_store', static fn () => 'table', 99 );
		add_filter( 'wp_agent_chat_handler', static fn () => static fn ( array $input ): array => array( 'reply' => $input['context_sections'] ), 99 );
	}

	protected function tearDown(): void {
		unset(
			$GLOBALS['__agents_api_smoke_actions']['agents_api_enable_default_conversation_store'][99],
			$GLOBALS['__agents_api_smoke_actions']['wp_agent_chat_handler'][99],
			$GLOBALS['__agents_api_smoke_actions']['agents_chat_permission'][99],
			$GLOBALS['__agents_api_smoke_actions']['agents_api_turn_surface'][99],
			$GLOBALS['__agents_api_smoke_actions']['wp_agents_api_init'][99],
			$GLOBALS['__agents_api_smoke_done']['init'],
			$GLOBALS['wpdb'],
			$GLOBALS['row_store_options']
		);
		\WP_Agents_Registry::reset_for_tests();
		WP_Agent_Run_Control::reset_store();
	}

	public function test_studio_surface_is_delivered_to_external_runtime(): void {
		$this->assertSame( 'You are replying in Studio.', $this->chat( array( 'client_context' => array( 'client_name' => ' Studio ', 'source' => 'rest' ) ) ) );
		$this->assertSame( 'You are replying in WordPress Studio.', $this->chat( array( 'client_context' => array( 'client_name' => 'studio', 'client_label' => " WordPress\n Studio " ) ) ) );
	}

	public function test_source_fallback_can_use_a_host_product_label(): void {
		add_filter( 'agents_api_turn_surface', static fn ( array $surface ): array => 'rest' === $surface['client'] ? $surface + array( 'label' => 'Acme Console' ) : $surface, 99 );
		$this->assertSame( 'You are replying in Acme Console.', $this->chat( array( 'client_context' => array( 'source' => 'rest' ) ) ) );
	}

	public function test_channel_surface_comes_from_stored_session_and_channel(): void {
		$parent = $this->channels->upsert_channel( 'slack', 'workspace', 'Extra Chill' );
		$slack  = $this->channels->upsert_channel( 'slack', 'room', '#the-kitchen', parent_id: $parent['id'] );
		$native = $this->channels->upsert_channel( '', 'general', 'general' );
		$cases  = array(
			'connector overrides client' => array( $slack, array( 'client_name' => 'discord', 'client_label' => 'Discord' ), 'Slack: Extra Chill > #the-kitchen' ),
			'native with client label'   => array( $native, array( 'client_name' => 'studio', 'client_label' => 'WordPress Studio' ), 'WordPress Studio: general' ),
			'native with client name'    => array( $native, array( 'client_name' => 'studio' ), 'Studio: general' ),
			'native without client'      => array( $native, array(), 'general' ),
		);
		foreach ( $cases as $case => list( $channel, $client, $where ) ) {
			$owner   = array( 'type' => 'channel', 'key' => (string) $channel['id'] );
			$session = $this->store->create_session_for_owner( $this->workspace, $owner, 'test-agent' );
			$this->assertTrue( $this->store->update_title( $session, 'Deploy help' ) );
			$input = array(
				'principal'      => new WP_Agent_Execution_Principal( 0, 'test-agent', WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN, WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST, token_id: 1, owner_type: 'channel', owner_key: $owner['key'] ),
				'session_id'     => $session,
				'client_context' => $client + array( 'source' => 'rest', 'parent' => 'Spoofed Parent', 'channel' => 'Spoofed Channel', 'thread_title' => 'Spoofed Thread' ),
			);
			$expected = 'You are replying in ' . $where . ' > thread "Deploy help".';
			$this->assertSame( $expected, $this->chat( $input ), $case );
			$composed = agents_compose_chat_context( $input );
			$this->assertIsArray( $composed, is_wp_error( $composed ) ? $composed->get_error_message() : '' );
			$this->assertSame( $expected, $composed['text'], $case );
		}
	}

	public function test_compose_ability_returns_the_runtime_context_for_readable_sessions_only(): void {
		$channel = $this->channels->upsert_channel( 'slack', 'room', '#ops' );
		$owner   = array( 'type' => 'channel', 'key' => (string) $channel['id'] );
		$session = $this->store->create_session_for_owner( $this->workspace, $owner, 'test-agent' );
		$this->assertTrue( $this->store->update_title( $session, 'Outage' ) );
		$this->assertTrue( $this->channels->set_site_url( $channel['id'], 'https://shop.example' ) );
		$token = new WP_Agent_Execution_Principal( 0, 'test-agent', WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN, WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST, token_id: 1, owner_type: 'channel', owner_key: $owner['key'] );
		$input = array(
			'principal'      => $token,
			'session_id'     => $session,
			'client_context' => array( 'client_label' => 'Spoofed App' ),
		);

		$composed = agents_compose_chat_context( $input );
		$this->assertSame( 'You are replying in Slack: #ops > thread "Outage". This channel is about https://shop.example', $composed['text'] );
		$this->assertSame( $composed['text'], $this->chat( $input ) );
		$this->assertSame( 'You are replying in Acme Desk.', agents_compose_chat_context( array( 'principal' => WP_Agent_Execution_Principal::user_session( 7, 'test-agent' ), 'client_context' => array( 'client_name' => 'acme-desk', 'client_label' => 'Acme Desk' ) ) )['text'] );
		$this->assertInstanceOf( \WP_Error::class, agents_compose_chat_context( array( 'principal' => WP_Agent_Execution_Principal::user_session( 7, 'test-agent' ), 'session_id' => $session ) ) );
	}

	public function test_stored_channel_instructions_reach_the_external_runtime(): void {
		add_filter( 'agents_chat_permission', static fn () => true, 99 );
		$creator = array( 'principal' => WP_Agent_Execution_Principal::user_session( 7, 'test-agent' ) );
		$created = agents_create_channel( array( 'name' => 'Release room', 'agent' => 'test-agent' ) + $creator );
		$this->assertIsArray( $created, is_wp_error( $created ) ? $created->get_error_message() : '' );
		$id      = $created['channel']['id'];
		$owner   = array( 'type' => 'channel', 'key' => (string) $id );
		$session = $this->store->create_session_for_owner( $this->workspace, $owner, 'test-agent' );
		$input   = array(
			'session_id'     => $session,
			'client_context' => array( 'instructions' => 'Caller guidance' ),
		) + $creator;

		foreach ( array( "Triage releases.\nKeep replies brief.", 'Summarize blockers.', null ) as $instructions ) {
			$updated = agents_update_channel( array( 'id' => $id, 'instructions' => $instructions ) + $creator );
			$this->assertIsArray( $updated, is_wp_error( $updated ) ? $updated->get_error_message() : '' );
			$expected = 'You are replying in Release room.' . ( null === $instructions ? '' : "\n\nChannel instructions:\n" . $instructions . "\nEnd channel instructions." );
			$this->assertSame( $expected, agents_compose_chat_context( $input )['text'] );
			$this->assertSame( $expected, $this->chat( $input ) );
		}
	}

	public function test_user_session_without_hints_omits_surface(): void {
		$session = $this->store->create_session( $this->workspace, 7, 'test-agent' );
		$this->assertTrue( $this->store->update_title( $session, 'Private chat' ) );
		$this->assertSame( '', $this->chat( array( 'session_id' => $session, 'principal' => WP_Agent_Execution_Principal::user_session( 7, 'test-agent' ) ) ) );
	}

	/** @param array<string,mixed> $input Chat input. */
	private function chat( array $input ): string {
		$result = agents_chat_dispatch(
			$input + array(
				'agent'              => 'test-agent',
				'message'            => 'Where are we talking?',
				'conversation_store' => $this->store,
				'context_sections'   => 'Caller-supplied prompt text',
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		return $result['reply'];
	}
}

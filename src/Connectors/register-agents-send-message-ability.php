<?php
/**
 * Send a message during a claimed agent turn.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Connectors;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Owner_Access;
use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Member_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Sessions;
use AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store;

use function AgentsAPI\Core\Database\Chat\agents_channel_object_schema;
use function AgentsAPI\Core\Database\Chat\agents_conversation_session_owner_allowed;
use function AgentsAPI\Core\Database\Chat\agents_conversation_session_owner_forbidden;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_row_owner;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_session_matches_owner;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_session_matches_workspace;

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', static function (): void {
	if ( wp_has_ability( 'agents/send-message' ) ) {
		return;
	}
	$string = array(
		'type'      => 'string',
		'minLength' => 1,
	);
	wp_register_ability( 'agents/send-message', array(
		'label'               => 'Send Message',
		'description'         => 'Post as the agent of the current turn in a native channel or thread, and optionally start a thread.',
		'category'            => 'agents-api',
		'input_schema'        => agents_channel_object_schema( array(
			'run_id'          => $string + array( 'description' => 'Bound by the runtime, not chosen by the agent.' ),
			'idempotency_key' => $string + array( 'maxLength' => 128 ),
			'message'         => $string,
			'mentions'        => agents_chat_mentions_schema(),
			'session_id'      => $string,
			'channel_id'      => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'start_thread'    => array( 'type' => 'boolean' ),
			'title'           => array(
				'type'      => 'string',
				'maxLength' => 255,
			),
		), array( 'idempotency_key', 'message' ) ) + array( 'additionalProperties' => false ),
		'output_schema'       => agents_channel_object_schema( array(
			'session_id'         => $string,
			'message_id'         => $string,
			'message_session_id' => $string,
			'responders'         => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
		), array( 'session_id', 'message_id', 'responders' ) ),
		'permission_callback' => static fn(): bool => null !== WP_Agent_Ability_Dispatcher::current_chat_claim(),
		'execute_callback'    => __NAMESPACE__ . '\\agents_send_message',
		'meta'                => array( 'annotations' => array( 'idempotent' => true ) ),
	) );
} );

/**
 * @param array<string,mixed> $input Ability input.
 * @return array<string,mixed>|\WP_Error
 */
function agents_send_message( array $input ): array|\WP_Error {
	$claim = WP_Agent_Ability_Dispatcher::current_chat_claim();
	$call  = WP_Agent_Ability_Dispatcher::current_model_call();
	if ( null === $claim || null === $call || ( $input['run_id'] ?? null ) !== $claim['run_id'] ) {
		return new \WP_Error( 'agents_send_run_forbidden', 'A runtime-bound turn is required.', array( 'status' => 403 ) );
	}
	$workspace = $claim['workspace'] ?? agents_a2a_site_workspace();
	if ( $workspace->to_array() !== agents_a2a_site_workspace()->to_array() ) {
		return new \WP_Error( 'agents_send_invalid_workspace', 'Send only supports the current site.' );
	}
	$sender = WP_Agent_Chat_Run_Control::send_source( $claim['run_id'], $claim['token'], $call['agent'], $claim['workspace'] );
	if ( is_wp_error( $sender ) ) {
		return $sender;
	}
	$previous_user = get_current_user_id();
	try {
		$context = agents_chat_restore_routing_source( $sender['source'] );
		$person  = $context['principal'] ?? null;
		if ( null === $person ) {
			return new \WP_Error( 'agents_send_no_person', 'This turn has no asking person who can read the site.' );
		}
		return \WP_Agent_Capability_Scope::run( $person->capability_ceiling, static fn() => agents_send_message_to_target( $input, $sender, $person, $claim ) );
	} finally {
		wp_set_current_user( $previous_user );
	}
}

/**
 * @param array<string,mixed> $input Ability input.
 * @param array{session_id:string,agent:string,hops:int,chain:string,source:array{input:array<mixed>,principal:?array<string,mixed>,user_id:int}} $sender Stored sender facts.
 * @param \AgentsAPI\AI\WP_Agent_Execution_Principal $person Original asking person.
 * @param array{run_id:string,token:string,workspace:?\AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope} $claim Bound run.
 * @return array<string,mixed>|\WP_Error
 */
function agents_send_message_to_target( array $input, array $sender, \AgentsAPI\AI\WP_Agent_Execution_Principal $person, array $claim ): array|\WP_Error {
	if ( ! WP_Agent_Channel_Owner_Access::is_site_user( $person ) ) {
		return new \WP_Error( 'agents_send_no_person', 'This turn has no asking person who can read the site.' );
	}
	$id           = agents_chat_optional_string( $input['session_id'] ?? null );
	$channel_id   = $input['channel_id'] ?? null;
	$start_thread = true === ( $input['start_thread'] ?? false );
	$message      = agents_chat_optional_string( $input['message'] ?? null );
	$key          = agents_chat_optional_string( $input['idempotency_key'] ?? null );
	if ( ( null === $id ) === ( null === $channel_id ) || ( null !== $channel_id && ( ! is_int( $channel_id ) || $channel_id < 1 ) ) || ( $start_thread && null === $channel_id ) || null === $message || null === $key || strlen( $key ) > 128 ) {
		return new \WP_Error( 'agents_send_invalid_input', 'Send a message with an idempotency key to one session or channel. Only a channel target can start a thread.', array( 'status' => 400 ) );
	}
	$workspace = $claim['workspace'] ?? agents_a2a_site_workspace();
	$store     = WP_Agent_Conversation_Sessions::get_store( array( 'principal' => $person ) );
	$channels  = WP_Agent_Channel_Owner_Access::store();
	if ( ! $store instanceof WP_Agent_Table_Conversation_Store || null === $channels || ! WP_Agent_Conversation_Member_Store::enabled() ) {
		return new \WP_Error( 'agents_send_store_unavailable', 'Send requires the built-in channel stores.' );
	}
	$origin       = $store->get_session( $sender['session_id'], false );
	$origin_owner = null === $origin ? null : agents_conversation_sessions_row_owner( $origin );
	if ( null === $origin || null === $origin_owner || ! agents_conversation_sessions_session_matches_workspace( $origin, $workspace ) || null === WP_Agent_Chat_Run_Control::get_run( $claim['run_id'], $claim['workspace'], $origin_owner ) ) {
		return new \WP_Error( 'agents_send_run_forbidden', 'The calling turn has no conversation on this site.', array( 'status' => 403 ) );
	}
	$session = null === $id ? null : $store->get_session( $id, false );
	$owner   = null === $channel_id ? agents_conversation_sessions_row_owner( $session ?? array() ) : array(
		'type' => 'channel',
		'key'  => (string) $channel_id,
	);
	$channel = 'channel' === ( $owner['type'] ?? null ) ? $channels->get_channel( (int) $owner['key'] ) : null;
	if ( null === $owner || null === $channel || '' !== $channel['connector'] || array() !== WP_Agent_Channel_Store::direct_pair( $channel ) || ( null !== $id && ( null === $session || ! agents_conversation_sessions_session_matches_workspace( $session, $workspace ) ) ) ) {
		return new \WP_Error( 'agents_send_invalid_target', 'The target must be a native channel or channel conversation on this site.', array( 'status' => 400 ) );
	}
	if ( null === $id ) {
		$id      = agents_chat_optional_string( $channel['main_session_id'] ?? null );
		$session = null === $id ? null : $store->get_session( $id, false );
	}
	if ( null !== $session && ( ! agents_conversation_sessions_session_matches_owner( $session, $owner ) || ! agents_conversation_sessions_session_matches_workspace( $session, $workspace ) ) ) {
		return new \WP_Error( 'agents_send_invalid_target', 'The target conversation does not belong to this channel on this site.' );
	}
	$members = new WP_Agent_Conversation_Member_Store();
	$roster  = $members->maybe_install_schema() ? $members->resolve( WP_Agent_Conversation_Member_Store::scopes( $owner, $id ?? '' ), agents_chat_optional_string( $session['agent_slug'] ?? null ) ?? '' ) : null;
	if ( ! agents_conversation_session_owner_allowed( $person, $owner, 'append', $session ) || ! in_array( 'agent:' . $sender['agent'], array_column( $roster ?? array(), 'member' ), true ) ) {
		return agents_conversation_session_owner_forbidden( 'channel' );
	}
	$routing_input = array(
		'agent'      => '',
		'session_id' => $id,
	) + $sender['source']['input'];
	$mentions      = agents_chat_mentions( $input['mentions'] ?? null );
	foreach ( $mentions as $mention ) {
		if ( 'agent' === $mention['type'] && ! agents_chat_sender_can_chat( $mention['id'], $routing_input ) ) {
			return new \WP_Error( 'agents_send_mention_forbidden', 'You can only mention agents the asking person can chat with.', array( 'status' => 403 ) );
		}
	}
	$key     = hash( 'sha256', $key );
	$target  = null === $channel_id ? 'session:' . $id : 'channel:' . $channel_id;
	$receipt = WP_Agent_Chat_Run_Control::send_receipt( $claim['run_id'], $claim['token'], $sender['agent'], $claim['workspace'], $key, $target );
	if ( true !== $receipt ) {
		return $receipt;
	}
	$saved = array();
	try {
		if ( null === $session && null !== $channel_id ) {
			$session = $store->get_or_create_main_session( $workspace, $owner );
			$id      = agents_chat_optional_string( $session['session_id'] ?? null );
		}
		if ( null === $id ) {
			return new \WP_Error( 'agents_send_invalid_target', 'The target conversation could not be resolved.' );
		}
		$routing_input['session_id'] = $id;
		$routing_input['message']    = $message;
		$routing_input['mentions']   = $mentions;
		if ( null !== $claim['workspace'] ) {
			$routing_input['workspace'] = $workspace->to_array();
		}
		$context = array(
			'workspace'          => $claim['workspace'],
			'owner'              => $owner,
			'principal'          => $person,
			'conversation_store' => $store,
		);
		$routing = agents_chat_routing_context( $routing_input, $context, $start_thread );
		if ( ! is_array( $routing ) ) {
			return $routing ?? new \WP_Error( 'agents_send_invalid_target', 'The target conversation could not be routed.' );
		}
		$routing_input['principal']              = $person->to_array();
		$routing_input['_agents_send_as_person'] = true;
		$message_id                              = WP_Agent_Chat_Run_Control::generate_run_id( 'send_' );
		$result                                  = agents_chat_route_message( $routing_input, $context, $routing, array(
			'agent'        => $sender['agent'],
			'session_id'   => $sender['session_id'],
			'run_id'       => $claim['run_id'],
			'hops'         => $sender['hops'],
			'chain'        => $sender['chain'],
			'message_id'   => $message_id,
			'start_thread' => $start_thread,
			'title'        => trim( agents_chat_optional_string( $input['title'] ?? null ) ?? '' ),
		) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$receipt = array( 'message_id' => $message_id ) + array_intersect_key( $result, array(
			'session_id'         => true,
			'message_session_id' => true,
			'responders'         => true,
		) );
		$saved   = $receipt;
		return $receipt;
	} finally {
		WP_Agent_Chat_Run_Control::send_receipt( $claim['run_id'], $claim['token'], $sender['agent'], $claim['workspace'], $key, $target, $saved );
	}
}

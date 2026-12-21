<?php
/**
 * Ordered response-policy dispatch for chat conversations.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Connectors;

use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\AI\WP_Agent_Message;
use AgentsAPI\AI\WP_Agent_Run_Outcome;
use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Owner_Access;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Member_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Sessions;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;
use AgentsAPI\Core\Database\Chat\WP_Agent_Response_Policy;
use AgentsAPI\Core\Database\Chat\WP_Agent_Response_Router;

use function AgentsAPI\Core\Database\Chat\agents_member_store_unavailable;

defined( 'ABSPATH' ) || exit;

/** @return array<string,mixed> */
function agents_chat_mentions_schema(): array {
	return array(
		'type'        => 'array',
		'description' => 'Structured addressees. Use a registered agent slug or a WordPress user ID.',
		'items'       => array(
			'type'       => 'object',
			'required'   => array( 'type', 'id' ),
			'properties' => array(
				'type' => array(
					'type' => 'string',
					'enum' => array( 'agent', 'user' ),
				),
				'id'   => array( 'type' => array( 'string', 'integer' ) ),
			),
		),
	);
}

/**
 * Normalize structured mentions; authored text is never parsed for addressees.
 *
 * @return list<array{type:string,id:string}>
 */
function agents_chat_mentions( mixed $value ): array {
	$mentions = array();
	foreach ( is_array( $value ) ? $value : array() as $entry ) {
		$type = is_array( $entry ) ? $entry['type'] ?? null : null;
		$id   = is_array( $entry ) ? $entry['id'] ?? null : null;
		if ( in_array( $type, array( 'agent', 'user' ), true ) && ( is_string( $id ) || is_int( $id ) ) && WP_Agent_Response_Policy::is_member( $type . ':' . $id ) ) {
			$mentions[] = array(
				'type' => $type,
				'id'   => (string) $id,
			);
		}
	}
	return $mentions;
}

/**
 * Resolve the explicit roster only after verifying session access.
 *
 * @param array<mixed> $input Chat input.
 * @param array{workspace:?WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?WP_Agent_Execution_Principal,conversation_store:?WP_Agent_Conversation_Store} $context Trusted run context.
 * @return array{roster:list<array{member:string,policy?:array<string,mixed>}>,scope:array{type:string,id:string},members:WP_Agent_Conversation_Member_Store,messages:array<mixed>}|\WP_Error|null Null preserves the legacy single-agent path.
 */
function agents_chat_routing_context( array $input, array $context ) {
	$id    = agents_chat_optional_string( $input['session_id'] ?? null );
	$store = $context['conversation_store'];
	$owner = $context['owner'];
	if ( null === $id || null === $store || null === $owner || ! WP_Agent_Conversation_Member_Store::enabled() ) {
		return null;
	}
	$session = WP_Agent_Conversation_Sessions::get_owned_session( $store, $id, $context['workspace'] ?? agents_a2a_site_workspace(), $owner );
	if ( null === $session ) {
		return null; // The ordinary run claim will enforce ownership.
	}
	$members = new WP_Agent_Conversation_Member_Store();
	if ( ! $members->maybe_install_schema() ) {
		return agents_member_store_unavailable();
	}
	$scope  = null;
	$roster = $members->resolve( WP_Agent_Conversation_Member_Store::scopes( $owner, $id ), '', $scope );
	if ( null === $roster ) {
		return agents_member_store_unavailable();
	}
	if ( null === $scope ) {
		return null;
	}
	if ( ! is_array( $session['messages'] ?? null ) ) {
		return new \WP_Error( 'agents_chat_run_session_unreadable', 'The conversation transcript could not be read.' );
	}
	return array(
		'roster'   => $roster,
		'scope'    => $scope,
		'members'  => $members,
		'messages' => $session['messages'],
	);
}

/**
 * Derive prior speakers from server-attributed transcript metadata.
 *
 * @param array<mixed> $messages Transcript messages.
 * @return list<string>
 */
function agents_chat_transcript_authors( array $messages ): array {
	$authors = array();
	foreach ( $messages as $message ) {
		$metadata = is_array( $message ) && is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array();
		$slug     = agents_chat_optional_string( $metadata['agent_slug'] ?? null );
		$id       = agents_chat_optional_string( $metadata['author_id'] ?? null );
		$author   = null !== $slug ? 'agent:' . $slug : 'user:' . $id;
		if ( WP_Agent_Response_Policy::is_member( $author ) ) {
			$authors[] = $author;
		}
	}
	return $authors;
}

/**
 * Decide which registered and authorized agents may answer a message.
 *
 * @param array<mixed> $input Original chat input.
 * @param array{roster:list<array{member:string,policy?:array<string,mixed>}>,messages:array<mixed>} $routing Resolved roster and transcript.
 * @param array{author:string,mentions:list<array{type:string,id:string}>,roles?:list<string>,is_owner?:bool} $facts Trusted message facts.
 * @param int $depth Mention depth.
 * @return array{turns:list<array{agent_slug:string,run_id:string,judge:bool,depth:int}>,add:list<array{member:string,policy:array{respond:string}}>}
 */
function agents_chat_response_plan( array $input, array $routing, array $facts, int $depth ): array {
	$authors  = agents_chat_transcript_authors( $routing['messages'] );
	$decision = WP_Agent_Response_Router::decide( $routing['roster'], $facts + array( 'is_new_conversation' => array() === $routing['messages'] ), $authors, WP_Agent_Conversation_Member_Store::site_policy() );
	$turns    = array();
	$agents   = wp_get_agents();
	foreach ( $decision['responders'] as $slug ) {
		if ( ! isset( $agents[ $slug ] ) || ! agents_chat_permission( array( 'agent' => $slug ) + $input ) ) {
			continue;
		}
		$turns[] = array(
			'agent_slug' => $slug,
			'run_id'     => WP_Agent_Chat_Run_Control::generate_run_id(),
			'judge'      => true === ( $decision['decisions'][ $slug ]['judge'] ?? false ),
			'depth'      => $depth,
		);
	}
	$allowed = array_column( $turns, 'agent_slug' );
	$add     = array_values( array_filter( $decision['to_add'], static fn( array $entry ): bool => in_array( substr( $entry['member'], 6 ), $allowed, true ) ) );
	return array(
		'turns' => $turns,
		'add'   => $add,
	);
}

/**
 * Claim the first run before appending the inbound message and any joins.
 *
 * @param array<mixed> $input Chat input.
 * @param array{workspace:?WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?WP_Agent_Execution_Principal,conversation_store:?WP_Agent_Conversation_Store} $context Trusted run context.
 * @param array{roster:list<array{member:string,policy?:array<string,mixed>}>,scope:array{type:string,id:string},members:WP_Agent_Conversation_Member_Store,messages:array<mixed>} $routing Resolved routing context.
 * @return array<string,mixed>|\WP_Error
 */
function agents_chat_route_message( array $input, array $context, array $routing ) {
	$principal = $context['principal'];
	$is_agent  = $principal instanceof WP_Agent_Execution_Principal && WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source;
	$agent     = $is_agent ? WP_Agent_Channel_Owner_Access::principal_agent_slug( $principal ) : null;
	$user_id   = $principal instanceof WP_Agent_Execution_Principal && ! $is_agent ? $principal->acting_user_id : 0;
	$user      = $user_id > 0 && function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : null;
	$mentions  = agents_chat_mentions( $input['mentions'] ?? null );
	$facts     = array(
		'author'   => $is_agent ? 'agent:' . $agent : 'user:' . $user_id,
		'roles'    => $user instanceof \WP_User ? array_values( $user->roles ) : array(),
		'is_owner' => $principal instanceof WP_Agent_Execution_Principal && $principal->conversation_owner() === $context['owner'],
		'mentions' => $mentions,
	);
	$plan      = $is_agent && null === $agent ? array(
		'turns' => array(),
		'add'   => array(),
	) : agents_chat_response_plan( $input, $routing, $facts, 0 );

	$messages = WP_Agent_Default_Chat_Handler::input_messages( agents_chat_string_keyed_array( $input ) );
	if ( is_wp_error( $messages ) ) {
		return $messages;
	}
	foreach ( $messages as &$message ) {
		$message  = WP_Agent_Message::with_turn_author( $message, '', $user_id );
		$metadata = is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array();
		unset( $metadata['mentions'], $metadata['_agents_chat_run_id'] );
		if ( null !== $agent ) {
			$metadata['agent_slug'] = $agent;
		}
		if ( array() !== $mentions ) {
			$metadata['mentions'] = $mentions;
		}
		$message['metadata'] = $metadata;
	}
	unset( $message );
	$store = $context['conversation_store'];
	$id    = agents_chat_optional_string( $input['session_id'] ?? null );
	if ( null === $store || null === $id ) {
		return new \WP_Error( 'agents_chat_run_session_unreadable', 'No conversation session is available.' );
	}
	$prepare = static function () use ( $store, $id, $routing, $messages, $plan ) {
		if ( ! agents_chat_add_members( $routing, $plan['add'] ) ) {
			return agents_member_store_unavailable();
		}
		return $store->append_messages( $id, array_values( $messages ) )
			? null : new \WP_Error( 'agents_chat_transcript_write_failed', 'The conversation store rejected the message.' );
	};

	$input['run_id'] = agents_chat_optional_string( $input['run_id'] ?? null ) ?? WP_Agent_Chat_Run_Control::generate_run_id();
	if ( array() === $plan['turns'] ) {
		return agents_chat_run_claimed(
			$input,
			static fn() => $prepare() ?? array(
				'session_id'       => $input['session_id'],
				'reply'            => '',
				'responders'       => array(),
				'message_appended' => true,
			),
			$context
		);
	}

	$plan['turns'][0]['run_id'] = $input['run_id'];
	return agents_chat_run_responders( $input, $context, $plan['turns'], $prepare );
}

/**
 * Persist automatic joins in the scope that owns the effective roster.
 *
 * @param array{scope:array{type:string,id:string},members:WP_Agent_Conversation_Member_Store} $routing Routing context.
 * @param list<array{member:string,policy:array{respond:string}}> $add New members.
 */
function agents_chat_add_members( array $routing, array $add ): bool {
	foreach ( $add as $entry ) {
		if ( ! $routing['members']->update( $routing['scope']['type'], $routing['scope']['id'], $entry['member'], $entry['policy'], true ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Run synchronous responders in order; park the remaining plan on a pending run.
 *
 * @param array<mixed> $input Original transport input.
 * @param array{workspace:?WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?WP_Agent_Execution_Principal,conversation_store:?WP_Agent_Conversation_Store} $context Trusted run context.
 * @param list<array{agent_slug:string,run_id:string,judge:bool,depth:int}> $turns Ordered plan.
 * @param callable|null $prepare Write to execute when the first claim is held.
 * @return array<string,mixed>|\WP_Error
 */
function agents_chat_run_responders( array $input, array $context, array $turns, ?callable $prepare = null ) {
	$output     = array(
		'session_id' => $input['session_id'],
		'reply'      => '',
	);
	$responders = array();
	while ( array() !== $turns ) {
		$turn          = array_shift( $turns );
		$runtime_input = array_replace( $input, array(
			'agent'                  => $turn['agent_slug'],
			'run_id'                 => $turn['run_id'],
			'judge'                  => $turn['judge'],
			'_agents_routed_turn'    => true,
			'_agents_original_agent' => $input['agent'],
		) );
		$result        = agents_chat_dispatch_turn( $runtime_input, $context, $prepare );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$prepare = null;
		$status  = agents_chat_routed_status( $result );
		if ( WP_Agent_Chat_Run_Control::STATUS_QUEUED === $status ) {
			$result['status'] = WP_Agent_Run_Outcome::STATUS_PENDING;
		}
		$output       = array() === $responders ? $result + $output : $output;
		$responders[] = array(
			'agent_slug' => $turn['agent_slug'],
			'run_id'     => $turn['run_id'],
			'reply'      => $result['reply'] ?? '',
			'status'     => $status,
		);
		if ( ! WP_Agent_Chat_Run_Control::is_terminal_status( $status ) ) {
			$deferred = $input;
			unset( $deferred['conversation_store'], $deferred['message'], $deferred['input_messages'], $deferred['history'], $deferred['attachments'], $deferred['mentions'] );
			$principal = $context['principal'];
			$pending   = WP_Agent_Chat_Run_Control::continue_after_run( $turn['run_id'], $context['workspace'], array(
				'input'     => $deferred,
				'principal' => $principal?->to_array(),
				'turns'     => $turns,
				'turn'      => $turn,
				'user_id'   => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
			) );
			if ( is_wp_error( $pending ) ) {
				return $pending;
			}
			foreach ( $turns as $next ) {
				$responders[] = array(
					'agent_slug' => $next['agent_slug'],
					'run_id'     => $next['run_id'],
					'status'     => WP_Agent_Chat_Run_Control::STATUS_QUEUED,
				);
			}
			break;
		}
		if ( true === ( $result['declined'] ?? false ) && $turn['judge'] ) {
			$responders[ array_key_last( $responders ) ]['declined'] = true;
		}
		if ( WP_Agent_Chat_Run_Control::STATUS_COMPLETED === $status && empty( $result['declined'] ) ) {
			$turns = array_merge( $turns, agents_chat_reply_turns( $input, $context, $turn ) );
		}
		// Later turns consume the persisted transcript, not a second copy of the input.
		unset( $input['message'], $input['input_messages'], $input['history'], $input['attachments'], $input['mentions'] );
	}
	$output['session_id']       = $input['session_id'];
	$output['responders']       = $responders;
	$output['message_appended'] = true;
	return $output;
}

/** @param array<string,mixed> $result Runtime result. */
function agents_chat_routed_status( array $result ): string {
	return match ( $result['status'] ?? null ) {
		'queued', 'accepted' => WP_Agent_Chat_Run_Control::STATUS_QUEUED,
		default => WP_Agent_Run_Outcome::run_control_status( $result ),
	};
}

/**
 * Persist a reply-only handler's result before releasing the session claim.
 * Runtimes using claim-bound transcript writes already stamped their replies.
 *
 * @param array<mixed> $input Runtime input.
 * @param array{workspace:?WP_Agent_Workspace_Scope,conversation_store:?WP_Agent_Conversation_Store} $context Trusted run context.
 * @param array<string,mixed> $result Runtime result.
 * @return array<string,mixed>|\WP_Error
 */
function agents_chat_record_reply( array $input, array $context, array $result ) {
	if ( true === ( $input['judge'] ?? false ) && true === ( $result['declined'] ?? false ) ) {
		unset( $result['run_outcome'] );
		return array_replace( $result, array(
			'reply'     => '',
			'status'    => 'completed',
			'completed' => true,
			'messages'  => array(),
		) );
	}
	$reply = agents_chat_optional_string( $result['reply'] ?? null ) ?? '';
	if ( WP_Agent_Chat_Run_Control::STATUS_COMPLETED !== agents_chat_routed_status( $result ) || '' === $reply ) {
		return $result;
	}
	$store  = $context['conversation_store'];
	$id     = agents_chat_optional_string( $input['session_id'] ?? null );
	$run_id = agents_chat_optional_string( $input['run_id'] ?? null );
	$token  = agents_chat_optional_string( $input['_agents_run_claim_token'] ?? null );
	if ( null === $store || null === $id || null === $run_id || null === $token ) {
		return new \WP_Error( 'agents_chat_run_session_unreadable', 'The reply has no claimed conversation session.' );
	}
	$session  = $store->get_session( $id );
	$messages = is_array( $session['messages'] ?? null ) ? $session['messages'] : array();
	foreach ( $messages as $message ) {
		$metadata = is_array( $message ) && is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array();
		if ( is_array( $message ) && 'assistant' === ( $message['role'] ?? null ) && ( $metadata['_agents_chat_run_id'] ?? null ) === $run_id ) {
			return $result;
		}
	}
	$message = WP_Agent_Message::text( 'assistant', $reply, array( 'mentions' => agents_chat_mentions( $result['mentions'] ?? null ) ) );
	$write   = WP_Agent_Chat_Run_Control::append_run_messages( $run_id, $token, array( $message ), $context['workspace'], $store );
	return is_wp_error( $write ) ? $write : $result;
}

/**
 * Route structured mentions on assistant replies attributed to the completed run.
 *
 * @param array<mixed> $input Original chat input.
 * @param array{workspace:?WP_Agent_Workspace_Scope,owner:?array{type:string,key:string},principal:?WP_Agent_Execution_Principal,conversation_store:?WP_Agent_Conversation_Store} $context Trusted run context.
 * @param array{agent_slug:string,run_id:string,judge:bool,depth:int} $turn Previous turn.
 * @return list<array{agent_slug:string,run_id:string,judge:bool,depth:int}>
 */
function agents_chat_reply_turns( array $input, array $context, array $turn ): array {
	/** @param int $max_depth Maximum number of agent-to-agent hops after a user turn. */
	$max_depth = apply_filters( 'agents_chat_mention_depth_limit', 3 );
	if ( $turn['depth'] >= max( 0, $max_depth ) ) {
		return array();
	}
	$routing = agents_chat_routing_context( $input, $context );
	if ( ! is_array( $routing ) ) {
		return array();
	}
	$mentions = array();
	foreach ( $routing['messages'] as $message ) {
		if ( ! is_array( $message ) ) {
			continue;
		}
		$metadata = is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array();
		if ( 'assistant' === ( $message['role'] ?? null ) && ( $metadata['_agents_chat_run_id'] ?? null ) === $turn['run_id'] && ( $metadata['agent_slug'] ?? null ) === $turn['agent_slug'] ) {
			$mentions = array_merge( $mentions, agents_chat_mentions( $metadata['mentions'] ?? null ) );
		}
	}
	if ( array() === $mentions ) {
		return array();
	}
	$plan = agents_chat_response_plan( $input, $routing, array(
		'author'   => 'agent:' . $turn['agent_slug'],
		'mentions' => $mentions,
	), $turn['depth'] + 1 );
	return agents_chat_add_members( $routing, $plan['add'] ) ? $plan['turns'] : array();
}

/**
 * @param array<string,mixed> $run Completed run.
 * @param WP_Agent_Workspace_Scope|null $workspace Run workspace.
 * @param array{input:array<mixed>,principal:?array<string,mixed>,turns:list<array{agent_slug:string,run_id:string,judge:bool,depth:int}>,turn:array{agent_slug:string,run_id:string,judge:bool,depth:int},user_id:int} $continuation Private continuation.
 */
function agents_chat_resume_responders( array $run, ?WP_Agent_Workspace_Scope $workspace, array $continuation ): void {
	$input         = $continuation['input'];
	$previous_user = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
	try {
		$principal = agents_chat_principal_from_input( array( 'principal' => $continuation['principal'] ) );
		if ( ! $principal instanceof WP_Agent_Execution_Principal ) {
			return;
		}
		// Never inherit the WordPress capabilities of the runtime completing the previous claim.
		if ( function_exists( 'wp_set_current_user' ) ) {
			wp_set_current_user( $continuation['user_id'] );
		}
		$context = WP_Agent_Chat_Run_Control::context_from_input( array( 'principal' => $principal ) + $input, true );
		if ( is_wp_error( $context ) || ! is_array( agents_chat_routing_context( $input, $context ) ) ) {
			return;
		}
		$context['workspace'] = $workspace;
		$turns                = array_values( array_filter( $continuation['turns'], static fn( array $turn ): bool => agents_chat_permission( array( 'agent' => $turn['agent_slug'] ) + $input ) ) );
		if ( WP_Agent_Chat_Run_Control::STATUS_COMPLETED === $run['status'] ) {
			$turns = array_merge( $turns, agents_chat_reply_turns( $input, $context, $continuation['turn'] ) );
		}
		$result = agents_chat_run_responders( $input, $context, $turns );
		if ( is_wp_error( $result ) ) {
			do_action( 'agents_chat_dispatch_failed', $result->get_error_code(), $input );
		}
	} catch ( \Throwable $error ) {
		do_action( 'agents_chat_dispatch_failed', 'continuation_failed', $input );
	} finally {
		if ( function_exists( 'wp_set_current_user' ) ) {
			wp_set_current_user( $previous_user );
		}
	}
}

add_action( 'agents_chat_run_continue', __NAMESPACE__ . '\\agents_chat_resume_responders', 10, 3 );

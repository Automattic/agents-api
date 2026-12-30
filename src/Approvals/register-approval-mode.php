<?php
/**
 * Lets people set approval modes for themselves or for an agent they manage.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Approvals;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\AI\WP_Agent_Message;

use function AgentsAPI\AI\Auth\agents_access_admin_permission;

defined( 'ABSPATH' ) || exit;

const AGENTS_APPROVAL_MODE_ASK     = 'ask';
const AGENTS_APPROVAL_MODE_APPROVE = 'approve';
const AGENTS_APPROVAL_MODE_OPTION  = 'agents_api_approval_modes';

const AGENTS_AGENT_APPROVAL_MODE_OPTION_PREFIX = 'agents_api_agent_approval_mode_';

const AGENTS_GET_APPROVAL_MODE_ABILITY = 'agents/get-approval-mode';
const AGENTS_SET_APPROVAL_MODE_ABILITY = 'agents/set-approval-mode';

/**
 * The effective saved mode for a person on this site.
 *
 * @param int    $user_id Person.
 * @param string $agent   Agent, as pending actions name it.
 * @return string `ask` or `approve`.
 */
function agents_get_approval_mode( int $user_id, string $agent = '' ): string {
	return agents_get_approval_mode_with_source( $user_id, $agent )['mode'];
}

/**
 * Resolve a person's choice before falling back to the agent's mode or `ask`.
 *
 * @param int    $user_id Person.
 * @param string $agent   Agent, as pending actions name it.
 * @return array{mode:string,source:string}
 */
function agents_get_approval_mode_with_source( int $user_id, string $agent ): array {
	$modes = $user_id > 0 ? get_user_option( AGENTS_APPROVAL_MODE_OPTION, $user_id ) : null;
	$modes = is_array( $modes ) ? $modes : array();
	$mode  = $modes[ $agent ] ?? $modes[''] ?? null;
	if ( null !== $mode ) {
		return array(
			'mode'   => AGENTS_APPROVAL_MODE_APPROVE === $mode ? AGENTS_APPROVAL_MODE_APPROVE : AGENTS_APPROVAL_MODE_ASK,
			'source' => 'person',
		);
	}

	$mode = agents_get_agent_approval_mode( $agent );
	return array(
		'mode'   => $mode ?? AGENTS_APPROVAL_MODE_ASK,
		'source' => null === $mode ? 'default' : 'agent',
	);
}

/**
 * Read the site's mode for an agent, or null if none is saved.
 *
 * @param string $agent Agent slug.
 */
function agents_get_agent_approval_mode( string $agent ): ?string {
	$slug = sanitize_title( $agent );
	$mode = '' === $slug ? null : get_option( AGENTS_AGENT_APPROVAL_MODE_OPTION_PREFIX . $slug );
	return in_array( $mode, array( AGENTS_APPROVAL_MODE_ASK, AGENTS_APPROVAL_MODE_APPROVE ), true ) ? $mode : null;
}

add_action(
	'wp_agent_deleted',
	static function ( string $slug ): void {
		delete_option( AGENTS_AGENT_APPROVAL_MODE_OPTION_PREFIX . sanitize_title( $slug ) );
	}
);

/**
 * Save a person's mode on this site. Call it only for a choice that person made.
 *
 * @param int         $user_id Person.
 * @param string|null $mode    `ask`, `approve`, or null to forget the choice.
 * @param string      $agent   Agent, as pending actions name it, or '' for all agents.
 */
function agents_set_approval_mode( int $user_id, ?string $mode, string $agent = '' ): void {
	$modes = get_user_option( AGENTS_APPROVAL_MODE_OPTION, $user_id );
	$modes = is_array( $modes ) ? $modes : array();
	unset( $modes[ $agent ] );
	if ( null !== $mode ) {
		$modes[ $agent ] = AGENTS_APPROVAL_MODE_APPROVE === $mode ? AGENTS_APPROVAL_MODE_APPROVE : AGENTS_APPROVAL_MODE_ASK;
	}
	update_user_option( $user_id, AGENTS_APPROVAL_MODE_OPTION, $modes );
}

/**
 * Approve an action just saved in the built-in store, when the person it was raised for has that on.
 *
 * It goes through the built-in resolver as that person, so their permissions, the action's handler
 * and the audit trail apply as if they had accepted it.
 *
 * @param WP_Agent_Pending_Action           $action    Saved action.
 * @param WP_Agent_Execution_Principal|null $principal Who the agent is answering. Defaults to the running ability call's;
 *                                                     pass it when raising an action outside one.
 * @return array{result:mixed}|null What applying it returned, which can be a WP_Error. Null when
 *                                  the action is still waiting for a decision.
 */
function agents_maybe_approve_pending_action( WP_Agent_Pending_Action $action, ?WP_Agent_Execution_Principal $principal = null ): ?array {
	$store    = agents_get_pending_action_store();
	$resolver = agents_get_pending_action_resolver();
	$record   = $store instanceof WP_Agent_Table_Pending_Action_Store ? $store->find( $action->get_action_id() ) : null;
	if ( null === $record || ! $resolver instanceof WP_Agent_Default_Pending_Action_Resolver ) {
		return null;
	}
	$person = get_current_user_id();
	if ( $person <= 0 || $record['user_id'] !== $person ) {
		return null;
	}
	// Someone else can be talking to an agent that runs as this person, such as through a connector.
	$principal ??= WP_Agent_Ability_Dispatcher::current_model_principal();
	if ( null !== $principal?->actor_type && ( 'user' !== $principal->actor_type || (string) $person !== $principal->actor_key ) ) {
		return null;
	}

	$action = $record['action'];
	/**
	 * Filters whether an action always waits for a person, whatever their approval mode.
	 *
	 * @param bool                    $always_ask Whether the action's metadata has `always_ask` set to true.
	 * @param WP_Agent_Pending_Action $action     Action.
	 */
	if ( false !== apply_filters( 'agents_api_pending_action_always_ask', true === ( $action->get_metadata()['always_ask'] ?? null ), $action ) ) {
		return null;
	}
	/**
	 * Filters whether to ask a person about an action or approve it for them.
	 *
	 * For hosts with their own setting, such as one per conversation or per kind of action. Return
	 * only a choice the person made, never one from a model or from ability input.
	 *
	 * @param string                  $mode   Effective saved mode, `ask` or `approve`. Only `approve` approves.
	 * @param WP_Agent_Pending_Action $action Action.
	 * @param int                     $person Person the action was raised for, who is the current user.
	 */
	if ( AGENTS_APPROVAL_MODE_APPROVE !== apply_filters( 'agents_api_approval_mode', agents_get_approval_mode( $person, (string) $action->get_agent() ), $action, $person ) ) {
		return null;
	}

	$result = $resolver->resolve_pending_action( $action->get_action_id(), WP_Agent_Approval_Decision::accepted(), WP_Agent_Resolution_Actor::automatic( $person ) );
	// Refused, for example because this person may not run it. Someone else may still decide.
	$waiting = is_wp_error( $result ) && WP_Agent_Pending_Action_Status::PENDING === ( $store->find( $action->get_action_id() ) ?? $record )['action']->get_status();

	return $waiting ? null : array( 'result' => $result );
}

/**
 * Validate the agent for an agent-scoped approval mode.
 *
 * @param array<string,mixed> $input Ability input.
 * @return string|\WP_Error
 */
function agents_approval_mode_agent_input( array $input ) {
	$agent = sanitize_title( agents_pending_action_string_input( $input, 'agent' ) );
	if ( '' === $agent ) {
		return new \WP_Error( 'agents_approval_mode_invalid_agent', 'agent must be a non-empty string.' );
	}
	if ( ! \WP_Agents_Registry::get_instance()?->is_registered( $agent ) ) {
		return new \WP_Error( 'agents_approval_mode_unknown_agent', sprintf( 'Agent "%s" is not registered.', $agent ) );
	}

	return $agent;
}

/**
 * Ability callback: read the person's effective mode or the agent's own mode.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array{mode:string,source?:string}|\WP_Error
 */
function agents_get_approval_mode_ability( array $input = array() ) {
	if ( 'agent' === ( $input['scope'] ?? 'person' ) ) {
		$agent = agents_approval_mode_agent_input( $input );
		return is_wp_error( $agent ) ? $agent : array( 'mode' => agents_get_agent_approval_mode( $agent ) ?? AGENTS_APPROVAL_MODE_ASK );
	}

	return agents_get_approval_mode_with_source( get_current_user_id(), agents_pending_action_string_input( $input, 'agent' ) );
}

/**
 * Ability callback: save a mode for the person or for the agent.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array{mode:string}|\WP_Error
 */
function agents_set_approval_mode_ability( array $input ) {
	$mode = AGENTS_APPROVAL_MODE_APPROVE === ( $input['mode'] ?? null ) ? AGENTS_APPROVAL_MODE_APPROVE : AGENTS_APPROVAL_MODE_ASK;
	if ( 'agent' === ( $input['scope'] ?? 'person' ) ) {
		$agent = agents_approval_mode_agent_input( $input );
		if ( is_wp_error( $agent ) ) {
			return $agent;
		}
		update_option( AGENTS_AGENT_APPROVAL_MODE_OPTION_PREFIX . $agent, $mode, false );
		return array( 'mode' => agents_get_agent_approval_mode( $agent ) ?? AGENTS_APPROVAL_MODE_ASK );
	}

	$agent = agents_pending_action_string_input( $input, 'agent' );
	agents_set_approval_mode( get_current_user_id(), $mode, $agent );
	return array( 'mode' => agents_get_approval_mode( get_current_user_id(), $agent ) );
}

/**
 * Settle a tool or ability result that asks for approval, when the person has that approved for them.
 *
 * Covers plugins that save an action themselves and return its `approval_required` envelope.
 * `WP_Agent_Ability_Dispatcher::dispatch_for_model()` does this already; a runtime that runs tools
 * another way calls it on each result.
 *
 * @param mixed                             $result    Result.
 * @param WP_Agent_Execution_Principal|null $principal See `agents_maybe_approve_pending_action()`.
 * @return mixed What applying the action returned, which can be a WP_Error, or `$result` unchanged.
 */
function agents_maybe_approve_result( $result, ?WP_Agent_Execution_Principal $principal = null ) {
	$payload = is_array( $result ) && WP_Agent_Message::TYPE_APPROVAL_REQUIRED === ( $result['type'] ?? null ) ? ( $result['payload'] ?? null ) : null;
	$id      = is_array( $payload ) ? ( $payload['action_id'] ?? null ) : null;
	$action  = is_string( $id ) ? agents_get_pending_action_store()?->get( $id ) : null;
	$settled = null === $action ? null : agents_maybe_approve_pending_action( $action, $principal );

	return null === $settled ? $result : $settled['result'];
}

add_action(
	'wp_abilities_api_init',
	static function (): void {
		$agent                               = array(
			'type'        => 'string',
			'description' => 'Agent, as pending actions name it. Required for agent scope. Omit for a personal choice for all agents.',
			'default'     => '',
		);
		$mode                                = array(
			'type'        => 'string',
			'enum'        => array( AGENTS_APPROVAL_MODE_ASK, AGENTS_APPROVAL_MODE_APPROVE ),
			'description' => 'Ask about each action, or approve them automatically.',
		);
		$scope                               = array(
			'type'        => 'string',
			'enum'        => array( 'person', 'agent' ),
			'description' => 'Choose a personal mode or a mode for everyone who uses the named agent.',
			'default'     => 'person',
		);
		$output                              = array(
			'type'       => 'object',
			'required'   => array( 'mode' ),
			'properties' => array( 'mode' => $mode ),
		);
		$read_output                         = $output;
		$read_output['properties']['source'] = array(
			'type'        => 'string',
			'enum'        => array( 'person', 'agent', 'default' ),
			'description' => 'Where the effective mode came from, returned for person scope.',
		);
		$permission                          = static fn( ?array $input = null ): bool => null === WP_Agent_Ability_Dispatcher::current_model_call()
			&& null !== agents_pending_action_execution_principal()
			&& agents_pending_action_viewer()['person'] > 0
			&& ( 'agent' !== ( $input['scope'] ?? 'person' ) || agents_access_admin_permission( array( 'agent' => $input['agent'] ?? '' ) ) );

		if ( ! wp_has_ability( AGENTS_GET_APPROVAL_MODE_ABILITY ) ) {
			wp_register_ability(
				AGENTS_GET_APPROVAL_MODE_ABILITY,
				array(
					'label'               => 'Get Approval Mode',
					'description'         => 'Read the effective approval mode for the signed-in person or the mode set for an agent. Agents cannot read this.',
					'category'            => 'agents-api',
					'input_schema'        => array(
						'type'       => 'object',
						'default'    => array(),
						'properties' => array(
							'agent' => $agent,
							'scope' => $scope,
						),
					),
					'output_schema'       => $read_output,
					'execute_callback'    => __NAMESPACE__ . '\\agents_get_approval_mode_ability',
					'permission_callback' => $permission,
					'meta'                => array(
						'show_in_rest' => true,
						'annotations'  => array(
							'readonly'    => true,
							'destructive' => false,
							'idempotent'  => true,
						),
					),
				)
			);
		}
		if ( ! wp_has_ability( AGENTS_SET_APPROVAL_MODE_ABILITY ) ) {
			wp_register_ability(
				AGENTS_SET_APPROVAL_MODE_ABILITY,
				array(
					'label'               => 'Set Approval Mode',
					'description'         => 'Choose an approval mode for the signed-in person or for everyone who uses an agent. Agents cannot change this.',
					'category'            => 'agents-api',
					'input_schema'        => array(
						'type'                 => 'object',
						'required'             => array( 'mode' ),
						'additionalProperties' => false,
						'properties'           => array(
							'mode'  => $mode,
							'agent' => $agent,
							'scope' => $scope,
						),
					),
					'output_schema'       => $output,
					'execute_callback'    => __NAMESPACE__ . '\\agents_set_approval_mode_ability',
					'permission_callback' => $permission,
					'meta'                => array(
						'show_in_rest' => true,
						'annotations'  => array(
							'readonly'    => false,
							'destructive' => false,
							'idempotent'  => true,
						),
					),
				)
			);
		}
	}
);

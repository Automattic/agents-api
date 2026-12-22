<?php
/**
 * Built-in pending action resolver.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Approvals;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Lifecycle_Bridge;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\AI\WP_Agent_Message;

defined( 'ABSPATH' ) || exit;

/**
 * Decides actions kept in the built-in store and applies accepted ones once.
 *
 * Handlers come from the `wp_agent_pending_action_handlers` filter, keyed by
 * action kind. A gated ability call needs none: accepting it runs the ability.
 *
 * @phpstan-import-type PendingActionRecord from WP_Agent_Table_Pending_Action_Store
 */
final class WP_Agent_Default_Pending_Action_Resolver implements WP_Agent_Pending_Action_Resolver {

	/**
	 * Resolve actions kept in a store.
	 *
	 * @param WP_Agent_Table_Pending_Action_Store $store Store.
	 */
	public function __construct( private WP_Agent_Table_Pending_Action_Store $store ) {}

	/** {@inheritDoc} */
	public function resolve_pending_action( string $pending_action_id, WP_Agent_Approval_Decision $decision, WP_Agent_Resolution_Actor $actor, array $payload = array(), array $context = array() ): mixed {
		$person = self::person_id( $actor );
		$record = $this->store->find( $pending_action_id );
		if ( null === $record || $person <= 0 || ( $record['user_id'] !== $person && ! current_user_can( 'manage_options' ) ) ) {
			return new \WP_Error( 'agents_pending_action_not_found', 'There is no such pending action that you may decide.', array( 'status' => 404 ) );
		}

		$action  = $record['action'];
		$handler = self::handler( $action->get_kind() );
		if ( WP_Agent_Pending_Action_Status::PENDING !== $action->get_status() ) {
			return self::not_pending_error( $action->get_status() );
		}
		if ( null === $handler && '' === $record['ability_name'] ) {
			return new \WP_Error( 'agents_pending_action_no_handler', sprintf( 'No handler is registered for the action kind "%s". Add one with the wp_agent_pending_action_handlers filter. The action is still pending.', $action->get_kind() ), array( 'status' => 501 ) );
		}
		if ( null !== $handler && ! $handler->can_resolve_pending_action( $action, $decision, $payload, $context ) ) {
			return self::forbidden_error();
		}

		$metadata = array( 'actor' => $actor->to_array() );
		$resolver = 'user:' . $person;
		if ( ! $decision->is_accepted() ) {
			return $this->reject( $action, $decision, $handler, $resolver, $metadata, $payload, $context );
		}

		$ability = null;
		if ( null === $handler ) {
			$ability = wp_has_ability( $record['ability_name'] ) ? wp_get_ability( $record['ability_name'] ) : null;
			if ( null === $ability ) {
				return new \WP_Error( 'agents_pending_action_ability_missing', sprintf( 'The ability "%s" is not registered. The action is still pending.', $record['ability_name'] ), array( 'status' => 501 ) );
			}
			// Execution checks this again. Asking first keeps the action pending for someone who may run it.
			$input = $ability->normalize_input( $action->get_apply_input() );
			if ( ! is_wp_error( $input ) && true === $ability->validate_input( $input ) && true !== $ability->check_permissions( $input ) ) {
				return self::forbidden_error();
			}
		}

		$claim = $this->store->claim( $action->get_action_id(), WP_Agent_Pending_Action_Status::APPLYING, $resolver, $metadata );
		if ( null === $claim ) {
			return $this->lost_claim_error( $action->get_action_id() );
		}

		$receipt = new WP_Agent_Pending_Action_Receipt( $action->get_action_id(), '' !== $record['ability_name'] ? $record['ability_name'] : $action->get_kind(), $action->get_apply_input(), $resolver );
		try {
			$result = WP_Agent_Ability_Lifecycle_Bridge::run_approved(
				$receipt,
				static fn() => null !== $ability
					? $ability->execute( $action->get_apply_input() )
					: $handler->handle_pending_action( $action, $decision, $payload, array( 'receipt' => $receipt ) + $context )
			);
			$error  = self::apply_error( $result );
		} catch ( \Throwable $thrown ) {
			$result = null;
			$error  = '' !== $thrown->getMessage() ? $thrown->getMessage() : get_class( $thrown );
		}

		$recorded = $this->store->finish( $claim, null === $error ? WP_Agent_Pending_Action_Status::ACCEPTED : WP_Agent_Pending_Action_Status::FAILED, null === $error ? $result : null, $error, $metadata );
		if ( null !== $error ) {
			return new \WP_Error( 'agents_pending_action_apply_failed', 'The action was approved but applying it failed: ' . $error, array( 'status' => 500 ) );
		}
		if ( ! $recorded ) {
			return new \WP_Error( 'agents_pending_action_not_recorded', 'The action was applied but its result could not be saved. It will not be applied again.', array( 'status' => 500 ) );
		}
		return $result;
	}

	/**
	 * Whether a person may see an action: they raised it, or they may decide it.
	 *
	 * @param PendingActionRecord $record  Stored action.
	 * @param int                 $person  Person asking.
	 * @param bool                $manages Whether they can manage the site.
	 */
	public static function can_view( array $record, int $person, bool $manages ): bool {
		if ( $person > 0 && $record['user_id'] === $person ) {
			return true;
		}
		if ( ! $manages ) {
			return false;
		}
		$handler = self::handler( $record['action']->get_kind() );
		return null === $handler
			|| $handler->can_resolve_pending_action( $record['action'], WP_Agent_Approval_Decision::accepted() )
			|| $handler->can_resolve_pending_action( $record['action'], WP_Agent_Approval_Decision::rejected() );
	}

	/**
	 * The signed-in person behind a resolution, or 0 for agents, tokens, automation and visitors.
	 *
	 * @param WP_Agent_Resolution_Actor $actor Authenticated actor.
	 */
	public static function person_id( WP_Agent_Resolution_Actor $actor ): int {
		$user_id = $actor->acting_user_id;
		return $user_id > 0
			&& ! $actor->autonomous
			&& WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN !== $actor->auth_source
			&& WP_Agent_Execution_Principal::OWNER_TYPE_USER === $actor->actor_type
			&& (string) $user_id === $actor->actor_key
			&& get_current_user_id() === $user_id ? $user_id : 0;
	}

	/**
	 * Record a rejection, then tell the handler. Nothing is applied.
	 *
	 * @param WP_Agent_Pending_Action              $action   Action.
	 * @param WP_Agent_Approval_Decision           $decision Rejection.
	 * @param WP_Agent_Pending_Action_Handler|null $handler  Handler for the kind.
	 * @param string                               $resolver Who rejected it.
	 * @param array<string,mixed>                  $metadata Private audit data.
	 * @param array<mixed>                         $payload  Decision payload.
	 * @param array<mixed>                         $context  Caller context.
	 */
	private function reject( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, ?WP_Agent_Pending_Action_Handler $handler, string $resolver, array $metadata, array $payload, array $context ): mixed {
		$claim = $this->store->claim( $action->get_action_id(), WP_Agent_Pending_Action_Status::REJECTED, $resolver, $metadata );
		if ( null === $claim ) {
			return $this->lost_claim_error( $action->get_action_id() );
		}
		if ( null === $handler ) {
			return null;
		}

		unset( $context['receipt'] );
		try {
			$result = $handler->handle_pending_action( $action, $decision, $payload, $context );
			$error  = self::apply_error( $result );
		} catch ( \Throwable $thrown ) {
			$result = null;
			$error  = '' !== $thrown->getMessage() ? $thrown->getMessage() : get_class( $thrown );
		}
		$this->store->finish( $claim, WP_Agent_Pending_Action_Status::REJECTED, null === $error ? $result : null, $error, $metadata );
		return null === $error ? $result : new \WP_Error( 'agents_pending_action_reject_handler_failed', 'The action was rejected, but its handler failed: ' . $error, array( 'status' => 500 ) );
	}

	/**
	 * Get the handler for an action kind.
	 *
	 * @param string $kind Action kind.
	 */
	private static function handler( string $kind ): ?WP_Agent_Pending_Action_Handler {
		/**
		 * Filters the handlers that apply or reject pending actions.
		 *
		 * @param array<string,WP_Agent_Pending_Action_Handler> $handlers Handlers keyed by action kind.
		 */
		$handlers = apply_filters( 'wp_agent_pending_action_handlers', array() );
		$handler  = $handlers[ $kind ] ?? null;
		return $handler instanceof WP_Agent_Pending_Action_Handler ? $handler : null;
	}

	/**
	 * Read the failure out of a handler or ability result.
	 *
	 * @param mixed $result Result.
	 * @return string|null Null when it succeeded.
	 */
	private static function apply_error( mixed $result ): ?string {
		if ( is_wp_error( $result ) ) {
			return '' !== $result->get_error_message() ? $result->get_error_message() : (string) $result->get_error_code();
		}
		if ( ! is_array( $result ) ) {
			return null;
		}
		if ( WP_Agent_Message::TYPE_APPROVAL_REQUIRED === ( $result['type'] ?? null ) ) {
			return 'The approved call was sent for approval again instead of running.';
		}
		if ( false === ( $result['success'] ?? null ) ) {
			return is_string( $result['error'] ?? null ) && '' !== $result['error'] ? $result['error'] : 'The operation reported a failure.';
		}
		return null;
	}

	/**
	 * Explain why a claim failed.
	 *
	 * @param string $action_id Action ID.
	 */
	private function lost_claim_error( string $action_id ): \WP_Error {
		$record = $this->store->find( $action_id );
		$status = null === $record ? WP_Agent_Pending_Action_Status::PENDING : $record['action']->get_status();
		return WP_Agent_Pending_Action_Status::PENDING === $status
			? new \WP_Error( 'agents_pending_action_not_recorded', 'The decision could not be saved, so nothing was applied.', array( 'status' => 500 ) )
			: self::not_pending_error( $status );
	}

	/**
	 * Refuse a decision on an action that is no longer pending.
	 *
	 * @param string $status Current status.
	 */
	private static function not_pending_error( string $status ): \WP_Error {
		return WP_Agent_Pending_Action_Status::EXPIRED === $status
			? new \WP_Error( 'agents_pending_action_expired', 'The action expired before it was decided.', array( 'status' => 410 ) )
			: new \WP_Error( 'agents_pending_action_already_resolved', sprintf( 'The action was already decided. Its status is "%s".', $status ), array( 'status' => 409 ) );
	}

	/** Refuse a person who may not decide this action. */
	private static function forbidden_error(): \WP_Error {
		return new \WP_Error( 'agents_pending_action_forbidden', 'You may not decide this action. It is still pending.', array( 'status' => 403 ) );
	}
}

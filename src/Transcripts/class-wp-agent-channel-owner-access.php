<?php
/**
 * Participation-based authorization for channel-owned sessions.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\AI\WP_Agent_Execution_Principal;

final class WP_Agent_Channel_Owner_Access implements WP_Agent_Conversation_Owner_Access {
	public const OWNER_TYPE        = 'channel';
	public const RECORD_CAPABILITY = 'agents_record_conversations';

	public function owner_type(): string {
		return self::OWNER_TYPE;
	}

	/** @param array{type:string,key:string} $owner Canonical owner. */
	public function can_read( WP_Agent_Execution_Principal $principal, array $owner ): bool {
		$store = self::store();
		$id    = (int) $owner['key'];
		if ( null === $store || $id < 1 || (string) $id !== $owner['key'] ) {
			return false;
		}
		$channel = $store->get_channel( $id );
		if ( null === $channel ) {
			return false;
		}
		$connector = agents_conversation_sessions_string_value( $channel['connector'] );
		return self::can_record() || $store->has_participant( $id, self::identities( $principal )[ $connector ] ?? array() );
	}

	/** @param array{type:string,key:string} $owner Canonical owner. */
	public function can_append( WP_Agent_Execution_Principal $principal, array $owner ): bool {
		return $this->can_read( $principal, $owner );
	}

	public static function store(): ?WP_Agent_Channel_Store {
		return 'table' === agents_api_default_conversation_store_backend() && WP_Agent_Channel_Store::SCHEMA_VERSION === get_option( WP_Agent_Channel_Store::SCHEMA_VERSION_OPTION )
			? new WP_Agent_Channel_Store()
			: null;
	}

	public static function can_record(): bool {
		return function_exists( 'current_user_can' ) && current_user_can( self::RECORD_CAPABILITY );
	}

	/** @return array<string,list<string>> IDs grouped by connector. */
	public static function identities( WP_Agent_Execution_Principal $principal ): array {
		$user_id = $principal->acting_user_id;
		if ( $user_id <= 0 ) {
			return array();
		}
		/**
		 * Filter the current linked external identities of a WordPress user.
		 *
		 * @param mixed $links List of arrays with string connector and external_user_id fields.
		 * @param int   $user_id WordPress user ID.
		 */
		$links = apply_filters( 'agents_api_identity_links', array(), $user_id );
		$ids   = array( '' => array( 'wp:' . $user_id ) );
		foreach ( is_array( $links ) ? $links : array() as $link ) {
			if ( ! is_array( $link ) ) {
				continue;
			}
			$connector = $link['connector'] ?? null;
			$id        = $link['external_user_id'] ?? null;
			if ( is_string( $connector ) && '' !== $connector && trim( $connector ) === $connector && is_string( $id ) && '' !== $id && trim( $id ) === $id ) {
				$ids[ $connector ][] = $id;
			}
		}
		return $ids;
	}
}

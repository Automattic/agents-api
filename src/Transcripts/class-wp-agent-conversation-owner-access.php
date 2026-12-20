<?php
/**
 * Authorization contract for shared conversation owners.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\AI\WP_Agent_Execution_Principal;

interface WP_Agent_Conversation_Owner_Access {
	public function owner_type(): string;

	/** @param array{type:string,key:string} $owner Canonical owner. */
	public function can_read( WP_Agent_Execution_Principal $principal, array $owner ): bool;

	/** @param array{type:string,key:string} $owner Canonical owner. */
	public function can_append( WP_Agent_Execution_Principal $principal, array $owner ): bool;
}

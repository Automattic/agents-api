<?php
/**
 * Registration for the built-in access store.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Provide the built-in store when no host supplies one.
 *
 * Many hosts return an access store they are given and add their own only when
 * there is none. Ask them first, or the built-in store would replace theirs.
 *
 * @param mixed $store   Store found so far.
 * @param mixed $context Request context.
 * @return mixed
 */
function agents_api_default_access_store( $store, $context = array() ) {
	static $asking_hosts = false;
	if ( $asking_hosts || $store instanceof \WP_Agent_Access_Store ) {
		return $store;
	}
	// Without a database there is nowhere to keep grants.
	if ( ! ( $GLOBALS['wpdb'] ?? null ) instanceof \wpdb ) {
		return $store;
	}

	/**
	 * Filter whether a built-in store is used when no host supplies one.
	 *
	 * @param bool   $enabled Whether to use the built-in store.
	 * @param string $name    Store name: 'access' for agent access grants.
	 */
	if ( ! apply_filters( 'agents_api_enable_default_store', true, 'access' ) ) {
		return $store;
	}

	$asking_hosts = true;
	try {
		$host_store = apply_filters( 'wp_agent_access_store', $store, $context );
	} finally {
		$asking_hosts = false;
	}
	return $host_store instanceof \WP_Agent_Access_Store ? $host_store : new \WP_Agent_Table_Access_Store();
}
add_filter( 'wp_agent_access_store', __NAMESPACE__ . '\\agents_api_default_access_store', 5, 2 );

// Grants go with the account even while another store is in use, so turning this one back on can't restore them.
$agents_api_delete_user_grants = static function ( int $user_id ): void {
	( new \WP_Agent_Table_Access_Store() )->delete_user_grants( $user_id );
};
add_action( 'deleted_user', $agents_api_delete_user_grants );
// WordPress switches to the site before this action.
add_action( 'remove_user_from_blog', $agents_api_delete_user_grants );
add_action(
	'wpmu_delete_user',
	static function ( int $user_id ): void {
		( new \WP_Agent_Table_Access_Store() )->delete_user_grants_on_network( $user_id );
	}
);

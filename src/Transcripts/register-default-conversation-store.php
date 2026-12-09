<?php
/**
 * Opt-in registration for the built-in default conversation stores.
 *
 * The substrate ships two store classes dormant. A consumer picks one with a
 * single filter:
 *
 *     // wp_posts + wp_postmeta (the `agents_api_session` post type).
 *     add_filter( 'agents_api_enable_default_conversation_store', fn() => 'posts' );
 *     // `true` is the same as 'posts'.
 *     add_filter( 'agents_api_enable_default_conversation_store', '__return_true' );
 *
 *     // One per-site `{$wpdb->prefix}agents_api_sessions` table.
 *     add_filter( 'agents_api_enable_default_conversation_store', fn() => 'table' );
 *
 * The selected store is provided as a *fallback* on
 * `wp_agent_conversation_store` (priority 5), so a host store registered at the
 * default priority always wins. The post type is registered only for 'posts';
 * the table schema is installed only for 'table'. When not enabled (the
 * default), nothing is registered and a vanilla install is unchanged.
 *
 * The `wp agents sessions migrate` WP-CLI command is always available so a site
 * can move existing posts into the table after switching backends.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

defined( 'ABSPATH' ) || exit;

/**
 * Selected built-in conversation store backend.
 *
 * @return string 'posts', 'table', or '' when no built-in store is enabled.
 */
function agents_api_default_conversation_store_backend(): string {
	if ( ! function_exists( 'apply_filters' ) ) {
		return '';
	}
	$selected = apply_filters( 'agents_api_enable_default_conversation_store', false );
	if ( true === $selected || 'posts' === $selected ) {
		return 'posts';
	}
	if ( 'table' === $selected ) {
		return 'table';
	}
	return '';
}

/**
 * Whether a built-in default conversation store is enabled.
 *
 * @return bool
 */
function agents_api_default_conversation_store_enabled(): bool {
	return '' !== agents_api_default_conversation_store_backend();
}

if ( function_exists( 'add_action' ) ) {
	add_action(
		'init',
		static function (): void {
			$backend = agents_api_default_conversation_store_backend();
			if ( 'posts' === $backend ) {
				WP_Agent_Cpt_Conversation_Store::register_post_type();
			} elseif ( 'table' === $backend ) {
				( new WP_Agent_Table_Conversation_Store() )->maybe_install_schema();
			}
		},
		5
	);
}

if ( function_exists( 'add_filter' ) ) {
	add_filter(
		'wp_agent_conversation_store',
		static function ( $store ) {
			if ( $store instanceof WP_Agent_Conversation_Store ) {
				return $store;
			}
			$backend = agents_api_default_conversation_store_backend();
			if ( 'posts' === $backend ) {
				return new WP_Agent_Cpt_Conversation_Store();
			}
			if ( 'table' === $backend ) {
				$table_store = new WP_Agent_Table_Conversation_Store();
				$table_store->maybe_install_schema();
				return $table_store;
			}
			return $store;
		},
		5
	);
}

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
	\WP_CLI::add_command( 'agents sessions', WP_Agent_Sessions_CLI_Command::class );
}

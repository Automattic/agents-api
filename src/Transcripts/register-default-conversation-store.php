<?php
/**
 * Opt-in registration for the built-in default conversation stores.
 *
 * The substrate ships two store classes dormant. A consumer picks one with a
 * single filter:
 *
 *     // wp_posts + wp_postmeta (the `agents_api_session` post type).
 *     add_filter( 'agents_api_enable_default_conversation_store', fn() => 'posts' );
 *
 *     // One per-site `{$wpdb->prefix}agents_api_sessions` table.
 *     add_filter( 'agents_api_enable_default_conversation_store', fn() => 'table' );
 *
 * The selected store is provided as a *fallback* on
 * `wp_agent_conversation_store` (priority 5), so a host store registered at the
 * default priority always wins. The post type is registered only for 'posts';
 * the table schema is installed only for 'table'. When not enabled (the
 * default) or any other value, nothing is registered and a vanilla install is unchanged.
 *
 * Under 'table', session posts saved by the 'posts' backend move into the
 * table automatically, a batch per request, the way plugin schema upgrades
 * converge on first load after a deploy. `wp agents sessions migrate` runs the
 * same move in one pass.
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
	$selected = apply_filters( 'agents_api_enable_default_conversation_store', '' );
	if ( 'posts' === $selected ) {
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

/**
 * Move one batch of `agents_api_session` posts into the active table store.
 *
 * Gated by an autoloaded option: once nothing is left it holds 'done' and each
 * request pays one option read. Otherwise it holds the last processed post ID,
 * so posts that fail to migrate are skipped and left in place for
 * `wp agents sessions migrate` instead of being retried on every request.
 * Runs only while the table store is the active conversation store.
 *
 * @param int $limit Posts per batch.
 */
function agents_api_migrate_conversation_session_posts( int $limit = WP_Agent_Table_Conversation_Store::MIGRATION_BATCH_SIZE ): void {
	if ( function_exists( 'wp_installing' ) && wp_installing() ) {
		return;
	}
	$state = get_option( WP_Agent_Table_Conversation_Store::MIGRATION_OPTION, '0' );
	if ( 'done' === $state ) {
		return;
	}
	$target = apply_filters( 'wp_agent_conversation_store', null, array() );
	if ( ! $target instanceof WP_Agent_Table_Conversation_Store ) {
		return;
	}

	$result = ( new WP_Agent_Conversation_Store_Migrator( new WP_Agent_Cpt_Conversation_Store(), $target ) )
		->migrate_posts_to_table( false, is_numeric( $state ) ? (int) $state : 0, $limit );

	update_option( WP_Agent_Table_Conversation_Store::MIGRATION_OPTION, $result['found'] < $limit ? 'done' : (string) $result['last_id'], true );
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
	add_action(
		'init',
		static function (): void {
			if ( 'table' === agents_api_default_conversation_store_backend() ) {
				agents_api_migrate_conversation_session_posts();
			}
		},
		20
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

/**
 * Keep session transcripts out of Jetpack Sync.
 *
 * Sessions are per-owner data, not site content: `post_content` is the full
 * transcript (prompts, tool calls and tool output) and `post_title` is usually
 * the opening prompt. The post type is non-public, but Jetpack Sync copies
 * every post type it doesn't skip to WordPress.com, so on a Jetpack-connected
 * site each transcript would be replicated off-site and surface in places such
 * as Jetpack Stats' post labels.
 *
 * Returning true makes Sync send only a checksum stub (ID, modified dates and
 * the `jetpack_sync_blocked` status) instead of the post. A no-op on sites
 * without Jetpack, because nothing applies the filter there.
 *
 * @param bool  $prevent Whether another callback already blocked the post.
 * @param mixed $post    Post being synced.
 * @return bool
 */
function agents_api_prevent_session_jetpack_sync( $prevent, $post ): bool {
	if ( $prevent ) {
		return true;
	}
	return is_object( $post )
		&& isset( $post->post_type )
		&& WP_Agent_Cpt_Conversation_Store::POST_TYPE === $post->post_type;
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'jetpack_sync_prevent_sending_post_data', __NAMESPACE__ . '\\agents_api_prevent_session_jetpack_sync', 10, 2 );
}

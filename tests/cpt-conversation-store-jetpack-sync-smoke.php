<?php
/**
 * Smoke: agent session transcripts are kept out of Jetpack Sync.
 *
 * Run with: php tests/cpt-conversation-store-jetpack-sync-smoke.php
 *
 * @package AgentsAPI\Tests
 */

// phpcs:disable WordPress.Security.EscapeOutput -- CLI diagnostics.
require_once __DIR__ . '/agents-api-smoke-helpers.php';
agents_api_smoke_require_module();

$failures = array();
$passes   = 0;

echo "agents-api-cpt-conversation-store-jetpack-sync-smoke\n";

$session = (object) array(
	'ID'        => 1,
	'post_type' => AgentsAPI\Core\Database\Chat\WP_Agent_Cpt_Conversation_Store::POST_TYPE,
);
$post    = (object) array(
	'ID'        => 2,
	'post_type' => 'post',
);

agents_api_smoke_assert_equals( true, apply_filters( 'jetpack_sync_prevent_sending_post_data', false, $session ), 'session posts are blocked from Jetpack Sync', $failures, $passes );
agents_api_smoke_assert_equals( false, apply_filters( 'jetpack_sync_prevent_sending_post_data', false, $post ), 'ordinary posts still sync', $failures, $passes );
agents_api_smoke_assert_equals( true, apply_filters( 'jetpack_sync_prevent_sending_post_data', true, $post ), 'an earlier block is preserved', $failures, $passes );
agents_api_smoke_assert_equals( false, apply_filters( 'jetpack_sync_prevent_sending_post_data', false, null ), 'non-objects are left alone', $failures, $passes );

agents_api_smoke_finish( 'agents-api-cpt-conversation-store-jetpack-sync-smoke', $failures, $passes );

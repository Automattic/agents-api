<?php
/**
 * Table-driven checks for the pure conversation response router.
 *
 * @package AgentsAPI\Tests
 */

// phpcs:disable -- Standalone smoke harness.
require_once __DIR__ . '/agents-api-smoke-helpers.php';
require_once __DIR__ . '/../src/Transcripts/class-wp-agent-response-policy.php';
require_once __DIR__ . '/../src/Transcripts/class-wp-agent-response-router.php';

use AgentsAPI\Core\Database\Chat\WP_Agent_Response_Router;

$a = array( 'member' => 'agent:a', 'policy' => array( 'respond' => 'always', 'who' => array( 'user:1' ), 'other' => 'context' ) );
$b = array( 'member' => 'agent:b', 'policy' => array( 'respond' => 'mention' ) );
$mention = static fn ( string $id ): array => array( 'type' => 'agent', 'id' => $id );
$respond = array( 'outcome' => 'respond' );
$context = array( 'outcome' => 'context' );
$ignore = array( 'outcome' => 'ignore' );
$cases = array(
	'plain message' => array( array(), array( 'a' => $respond, 'b' => $ignore ), array( 'a' ) ),
	'directed at B' => array( array( 'mentions' => array( $mention( 'b' ) ) ), array( 'a' => $context, 'b' => $respond ), array( 'b' ) ),
	'both, in member rather than mention order' => array( array( 'mentions' => array( $mention( 'b' ), $mention( 'a' ) ) ), array( 'a' => $respond, 'b' => $respond ), array( 'a', 'b' ) ),
	'new C joins once' => array( array( 'mentions' => array( $mention( 'c' ), $mention( 'c' ) ) ), array( 'a' => $context, 'b' => $ignore, 'c' => $respond ), array( 'c' ), array( array( 'member' => 'agent:c', 'policy' => array( 'respond' => 'mention' ) ) ) ),
	'outside A audience' => array( array( 'author' => 'user:2', 'mentions' => array( $mention( 'a' ) ) ), array( 'a' => $ignore, 'b' => $ignore ), array() ),
	'agent reply without mention' => array( array( 'author' => 'agent:a' ), array( 'a' => $ignore, 'b' => $ignore ), array() ),
	'agent explicitly addresses B, never itself' => array( array( 'author' => 'agent:a', 'mentions' => array( $mention( 'a' ), $mention( 'b' ) ) ), array( 'a' => $ignore, 'b' => $respond ), array( 'b' ) ),
	'user mentions do not direct a message at another agent' => array( array( 'mentions' => array( array( 'type' => 'user', 'id' => 2 ) ) ), array( 'a' => $respond, 'b' => $ignore ), array( 'a' ) ),
);
$failures = array();
$passes = 0;
foreach ( $cases as $label => $case ) {
	$result = WP_Agent_Response_Router::decide( array( $a, $b ), $case[0] + array( 'author' => 'user:1' ), array( 'user:1' ) );
	agents_api_smoke_assert_equals( array( 'decisions' => $case[1], 'responders' => $case[2], 'to_add' => $case[3] ?? array() ), $result, $label, $failures, $passes );
}

$policies = array(
	'command-only start ignores a mention' => array( array( 'start' => 'command' ), array( 'is_new_conversation' => true, 'mentions' => array( $mention( 'a' ) ) ), $ignore ),
	'command starts a conversation' => array( array( 'start' => 'command' ), array( 'is_new_conversation' => true, 'is_command' => true ), $respond ),
	'judge defers when another person has spoken' => array( array( 'continue' => 'judge' ), array(), $respond + array( 'judge' => true ) ),
	'judge does not defer explicit messages' => array( array( 'continue' => 'judge' ), array( 'mentions' => array( $mention( 'a' ) ) ), $respond ),
	'starter continues' => array( array( 'continue' => 'starter' ), array( 'author' => 'user:2' ), $respond ),
	'participant is not necessarily the starter' => array( array( 'continue' => 'starter' ), array(), $context ),
	'participants continue' => array( array( 'continue' => 'participants' ), array(), $respond ),
	'new speaker can join through a plain message' => array( array( 'continue' => 'participants', 'join' => 'message' ), array( 'author' => 'user:3' ), $respond ),
	'owner selector' => array( array( 'who' => array( 'owner' ) ), array( 'is_owner' => true ), $respond ),
	'role selector' => array( array( 'who' => array( 'role:editor' ) ), array( 'roles' => array( 'editor' ) ), $respond ),
	'agent selector' => array( array( 'who' => array( 'agent:b' ) ), array( 'author' => 'agent:b', 'mentions' => array( $mention( 'a' ) ) ), $respond ),
	'never ignores even an explicit mention' => array( array( 'respond' => 'never' ), array( 'mentions' => array( $mention( 'a' ) ) ), $ignore ),
);
foreach ( $policies as $label => list( $policy, $message, $expected ) ) {
	$member = array( 'member' => 'agent:a', 'policy' => $policy + array( 'respond' => 'always', 'other' => 'context' ) );
	$result = WP_Agent_Response_Router::decide( array( $member ), $message + array( 'author' => 'user:1' ), array( 'user:2', 'agent:b', 'user:1' ) );
	agents_api_smoke_assert_equals( $expected, $result['decisions']['a'], $label, $failures, $passes );
}

exit( array() === $failures ? 0 : 1 );

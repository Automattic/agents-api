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
	'a message to another person does not wake an always agent' => array( array( 'mentions' => array( array( 'type' => 'user', 'id' => 2 ) ) ), array( 'a' => $context, 'b' => $ignore ), array() ),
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

// The connector supplies the current person's last addressees as trusted facts.
$addressed_a = array( 'member' => 'agent:a', 'policy' => array( 'respond' => 'mention', 'continue' => 'addressed', 'other' => 'context' ) );
$addressed_b = array( 'member' => 'agent:b', 'policy' => array( 'respond' => 'always', 'continue' => 'addressed' ) );
$addressed_members = array( $addressed_a, $addressed_b );
$addressed_cases = array(
	'yes please after addressing A' => array( array( 'last_addressed' => array( 'a' ) ), array( 'a' ) ),
	'explicitly switch to B' => array( array( 'last_addressed' => array( 'a' ), 'mentions' => array( $mention( 'b' ) ) ), array( 'b' ) ),
	'go on after addressing B' => array( array( 'last_addressed' => array( 'b' ) ), array( 'b' ) ),
	'continue with both, in the same order as a joint mention' => array( array( 'last_addressed' => array( 'b', 'a' ) ), array( 'a', 'b' ) ),
	'a mention of a person takes precedence' => array( array( 'last_addressed' => array( 'a' ), 'mentions' => array( array( 'type' => 'user', 'id' => 2 ) ) ), array() ),
	'after addressing only a person' => array( array( 'last_addressed' => array() ), array() ),
	'a teammate who has not mentioned anyone' => array( array( 'author' => 'user:2' ), array() ),
	'an agent does not follow up via stale mentions' => array( array( 'author' => 'agent:c', 'last_addressed' => array( 'a' ) ), array(), array( array_replace( $addressed_a, array( 'policy' => array( 'agents' => 'message' ) + $addressed_a['policy'] ) ) ) ),
	'a new conversation or thread needs a mention' => array( array( 'is_new_conversation' => true, 'last_addressed' => array( 'a', 'b' ) ), array() ),
	'a mention starts a conversation or thread' => array( array( 'is_new_conversation' => true, 'mentions' => array( $mention( 'a' ) ) ), array( 'a' ) ),
	'removed agents do not rejoin from history' => array( array( 'last_addressed' => array( 'b' ) ), array(), array( $addressed_a ) ),
	'audience restrictions apply to follow-ups' => array( array( 'author' => 'user:2', 'last_addressed' => array( 'a' ) ), array(), array( array_replace( $addressed_a, array( 'policy' => array( 'who' => array( 'user:1' ) ) + $addressed_a['policy'] ) ) ) ),
	'a command counts as a mention' => array( array( 'is_command' => true ), array( 'a' ), array( $addressed_a ) ),
	'never still wins' => array( array( 'last_addressed' => array( 'a' ) ), array(), array( array_replace( $addressed_a, array( 'policy' => array( 'respond' => 'never' ) + $addressed_a['policy'] ) ) ) ),
);
foreach ( $addressed_cases as $label => $case ) {
	$result = WP_Agent_Response_Router::decide( $case[2] ?? $addressed_members, $case[0] + array( 'author' => 'user:1' ), array( 'user:1', 'user:2' ) );
	agents_api_smoke_assert_equals( array( $case[1], array() ), array( $result['responders'], $result['to_add'] ), $label, $failures, $passes );
}
$result = WP_Agent_Response_Router::decide( $addressed_members, array( 'author' => 'user:1', 'last_addressed' => array( 'b' ) ), array( 'user:1' ) );
agents_api_smoke_assert_equals( $context, $result['decisions']['a'], 'unaddressed member can still keep context', $failures, $passes );

// Two agents that answer everything, in a chat with one person: each judges by its own criteria.
$events = array( 'member' => 'agent:events', 'policy' => array( 'respond' => 'always', 'criteria' => 'Questions about events' ) );
$venues = array( 'member' => 'agent:venues', 'policy' => array( 'respond' => 'always', 'criteria' => 'Questions about venues' ) );
$plain  = array( 'member' => 'agent:plain', 'policy' => array( 'respond' => 'always' ) );
$judges = static fn ( array $member ): array => $respond + array( 'judge' => true, 'criteria' => $member['policy']['criteria'] );
foreach ( array(
	'each judges by its own criteria' => array( array( $events, $venues ), array(), array( 'events' => $judges( $events ), 'venues' => $judges( $venues ) ) ),
	'and on the first message' => array( array( $events, $venues ), array( 'is_new_conversation' => true ), array( 'events' => $judges( $events ), 'venues' => $judges( $venues ) ) ),
	'a mentioned agent does not judge' => array( array( $events, $venues ), array( 'mentions' => array( $mention( 'events' ) ) ), array( 'events' => $respond, 'venues' => $ignore ) ),
	'an agent without criteria just answers' => array( array( $events, $plain ), array(), array( 'events' => $judges( $events ), 'plain' => $respond ) ),
	'alone with one person, an agent answers' => array( array( $events ), array(), array( 'events' => $respond ) ),
) as $label => list( $members, $message, $expected ) ) {
	$result = WP_Agent_Response_Router::decide( $members, $message + array( 'author' => 'user:1' ), array( 'user:1' ) );
	agents_api_smoke_assert_equals( $expected, $result['decisions'], $label, $failures, $passes );
}

// Agent-to-agent replies: writer answers every user, editor reviews the writer per its `agents` policy.
$writer = array( 'member' => 'agent:writer', 'policy' => array( 'respond' => 'always', 'who' => array( 'owner' ) ) );
$editor = static fn ( array $policy ): array => array( 'member' => 'agent:editor', 'policy' => $policy + array( 'respond' => 'always', 'who' => array( 'agent:writer' ) ) );
$from_writer = array( 'author' => 'agent:writer', 'hops' => 0 );
$agent_cases = array(
	'user message reaches the writer only' => array( $editor( array( 'agents' => 'message' ) ), array( 'author' => 'user:1', 'is_owner' => true ), array( 'writer' ) ),
	'editor answers the writer' => array( $editor( array( 'agents' => 'message' ) ), $from_writer, array( 'editor' ) ),
	'mention is the default for agent messages' => array( $editor( array() ), $from_writer, array() ),
	'mention policy answers a mention' => array( $editor( array( 'agents' => 'mention' ) ), $from_writer + array( 'mentions' => array( $mention( 'editor' ) ) ), array( 'editor' ) ),
	'never ignores an agent mention' => array( $editor( array( 'agents' => 'never' ) ), $from_writer + array( 'mentions' => array( $mention( 'editor' ) ) ), array() ),
	'message policy stops at the hop limit' => array( $editor( array( 'agents' => 'message' ) ), array( 'author' => 'agent:writer', 'hops' => 3 ), array() ),
);
foreach ( $agent_cases as $label => list( $member, $message, $expected ) ) {
	$result = WP_Agent_Response_Router::decide( array( $writer, $member ), $message, array( 'user:1' ) );
	agents_api_smoke_assert_equals( $expected, $result['responders'], $label, $failures, $passes );
}

// Two `agents: message` agents answer each other until the hop limit, then record context.
$ping = array( 'member' => 'agent:ping', 'policy' => array( 'respond' => 'always', 'agents' => 'message', 'other' => 'context' ) );
$pong = array( 'member' => 'agent:pong', 'policy' => array( 'respond' => 'always', 'agents' => 'message', 'other' => 'context' ) );
foreach ( array( 2, 3 ) as $hop_limit ) {
	$chain  = array();
	$author = 'agent:ping';
	for ( $hops = 0; $hops < 10; $hops++ ) {
		$result = WP_Agent_Response_Router::decide( array( $ping, $pong ), array( 'author' => $author, 'hops' => $hops, 'hop_limit' => $hop_limit ), array( 'user:1', $author ) );
		if ( array() === $result['responders'] ) {
			break;
		}
		$chain[] = $result['responders'];
		$author  = 'agent:' . $result['responders'][0];
	}
	agents_api_smoke_assert_equals( $hop_limit, count( $chain ), "chain stops after {$hop_limit} hops", $failures, $passes );
	agents_api_smoke_assert_equals( array( 'outcome' => 'context' ), $result['decisions'][ 'agent:ping' === $author ? 'pong' : 'ping' ], "hop {$hop_limit} is kept as context", $failures, $passes );
}
$result = WP_Agent_Response_Router::decide( array( $ping, $pong ), array( 'author' => 'agent:ping', 'hops' => 3 ), array( 'user:1' ) );
agents_api_smoke_assert_equals( array(), $result['responders'], 'default hop limit is three', $failures, $passes );

exit( array() === $failures ? 0 : 1 );

<?php
/**
 * Exercise channel abilities through their registered callbacks and the table stores.
 *
 * @package AgentsAPI\Tests
 */

// phpcs:disable -- Standalone smoke harness.
require_once __DIR__ . '/agents-api-smoke-helpers.php';

if ( ! extension_loaded( 'pdo_sqlite' ) ) {
	echo "SKIP agents-channel-abilities-smoke: pdo_sqlite is not available.\n";
	return;
}

require_once __DIR__ . '/fixtures/conversation-sqlite.php';

function get_userdata( int $id ): object { return (object) array( 'ID' => $id, 'display_name' => 2 === $id ? 'Bob' : 'Person ' . $id ); }
function cache_users( array $ids ): void {}
function update_meta_cache( string $type, array $ids ): void {}
function get_avatar_url( int $id ): string { return 'https://avatars.test/' . $id; }
function current_user_can( string $cap ): bool {
	return ( 'read' === $cap && get_current_user_id() > 0 ) || ( 1 === get_current_user_id() && 'manage_options' === $cap );
}
function get_current_user_id(): int {
	return $GLOBALS['channel_smoke_user'];
}
function wp_has_ability( string $name ): bool {
	return isset( $GLOBALS['channel_smoke_abilities'][ $name ] );
}
function wp_register_ability( string $name, array $args ): void {
	$GLOBALS['channel_smoke_abilities'][ $name ] = $args;
}
class WP_Ability {
	public function __construct( private array $args ) {}
	public function execute( array $input ) {
		return ( $this->args['permission_callback'] )( $input ) ? ( $this->args['execute_callback'] )( $input ) : new WP_Error( 'permission_denied', 'Ability permission denied.' );
	}
	public function get_input_schema(): array {
		return $this->args['input_schema'];
	}
}
function wp_get_ability( string $name ): ?WP_Ability {
	return isset( $GLOBALS['channel_smoke_abilities'][ $name ] ) ? new WP_Ability( $GLOBALS['channel_smoke_abilities'][ $name ] ) : null;
}
function wp_generate_uuid4(): string {
	return bin2hex( random_bytes( 16 ) );
}
function sanitize_key( string $key ): string {
	return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $key ) );
}

define( 'WP_CLI', true );
class WP_CLI {
	public static array $commands = array();
	public static string $output = '';
	public static function add_command( string $name, string $class ): void { self::$commands[ $name ] = $class; }
	public static function log( string $message ): void { self::$output = $message; }
	public static function error( string $message ): never { throw new RuntimeException( $message ); }
}

agents_api_smoke_require_module();

use AgentsAPI\AI\Tools\WP_Agent_Ability_Tool_Executor;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\Core\Database\Chat\WP_Agent_Channel_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Sessions;
use function AgentsAPI\AI\Connectors\agents_a2a_get_task;
use function AgentsAPI\AI\Connectors\agents_a2a_list_tasks;
use function AgentsAPI\Core\Database\Chat\agents_update_conversation_session_title;

$GLOBALS['wpdb'] = new class() extends wpdb {
	public ?Closure $after_main_read = null;
	public ?Closure $after_thread_read = null;

	public function suppress_errors( bool $suppress = true ): bool {
		return false;
	}

	public function get_results( string $sql, string $format ): array {
		$rows = parent::get_results( $sql, $format );
		if ( null !== $this->after_thread_read && str_contains( $sql, 'AND origin_item_key =' ) ) {
			$compete = $this->after_thread_read;
			$this->after_thread_read = null;
			$compete();
		}
		return $rows;
	}

	public function get_var( string $sql ): ?string {
		$value = parent::get_var( $sql );
		if ( null !== $this->after_main_read && str_starts_with( $sql, 'SELECT main_session_id FROM' ) ) {
			$compete = $this->after_main_read;
			$this->after_main_read = null;
			$compete();
		}
		return $value;
	}
};
$GLOBALS['channel_smoke_user'] = 0;
add_action( 'wp_agents_api_init', static function (): void {
	wp_register_agent( 'bot-b', array( 'label' => 'Bot B' ) );
	wp_register_agent( 'bot-a', array( 'label' => 'Bot A', 'icon_url' => 'https://avatars.test/bot-a' ) );
	wp_register_agent( 'bot-c', array( 'label' => 'Bot C' ) );
} );
add_filter( 'agents_api_enable_default_conversation_store', static fn () => 'table' );
add_filter( 'agents_api_identity_links', static fn ( $links, $user ) => $GLOBALS['channel_smoke_links'][ $user ] ?? $links, 10, 2 );
update_option( AgentsAPI\Core\Database\Chat\WP_Agent_Table_Conversation_Store::MIGRATION_OPTION, 'done' );
do_action( 'init' );
do_action( 'wp_abilities_api_init' );

$run = static function ( string $name, array $input = array() ) {
	$ability = $GLOBALS['channel_smoke_abilities'][ 'agents/' . $name ];
	if ( ! $ability['permission_callback']( $input ) ) {
		return new WP_Error( 'permission_denied', 'Ability permission denied.' );
	}
	return $ability['execute_callback']( $input );
};
$failures = array();
$passes = 0;
$assert = static function ( $expected, $actual, string $label ) use ( &$failures, &$passes ): void {
	agents_api_smoke_assert_equals( $expected, $actual instanceof WP_Error ? $actual->get_error_code() : $actual, $label, $failures, $passes );
};
$channel_identity = array( 'connector' => 'discord', 'external_id' => 'room-7' );
$metadata = array( 'topic' => 'Announcements' );
$channel_input = $channel_identity + array( 'name' => 'General', 'parent' => array( 'external_id' => 'server-1' ), 'metadata' => $metadata );
$bot_a = array( 'principal' => WP_Agent_Execution_Principal::agent_token( 0, 'bot-a', 11 ) );
$bot_b = array( 'principal' => WP_Agent_Execution_Principal::agent_token( 0, 'bot-b', 12 ) );
$GLOBALS['channel_smoke_user'] = 1;
foreach ( array(
	'administrator' => array(),
	'user session with bot-a as effective agent' => array( 'principal' => WP_Agent_Execution_Principal::user_session( 1, 'bot-a' ) ),
	'agent auth without token ID' => array( 'principal' => new WP_Agent_Execution_Principal( 1, 'bot-a', WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN, WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST ) ),
	'unregistered agent' => array( 'principal' => WP_Agent_Execution_Principal::agent_token( 1, 'unknown', 13 ) ),
	'noncanonical slug' => array( 'principal' => WP_Agent_Execution_Principal::agent_token( 1, 'BOT-A', 13 ) ),
) as $label => $principal_input ) {
	$assert( 'permission_denied', $run( 'record-channel', $channel_input + $principal_input ), "$label cannot record channels" );
}
$GLOBALS['channel_smoke_user'] = 0;
$channel = $run( 'record-channel', $channel_input + $bot_a )['channel'];
$parent = $run( 'get-channel', array( 'id' => $channel['parent_id'] ) + $bot_a )['channel'];
$assert( 'server-1', $parent['external_id'], 'record creates a bare parent on the same connector' );
foreach ( array(
	'bare re-record preserves channel details' => array( '', 'General' ),
	're-record with a name replaces only the name' => array( 'Renamed', 'Renamed' ),
) as $label => list( $input_name, $expected_name ) ) {
	$result = $run( 'record-channel', $channel_identity + array( 'name' => $input_name ) + $bot_a );
	$assert(
		array( $channel['id'], $expected_name, $parent['id'], $metadata ),
		is_array( $result ) ? array( $result['channel']['id'], $result['channel']['name'], $result['channel']['parent_id'], $result['channel']['metadata'] ) : $result,
		$label
	);
}
$owner = array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $channel['id'] ) );
$session = $run( 'create-conversation-session', $owner + $bot_a )['session'];
$assert( 'channel', $session['owner_type'], 'bridge creates a channel-owned session' );
$assert( 'bot-a', $session['agent_slug'], 'bridge session defaults to its registered slug' );
$id = array( 'session_id' => $session['session_id'] );
$message = static fn ( string $author, bool $bot = false ) => array(
	'id' => $author,
	'role' => 'user',
	'content' => 'Hello',
	'created_at' => '2026-01-01T01:02:03Z',
	'metadata' => array( 'author_id' => $author, 'author_display_name' => 'Example', 'author_is_bot' => $bot ),
);
$author = '532385681268408341';
$assert( $session['session_id'], $run( 'append-conversation-session', $id + $owner + $bot_a + array( 'messages' => array( $message( $author ), $message( 'bot', true ) ) ) )['session']['session_id'], 'bridge appends to its own session' );
$store = new WP_Agent_Channel_Store();
$assert( true, $store->has_participant( $channel['id'], array( $author ) ), 'append records author' );
$assert( true, $store->has_participant( $channel['id'], array( 'bot' ), false ), 'bot is recorded without granting membership' );
$page = $run( 'list-channels', array( 'limit' => 1 ) + $bot_a );
$assert( $channel['id'], $page['channels'][0]['id'], 'channels with session activity sort first' );
$assert( true, is_string( $page['channels'][0]['last_activity_gmt'] ), 'channel exposes latest session activity' );
$assert( null, $page['next_cursor'], 'a recorded parent without sessions is not listed' );
$assert( array(), $run( 'list-channels', $bot_b )['channels'], 'another agent cannot list a channel based on bot-a sessions' );
foreach ( array(
	'own agent' => array( $bot_a, true ),
	'other agent' => array( $bot_b, false ),
) as $label => list( $principal_input, $allowed ) ) {
	foreach ( array( array(), $owner ) as $scope ) {
		$result = $run( 'get-conversation-session', $id + $scope + $principal_input );
		$assert( $allowed ? $author : 'agents_conversation_session_owner_forbidden', is_array( $result ) ? $result['session']['messages'][0]['metadata']['author_id'] : $result, "$label: read with bare or scoped ID" );
	}
	$assert( $allowed ? array( $session['session_id'] ) : array(), array_column( $run( 'list-conversation-sessions', $owner + $principal_input )['sessions'], 'session_id' ), "$label: session listing" );
	$assert( $allowed ? array( $session['session_id'] ) : array(), array_values( array_unique( array_column( $run( 'search-conversation-sessions', $owner + $principal_input + array( 'query' => 'Hello' ) )['hits'], 'session_id' ) ) ), "$label: session search" );
}
$assert( 'agents_conversation_session_owner_forbidden', $run( 'append-conversation-session', $id + $owner + $bot_b + array( 'messages' => array( $message( 'forged' ) ) ) ), 'bot-b cannot append to bot-a session' );
$assert( 'agents_conversation_session_owner_forbidden', $run( 'create-conversation-session', $owner + $bot_b + array( 'agent' => 'bot-a' ) ), 'bot-b cannot create a bot-a session' );
$bot_b_session = $run( 'create-conversation-session', $owner + $bot_b )['session'];
$assert( 'bot-b', $bot_b_session['agent_slug'], 'another agent can create its own session in the same channel' );
$assert( array( $channel['id'] ), array_column( $run( 'list-channels', $bot_b )['channels'], 'id' ), 'other agent now lists the shared channel' );
$assert( array( $session['session_id'] ), array_column( $run( 'list-conversation-sessions', $owner + $bot_a )['sessions'], 'session_id' ), 'shared channel listing only returns caller sessions' );

add_filter( 'agents_api_principal_agent_slug', static fn ( $slug, $principal ) => '42' === $slug && 14 === $principal->token_id ? 'bot-a' : $slug, 10, 2 );
$numeric = array( 'principal' => WP_Agent_Execution_Principal::agent_token( 1, '42', 14 ) );
$assert( $channel['id'], $run( 'record-channel', $channel_input + $numeric )['channel']['id'], 'numeric effective agent ID can record after mapping to a slug' );
$mapped_session = $run( 'create-conversation-session', $owner + $numeric )['session'];
$assert( 'bot-a', $mapped_session['agent_slug'], 'mapped slug is used for new sessions' );
$assert( 'agent:bot-a', $run( 'get-conversation-session', $id + $numeric )['session']['viewer'] ?? null, 'the token viewer uses the mapped slug, not the acting user ID' );
$runtime = array( 'principal' => WP_Agent_Execution_Principal::runtime( 'viewer-test', 'bot-a' ) );
$runtime_session = $run( 'create-conversation-session', $runtime )['session'];
$runtime_read = $run( 'get-conversation-session', array( 'session_id' => $runtime_session['session_id'] ) + $runtime )['session'];
$assert( array( 'viewer' => null ), array_intersect_key( $runtime_read, array( 'viewer' => true ) ), 'a runtime with no acting user gets an explicit null viewer' );

foreach ( array(
	'linked human' => array( 2, 'discord', $author, true ),
	'no link' => array( 3, '', '', false ),
	'administrator without a link' => array( 1, '', '', false ),
	'link revoked' => array( 2, '', '', false ),
	'linked bot' => array( 3, 'discord', 'bot', false ),
	'wrong connector' => array( 2, 'slack', $author, false ),
) as $label => list( $user, $connector, $external, $allowed ) ) {
	$GLOBALS['channel_smoke_user'] = $user;
	$GLOBALS['channel_smoke_links'][ $user ] = '' === $connector ? array() : array( array( 'connector' => $connector, 'external_user_id' => $external ) );
	$assert( $allowed ? array( $channel['id'] ) : array(), array_column( $run( 'list-channels' )['channels'], 'id' ), "$label: channel listing" );
	$get = $run( 'get-conversation-session', $id + $owner );
	$assert( $allowed ? $session['session_id'] : 'agents_conversation_session_owner_forbidden', is_array( $get ) ? $get['session']['session_id'] : $get, "$label: session read" );
	$bare = $run( 'get-conversation-session', $id );
	$assert( $allowed ? $session['session_id'] : 'agents_conversation_session_owner_forbidden', is_array( $bare ) ? $bare['session']['session_id'] : $bare, "$label: session read by bare ID" );
	$tasks = agents_a2a_list_tasks( array( 'agent' => 'bot-a' ), null, 50, 0, 1 )['tasks'];
	$by_id = array_column( $tasks, null, 'id' );
	$assert( $allowed ? 2 : 0, count( $by_id ), "$label: A2A task listing" );
	$assert( $allowed, isset( $by_id[ $mapped_session['session_id'] ] ), "$label: A2A lists the mapped agent’s session" );
	$assert( $allowed ? 'bot' : null, $by_id[ $session['session_id'] ]['history'][0]['messageId'] ?? null, "$label: A2A reads the table transcript tail only for participants" );
}

$GLOBALS['channel_smoke_user'] = 1;
$assert( 'agents_conversation_session_owner_forbidden', $run( 'list-conversation-sessions', array( 'session_owner' => array( 'type' => 'unknown', 'key' => '1' ) ) ), 'unregistered owner denied' );
$assert( 'agents_conversation_session_owner_forbidden', $run( 'delete-conversation-session', $id + $owner + $bot_a ), 'bridge cannot delete a channel session' );
$private = $run( 'create-conversation-session', array( 'agent' => 'bot-a' ) )['session'];
$private_id = array( 'session_id' => $private['session_id'] );
// Seed an existing transcript as a host writer would, to exercise legacy author backfill.
WP_Agent_Conversation_Sessions::get_store()->append_messages( $private['session_id'], array( $message( 'old-author' ) ) );
$run( 'append-conversation-session', $private_id + array( 'messages' => array( $message( 'unverified-before-move' ) ) ) );
$assert( 'user', $run( 'get-conversation-session', $private_id )['session']['owner_type'], 'user session remains readable by its owner' );
$GLOBALS['channel_smoke_user'] = 2;
$assert( 'agents_conversation_session_forbidden', $run( 'get-conversation-session', $private_id ), 'another user cannot read user session' );
$assert( 'permission_denied', $run( 'move-conversation-session', $private_id + array( 'channel_id' => $channel['id'] ) ), 'only a recorder can move a session' );
$GLOBALS['channel_smoke_user'] = 0;
$second = $run( 'record-channel', array( 'connector' => 'discord', 'external_id' => 'room-8', 'name' => 'Second' ) + $bot_b )['channel'];
$target = array( 'channel_id' => $second['id'] );
$assert( 'agents_conversation_session_owner_forbidden', $run( 'move-conversation-session', $private_id + $target + $bot_b ), 'bot-b cannot move a user-owned session for bot-a' );
$assert( 'agents_conversation_session_owner_forbidden', $run( 'move-conversation-session', array( 'session_id' => $bot_b_session['session_id'] ) + $target + $bot_a ), 'bot-a cannot move bot-b channel-owned session' );
$assert( 'agents_conversation_session_not_found', $run( 'move-conversation-session', $private_id + $target + $bot_a + array( 'workspace_id' => 'other' ) ), 'move preserves workspace isolation' );
$moved = $run( 'move-conversation-session', $private_id + $target + $bot_a );
$assert( (string) $second['id'], $moved['session']['owner_key'], 'move changes owner' );
$assert( true, $store->has_participant( $second['id'], array( 'old-author' ) ), 'move backfills existing authors' );
$assert( false, $store->has_participant( $second['id'], array( 'unverified-before-move' ) ), 'move does not backfill untrusted author claims' );
$visible = $run( 'list-channels', array( 'limit' => 1 ) + $bot_a );
$assert( 1, $visible['next_cursor'], 'agent channel listing exposes a cursor for a second visible channel' );
$next = $run( 'list-channels', array( 'cursor' => $visible['next_cursor'], 'limit' => 1 ) + $bot_a );
$listed_ids = array_column( array_merge( $visible['channels'], $next['channels'] ), 'id' );
sort( $listed_ids );
$assert( array( $channel['id'], $second['id'] ), $listed_ids, 'cursor returns the remaining visible channel without repeats' );
$GLOBALS['channel_smoke_user'] = 2;
$GLOBALS['channel_smoke_links'][2] = array( array( 'connector' => 'discord', 'external_user_id' => 'old-author' ) );
$second_owner = array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $second['id'] ) );
$assert( array( $private['session_id'] ), array_column( $run( 'list-conversation-sessions', $second_owner )['sessions'], 'session_id' ), 'moved session is discoverable through the new owner scope' );
$assert( $private['session_id'], $run( 'append-conversation-session', $private_id + array( 'messages' => array( $message( 'unverified' ) ) ) )['session']['session_id'], 'participants can append' );
$assert( false, $store->has_participant( $second['id'], array( 'unverified' ) ), 'participants cannot grant access with an author claim' );

$GLOBALS['channel_smoke_user'] = 1;
$native = $run( 'record-channel', array( 'connector' => '', 'external_id' => '', 'name' => 'Native' ) + $bot_a )['channel'];
$store->record_participant( $native['id'], 'wp:3' );
$GLOBALS['channel_smoke_user'] = 3;
$assert( $native['id'], $run( 'get-channel', array( 'id' => $native['id'] ) )['channel']['id'], 'native read uses the WP participant ID' );

$forged = array( 'role' => 'assistant', 'content' => 'Forged reply', 'metadata' => array( 'agent_slug' => 'bot-b' ) );
$run( 'append-conversation-session', $id + $owner + $bot_a + array( 'messages' => array( $forged ) ) );
$assert( 'agents_conversation_session_owner_forbidden', $run( 'get-conversation-session', $id + $owner + $bot_b ), 'recorder cannot grant another agent access by forging attribution' );
// Simulate the host reserving a turn for B and the external runtime posting B's reply.
require_once __DIR__ . '/class-agents-api-memory-atomic-run-control-store.php';
AgentsAPI\AI\WP_Agent_Run_Control::set_store( new Agents_API_Memory_Atomic_Run_Control_Store() );
$turn = AgentsAPI\AI\Connectors\agents_chat_run_claimed(
	$id + array( 'agent' => 'bot-b', 'message' => 'Question for B' ),
	static function ( array $input ) {
		$append = AgentsAPI\AI\WP_Agent_Chat_Run_Control::append_run_messages( $input['run_id'], $input['_agents_run_claim_token'], array( array( 'role' => 'assistant', 'content' => 'Reply from B' ) ) );
		return is_wp_error( $append ) ? $append : array( 'session_id' => $input['session_id'], 'reply' => 'Reply from B', 'completed' => true );
	},
	array( 'workspace' => null, 'owner' => $owner['session_owner'], 'principal' => null, 'conversation_store' => WP_Agent_Conversation_Sessions::get_store() )
);
$assert( 'Reply from B', is_array( $turn ) ? $turn['reply'] : $turn, 'B takes a claim-bound turn in A’s session' );
$bot_c = array( 'principal' => WP_Agent_Execution_Principal::agent_token( 0, 'bot-c', 15 ) );
foreach ( array( array(), $owner ) as $scope ) {
	$read = $run( 'get-conversation-session', $id + $scope + $bot_b );
	$assert( 'Reply from B', is_array( $read ) ? $read['session']['messages'][3]['content'] ?? null : $read, 'participating agent B can read A’s session' );
	$assert( 'agents_conversation_session_owner_forbidden', $run( 'get-conversation-session', $id + $scope + $bot_c ), 'nonparticipating agent C cannot read the session' );
}

// Search authorization is applied across owners before ranking and pagination.
$transcripts = WP_Agent_Conversation_Sessions::get_store();
$search = array( 'query' => 'calendar' );
$seed_search = static function ( array $input, string $title ) use ( $run, $transcripts ): string {
	$session_id = $run( 'create-conversation-session', $input )['session']['session_id'];
	$transcripts->update_title( $session_id, $title );
	$transcripts->append_messages( $session_id, array( array( 'id' => 'calendar-hit', 'content' => 'calendar double-posting' ) ) );
	return $session_id;
};
$slack = $run( 'record-channel', array( 'connector' => 'slack', 'external_id' => 'private' ) + $bot_b )['channel'];
$slack_owner = array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $slack['id'] ) );
$hidden_hit = $seed_search( $slack_owner + $bot_b, 'Slack notes' );
$nonparticipant_hit = $seed_search( $second_owner + $bot_a, 'Other Discord notes' );
$transcripts->update_title( $session['session_id'], 'Calendar decision' );
$session_ids = static fn ( array $hits ): array => array_values( array_unique( array_column( $hits, 'session_id' ) ) );
$agent_hits = $run( 'search-conversation-sessions', $search + $bot_b )['hits'];
$assert( true, in_array( $hidden_hit, $session_ids( $agent_hits ), true ), 'agent searches its started sessions across connectors' );
$assert( true, in_array( $session['session_id'], $session_ids( $agent_hits ), true ), 'agent can find other messages in a session it joined' );
$assert( false, in_array( $nonparticipant_hit, $session_ids( $agent_hits ), true ), 'agent does not search sessions it did not take part in' );
$assert( array( $author, 'bot' ), array_reverse( array_column( $run( 'search-conversation-sessions', array( 'query' => 'Hello', 'channel_id' => $channel['id'] ) + $bot_b )['hits'], 'item_id' ) ), 'participation applies even when the attributed message does not match the query' );
$assert( array(), $run( 'search-conversation-sessions', $search + $bot_c )['hits'], 'agent without participation has no hits' );
$assert( array(), $run( 'search-conversation-sessions', $search + $owner + $bot_b )['hits'], 'explicit channel search stays restricted to sessions started by the token agent' );

$GLOBALS['channel_smoke_user'] = 2;
$GLOBALS['channel_smoke_links'][2] = array( array( 'connector' => 'discord', 'external_user_id' => $author ) );
$personal_hit = $seed_search( array( 'agent' => 'bot-b' ), 'Studio notes' );
$seed_search( $owner + $bot_a + array( 'workspace_id' => 'other' ), 'Different workspace' );
$GLOBALS['wpdb']->reads = array();
$user_hits = $run( 'search-conversation-sessions', $search )['hits'];
$assert( array( $personal_hit, $session['session_id'] ), $session_ids( $user_hits ), 'linked user searches own history and readable channels in one call' );
$assert( 1, count( array_filter( $GLOBALS['wpdb']->reads, static fn ( string $sql ): bool => str_contains( $sql, ' AS content_score' ) ) ), 'search runs one ranked query across all authorized owners' );
$assert( array( $user_hits[1] ), $run( 'search-conversation-sessions', $search + array( 'limit' => 1, 'offset' => 1 ) )['hits'], 'search paginates across owners' );
$assert( false, isset( $user_hits[0]['channel'] ), 'user-owned hits omit channel information' );
$tasks = agents_a2a_list_tasks( array( 'agent' => 'bot-a' ), null, 50, 0, 0 )['tasks'];
$channel_projection = array_column( $tasks, 'metadata', 'id' )[ $session['session_id'] ]['channel'];
foreach ( array_slice( $user_hits, 1 ) as $hit ) {
	$assert( $channel_projection, $hit['channel'] ?? null, 'channel hits use the ListTasks channel projection including parent' );
	$assert( 'Calendar decision', $hit['title'], 'channel hits carry the session title' );
}
$assert( array( $session['session_id'] ), $session_ids( $run( 'search-conversation-sessions', $search + array( 'connector' => 'discord' ) )['hits'] ), 'connector narrows results to matching readable channels' );
$assert( array(), $run( 'search-conversation-sessions', $search + array( 'connector' => 'slack' ) )['hits'], 'connector cannot grant channel access' );
$assert( array( $session['session_id'] ), $session_ids( $run( 'search-conversation-sessions', $search + array( 'channel_id' => $channel['id'] ) )['hits'] ), 'channel ID narrows results to that channel' );
$assert( array(), $run( 'search-conversation-sessions', $search + array( 'channel_id' => $slack['id'] ) )['hits'], 'channel ID cannot grant channel access' );
$assert( array( $personal_hit ), $session_ids( $run( 'search-conversation-sessions', $search + array( 'session_owner' => array( 'type' => 'user', 'key' => '2' ) ) )['hits'] ), 'explicit user owner disables cross-owner search' );
$tool_result = ( new WP_Agent_Ability_Tool_Executor() )->executeWP_Agent_Tool_Call(
	array( 'tool_name' => 'recall', 'parameters' => $search + $bot_c ),
	array( 'ability' => 'agents/search-conversation-sessions' ),
	$bot_b
);
$assert( $agent_hits, $tool_result['result']['hits'] ?? null, 'in-turn search uses the host token, not the ambient user or tool arguments' );
$assert( $user_hits, $run( 'search-conversation-sessions', $search )['hits'], 'the in-turn principal does not leak into later searches' );

// Explicit member policies inherit by field, but observed authors are not members.
$member_scope = static fn ( string $type, string|int $id ): array => array( 'scope' => array( 'type' => $type, 'id' => $id ) );
$set_a = array( 'operation' => 'set', 'member' => 'agent:bot-a' );
$parent_scope = $member_scope( 'channel', $parent['id'] );
$thread_scope = $member_scope( 'channel', $channel['id'] );
$session_scope = $member_scope( 'session', $session['session_id'] );
$assert( array(), $run( 'list-members', $thread_scope + $bot_a )['members'], 'observed participants do not become members' );
$GLOBALS['channel_smoke_user'] = 1;
update_option( 'agents_api_default_response_policy', array( 'other' => 'context', 'agents' => 'never' ) );
$site_scope = array( 'scope' => array( 'type' => 'site' ) );
$remove_site_a = $site_scope + array( 'operation' => 'remove', 'member' => 'agent:bot-a' );
$run( 'update-member', $site_scope + $set_a + array( 'policy' => array( 'respond' => 'never', 'agents' => 'message' ) ) );
$precedence_session = $transcripts->create_session_for_owner( AgentsAPI\AI\Connectors\agents_a2a_site_workspace(), $owner['session_owner'] );
$precedence_scope = $member_scope( 'session', $precedence_session );
$assert( array( 'success' => true ), $run( 'update-member', $parent_scope + $set_a + array( 'policy' => array( 'respond' => 'always', 'who' => array( 'owner', 'user:2' ) ) ) ), 'administrator sets channel member' );
$assert( array( 'agent:bot-a' => true ), array_column( $run( 'list-members', $thread_scope + $bot_a )['members'], 'inherited', 'member' ), 'a channel reports its parent roster as inherited' );
$run( 'update-member', $thread_scope + $set_a + array( 'policy' => array( 'continue' => 'participants' ) ) );
$run( 'update-member', $session_scope + $set_a + array( 'policy' => array( 'respond' => 'mention' ) ) );
$run( 'update-member', $precedence_scope + $set_a + array( 'policy' => array( 'respond' => 'mention' ) ) );
$assert( 'agents_member_invalid_policy', $run( 'update-member', $session_scope + $set_a + array( 'policy' => array( 'unexpected' => true ) ) ), 'unknown policy field is rejected' );
$GLOBALS['channel_smoke_user'] = 2;
$GLOBALS['channel_smoke_links'][2][] = array( 'connector' => 'discord', 'external_user_id' => $author );
$assert( 'permission_denied', $run( 'update-member', $session_scope + $set_a ), 'linked reader cannot change membership' );
$listed = $run( 'list-members', $precedence_scope );
$expected_policy = array(
	'respond'  => array( 'mention', 'session' ),
	'continue' => array( 'participants', 'thread' ),
	'who'      => array( array( 'owner', 'user:2' ), 'channel' ),
	'agents'   => array( 'message', 'site' ),
	'other'    => array( 'context', 'site_policy' ),
	'start'    => array( 'mention', 'builtin' ),
	'join'     => array( 'mention', 'builtin' ),
);
$assert( array( 'agent:bot-a' ), array_column( $listed['members'], 'member' ), 'linked reader sees only members of this conversation' );
foreach ( $expected_policy as $field => $expected ) {
	$assert( $expected, array( $listed['members'][0]['policy'][ $field ], $listed['members'][0]['policy_source'][ $field ] ), "effective $field respects precedence and gives its source" );
}
$assert( array( 'respond' => 'mention' ), $listed['members'][0]['overrides'], 'linked reader sees only the overrides set at this session' );
$GLOBALS['channel_smoke_user'] = 1;
$run( 'update-member', $remove_site_a );
update_option( 'agents_api_default_response_policy', array( 'other' => 'context' ) );
$transcripts->delete_session( $precedence_session );
$GLOBALS['channel_smoke_user'] = 2;
$assert( false, $listed['can_update'], 'linked reader is told they cannot change members' );
$GLOBALS['channel_smoke_user'] = 0;
$assert( false, $run( 'list-members', $session_scope + $bot_a )['members'][0]['can_chat'] ?? null, 'an agent token can read the roster without having chat access' );
$allow_token_chat = static fn ( bool $allowed, WP_Agent_Execution_Principal $principal, array $input ): bool => $allowed || ( 11 === $principal->token_id && 'bot-a' === $input['agent'] );
add_filter( 'agents_chat_runtime_principal_permission', $allow_token_chat, 10, 3 );
$assert( true, $run( 'list-members', $session_scope + $bot_a )['members'][0]['can_chat'] ?? null, 'the chat permission hook can grant the token access' );
remove_filter( 'agents_chat_runtime_principal_permission', $allow_token_chat, 10 );
$GLOBALS['channel_smoke_user'] = 2;
$named = array( 'agent' => 'bot-a', 'session_id' => 'client-chat-1' );
$assert( array( 'client-chat-1', 'bot-a' ), array_values( array_intersect_key( $run( 'create-conversation-session', $named )['session'], array( 'session_id' => 1, 'agent_slug' => 1 ) ) ), 'a client can name the session it creates' );
$GLOBALS['channel_smoke_user'] = 3;
$assert( 'agents_conversation_session_id_taken', $run( 'create-conversation-session', $named ), 'nobody can create a session over an existing one' );
$GLOBALS['channel_smoke_user'] = 2;
$assert( 'client-chat-1', $run( 'get-conversation-session', array( 'session_id' => 'client-chat-1' ) )['session']['session_id'], 'it stays its creator\'s' );
$solo = $run( 'create-conversation-session', array( 'agent' => 'bot-a' ) )['session'];
$solo_scope = $member_scope( 'session', $solo['session_id'] );
$solo_agent = $run( 'list-members', $solo_scope )['members'][0];
$assert( array( 'always', 'starter', true ), array( $solo_agent['policy']['respond'], $solo_agent['policy_source']['respond'], $solo_agent['inherited'] ), 'the default 1:1 agent always responds and has no local membership' );
$assert( array( 'success' => true ), $run( 'update-member', $solo_scope + $set_a + array( 'policy' => array( 'respond' => 'never' ) ) ), 'non-admin session owner can set policy' );
$solo_id = array( 'session_id' => $solo['session_id'] );
$post = $solo_id + array( 'messages' => array( array( 'role' => 'user', 'content' => 'Hello from user 3' ) ) );
$GLOBALS['channel_smoke_user'] = 3;
$assert( 'agents_conversation_session_forbidden', $run( 'get-conversation-session', $solo_id ), 'private transcript is denied before joining' );
$assert( 'agents_conversation_session_forbidden', $run( 'append-conversation-session', $post ), 'posting is denied before joining' );
$GLOBALS['channel_smoke_user'] = 2;
$run( 'update-member', $solo_scope + array( 'operation' => 'set', 'member' => 'user:3' ) );
$run( 'update-member', $solo_scope + $set_a + array( 'policy' => array( 'respond' => 'mention' ) ) );
$assert( true, $run( 'list-members', $solo_scope )['can_update'], 'owner is told they can change members' );
$solo_members = $run( 'list-members', $solo_scope )['members'];
$assert( array( 'agent:bot-a', 'user:3' ), array_column( $solo_members, 'member' ), 'updating policy preserves member insertion order' );
$assert( array( 'Bot A', 'Person 3' ), array_column( $solo_members, 'name' ), 'members have the names people see' );
$assert( array( 'https://avatars.test/bot-a' ), array_column( $solo_members, 'avatar_url' ), 'people have no avatar while the site hides avatars' );
update_option( 'show_avatars', '1' );
$solo_members = $run( 'list-members', $solo_scope )['members'];
$assert( array( 'https://avatars.test/bot-a', 'https://avatars.test/3' ), array_column( $solo_members, 'avatar_url' ), 'people have their WordPress avatar' );
$assert( 'mention', $solo_members[0]['policy']['respond'], 'set replaces the stored policy' );
$GLOBALS['channel_smoke_user'] = 3;
$assert( $solo_members, $run( 'list-members', $solo_scope )['members'], 'user membership grants private member-list access' );
$assert( $solo['session_id'], $run( 'append-conversation-session', $post )['session']['session_id'], 'user membership grants posting access' );
$assert( 'Hello from user 3', $run( 'get-conversation-session', $solo_id )['session']['messages'][0]['content'], 'user membership grants transcript access' );
$GLOBALS['channel_smoke_user'] = 2;
$GLOBALS['channel_smoke_user'] = 3;
$assert( array( 'success' => true ), $run( 'update-member', $solo_scope + array( 'operation' => 'remove', 'member' => 'user:3' ) ), 'a person can leave a private conversation they were added to' );
$GLOBALS['channel_smoke_user'] = 2;
$assert( array( 'agent:bot-a' ), array_column( $run( 'list-members', $solo_scope )['members'], 'member' ), 'removed user no longer listed' );

$GLOBALS['channel_smoke_user'] = 3;
$assert( 'agents_conversation_session_forbidden', $run( 'get-conversation-session', $solo_id ), 'removing membership revokes transcript access' );
$assert( 'agents_conversation_session_forbidden', $run( 'append-conversation-session', $post ), 'removing membership revokes posting access' );

// Drive the routed chat through the registered ability with a reply-only runtime.
$GLOBALS['channel_smoke_user'] = 1;
$routed = $run( 'create-conversation-session', array( 'agent' => 'bot-a' ) )['session'];
$routed_scope = $member_scope( 'session', $routed['session_id'] );
foreach ( array( 'bot-a' => 'always', 'bot-b' => 'mention' ) as $slug => $mode ) {
	$run( 'update-member', $routed_scope + array( 'operation' => 'set', 'member' => 'agent:' . $slug, 'policy' => array( 'respond' => $mode ) ) );
}
$called = array();
$seen = array();
$queue = false;
$claim = null;
$held = array();
$judged_by = null;
$reply_mentions = array();
AgentsAPI\AI\Connectors\register_chat_handler( static function ( array $input ) use ( &$called, &$seen, &$queue, &$claim, &$held, &$reply_mentions, &$judged_by ): array {
	$called[] = $input['agent'];
	$seen[] = WP_Agent_Conversation_Sessions::get_store()->get_session( $input['session_id'] )['messages'];
	if ( ! empty( $input['judge'] ) && ( ! is_array( $queue ) || ! in_array( $input['agent'], $queue, true ) ) ) {
		$judged_by = $input['judge_criteria'];
		return array( 'session_id' => $input['session_id'], 'reply' => '', 'declined' => true );
	}
	if ( is_array( $queue ) ? in_array( $input['agent'], $queue, true ) : $queue && 'bot-a' === $input['agent'] ) {
		$claim = $input;
		$held[ $input['agent'] ] = $input;
		if ( 'offline' === $queue ) {
			wp_get_ability( 'agents/set-chat-run-status' )->execute( array( 'run_id' => $input['run_id'], 'claim_token' => $input['_agents_run_claim_token'], 'status' => 'waiting_for_agent' ) );
		}
		return array( 'session_id' => $input['session_id'], 'reply' => '', 'status' => empty( $input['_agents_routed_turn'] ) ? 'pending' : 'queued' );
	}
	return array( 'session_id' => $input['session_id'], 'reply' => 'Reply from ' . $input['agent'], 'mentions' => $reply_mentions[ $input['agent'] ] ?? array() );
} );
$chat = array( 'session_id' => $routed['session_id'], 'agent' => 'bot-a' );
$mention = static fn ( string $agent ): array => array( 'type' => 'agent', 'id' => $agent );
foreach ( array(
	'plain, no reply mentions' => array( array(), array( 'bot-a' ) ),
	'directed to B' => array( array( 'bot-b' ), array( 'bot-b' ) ),
	'member-order fan-out' => array( array( 'bot-b', 'bot-a' ), array( 'bot-a', 'bot-b' ) ),
	'mention joins C' => array( array( 'bot-c' ), array( 'bot-c' ) ),
	'no responders' => array( array( 'bot-missing' ), array() ),
) as $label => [ $targets, $expected ] ) {
	$called = array();
	$seen = array();
	$result = $run( 'chat', $chat + array( 'message' => $label, 'mentions' => array_map( $mention, $targets ) ) );
	$assert( $expected, is_array( $result ) ? array_column( $result['responders'], 'agent_slug' ) : $result, $label . ': response' );
	$assert( $expected, $called, $label . ': runtime calls' );
	if ( count( $expected ) === 2 && isset( $seen[1] ) ) {
		$previous = end( $seen[1] );
		$assert( 'Reply from bot-a', $previous['content'], 'B sees the earlier reply' );
		$assert( 'bot-a', $previous['metadata']['agent_slug'], 'B sees A’s attribution' );
	}
}
$assert( array( 'agent:bot-a', 'agent:bot-b', 'agent:bot-c' ), array_column( $run( 'list-members', $routed_scope )['members'], 'member' ), 'mention persists registered C only' );
$stored = WP_Agent_Conversation_Sessions::get_store()->get_session( $routed['session_id'] )['messages'];
$assert( 'no responders', end( $stored )['content'], 'a message with no responders remains in context' );

$reply_mentions = array( 'bot-a' => array( $mention( 'bot-b' ) ), 'bot-b' => array( $mention( 'bot-a' ) ) );
$called = array();
$run( 'chat', $chat + array( 'message' => 'bounded chain' ) );
$assert( array( 'bot-a', 'bot-b', 'bot-a', 'bot-b' ), $called, 'structured reply mentions route up to three hops' );

$reply_mentions = array( 'bot-a' => array( $mention( 'bot-b' ) ), 'bot-b' => array( $mention( 'bot-c' ) ) );
$called = array();
$run( 'chat', $chat + array( 'message' => 'chain', 'mentions' => array( $mention( 'bot-a' ) ) ) );
$assert( array( 'bot-a', 'bot-b', 'bot-c', 'bot-b' ), $called, 'C answers B, which called on it, not A' );

$reply_mentions = array( 'bot-a' => array( $mention( 'bot-b' ) ) );
$called = array();
$run( 'chat', $chat + array( 'message' => 'both, please', 'mentions' => array( $mention( 'bot-a' ), $mention( 'bot-b' ) ) ) );
$assert( array( 'bot-a', 'bot-b' ), $called, 'a reply that mentions an agent already waiting does not have it answer twice' );

// An editor set to `agents: message` reviews every writer reply without a mention.
$reply_mentions = array();
$called = array();
$run( 'update-member', $routed_scope + array( 'operation' => 'set', 'member' => 'agent:bot-b', 'policy' => array( 'respond' => 'always', 'agents' => 'message', 'who' => array( 'agent:bot-a' ) ) ) );
$result = $run( 'chat', $chat + array( 'message' => 'writer then editor' ) );
$assert( array( 'bot-a', 'bot-b' ), $called, 'agents: message answers the writer reply' );
$streamed = array();
AgentsAPI\AI\Connectors\agents_chat_jsonrpc_stream_turn(
	1,
	$chat + array( 'message' => 'streamed writer then editor' ),
	static function ( array $frame ) use ( &$streamed ): void {
		$streamed = $frame;
	},
	'1.0'
);
$assert( array( 'bot-a' => 'Reply from bot-a', 'bot-b' => 'Reply from bot-b' ), array_column( $streamed['result']['statusUpdate']['metadata']['responders'] ?? array(), 'reply', 'agent_slug' ), 'a stream ends with every reply and who wrote it' );
$editor_run = is_array( $result ) ? AgentsAPI\AI\WP_Agent_Chat_Run_Control::get_run( $result['responders'][1]['run_id'] ?? '', null, array( 'type' => 'user', 'key' => '1' ) ) : null;
$assert( 1, $editor_run['metadata']['hops'] ?? null, 'the editor run records its hop count' );
$run( 'update-member', $routed_scope + array( 'operation' => 'set', 'member' => 'agent:bot-b', 'policy' => array( 'respond' => 'mention' ) ) );

$reply_mentions = array();
$called = array();
$seen = array();
$queue = true;
$result = $run( 'chat', $chat + array( 'message' => 'async fan-out', 'mentions' => array_map( $mention, array( 'bot-a', 'bot-b' ) ) ) );
$assert( array( 'bot-a', 'bot-b' ), $called, 'B answers while A is still working' );
$working = static function () use ( $run, $routed ): array {
	$session = $run( 'get-conversation-session', array( 'session_id' => $routed['session_id'] ) )['session'];
	return array( $session['active_agents'], $session['next_agents'] );
};
$assert( array( array( 'bot-a' ), array() ), $working(), 'readers see that A is working and nobody comes after it' );
$assert( array( 'queued', 'completed' ), is_array( $result ) ? array_column( $result['responders'], 'status' ) : $result, 'reports how far each responder is' );
$receipts = array();
foreach ( array( 'm2', 'm3' ) as $text ) {
	$receipts[] = $run( 'chat', $chat + array( 'message' => $text, 'run_id' => 'waiting-' . $text, 'mentions' => array( $mention( 'bot-a' ) ) ) );
}
$waiting_tasks = static fn (): array => array_map( static function ( string $id ): array {
	$task = agents_a2a_get_task( $id, array( 'agent' => 'bot-a' ) );
	return array( $task['id'] ?? null, $task['status']['state'] ?? null, $task['status']['message']['parts'][0]['text'] ?? null );
}, array( 'waiting-m2', 'waiting-m3' ) );
$waiting_states = array( $waiting_tasks() );
$receipt = array( 'session_id' => $routed['session_id'], 'queued' => true, 'message_appended' => true, 'responders' => array() );
$assert( array( $receipt, $receipt ), $receipts, 'messages for a busy agent are accepted without starting it again' );
$assert( array( array( 'bot-a' ), array() ), $working(), 'an agent that is already working is not also next' );
$stored = WP_Agent_Conversation_Sessions::get_store()->get_session( $routed['session_id'] )['messages'];
$tail = array_slice( $stored, -2 );
$assert( array( 'm2', 'm3' ), array_column( $tail, 'content' ), 'queued messages are appended immediately in arrival order' );
$assert( array( $mention( 'bot-a' ) ), $tail[1]['metadata']['mentions'] ?? null, 'queued message preserves its structured mentions' );
$assert( '1', (string) ( $tail[1]['metadata']['author_id'] ?? '' ), 'queued message is attributed to its sender' );
$cap = static fn () => 2;
add_filter( 'agents_chat_pending_message_limit', $cap );
$assert( 'agents_chat_run_session_busy', $run( 'chat', $chat + array( 'message' => 'over cap' ) ), 'a full pending queue returns the existing busy error' );

if ( null !== $claim ) {
	$runtime = AgentsAPI\AI\WP_Agent_Chat_Run_Control::class;
	$runtime::append_run_messages( $claim['run_id'], $claim['_agents_run_claim_token'], array( array( 'role' => 'assistant', 'content' => 'Async A' ) ) );
	$queue = false;
	add_action( 'agents_chat_run_terminal', static function () use ( &$waiting_states, $waiting_tasks ): void {
		if ( 1 === count( $waiting_states ) ) {
			$waiting_states[] = $waiting_tasks();
		}
	}, 1 );
	$runtime::set_run_status( $claim['run_id'], $claim['_agents_run_claim_token'], 'completed' );
	$waiting_states[] = $waiting_tasks();
	$task_is = static fn ( string $state, ?string $reply ): array => array( array( 'waiting-m2', $state, $reply ), array( 'waiting-m3', $state, $reply ) );
	$assert( array( $task_is( 'submitted', null ), $task_is( 'submitted', null ), $task_is( 'completed', 'Reply from bot-a' ) ), $waiting_states, 'a client can follow both messages while they wait, while the agent is handed them, and to their shared reply' );
	$runtime::set_run_status( $claim['run_id'], $claim['_agents_run_claim_token'], 'completed' );
	$assert( array( 'bot-a', 'bot-b', 'bot-a' ), $called, 'A handles both waiting messages in one turn' );
	$assert( array( 'Reply from bot-b', 'm2', 'm3', 'Async A' ), array_slice( array_column( $seen[2] ?? array(), 'content' ), -4 ), 'that turn sees both messages and the replies so far, but not the rejected message' );
}

// Both runtimes hold their turn: the agents work side by side, and each keeps its own order.
$called = array();
$queue = array( 'bot-a', 'bot-b' );
$result = $run( 'chat', $chat + array( 'message' => 'side by side', 'mentions' => array_map( $mention, array( 'bot-a', 'bot-b' ) ) ) );
$pair = $held;
$assert( array( array( 'bot-a', 'bot-b' ), array() ), $working(), 'both tagged agents work at the same time' );
$assert( true, $run( 'chat', $chat + array( 'message' => 'one more for B', 'mentions' => array( $mention( 'bot-b' ) ) ) )['queued'] ?? false, 'a second message for B waits for B' );
$queue = false;
$write = static fn ( array $turn, string $ability, array $fields ) => $run( $ability, array( 'run_id' => $turn['run_id'], 'claim_token' => $turn['_agents_run_claim_token'] ) + $fields );
$assert( 0, $write( $pair['bot-a'], 'claim-chat-run-input', array() )['count'] ?? null, 'A cannot take a message the response policy sent only to B' );
$draft = $write( $pair['bot-a'], 'append-chat-run-messages', array( 'messages' => array( array( 'role' => 'assistant', 'content' => 'Draft from A' ) ) ) )['messages'][0]['id'];
$write( $pair['bot-b'], 'append-chat-run-messages', array( 'messages' => array( array( 'role' => 'assistant', 'content' => 'Answer from B' ) ) ) );
$write( $pair['bot-a'], 'update-chat-run-message', array( 'message_id' => $draft, 'message' => array( 'role' => 'assistant', 'content' => 'Answer from A' ) ) );
$write( $pair['bot-b'], 'set-chat-run-status', array( 'status' => 'completed' ) );
$assert( array( 'bot-a', 'bot-b', 'bot-b' ), $called, 'B goes on with its next message without waiting for A' );
$assert( array( array( 'bot-a' ), array() ), $working(), 'A is still working' );
$write( $pair['bot-a'], 'set-chat-run-status', array( 'status' => 'completed' ) );
$assert( array( 'one more for B', 'Answer from A', 'Answer from B', 'Reply from bot-b' ), array_slice( array_column( WP_Agent_Conversation_Sessions::get_store()->get_session( $routed['session_id'] )['messages'], 'content' ), -4 ), 'every reply is kept, including one written while another was being edited' );

// A splits a job between B and C. It hears from both at once, and a person still gets through to it.
$ends = static fn ( array $turn, array $to ) => array( $write( $turn, 'append-chat-run-messages', array( 'messages' => array( array( 'role' => 'assistant', 'content' => 'Part of ' . $turn['agent'], 'metadata' => array( 'mentions' => array_map( $mention, $to ) ) ) ) ) ), $write( $turn, 'set-chat-run-status', array( 'status' => 'completed' ) ) );
foreach ( array(
	'both call A back' => array( array( 'bot-a' ), array( 'bot-a' ), false ),
	'only the first does' => array( array( 'bot-a' ), array(), false ),
	'neither does' => array( array(), array(), true ),
) as $label => [ $first_calls, $last_calls, $may_decline ] ) {
	$expected = array( 'bot-a', 'bot-b', 'bot-c', 'bot-a' );
	$called = array();
	$queue = array( 'bot-a', 'bot-b', 'bot-c' );
	$run( 'chat', $chat + array( 'message' => 'split this', 'mentions' => array( $mention( 'bot-a' ) ) ) );
	$ends( $held['bot-a'], array( 'bot-b', 'bot-c' ) );
	$parts = $held;
	$ends( $parts['bot-b'], $first_calls );
	$assert( array( array( 'bot-c' ), array( 'bot-a' ) ), $working(), $label . ': A comes after C' );
	$ends( $parts['bot-c'], $last_calls );
	$assert( array( $expected, array( array( 'bot-a' ), array() ) ), array( $called, $working() ), $label . ': A sums up once, when both are done' );
	$assert( $may_decline, $held['bot-a']['judge'], $label . ': A may stay quiet only when nobody named it' );
	$ends( $held['bot-a'], array() );
	$assert( $expected, $called, $label . ': nothing is left for A' );
}
$split = static function ( array $to ) use ( &$called, &$held, &$queue, $run, $chat, $mention, $ends ): array {
	$called = array();
	$queue = array( 'bot-a', 'bot-b', 'bot-c' );
	$run( 'chat', $chat + array( 'message' => 'split this', 'mentions' => array( $mention( 'bot-a' ) ) ) );
	$ends( $held['bot-a'], $to );
	return $held;
};
$parts = $split( array( 'bot-b', 'bot-c' ) );
$together = static function ( array $ended ) use ( &$parts, $ends ): void {
	if ( $ended['run_id'] === $parts['bot-c']['run_id'] ) {
		$ends( $parts['bot-b'], array( 'bot-a' ) );
	}
};
add_action( 'agents_chat_run_terminal', $together );
$ends( $parts['bot-c'], array( 'bot-a' ) );
$ends( $held['bot-a'], array() );
$assert( array( 'bot-a', 'bot-b', 'bot-c', 'bot-a' ), $called, 'A sums up once when both end at the same time' );

$queue = array( 'bot-c' );
$run( 'chat', $chat + array( 'message' => 'C is busy', 'mentions' => array( $mention( 'bot-c' ) ) ) );
$busy = $held['bot-c'];
$parts = $split( array( 'bot-b', 'bot-c' ) );
$ends( $parts['bot-b'], array( 'bot-a' ) );
$assert( 0, $write( $busy, 'claim-chat-run-input', array() )['count'] ?? null, 'a waiting call between agents is not offered as user input' );
$ends( $busy, array() );
$assert( array( 'bot-a', 'bot-b', 'bot-c' ), $called, 'A also waits for an agent that was busy when it called on it' );
$ends( $held['bot-c'], array( 'bot-a' ) );
$ends( $held['bot-a'], array() );
$assert( array( 'bot-a', 'bot-b', 'bot-c', 'bot-a' ), $called, 'and then sums up once' );

$parts = $split( array( 'bot-b', 'bot-c' ) );
$full = static fn () => 0;
add_filter( 'agents_chat_pending_message_limit', $full, 20 );
$ends( $parts['bot-b'], array( 'bot-a' ) );
$assert( array( 'bot-a', 'bot-b', 'bot-c', 'bot-a' ), $called, 'A is called right away when no more turns can wait' );
remove_filter( 'agents_chat_pending_message_limit', $full, 20 );
$ends( $held['bot-a'], array() );
$ends( $parts['bot-c'], array() );
$assert( 5, count( $called ), 'and again after the last one' );
$ends( $held['bot-a'], array() );

$run( 'chat', $chat + array( 'message' => 'split again', 'mentions' => array( $mention( 'bot-a' ) ) ) );
$ends( $held['bot-a'], array( 'bot-b' ) );
$called = array();
$run( 'chat', $chat + array( 'message' => 'one question', 'mentions' => array( $mention( 'bot-a' ) ) ) );
$assert( array( 'bot-a' ), $called, 'a person does not wait for the agents that A called on' );
$ends( $held['bot-a'], array() );
$ends( $held['bot-b'], array() );
$assert( array( 'bot-a', 'bot-a' ), $called, 'A still hears from B after that' );
$ends( $held['bot-a'], array() );
$queue = false;

// Agents that nobody named still answer in turn, so each can see what was said before it.
$run( 'update-member', $routed_scope + array( 'operation' => 'set', 'member' => 'agent:bot-b', 'policy' => array( 'respond' => 'always' ) ) );
$called = array();
$queue = true;
$run( 'chat', $chat + array( 'message' => 'anyone?' ) );
$assert( array( array( 'bot-a' ), array( array( 'bot-a' ), array( 'bot-b' ) ) ), array( $called, $working() ), 'an unnamed B waits for A and is shown as next' );
$queue = false;
$write( $claim, 'set-chat-run-status', array( 'status' => 'completed' ) );
$assert( array( 'bot-a', 'bot-b' ), $called, 'B follows A' );

foreach ( array( 'claim first', 'do not claim', 'finish first' ) as $mode ) {
	$called = array();
	$queue  = true;
	$run( 'chat', $chat + array( 'message' => 'start ' . $mode ) );
	$active = $claim;
	$wake   = array();
	$on_input = static function ( array $event ) use ( &$wake ): void {
		$wake[] = $event;
	};
	add_action( 'agents_chat_run_input_queued', $on_input );
	$attachment = array( 'url' => 'https://example.test/correction.txt', 'name' => 'correction.txt' );
	$correction = $chat + array( 'message' => 'First correction', 'attachments' => array( $attachment ), 'run_id' => 'correction-' . str_replace( ' ', '-', $mode ) );
	$run( 'chat', $correction );
	$run( 'chat', $chat + array( 'message' => 'Second correction' ) );
	remove_filter( 'agents_chat_run_input_queued', $on_input );
	$saved = array_slice( WP_Agent_Conversation_Sessions::get_store()->get_session( $routed['session_id'] )['messages'], -2 );
	$expected_wake = array_map( static fn ( array $message ): array => array(
		'run_id'            => $active['run_id'],
		'session_id'        => $active['session_id'],
		'agent_slug'        => 'bot-a',
		'queued_message_id' => $message['id'],
	), $saved );
	$assert( $expected_wake, $wake, $mode . ': one payload-free wake per saved message; B waits behind A' );
	$assert( array( 'bot-a' ), $called, $mode . ': no second turn starts while A holds its run' );
	$assert( 'permission_denied', $run( 'claim-chat-run-input', array( 'run_id' => $active['run_id'], 'claim_token' => 'wrong' ) ), $mode . ': wrong claim cannot consume input' );

	if ( 'claim first' === $mode ) {
		$deny = static fn ( $allowed, array $input ) => 'bot-a' === ( $input['agent'] ?? null ) ? false : $allowed;
		add_filter( 'agents_chat_permission', $deny, 10, 2 );
		$assert( 0, $write( $active, 'claim-chat-run-input', array() )['count'] ?? null, 'input is not disclosed when the sender loses chat access' );
		remove_filter( 'agents_chat_permission', $deny );
		$taken    = $write( $active, 'claim-chat-run-input', array() );
		$messages = $taken['messages'] ?? array();
		$assert( array( 2, array( 'First correction', 'Second correction' ), array( '1', '1' ), array_column( $saved, 'id' ), array( $attachment ) ), array( $taken['count'] ?? null, array_column( $messages, 'message' ), array_column( $messages, 'author_id' ), array_column( $messages, 'message_id' ), $messages[0]['attachments'] ?? null ), 'claim returns saved user messages in order, with author, ID, and files' );
		$assert( 0, $write( $active, 'claim-chat-run-input', array() )['count'] ?? null, 'the runtime cannot take an input twice' );
		$assert( 'agents_chat_run_already_started', $run( 'chat', $correction ), 'replaying a claimed message cannot start or queue its turn again' );
	}
	$late = null;
	$on_terminal = static function ( array $ended ) use ( $active, $write, &$late ): void {
		if ( $active['run_id'] === $ended['run_id'] ) {
			$late = $write( $active, 'claim-chat-run-input', array() );
		}
	};
	if ( 'finish first' === $mode ) {
		// Compete after the terminal state commits, before waiting turns dispatch.
		add_action( 'agents_chat_run_terminal', $on_terminal );
	}
	$queue = false;
	$write( $active, 'set-chat-run-status', array( 'status' => 'completed' ) );
	remove_filter( 'agents_chat_run_terminal', $on_terminal );
	if ( 'finish first' === $mode ) {
		$assert( array( 'completed', 0 ), array( $late['status'] ?? null, $late['count'] ?? null ), 'a claim racing completion cannot take a message already released to routing' );
	}
	$assert( 'claim first' === $mode ? array( 'bot-a', 'bot-b', 'bot-b' ) : array( 'bot-a', 'bot-b', 'bot-a', 'bot-b' ), $called, $mode . ': B keeps its turn and only unclaimed input starts another turn for A' );
}
$run( 'update-member', $routed_scope + array( 'operation' => 'set', 'member' => 'agent:bot-b', 'policy' => array( 'respond' => 'mention' ) ) );

$called = array();
$queue = true;
$run( 'chat', $chat + array( 'message' => 'will be cancelled' ) );
$run( 'chat', $chat + array( 'message' => 'route even after cancellation' ) );
$queue = false;
$runtime::set_run_status( $claim['run_id'], $claim['_agents_run_claim_token'], 'cancelled' );
$assert( array( 'bot-a', 'bot-a' ), $called, 'cancelling the active run still drains pending chat' );

// An agent that can't be reached lets the others go on, and answers when it is back.
$status = static fn ( array $held, string $to ) => $run( 'set-chat-run-status', array( 'run_id' => $held['run_id'], 'claim_token' => $held['_agents_run_claim_token'], 'status' => $to ) );
$of_run = static fn ( array $held ): array => array( 'run_id' => $held['run_id'], 'session_id' => $held['session_id'] );
$task_status = static function ( array $held ): array {
	$task = AgentsAPI\Core\Database\Chat\agents_get_task( array( 'agent' => 'bot-a', 'id' => $held['run_id'] ) );
	return $task instanceof WP_Error ? array( $task->get_error_code() ) : array( $task['status']['state'], $task['status']['message']['parts'][0]['text'] ?? null );
};
$tail = static fn ( int $count ): array => array_map( static fn ( array $message ): array => array( $message['metadata']['agent_slug'] ?? 'user', $message['content'] ), array_slice( WP_Agent_Conversation_Sessions::get_store()->get_session( $routed['session_id'] )['messages'], -$count ) );
$ask_both = array( 'mentions' => array( $mention( 'bot-a' ), $mention( 'bot-b' ) ) );
$reply_mentions = array();
$called = array();
$queue = true;
$run( 'chat', $chat + $ask_both + array( 'message' => 'to both' ) );
$offline = $claim;
$queue = false;
$assert( array( 'bot-a', 'bot-b' ), $called, 'B does not wait for A' );
$assert( 'waiting_for_agent', $status( $offline, 'waiting_for_agent' )['status'] ?? null, 'the integration reports that A cannot be reached' );
$status( $offline, 'waiting_for_agent' );
$assert( array( 'bot-a', 'bot-b' ), $called, 'reporting it does not start B again' );
$assert( array( array(), array() ), $working(), 'an agent that cannot be reached is not shown as working' );
$assert( 'waiting_for_agent', $run( 'get-chat-run', $of_run( $offline ) )['status'] ?? null, 'clients see that the run is waiting' );
$assert( true, in_array( 'waiting_for_agent', array_column( array_column( $run( 'list-chat-run-events', $of_run( $offline ) )['events'], 'metadata' ), 'status' ), true ), 'its events say so' );
$assert( array( 'TASK_STATE_SUBMITTED', 'The agent is offline. It will answer when it is back.' ), $task_status( $offline ), 'its A2A task stays open and says why' );
$assert( 'agents_chat_run_waiting_for_agent', $run( 'append-chat-run-messages', array( 'run_id' => $offline['run_id'], 'claim_token' => $offline['_agents_run_claim_token'], 'messages' => array( array( 'role' => 'assistant', 'content' => 'Too early' ) ) ) ), 'a waiting run cannot write to the conversation' );
$queue = true;
$run( 'chat', $chat + array( 'message' => 'and now?' ) );
$busy = $claim;
$queue = false;
$assert( array( 'agents_chat_run_session_busy', 'agents_chat_run_session_busy' ), array_map( static fn ( string $to ) => $status( $offline, $to )->get_error_code(), array( 'running', 'completed' ) ), 'A waits its turn while another run is active' );
$run( 'append-chat-run-messages', array( 'run_id' => $busy['run_id'], 'claim_token' => $busy['_agents_run_claim_token'], 'messages' => array( array( 'role' => 'assistant', 'content' => 'Answer to the new message' ) ) ) );
$status( $busy, 'completed' );
$assert( 'running', $status( $offline, 'running' )['status'] ?? null, 'A takes the session once it is free' );
$called = array();
$assert( true, $run( 'chat', $chat + array( 'message' => 'while A is back' ) )['queued'] ?? false, 'the run is active again, so new messages for A wait for it' );
$run( 'append-chat-run-messages', array( 'run_id' => $offline['run_id'], 'claim_token' => $offline['_agents_run_claim_token'], 'messages' => array( array( 'role' => 'assistant', 'content' => 'Late answer', 'metadata' => array( 'mentions' => array( $mention( 'bot-c' ) ) ) ) ) ) );
$assert( array( array( 'bot-b', 'Reply from bot-b' ), array( 'user', 'and now?' ), array( 'bot-a', 'Answer to the new message' ), array( 'user', 'while A is back' ), array( 'bot-a', 'Late answer' ) ), $tail( 5 ), 'A answers last, under its own name' );
$status( $offline, 'completed' );
$assert( array( 'bot-c', 'bot-a', 'bot-a' ), $called, 'the late answer calls on C, A hears back, then the waiting message is answered' );

// Cancelled while waiting: the run ends at once and hands nothing on again.
$wait = static function () use ( $run, $chat, $ask_both, $status, &$queue, &$claim, &$called ): array {
	$called = array();
	$queue = true;
	$run( 'chat', $chat + $ask_both + array( 'message' => 'are you there?' ) );
	$queue = false;
	$status( $claim, 'waiting_for_agent' );
	return $claim;
};
$offline = $wait();
$queue = true;
$run( 'chat', $chat + array( 'message' => 'another turn is active' ) );
$busy = $claim;
$queue = false;
$assert( 'cancelled', $run( 'cancel-chat-run', $of_run( $offline ) )['status'] ?? null, 'a waiting run can be cancelled' );
$assert( array( 'cancelled', array( 'bot-a', 'bot-b', 'bot-a' ) ), array( $status( $offline, 'running' )['status'] ?? null, $called ), 'its integration sees that, and nobody answers twice' );
$run( 'cancel-chat-run', $of_run( $busy ) );
$assert( 'cancelled', $status( $busy, 'waiting_for_agent' )['status'] ?? null, 'cancelling an agent that turns out to be unreachable ends its run' );

// The integration can also find out while it is handed the turn, and in a chat with one agent.
$called = array();
$queue = 'offline';
$run( 'chat', $chat + $ask_both + array( 'message' => 'offline from the start' ) );
$one = $run( 'create-conversation-session', array( 'agent' => 'bot-a' ) )['session']['session_id'];
$run( 'chat', array( 'agent' => 'bot-a', 'session_id' => $one, 'message' => 'hello?' ) );
$queue = false;
$assert( 'Reply from bot-a', $run( 'chat', array( 'agent' => 'bot-a', 'session_id' => $one, 'message' => 'hello again' ) )['reply'] ?? null, 'a waiting run does not make a one-agent chat busy' );
$assert( array( 'bot-a', 'bot-b', 'bot-a', 'bot-a' ), $called, 'a run that waits from the start hands on once' );

// The agent came back once and dropped out again, but never answered within a day.
$offline = $wait();
$status( $offline, 'running' );
$state = AgentsAPI\AI\WP_Agent_Run_Control::state( 'agents_api_chat_run_control' );
$state['runs'][ $offline['run_id'] ]['_waiting_until'] = time() - 1;
AgentsAPI\AI\WP_Agent_Run_Control::save_state( 'agents_api_chat_run_control', $state );
$status( $offline, 'waiting_for_agent' );
$events = $run( 'list-chat-run-events', $of_run( $offline ) )['events'];
$assert( 'The agent didn\'t answer within 24 hours.', end( $events )['message'] ?? null, 'a client watching the events sees that the agent did not answer' );
$assert( array( 'TASK_STATE_FAILED', 'The agent didn\'t answer within 24 hours.' ), $task_status( $offline ), 'after 24 hours the run fails and says the agent did not answer' );
$assert( array( 'failed', array( 'bot-a', 'bot-b' ) ), array( $status( $offline, 'running' )['status'] ?? null, $called ), 'a run that expired does not come back' );
$assert( 'Reply from bot-a', $run( 'chat', $chat + array( 'message' => 'still open' ) )['reply'] ?? null, 'the chat goes on' );

$legacy = $run( 'create-conversation-session', array( 'agent' => 'bot-a' ) )['session'];
$legacy_chat = array( 'agent' => 'bot-a', 'session_id' => $legacy['session_id'] );
$queue = true;
$run( 'chat', $legacy_chat + array( 'message' => 'legacy first' ) );
$assert( 'agents_chat_run_session_busy', $run( 'chat', $legacy_chat + array( 'message' => 'legacy second' ) ), 'legacy sessions without members still reject concurrent chat' );
$queue = false;

// A chat nobody set up members for: a mention still reaches the mentioned agent, even while the first one is busy.
$busy_chat = array( 'agent' => 'bot-a', 'session_id' => $run( 'create-conversation-session', array( 'agent' => 'bot-a' ) )['session']['session_id'] );
$queue = true;
$run( 'chat', $busy_chat + array( 'message' => 'slow' ) );
$queue = false;
$called = array();
$run( 'chat', $busy_chat + array( 'message' => 'busy, ask B', 'mentions' => array( $mention( 'bot-b' ) ) ) );
$assert( array( 'bot-b' ), $called, 'the mentioned agent answers alongside the running turn' );
$runtime::set_run_status( $claim['run_id'], $claim['_agents_run_claim_token'], 'completed' );
$assert( array( 'bot-b' ), $called, 'and answers once' );
foreach ( array( 'idle' => array( 'bot-b' ), 'both' => array( 'bot-a', 'bot-b' ), 'unknown' => array( 'bot-missing' ) ) as $label => $targets ) {
	$called = array();
	$solo = $run( 'create-conversation-session', array( 'agent' => 'bot-a' ) )['session']['session_id'];
	$solo_chat = array( 'agent' => 'bot-a', 'session_id' => $solo );
	$run( 'chat', $solo_chat + array( 'message' => $label, 'mentions' => array_map( $mention, $targets ) ) );
	$run( 'chat', $solo_chat + array( 'message' => 'no mention' ) );
	$answered = 'unknown' === $label ? array( 'bot-a' ) : $targets;
	$assert( array_merge( $answered, array( 'bot-a' ) ), $called, $label . ': the right agents answer, then the chat returns to its own agent' );
}

$run( 'update-member', $routed_scope + $set_a + array( 'policy' => array( 'respond' => 'always', 'criteria' => 'Questions about events' ) ) );
$run( 'update-member', $routed_scope + array( 'operation' => 'set', 'member' => 'user:2' ) );
add_filter( 'agents_chat_permission', static fn ( $allowed ) => $allowed || 2 === get_current_user_id() );
$GLOBALS['channel_smoke_user'] = 2;
$result = $run( 'chat', $chat + array( 'message' => 'Side conversation' ) );
$stored = WP_Agent_Conversation_Sessions::get_store()->get_session( $routed['session_id'] )['messages'];
$assert( 'Questions about events', $judged_by, 'the runtime gets the criteria to judge by' );
$assert( true, is_array( $result ) ? ( $result['responders'][0]['declined'] ?? false ) : $result, 'judge flag allows a runtime to decline' );
$assert( 'Side conversation', end( $stored )['content'], 'declining adds no reply to the transcript' );

// Exercise conversation notifications through routed ingress and claim-bound writes.
function has_action( string $hook ): bool {
	return ! empty( $GLOBALS['__agents_api_smoke_actions'][ $hook ] );
}
function wp_strip_all_tags( string $text, bool $remove_breaks = false ): string {
	return strip_tags( $text );
}
function wp_html_excerpt( string $text, int $length ): string {
	return mb_substr( $text, 0, $length );
}
function get_users( array $args ): array {
	if ( 'wp_agents_api_approval_modes' === ( $args['meta_key'] ?? null ) ) {
		return array();
	}
	if ( isset( $args['include'] ) ) {
		return array_values( array_diff( $args['include'], $GLOBALS['channel_smoke_deleted_users'] ?? array() ) );
	}
	if ( array( 'edit_posts', 'agents_team_member' ) === ( $args['capability__in'] ?? null ) ) {
		if ( empty( $args['number'] ) || 'ID' !== $args['fields'] || array( 'display_name' => 'ASC', 'ID' => 'ASC' ) !== $args['orderby'] ) {
			throw new RuntimeException( 'Expected a bounded, ordered candidate query.' );
		}
		return array_slice( array( '2', '1', '3', '4', '5' ), $args['offset'], $args['number'] );
	}
	return array( '1', '3' ); // User 3 can decide but has no conversation access.
}
function user_can( int $id, string $capability ): bool {
	$caps = array(
		'read'           => in_array( $id, array( 1, 2, 3, 5, 6 ), true ),
		'manage_options' => in_array( $id, array( 1, 3 ), true ),
		'edit_posts'     => in_array( $id, array( 1, 2, 5 ), true ),
	);
	if ( in_array( $id, $GLOBALS['channel_smoke_team'] ?? array(), true ) || 5 === $id ) {
		$caps['agents_team_member'] = 5 !== $id;
	}
	return apply_filters( 'user_has_cap', $caps )[ $capability ] ?? false;
}

// Native channel lifecycle: Alice (1) creates #team with bot-a, Bob (2) joins and starts a thread, Carol (3) stays outside.
$GLOBALS['channel_smoke_user'] = 3;
$assert( 'permission_denied', $run( 'create-channel', array( 'name' => 'nope', 'agent' => 'bot-a' ) ), 'people without edit_posts cannot create channels' );
$GLOBALS['channel_smoke_user'] = 1;
$assert( 'agents_channel_unknown_agent', $run( 'create-channel', array( 'name' => 'nope', 'agent' => 'bot-missing' ) ), 'the channel agent must be registered' );
add_filter( 'agents_chat_permission', static fn ( $allowed, array $input ) => $allowed && ! ( 2 === get_current_user_id() && 'bot-c' === ( $input['agent'] ?? '' ) ), 20, 2 );
$GLOBALS['channel_smoke_user'] = 2;
$assert( 'agents_channel_agent_forbidden', $run( 'create-channel', array( 'name' => 'nope', 'agent' => 'bot-c' ) ), 'people can only add an agent they can chat with' );
$GLOBALS['channel_smoke_user'] = 1;
$assert( 'agents_channel_invalid_parent', $run( 'create-channel', array( 'name' => 'nope', 'agent' => 'bot-a', 'parent_id' => $channel['id'] ) ), 'native channels nest only under native channels' );
$assert( 'agents_channel_invalid_parent', $run( 'create-channel', array( 'name' => 'nope', 'agent' => 'bot-a', 'parent_id' => $native['id'] ) ), 'the parent must be readable by the creator' );
$space = $run( 'create-channel', array( 'name' => 'Studio', 'agent' => 'bot-a' ) )['channel'];
$team = $run( 'create-channel', array( 'name' => 'team', 'agent' => 'bot-a', 'parent_id' => $space['id'] ) )['channel'];
$assert( array( '', 'members', 1, $space['id'] ), array( $team['connector'], $team['visibility'], $team['created_by'], $team['parent_id'] ), 'creator owns a members-only native child channel' );
$team_scope = $member_scope( 'channel', $team['id'] );

// A channel can be about a site, here or elsewhere.
$assert( null, $team['site_url'], 'a channel is about no site by default' );
$assert( 'agents_channel_invalid_site', $run( 'create-channel', array( 'name' => 'nope', 'agent' => 'bot-a', 'site_url' => 'javascript:alert(1)' ) ), 'the site must be a web address' );
$shop = $run( 'create-channel', array( 'name' => 'shop', 'agent' => 'bot-a', 'site_url' => 'https://shop.example/' ) )['channel'];
$assert( 'https://shop.example', $shop['site_url'], 'a channel is created with its site' );
$assert( array( 'store', 'https://shop.example' ), array_values( array_intersect_key( $run( 'update-channel', array( 'id' => $shop['id'], 'name' => 'store' ) )['channel'], array( 'name' => 1, 'site_url' => 1 ) ) ), 'renaming keeps the site' );
$assert( 'https://elsewhere.example/blog', $run( 'update-channel', array( 'id' => $shop['id'], 'site_url' => 'https://elsewhere.example/blog' ) )['channel']['site_url'], 'the site can change' );
$assert( array( 'https://elsewhere.example/blog' ), array_column( array_filter( $run( 'list-channels' )['channels'], static fn ( array $row ): bool => $row['id'] === $shop['id'] ), 'site_url' ), 'channel lists return the site' );
$assert( null, $run( 'update-channel', array( 'id' => $shop['id'], 'site_url' => null ) )['channel']['site_url'], 'the site can be cleared' );
$assert( 'agents_channel_bridged', $run( 'update-channel', array( 'id' => $channel['id'], 'name' => 'mine now' ) ), 'a bridged channel keeps its platform name' );

// Exercise the schema upgrade from version 6 with existing channels and metadata.
$GLOBALS['wpdb']->pdo->exec( 'ALTER TABLE ' . $store->table_name() . ' DROP COLUMN instructions' );
update_option( WP_Agent_Channel_Store::SCHEMA_VERSION_OPTION, '6' );
do_action( 'init' );
$GLOBALS['channel_smoke_user'] = 0;
$legacy = $run( 'get-channel', array( 'id' => $channel['id'] ) + $bot_a )['channel'];
$assert( WP_Agent_Channel_Store::SCHEMA_VERSION, get_option( WP_Agent_Channel_Store::SCHEMA_VERSION_OPTION ), 'initialization upgrades a legacy channel table' );
$assert( array( $channel['id'], $metadata, null ), array( $legacy['id'], $legacy['metadata'], $legacy['instructions'] ), 'the upgrade preserves channel data and leaves instructions unset' );
$GLOBALS['channel_smoke_user'] = 1;
$assert( 'Bridge guidance', $run( 'update-channel', array( 'id' => $channel['id'], 'instructions' => 'Bridge guidance' ) )['channel']['instructions'], 'a bridged channel can set local instructions' );
$GLOBALS['channel_smoke_user'] = 0;
$assert( 'Bridge guidance', $run( 'record-channel', $channel_identity + $bot_a )['channel']['instructions'], 'bridge re-records keep local instructions' );
$GLOBALS['channel_smoke_user'] = 1;

$instructions = "  Triage releases.\n\nKeep replies brief. \n";
$note = $run( 'create-channel', array( 'name' => 'Notes', 'instructions' => $instructions ) )['channel'];
$note_id = array( 'id' => $note['id'] );
$assert( $instructions, $note['instructions'], 'create returns instructions with whitespace intact' );
$assert( $instructions, $run( 'update-channel', $note_id + array( 'name' => 'Release notes' ) )['channel']['instructions'], 'an omitted instructions field keeps the text' );
$assert( $instructions, array_column( $run( 'list-channels' )['channels'], 'instructions', 'id' )[ $note['id'] ], 'the channel list includes instructions' );
$max_text = str_repeat( 'é', WP_Agent_Channel_Store::INSTRUCTIONS_MAX_LENGTH );
$assert( $max_text, $run( 'update-channel', $note_id + array( 'instructions' => $max_text ) )['channel']['instructions'], 'the limit counts characters rather than bytes' );
foreach ( array( 'create-channel' => array( 'name' => 'Too long' ), 'update-channel' => $note_id ) as $ability => $target ) {
	$error = $run( $ability, $target + array( 'instructions' => $max_text . 'a' ) );
	$assert( 'agents_channel_invalid_instructions', $error, "$ability rejects over-limit instructions" );
	$assert( 400, is_wp_error( $error ) ? $error->get_error_data()['status'] : null, "$ability rejects over-limit instructions with HTTP 400" );
}
$assert( $max_text, $run( 'get-channel', $note_id )['channel']['instructions'], 'an invalid update keeps the stored instructions' );
$assert( null, $run( 'update-channel', $note_id + array( 'instructions' => '' ) )['channel']['instructions'], 'an empty string clears instructions' );
$assert( 'permission_denied', $run( 'update-channel', $note_id + array( 'instructions' => 'nope' ) + $bot_a ), 'agent tokens cannot change instructions' );
$GLOBALS['channel_smoke_user'] = 2;
$assert( 'permission_denied', $run( 'update-channel', array( 'id' => $shop['id'], 'name' => 'nope' ) ), 'only people who manage a channel can update it' );
$assert( 'permission_denied', $run( 'update-channel', array( 'id' => $shop['id'], 'name' => 'nope' ) + $bot_a ), 'agents cannot update channels' );
$GLOBALS['channel_smoke_user'] = 1;
$team_roster = $run( 'list-members', $team_scope )['members'];
$assert( array( array( 'user:1' => false, 'agent:bot-a' => false ), 'always' ), array( array_column( $team_roster, 'inherited', 'member' ), $team_roster[1]['policy']['respond'] ), 'creator and agent join the channel as direct members' );
$assert( true, $run( 'update-member', $team_scope + array( 'operation' => 'set', 'member' => 'user:2' ) )['success'] ?? false, 'creator adds Bob' );
$team_owner = array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $team['id'] ) );
$GLOBALS['channel_smoke_user'] = 2;
$assert( 'permission_denied', $run( 'update-member', $team_scope + array( 'operation' => 'set', 'member' => 'user:3' ) ), 'members cannot manage the roster' );
$thread = $run( 'create-conversation-session', $team_owner + array( 'agent' => 'bot-a' ) )['session']['session_id'] ?? null;
$transcripts->update_title( (string) $thread, 'Launch plan' );
$assert( 'Reply from bot-a', $run( 'chat', array( 'session_id' => $thread, 'agent' => 'bot-a', 'message' => 'Draft the launch plan' ) )['reply'] ?? null, 'bot-a answers Bob in the thread' );
$GLOBALS['channel_smoke_user'] = 1;
$assert( array( $thread ), array_column( $run( 'list-conversation-sessions', $team_owner )['sessions'], 'session_id' ), 'Alice sees Bob’s thread' );

$team_main = $run( 'create-conversation-session', $team_owner + array( 'main' => true ) )['session']['session_id'];
$shop_main = $run( 'create-conversation-session', array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $shop['id'] ), 'main' => true ) )['session']['session_id'];
$team_id = array( 'id' => $team['id'] );
$compose = static fn( string $session_id ): string => $run( 'compose-chat-context', array( 'session_id' => $session_id, 'client_context' => array( 'instructions' => 'Caller guidance' ) ) )['text'];
$before = array_map( $compose, array( $team_main, $thread, $shop_main ) );
$run( 'update-channel', array( 'id' => $space['id'], 'instructions' => 'Parent guidance' ) );
$run( 'update-channel', $team_id + array( 'instructions' => $instructions ) );
$parent_context = "\n\nChannel instructions:\nParent guidance\nEnd channel instructions.";
$expected = $parent_context . "\n\nChannel instructions:\n" . $instructions . "\nEnd channel instructions.";
$assert( array( $before[0] . $expected, $before[1] . $expected, $before[2] ), array_map( $compose, array( $team_main, $thread, $shop_main ) ), 'stored instructions apply parent-first to the main and thread, not other channels or caller hints' );
$GLOBALS['channel_smoke_user'] = 2;
$assert( $instructions, $run( 'get-channel', $team_id )['channel']['instructions'], 'a reader who cannot manage the channel can read instructions' );
$assert( 'permission_denied', $run( 'update-channel', $team_id + array( 'instructions' => 'nope' ) ), 'a non-manager cannot change instructions' );
$GLOBALS['channel_smoke_user'] = 1;
$run( 'update-channel', $team_id + array( 'instructions' => 'New guidance' ) );
$assert( $before[1] . $parent_context . "\n\nChannel instructions:\nNew guidance\nEnd channel instructions.", $compose( $thread ), 'the existing thread sees an edit on its next turn' );
$assert( null, $run( 'update-channel', $team_id + array( 'instructions' => null ) )['channel']['instructions'], 'null clears instructions' );
$assert( $before[1] . $parent_context, $compose( $thread ), 'clearing the child removes only its own instructions' );
$run( 'update-channel', array( 'id' => $space['id'], 'instructions' => null ) );
$assert( $before[1], $compose( $thread ), 'clearing all instructions restores the original context' );

// Alice and Bob share a channel with Bot C, but only Alice can chat with it.
$chat_access_channel = $run( 'create-channel', array( 'name' => 'Bot access', 'agent' => 'bot-c', 'members' => array( 'user:2' ) ) )['channel'];
$chat_access_owner = array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $chat_access_channel['id'] ) );
$chat_access_session = $run( 'create-conversation-session', $chat_access_owner + array( 'main' => true ) )['session']['session_id'];
foreach ( array( 1 => true, 2 => false ) as $user_id => $can_chat ) {
	$GLOBALS['channel_smoke_user'] = $user_id;
	foreach ( array( 'channel' => $chat_access_channel['id'], 'session' => $chat_access_session ) as $type => $scope_id ) {
		$roster = $run( 'list-members', $member_scope( $type, $scope_id ) )['members'];
		$assert( array( 'agent:bot-c' => $can_chat ), array_column( $roster, 'can_chat', 'member' ), "user $user_id sees their chat access on agent rows only in the $type roster" );
	}
	$result = $run( 'chat', array( 'session_id' => $chat_access_session, 'message' => 'Hello @bot-c', 'mentions' => array( $mention( 'bot-c' ) ) ) );
	$assert( $can_chat ? array( 'bot-c' ) : array(), array_column( $result['responders'], 'agent_slug' ), "Bot C answers user $user_id only when their roster says they can chat" );
}
$GLOBALS['channel_smoke_user'] = 1;

// A channel without an agent: people talk, and an agent answers once mentioned.
$people = $run( 'create-channel', array( 'name' => 'people', 'members' => array( 'user:2' ) ) )['channel'];
$people_scope = $member_scope( 'channel', $people['id'] );
$assert( array( 'user:1', 'user:2' ), array_column( $run( 'list-members', $people_scope )['members'], 'member' ), 'a channel can start without an agent' );
$people_thread = $run( 'create-conversation-session', array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $people['id'] ) ) )['session'];
$assert( '', $people_thread['agent_slug'] ?? '', 'its thread belongs to no agent' );

$people_channel = array( 'id' => $people['id'] );
$people_owner = array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $people['id'] ) );
$main_request = $people_owner + array( 'main' => true );
$empty = $run( 'get-channel', $people_channel )['channel'];
$assert( array( null, null ), array( $empty['main_session_id'], $empty['main_activity_gmt'] ), 'a channel starts without a main conversation or main activity' );
// Let Alice claim the main conversation after Bob reads the empty slot. Bob then inserts and loses his claim.
$winner = null;
$GLOBALS['wpdb']->after_main_read = static function () use ( $run, $main_request, &$winner ): void {
	$GLOBALS['channel_smoke_user'] = 1;
	$winner = $run( 'create-conversation-session', $main_request );
	$GLOBALS['channel_smoke_user'] = 2;
};
$GLOBALS['channel_smoke_user'] = 2;
$GLOBALS['wpdb']->writes = array();
$main = $run( 'create-conversation-session', $main_request );
$race_writes = array_values( array_filter( $GLOBALS['wpdb']->writes, static fn ( string $sql ): bool => str_starts_with( $sql, 'INSERT INTO `wp_agents_api_sessions`' ) || str_contains( $sql, 'SET main_session_id =' ) || 'ROLLBACK' === $sql ) );
$assert( array( 5, true, 'ROLLBACK' ), array( count( $race_writes ), str_starts_with( $race_writes[2] ?? '', 'INSERT INTO `wp_agents_api_sessions`' ), $race_writes[4] ?? null ), 'the loser inserts a candidate before attempting the claim and rolls it back' );
$assert( $winner, $main, 'the losing request returns the same session as the winner' );
$main_id = $main['session']['session_id'];
$assert( array( true, '' ), array( $main['session']['is_main'], $main['session']['agent_slug'] ), 'the main conversation is marked and has no assigned agent' );
$all_people_sessions = $run( 'list-conversation-sessions', $people_owner + array( 'include_main' => true ) )['sessions'];
$assert( array( $main_id, $people_thread['session_id'] ), array_column( $all_people_sessions, 'session_id' ), 'including main returns the winner and the thread, with no losing candidate left behind' );
$assert( array( $people_thread['session_id'] ), array_column( $run( 'list-conversation-sessions', $people_owner + array( 'limit' => 1 ) )['sessions'], 'session_id' ), 'thread listing excludes main before applying the limit' );
$assert( $main_id, $run( 'get-channel', $people_channel )['channel']['main_session_id'], 'get-channel returns the main ID' );
$assert( $main_id, array_column( $run( 'list-channels' )['channels'], 'main_session_id', 'id' )[ $people['id'] ], 'list-channels returns the main ID' );
$main_activity = static fn (): array => array(
	$run( 'get-channel', $people_channel )['channel']['main_activity_gmt'],
	array_column( $run( 'list-channels' )['channels'], 'main_activity_gmt', 'id' )[ $people['id'] ],
);
$assert( array( null, null ), $main_activity(), 'a main conversation with no messages has no activity' );
$GLOBALS['channel_smoke_user'] = 1;
$assert( 'none', $run( 'get-channel', $people_channel )['channel']['effective_threads'], 'bots answer in the main conversation by default' );
$GLOBALS['channel_smoke_user'] = 2;
$run( 'chat', array( 'session_id' => $main_id, 'message' => 'Main conversation check @bot-a', 'mentions' => array( $mention( 'bot-a' ) ) ) );
$main_read = $run( 'get-conversation-session', array( 'session_id' => $main_id ) )['session'];
$assert( array( true, 'Reply from bot-a' ), array( $main_read['is_main'], $main_read['messages'][1]['content'] ?? null ), 'a mentioned bot answers in the main conversation itself' );
$assert( array_fill( 0, 2, $main_read['last_activity_at'] ), $main_activity(), 'get and list return the time of the main post' );
$hit = $run( 'search-conversation-sessions', $people_owner + array( 'query' => 'Main conversation check' ) )['hits'][0];
$assert( array( $main_id, true ), array( $hit['session_id'], $hit['is_main'] ), 'search finds and marks messages in the main conversation' );
$assert( false, $transcripts->set_session_owner( $main_id, $team_owner['session_owner'] ), 'the main conversation cannot move to another owner' );

$main_input = array( 'session_id' => $main_id );
$source = $main_read['messages'][0];
$thread_request = array( 'parent_session_id' => $main_id, 'origin_item_id' => $source['id'], 'title' => 'Main check' );
$thread_saves = 0;
add_action( 'agents_api_conversation_messages_saved', static function () use ( &$thread_saves ): void {
	++$thread_saves;
} );
// Alice starts a thread from Bob’s message after Bob has observed an empty claim.
$winner = null;
$GLOBALS['wpdb']->after_thread_read = static function () use ( $run, $thread_request, &$winner ): void {
	$GLOBALS['channel_smoke_user'] = 1;
	$winner = $run( 'create-conversation-session', $thread_request );
	$GLOBALS['channel_smoke_user'] = 2;
};
$GLOBALS['wpdb']->writes = array();
$called = array();
$created = $run( 'create-conversation-session', $thread_request );
$assert( array( $winner, $winner ), array( $created, $run( 'create-conversation-session', $thread_request ) ), 'overlapping and repeated thread requests return the same session' );
$assert( true, in_array( 'ROLLBACK', $GLOBALS['wpdb']->writes, true ), 'the losing thread claim rolls back its candidate' );
$from_message = $created['session'];
$linked_id = $from_message['session_id'];
$assert( 'Main check', $from_message['title'], 'a supplied title is kept instead of the message text' );
$assert( array( $source['id'], $main_id, $source, '2' ), array( $from_message['origin_item_id'], $from_message['parent_session_id'], $from_message['messages'][0], (string) $from_message['messages'][0]['metadata']['author_id'] ), 'the thread starts with the stored message and its original author' );
$assert( array( array(), 0 ), array( $called, $thread_saves ), 'copying a mention runs no bot and publishes no message event' );
$assert( $source['id'], $run( 'get-conversation-session', array( 'session_id' => $linked_id ) )['session']['origin_item_id'], 'reading the thread returns the origin ID' );
$listed_threads = $run( 'list-conversation-sessions', $people_owner )['sessions'];
$assert( array( 2, array( $source['id'] ) ), array( count( $listed_threads ), array_column( $listed_threads, 'origin_item_id' ) ), 'listing returns the origin and no losing candidate' );
$people_followed = $people_owner + array( 'followed_only' => true );
$assert( array( $linked_id ), array_column( $run( 'list-conversation-sessions', $people_followed )['sessions'], 'session_id' ), 'the source author follows the thread Alice started' );
$GLOBALS['channel_smoke_user'] = 1;
$assert( array( $linked_id, $people_thread['session_id'] ), array_column( $run( 'list-conversation-sessions', $people_followed )['sessions'], 'session_id' ), 'the creator follows both threads she started' );
$GLOBALS['channel_smoke_user'] = 2;
$GLOBALS['wpdb']->reads = array();
$linked = $run( 'get-conversation-session', $main_input )['session']['messages'];
$thread_queries = array_filter( $GLOBALS['wpdb']->reads, static fn ( string $sql ): bool => str_contains( $sql, 'origin_item_key IN' ) );
$assert( array( 1, array( $linked_id, 'Main check', 1, $from_message['last_activity_at'] ), false ), array( count( $thread_queries ), array_values( array_intersect_key( $linked[0]['thread'], array_flip( array( 'session_id', 'title', 'message_count', 'last_activity_at' ) ) ) ), isset( $linked[1]['thread'] ) ), 'the main page includes only matching thread summaries from one lookup' );
$assert( 'agents_channel_thread_requires_main', $run( 'create-conversation-session', array( 'parent_session_id' => $linked_id ) + $thread_request ), 'a message in a thread cannot start another thread' );
$assert( 'agents_channel_thread_message_not_found', $run( 'create-conversation-session', array( 'origin_item_id' => 'missing' ) + $thread_request ), 'the origin must identify a message in the parent' );
$assert( 'agents_channel_thread_requires_main', $run( 'create-conversation-session', array( 'parent_session_id' => $session['session_id'] ) + $thread_request + $bot_a ), 'connector conversations cannot start message threads' );
$transcripts->delete_session( $linked_id );
$assert( false, isset( $run( 'get-conversation-session', $main_input )['session']['messages'][0]['thread'] ), 'deleting a thread clears the message’s link' );
$reopened = $run( 'create-conversation-session', array_diff_key( $thread_request, array( 'title' => true ) ) )['session'];
$assert( array( true, $source['content'] ), array( $reopened['session_id'] !== $linked_id, $reopened['title'] ), 'a new thread defaults to its short source text' );
$transcripts->delete_session( $reopened['session_id'] );
$attachment = array( 'type' => 'file', 'url' => 'https://example.test/notes.txt' );
$GLOBALS['channel_smoke_user'] = 1;
$run( 'append-conversation-session', $main_input + array( 'messages' => array( array( 'id' => 'notes', 'role' => 'user', 'content' => 'Notes', 'attachments' => array( $attachment ), 'created_at' => '2026-01-01T01:02:03Z' ) ) ) );
$GLOBALS['channel_smoke_user'] = 2;
$notes_thread = $run( 'create-conversation-session', array( 'origin_item_id' => 'notes' ) + $thread_request )['session'];
$bob_main = $run( 'get-conversation-session', $main_input )['session'];
$GLOBALS['channel_smoke_user'] = 1;
$alice_main = $run( 'get-conversation-session', $main_input + array( 'viewer' => 'user:2', 'principal' => array( 'acting_user_id' => 2 ) ) )['session'];
$assert( array( 'user:1', 'user:2' ), array( $alice_main['viewer'] ?? null, $bob_main['viewer'] ?? null ), 'each reader gets their authenticated viewer, not a claimed identity' );
$assert( wp_json_encode( $bob_main['messages'] ), wp_json_encode( $alice_main['messages'] ), 'both readers get the same main conversation messages' );
$user_messages = array_filter( $alice_main['messages'], static fn ( array $item ): bool => 'user' === $item['role'] );
$assert( array( '2', '1' ), array_values( array_map( static fn ( array $item ) => $item['metadata']['author_id'] ?? null, $user_messages ) ), 'user messages in main keep the author IDs of both people' );
$GLOBALS['channel_smoke_user'] = 2;
$notes = $run( 'get-conversation-session', $main_input + array( 'cursor' => 2, 'limit' => 1 ) )['session']['messages'][0];
$assert( array( array( $attachment ), '2026-01-01T01:02:03Z', $notes_thread['session_id'] ), array( $notes_thread['messages'][0]['attachments'], $notes_thread['messages'][0]['created_at'], $notes['thread']['session_id'] ), 'the copy keeps attachments and time, and the next page links to it' );
// Bob reads two threads in one page, including a thread he did not start or answer.
$answered = $run( 'create-conversation-session', $thread_request )['session']['session_id'];
$long_reply = str_repeat( 'é', 205 );
$transcripts->append_messages( $answered, array(
	array( 'role' => 'user', 'content' => 'A reply', 'metadata' => array( 'author_id' => '1' ) ),
	array( 'role' => 'assistant', 'content' => '<b>' . $long_reply . '</b>', 'metadata' => array( 'agent_slug' => 'bot-a' ), 'created_at' => '2026-01-01T01:02:04Z' ),
	array( 'role' => 'assistant', 'type' => 'tool_call', 'content' => 'Tool call', 'metadata' => array( 'agent_slug' => 'bot-b' ) ),
) );
$GLOBALS['wpdb']->reads = array();
$page_threads = array_column( $run( 'get-conversation-session', $main_input + array( 'limit' => 3 ) )['session']['messages'], 'thread', 'id' );
$queries = array_filter( $GLOBALS['wpdb']->reads, static fn ( string $sql ): bool => str_contains( $sql, 'm.sequence + 50' ) );
$details = array_flip( array( 'last_message', 'participants' ) );
$summary = $page_threads[ $source['id'] ];
$preview = $summary['last_message'];
$assert( array( 1, 2, 'assistant', 'bot-a', str_repeat( 'é', 200 ), '2026-01-01 01:02:04', array( 'bot-a', '1', '2' ) ), array( count( $queries ), count( $page_threads ), $preview['role'], $preview['author']->agent_slug, $preview['preview'], $preview['created_gmt'], array_map( static fn ( object $author ): string => $author->agent_slug ?? $author->author_id, $summary['participants'] ) ), 'one page previews the latest text reply and orders distinct authors by their last post' );
$quiet_summary = $page_threads['notes'];
$assert( array( null, array( '1' ) ), array( $quiet_summary['last_message'], array_column( $quiet_summary['participants'], 'author_id' ) ), 'a copied origin counts as a participant, not as a reply' );
$list = array_column( $run( 'list-conversation-sessions', $people_owner )['sessions'], null, 'session_id' );
foreach ( $page_threads as $summary ) {
	$assert( wp_json_encode( array_intersect_key( $summary, $details ) ), wp_json_encode( array_intersect_key( $list[ $summary['session_id'] ], $details ) ), 'the channel list returns the same thread details' );
}
$agent_page = $run( 'get-conversation-session', $main_input + $bot_a )['session']['messages'];
$agent_threads = array_column( $agent_page, 'thread' );
$basic_fields = array( 'session_id', 'title', 'message_count', 'last_activity_at' );
$assert( array( $basic_fields, $basic_fields ), array_map( 'array_keys', $agent_threads ), 'an agent sees only basic summaries of threads it cannot open' );
$transcripts->delete_session( $answered );
$transcripts->delete_session( $notes_thread['session_id'] );
foreach ( array(
	'whitespace' => array( "  Line one\n\tLine two  ", 'Line one Line two' ),
	'long words' => array( str_repeat( 'review ', 11 ) . 'checklist', rtrim( str_repeat( 'review ', 11 ) ) . '…' ),
	'multibyte'  => array( str_repeat( 'é', 81 ), str_repeat( 'é', 79 ) . '…' ),
	'no text'    => array( '', '' ),
) as $label => list( $content, $title ) ) {
	$run( 'append-conversation-session', $main_input + array( 'messages' => array( array( 'id' => $label, 'role' => 'user', 'content' => $content, 'attachments' => array( $attachment ) ) ) ) );
	$named = $run( 'create-conversation-session', array( 'origin_item_id' => $label, 'title' => '' ) + $thread_request );
	$assert( $title, $named['session']['title'] ?? $named, "thread title from $label" );
}
foreach ( array(
	'addressed'     => array( '@Bot A, @bot-b how much notice?', 'how much notice?' ),
	'only a name'   => array( '@Bot A', '@Bot A' ),
	'longer name'   => array( '@Bot Anna is out', '@Bot Anna is out' ),
	'name in text'  => array( 'Please check @Bot A', 'Please check @Bot A' ),
	'not mentioned' => array( '@Bot C hello', '@Bot C hello' ),
) as $label => list( $content, $title ) ) {
	$run( 'append-conversation-session', $main_input + array( 'messages' => array( array( 'id' => $label, 'role' => 'user', 'content' => $content, 'metadata' => array( 'mentions' => array( $mention( 'bot-a' ), $mention( 'bot-b' ) ) ) ) ) ) );
	$named = $run( 'create-conversation-session', array( 'origin_item_id' => $label, 'title' => '' ) + $thread_request );
	$assert( $title, $named['session']['title'] ?? $named, "thread title when the message is $label" );
}
$GLOBALS['channel_smoke_user'] = 3;
$assert( 'agents_conversation_session_owner_forbidden', $run( 'create-conversation-session', $main_request ), 'a nonmember cannot get or create the main conversation' );
$assert( 'agents_conversation_session_owner_forbidden', $run( 'create-conversation-session', $thread_request ), 'a nonmember cannot start a message thread' );
$assert( 'agents_channel_main_requires_native', $run( 'create-conversation-session', $owner + $bot_a + array( 'main' => true ) ), 'connector channels reject a main conversation' );
$GLOBALS['channel_smoke_user'] = 1;
$transcripts->delete_session( $main_id );
$assert( null, $run( 'get-channel', $people_channel )['channel']['main_session_id'], 'a deleted main conversation is no longer exposed' );
$replacement = $run( 'create-conversation-session', $main_request )['session']['session_id'];
$assert( true, $replacement !== $main_id && $replacement === $run( 'create-conversation-session', $main_request )['session']['session_id'], 'a stale claim is replaced once' );

// Native main chat uses a message thread; retries cannot post or run twice.
update_option( 'agents_api_default_threads', 'per-message' );
$main_chat = array( 'session_id' => $replacement );
$ask = $main_chat + array( 'run_id' => 'main-mention', 'message' => 'Please check @bot-a', 'mentions' => array( $mention( 'bot-a' ) ) );
$called = array();
$posted = $run( 'chat', $ask );
$answer_thread = array( 'session_id' => $posted['session_id'] );
$original = $run( 'get-conversation-session', $main_chat )['session']['messages'][0];
$answer = $run( 'get-conversation-session', $answer_thread )['session'];
$assert( true, in_array( $posted['session_id'], array_column( $run( 'list-conversation-sessions', $people_followed )['sessions'], 'session_id' ), true ), 'the author follows the thread started by the bot answer' );
$assert( array( $replacement, $posted['session_id'], $original['id'], array( $ask['message'], 'Reply from bot-a' ) ), array( $posted['message_session_id'], $original['thread']['session_id'], $answer['origin_item_id'], array_column( $answer['messages'], 'content' ) ), 'a mention is posted in main and answered in its linked thread, with the mention first' );
$assert( $ask['message'], $answer['title'], 'the automatically started thread also uses the source text' );
// Set a distinct main timestamp so a same-second thread post cannot hide a regression.
$main_time = '2025-01-01 00:00:00';
$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'UPDATE %i SET last_activity_gmt = %s WHERE session_id = %s', $transcripts->table_name(), $main_time, $replacement ) );
$assert( 'agents_chat_run_already_started', $run( 'chat', $ask ), 'retrying a main message does not start a second turn' );
$assert( array( array( 'bot-a' ), 1, 2 ), array( $called, count( $run( 'get-conversation-session', $main_chat )['session']['messages'] ), count( $run( 'get-conversation-session', $answer_thread )['session']['messages'] ) ), 'retry changes neither transcript and calls no bot' );
$followup = $run( 'chat', $answer_thread + array( 'message' => 'One more thing @bot-a', 'mentions' => array( $mention( 'bot-a' ) ) ) );
$assert( array( $posted['session_id'], 'Reply from bot-a' ), array( $followup['session_id'], $followup['reply'] ), 'a follow-up is answered in the same thread' );
$assert( array( $main_time, $main_time ), $main_activity(), 'new posts in a thread do not change main activity' );
$run( 'update-channel', $people_channel + array( 'name' => 'People renamed' ) );
$assert( array( $main_time, $main_time ), $main_activity(), 'renaming the channel does not change main activity' );
$quiet = $run( 'chat', $main_chat + array( 'message' => 'Lunch?' ) );
$quiet_message = $run( 'get-conversation-session', $main_chat )['session']['messages'][1];
$assert( array( $replacement, array(), 'Lunch?', false ), array( $quiet['session_id'], $quiet['responders'], $quiet_message['content'], isset( $quiet_message['thread'] ) ), 'a message to nobody stays in main without a thread' );
$streamed = array();
AgentsAPI\AI\Connectors\agents_chat_jsonrpc_stream_turn( 1, array( 'agent' => 'bot-a', 'run_id' => 'main-stream' ) + $ask, static function ( array $frame ) use ( &$streamed ): void {
	$streamed = $frame;
}, '1.0' );
$stream_thread = $run( 'get-conversation-session', $main_chat )['session']['messages'][2]['thread']['session_id'];
$assert( array( $stream_thread, $replacement ), array( $streamed['result']['statusUpdate']['contextId'], $streamed['result']['statusUpdate']['metadata']['message_session_id'] ), 'streaming reports the thread as the run context and main as the posting session' );

update_option( 'agents_api_default_threads', 'existing-only' );
$parent_setting = $run( 'create-channel', array( 'name' => 'Reply settings parent', 'threads' => 'none' ) )['channel'];
$child_setting = $run( 'create-channel', array( 'name' => 'Reply settings child', 'parent_id' => $parent_setting['id'], 'threads' => 'per-message' ) )['channel'];
$child_input = array( 'id' => $child_setting['id'] );
$assert( array( 'per-message', 'per-message' ), array( $child_setting['threads'], $child_setting['effective_threads'] ), 'a channel setting overrides the parent and site' );
$assert( 'none', $run( 'update-channel', $child_input + array( 'threads' => null ) )['channel']['effective_threads'], 'clearing the channel setting inherits the parent before the site' );
$run( 'update-channel', array( 'id' => $parent_setting['id'], 'threads' => null ) );
$assert( 'existing-only', $run( 'get-channel', $child_input )['channel']['effective_threads'], 'with neither channel set, the site setting applies' );
$silent = $run( 'chat', array( 'run_id' => 'main-existing-only' ) + $ask );
$in_thread = $run( 'chat', $answer_thread + array( 'message' => 'Still here @bot-a', 'mentions' => array( $mention( 'bot-a' ) ) ) );
$assert( array( $replacement, array(), 'Reply from bot-a' ), array( $silent['session_id'], $silent['responders'], $in_thread['reply'] ), 'existing-only answers in an existing thread but not in main' );
update_option( 'agents_api_default_threads', 'per-message' );

// An addressed follow-up uses only the author's latest mention in this thread.
$addressed_channel = $run( 'create-channel', array( 'name' => 'Addressed replies', 'members' => array( 'user:2' ), 'threads' => 'per-message' ) )['channel'];
$addressed_scope = $member_scope( 'channel', $addressed_channel['id'] );
foreach ( array( 'bot-a', 'bot-b' ) as $slug ) {
	$updated = $run( 'update-member', $addressed_scope + array( 'member' => 'agent:' . $slug, 'operation' => 'set', 'policy' => array( 'respond' => 'mention', 'continue' => 'addressed' ) ) );
	$assert( true, $updated['success'] ?? false, "$slug accepts the addressed policy" );
}
$addressed_main = $run( 'create-conversation-session', array( 'main' => true, 'session_owner' => array( 'type' => 'channel', 'key' => (string) $addressed_channel['id'] ) ) )['session']['session_id'];
$origin = $run( 'chat', array( 'session_id' => $addressed_main, 'message' => 'Check this', 'mentions' => array( $mention( 'bot-a' ) ) ) );
$addressed_thread = $origin['session_id'];
$assert( array( 'bot-a' ), array_column( $origin['responders'], 'agent_slug' ), 'a mention opens the addressed thread' );
$assert( true, $addressed_main !== $addressed_thread, 'the mention was answered in a thread' );

// Put the origin outside the latest transcript page, behind mentions not written by Alice.
$unattributed = array( 'role' => 'assistant', 'content' => 'Imported note', 'metadata' => array( 'mentions' => array( $mention( 'bot-b' ) ) ) );
$agent_note = array( 'metadata' => array( 'agent_slug' => 'bot-a', 'author_id' => '1' ) + $unattributed['metadata'] ) + $unattributed;
$assert( true, $transcripts->append_messages( $addressed_thread, array_fill( 0, 100, $unattributed ) ), 'the thread spans more than one transcript page' );
$assert( true, $transcripts->append_messages( $addressed_thread, array( $agent_note ) ), 'an agent wrote a mention while acting for Alice' );
foreach ( array(
	array( 1, $addressed_main, 'A separate post', array(), array() ),
	array( 2, $addressed_thread, 'What happened?', array(), array() ),
	array( 1, $addressed_thread, 'Yes please', array(), array( 'bot-a' ) ),
	array( 2, $addressed_thread, 'Your turn', array( $mention( 'bot-b' ) ), array( 'bot-b' ) ),
	array( 1, $addressed_thread, 'Keep going', array(), array( 'bot-a' ) ),
	array( 2, $addressed_thread, 'Go on', array(), array( 'bot-b' ) ),
	array( 1, $addressed_thread, 'Compare notes', array( $mention( 'bot-b' ), $mention( 'bot-a' ) ), array( 'bot-a', 'bot-b' ) ),
	array( 1, $addressed_thread, 'Thanks, continue', array(), array( 'bot-a', 'bot-b' ) ),
) as list( $user_id, $session_id, $message, $mentions, $expected ) ) {
	$GLOBALS['channel_smoke_user'] = $user_id;
	$result = $run( 'chat', compact( 'session_id', 'message', 'mentions' ) );
	$assert( $expected, array_column( $result['responders'], 'agent_slug' ), "addressed routing: $message" );
}
// Mentions written via the transcript ability also count, including a person-only reset.
foreach ( array(
	array( $mention( 'bot-b' ), array( 'bot-b' ) ),
	array( array( 'type' => 'user', 'id' => 2 ), array() ),
) as list( $addressee, $expected ) ) {
	$run( 'append-conversation-session', array( 'session_id' => $addressed_thread, 'messages' => array( array(
		'role' => 'user', 'content' => 'Over to you', 'metadata' => array( 'mentions' => array( $addressee ) ),
	) ) ) );
	$result = $run( 'chat', array( 'session_id' => $addressed_thread, 'message' => 'Are you there?' ) );
	$assert( $expected, array_column( $result['responders'], 'agent_slug' ), "the stored {$addressee['type']} mention replaces the previous addressees" );
}
$run( 'delete-channel', array( 'id' => $addressed_channel['id'] ) );

$judge_channel = $run( 'create-channel', array( 'name' => 'Judged replies' ) )['channel'];
$judge_main = $run( 'create-conversation-session', array( 'main' => true, 'session_owner' => array( 'type' => 'channel', 'key' => (string) $judge_channel['id'] ) ) )['session']['session_id'];
foreach ( array( 'bot-a', 'bot-b' ) as $slug ) {
	$run( 'update-member', $member_scope( 'channel', $judge_channel['id'] ) + array( 'member' => 'agent:' . $slug, 'operation' => 'set', 'policy' => array( 'respond' => 'always', 'continue' => 'judge' ) ) );
}
$declined = $run( 'chat', array( 'session_id' => $judge_main, 'message' => 'Nothing to add' ) );
$declined_post = $run( 'get-conversation-session', array( 'session_id' => $judge_main ) )['session']['messages'][0];
$assert( array( $judge_main, array( true, true ), false ), array( $declined['session_id'], array_column( $declined['responders'], 'declined' ), isset( $declined_post['thread'] ) ), 'when all bots decline the main message, no empty thread remains' );

$queue = true;
$background = $run( 'chat', array( 'run_id' => 'main-background' ) + $ask );
$background_thread = array( 'session_id' => $background['session_id'] );
$assert( array( $background['session_id'], $replacement ), array( $claim['session_id'], $background['message_session_id'] ), 'a background run holds the thread, not the main conversation' );
// Give the session nonempty metadata so it serializes as an object for schema validation.
$transcripts->update_session_summary( $replacement, array( 'fixture' => true ), '', '' );
$working_fields = array_fill_keys( array( 'active_agents', 'next_agents', 'activity', 'waiting_agents' ), true );
$read_background = static function () use ( $run, $main_chat, $background, $people_owner, $working_fields, $assert ): array {
	$output = $run( 'get-conversation-session', $main_chat );
	$threads = array_column( array_column( $output['session']['messages'], 'thread' ), null, 'session_id' );
	$listed = array_column( $run( 'list-conversation-sessions', $people_owner )['sessions'], null, 'session_id' );
	$thread = array_intersect_key( $threads[ $background['session_id'] ], $working_fields );
	$assert( array_intersect_key( $listed[ $background['session_id'] ], $working_fields ), $thread, 'the message thread and the list report the same working fields' );
	return array( $output, $thread['active_agents'] ?? null );
};
list( $background_page, $active ) = $read_background();
$assert( array( array(), array( 'bot-a' ) ), array( $background_page['session']['active_agents'], $active ), 'only the message thread reports the working agent' );
$schema = $GLOBALS['channel_smoke_abilities']['agents/get-conversation-session']['output_schema'];
$validator = new AgentsAPI\AI\WP_Agent_Structured_Output_Request( $schema );
$assert( null, $validator->validate( json_decode( wp_json_encode( $background_page ) ) ), 'the working thread fits the get-conversation-session output schema' );
$waiting = $run( 'chat', $background_thread + array( 'message' => 'A queued follow-up', 'mentions' => array( $mention( 'bot-a' ) ) ) );
$assert( true, $waiting['queued'] ?? false, 'a follow-up queues on the active thread' );
$queue = false;
$status( $claim, 'completed' );
$assert( array(), $read_background()[1], 'the message thread reports no working agent once the run finishes' );
$assert( array( $ask['message'], 'A queued follow-up', 'Reply from bot-a' ), array_column( $run( 'get-conversation-session', $background_thread )['session']['messages'], 'content' ), 'the queued follow-up runs in the thread without duplicating either message' );

// Following is personal, persists across replays, and never grants access.
$follow_channel = $run( 'create-channel', array( 'name' => 'Following', 'members' => array( 'user:2', 'user:3' ) ) )['channel'];
$follow_owner   = array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $follow_channel['id'] ) );
$follow_only    = $follow_owner + array( 'followed_only' => true );
$followed_ids   = static fn ( array $page = array() ): array => array_column( $run( 'list-conversation-sessions', $follow_only + $page )['sessions'], 'session_id' );
$starter        = $run( 'create-conversation-session', $follow_owner )['session']['session_id'];
$target         = array( 'session_id' => $starter );
$assert( array( $starter ), $followed_ids(), 'an empty thread is followed by its starter' );
$GLOBALS['channel_smoke_user'] = 2;
$assert( array( false ), array_column( $run( 'list-conversation-sessions', $follow_owner )['sessions'], 'is_following' ), 'a reader does not automatically follow' );
$run( 'chat', $target + array( 'message' => 'First post by Bob' ) );
$assert( array( $starter ), $followed_ids(), 'posting through chat follows the thread' );
// A followed thread tells a finished reply from one still being written.
$runs = AgentsAPI\AI\WP_Agent_Chat_Run_Control::class;
$runs::start_run( 'followed-run', $starter, array( 'agent' => 'bot-a' ), null, $follow_owner['session_owner'] );
$transcripts->append_messages( $starter, array( array( 'id' => 'followed-reply', 'role' => 'assistant', 'content' => 'Working on', 'metadata' => array( 'agent_slug' => 'bot-a' ) ) ) );
$followed_state = static function () use ( $run, $follow_only ): array {
	$row = $run( 'list-conversation-sessions', $follow_only )['sessions'][0];
	return array( $row['last_message']['message_id'], $row['active_agents'], $row['next_agents'] );
};
$assert( array( 'followed-reply', array( 'bot-a' ), array() ), $followed_state(), 'the list names the latest reply and the agent still working' );
$runs::finish_run( 'followed-run', 'completed' );
$assert( array( 'followed-reply', array(), array() ), $followed_state(), 'nobody is working once the reply is finished' );
$GLOBALS['channel_smoke_user'] = 3;
$assert( array(), $followed_ids(), 'an uninvolved member still follows nothing' );
$GLOBALS['channel_smoke_user'] = 1;
$ping = array( 'id' => 'ping-1', 'role' => 'user', 'content' => 'Hello Carol', 'metadata' => array( 'mentions' => array( array( 'type' => 'user', 'id' => 3 ) ) ) );
$run( 'append-conversation-session', $target + array( 'messages' => array( $ping ) ) );
$GLOBALS['channel_smoke_user'] = 3;
$assert( array( $starter ), $followed_ids(), 'a structured mention follows the thread for the mentioned person' );
$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'UPDATE %i SET last_activity_gmt = %s WHERE session_id = %s', $transcripts->table_name(), '2025-01-01 00:00:00', $starter ) );
$activity = $run( 'get-conversation-session', $target )['session']['last_activity_at'];
$assert( array( 'is_following' => false ), $run( 'set-thread-following', $target + array( 'following' => false ) ), 'a reader can unfollow' );
$GLOBALS['channel_smoke_user'] = 1;
$run( 'append-conversation-session', $target + array( 'messages' => array( $ping ) ) );
$GLOBALS['channel_smoke_user'] = 3;
$assert( array( array(), $activity ), array( $followed_ids(), $run( 'get-conversation-session', $target )['session']['last_activity_at'] ), 'replaying a mention, unfollowing and reading do not change following or activity' );
$GLOBALS['channel_smoke_user'] = 1;
$run( 'append-conversation-session', $target + array( 'messages' => array( array( 'id' => 'ping-2' ) + $ping ) ) );
$GLOBALS['channel_smoke_user'] = 3;
$assert( array( array( $starter ), true ), array( $followed_ids(), $run( 'get-conversation-session', $target )['session']['last_activity_at'] > $activity ), 'a fresh mention follows again and advances activity' );
$run( 'set-thread-following', $target + array( 'following' => false ) );
$run( 'chat', $target + array( 'message' => 'A new post by Carol' ) );
$assert( array( $starter ), $followed_ids(), 'a new post follows again' );
$GLOBALS['channel_smoke_user'] = 1;
$second = $run( 'create-conversation-session', $follow_owner )['session']['session_id'];
$run( 'create-conversation-session', $follow_owner ); // Newer, but not followed by Carol.
// The older session has the latest post, even if a newer thread was created or followed later.
$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'UPDATE %i SET last_activity_gmt = %s WHERE session_id = %s', $transcripts->table_name(), '2099-01-01 00:00:00', $starter ) );
$GLOBALS['channel_smoke_user'] = 3;
$assert( array( 'is_following' => true ), $run( 'set-thread-following', array( 'session_id' => $second, 'following' => true ) ), 'a reader can explicitly follow' );
$assert( array( array( $starter ), array( $second ), array() ), array( $followed_ids( array( 'limit' => 1 ) ), $followed_ids( array( 'limit' => 1, 'offset' => 1 ) ), $followed_ids( array( 'limit' => 1, 'offset' => 2 ) ) ), 'followed-only pages skip unfollowed threads before applying limit and offset' );
$GLOBALS['channel_smoke_user'] = 1;
$run( 'update-member', $member_scope( 'channel', $follow_channel['id'] ) + array( 'operation' => 'remove', 'member' => 'user:3' ) );
$GLOBALS['channel_smoke_user'] = 3;
$assert( 'agents_conversation_session_owner_forbidden', $run( 'list-conversation-sessions', $follow_only ), 'a follower who loses channel access gets no threads' );
$assert( 'agents_conversation_session_owner_forbidden', $run( 'set-thread-following', $target + array( 'following' => true ) ), 'following does not grant read access' );
$follow_table = $transcripts->follows_table_name();
$thread_row   = $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT id FROM %i WHERE session_id = %s', $transcripts->table_name(), $starter ) );
$transcripts->delete_session( $starter );
$assert( 0, (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i WHERE session_id = %d', $follow_table, $thread_row ) ), 'deleting a thread removes its follows' );
do_action( 'deleted_user', 3 );
$assert( 0, (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $follow_table, 3 ) ), 'deleting a user removes their follows' );

// A deleted agent leaves every channel and conversation; the others stay.
$GLOBALS['channel_smoke_user'] = 1;
$left       = $run( 'create-channel', array( 'name' => 'Deleted agent' ) )['channel'];
$left_scope = $member_scope( 'channel', $left['id'] );
foreach ( array( 'agent:bot-a', 'agent:bot-b' ) as $member ) {
	$run( 'update-member', $left_scope + array( 'operation' => 'set', 'member' => $member ) );
}
$agents_in  = static fn (): array => array_values( array_filter( array_column( $run( 'list-members', $left_scope )['members'], 'member' ), static fn ( string $member ): bool => str_starts_with( $member, 'agent:' ) ) );
$assert( array( 'agent:bot-a', 'agent:bot-b' ), $agents_in(), 'both agents are in the channel' );
$set_b = array( 'operation' => 'set', 'member' => 'agent:bot-b' );
$run( 'update-member', $site_scope + $set_b + array( 'policy' => array( 'respond' => 'always' ) ) );
do_action( 'wp_agent_deleted', 'bot-b' );
$assert( array( 'agent:bot-a' ), $agents_in(), 'a deleted agent is no longer a member' );
$run( 'update-member', $left_scope + $set_b );
$assert( 'builtin', array_column( $run( 'list-members', $left_scope )['members'], 'policy_source', 'member' )['agent:bot-b']['respond'], 'adding the same slug after deletion does not restore the site default' );
$run( 'update-member', $left_scope + array( 'operation' => 'remove', 'member' => 'agent:bot-b' ) );

// Mentions are private, survive replays, and never grant read access.
$GLOBALS['channel_smoke_user'] = 1;
$inbox = $run( 'create-channel', array( 'name' => 'Mention inbox', 'members' => array( 'user:2', 'user:3' ) ) )['channel'];
$inbox_owner = array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $inbox['id'] ) );
$inbox_main = $run( 'create-conversation-session', $inbox_owner + array( 'main' => true ) )['session']['session_id'];
$inbox_thread = $run( 'create-conversation-session', $inbox_owner + array( 'agent' => 'bot-a' ) )['session']['session_id'];
$inbox_ping = array( 'id' => 'inbox-main', 'role' => 'user', 'content' => '<b>Hello Bob</b>', 'metadata' => array( 'mentions' => array(
	array( 'type' => 'user', 'id' => 2 ),
	array( 'type' => 'user', 'id' => '2' ),
	array( 'type' => 'user', 'id' => 1 ),
) ) );
$inbox_post = array( 'session_id' => $inbox_main, 'messages' => array( $inbox_ping ) );
$assert( $inbox_main, $run( 'append-conversation-session', $inbox_post )['session']['session_id'], 'append a main conversation mention' );
$run( 'append-conversation-session', $inbox_post );
$bot_ping = array( 'id' => 'inbox-thread', 'role' => 'assistant', 'content' => $inbox_ping['content'], 'metadata' => array( 'agent_slug' => 'bot-a', 'mentions' => array( array( 'type' => 'user', 'id' => 2 ) ) ) );
$assert( $inbox_thread, $run( 'append-conversation-session', $bot_a + array( 'session_id' => $inbox_thread, 'messages' => array( $bot_ping ) ) )['session']['session_id'], 'a bot can mention a person in a thread' );
$mention_ids = static fn ( array $input = array() ): array => array_column( $run( 'list-mentions', $input )['mentions'], 'message_id' );
$assert( array(), $mention_ids(), 'the author does not get their own mention' );
$GLOBALS['channel_smoke_user'] = 3;
$assert( array(), $mention_ids(), 'another member does not get Bob’s mentions' );
$GLOBALS['channel_smoke_user'] = 2;
$assert( array( 'inbox-thread', 'inbox-main' ), $mention_ids(), 'only Bob gets both mentions, newest first, without duplicates' );
$latest = $run( 'list-mentions', array( 'limit' => 1 ) )['mentions'][0];
$assert( array( $inbox_thread, (string) $inbox['id'], 'bot-a', 'Hello Bob' ), array( $latest['session_id'], $latest['channel']['id'], $latest['author']->agent_slug, $latest['preview'] ), 'mentions project the session, channel, bot author and plain text' );
$assert( '1', $run( 'list-mentions' )['mentions'][1]['author']->author_id, 'a mention by a person includes their author ID' );
$assert( array(), $mention_ids( array( 'after_gmt' => $latest['created_gmt'] ) ), 'mentions use a strict GMT lower bound' );
$GLOBALS['channel_smoke_user'] = 1;
$hidden = $run( 'create-conversation-session' )['session']['session_id'];
$hidden_posts = array();
for ( $i = 0; $i < 100; ++$i ) {
	$hidden_posts[] = array( 'id' => 'hidden-' . $i ) + $inbox_ping;
}
$run( 'append-conversation-session', array( 'session_id' => $hidden, 'messages' => $hidden_posts ) );
$GLOBALS['channel_smoke_user'] = 2;
$assert( array( 'inbox-thread', 'inbox-main' ), $mention_ids( array( 'limit' => 2 ) ), 'a full batch of newer hidden mentions does not shorten the visible page' );
$assert( 102, (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $transcripts->mentions_table_name(), 2 ) ), 'mentions are also recorded outside channels, with duplicates removed' );
$GLOBALS['channel_smoke_user'] = 1;
$run( 'update-member', $member_scope( 'channel', $inbox['id'] ) + array( 'operation' => 'remove', 'member' => 'user:2' ) );
$GLOBALS['channel_smoke_user'] = 2;
$assert( array(), $mention_ids(), 'losing channel access hides both mentions' );
$GLOBALS['channel_smoke_user'] = 1;
$inbox_thread_scope = $member_scope( 'session', $inbox_thread );
$run( 'update-member', $inbox_thread_scope + array( 'operation' => 'set', 'member' => 'user:2' ) );
$GLOBALS['channel_smoke_user'] = 2;
$assert( array( 'inbox-thread' ), $mention_ids(), 'direct thread access restores only the thread mention' );
$GLOBALS['channel_smoke_user'] = 1;
$run( 'update-member', $inbox_thread_scope + array( 'operation' => 'remove', 'member' => 'user:2' ) );
$GLOBALS['channel_smoke_user'] = 2;
$assert( array(), $mention_ids(), 'losing direct thread access hides its mention' );
$GLOBALS['channel_smoke_user'] = 1;
$run( 'update-member', $member_scope( 'channel', $inbox['id'] ) + array( 'operation' => 'set', 'member' => 'user:2' ) );
$GLOBALS['channel_smoke_user'] = 2;
$assert( array( 'inbox-thread', 'inbox-main' ), $mention_ids(), 'regaining channel access restores the mentions' );
$assert( true, $transcripts->delete_session( $inbox_thread ), 'delete the mentioned thread' );
$assert( array( 'inbox-main' ), $mention_ids(), 'deleting the conversation removes its mention' );
$GLOBALS['channel_smoke_user'] = 1;
$run( 'delete-channel', array( 'id' => $inbox['id'] ) );
$GLOBALS['channel_smoke_user'] = 2;
$assert( array(), $mention_ids(), 'deleting the channel removes the main conversation mention' );
$assert( 100, (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $transcripts->mentions_table_name(), 2 ) ), 'deleted conversations leave no mention rows' );

$people_chat = array( 'session_id' => $people_thread['session_id'] );
$GLOBALS['channel_smoke_user'] = 2;
$called = array();
$talk = $run( 'chat', $people_chat + array( 'message' => 'Lunch?' ) );
$assert( array( array(), true, array() ), array( $talk['responders'], $talk['message_appended'], $called ), 'Bob’s message is kept and nobody answers' );
$run( 'chat', $people_chat + array( 'message' => 'Hey @bot-c', 'mentions' => array( $mention( 'bot-c' ) ) ) );
$assert( array(), $called, 'Bob cannot bring in an agent he may not chat with' );
$asked = $run( 'chat', $people_chat + array( 'message' => 'Any ideas @bot-a?', 'mentions' => array( $mention( 'bot-a' ) ) ) );
$assert( array( 'bot-a' ), array_column( $asked['responders'], 'agent_slug' ), 'the agent Bob mentions answers' );
$assert( array(), $run( 'chat', $people_chat + array( 'message' => 'Thanks' ) )['responders'], 'it stays quiet until it is mentioned again' );
$GLOBALS['channel_smoke_user'] = 3;
$assert( 'permission_denied', $run( 'chat', $people_chat + array( 'message' => 'Hi' ) ), 'Carol cannot post in a channel she is not in' );
$GLOBALS['channel_smoke_user'] = 1;
$assert( 'agents_chat_agent_required', $run( 'chat', array( 'message' => 'Hi' ) ), 'outside a channel thread a message needs an agent' );

// ListTasks shows a channel conversation without an agent to the agents that are in it.
$listed = static fn( string $agent ): ?array => array_column( agents_a2a_list_tasks( array( 'agent' => $agent ), null, 100, 0, 1 )['tasks'], null, 'id' )[ $people_thread['session_id'] ] ?? null;
$assert( array( null, null ), array( $listed( 'bot-b' ), $listed( 'bot-c' ) ), 'agents outside the channel don’t list it' );
$run( 'update-member', $people_scope + array( 'member' => 'agent:bot-b', 'operation' => 'set' ) );
$run( 'update-member', $member_scope( 'session', $people_thread['session_id'] ) + array( 'member' => 'agent:bot-c', 'operation' => 'set' ) );
foreach ( array( 'bot-b' => 'the channel', 'bot-c' => 'the conversation' ) as $agent => $where ) {
	$task = $listed( $agent );
	$assert( array( (string) $people['id'], 1 ), array( $task['metadata']['channel']['id'] ?? null, count( $task['history'] ?? array() ) ), "an agent in $where lists it with its channel" );
}
$own_thread = $run( 'create-conversation-session', array( 'agent' => 'bot-a', 'session_owner' => array( 'type' => 'channel', 'key' => (string) $people['id'] ) ) )['session'];
$assert( false, in_array( $own_thread['session_id'], array_column( agents_a2a_list_tasks( array( 'agent' => 'bot-b' ), null, 100, 0, 0 )['tasks'], 'id' ), true ), 'another agent’s conversation stays out of the list' );
$GLOBALS['channel_smoke_user'] = 3;
$assert( null, $listed( 'bot-b' ), 'someone who isn’t in the channel doesn’t list it' );
$GLOBALS['channel_smoke_user'] = 1;

// A person added only to a thread can find it without listing its channel.
$GLOBALS['channel_smoke_user'] = 1;
$added_scope = $member_scope( 'session', $people_thread['session_id'] );
$add_carol   = array( 'member' => 'user:3', 'operation' => 'set' );
$run( 'update-member', $added_scope + $add_carol );
$run( 'update-member', $added_scope + array( 'member' => 'user:2', 'operation' => 'set' ) );
$added = array( 'added_only' => true );
$GLOBALS['channel_smoke_user'] = 3;
$shared = $run( 'list-conversation-sessions', $added )['sessions'];
$read   = $run( 'get-conversation-session', array( 'session_id' => $people_thread['session_id'] ) )['session'];
$assert( array( array( $read['session_id'], (string) $people['id'] ) ), array_map( static fn ( array $row ): array => array( $row['session_id'], $row['owner_key'] ), $shared ), 'a thread-only member discovers the readable thread with its channel' );
$assert( array( 'user:1' => true, 'user:2' => false, 'agent:bot-a' => true, 'agent:bot-b' => true, 'agent:bot-c' => false, 'user:3' => false ), array_column( $run( 'list-members', $added_scope )['members'], 'inherited', 'member' ), 'thread roster distinguishes channel members from explicit thread members, even with empty policies' );
$assert( array(), $run( 'list-conversation-sessions', $added + array( 'principal' => WP_Agent_Execution_Principal::agent_token( 3, 'bot-a', 11 ) ) )['sessions'], 'an agent token cannot discover the person’s direct memberships' );
$thread_access = static fn( array $input ): ?array => array_column( $run( 'list-conversation-sessions', $input )['sessions'], 'viewer_access', 'session_id' )[ $people_thread['session_id'] ];
$in_channel    = array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $people['id'] ) );
$assert( array( 'member' => 'user:3', 'can_leave' => true ), $thread_access( $added ), 'a thread-only member can leave the thread' );
$GLOBALS['channel_smoke_user'] = 1;
$assert( array( 'member' => 'user:1', 'can_leave' => false ), $thread_access( $in_channel ), 'an inherited member cannot leave the thread' );
$GLOBALS['channel_smoke_user'] = 2;
$assert( array( 'member' => 'user:2', 'can_leave' => true ), $thread_access( $in_channel ), 'a channel member added to the thread can leave it' );
$assert( false, in_array( $people_thread['session_id'], array_column( $run( 'list-conversation-sessions', $added )['sessions'], 'session_id' ), true ), 'a direct member does not see a duplicate of a thread in their readable channel' );
$GLOBALS['channel_smoke_user'] = 6;
$assert( array(), $run( 'list-conversation-sessions', $added )['sessions'], 'a person without a direct membership sees nothing' );
$GLOBALS['channel_smoke_user'] = 3;
$assert( array( 'success' => true ), $run( 'update-member', $added_scope + array( 'operation' => 'remove' ) + $add_carol ), 'a person can leave a thread they were added to' );
$assert( array(), $run( 'list-conversation-sessions', $added )['sessions'], 'leaving a thread removes it from added-thread discovery' );
$assert( 'agents_conversation_session_owner_forbidden', $run( 'get-conversation-session', $people_chat ), 'a thread-only member loses read access after leaving' );

// Pausing: messages are kept, nobody answers, and the thread's own members can do it.
$thread_pause = $member_scope( 'session', $thread );
$thread_chat = array( 'session_id' => $thread, 'agent' => 'bot-a' );
$GLOBALS['channel_smoke_user'] = 3;
$assert( 'permission_denied', $run( 'pause-conversation', $thread_pause ), 'someone who cannot post in the thread cannot pause it' );
$GLOBALS['channel_smoke_user'] = 2;
$assert( 'permission_denied', $run( 'pause-conversation', $team_scope ), 'a member cannot pause the whole channel' );
$paused = $run( 'pause-conversation', $thread_pause )['pause'];
$assert( array( $thread_pause['scope'], 2 ), array( $paused['scope'], $paused['paused_by'] ), 'Bob pauses his thread' );
$called = array();
$silent = $run( 'chat', $thread_chat + array( 'message' => 'Between us, @bot-b', 'mentions' => array( $mention( 'bot-b' ) ) ) );
$assert( array( array(), true, true ), array( $silent['responders'], $silent['message_appended'], $silent['paused'] ), 'a paused thread keeps the message without an answer' );
$GLOBALS['channel_smoke_user'] = 1;
$run( 'pause-conversation', $team_scope );
$GLOBALS['channel_smoke_user'] = 2;
$assert( $team_scope['scope']['id'], (int) $run( 'resume-conversation', $thread_pause )['pause']['scope']['id'], 'a resumed thread stays paused by its channel' );
$run( 'chat', $thread_chat + array( 'message' => 'Still paused' ) );
$assert( array(), $called, 'no agent answers while the thread or its channel is paused' );
$GLOBALS['channel_smoke_user'] = 1;
$assert( array( 'pause' => null ), $run( 'resume-conversation', $team_scope ), 'Alice resumes the channel' );
$assert( null, $run( 'list-members', $thread_pause )['pause'], 'the thread is no longer paused' );
$run( 'chat', $thread_chat + array( 'message' => 'Welcome back' ) );
$assert( array( 'bot-a' ), $called, 'the next message is answered once' );
$assert( array( 'Between us, @bot-b', 'Still paused', 'Welcome back' ), array_slice( array_column( end( $seen ), 'content' ), -3 ), 'the agent sees what was said while paused' );

// Pausing while an agent works: agents waiting behind it never start.
$queue = true;
$run( 'update-member', $team_scope + array( 'operation' => 'set', 'member' => 'agent:bot-a', 'policy' => array( 'respond' => 'always' ) ) );
$run( 'update-member', $team_scope + array( 'operation' => 'set', 'member' => 'agent:bot-b', 'policy' => array( 'respond' => 'always' ) ) );
$called = array();
$run( 'chat', $thread_chat + array( 'message' => 'Both of you' ) );
$run( 'pause-conversation', $thread_pause );
$runtime::set_run_status( $claim['run_id'], $claim['_agents_run_claim_token'], 'completed' );
$assert( array( 'bot-a' ), $called, 'the running agent finishes and the next one does not start' );
$queue = false;
$run( 'resume-conversation', $thread_pause );
$run( 'chat', $thread_chat + array( 'message' => 'Go on' ) );
$assert( array( 'bot-a', 'bot-a', 'bot-b' ), $called, 'both answer after resuming' );

// An ordinary chat without members can be paused too.
$own_chat = $run( 'create-conversation-session', array( 'agent' => 'bot-a' ) )['session']['session_id'];
$run( 'pause-conversation', $member_scope( 'session', $own_chat ) );
$called = array();
$assert( true, $run( 'chat', array( 'agent' => 'bot-a', 'session_id' => $own_chat, 'message' => 'Note to self' ) )['paused'] ?? false, 'a 1:1 chat can be paused' );
$assert( array(), $called, 'its agent stays quiet' );
$assert( array( 'agent:bot-a' ), array_column( $run( 'list-members', $member_scope( 'session', $own_chat ) )['members'], 'member' ), 'pausing adds no members' );
$assert( array( $thread ), array_values( array_unique( array_column( $run( 'search-conversation-sessions', array( 'query' => 'launch' ) )['hits'], 'session_id' ) ) ), 'Alice finds the thread by search' );
$GLOBALS['channel_smoke_user'] = 3;
$assert( false, in_array( $team['id'], array_column( $run( 'list-channels' )['channels'], 'id' ), true ), 'Carol does not see #team' );
$assert( 'agents_conversation_session_owner_forbidden', $run( 'get-conversation-session', array( 'session_id' => $thread ) + $team_owner ), 'Carol cannot read the thread' );

// Adding a member never changes who else is in a conversation or how they answer.
$GLOBALS['channel_smoke_user'] = 1;
$with_a  = array( 'agent' => 'bot-a' );
$start   = static fn ( array $input ): string => $run( 'create-conversation-session', $input )['session']['session_id'];
$add     = static fn ( string $session, string $member ) => $run( 'update-member', $member_scope( 'session', $session ) + array( 'operation' => 'set', 'member' => $member ) );
$answers = static function ( string $session, array $input = array() ) use ( $run ): array|string {
	$result = $run( 'chat', $input + array( 'session_id' => $session, 'message' => 'Hello' ) );
	return $result instanceof WP_Error ? $result->get_error_code() : array_column( $result['responders'], 'agent_slug' );
};
$no_bots = array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $run( 'create-channel', array( 'name' => 'no-bots' ) )['channel']['id'] ) );
$one_bot = array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $run( 'create-channel', array( 'name' => 'one-bot' ) + $with_a )['channel']['id'] ) );
foreach ( array( 'agent:bot-b', 'user:2' ) as $member ) {
	$chat = $start( $with_a );
	$add( $chat, $member );
	$assert( array( 'bot-a' ), $answers( $chat, $with_a ), "one-to-one chat: its agent keeps answering after $member is added" );
}
$assert( array( 'bot-a' ), $answers( $start( $with_a + $no_bots ) ), 'an agent answers in a thread started with it, in a channel without agents' );
$chat = $start( $one_bot );
$add( $chat, 'agent:bot-b' );
$assert( array( 'bot-a' ), $answers( $chat ), 'a thread keeps its channel members when it gets its own' );
$run( 'update-member', $member_scope( 'session', $chat ) + $set_a + array( 'policy' => array( 'respond' => 'never' ) ) );
$assert( array(), $answers( $chat ), 'a channel agent can be silenced in one thread' );
$sub = $run( 'create-channel', array( 'name' => 'private-sub', 'parent_id' => (int) $one_bot['session_owner']['key'] ) )['channel']['id'];
$run( 'update-member', $member_scope( 'channel', $one_bot['session_owner']['key'] ) + array( 'operation' => 'set', 'member' => 'user:2' ) );
$sub_thread = $start( array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $sub ) ) );
$GLOBALS['channel_smoke_user'] = 2;
$assert( false, in_array( $sub, array_column( $run( 'list-channels' )['channels'], 'id' ), true ), 'a sub-channel with its own members stays closed to its parent' );
$assert( 'agents_chat_agent_required', $answers( $sub_thread ), 'and nobody outside it can post in its threads' );

// Every committed save is announced, without message text, whether or not anyone is there to notify.
$GLOBALS['channel_smoke_user'] = 1;
$saved_session = array( 'session_id' => $run( 'create-conversation-session', array( 'agent' => 'bot-a' ) )['session']['session_id'] );
$run( 'update-member', $member_scope( 'session', $saved_session['session_id'] ) + $set_a + array( 'policy' => array( 'respond' => 'always' ) ) );
$saves = array();
$throws = false;
add_action( 'agents_api_conversation_messages_saved', static function ( array $event ) use ( &$saves, &$throws, $transcripts ): void {
	$event['stored'] = array() === array_diff( array_column( $event['messages'], 'id' ), array_column( $transcripts->get_session( $event['session_id'] )['messages'], 'id' ) );
	$saves[] = $event;
	if ( $throws ) {
		throw new RuntimeException( 'Listener failed.' );
	}
} );
$save_run = static fn ( string $id ): array => array( 'run_id' => $id );
$start_run = static function ( string $id ) use ( $run, $saved_session, $save_run ): array {
	return $save_run( $id ) + array( 'claim_token' => $run( 'start-chat-run', $saved_session + $save_run( $id ) + array( 'agent' => 'bot-a' ) )['claim_token'] );
};
$claimed = $start_run( 'saved-append' );
$quick = $saved_session + array( 'agent' => 'bot-a', 'message' => 'Quick question' );
$streamed = array( 'id' => 'saved-1', 'role' => 'assistant', 'content' => 'Working' );
foreach ( array(
	// label => ability, input, run ID, roles in each expected commit, listener throws, store refuses, error code.
	'appended run message' => array( 'append-chat-run-messages', $claimed + array( 'messages' => array( $streamed ) ), 'saved-append', array( array( 'assistant' ) ), false, false, null ),
	'replayed run message' => array( 'append-chat-run-messages', $claimed + array( 'messages' => array( $streamed ) ), 'saved-append', array(), false, false, null ),
	'edited run message' => array( 'update-chat-run-message', $claimed + array( 'message_id' => 'saved-1', 'message' => array( 'content' => 'Done' ) + $streamed ), 'saved-append', array( array( 'assistant' ) ), false, false, null ),
	'edit of a missing message' => array( 'update-chat-run-message', $claimed + array( 'message_id' => 'missing', 'message' => $streamed ), 'saved-append', array(), false, false, 'agents_chat_run_message_not_found' ),
	'edit with a throwing listener' => array( 'update-chat-run-message', $claimed + array( 'message_id' => 'saved-1', 'message' => $streamed ), 'saved-append', array( array( 'assistant' ) ), true, false, null ),
	'finished run' => array( 'set-chat-run-status', $claimed + array( 'status' => 'completed' ), 'saved-append', array(), false, false, null ),
	'quick reply to the only member' => array( 'chat', $quick + $save_run( 'saved-quick' ), 'saved-quick', array( array( 'user' ), array( 'assistant' ) ), false, false, null ),
	'quick reply with a throwing listener' => array( 'chat', $quick + $save_run( 'saved-throw' ), 'saved-throw', array( array( 'user' ), array( 'assistant' ) ), true, false, null ),
	'page appended outside a run' => array( 'append-conversation-session', $saved_session + array( 'messages' => array( array( 'role' => 'user', 'content' => 'One' ), array( 'role' => 'assistant', 'content' => 'Two' ) ) ), null, array( array( 'user', 'assistant' ) ), false, false, null ),
	'failed append' => array( 'append-conversation-session', $saved_session + array( 'messages' => array( array( 'role' => 'user', 'content' => 'Lost' ) ) ), null, array(), false, true, 'agents_conversation_session_append_failed' ),
	'failed chat message' => array( 'chat', $quick + $save_run( 'saved-failed' ), 'saved-failed', array(), false, true, 'agents_chat_transcript_write_failed' ),
) as $label => list( $ability, $input, $run_id, $commits, $throws, $refuses, $error ) ) {
	$saves = array();
	$lock = $refuses ? $transcripts->acquire_session_lock( $saved_session['session_id'] ) : null;
	$result = $run( $ability, $input );
	if ( null !== $lock ) {
		$transcripts->release_session_lock( $saved_session['session_id'], $lock );
	}
	$assert( $error, $result instanceof WP_Error ? $result->get_error_code() : null, $label . ': result' );
	$assert( $commits, array_map( static fn ( array $save ): array => array_column( $save['messages'], 'role' ), $saves ), $label . ': announced once per commit' );
	foreach ( $saves as $save ) {
		$assert( array( 'session_id' => $saved_session['session_id'], 'agent_slug' => 'bot-a', 'run_id' => $run_id, 'stored' => true ), array_diff_key( $save, array( 'messages' => 1 ) ), $label . ': names the conversation, agent and run after the commit' );
		$assert( array( 'id', 'role' ), array_keys( array_merge( ...$save['messages'] ) ), $label . ': carries no message text' );
	}
}
$throws = false;

$GLOBALS['channel_smoke_user'] = 1;
$event_session = $run( 'create-conversation-session', array( 'agent' => 'bot-a' ) )['session']['session_id'];
$event_scope = $member_scope( 'session', $event_session );
$run( 'update-member', $event_scope + array( 'operation' => 'set', 'member' => 'user:2' ) );
$run( 'update-member', $event_scope + $set_a + array( 'policy' => array( 'respond' => 'always' ) ) );
$event_chat = array( 'agent' => 'bot-a', 'session_id' => $event_session );
$events = array();
add_action( 'agents_api_conversation_event', static function ( string $type, array $event ) use ( &$events, $assert, $event_session ): void {
	if ( $event_session !== $event['session_id'] ) {
		return;
	}
	$assert( $event_session, $event['session_id'], 'event identifies its session' );
	$assert( $type, $event['type'], 'event type matches the action argument' );
	$assert( null, $event['channel'], 'user-owned event has no channel' );
	if ( null !== $event['message_id'] ) {
		$committed = WP_Agent_Conversation_Sessions::get_store()->get_session( $event_session )['messages'];
		$assert( true, in_array( $event['message_id'], array_column( $committed, 'id' ), true ), 'listener sees the committed append' );
	}
	$events[] = $event;
}, 10, 2 );
$slow = false;
$event_runtime_input = null;
add_filter( 'agents_api_conversation_event_away_seconds', static function ( int $seconds ) use ( &$slow ): int {
	return $slow ? 0 : $seconds;
} );
add_filter( 'wp_agent_chat_handler', static function ( $handler, array $input ) use ( $event_session, &$event_runtime_input, $runtime, &$slow, $assert ) {
	if ( $event_session !== ( $input['session_id'] ?? null ) ) {
		return $handler;
	}
	return static function ( array $input ) use ( &$event_runtime_input, $runtime, &$slow, $assert ): array {
		$event_runtime_input = $input;
		if ( $slow ) {
			sleep( 1 );
		}
		$message = array( 'id' => $input['run_id'] . '-reply', 'role' => 'assistant', 'content' => '<b>' . str_repeat( 'x', 150 ) . '</b>' );
		foreach ( array( 'append', 'replay' ) as $write ) {
			$result = $runtime::append_run_messages( $input['run_id'], $input['_agents_run_claim_token'], array( $message ) );
			$assert( 1, $result['count'] ?? $result, "external {$write} of reply succeeds" );
		}
		return array( 'session_id' => $input['session_id'], 'reply' => '', 'status' => 'pending' );
	};
}, 90, 2 );
$run( 'chat', $event_chat + array( 'message' => 'Quick reply' ) );
$assert( array( 'reply' ), array_column( $events, 'type' ), 'external reply fires only once even when retried' );
$assert( array( 2 ), $events[0]['recipients'] ?? null, 'quick reply excludes the prompting user' );
$assert( 'bot-a', $events[0]['agent_slug'] ?? null, 'reply identifies the responding agent' );
$assert( $event_runtime_input['run_id'] ?? '', $events[0]['run_id'] ?? null, 'reply identifies the run' );
$assert( str_repeat( 'x', 140 ), $events[0]['preview'] ?? null, 'preview is truncated plain text' );
$events = array();
$run( 'chat', $event_chat + array( 'message' => 'Queued mention', 'mentions' => array( array( 'type' => 'user', 'id' => 2 ) ) ) );
$assert( array( 'mention' ), array_column( $events, 'type' ), 'queued ingress emits one mention when written, not when drained' );
$assert( array( 2 ), $events[0]['recipients'] ?? null, 'mention goes to the mentioned member' );
$events = array();
foreach ( array( 3, 1 ) as $id_to_mention ) {
	$run( 'chat', $event_chat + array( 'message' => 'Suppressed mention', 'mentions' => array( array( 'type' => 'user', 'id' => $id_to_mention ) ) ) );
}
$assert( array(), $events, 'unreadable mentions and self-only mentions emit nothing' );
$active = $event_runtime_input;
$runtime::set_run_status( $active['run_id'], $active['_agents_run_claim_token'], 'completed' );
$assert( array(), $events, 'draining queued ingress does not replay mentions' );
$slow = true;
$run( 'chat', $event_chat + array( 'message' => 'Slow reply' ) );
$assert( array( array( 1, 2 ) ), array_column( $events, 'recipients' ), 'slow reply includes the prompting user' );
$slow = false;
$events = array();
$active = $event_runtime_input;
$runtime::set_run_status( $active['run_id'], $active['_agents_run_claim_token'], 'approval_required' );
$runtime::set_run_status( $active['run_id'], $active['_agents_run_claim_token'], 'approval_required' );
$assert( array( 'approval' ), array_column( $events, 'type' ), 'entering approval emits once, not on repeated status writes' );
$assert( array( 1 ), $events[0]['recipients'] ?? null, 'approval goes to the owner, not an unreadable administrator' );

// Native channels: membership and site visibility decide who can find, read and search them.
$GLOBALS['channel_smoke_user'] = 1;
$native = $store->upsert_channel( '', '', 'general' );
$native_scope = $member_scope( 'channel', $native['id'] );
$native_session = $transcripts->create_session_for_owner( AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope::from_parts( 'site', AgentsAPI\Core\Database\Chat\agents_conversation_sessions_default_workspace_id() ), array( 'type' => 'channel', 'key' => (string) $native['id'] ), 'bot-a' );
$transcripts->append_messages( $native_session, array( array( 'id' => 'native-hit', 'content' => 'native roadmap' ) ) );
$run( 'update-member', $native_scope + array( 'operation' => 'set', 'member' => 'user:1' ) );
$run( 'update-member', $native_scope + array( 'operation' => 'set', 'member' => 'user:2' ) );
$native_access = static function ( int $user ) use ( $run, $native, $native_session ): array {
	$GLOBALS['channel_smoke_user'] = $user;
	$channel = $run( 'get-channel', array( 'id' => $native['id'] ) );
	return array(
		'listed'   => in_array( $native['id'], array_column( $run( 'list-channels' )['channels'] ?? array(), 'id' ), true ),
		'readable' => ! $channel instanceof WP_Error,
		'searched' => in_array( $native_session, array_column( $run( 'search-conversation-sessions', array( 'query' => 'roadmap' ) )['hits'] ?? array(), 'session_id' ), true ),
	);
};
$all = array( 'listed' => true, 'readable' => true, 'searched' => true );
$none = array( 'listed' => false, 'readable' => false, 'searched' => false );
$assert( 'members', $native['visibility'], 'native channels default to members-only' );
$assert( $all, $native_access( 2 ), 'a member who never posted finds, reads and searches the channel' );
$assert( $none, $native_access( 3 ), 'a site user who is not a member cannot see a members-only channel' );
$GLOBALS['channel_smoke_user'] = 2;
// One shared transcript, read by the requester, another member and a site admin.
$private_session = array( 'session_id' => $native_session, 'agent' => 'bot-a' );
$private_run = $run( 'start-chat-run', $private_session + array( 'run_id' => 'private-tool-run' ) );
$private_claim = array_intersect_key( $private_run, array( 'run_id' => true, 'claim_token' => true ) );
$private_messages = array(
	array( 'id' => 'private-call', 'role' => 'assistant', 'type' => 'tool_call', 'version' => 1, 'payload' => array( 'tool_name' => 'lookup', 'label' => 'Look up record', 'turn' => 1, 'parameters' => array( 'key' => 'hidden-input' ) ), 'metadata' => array( '_agents_tool_requester' => 5 ) ),
	array( 'id' => 'private-result', 'role' => 'user', 'type' => 'tool_result', 'version' => 1, 'content' => 'hidden-result', 'payload' => array( 'tool_name' => 'lookup', 'label' => 'Look up record', 'turn' => 1, 'success' => false, 'error' => 'hidden-error' ) ),
);
$assert( array( 'private-call', 'private-result' ), array_column( $run( 'append-chat-run-messages', $private_claim + array( 'messages' => $private_messages ) )['messages'], 'id' ), 'runtime persists a private tool exchange' );
$read_tool_steps = static fn ( array $items ): array => array_values( array_filter( $items, static fn ( array $item ): bool => in_array( $item['id'] ?? null, array( 'private-call', 'private-result' ), true ) ) );
$a2a_steps = static function ( array $history ): array {
	return array_values( array_map( static fn ( array $message ): array => (array) $message['parts'][0]['data'], array_filter( $history, static fn ( array $message ): bool => isset( $message['parts'][0]['data'] ) ) ) );
};
WP_Agent_Context_Section_Registry::register( 'chat', 'private-tool-test', 10, static fn ( array $context ): string => wp_json_encode( $context['session']['messages'] ?? array() ) ?: '' );
$GLOBALS['channel_smoke_user'] = 1;
$run( 'update-member', $native_scope + array( 'operation' => 'set', 'member' => 'user:5' ) );
$private_thread = $transcripts->get_or_create_message_thread( AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope::from_parts( 'site', AgentsAPI\Core\Database\Chat\agents_conversation_sessions_default_workspace_id() ), array( 'type' => 'channel', 'key' => (string) $native['id'] ), $native_session, 'private-result', '' );
$assert( false, str_contains( $private_thread['title'], 'hidden-result' ), 'a thread cannot turn private output into a public title' );
foreach ( array( 'requester' => array( 2, true ), 'other member' => array( 5, false ), 'site admin' => array( 1, true ) ) as $reader => list( $user, $allowed ) ) {
	$GLOBALS['channel_smoke_user'] = $user;
	$transcript = $run( 'get-conversation-session', $private_session );
	$legacy = AgentsAPI\AI\Connectors\agents_a2a_task_history( $private_session, 0, 20 );
	$task = AgentsAPI\AI\Connectors\agents_a2a_get_task( 'private-tool-run', $private_session );
	$export = array();
	$cursor = 0;
	do {
		$page   = $run( 'get-conversation-session', $private_session + array( 'cursor' => $cursor, 'limit' => 1 ) )['session'];
		$export = array_merge( $export, $page['messages'] );
		$cursor = $page['next_cursor'] ?? null;
	} while ( null !== $cursor );
	$paths = array(
		'conversation'   => $read_tool_steps( $transcript['session']['messages'] ),
		'paged export'   => $read_tool_steps( $export ),
		'legacy history' => $a2a_steps( $legacy['history'] ),
		'task history'   => $a2a_steps( $task['history'] ?? array() ),
	);
	foreach ( $paths as $path => $steps ) {
		$assert( array( 'private-call', 'private-result' ), array_column( $steps, 'id' ), "$reader sees the same ordered steps in $path" );
		$assert( array( array( 'lookup', 'Look up record', 1, null ), array( 'lookup', 'Look up record', 1, false ) ), array_map( static fn ( array $step ): array => array( $step['payload']['tool_name'], $step['payload']['label'], $step['payload']['turn'], $step['payload']['success'] ?? null ), $steps ), "$reader sees the same public step fields in $path" );
		$assert( array( ! $allowed, ! $allowed ), array_map( static fn ( array $step ): bool => true === ( $step['metadata']['details_withheld'] ?? null ), $steps ), "$reader gets the correct withholding marker in $path" );
		foreach ( array( 'hidden-input', 'hidden-result', 'hidden-error' ) as $secret ) {
			$assert( $allowed, str_contains( wp_json_encode( $steps ), $secret ), "$reader has the correct detail access in {$path}: $secret" );
		}
	}
	$thread_read = $run( 'get-conversation-session', array( 'session_id' => $private_thread['session_id'] ) );
	$assert( $read_tool_steps( $transcript['session']['messages'] )[1]['content'] ?? null, $thread_read['session']['messages'][0]['content'] ?? null, "$reader gets the same projection in the linked thread" );
	$assert( $allowed ? array( 'private-result', 'private-result' ) : array(), array_column( $run( 'search-conversation-sessions', array( 'query' => 'hidden-result' ) )['hits'], 'item_id' ), "$reader searches only visible tool output" );
}
$GLOBALS['channel_smoke_user'] = 5;
$claim_read = $run( 'get-conversation-session', $private_session + $private_claim );
$assert( 'hidden-result', $read_tool_steps( $claim_read['session']['messages'] )[1]['content'] ?? null, 'a runtime can read its own run under its verified claim' );
$context = $run( 'compose-chat-context', $private_session + array( 'run_id' => 'private-tool-run', 'claim_token' => 'invalid' ) );
$assert( false, str_contains( $context['text'], 'hidden-result' ), 'another agent context cannot use an unverified claim to read tool output' );
$context = $run( 'compose-chat-context', $private_session + $private_claim );
$assert( true, str_contains( $context['text'], 'hidden-result' ), 'a runtime context keeps its own run details' );
$run( 'set-chat-run-status', $private_claim + array( 'status' => 'completed' ) );
$GLOBALS['channel_smoke_user'] = 1;
$next_context = array( 'session_id' => $native_session, 'agent' => 'bot-b' );
$next_run = $run( 'start-chat-run', $next_context + array( 'run_id' => 'another-tool-run' ) );
$next_claim = array_intersect_key( $next_run, array( 'run_id' => true, 'claim_token' => true ) );
$context = $run( 'compose-chat-context', $next_context + $next_claim );
$assert( array( true, false ), array( str_contains( $context['text'], 'details_withheld' ), str_contains( $context['text'], 'hidden-result' ) ), 'another agent with a valid claim receives only the step summary for a different requester' );
$run( 'set-chat-run-status', $next_claim + array( 'status' => 'completed' ) );
WP_Agent_Context_Section_Registry::unregister( 'chat', 'private-tool-test' );
$GLOBALS['channel_smoke_user'] = 1;
$run( 'update-member', $native_scope + array( 'operation' => 'remove', 'member' => 'user:5' ) );
$GLOBALS['channel_smoke_user'] = 2;
// Exercise the registered CLI commands as an admin and as a read-only channel member.
$members_cli = new ( WP_CLI::$commands['agents members'] )();
$context_cli = new ( WP_CLI::$commands['agents chat-context'] )();
$cli_scope = array( 'session' => $native_session );
$cli_context = array( 'session-id' => $native_session );
$cli_update = $cli_scope + array( 'member' => 'agent:bot-a', 'policy' => '{"respond":"mention","start":"mention","continue":"eligible","criteria":""}' );
$GLOBALS['channel_smoke_user'] = 1;
$members_cli->update( array(), $cli_update );
$assert( array( 'success' => true ), json_decode( WP_CLI::$output, true ), 'member update prints JSON success' );
$members_cli->list( array(), $cli_scope );
$listed = array_column( json_decode( WP_CLI::$output, true )['members'], 'overrides', 'member' );
$assert( json_decode( $cli_update['policy'], true ), $listed['agent:bot-a'] ?? null, 'member list shows the saved thread override' );
$context_cli( array(), $cli_context );
$cli_text = json_decode( WP_CLI::$output, true )['text'];
$assert( null, json_decode( WP_CLI::$output, true )['tools'], 'an agent an administrator runs is not limited by default' );
$limit_bot_a = static fn( ?array $tools, array $input ): ?array => 'bot-a' === $input['agent'] ? array( 'read' ) : $tools;
add_filter( 'agents_chat_tools', $limit_bot_a, 10, 2 );
$context_cli( array(), $cli_context + array( 'agent' => 'bot-a' ) );
$assert( array( 'read' ), json_decode( WP_CLI::$output, true )['tools'], 'the site can keep an agent to its own tools, whoever asks' );
remove_filter( 'agents_chat_tools', $limit_bot_a );
$assert( true, str_contains( $cli_text, 'Response settings for agent:bot-a here: ' . $cli_update['policy'] ) && str_contains( $cli_text, "wp --user=1 agents members update --session=$native_session --member=agent:bot-a" ) && str_contains( $cli_text, "--channel={$native['id']} --member=agent:bot-a" ) && str_contains( $cli_text, '--site --member=agent:bot-a' ), 'CLI context shows the resolved policy and all update scopes to the admin' );
$assert( false, str_contains( $run( 'compose-chat-context', array( 'session_id' => $native_session ) )['text'], 'Response settings for' ), 'calling the ability outside the command does not advertise CLI settings' );
$GLOBALS['channel_smoke_user'] = 2;
$cli_error = '';
try {
	$members_cli->update( array(), $cli_update );
} catch ( RuntimeException $error ) {
	$cli_error = $error->getMessage();
}
$assert( 'Ability permission denied.', $cli_error, 'denied CLI update reports the ability error' );
$context_cli( array(), $cli_context );
$assert( false, str_contains( json_decode( WP_CLI::$output, true )['text'], 'Response settings for' ), 'a read-only member does not see the settings section' );

// The access listed with each channel matches what the write abilities allow.
$viewer_access = static fn( int $id, array $caller = array() ): ?array => array_column( $run( 'list-channels', $caller )['channels'], 'viewer_access', 'id' )[ $id ];
$access_of     = static fn( int $user, bool $update, bool $delete, bool $leave ): array => array( 'member' => 'user:' . $user, 'can_update' => $update, 'can_delete' => $delete, 'can_leave' => $leave );
$assert( $access_of( 2, false, false, true ), $viewer_access( $native['id'] ), 'a member can only leave' );
$assert( $access_of( 2, false, false, true ), $run( 'get-channel', array( 'id' => $native['id'] ) )['channel']['viewer_access'], 'reading one channel gives the same access as listing it' );
$assert( $access_of( 2, false, false, false ), $viewer_access( $channel['id'] ), 'a bridged channel cannot be left' );
$GLOBALS['channel_smoke_user'] = 1;
$assert( $access_of( 1, true, true, true ), $viewer_access( $native['id'] ), 'the creator can change, delete and leave' );
$assert( null, $run( 'get-channel', $bot_a + array( 'id' => $channel['id'] ) )['channel']['viewer_access'], 'an agent token gets no personal access' );
$GLOBALS['channel_smoke_user'] = 2;

$leave = $native_scope + array( 'operation' => 'remove', 'member' => 'user:2' );
$member_execute = $GLOBALS['channel_smoke_abilities']['agents/update-member']['execute_callback'];
$remove_other = $native_scope + array( 'operation' => 'remove', 'member' => 'user:1' );
$assert( 'permission_denied', $run( 'update-member', $remove_other ), 'Bob cannot remove another member' );
$assert( 'permission_denied', $run( 'update-member', $leave + array( 'policy' => array( 'respond' => 'never' ) ) ), 'leaving does not allow changing a policy' );
$assert( 'agents_conversation_session_owner_forbidden', $member_execute( $remove_other ), 'executing directly does not let Bob remove another member' );
$token_leave = $leave + array( 'principal' => WP_Agent_Execution_Principal::agent_token( 2, 'bot-a', 11 ) );
$assert( 'permission_denied', $run( 'update-member', $token_leave ), 'an agent token cannot leave for Bob' );
$assert( 'agents_conversation_session_owner_forbidden', $member_execute( $token_leave ), 'executing directly does not let a token leave for Bob' );
$native_thread_scope = $member_scope( 'session', $native_session );
$assert( 'permission_denied', $run( 'update-member', $native_thread_scope + array( 'operation' => 'remove', 'member' => 'user:2' ) ), 'an inherited member cannot leave a thread without a direct row' );
$GLOBALS['channel_smoke_user'] = 1;
$run( 'update-member', $native_thread_scope + array( 'operation' => 'set', 'member' => 'user:2' ) );
$store->record_participant( $native['id'], 'wp:2' );
$GLOBALS['channel_smoke_user'] = 2;
$assert( array( 'success' => true ), $run( 'update-member', $leave ), 'Bob can leave his channel even if recorded as a participant' );
$assert( $none, $native_access( 2 ), 'leaving a members-only channel removes it from listing, reading and search' );
$assert( 'agents_conversation_session_owner_forbidden', $run( 'get-conversation-session', array( 'session_id' => $native_session ) ), 'Bob cannot read its thread after leaving, even if he was directly added to it' );
$assert( false, in_array( $native_session, array_column( $run( 'list-conversation-sessions', $added )['sessions'], 'session_id' ), true ), 'the left channel does not reappear in Bob’s added threads' );
$assert( 'permission_denied', $run( 'update-member', $leave ), 'Bob cannot leave again without a direct row' );
$GLOBALS['channel_smoke_user'] = 1;
$assert( $all, $native_access( 1 ), 'Alice still has access after Bob leaves' );
$assert( false, $run( 'update-member', $native_scope + array( 'operation' => 'set', 'member' => 'user:4' ) ) instanceof WP_Error, 'a user is added before leaving the site' );
$assert( $none, $native_access( 4 ), 'a member removed from the site loses the channel' );
$assert( false, $store->set_visibility( $channel['id'], 'site' ), 'bridged channels keep their platform access' );
$assert( true, $store->set_visibility( $native['id'], 'site' ), 'a native channel can be opened to the site' );
$assert( $none, $native_access( 3 ), 'an account alone does not open a site channel' );
$GLOBALS['channel_smoke_team'] = array( 3, 4 );
$assert( $all, $native_access( 3 ), 'someone on the team finds, reads and searches a site channel' );
$assert( $none, $native_access( 4 ), 'a user without read on this site cannot see a site channel' );

// A site roster is read-only and independent of conversation membership and defaults.
$GLOBALS['channel_smoke_user'] = 1;
$run( 'update-member', $team_scope + array( 'operation' => 'set', 'member' => 'user:6' ) );
$GLOBALS['channel_smoke_user'] = 6;
$assert( true, is_array( $run( 'list-members', $team_scope ) ), 'subscriber can read the channel they joined' );
$assert( 'permission_denied', $run( 'list-members', $site_scope ), 'channel membership does not let a subscriber read the site roster' );
$GLOBALS['channel_smoke_user'] = 2;
$site_roster = $run( 'list-members', $site_scope );
$assert( array( 'user:2', 'user:1', 'user:3', 'agent:bot-a', 'agent:bot-b' ), array_column( $site_roster['members'], 'member' ), 'editors and explicit team members see only the team and bots they can chat with' );
$assert( array( 'member' => 'agent:bot-a', 'name' => 'Bot A', 'avatar_url' => 'https://avatars.test/bot-a' ), $site_roster['members'][3], 'site agents have names and avatars but no policy' );
$assert( array( null, false, false ), array( $site_roster['pause'], $site_roster['can_update'], $site_roster['has_more'] ), 'site roster is unpaused, read-only, and complete by default for this team' );
$page = $run( 'list-members', $site_scope + array( 'limit' => 2, 'offset' => 2 ) );
$assert( array( array( 'user:3', 'agent:bot-a' ), true ), array( array_column( $page['members'], 'member' ), $page['has_more'] ), 'site roster pages across people and bots' );
$page = $run( 'list-members', $site_scope + array( 'limit' => 2, 'offset' => 4 ) );
$assert( array( array( 'agent:bot-b' ), false ), array( array_column( $page['members'], 'member' ), $page['has_more'] ), 'last site roster page has no more entries' );
$assert( 'permission_denied', $run( 'list-members', $site_scope + array( 'principal' => WP_Agent_Execution_Principal::agent_token( 2, 'bot-a', 11 ) ) ), 'agent tokens cannot read the site roster' );
foreach ( array( 'pause-conversation', 'resume-conversation' ) as $write_ability ) {
	$assert( 'permission_denied', $run( $write_ability, $site_scope + $set_a ), "$write_ability does not accept the site scope" );
}

// Site defaults affect chat only where the agent already belongs.
$always = array( 'policy' => array( 'respond' => 'always' ) );
$never  = array( 'policy' => array( 'respond' => 'never' ) );
$assert( 'permission_denied', $run( 'update-member', $site_scope + $set_a + $always ), 'a team member cannot set a site default' );
$GLOBALS['channel_smoke_user'] = 1;
$assert( 'permission_denied', $run( 'update-member', $site_scope + $set_a + $always + array( 'principal' => WP_Agent_Execution_Principal::agent_token( 1, 'bot-a', 11 ) ) ), 'an agent token cannot change even its own default under an admin account' );
$assert( 'agents_member_invalid_update', $run( 'update-member', $site_scope + array( 'member' => 'user:1', 'operation' => 'set' ) ), 'site policy is only for agents' );
foreach ( array( 'follows', 'overrides' ) as $mode ) {
	$policy_channel = $run( 'create-channel', array( 'name' => "Policy: $mode", 'members' => array( 'user:2' ) ) )['channel']['id'];
	$policy_scopes[ $mode ] = $member_scope( 'channel', $policy_channel );
	$policy_sessions[ $mode ] = $run( 'create-conversation-session', array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $policy_channel ), 'main' => true ) )['session']['session_id'];
}
$run( 'update-member', $policy_scopes['follows'] + $set_a );
$run( 'update-member', $policy_scopes['overrides'] + $set_a + $never );
$run( 'update-member', $policy_scopes['overrides'] + $set_b );
$assert( array( 'success' => true ), $run( 'update-member', $site_scope + $set_a + $always ), 'a manager sets an agent site default' );
$run( 'update-member', $site_scope + $set_b + $always );
$run( 'update-member', $site_scope + $set_a + $never );
$manager_roster = $run( 'list-members', $site_scope );
$assert( array( true, array( 'agent:bot-a' => array( 'respond' => 'never' ), 'agent:bot-b' => array( 'respond' => 'always' ) ) ), array( $manager_roster['can_update'], array_column( $manager_roster['members'], 'overrides', 'member' ) ), 'a manager reads back each agent’s site default' );
$personal_session = $run( 'create-conversation-session', array( 'agent' => 'bot-a' ) )['session']['session_id'];
$personal_reply = $run( 'chat', array( 'session_id' => $personal_session, 'agent' => 'bot-a', 'message' => 'Still a solo chat' ) );
$assert( array( 'Reply from bot-a', false ), array( $personal_reply['reply'] ?? null, isset( $personal_reply['responders'] ) ), 'a site default neither silences the starter nor makes the session look explicitly rostered' );
$run( 'update-member', $site_scope + $set_a + $always );
$policy_members = static fn ( string $mode ): array => array_column( $run( 'list-members', $policy_scopes[ $mode ] )['members'], null, 'member' );
$responders = static fn ( string $mode ): array => array_column( $run( 'chat', array( 'session_id' => $policy_sessions[ $mode ], 'message' => 'An unmentioned message' ) )['responders'], 'agent_slug' );
$assert( array( 'bot-a' ), $responders( 'follows' ), 'only the member following its site default answers' );
$assert( array( 'bot-b' ), $responders( 'overrides' ), 'the channel override silences A without changing B' );
$GLOBALS['channel_smoke_user'] = 2;
$assert( array( 'user:1', 'user:2', 'agent:bot-a' ), array_keys( $policy_members( 'follows' ) ), 'a default does not add Bot B to the channel roster' );
$assert( array( 'site', 'channel' ), array( $policy_members( 'follows' )['agent:bot-a']['policy_source']['respond'], $policy_members( 'overrides' )['agent:bot-a']['policy_source']['respond'] ), 'a reader sees inherited and overridden policy sources' );
$assert( $site_roster, $run( 'list-members', $site_scope ), 'site roster does not expose defaults' );
$assert( 'permission_denied', $run( 'update-member', $remove_site_a ), 'a team member cannot clear the default' );
$assert( 'agents_site_policy_forbidden', $member_execute( $remove_site_a ), 'the execute callback also refuses to clear a default without site management' );
$assert( false, in_array( $policy_scopes['follows']['scope']['id'], array_column( $run( 'list-channels', $bot_b )['channels'], 'id' ), true ), 'a default does not put the channel on Bot B’s list' );
$GLOBALS['channel_smoke_user'] = 1;
$run( 'update-member', $policy_scopes['overrides'] + $set_a );
$assert( 'site', $policy_members( 'overrides' )['agent:bot-a']['policy_source']['respond'], 'clearing the local override returns to the site default' );
$assert( array( 'bot-a', 'bot-b' ), $responders( 'overrides' ), 'both members answer once the channel follows their defaults' );
$assert( array( 'success' => true ), $run( 'update-member', $remove_site_a ), 'the manager can clear the default' );
$assert( array( 'builtin', array(), array( 'bot-b' ) ), array( $policy_members( 'follows' )['agent:bot-a']['policy_source']['respond'], $responders( 'follows' ), $responders( 'overrides' ) ), 'clearing A restores its old behavior without changing B' );
$members_cli->list( array(), array( 'site' => true ) );
$assert( array( 'agent:bot-b' => array( 'respond' => 'always' ) ), array_column( json_decode( WP_CLI::$output, true )['members'], 'overrides', 'member' ), 'WP-CLI lists the remaining site default' );
$members_cli->update( array(), array( 'site' => true, 'member' => 'agent:bot-b', 'policy' => '{}' ) );
$assert( array( 'builtin', array() ), array( $policy_members( 'overrides' )['agent:bot-b']['policy_source']['respond'], $responders( 'overrides' ) ), 'an empty site policy also clears the default through WP-CLI' );

// Deletion uses the update authority and stops a queued responder chain.
$GLOBALS['channel_smoke_user'] = 2;
$doomed = $run( 'create-channel', array( 'name' => 'delete me', 'agent' => 'bot-a' ) )['channel'];
$delete = array( 'id' => $doomed['id'] );
$doomed_owner = array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $doomed['id'] ) );
$doomed_session = $run( 'create-conversation-session', $doomed_owner )['session']['session_id'];
$doomed_chat = array( 'session_id' => $doomed_session, 'agent' => 'bot-a' );
$queue = true;
$run( 'chat', $doomed_chat + array( 'message' => 'Active' ) );
$active = $claim;
$receipt = $run( 'chat', $doomed_chat + array( 'message' => 'Queued' ) );
$assert( true, $receipt['queued'] ?? false, 'a message queues behind the active channel turn' );
$assert( 'permission_denied', $run( 'delete-channel', $delete + $bot_a ), 'an agent token cannot delete a channel' );
$GLOBALS['channel_smoke_user'] = 5;
$assert( 'permission_denied', $run( 'delete-channel', $delete ), 'a non-manager cannot delete someone else’s channel' );
$GLOBALS['channel_smoke_user'] = 1;
$assert( 'agents_channel_bridged', $run( 'delete-channel', array( 'id' => $channel['id'] ) ), 'a bridged channel must be deleted on its own platform' );
$assert( 'agents_channel_has_children', $run( 'delete-channel', array( 'id' => $space['id'] ) ), 'a parent cannot be deleted before its sub-channels' );
$assert( array( 'deleted' => true ), $run( 'delete-channel', $delete ), 'a site manager can delete another person’s channel' );
$queue = false;
$called = array();
$late_reply = $runtime::append_run_messages( $active['run_id'], $active['_agents_run_claim_token'], array( array( 'role' => 'assistant', 'content' => 'Too late' ) ) );
$assert( true, is_wp_error( $late_reply ), 'an active turn cannot append after its session is deleted' );
$ended = $runtime::set_run_status( $active['run_id'], $active['_agents_run_claim_token'], 'failed' );
$assert( array( 'failed', array() ), array( $ended['status'], $called ), 'the active run ends and drops queued work without calling another responder' );
$assert( array( null, null ), array( $store->get_channel( $doomed['id'] ), $transcripts->get_session( $doomed_session ) ), 'late work does not recreate the channel or session' );

// A native turn can also lose its session between claiming it and opening it.
$native_turn = $run( 'create-channel', array( 'name' => 'delete during turn', 'agent' => 'bot-a' ) )['channel'];
$native_owner = array( 'type' => 'channel', 'key' => (string) $native_turn['id'] );
$native_turn_id = $run( 'create-conversation-session', array( 'session_owner' => $native_owner ) )['session']['session_id'];
add_filter( 'wp_agent_chat_handler', static function ( $handler, array $input ) use ( $native_turn_id ) {
	return $native_turn_id === ( $input['session_id'] ?? null ) ? array( AgentsAPI\AI\Connectors\WP_Agent_Default_Chat_Handler::class, 'execute' ) : $handler;
}, 20, 2 );
add_filter( 'agents_api_runtime_agent_config', static function ( array $config ) use ( $run, $native_turn ): array {
	$run( 'delete-channel', array( 'id' => $native_turn['id'] ) );
	return $config + array( 'provider' => 'test', 'model' => 'test' );
} );
$assert( 'agents_chat_run_session_not_found', $run( 'chat', array( 'session_id' => $native_turn_id, 'agent' => 'bot-a', 'message' => 'Delete before opening' ) ), 'the native handler stops instead of starting a replacement for a claimed channel session' );

$GLOBALS['channel_smoke_user'] = 2;
$own = $run( 'create-channel', array( 'name' => 'creator can delete' ) )['channel'];
$assert( array( 'deleted' => true ), $run( 'delete-channel', array( 'id' => $own['id'] ) ), 'a creator can delete without site manager privileges' );
$assert( array( 'show_in_rest' => true, 'annotations' => array( 'destructive' => true, 'idempotent' => false ) ), $GLOBALS['channel_smoke_abilities']['agents/delete-channel']['meta'], 'deletion has REST exposure and destructive write annotations' );

// Fixed direct channels use the real channel, member and conversation stores.
$GLOBALS['channel_smoke_user'] = 1;
$assert( 'agents_direct_channel_invalid_member', $run( 'open-direct-channel', array( 'member' => 'user:1' ) ), 'a person cannot open a direct channel with themselves' );
$assert( 'permission_denied', $run( 'open-direct-channel', array( 'member' => 'user:2' ) + $bot_a ), 'an agent token cannot open a direct channel' );
$between_people = $run( 'open-direct-channel', array( 'member' => 'user:2' ) )['channel'];
$direct_input   = array( 'id' => $between_people['id'] );
$bob_display    = array( 'member' => 'user:2', 'name' => 'Bob', 'avatar_url' => 'https://avatars.test/2' );
$alice_display  = array( 'member' => 'user:1', 'name' => 'Person 1', 'avatar_url' => 'https://avatars.test/1' );
$listed = array_column( $run( 'list-channels' )['channels'], null, 'id' );
$assert( array( $bob_display, $bob_display, $bob_display ), array( $between_people['direct_member'], $listed[ $between_people['id'] ]['direct_member'], $run( 'get-channel', $direct_input )['channel']['direct_member'] ), 'the opener sees the other person in all results' );
$assert( $access_of( 1, false, false, false ), $between_people['viewer_access'], 'a direct channel between people is fixed' );
$assert( 'agents_direct_channel_delete_forbidden', $run( 'delete-channel', $direct_input ), 'the opener cannot delete a direct channel between people' );
$direct_owner = array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $between_people['id'] ) );
$direct_main  = $run( 'create-conversation-session', $direct_owner + array( 'main' => true ) )['session']['session_id'];

// Title updates in native channels use posting access without requiring a participant row.
$run( 'update-member', $added_scope + $add_carol );
$assert( false, $store->has_participant( $native['id'], array( 'wp:3' ) ), 'the team member has no native participant row' );
$run( 'update-member', $thread_scope + array( 'operation' => 'set', 'member' => 'user:1' ) );
$assert( $id['session_id'], $run( 'get-conversation-session', $id + $owner )['session']['session_id'] ?? null, 'the external roster member can read without being a participant' );
$renamed_title   = 'Renamed thread';
$title_forbidden = 'agents_conversation_session_owner_forbidden';
foreach ( array(
	'team member in a site-visible channel' => array( 3, array( 'session_id' => $private_thread['session_id'] ), $renamed_title ),
	'thread-only member with an explicit channel owner' => array( 3, $people_chat + $people_owner, $renamed_title ),
	'person without thread access' => array( 6, array( 'session_id' => $private_thread['session_id'] ), $title_forbidden ),
	'member of a direct conversation' => array( 1, array( 'session_id' => $direct_main ), $title_forbidden ),
	'external roster member who is not a participant' => array( 1, $id + $owner, $title_forbidden ),
) as $label => list( $user, $target, $expected ) ) {
	$GLOBALS['channel_smoke_user'] = $user;
	$result = agents_update_conversation_session_title( $target + array( 'title' => $renamed_title ) );
	$assert( $expected, is_array( $result ) ? $result['session']['title'] : $result, "rename: $label" );
}

$GLOBALS['channel_smoke_user'] = 2;
$reverse = $run( 'open-direct-channel', array( 'member' => 'user:1' ) )['channel'];
$listed  = array_column( $run( 'list-channels' )['channels'], null, 'id' );
$assert( array( $between_people['id'], $alice_display, $alice_display, $alice_display ), array( $reverse['id'], $reverse['direct_member'], $listed[ $reverse['id'] ]['direct_member'], $run( 'get-channel', $direct_input )['channel']['direct_member'] ), 'the other person opens the same channel and sees the opener in all results' );
$assert( 'agents_direct_channel_delete_forbidden', $run( 'delete-channel', $direct_input ), 'the other person cannot delete a direct channel between people' );
foreach ( array( $member_scope( 'channel', $between_people['id'] ), $member_scope( 'session', $direct_main ) ) as $scope ) {
	$assert( 'agents_direct_channel_fixed_members', $run( 'update-member', $scope + array( 'operation' => 'set', 'member' => 'user:3' ) ), 'the direct pair cannot be expanded at ' . $scope['scope']['type'] . ' scope' );
	$assert( 'agents_direct_channel_fixed_members', $run( 'update-member', $scope + array( 'operation' => 'remove', 'member' => 'user:1' ) ), 'the direct pair cannot be reduced at ' . $scope['scope']['type'] . ' scope' );
	$assert( 'permission_denied', $run( 'update-member', $scope + array( 'operation' => 'remove', 'member' => 'user:2' ) ), 'the other person cannot leave the direct pair at ' . $scope['scope']['type'] . ' scope' );
}
foreach ( array( 'name' => 'New name', 'visibility' => 'site' ) as $field => $value ) {
	$assert( 'agents_direct_channel_fixed_settings', $run( 'update-channel', $direct_input + array( $field => $value ) ), 'direct channel cannot change ' . $field );
}
$assert( 'Direct guidance', $run( 'update-channel', $direct_input + array( 'instructions' => 'Direct guidance' ) )['channel']['instructions'], 'a direct channel can set local instructions' );
foreach ( array( 6 => 'third person', 3 => 'administrator' ) as $user => $label ) {
	$GLOBALS['channel_smoke_user'] = $user;
	$assert( 'agents_conversation_session_owner_forbidden', $run( 'get-channel', $direct_input ), "$label cannot read the direct channel" );
	$assert( true, is_wp_error( $run( 'get-conversation-session', array( 'session_id' => $direct_main ) ) ), "$label cannot read its conversation" );
	$assert( false, in_array( $between_people['id'], array_column( $run( 'list-channels' )['channels'], 'id' ), true ), "$label cannot list the direct channel" );
}
$GLOBALS['channel_smoke_user'] = 6;
$assert( 'permission_denied', $run( 'open-direct-channel', array( 'member' => 'user:2' ) ), 'a signed-in person outside the site team cannot open a direct channel' );
$GLOBALS['channel_smoke_user'] = 2;
$with_agent = $run( 'open-direct-channel', array( 'member' => 'agent:bot-a' ) )['channel'];
$assert( array( 'member' => 'agent:bot-a', 'name' => 'Bot A', 'avatar_url' => 'https://avatars.test/bot-a' ), $with_agent['direct_member'], 'the person sees the paired agent' );
$assert( $access_of( 2, false, true, false ), $with_agent['viewer_access'], 'a direct channel with an agent can be deleted' );
$agent_owner = array( 'session_owner' => array( 'type' => 'channel', 'key' => (string) $with_agent['id'] ) );
$agent_main  = $run( 'create-conversation-session', $agent_owner + array( 'main' => true ) )['session']['session_id'];
$GLOBALS['channel_smoke_user'] = 1;
$run( 'update-member', $site_scope + $set_a + $never );
$GLOBALS['channel_smoke_user'] = 2;
$called      = array();
$reply       = $run( 'chat', array( 'session_id' => $agent_main, 'message' => 'Hello @bot-b', 'mentions' => array( $mention( 'bot-b' ) ) ) );
$members     = $run( 'list-members', $member_scope( 'session', $agent_main ) )['members'];
$assert( array( $agent_main, array( 'bot-a' ), array( 'agent:bot-a', 'user:2' ), 'always' ), array( $reply['session_id'], $called, array_column( $members, 'member' ), $members[0]['policy']['respond'] ), 'the site default does not silence the paired agent or add the mentioned agent' );
$GLOBALS['channel_smoke_user'] = 1;
$run( 'update-member', $remove_site_a );
$GLOBALS['channel_smoke_user'] = 2;
$agent_channels = array_column( $run( 'list-channels', $bot_a )['channels'], null, 'id' );
$assert( $bob_display, $agent_channels[ $with_agent['id'] ]['direct_member'], 'the paired agent sees the person' );
wp_unregister_agent( 'bot-a' );
$assert( array( 'agent:bot-a' => false ), array_column( $run( 'list-members', $member_scope( 'channel', $with_agent['id'] ) )['members'], 'can_chat', 'member' ), 'an unregistered agent cannot be chatted with' );
$assert( array( 'member' => 'agent:bot-a', 'name' => '', 'avatar_url' => '' ), $run( 'get-channel', array( 'id' => $with_agent['id'] ) )['channel']['direct_member'], 'an unregistered agent remains in the channel display' );
$assert( array( 'deleted' => true ), $run( 'delete-channel', array( 'id' => $with_agent['id'] ) ), 'a person can delete their direct channel with an agent' );
$legacy_direct = $run( 'create-channel', array( 'kind' => 'direct', 'name' => 'Old-style direct' ) )['channel'];
$assert( null, $run( 'get-channel', array( 'id' => $legacy_direct['id'] ) )['channel']['direct_member'], 'direct channels made another way are not fixed pairs' );

$roster_store = new AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Member_Store();
$roster_store->update( 'channel', (string) $between_people['id'], 'user:2', null );
$assert( $between_people['id'], $run( 'open-direct-channel', array( 'member' => 'user:1' ) )['channel']['id'], 'retry repairs a missing roster on the same channel' );
$assert( array( 'user:1', 'user:2' ), array_column( $run( 'list-members', $member_scope( 'channel', $between_people['id'] ) )['members'], 'member' ), 'both roster rows are present after repair' );
$GLOBALS['channel_smoke_deleted_users'] = array( 1 );
do_action( 'deleted_user', 1 );
$assert( array( 'member' => 'user:1', 'name' => '', 'avatar_url' => '' ), $run( 'get-channel', $direct_input )['channel']['direct_member'], 'the other member remains in the channel display after account deletion' );

do_action( 'deleted_user', 2 );
$assert( 0, (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $transcripts->mentions_table_name(), 2 ) ), 'deleting the mentioned user removes even their hidden rows' );

exit( array() === $failures ? 0 : 1 );

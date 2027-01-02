<?php
/**
 * Pure-PHP smoke test for generic conversation session abilities.
 *
 * Run with: php tests/agents-conversation-session-abilities-smoke.php
 *
 * @package AgentsAPI\Tests
 */

defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );

$failures = array();
$passes   = 0;

echo "agents-conversation-session-abilities-smoke\n";

require_once __DIR__ . '/agents-api-smoke-helpers.php';

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): mixed { return $this->data; }
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( string $cap ): bool {
		return in_array( $cap, $GLOBALS['__smoke_caps'] ?? array(), true );
	}
} else {
	add_filter(
		'user_has_cap',
		static function ( array $allcaps ): array {
			foreach ( $GLOBALS['__smoke_caps'] ?? array() as $cap ) {
				$allcaps[ $cap ] = true;
			}
			return $allcaps;
		}
	);
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int {
		return (int) ( $GLOBALS['__smoke_current_user_id'] ?? 0 );
	}
}

if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id(): int {
		return 42;
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( string $key ): string {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $key ) ?? '' );
	}
}

if ( ! function_exists( 'user_can' ) ) {
	function user_can( int $id, string $cap ): bool {
		return $id === get_current_user_id() && current_user_can( $cap );
	}
}

$GLOBALS['__smoke_filters']    = array();
$GLOBALS['__smoke_abilities']  = array();
$GLOBALS['__smoke_categories'] = array();

if ( ! function_exists( 'wp_has_ability_category' ) ) {
	function wp_has_ability_category( string $category ): bool {
		return isset( $GLOBALS['__smoke_categories'][ $category ] );
	}
}

if ( ! function_exists( 'wp_register_ability_category' ) ) {
	function wp_register_ability_category( string $category, array $args ): void {
		$GLOBALS['__smoke_categories'][ $category ] = $args;
	}
}

if ( ! function_exists( 'wp_has_ability' ) ) {
	function wp_has_ability( string $ability ): bool {
		return isset( $GLOBALS['__smoke_abilities'][ $ability ] );
	}
}

if ( ! function_exists( 'wp_register_ability' ) ) {
	function wp_register_ability( string $ability, array $args ): void {
		$GLOBALS['__smoke_abilities'][ $ability ] = $args;
	}
}

if ( ! function_exists( 'wp_get_ability' ) ) {
	function wp_get_ability( string $ability ) {
		return $GLOBALS['__smoke_abilities'][ $ability ] ?? null;
	}
}

function smoke_assert( $expected, $actual, string $name, array &$failures, int &$passes ): void {
	if ( $expected === $actual ) {
		++$passes;
		echo "  PASS {$name}\n";
		return;
	}

	$failures[] = $name;
	echo "  FAIL {$name}\n";
	echo '    expected: ' . var_export( $expected, true ) . "\n";
	echo '    actual:   ' . var_export( $actual, true ) . "\n";
}

agents_api_smoke_require_module();

add_filter(
	'agents_api_execution_principal',
	static function ( $principal, array $context ) {
		if ( (int) ( $GLOBALS['__smoke_current_user_id'] ?? 0 ) <= 0 ) {
			return $principal;
		}

		return AgentsAPI\AI\WP_Agent_Execution_Principal::user_session(
			(int) $GLOBALS['__smoke_current_user_id'],
			'demo-agent',
			$context['request_context'] ?? AgentsAPI\AI\WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST,
			array( 'source' => 'smoke-test' ),
			$context['workspace_id'] ?? null
		);
	},
	10,
	2
);

function smoke_ability_input_schema( string $ability_name ): array {
	$ability = wp_get_ability( $ability_name );

	if ( is_array( $ability ) ) {
		return is_array( $ability['input_schema'] ?? null ) ? $ability['input_schema'] : array();
	}

	return is_object( $ability ) && method_exists( $ability, 'get_input_schema' ) ? $ability->get_input_schema() : array();
}

use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\Core\Database\Chat\WP_Agent_Principal_Conversation_Session_Reader;
use AgentsAPI\Core\Database\Chat\WP_Agent_Principal_Conversation_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;
use function AgentsAPI\Core\Database\Chat\agents_create_conversation_session;
use function AgentsAPI\Core\Database\Chat\agents_delete_conversation_session;
use function AgentsAPI\Core\Database\Chat\agents_get_conversation_session;
use function AgentsAPI\Core\Database\Chat\agents_list_conversation_sessions;
use function AgentsAPI\Core\Database\Chat\agents_search_conversation_sessions;
use function AgentsAPI\Core\Database\Chat\agents_update_conversation_session_title;
use const AgentsAPI\Core\Database\Chat\AGENTS_CREATE_CONVERSATION_SESSION_ABILITY;
use const AgentsAPI\Core\Database\Chat\AGENTS_DELETE_CONVERSATION_SESSION_ABILITY;
use const AgentsAPI\Core\Database\Chat\AGENTS_GET_CONVERSATION_SESSION_ABILITY;
use const AgentsAPI\Core\Database\Chat\AGENTS_LIST_CONVERSATION_SESSIONS_ABILITY;
use const AgentsAPI\Core\Database\Chat\AGENTS_SEARCH_CONVERSATION_SESSIONS_ABILITY;
use const AgentsAPI\Core\Database\Chat\AGENTS_UPDATE_CONVERSATION_SESSION_TITLE_ABILITY;

$store = new class() implements WP_Agent_Conversation_Store {
	/** @var array<string,array<string,mixed>> */
	public array $sessions = array();
	public array $last_list_args = array();

	public function create_session( WP_Agent_Workspace_Scope $workspace, int $user_id, string $agent_slug = '', array $metadata = array(), string $context = 'chat', string $scope = '', ?string $parent_session_id = null ): string {
		$session_id = 's-' . ( count( $this->sessions ) + 1 );
		$this->sessions[ $session_id ] = array(
			'session_id'     => $session_id,
			'workspace_type' => $workspace->workspace_type,
			'workspace_id'   => $workspace->workspace_id,
			'user_id'        => $user_id,
			'agent_slug'     => $agent_slug,
			'title'          => '',
			'messages'       => array(),
			'metadata'       => $metadata,
			'context'        => $context,
			'created_at'     => '2026-05-12T00:00:00Z',
			'updated_at'     => '2026-05-12T00:00:00Z',
		);
		return $session_id;
	}

	public function list_sessions( WP_Agent_Workspace_Scope $workspace, int $user_id, array $args = array() ): array {
		$this->last_list_args = $args;
		return array_values(
			array_filter(
				$this->sessions,
				static fn( array $session ): bool => $session['workspace_type'] === $workspace->workspace_type && $session['workspace_id'] === $workspace->workspace_id && $session['user_id'] === $user_id
			)
		);
	}

	public function read_messages( string $session_id, int $cursor = 0, int $limit = 50 ): array|\WP_Error|null {
		$session = $this->get_session( $session_id );
		return null === $session ? null : array( 'messages' => array_slice( $session['messages'] ?? array(), $cursor, $limit ), 'next_cursor' => null );
	}

	public function append_messages( string $session_id, array $messages ): bool {
		return false;
	}

	public function get_session( string $session_id, bool $include_messages = true ): ?array {
		return $this->sessions[ $session_id ] ?? null;
	}

	public function update_session( string $session_id, array $messages, array $metadata = array(), string $provider = '', string $model = '', ?string $provider_response_id = null ): bool {
		unset( $provider, $model, $provider_response_id );
		if ( ! isset( $this->sessions[ $session_id ] ) ) {
			return false;
		}
		$this->sessions[ $session_id ]['messages'] = $messages;
		$this->sessions[ $session_id ]['metadata'] = $metadata;
		return true;
	}

	public function delete_session( string $session_id ): bool {
		unset( $this->sessions[ $session_id ] );
		return true;
	}

	public function get_recent_pending_session( WP_Agent_Workspace_Scope $workspace, int $user_id, int $seconds = 600, string $context = 'chat', ?int $token_id = null ): ?array {
		unset( $workspace, $user_id, $seconds, $context, $token_id );
		return null;
	}

	public function update_title( string $session_id, string $title ): bool {
		if ( ! isset( $this->sessions[ $session_id ] ) ) {
			return false;
		}
		$this->sessions[ $session_id ]['title'] = $title;
		return true;
	}
};

add_filter( 'wp_agent_conversation_store', static fn() => $store );

$principal = WP_Agent_Execution_Principal::user_session( 7, 'demo-agent', WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST );
$input     = array(
	'principal' => $principal,
	'workspace' => array(
		'workspace_type' => 'site',
		'workspace_id'   => '42',
	),
	'agent'     => 'demo-agent',
	'metadata'  => array( 'client' => 'frontend' ),
	'context'   => 'chat',
);

$created = agents_create_conversation_session( $input );
smoke_assert( 's-1', $created['session']['session_id'] ?? null, 'create returns stored session', $failures, $passes );
smoke_assert( 'frontend', $created['session']['metadata']['client'] ?? null, 'create passes metadata to store', $failures, $passes );
smoke_assert( true, is_string( $created['session']['title'] ?? null ), 'create normalizes session title to string', $failures, $passes );
smoke_assert( true, is_string( $created['session']['provider'] ?? null ) && is_string( $created['session']['model'] ?? null ), 'create normalizes nullable provider fields to strings', $failures, $passes );

add_filter( 'agents_conversation_session_private_metadata_keys', static fn() => array( 'writer_runtime', 1 ) );
$public_metadata = array(
	'client' => array( 'writer_runtime' => 'public nested value' ),
	1        => 'public numeric key',
);
$stored_metadata = $public_metadata + array( 'writer_runtime' => array( 'session' => 'raw runtime state' ) );
$store->update_session( 's-1', array( array( 'role' => 'user', 'content' => 'hello' ) ), $stored_metadata );
$got = agents_get_conversation_session( array( 'principal' => $principal, 'session_id' => 's-1' ) );
smoke_assert( 'hello', $got['session']['messages'][0]['content'] ?? null, 'get returns messages', $failures, $passes );
smoke_assert( $public_metadata, $got['session']['metadata'] ?? null, 'get omits only registered top-level string metadata keys', $failures, $passes );

$listed = agents_list_conversation_sessions( $input + array( 'limit' => 10 ) );
smoke_assert( 's-1', $listed['sessions'][0]['session_id'] ?? null, 'list returns owned workspace session', $failures, $passes );
smoke_assert( false, isset( $listed['sessions'][0]['messages'] ), 'list omits transcript messages', $failures, $passes );
smoke_assert( 10, $store->last_list_args['limit'] ?? null, 'list forwards pagination args', $failures, $passes );
smoke_assert( $public_metadata, $listed['sessions'][0]['metadata'] ?? null, 'list omits only registered top-level string metadata keys', $failures, $passes );
smoke_assert( $stored_metadata, $store->get_session( 's-1' )['metadata'] ?? null, 'store retains writer-private metadata', $failures, $passes );

$renamed = agents_update_conversation_session_title( array( 'principal' => $principal, 'session_id' => 's-1', 'title' => 'New title' ) );
smoke_assert( 'New title', $renamed['session']['title'] ?? null, 'update title delegates to store', $failures, $passes );

$other_principal = WP_Agent_Execution_Principal::user_session( 8, 'demo-agent', WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST );
$forbidden       = agents_get_conversation_session( array( 'principal' => $other_principal, 'session_id' => 's-1' ) );
smoke_assert( true, $forbidden instanceof WP_Error, 'get blocks sessions owned by another user', $failures, $passes );
smoke_assert( 'agents_conversation_session_forbidden', $forbidden instanceof WP_Error ? $forbidden->get_error_code() : '', 'forbidden error code', $failures, $passes );
smoke_assert( 403, $forbidden instanceof WP_Error ? ( $forbidden->get_error_data()['status'] ?? null ) : null, 'forbidden error carries REST status', $failures, $passes );

$audience_without_owner = WP_Agent_Execution_Principal::audience( 'audience:public', 'demo-agent' );
$owner_required         = agents_list_conversation_sessions( array( 'principal' => $audience_without_owner ) );
smoke_assert( 'agents_conversation_session_owner_required', $owner_required instanceof WP_Error ? $owner_required->get_error_code() : '', 'audience access alone cannot list sessions', $failures, $passes );

$audience_with_owner = WP_Agent_Execution_Principal::audience( 'audience:public', 'demo-agent', WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST, array(), null, null, array(), 'browser:one' );
$store_required      = agents_list_conversation_sessions( array( 'principal' => $audience_with_owner ) );
smoke_assert( 'agents_conversation_session_principal_store_required', $store_required instanceof WP_Error ? $store_required->get_error_code() : '', 'legacy store only accepts user owners', $failures, $passes );

// Outside REST with no logged-in user, a serialized principal in ability
// input never establishes identity for any of the five abilities.
$array_principal = $principal->to_array();
$array_calls     = array(
	'list'   => array( 'AgentsAPI\Core\Database\Chat\agents_list_conversation_sessions', array() ),
	'get'    => array( 'AgentsAPI\Core\Database\Chat\agents_get_conversation_session', array( 'session_id' => 's-1' ) ),
	'create' => array( 'AgentsAPI\Core\Database\Chat\agents_create_conversation_session', array() ),
	'title'  => array( 'AgentsAPI\Core\Database\Chat\agents_update_conversation_session_title', array( 'session_id' => 's-1', 'title' => 'Forged' ) ),
	'delete' => array( 'AgentsAPI\Core\Database\Chat\agents_delete_conversation_session', array( 'session_id' => 's-1' ) ),
);
foreach ( $array_calls as $label => $call ) {
	$call_input = array( 'principal' => $array_principal ) + $call[1];
	smoke_assert( false, AgentsAPI\Core\Database\Chat\agents_conversation_sessions_permission( $call_input ), "array principal is denied permission on {$label}", $failures, $passes );
	$call_result = call_user_func( $call[0], $call_input );
	smoke_assert( 'agents_conversation_session_unauthenticated', $call_result instanceof WP_Error ? $call_result->get_error_code() : '', "array principal cannot reach sessions on {$label}", $failures, $passes );
}
smoke_assert( 'New title', $store->get_session( 's-1' )['title'] ?? null, 'array principal calls leave the owner session untouched', $failures, $passes );

$deleted = agents_delete_conversation_session( array( 'principal' => $principal, 'session_id' => 's-1' ) );
smoke_assert( true, $deleted['deleted'] ?? false, 'delete delegates to store', $failures, $passes );
smoke_assert( null, $store->get_session( 's-1' ), 'delete removes session', $failures, $passes );

$principal_store = new class() implements WP_Agent_Principal_Conversation_Session_Reader {
	/** @var array<string,array<string,mixed>> */
	public array $sessions = array();

	public function create_session_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, string $agent_slug = '', array $metadata = array(), string $context = 'chat', string $scope = '', ?string $parent_session_id = null ): string {
		$session_id = 'p-' . ( count( $this->sessions ) + 1 );
		$this->sessions[ $session_id ] = array(
			'session_id'     => $session_id,
			'workspace_type' => $workspace->workspace_type,
			'workspace_id'   => $workspace->workspace_id,
			'owner_type'     => $owner['type'],
			'owner_key'      => $owner['key'],
			'user_id'        => 0,
			'agent_slug'     => $agent_slug,
			'title'          => '',
			'messages'       => array(),
			'metadata'       => $metadata,
			'context'        => $context,
		);
		return $session_id;
	}

	public function list_sessions_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, array $args = array() ): array {
		unset( $args );
		return array_values(
			array_filter(
				$this->sessions,
				static fn( array $session ): bool => $session['workspace_type'] === $workspace->workspace_type && $session['workspace_id'] === $workspace->workspace_id && $session['owner_type'] === $owner['type'] && $session['owner_key'] === $owner['key']
			)
		);
	}

	public function get_session_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, string $session_id ): ?array {
		$session = $this->sessions[ $session_id ] ?? null;
		if ( ! is_array( $session ) ) {
			return null;
		}

		return $session['workspace_type'] === $workspace->workspace_type && $session['workspace_id'] === $workspace->workspace_id && $session['owner_type'] === $owner['type'] && $session['owner_key'] === $owner['key'] ? $session : null;
	}

	public function get_recent_pending_session_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, int $seconds = 600, string $context = 'chat', ?int $token_id = null ): ?array {
		unset( $workspace, $owner, $seconds, $context, $token_id );
		return null;
	}

	public function create_session( WP_Agent_Workspace_Scope $workspace, int $user_id, string $agent_slug = '', array $metadata = array(), string $context = 'chat', string $scope = '', ?string $parent_session_id = null ): string {
		return $this->create_session_for_owner( $workspace, array( 'type' => WP_Agent_Execution_Principal::OWNER_TYPE_USER, 'key' => (string) $user_id ), $agent_slug, $metadata, $context );
	}

	public function list_sessions( WP_Agent_Workspace_Scope $workspace, int $user_id, array $args = array() ): array {
		return $this->list_sessions_for_owner( $workspace, array( 'type' => WP_Agent_Execution_Principal::OWNER_TYPE_USER, 'key' => (string) $user_id ), $args );
	}

	public function read_messages( string $session_id, int $cursor = 0, int $limit = 50 ): array|\WP_Error|null {
		$session = $this->get_session( $session_id );
		return null === $session ? null : array( 'messages' => array_slice( $session['messages'] ?? array(), $cursor, $limit ), 'next_cursor' => null );
	}

	public function append_messages( string $session_id, array $messages ): bool {
		return false;
	}

	public function get_session( string $session_id, bool $include_messages = true ): ?array { return $this->sessions[ $session_id ] ?? null; }
	public function update_session( string $session_id, array $messages, array $metadata = array(), string $provider = '', string $model = '', ?string $provider_response_id = null ): bool { unset( $session_id, $messages, $metadata, $provider, $model, $provider_response_id ); return true; }
	public function delete_session( string $session_id ): bool { unset( $this->sessions[ $session_id ] ); return true; }
	public function get_recent_pending_session( WP_Agent_Workspace_Scope $workspace, int $user_id, int $seconds = 600, string $context = 'chat', ?int $token_id = null ): ?array { unset( $workspace, $user_id, $seconds, $context, $token_id ); return null; }
	public function update_title( string $session_id, string $title ): bool { $this->sessions[ $session_id ]['title'] = $title; return true; }
};

add_filter( 'wp_agent_conversation_store', static fn() => $principal_store, 20 );

$audience_created = agents_create_conversation_session( array( 'principal' => $audience_with_owner, 'workspace' => array( 'workspace_type' => 'site', 'workspace_id' => '42' ) ) );
smoke_assert( 'p-1', $audience_created['session']['session_id'] ?? null, 'principal store creates audience-owned session', $failures, $passes );
smoke_assert( 'browser:one', $principal_store->sessions['p-1']['owner_key'] ?? null, 'principal store receives opaque owner key', $failures, $passes );

// An explicit session_owner is honored only when it re-asserts the owner the
// resolved principal already holds; the resolver — not the request body —
// establishes identity.
$audience_explicit      = WP_Agent_Execution_Principal::audience( 'audience:public', 'demo-agent', WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST, array(), null, null, array(), 'browser:explicit' );
$explicit_owner_created = agents_create_conversation_session(
	array(
		'principal'     => $audience_explicit,
		'session_owner' => array(
			'type' => 'audience',
			'key'  => 'browser:explicit',
		),
		'workspace'     => array( 'workspace_type' => 'site', 'workspace_id' => '42' ),
	)
);
smoke_assert( 'p-2', $explicit_owner_created['session']['session_id'] ?? null, 'matching explicit session_owner creates audience transcript session', $failures, $passes );
smoke_assert( 'audience', $principal_store->sessions['p-2']['owner_type'] ?? null, 'principal store receives explicit owner type', $failures, $passes );
smoke_assert( 'browser:explicit', $principal_store->sessions['p-2']['owner_key'] ?? null, 'principal store receives explicit owner key', $failures, $passes );

// A forged session_owner that the principal does not hold fails closed.
$forged_owner_rejected = agents_create_conversation_session(
	array(
		'principal'     => $audience_with_owner,
		'session_owner' => array(
			'type' => 'audience',
			'key'  => 'browser:someone-else',
		),
		'workspace'     => array( 'workspace_type' => 'site', 'workspace_id' => '42' ),
	)
);
smoke_assert( 'agents_conversation_session_owner_forbidden', $forged_owner_rejected instanceof WP_Error ? $forged_owner_rejected->get_error_code() : '', 'forged session_owner not held by principal is rejected', $failures, $passes );

$public_owner_rejected = agents_list_conversation_sessions(
	array(
		'principal'     => $audience_without_owner,
		'session_owner' => array(
			'type' => 'audience',
			'key'  => 'public',
		),
	)
);
smoke_assert( 'agents_conversation_session_non_isolating_owner', $public_owner_rejected instanceof WP_Error ? $public_owner_rejected->get_error_code() : '', 'public audience session_owner is rejected', $failures, $passes );

$audience_listed = agents_list_conversation_sessions( array( 'principal' => $audience_with_owner, 'workspace' => array( 'workspace_type' => 'site', 'workspace_id' => '42' ) ) );
smoke_assert( 'p-1', $audience_listed['sessions'][0]['session_id'] ?? null, 'principal store lists matching owner only', $failures, $passes );

$audience_loaded = agents_get_conversation_session( array( 'principal' => $audience_with_owner, 'session_id' => 'p-1', 'workspace' => array( 'workspace_type' => 'site', 'workspace_id' => '42' ) ) );
smoke_assert( 'p-1', $audience_loaded['session']['session_id'] ?? null, 'principal store loads matching owner session', $failures, $passes );

$other_audience = WP_Agent_Execution_Principal::audience( 'audience:public', 'demo-agent', WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST, array(), null, null, array(), 'browser:two' );
$blocked_owner  = agents_get_conversation_session( array( 'principal' => $other_audience, 'session_id' => 'p-1', 'workspace' => array( 'workspace_type' => 'site', 'workspace_id' => '42' ) ) );
smoke_assert( 'agents_conversation_session_not_found', $blocked_owner instanceof WP_Error ? $blocked_owner->get_error_code() : '', 'principal owner key blocks other audience sessions', $failures, $passes );
smoke_assert( 404, $blocked_owner instanceof WP_Error ? ( $blocked_owner->get_error_data()['status'] ?? null ) : null, 'foreign principal read carries non-enumerating REST status', $failures, $passes );

// REST callers cannot impersonate other owners via the principal field — the
// principal is resolved from the request, not from the body.
defined( 'REST_REQUEST' ) || define( 'REST_REQUEST', true );
$GLOBALS['__smoke_caps']            = array( 'read' );
$GLOBALS['__smoke_current_user_id'] = 99;

$forged_principal = array(
	'effective_agent_id' => 'demo-agent',
	'auth_source'        => 'user',
	'request_context'    => 'rest',
	'owner_type'         => 'audience',
	'owner_key'          => 'browser:one',
);

$forged_get = agents_get_conversation_session(
	array(
		'principal'  => $forged_principal,
		'session_id' => 'p-1',
		'workspace'  => array( 'workspace_type' => 'site', 'workspace_id' => '42' ),
	)
);
smoke_assert( 'agents_conversation_session_not_found', $forged_get instanceof WP_Error ? $forged_get->get_error_code() : '', 'REST principal passthrough is ignored on get', $failures, $passes );
smoke_assert( 404, $forged_get instanceof WP_Error ? ( $forged_get->get_error_data()['status'] ?? null ) : null, 'missing REST session carries not-found status', $failures, $passes );

$forged_list = agents_list_conversation_sessions(
	array(
		'principal' => $forged_principal,
		'workspace' => array( 'workspace_type' => 'site', 'workspace_id' => '42' ),
	)
);
smoke_assert( array(), is_array( $forged_list ) ? ( $forged_list['sessions'] ?? null ) : null, 'REST principal passthrough is ignored on list', $failures, $passes );

$GLOBALS['__smoke_caps']            = array();
$GLOBALS['__smoke_current_user_id'] = 0;

do_action( 'wp_abilities_api_categories_init' );
do_action( 'wp_abilities_api_init' );

$mentions_schema = smoke_ability_input_schema( 'agents/list-mentions' );
smoke_assert( array( 'after_gmt', 'limit' ), array_keys( $mentions_schema['properties'] ?? array() ), 'list-mentions exposes no person selector', $failures, $passes );
smoke_assert( true, $GLOBALS['__smoke_abilities']['agents/list-mentions']['meta']['annotations']['readonly'] ?? null, 'list-mentions is read-only', $failures, $passes );
$mentions_permission = $GLOBALS['__smoke_abilities']['agents/list-mentions']['permission_callback'];
$mentions_execute    = $GLOBALS['__smoke_abilities']['agents/list-mentions']['execute_callback'];
smoke_assert( false, $mentions_permission(), 'list-mentions denies a signed-out caller', $failures, $passes );
$GLOBALS['__smoke_caps']            = array( 'read' );
$GLOBALS['__smoke_current_user_id'] = 99;
smoke_assert( true, $mentions_permission(), 'list-mentions allows a signed-in person', $failures, $passes );
smoke_assert( array( 'mentions' => array() ), $mentions_execute( array() ), 'list-mentions returns an empty page on a host store', $failures, $passes );
$GLOBALS['__smoke_caps']            = array();
$GLOBALS['__smoke_current_user_id'] = 0;

$search_schema = smoke_ability_input_schema( AGENTS_SEARCH_CONVERSATION_SESSIONS_ABILITY );
smoke_assert( 'string', $search_schema['properties']['query']['type'] ?? null, 'search is discoverable by its query input', $failures, $passes );
smoke_assert( array( 'query' ), $search_schema['required'] ?? null, 'search requires a query', $failures, $passes );
$search_input = array( 'query' => 'meeting', 'principal' => WP_Agent_Execution_Principal::user_session( 7, 'demo-agent', WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST ), 'conversation_store' => $store );
$unsupported = agents_search_conversation_sessions( $search_input );
smoke_assert( 'agents_conversation_session_search_unsupported', is_wp_error( $unsupported ) ? $unsupported->get_error_code() : null, 'search reports unsupported on an unchanged host store', $failures, $passes );

smoke_assert( true, wp_has_ability( AGENTS_LIST_CONVERSATION_SESSIONS_ABILITY ), 'list ability registers', $failures, $passes );
smoke_assert( true, wp_has_ability( AGENTS_GET_CONVERSATION_SESSION_ABILITY ), 'get ability registers', $failures, $passes );
smoke_assert( true, wp_has_ability( AGENTS_CREATE_CONVERSATION_SESSION_ABILITY ), 'create ability registers', $failures, $passes );
smoke_assert( true, wp_has_ability( AGENTS_UPDATE_CONVERSATION_SESSION_TITLE_ABILITY ), 'update-title ability registers', $failures, $passes );
smoke_assert( true, wp_has_ability( AGENTS_DELETE_CONVERSATION_SESSION_ABILITY ), 'delete ability registers', $failures, $passes );
smoke_assert( true, isset( smoke_ability_input_schema( AGENTS_CREATE_CONVERSATION_SESSION_ABILITY )['properties']['session_owner'] ), 'create schema exposes session_owner', $failures, $passes );
$list_schema = smoke_ability_input_schema( AGENTS_LIST_CONVERSATION_SESSIONS_ABILITY );
smoke_assert( true, isset( $list_schema['properties']['session_owner'] ), 'list schema exposes session_owner', $failures, $passes );
smoke_assert( 'boolean', $list_schema['properties']['added_only']['type'] ?? null, 'list schema exposes the added-only filter', $failures, $passes );
foreach ( array( AGENTS_LIST_CONVERSATION_SESSIONS_ABILITY, AGENTS_GET_CONVERSATION_SESSION_ABILITY, AGENTS_CREATE_CONVERSATION_SESSION_ABILITY, AGENTS_UPDATE_CONVERSATION_SESSION_TITLE_ABILITY, AGENTS_DELETE_CONVERSATION_SESSION_ABILITY ) as $schema_ability ) {
	$schema = smoke_ability_input_schema( $schema_ability );
	smoke_assert( false, isset( $schema['properties']['principal'] ), "{$schema_ability} does not accept a principal input", $failures, $passes );
}

if ( $failures ) {
	echo "\nFAILED: " . count( $failures ) . " agents conversation session ability assertions failed.\n";
	exit( 1 );
}

echo "\nAll {$passes} agents conversation session ability assertions passed.\n";

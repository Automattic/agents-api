<?php
/**
 * Smoke test for authenticated pending-action resolution provenance.
 *
 * @package AgentsAPI\Tests
 */

use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Resolver;
use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use function AgentsAPI\AI\Approvals\agents_resolve_pending_action;
use function AgentsAPI\AI\Approvals\agents_resolve_pending_action_input_schema;

require_once __DIR__ . '/agents-api-smoke-helpers.php';

$failures = array();
$passes   = 0;

function wp_is_serving_rest_request(): bool {
	return true;
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code, private string $message ) {}
		public function get_error_code(): string { return $this->code; }
	}
}

function get_current_user_id(): int {
	return 42;
}

function rest_get_authenticated_app_password(): ?string {
	return $GLOBALS['wp_rest_application_password_uuid'] ?? null;
}

agents_api_smoke_require_module();

$principal         = null;
$principal_context = null;
add_filter(
	'agents_api_execution_principal',
	static function ( $resolved, array $context ) use ( &$principal, &$principal_context ) {
		$principal_context = $context;
		return $principal ?? $resolved;
	},
	10,
	2
);

$resolver = new class() implements WP_Agent_Pending_Action_Resolver {
	public array $records = array();

	public function resolve_pending_action( string $pending_action_id, WP_Agent_Approval_Decision $decision, WP_Agent_Resolution_Actor $actor, array $payload = array(), array $context = array() ): mixed {
		$this->records[] = array(
			'provenance' => $actor->to_array(),
			'payload'    => $payload,
			'context'    => $context,
		);
		return true;
	}
};
add_filter( 'wp_agent_pending_action_resolver', static fn() => $resolver );

$schema = agents_resolve_pending_action_input_schema();
agents_api_smoke_assert_equals( array( 'action_id', 'decision' ), $schema['required'], 'resolver is not required', $failures, $passes );
agents_api_smoke_assert_equals( false, isset( $schema['properties']['resolver'] ), 'resolver is not in the schema', $failures, $passes );
agents_api_smoke_assert_equals( false, $schema['additionalProperties'], 'schema rejects extra top-level fields', $failures, $passes );

$input = array( 'action_id' => 'pa_1', 'decision' => 'accepted' );

// WordPress has an acting user, but user ID alone cannot attest browser auth.
$unauthenticated = agents_resolve_pending_action( $input );
agents_api_smoke_assert_equals( 'agents_pending_action_missing_principal', is_wp_error( $unauthenticated ) ? $unauthenticated->get_error_code() : null, 'no trusted authentication fails closed', $failures, $passes );
agents_api_smoke_assert_equals( array(), $resolver->records, 'missing principal never invokes the resolver', $failures, $passes );

$GLOBALS['wp_rest_auth_cookie'] = true;
$before                        = time();
agents_resolve_pending_action( $input );
$browser = $resolver->records[0]['provenance'] ?? array();
agents_api_smoke_assert_equals( 'user', $browser['auth_source'] ?? null, 'browser auth comes from validated cookie state', $failures, $passes );
agents_api_smoke_assert_equals( false, $browser['autonomous'] ?? null, 'browser is not autonomous by default', $failures, $passes );
agents_api_smoke_assert_equals( array( 'user', '42' ), array( $browser['actor_type'] ?? null, $browser['actor_key'] ?? null ), 'browser has canonical user identity', $failures, $passes );
agents_api_smoke_assert_equals( true, array_key_exists( 'effective_agent_id', $browser ) && null === $browser['effective_agent_id'], 'browser fallback has no effective agent', $failures, $passes );

unset( $GLOBALS['wp_rest_auth_cookie'] );
$GLOBALS['wp_rest_application_password_uuid'] = 'verified-app-password';
agents_resolve_pending_action( $input );
agents_api_smoke_assert_equals( 'application_password', $resolver->records[1]['provenance']['auth_source'] ?? null, 'application passwords are not browser sessions', $failures, $passes );
unset( $GLOBALS['wp_rest_application_password_uuid'] );

$principal = WP_Agent_Execution_Principal::agent_token( 42, 'reviewer', 7 );
$spoof     = array(
	'resolver'         => 'user:42',
	'principal'        => array( 'auth_source' => 'user' ),
	'provenance'       => array( 'auth_source' => 'user' ),
	'resolution_actor' => array( 'auth_source' => 'user' ),
	'actor_type'       => 'user',
	'actor_key'        => '42',
	'auth_source'      => 'user',
	'acting_user_id'   => 13,
	'autonomous'       => false,
	'request_context'  => 'chat',
	'resolved_at'      => '2000-01-01T00:00:00Z',
);
// Direct PHP calls still cannot influence provenance if they bypass schema validation.
agents_resolve_pending_action(
	$input + $spoof + array(
		'payload' => $spoof + array( 'note' => 'ship it' ),
		'context' => $spoof + array( 'surface' => 'chat' ),
	)
);
$token       = $resolver->records[2]['provenance'] ?? array();
$resolved_at = strtotime( $token['resolved_at'] ?? '' );
agents_api_smoke_assert_equals( array( 'request_context' => 'rest' ), $principal_context, 'principal hook receives only substrate context', $failures, $passes );
agents_api_smoke_assert_equals( 'agent_token', $token['auth_source'] ?? null, 'token cannot claim browser provenance', $failures, $passes );
agents_api_smoke_assert_equals( array( 'token', '7' ), array( $token['actor_type'] ?? null, $token['actor_key'] ?? null ), 'token identity is not the represented user', $failures, $passes );
agents_api_smoke_assert_equals( 42, $token['acting_user_id'] ?? null, 'token retains its acting user', $failures, $passes );
agents_api_smoke_assert_equals( 'reviewer', $token['effective_agent_id'] ?? null, 'token retains its effective agent', $failures, $passes );
agents_api_smoke_assert_equals( true, $token['autonomous'] ?? null, 'token is autonomous by default', $failures, $passes );
agents_api_smoke_assert_equals( 'rest', $token['request_context'] ?? null, 'request context is not caller supplied', $failures, $passes );
agents_api_smoke_assert_equals( true, false !== $resolved_at && $before <= $resolved_at && $resolved_at <= time(), 'resolution time comes from the substrate clock', $failures, $passes );
agents_api_smoke_assert_equals( array( 'note' => 'ship it' ), $resolver->records[2]['payload'] ?? null, 'payload keeps only non-reserved keys', $failures, $passes );
agents_api_smoke_assert_equals( array( 'surface' => 'chat' ), $resolver->records[2]['context'] ?? null, 'context keeps only non-reserved keys', $failures, $passes );

$principal = WP_Agent_Execution_Principal::runtime( 'runtime-5', 'reviewer' );
agents_resolve_pending_action( $input );
$runtime = $resolver->records[3]['provenance'] ?? array();
agents_api_smoke_assert_equals( 'runtime', $runtime['auth_source'] ?? null, 'runtime is distinguishable from agent token', $failures, $passes );
agents_api_smoke_assert_equals( 'runtime-5', $runtime['actor_key'] ?? null, 'runtime has its canonical owner key', $failures, $passes );
agents_api_smoke_assert_equals( true, $runtime['autonomous'] ?? null, 'runtime is autonomous by default', $failures, $passes );

add_filter( 'wp_agent_known_auth_sources', static fn( array $sources ): array => array_merge( $sources, array( 'host_sso' ) ) );
$principal = new WP_Agent_Execution_Principal( 42, 'reviewer', 'host_sso', 'rest', actor_type: 'external_user', actor_key: 'host-42' );
agents_resolve_pending_action( $input );
$host = $resolver->records[4]['provenance'] ?? array();
agents_api_smoke_assert_equals( 'host_sso', $host['auth_source'] ?? null, 'host auth sources survive unchanged', $failures, $passes );
agents_api_smoke_assert_equals( array( 'external_user', 'host-42' ), array( $host['actor_type'] ?? null, $host['actor_key'] ?? null ), 'explicit host actor takes precedence over conversation owner', $failures, $passes );

agents_api_smoke_finish( 'pending action resolution provenance', $failures, $passes );

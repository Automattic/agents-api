<?php
/**
 * Pure-PHP smoke for per-agent and well-known A2A discovery.
 *
 * @package AgentsAPI\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once __DIR__ . '/agents-api-smoke-helpers.php';

use const AgentsAPI\AI\Connectors\AGENTS_A2A_CLIENT_CONTEXT_EXTENSION;
use const AgentsAPI\AI\Connectors\AGENTS_A2A_DIRECTORY_EXTENSION;
use const AgentsAPI\AI\Connectors\AGENTS_A2A_MODELS_EXTENSION;

class WP {
	public string $request = '';
}
class WP_Error {
	public function __construct( public string $code, public string $message, public array $data ) {}
}
class WP_REST_Request {
	public function __construct( private string $slug ) {}
	public function get_url_params(): array { return array( 'agent_id' => $this->slug ); }
}
class WP_REST_Response {
	public function __construct( public array $data ) {}
}
function rest_ensure_response( array $card ): WP_REST_Response { return new WP_REST_Response( $card ); }
function register_rest_route( string $namespace, string $route, array $args ): void { $GLOBALS['a2a_routes'][ $namespace . $route ] = $args; }
function home_url( string $path ): string { return 'https://example.test' . $path; }
function rest_url( string $path ): string { return home_url( ( $GLOBALS['a2a_plain'] ? '/?rest_route=/' : '/wp-json/' ) . $path ); }
function wp_unslash( string $value ): string { return stripslashes( $value ); }
function wp_send_json( array $data, int $status ): void { $GLOBALS['a2a_sent'] = array( $status, $data ); }

agents_api_smoke_require_module();
add_action( 'wp_agents_api_init', static function (): void {
	wp_register_agent( 'worker', array( 'label' => 'Background worker' ) );
	wp_register_agent( 'help', array( 'label' => 'Help', 'human_facing' => true, 'icon_url' => 'https://example.test/help.png' ) );
	wp_register_agent( 'guide', array( 'label' => 'Guide' ) );
} );
do_action( 'init' );
WP_Agents_Registry::init();
do_action( 'rest_api_init' );
add_filter( 'wp_agent_is_human_facing', static fn( bool $enabled, WP_Agent $agent ): bool => $enabled || 'guide' === $agent->get_slug(), 10, 2 );
add_filter( 'agents_a2a_image_input_modes', static fn(): array => array( 'image/png' ) );

$passes = 0;
$failures = array();
$route = $GLOBALS['a2a_routes']['agents-api/v1/agent/(?P<agent_id>[A-Za-z0-9._-]+)/agent-card\.json'];
$GLOBALS['a2a_plain'] = false;
$card = $route['callback']( new WP_REST_Request( 'help' ) )->data;
agents_api_smoke_assert_equals( array( 'GET', '0.3.0', 'JSONRPC', 'https://example.test/wp-json/agents-api/v1/agent/help', array( 'text/plain', 'image/png' ), 'https://example.test/help.png' ), array( $route['methods'], $card['protocolVersion'], $card['preferredTransport'], $card['url'], $card['defaultInputModes'], $card['iconUrl'] ?? null ), 'opted-in agent has a public card with the legacy 0.3 JSON-RPC endpoint, modes and avatar', $failures, $passes );
agents_api_smoke_assert_equals(
	array(
		array( 'url' => 'https://example.test/wp-json/agents-api/v1/agent/help', 'protocolBinding' => 'JSONRPC', 'protocolVersion' => '1.0' ),
		array( 'url' => 'https://example.test/wp-json/agents-api/v1/agent/help', 'protocolBinding' => 'JSONRPC', 'protocolVersion' => '0.3' ),
	),
	$card['supportedInterfaces'] ?? null,
	'card declares the A2A 1.0 JSON-RPC interface first and the legacy 0.3 interface second',
	$failures,
	$passes
);
agents_api_smoke_assert_equals(
	array( array( 'scheme' => 'Basic' ), array( 'location' => 'header', 'name' => 'X-WP-Nonce' ), array( array( 'schemes' => array( 'applicationPassword' => array( 'list' => array() ) ) ), array( 'schemes' => array( 'wordpressNonce' => array( 'list' => array() ) ) ) ) ),
	array(
		array_intersect_key( $card['securitySchemes']['applicationPassword']['httpAuthSecurityScheme'] ?? array(), array( 'scheme' => true ) ),
		array_intersect_key( $card['securitySchemes']['wordpressNonce']['apiKeySecurityScheme'] ?? array(), array( 'location' => true, 'name' => true ) ),
		$card['securityRequirements'] ?? null,
	),
	'card declares security schemes and requirements in the A2A 1.0 shape',
	$failures,
	$passes
);
$hidden = $route['callback']( new WP_REST_Request( 'worker' ) );
agents_api_smoke_assert_equals( 404, $hidden->data['status'] ?? null, 'non-human-facing agent has no card', $failures, $passes );

foreach ( array( false, true ) as $plain ) {
	$GLOBALS['a2a_plain'] = $plain;
	$wp = new WP();
	$wp->request = $plain ? '' : '.well-known/agent-card.json';
	$_SERVER['REQUEST_URI'] = '/.well-known/agent-card.json';
	do_action( 'parse_request', $wp );
	[ $status, $primary ] = $GLOBALS['a2a_sent'];
	$extensions = array_column( $primary['capabilities']['extensions'] ?? array(), null, 'uri' );
	$urls       = $extensions[ AGENTS_A2A_DIRECTORY_EXTENSION ]['params']['agentCardUrls'] ?? array();
	agents_api_smoke_assert_equals( false, $extensions[ AGENTS_A2A_CLIENT_CONTEXT_EXTENSION ]['required'] ?? null, 'card declares the optional client-context extension', $failures, $passes );
	agents_api_smoke_assert_equals( array( 200, 'Help', array( rest_url( 'agents-api/v1/agent/guide/agent-card.json' ) ) ), array( $status, $primary['name'], $urls ), 'well-known card lists the other human-facing agents with ' . ( $plain ? 'plain' : 'pretty' ) . ' permalinks', $failures, $passes );
}
add_filter( 'agents_a2a_primary_agent', static fn(): string => 'guide' );
do_action( 'parse_request', $wp );
agents_api_smoke_assert_equals( 'Guide', $GLOBALS['a2a_sent'][1]['name'], 'host can select another human-facing primary', $failures, $passes );

$GLOBALS['a2a_plain'] = false;
$card_for = static fn( string $slug ): array => $route['callback']( new WP_REST_Request( $slug ) )->data;
$before   = array( $card_for( 'help' ), $card_for( 'guide' ) );
$offer    = array( 'models' => array( array( 'id' => 'fast-1', 'name' => 'Fast' ), array( 'id' => 'smart-1', 'name' => 'Smart' ) ), 'default' => 'smart-1' );
add_filter( 'wp_agent_models', static fn( array $models, WP_Agent $agent ): array => 'guide' === $agent->get_slug() ? $offer : $models, 10, 2 );
$guide      = $card_for( 'guide' );
$extensions = $guide['capabilities']['extensions'];
$models     = array_pop( $extensions );
agents_api_smoke_assert_equals( array( AGENTS_A2A_MODELS_EXTENSION, false, $offer ), array( $models['uri'] ?? null, $models['required'] ?? null, $models['params'] ?? null ), 'card lists the offered models as one optional extension', $failures, $passes );
$guide['capabilities']['extensions'] = $extensions;
agents_api_smoke_assert_equals( wp_json_encode( $before ), wp_json_encode( array( $card_for( 'help' ), $guide ) ), 'models change nothing else on the card, and nothing on the card of an agent without them', $failures, $passes );
do_action( 'parse_request', $wp );
agents_api_smoke_assert_equals( array( AGENTS_A2A_CLIENT_CONTEXT_EXTENSION, AGENTS_A2A_MODELS_EXTENSION, AGENTS_A2A_DIRECTORY_EXTENSION ), array_column( $GLOBALS['a2a_sent'][1]['capabilities']['extensions'], 'uri' ), 'well-known card lists models next to the agent directory', $failures, $passes );

agents_api_smoke_finish( 'A2A Agent Card', $failures, $passes );

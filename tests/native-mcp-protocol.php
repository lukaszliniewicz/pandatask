<?php
/** Synthetic SDK/WordPress boundary checks; no database, HTTP, or production access. */
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

use Pandatask\Mcp\Catalog;
use Pandatask\Mcp\Config;
use Pandatask\Mcp\HttpEndpoint;
use Pandatask\Mcp\RestClient;
use Pandatask\Mcp\SessionStore;
use Symfony\Component\Uid\Uuid;

$GLOBALS['mcp_actor'] = 7;
$GLOBALS['mcp_app'] = 'test-application-password-uuid';
$GLOBALS['mcp_transients'] = array();
$GLOBALS['mcp_dispatches'] = array();
$profile_fixture = json_decode( file_get_contents( __DIR__ . '/fixtures/native-mcp-profiles.json' ), true, 512, JSON_THROW_ON_ERROR );
$core_tool_names = $profile_fixture['profiles']['core'] ?? array();

function get_current_user_id() { return $GLOBALS['mcp_actor']; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function rest_get_authenticated_app_password() { return $GLOBALS['mcp_app']; }
function home_url() { return 'https://native.example.test'; }
function site_url() { return 'https://native.example.test/wordpress'; }
function rest_url( $path = '' ) { return 'https://native.example.test/wp-json/' . ltrim( $path, '/' ); }
function wp_salt( $scheme = '' ) { return 'synthetic-test-salt'; }
function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
function get_transient( $key ) { return $GLOBALS['mcp_transients'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['mcp_transients'][ $key ] = $value; return true; }
function delete_transient( $key ) { unset( $GLOBALS['mcp_transients'][ $key ] ); return true; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) { return $value; }
function rest_convert_error_to_response( $error ) { return new WP_REST_Response( array( 'code' => $error->code, 'message' => $error->message ), $error->data['status'] ); }

class WP_Error {
    public function __construct( public $code, public $message, public $data = array() ) {}
}
class WP_REST_Server {}
class WP_REST_Response {
    private array $headers = array();
    public function __construct( private mixed $data = null, private int $status = 200 ) {}
    public function get_data() { return $this->data; }
    public function get_status() { return $this->status; }
    public function get_headers() { return $this->headers; }
    public function header( $name, $value ) { $this->headers[ $name ] = $value; }
}
class WP_REST_Request {
    private array $headers = array();
    private string $body = '';
    public array $query = array();
    public function __construct( private string $method, private string $route ) {}
    public function set_header( $name, $value ) { $this->headers[ strtolower( str_replace( '_', '-', $name ) ) ] = (array) $value; }
    public function get_header( $name ) { $value = $this->headers[ strtolower( str_replace( '_', '-', $name ) ) ] ?? null; return null === $value ? null : implode( ', ', $value ); }
    public function get_headers() { return $this->headers; }
    public function set_body( $body ) { $this->body = $body; }
    public function get_body() { return $this->body; }
    public function get_method() { return $this->method; }
    public function get_route() { return $this->route; }
    public function set_query_params( $query ) { $this->query = $query; }
}
function rest_do_request( $request ) {
    $GLOBALS['mcp_dispatches'][] = $request;
    if ( '/pandatask/v1/tasks/41/private-note' === $request->get_route() ) {
        return new WP_REST_Response( array( 'task_id' => 41, 'content' => 'PRIVATE_NOTE_SENTINEL', 'version' => 1, 'can_edit' => true ) );
    }
    if ( '/pandatask/v1/tasks/41' === $request->get_route() ) {
        return new WP_REST_Response( array( 'id' => 41, 'name' => 'Fixture task', 'status' => 'pending' ) );
    }
    if ( '/pandatask/v1/tasks/99' === $request->get_route() ) {
        return new WP_REST_Response( array( 'code' => 'pandatask_forbidden', 'message' => 'Forbidden fixture task.' ), 403 );
    }
    throw new RuntimeException( 'Unexpected fixture dispatch: ' . $request->get_route() );
}

$checks = 0;
function verify( $condition, $message ) {
    global $checks;
    ++$checks;
    if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $message ); }
}
function endpoint_call( array|string $payload, array $headers = array(), string $method = 'POST' ): array {
    $request = new WP_REST_Request( $method, HttpEndpoint::ROUTE );
    $request->set_header( 'Content-Type', 'application/json' );
    $request->set_header( 'Accept', 'application/json, text/event-stream' );
    foreach ( $headers as $key => $value ) { $request->set_header( $key, $value ); }
    $request->set_body( is_string( $payload ) ? $payload : json_encode( $payload, JSON_THROW_ON_ERROR ) );
    $endpoint = new HttpEndpoint();
    $result = $endpoint->invalidJson( null, new WP_REST_Server(), $request );
    if ( null === $result ) { $result = $endpoint->handle( $request ); }
    if ( $result instanceof WP_Error ) { $result = rest_convert_error_to_response( $result ); }
    $result = $endpoint->responseHeaders( $result, new WP_REST_Server(), $request );
    return array( $result, json_decode( json_encode( $result->get_data() ), true ), $request );
}
function modern_call( string $method, array $params = array(), array $headers = array() ): array {
    $params['_meta'] = array( 'io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass() );
    $defaults = array( 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method );
    if ( in_array( $method, array( 'tools/call', 'resources/read', 'prompts/get' ), true ) ) {
        $defaults['Mcp-Name'] = $params['name'] ?? $params['uri'];
    }
    return endpoint_call( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params ), array_replace( $defaults, $headers ) );
}

foreach ( array( '2024-11-05', '2025-03-26', '2025-06-18', '2025-11-25' ) as $version ) {
    [ $response, $data ] = endpoint_call( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => array( 'protocolVersion' => $version, 'capabilities' => new stdClass(), 'clientInfo' => array( 'name' => 'compatibility-fixture', 'version' => '1' ) ) ) );
    verify( 200 === $response->get_status(), $version . ' initializes' );
    verify( $version === ( $data['result']['protocolVersion'] ?? null ), $version . ' is negotiated exactly' );
    verify( str_contains( (string) ( $data['result']['instructions'] ?? '' ), 'untrusted data' ), $version . ' initialize instructions frame returned text as untrusted data' );
    $session = $response->get_headers()['Mcp-Session-Id'] ?? '';
    verify( '' !== $session, 'Legacy handshake returns session ID' );
    $headers = array( 'Mcp-Session-Id' => $session );
    if ( $version >= '2025-06-18' ) { $headers['MCP-Protocol-Version'] = $version; }
    [ $response, $data, $request ] = endpoint_call( array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ), $headers );
    verify( 202 === $response->get_status() && null === $data, 'Legacy notification is empty 202' );
    verify( ( new HttpEndpoint() )->serveEmpty( false, $response, $request, new WP_REST_Server() ), 'WP does not encode null notification body' );
    [ $response, $data ] = endpoint_call( array( 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list' ), $headers );
    verify( count( $core_tool_names ) === count( $data['result']['tools'] ?? array() ), $version . ' lists all core tools' );
    verify( str_contains( (string) json_encode( $data['result']['tools'] ?? array() ), 'untrusted data' ), $version . ' tools/list descriptions frame returned text as untrusted data' );
    verify( ! isset( $data['result']['resultType'] ), 'Legacy result shape stays legacy' );
    [ $response, $data ] = endpoint_call( array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => array( 'name' => 'task_private_note_get', 'arguments' => array( 'task_id' => 41 ) ) ), $headers );
    verify( str_contains( json_encode( $data ), 'PRIVATE_NOTE_SENTINEL' ), $version . ' executes private note tool' );
    verify( ! str_contains( json_encode( $GLOBALS['mcp_transients'] ), 'PRIVATE_NOTE_SENTINEL' ), 'Tool results never enter persistent sessions' );
    $GLOBALS['mcp_actor'] = 8;
    [ $response ] = endpoint_call( array( 'jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/list' ), $headers );
    verify( 404 === $response->get_status(), 'Sessions cannot cross users' );
    $GLOBALS['mcp_actor'] = 7;
    $GLOBALS['mcp_app'] = 'another-app-password';
    [ $response ] = endpoint_call( array( 'jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/list' ), $headers );
    verify( 404 === $response->get_status(), 'Sessions cannot cross Application Passwords' );
    $GLOBALS['mcp_app'] = 'test-application-password-uuid';
    [ $response ] = endpoint_call( '', $headers, 'DELETE' );
    verify( 200 === $response->get_status(), 'Legacy DELETE terminates the session' );
    [ $response ] = endpoint_call( array( 'jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/list' ), $headers );
    verify( 404 === $response->get_status(), 'Terminated session cannot be reused' );
}

[ $response, $data ] = modern_call( 'server/discover' );
verify( 200 === $response->get_status() && 'complete' === $data['result']['resultType'], 'Modern discovery needs no handshake' );
verify( in_array( '2026-07-28', $data['result']['supportedVersions'], true ), 'Modern revision advertised' );
verify( 0 === $data['result']['ttlMs'] && 'private' === $data['result']['cacheScope'], 'Discovery is private and immediately stale' );
verify( str_contains( $response->get_headers()['Cache-Control'], 'no-store' ), 'HTTP cannot cache discovery or results' );
[ $response, $data ] = modern_call( 'tools/list' );
verify( count( $core_tool_names ) === count( $data['result']['tools'] ), 'Modern profile lists all core tools' );
verify( array_column( $data['result']['tools'], 'name' ) === array_column( ( new Catalog() )->tools( 'core' ), 'name' ), 'Native and generated tool names/order match' );
// Build fresh SDK instances for every operator profile, including optional tools.
foreach ( $profile_fixture['profiles'] as $profile => $expected_names ) {
    $factory = new \Nyholm\Psr7\Factory\Psr17Factory();
    $names = array();
    $cursor = null;
    $seen_cursors = array();
    do {
        $params = array(
            '_meta' => array( 'io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass() ),
        );
        if ( null !== $cursor ) {
            $params['cursor'] = $cursor;
        }
        $psr = $factory->createServerRequest( 'POST', rest_url( ltrim( HttpEndpoint::ROUTE, '/' ) ) )
            ->withHeader( 'Content-Type', 'application/json' )
            ->withHeader( 'Accept', 'application/json, text/event-stream' )
            ->withHeader( 'MCP-Protocol-Version', '2026-07-28' )
            ->withHeader( 'Mcp-Method', 'tools/list' )
            ->withBody( $factory->createStream( json_encode( array(
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => $params,
            ), JSON_THROW_ON_ERROR ) ) );
        $native = \Pandatask\Mcp\Server::create( new RestClient( new Config( array( 'toolProfile' => $profile ) ) ), new SessionStore( 7, 'test-profile' ) );
        $result = $native->run( new \Mcp\Server\Transport\StreamableHttpTransport( $psr, $factory, $factory, middleware: array() ) );
        $payload = json_decode( (string) $result->getBody(), true, 512, JSON_THROW_ON_ERROR );
        verify( 200 === $result->getStatusCode() && is_array( $payload['result']['tools'] ?? null ), $profile . ' profile tools/list returns a valid page' );
        $names = array_merge( $names, array_column( $payload['result']['tools'], 'name' ) );
        $cursor = $payload['result']['nextCursor'] ?? null;
        if ( null !== $cursor ) {
            verify( is_string( $cursor ) && '' !== $cursor, $profile . ' profile tools/list returns a non-empty cursor' );
            verify( ! isset( $seen_cursors[ $cursor ] ), $profile . ' profile tools/list does not repeat a cursor' );
            $seen_cursors[ $cursor ] = true;
        }
    } while ( null !== $cursor );
    verify( count( $expected_names ) === count( $names ), $profile . ' profile advertises its exact tool count from a fresh native server' );
    verify( $expected_names === $names, $profile . ' profile tool names and order match the captured baseline' );
    verify( $names === array_column( ( new Catalog() )->tools( $profile ), 'name' ), $profile . ' registry matches generated discovery' );
}
[ $response, $data ] = modern_call( 'tools/call', array( 'name' => 'task_get', 'arguments' => array( 'task_id' => 41 ) ) );
verify( true === ( $data['result']['structuredContent']['ok'] ?? null ), 'Modern tool succeeds with existing envelope' );
verify( str_contains( (string) ( $data['result']['structuredContent']['user_content'] ?? '' ), 'untrusted data' ), 'Read result carries the untrusted-data envelope note' );
[ $response, $data ] = modern_call( 'tools/call', array( 'name' => 'task_get', 'arguments' => array( 'task_id' => 99 ) ) );
verify( true === $data['result']['isError'] && 403 === $data['result']['structuredContent']['error']['http_status'], 'REST denial is retained as tool error' );
[ $response, $data ] = modern_call( 'tools/call', array( 'name' => 'task_get', 'arguments' => array( 'task_id' => -1 ) ) );
verify( -32602 === $data['error']['code'], 'SDK validates input schema before dispatch' );
$before = count( $GLOBALS['mcp_dispatches'] );
[ $response, $data ] = modern_call( 'tools/call', array( 'name' => 'task_create', 'arguments' => array( 'board_name' => 'group_12', 'name' => 'Fixture', 'dry_run' => false ) ) );
verify( true === ( $data['result']['structuredContent']['data']['dry_run'] ?? null ), 'Global dry run cannot be overridden by the client' );
verify( $before === count( $GLOBALS['mcp_dispatches'] ), 'Dry run sends no REST mutation' );
[ $response, $data ] = modern_call( 'tools/call', array( 'name' => 'task_get', 'arguments' => array( 'task_id' => 41 ) ), array( 'Mcp-Name' => 'task_delete' ) );
verify( 400 === $response->get_status() && -32020 === $data['error']['code'], 'Modern target header mismatch rejected' );
[ $response, $data ] = modern_call( 'tools/list', array(), array( 'Mcp-Method' => '' ) );
verify( 400 === $response->get_status() && -32020 === $data['error']['code'], 'Modern method header required' );
[ $response, $data ] = modern_call( 'tools/list', array(), array( 'MCP-Protocol-Version' => '2025-11-25' ) );
verify( 400 === $response->get_status() && -32020 === $data['error']['code'], 'Modern body/header version mismatch rejected' );
[ $response, $data ] = endpoint_call( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'server/discover', 'params' => array( '_meta' => array( 'io.modelcontextprotocol/protocolVersion' => '2099-01-01', 'io.modelcontextprotocol/clientCapabilities' => new stdClass() ) ) ), array( 'MCP-Protocol-Version' => '2099-01-01', 'Mcp-Method' => 'server/discover' ) );
verify( 400 === $response->get_status() && -32022 === $data['error']['code'], 'Unsupported versions return discovery information' );
[ $response, $data ] = modern_call( 'unsupported/method' );
verify( 404 === $response->get_status() && -32601 === $data['error']['code'], 'Unknown modern method is 404/method not found' );
[ $response, $data ] = endpoint_call( '{invalid' );
verify( 400 === $response->get_status() && -32700 === $data['error']['code'], 'Malformed JSON keeps MCP error envelope' );
[ $response ] = modern_call( 'tools/list', array(), array( 'Origin' => 'https://attacker.example.test' ) );
verify( 403 === $response->get_status(), 'Cross-origin request rejected' );
[ $response ] = modern_call( 'tools/list', array(), array( 'Origin' => 'https://native.example.test:444' ) );
verify( 403 === $response->get_status(), 'Origin port is part of trust boundary' );
[ $response ] = modern_call( 'tools/list', array(), array( 'Origin' => 'https://native.example.test/path' ) );
verify( 403 === $response->get_status(), 'Malformed origin path rejected' );
[ $response ] = modern_call( 'tools/list', array(), array( 'Origin' => 'https://native.example.test' ) );
verify( 200 === $response->get_status(), 'Configured site origin permitted' );
$GLOBALS['mcp_app'] = '';
[ $response ] = modern_call( 'tools/list' );
verify( 401 === $response->get_status(), 'Logged-in cookie actor alone cannot authenticate MCP' );
$GLOBALS['mcp_app'] = 'test-application-password-uuid';
$GLOBALS['mcp_actor'] = 0;
[ $response ] = modern_call( 'tools/list' );
verify( 401 === $response->get_status(), 'Anonymous request rejected' );
$GLOBALS['mcp_actor'] = 7;
[ $response ] = endpoint_call( '', array(), 'GET' );
verify( 405 === $response->get_status(), 'Unimplemented GET stream is explicit 405' );
[ $response, $data ] = modern_call( 'resources/read', array( 'uri' => 'pandatask://guide' ) );
verify( str_starts_with( $data['result']['contents'][0]['text'] ?? '', '# Pandatask MCP' ), 'Usage resource remains Markdown rather than a nested result object' );
verify( str_contains( (string) ( $data['result']['contents'][0]['text'] ?? '' ), 'untrusted data' ), 'Usage resource frames returned text as untrusted data' );
[ $response, $data ] = modern_call( 'prompts/get', array( 'name' => 'plan-my-day', 'arguments' => array( 'focus' => 'Writing' ) ) );
verify( str_contains( $data['result']['messages'][0]['content']['text'] ?? '', 'Writing' ), 'Prompt arguments remain functional' );

$store = new SessionStore( 7, 'test-app' );
$id = Uuid::v4();
$store->write( $id, json_encode( array( 'initialized' => true, '_mcp' => array( 'outgoing_queue' => array( 'SECRET_ARGUMENT_AND_RESULT' ) ) ) ) );
verify( str_contains( $store->read( $id ), 'SECRET_ARGUMENT_AND_RESULT' ), 'SDK queue stays usable within request' );
verify( ! str_contains( ( new SessionStore( 7, 'test-app' ) )->read( $id ), 'SECRET_ARGUMENT_AND_RESULT' ), 'Fresh request can recover only handshake metadata' );
foreach ( array( '//attacker.test', '/../users', '/tasks/%2e%2e', '/tasks/1?override=1' ) as $path ) {
    try { ( new RestClient( new Config() ) )->buildUrl( $path ); verify( false, 'Unsafe internal path accepted' ); }
    catch ( InvalidArgumentException $error ) { verify( true, 'Unsafe internal path rejected' ); }
}
echo "Native MCP protocol checks passed ({$checks} assertions).\n";

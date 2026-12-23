<?php
/** Focused SDK/actual V1 bridge boundary checks. No database or domain-policy acceptance. */
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

use Pandatask\Application\Settings\OAuthScopeSetting;
use Pandatask\Mcp\ConnectAdapter;
use Pandatask\Mcp\ConnectDenial;
use Pandatask\Mcp\HttpEndpoint;
use Pandatask\Mcp\OAuthOperationManifest;
use Pandatask\Mcp\SessionStore;
use Symfony\Component\Uid\Uuid;
use WpMcpConnect\Contracts\AuthorizationFailure;
use WpMcpConnect\Contracts\AuthorizationProviderV1;
use WpMcpConnect\Contracts\ResourceDefinitionV1;
use WpMcpConnect\Contracts\VerifiedRequestContextV1;
use WpMcpConnect\Infrastructure\Keys\KeyMaterial;
use WpMcpConnect\Infrastructure\MySql\Binding;
use WpMcpConnect\Infrastructure\MySql\Tables;
use WpMcpConnect\Resource\Registry;
use WpMcpConnect\WordPress\Challenge;
use WpMcpConnect\WordPress\Configuration;
use WpMcpConnect\WordPress\IdentityBridge;
use WpMcpConnect\WordPress\Metadata;
use WpMcpConnect\WordPress\OperatorSettings;
use WpMcpConnect\WordPress\Plugin;
use WpMcpConnect\WordPress\ResourceCatalog;
use WpMcpConnect\WordPress\Runtime;

$GLOBALS['actor'] = 7;
$GLOBALS['app_uuid'] = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
$GLOBALS['accounts'] = array( 7 => true, 8 => true, 9 => true );
$GLOBALS['admins'] = array( 9 => true );
$GLOBALS['site'] = 'https://native.example.test';
$GLOBALS['transients'] = $GLOBALS['dispatches'] = array();
$GLOBALS['options'] = array();
define( 'ABSPATH', dirname( __DIR__ ) );
define( 'WP_CONTENT_DIR', dirname( __DIR__ ) );
function get_current_user_id() { return $GLOBALS['actor']; }
function wp_set_current_user( $actor ) { $GLOBALS['actor'] = $actor; return new WP_User( $actor ); }
function is_user_logged_in() { return get_current_user_id() > 0; }
function rest_get_authenticated_app_password() { return $GLOBALS['app_uuid']; }
function get_user_by( $field, $actor ) { return ! empty( $GLOBALS['accounts'][ $actor ] ) ? new WP_User( $actor ) : false; }
function user_can( $actor, $cap ) { return 'manage_options' === $cap && ! empty( $GLOBALS['admins'][ $actor ] ); }
function is_multisite() { return false; }
function get_current_blog_id() { return 1; }
function rest_get_url_prefix() { return 'wp-json'; }
function home_url() { return $GLOBALS['site']; }
function site_url() { return $GLOBALS['site']; }
function rest_url( $path = '' ) { return home_url() . '/wp-json/' . ltrim( $path, '/' ); }
function wp_salt( $scheme = '' ) { return 'synthetic-test-salt'; }
function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
function get_transient( $key ) { return $GLOBALS['transients'][ $key ] ?? false; }
function get_option( $key, $default = false ) { return array_key_exists( $key, $GLOBALS['options'] ) ? $GLOBALS['options'][ $key ] : $default; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['transients'][ $key ] = $value; return true; }
function delete_transient( $key ) { unset( $GLOBALS['transients'][ $key ] ); return true; }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) { return $value; }
function rest_convert_error_to_response( $error ) { return new WP_REST_Response( array( 'code' => $error->code, 'message' => $error->message ), $error->data['status'] ); }
class WP_User { public function __construct( public int $ID ) {} }
class WP_Application_Passwords {
    public static function get_user_application_password( $actor, $uuid ) { return $uuid === $GLOBALS['app_uuid'] ? array( 'uuid' => $uuid ) : null; }
}
class WP_Error {
    public function __construct( public $code, public $message, public $data = array() ) {}
    public function get_error_message() { return $this->message; }
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return $this->data; }
}
class WP_REST_Server {}
class WP_REST_Response {
    private array $headers = array();
    public function __construct( private mixed $data = null, private int $status = 200 ) {}
    public function get_data() { return $this->data; }
    public function get_status() { return $this->status; }
    public function set_status( $status ) { $this->status = $status; }
    public function get_headers() { return $this->headers; }
    public function header( $name, $value ) { $this->headers[ $name ] = $value; }
}
class WP_REST_Request {
    private array $headers = array();
    private string $body = '';
    public array $query = array();
    public function __construct( private string $method, private string $route ) {}
    public function set_header( $name, $value ) { $this->headers[ strtolower( str_replace( '_', '-', $name ) ) ] = (array) $value; }
    public function remove_header( $name ) { unset( $this->headers[ strtolower( str_replace( '_', '-', $name ) ) ] ); }
    public function set_headers( $headers, $override = true ) { $this->headers = $override ? $headers : array_merge( $this->headers, $headers ); }
    public function get_header( $name ) { $value = $this->headers[ strtolower( str_replace( '_', '-', $name ) ) ] ?? null; return null === $value ? null : implode( ', ', $value ); }
    public function get_headers() { return $this->headers; }
    public function set_body( $body ) { $this->body = $body; }
    public function get_body() { return $this->body; }
    public function get_method() { return $this->method; }
    public function get_route() { return $this->route; }
    public function set_query_params( $query ) { $this->query = $query; }
}
function rest_do_request( $request ) {
    $GLOBALS['dispatches'][] = array( 'actor' => get_current_user_id(), 'route' => $request->get_route(),
        'headers' => $request->get_headers(), 'cookies' => $_COOKIE, 'server' => $_SERVER );
    if ( '/pandatask/v1/tasks/99' === $request->get_route() ) {
        return new WP_REST_Response( array( 'code' => 'pandatask_forbidden', 'message' => 'Native fixture policy denied.' ), 403 );
    }
    return new WP_REST_Response( array( 'id' => 41, 'name' => 'Fixture task', 'status' => 'pending' ) );
}
$checks = 0;
function verify( $condition, $message ) {
    global $checks;
    ++$checks;
    if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $message ); }
}
function request( $authorization = '' ) {
    $request = new WP_REST_Request( 'POST', HttpEndpoint::ROUTE );
    if ( '' !== $authorization ) { $request->set_header( 'Authorization', $authorization ); }
    return $request;
}
function call_modern( $endpoint, $authorization, $method, $params = array(), $headers = array() ) {
    $request = request( $authorization );
    $params['_meta'] = array( 'io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass() );
    $headers = array_replace( array( 'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method ), $headers );
    if ( 'tools/call' === $method ) { $headers['Mcp-Name'] = $params['name']; }
    foreach ( $headers as $key => $value ) { $request->set_header( $key, $value ); }
    $request->set_body( json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params ), JSON_THROW_ON_ERROR ) );
    $response = $endpoint->handle( $request );
    return array( $response, json_decode( json_encode( $response->get_data() ), true ) );
}

// First prove optional loading and native fallback before any companion autoloader exists.
$adapter = new ConnectAdapter();
verify( true === $adapter->run( request(), static fn() => true ), 'native AP works without Connect' );
try { $adapter->run( request( 'Bearer absent' ), static fn() => true ); verify( false, 'absent Bearer denied' ); }
catch ( ConnectDenial $error ) { verify( 401 === $error->status, 'absent Bearer never acquires AP authority' ); }
list( $response, $data ) = call_modern( new HttpEndpoint(), '', 'tools/list' );
verify( 38 === count( $data['result']['tools'] ), 'native core catalog remains 38' );
verify( ! isset( $data['result']['tools'][0]['securitySchemes'] ), 'absent companion does not advertise OAuth' );

// The V1 bridge checks need an unpacked companion checkout named by
// PANDATASK_MCP_CONNECT_ROOT. Unconfigured, this file says so on its own
// SKIP line (assertable in CI output) after the optional-loading checks
// that did run, and exits 0 for this suite only. Configured but missing
// is a failure, never a pass (T05-01).
$companion = getenv( 'PANDATASK_MCP_CONNECT_ROOT' );
if ( ! is_string( $companion ) || '' === $companion ) {
    echo "SKIP native-mcp-connect V1 bridge checks: no companion root configured (set PANDATASK_MCP_CONNECT_ROOT); $checks optional-loading checks ran.\n";
    exit( 0 );
}
if ( ! is_file( $companion . '/src/Contracts/AuthenticatedContextV1.php' ) ) {
    fwrite( STDERR, "FAIL native-mcp-connect: PANDATASK_MCP_CONNECT_ROOT does not name an unpacked companion checkout (missing src/Contracts/AuthenticatedContextV1.php).\n" );
    exit( 1 );
}
spl_autoload_register( static function ( $class ) use ( $companion ) {
    if ( str_starts_with( $class, 'WpMcpConnect\\' ) ) {
        $file = $companion . '/src/' . str_replace( '\\', '/', substr( $class, strlen( 'WpMcpConnect\\' ) ) ) . '.php';
        if ( is_file( $file ) ) { require_once $file; }
    }
} );
/** Synthetic verifier only; registration, bridge, registry and SDK classes are the actual V1 source. */
final class FixtureProvider implements AuthorizationProviderV1 {
    public int $verified = 0;
    public array $tokens = array();
    public function id(): string { return 'local'; }
    public function issuer(): string { return home_url() . '/mcp-connect'; }
    public function verifyAccessToken( string $token, ResourceDefinitionV1 $resource ): VerifiedRequestContextV1 {
        ++$this->verified;
        return $this->tokens[ $token ] ?? throw new AuthorizationFailure( 'invalid_credentials', 401 );
    }
    public function revokeGrant( string $grantId, int $actorId ): void {}
}
function set_private( $object, $property, $value ) { (new ReflectionProperty( $object, $property ))->setValue( $object, $value ); }
function context( $scopes, $actor = 7, $client = 'fixture-client', $grant = 'fixture-grant' ) {
    return new VerifiedRequestContextV1( 'local', home_url() . '/mcp-connect', 'fixture-subject-' . $actor, $actor,
        str_repeat( 'a', 48 ), 1, $client, home_url() . '/wp-json' . HttpEndpoint::ROUTE, $grant, 1, $scopes );
}
function composition() {
    $configuration = new Configuration( new Binding( str_repeat( 'a', 48 ), 1, home_url() . '/mcp-connect' ),
        home_url(), sys_get_temp_dir() . '/pandatask-connect-test-keys', array( dirname( __DIR__ ) ) );
    $settings = new OperatorSettings( $configuration, new Tables( 'fixture_' ), static fn() => throw new RuntimeException( 'No database in this focused fixture' ) );
    $plugin = (new ReflectionClass( Plugin::class ))->newInstanceWithoutConstructor();
    set_private( $plugin, 'settings', $settings );
    (new ReflectionProperty( Plugin::class, 'instance' ))->setValue( null, $plugin );
    $adapter = new ConnectAdapter();
    $catalog = new ResourceCatalog( $configuration );
    $adapter->register_resource( $catalog );
    $resources = $catalog->close();
    $registry = new Registry( str_repeat( 'a', 48 ), 1 );
    $provider = new FixtureProvider();
    $registry->registerProvider( $provider );
    $registry->registerResource( $resources[0] );
    $bridge = new IdentityBridge( $configuration, $registry, static fn( $actor ) => false !== get_user_by( 'id', $actor ) );
    // Runtime construction normally opens provisioned PDO/MySQL. Inject its actual typed owners for this unit-only boundary test.
    $runtime = (new ReflectionClass( Runtime::class ))->newInstanceWithoutConstructor();
    foreach ( array( 'settings' => $settings, 'registry' => $registry, 'bridge' => $bridge ) as $key => $value ) { set_private( $runtime, $key, $value ); }
    set_private( $plugin, 'runtime', $runtime );
    set_private( $plugin, 'initialized', true );
    return array( $adapter, $provider, $resources[0], $plugin );
}
foreach ( array( '', '/cms' ) as $prefix ) {
    $GLOBALS['site'] = 'https://native.example.test' . $prefix;
    list( $adapter, $provider, $resource, $plugin ) = composition();
    $manifest = new OAuthOperationManifest();
    verify( home_url() . '/wp-json' . HttpEndpoint::ROUTE === $resource->uri, 'canonical root/subdirectory resource binding' );
    verify( 111 === count( $resource->operations ) && 10 === count( $resource->scopes ), 'all operations and scopes registered' );
    verify(
        $manifest->initial_scopes() === array( 'pandatask.read', 'pandatask.write' )
        && $resource->initialScopes === $manifest->initial_scopes()
        && $manifest->scopes() !== $manifest->initial_scopes(),
        'narrow initial scopes advertised and registered'
    );
    verify( 9 === count( $resource->eligibleScopes( 7 ) ) && 10 === count( $resource->eligibleScopes( 9 ) ), 'ordinary accounts admitted; admin scope explicit' );
    $operational_scopes = array_values( array_diff( $manifest->scopes(), array( 'pandatask.admin' ) ) );
    verify(
        $resource->consentScopes( 7, $manifest->initial_scopes() ) === $manifest->initial_scopes(),
        'default consent grants only read and write to a member'
    );
    verify(
        $resource->consentScopes( 9, $manifest->initial_scopes() ) === $manifest->initial_scopes(),
        'default consent grants only read and write to an administrator'
    );
    verify(
        $resource->consentScopes( 7, $manifest->scopes() ) === $operational_scopes,
        'explicit full request filters to nine scopes for member'
    );
    verify(
        $resource->consentScopes( 8, $manifest->scopes() ) === $operational_scopes,
        'explicit full request filters to nine scopes for editor'
    );
    verify(
        $resource->consentScopes( 9, $manifest->scopes() ) === $manifest->scopes(),
        'explicit full request retains ten scopes for administrator'
    );
    verify( ! $resource->admits( 33 ), 'nonexistent account not admitted' );
    foreach ( $manifest->operations() as $name => $definition ) {
        $operation = $resource->operations[ $name ];
        verify( $operation->baseScopes === $definition['base_scopes'] && $operation->profiles === $definition['profiles'], 'exact operation profile/base: ' . $name );
    }
    $provider->tokens['read'] = context( array( 'pandatask.read' ) );
    $provider->tokens['write'] = context( array( 'pandatask.read', 'pandatask.write' ) );
    $provider->tokens['all'] = context( $manifest->scopes() );
    $provider->tokens['admin'] = context( $manifest->scopes(), 9 );
    $endpoint = new HttpEndpoint( $adapter );
    list( $response, $data ) = call_modern( $endpoint, 'Bearer read', 'tools/list' );
    verify( 200 === $response->get_status() && 38 === count( $data['result']['tools'] ), 'OAuth core discovery session-free' );
    foreach ( $data['result']['tools'] as $tool ) {
        verify( $tool['securitySchemes'] === $tool['_meta']['securitySchemes'] && 'oauth2' === $tool['securitySchemes'][0]['type'], 'top-level and meta OAuth mirror' );
        verify( $tool['securitySchemes'][0]['scopes'] === $manifest->definition( $tool['name'] )['base_scopes'], 'only base scopes advertised' );
    }
    $GLOBALS['actor'] = 8;
    $_COOKIE = array( 'test' => 'synthetic-cookie' );
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer read';
    $_SERVER['PHP_AUTH_USER'] = 'synthetic-user';
    $_SERVER['PHP_AUTH_PW'] = 'synthetic-password';
    $before = $_SERVER;
    list( $response, $data ) = call_modern( $endpoint, 'Bearer read', 'tools/call', array( 'name' => 'task_get', 'arguments' => array( 'task_id' => 41 ) ) );
    $dispatch = end( $GLOBALS['dispatches'] );
    verify( 200 === $response->get_status() && true === $data['result']['structuredContent']['ok'], 'allowed native read' );
    verify( 7 === $dispatch['actor'] && array() === $dispatch['cookies'] && ! isset( $dispatch['server']['HTTP_AUTHORIZATION'], $dispatch['server']['PHP_AUTH_PW'] ), 'actual bridge strips ambient native credentials' );
    verify( 8 === get_current_user_id() && $before === $_SERVER && array( 'test' => 'synthetic-cookie' ) === $_COOKIE, 'actual bridge restores prior identity and credentials' );
    verify( ! $adapter->is_active(), 'boundary context restored after success' );
    list( $response, $data ) = call_modern( $endpoint, 'Bearer read', 'tools/call', array( 'name' => 'task_get', 'arguments' => array( 'task_id' => 99 ) ) );
    verify( 200 === $response->get_status() && 'Native fixture policy denied.' === $data['result']['structuredContent']['error']['message'], 'domain denial preserves native tool representation' );
    $before_dispatches = count( $GLOBALS['dispatches'] );
    list( $response, $data ) = call_modern( $endpoint, 'Bearer read', 'tools/call', array( 'name' => 'task_update', 'arguments' => array( 'task_id' => 41, 'assigned_persons' => array(), 'dry_run' => true, 'idempotency_key' => 'fixture-key' ) ) );
    $challenge = $response->get_headers()['WWW-Authenticate'] ?? '';
    verify( 403 === $response->get_status() && true === $data['result']['isError'], 'SDK-caught scope denial retains HTTP 403' );
    verify( str_contains( $challenge, 'scope="pandatask.read pandatask.sharing.write pandatask.write"' ), 'one complete required-scope challenge' );
    verify( str_contains( $challenge, '/.well-known/oauth-protected-resource' . $prefix . '/wp-json' . HttpEndpoint::ROUTE ) && str_contains( $challenge, 'error_description=' ), 'canonical metadata and fixed ChatGPT signal' );
    verify( array( $challenge ) === $data['result']['_meta']['mcp/www_authenticate'], 'tool challenge mirror survives SDK serialization' );
    verify( count( $GLOBALS['dispatches'] ) === $before_dispatches, 'scope check precedes dry-run and replay handler work' );
    list( $response, $data ) = call_modern( $endpoint, 'Bearer read', 'tools/call', array( 'name' => 'task_get', 'arguments' => array( 'task_id' => 41 ) ) );
    verify( 200 === $response->get_status() && ! isset( $response->get_headers()['WWW-Authenticate'] ), 'denial never leaks into the next request' );
    verify( $provider->verified >= 10, 'permission and operation independently verify every request' );
    try { $adapter->run( request( 'Bearer write' ), fn() => $adapter->admit( 'unknown', array(), 'core' ) ); verify( false, 'unknown operation' ); }
    catch ( ConnectDenial $error ) { verify( 403 === $error->status, 'unknown operation fails closed' ); }
    try { $adapter->run( request( 'Bearer write' ), fn() => $adapter->admit( 'task_get', array( 'task_id' => 41 ), 'unknown' ) ); verify( false, 'unknown profile' ); }
    catch ( ConnectDenial $error ) { verify( 403 === $error->status, 'unknown profile fails closed' ); }
    try { $adapter->run( request( 'Bearer all' ), fn() => $adapter->admit( 'note_capture', array( 'scope' => 'unknown' ), 'core' ) ); verify( false, 'unknown selector' ); }
    catch ( ConnectDenial $error ) { verify( 403 === $error->status, 'unknown selector fails closed' ); }
    $regular_names = $adapter->run( request( 'Bearer all' ), fn() => $adapter->discover( 'admin' ) );
    verify( 107 === count( $regular_names ) && ! in_array( 'batch_execute', $regular_names, true ), 'ordinary OAuth discovery hides installation-admin base operations' );
    verify( 111 === count( $adapter->run( request( 'Bearer admin' ), fn() => $adapter->discover( 'admin' ) ) ), 'current site administrator discovers 111' );
    $GLOBALS['admins'][9] = false;
    try { $adapter->run( request( 'Bearer admin' ), fn() => $adapter->admit( 'batch_execute', array( 'actions' => array( array( 'action' => 'delete_task', 'data' => array( 'id' => 41 ) ) ) ), 'admin' ) ); verify( false, 'current admin loss' ); }
    catch ( ConnectDenial $error ) { verify( 403 === $error->status, 'current admin capability loss overrides prior scope' ); }
    $GLOBALS['admins'][9] = true;
    $GLOBALS['accounts'][7] = false;
    try { $adapter->run( request( 'Bearer read' ), static fn() => true ); verify( false, 'current account loss' ); }
    catch ( ConnectDenial $error ) { verify( 403 === $error->status, 'current account loss rechecked' ); }
    $GLOBALS['accounts'][7] = true;
    try { $adapter->run( request( 'Bearer invalid' ), static fn() => true ); verify( false, 'invalid Bearer' ); }
    catch ( ConnectDenial $error ) { verify( 401 === $error->status && str_contains( $error->challenge, 'invalid_token' ), 'invalid Bearer does not inherit native AP/cookie actor' ); }
    // Stable verified binding is independent of token bytes and scopes; principal/client/grant boundaries remain separate.
    $first = $adapter->run( request( 'Bearer read' ), fn() => $adapter->session_credential() );
    $provider->tokens['refreshed'] = context( array( 'pandatask.read', 'pandatask.write' ) );
    $refreshed = $adapter->run( request( 'Bearer refreshed' ), fn() => $adapter->session_credential() );
    verify( $first === $refreshed && 'bearer' === $first[1], 'refresh keeps stable verified grant binding' );
    $id = Uuid::v4();
    (new SessionStore( 7, $first[0], $first[1] ))->write( $id, json_encode( array( 'initialized' => true, 'queued_result' => 'PRIVATE_SENTINEL' ) ) );
    verify( (new SessionStore( 7, $refreshed[0], $refreshed[1] ))->exists( $id ), 'refreshed credential retains legacy handshake' );
    verify( ! (new SessionStore( 7, $first[0] ))->exists( $id ), 'native credential namespace cannot reuse Bearer handshake' );
    foreach ( array( context( array(), 8 ), context( array(), 7, 'other-client' ), context( array(), 7, 'fixture-client', 'other-grant' ) ) as $other ) {
        verify( ! (new SessionStore( $other->actorId(), $other->sessionBinding(), 'bearer' ))->exists( $id ), 'actor/client/grant cannot reuse Bearer handshake' );
    }
    verify( ! str_contains( json_encode( $GLOBALS['transients'] ), 'PRIVATE_SENTINEL' ), 'persistent sessions store metadata only' );
    $GLOBALS['actor'] = 7;
    $GLOBALS['wp_rest_application_password_status'] = new WP_User( 7 );
    $_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode( 'fixture:synthetic-password' );
    $basic_request = request( $_SERVER['HTTP_AUTHORIZATION'] );
    $basic = $adapter->run( $basic_request, fn() => $adapter->session_credential() );
    verify( array( $GLOBALS['app_uuid'], 'application_password' ) === $basic, 'Connect retains original native AP UUID binding' );
    verify( null === $adapter->run( $basic_request, fn() => $adapter->discover( 'admin' ) ), 'Basic preserves native catalog eligibility' );
    set_private( $plugin, 'unavailable', true );
    verify( true === $adapter->run( $basic_request, static fn() => true ), 'provider outage retains actual native AP path' );
    try { $adapter->run( request( 'Bearer read' ), static fn() => true ); verify( false, 'unavailable Bearer' ); }
    catch ( ConnectDenial $error ) { verify( 503 === $error->status, 'unavailable Bearer fails closed without native rescue' ); }
}
// The initial scope setting drives the registered resource, the 401 challenge and protected-resource metadata.
foreach ( array( '', '/cms' ) as $prefix ) {
    $GLOBALS['site'] = 'https://native.example.test' . $prefix;
    $manifest        = new OAuthOperationManifest();
    foreach ( array(
        OAuthScopeSetting::READ_WRITE => $manifest->initial_scopes(),
        OAuthScopeSetting::ALL        => $manifest->scopes(),
    ) as $setting => $expected_scopes ) {
        $GLOBALS['options'][ OAuthScopeSetting::OPTION ] = $setting;
        list( $setting_adapter, $setting_provider, $setting_resource, $setting_plugin ) = composition();
        verify( $setting_resource->initialScopes === $expected_scopes, 'registered resource initial scopes follow ' . $setting );
        $configuration = $setting_plugin->settings()->configuration;
        $header        = Challenge::forFailure( $configuration, $setting_resource, new AuthorizationFailure( 'credentials_required', 401 ) );
        verify(
            is_string( $header ) && str_contains( $header, ', scope="' . implode( ' ', $expected_scopes ) . '"' ),
            '401 challenge scope follows ' . $setting
        );
        $metadata = new Metadata(
            $configuration,
            array( $setting_resource ),
            ( new ReflectionClass( KeyMaterial::class ) )->newInstanceWithoutConstructor()
        );
        verify( $metadata->resourceDocument( 'pandatask' )['scopes_supported'] === $expected_scopes, 'protected-resource scopes_supported follows ' . $setting );
    }
}
unset( $GLOBALS['options'][ OAuthScopeSetting::OPTION ] );
echo "Native MCP Connect: $checks focused checks passed (actual V1 registration/registry/bridge, synthetic verifier and WP; no database/HTTP/domain qualification).\n";

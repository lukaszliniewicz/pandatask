<?php

namespace Pandatask\Mcp;

use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;

/** WordPress authentication and HTTP adaptation; the SDK owns MCP wire behavior. */
final class HttpEndpoint {
    public const ROUTE = '/pandatask-mcp/v1/mcp';
	public const MAX_BODY_BYTES = 8388608;

	/**
	 * Optional identity integration.
	 *
	 * @var ConnectAdapter
	 */
	private ConnectAdapter $adapter;

	/**
	 * Initialize the optional identity boundary.
	 *
	 * @param ?ConnectAdapter $adapter Optional integration instance.
	 */
	public function __construct( ?ConnectAdapter $adapter = null ) {
		$this->adapter = $adapter ?? new ConnectAdapter();
	}

    public function register(): void {
		$this->adapter->register();
        add_action( 'rest_api_init', array( $this, 'registerRoutes' ), 20 );
        add_filter( 'rest_pre_dispatch', array( $this, 'invalidJson' ), 10, 3 );
        add_filter( 'rest_post_dispatch', array( $this, 'responseHeaders' ), PHP_INT_MAX, 3 );
        add_filter( 'rest_pre_serve_request', array( $this, 'serveEmpty' ), 20, 4 );
    }

    public function registerRoutes(): void {
        register_rest_route(
            'pandatask-mcp/v1',
            '/mcp',
            array(
                'methods'             => array( 'POST', 'GET', 'DELETE' ),
                'callback'            => array( $this, 'handle' ),
                'permission_callback' => array( $this, 'checkPermission' ),
            )
        );
    }

    public function checkPermission( \WP_REST_Request $request ): mixed {
        $origin = $request->get_header( 'origin' );
        if ( null !== $origin && '' !== $origin ) {
            $normalized = self::normalizeOrigin( $origin );
            if ( null === $normalized || ! in_array( $normalized, self::allowedOrigins(), true ) ) {
                return new \WP_Error( 'pandatask_mcp_origin', 'The request Origin is not allowed.', array( 'status' => 403 ) );
            }
        }
		try {
			return $this->adapter->run( $request, static fn(): bool => true );
		} catch ( ConnectDenial $denial ) {
			return $this->adapter->permission_error( $denial );
        }
    }

    public static function applicationPasswordUuid(): string {
        return function_exists( 'rest_get_authenticated_app_password' ) ? (string) rest_get_authenticated_app_password() : '';
    }

    public function invalidJson( mixed $result, \WP_REST_Server $server, \WP_REST_Request $request ): mixed {
        if ( null !== $result || self::ROUTE !== $request->get_route() || 'POST' !== $request->get_method() ) {
            return $result;
        }
        // WP would otherwise replace JSON-RPC parse errors with a REST error envelope.
        if ( strlen( $request->get_body() ) > self::MAX_BODY_BYTES ) {
			$error = self::rpcError( -32600, 'Request body exceeds 8388608 bytes.', 413 );
        } else {
            json_decode( $request->get_body() );
            if ( JSON_ERROR_NONE === json_last_error() ) {
                return $result;
            }
            $error = self::rpcError( -32700, 'Parse error.', 400 );
        }
        $permission = $this->checkPermission( $request );
        return true === $permission ? $error : $permission;
    }

    public function handle( \WP_REST_Request $request ): \WP_REST_Response {
        // Defense in depth for direct invocation and synthetic integration checks.
        $permission = $this->checkPermission( $request );
        if ( true !== $permission ) {
			return $this->adapter->response( $request, rest_convert_error_to_response( $permission ) );
        }
		try {
			$response = $this->adapter->run( $request, fn(): \WP_REST_Response => $this->handle_authenticated( $request ) );
		} catch ( ConnectDenial $denial ) {
			$response = rest_convert_error_to_response( $this->adapter->permission_error( $denial ) );
		}
		return $this->adapter->response( $request, $response );
	}

	/**
	 * Adapt the SDK inside the active authenticated boundary.
	 *
	 * @param \WP_REST_Request $request Authenticated request.
	 * @return \WP_REST_Response SDK wire response.
	 */
	private function handle_authenticated( \WP_REST_Request $request ): \WP_REST_Response {
        if ( 'POST' === $request->get_method() ) {
            $contentType = strtolower( trim( explode( ';', (string) $request->get_header( 'content-type' ) )[0] ) );
            if ( 'application/json' !== $contentType ) {
                return self::rpcError( -32600, 'Content-Type must be application/json.', 415 );
            }
            if ( strlen( $request->get_body() ) > self::MAX_BODY_BYTES ) {
				return self::rpcError( -32600, 'Request body exceeds 8388608 bytes.', 413 );
            }
        }
        $autoload = dirname( __DIR__, 2 ) . '/vendor/autoload.php';
        if ( ! is_readable( $autoload ) ) {
            return self::rpcError( -32603, 'Native MCP dependencies are unavailable. Install the complete plugin package.', 503 );
        }
        require_once $autoload;

        try {
            $config  = new Config();
            $factory = new Psr17Factory();
            $psr     = $factory->createServerRequest( $request->get_method(), rest_url( ltrim( self::ROUTE, '/' ) ) );
            foreach ( $request->get_headers() as $name => $values ) {
                $name = str_replace( '_', '-', $name );
                // Authentication already ran in WordPress; never give credentials to the SDK.
                if ( in_array( strtolower( $name ), array( 'authorization', 'cookie', 'x-wp-nonce' ), true ) ) {
                    continue;
                }
                $psr = $psr->withHeader( $name, $values );
            }
			$psr     = $psr->withBody( $factory->createStream( $request->get_body() ) );
			$origins = self::allowedOrigins();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Preserve the native parser for already-normalized site-owned origins.
			$hosts      = array_values( array_unique( array_filter( array_map( static fn( $url ) => parse_url( $url, PHP_URL_HOST ), $origins ) ) ) );
			$credential = $this->adapter->session_credential();
			$server     = Server::create( new RestClient( $config, $this->adapter ), new SessionStore( get_current_user_id(), $credential[0], $credential[1] ), $this->adapter );
			$result     = $server->run(
                new StreamableHttpTransport(
                    $psr,
                    $factory,
                    $factory,
                    middleware: array(
                        new CorsMiddleware( allowedOrigins: $origins, allowedHeaders: array( 'Accept', 'Authorization', 'Content-Type', 'Mcp-Session-Id', 'MCP-Protocol-Version', 'Mcp-Method', 'Mcp-Name' ) ),
                        new DnsRebindingProtectionMiddleware( $hosts, $origins, responseFactory: $factory, streamFactory: $factory ),
                    ),
                    maxBodyBytes: self::MAX_BODY_BYTES
                )
            );
			$body       = (string) $result->getBody();
			$data       = '' === $body ? null : json_decode( $body, false, 512, JSON_THROW_ON_ERROR );
			$response   = new \WP_REST_Response( $data, $result->getStatusCode() );
            foreach ( $result->getHeaders() as $name => $values ) {
                if ( 'content-length' !== strtolower( $name ) ) {
                    $response->header( $name, implode( ', ', $values ) );
                }
            }
            return $response;
        } catch ( \Throwable $error ) {
            error_log( 'Pandatask native MCP transport failed (' . get_class( $error ) . ')' );
            return self::rpcError( -32603, 'Internal MCP server error.', 500 );
        }
    }

    public function responseHeaders( mixed $response, \WP_REST_Server $server, \WP_REST_Request $request ): mixed {
        if ( self::ROUTE !== $request->get_route() ) {
            return $response;
        }
        $response = rest_ensure_response( $response );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        $response->header( 'Pragma', 'no-cache' );
        $response->header( 'Vary', 'Authorization, Origin, Mcp-Session-Id' );
        $response->header( 'X-Content-Type-Options', 'nosniff' );
        if ( 405 === $response->get_status() ) {
            $response->header( 'Allow', 'POST, DELETE' );
        }
		return $this->adapter->response( $request, $response );
    }

    public function serveEmpty( bool $served, \WP_REST_Response $result, \WP_REST_Request $request, \WP_REST_Server $server ): bool {
        return $served || ( self::ROUTE === $request->get_route() && null === $result->get_data() && in_array( $result->get_status(), array( 200, 202, 204 ), true ) );
    }

    public static function allowedOrigins(): array {
        $origins = array();
        foreach ( array( home_url(), site_url() ) as $url ) {
            $parts = parse_url( $url );
            if ( isset( $parts['scheme'], $parts['host'] ) ) {
                $origin = self::normalizeOrigin( $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) );
                if ( null !== $origin ) {
                    $origins[] = $origin;
                }
            }
        }
        return array_values( array_unique( $origins ) );
    }

    private static function normalizeOrigin( string $value ): ?string {
        $parts = parse_url( $value );
        if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] )
            || isset( $parts['user'], $parts['pass'] ) || isset( $parts['user'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] )
            || isset( $parts['path'] ) || preg_match( '/[\s,]/', $value ) ) {
            return null;
        }
        $scheme = strtolower( $parts['scheme'] );
        if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
            return null;
        }
        $port = $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 );
        return $scheme . '://' . strtolower( $parts['host'] ) . ( ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port ) ? '' : ':' . $port );
    }

    private static function rpcError( int $code, string $message, int $status ): \WP_REST_Response {
        return new \WP_REST_Response( array( 'jsonrpc' => '2.0', 'id' => null, 'error' => array( 'code' => $code, 'message' => $message ) ), $status );
    }
}

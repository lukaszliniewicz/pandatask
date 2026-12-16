<?php

namespace Pandatask\Mcp;

/** Dispatch only Pandatask REST requests under the authenticated WP actor. */
class RestClient {
    public Config $config;
    private int $actor;
	/**
	 * Optional active identity boundary.
	 *
	 * @var ?ConnectAdapter
	 */
	private ?ConnectAdapter $adapter;

	/**
	 * Bind dispatch to the current native actor.
	 *
	 * @param Config          $config Native configuration.
	 * @param ?ConnectAdapter $adapter Optional identity boundary.
	 */
	public function __construct( Config $config, ?ConnectAdapter $adapter = null ) {
		$this->config  = $config;
		$this->actor   = get_current_user_id();
		$this->adapter = $adapter;
    }

    public function isDryRun( bool $requested = false ): bool {
        return $this->config->defaultDryRun || $requested;
    }

    public function buildUrl( string $path, array $query = array() ): string {
        $this->assertPath( $path );
        $parts = array();
        foreach ( $query as $name => $value ) {
            if ( null === $value || '' === $value ) {
                continue;
            }
            foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
                $key     = $name . ( is_array( $value ) ? '[]' : '' );
                $encoded = is_bool( $item ) ? ( $item ? 'true' : 'false' ) : (string) $item;
                $parts[] = urlencode( $key ) . '=' . urlencode( $encoded );
            }
        }
        return $this->config->apiBaseUrl . $path . ( $parts ? '?' . implode( '&', $parts ) : '' );
    }

    public function preview( array $options ): array {
        $operation = array(
            'method' => $options['method'] ?? 'POST',
            'url'    => $this->buildUrl( $options['path'], $options['query'] ?? array() ),
        );
        if ( array_key_exists( 'body', $options ) ) {
            $operation['body'] = $options['body'];
        }
        if ( isset( $options['idempotencyKey'] ) ) {
			if ( preg_match( '#^/notes(?:/|$)#', $options['path'] ) ) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Constant diagnostic serialized as JSON, never rendered as HTML.
				throw new \InvalidArgumentException( 'Notes use durable capture IDs and version checks, not idempotency headers.' );
            }
            $operation['idempotency_key'] = $options['idempotencyKey'];
        }
        return array( 'dry_run' => true, 'validation_scope' => 'local_schema', 'would_execute' => $operation );
    }

    public function mutate( array $options, bool $requestedDryRun = false ): mixed {
        return $this->isDryRun( $requestedDryRun ) ? $this->preview( $options ) : $this->request( $options );
    }

    public function request( array $options ): mixed {
        $path = $options['path'];
        $this->assertPath( $path );
        if ( $this->actor <= 0 || get_current_user_id() !== $this->actor ) {
            throw new ApiException( 'The authenticated actor changed during the request.', 403, 'pandatask_mcp_actor_changed' );
        }
        $method = strtoupper( $options['method'] ?? 'GET' );
        if ( ! in_array( $method, array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
            throw new \InvalidArgumentException( 'Unsupported internal REST method.' );
        }
        $request = new \WP_REST_Request( $method, '/pandatask/v1' . $path );
        $query   = array_filter( $options['query'] ?? array(), static fn( $value ) => null !== $value && '' !== $value );
		// Preserve the HTTP query representation used by external REST clients.
        foreach ( $query as &$value ) {
            if ( is_bool( $value ) ) {
                $value = $value ? 'true' : 'false';
            }
        }
        unset( $value );
        $request->set_query_params( $query );
        if ( array_key_exists( 'body', $options ) ) {
            $request->set_header( 'Content-Type', 'application/json' );
            $request->set_body( wp_json_encode( $options['body'], JSON_THROW_ON_ERROR ) );
        }
        if ( isset( $options['idempotencyKey'] ) ) {
			if ( preg_match( '#^/notes(?:/|$)#', $path ) ) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Constant diagnostic serialized as JSON, never rendered as HTML.
				throw new \InvalidArgumentException( 'Notes use durable capture IDs and version checks, not idempotency headers.' );
            }
            // Private notes rely on compare-and-set revisions, never replay storage.
            if ( preg_match( '#^/tasks/\d+/private-note$#', $path ) ) {
                throw new \InvalidArgumentException( 'Working notes do not accept idempotency keys.' );
            }
            $request->set_header( 'Idempotency-Key', $options['idempotencyKey'] );
        }
		$response = null !== $this->adapter && $this->adapter->is_active()
			? $this->adapter->dispatch_native( $request ) : rest_do_request( $request );
		if ( is_wp_error( $response ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Existing native REST errors are serialized as JSON, never rendered as HTML.
			throw new ApiException( $response->get_error_message(), (int) ( $response->get_error_data()['status'] ?? 500 ), $response->get_error_code(), $response->get_error_data() );
		}
        $encoded = wp_json_encode( $response->get_data(), JSON_THROW_ON_ERROR );
        if ( strlen( $encoded ) > 10 * 1024 * 1024 ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON tool errors; this integer is never rendered as HTML.
            throw new ApiException( 'Pandatask response exceeded the 10485760-byte safety limit.', $response->get_status(), 'pandatask_response_too_large' );
        }
        $data = json_decode( $encoded, true, 512, JSON_THROW_ON_ERROR );
        if ( $response->get_status() >= 400 ) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- REST error data is serialized as JSON by ToolResult, never printed as HTML.
            throw new ApiException(
                is_array( $data ) && isset( $data['message'] ) ? $data['message'] : 'Pandatask REST request failed.',
                $response->get_status(),
                is_array( $data ) && isset( $data['code'] ) ? $data['code'] : 'http_' . $response->get_status(),
                $data
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
        return $data;
    }

    private function assertPath( string $path ): void {
		if ( ! preg_match( '~^/(?:boards|users|tasks|projects|categories|comments|work|work-entries|groups|meta|batch|notes)(?:/[^?#\\\\]*)?$~D', $path )
            || preg_match( '#(?:^|/)(?:\.|\.\.)(?:/|$)|%2e|%2f|%5c#i', $path ) ) {
            throw new \InvalidArgumentException( 'Invalid internal Pandatask REST path.' );
		}
	}
}

<?php

namespace Pandatask\Mcp;

use Mcp\Server\Session\SessionStoreInterface;
use Symfony\Component\Uid\Uuid;

/** Persist handshake metadata only; SDK queues never leave this PHP request. */
final class SessionStore implements SessionStoreInterface {
    private array $local = array();
    private string $scope;
    private const TTL = 1800;
    private const KEYS = array( 'initialized', 'client_info', 'client_capabilities', 'protocol_version', 'log_level' );

	// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the public constructor's existing named arguments.
	/**
	 * Bind protocol metadata to an authenticated credential.
	 *
	 * @param int    $userId Native actor; existing named argument retained.
	 * @param string $applicationPasswordUuid Native UUID or verified Bearer binding.
	 * @param string $credential_namespace Credential type boundary.
	 * @throws \InvalidArgumentException For an invalid credential binding.
	 */
	public function __construct( int $userId, string $applicationPasswordUuid, string $credential_namespace = 'application_password' ) {
		if ( $userId < 1 || '' === $applicationPasswordUuid || ! in_array( $credential_namespace, array( 'application_password', 'bearer' ), true ) ) {
			throw new \InvalidArgumentException( 'MCP sessions require an authenticated credential binding.' );
        }
		$this->scope = $userId . ':' . ( 'application_password' === $credential_namespace ? '' : $credential_namespace . ':' ) . $applicationPasswordUuid;
    }

	// phpcs:enable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase

    public function exists( Uuid $id ): bool {
        return false !== $this->read( $id );
    }

    public function read( Uuid $id ): string|false {
        $key = $this->key( $id );
        if ( array_key_exists( $key, $this->local ) ) {
            return $this->local[ $key ];
        }
        $value = get_transient( $key );
        return $this->local[ $key ] = is_string( $value ) ? $value : false;
    }

    public function write( Uuid $id, string $data ): bool {
        $key                 = $this->key( $id );
        $this->local[ $key ]  = $data;
        $decoded             = json_decode( $data, true, 512, JSON_THROW_ON_ERROR );
        $metadata            = array_intersect_key( $decoded, array_flip( self::KEYS ) );
        $encoded             = wp_json_encode( $metadata, JSON_THROW_ON_ERROR );
        if ( strlen( $encoded ) > 32768 ) {
            throw new \InvalidArgumentException( 'MCP client handshake metadata exceeds 32768 bytes.' );
        }
        // set_transient also returns false when an unchanged value was already stored.
        set_transient( $key, $encoded, self::TTL );
        return true;
    }

    public function destroy( Uuid $id ): bool {
        $key                 = $this->key( $id );
        $this->local[ $key ]  = false;
        delete_transient( $key );
        return true;
    }

    public function gc(): array {
        // WordPress expires the bounded metadata through its transient lifecycle.
        return array();
    }

    private function key( Uuid $id ): string {
        return 'pandatask_mcp_' . hash_hmac( 'sha256', $this->scope . ':' . $id->toRfc4122(), wp_salt( 'auth' ) );
    }
}

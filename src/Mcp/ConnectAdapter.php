<?php
/**
 * Optional WordPress MCP Connect boundary for the native endpoint.
 *
 * @package Pandatask
 */

namespace Pandatask\Mcp;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe denial data is serialized to JSON and canonical HTTP headers, never rendered as HTML.

use Pandatask\Application\Settings\OAuthScopeSetting;
use WpMcpConnect\Contracts\AuthenticatedContextV1;
use WpMcpConnect\Contracts\AuthorizationFailure;
use WpMcpConnect\Contracts\OperationDefinitionV1;
use WpMcpConnect\Contracts\ResourceDefinitionV1;
use WpMcpConnect\Contracts\VerifiedRequestContextV1;
use WpMcpConnect\WordPress\Challenge;
use WpMcpConnect\WordPress\Plugin;
use WpMcpConnect\WordPress\ResourceCatalog;
use WpMcpConnect\WordPress\Runtime;

/** Owns request identity, delegation admission and optional runtime integration. */
final class ConnectAdapter {
	/**
	 * Request-local failures.
	 *
	 * @var \WeakMap<\WP_REST_Request,ConnectDenial>
	 */
	private \WeakMap $failures;
	/**
	 * Currently executing request.
	 *
	 * @var ?\WP_REST_Request
	 */
	private ?\WP_REST_Request $request = null;
	/**
	 * Active bridge owner; never an authentication cache.
	 *
	 * @var ?Runtime
	 */
	private ?Runtime $runtime = null;
	/**
	 * Verified identity inside the boundary.
	 *
	 * @var ?AuthenticatedContextV1
	 */
	private ?AuthenticatedContextV1 $context = null;

	/** Initialize request-local storage without requiring Connect. */
	public function __construct() {
		$this->failures = new \WeakMap();
	}

	/** Whether the optional MCP Connect companion is loaded. */
	public static function companion_active(): bool {
		return OAuthScopeSetting::companion_active();
	}

	/** Register optional resource discovery before Connect initializes. */
	public function register(): void {
		add_action( 'wp_mcp_connect_resources', array( $this, 'register_resource' ) );
	}

	/**
	 * Register the packaged operation contract against configured canonical identity.
	 *
	 * @param ResourceCatalog $catalog Connect registration catalog.
	 * @throws \LogicException When Connect registration is unavailable.
	 */
	public function register_resource( ResourceCatalog $catalog ): void {
		$plugin = Plugin::instance();
		if ( null === $plugin ) {
			throw new \LogicException( 'MCP Connect registration is unavailable.' );
		}
		$configuration = $plugin->settings()->configuration;
		$manifest      = new OAuthOperationManifest();
		$operations    = array();
		foreach ( $manifest->operations() as $name => $definition ) {
			$base         = $definition['base_scopes'];
			$profiles     = $definition['profiles'];
			$conditional  = $definition['conditional_scopes'];
			$operations[] = new OperationDefinitionV1(
				$name,
				$base,
				$conditional,
				$profiles,
				static fn( int $actor ): bool => self::account_exists( $actor )
					&& ( ! in_array( 'pandatask.admin', $base, true ) || user_can( $actor, 'manage_options' ) ),
				array() === $conditional ? null : static fn( int $actor, array $input ): array => array_values(
					array_diff( $manifest->required_scopes( $name, $input, $profiles[0] ), $base )
				)
			);
		}
		$catalog->register(
			new ResourceDefinitionV1(
				'pandatask',
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Companion V1 API property.
				$configuration->siteUrl . '/wp-json' . HttpEndpoint::ROUTE,
				HttpEndpoint::ROUTE,
				'local',
				$manifest->scopes(),
				OAuthScopeSetting::initial_scopes( $manifest->initial_scopes(), $manifest->scopes() ),
				$operations,
				self::account_exists( ... ),
				static fn( int $actor, string $scope ): bool => self::account_exists( $actor )
					&& ( 'pandatask.admin' !== $scope || user_can( $actor, 'manage_options' ) )
			)
		);
	}

	/**
	 * Enter separately for permission checks and operation execution. WordPress has
	 * already completed its authentication-error pipeline before either callback.
	 *
	 * @template TResult
	 * @param \WP_REST_Request    $request Native request.
	 * @param callable(): TResult $operation Protected operation.
	 * @return TResult
	 * @throws ConnectDenial When credentials or the optional runtime fail closed.
	 */
	public function run( \WP_REST_Request $request, callable $operation ): mixed {
		unset( $this->failures[ $request ] );
		$runtime = null;
		try {
			$plugin  = self::companion_active() ? Plugin::instance() : null;
			$runtime = null === $plugin ? null : $plugin->runtime();
		} catch ( \Throwable ) {
			$runtime = null;
			// Native Application Passwords remain usable during a provider outage.
		}
		if ( null === $runtime ) {
			$authorization = (string) $request->get_header( 'authorization' );
			$basic         = '' === $authorization || 1 === preg_match( '/^Basic [A-Za-z0-9+\/=]+$/iD', $authorization );
			if ( ! $basic || ! is_user_logged_in() || '' === HttpEndpoint::applicationPasswordUuid() ) {
				$status = ! $basic && class_exists( Plugin::class ) ? 503 : 401;
				throw $this->remember( $request, new ConnectDenial( $status ) );
			}
			return $operation();
		}
		try {
			return $runtime->bridge->run(
				$request,
				function ( AuthenticatedContextV1 $context ) use ( $request, $operation, $runtime ): mixed {
					$prior_request = $this->request;
					$prior_runtime = $this->runtime;
					$prior_context = $this->context;
					try {
						$this->request = $request;
						$this->runtime = $runtime;
						$this->context = $context;
						return $operation();
					} finally {
						$this->request = $prior_request;
						$this->runtime = $prior_runtime;
						$this->context = $prior_context;
					}
				}
			);
		} catch ( AuthorizationFailure $failure ) {
			throw $this->remember( $request, $this->classify( $runtime, $failure ) );
		}
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.Missing -- Provider failures are caught internally; only ConnectDenial crosses this method boundary.
	/**
	 * Admit the exact normalized handler input before any execution or replay.
	 *
	 * @param string              $name Registered operation.
	 * @param array<string,mixed> $input Normalized handler input.
	 * @param string              $profile Configured profile.
	 * @throws ConnectDenial Provider failures are internally converted to safe denials.
	 */
	public function admit( string $name, array $input, string $profile ): void {
		if ( ! $this->context instanceof VerifiedRequestContextV1 || null === $this->runtime || null === $this->request ) {
			return;
		}
		try {
			$manifest = new OAuthOperationManifest();
			try {
				$required = $manifest->required_scopes( $name, $input, $profile );
			} catch ( \InvalidArgumentException ) {
				throw new AuthorizationFailure( 'unregistered_operation', 403 );
			}
			if ( in_array( 'pandatask.admin', $required, true ) && ! user_can( $this->context->actorId(), 'manage_options' ) ) {
				throw new AuthorizationFailure( 'operation_account_denied', 403 );
			}
			$this->runtime->registry->admitOperation( $this->context, $name, $input, $profile );
		} catch ( AuthorizationFailure $failure ) {
			throw $this->remember( $this->request, $this->classify( $this->runtime, $failure ) );
		} catch ( \Throwable ) {
			throw $this->remember( $this->request, new ConnectDenial( 503 ) );
		}
	}

	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.Missing

	/**
	 * Filter OAuth discovery using explicit actor eligibility, never object policy.
	 *
	 * @param string $profile Configured profile.
	 * @return ?string[] Null retains the native catalog for Basic compatibility.
	 */
	public function discover( string $profile ): ?array {
		if ( ! $this->context instanceof VerifiedRequestContextV1 || null === $this->runtime ) {
			return null;
		}
		return array_map(
			static fn( OperationDefinitionV1 $operation ): string => $operation->name,
			$this->runtime->registry->discover( 'pandatask', $this->context->actorId(), $profile )
		);
	}

	/** Whether an optional Connect identity boundary is currently active. */
	public function is_active(): bool {
		return null !== $this->context && null !== $this->runtime;
	}

	/**
	 * Dispatch a fixed Pandatask route within the active bridge.
	 *
	 * @param \WP_REST_Request $request Validated native request.
	 * @return \WP_REST_Response|\WP_Error Native result without rewriting domain failures.
	 * @throws ConnectDenial For bridge authorization failures.
	 */
	public function dispatch_native( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			return null === $this->runtime ? rest_do_request( $request ) : $this->runtime->bridge->dispatchNative( $request );
		} catch ( AuthorizationFailure $failure ) {
			if ( null === $this->request || null === $this->runtime ) {
				throw new ConnectDenial( 503 );
			}
			throw $this->remember( $this->request, $this->classify( $this->runtime, $failure ) );
		}
	}

	/**
	 * Preserve existing Basic UUID bindings; namespace stable verified Bearer grants.
	 *
	 * @return array{0:string,1:string} Binding and credential namespace.
	 */
	public function session_credential(): array {
		return $this->context instanceof VerifiedRequestContextV1
			? array( $this->context->sessionBinding(), 'bearer' )
			: array( HttpEndpoint::applicationPasswordUuid(), 'application_password' );
	}

	/**
	 * Build a safe SDK tool error with the documented challenge mirror.
	 *
	 * @param ConnectDenial $denial Captured denial.
	 * @return array<string,mixed> SDK result data.
	 */
	public function tool_error( ConnectDenial $denial ): array {
		$result = array(
			'isError' => true,
			'content' => array(
				array(
					'type' => 'text',
					'text' => $denial->getMessage(),
				),
			),
		);
		if ( null !== $denial->challenge ) {
			$result['_meta'] = array( 'mcp/www_authenticate' => array( $denial->challenge ) );
		}
		return $result;
	}

	/**
	 * Convert an outer authentication failure without exposing provider diagnostics.
	 *
	 * @param ConnectDenial $denial Safe failure.
	 * @return \WP_Error Native permission error.
	 */
	public function permission_error( ConnectDenial $denial ): \WP_Error {
		return new \WP_Error( 'pandatask_mcp_authorization', $denial->getMessage(), array( 'status' => $denial->status ) );
	}

	/**
	 * Restore transport status/challenge even when the SDK catches handler errors.
	 *
	 * @param \WP_REST_Request  $request Active native request.
	 * @param \WP_REST_Response $response SDK/native response.
	 * @return \WP_REST_Response Same response with authorization transport classification.
	 */
	public function response( \WP_REST_Request $request, \WP_REST_Response $response ): \WP_REST_Response {
		$denial = $this->failures[ $request ] ?? null;
		if ( null !== $denial ) {
			if ( $response->get_status() !== $denial->status ) {
				$response->set_status( $denial->status );
			}
			if ( null !== $denial->challenge ) {
				$response->header( 'WWW-Authenticate', $denial->challenge );
			}
		}
		return $response;
	}

	/**
	 * Map only fixed provider classifications and canonical configured metadata.
	 *
	 * @param Runtime              $runtime Verified runtime.
	 * @param AuthorizationFailure $failure Provider denial.
	 * @return ConnectDenial Safe denial.
	 */
	private function classify( Runtime $runtime, AuthorizationFailure $failure ): ConnectDenial {
		$challenge = null;
		try {
			$resource = $runtime->registry->byId( 'pandatask' );
			if ( null !== $resource ) {
				$challenge = Challenge::forFailure( $runtime->settings->configuration, $resource, $failure );
				if ( null !== $challenge ) {
					$challenge .= ', error_description="Additional authorization is required for this operation."';
				}
			}
		} catch ( \Throwable ) {
			return new ConnectDenial( 503 );
		}
		return new ConnectDenial( $failure->status, $challenge );
	}

	/**
	 * Capture only on the originating request, including after SDK handler catches.
	 *
	 * @param \WP_REST_Request $request Native request.
	 * @param ConnectDenial    $denial Safe denial.
	 * @return ConnectDenial The captured denial.
	 */
	private function remember( \WP_REST_Request $request, ConnectDenial $denial ): ConnectDenial {
		$this->failures[ $request ] = $denial;
		return $denial;
	}

	/**
	 * All existing WP accounts qualify; editorial capabilities are not admission.
	 *
	 * @param int $actor Explicit account ID.
	 * @return bool Whether the account currently exists.
	 */
	private static function account_exists( int $actor ): bool {
		return $actor > 0 && get_user_by( 'id', $actor ) instanceof \WP_User;
	}
}

<?php
/**
 * Exact-byte desktop capture REST transport.
 *
 * @package Pandatask
 */

namespace Pandatask\Http\Rest\V1;

use Pandatask\Application\Capture\CaptureIngestService;
use Pandatask\Domain\Capture\CaptureManifest;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/** Never merges request parameters into the immutable manifest. */
final class CaptureRouteHandler {
	/**
	 * Construct.
	 *
	 * @param CaptureIngestService|null $service Ingestion service.
	 */
	public function __construct( private ?CaptureIngestService $service = null ) {
		$this->service = $service ?? new CaptureIngestService();
	}

	/**
	 * Authenticated capabilities.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error Response.
	 */
	public function capabilities( WP_REST_Request $request ): WP_REST_Response|WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- REST callback signature remains uniform.
		return $this->reply( $this->service->capabilities( get_current_user_id() ) );
	}

	/**
	 * Reserve immutable manifest bytes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error Response.
	 */
	public function submit( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->reply( $this->service->submit( $request->get_body(), $request->get_header( 'x-pandatask-capture-sha256' ), get_current_user_id() ) );
	}

	/**
	 * Read one known identity.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error Response.
	 */
	public function get( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->reply( $this->service->get( (string) $request['capture_id'], get_current_user_id() ) );
	}

	/**
	 * Store one raw chunk.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error Response.
	 */
	public function chunk( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( 'application/octet-stream' !== strtolower( trim( $request->get_header( 'content-type' ) ) ) ) {
			return CaptureManifest::error( 'chunk', 400 );
		}
		return $this->reply( $this->service->chunk( (string) $request['capture_id'], (string) $request['asset_id'], (int) $request['index'], $request->get_body(), $request->get_header( 'x-pandatask-chunk-sha256' ), get_current_user_id() ) );
	}

	/**
	 * Verify originals and commit canonical Note metadata.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error Response.
	 */
	public function commit( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$raw  = $request->get_body();
		$body = strlen( $raw ) <= 131072 ? json_decode( $raw ) : null;
		if ( ! $body instanceof \stdClass || (array) $body ) {
			return CaptureManifest::error( 'manifest', 400 );
		}
		return $this->reply( $this->service->commit( (string) $request['capture_id'], get_current_user_id() ) );
	}

	/**
	 * Return only privacy-limited service results.
	 *
	 * @param array|WP_Error $result Result.
	 * @return WP_REST_Response|WP_Error Response.
	 */
	private function reply( array|WP_Error $result ): WP_REST_Response|WP_Error {
		return is_wp_error( $result ) ? $result : new WP_REST_Response(
			$result,
			200,
			array(
				'Cache-Control' => 'private, no-store',
				'Pragma'        => 'no-cache',
			)
		);
	}
}

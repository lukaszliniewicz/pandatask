<?php
/**
 * Protected note image REST callbacks.
 *
 * @package Pandatask
 */

namespace Pandatask\Http\Rest\V1;

use Pandatask\Application\Note\NoteAssetService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/** Authorizes all image reads and writes through the owning note. */
final class NoteAssetRouteHandler {
	/**
	 * Construct callbacks.
	 *
	 * @param ?NoteAssetService $service Protected image service.
	 */
	public function __construct( private ?NoteAssetService $service = null ) {
		$this->service = $service ?? new NoteAssetService();
	}

	/**
	 * Upload or replay an image capture.
	 *
	 * @param WP_REST_Request $request Image payload.
	 * @return WP_REST_Response|WP_Error
	 */
	public function add( WP_REST_Request $request ) {
		$body = $this->body( $request );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$result = $this->service->add( (int) $request['id'], $body, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['persisted'] = true;
		return new WP_REST_Response( $result, empty( $result['replayed'] ) ? 201 : 200 );
	}

	/**
	 * Change revisioned alternative text without changing image bytes.
	 *
	 * @param WP_REST_Request $request Versioned metadata patch.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_metadata( WP_REST_Request $request ) {
		$body = $this->body( $request );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$result = $this->service->update_metadata( (int) $request['id'], (int) $request['asset_id'], $body, get_current_user_id() );
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	/**
	 * Read metadata and optionally explicit base64 content.
	 *
	 * @param WP_REST_Request $request Image identity.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get( WP_REST_Request $request ) {
		$result = $this->service->get( (int) $request['id'], (int) $request['asset_id'], $request->get_query_params(), get_current_user_id() );
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	/**
	 * Detach an image while retaining historic bytes.
	 *
	 * @param WP_REST_Request $request Versioned removal.
	 * @return WP_REST_Response|WP_Error
	 */
	public function remove( WP_REST_Request $request ) {
		$body = $this->body( $request );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$result = $this->service->remove( (int) $request['id'], (int) $request['asset_id'], $body, get_current_user_id() );
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}

	/**
	 * Read original bytes with current authorization, including HEAD requests.
	 *
	 * @param WP_REST_Request $request Image identity.
	 * @return WP_REST_Response|WP_Error
	 */
	public function content( WP_REST_Request $request ) {
		$result  = $this->service->content( (int) $request['id'], (int) $request['asset_id'], get_current_user_id(), (string) $request->get_header( 'range' ) );
		$headers = array(
			'Cache-Control'                => 'private, no-store',
			'X-Content-Type-Options'       => 'nosniff',
			'Content-Security-Policy'      => "default-src 'none'; sandbox",
			'Cross-Origin-Resource-Policy' => 'same-origin',
		);
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( is_array( $data ) && 416 === ( $data['status'] ?? null ) ) {
				$headers['Content-Range'] = $data['content_range'];
				$headers['Accept-Ranges'] = 'bytes';
				return new WP_REST_Response(
					array(
						'code'    => $result->get_error_code(),
						'message' => $result->get_error_message(),
						'data'    => array( 'status' => 416 ),
					),
					416,
					$headers
				);
			}
			return $result;
		}
		$headers['Content-Type'] = $result['asset']['mime_type'];
		return new WP_REST_Response( $result['stream'], $result['status'], $headers + $result['headers'] );
	}

	/**
	 * Parse bounded JSON without treating query arguments as editable fields.
	 *
	 * @param WP_REST_Request $request Upload or removal request.
	 * @return array|WP_Error
	 */
	private function body( WP_REST_Request $request ) {
		$raw = $request->get_body();
		if ( strlen( $raw ) > 8 * 1024 * 1024 ) {
			return new WP_Error( 'pandatask_note_asset_too_large', __( 'The image is too large.', 'pandatask' ), array( 'status' => 413 ) );
		}
		$body = json_decode( $raw );
		if ( JSON_ERROR_NONE !== json_last_error() || ! $body instanceof \stdClass ) {
			return new WP_Error( 'pandatask_note_asset_invalid', __( 'Invalid note image request.', 'pandatask' ), array( 'status' => 400 ) );
		}
		return (array) $body;
	}
}

<?php
/**
 * Authenticated REST operations for independent knowledge notes.
 *
 * @package Pandatask
 */

namespace Pandatask\Http\Rest\V1;

use Pandatask\Application\Note\NotePublisher;
use Pandatask\Application\Note\NoteActionService;
use Pandatask\Application\Note\NoteLifecycleService;
use Pandatask\Application\Note\NoteReader;
use Pandatask\Application\Note\NoteWriter;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/** Delegates note operations to the shared domain permission/version contract. */
final class NoteRouteHandler {

	/**
	 * Permission-filtered reads.
	 *
	 * @var NoteReader
	 */
	private NoteReader $reader;
	/**
	 * Transactional note changes.
	 *
	 * @var NoteWriter
	 */
	private NoteWriter $writer;
	/**
	 * Explicit audience publication.
	 *
	 * @var NotePublisher
	 */
	private NotePublisher $publisher;

	/**
	 * Initialize route services.
	 *
	 * @param NoteReader|null    $reader    Read service.
	 * @param NoteWriter|null    $writer    Write service.
	 * @param NotePublisher|null $publisher Publication service.
	 */
	public function __construct( ?NoteReader $reader = null, ?NoteWriter $writer = null, ?NotePublisher $publisher = null ) {
		$this->reader    = $reader ?? new NoteReader();
		$this->writer    = $writer ?? new NoteWriter();
		$this->publisher = $publisher ?? new NotePublisher();
	}

	/**
	 * Create one task and its Note reference with a durable receipt.
	 *
	 * @param WP_REST_Request $request Explicit destination and capture identity.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_action( WP_REST_Request $request ) {
		$body = $this->body( $request );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$result = ( new NoteActionService() )->create( (int) $request['id'], $body, get_current_user_id() );
		return $this->reply( $result, is_wp_error( $result ) || ! empty( $result['replayed'] ) ? 200 : 201 );
	}

	/**
	 * Export the current permission-filtered Note snapshot.
	 *
	 * @param WP_REST_Request $request Note identity.
	 * @return WP_REST_Response|WP_Error
	 */
	public function export_snapshot( WP_REST_Request $request ) {
		return $this->reply( ( new NoteLifecycleService() )->export_snapshot( (int) $request['id'], get_current_user_id() ) );
	}

	/**
	 * Permanently remove an explicitly confirmed trashed Note.
	 *
	 * @param WP_REST_Request $request Note identity and current version.
	 * @return WP_REST_Response|WP_Error
	 */
	public function purge( WP_REST_Request $request ) {
		$body = $this->body( $request );
		return is_wp_error( $body ) ? $body : $this->reply( ( new NoteLifecycleService() )->purge( (int) $request['id'], $body, get_current_user_id() ) );
	}

	/**
	 * List currently readable note summaries.
	 *
	 * @param WP_REST_Request $request Request filters.
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_notes( WP_REST_Request $request ) {
		return $this->reply( $this->reader->list_notes( $request->get_query_params(), get_current_user_id() ) );
	}

	/**
	 * List currently readable notes grouped by the text they come from.
	 *
	 * @param WP_REST_Request $request Request filters.
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_groups( WP_REST_Request $request ) {
		return $this->reply( $this->reader->list_groups( $request->get_query_params(), get_current_user_id() ) );
	}

	/**
	 * Keep a note with another source, or on its own.
	 *
	 * @param WP_REST_Request $request Note identity, current version and a note of the group.
	 * @return WP_REST_Response|WP_Error
	 */
	public function move_to_source( WP_REST_Request $request ) {
		$body = $this->body( $request );
		return is_wp_error( $body ) ? $body : $this->reply( $this->writer->move_to_source( (int) $request['id'], $body, get_current_user_id() ) );
	}

	/**
	 * Persist or replay a capture.
	 *
	 * @param WP_REST_Request $request Capture request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function capture( WP_REST_Request $request ) {
		$body = $this->body( $request );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$result = $this->writer->capture( $body, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['persisted'] = true;
		return $this->reply( $result, empty( $result['replayed'] ) ? 201 : 200 );
	}

	/**
	 * Read a full note.
	 *
	 * @param WP_REST_Request $request Note identity.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_note( WP_REST_Request $request ) {
		return $this->reply( $this->reader->get_note( (int) $request['id'], get_current_user_id() ) );
	}

	/**
	 * Edit supplied mutable fields.
	 *
	 * @param WP_REST_Request $request Versioned note update.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_note( WP_REST_Request $request ) {
		$body = $this->body( $request );
		return is_wp_error( $body ) ? $body : $this->reply( $this->writer->update_note( (int) $request['id'], $body, get_current_user_id() ) );
	}

	/**
	 * Link a currently readable target.
	 *
	 * @param WP_REST_Request $request Versioned reference.
	 * @return WP_REST_Response|WP_Error
	 */
	public function link( WP_REST_Request $request ) {
		$body = $this->body( $request );
		return is_wp_error( $body ) ? $body : $this->reply( $this->writer->link( (int) $request['id'], $body, get_current_user_id() ) );
	}

	/**
	 * Remove a reference without changing audience.
	 *
	 * @param WP_REST_Request $request Versioned reference removal.
	 * @return WP_REST_Response|WP_Error
	 */
	public function unlink( WP_REST_Request $request ) {
		$body = $this->body( $request );
		return is_wp_error( $body ) ? $body : $this->reply( $this->writer->unlink( (int) $request['id'], (string) $request['target_type'], (int) $request['target_id'], $body, get_current_user_id() ) );
	}

	/**
	 * Publish a new board snapshot of a private note.
	 *
	 * @param WP_REST_Request $request Destination and source version.
	 * @return WP_REST_Response|WP_Error
	 */
	public function publish( WP_REST_Request $request ) {
		$body = $this->body( $request );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$result = $this->publisher->publish( (int) $request['id'], $body, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['persisted'] = true;
		return $this->reply( $result, empty( $result['replayed'] ) ? 201 : 200 );
	}

	/**
	 * Read revision metadata.
	 *
	 * @param WP_REST_Request $request Note identity and pagination.
	 * @return WP_REST_Response|WP_Error
	 */
	public function history( WP_REST_Request $request ) {
		return $this->reply( $this->reader->list_revisions( (int) $request['id'], $request->get_query_params(), get_current_user_id() ) );
	}

	/**
	 * Read a permission-filtered revision.
	 *
	 * @param WP_REST_Request $request Note and revision identities.
	 * @return WP_REST_Response|WP_Error
	 */
	public function revision( WP_REST_Request $request ) {
		return $this->reply( $this->reader->get_revision( (int) $request['id'], (int) $request['version'], get_current_user_id() ) );
	}

	/**
	 * Restore a revision as a new version.
	 *
	 * @param WP_REST_Request $request Revision and current version.
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore_revision( WP_REST_Request $request ) {
		$body = $this->body( $request );
		return is_wp_error( $body ) ? $body : $this->reply( $this->writer->restore_revision( (int) $request['id'], (int) $request['version'], $body, get_current_user_id() ) );
	}

	/**
	 * Trash a note reversibly.
	 *
	 * @param WP_REST_Request $request Note identity and current version.
	 * @return WP_REST_Response|WP_Error
	 */
	public function trash( WP_REST_Request $request ) {
		return $this->change_trash( $request, true );
	}

	/**
	 * Restore a trashed note.
	 *
	 * @param WP_REST_Request $request Note identity and current version.
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore( WP_REST_Request $request ) {
		return $this->change_trash( $request, false );
	}

	/**
	 * Apply a versioned trash-state change.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param bool            $trashed Desired state.
	 * @return WP_REST_Response|WP_Error
	 */
	private function change_trash( WP_REST_Request $request, bool $trashed ) {
		$body = $this->body( $request );
		return is_wp_error( $body ) ? $body : $this->reply( $this->writer->set_trashed( (int) $request['id'], $trashed, $body, get_current_user_id() ) );
	}

	/**
	 * Read a bounded JSON object, never URL parameters as editable fields.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed>|WP_Error
	 */
	private function body( WP_REST_Request $request ) {
		$raw = $request->get_body();
		if ( strlen( $raw ) > 2 * 1024 * 1024 || ! str_starts_with( ltrim( $raw ), '{' ) ) {
			return new WP_Error( 'pandatask_note_invalid', __( 'Invalid note input.', 'pandatask' ), array( 'status' => 400 ) );
		}
		$body = json_decode( $raw );
		if ( JSON_ERROR_NONE !== json_last_error() || ! $body instanceof \stdClass ) {
			return new WP_Error( 'pandatask_note_invalid', __( 'Invalid note input.', 'pandatask' ), array( 'status' => 400 ) );
		}
		$fields = (array) $body;
		foreach ( array( 'sources', 'references' ) as $name ) {
			if ( isset( $fields[ $name ] ) && is_array( $fields[ $name ] ) ) {
				$fields[ $name ] = array_map( static fn( $row ) => $row instanceof \stdClass ? (array) $row : $row, $fields[ $name ] );
			}
		}
		return $fields;
	}

	/**
	 * Preserve domain errors and mark successful responses as private.
	 *
	 * @param array<string,mixed>|WP_Error $result Domain result.
	 * @param int                          $status Success status.
	 * @return WP_REST_Response|WP_Error
	 */
	private function reply( $result, int $status = 200 ) {
		return is_wp_error( $result ) ? $result : new WP_REST_Response(
			$result,
			$status,
			array(
				'Cache-Control' => 'private, no-store',
				'Pragma'        => 'no-cache',
			)
		);
	}
}

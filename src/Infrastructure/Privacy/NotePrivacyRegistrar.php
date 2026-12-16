<?php
/**
 * WordPress personal-data callbacks for independent Notes.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Privacy;

use Pandatask\Application\Note\NoteLifecycleService;
use Pandatask\Infrastructure\Persistence\NoteLifecycleRepository;
use Throwable;
use WP_Error;
use WP_User;

/** Operates only on this blog's prefixed tables. */
final class NotePrivacyRegistrar {
	/**
	 * Construct.
	 *
	 * @param ?NoteLifecycleService    $service Lifecycle service.
	 * @param ?NoteLifecycleRepository $repository Lifecycle reads.
	 */
	public function __construct( private ?NoteLifecycleService $service = null, private ?NoteLifecycleRepository $repository = null ) {
		$this->service    = $service ?? new NoteLifecycleService();
		$this->repository = $repository ?? new NoteLifecycleRepository();
	}

	/**
	 * Register standard privacy filters and completed account deletion only.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'erasers' ) );
		add_action( 'deleted_user', array( $this, 'deleted_user' ), 10, 3 );
	}

	/**
	 * Add the exporter.
	 *
	 * @param array $exporters Existing exporters.
	 * @return array Exporters.
	 */
	public function exporters( array $exporters ): array {
		$exporters['pandatask-notes'] = array(
			'exporter_friendly_name' => __( 'Pandatask notes', 'pandatask' ),
			'callback'               => array( $this, 'export_personal_data' ),
		);
		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @param array $erasers Existing erasers.
	 * @return array Erasers.
	 */
	public function erasers( array $erasers ): array {
		$erasers['pandatask-notes'] = array(
			'eraser_friendly_name' => __( 'Pandatask notes', 'pandatask' ),
			'callback'             => array( $this, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/**
	 * Export only the email owner's private current Notes, twenty per page.
	 *
	 * @param string $email_address Privacy request email.
	 * @param int    $page One-based page.
	 * @return array|WP_Error WordPress privacy exporter response.
	 */
	public function export_personal_data( string $email_address, int $page = 1 ): array|WP_Error {
		$user = get_user_by( 'email', $email_address );
		if ( ! $user instanceof WP_User ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		try {
			$notes = $this->repository->export_page( (int) $user->ID, max( 1, $page ) );
			$data  = array();
			foreach ( $notes as $note ) {
				$snapshot = $this->service->export_snapshot( (int) $note['id'], (int) $user->ID );
				if ( is_wp_error( $snapshot ) ) {
					return $snapshot;
				}
				$json = wp_json_encode( $snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
				if ( ! is_string( $json ) ) {
					return $this->privacy_error();
				}
				$data[] = array(
					'group_id'    => 'pandatask-private-notes',
					'group_label' => __( 'Pandatask notes visible only to me', 'pandatask' ),
					'item_id'     => 'pandatask-note-' . (int) $note['id'],
					'data'        => array(
						array(
							'name'  => __( 'Current note snapshot', 'pandatask' ),
							'value' => $json,
						),
					),
				);
			}
			return array(
				'data' => $data,
				'done' => count( $notes ) < 20,
			);
		} catch ( Throwable $exception ) {
			return $this->privacy_error();
		}
	}

	/**
	 * Erase the first remaining batch, avoiding offsets into removed rows.
	 *
	 * @param string $email_address Privacy request email.
	 * @param int    $page WordPress batch number; deletion always selects remaining rows.
	 * @return array|WP_Error WordPress privacy eraser response.
	 */
	public function erase_personal_data( string $email_address, int $page = 1 ): array|WP_Error {
		if ( $page < 1 ) {
			return $this->privacy_error();
		}
		$user = get_user_by( 'email', $email_address );
		if ( ! $user instanceof WP_User ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}
		$result = $this->service->erase_user_batch( (int) $user->ID );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array(
			'items_removed'  => $result['removed'] > 0 || $result['retained'] > 0,
			'items_retained' => $result['retained'] > 0,
			'messages'       => $result['retained'] > 0 ? array( __( 'Notes owned by other people or shared boards were retained; personal attribution was anonymised.', 'pandatask' ) ) : array(),
			'done'           => $result['done'],
		);
	}

	/**
	 * Clean private Notes after actual account deletion, using captured user data.
	 *
	 * @param int     $user_id Deleted user ID.
	 * @param ?int    $reassign WordPress reassignment target, unused for independent Notes.
	 * @param WP_User $user The user captured by WordPress before deletion.
	 * @return void
	 */
	public function deleted_user( int $user_id, ?int $reassign, WP_User $user ): void {
		if ( $user_id <= 0 || (int) $user->ID !== $user_id ) {
			return;
		}
		// Multisite removal from one site still fires this hook while the account exists.
		if ( false !== get_userdata( $user_id ) ) {
			return;
		}
		$result = $this->service->erase_user( $user_id );
		if ( is_wp_error( $result ) ) {
			// Emit a generic internal failure signal without email, authored content or paths.
			do_action( 'pandatask_note_privacy_cleanup_failed', $user_id, $result->get_error_code() );
		}
	}

	/**
	 * Return a safe WordPress privacy failure.
	 *
	 * @return WP_Error Failure.
	 */
	private function privacy_error(): WP_Error {
		return new WP_Error( 'pandatask_note_storage', __( 'Note privacy operation failed. Retry the request.', 'pandatask' ) );
	}
}

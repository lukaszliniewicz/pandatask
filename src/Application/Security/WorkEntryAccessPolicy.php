<?php

namespace Pandatask\Application\Security;

use Pandatask\Infrastructure\Persistence\WorkEntryRepository;
use WP_Error;

final class WorkEntryAccessPolicy {

    private $repository;

    public function __construct( $repository = null ) {
        $this->repository = $repository ?: new WorkEntryRepository();
    }

    public function canManageEntry( $entry_id, $user_id ) {
		// Signed out is user 0, which is also the owner id of a former
		// member's retained entries; refuse before any lookup (S3, 16 Dec 2026).
		if ( (int) $user_id <= 0 ) {
			return new WP_Error( 'rest_not_logged_in', __( 'You must be logged in.', 'pandatask' ), array( 'status' => 401 ) );
		}
        $entry = $this->repository->findById( (int) $entry_id );
        if ( ! $entry ) {
            return new WP_Error( 'rest_not_found', __( 'Work entry not found.', 'pandatask' ), array( 'status' => 404 ) );
        }
		if ( $this->canManageEntryRecord( $entry, $user_id ) ) {
            return true;
        }
        return new WP_Error( 'rest_forbidden', __( 'You cannot manage this work entry.', 'pandatask' ), array( 'status' => 403 ) );
    }

	/**
	 * Whether a member may manage an already loaded entry: its author, or
	 * a site administrator. Task entry lists carry this as `can_manage` so
	 * the client only offers Edit and Delete where the routes allow them.
	 *
	 * @param object $entry   Loaded work entry row.
	 * @param int    $user_id Viewer id.
	 * @return bool
	 */
	public function canManageEntryRecord( $entry, $user_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established public policy API.
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! isset( $entry->user_id ) ) {
			return false;
		}
		// An entry kept as "Former member" has user 0 and no owner to match.
		if ( (int) $entry->user_id > 0 && (int) $entry->user_id === $user_id ) {
			return true;
		}
		return user_can( $user_id, 'manage_options' );
	}
}

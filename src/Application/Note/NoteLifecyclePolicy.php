<?php
/**
 * Permanent Note deletion permissions.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Note;

use Pandatask\Application\Security\BoardAccessPolicy;
use Pandatask\Application\Security\NoteAccessPolicy;

/** Applies owner-only private deletion and current board management. */
final class NoteLifecyclePolicy {
	/**
	 * Construct.
	 *
	 * @param ?NoteAccessPolicy  $notes Note policy.
	 * @param ?BoardAccessPolicy $boards Board policy.
	 */
	public function __construct( private ?NoteAccessPolicy $notes = null, private ?BoardAccessPolicy $boards = null ) {
		$this->notes  = $notes ?? new NoteAccessPolicy();
		$this->boards = $boards ?? new BoardAccessPolicy();
	}

	/**
	 * Check permanent deletion against the current canonical row.
	 *
	 * @param array $note Note row.
	 * @param int   $actor Current user ID.
	 * @return bool Whether permitted.
	 */
	public function can_purge( array $note, int $actor ): bool {
		if ( $actor <= 0 ) {
			return false;
		}
		if ( 'private' === ( $note['scope'] ?? '' ) ) {
			return (int) ( $note['owner_user_id'] ?? 0 ) === $actor;
		}
		return 'board' === ( $note['scope'] ?? '' ) && $this->notes->can_write_note( $note, $actor ) && true === $this->boards->canManageBoard( $note['board_name'], $actor );
	}
}

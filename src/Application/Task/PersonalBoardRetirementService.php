<?php
/**
 * Deletes a departed member's personal board contents during account
 * deletion (D19), through the ordinary task-deletion and move paths.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Task;

use Pandatask\Application\Category\CategoryService;
use Pandatask\Application\Note\NoteWriter;
use Pandatask\Application\Project\ProjectService;
use Pandatask\Infrastructure\Persistence\CategoryRepository;
use Pandatask\Infrastructure\Persistence\ProjectRepository;
use Pandatask\Infrastructure\Persistence\TaskPrivacyRepository;
use Pandatask\Infrastructure\Persistence\TaskPrivateNoteRepository;
use Pandatask\Infrastructure\Persistence\TaskStatusRepository;
use RuntimeException;
use Throwable;
use WP_Error;

/** Retires one member's personal-board tasks, structure and stray notes. Not final so tests can substitute the batch step. */
class PersonalBoardRetirementService {
	private const MAX_ATTEMPTS = 3;

	/**
	 * Privacy repository used to list personal-board tasks.
	 *
	 * @var TaskPrivacyRepository
	 */
	private $privacy_repository;

	/**
	 * Task deletion service.
	 *
	 * @var TaskMutationService
	 */
	private $mutation_service;

	/**
	 * Task move service.
	 *
	 * @var TaskMoveService
	 */
	private $move_service;

	/**
	 * Private working-note reads.
	 *
	 * @var TaskPrivateNoteRepository
	 */
	private $private_notes;

	/**
	 * Knowledge-note writer used to preserve other members' notes.
	 *
	 * @var NoteWriter
	 */
	private $note_writer;

	/**
	 * Project reads.
	 *
	 * @var ProjectRepository
	 */
	private $project_repository;

	/**
	 * Project deletion service.
	 *
	 * @var ProjectService
	 */
	private $project_service;

	/**
	 * Category reads.
	 *
	 * @var CategoryRepository
	 */
	private $category_repository;

	/**
	 * Category deletion service.
	 *
	 * @var CategoryService
	 */
	private $category_service;

	/**
	 * Task-status reads.
	 *
	 * @var TaskStatusRepository
	 */
	private $status_repository;

	/**
	 * Task-status deletion service.
	 *
	 * @var TaskStatusService
	 */
	private $status_service;

	/**
	 * Roots skipped for the rest of this run after a failure.
	 *
	 * @var array<int, bool>
	 */
	private $skipped_roots = array();

	/**
	 * Roots whose failure was already signalled in this run.
	 *
	 * @var array<int, bool>
	 */
	private $signalled_roots = array();

	/**
	 * Construct with the ordinary task, move, note and structure services.
	 *
	 * @param object|null $privacy_repository Privacy reads (personal task listing).
	 * @param object|null $mutation_service Task deletion service.
	 * @param object|null $move_service Task move service.
	 * @param object|null $private_notes Private working-note reads.
	 * @param object|null $note_writer Knowledge-note writer.
	 * @param object|null $project_repository Project reads.
	 * @param object|null $project_service Project deletion service.
	 * @param object|null $category_repository Category reads.
	 * @param object|null $category_service Category deletion service.
	 * @param object|null $status_repository Status reads.
	 * @param object|null $status_service Status deletion service.
	 */
	public function __construct( $privacy_repository = null, $mutation_service = null, $move_service = null, $private_notes = null, $note_writer = null, $project_repository = null, $project_service = null, $category_repository = null, $category_service = null, $status_repository = null, $status_service = null ) {
		$this->privacy_repository  = null !== $privacy_repository ? $privacy_repository : new TaskPrivacyRepository();
		$this->mutation_service    = null !== $mutation_service ? $mutation_service : new TaskMutationService();
		$this->move_service        = null !== $move_service ? $move_service : new TaskMoveService();
		$this->private_notes       = null !== $private_notes ? $private_notes : new TaskPrivateNoteRepository();
		$this->note_writer         = null !== $note_writer ? $note_writer : new NoteWriter();
		$this->project_repository  = null !== $project_repository ? $project_repository : new ProjectRepository();
		$this->project_service     = null !== $project_service ? $project_service : new ProjectService();
		$this->category_repository = null !== $category_repository ? $category_repository : new CategoryRepository();
		$this->category_service    = null !== $category_service ? $category_service : new CategoryService();
		$this->status_repository   = null !== $status_repository ? $status_repository : new TaskStatusRepository();
		$this->status_service      = null !== $status_service ? $status_service : new TaskStatusService();
	}

	/**
	 * Retire one bounded batch of personal-board root trees.
	 *
	 * Each tree is processed descendants first, so a move never runs
	 * while descendants still sit on the source board (the ordinary
	 * update path refuses a board change with children): deleted
	 * members' tasks are deleted (a deleted parent already unlinks its
	 * children, and deleted descendants are gone before an ancestor
	 * moves), and another member's task moves after its own descendants
	 * have moved or been deleted. Moving a descendant first resets its
	 * parent link when the parent is not yet on the destination board;
	 * moved descendants are re-linked afterwards when their parent
	 * moved to the same board, so no cross-board parent link is left.
	 *
	 * A tree that fails is skipped for the rest of this run and recorded
	 * against a bounded attempt count; the rest of the board still runs.
	 * Tasks created by another existing member move intact; every other
	 * task is deleted through the ordinary deletion path (system entry).
	 *
	 * Once no root tasks remain, the board's own structure (projects
	 * leaf-first, categories, then custom statuses) is removed.
	 *
	 * @param int $user_id Deleted member.
	 * @param int $limit Root trees per batch.
	 * @return array{processed: int, done: bool, blocked: bool} Batch result.
	 * @throws RuntimeException On a failed structure removal.
	 */
	public function retire_batch( int $user_id, int $limit = 20 ): array {
		$limit     = max( 1, $limit );
		$board     = 'user_' . $user_id;
		$roots     = $this->privacy_repository->personal_root_page( $board, $limit, array_keys( $this->skipped_roots ) );
		$processed = 0;
		foreach ( $roots as $root ) {
			$root_id = (int) ( $root['id'] ?? 0 );
			if ( $root_id <= 0 ) {
				continue;
			}
			++$processed;
			try {
				$this->retire_tree( (array) $root, $user_id );
				$this->clear_attempt( $root_id, $user_id );
			} catch ( Throwable $exception ) {
				$this->record_root_failure( $root_id, $user_id );
			}
		}
		$total_remaining = $this->privacy_repository->personal_root_count( $board );
		$done            = 0 === $total_remaining;
		$blocked         = ! $done && $this->all_remaining_exhausted( $board, $user_id, $total_remaining );
		if ( $done ) {
			$this->delete_board_structure( $board );
		}
		return array(
			'processed' => $processed,
			'done'      => $done,
			'blocked'   => $blocked,
		);
	}

	/**
	 * Retire one root tree descendants-first.
	 *
	 * @param array $root Root task row.
	 * @param int   $user_id Deleted member.
	 * @throws RuntimeException On any failed move, preservation or deletion in the tree.
	 */
	private function retire_tree( array $root, int $user_id ): void {
		$board   = 'user_' . $user_id;
		$ordered = array();
		$visited = array();
		$this->collect_tree( $root, $board, $ordered, $visited, 0 );

		$moved = array();
		foreach ( $ordered as $node ) {
			$task_id    = (int) ( $node['id'] ?? 0 );
			$creator_id = (int) ( $node['creator_id'] ?? 0 );
			if ( $this->is_other_owned( $creator_id, $user_id ) ) {
				$destination = 'user_' . $creator_id;
				$result      = $this->move_service->moveForAccountDeletion( $task_id, $destination );
				if ( is_wp_error( $result ) ) {
					throw new RuntimeException( 'Personal board task could not be moved.' );
				}
				$moved[ $task_id ] = array(
					'destination' => $destination,
					'creator_id'  => $creator_id,
					'parent_id'   => (int) ( $node['parent_task_id'] ?? 0 ),
				);
			} else {
				if ( ! $this->preserve_other_private_note( $task_id, (string) ( $node['name'] ?? '' ), $user_id ) ) {
					throw new RuntimeException( 'Other member working note could not be preserved.' );
				}
				$result = $this->mutation_service->deleteTaskForAccountDeletion( $task_id );
				if ( is_wp_error( $result ) ) {
					throw new RuntimeException( 'Personal board task could not be deleted.' );
				}
				// A plain false means the task was already gone (ordinary
				// deletion returns false only when its lookup finds nothing).
			}
		}

		foreach ( $moved as $task_id => $info ) {
			$parent_id = $info['parent_id'];
			if ( $parent_id <= 0 || ! isset( $moved[ $parent_id ] ) || $moved[ $parent_id ]['destination'] !== $info['destination'] ) {
				continue;
			}
			$result = $this->mutation_service->updateTask( $task_id, array( 'parent_task_id' => $parent_id ), __( 'Task restored under its parent after account-deletion move.', 'pandatask' ), $info['creator_id'] );
			if ( is_wp_error( $result ) || false === $result ) {
				throw new RuntimeException( 'Moved subtask parent could not be restored.' );
			}
		}
	}

	/**
	 * Collect a tree post-order (descendants before ancestors).
	 *
	 * @param array  $node Task row.
	 * @param string $board Personal board name.
	 * @param array  $ordered Collected rows, by reference.
	 * @param array  $visited Seen task IDs, by reference.
	 * @param int    $depth Current depth.
	 * @throws RuntimeException On an implausibly deep tree.
	 */
	private function collect_tree( array $node, string $board, array &$ordered, array &$visited, int $depth ): void {
		if ( $depth > 50 ) {
			throw new RuntimeException( 'Personal board task tree is too deep.' );
		}
		$task_id = (int) ( $node['id'] ?? 0 );
		if ( $task_id <= 0 || isset( $visited[ $task_id ] ) ) {
			return;
		}
		$visited[ $task_id ] = true;
		foreach ( $this->privacy_repository->personal_child_tasks( $board, $task_id ) as $child ) {
			$this->collect_tree( (array) $child, $board, $ordered, $visited, $depth + 1 );
		}
		$ordered[] = $node;
	}

	/**
	 * Whether a task creator is another existing member.
	 *
	 * @param int $creator_id Task creator.
	 * @param int $user_id Deleted member.
	 * @return bool Whether the task belongs to someone else who still exists.
	 */
	private function is_other_owned( int $creator_id, int $user_id ): bool {
		return $creator_id > 0 && $creator_id !== $user_id && false !== get_userdata( $creator_id );
	}

	/**
	 * Record a root failure for this run and the bounded attempt count.
	 *
	 * @param int $root_id Root task ID.
	 * @param int $user_id Deleted member.
	 * @return void
	 */
	private function record_root_failure( int $root_id, int $user_id ): void {
		$this->skipped_roots[ $root_id ] = true;
		$attempts                        = $this->load_attempts( $user_id );
		$attempts[ $root_id ]            = ( $attempts[ $root_id ] ?? 0 ) + 1;
		set_transient( $this->attempts_key( $user_id ), $attempts, 7 * DAY_IN_SECONDS );
		if ( ! isset( $this->signalled_roots[ $root_id ] ) ) {
			$this->signalled_roots[ $root_id ] = true;
			do_action( 'pandatask_task_privacy_cleanup_failed', $user_id, 'storage' );
		}
	}

	/**
	 * Clear a root's recorded attempts after it succeeds.
	 *
	 * @param int $root_id Root task ID.
	 * @param int $user_id Deleted member.
	 * @return void
	 */
	private function clear_attempt( int $root_id, int $user_id ): void {
		$attempts = $this->load_attempts( $user_id );
		if ( isset( $attempts[ $root_id ] ) ) {
			unset( $attempts[ $root_id ] );
			set_transient( $this->attempts_key( $user_id ), $attempts, 7 * DAY_IN_SECONDS );
		}
	}

	/**
	 * Load recorded failure attempts for a user.
	 *
	 * @param int $user_id Deleted member.
	 * @return array<int, int> Attempts by root task ID.
	 */
	private function load_attempts( int $user_id ): array {
		$attempts = get_transient( $this->attempts_key( $user_id ) );
		if ( ! is_array( $attempts ) ) {
			return array();
		}
		$normalized = array();
		foreach ( $attempts as $root_id => $count ) {
			$normalized[ (int) $root_id ] = (int) $count;
		}
		return $normalized;
	}

	/**
	 * Whether every remaining root has exhausted its attempts.
	 *
	 * @param string $board Personal board name.
	 * @param int    $user_id Deleted member.
	 * @param int    $remaining Remaining root count.
	 * @return bool Whether all remaining roots are exhausted.
	 */
	private function all_remaining_exhausted( string $board, int $user_id, int $remaining ): bool {
		if ( $remaining <= 0 ) {
			return false;
		}
		$attempts = $this->load_attempts( $user_id );
		$roots    = $this->privacy_repository->personal_root_page( $board, $remaining );
		if ( count( $roots ) < $remaining ) {
			return false;
		}
		foreach ( $roots as $root ) {
			$root_id = (int) ( $root['id'] ?? 0 );
			if ( ( $attempts[ $root_id ] ?? 0 ) < self::MAX_ATTEMPTS ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Transient key for a user's recorded attempts.
	 *
	 * @param int $user_id Deleted member.
	 * @return string Transient key.
	 */
	private function attempts_key( int $user_id ): string {
		return 'pandatask_retire_attempts_' . $user_id;
	}

	/**
	 * Keep another member's private working note as their own private
	 * knowledge note before the task cascade removes the working note.
	 *
	 * Server-side capture as the note owner through the ordinary note
	 * writer; the deterministic capture ID makes a retry replay instead
	 * of duplicating. A failed capture returns false so the caller does
	 * not delete the task: the cascade must never delete a working note
	 * that was not preserved.
	 *
	 * @param int    $task_id Task about to be deleted.
	 * @param string $task_name Task name for the preserved title.
	 * @param int    $user_id Deleted member.
	 * @return bool Whether there is no other-owned note, or it was preserved.
	 */
	private function preserve_other_private_note( int $task_id, string $task_name, int $user_id ): bool {
		$note = $this->private_notes->findNoteByTaskId( $task_id );
		if ( null === $note ) {
			return true;
		}
		$owner_id = (int) ( $note->owner_user_id ?? 0 );
		if ( $owner_id <= 0 || $owner_id === $user_id || false === get_userdata( $owner_id ) ) {
			return true;
		}
		$name  = trim( $task_name );
		$title = '' !== $name
			? sprintf(
				/* translators: %s: task name. */
				__( '%s (preserved working note)', 'pandatask' ),
				mb_substr( $name, 0, 200 )
			)
			: __( 'Preserved working note', 'pandatask' );
		$result = $this->note_writer->capture(
			array(
				'scope'          => 'private',
				'capture_id'     => 'account-deletion-preserve-' . $task_id . '-' . $owner_id,
				'title'          => $title,
				'content'        => (string) ( $note->content ?? '' ),
				'content_format' => 'plain',
				'origin'         => 'import',
			),
			$owner_id
		);
		return ! is_wp_error( $result );
	}

	/**
	 * Remove projects, categories and custom statuses scoped to the board.
	 *
	 * System statuses cannot be deleted through the status service and
	 * are left in place; there is no board-settings table in the schema
	 * (board caches are transients invalidated by the services above).
	 *
	 * @param string $board Personal board name.
	 * @throws RuntimeException On a failed removal.
	 */
	private function delete_board_structure( string $board ): void {
		$remaining = array();
		foreach ( (array) $this->project_repository->findForBoard( $board ) as $project ) {
			$project_id = (int) ( $project->id ?? 0 );
			if ( $project_id > 0 ) {
				$remaining[ $project_id ] = $project;
			}
		}
		while ( ! empty( $remaining ) ) {
			$progress   = false;
			$parent_ids = array();
			foreach ( $remaining as $project ) {
				$parent_id = (int) ( $project->parent_project_id ?? 0 );
				if ( $parent_id > 0 ) {
					$parent_ids[ $parent_id ] = true;
				}
			}
			foreach ( $remaining as $project_id => $project ) {
				unset( $project );
				if ( isset( $parent_ids[ $project_id ] ) ) {
					continue;
				}
				$result = $this->project_service->deleteProject( $project_id );
				if ( is_wp_error( $result ) || false === $result ) {
					throw new RuntimeException( 'Personal board project could not be deleted.' );
				}
				unset( $remaining[ $project_id ] );
				$progress = true;
			}
			if ( ! $progress ) {
				throw new RuntimeException( 'Personal board projects could not be deleted in order.' );
			}
		}

		foreach ( (array) $this->category_repository->findForBoard( $board ) as $category ) {
			$category_id = (int) ( $category->id ?? 0 );
			if ( $category_id <= 0 ) {
				continue;
			}
			$result = $this->category_service->deleteCategory( $category_id, $board );
			if ( is_wp_error( $result ) || false === $result ) {
				throw new RuntimeException( 'Personal board category could not be deleted.' );
			}
		}

		foreach ( (array) $this->status_repository->findForBoard( $board ) as $status ) {
			$status_key = (string) ( $status->status_key ?? '' );
			if ( '' === $status_key ) {
				continue;
			}
			$result = $this->status_service->deleteStatus( $board, $status_key );
			if ( is_wp_error( $result ) ) {
				if ( 'rest_invalid_param' === $result->get_error_code() ) {
					continue;
				}
				throw new RuntimeException( 'Personal board status could not be deleted.' );
			}
			if ( false === $result ) {
				throw new RuntimeException( 'Personal board status could not be deleted.' );
			}
		}
	}
}

<?php
/**
 * Current permissions for independent notes and their targets.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Security;

use Pandatask\Application\Task\TaskAuthorizationReadService;
use Pandatask\Domain\Note\NoteDisplayTitle;
use Pandatask\Infrastructure\Persistence\CategoryRepository;
use Pandatask\Infrastructure\Persistence\NoteAssetRepository;
use Pandatask\Infrastructure\Persistence\NoteRepository;
use Pandatask\Infrastructure\Persistence\ProjectRepository;
use Pandatask\Infrastructure\Notifications\TaskBoardUrlResolver;
use WP_Error;

/** Rechecks canonical rows; no note body or membership cache is shared. */
final class NoteAccessPolicy {
	/**
	 * Construct.
	 *
	 * @param ?NoteRepository               $notes Notes.
	 * @param ?BoardAccessPolicy            $boards Boards.
	 * @param ?TaskAccessPolicy             $tasks Tasks.
	 * @param ?TaskAuthorizationReadService $task_reader Task reader.
	 * @param ?ProjectRepository            $projects Projects.
	 * @param ?CategoryRepository           $categories Categories.
	 */
	public function __construct(
		private ?NoteRepository $notes = null,
		private ?BoardAccessPolicy $boards = null,
		private ?TaskAccessPolicy $tasks = null,
		private ?TaskAuthorizationReadService $task_reader = null,
		private ?ProjectRepository $projects = null,
		private ?CategoryRepository $categories = null
	) {
		$this->notes       = $notes ?? new NoteRepository();
		$this->boards      = $boards ?? new BoardAccessPolicy();
		$this->tasks       = $tasks ?? new TaskAccessPolicy();
		$this->task_reader = $task_reader ?? new TaskAuthorizationReadService();
		$this->projects    = $projects ?? new ProjectRepository();
		$this->categories  = $categories ?? new CategoryRepository();
	}

	/**
	 * Can read note.
	 *
	 * @param array $note Note.
	 * @param int   $actor Actor.
	 * @return bool Result.
	 */
	public function can_read_note( array $note, int $actor ): bool {
		if ( $actor <= 0 ) {
			return false;
		}
		if ( 'private' === $note['scope'] ) {
			return (int) $note['owner_user_id'] === $actor;
		}
		return 'board' === $note['scope'] && ! preg_match( '/^user_[0-9]+$/D', $note['board_name'] ) && true === $this->boards->canReadBoard( $note['board_name'], $actor );
	}

	/**
	 * Can write note.
	 *
	 * @param array $note Note.
	 * @param int   $actor Actor.
	 * @return bool Result.
	 */
	public function can_write_note( array $note, int $actor ): bool {
		if ( $actor <= 0 ) {
			return false;
		}
		if ( 'private' === $note['scope'] ) {
			return (int) $note['owner_user_id'] === $actor;
		}
		return 'board' === $note['scope'] && ! preg_match( '/^user_[0-9]+$/D', $note['board_name'] ) && true === $this->boards->canWriteBoard( $note['board_name'], $actor );
	}

	/**
	 * Can create.
	 *
	 * @param string $scope Scope.
	 * @param string $board_name Board name.
	 * @param int    $actor Actor.
	 * @return bool Result.
	 */
	public function can_create( string $scope, string $board_name, int $actor ): bool {
		return $actor > 0 && ( 'private' === $scope || ( 'board' === $scope && ! preg_match( '/^user_[0-9]+$/D', $board_name ) && true === $this->boards->canWriteBoard( $board_name, $actor ) ) );
	}

	/**
	 * Category valid.
	 *
	 * @param ?int   $category_id Category id.
	 * @param string $board_name Board name.
	 * @return bool Result.
	 */
	public function category_valid( ?int $category_id, string $board_name ): bool {
		return null === $category_id || null !== $this->categories->findByIdOnBoard( $category_id, $board_name );
	}

	/**
	 * Target summary.
	 *
	 * @param string $type Type.
	 * @param int    $id Id.
	 * @param int    $actor Actor.
	 * @param bool   $allow_trashed Allow trashed.
	 * @return ?array Result.
	 */
	public function target_summary( string $type, int $id, int $actor, bool $allow_trashed = false ): ?array {
		if ( $actor <= 0 || $id <= 0 ) {
			return null;
		}
		if ( 'note' === $type ) {
			$note = $this->notes->find_note( $id );
			if ( null === $note || ( ! $allow_trashed && null !== $note['trashed_at'] ) || ! $this->can_read_note( $note, $actor ) ) {
				return null;
			}
			$frontend_url = TaskBoardUrlResolver::resolve_note( $note['board_name'], $id );
			$name         = (string) $note['title'];
			if ( '' === trim( $name ) ) {
				$sources = array();
				$assets  = array();
				if ( '' === trim( (string) ( $note['content_text'] ?? '' ) ) ) {
					$sources = $this->notes->sources( $id );
					if ( NoteRepository::query_failed() ) {
						return null;
					}
					$has_source_title = false;
					foreach ( $sources as $source ) {
						if ( '' !== trim( (string) ( $source['title'] ?? '' ) ) ) {
							$has_source_title = true;
							break;
						}
					}
					if ( ! $has_source_title ) {
						$assets = ( new NoteAssetRepository() )->list_for_note( $id );
						if ( NoteRepository::query_failed() ) {
							return null;
						}
					}
				}
				$name = NoteDisplayTitle::for_note( $note, $sources, $assets );
			}
			return array(
				'target_type'  => 'note',
				'target_id'    => $id,
				'name'         => $name,
				'url'          => rest_url( 'pandatask/v1/notes/' . $id ),
				'frontend_url' => $frontend_url ? $frontend_url : null,
			);
		}
		if ( 'project' === $type ) {
			$project = $this->projects->findById( $id );
			if ( ! $project || true !== $this->boards->canReadBoard( $project->board_name, $actor ) ) {
				return null;
			}
			$frontend_url = TaskBoardUrlResolver::resolveProject( $project->board_name, $id );
			return array(
				'target_type'  => 'project',
				'target_id'    => $id,
				'name'         => $project->name,
				'url'          => rest_url( 'pandatask/v1/projects/' . $id ),
				'frontend_url' => $frontend_url ? $frontend_url : null,
			);
		}
		if ( 'task' === $type ) {
			if ( true !== $this->tasks->canReadTask( $id, $actor ) ) {
				return null;
			}
			$task = $this->task_reader->getTaskForAuthorization( $id );
			if ( ! $task ) {
				return null;
			}
			$frontend_url = TaskBoardUrlResolver::resolve( $task->board_name, $id );
			return array(
				'target_type'  => 'task',
				'target_id'    => $id,
				'name'         => $task->name,
				'url'          => rest_url( 'pandatask/v1/tasks/' . $id ),
				'frontend_url' => $frontend_url ? $frontend_url : null,
			);
		}
		return null;
	}

	/**
	 * Auth error.
	 *
	 * @param int $actor Actor.
	 * @return WP_Error Result.
	 */
	public static function auth_error( int $actor ): WP_Error {
		return $actor <= 0
			? new WP_Error( 'rest_not_logged_in', __( 'You must be logged in.', 'pandatask' ), array( 'status' => 401 ) )
			: new WP_Error( 'rest_forbidden', __( 'Access denied.', 'pandatask' ), array( 'status' => 403 ) );
	}

	/**
	 * Not found.
	 *
	 * @return WP_Error Result.
	 */
	public static function not_found(): WP_Error {
		return new WP_Error( 'pandatask_note_not_found', __( 'Note not found.', 'pandatask' ), array( 'status' => 404 ) );
	}

	/**
	 * Revision not found.
	 *
	 * @return WP_Error Result.
	 */
	public static function revision_not_found(): WP_Error {
		return new WP_Error( 'pandatask_note_revision_not_found', __( 'Revision not found.', 'pandatask' ), array( 'status' => 404 ) );
	}
}

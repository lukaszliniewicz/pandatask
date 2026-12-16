<?php
/**
 * Atomic, durable task creation from an independent note.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Note;

use Pandatask\Application\Security\BoardAccessPolicy;
use Pandatask\Application\Security\NoteAccessPolicy;
use Pandatask\Application\Security\TaskAccessPolicy;
use Pandatask\Application\Task\TaskMutationService;
use Pandatask\Domain\Note\NoteInput;
use Pandatask\Http\Rest\V1\Support\TaskInputNormalizer;
use Pandatask\Infrastructure\Notifications\TaskBoardUrlResolver;
use Pandatask\Infrastructure\Persistence\NoteActionRepository;
use Pandatask\Infrastructure\Persistence\NoteRepository;
use Pandatask\Infrastructure\Persistence\ProjectRepository;
use Throwable;
use WP_Error;

/** The task mutation service owns the sole transaction and notifications. */
final class NoteActionService {

	/**
	 * Construct with canonical application boundaries.
	 *
	 * @param ?NoteRepository       $notes Notes storage.
	 * @param ?NoteActionRepository $actions Durable receipts.
	 * @param ?NoteAccessPolicy     $policy Source permissions.
	 * @param ?BoardAccessPolicy    $boards Target permissions.
	 * @param ?TaskAccessPolicy     $task_policy Task read permissions.
	 * @param ?ProjectRepository    $projects Destination project checks.
	 * @param ?TaskMutationService  $mutations Task transaction owner.
	 * @param ?TaskInputNormalizer  $normalizer Canonical create normalizer.
	 * @param ?NoteReader           $reader Full note projection.
	 * @param ?NoteWriter           $writer Named graph locks.
	 */
	public function __construct(
		private ?NoteRepository $notes = null,
		private ?NoteActionRepository $actions = null,
		private ?NoteAccessPolicy $policy = null,
		private ?BoardAccessPolicy $boards = null,
		private ?TaskAccessPolicy $task_policy = null,
		private ?ProjectRepository $projects = null,
		private ?TaskMutationService $mutations = null,
		private ?TaskInputNormalizer $normalizer = null,
		private ?NoteReader $reader = null,
		private ?NoteWriter $writer = null
	) {
		$this->notes       = $notes ?? new NoteRepository();
		$this->actions     = $actions ?? new NoteActionRepository();
		$this->policy      = $policy ?? new NoteAccessPolicy( $this->notes );
		$this->boards      = $boards ?? new BoardAccessPolicy();
		$this->task_policy = $task_policy ?? new TaskAccessPolicy();
		$this->projects    = $projects ?? new ProjectRepository();
		$this->mutations   = $mutations ?? new TaskMutationService();
		$this->normalizer  = $normalizer ?? new TaskInputNormalizer();
		$this->reader      = $reader ?? new NoteReader( $this->notes, $this->policy );
		$this->writer      = $writer ?? new NoteWriter( $this->notes, $this->policy, $this->reader );
	}

	/**
	 * Create a task from explicit input, or recover a previously accepted intent.
	 *
	 * @param int   $note_id Source ID.
	 * @param array $input Explicit destination and task content.
	 * @param int   $actor Audit actor and receipt owner.
	 * @return array|WP_Error Full authorized receipt or failure.
	 */
	public function create( int $note_id, array $input, int $actor ): array|WP_Error {
		if ( $actor <= 0 ) {
			return NoteAccessPolicy::auth_error( $actor );
		}
		$intent = $this->normalize( $note_id, $input );
		if ( is_wp_error( $intent ) ) {
			return $intent;
		}
		$json = wp_json_encode( $intent, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) ) {
			return NoteRepository::storage_error();
		}
		$digest = hash( 'sha256', $json );
		try {
			return $this->writer->with_graph_locks(
				function () use ( $intent, $actor, $digest ): array|WP_Error {
					$receipt = $this->actions->find_capture( $actor, $intent['capture_id'] );
					if ( is_wp_error( $receipt ) ) {
						return $receipt;
					}
					if ( null !== $receipt ) {
						if ( ! hash_equals( $receipt['capture_hash'], $digest ) ) {
							return new WP_Error( 'pandatask_note_capture_conflict', __( 'This capture key was used with different input.', 'pandatask' ), array( 'status' => 409 ) );
						}
						return $this->result( (int) $receipt['note_id'], (int) $receipt['task_id'], $actor, true );
					}
					$source = $this->source( $intent['note_id'], $actor );
					if ( is_wp_error( $source ) ) {
						return $source;
					}
					if ( null !== $source['trashed_at'] ) {
						return NoteInput::invalid( 'note_id' );
					}
					$destination = $this->destination( $intent, $actor );
					if ( is_wp_error( $destination ) ) {
						return $destination;
					}
					$data = $this->normalizer->buildCreateData( $intent['board_name'], $intent );
					if ( is_wp_error( $data ) ) {
						return $data;
					}
					// The enclosing writer already holds dependency then hierarchy locks.
					unset( $data['predecessors'] );
					$data['capture_source'] = 'note';
					$capture_url            = TaskBoardUrlResolver::resolve_note( $source['board_name'], $intent['note_id'] );
					$data['capture_url']    = $capture_url ? $capture_url : null;
					$task_id                = $this->mutations->createTask(
						$data,
						array(
							'actor_id'      => $actor,
							'before_commit' => function ( int $task_id, int $audit_actor ) use ( $intent, $digest ): bool|WP_Error {
								return $this->attach( $intent, $task_id, $audit_actor, $digest );
							},
						)
					);
					return is_wp_error( $task_id ) ? $task_id : $this->result( $intent['note_id'], (int) $task_id, $actor, false );
				}
			);
		} catch ( Throwable $exception ) {
			return NoteRepository::storage_error();
		}
	}

	/**
	 * Persist the source mutation inside the already open task transaction.
	 *
	 * @param array  $intent Normalized explicit intent.
	 * @param int    $task_id Created task.
	 * @param int    $actor Audit actor.
	 * @param string $digest Intent digest.
	 * @return bool|WP_Error Whether the transaction may commit.
	 */
	private function attach( array $intent, int $task_id, int $actor, string $digest ): bool|WP_Error {
		$note = $this->source( $intent['note_id'], $actor, true );
		if ( is_wp_error( $note ) ) {
			return $note;
		}
		if ( (int) $note['version'] !== $intent['expected_version'] ) {
			return new WP_Error(
				'pandatask_note_conflict',
				__( 'The note changed. Reload before retrying.', 'pandatask' ),
				array(
					'status'          => 409,
					'current_version' => (int) $note['version'],
				)
			);
		}
		if ( null !== $note['trashed_at'] ) {
			return NoteInput::invalid( 'note_id' );
		}
		$destination = $this->destination( $intent, $actor );
		if ( is_wp_error( $destination ) ) {
			return $destination;
		}
		$references = $this->notes->references( $intent['note_id'] );
		if ( NoteRepository::query_failed() ) {
			return NoteRepository::storage_error();
		}
		if ( count( array_filter( $references, static fn( array $ref ): bool => 'related' === $ref['relation_type'] ) ) >= 100 ) {
			return NoteInput::invalid( 'references' );
		}
		if ( ! $this->notes->add_reference( $intent['note_id'], 'task', $task_id, 'related', $actor ) || ! $this->notes->update_note( $intent['note_id'], array(), $actor ) || ! $this->notes->record_revision( $intent['note_id'], $actor, $intent['origin'], 'task_created' ) || ! $this->actions->insert( $intent['note_id'], $actor, $intent['capture_id'], $digest, $task_id ) ) {
			return NoteRepository::storage_error();
		}
		return true;
	}

	/**
	 * Load current source permission with an optional transaction row lock.
	 *
	 * @param int  $id Source ID.
	 * @param int  $actor Actor ID.
	 * @param bool $lock Whether to lock the row.
	 * @return array|WP_Error Canonical source or error.
	 */
	private function source( int $id, int $actor, bool $lock = false ): array|WP_Error {
		$note = $lock ? $this->notes->lock_note( $id ) : $this->notes->find_note( $id );
		if ( NoteRepository::query_failed() ) {
			return NoteRepository::storage_error();
		}
		if ( null === $note ) {
			return NoteAccessPolicy::not_found();
		}
		$allowed = $this->policy->can_write_note( $note, $actor );
		if ( NoteRepository::query_failed() ) {
			return NoteRepository::storage_error();
		}
		return $allowed ? $note : NoteAccessPolicy::auth_error( $actor );
	}

	/**
	 * Recheck target board and project membership under the hierarchy lock.
	 *
	 * @param array $intent Normalized intent.
	 * @param int   $actor Actor ID.
	 * @return bool|WP_Error Authorization result.
	 */
	private function destination( array $intent, int $actor ): bool|WP_Error {
		$allowed = $this->boards->canWriteBoard( $intent['board_name'], $actor );
		if ( NoteRepository::query_failed() ) {
			return NoteRepository::storage_error();
		}
		if ( true !== $allowed ) {
			return is_wp_error( $allowed ) ? $allowed : NoteAccessPolicy::auth_error( $actor );
		}
		if ( null !== $intent['project_id'] ) {
			$valid = $this->projects->existsOnBoard( $intent['project_id'], $intent['board_name'] );
			if ( NoteRepository::query_failed() ) {
				return NoteRepository::storage_error();
			}
			if ( ! $valid ) {
				return NoteInput::invalid( 'project_id' );
			}
		}
		return true;
	}

	/**
	 * Read an accepted result using current source and task permissions.
	 *
	 * The task is deliberately a lightweight authoritative receipt containing
	 * id, name, board_name and frontend_url; the note remains the full projection.
	 *
	 * @param int  $note_id Source ID.
	 * @param int  $task_id Task ID.
	 * @param int  $actor Actor ID.
	 * @param bool $replayed Whether the receipt already existed.
	 * @return array|WP_Error Complete current receipt.
	 */
	private function result( int $note_id, int $task_id, int $actor, bool $replayed ): array|WP_Error {
		$source = $this->source( $note_id, $actor );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$allowed = $this->task_policy->canReadTask( $task_id, $actor );
		if ( NoteRepository::query_failed() ) {
			return NoteRepository::storage_error();
		}
		if ( true !== $allowed ) {
			return is_wp_error( $allowed ) ? $allowed : NoteAccessPolicy::auth_error( $actor );
		}
		$task = $this->actions->task_receipt( $task_id );
		if ( is_wp_error( $task ) ) {
			return $task;
		}
		$frontend_url         = TaskBoardUrlResolver::resolve( $task['board_name'], $task_id );
		$task['frontend_url'] = $frontend_url ? $frontend_url : null;
		$note                 = $this->reader->get_note( $note_id, $actor );
		return is_wp_error( $note ) ? $note : array(
			'note'      => $note['note'],
			'task'      => $task,
			'persisted' => true,
			'replayed'  => $replayed,
		);
	}

	/**
	 * Bound and normalize only the explicitly supplied task intent.
	 *
	 * @param int   $note_id Source ID.
	 * @param array $input Raw explicit intent.
	 * @return array|WP_Error Stable digest input or validation error.
	 */
	private function normalize( int $note_id, array $input ): array|WP_Error {
		if ( array_diff( array_keys( $input ), array( 'expected_version', 'capture_id', 'board_name', 'name', 'description', 'project_id', 'priority', 'deadline', 'origin' ) ) ) {
			return NoteInput::invalid( 'input' );
		}
		if ( $note_id <= 0 || ! is_int( $input['expected_version'] ?? null ) || $input['expected_version'] <= 0 ) {
			return NoteInput::invalid( 'expected_version' );
		}
		if ( ! is_string( $input['capture_id'] ?? null ) || ! preg_match( '/^[A-Za-z0-9._:-]{8,128}$/D', $input['capture_id'] ) ) {
			return NoteInput::invalid( 'capture_id' );
		}
		$board = $input['board_name'] ?? null;
		if ( ! is_string( $board ) || '' === $board || strlen( $board ) > 191 || sanitize_key( $board ) !== $board ) {
			return NoteInput::invalid( 'board_name' );
		}
		foreach ( array(
			'name'        => 255,
			'description' => 100000,
		) as $field => $maximum ) {
			$value = $input[ $field ] ?? ( 'description' === $field && ! array_key_exists( $field, $input ) ? '' : null );
			if ( ! is_string( $value ) || 1 !== preg_match( '//u', $value ) || preg_match_all( '/./us', $value ) > $maximum ) {
				return NoteInput::invalid( $field );
			}
		}
		$project  = $input['project_id'] ?? null;
		$priority = array_key_exists( 'priority', $input ) ? $input['priority'] : 5;
		$deadline = $input['deadline'] ?? null;
		$origin   = array_key_exists( 'origin', $input ) ? $input['origin'] : 'user';
		if ( null !== $project && ( ! is_int( $project ) || $project <= 0 ) ) {
			return NoteInput::invalid( 'project_id' );
		}
		if ( ! is_int( $priority ) || $priority < 1 || $priority > 10 ) {
			return NoteInput::invalid( 'priority' );
		}
		if ( ! in_array( $origin, array( 'user', 'agent', 'import' ), true ) ) {
			return NoteInput::invalid( 'origin' );
		}
		if ( null !== $deadline && ( ! is_string( $deadline ) || ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $deadline ) ) ) {
			return NoteInput::invalid( 'deadline' );
		}
		$data = $this->normalizer->buildCreateData( $board, $input );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return array(
			'note_id'          => $note_id,
			'expected_version' => $input['expected_version'],
			'capture_id'       => $input['capture_id'],
			'board_name'       => $data['board_name'],
			'name'             => $data['name'],
			'description'      => $data['description'],
			'project_id'       => $data['project_id'],
			'priority'         => $data['priority'],
			'deadline'         => $data['deadline'],
			'origin'           => $origin,
		);
	}
}

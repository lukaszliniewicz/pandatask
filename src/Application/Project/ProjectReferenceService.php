<?php

namespace Pandatask\Application\Project;

use Pandatask\Application\Board\BoardService;
use Pandatask\Application\Security\BoardAccessPolicy;
use Pandatask\Application\Security\TaskAccessPolicy;
use Pandatask\Application\Task\TaskService;
use Pandatask\Application\Task\TaskStatusService;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\ProjectReferenceRepository;
use WP_Error;

/**
 * Project workspace/reference application service.
 *
 * A project reference never becomes a second task.  The service keeps the
 * project_task_references table deliberately small and obtains all task
 * details from the canonical tasks/task_relationships tables.
 */
final class ProjectReferenceService {

	private $repository;
	private $task_service;
	private $task_access_policy;
	private $board_access_policy;
	private $project_service;

	/**
	 * Workspace projection reader sharing this service's dependencies.
	 *
	 * @var ProjectWorkspaceReader
	 */
	private $workspace_reader;

	public function __construct( $repository = null, $task_service = null, $task_access_policy = null, $board_access_policy = null, $board_service = null, $project_service = null, $status_service = null ) {
		$this->repository          = $repository ? $repository : new ProjectReferenceRepository();
		$this->task_service        = $task_service ? $task_service : new TaskService();
		$this->task_access_policy  = $task_access_policy ? $task_access_policy : new TaskAccessPolicy( $this->task_service );
		$this->board_access_policy = $board_access_policy ? $board_access_policy : new BoardAccessPolicy();
		$board_service             = $board_service ? $board_service : new BoardService();
		$this->project_service     = $project_service ? $project_service : new ProjectService();
		$status_service            = $status_service ? $status_service : new TaskStatusService();
		$this->workspace_reader    = new ProjectWorkspaceReader(
			$this->repository,
			$this->task_service,
			$this->task_access_policy,
			$this->board_access_policy,
			$board_service,
			$status_service
		);
	}

	public function getWorkspace( $project_id, $actor_id = null ) {
		$actor_id = $this->actorId( $actor_id );
		$project  = $this->project( $project_id, false, $actor_id );

		if ( is_wp_error( $project ) ) {
			return $project;
		}

		return $this->workspace_reader->get_workspace( $project, $actor_id );
	}

	public function listReferences( $project_id, $actor_id = null ) {
		$workspace = $this->getWorkspace( $project_id, $actor_id );
		if ( is_wp_error( $workspace ) ) {
			return $workspace;
		}

		return array(
			'references' => $workspace['references'],
			'counts'     => $workspace['counts'],
		);
	}

	public function createReference( $project_id, array $data, $actor_id = null ) {
		$actor_id = $this->actorId( $actor_id );
		$project = $this->project( $project_id, true, $actor_id );
		if ( is_wp_error( $project ) ) {
			return $project;
		}

		$relation_type = sanitize_key( $data['relation_type'] ?? '' );
		if ( 'dependency' === $relation_type ) {
			return $this->createDependency( (int) $project->id, $data, $actor_id );
		}
		if ( ! in_array( $relation_type, array( 'included', 'related' ), true ) ) {
			return $this->error( 'rest_invalid_reference_type', __( 'relation_type must be included, related, or dependency.', 'pandatask' ), 422 );
		}

		$task_id = absint( $data['task_id'] ?? 0 );
		if ( $task_id <= 0 ) {
			return $this->error( 'rest_missing_task', __( 'task_id is required.', 'pandatask' ), 422 );
		}

		$task = $this->repository->findTask( $task_id );
		if ( ! $task ) {
			return $this->error( 'rest_task_not_found', __( 'The referenced task could not be found.', 'pandatask' ), 404 );
		}
		$read_permission = $this->task_access_policy->canReadTask( $task_id, $actor_id );
		if ( true !== $read_permission ) {
			return $this->error( 'rest_reference_task_forbidden', __( 'You cannot read the referenced task.', 'pandatask' ), 403 );
		}
		if ( (int) ( $task->project_id ?? 0 ) === (int) $project->id ) {
			return $this->error( 'rest_reference_native_task', __( 'A task already native to this project cannot be added as a reference.', 'pandatask' ), 422 );
		}
		if ( $this->repository->findAssociationByTask( (int) $project->id, $task_id ) ) {
			return $this->error( 'rest_reference_exists', __( 'This task is already referenced by the project.', 'pandatask' ), 409 );
		}

		$reference_id = $this->repository->createAssociation( (int) $project->id, $task_id, $relation_type, $actor_id );
		if ( ! $reference_id ) {
			return $this->error( 'rest_reference_exists', __( 'This task is already referenced by the project.', 'pandatask' ), 409 );
		}

		return $this->referenceFromWorkspace( (int) $project->id, 'reference-' . $reference_id, $actor_id );
	}

	public function updateReference( $project_id, $reference_key, array $data, $actor_id = null ) {
		$actor_id = $this->actorId( $actor_id );
		$project = $this->project( $project_id, true, $actor_id );
		if ( is_wp_error( $project ) ) {
			return $project;
		}
		$parsed = $this->parseReferenceKey( $reference_key );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		if ( 'dependency' === $parsed['type'] ) {
			return $this->error( 'rest_dependency_immutable', __( 'Waiting-on tasks can only be changed by removing and re-adding them.', 'pandatask' ), 422 );
		}
		$relation_type = sanitize_key( $data['relation_type'] ?? '' );
		if ( ! in_array( $relation_type, array( 'included', 'related' ), true ) ) {
			return $this->error( 'rest_invalid_reference_type', __( 'relation_type must be included or related.', 'pandatask' ), 422 );
		}
		$reference = $this->repository->findAssociation( (int) $project->id, $parsed['id'] );
		if ( ! $reference ) {
			return $this->error( 'rest_reference_not_found', __( 'Reference not found in this project.', 'pandatask' ), 404 );
		}
		if ( false === $this->repository->updateAssociation( (int) $project->id, $parsed['id'], $relation_type ) ) {
			return $this->error( 'rest_reference_update_failed', __( 'The project reference could not be updated.', 'pandatask' ), 500 );
		}

		return $this->referenceFromWorkspace( (int) $project->id, 'reference-' . $parsed['id'], $actor_id );
	}

	public function deleteReference( $project_id, $reference_key, $actor_id = null ) {
		$actor_id = $this->actorId( $actor_id );
		$project = $this->project( $project_id, true, $actor_id );
		if ( is_wp_error( $project ) ) {
			return $project;
		}
		$parsed = $this->parseReferenceKey( $reference_key );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		if ( 'reference' === $parsed['type'] ) {
			$deleted = $this->repository->deleteAssociation( (int) $project->id, $parsed['id'] );
			if ( ! $deleted ) {
				return $this->error( 'rest_reference_not_found', __( 'Reference not found in this project.', 'pandatask' ), 404 );
			}
			return true;
		}

		$relationship = $this->repository->findRelationship( $parsed['id'] );
		if ( ! is_object( $relationship ) || ! isset( $relationship->id ) ) {
			return $this->error( 'rest_dependency_not_found', __( 'Waiting-on task not found.', 'pandatask' ), 404 );
		}
		$successor = $this->repository->findTask( (int) $relationship->task_id );
		if ( ! $successor || (int) ( $successor->project_id ?? 0 ) !== (int) $project->id || (int) $successor->archived ) {
			return $this->error( 'rest_dependency_not_found', __( 'Waiting-on task not found in this project.', 'pandatask' ), 404 );
		}
		$update_permission = $this->task_access_policy->canUpdateTask( (int) $successor->id, $actor_id );
		if ( true !== $update_permission ) {
			return $update_permission;
		}
		$predecessor_permission = $this->task_access_policy->canReadTask( (int) $relationship->predecessor_id, $actor_id );
		if ( true !== $predecessor_permission ) {
			return $this->error( 'rest_dependency_predecessor_forbidden', __( 'You cannot read the task this project task waits on.', 'pandatask' ), 403 );
		}

		if ( ! DatabaseContext::acquireDependencyGraphLock() ) {
			return $this->dependencyGraphLockError();
		}

		try {
			$predecessors = $this->readablePredecessorIds(
				array_diff(
					$this->repository->findPredecessorIds( (int) $successor->id ),
					array( (int) $relationship->predecessor_id )
				),
				$actor_id
			);
			$result = $this->task_service->updateTask( (int) $successor->id, array( 'predecessors' => $predecessors ), '', $actor_id );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( true !== $result ) {
				return $this->error( 'rest_dependency_update_failed', __( 'The waiting-on task could not be removed.', 'pandatask' ), 500 );
			}

			return true;
		} finally {
			DatabaseContext::releaseDependencyGraphLock();
		}
	}

	public function exportReferences( $project_id, $actor_id = null ) {
		$actor_id = $this->actorId( $actor_id );
		$workspace = $this->getWorkspace( $project_id, $actor_id );
		if ( is_wp_error( $workspace ) ) {
			return $workspace;
		}
		$references = array();
		$omitted = 0;
		foreach ( $workspace['references'] as $reference ) {
			if ( ! empty( $reference['restricted'] ) ) {
				$omitted++;
				continue;
			}
			if ( 'dependency' === $reference['relation_type'] ) {
				if ( ! isset( $reference['predecessor_task_id'], $reference['successor_task_id'] ) ) {
					$omitted++;
					continue;
				}
				$references[] = array(
					'relation_type'       => 'dependency',
					'predecessor_task_id' => (int) $reference['predecessor_task_id'],
					'successor_task_id'   => (int) $reference['successor_task_id'],
				);
			} elseif ( isset( $reference['task_id'] ) ) {
				$references[] = array(
					'relation_type' => $reference['relation_type'],
					'task_id'       => (int) $reference['task_id'],
				);
			} else {
				$omitted++;
			}
		}

		return array(
			'version'            => 1,
			'references'         => $references,
			'omitted_restricted' => $omitted,
		);
	}

	public function importReferences( $project_id, array $payload, $actor_id = null ) {
		$actor_id = $this->actorId( $actor_id );
		if ( 1 !== (int) ( $payload['version'] ?? 0 ) || ! is_array( $payload['references'] ?? null ) ) {
			return $this->error( 'rest_invalid_import', __( 'Import requires version 1 and a references array.', 'pandatask' ), 422 );
		}
		if ( count( $payload['references'] ) > 500 ) {
			return $this->error( 'rest_import_too_large', __( 'Imports are limited to 500 references.', 'pandatask' ), 422 );
		}
		$project = $this->project( $project_id, true, $actor_id );
		if ( is_wp_error( $project ) ) {
			return $project;
		}

		$created = 0;
		$skipped = 0;
		$errors = array();
		foreach ( array_values( $payload['references'] ) as $index => $item ) {
			if ( ! is_array( $item ) ) {
				$errors[] = array( 'index' => $index, 'code' => 'rest_invalid_reference', 'message' => __( 'Reference entry must be an object.', 'pandatask' ) );
				continue;
			}
			$result = $this->createReference( (int) $project->id, $item, $actor_id );
			if ( ! is_wp_error( $result ) ) {
				$created++;
				continue;
			}
			$status = (int) ( $result->get_error_data()['status'] ?? 422 );
			if ( in_array( $status, array( 403, 404 ), true ) ) {
				$skipped++;
				continue;
			}
			$errors[] = array(
				'index'   => $index,
				'code'    => $result->get_error_code(),
				'message' => $result->get_error_message(),
			);
		}

		return array( 'created' => $created, 'skipped' => $skipped, 'errors' => $errors );
	}

	private function createDependency( $project_id, array $data, $actor_id ) {
		$predecessor_id = absint( $data['predecessor_task_id'] ?? 0 );
		$successor_id   = absint( $data['successor_task_id'] ?? 0 );
		if ( $predecessor_id <= 0 || $successor_id <= 0 ) {
			return $this->error( 'rest_missing_dependency_endpoint', __( 'predecessor_task_id and successor_task_id are required.', 'pandatask' ), 422 );
		}
		if ( $predecessor_id === $successor_id ) {
			return $this->error( 'rest_dependency_self_reference', __( 'A task cannot wait on itself.', 'pandatask' ), 422 );
		}
		$successor = $this->repository->findTask( $successor_id );
		$predecessor = $this->repository->findTask( $predecessor_id );
		if ( ! $successor || ! $predecessor ) {
			return $this->error( 'rest_task_not_found', __( 'The task waited on could not be found.', 'pandatask' ), 404 );
		}
		if ( (int) ( $successor->project_id ?? 0 ) !== $project_id || (int) $successor->archived ) {
			return $this->error( 'rest_dependency_successor_invalid', __( 'The task that waits must be an active task in this project.', 'pandatask' ), 422 );
		}
		$update_permission = $this->task_access_policy->canUpdateTask( $successor_id, $actor_id );
		if ( true !== $update_permission ) {
			return $update_permission;
		}
		$read_permission = $this->task_access_policy->canReadTask( $predecessor_id, $actor_id );
		if ( true !== $read_permission ) {
			return $this->error( 'rest_dependency_predecessor_forbidden', __( 'You cannot read the task this project task waits on.', 'pandatask' ), 403 );
		}
		if ( (int) ( $predecessor->project_id ?? 0 ) === $project_id ) {
			return $this->error( 'rest_dependency_predecessor_native', __( 'The task waited on must be external to this project.', 'pandatask' ), 422 );
		}
		if ( ! DatabaseContext::acquireDependencyGraphLock() ) {
			return $this->dependencyGraphLockError();
		}

		try {
			if ( $this->repository->findRelationshipByEndpoints( $successor_id, $predecessor_id ) ) {
				return $this->error( 'rest_dependency_exists', __( 'This waiting-on task already exists.', 'pandatask' ), 409 );
			}

			$predecessors = $this->readablePredecessorIds(
				$this->repository->findPredecessorIds( $successor_id ),
				$actor_id
			);
			$predecessors[] = $predecessor_id;
			$predecessors = array_values( array_unique( array_map( 'absint', $predecessors ) ) );
			$result = $this->task_service->updateTask( $successor_id, array( 'predecessors' => $predecessors ), '', $actor_id );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( true !== $result ) {
				return $this->error( 'rest_dependency_update_failed', __( 'The waiting-on task could not be created.', 'pandatask' ), 500 );
			}
			$relationship_id = method_exists( $this->repository, 'findRelationshipIdByEndpoints' )
				? (int) $this->repository->findRelationshipIdByEndpoints( $successor_id, $predecessor_id )
				: 0;
			if ( $relationship_id <= 0 ) {
				return $this->error( 'rest_dependency_update_failed', __( 'The waiting-on task could not be created.', 'pandatask' ), 500 );
			}

			return $this->referenceFromWorkspace( $project_id, 'dependency-' . $relationship_id, $actor_id );
		} finally {
			DatabaseContext::releaseDependencyGraphLock();
		}
	}

	/**
	 * Return only predecessor IDs whose canonical tasks the actor may inspect.
	 * TaskMutationService preserves any omitted opaque existing relationships.
	 *
	 * @param array<int,mixed> $predecessor_ids
	 * @return array<int,int>
	 */
	private function readablePredecessorIds( $predecessor_ids, $actor_id ) {
		$readable = array();

		foreach ( array_values( array_unique( array_filter( array_map( 'absint', (array) $predecessor_ids ) ) ) ) as $predecessor_id ) {
			if ( true === $this->task_access_policy->canReadTask( $predecessor_id, $actor_id ) ) {
				$readable[] = $predecessor_id;
			}
		}

		return $readable;
	}

	private function referenceFromWorkspace( $project_id, $reference_key, $actor_id ) {
		$workspace = $this->getWorkspace( $project_id, $actor_id );
		if ( is_wp_error( $workspace ) ) {
			return $workspace;
		}
		foreach ( $workspace['references'] as $reference ) {
			if ( $reference_key === $reference['reference_key'] ) {
				return $reference;
			}
		}
		return $this->error( 'rest_reference_not_found', __( 'Reference not found in this project.', 'pandatask' ), 404 );
	}

	private function parseReferenceKey( $reference_key ) {
		$reference_key = sanitize_text_field( (string) $reference_key );
		if ( ! preg_match( '/^(reference|dependency)-(\d+)$/', $reference_key, $matches ) ) {
			return $this->error( 'rest_invalid_reference_key', __( 'Reference key must be reference-N or dependency-N.', 'pandatask' ), 422 );
		}
		if ( (int) $matches[2] <= 0 ) {
			return $this->error( 'rest_invalid_reference_key', __( 'Reference key must use a positive numeric ID.', 'pandatask' ), 422 );
		}
		return array( 'type' => $matches[1], 'id' => (int) $matches[2] );
	}

	private function project( $project_id, $manage = false, $actor_id = 0 ) {
		$project = method_exists( $this->project_service, 'getProjectUncached' )
			? $this->project_service->getProjectUncached( (int) $project_id )
			: $this->repository->findProject( (int) $project_id );
		if ( ! $project ) {
			return $this->error( 'rest_project_not_found', __( 'Project not found.', 'pandatask' ), 404 );
		}
		if ( $manage ) {
			$permission = $this->board_access_policy->canManageBoard( $project->board_name, $actor_id );
		} else {
			$permission = $this->board_access_policy->canReadBoard( $project->board_name, $actor_id );
		}
		if ( true !== $permission ) {
			return $permission;
		}
		return $project;
	}

	private function actorId( $actor_id ) {
		return null === $actor_id ? (int) get_current_user_id() : (int) $actor_id;
	}

	private function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	private function dependencyGraphLockError() {
		return $this->error(
			'pandatask_dependency_graph_unavailable',
			__( 'Waiting-on tasks are being updated. Please try again.', 'pandatask' ),
			503
		);
	}
}

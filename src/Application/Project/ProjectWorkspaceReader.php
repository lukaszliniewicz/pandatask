<?php
/**
 * Project workspace reader implementation.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Project;

use Pandatask\Infrastructure\Notifications\TaskBoardUrlResolver;

/**
 * Reads and assembles a project workspace from canonical task and reference data.
 */
final class ProjectWorkspaceReader {

	/**
	 * Repository used to read project and task data.
	 *
	 * @var object
	 */
	private $repository;
	/**
	 * Task service used to calculate external blocked state.
	 *
	 * @var object
	 */
	private $task_service;
	/**
	 * Policy used to filter task rows.
	 *
	 * @var object
	 */
	private $task_access_policy;
	/**
	 * Policy used to decorate the authorized project.
	 *
	 * @var object
	 */
	private $board_access_policy;
	/**
	 * Service used to obtain board display names.
	 *
	 * @var object
	 */
	private $board_service;
	/**
	 * Service used to obtain custom status definitions.
	 *
	 * @var object
	 */
	private $status_service;

	/**
	 * Status definitions cached for this reader lifetime.
	 *
	 * @var array<string,array<string,array>>
	 */
	private $status_definition_cache = array();

	/**
	 * Store the dependencies shared with the owning project reference service.
	 *
	 * @param mixed $repository Project reference repository.
	 * @param mixed $task_service Task service.
	 * @param mixed $task_access_policy Task access policy.
	 * @param mixed $board_access_policy Board access policy.
	 * @param mixed $board_service Board service.
	 * @param mixed $status_service Task status service.
	 */
	public function __construct( $repository, $task_service, $task_access_policy, $board_access_policy, $board_service, $status_service ) {
		$this->repository          = $repository;
		$this->task_service        = $task_service;
		$this->task_access_policy  = $task_access_policy;
		$this->board_access_policy = $board_access_policy;
		$this->board_service       = $board_service;
		$this->status_service      = $status_service;
	}

	/**
	 * Assemble a workspace after the owning service has authorized the project.
	 *
	 * @param object $project Authorized project object.
	 * @param int    $actor_id Authorized actor ID.
	 * @return array Workspace payload.
	 */
	public function get_workspace( $project, $actor_id ) {
		$project_id  = (int) $project->id;
		$native_rows = (array) $this->repository->findNativeTasks( $project_id );
		$native_ids  = array();
		$nodes       = array();
		$nodes_by_id = array();
		$rows_by_id  = array();

		foreach ( $native_rows as $row ) {
			$task_id                 = (int) $row->id;
			$native_ids[ $task_id ]  = true;
			$rows_by_id[ $task_id ]  = $row;
			$nodes_by_id[ $task_id ] = count( $nodes );
			$nodes[]                 = $this->native_node( $row );
		}

		$associations      = (array) $this->repository->findAssociations( $project_id );
		$relationships     = (array) $this->repository->findWorkspaceRelationships( $project_id );
		$external_task_ids = array();
		foreach ( $associations as $association ) {
			$external_task_ids[] = (int) $association->task_id;
		}
		foreach ( $relationships as $relationship ) {
			$external_task_ids[] = (int) $relationship->task_id;
			$external_task_ids[] = (int) $relationship->predecessor_id;
		}
		$task_rows = method_exists( $this->repository, 'findTasksByIds' )
			? $this->repository->findTasksByIds( $external_task_ids )
			: array();
		if ( ! method_exists( $this->repository, 'findTasksByIds' ) ) {
			foreach ( array_values( array_unique( array_filter( array_map( 'absint', $external_task_ids ) ) ) ) as $external_task_id ) {
				$task = $this->repository->findTask( $external_task_id );
				if ( $task ) {
					$task_rows[] = $task;
				}
			}
		}
		foreach ( (array) $task_rows as $task ) {
			$rows_by_id[ (int) $task->id ] = $task;
		}
		$references   = array();
		$dependencies = array();

		foreach ( $associations as $association ) {
			$task_id = (int) $association->task_id;
			$task    = $rows_by_id[ $task_id ] ?? null;

			// Invalid/orphaned rows are repaired at activation.  Do not turn
			// one into a fabricated restricted task if it is encountered
			// during a concurrent repair.
			if ( ! $task ) {
				continue;
			}

			$relation_type = sanitize_key( $association->relation_type ?? '' );
			if ( ! in_array( $relation_type, array( 'included', 'related' ), true ) ) {
				continue;
			}
			$endpoint = $this->workspace_endpoint(
				$task,
				$task_id,
				$relation_type,
				'reference-' . (int) $association->id,
				$actor_id,
				$native_ids,
				$rows_by_id,
				$nodes,
				$nodes_by_id
			);

			if ( ! $endpoint['key'] ) {
				continue;
			}

			$reference = array(
				'reference_key' => 'reference-' . (int) $association->id,
				'relation_type' => $relation_type,
				'task_key'      => $endpoint['key'],
				'task_id'       => null,
				'restricted'    => $endpoint['restricted'],
			);
			if ( ! $endpoint['restricted'] ) {
				$reference['task_id'] = $task_id;
			}
			$references[] = $reference;
		}

		foreach ( $relationships as $relationship ) {
			$successor_id   = (int) $relationship->task_id;
			$predecessor_id = (int) $relationship->predecessor_id;
			$successor      = $rows_by_id[ $successor_id ] ?? null;
			$predecessor    = $rows_by_id[ $predecessor_id ] ?? null;

			if ( ! $successor || ! $predecessor ) {
				continue;
			}

			$successor_native   = isset( $native_ids[ $successor_id ] );
			$predecessor_native = isset( $native_ids[ $predecessor_id ] );

			if ( ! $successor_native && ! $predecessor_native ) {
				continue;
			}

			$is_external = $this->is_external_dependency( $successor, $predecessor, $project_id );
			if ( ! $is_external && ( ! $successor_native || ! $predecessor_native ) ) {
				// Archived tasks in the target project are not workspace
				// nodes. They are not external references either.
				continue;
			}
			$predecessor_endpoint = $this->workspace_endpoint(
				$predecessor,
				$predecessor_id,
				'dependency',
				'dependency-' . (int) $relationship->id . '-predecessor',
				$actor_id,
				$native_ids,
				$rows_by_id,
				$nodes,
				$nodes_by_id
			);
			$successor_endpoint   = $this->workspace_endpoint(
				$successor,
				$successor_id,
				'dependency',
				'dependency-' . (int) $relationship->id . '-successor',
				$actor_id,
				$native_ids,
				$rows_by_id,
				$nodes,
				$nodes_by_id
			);

			if ( ! $predecessor_endpoint['key'] || ! $successor_endpoint['key'] ) {
				continue;
			}

			if ( isset( $nodes_by_id[ $successor_id ] ) && ! in_array( $predecessor_endpoint['key'], $nodes[ $nodes_by_id[ $successor_id ] ]['predecessor_keys'], true ) ) {
				$nodes[ $nodes_by_id[ $successor_id ] ]['predecessor_keys'][] = $predecessor_endpoint['key'];
			}

			$dependencies[] = array(
				'reference_key'   => 'dependency-' . (int) $relationship->id,
				'relationship_id' => (int) $relationship->id,
				'predecessor_key' => $predecessor_endpoint['key'],
				'successor_key'   => $successor_endpoint['key'],
				'is_external'     => $is_external,
				'is_restricted'   => $predecessor_endpoint['restricted'] || $successor_endpoint['restricted'],
			);

			// Project references contain only cross-project/board edges.
			// Native same-project edges remain available in dependencies but
			// are intentionally absent from references.
			// Only an external predecessor waiting on a native project task
			// is a mutable project reference.  The reverse orientation remains
			// visible in the workspace graph but cannot be edited/exported
			// through this project's reference API.
			if ( $is_external && $successor_native ) {
				$reference = array(
					'reference_key'       => 'dependency-' . (int) $relationship->id,
					'relation_type'       => 'dependency',
					'predecessor_key'     => $predecessor_endpoint['key'],
					'successor_key'       => $successor_endpoint['key'],
					'predecessor_task_id' => null,
					'successor_task_id'   => null,
					'restricted'          => $predecessor_endpoint['restricted'] || $successor_endpoint['restricted'],
				);
				if ( ! $reference['restricted'] ) {
					$reference['predecessor_task_id'] = $predecessor_id;
					$reference['successor_task_id']   = $successor_id;
				}
				$references[] = $reference;
			}
		}

		// Parent and predecessor workspace keys are limited to nodes that are
		// actually in this response.  This prevents an incidental relation
		// from becoming an ID disclosure channel.
		foreach ( $nodes as $index => $node ) {
			$task_id = (int) ( $node['task_id'] ?? 0 );
			if ( $task_id > 0 && isset( $rows_by_id[ $task_id ] ) ) {
				$parent_id                               = (int) ( $rows_by_id[ $task_id ]->parent_task_id ?? 0 );
				$nodes[ $index ]['parent_workspace_key'] = $this->workspace_key_for_node( $parent_id, $nodes, $nodes_by_id );
			}
		}

		foreach ( $relationships as $relationship ) {
			$successor_id   = (int) $relationship->task_id;
			$predecessor_id = (int) $relationship->predecessor_id;
			if ( ! isset( $nodes_by_id[ $successor_id ] ) || ! isset( $nodes_by_id[ $predecessor_id ] ) ) {
				continue;
			}
			$successor_index = $nodes_by_id[ $successor_id ];
			$predecessor_key = $nodes[ $nodes_by_id[ $predecessor_id ] ]['workspace_key'];
			if ( ! in_array( $predecessor_key, $nodes[ $successor_index ]['predecessor_keys'], true ) ) {
				$nodes[ $successor_index ]['predecessor_keys'][] = $predecessor_key;
			}
		}

		foreach ( $nodes as $index => $node ) {
			if ( ! $node['restricted'] ) {
				$nodes[ $index ]['is_blocked'] = $this->blocked_for_node( $node, $relationships );
			}
		}

		$project = $this->decorate_project( $project, $actor_id );
		// open and done split the project's own (native) tasks, matching
		// the project list counts from ProjectRepository: own tasks that
		// are not archived, by whether the status key is done.
		$counts = array(
			'native'     => 0,
			'external'   => 0,
			'restricted' => 0,
			'open'       => 0,
			'done'       => 0,
		);
		foreach ( $nodes as $node ) {
			if ( $node['restricted'] ) {
				++$counts['restricted'];
			} elseif ( 'native' === $node['origin'] ) {
				++$counts['native'];
				if ( 'done' === (string) ( $node['status'] ?? '' ) ) {
					++$counts['done'];
				} else {
					++$counts['open'];
				}
			} else {
				++$counts['external'];
			}
		}

		return array(
			'project'      => $project,
			'tasks'        => array_values( $nodes ),
			'dependencies' => $dependencies,
			'references'   => $references,
			'counts'       => $counts,
		);
	}

	/**
	 * Resolve a task endpoint into the current workspace.
	 *
	 * @param object $task Canonical task row.
	 * @param int    $task_id Task ID.
	 * @param string $relation_type Relation type.
	 * @param string $relation_key Opaque relation key.
	 * @param int    $actor_id Actor ID.
	 * @param array  $native_ids Native task ID map.
	 * @param array  $rows_by_id Canonical task rows.
	 * @param array  $nodes Workspace nodes, updated in place.
	 * @param array  $nodes_by_id Node indexes, updated in place.
	 */
	private function workspace_endpoint( $task, $task_id, $relation_type, $relation_key, $actor_id, $native_ids, $rows_by_id, &$nodes, &$nodes_by_id ) {
		$task_id = (int) $task_id;
		if ( isset( $native_ids[ $task_id ] ) ) {
			$index = $nodes_by_id[ $task_id ];
			$this->append_relation_type( $nodes[ $index ], $relation_type );
			return array(
				'key'        => $nodes[ $index ]['workspace_key'],
				'restricted' => false,
			);
		}

		$read_permission = $this->task_access_policy->canReadTask( $task_id, $actor_id );
		if ( true !== $read_permission ) {
			$key     = 'restricted-' . $relation_key;
			$nodes[] = $this->restricted_node( $key, $relation_type, 'dependency' === $relation_type );
			return array(
				'key'        => $key,
				'restricted' => true,
			);
		}

		$key = 'task-' . $task_id;
		if ( isset( $nodes_by_id[ $task_id ] ) ) {
			$index = $nodes_by_id[ $task_id ];
			$this->append_relation_type( $nodes[ $index ], $relation_type );
			if ( 'related' !== $relation_type ) {
				$nodes[ $index ]['visible_in_visuals'] = true;
			}
			return array(
				'key'        => $key,
				'restricted' => false,
			);
		}

		$rows_by_id[ $task_id ]  = $task;
		$nodes_by_id[ $task_id ] = count( $nodes );
		$nodes[]                 = $this->external_node( $task, $relation_type, 'dependency' === $relation_type );
		return array(
			'key'        => $key,
			'restricted' => false,
		);
	}

	/**
	 * Create a workspace node for a native project task.
	 *
	 * @param object $task Canonical task row.
	 */
	private function native_node( $task ) {
		$node                       = $this->base_node( $task, 'native', false, 'task-' . (int) $task->id );
		$node['visible_in_visuals'] = true;
		return $node;
	}

	/**
	 * Create a workspace node for a readable external task.
	 *
	 * @param object $task Canonical task row.
	 * @param string $relation_type Relation type.
	 * @param bool   $visible Whether the node is visible.
	 */
	private function external_node( $task, $relation_type, $visible ) {
		$node                       = $this->base_node( $task, 'external', false, 'task-' . (int) $task->id );
		$node['relation_types']     = array( $relation_type );
		$node['visible_in_visuals'] = $visible || 'related' !== $relation_type;
		$node['is_blocked']         = false;
		return $node;
	}

	/**
	 * Create a metadata-limited placeholder for an unreadable task.
	 *
	 * @param string $key Opaque workspace key.
	 * @param string $relation_type Relation type.
	 * @param bool   $visible Whether the node is visible.
	 */
	private function restricted_node( $key, $relation_type, $visible ) {
		return array(
			'workspace_key'        => $key,
			'task_id'              => null,
			'name'                 => __( 'Restricted external task', 'pandatask' ),
			'status'               => null,
			'start_date'           => null,
			'deadline'             => null,
			'priority'             => null,
			'parent_workspace_key' => null,
			'predecessor_keys'     => array(),
			'is_blocked'           => false,
			'origin'               => 'external',
			'restricted'           => true,
			'relation_types'       => array( $relation_type ),
			'visible_in_visuals'   => $visible || 'related' !== $relation_type,
		);
	}

	/**
	 * Build shared metadata for a readable workspace node.
	 *
	 * @param object $task Canonical task row.
	 * @param string $origin Node origin.
	 * @param bool   $restricted Whether the node is restricted.
	 * @param string $workspace_key Workspace key.
	 */
	private function base_node( $task, $origin, $restricted, $workspace_key ) {
		$board_name = (string) $task->board_name;
		$status_key = sanitize_key( $task->status ?? '' );

		return array(
			'workspace_key'        => $workspace_key,
			'task_id'              => (int) $task->id,
			'name'                 => (string) $task->name,
			'status'               => null === $task->status ? null : (string) $task->status,
			'status_definition'    => $this->status_definitions_for_board( $board_name )[ $status_key ] ?? null,
			'start_date'           => $task->start_date ?? null,
			'deadline'             => $task->deadline ?? null,
			'priority'             => isset( $task->priority ) ? (int) $task->priority : null,
			'parent_workspace_key' => null,
			'predecessor_keys'     => array(),
			'is_blocked'           => false,
			'origin'               => $origin,
			'restricted'           => $restricted,
			'relation_types'       => array(),
			'visible_in_visuals'   => false,
			'board_name'           => (string) $task->board_name,
			'board_display_name'   => $this->board_service->getBoardDisplayName( (string) $task->board_name ),
			'project_id'           => null === $task->project_id ? null : (int) $task->project_id,
			'project_name'         => isset( $task->project_name ) ? (string) $task->project_name : null,
			'frontend_url'         => TaskBoardUrlResolver::resolve( (string) $task->board_name, (int) $task->id ),
		);
	}

	/**
	 * Return custom status definitions using the reader-lifetime cache.
	 *
	 * @param string $board_name Board key.
	 */
	private function status_definitions_for_board( $board_name ) {
		$board_name = sanitize_key( (string) $board_name );
		if ( ! array_key_exists( $board_name, $this->status_definition_cache ) ) {
			$definitions = array();
			foreach ( $this->status_service->getStatuses( $board_name ) as $definition ) {
				if ( isset( $definition['key'] ) ) {
					$definitions[ (string) $definition['key'] ] = $definition;
				}
			}
			$this->status_definition_cache[ $board_name ] = $definitions;
		}

		return $this->status_definition_cache[ $board_name ];
	}

	/**
	 * Merge a relation type into an existing node.
	 *
	 * @param array  $node Node updated in place.
	 * @param string $relation_type Relation type.
	 */
	private function append_relation_type( array &$node, $relation_type ) {
		if ( ! in_array( $relation_type, $node['relation_types'], true ) ) {
			$node['relation_types'][] = $relation_type;
		}
		if ( 'related' !== $relation_type ) {
			$node['visible_in_visuals'] = true;
		}
	}

	/**
	 * Determine whether a readable workspace node is blocked.
	 *
	 * @param array $node Workspace node.
	 * @param array $relationships Workspace relationships.
	 */
	private function blocked_for_node( array $node, $relationships ) {
		if ( ! empty( $node['restricted'] ) || empty( $node['task_id'] ) ) {
			return false;
		}
		if ( 'done' === (string) ( $node['status'] ?? '' ) ) {
			return false;
		}
		if ( 'external' === $node['origin'] && method_exists( $this->task_service, 'isTaskBlocked' ) ) {
			return (bool) $this->task_service->isTaskBlocked( (int) $node['task_id'] );
		}
		foreach ( $relationships as $relationship ) {
			if ( (int) $relationship->task_id !== (int) $node['task_id'] ) {
				continue;
			}
			if ( 'done' !== (string) ( $relationship->predecessor_status ?? '' ) && empty( $relationship->predecessor_archived ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolve a task ID to a workspace key already present in the response.
	 *
	 * @param int   $task_id Task ID.
	 * @param array $nodes Workspace nodes.
	 * @param array $nodes_by_id Node indexes.
	 */
	private function workspace_key_for_node( $task_id, $nodes, $nodes_by_id ) {
		if ( $task_id > 0 && isset( $nodes_by_id[ $task_id ] ) ) {
			return $nodes[ $nodes_by_id[ $task_id ] ]['workspace_key'];
		}
		return null;
	}

	/**
	 * Check whether a dependency crosses project or board boundaries.
	 *
	 * @param object $successor Successor task.
	 * @param object $predecessor Predecessor task.
	 * @param int    $project_id Authorized project ID.
	 */
	private function is_external_dependency( $successor, $predecessor, $project_id ) {
		return (int) ( $successor->project_id ?? 0 ) !== $project_id
			|| (int) ( $predecessor->project_id ?? 0 ) !== $project_id
			|| (string) $successor->board_name !== (string) $predecessor->board_name;
	}

	/**
	 * Clone and decorate the authorized project for the workspace response.
	 *
	 * @param object $project Authorized project.
	 * @param int    $actor_id Actor ID.
	 */
	private function decorate_project( $project, $actor_id ) {
		$project                     = clone $project;
		$board_name                  = (string) ( $project->board_name ?? '' );
		$project->board_display_name = $this->board_service->getBoardDisplayName( $board_name );
		$project->board_scope        = preg_match( '/^group_\d+$/', $board_name )
			? 'group'
			: ( preg_match( '/^user_\d+$/', $board_name ) ? 'private' : 'standard' );
		$project->can_manage         = true === $this->board_access_policy->canManageBoard( $board_name, $actor_id );
		$project->frontend_url       = TaskBoardUrlResolver::resolveProject( $board_name, (int) $project->id );
		return $project;
	}
}

<?php

namespace Pandatask\Application\Project;

use Pandatask\Application\Security\BoardAccessPolicy;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\ProjectFlowLayoutRepository;
use RuntimeException;
use Throwable;
use WP_Error;

/**
 * Application service for the project flow presentation document.
 *
 * Layout metadata is deliberately kept separate from tasks and dependencies.
 * Workspace keys are the only link between the presentation and the canonical
 * project graph.
 */
final class ProjectFlowLayoutService {

	private const MAX_JSON_BYTES = 2097152;
	private const MAX_MAP_ENTRIES = 5000;
	private const MAX_SAFE_INTEGER = 9007199254740991;

	private $repository;
	private $workspace_service;
	private $board_access_policy;

	public function __construct( $repository = null, $workspace_service = null, $board_access_policy = null ) {
		$this->repository          = $repository ?: new ProjectFlowLayoutRepository();
		$this->workspace_service   = $workspace_service ?: new ProjectReferenceService();
		$this->board_access_policy = $board_access_policy ?: new BoardAccessPolicy();
	}

	public function getLayout( $project_id, $actor_id = null ) {
		$project_id = (int) $project_id;
		$actor_id   = $this->actorId( $actor_id );

		try {
			$workspace = $this->workspace_service->getWorkspace( $project_id, $actor_id );
			if ( is_wp_error( $workspace ) ) {
				return $workspace;
			}
			$read_permission = $this->readPermissionForWorkspace( $workspace, $actor_id );
			if ( true !== $read_permission ) {
				return $this->permissionError( $read_permission );
			}
			$allowed_keys = $this->visibleWorkspaceKeys( $workspace );
			$row = $this->repository->findLayout( $project_id );
			$layout = null === $row
				? $this->emptyLayout()
				: $this->decodeStoredLayout( $row );

			return $this->snapshot( $project_id, $layout, $allowed_keys );
		} catch ( Throwable $exception ) {
			return $this->databaseError( false );
		}
	}

	public function saveLayout( $project_id, $body, $actor_id = null ) {
		$project_id = (int) $project_id;
		$actor_id   = $this->actorId( $actor_id );
		$input      = $this->validateBody( $body );

		if ( is_wp_error( $input ) ) {
			return $input;
		}

		if ( ! DatabaseContext::beginTransaction() ) {
			return $this->databaseError( true );
		}

		$committed = false;

		try {
			$project = $this->repository->lockProject( $project_id );

			if ( ! $project ) {
				return $this->notFoundError();
			}
			if ( ! isset( $project->id, $project->board_name ) ) {
				throw new RuntimeException( 'Locked project row is malformed.' );
			}

			$manage_permission = $this->board_access_policy->canManageBoard( $project->board_name, $actor_id );
			if ( true !== $manage_permission ) {
				return $this->permissionError( $manage_permission );
			}

			// Rebuild the live workspace after the project row lock so that
			// authorization and key visibility are checked for this save.
			$workspace = $this->workspace_service->getWorkspace( $project_id, $actor_id );
			if ( is_wp_error( $workspace ) ) {
				return $workspace;
			}
			$read_permission = $this->readPermissionForWorkspace( $workspace, $actor_id );
			if ( true !== $read_permission ) {
				return $this->permissionError( $read_permission );
			}
			$allowed_keys = $this->visibleWorkspaceKeys( $workspace );
			$key_validation = $this->validateSubmittedKeys( $input, $allowed_keys );
			if ( is_wp_error( $key_validation ) ) {
				return $key_validation;
			}

			$row = $this->repository->findLayout( $project_id );
			$current = null === $row
				? $this->emptyLayout()
				: $this->decodeStoredLayout( $row );

			if ( $current['revision'] !== $input['expected_revision'] ) {
				return $this->conflictError();
			}

			$next_revision = $current['revision'] + 1;
			if ( $next_revision > self::MAX_SAFE_INTEGER ) {
				throw new RuntimeException( 'Project flow layout revision overflow.' );
			}

			$positions = $this->replaceVisibleEntries(
				$current['positions'],
				$input['positions'],
				$allowed_keys
			);
			$accents = $this->replaceVisibleEntries(
				$current['accents'],
				$input['accents'],
				$allowed_keys
			);
			$accents = $this->omitDefaultAccents( $accents );
			$layout_json = $this->encodeLayout( $input['density'], $positions, $accents );
			// Hidden entries survive a save, so bound the complete document as
			// well as the submitted maps. Reject atomically without pruning it.
			if ( count( $positions ) > self::MAX_MAP_ENTRIES || count( $accents ) > self::MAX_MAP_ENTRIES || strlen( $layout_json ) > self::MAX_JSON_BYTES ) {
				return new WP_Error(
					'pandatask_flow_layout_limit',
					__( 'The shared flow view has reached its size limit.', 'pandatask' ),
					array( 'status' => 400 )
				);
			}
			$updated_at = gmdate( 'Y-m-d H:i:s' );

			if ( null === $row ) {
				if ( ! $this->repository->insertLayout( $project_id, $next_revision, $layout_json, $actor_id, $updated_at ) ) {
					throw new RuntimeException( 'Project flow layout insert affected no rows.' );
				}
			} elseif ( 1 !== $this->repository->updateLayout( $project_id, $current['revision'], $next_revision, $layout_json, $actor_id, $updated_at ) ) {
				throw new RuntimeException( 'Project flow layout update affected an unexpected number of rows.' );
			}

			if ( ! DatabaseContext::commit() ) {
				throw new RuntimeException( 'Project flow layout transaction commit failed.' );
			}
			$committed = true;

			return $this->snapshot(
				$project_id,
				array(
					'revision' => $next_revision,
					'density'   => $input['density'],
					'positions' => $positions,
					'accents'   => $accents,
				),
				$allowed_keys
			);
		} catch ( Throwable $exception ) {
			return $this->databaseError( true );
		} finally {
			if ( ! $committed ) {
				DatabaseContext::rollback();
			}
		}
	}

	private function validateBody( $body ) {
		if ( ! is_array( $body ) ) {
			return $this->invalidInputError();
		}

		$encoded_body = $this->encodeValue( $body );
		if ( false === $encoded_body || strlen( $encoded_body ) > self::MAX_JSON_BYTES ) {
			return $this->invalidInputError();
		}

		$required = array( 'expected_revision', 'density', 'positions', 'accents' );
		$keys = array_keys( $body );
		if ( 4 !== count( $keys ) || array_diff( $keys, $required ) || array_diff( $required, $keys ) ) {
			return $this->invalidInputError();
		}

		$expected_revision = $body['expected_revision'];
		if ( ! is_int( $expected_revision ) || $expected_revision < 0 || $expected_revision > self::MAX_SAFE_INTEGER ) {
			return $this->invalidInputError();
		}

		if ( ! is_string( $body['density'] ) || ! in_array( $body['density'], array( 'expanded', 'compact' ), true ) ) {
			return $this->invalidInputError();
		}

		$positions = $this->validateMapShape( $body['positions'], 'positions' );
		if ( is_wp_error( $positions ) ) {
			return $positions;
		}
		$accents = $this->validateMapShape( $body['accents'], 'accents' );
		if ( is_wp_error( $accents ) ) {
			return $accents;
		}

		return array(
			'expected_revision' => $expected_revision,
			'density'           => $body['density'],
			'positions'         => $positions,
			'accents'           => $accents,
		);
	}

	private function validateMapShape( $map, $type ) {
		if ( ! is_array( $map ) || count( $map ) > self::MAX_MAP_ENTRIES ) {
			return $this->invalidInputError();
		}

		$normalized = array();
		foreach ( $map as $key => $value ) {
			if ( ! is_string( $key ) || '' === $key ) {
				return $this->invalidInputError();
			}

			if ( 'positions' === $type ) {
				if ( ! is_array( $value ) || 2 !== count( $value ) || array_diff( array_keys( $value ), array( 'x', 'y' ) ) || array_diff( array( 'x', 'y' ), array_keys( $value ) ) ) {
					return $this->invalidInputError();
				}
				foreach ( array( 'x', 'y' ) as $axis ) {
					if ( ! $this->validCoordinate( $value[ $axis ] ) ) {
						return $this->invalidInputError();
					}
				}
				$normalized[ $key ] = array(
					'x' => $value['x'],
					'y' => $value['y'],
				);
			} elseif ( is_string( $value ) && in_array( $value, array( 'default', 'blue', 'violet', 'teal', 'amber', 'rose' ), true ) ) {
				$normalized[ $key ] = $value;
			} else {
				return $this->invalidInputError();
			}
		}

		return $normalized;
	}

	private function validateSubmittedKeys( $input, $allowed_keys ) {
		foreach ( array( 'positions', 'accents' ) as $map_name ) {
			foreach ( $input[ $map_name ] as $key => $value ) {
				if ( ! isset( $allowed_keys[ $key ] ) ) {
					return $this->invalidInputError();
				}
			}
		}

		return true;
	}

	private function visibleWorkspaceKeys( $workspace ) {
		if ( ! is_array( $workspace ) || ! isset( $workspace['tasks'] ) || ! is_array( $workspace['tasks'] ) ) {
			throw new RuntimeException( 'Workspace response is malformed.' );
		}

		$allowed_keys = array();
		foreach ( $workspace['tasks'] as $node ) {
			if ( ! is_array( $node ) || ! array_key_exists( 'workspace_key', $node ) || ! is_string( $node['workspace_key'] ) || '' === $node['workspace_key'] ) {
				throw new RuntimeException( 'Workspace node is malformed.' );
			}
			if ( false !== ( $node['visible_in_visuals'] ?? null ) ) {
				$allowed_keys[ $node['workspace_key'] ] = true;
			}
		}

		return $allowed_keys;
	}

	private function readPermissionForWorkspace( $workspace, $actor_id ) {
		if ( ! is_array( $workspace ) || ! isset( $workspace['project'] ) || ! is_object( $workspace['project'] ) || ! isset( $workspace['project']->board_name ) ) {
			throw new RuntimeException( 'Workspace project is malformed.' );
		}

		return $this->board_access_policy->canReadBoard( $workspace['project']->board_name, $actor_id );
	}

	private function decodeStoredLayout( $row ) {
		if ( ! is_object( $row ) || ! isset( $row->revision, $row->layout_json ) ) {
			throw new RuntimeException( 'Stored project flow layout row is malformed.' );
		}

		$revision_string = (string) $row->revision;
		if ( ! preg_match( '/^\d+$/', $revision_string ) || (int) $revision_string > self::MAX_SAFE_INTEGER ) {
			throw new RuntimeException( 'Stored project flow layout revision is malformed.' );
		}

		$decoded = json_decode( (string) $row->layout_json );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_object( $decoded ) ) {
			throw new RuntimeException( 'Stored project flow layout JSON is malformed.' );
		}

		$properties = get_object_vars( $decoded );
		$required = array( 'density', 'positions', 'accents' );
		if ( 3 !== count( $properties ) || array_diff( array_keys( $properties ), $required ) || array_diff( $required, array_keys( $properties ) ) ) {
			throw new RuntimeException( 'Stored project flow layout fields are malformed.' );
		}
		if ( ! is_string( $decoded->density ) || ! in_array( $decoded->density, array( 'expanded', 'compact' ), true ) ) {
			throw new RuntimeException( 'Stored project flow layout density is malformed.' );
		}

		return array(
			'revision' => (int) $revision_string,
			'density'   => $decoded->density,
			'positions' => $this->decodeStoredMap( $decoded->positions, 'positions' ),
			'accents'   => $this->decodeStoredMap( $decoded->accents, 'accents' ),
		);
	}

	private function decodeStoredMap( $map, $type ) {
		if ( ! is_object( $map ) ) {
			throw new RuntimeException( 'Stored project flow layout map is malformed.' );
		}

		$normalized = array();
		foreach ( get_object_vars( $map ) as $key => $value ) {
			if ( 'positions' === $type ) {
				if ( ! is_object( $value ) ) {
					throw new RuntimeException( 'Stored project flow layout position is malformed.' );
				}
				$point = get_object_vars( $value );
				if ( 2 !== count( $point ) || array_diff( array_keys( $point ), array( 'x', 'y' ) ) || array_diff( array( 'x', 'y' ), array_keys( $point ) ) || ! $this->validCoordinate( $point['x'] ) || ! $this->validCoordinate( $point['y'] ) ) {
					throw new RuntimeException( 'Stored project flow layout position is malformed.' );
				}
				$normalized[ $key ] = array( 'x' => $point['x'], 'y' => $point['y'] );
			} elseif ( is_string( $value ) && in_array( $value, array( 'default', 'blue', 'violet', 'teal', 'amber', 'rose' ), true ) ) {
				$normalized[ $key ] = $value;
			} else {
				throw new RuntimeException( 'Stored project flow layout accent is malformed.' );
			}
		}

		return $normalized;
	}

	private function replaceVisibleEntries( $existing, $submitted, $allowed_keys ) {
		foreach ( array_keys( $allowed_keys ) as $key ) {
			unset( $existing[ $key ] );
		}
		foreach ( $submitted as $key => $value ) {
			$existing[ $key ] = $value;
		}

		return $existing;
	}

	private function omitDefaultAccents( $accents ) {
		foreach ( $accents as $key => $value ) {
			if ( 'default' === $value ) {
				unset( $accents[ $key ] );
			}
		}

		return $accents;
	}

	private function encodeLayout( $density, $positions, $accents ) {
		$encoded = $this->encodeValue(
			array(
				'density'   => $density,
				'positions' => (object) $positions,
				'accents'   => (object) $accents,
			)
		);
		if ( false === $encoded ) {
			throw new RuntimeException( 'Project flow layout JSON encoding failed.' );
		}

		return $encoded;
	}

	private function snapshot( $project_id, $layout, $allowed_keys ) {
		$positions = array();
		foreach ( $layout['positions'] as $key => $value ) {
			if ( isset( $allowed_keys[ $key ] ) ) {
				$positions[ $key ] = $value;
			}
		}
		$accents = array();
		foreach ( $layout['accents'] as $key => $value ) {
			if ( isset( $allowed_keys[ $key ] ) ) {
				$accents[ $key ] = $value;
			}
		}

		return array(
			'project_id' => (int) $project_id,
			'revision'   => (int) $layout['revision'],
			'density'    => $layout['density'],
			'positions'  => (object) $positions,
			'accents'    => (object) $accents,
		);
	}

	private function emptyLayout() {
		return array(
			'revision' => 0,
			'density'   => 'expanded',
			'positions' => array(),
			'accents'   => array(),
		);
	}

	private function validCoordinate( $value ) {
		return ( is_int( $value ) || is_float( $value ) )
			&& is_finite( (float) $value )
			&& abs( (float) $value ) <= 100000;
	}

	private function encodeValue( $value ) {
		return function_exists( 'wp_json_encode' )
			? wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
			: json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	private function actorId( $actor_id ) {
		return null === $actor_id ? (int) get_current_user_id() : (int) $actor_id;
	}

	private function invalidInputError() {
		return new WP_Error(
			'pandatask_invalid_flow_layout',
			__( 'The flow layout payload is invalid.', 'pandatask' ),
			array( 'status' => 400 )
		);
	}

	private function notFoundError() {
		return new WP_Error( 'rest_project_not_found', __( 'Project not found.', 'pandatask' ), array( 'status' => 404 ) );
	}

	private function conflictError() {
		return new WP_Error(
			'pandatask_flow_layout_conflict',
			__( 'The flow layout changed. Reload and try again.', 'pandatask' ),
			array( 'status' => 409 )
		);
	}

	private function databaseError( $saving ) {
		return new WP_Error(
			'pandatask_flow_layout_error',
			$saving
				? __( 'The flow layout could not be saved.', 'pandatask' )
				: __( 'The flow layout could not be read.', 'pandatask' ),
			array( 'status' => 500 )
		);
	}

	private function permissionError( $permission ) {
		return is_wp_error( $permission )
			? $permission
			: new WP_Error( 'rest_forbidden', __( 'Access denied.', 'pandatask' ), array( 'status' => 403 ) );
	}
}

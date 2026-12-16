<?php
/**
 * Site-wide, optional purpose classification for work entries.
 *
 * Work areas answer "what was this work for?", independently of activity type
 * ("how was it done?"), task/project organisation, and time accounting.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Work;

use Pandatask\Infrastructure\Persistence\WorkAreaRepository;
use WP_Error;

/**
 * Stable site-wide work-purpose vocabulary, without task-time mutation.
 */
final class WorkAreaService {
	/**
	 * Persisted work purpose vocabulary.
	 *
	 * @var WorkAreaRepository
	 */
	private $repository;

	/**
	 * Construct taxonomy service.
	 *
	 * @param WorkAreaRepository|null $repository Persistence adapter.
	 */
	public function __construct( $repository = null ) {
		$this->repository = null !== $repository ? $repository : new WorkAreaRepository();
	}

	/**
	 * List all work areas, including archived terms.
	 *
	 * @return array Work area terms.
	 */
	public function all() {
		return $this->repository->all();
	}

	/**
	 * Fetch a term by stable ID.
	 *
	 * @param int $id Term ID.
	 * @return object|null Term.
	 */
	public function find( $id ) {
		return $this->repository->find( (int) $id );
	}

	/**
	 * Whether a classification can be applied to a new entry.
	 *
	 * @param int $id Term ID.
	 * @return bool Whether the term and its parent are active.
	 */
	public function assignable( $id ) {
		$id = (int) $id;
		if ( $id <= 0 ) {
			return false;
		}
		$area = $this->find( $id );
		if ( ! $area || ! $area->is_active ) {
			return false;
		}
		if ( $area->parent_id ) {
			$parent = $this->find( (int) $area->parent_id );
			return $parent && $parent->is_active && ! $parent->parent_id;
		}
		return true;
	}

	/**
	 * Create a root term or a single-level subarea.
	 *
	 * @param string $label Display label.
	 * @param mixed  $parent_id Optional parent ID, integer or decimal string.
	 * @return object|WP_Error Created term or error.
	 */
	public function create( $label, $parent_id = 0 ) {
		$label = $this->validate_label( $label );
		if ( is_wp_error( $label ) ) {
			return $label;
		}
		if ( ! is_int( $parent_id ) && ! ( is_string( $parent_id ) && preg_match( '/^[0-9]+$/D', $parent_id ) ) ) {
			return $this->invalid( __( 'Invalid work area parent.', 'pandatask' ) );
		}
		$parent_id = (int) $parent_id;
		if ( $parent_id && ! $this->valid_parent( $parent_id ) ) {
			return $this->invalid( __( 'A subarea must have an active top-level parent.', 'pandatask' ) );
		}
		if ( $this->repository->name_exists( $label, $parent_id ) ) {
			return new WP_Error( 'pandatask_work_area_duplicate', __( 'An area with this name already exists at the selected level.', 'pandatask' ), array( 'status' => 409 ) );
		}
		$id = $this->repository->insert( $label, $parent_id );
		return $id ? $this->find( $id ) : new WP_Error( 'pandatask_work_area_save_failed', __( 'Could not create the work area.', 'pandatask' ), array( 'status' => 500 ) );
	}

	/**
	 * Update an existing term without rewriting historical entry links.
	 *
	 * @param int   $id Term ID.
	 * @param array $changes Partial update.
	 * @return object|WP_Error Updated term or error.
	 */
	public function update( $id, array $changes ) {
		$id      = (int) $id;
		$current = $this->find( $id );
		if ( ! $current ) {
			return new WP_Error( 'rest_not_found', __( 'Work area not found.', 'pandatask' ), array( 'status' => 404 ) );
		}
		$label = array_key_exists( 'name', $changes ) ? $this->validate_label( $changes['name'] ) : (string) $current->name;
		if ( is_wp_error( $label ) ) {
			return $label;
		}
		$parent_id = array_key_exists( 'parent_id', $changes ) ? (int) $changes['parent_id'] : (int) $current->parent_id;
		if ( (int) $current->parent_id !== $parent_id ) {
			return $this->invalid( __( 'Existing work areas cannot be moved because that would change historical reporting.', 'pandatask' ) );
		}
		if ( $parent_id === $id || ( $parent_id && ! $this->valid_parent( $parent_id ) ) ) {
			return $this->invalid( __( 'A subarea must have a different active top-level parent.', 'pandatask' ) );
		}
		if ( $parent_id && $this->repository->has_children( $id ) ) {
			return $this->invalid( __( 'An area with subareas cannot become a subarea.', 'pandatask' ) );
		}
		$active = array_key_exists( 'is_active', $changes ) ? $changes['is_active'] : (bool) $current->is_active;
		if ( ! is_bool( $active ) ) {
			return $this->invalid( __( 'Active state must be true or false.', 'pandatask' ) );
		}
		if ( ! $active && $this->repository->has_active_children( $id ) ) {
			return $this->invalid( __( 'Archive active subareas before archiving their parent.', 'pandatask' ) );
		}
		if ( $active && $parent_id && ! $this->valid_parent( $parent_id ) ) {
			return $this->invalid( __( 'Restore the parent before restoring the subarea.', 'pandatask' ) );
		}
		if ( $this->repository->name_exists( $label, $parent_id, $id ) ) {
			return new WP_Error( 'pandatask_work_area_duplicate', __( 'An area with this name already exists at the selected level.', 'pandatask' ), array( 'status' => 409 ) );
		}
		$updated = $this->repository->update( $id, $label, $parent_id, $active );
		return $updated ? $this->find( $id ) : new WP_Error( 'pandatask_work_area_save_failed', __( 'Could not update the work area.', 'pandatask' ), array( 'status' => 500 ) );
	}

	/**
	 * Check whether the target is a current active top-level area.
	 *
	 * @param int $id Parent ID.
	 * @return bool Valid parent.
	 */
	private function valid_parent( $id ) {
		$parent = $this->find( (int) $id );
		return $parent && ! $parent->parent_id && $parent->is_active;
	}

	/**
	 * Validate and sanitise the user-facing label.
	 *
	 * @param mixed $label Submitted label.
	 * @return string|WP_Error Valid label or error.
	 */
	private function validate_label( $label ) {
		if ( ! is_string( $label ) ) {
			return $this->invalid( __( 'Work area name must be text.', 'pandatask' ) );
		}
		$label = trim( sanitize_text_field( $label ) );
		if ( '' === $label || ( function_exists( 'mb_strlen' ) ? mb_strlen( $label, 'UTF-8' ) : strlen( $label ) ) > 80 ) {
			return $this->invalid( __( 'Work area name must contain 1 to 80 characters.', 'pandatask' ) );
		}
		return $label;
	}

	/**
	 * Return a validation error.
	 *
	 * @param string $message Translated user-facing message.
	 * @return WP_Error Error.
	 */
	private function invalid( $message ) {
		return new WP_Error( 'pandatask_invalid_work_area', $message, array( 'status' => 422 ) );
	}
}

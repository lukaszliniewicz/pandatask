<?php

declare(strict_types=1);

namespace Pandatask\Mcp;

/**
 * Applies native input refinements which JSON Schema cannot express.
 * The MCP SDK validates the JSON Schema before this class is
 * called; this class is deliberately a normalizer and refinement layer, not a
 * second JSON Schema implementation.
 */
final class ToolInput {
	/**
	 * @param array<string,mixed> $input
	 * @param array<string,mixed> $schema
	 * @return array<string,mixed>
	 */
	public static function parse( string $name, array $input, array $schema ): array {
		$normalized = self::normalizeNode( $input, $schema, $name, array() );
		if ( ! is_array( $normalized ) ) {
			throw new \InvalidArgumentException( 'MCP tool input must be an object.' );
		}

		self::refine( $name, $normalized );
		return $normalized;
	}

	/**
	 * @param array<string,mixed> $input
	 * @param array<int,string>  $excluded
	 * @return array<string,mixed>
	 */
	public static function body( array $input, array $excluded = array() ): array {
		$excluded = array_fill_keys( array_merge( $excluded, array( 'response_mode' ) ), true );
		$body     = array();
		foreach ( $input as $key => $value ) {
			if ( isset( $excluded[ $key ] ) ) {
				continue;
			}
			$body[ $key ] = $value;
		}
		return $body;
	}

	/**
	 * @param array<string,mixed> $input
	 * @param array<int,string>  $excluded
	 * @return array<string,mixed>
	 */
	public static function taskBody( array $input, array $excluded = array() ): array {
		return RichContent::normalizeTaskDescriptionBody( self::body( $input, $excluded ) );
	}

	/** @param array<string,mixed> $schema */
	private static function normalizeNode( mixed $value, array $schema, string $tool, array $path ): mixed {
		if ( is_string( $value ) && self::isTrimField( $tool, $path, $schema ) ) {
			$value = self::trimUnicode( $value );
			if ( '' === $value ) {
				self::fail( self::trimmedFieldMessage( $tool, $path ) );
			}
			if ( 'task_checklist_update' === $tool && 'text' === (string) end( $path ) && self::unicodeLength( $value ) > 500 ) {
				self::fail( 'Checklist item text must contain at most 500 Unicode characters.' );
			}
		}

		if ( null === $value ) {
			return null;
		}

		$properties = self::schemaProperties( $schema, $value );
		if ( ! empty( $properties ) || 'object' === ( $schema['type'] ?? null ) ) {
			// Legacy inputs strip unknown fields. Explicit passthrough schemas,
			// such as source locators, retain their bounded domain data.
			if ( true !== ( $schema['additionalProperties'] ?? false ) ) {
				$value = array_intersect_key( $value, $properties );
			}
			foreach ( $properties as $key => $propertySchema ) {
				if ( ! array_key_exists( $key, $value ) && is_array( $propertySchema ) && array_key_exists( 'default', $propertySchema ) && self::shouldApplyDefault( $tool, array_merge( $path, array( $key ) ) ) ) {
					$value[ $key ] = $propertySchema['default'];
				}
				if ( array_key_exists( $key, $value ) && is_array( $propertySchema ) ) {
					$value[ $key ] = self::normalizeNode( $value[ $key ], $propertySchema, $tool, array_merge( $path, array( $key ) ) );
				}
			}
			return $value;
		}

		if ( is_array( $value ) ) {
			$itemSchema = self::schemaItems( $schema );
			if ( null !== $itemSchema ) {
				foreach ( $value as $index => $item ) {
					$value[ $index ] = self::normalizeNode( $item, $itemSchema, $tool, array_merge( $path, array( $index ) ) );
				}
			}
			$itemDescription = null !== $itemSchema ? strtolower( (string) ( $itemSchema['description'] ?? '' ) ) : '';
			$listDescription = strtolower( (string) ( $schema['description'] ?? '' ) );
			$isIdList        = str_contains( $listDescription, 'unique numeric record ids' ) || str_contains( $itemDescription, 'positive numeric wordpress/pandatask record id' );
			if ( $isIdList && count( $value ) !== count( array_unique( $value, SORT_REGULAR ) ) ) {
				self::fail( 'Record IDs must be unique.' );
			}
		}

		return $value;
	}

	/** @param array<string,mixed> $schema @return array<string,array<string,mixed>> */
	private static function schemaProperties( array $schema, mixed $value ): array {
		if ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) ) {
			return $schema['properties'];
		}
		foreach ( array( 'anyOf', 'oneOf', 'allOf' ) as $key ) {
			if ( ! isset( $schema[ $key ] ) || ! is_array( $schema[ $key ] ) ) {
				continue;
			}
			foreach ( $schema[ $key ] as $variant ) {
				if ( ! is_array( $variant ) || ! isset( $variant['properties'] ) || ! is_array( $variant['properties'] ) ) {
					continue;
				}
				// Select the validated action/relation branch before stripping fields.
				foreach ( $variant['properties'] as $name => $property ) {
					if ( ! is_array( $value ) || ! array_key_exists( $name, $value ) ) {
						continue;
					}
					if ( ( array_key_exists( 'const', $property ) && $value[ $name ] !== $property['const'] )
						|| ( isset( $property['enum'] ) && ! in_array( $value[ $name ], $property['enum'], true ) ) ) {
						continue 2;
					}
				}
				return $variant['properties'];
			}
		}
		return array();
	}

	/** @param array<string,mixed> $schema @return array<string,mixed>|null */
	private static function schemaItems( array $schema ): ?array {
		if ( isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
			return $schema['items'];
		}
		foreach ( array( 'anyOf', 'oneOf', 'allOf' ) as $key ) {
			if ( ! isset( $schema[ $key ] ) || ! is_array( $schema[ $key ] ) ) {
				continue;
			}
			foreach ( $schema[ $key ] as $variant ) {
				if ( is_array( $variant ) && isset( $variant['items'] ) && is_array( $variant['items'] ) ) {
					return $variant['items'];
				}
			}
		}
		return null;
	}

	/** @param array<int|string,mixed> $value */
	/** @param array<int|string> $path @param array<string,mixed> $schema */
	private static function isTrimField( string $tool, array $path, array $schema ): bool {
		$last = end( $path );
		if ( ! is_string( $last ) ) {
			return false;
		}
		$description = (string) ( $schema['description'] ?? '' );
		if ( str_contains( strtolower( $description ), 'trimmed' ) ) {
			return true;
		}
		if ( in_array( $tool, array( 'task_status_create', 'task_status_update' ), true ) && 'label' === $last ) {
			return true;
		}
		return 'text' === $last && in_array( 'items', $path, true ) && 'task_checklist_update' === $tool;
	}

	/** @param array<int|string> $path */
	private static function shouldApplyDefault( string $tool, array $path ): bool {
		$last = end( $path );
		return ! ( in_array( $tool, array( 'task_update', 'task_checklist_update' ), true ) && 'recurrence_scope' === $last );
	}

	/** @param array<int|string> $path */
	private static function trimmedFieldMessage( string $tool, array $path ): string {
		if ( 'task_checklist_update' === $tool && 'text' === (string) end( $path ) ) {
			return 'Checklist item text must contain at least 1 Unicode character.';
		}
		return 'Trimmed input must not be empty.';
	}

	private static function trimUnicode( string $value ): string {
		// Match ECMAScript String.prototype.trim(), including non-breaking and
		// ideographic spaces which PCRE's default \s class does not cover.
		$white_space = '\\x{0009}-\\x{000D}\\x{0020}\\x{00A0}\\x{1680}\\x{2000}-\\x{200A}\\x{2028}\\x{2029}\\x{202F}\\x{205F}\\x{3000}\\x{FEFF}';
		$trimmed    = preg_replace( '/^[' . $white_space . ']+|[' . $white_space . ']+$/u', '', $value );
		return is_string( $trimmed ) ? $trimmed : trim( $value );
	}

	private static function unicodeLength( string $value ): int {
		return (int) mb_strlen( $value, 'UTF-8' );
	}

	/** @param array<string,mixed> $value */
	private static function refine( string $name, array $value ): void {
		switch ( $name ) {
			case 'note_capture':
				self::validate_note_capture( $value );
				break;
			case 'note_update':
				self::validate_note_update( $value );
				break;
			case 'task_create':
				self::validateTask( $value, true );
				break;
			case 'task_update':
				self::validateTask( $value, false );
				self::requireOne( $value, self::taskMutableKeys(), 'Provide at least one task field to update.' );
				if ( ( $value['recurrence_scope'] ?? null ) === 'future' && ! array_key_exists( 'expected_series_version', $value ) ) {
					self::fail( 'expected_series_version is required when recurrence_scope is future.' );
				}
				break;
			case 'task_bulk_update':
				foreach ( (array) ( $value['updates'] ?? array() ) as $update ) {
					if ( ! is_array( $update ) || ! is_array( $update['changes'] ?? null ) ) continue;
					self::validateTask( $update['changes'], false );
					self::requireOne( $update['changes'], self::taskMutableKeys(), 'Provide at least one task field to update.' );
				}
				break;
			case 'task_create_subtask':
				self::validateTask( $value, true );
				break;
			case 'task_set_assignments':
				self::requireOne( $value, array( 'assignee_ids', 'supervisor_ids' ), 'Provide assignee_ids, supervisor_ids, or both.' );
				break;
			case 'task_checklist_update':
				self::validateChecklist( $value );
				break;
			case 'task_status_update':
				self::requireOne( $value, array( 'label', 'color', 'is_active' ), 'Provide label, color, or is_active to update the status.' );
				break;
			case 'task_status_create':
			case 'task_set_status':
			case 'task_reopen':
				self::validateStatusInputKey( $value['status'] ?? null );
				if ( ( $value['status'] ?? null ) === 'done' ) {
					self::fail( 'task_reopen' === $name ? 'A reopened task must use an open workflow status.' : 'Use task_complete when completing a task so actual time is resolved explicitly.' );
				}
				break;
			case 'task_set_schedule':
				self::requireOne( $value, array( 'start_date', 'deadline', 'deadline_days_after_start', 'notify_deadline', 'notify_days_before', 'change_comment' ), 'Provide at least one schedule field.' );
				self::validateDateOrder( $value );
				break;
			case 'project_update':
				self::requireOne( $value, array( 'name', 'description', 'deadline', 'assigned_persons', 'supervisor_persons' ), 'Provide at least one project field to update.' );
				break;
			case 'project_reference_add':
				self::validateProjectReference( $value );
				break;
			case 'task_list':
			case 'task_list_visible':
				if ( ! empty( $value['assigned_to_me'] ) && array_key_exists( 'assignee_id', $value ) ) {
					self::fail( 'Use assigned_to_me or assignee_id, not both.' );
				}
				if ( isset( $value['fields'] ) && is_array( $value['fields'] ) && count( $value['fields'] ) !== count( array_unique( $value['fields'], SORT_REGULAR ) ) ) {
					self::fail( 'Task response fields must be unique.' );
				}
				break;
			case 'project_reference_import':
				if ( isset( $value['references'] ) && is_array( $value['references'] ) ) {
					foreach ( $value['references'] as $reference ) {
						if ( is_array( $reference ) ) {
							self::validateProjectReference( $reference );
						}
					}
				}
				break;
			case 'task_complete':
				if ( empty( $value['no_personal_work'] ) && empty( $value['not_tracked'] ) && ( ! array_key_exists( 'actual_seconds', $value ) || null === $value['actual_seconds'] ) ) {
					self::fail( 'Provide actual_seconds, use not_tracked, or select the supervisor completion mode.' );
				}
				break;
			case 'task_time_resolve':
				if ( empty( $value['not_tracked'] ) && ( ! array_key_exists( 'actual_seconds', $value ) || null === $value['actual_seconds'] ) ) {
					self::fail( 'Provide actual_seconds or set not_tracked=true.' );
				}
				break;
			case 'work_log':
				self::validateWorkLog( $value );
				break;
			case 'work_update':
				self::validateWorkUpdate( $value );
				break;
			case 'work_type_update':
				self::requireOne( $value, array( 'label', 'is_active' ), 'Provide label or is_active to update the work type.' );
				break;
			case 'work_report':
			case 'work_list':
			case 'group_work_logs':
			case 'group_work_log':
			case 'group_work_report':
			case 'report_get':
			case 'board_get_summary':
				self::validatePeriod( $value );
				break;
			case 'project_plan':
				self::validateProjectPlan( $value );
				break;
			case 'batch_execute':
				self::validateBatch( $value );
				break;
		}
	}

	/**
	 * Validates note capture destination and source identities.
	 *
	 * @param array<string,mixed> $value Normalized note capture input.
	 */
	private static function validate_note_capture( array $value ): void {
		$scope = array_key_exists( 'scope', $value ) ? $value['scope'] : 'private';
		if ( 'board' === $scope && ! array_key_exists( 'board_name', $value ) ) {
			self::fail( 'note_capture scope=board requires board_name.' );
		}
		if ( 'board' !== $scope && array_key_exists( 'board_name', $value ) ) {
			self::fail( 'note_capture board_name is allowed only with scope=board.' );
		}
		self::validate_note_sources( $value );
	}

	/**
	 * Validates note update fields and source identities.
	 *
	 * @param array<string,mixed> $value Normalized note update input.
	 */
	private static function validate_note_update( array $value ): void {
		if ( array_key_exists( 'content_format', $value ) && ! array_key_exists( 'content', $value ) ) {
			self::fail( 'Note content format requires content.' );
		}
		self::requireOne( $value, array( 'title', 'content', 'instructions', 'category_id', 'sources' ), 'Provide at least one note field to update.' );
		self::validate_note_sources( $value );
	}

	/**
	 * Requires each supplied source to have a nonempty URL or external identity.
	 *
	 * @param array<string,mixed> $value Normalized note input.
	 */
	private static function validate_note_sources( array $value ): void {
		if ( ! array_key_exists( 'sources', $value ) ) {
			return;
		}
		foreach ( $value['sources'] as $source ) {
			if ( ! is_array( $source ) ) {
				self::fail( 'Each note source requires a nonempty URL or external identity.' );
			}
			$has_url         = is_string( $source['url'] ?? null ) && '' !== self::trimUnicode( $source['url'] );
			$has_external_id = is_string( $source['external_id'] ?? null ) && '' !== self::trimUnicode( $source['external_id'] );
			if ( ! $has_url && ! $has_external_id ) {
				self::fail( 'Each note source requires a nonempty URL or external identity.' );
			}
		}
	}

	/** @param array<string,mixed> $value */
	private static function validateTask( array $value, bool $creating, bool $validateRecurrence = true ): void {
		self::validateDateOrder( $value );
		if ( ( $value['status'] ?? null ) === 'done' ) {
			self::fail( 'Create or update the task in an open state, then use task_complete so actual time is resolved explicitly.' );
		}
		self::validateStatusInputKey( $value['status'] ?? null );
		if ( ! $validateRecurrence || false === ( $value['is_recurring'] ?? null ) ) {
			return;
		}
		$frequency = $value['recurrence_frequency'] ?? null;
		if ( 'bi-weekly' === $frequency && array_key_exists( 'recurrence_interval', $value ) && 2 !== $value['recurrence_interval'] ) {
			self::fail( 'bi-weekly is a legacy alias for weekly with recurrence_interval 2; omit recurrence_interval or use 2.' );
		}
		if ( 'custom_weekly' === $frequency && empty( $value['recurrence_days'] ) ) {
			self::fail( 'custom_weekly requires one or more ISO weekdays in recurrence_days.' );
		}
		if ( 'monthly_weekday' === $frequency ) {
			if ( empty( $value['recurrence_days'] ) || str_contains( (string) $value['recurrence_days'], ',' ) ) {
				self::fail( 'monthly_weekday requires exactly one ISO weekday in recurrence_days.' );
			}
			if ( empty( $value['recurrence_month_week'] ) ) {
				self::fail( 'monthly_weekday requires recurrence_month_week.' );
			}
		} elseif ( $frequency && ! empty( $value['recurrence_month_week'] ) ) {
			self::fail( 'recurrence_month_week is supported only with monthly_weekday.' );
		} elseif ( $creating && ! empty( $value['recurrence_month_week'] ) ) {
			self::fail( 'Set recurrence_frequency to monthly_weekday when using recurrence_month_week.' );
		}
	}

	private static function validateStatusInputKey( mixed $status ): void {
		if ( is_string( $status ) && in_array( $status, array( 'all', 'open', 'missed-deadline', 'missed_deadline', 'pending_in-progress' ), true ) ) {
			self::fail( 'Use a registered workflow status key, not a task-list filter token.' );
		}
	}

	/** @param array<string,mixed> $value */
	private static function validateDateOrder( array $value ): void {
		if ( ! empty( $value['start_date'] ) && ! empty( $value['deadline'] ) && $value['start_date'] > $value['deadline'] ) {
			self::fail( 'deadline must be on or after start_date.' );
		}
		if ( ! empty( $value['start_date'] ) && ! empty( $value['recurrence_ends_on'] ) && $value['start_date'] > $value['recurrence_ends_on'] ) {
			self::fail( 'recurrence_ends_on must be on or after start_date.' );
		}
	}

	/** @param array<string,mixed> $value */
	private static function validateChecklist( array $value ): void {
		$ids = array();
		foreach ( (array) ( $value['items'] ?? array() ) as $item ) {
			if ( is_array( $item ) && array_key_exists( 'id', $item ) ) {
				$ids[] = $item['id'];
			}
		}
		if ( count( $ids ) !== count( array_unique( $ids, SORT_REGULAR ) ) ) {
			self::fail( 'Checklist item IDs must be unique.' );
		}
		if ( ( $value['recurrence_scope'] ?? null ) === 'future' && ! array_key_exists( 'expected_series_version', $value ) ) {
			self::fail( 'expected_series_version is required when recurrence_scope is future.' );
		}
	}

	/** @param array<string,mixed> $value */
	private static function validateProjectReference( array $value ): void {
		if ( 'dependency' === ( $value['relation_type'] ?? null ) ) {
			if ( ! array_key_exists( 'predecessor_task_id', $value ) ) self::fail( 'Dependency references require predecessor_task_id.' );
			if ( ! array_key_exists( 'successor_task_id', $value ) ) self::fail( 'Dependency references require successor_task_id.' );
			if ( array_key_exists( 'task_id', $value ) ) self::fail( 'Dependency references cannot include task_id.' );
			return;
		}
		if ( ! array_key_exists( 'task_id', $value ) ) self::fail( 'Association references require task_id.' );
		if ( array_key_exists( 'predecessor_task_id', $value ) ) self::fail( 'Association references cannot include predecessor_task_id.' );
		if ( array_key_exists( 'successor_task_id', $value ) ) self::fail( 'Association references cannot include successor_task_id.' );
	}

	/** @param array<string,mixed> $value */
	private static function validateWorkLog( array $value ): void {
		$shorthand = ( ! empty( $value['task_id'] ) ? 1 : 0 ) + ( ! empty( $value['board_name'] ) ? 1 : 0 );
		$allocations = isset( $value['allocations'] ) && is_array( $value['allocations'] ) ? $value['allocations'] : array();
		if ( $shorthand > 1 || ( $shorthand > 0 && count( $allocations ) > 0 ) ) self::fail( 'Use one shorthand target (task_id or board_name) or allocations, not both.' );
		self::validateAllocations( $allocations );
		$allocated = array_sum( array_map( static fn( $item ) => is_array( $item ) ? (int) ( $item['seconds'] ?? 0 ) : 0, $allocations ) );
		if ( isset( $value['duration_seconds'] ) && $allocated > $value['duration_seconds'] ) self::fail( 'Allocated seconds cannot exceed duration_seconds.' );
	}

	/** @param array<string,mixed> $value */
	private static function validateWorkUpdate( array $value ): void {
		self::requireOne( $value, array( 'title', 'notes', 'activity_type', 'work_date', 'duration_seconds', 'capacity', 'allocations' ), 'Provide at least one work-entry field to update.' );
		if ( ! array_key_exists( 'allocations', $value ) ) return;
		$allocations = is_array( $value['allocations'] ) ? $value['allocations'] : array();
		self::validateAllocations( $allocations );
		if ( array_key_exists( 'duration_seconds', $value ) ) {
			$allocated = array_sum( array_map( static fn( $item ) => is_array( $item ) ? (int) ( $item['seconds'] ?? 0 ) : 0, $allocations ) );
			if ( $allocated > $value['duration_seconds'] ) self::fail( 'Allocated seconds cannot exceed duration_seconds.' );
		}
	}

	/** @param array<int,mixed> $allocations */
	private static function validateAllocations( array $allocations ): void {
		$targets = array();
		foreach ( $allocations as $allocation ) {
			if ( ! is_array( $allocation ) ) continue;
			$hasTask  = ! empty( $allocation['task_id'] );
			$hasBoard = ! empty( $allocation['board_name'] );
			if ( $hasTask === $hasBoard ) self::fail( 'Provide exactly one of task_id or board_name.' );
			if ( $hasBoard && ! empty( $allocation['residual_handling'] ) ) self::fail( 'residual_handling applies only to task allocations.' );
			if ( $hasBoard && isset( $allocation['context'] ) && 'occurrence' !== $allocation['context'] ) self::fail( 'Task work context applies only to task allocations.' );
			if ( 'post_completion' === ( $allocation['context'] ?? null ) && ! empty( $allocation['residual_handling'] ) ) self::fail( 'Post-completion work is outside occurrence reconciliation and must not use residual_handling.' );
			$key = $hasTask ? 'task:' . (string) $allocation['task_id'] : 'board:' . (string) $allocation['board_name'];
			if ( in_array( $key, $targets, true ) ) self::fail( 'A task or board can appear only once in a work entry.' );
			$targets[] = $key;
		}
	}

	/** @param array<string,mixed> $value */
	private static function validatePeriod( array $value ): void {
		if ( 'custom' === ( $value['period'] ?? null ) && ( empty( $value['start_date'] ) || empty( $value['end_date'] ) ) ) self::fail( 'Custom reports require start_date and end_date.' );
		if ( ! empty( $value['start_date'] ) && ! empty( $value['end_date'] ) && $value['start_date'] > $value['end_date'] ) self::fail( 'end_date must be on or after start_date.' );
	}

	/** @param array<string,mixed> $value */
	private static function validateProjectPlan( array $value ): void {
		foreach ( (array) ( $value['tasks'] ?? array() ) as $index => $task ) {
			if ( ! is_array( $task ) ) continue;
			self::validateTask( $task, true );
			$dependencies = is_array( $task['depends_on_task_indexes'] ?? null ) ? $task['depends_on_task_indexes'] : array();
			if ( count( $dependencies ) !== count( array_unique( $dependencies, SORT_REGULAR ) ) ) self::fail( 'Dependency indexes must be unique.' );
			foreach ( $dependencies as $dependency ) {
				if ( $dependency >= $index ) self::fail( sprintf( 'Dependency index %s must reference an earlier task.', (string) $dependency ) );
			}
		}
	}

	/** @param array<string,mixed> $value */
	private static function validateBatch( array $value ): void {
		foreach ( (array) ( $value['actions'] ?? array() ) as $action ) {
			if ( ! is_array( $action ) ) continue;
			$type = $action['action'] ?? null;
			$data = is_array( $action['data'] ?? null ) ? $action['data'] : array();
			switch ( $type ) {
				case 'create_task': self::validateTask( $data, true ); break;
				case 'update_task': self::validateTask( $data, false, false ); self::requireOne( $data, self::taskMutableKeys(), 'Provide at least one task field to update.' ); break;
				case 'update_project': self::requireOne( $data, array( 'name', 'description', 'deadline', 'assigned_persons', 'supervisor_persons' ), 'Provide at least one project field to update.' ); break;
			}
		}
	}

	/** @return array<int,string> */
	private static function taskMutableKeys(): array {
		return array( 'name', 'description', 'description_format', 'status', 'priority', 'estimated_effort_seconds', 'task_type', 'bug_url', 'start_date', 'deadline', 'deadline_days_after_start', 'category_id', 'project_id', 'parent_task_id', 'predecessors', 'is_recurring', 'recurrence_frequency', 'recurrence_interval', 'recurrence_days', 'recurrence_month_week', 'recurrence_ends_on', 'notify_deadline', 'notify_days_before', 'archived', 'attachment_type', 'attachment_url', 'attachment_post_id', 'attachment_filename', 'assigned_persons', 'supervisor_persons', 'change_comment' );
	}

	/** @param array<string,mixed> $value @param array<int,string> $keys */
	private static function requireOne( array $value, array $keys, string $message ): void {
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $value ) ) return;
		}
		self::fail( $message );
	}

	private static function fail( string $message ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- this is an exception message, not rendered output.
		throw new \InvalidArgumentException( $message );
	}
}

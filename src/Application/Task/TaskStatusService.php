<?php

namespace Pandatask\Application\Task;

use Pandatask\Infrastructure\Persistence\TaskStatusRepository;
use WP_Error;

/**
 * Board-scoped task status registry.
 *
 * Built-ins are logical defaults. A row is created only when a board changes
 * one of those defaults or adds a custom status, which keeps new boards ready
 * without a separate board provisioning step.
 */
final class TaskStatusService {

    private const MAX_STATUSES_PER_BOARD = 40;

	/** Canonical source labels used to recognise stored default values. */
	private const DEFAULT_LABELS = array(
		'pending'     => 'Pending',
		'in-progress' => 'In progress',
		'blocked'     => 'Blocked',
		'deferred'    => 'Deferred',
		'done'        => 'Done',
    );

	/**
	 * Built-in status definitions with their display labels translated.
	 *
	 * @return array<string,array{label:string,color:string}>
	 */
	private static function defaults(): array {
		return array(
			'pending'     => array(
				'label' => __( 'Pending', 'pandatask' ),
				'color' => '#b7791f',
			),
			'in-progress' => array(
				'label' => __( 'In progress', 'pandatask' ),
				'color' => '#384d68',
			),
			'blocked'     => array(
				'label' => __( 'Blocked', 'pandatask' ),
				'color' => '#b44545',
			),
			'deferred'    => array(
				'label' => __( 'Deferred', 'pandatask' ),
				'color' => '#76628d',
			),
			'done'        => array(
				'label' => __( 'Done', 'pandatask' ),
				'color' => '#3e8d63',
			),
		);
	}

	/**
	 * Whether a stored label is still one of the built-in defaults, including
	 * the pre-sentence-case In Progress value rows may already hold.
	 *
	 * @param string $key   Status key.
	 * @param string $label Stored label.
	 * @return bool
	 */
	private static function is_default_label( $key, $label ): bool {
		$canonical = self::DEFAULT_LABELS[ $key ] ?? null;
		if ( null === $canonical ) {
			return false;
		}
		if ( 0 === strcmp( $canonical, (string) $label ) ) {
			return true;
		}
		return 'in-progress' === $key && 0 === strcmp( 'In Progress', (string) $label );
	}

    private const RESERVED_KEYS = array(
        'open',
        'all',
        'pending_in-progress',
        'missed-deadline',
        'missed_deadline',
    );

    private $repository;

    public function __construct( $repository = null ) {
        $this->repository = $repository ?: new TaskStatusRepository();
    }

	/**
	 * @param string $board_name Board name.
	 * @return array<int,array{key:string,label:string,color:string,is_active:bool,is_system:bool,version:int,sort_order:int}>
	 */
	public function getStatuses( $board_name ): array {
		$board_name = sanitize_key( $board_name );
		$rows       = $this->repository->findForBoard( $board_name );
		$by_key     = array();

		foreach ( (array) $rows as $row ) {
			$key = sanitize_key( $row->status_key ?? '' );
			if ( '' !== $key ) {
				$by_key[ $key ] = $row;
			}
		}

		// Stored sort_order wins. A row stored with zero (written by a
		// version that did not assign an order, for example during a
		// rollback window) sits after the highest stored order instead
		// of falling back into the middle of the list; with no positive
		// stored order anywhere, zero rows keep the legacy order
		// (built-ins first in declaration order, then customs in the
		// order the repository returned them). Done is moved last below
		// whatever order it carried.
		$highest_stored = 0;
		foreach ( $by_key as $stored_row ) {
			$highest_stored = max( $highest_stored, isset( $stored_row->sort_order ) ? (int) $stored_row->sort_order : 0 );
		}
		$zero_index    = 0;
		$entries       = array();
		$default_index = 0;
		$defaults      = self::defaults();
		foreach ( $defaults as $key => $default ) {
			++$default_index;
			$row       = $by_key[ $key ] ?? null;
			$is_active = $row ? (bool) $row->is_active : true;
			if ( $this->isProtectedSystemKey( $key ) ) {
				$is_active = true;
			}
			$fallback = $default_index * 10;
			$stored   = $row && isset( $row->sort_order ) ? (int) $row->sort_order : 0;
			if ( $stored > 0 ) {
				$order = $stored;
			} elseif ( $row && $highest_stored > 0 ) {
				++$zero_index;
				$order = $highest_stored + $zero_index * 10;
			} else {
				$order = $fallback;
			}
			$stored_label = $row ? (string) $row->label : '';
			$label        = '' !== $stored_label && ! self::is_default_label( $key, $stored_label )
				? $stored_label
				: $default['label'];
			$entries[]    = array(
				'definition' => $this->definition(
					$key,
					$label,
					$row ? (string) $row->color : $default['color'],
					$is_active,
					true,
					$row ? (int) $row->version : 0,
					$order
				),
				'order'      => $order,
				'fallback'   => $fallback,
			);
			unset( $by_key[ $key ] );
		}

		$custom_index = 0;
		foreach ( $by_key as $key => $row ) {
			++$custom_index;
			$fallback = 50 + $custom_index * 10;
			$stored   = isset( $row->sort_order ) ? (int) $row->sort_order : 0;
			if ( $stored > 0 ) {
				$order = $stored;
			} elseif ( $highest_stored > 0 ) {
				++$zero_index;
				$order = $highest_stored + $zero_index * 10;
			} else {
				$order = $fallback;
			}
			$entries[] = array(
				'definition' => $this->definition(
					$key,
					(string) ( $row->label ?? '' ),
					(string) ( $row->color ?? '#6b7280' ),
					(bool) ( $row->is_active ?? false ),
					false,
					(int) ( $row->version ?? 1 ),
					$order
				),
				'order'      => $order,
				'fallback'   => $fallback,
			);
		}

		usort(
			$entries,
			static function ( $left, $right ) {
				$by_order = $left['order'] <=> $right['order'];
				return 0 !== $by_order ? $by_order : $left['fallback'] <=> $right['fallback'];
			}
		);

		// Done is fixed last, whatever order was stored for it.
		$ordered = array_values(
			array_filter(
				$entries,
				static function ( $entry ) {
					return 'done' !== $entry['definition']['key'];
				}
			)
		);
		foreach ( $entries as $entry ) {
			if ( 'done' === $entry['definition']['key'] ) {
				$ordered[] = $entry;
			}
		}

		$statuses = array();
		foreach ( $ordered as $index => $entry ) {
			$definition               = $entry['definition'];
			$definition['sort_order'] = ( $index + 1 ) * 10;
			$statuses[]               = $definition;
		}

		return $statuses;
	}

	/**
	 * Statuses with the number of tasks currently using each one. Only the
	 * statuses endpoint needs the counts, so they are not part of the
	 * definition every internal caller reads.
	 *
	 * @param string $board_name Board name.
	 * @return array<int,array<string,mixed>>
	 */
	public function getStatusesWithTaskCounts( $board_name ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing camelCase service API.
		$statuses = $this->getStatuses( $board_name );
		$counts   = method_exists( $this->repository, 'taskCountsForBoard' )
			? (array) $this->repository->taskCountsForBoard( sanitize_key( $board_name ) )
			: array();

		foreach ( $statuses as $index => $status ) {
			$statuses[ $index ]['task_count'] = (int) ( $counts[ $status['key'] ] ?? 0 );
		}

		return $statuses;
	}

    public function getDefinition( $board_name, $status_key ) {
        $status_key = sanitize_key( $status_key );
        if ( ! $this->isValidStatusKey( $status_key ) ) {
            return null;
        }

        foreach ( $this->getStatuses( $board_name ) as $definition ) {
            if ( $definition['key'] === $status_key ) {
                return $definition;
            }
        }

        return null;
    }

    public function isAllowed( $board_name, $status_key ): bool {
        $definition = $this->getDefinition( $board_name, $status_key );

        return is_array( $definition ) && ! empty( $definition['is_active'] );
    }

    public function createStatus( $board_name, array $data ) {
        $board_name = sanitize_key( $board_name );
        if ( '' === $board_name || strlen( $board_name ) > 191 ) {
            return $this->error( 'rest_invalid_param', __( 'A valid board name is required.', 'pandatask' ) );
        }

        $label = trim( sanitize_text_field( $data['label'] ?? '' ) );
        $color = $this->normalizeColor( $data['color'] ?? '' );
        if ( '' === $label ) {
            return $this->error( 'rest_invalid_param', __( 'A status label is required.', 'pandatask' ) );
        }
        if ( $this->stringLength( $label ) > 80 ) {
            return $this->error( 'rest_invalid_param', __( 'Status labels cannot exceed 80 characters.', 'pandatask' ) );
        }
        if ( is_wp_error( $color ) ) {
            return $color;
        }

        $statuses = $this->getStatuses( $board_name );
        if ( count( $statuses ) >= self::MAX_STATUSES_PER_BOARD ) {
            return $this->error( 'rest_invalid_param', __( 'A board cannot have more than 40 statuses.', 'pandatask' ) );
        }
        foreach ( $statuses as $status ) {
            if ( 0 === strcasecmp( $status['label'], $label ) ) {
                return $this->error( 'rest_invalid_param', __( 'A status with that label already exists.', 'pandatask' ) );
            }
        }

        $status_key = $this->generateKey( $label, $statuses );
        if ( is_wp_error( $status_key ) ) {
            return $status_key;
        }

        $sort_order = $statuses ? max( array_column( $statuses, 'sort_order' ) ) : 50;
        if ( ! $this->repository->insert( $board_name, $status_key, $label, $color, 1, 1, (int) $sort_order ) ) {
            return new WP_Error( 'pandatask_status_conflict', __( 'The status could not be created because it already exists.', 'pandatask' ), array( 'status' => 409 ) );
        }

        return $this->getDefinition( $board_name, $status_key );
    }

    public function updateStatus( $board_name, $status_key, array $data ) {
        $board_name = sanitize_key( $board_name );
        $status_key = sanitize_key( $status_key );

        if ( ! $this->isValidStatusKey( $status_key ) ) {
            return $this->error( 'rest_invalid_param', __( 'Invalid status key.', 'pandatask' ) );
        }
        if ( ! array_key_exists( 'expected_version', $data ) || ! is_int( $data['expected_version'] ) || $data['expected_version'] < 0 ) {
            return new WP_Error( 'rest_invalid_param', __( 'expected_version must be a nonnegative integer.', 'pandatask' ), array( 'status' => 422 ) );
        }

        $current = $this->getDefinition( $board_name, $status_key );
        if ( ! $current ) {
            return new WP_Error( 'rest_not_found', __( 'Status not found.', 'pandatask' ), array( 'status' => 404 ) );
        }
        if ( (int) $data['expected_version'] !== (int) $current['version'] ) {
            return $this->staleError( $current );
        }

        $changes = array();
        if ( array_key_exists( 'label', $data ) ) {
            $label = trim( sanitize_text_field( $data['label'] ) );
            if ( '' === $label || $this->stringLength( $label ) > 80 ) {
                return $this->error( 'rest_invalid_param', __( 'Status labels must be between 1 and 80 characters.', 'pandatask' ) );
            }
            foreach ( $this->getStatuses( $board_name ) as $status ) {
                if ( $status['key'] !== $status_key && 0 === strcasecmp( $status['label'], $label ) ) {
                    return $this->error( 'rest_invalid_param', __( 'A status with that label already exists.', 'pandatask' ) );
                }
            }
			$canonical = self::DEFAULT_LABELS[ $status_key ] ?? null;
			$defaults  = self::defaults();
			if ( null !== $canonical && ( $canonical === $label || ( $defaults[ $status_key ]['label'] ?? '' ) === $label ) ) {
				$label = $canonical;
			}
            $changes['label'] = $label;
        }
        if ( array_key_exists( 'color', $data ) ) {
            $color = $this->normalizeColor( $data['color'] );
            if ( is_wp_error( $color ) ) {
                return $color;
            }
            $changes['color'] = $color;
        }
        if ( array_key_exists( 'is_active', $data ) ) {
            if ( ! is_bool( $data['is_active'] ) && ! in_array( $data['is_active'], array( 0, 1 ), true ) ) {
                return $this->error( 'rest_invalid_param', __( 'is_active must be boolean.', 'pandatask' ) );
            }
            if ( $this->isProtectedSystemKey( $status_key ) && ! rest_sanitize_boolean( $data['is_active'] ) ) {
                return new WP_Error( 'rest_invalid_param', __( 'Pending, in-progress, and done statuses cannot be archived.', 'pandatask' ), array( 'status' => 422 ) );
            }
            $changes['is_active'] = rest_sanitize_boolean( $data['is_active'] ) ? 1 : 0;
        }

        if ( $this->isProtectedSystemKey( $status_key ) ) {
            $changes['is_active'] = 1;
        }

        $row = $this->repository->find( $board_name, $status_key );
        if ( ! $row ) {
			$stored_label = $changes['label'] ?? ( self::DEFAULT_LABELS[ $status_key ] ?? $current['label'] );
            if ( ! $this->repository->insert(
                $board_name,
                $status_key,
				$stored_label,
                $changes['color'] ?? $current['color'],
                $changes['is_active'] ?? 1,
                1,
                (int) ( $current['sort_order'] ?? 0 )
            ) ) {
                return new WP_Error( 'pandatask_status_conflict', __( 'The status changed before it could be updated.', 'pandatask' ), array( 'status' => 409 ) );
            }
        } else {
            $updated = $this->repository->update( $board_name, $status_key, $changes, (int) $data['expected_version'] );
            if ( false === $updated ) {
                foreach ( $this->getStatuses( $board_name ) as $status ) {
                    if ( $status['key'] !== $status_key && 0 === strcasecmp( $status['label'], $changes['label'] ?? $current['label'] ) ) {
                        return $this->error( 'pandatask_status_label_conflict', __( 'Another state already uses this label. Choose a different name.', 'pandatask' ), 409 );
                    }
                }
                return $this->error( 'pandatask_status_update_failed', __( 'The status could not be updated.', 'pandatask' ), 500 );
            }
            if ( 0 === $updated ) {
                return $this->staleError( $this->getDefinition( $board_name, $status_key ) ?: $current );
            }
        }

        return $this->getDefinition( $board_name, $status_key );
    }

	/**
	 * Store a new status order. The list must name every status exactly
	 * once; Done is moved last whatever position was sent for it.
	 *
	 * @param string $board_name Board name.
	 * @param mixed  $ordered_keys Requested status keys in the new order.
	 * @return array|WP_Error The reordered definitions, or the refusal.
	 * @throws \Throwable When a repository call fails after the transaction began; it is rolled back first.
	 */
	public function reorderStatuses( $board_name, $ordered_keys ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing camelCase service API.
		$board_name = sanitize_key( $board_name );
		if ( '' === $board_name || ! is_array( $ordered_keys ) ) {
			return $this->error( 'rest_invalid_param', __( 'A status order is required.', 'pandatask' ) );
		}

		$keys = array();
		foreach ( $ordered_keys as $key ) {
			if ( ! is_string( $key ) ) {
				return $this->error( 'rest_invalid_param', __( 'A status order is required.', 'pandatask' ) );
			}
			$keys[] = sanitize_key( $key );
		}

		$current        = $this->getStatuses( $board_name );
		$current_keys   = array_column( $current, 'key' );
		$sorted_keys    = $keys;
		$sorted_current = $current_keys;
		sort( $sorted_keys );
		sort( $sorted_current );
		if ( $sorted_keys !== $sorted_current ) {
			return $this->error( 'rest_invalid_param', __( 'The status order must list every status exactly once.', 'pandatask' ) );
		}

		$by_key = array();
		foreach ( $current as $status ) {
			$by_key[ $status['key'] ] = $status;
		}
		$new_order   = array_values(
			array_filter(
				$keys,
				static function ( $key ) {
					return 'done' !== $key;
				}
			)
		);
		$new_order[] = 'done';

		$transaction_started = method_exists( $this->repository, 'begin_transaction' )
			&& method_exists( $this->repository, 'commit_transaction' )
			&& method_exists( $this->repository, 'rollback_transaction' )
			&& true === $this->repository->begin_transaction();

		try {
			foreach ( $new_order as $index => $key ) {
				$definition = $by_key[ $key ];
				$sort_order = ( $index + 1 ) * 10;
				$row        = $this->repository->find( $board_name, $key );
				if ( ! $row ) {
					$stored_label = self::DEFAULT_LABELS[ $key ] ?? $definition['label'];
					$saved        = $this->repository->insert(
						$board_name,
						$key,
						$stored_label,
						$definition['color'],
						! empty( $definition['is_active'] ) ? 1 : 0,
						1,
						$sort_order
					);
				} else {
					$saved = $this->repository->update(
						$board_name,
						$key,
						array( 'sort_order' => $sort_order ),
						(int) ( $row->version ?? 0 )
					);
				}
				if ( false === $saved || 0 === $saved ) {
					if ( $transaction_started ) {
						$this->repository->rollback_transaction();
						$transaction_started = false;
					}
					return new WP_Error( 'pandatask_status_order_conflict', __( 'The status order changed before it could be saved. Reload the status list and try again.', 'pandatask' ), array( 'status' => 409 ) );
				}
			}
		} catch ( \Throwable $throwable ) {
			if ( $transaction_started ) {
				$this->repository->rollback_transaction();
			}
			throw $throwable;
		}

		if ( $transaction_started && ! $this->repository->commit_transaction() ) {
			$this->repository->rollback_transaction();
			return $this->error( 'pandatask_status_order_failed', __( 'The status order could not be saved. Try again.', 'pandatask' ), 500 );
		}

		return $this->getStatuses( $board_name );
	}

	/**
	 * Delete a custom status, but only while no task uses it.
	 *
	 * @param string $board_name Board name.
	 * @param string $status_key Status key.
	 * @return bool|WP_Error True when deleted, or the refusal.
	 */
	public function deleteStatus( $board_name, $status_key ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing camelCase service API.
		$board_name = sanitize_key( $board_name );
		$status_key = sanitize_key( $status_key );

		if ( ! $this->isValidStatusKey( $status_key ) ) {
			return $this->error( 'rest_invalid_param', __( 'Invalid status key.', 'pandatask' ) );
		}

		$current = $this->getDefinition( $board_name, $status_key );
		if ( ! $current ) {
			return new WP_Error( 'rest_not_found', __( 'Status not found.', 'pandatask' ), array( 'status' => 404 ) );
		}
		if ( ! empty( $current['is_system'] ) ) {
			return $this->error( 'rest_invalid_param', __( 'This status cannot be deleted.', 'pandatask' ) );
		}

		$counts = method_exists( $this->repository, 'taskCountsForBoard' )
			? (array) $this->repository->taskCountsForBoard( $board_name )
			: array();
		if ( (int) ( $counts[ $status_key ] ?? 0 ) > 0 ) {
			return new WP_Error( 'pandatask_status_in_use', __( 'A task uses this status, so it cannot be deleted. Archive it instead.', 'pandatask' ), array( 'status' => 409 ) );
		}

		if ( ! method_exists( $this->repository, 'delete' ) || ! $this->repository->delete( $board_name, $status_key ) ) {
			return $this->error( 'pandatask_status_delete_failed', __( 'The status could not be deleted.', 'pandatask' ), 500 );
		}

		return true;
	}

    public function isValidStatusKey( $status_key ): bool {
        return is_string( $status_key ) && (bool) preg_match( '/^[a-z0-9][a-z0-9-]{0,19}$/', $status_key );
    }

    private function definition( $key, $label, $color, $is_active, $is_system, $version, $sort_order = 0 ): array {
        return array(
            'key'        => (string) $key,
            'label'      => (string) $label,
            'color'      => (string) $color,
            'is_active'  => (bool) $is_active,
            'is_system'  => (bool) $is_system,
            'version'    => max( 0, (int) $version ),
            'sort_order' => max( 0, (int) $sort_order ),
        );
    }

    private function generateKey( $label, array $statuses ) {
        $source = function_exists( 'remove_accents' ) ? remove_accents( $label ) : $label;
        $source = strtolower( (string) $source );
        $source = preg_replace( '/[^a-z0-9]+/', '-', $source );
        $source = trim( (string) $source, '-' );
        $source = substr( $source, 0, 20 );
        $source = rtrim( $source, '-' );

        if ( '' === $source || ! $this->isValidStatusKey( $source ) ) {
            return $this->error( 'rest_invalid_param', __( 'The status label cannot produce a valid status key.', 'pandatask' ) );
        }

        $existing = array();
        foreach ( $statuses as $status ) {
            if ( isset( $status['key'] ) ) {
                $existing[ $status['key'] ] = true;
            }
        }
        if ( $this->isReservedKey( $source ) ) {
            return $this->error( 'rest_invalid_param', __( 'That status key is reserved.', 'pandatask' ) );
        }

        $candidate = $source;
        $suffix = 2;
        while ( isset( $existing[ $candidate ] ) ) {
            $suffix_text = '-' . $suffix++;
            $candidate = substr( $source, 0, 20 - strlen( $suffix_text ) ) . $suffix_text;
            if ( ! $this->isValidStatusKey( $candidate ) ) {
                return $this->error( 'rest_invalid_param', __( 'No unique status key is available for that label.', 'pandatask' ) );
            }
        }

        return $candidate;
    }

    private function isReservedKey( $key ): bool {
		return in_array( $key, array_merge( array_keys( self::DEFAULT_LABELS ), self::RESERVED_KEYS ), true );
    }

    private function isProtectedSystemKey( $key ): bool {
        return in_array( $key, array( 'pending', 'in-progress', 'done' ), true );
    }

    private function normalizeColor( $color ) {
        $color = strtolower( trim( (string) $color ) );
        if ( ! preg_match( '/^#[0-9a-f]{6}$/', $color ) ) {
            return new WP_Error( 'rest_invalid_param', __( 'Status colour must be a six-digit hexadecimal value such as #b7791f.', 'pandatask' ), array( 'status' => 422 ) );
        }

        return $color;
    }

    private function stringLength( $value ): int {
        return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
    }

    private function staleError( array $current ) {
        return new WP_Error(
            'pandatask_status_version_conflict',
            __( 'The status changed before it could be updated. Reload the status list and try again.', 'pandatask' ),
            array( 'status' => 409, 'current_version' => (int) ( $current['version'] ?? 0 ) )
        );
    }

    private function error( $code, $message, $status = 422 ) {
        return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
    }
}

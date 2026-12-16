<?php

/**
 * Completion-created work entries must be dated in the site time zone.
 *
 * Occurrence completion timestamps are stored in UTC, so taking the first
 * ten characters dates entries by the UTC calendar day. Across midnight
 * in the site time zone that puts the entry on the wrong work day.
 *
 * Run with: php tests/completion-work-date.php
 */

namespace Pandatask\Infrastructure\Persistence {
	final class DatabaseContext {
		public static function getDbPrefix() {
			return 'wp_pandat69_';
		}

		public static function beginTransaction() {
			return true;
		}

		public static function commit() {
			return true;
		}

		public static function rollback() {
			return true;
		}
	}
}

namespace {
	$GLOBALS['completion_work_date_timezone'] = 'Pacific/Auckland';

	if ( ! function_exists( '__' ) ) {
		function __( $text, $domain = null ) {
			unset( $domain );
			return $text;
		}
	}

	if ( ! function_exists( 'absint' ) ) {
		function absint( $value ) {
			return abs( (int) $value );
		}
	}

	if ( ! function_exists( 'sanitize_key' ) ) {
		function sanitize_key( $key ) {
			return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $key ) );
		}
	}

	if ( ! function_exists( 'sanitize_text_field' ) ) {
		function sanitize_text_field( $value ) {
			return trim( (string) $value );
		}
	}

	if ( ! function_exists( 'wp_kses_post' ) ) {
		function wp_kses_post( $value ) {
			return (string) $value;
		}
	}

	if ( ! function_exists( 'wp_date' ) ) {
		function wp_date( $format, $timestamp = null ) {
			return gmdate( $format, null === $timestamp ? time() : $timestamp );
		}
	}

	if ( ! function_exists( 'wp_timezone' ) ) {
		function wp_timezone() {
			return new \DateTimeZone( $GLOBALS['completion_work_date_timezone'] );
		}
	}

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {
			private $code;

			public function __construct( $code, $message = '', $data = null ) {
				unset( $message, $data );
				$this->code = $code;
			}

			public function get_error_code() {
				return $this->code;
			}
		}
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $value ) {
			return $value instanceof WP_Error;
		}
	}

	require_once dirname( __DIR__ ) . '/src/Domain/Work/TimeReconciler.php';
	require_once dirname( __DIR__ ) . '/src/Application/Work/TaskTimeService.php';

	use Pandatask\Application\Work\TaskTimeService;
	use Pandatask\Domain\Work\TimeReconciler;

	final class CompletionWorkDateWorkRepository {
		public $specific_seconds = 1800;
		public $inserted = array();
		private $next_id = 600;

		public function specificSecondsForOccurrenceUser( $occurrence_id, $user_id, $exclude_residual = true ) {
			unset( $occurrence_id, $user_id, $exclude_residual );
			return $this->specific_seconds;
		}

		public function findById( $entry_id ) {
			unset( $entry_id );
			return null;
		}

		public function insert( array $data ) {
			$entry_id = $this->next_id++;
			$this->inserted[] = (object) array_merge( $data, array( 'id' => $entry_id ) );
			return $entry_id;
		}

		public function update( $entry_id, array $data ) {
			unset( $entry_id, $data );
			return true;
		}

		public function replaceAllocations( $entry_id, array $allocations ) {
			unset( $entry_id, $allocations );
			return true;
		}
	}

	final class CompletionWorkDateTimeRepository {
		public function latest( $occurrence_id, $user_id ) {
			unset( $occurrence_id, $user_id );
			return null;
		}

		public function insertRevision( array $data ) {
			unset( $data );
			return 1;
		}
	}

	final class CompletionWorkDateOccurrenceRepository {
		public $completed_at;

		public function __construct( $completed_at ) {
			$this->completed_at = $completed_at;
		}

		public function findById( $occurrence_id ) {
			if ( 77 !== (int) $occurrence_id ) {
				return null;
			}
			return (object) array(
				'id'                     => 77,
				'task_id'                => 42,
				'state'                  => 'open',
				'completed_at'           => $this->completed_at,
				'task_name_snapshot'     => 'Completed task',
				'board_name_snapshot'    => 'audit-board',
				'project_id_snapshot'    => null,
				'project_name_snapshot'  => null,
				'category_id_snapshot'   => null,
				'category_name_snapshot' => null,
			);
		}
	}

	final class CompletionWorkDateAuditRepository {
		public function record( $entity_type, $entity_id, $action, $actor_id, $before, $after ) {
			unset( $entity_type, $entity_id, $action, $actor_id, $before, $after );
			return true;
		}
	}

	final class CompletionWorkDateWorkTypeService {
		public function isActive( $key, $user_id ) {
			unset( $user_id );
			return 'development' === $key;
		}

		public function label( $key, $user_id ) {
			unset( $key, $user_id );
			return 'Development';
		}
	}

	$failures = array();
	$assert = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};

	$resolve = static function ( $completed_at, $timezone, array $options = array() ) {
		$GLOBALS['completion_work_date_timezone'] = $timezone;
		$work_repository = new CompletionWorkDateWorkRepository();
		$service = new TaskTimeService(
			$work_repository,
			new CompletionWorkDateTimeRepository(),
			new CompletionWorkDateOccurrenceRepository( $completed_at ),
			new CompletionWorkDateAuditRepository(),
			new TimeReconciler(),
			new CompletionWorkDateWorkTypeService()
		);
		$result = $service->resolveOccurrence( 77, 8, 3600, false, 42, $options );
		return array( $result, $work_repository->inserted );
	};

	// 11:30 UTC on 12 December is 00:30 on 13 December in Auckland.
	list( $result, $inserted ) = $resolve( '2026-12-12 11:30:00', 'Pacific/Auckland' );
	$assert( ! is_wp_error( $result ), 'Residual completion in Auckland should resolve.' );
	$assert(
		1 === count( $inserted ) && '2026-12-13' === $inserted[0]->work_date,
		'Residual entry should be dated 13 December in Auckland, got ' . ( $inserted[0]->work_date ?? 'none' ) . '.'
	);

	// Itemised entries created at completion take the same site date.
	list( $result, $inserted ) = $resolve(
		'2026-12-12 11:30:00',
		'Pacific/Auckland',
		array(
			'work_items' => array(
				array(
					'duration_seconds' => 600,
					'activity_type'    => 'development',
					'title'            => 'Detail',
				),
			),
		)
	);
	$assert( ! is_wp_error( $result ), 'Itemised completion in Auckland should resolve.' );
	$work_dates = array_map(
		static function ( $entry ) {
			return $entry->work_date;
		},
		$inserted
	);
	$assert(
		array() !== $work_dates && array( '2026-12-13' ) === array_values( array_unique( $work_dates ) ),
		'Itemised entries should be dated 13 December in Auckland, got ' . implode( ', ', $work_dates ) . '.'
	);

	// 05:00 UTC on 12 December is still 11 December in Los Angeles.
	list( $result, $inserted ) = $resolve( '2026-12-12 05:00:00', 'America/Los_Angeles' );
	$assert( ! is_wp_error( $result ), 'Residual completion in Los Angeles should resolve.' );
	$assert(
		1 === count( $inserted ) && '2026-12-11' === $inserted[0]->work_date,
		'Residual entry should be dated 11 December in Los Angeles, got ' . ( $inserted[0]->work_date ?? 'none' ) . '.'
	);

	// Without a completion timestamp the entry falls back to today.
	list( $result, $inserted ) = $resolve( null, 'Pacific/Auckland' );
	$assert( ! is_wp_error( $result ), 'Completion without a timestamp should resolve.' );
	$assert(
		1 === count( $inserted ) && gmdate( 'Y-m-d' ) === $inserted[0]->work_date,
		'Completion without a timestamp should use the current site date.'
	);

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "Completion work date tests passed.\n";
}

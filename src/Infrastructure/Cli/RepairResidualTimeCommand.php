<?php
/**
 * Remove, relink or report live residual entries by latest revision.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Cli;

use Pandatask\Application\Work\TaskTimeService;

/** Defaults to a dry run; --apply removes and relinks listed entries. */
final class RepairResidualTimeCommand {

	/**
	 * Construct.
	 *
	 * @param ?TaskTimeService $service Task time service.
	 */
	public function __construct( private ?TaskTimeService $service = null ) {
		$this->service = $service ?? new TaskTimeService();
	}

	/**
	 * Register the explicit command only in WP-CLI.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'pandatask repair-residual-time', $this );
		}
	}

	/**
	 * List live residual entries by repair action; use --apply to remove and relink them.
	 *
	 * Apply while members are not recording time: the plan is recomputed inside the
	 * transaction, so compare its totals with the dry run's.
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Remove duplicates and leftovers and relink single unresolved entries; reported entries are only listed.
	 *
	 * @param array $args Positional arguments.
	 * @param array $assoc_args Explicit options.
	 * @return void
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$apply  = array_key_exists( 'apply', $assoc_args );
		$result = $this->service->repairUnreferencedResidualEntries( $apply );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
			return;
		}
		$this->print_table( $result['candidates'] );
		$counts = array(
			'remove' => 0,
			'relink' => 0,
			'report' => 0,
		);
		foreach ( $result['candidates'] as $candidate ) {
			$action = (string) ( $candidate['action'] ?? 'report' );
			if ( isset( $counts[ $action ] ) ) {
				++$counts[ $action ];
			}
		}
		if ( $apply ) {
			\WP_CLI::line( sprintf( 'Action totals: removed %d, relinked %d, report %d. Report entries were left unchanged.', $counts['remove'], $counts['relink'], $counts['report'] ) );
		} else {
			\WP_CLI::line( sprintf( 'Action totals: remove %d, relink %d, report %d. Nothing was changed; rerun with --apply to remove and relink entries.', $counts['remove'], $counts['relink'], $counts['report'] ) );
		}
	}

	/**
	 * Print candidate rows as a plain aligned table.
	 *
	 * @param array $candidates Candidate rows.
	 * @return void
	 */
	private function print_table( array $candidates ): void {
		$fields = array(
			'entry_id'         => 'Entry ID',
			'user_id'          => 'User ID',
			'task_id'          => 'Task ID',
			'occurrence_id'    => 'Occurrence ID',
			'work_date'        => 'Work date',
			'duration_seconds' => 'Duration (seconds)',
			'action'           => 'Action',
		);
		$widths = array();
		foreach ( $fields as $key => $label ) {
			$widths[ $key ] = strlen( $label );
		}
		foreach ( $candidates as $candidate ) {
			foreach ( array_keys( $fields ) as $key ) {
				$widths[ $key ] = max( $widths[ $key ], strlen( (string) ( $candidate[ $key ] ?? '' ) ) );
			}
		}
		$cells = array();
		foreach ( $fields as $key => $label ) {
			$cells[] = str_pad( $label, $widths[ $key ] );
		}
		\WP_CLI::line( implode( '  ', $cells ) );
		$cells = array();
		foreach ( $widths as $width ) {
			$cells[] = str_repeat( '-', $width );
		}
		\WP_CLI::line( implode( '  ', $cells ) );
		foreach ( $candidates as $candidate ) {
			$cells = array();
			foreach ( array_keys( $fields ) as $key ) {
				$cells[] = str_pad( (string) ( $candidate[ $key ] ?? '' ), $widths[ $key ] );
			}
			\WP_CLI::line( implode( '  ', $cells ) );
		}
	}
}

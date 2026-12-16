<?php

namespace Pandatask\Application\Work;

use Pandatask\Infrastructure\Persistence\WorkReportRepository;

final class WorkReportService {

    private $repository;

    public function __construct( $repository = null ) {
        $this->repository = $repository ?: new WorkReportRepository();
    }

	/**
	 * Return a selected personal report with private unresolved decisions.
	 *
	 * @param int    $user_id User id.
	 * @param string $start_date Start date.
	 * @param string $end_date   End date.
	 * @param array  $filters Filters.
	 * @return array Selected response.
	 */
	public function personal( $user_id, $start_date, $end_date, array $filters = array() ) {
		return array_merge(
			array(
				'scope'                  => 'personal',
				'user_id'                => (int) $user_id,
				'start_date'             => $start_date,
				'end_date'               => $end_date,
				'unresolved_occurrences' => $this->repository->unresolvedOccurrenceCountForUser( $user_id ),
				'unresolved'             => $this->repository->unresolvedOccurrencesForUser( $user_id ),
			),
			$this->repository->personalSummary( $user_id, $start_date, $end_date, $filters )
		);
	}


	/**
	 * Return only shareable aggregates for a selected personal log.
	 *
	 * @param int    $user_id    User id.
	 * @param string $start_date Start date.
	 * @param string $end_date   End date.
	 * @param array  $filters    Filters.
	 * @return array Selected response.
	 */
	public function sharedPersonal( $user_id, $start_date, $end_date, array $filters = array() ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established public service/repository API.
		$summary = $this->repository->personalSummary( $user_id, $start_date, $end_date, $filters );
		foreach ( array( 'unresolved_occurrences', 'unresolved', 'action', 'actions' ) as $private_key ) {
			unset( $summary[ $private_key ] );
		}

		return array_merge(
			array(
				'scope'      => 'personal_shared',
				'user_id'    => (int) $user_id,
				'start_date' => $start_date,
				'end_date'   => $end_date,
			),
			$summary
		);
	}

    public function board( $board_name, $start_date, $end_date ) {
        return array_merge(
            array(
                'scope'      => 'board',
                'board_name' => $board_name,
                'start_date' => $start_date,
                'end_date'   => $end_date,
                'unresolved_occurrences' => $this->repository->unresolvedOccurrenceCount( $board_name ),
            ),
            $this->repository->boardSummary( $board_name, $start_date, $end_date )
        );
    }
}

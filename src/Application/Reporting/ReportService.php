<?php

namespace Pandatask\Application\Reporting;

use Pandatask\Application\Security\GroupBoardAccess;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\ReportRepository;

require_once __DIR__ . '/../Security/GroupBoardAccess.php';

final class ReportService {

	/**
	 * Report repository.
	 *
	 * @var ReportRepository
	 */
	private $repository;

	/**
	 * Construct the report service.
	 *
	 * @param ReportRepository|null $repository Report repository.
	 * @param object|null           $board_service Board service (kept for constructor compatibility).
	 * @param object|null           $board_access_policy Board access policy (kept for constructor compatibility).
	 */
	public function __construct( $repository = null, $board_service = null, $board_access_policy = null ) {
		unset( $board_service, $board_access_policy );
		$this->repository = null !== $repository ? $repository : new ReportRepository();
	}

	public function getReportData( $board_name, $start_date, $end_date ) {
		if ( preg_match( '/^user_(\\d+)$/', $board_name, $user_match ) ) {
			$version = DatabaseContext::getUserCacheVersion( (int) $user_match[1] );
		} else {
			$version = DatabaseContext::getBoardCacheVersion( $board_name, 'reports' );
		}
		$args_key      = md5( serialize( func_get_args() ) );
		$transient_key = "pandat69_report_{$board_name}_{$version}_{$args_key}";
		$cached_report = get_transient( $transient_key );

		if ( false !== $cached_report ) {
			return $cached_report;
		}

		if ( preg_match( '/^user_(\\d+)$/', $board_name, $matches ) ) {
			$report_data = $this->repository->findUserReportData(
				(int) $matches[1],
				$start_date,
				$end_date,
				$this->readable_group_boards( (int) $matches[1] )
			);
		} else {
			$report_data = $this->repository->findReportData( $board_name, $start_date, $end_date );
		}
		set_transient( $transient_key, $report_data, HOUR_IN_SECONDS );

		return $report_data;
	}

	/**
	 * Group boards the user can still read (D24, P04-05).
	 *
	 * @param int $user_id User ID.
	 * @return array<int,string>
	 */
	private function readable_group_boards( $user_id ) {
		return GroupBoardAccess::readable_group_board_names( $user_id );
	}
}

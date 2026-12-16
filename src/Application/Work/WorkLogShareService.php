<?php

namespace Pandatask\Application\Work;

use Pandatask\Application\Security\WorkLogShareAccessPolicy;
use Pandatask\Application\Settings\FeatureSettings;
use Pandatask\Infrastructure\Persistence\WorkEntryRepository;
use Pandatask\Infrastructure\Persistence\WorkLogShareRepository;
use Pandatask\Infrastructure\Persistence\WorkReportRepository;
use WP_Error;

final class WorkLogShareService {

    private $repository;
    private $report_repository;
    private $entry_repository;
    private $work_type_service;
    private $report_service;
    private $feature_settings;
    private $access_policy;

    public function __construct( $repository = null, $report_repository = null, $entry_repository = null, $work_type_service = null, $feature_settings = null, $access_policy = null ) {
        $this->repository       = $repository ?: new WorkLogShareRepository();
        $this->report_repository = $report_repository ?: new WorkReportRepository();
        $this->entry_repository = $entry_repository ?: new WorkEntryRepository();
        $this->work_type_service = $work_type_service ?: new WorkTypeService();
        $this->report_service     = new WorkReportService( $this->report_repository );
        $this->feature_settings  = $feature_settings ?: new FeatureSettings();
        $this->access_policy     = $access_policy ?: new WorkLogShareAccessPolicy( $this->repository, $this->feature_settings );
    }

    public function getSharing( $user_id ) {
        $permission = $this->access_policy->canManageOwnSharing( $user_id );
        if ( true !== $permission ) {
            return $permission;
        }

        $shared_ids = array_flip( $this->repository->sharedGroupIdsForUser( $user_id ) );
        $groups     = array();
        $current_group_ids = array();
        foreach ( $this->groupsForUser( $user_id ) as $group ) {
            $group_id = (int) ( $group->id ?? 0 );
            if ( $group_id <= 0 ) {
                continue;
            }
            $current_group_ids[] = $group_id;
            $enabled = $this->access_policy->isModuleEnabled( $group_id );
            $groups[] = array(
                'id'      => $group_id,
                'name'    => (string) ( $group->name ?? '' ),
                'url'     => $this->groupUrl( $group ),
                'enabled' => (bool) $enabled,
                'shared'  => $enabled && isset( $shared_ids[ $group_id ] ) && $this->access_policy->hasValidGrant( $user_id, $group_id ),
            );
        }

        $valid_shared_ids = array_values(
            array_map(
                'intval',
                array_filter(
                    array_intersect( array_keys( $shared_ids ), $current_group_ids ),
                    function ( $group_id ) use ( $user_id ) {
                        return $this->access_policy->hasValidGrant( $user_id, $group_id );
                    }
                )
            )
        );
        sort( $valid_shared_ids, SORT_NUMERIC );

        return array(
            'groups'           => $groups,
            'shared_group_ids' => $valid_shared_ids,
        );
    }

    public function replaceSharing( $user_id, array $group_ids ) {
        $permission = $this->access_policy->canManageOwnSharing( $user_id );
        if ( true !== $permission ) {
            return $permission;
        }

        $group_ids = array_values( array_unique( array_map( 'absint', $group_ids ) ) );
        foreach ( $group_ids as $group_id ) {
            if ( $group_id <= 0 || ! $this->access_policy->isModuleEnabled( $group_id ) || ! $this->access_policy->isMember( $user_id, $group_id ) ) {
                return new WP_Error( 'pandatask_invalid_work_log_group', __( 'Choose only enabled groups that you belong to.', 'pandatask' ), array( 'status' => 422 ) );
            }
        }

        if ( ! $this->repository->replaceForUser( $user_id, $group_ids ) ) {
            return new WP_Error( 'pandatask_work_log_sharing_failed', __( 'The work-log sharing settings could not be saved.', 'pandatask' ), array( 'status' => 500 ) );
        }

        return $this->getSharing( $user_id );
    }

	/**
	 * List the members sharing logs with a group, with roster totals
	 * that follow the active filters, plus the work-logs status the
	 * viewer needs when the surface is off.
	 *
	 * @param int    $group_id   Group id.
	 * @param string $start_date Inclusive start date.
	 * @param string $end_date   Inclusive end date.
	 * @param array  $filters    Normalized selection fields.
	 * @return array|WP_Error Presenter roster, or an error.
	 */
	public function groupPresenters( $group_id, $start_date, $end_date, array $filters = array() ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established public service API.
        if ( ! $this->groupExists( $group_id ) ) {
            return new WP_Error( 'rest_not_found', __( 'Group not found.', 'pandatask' ), array( 'status' => 404 ) );
        }
        $group = $this->getGroup( $group_id );
        $owner_ids = array();
        foreach ( $this->repository->userIdsForGroup( $group_id ) as $owner_id ) {
            if ( $this->access_policy->hasValidGrant( $owner_id, $group_id ) ) {
                $owner_ids[] = (int) $owner_id;
            }
        }

        if ( function_exists( 'cache_users' ) && ! empty( $owner_ids ) ) {
            cache_users( $owner_ids );
        }

		$totals     = $this->report_repository->personalTotalsForUsers( $owner_ids, $start_date, $end_date, $filters );
        $presenters = array();
        foreach ( $owner_ids as $owner_id ) {
            $user = function_exists( 'get_userdata' ) ? get_userdata( $owner_id ) : null;
            if ( ! $user ) {
                continue;
            }
            $presenters[] = array(
                'id'             => (int) $owner_id,
                'name'           => (string) $user->display_name,
                'avatar_url'     => $this->avatarUrl( $owner_id ),
                'profile_url'    => $this->profileUrl( $owner_id ),
                'total_seconds'  => (int) ( $totals[ $owner_id ] ?? 0 ),
            );
        }

        usort(
            $presenters,
            static function ( $left, $right ) {
                return strcasecmp( $left['name'], $right['name'] );
            }
        );

        return array(
            'group'      => $this->groupData( $group ),
            'presenters' => $presenters,
            'start_date' => $start_date,
            'end_date'   => $end_date,
			'work_logs'  => $this->workLogsStatus( $group ),
        );
    }

	/**
	 * Explain the shared work-logs state to the viewer.
	 *
	 * The Network group page cannot show this itself when the route is
	 * unavailable, so the roster response carries the reason, the
	 * role-appropriate message, and (for a viewer who manages the group)
	 * where to turn shared work logs on. Shapes:
	 * - enabled: both messages null, reason null.
	 * - site off: reason 'site_disabled', both messages name the site.
	 * - group off, viewer manages the group: reason 'group_disabled',
	 *   message is the admin wording, admin_url set.
	 * - group off, plain member: reason 'group_disabled', message is the
	 *   member wording, admin_url null.
	 *
	 * @param object $group Group record.
	 * @return array Status fields.
	 */
	private function workLogsStatus( $group ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established service API naming.
		$site_enabled  = $this->feature_settings->workLogEnabled();
		$group_enabled = $this->access_policy->isModuleEnabled( (int) $group->id );
		$enabled       = $site_enabled && $group_enabled;
		$viewer_id     = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$can_manage    = $viewer_id > 0 && (
			( function_exists( 'groups_is_user_admin' ) && groups_is_user_admin( $viewer_id, (int) $group->id ) )
			|| ( function_exists( 'groups_is_user_mod' ) && groups_is_user_mod( $viewer_id, (int) $group->id ) )
			|| ( function_exists( 'user_can' ) && user_can( $viewer_id, 'manage_options' ) )
		);

		$member_message = null;
		$admin_message  = null;
		$reason         = null;
		if ( ! $site_enabled ) {
			$reason         = 'site_disabled';
			$member_message = __( 'Shared work logs are currently off for this site.', 'pandatask' );
			$admin_message  = $member_message;
		} elseif ( ! $group_enabled ) {
			$reason         = 'group_disabled';
			$member_message = __( 'This group has not turned them on.', 'pandatask' );
			$admin_message  = __( 'Turn them on in this group\'s work log settings.', 'pandatask' );
		}

		$admin_url = null;
		if ( $can_manage ) {
			$url = $this->groupUrl( $group );
			if ( '' !== $url ) {
				$admin_url = rtrim( $url, '/' ) . '/admin/work-log-settings';
			}
			/**
			 * Filters where a group administrator turns shared work logs on.
			 *
			 * A host that manages group settings in its own app points the
			 * off-state link there instead of the BuddyPress admin screen.
			 *
			 * @param string|null $admin_url The BuddyPress group admin screen, or null.
			 * @param int         $group_id  Group ID.
			 */
			$filtered  = apply_filters( 'pandatask_group_work_log_settings_url', $admin_url, (int) $group->id );
			$admin_url = is_string( $filtered ) && '' !== $filtered ? esc_url_raw( $filtered ) : null;
			if ( '' === $admin_url ) {
				$admin_url = null;
			}
		}

		return array(
			'enabled'           => (bool) $enabled,
			'site_enabled'      => (bool) $site_enabled,
			'group_enabled'     => (bool) $group_enabled,
			'reason'            => $reason,
			'viewer_can_manage' => (bool) $can_manage,
			'admin_url'         => $admin_url,
			'message'           => $enabled ? null : ( $can_manage ? $admin_message : $member_message ),
			'member_message'    => $member_message,
			'admin_message'     => $admin_message,
		);
	}

	/**
	 * Return an authorized owner log, optionally including its report.
	 *
	 * @param int    $group_id       Group id.
	 * @param int    $owner_id       Owner id.
	 * @param string $start_date     Start date.
	 * @param string $end_date       End date.
	 * @param int    $limit          Limit.
	 * @param int    $offset         Offset.
	 * @param array  $filters        Filters.
	 * @param bool   $include_report Include report.
	 * @return array|\WP_Error Selected response.
	 */
	public function groupOwnerLog( $group_id, $owner_id, $start_date, $end_date, $limit = 200, $offset = 0, array $filters = array(), bool $include_report = true ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established public service/repository API.
		if ( ! $this->groupExists( $group_id ) ) {
			return new WP_Error( 'rest_not_found', __( 'Group not found.', 'pandatask' ), array( 'status' => 404 ) );
		}
		if ( ! $this->access_policy->hasValidGrant( $owner_id, $group_id ) ) {
			return new WP_Error( 'rest_forbidden', __( 'This work log is not shared with the group.', 'pandatask' ), array( 'status' => 403 ) );
		}
		$owner = function_exists( 'get_userdata' ) ? get_userdata( (int) $owner_id ) : null;
		if ( ! $owner ) {
			return new WP_Error( 'rest_not_found', __( 'Work-log owner not found.', 'pandatask' ), array( 'status' => 404 ) );
		}
		$group    = $this->getGroup( $group_id );
		$limit    = max( 1, min( 500, absint( $limit ) ) );
		$offset   = max( 0, absint( $offset ) );
		$entries  = $this->entry_repository->findForUser( $owner_id, $start_date, $end_date, $limit + 1, $offset, $filters );
		$has_more = count( $entries ) > $limit;
		if ( $has_more ) {
			$entries = array_slice( $entries, 0, $limit );
		}

		$result = array(
			'group'          => $this->groupData( $group ),
			'owner'          => array(
				'id'          => (int) $owner_id,
				'name'        => (string) $owner->display_name,
				'avatar_url'  => $this->avatarUrl( $owner_id ),
				'profile_url' => $this->profileUrl( $owner_id ),
			),
			'activity_types' => $this->work_type_service->all( $owner_id ),
			'entries'        => $this->shareableEntries( $entries ),
			'pagination'     => array(
				'limit'       => $limit,
				'offset'      => $offset,
				'returned'    => count( $entries ),
				'has_more'    => $has_more,
				'next_offset' => $has_more ? $offset + $limit : null,
			),
			'start_date'     => $start_date,
			'end_date'       => $end_date,
		);
		if ( $include_report ) {
			$result['report'] = $this->report_service->sharedPersonal( $owner_id, $start_date, $end_date, $filters );
		}
		return $result;
	}


	/**
	 * Return an authorized owner report without loading entries.
	 *
	 * @param int    $group_id   Group id.
	 * @param int    $owner_id   Owner id.
	 * @param string $start_date Start date.
	 * @param string $end_date   End date.
	 * @param array  $filters    Filters.
	 * @return array|\WP_Error Selected response.
	 */
	public function groupOwnerReport( $group_id, $owner_id, $start_date, $end_date, array $filters = array() ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established public service/repository API.
		if ( ! $this->groupExists( $group_id ) ) {
			return new WP_Error( 'rest_not_found', __( 'Group not found.', 'pandatask' ), array( 'status' => 404 ) );
		}
		if ( ! $this->access_policy->hasValidGrant( $owner_id, $group_id ) ) {
			return new WP_Error( 'rest_forbidden', __( 'This work log is not shared with the group.', 'pandatask' ), array( 'status' => 403 ) );
		}
		$owner = function_exists( 'get_userdata' ) ? get_userdata( (int) $owner_id ) : null;
		if ( ! $owner ) {
			return new WP_Error( 'rest_not_found', __( 'Work-log owner not found.', 'pandatask' ), array( 'status' => 404 ) );
		}
		return array(
			'group'          => $this->groupData( $this->getGroup( $group_id ) ),
			'owner'          => array(
				'id'          => (int) $owner_id,
				'name'        => (string) $owner->display_name,
				'avatar_url'  => $this->avatarUrl( $owner_id ),
				'profile_url' => $this->profileUrl( $owner_id ),
			),
			'activity_types' => $this->work_type_service->all( $owner_id ),
			'report'         => $this->report_service->sharedPersonal( $owner_id, $start_date, $end_date, $filters ),
		);
	}

    private function groupsForUser( $user_id ) {
        if ( ! function_exists( 'groups_get_user_groups' ) ) {
            return array();
        }

        // BuddyPress's legacy helper accepts positional numeric arguments and
        // returns group IDs, not group objects.
        $result = groups_get_user_groups( (int) $user_id, 0, 0 );
        $group_ids = isset( $result['groups'] ) && is_array( $result['groups'] )
            ? $result['groups']
            : array();
        $groups = array();
        foreach ( $group_ids as $group_id ) {
            $group = $this->getGroup( (int) $group_id );
            if ( $group && ! empty( $group->id ) ) {
                $groups[] = $group;
            }
        }

        return $groups;
    }

	/**
	 * Project selected entries onto the consented shared fields.
	 *
	 * @param array $entries Entries.
	 * @return array Selected response.
	 */
	private function shareableEntries( array $entries ) {
		return array_map(
			function ( $entry ) {
				$allocations = (array) $this->recordValue( $entry, 'allocations', array() );

				return array(
					'id'               => (int) $this->recordValue( $entry, 'id', 0 ),
					'user_id'          => (int) $this->recordValue( $entry, 'user_id', 0 ),
					'title'            => (string) $this->recordValue( $entry, 'title', '' ),
					'notes'            => $this->nullableString( $this->recordValue( $entry, 'notes' ) ),
					'activity_type'    => $this->nullableString( $this->recordValue( $entry, 'activity_type' ) ),
					'work_area_id'     => $this->nullableInt( $this->recordValue( $entry, 'work_area_id' ) ),
					'capacity'         => $this->nullableString( $this->recordValue( $entry, 'capacity' ) ),
					'work_date'        => (string) $this->recordValue( $entry, 'work_date', '' ),
					'started_at_utc'   => $this->nullableString( $this->recordValue( $entry, 'started_at_utc' ) ),
					'ended_at_utc'     => $this->nullableString( $this->recordValue( $entry, 'ended_at_utc' ) ),
					'timezone'         => $this->nullableString( $this->recordValue( $entry, 'timezone' ) ),
					'duration_seconds' => (int) $this->recordValue( $entry, 'duration_seconds', 0 ),
					'reported_seconds' => (int) $this->recordValue( $entry, 'reported_seconds', $this->recordValue( $entry, 'duration_seconds', 0 ) ),
					'kind'             => (string) $this->recordValue( $entry, 'kind', 'manual' ),
					'allocations'      => array_map(
						function ( $allocation ) {
							return array(
								'seconds'                => (int) $this->recordValue( $allocation, 'seconds', 0 ),
								'task_id_snapshot'       => $this->nullableInt( $this->recordValue( $allocation, 'task_id_snapshot' ) ),
								'task_name_snapshot'     => $this->nullableString( $this->recordValue( $allocation, 'task_name_snapshot' ) ),
								'board_name_snapshot'    => $this->nullableString( $this->recordValue( $allocation, 'board_name_snapshot' ) ),
								'project_id_snapshot'    => $this->nullableInt( $this->recordValue( $allocation, 'project_id_snapshot' ) ),
								'project_name_snapshot'  => $this->nullableString( $this->recordValue( $allocation, 'project_name_snapshot' ) ),
								'category_id_snapshot'   => $this->nullableInt( $this->recordValue( $allocation, 'category_id_snapshot' ) ),
								'category_name_snapshot' => $this->nullableString( $this->recordValue( $allocation, 'category_name_snapshot' ) ),
							);
						},
						$allocations
					),
				);
			},
			$entries
		);
	}

    private function recordValue( $record, $key, $default = null ) {
        if ( is_array( $record ) ) {
            return array_key_exists( $key, $record ) ? $record[ $key ] : $default;
        }
        if ( is_object( $record ) && property_exists( $record, $key ) ) {
            return $record->{$key};
        }
        return $default;
    }

    private function nullableString( $value ) {
        return null === $value || '' === $value ? null : (string) $value;
    }

    private function nullableInt( $value ) {
        return null === $value || '' === $value ? null : (int) $value;
    }

    private function getGroup( $group_id ) {
        return function_exists( 'groups_get_group' ) ? groups_get_group( (int) $group_id ) : null;
    }

    private function groupExists( $group_id ) {
        $group = $this->getGroup( $group_id );
        return $group && ! empty( $group->id );
    }

    private function groupData( $group ) {
        return array(
            'id'   => (int) ( $group->id ?? 0 ),
            'name' => (string) ( $group->name ?? '' ),
            'url'  => $this->groupUrl( $group ),
        );
    }

    private function groupUrl( $group ) {
        if ( function_exists( 'bp_get_group_url' ) ) {
            return (string) bp_get_group_url( $group );
        }
        if ( function_exists( 'bp_get_group_permalink' ) ) {
            return (string) bp_get_group_permalink( $group );
        }
        return '';
    }

    private function avatarUrl( $user_id ) {
        return function_exists( 'get_avatar_url' ) ? (string) get_avatar_url( (int) $user_id, array( 'size' => 96, 'default' => 'mystery' ) ) : '';
    }

    private function profileUrl( $user_id ) {
        if ( function_exists( 'bp_core_get_user_domain' ) ) {
            return (string) bp_core_get_user_domain( (int) $user_id );
        }
        return function_exists( 'get_author_posts_url' ) ? (string) get_author_posts_url( (int) $user_id ) : '';
    }
}

<?php

namespace Pandatask\Http\Rest\V1;

use Pandatask\Application\Project\ProjectService;
use Pandatask\Application\Security\BoardAccessPolicy;
use Pandatask\Application\Security\CommentAccessPolicy;
use Pandatask\Application\Security\PublicBugSubmissionPolicy;
use Pandatask\Application\Security\TaskAccessPolicy;
use Pandatask\Http\Rest\V1\Support\RequestHelper;
use WP_Error;

final class PermissionChecker {

    private $project_service;

    private $board_access_policy;

    private $task_access_policy;

    private $comment_access_policy;

    private $public_bug_submission_policy;

    public function __construct() {
        $this->project_service      = new ProjectService();
        $this->board_access_policy  = new BoardAccessPolicy();
        $this->task_access_policy   = new TaskAccessPolicy();
        $this->comment_access_policy = new CommentAccessPolicy();
        $this->public_bug_submission_policy = new PublicBugSubmissionPolicy();
    }

    public function check_user_logged_in_permission( $request ) {
        if ( ! is_user_logged_in() ) {
            return new WP_Error( 'rest_not_logged_in', __( 'You must be logged in.', 'pandatask' ), array( 'status' => 401 ) );
        }

        return true;
    }

    public function check_board_read_permission( $request ) {
        return $this->board_access_policy->canReadBoard( $request['board_name'], get_current_user_id() );
    }

    public function check_board_write_permission( $request ) {
        $normal_permission = $this->board_access_policy->canWriteBoard( $request['board_name'], get_current_user_id() );

        if ( true === $normal_permission ) {
            return true;
        }

        if ( $this->is_public_bug_submission_allowed( $request ) ) {
            $attributes = $request->get_attributes();
            $attributes['pandatask_public_bug_submission'] = true;
            $request->set_attributes( $attributes );

            return true;
        }

        return $normal_permission;
    }

	/**
	 * Creating a project needs ordinary board write access. The public bug
	 * reporting fallback is for filing a bug task only, so it never opens
	 * this route (S4, 16 Dec 2026).
	 *
	 * @param \WP_REST_Request $request Current request.
	 * @return bool|WP_Error
	 */
	public function check_project_create_permission( $request ) {
		return $this->board_access_policy->canWriteBoard( $request['board_name'], get_current_user_id() );
	}

    public function check_task_read_permission( $request ) {
		return $this->task_access_policy->canReadTask( self::routeTaskId( $request ), get_current_user_id() );
    }

    public function check_task_update_permission( $request ) {
		return $this->task_access_policy->canUpdateTask( self::routeTaskId( $request ), get_current_user_id() );
    }

    public function check_task_delete_permission( $request ) {
		return $this->task_access_policy->canDeleteTask( self::routeTaskId( $request ), get_current_user_id() );
    }

	/**
	 * The task id from the route's own segment, never from the query or body.
	 *
	 * WordPress reads `$request['id']` from the body and query before the URL,
	 * so on `/tasks/{task_id}/comments` a `?id=` naming a readable task used to
	 * pass the check while the handler acted on the URL's task (S1, 16 Dec
	 * 2026). RouteParameterGuard refuses a query or body that contradicts the
	 * URL, so handlers reading `$request['id']` see this same value.
	 *
	 * @param \WP_REST_Request $request Current request.
	 * @return int Task id, or 0 when the route has none.
	 */
	private static function routeTaskId( $request ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the class's camelCase helpers.
		$url_params = (array) $request->get_url_params();
		foreach ( array( 'id', 'task_id' ) as $key ) {
			if ( ! isset( $url_params[ $key ] ) ) {
				continue;
			}
			// Handlers read $request[ $key ], where the body and query win over
			// the URL. If that differs from the URL, RouteParameterGuard was
			// skipped: check no task rather than a different one than the
			// handler will act on.
			$merged = $request[ $key ];
			return is_scalar( $merged ) && (string) $merged === (string) $url_params[ $key ] ? (int) $url_params[ $key ] : 0;
		}

		return 0;
	}

    public function check_task_permission( $request ) {
        return $this->check_task_read_permission( $request );
    }

    public function check_project_permission( $request ) {
        $project = $this->projectForPermission( (int) $request['id'] );

        if ( ! $project ) {
			return new WP_Error( 'rest_not_found', __( 'Project not found', 'pandatask' ), array( 'status' => 404 ) );
        }

        return $this->board_access_policy->canReadBoard( $project->board_name, get_current_user_id() );
    }

    public function check_project_manage_permission( $request ) {
        $project = $this->projectForPermission( (int) $request['id'] );

        if ( ! $project ) {
			return new WP_Error( 'rest_not_found', __( 'Project not found', 'pandatask' ), array( 'status' => 404 ) );
        }

        return $this->board_access_policy->canManageBoard( $project->board_name, get_current_user_id() );
    }

    public function check_category_permission( $request ) {
        $board_name = $request['board_name'];

        if ( ! $board_name ) {
			return new WP_Error( 'rest_missing_param', __( 'board_name is required', 'pandatask' ), array( 'status' => 400 ) );
        }

        return $this->board_access_policy->canReadBoard( $board_name, get_current_user_id() );
    }

	/**
	 * Check category creation permission for a request.
	 *
	 * @param \WP_REST_Request $request Current request.
	 * @return bool|WP_Error True, or the refusal to return to the client.
	 */
	public function check_category_create_permission( $request ) {
		$board_name = $request['board_name'];

		if ( ! $board_name ) {
			return new WP_Error( 'rest_missing_param', __( 'board_name is required', 'pandatask' ), array( 'status' => 400 ) );
		}

		$permission = $this->board_access_policy->canManageBoard( $board_name, get_current_user_id() );

		if ( true === $permission ) {
			return true;
		}

		// Adding a category is board management, like renaming or removing
		// one (E-15, R-04). Say who can help instead of only refusing; a
		// personal board keeps its plainer private-board refusal.
		if (
			is_wp_error( $permission )
			&& 403 === (int) ( $permission->get_error_data()['status'] ?? 0 )
			&& ! preg_match( '/^user_\d+$/', (string) $board_name )
		) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Only board managers can add categories. Ask a board manager to add one.', 'pandatask' ),
				array(
					'status' => 403,
				),
			);
		}

		return $permission;
	}

    public function check_category_manage_permission( $request ) {
        $board_name = $request['board_name'];

        if ( ! $board_name ) {
			return new WP_Error( 'rest_missing_param', __( 'board_name is required', 'pandatask' ), array( 'status' => 400 ) );
        }

        return $this->board_access_policy->canManageBoard( $board_name, get_current_user_id() );
    }

    public function check_directory_permission( $request ) {
        $board_name = sanitize_key( $request['board_name'] ?? '' );

        if ( $board_name ) {
            return $this->board_access_policy->canReadBoard( $board_name, get_current_user_id() );
        }

        return $this->check_admin_permission( $request );
    }

    private function projectForPermission( $project_id ) {
        return method_exists( $this->project_service, 'getProjectUncached' )
            ? $this->project_service->getProjectUncached( (int) $project_id )
            : $this->project_service->getProject( (int) $project_id );
    }

    public function check_comment_permission( $request ) {
        return $this->comment_access_policy->canManageComment( (int) $request['id'] );
    }

    public function check_admin_permission( $request ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return new WP_Error( 'rest_forbidden', __( 'You do not have permission.', 'pandatask' ), array( 'status' => 403 ) );
        }

        return true;
    }

    private function is_public_bug_submission_allowed( $request ) {
        $params = RequestHelper::bodyParams( $request );

        return $this->public_bug_submission_policy->canSubmit(
            sanitize_key( $request['board_name'] ),
            sanitize_key( $params['task_type'] ?? '' ),
            is_user_logged_in()
        );
    }
}

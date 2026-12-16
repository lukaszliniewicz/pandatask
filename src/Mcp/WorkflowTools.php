<?php

namespace Pandatask\Mcp;

/** Composite MCP workflows whose requests remain ordinary Pandatask REST calls. */
final class WorkflowTools {
    private RestClient $client;

    public function __construct( RestClient $client ) {
        $this->client = $client;
    }

    public function supports( string $name ): bool {
        return in_array(
            $name,
            array(
                'connection_check',
                'board_get_context',
                'board_get_summary',
                'board_deadline_review',
                'board_get_workload',
                'daily_briefing',
                'task_list_visible',
                'task_set_assignments',
                'task_bulk_update',
                'task_archive_completed',
                'project_plan',
            ),
            true
        );
    }

    public function execute( string $name, array $input, array $rawInput = array() ): mixed {
        unset( $rawInput );
        if ( ! $this->supports( $name ) ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned through the MCP error envelope.
            throw new \InvalidArgumentException( 'Workflow tool is not supported: ' . $name );
        }
		if ( 'project_plan' === $name ) {
			$input = CustomBoardGuard::check( $this->client, $input );
		}
        return match ( $name ) {
            'connection_check'      => $this->connectionCheck(),
            'board_get_context'     => $this->boardGetContext( $input ),
            'board_get_summary'     => $this->boardGetSummary( $input ),
            'board_deadline_review' => $this->boardDeadlineReview( $input ),
            'board_get_workload'    => $this->boardGetWorkload( $input ),
            'daily_briefing'        => $this->dailyBriefing( $input ),
            'task_list_visible'     => $this->taskListVisible( $input ),
            'task_set_assignments'  => $this->taskSetAssignments( $input ),
            'task_bulk_update'      => $this->taskBulkUpdate( $input ),
            'task_archive_completed' => $this->taskArchiveCompleted( $input ),
            'project_plan'          => $this->projectPlan( $input ),
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned through the MCP error envelope.
            default                 => throw new \InvalidArgumentException( 'Workflow tool is not supported: ' . $name ),
        };
    }

    private function connectionCheck(): array {
        $started    = microtime( true );
        $boards     = $this->client->request( array( 'path' => '/users/me/boards' ) );
        $metadata   = $this->siteMetadata();
        $latency_ms = (int) floor( ( microtime( true ) - $started ) * 1000 );
        return array(
            'latency_ms'      => $latency_ms,
            'server_version'  => Config::VERSION,
            'configuration'   => $this->client->config->publicData(),
            'site'            => $metadata,
            'writable_boards' => Summaries::collection( $boards, 'boards' ),
        );
    }

    private function boardGetContext( array $input ): array {
        $board              = (string) $input['board_name'];
        $include_completed  = (bool) ( $input['include_completed'] ?? false );
        $include_archived   = (bool) ( $input['include_archived'] ?? false );
        $include_templates  = (bool) ( $input['include_templates'] ?? true );
        $task_limit         = (int) ( $input['task_limit'] ?? 100 );
        $scope              = (string) ( $input['user_board_scope'] ?? 'private' );
        $private_only       = (bool) preg_match( '/^user_\d+$/', $board ) && 'private' === $scope;

        $tasks = $this->getAllTasks(
            $board,
            array(
                'status'           => $include_completed ? '' : 'pending-in-progress',
                'include_templates' => $include_templates,
                'private_only'     => $private_only,
                'maximum'          => $task_limit,
            )
        );
        $projects  = $this->client->request( array( 'path' => $this->boardPath( $board, '/projects' ) ) );
        $categories = $this->client->request( array( 'path' => $this->boardPath( $board, '/categories' ) ) );
        $users     = $this->client->request( array( 'path' => '/users', 'query' => array( 'board_name' => $board ) ) );
        $archived  = $include_archived
            ? $this->getAllTasks(
                $board,
                array(
                    'archived'         => true,
                    'include_templates' => $include_templates,
                    'private_only'     => $private_only,
                    'maximum'          => $task_limit,
                )
            )
            : array( 'tasks' => array(), 'truncated' => false, 'pages' => 0 );
        $metadata = $this->siteMetadata();
        $today    = isset( $input['today'] ) ? (string) $input['today'] : $metadata['today'];

        return array(
            'board_name'       => $board,
            'generated_for'     => $today,
            'timezone'         => $metadata['timezone'],
            'user_board_scope' => $private_only ? 'private' : $scope,
            'summary'          => Summaries::summarizeTasks( $tasks['tasks'], $today ),
            'tasks'            => $tasks['tasks'],
            'archived_tasks'   => $archived['tasks'],
            'projects'         => array_slice( Summaries::collection( $projects, 'projects' ), 0, $this->collectionCap() ),
            'categories'       => array_slice( Summaries::collection( $categories, 'categories' ), 0, $this->collectionCap() ),
            'users'            => array_slice( Summaries::collection( $users, 'users' ), 0, $this->collectionCap() ),
            'pagination'       => array(
                'tasks_truncated'         => $tasks['truncated'],
                'archived_tasks_truncated' => $archived['truncated'],
                'task_pages'              => $tasks['pages'],
                'archived_task_pages'     => $archived['pages'],
            ),
        );
    }

    private function boardGetSummary( array $input ): array {
        $board    = (string) $input['board_name'];
        $tasks    = $this->getAllTasks( $board );
        $metadata = $this->siteMetadata();
        $today    = isset( $input['today'] ) ? (string) $input['today'] : $metadata['today'];
        return array(
            'board_name'   => $board,
            'generated_for' => $today,
            'timezone'     => $metadata['timezone'],
            'summary'      => Summaries::summarizeTasks( $tasks['tasks'], $today ),
            'truncated'    => $tasks['truncated'],
            'pages'        => $tasks['pages'],
        );
    }

    private function boardDeadlineReview( array $input ): array {
        $board    = (string) $input['board_name'];
        $days     = (int) ( $input['days'] ?? 14 );
        $tasks    = $this->getAllTasks( $board );
        $metadata = $this->siteMetadata();
        $review   = Summaries::deadlineReview( $tasks['tasks'], $days, isset( $input['today'] ) ? (string) $input['today'] : $metadata['today'] );
        return array_merge(
            array(
                'board_name' => $board,
                'timezone'   => $metadata['timezone'],
                'truncated'  => $tasks['truncated'],
            ),
            $review
        );
    }

    private function boardGetWorkload( array $input ): array {
        $board    = (string) $input['board_name'];
        $tasks    = $this->getAllTasks( $board );
        $metadata = $this->siteMetadata();
        $today    = isset( $input['today'] ) ? (string) $input['today'] : $metadata['today'];
        return array(
            'board_name'   => $board,
            'generated_for' => $today,
            'timezone'     => $metadata['timezone'],
            'workload'     => Summaries::workload( $tasks['tasks'], $today ),
            'truncated'    => $tasks['truncated'],
        );
    }

    private function dailyBriefing( array $input ): array {
        $boards_payload = $this->client->request( array( 'path' => '/users/me/boards' ) );
        $metadata       = $this->siteMetadata();
        $all_boards     = Summaries::collection( $boards_payload, 'boards' );
        $boards         = array_slice( $all_boards, 0, $this->collectionCap() );
        $today          = isset( $input['today'] ) ? (string) $input['today'] : $metadata['today'];
        $summaries      = array();
        foreach ( $boards as $board ) {
            $id = (string) ( $board['id'] ?? '' );
            try {
                $private_only = (bool) preg_match( '/^user_\d+$/', $id );
                $tasks        = $this->getAllTasks( $id, array( 'private_only' => $private_only ) );
                $summaries[]  = array(
                    'board'        => $board,
                    'source_scope' => $private_only ? 'private_board' : 'board',
                    'summary'      => Summaries::summarizeTasks( $tasks['tasks'], $today ),
                    'truncated'    => $tasks['truncated'],
                );
            } catch ( \Throwable $error ) {
                $summaries[] = array(
                    'board' => $board,
                    'error' => $error->getMessage(),
                );
            }
        }
        return array(
            'generated_for'   => $today,
            'timezone'        => $metadata['timezone'],
            'boards'          => $summaries,
            'boards_truncated' => count( $all_boards ) > count( $boards ),
        );
    }

    private function taskListVisible( array $input ): array {
        $cap           = min( $this->collectionCap(), 5000 );
        $requested     = (int) ( $input['limit'] ?? 100 );
        $initial_offset = (int) ( $input['offset'] ?? 0 );
        $tasks         = array();
        $offset        = $initial_offset;
        $pages         = 0;
        $has_more      = true;

        while ( $has_more && count( $tasks ) <= $cap ) {
            $remaining = $cap + 1 - count( $tasks );
            $limit     = min( $requested, $remaining, 500 );
            $payload   = $this->client->request(
                array(
                    'path'  => '/users/me/tasks',
                    'query' => $this->visibleTaskQuery( $input, $limit, $offset ),
                )
            );
            $page = Summaries::collection( $payload, 'tasks' );
            $tasks = array_merge( $tasks, $page );
            ++$pages;
            $has_more = $this->responseHasMore( $payload, count( $page ), $limit );
            $offset   = $this->responseNextOffset( $payload, $offset, count( $page ) );
            if ( 0 === count( $page ) || count( $tasks ) > $cap ) {
                break;
            }
        }

        $truncated = count( $tasks ) > $cap;
        $combined  = $truncated ? array_slice( $tasks, 0, $cap ) : $tasks;
        return array(
            'tasks'      => $combined,
            'truncated'  => $truncated,
            'pages'      => $pages,
            'pagination' => array(
                'limit'      => $requested,
                'offset'     => $initial_offset,
                'returned'   => count( $combined ),
                'total'      => $truncated ? null : count( $combined ),
                'has_more'   => $truncated,
                'next_offset' => $truncated ? $initial_offset + count( $combined ) : null,
                'pages'      => $pages,
                'truncated'  => $truncated,
                'cap'        => $cap,
            ),
        );
    }

    private function taskSetAssignments( array $input ): mixed {
        $has_assignees = array_key_exists( 'assignee_ids', $input );
        $has_supervisors = array_key_exists( 'supervisor_ids', $input );
        if ( ! $has_assignees && ! $has_supervisors ) {
            throw new \InvalidArgumentException( 'Provide assignee_ids, supervisor_ids, or both.' );
        }
        $task_id = (int) $input['task_id'];
        $mode    = (string) ( $input['mode'] ?? 'replace' );
        $body    = array();
        if ( 'replace' === $mode ) {
            if ( $has_assignees ) {
                $body['assigned_persons'] = Summaries::numberIds( $input['assignee_ids'] );
            }
            if ( $has_supervisors ) {
                $body['supervisor_persons'] = Summaries::numberIds( $input['supervisor_ids'] );
            }
        } else {
            $current = $this->taskObject( $this->client->request( array( 'path' => '/tasks/' . $task_id ) ) );
            if ( $has_assignees ) {
                $body['assigned_persons'] = $this->mergeIds(
                    Summaries::numberIds( $current['assigned_user_ids'] ?? null ),
                    Summaries::numberIds( $input['assignee_ids'] ),
                    'add' === $mode
                );
            }
            if ( $has_supervisors ) {
                $body['supervisor_persons'] = $this->mergeIds(
                    Summaries::numberIds( $current['supervisor_user_ids'] ?? null ),
                    Summaries::numberIds( $input['supervisor_ids'] ),
                    'add' === $mode
                );
            }
        }
        return $this->client->mutate(
            array( 'method' => 'PATCH', 'path' => '/tasks/' . $task_id, 'body' => $body ),
            (bool) ( $input['dry_run'] ?? false )
        );
    }

    private function taskBulkUpdate( array $input ): array {
        $operations = array();
        foreach ( (array) ( $input['updates'] ?? array() ) as $update ) {
            $task_id     = (int) $update['task_id'];
            $operations[] = array(
                'id'      => $task_id,
                'request' => array(
                    'method' => 'PATCH',
                    'path'   => '/tasks/' . $task_id,
                    'body'   => ToolInput::taskBody( (array) $update['changes'], array() ),
                ),
            );
        }
        if ( $this->client->isDryRun( (bool) ( $input['dry_run'] ?? false ) ) ) {
            return array(
                'dry_run' => true,
                'requests' => array_map( fn( array $item ) => $this->client->preview( $item['request'] ), $operations ),
            );
        }
        return $this->settledMutations( $operations );
    }

    private function taskArchiveCompleted( array $input ): array {
        $board    = (string) $input['board_name'];
        $tasks    = $this->getAllTasks( $board, array( 'status' => 'done', 'include_templates' => true ) );
        $cutoff   = $input['completed_on_or_before'] ?? null;
        $matched  = array_values(
            array_filter(
                $tasks['tasks'],
                static function ( array $task ) use ( $cutoff ): bool {
                    if ( ! $cutoff ) {
                        return true;
                    }
                    return isset( $task['completed_at'] ) && is_string( $task['completed_at'] ) && substr( $task['completed_at'], 0, 10 ) <= $cutoff;
                }
            )
        );
        $operations = array();
        foreach ( $matched as $task ) {
            $id = (int) ( $task['id'] ?? 0 );
            $operations[] = array(
                'id'      => $id,
                'request' => array( 'method' => 'PATCH', 'path' => '/tasks/' . $id, 'body' => array( 'archived' => true ) ),
            );
        }
        if ( $this->client->isDryRun( (bool) ( $input['dry_run'] ?? false ) ) ) {
            return array(
                'dry_run'          => true,
                'validation_scope' => 'local_preflight',
                'matched'          => count( $matched ),
                'truncated'        => $tasks['truncated'],
                'requests'         => array_map( fn( array $item ) => $this->client->preview( $item['request'] ), $operations ),
            );
        }
        return array_merge(
            array( 'board_name' => $board, 'matched' => count( $matched ), 'truncated' => $tasks['truncated'] ),
            $this->settledMutations( $operations )
        );
    }

    private function projectPlan( array $input ): array {
        $tasks             = array_values( (array) ( $input['tasks'] ?? array() ) );
        $rollback_on_failure = (bool) ( $input['rollback_on_failure'] ?? true );
        $idempotency_key   = $input['idempotency_key'] ?? null;
        $this->validatePlanDependencies( $tasks );
        // Complete rich-content conversion before writing the project or any task.
        $prepared_bodies = array_map(
            static fn( array $task ): array => ToolInput::taskBody( $task, array( 'depends_on_task_indexes' ) ),
            $tasks
        );
        $project_request = array(
            'method' => 'POST',
            'path'   => $this->boardPath( (string) $input['board_name'], '/projects' ),
            'body'   => ToolInput::body( (array) $input['project'], array() ),
        );
        $scoped_project_key = $this->scopedIdempotencyKey( $idempotency_key, 'project' );
        if ( null !== $scoped_project_key ) {
            $project_request['idempotencyKey'] = $scoped_project_key;
        }

        if ( $this->client->isDryRun( (bool) ( $input['dry_run'] ?? false ) ) ) {
            $steps = array( $this->client->preview( $project_request ) );
            foreach ( $tasks as $index => $task ) {
                $dependencies = array_values( (array) ( $task['depends_on_task_indexes'] ?? array() ) );
                $symbolic_body = $prepared_bodies[ $index ];
                $symbolic_body['project_id'] = '$project.id';
                $symbolic_body['predecessors'] = array_map( static fn( $dependency ) => '$tasks[' . (int) $dependency . '].id', $dependencies );
                $request = array(
                    'method' => 'POST',
                    'path'   => $this->boardPath( (string) $input['board_name'], '/tasks' ),
                    'body'   => $symbolic_body,
                );
                $scoped_key = $this->scopedIdempotencyKey( $idempotency_key, 'task-' . $index );
                if ( null !== $scoped_key ) {
                    $request['idempotencyKey'] = $scoped_key;
                }
                $steps[] = array_merge(
                    array(
                        'step'                   => $index + 2,
                        'depends_on_task_indexes' => $dependencies,
                        'note'                   => 'Symbolic IDs are resolved from successful earlier steps during execution.',
                    ),
                    $this->client->preview( $request )
                );
            }
            return array(
                'dry_run'          => true,
                'validation_scope' => 'local_schema_and_dependency_preflight',
                'workflow'         => 'project_plan',
                'resumable'        => (bool) $idempotency_key,
                'rollback_on_failure' => $rollback_on_failure && ! $idempotency_key,
                'steps'            => $steps,
            );
        }

        $created_project    = $this->client->request( $project_request );
        $created_project_id = $this->projectId( $created_project );
        if ( null === $created_project_id ) {
            throw new ApiException( 'Project was created but its ID was missing from the response.', 500, 'pandatask_api_error' );
        }
        $created_task_ids = array();
        $task_results     = array();
        $task_failure     = null;
        foreach ( $tasks as $index => $task ) {
            $dependencies = array_values( (array) ( $task['depends_on_task_indexes'] ?? array() ) );
            $body = $prepared_bodies[ $index ];
            $body['project_id'] = $created_project_id;
            $body['predecessors'] = array_map( static fn( $dependency ) => $created_task_ids[ (int) $dependency ], $dependencies );
            $request = array( 'method' => 'POST', 'path' => $this->boardPath( (string) $input['board_name'], '/tasks' ), 'body' => $body );
            $scoped_key = $this->scopedIdempotencyKey( $idempotency_key, 'task-' . $index );
            if ( null !== $scoped_key ) {
                $request['idempotencyKey'] = $scoped_key;
            }
            try {
                $response = $this->client->request( $request );
                $created_id = $this->taskId( $response );
                if ( null === $created_id ) {
                    throw new \RuntimeException( 'Task ID missing from create response.' );
                }
                $created_task_ids[] = $created_id;
                $task_results[] = array( 'index' => $index, 'success' => true, 'task_id' => $created_id, 'response' => $response );
            } catch ( \Throwable $error ) {
                $task_failure = array( 'index' => $index, 'error' => $error->getMessage() );
                $task_results[] = array( 'index' => $index, 'success' => false, 'error' => $error->getMessage() );
                break;
            }
        }

        $result = array(
            'project'        => $created_project,
            'project_id'     => $created_project_id,
            'requested_tasks' => count( $tasks ),
            'created_tasks'   => count( $created_task_ids ),
            'complete'        => count( $created_task_ids ) === count( $tasks ),
            'task_results'    => $task_results,
        );
        if ( null === $task_failure ) {
            $result['idempotent'] = (bool) $idempotency_key;
            return $result;
        }
        if ( $idempotency_key ) {
            throw new WorkflowException(
                'Project plan stopped after a task failed. Partial work was preserved; retry the same input and idempotency_key to resume safely.',
                'project_plan_resumable_failure',
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Details remain structured MCP data.
                array_merge( $result, array( 'resumable' => true, 'failed_step' => $task_failure ) )
            );
        }

        $rollback_results = array();
        if ( $rollback_on_failure ) {
            foreach ( array_reverse( $created_task_ids ) as $created_task_id ) {
                try {
                    $this->client->request( array( 'method' => 'DELETE', 'path' => '/tasks/' . $created_task_id ) );
                    $rollback_results[] = array( 'type' => 'task', 'id' => $created_task_id, 'success' => true );
                } catch ( \Throwable $error ) {
                    $rollback_results[] = array( 'type' => 'task', 'id' => $created_task_id, 'success' => false, 'error' => $error->getMessage() );
                }
            }
            try {
                $this->client->request( array( 'method' => 'DELETE', 'path' => '/projects/' . $created_project_id ) );
                $rollback_results[] = array( 'type' => 'project', 'id' => $created_project_id, 'success' => true );
            } catch ( \Throwable $error ) {
                $rollback_results[] = array( 'type' => 'project', 'id' => $created_project_id, 'success' => false, 'error' => $error->getMessage() );
            }
        }
        $rolled_back = $rollback_on_failure && ! in_array( false, array_column( $rollback_results, 'success' ), true );
        throw new WorkflowException(
            $rolled_back ? 'Project plan failed and all work created by this workflow was rolled back.' : 'Project plan failed with partial work remaining. Inspect rollback_results before retrying.',
            $rolled_back ? 'project_plan_rolled_back' : 'project_plan_partial_failure',
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Details remain structured MCP data.
            array_merge(
                $result,
                array(
                    'resumable'       => false,
                    'failed_step'     => $task_failure,
                    'rolled_back'     => $rolled_back,
                    'rollback_results' => $rollback_results,
                )
            )
        );
    }

    private function siteMetadata(): array {
        $payload = $this->client->request( array( 'path' => '/meta' ) );
        if ( ! is_array( $payload ) || array_is_list( $payload ) ) {
            throw new ApiException( 'Pandatask metadata response was invalid.', 502, 'pandatask_invalid_metadata' );
        }
        $today = $payload['today'] ?? null;
        $zone  = $payload['timezone'] ?? null;
        if ( ! is_string( $today ) || ! $this->validIsoDate( $today ) || ! is_string( $zone ) || '' === $zone ) {
            throw new ApiException( 'Pandatask metadata did not include a valid site date and timezone.', 502, 'pandatask_invalid_metadata' );
        }
        $payload['today']    = substr( $today, 0, 10 );
        $payload['timezone'] = $zone;
        return $payload;
    }

    private function getAllTasks( string $board, array $options = array() ): array {
        $maximum = min( (int) ( $options['maximum'] ?? $this->collectionCap() ), $this->collectionCap() );
        $page_size = min( 200, $maximum );
        $tasks = array();
        $offset = 0;
        $pages = 0;
        $has_more = true;
        while ( $has_more && count( $tasks ) < $maximum ) {
            $limit = min( $page_size, $maximum - count( $tasks ) );
            $query = array(
                'status_filter'     => $options['status'] ?? '',
                'archived'          => ! empty( $options['archived'] ) ? 1 : 0,
                'include_templates' => $this->boolString( $options['include_templates'] ?? true ),
                'sort'              => 'created_at_desc',
                'limit'             => $limit,
                'offset'            => $offset,
            );
            if ( array_key_exists( 'private_only', $options ) && null !== $options['private_only'] ) {
                $query['private_only'] = $this->boolString( (bool) $options['private_only'] );
            }
            $payload = $this->client->request( array( 'path' => $this->boardPath( $board, '/tasks' ), 'query' => $query ) );
            $page = Summaries::collection( $payload, 'tasks' );
            $tasks = array_merge( $tasks, $page );
            ++$pages;
            $has_more = count( $page ) === $limit;
            $offset += count( $page );
            if ( 0 === count( $page ) ) {
                break;
            }
        }
        return array( 'tasks' => $tasks, 'truncated' => $has_more, 'pages' => $pages );
    }

    private function visibleTaskQuery( array $input, int $limit, int $offset ): array {
        $query = array();
        if ( ! empty( $input['search'] ) ) {
            $query['search'] = $input['search'];
        }
        $query['status_filter'] = $input['status'] ?? 'all';
        $query['sort']          = $input['sort'] ?? 'created_at_desc';
        if ( array_key_exists( 'project_id', $input ) ) {
            $query['project_filter'] = $input['project_id'];
        }
        if ( array_key_exists( 'archived', $input ) ) {
            $query['archived'] = $input['archived'] ? 1 : 0;
        }
        if ( array_key_exists( 'assigned_to_me', $input ) ) {
            $query['assigned_to_me'] = $this->boolString( (bool) $input['assigned_to_me'] );
        }
        if ( array_key_exists( 'assignee_id', $input ) ) {
            $query['assignee_id'] = $input['assignee_id'];
        }
        if ( array_key_exists( 'fields', $input ) ) {
            $query['fields'] = implode( ',', (array) $input['fields'] );
        }
        $query['include_templates'] = $this->boolString( $input['include_templates'] ?? true );
        if ( ! empty( $input['task_type'] ) ) {
            $query['task_type_filter'] = $input['task_type'];
        }
        $query['limit']  = $limit;
        $query['offset'] = $offset;
        return $query;
    }

    private function responseHasMore( mixed $payload, int $page_length, int $requested_limit ): bool {
        if ( is_array( $payload ) && isset( $payload['pagination'] ) && is_array( $payload['pagination'] ) && array_key_exists( 'has_more', $payload['pagination'] ) && is_bool( $payload['pagination']['has_more'] ) ) {
            return $payload['pagination']['has_more'];
        }
        return $page_length === $requested_limit;
    }

    private function responseNextOffset( mixed $payload, int $current_offset, int $page_length ): int {
        if ( is_array( $payload ) && isset( $payload['pagination'] ) && is_array( $payload['pagination'] ) ) {
            $next = $this->integerValue( $payload['pagination']['next_offset'] ?? null );
            if ( null !== $next && $next > $current_offset ) {
                return $next;
            }
        }
        return $current_offset + $page_length;
    }

    private function settledMutations( array $operations ): array {
        $results = array();
        foreach ( $operations as $operation ) {
            try {
                $results[] = array( 'id' => $operation['id'], 'success' => true, 'response' => $this->client->request( $operation['request'] ) );
            } catch ( \Throwable $error ) {
                $results[] = array( 'id' => $operation['id'], 'success' => false, 'error' => $error->getMessage() );
            }
        }
        return array(
            'requested' => count( $operations ),
            'succeeded' => count( array_filter( $results, static fn( array $result ) => $result['success'] ) ),
            'failed'    => count( array_filter( $results, static fn( array $result ) => ! $result['success'] ) ),
            'results'   => $results,
        );
    }

    private function validatePlanDependencies( array $tasks ): void {
        foreach ( $tasks as $index => $task ) {
            $dependencies = array_values( (array) ( $task['depends_on_task_indexes'] ?? array() ) );
            if ( count( array_unique( $dependencies, SORT_REGULAR ) ) !== count( $dependencies ) ) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned through the MCP error envelope.
                throw new \InvalidArgumentException( 'Task ' . $index . ' contains duplicate waiting-on task indexes.' );
            }
            foreach ( $dependencies as $dependency ) {
                if ( (int) $dependency >= $index ) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned through the MCP error envelope.
                    throw new \InvalidArgumentException( 'Task ' . $index . ' waiting-on task index ' . $dependency . ' must reference an earlier task.' );
                }
            }
        }
    }

    private function boardPath( string $board, string $suffix ): string {
        return '/boards/' . rawurlencode( $board ) . $suffix;
    }

    private function collectionCap(): int {
        return max( 1, (int) $this->client->config->maxCollectionItems );
    }

    private function taskObject( mixed $payload ): array {
        if ( ! is_array( $payload ) || array_is_list( $payload ) ) {
            return array();
        }
        return isset( $payload['task'] ) && is_array( $payload['task'] ) && ! array_is_list( $payload['task'] ) ? $payload['task'] : $payload;
    }

    private function projectId( mixed $payload ): ?int {
        if ( ! is_array( $payload ) || array_is_list( $payload ) ) {
            return null;
        }
        if ( isset( $payload['project'] ) && is_array( $payload['project'] ) ) {
            $id = $this->integerValue( $payload['project']['id'] ?? null );
            return null !== $id && $id > 0 ? $id : null;
        }
        $id = $this->integerValue( $payload['id'] ?? null );
        return null !== $id && $id > 0 ? $id : null;
    }

    private function taskId( mixed $payload ): ?int {
        if ( ! is_array( $payload ) || array_is_list( $payload ) ) {
            return null;
        }
        if ( isset( $payload['task'] ) && is_array( $payload['task'] ) ) {
            $id = $this->integerValue( $payload['task']['id'] ?? null );
            return null !== $id && $id > 0 ? $id : null;
        }
        $id = $this->integerValue( $payload['id'] ?? null );
        return null !== $id && $id > 0 ? $id : null;
    }

    private function scopedIdempotencyKey( mixed $key, string $scope ): ?string {
        if ( ! is_string( $key ) || '' === $key ) {
            return null;
        }
        $scoped = $key . ':' . $scope;
        return strlen( $scoped ) <= 128 ? $scoped : 'pandatask:' . sha1( $scoped );
    }

    private function mergeIds( array $existing, array $changes, bool $add ): array {
        if ( $add ) {
            $merged = array();
            foreach ( array_merge( $existing, $changes ) as $id ) {
                if ( ! in_array( $id, $merged, true ) ) {
                    $merged[] = $id;
                }
            }
            return $merged;
        }
        return array_values( array_filter( $existing, static fn( int $id ) => ! in_array( $id, $changes, true ) ) );
    }

    private function validIsoDate( string $value ): bool {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
        return false !== $date && $date->format( 'Y-m-d' ) === $value;
    }

    private function boolString( mixed $value ): string {
        return (bool) $value ? 'true' : 'false';
    }

    private function integerValue( mixed $value ): ?int {
        if ( is_array( $value ) || is_object( $value ) || null === $value || '' === $value ) {
            return null;
        }
        $number = (float) $value;
        return is_finite( $number ) && floor( $number ) === $number ? (int) $number : null;
    }
}

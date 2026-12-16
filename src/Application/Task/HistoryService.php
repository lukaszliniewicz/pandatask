<?php

namespace Pandatask\Application\Task;

use Pandatask\Infrastructure\Persistence\TaskHistoryRepository;

final class HistoryService {

    private $repository;

    public function __construct( $repository = null ) {
        $this->repository = $repository ?: new TaskHistoryRepository();
    }

    public function addEntry( $task_id, $user_id, $field_changed, $old_value = '', $new_value = '', $change_comment = '' ) {
        return $this->repository->addEntry( $task_id, $user_id, $field_changed, $old_value, $new_value, $change_comment );
    }

	/**
	 * One page of history, newest first (I-20).
	 *
	 * Returns the entries plus paging state: `has_more` says an older page
	 * exists, and `next_before_id` is the cursor to pass back as
	 * `before_id` for that page. The cursor is an entry id, so entries added
	 * between pages never shift what the next page contains.
	 *
	 * @param int      $task_id   Task identifier.
	 * @param int      $limit     Maximum entries to return.
	 * @param int|null $before_id Return only entries older than this entry id.
	 * @return array{history: array, has_more: bool, next_before_id: int|null}
	 */
	public function getTaskHistory( $task_id, $limit = 50, $before_id = null ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		$limit = max( 1, min( 100, (int) $limit ) );
		$rows  = $this->repository->getTaskHistory( $task_id, $limit + 1, $before_id );
		$rows  = is_array( $rows ) ? array_values( $rows ) : array();

		$has_more = count( $rows ) > $limit;
		if ( $has_more ) {
			$rows = array_slice( $rows, 0, $limit );
		}

		$next_before_id = null;
		if ( $has_more ) {
			$last           = $rows[ count( $rows ) - 1 ];
			$last_id        = (int) ( $last->id ?? 0 );
			$next_before_id = $last_id > 0 ? $last_id : null;
		}

		return array(
			'history'        => $rows,
			'has_more'       => $has_more,
			'next_before_id' => $next_before_id,
		);
    }
}

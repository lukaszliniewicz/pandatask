<?php
/**
 * Manual dev-only end-to-end check for account deletion retirement (D19).
 *
 * Run on a dev site with this branch active, as an administrator:
 *   wp --user=<admin-id> eval-file tests/manual/account-deletion-dev.php
 *
 * Creates two disposable users and fixture data through the product
 * services, deletes one user, runs any scheduled continuation directly,
 * asserts the D19 outcomes, cleans everything up and prints one JSON
 * report (counts and booleans only). Refuses to run unless the site URL
 * host starts with "dev." or is localhost. Raw SQL is used only where
 * no service exists: reading counts, seeding another member's working
 * note (the private-note service enforces owner = task creator and one
 * note per task, so that legacy-shaped row cannot be created through
 * it), and the final by-ID cleanup deletes.
 *
 * @package Pandatask
 */

declare(strict_types=1);

$GLOBALS['o07del_state'] = array(
	'failures'               => array(),
	'checks'                 => array(),
	'tables'                 => array(),
	'user_t'                 => 0,
	'user_o'                 => 0,
	'task_a'                 => 0,
	'task_a1'                => 0,
	'task_r'                 => 0,
	'task_c'                 => 0,
	'task_c1'                => 0,
	'task_c2'                => 0,
	'task_ro'                => 0,
	'task_o'                 => 0,
	'series_r'               => 0,
	'entry'                  => 0,
	'project'                => 0,
	'category'               => 0,
	'resolutions_max_before' => 0,
	'preserved_note'         => 0,
);

/**
 * Record one boolean assertion by label.
 *
 * @param string $label Assertion label.
 * @param bool   $condition Whether it passed.
 * @return bool The condition.
 */
function o07del_check( string $label, bool $condition ): bool {
	$GLOBALS['o07del_state']['checks'][ $label ] = $condition;
	if ( ! $condition ) {
		$GLOBALS['o07del_state']['failures'][] = $label;
	}
	return $condition;
}

/**
 * Count rows in one prefixed Pandatask table, optionally filtered.
 *
 * @param string $table Table suffix.
 * @param string $where SQL fragment with %d/%s placeholders, or empty.
 * @param array  $args Bound values.
 * @return int Row count.
 */
function o07del_count( string $table, string $where = '', array $args = array() ): int {
	global $wpdb;
	$full = $wpdb->prefix . 'pandat69_' . $table;
	$sql  = "SELECT COUNT(*) FROM {$full}";
	if ( '' !== $where ) {
		$sql .= " WHERE {$where}";
	}
	if ( ! empty( $args ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefixed table name; every value is bound through prepare().
		$value = $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
	} else {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Fixed prefixed table name; no values to bind.
		$value = $wpdb->get_var( $sql );
	}
	return (int) $value;
}

/**
 * Read one column of one row by ID from a prefixed table.
 *
 * @param string $table Table suffix.
 * @param string $id_column Key column name.
 * @param int    $id Row ID.
 * @param string $column Column to read.
 * @return mixed Column value or null.
 */
function o07del_row_value( string $table, string $id_column, int $id, string $column ) {
	global $wpdb;
	$full = $wpdb->prefix . 'pandat69_' . $table;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefixed table and column names from this script; the ID is bound through prepare().
	return $wpdb->get_var( $wpdb->prepare( "SELECT {$column} FROM {$full} WHERE {$id_column} = %d LIMIT 1", $id ) );
}

/**
 * Run any scheduled retirement continuation for a user directly.
 *
 * @param int $user_id Deleted user ID.
 * @return void
 */
function o07del_run_continuations( int $user_id ): void {
	$hook = 'pandatask_task_retirement_continue';
	for ( $i = 0; $i < 5; $i++ ) {
		$timestamp = function_exists( 'wp_next_scheduled' ) ? wp_next_scheduled( $hook, array( $user_id ) ) : false;
		if ( false === $timestamp ) {
			break;
		}
		if ( function_exists( 'wp_unschedule_event' ) ) {
			wp_unschedule_event( $timestamp, $hook, array( $user_id ) );
		}
		do_action( $hook, $user_id );
	}
}

/**
 * Print the JSON report and exit with a matching status code.
 *
 * @return void
 */
function o07del_finish(): void {
	$state = $GLOBALS['o07del_state'];
	$ok    = array() === $state['failures'];
	echo wp_json_encode(
		array(
			'ok'          => $ok,
			'failures'    => array_values( array_unique( $state['failures'] ) ),
			'checks'      => $state['checks'],
			'diagnostics' => $state['diagnostics'],
			'tables'      => $state['tables'],
		)
	) . PHP_EOL;
	exit( $ok ? 0 : 1 );
}

/**
 * Delete fixture rows that recurrence and work services may have created.
 *
 * @return void
 */
function o07del_cleanup_rows(): void {
	global $wpdb;
	$state         = $GLOBALS['o07del_state'];
	$fixture_tasks = array_values( array_filter( array_map( 'intval', array( $state['task_a'], $state['task_a1'], $state['task_r'], $state['task_c'], $state['task_c1'], $state['task_c2'], $state['task_ro'], $state['task_o'] ) ) ) );
	if ( $fixture_tasks ) {
		// Only resolutions on the fixture's own occurrences, never rows other activity on the site created meanwhile.
		$placeholders = implode( ',', array_fill( 0, count( $fixture_tasks ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Fixed prefixed table names and a generated %d list; the fixture task IDs are bound.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}pandat69_task_time_resolutions WHERE id > %d AND occurrence_id IN (SELECT id FROM {$wpdb->prefix}pandat69_task_work_occurrences WHERE task_id IN ($placeholders))", array_merge( array( (int) $state['resolutions_max_before'] ), $fixture_tasks ) ) );
	}
	if ( $state['entry'] > 0 ) {
		$wpdb->delete( $wpdb->prefix . 'pandat69_work_allocations', array( 'work_entry_id' => $state['entry'] ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- bound IDs.
		$wpdb->delete( $wpdb->prefix . 'pandat69_work_entries', array( 'id' => $state['entry'] ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- bound IDs.
	}
	foreach ( array( $state['task_a'], $state['task_a1'], $state['task_r'], $state['task_c'], $state['task_c1'], $state['task_c2'], $state['task_ro'], $state['task_o'] ) as $task_id ) {
		if ( $task_id > 0 ) {
			$wpdb->delete( $wpdb->prefix . 'pandat69_task_work_occurrences', array( 'task_id' => $task_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- bound IDs.
			$wpdb->delete( $wpdb->prefix . 'pandat69_tasks', array( 'id' => $task_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- bound IDs.
		}
	}
	if ( $state['preserved_note'] > 0 ) {
		$wpdb->delete( $wpdb->prefix . 'pandat69_notes', array( 'id' => $state['preserved_note'] ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- bound IDs.
	}
}

// --- Dev-site and administrator gates (before anything is created). ---
$site_host   = (string) wp_parse_url( (string) get_option( 'siteurl', '' ), PHP_URL_HOST );
$is_dev_host = 0 === strpos( $site_host, 'dev.' ) || 'localhost' === $site_host || '127.0.0.1' === $site_host;
if ( ! $is_dev_host ) {
	$GLOBALS['o07del_state']['failures'][] = 'host_not_dev';
	o07del_finish();
}
if ( ! current_user_can( 'manage_options' ) ) {
	$GLOBALS['o07del_state']['failures'][] = 'not_administrator';
	o07del_finish();
}

require_once ABSPATH . 'wp-admin/includes/user.php';

global $wpdb;
$prefix  = $wpdb->prefix . 'pandat69_';
$tracked = array(
	'tasks'                 => 'id',
	'comments'              => 'id',
	'task_private_notes'    => 'task_id',
	'assignments'           => 'id',
	'work_entries'          => 'id',
	'work_allocations'      => 'id',
	'task_work_occurrences' => 'id',
	'inbox_delegates'       => 'id',
	'notes'                 => 'id',
);

try {
	// 1. Record counts and maxima before creating anything.
	foreach ( $tracked as $table => $id_column ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefixed table names from this script.
		$max = (int) $wpdb->get_var( "SELECT COALESCE(MAX({$id_column}), 0) FROM {$prefix}{$table}" );
		$GLOBALS['o07del_state']['tables'][ $table ] = array(
			'before'       => o07del_count( $table ),
			'max_before'   => $max,
			'after_checks' => null,
			'final'        => null,
		);
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefixed table name.
	$GLOBALS['o07del_state']['resolutions_max_before'] = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$prefix}task_time_resolutions" );

	// 2. Create the two disposable users.
	$suffix = substr( md5( uniqid( '', true ) ), 0, 8 );
	foreach ( array( 'user_t', 'user_o' ) as $slot ) {
		$user_id = wp_insert_user(
			array(
				'user_login' => 'o07del_' . $slot . '_' . $suffix,
				'user_email' => 'o07del-' . $slot . '-' . $suffix . '@example.invalid',
				'user_pass'  => wp_generate_password( 24 ),
				'role'       => 'subscriber',
			)
		);
		if ( is_wp_error( $user_id ) ) {
			throw new RuntimeException( 'user_create_failed' );
		}
		$GLOBALS['o07del_state'][ $slot ] = (int) $user_id;
	}
	$user_t  = $GLOBALS['o07del_state']['user_t'];
	$user_o  = $GLOBALS['o07del_state']['user_o'];
	$board_t = 'user_' . $user_t;
	$board_o = 'user_' . $user_o;
	$marker  = 'o07del' . $suffix;

	// 3. Fixture data through the product services.
	$tasks     = new \Pandatask\Application\Task\TaskMutationService();
	$make_task = static function ( array $data, int $actor, int $creator ) use ( $tasks ) {
		$result = $tasks->createTask(
			$data,
			array(
				'actor_id'   => $actor,
				'creator_id' => $creator,
			)
		);
		if ( is_wp_error( $result ) || ! is_numeric( $result ) ) {
			throw new RuntimeException( 'task_create_failed' );
		}
		return (int) $result;
	};

	$GLOBALS['o07del_state']['task_a'] = $make_task(
		array(
			'board_name'       => $board_t,
			'name'             => 'Fixture A ' . $marker,
			'description'      => '',
			'status'           => 'pending',
			'priority'         => 5,
			'assigned_persons' => array( $user_o ),
		),
		$user_t,
		$user_t
	);
	$task_a                            = $GLOBALS['o07del_state']['task_a'];

	$GLOBALS['o07del_state']['task_a1'] = $make_task(
		array(
			'board_name'     => $board_t,
			'name'           => 'Fixture A1 ' . $marker,
			'description'    => '',
			'status'         => 'pending',
			'priority'       => 5,
			'parent_task_id' => $task_a,
		),
		$user_t,
		$user_t
	);
	$task_a1                            = $GLOBALS['o07del_state']['task_a1'];

	$comment_service = new \Pandatask\Application\Comment\CommentService();
	$created_comment = $comment_service->addComment( $task_a, $user_t, 'Fixture comment ' . $marker );
	if ( ! $created_comment ) {
		throw new RuntimeException( 'comment_create_failed' );
	}

	$private_notes = new \Pandatask\Application\Task\TaskPrivateNoteService();
	$note_result   = $private_notes->updateNote(
		$task_a,
		array(
			'content'                => 'Fixture T working note ' . $marker,
			'share_with_assignees'   => false,
			'share_with_supervisors' => false,
			'expected_version'       => 0,
		),
		$user_t
	);
	if ( is_wp_error( $note_result ) ) {
		throw new RuntimeException( 'private_note_create_failed' );
	}

	// O working note on A1 seeded directly: the service enforces owner
	// equals creator and one note per task, and A already holds the T note.
	$now = gmdate( 'Y-m-d H:i:s' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed prefixed table; all values bound through insert().
	$seeded = $wpdb->insert(
		$prefix . 'task_private_notes',
		array(
			'task_id'                => $task_a1,
			'owner_user_id'          => $user_o,
			'content'                => 'Fixture O working note ' . $marker,
			'share_with_assignees'   => 0,
			'share_with_supervisors' => 0,
			'version'                => 1,
			'created_at'             => $now,
			'updated_at'             => $now,
		),
		array( '%d', '%d', '%s', '%d', '%d', '%d', '%s', '%s' )
	);
	if ( false === $seeded ) {
		throw new RuntimeException( 'other_private_note_seed_failed' );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed prefixed table; all values bound through insert().
	$wpdb->insert(
		$prefix . 'task_private_note_audit',
		array(
			'task_id'                    => $task_a1,
			'actor_id'                   => $user_o,
			'version'                    => 1,
			'event'                      => 'created',
			'content_changed'            => 1,
			'old_share_with_assignees'   => 0,
			'new_share_with_assignees'   => 0,
			'old_share_with_supervisors' => 0,
			'new_share_with_supervisors' => 0,
			'changed_at'                 => $now,
		),
		array( '%d', '%d', '%d', '%s', '%d', '%d', '%d', '%d', '%d', '%s' )
	);

	$GLOBALS['o07del_state']['task_r']   = $make_task(
		array(
			'board_name'            => $board_t,
			'name'                  => 'Fixture R ' . $marker,
			'description'           => '',
			'status'                => 'pending',
			'priority'              => 5,
			'is_recurring'          => 1,
			'recurrence_frequency'  => 'monthly_weekday',
			'recurrence_interval'   => 1,
			'recurrence_days'       => '7',
			'recurrence_month_week' => 'last',
			'start_date'            => '2027-01-31',
			'deadline'              => '2027-01-31',
		),
		$user_t,
		$user_t
	);
	$task_r                              = $GLOBALS['o07del_state']['task_r'];
	$GLOBALS['o07del_state']['series_r'] = (int) o07del_row_value( 'tasks', 'id', $task_r, 'recurrence_series_id' );

	$projects   = new \Pandatask\Application\Project\ProjectService();
	$project_id = $projects->addProject(
		array(
			'board_name'        => $board_t,
			'parent_project_id' => null,
			'name'              => 'Fixture project ' . $marker,
			'description'       => '',
			'deadline'          => null,
		)
	);
	if ( is_wp_error( $project_id ) || ! is_numeric( $project_id ) ) {
		throw new RuntimeException( 'project_create_failed' );
	}
	$GLOBALS['o07del_state']['project'] = (int) $project_id;

	$categories  = new \Pandatask\Application\Category\CategoryService();
	$category_id = $categories->addCategory( $board_t, 'Fixture category ' . $marker );
	if ( is_wp_error( $category_id ) || ! is_numeric( $category_id ) ) {
		throw new RuntimeException( 'category_create_failed' );
	}
	$GLOBALS['o07del_state']['category'] = (int) $category_id;

	$work_types    = new \Pandatask\Application\Work\WorkTypeService();
	$type_list     = $work_types->all( $user_t );
	$entry_service = new \Pandatask\Application\Work\WorkEntryService();
	$entry         = $entry_service->createEntry(
		array(
			'user_id'          => $user_t,
			'title'            => 'Fixture entry ' . $marker,
			'notes'            => 'Fixture work notes ' . $marker,
			'activity_type'    => (string) ( $type_list[0]['key'] ?? '' ),
			'work_date'        => gmdate( 'Y-m-d' ),
			'duration_seconds' => 3600,
			'allocations'      => array(
				array(
					'task_id' => $task_a,
					'seconds' => 3600,
				),
			),
		),
		$user_t
	);
	if ( is_wp_error( $entry ) || ! $entry || empty( $entry->id ) ) {
		throw new RuntimeException( 'work_entry_create_failed' );
	}
	$GLOBALS['o07del_state']['entry'] = (int) $entry->id;

	$GLOBALS['o07del_state']['task_c'] = $make_task(
		array(
			'board_name'  => $board_t,
			'name'        => 'Fixture C ' . $marker,
			'description' => 'Fixture C description ' . $marker,
			'status'      => 'pending',
			'priority'    => 5,
		),
		$user_t,
		$user_o
	);
	$task_c                            = $GLOBALS['o07del_state']['task_c'];

	$GLOBALS['o07del_state']['task_c1'] = $make_task(
		array(
			'board_name'     => $board_t,
			'name'           => 'Fixture C1 ' . $marker,
			'description'    => '',
			'status'         => 'pending',
			'priority'       => 5,
			'parent_task_id' => $task_c,
		),
		$user_t,
		$user_o
	);

	$GLOBALS['o07del_state']['task_c2'] = $make_task(
		array(
			'board_name'     => $board_t,
			'name'           => 'Fixture C2 ' . $marker,
			'description'    => '',
			'status'         => 'pending',
			'priority'       => 5,
			'parent_task_id' => $task_c,
		),
		$user_t,
		$user_t
	);

	$GLOBALS['o07del_state']['task_ro']   = $make_task(
		array(
			'board_name'            => $board_t,
			'name'                  => 'Fixture RO ' . $marker,
			'description'           => '',
			'status'                => 'pending',
			'priority'              => 5,
			'is_recurring'          => 1,
			'recurrence_frequency'  => 'monthly_weekday',
			'recurrence_interval'   => 1,
			'recurrence_days'       => '7',
			'recurrence_month_week' => 'last',
			'start_date'            => '2027-01-31',
			'deadline'              => '2027-01-31',
		),
		$user_t,
		$user_o
	);
	$GLOBALS['o07del_state']['series_ro'] = (int) o07del_row_value( 'tasks', 'id', $GLOBALS['o07del_state']['task_ro'], 'recurrence_series_id' );

	$GLOBALS['o07del_state']['task_o'] = $make_task(
		array(
			'board_name'  => $board_o,
			'name'        => 'Fixture O own ' . $marker,
			'description' => '',
			'status'      => 'pending',
			'priority'    => 5,
		),
		$user_o,
		$user_o
	);
	$task_o                            = $GLOBALS['o07del_state']['task_o'];

	$delegates = new \Pandatask\Infrastructure\Persistence\InboxDelegateRepository();
	if ( ! $delegates->replaceForOwner(
		$user_t,
		array(
			array(
				'user_id' => $user_o,
				'role'    => 'contributor',
			),
		)
	) ) {
		throw new RuntimeException( 'delegate_t_create_failed' );
	}
	if ( ! $delegates->replaceForOwner(
		$user_o,
		array(
			array(
				'user_id' => $user_t,
				'role'    => 'contributor',
			),
		)
	) ) {
		throw new RuntimeException( 'delegate_o_create_failed' );
	}

	// 4. Delete T, then run any scheduled continuation directly.
	if ( ! wp_delete_user( $user_t ) ) {
		throw new RuntimeException( 'delete_t_failed' );
	}
	$GLOBALS['o07del_state']['user_t'] = 0;
	o07del_run_continuations( $user_t );

	// 5. Assertions (booleans only in the report).
	o07del_check( 'no_tasks_on_deleted_board', 0 === o07del_count( 'tasks', 'board_name = %s', array( $board_t ) ) );
	o07del_check(
		'subtask_recurring_and_series_gone',
		0 === o07del_count( 'tasks', 'id IN (%d, %d)', array( $task_a1, $task_r ) )
			&& $GLOBALS['o07del_state']['series_r'] > 0
			&& 0 === o07del_count( 'task_recurrence_series', 'id = %d', array( $GLOBALS['o07del_state']['series_r'] ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- table suffix is not in the tracked list; fixed name, bound ID.
	);
	$c_name = (string) o07del_row_value( 'tasks', 'id', $task_c, 'name' );
	$c_desc = (string) o07del_row_value( 'tasks', 'id', $task_c, 'description' );
	o07del_check(
		'other_created_task_moved_intact',
		(string) o07del_row_value( 'tasks', 'id', $task_c, 'board_name' ) === $board_o
			&& (int) o07del_row_value( 'tasks', 'id', $task_c, 'creator_id' ) === $user_o
			&& 'Fixture C ' . $marker === $c_name
			&& 'Fixture C description ' . $marker === $c_desc
	);
	o07del_check(
		'other_tree_moved_whole',
		(string) o07del_row_value( 'tasks', 'id', $GLOBALS['o07del_state']['task_c1'], 'board_name' ) === $board_o
			&& (int) o07del_row_value( 'tasks', 'id', $GLOBALS['o07del_state']['task_c1'], 'parent_task_id' ) === $task_c
	);
	o07del_check( 'deleted_child_under_moved_tree_gone', 0 === o07del_count( 'tasks', 'id = %d', array( $GLOBALS['o07del_state']['task_c2'] ) ) );
	$series_ro_board                        = (string) o07del_row_value( 'task_recurrence_series', 'id', $GLOBALS['o07del_state']['series_ro'], 'board_name' );
	$series_ro_current                      = (int) o07del_row_value( 'task_recurrence_series', 'id', $GLOBALS['o07del_state']['series_ro'], 'current_task_id' );
	$task_ro_board                          = (string) o07del_row_value( 'tasks', 'id', $GLOBALS['o07del_state']['task_ro'], 'board_name' );
	$GLOBALS['o07del_state']['diagnostics'] = array(
		'series_id'                     => (int) $GLOBALS['o07del_state']['series_ro'],
		'series_current_task_id'        => $series_ro_current,
		'recurring_task_id'             => (int) $GLOBALS['o07del_state']['task_ro'],
		'series_current_is_ro'          => $series_ro_current === (int) $GLOBALS['o07del_state']['task_ro'],
		'series_board_is_destination'   => $board_o === $series_ro_board,
		'recurring_task_on_destination' => $board_o === $task_ro_board,
	);
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefixed table name; the series ID is bound through prepare().
	$series_ro_template = (string) $wpdb->get_var( $wpdb->prepare( "SELECT template_json FROM {$prefix}task_recurrence_series WHERE id = %d LIMIT 1", $GLOBALS['o07del_state']['series_ro'] ) );
	$series_ro_decoded  = json_decode( $series_ro_template, true );
	$GLOBALS['o07del_state']['diagnostics']['series_template_board_is_destination'] = is_array( $series_ro_decoded ) && (string) ( $series_ro_decoded['board_name'] ?? '' ) === $board_o;
	o07del_check(
		'moved_series_on_destination_board',
		$GLOBALS['o07del_state']['series_ro'] > 0
			&& $series_ro_board === $board_o
			&& is_array( $series_ro_decoded )
			&& (string) ( $series_ro_decoded['board_name'] ?? '' ) === $board_o
	);
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefixed table name; values bound through prepare().
	$preserved = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT id, content_text, content FROM {$prefix}notes WHERE owner_user_id = %d AND scope = 'private' AND capture_id = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefixed table name; values bound through prepare().
			$user_o,
			'account-deletion-preserve-' . $task_a1 . '-' . $user_o
		)
	);
	if ( $preserved ) {
		$GLOBALS['o07del_state']['preserved_note'] = (int) $preserved->id;
	}
	o07del_check(
		'other_note_preserved',
		null !== $preserved && false !== strpos( (string) ( $preserved->content_text ?? $preserved->content ?? '' ), 'Fixture O working note ' . $marker )
	);
	$entry_id = $GLOBALS['o07del_state']['entry'];
	o07del_check(
		'work_entry_anonymised',
		0 === (int) o07del_row_value( 'work_entries', 'id', $entry_id, 'user_id' )
			&& 0 === (int) o07del_row_value( 'work_entries', 'id', $entry_id, 'created_by' )
			&& false !== strpos( (string) o07del_row_value( 'work_entries', 'id', $entry_id, 'notes' ), 'Fixture work notes ' . $marker )
	);
	o07del_check(
		'allocation_snapshots_kept',
		(int) o07del_row_value( 'work_allocations', 'work_entry_id', $entry_id, 'task_id_snapshot' ) === $task_a
			&& (string) o07del_row_value( 'work_allocations', 'work_entry_id', $entry_id, 'board_name_snapshot' ) === $board_t
			&& '' !== (string) o07del_row_value( 'work_allocations', 'work_entry_id', $entry_id, 'task_name_snapshot' )
	);
	$occurrence_tombstoned = o07del_count( 'task_work_occurrences', 'task_id = %d AND tombstoned_at IS NOT NULL', array( $task_a ) );
	$occurrence_open       = o07del_count( 'task_work_occurrences', 'task_id = %d AND tombstoned_at IS NULL', array( $task_a ) );
	o07del_check( 'occurrences_tombstoned', $occurrence_tombstoned > 0 && 0 === $occurrence_open );
	o07del_check( 'project_gone', 0 === o07del_count( 'projects', 'id = %d', array( $GLOBALS['o07del_state']['project'] ) ) );
	o07del_check( 'category_gone', 0 === o07del_count( 'categories', 'id = %d', array( $GLOBALS['o07del_state']['category'] ) ) );
	o07del_check(
		'delegates_gone',
		0 === o07del_count( 'inbox_delegates', 'owner_user_id = %d AND user_id = %d', array( $user_t, $user_o ) )
			&& 0 === o07del_count( 'inbox_delegates', 'owner_user_id = %d AND user_id = %d', array( $user_o, $user_t ) )
	);
	o07del_check(
		'other_own_task_untouched',
		(string) o07del_row_value( 'tasks', 'id', $task_o, 'board_name' ) === $board_o
			&& (int) o07del_row_value( 'tasks', 'id', $task_o, 'creator_id' ) === $user_o
			&& (string) o07del_row_value( 'tasks', 'id', $task_o, 'name' ) === 'Fixture O own ' . $marker
	);
	$preexisting_unchanged = true;
	foreach ( $tracked as $table => $id_column ) {
		$max_before = (int) $GLOBALS['o07del_state']['tables'][ $table ]['max_before'];
		$now_count  = o07del_count( $table, "{$id_column} <= %d", array( $max_before ) );
		$GLOBALS['o07del_state']['tables'][ $table ]['after_checks'] = $now_count;
		if ( $now_count !== (int) $GLOBALS['o07del_state']['tables'][ $table ]['before'] ) {
			$preexisting_unchanged = false;
		}
	}
	o07del_check( 'preexisting_rows_unchanged', $preexisting_unchanged );
} catch ( Throwable $exception ) {
	$GLOBALS['o07del_state']['failures'][] = 'exception_' . get_class( $exception );
}

// 6. Cleanup everything created, even after a failure above.
try {
	if ( $GLOBALS['o07del_state']['user_o'] > 0 ) {
		$user_o = $GLOBALS['o07del_state']['user_o'];
		wp_delete_user( $user_o );
		$GLOBALS['o07del_state']['user_o'] = 0;
		o07del_run_continuations( $user_o );
	}
} catch ( Throwable $exception ) {
	$GLOBALS['o07del_state']['failures'][] = 'cleanup_delete_o_failed';
}
try {
	o07del_cleanup_rows();
} catch ( Throwable $exception ) {
	$GLOBALS['o07del_state']['failures'][] = 'cleanup_rows_failed';
}
foreach ( $tracked as $table => $id_column ) {
	$final = o07del_count( $table );
	if ( isset( $GLOBALS['o07del_state']['tables'][ $table ] ) ) {
		$GLOBALS['o07del_state']['tables'][ $table ]['final'] = $final;
	} else {
		$GLOBALS['o07del_state']['tables'][ $table ] = array(
			'before'       => null,
			'max_before'   => null,
			'after_checks' => null,
			'final'        => $final,
		);
	}
	if ( null !== $GLOBALS['o07del_state']['tables'][ $table ]['before'] && $final !== (int) $GLOBALS['o07del_state']['tables'][ $table ]['before'] ) {
		$GLOBALS['o07del_state']['failures'][] = 'final_count_mismatch_' . $table;
	}
}

o07del_finish();

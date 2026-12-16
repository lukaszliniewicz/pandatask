<?php
/**
 * Disposable WordPress database acceptance for note-to-task actions.
 *
 * Run with wp eval-file in scripts/test-native-mcp-integration.sh's fixture:
 * PANDATASK_SYNTHETIC_NATIVE_MCP_TEST=1 wp eval-file tests/notes-actions-integration.php
 * This service-level suite needs no HTTP route or MCP registration.
 */

use Pandatask\Application\Note\NoteActionService;
use Pandatask\Application\Note\NoteWriter;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\NoteRepository;
use Pandatask\Infrastructure\Persistence\ProjectRepository;
use Pandatask\Infrastructure\Setup\NoteActionSchema;

function pandatask_note_actions_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/** Read a task directly for field assertions outside the application receipt. */
function pandatask_note_actions_task( int $id ): array {
	global $wpdb;
	$table = DatabaseContext::getDbPrefix() . 'tasks';
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
	pandatask_note_actions_assert( is_array( $row ) && '' === $wpdb->last_error, 'Could not inspect synthetic task fields.' );
	return $row;
}

/** Count all transaction-owned rows to expose partially committed task work. */
function pandatask_note_actions_counts(): array {
	global $wpdb;
	$result = array();
	foreach ( array( 'tasks', 'task_history', 'task_work_occurrences', 'assignments', 'note_actions', 'note_references', 'note_revisions' ) as $suffix ) {
		$table = DatabaseContext::getDbPrefix() . $suffix;
		$result[ $suffix ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
		pandatask_note_actions_assert( '' === $wpdb->last_error, 'Could not count synthetic transaction rows: ' . $suffix );
	}
	return $result;
}

try {
	pandatask_note_actions_assert(
		defined( 'ABSPATH' ) && '1' === getenv( 'PANDATASK_SYNTHETIC_NATIVE_MCP_TEST' )
		&& defined( 'DB_NAME' ) && 'pandatask_test' === DB_NAME
		&& function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type(),
		'Refusing action mutations outside the local synthetic WordPress fixture.'
	);
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	pandatask_note_actions_assert( NoteActionSchema::create_tables( $wpdb->get_charset_collate() ), 'The receipt schema was not created safely.' );
	add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
	$suffix = gmdate( 'YmdHis' ) . bin2hex( random_bytes( 3 ) );
	$actor = wp_insert_user( array( 'user_login' => 'note_action_' . $suffix, 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
	pandatask_note_actions_assert( is_int( $actor ), 'Could not create the synthetic author.' );
	wp_set_current_user( $actor );
	$writer = new NoteWriter();
	$notes = new NoteRepository();
	$actions = new NoteActionService();
	$shared = 'note_action_shared_' . strtolower( $suffix );
	$source = $writer->capture( array( 'scope' => 'private', 'capture_id' => 'action-source-' . $suffix, 'title' => 'Synthetic action source', 'content' => 'PRIVATE NOTE BODY SENTINEL', 'content_format' => 'plain' ), $actor );
	pandatask_note_actions_assert( ! is_wp_error( $source ), 'Could not create the synthetic private note.' );
	$note_id = (int) $source['note']['id'];
	$intent = array( 'expected_version' => 1, 'capture_id' => 'action-task-' . $suffix, 'board_name' => $shared, 'name' => 'Explicit shared brief ' . $suffix );

	// A failed postcommit canonical task read simulates a committed request whose
	// caller received an error instead of the response. The durable retry recovers.
	$tasks_table = DatabaseContext::getDbPrefix() . 'tasks';
	$lose_response = static function ( string $query ) use ( $tasks_table ): string {
		if ( str_contains( $query, 'SELECT id, name, board_name FROM ' . $tasks_table ) ) {
			return 'SELECT * FROM pandatask_synthetic_missing_action_response';
		}
		return $query;
	};
	$before_creation = pandatask_note_actions_counts();
	$wpdb->suppress_errors( true );
	add_filter( 'query', $lose_response );
	$lost = $actions->create( $note_id, $intent, $actor );
	remove_filter( 'query', $lose_response );
	$wpdb->suppress_errors( false );
	pandatask_note_actions_assert( is_wp_error( $lost ) && 'pandatask_note_storage_failed' === $lost->get_error_code(), 'The postcommit read fault was not reported as a storage error.' );
	$after_first = pandatask_note_actions_counts();
	foreach ( $after_first as $table => $count ) {
		pandatask_note_actions_assert( $count - $before_creation[ $table ] === ( 'assignments' === $table ? 0 : 1 ), 'Initial lost response did not persist exactly one transaction bundle: ' . $table );
	}
	$replay = $actions->create( $note_id, $intent, $actor );
	pandatask_note_actions_assert( ! is_wp_error( $replay ) && $replay['persisted'] && $replay['replayed'], 'Lost-response replay did not recover.' );
	pandatask_note_actions_assert( pandatask_note_actions_counts() === $after_first, 'Lost-response replay duplicated transaction rows.' );
	$created_task = pandatask_note_actions_task( $replay['task']['id'] );
	pandatask_note_actions_assert( '' === $created_task['description'] && 'note' === $created_task['capture_source'] && 'PRIVATE NOTE BODY SENTINEL' === trim( wp_strip_all_tags( $replay['note']['content'] ) ), 'Private source content was copied or changed.' );
	$refs = $notes->references( $note_id );
	pandatask_note_actions_assert( 1 === count( $refs ) && 'task' === $refs[0]['target_type'] && (int) $replay['task']['id'] === (int) $refs[0]['target_id'], 'The accepted task has no unique source reference.' );
	$revision = $notes->revision( $note_id, 2 );
	pandatask_note_actions_assert( null !== $revision && 'task_created' === $revision['event'], 'The source mutation omitted its revision event.' );

	$changed = $actions->create( $note_id, array_merge( $intent, array( 'name' => 'Changed accepted intent' ) ), $actor );
	pandatask_note_actions_assert( is_wp_error( $changed ) && 409 === $changed->get_error_data()['status'], 'Capture reuse with different intent was accepted.' );
	$stale = $actions->create( $note_id, array_merge( $intent, array( 'capture_id' => 'action-stale-' . $suffix ) ), $actor );
	pandatask_note_actions_assert( is_wp_error( $stale ) && 'pandatask_note_conflict' === $stale->get_error_code(), 'Stale CAS was accepted.' );
	pandatask_note_actions_assert( pandatask_note_actions_counts() === $after_first, 'CAS failure retained a task, history, occurrence, assignment, note change or receipt.' );

	// Source permission revocation must defeat even a previously accepted key.
	$board_source = $writer->capture( array( 'scope' => 'board', 'board_name' => $shared, 'capture_id' => 'action-board-source-' . $suffix, 'title' => 'Board source', 'content' => '', 'content_format' => 'plain' ), $actor );
	pandatask_note_actions_assert( ! is_wp_error( $board_source ), 'Could not create board source.' );
	$board_id = (int) $board_source['note']['id'];
	$board_intent = array_merge( $intent, array( 'capture_id' => 'action-board-task-' . $suffix ) );
	$accepted_board = $actions->create( $board_id, $board_intent, $actor );
	pandatask_note_actions_assert( ! is_wp_error( $accepted_board ), 'Could not accept board action.' );
	$user = new WP_User( $actor );
	$user->set_role( 'subscriber' );
	$denied = $actions->create( $board_id, $board_intent, $actor );
	pandatask_note_actions_assert( is_wp_error( $denied ) && 403 === $denied->get_error_data()['status'], 'Replay bypassed revoked source permission.' );
	$user->set_role( 'author' );

	$project = ( new ProjectRepository() )->create( array( 'board_name' => 'user_' . $actor, 'name' => 'Other board project', 'description' => '', 'deadline' => null ) );
	pandatask_note_actions_assert( is_int( $project ) && $project > 0, 'Could not create cross-board project fixture.' );
	$before_cross = pandatask_note_actions_counts();
	$cross = $actions->create( $note_id, array_merge( $intent, array( 'expected_version' => 2, 'capture_id' => 'action-cross-' . $suffix, 'project_id' => $project ) ), $actor );
	pandatask_note_actions_assert( is_wp_error( $cross ) && 'pandatask_note_invalid' === $cross->get_error_code() && 400 === $cross->get_error_data()['status'] && pandatask_note_actions_counts() === $before_cross, 'Cross-board project was accepted or mutated rows.' );

	$explicit = $actions->create( $note_id, array_merge( $intent, array( 'expected_version' => 2, 'capture_id' => 'action-explicit-' . $suffix, 'description' => '<p>Deliberately supplied shared text</p><script>alert(1)</script>' ) ), $actor );
	pandatask_note_actions_assert( ! is_wp_error( $explicit ), 'Could not create explicit task description.' );
	$explicit_task = pandatask_note_actions_task( $explicit['task']['id'] );
	pandatask_note_actions_assert( str_contains( $explicit_task['description'], '<p>Deliberately supplied shared text</p>' ) && ! str_contains( $explicit_task['description'], '<script>' ) && ! str_contains( $explicit_task['description'], 'PRIVATE NOTE BODY SENTINEL' ), 'Explicit task description did not use canonical sanitization.' );
	$trashed = $writer->set_trashed( $note_id, true, array( 'expected_version' => 3 ), $actor );
	pandatask_note_actions_assert( ! is_wp_error( $trashed ), 'Could not trash accepted source.' );
	$after_trash = pandatask_note_actions_counts();
	$trash_replay = $actions->create( $note_id, $intent, $actor );
	pandatask_note_actions_assert( ! is_wp_error( $trash_replay ) && $trash_replay['replayed'] && pandatask_note_actions_counts() === $after_trash, 'Accepted receipt could not recover after source trash/version change.' );
	pandatask_note_actions_assert( NoteActionSchema::verify_schema(), 'Receipt schema verification failed after acceptance.' );
	echo "PASS note actions WordPress database acceptance: lost response, CAS rollback, revoked permission, explicit content and destination project\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL note action database acceptance: ' . $error->getMessage() . "\n" );
	exit( 1 );
}

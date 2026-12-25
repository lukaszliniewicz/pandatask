<?php
/** Disposable WordPress/MySQL project hierarchy acceptance. */
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Setup\DatabaseLifecycle;

function ph_assert( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
}
function ph_request( $method, $path, $body = array(), $status = 200, $code = null ) {
    $request = new WP_REST_Request( $method, $path );
    if ( in_array( $method, array( 'POST', 'PATCH', 'PUT' ), true ) ) {
        $request->set_header( 'Content-Type', 'application/json' );
        $request->set_body( wp_json_encode( $body ) );
    }
    $response = rest_do_request( $request );
    ph_assert( ! is_wp_error( $response ), $method . ' ' . $path . ': unexpected raw WP_Error' );
    $data = $response->get_data();
    ph_assert( $status === $response->get_status(), $method . ' ' . $path . ': expected ' . $status . ', got ' . $response->get_status() . ' ' . wp_json_encode( $data ) );
    if ( null !== $code ) {
        ph_assert( $code === ( $data['code'] ?? null ), $method . ' ' . $path . ': expected code ' . $code . ', got ' . wp_json_encode( $data ) );
    }
    return $data;
}
function ph_create( $path, $body ) {
    $data = ph_request( 'POST', $path, $body, 201 );
    return (int) $data['project']->id;
}
function ph_parent( $id ) {
    $data = ph_request( 'GET', '/pandatask/v1/projects/' . $id );
    return $data['project']->parent_project_id;
}
function ph_assert_options( $path, $method ) {
    $data = ph_request( 'OPTIONS', $path );
    foreach ( $data['endpoints'] ?? array() as $endpoint ) {
        if ( ! in_array( $method, $endpoint['methods'] ?? array(), true ) ) {
            continue;
        }
        $schema = $endpoint['args']['parent_project_id'] ?? null;
        ph_assert( is_array( $schema ), $path . ' ' . $method . ': parent_project_id is absent from OPTIONS.' );
        ph_assert( array( 'integer', 'null' ) === ( $schema['type'] ?? null ) && 1 === ( $schema['minimum'] ?? null ), $path . ' ' . $method . ': parent_project_id schema differs.' );
        return;
    }
    ph_assert( false, $path . ': ' . $method . ' is absent from OPTIONS.' );
}

global $wpdb;
ph_assert(
    '1' === getenv( 'PANDATASK_SYNTHETIC_HIERARCHY_TEST' ) && 'pandatask_test' === DB_NAME,
    'Refusing non-disposable database.'
);
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
$admin = get_user_by( 'login', 'pandatask_test_admin' );
$other = get_user_by( 'login', 'pandatask_test_subscriber' );
ph_assert( $admin && $other, 'Synthetic users missing.' );
$board = 'user_' . (int) $admin->ID;
$other_board = 'user_' . (int) $other->ID;
$path = '/pandatask/v1/boards/' . $board . '/projects';
$other_path = '/pandatask/v1/boards/' . $other_board . '/projects';
$prefix = DatabaseContext::getDbPrefix();
$projects = $prefix . 'projects';
$tasks = $prefix . 'tasks';
$references = $prefix . 'project_task_references';
$assignments = $prefix . 'project_assignments';

ph_assert( DatabaseLifecycle::verifySchema(), 'Activated schema invalid.' );
ph_assert( '1.0.35' === get_option( 'pandat69_db_version' ), 'Activation version mismatch.' );

// Simulate the old project table within this disposable database, then upgrade it.
ph_assert( 1 === $wpdb->insert( $projects, array( 'board_name' => $board, 'name' => 'Legacy root' ), array( '%s', '%s' ) ), 'Legacy row fixture insert failed.' );
$legacy_id = (int) $wpdb->insert_id;
ph_assert( false !== $wpdb->query( "ALTER TABLE {$projects} DROP INDEX parent_project_id, DROP COLUMN parent_project_id" ), 'Could not prepare migration fixture.' );
update_option( 'pandat69_db_version', '1.0.26' );
DatabaseLifecycle::updateDbCheck();
ph_assert( DatabaseLifecycle::verifySchema(), 'Migration did not restore hierarchy schema.' );
ph_assert( '1.0.35' === get_option( 'pandat69_db_version' ), 'Migration version mismatch.' );
ph_assert( null === $wpdb->get_var( $wpdb->prepare( "SELECT parent_project_id FROM {$projects} WHERE id = %d", $legacy_id ) ), 'Legacy project was not preserved as a root.' );
DatabaseLifecycle::updateDbCheck();
ph_assert( DatabaseLifecycle::verifySchema() && '1.0.35' === get_option( 'pandat69_db_version' ), 'Repeated version check changed schema state.' );

wp_set_current_user( (int) $admin->ID );
ph_assert_options( $path, 'POST' );
$root = ph_create( $path, array( 'name' => 'Root' ) );
ph_assert_options( '/pandatask/v1/projects/' . $root, 'PATCH' );
$child = ph_create( $path, array( 'name' => 'Child', 'parent_project_id' => (string) $root ) );
$grandchild = ph_create( $path, array( 'name' => 'Grandchild', 'parent_project_id' => $child ) );
$other_root = ph_create( $path, array( 'name' => 'Other root', 'parent_project_id' => null ) );
ph_assert( null === ph_parent( $root ) && $root === ph_parent( $child ) && $child === ph_parent( $grandchild ), 'Three-level hierarchy projection failed.' );
$listing = ph_request( 'GET', $path );
$listed = array();
foreach ( $listing['projects'] as $project ) {
    $listed[ (int) $project->id ] = $project->parent_project_id;
}
ph_assert( isset( $listed[ $child ] ) && $root === $listed[ $child ] && null === $listed[ $root ], 'List parent IDs are not normalized.' );

ph_request( 'PATCH', '/pandatask/v1/projects/' . $grandchild, array( 'name' => 'Renamed grandchild' ) );
ph_assert( $child === ph_parent( $grandchild ), 'Omitted update changed parent.' );
ph_request( 'PATCH', '/pandatask/v1/projects/' . $grandchild, array( 'parent_project_id' => $other_root ) );
ph_assert( $other_root === ph_parent( $grandchild ), 'Reparent failed.' );
ph_request( 'PATCH', '/pandatask/v1/projects/' . $grandchild, array( 'parent_project_id' => null ) );
ph_assert( null === ph_parent( $grandchild ), 'Explicit null did not clear parent.' );
ph_request( 'PATCH', '/pandatask/v1/projects/' . $grandchild, array( 'parent_project_id' => $child ) );

foreach ( array( 0, -1, 1.5, true, false, '0', '-2', '1.5', 'abc', array( 1 ) ) as $invalid ) {
    ph_request( 'POST', $path, array( 'name' => 'Invalid', 'parent_project_id' => $invalid ), 400, 'rest_invalid_param' );
    ph_request( 'PATCH', '/pandatask/v1/projects/' . $grandchild, array( 'parent_project_id' => $invalid ), 400, 'rest_invalid_param' );
}
ph_request( 'POST', $path, array( 'name' => 'Missing', 'parent_project_id' => 999999999 ), 422, 'invalid_parent_project' );
ph_request( 'PATCH', '/pandatask/v1/projects/' . $grandchild, array( 'parent_project_id' => $grandchild ), 422, 'project_hierarchy_cycle' );
ph_request( 'PATCH', '/pandatask/v1/projects/' . $root, array( 'parent_project_id' => $grandchild ), 422, 'project_hierarchy_cycle' );
ph_assert( $child === ph_parent( $grandchild ) && null === ph_parent( $root ), 'Cycle rejection mutated hierarchy.' );

wp_set_current_user( (int) $other->ID );
$foreign = ph_create( $other_path, array( 'name' => 'Other board root' ) );
wp_set_current_user( (int) $admin->ID );
ph_request( 'POST', $path, array( 'name' => 'Cross-board', 'parent_project_id' => $foreign ), 422, 'invalid_parent_project' );
ph_request( 'PATCH', '/pandatask/v1/projects/' . $child, array( 'parent_project_id' => $foreign ), 422, 'invalid_parent_project' );
wp_set_current_user( (int) $other->ID );
ph_request( 'PATCH', '/pandatask/v1/projects/' . $grandchild, array( 'parent_project_id' => $foreign ), 403 );
wp_set_current_user( (int) $admin->ID );
ph_assert( $child === ph_parent( $grandchild ), 'Non-owner private-board update changed hierarchy.' );

// Project collection summaries must retain saved checklist counts through SQL and caching.
$projection_board = 'project_projection_fixture';
$projection_repository = new \Pandatask\Infrastructure\Persistence\ProjectRepository();
$projection_service = new \Pandatask\Application\Project\ProjectService();
ph_assert( 1 === $wpdb->insert( $projects, array( 'board_name' => $projection_board, 'name' => 'Checklist projection' ) ), 'Projection project fixture insert failed.' );
$projection_id = (int) $wpdb->insert_id;
$projection_json = wp_json_encode( array(
    array( 'id' => 'checked', 'text' => 'Completed item', 'checked' => true ),
    array( 'id' => 'pending', 'text' => 'Pending item', 'checked' => false ),
) );
foreach ( array( 'visible', 'done', 'archived' ) as $case ) {
    ph_assert( 1 === $wpdb->insert( $tasks, array(
        'board_name' => $projection_board, 'name' => $case, 'project_id' => $projection_id,
        'status' => 'done' === $case ? 'done' : 'pending', 'archived' => 'archived' === $case ? 1 : 0,
        'creator_id' => (int) $admin->ID, 'checklist_json' => $projection_json, 'checklist_version' => 3,
    ) ), 'Projection task fixture insert failed.' );
}
$raw_projection = $projection_repository->findForBoard( $projection_board );
ph_assert( 1 === count( $raw_projection[0]->tasks ) && $projection_json === $raw_projection[0]->tasks[0]->checklist_json, 'SQL collection must preserve checklist storage and exclude done/archived tasks.' );
$projection_version = DatabaseContext::getBoardCacheVersion( $projection_board, 'projects' );
set_transient( 'pandat69_projects_' . $projection_board . '_' . $projection_version, array(
    (object) array( 'id' => $projection_id, 'board_name' => $projection_board, 'name' => 'Legacy incomplete cache', 'tasks' => array() ),
), HOUR_IN_SECONDS );
$projection = $projection_service->getProjects( $projection_board );
ph_assert( 'Checklist projection' === $projection[0]->name && 1 === count( $projection[0]->tasks ), 'Old cached project rows must not mask the corrected storage projection.' );
$summary = $projection[0]->tasks[0];
ph_assert( 2 === $summary->checklist_total && 1 === $summary->checklist_checked && ! property_exists( $summary, 'checklist_json' ) && ! property_exists( $summary, 'checklist' ), 'Project summaries must expose only checklist counts.' );
$raw_cache = get_transient( 'pandat69_projects_v3_' . $projection_board . '_' . $projection_version );
ph_assert( $projection_json === $raw_cache[0]->tasks[0]->checklist_json && ! property_exists( $raw_cache[0]->tasks[0], 'checklist_total' ), 'Canonical cache must retain raw storage without response decoration.' );
$cached_projection = $projection_service->getProjects( $projection_board );
ph_assert( 2 === $cached_projection[0]->tasks[0]->checklist_total && 1 === $cached_projection[0]->tasks[0]->checklist_checked, 'Cached project reads must retain checklist counts.' );
$workspace_projection = $projection_repository->findForUserWorkspace( (int) $admin->ID, array( $projection_board ) );
$other_workspace_projection = $projection_repository->findForUserWorkspace( (int) $other->ID, array( $projection_board ) );
ph_assert( 1 === count( $workspace_projection[0]->tasks ) && $projection_json === $workspace_projection[0]->tasks[0]->checklist_json && array() === $other_workspace_projection[0]->tasks, 'Workspace SQL must preserve creator-visible storage and exclude unrelated tasks.' );
echo "PASS project checklist projection, cache schema and workspace SQL filtering\n";

// Parent deletion must leave its tasks and references untouched.
ph_assert( 1 === $wpdb->insert( $tasks, array( 'board_name' => $board, 'name' => 'Linked task', 'project_id' => $root, 'checklist_json' => $projection_json ), array( '%s', '%s', '%d', '%s' ) ), 'Task fixture insert failed.' );
$task_id = (int) $wpdb->insert_id;
$rest_listing = ph_request( 'GET', $path );
$rest_summary = null;
foreach ( $rest_listing['projects'] as $listed_project ) {
    if ( $root === (int) $listed_project->id ) {
        $rest_summary = $listed_project->tasks[0] ?? null;
        break;
    }
}
ph_assert( $rest_summary && $task_id === $rest_summary->id && 2 === $rest_summary->checklist_total && 1 === $rest_summary->checklist_checked, 'Private workspace REST list must expose stored checklist counts.' );
ph_assert( ! property_exists( $rest_summary, 'checklist_json' ) && ! property_exists( $rest_summary, 'checklist' ), 'REST project summaries must omit raw storage and item text.' );
echo "PASS private workspace REST checklist counts and storage redaction\n";
ph_assert( 1 === $wpdb->insert( $references, array( 'project_id' => $root, 'task_id' => $task_id, 'relation_type' => 'related', 'created_by' => (int) $admin->ID ), array( '%d', '%d', '%s', '%d' ) ), 'Reference fixture insert failed.' );
// Exercise the default service/PSR-4 reader through WordPress REST.
$root_workspace = ph_request( 'GET', '/pandatask/v1/projects/' . $root . '/workspace' );
ph_assert( 1 === $root_workspace['counts']['native'] && $task_id === $root_workspace['tasks'][0]['task_id'], 'Default workspace reader must preserve native tasks.' );
ph_assert( 1 === $wpdb->insert( $tasks, array( 'board_name' => $other_board, 'name' => 'Subscriber native task', 'project_id' => $foreign ), array( '%s', '%s', '%d' ) ), 'Subscriber task fixture insert failed.' );
ph_assert( 1 === $wpdb->insert( $references, array( 'project_id' => $foreign, 'task_id' => $task_id, 'relation_type' => 'included', 'created_by' => (int) $other->ID ), array( '%d', '%d', '%s', '%d' ) ), 'Restricted reference fixture insert failed.' );
wp_set_current_user( (int) $other->ID );
$private_workspace = ph_request( 'GET', '/pandatask/v1/projects/' . $foreign . '/workspace' );
ph_assert( 1 === $private_workspace['counts']['native'] && 1 === $private_workspace['counts']['restricted'], 'Subscriber workspace must retain a restricted placeholder.' );
$restricted_nodes = array_values( array_filter( $private_workspace['tasks'], static fn( $node ) => $node['restricted'] ) );
ph_assert( 1 === count( $restricted_nodes ) && null === $restricted_nodes[0]['task_id'] && ! array_key_exists( 'board_name', $restricted_nodes[0] ) && ! array_key_exists( 'project_id', $restricted_nodes[0] ) && ! array_key_exists( 'frontend_url', $restricted_nodes[0] ) && ! array_key_exists( 'status_definition', $restricted_nodes[0] ), 'Restricted workspace node disclosed private identifiers.' );
ph_assert( null === $private_workspace['references'][0]['task_id'] && true === $private_workspace['references'][0]['restricted'], 'Restricted reference disclosed its task ID.' );
ph_assert( false === strpos( wp_json_encode( $private_workspace ), 'Linked task' ), 'Restricted workspace disclosed private task text.' );
ph_request( 'GET', '/pandatask/v1/projects/' . $root . '/workspace', array(), 403 );
wp_set_current_user( (int) $admin->ID );
echo "PASS default workspace reader autoload, REST authorization and restricted metadata\n";

ph_request( 'DELETE', '/pandatask/v1/projects/' . $root, array(), 409, 'project_has_children' );
ph_assert( (int) $wpdb->get_var( $wpdb->prepare( "SELECT project_id FROM {$tasks} WHERE id = %d", $task_id ) ) === $root, 'Blocked parent delete changed task.' );
ph_assert( 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$references} WHERE project_id = %d", $root ) ), 'Blocked parent delete changed reference.' );

ph_request( 'DELETE', '/pandatask/v1/projects/' . $grandchild );
ph_request( 'DELETE', '/pandatask/v1/projects/' . $child );
ph_request( 'DELETE', '/pandatask/v1/projects/' . $root );
ph_assert( null === $wpdb->get_var( $wpdb->prepare( "SELECT project_id FROM {$tasks} WHERE id = %d", $task_id ) ), 'Leaf delete did not clear direct task.' );
ph_assert( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$references} WHERE project_id = %d", $root ) ), 'Leaf delete did not remove references.' );

// A second connection holds the same named lock. REST must return 409 without a write.
$lock_name = 'pandatask_project_hierarchy_' . substr( md5( DB_NAME . ':' . $prefix ), 0, 32 );
$second = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
ph_assert( 1 === (int) $second->get_var( $second->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) ), 'Could not hold hierarchy lock.' );
ph_request( 'POST', $path, array( 'name' => 'Locked create' ), 409, 'project_hierarchy_locked' );
ph_assert( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$projects} WHERE name = %s", 'Locked create' ) ), 'Lock failure wrote a project.' );
ph_assert( 1 === (int) $second->get_var( $second->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ), 'Could not release competing lock.' );

// Force an assignment write failure after the project insert; rollback must remove it.
$trigger = $prefix . 'hierarchy_test_fail_assignment';
ph_assert( false !== $wpdb->query( "CREATE TRIGGER {$trigger} BEFORE INSERT ON {$assignments} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced hierarchy test failure'" ), 'Could not install rollback trigger.' );
ph_request( 'POST', $path, array( 'name' => 'Rolled back', 'assigned_persons' => array( (int) $admin->ID ) ), 500, 'rest_error' );
ph_assert( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$projects} WHERE name = %s", 'Rolled back' ) ), 'Failed write was not rolled back.' );
ph_assert( false !== $wpdb->query( "DROP TRIGGER {$trigger}" ), 'Could not drop rollback trigger.' );
ph_assert( 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $lock_name ) ), 'Hierarchy lock leaked.' );

// Normalized empty scopes and malformed legacy boards must never emit IN ().
$sql_scope_queries = array();
$sql_scope_filter = static function ( $query ) use ( &$sql_scope_queries ) {
    $sql_scope_queries[] = $query;
    return $query;
};
add_filter( 'query', $sql_scope_filter );
$time_repository = new \Pandatask\Infrastructure\Persistence\TaskTimeRepository();
ph_assert( 0 === $time_repository->countUnresolvedForOccurrence( 42, array( 0, '0', null ) ) && array() === $sql_scope_queries, 'Empty normalized user scope must avoid database reads.' );
ph_assert( 1 === $wpdb->insert( $tasks, array( 'board_name' => '', 'name' => 'Malformed legacy child', 'parent_task_id' => 999999, 'creator_id' => (int) $admin->ID ), array( '%s', '%s', '%d', '%d' ) ), 'Malformed legacy task fixture insert failed.' );
$malformed_task_id = (int) $wpdb->insert_id;
set_transient( DatabaseContext::getTaskCacheKey( $malformed_task_id ), 'stale fixture', 60 );
$sql_scope_queries = array();
ph_assert( DatabaseLifecycle::repairProjectInheritance(), 'Repair must handle an empty stored board name.' );
remove_filter( 'query', $sql_scope_filter );
foreach ( $sql_scope_queries as $query ) {
    ph_assert( ! preg_match( '/IN\s*\(\s*\)/i', $query ), 'Repair emitted an invalid empty IN list.' );
}
ph_assert( null === $wpdb->get_var( $wpdb->prepare( "SELECT parent_task_id FROM {$tasks} WHERE id = %d", $malformed_task_id ) ), 'Repair did not detach the malformed orphan.' );
ph_assert( false === get_transient( DatabaseContext::getTaskCacheKey( $malformed_task_id ) ), 'Repair did not invalidate the malformed task cache.' );
echo "PASS normalized empty SQL scopes and malformed-board repair/cache invalidation\n";

// Zero estimates differ from unknown estimates, including during legacy backfill.
$occurrences = $prefix . 'task_work_occurrences';
ph_assert( 1 === $wpdb->insert( $tasks, array( 'board_name' => $board, 'name' => 'Zero legacy estimate', 'creator_id' => (int) $admin->ID, 'estimated_effort_seconds' => 0 ) ), 'Zero estimate fixture insert failed.' );
$estimate_id = (int) $wpdb->insert_id;
ph_assert( DatabaseLifecycle::repairData(), 'Legacy occurrence repair failed.' );
ph_assert( '0' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT estimated_effort_seconds FROM {$occurrences} WHERE task_id = %d", $estimate_id ) ), 'Backfill discarded a stored zero estimate.' );
wp_set_current_user( (int) $admin->ID );
$unknown_created = ph_request( 'POST', '/pandatask/v1/boards/' . $board . '/tasks', array( 'name' => 'Unknown estimate', 'estimated_effort_seconds' => null ), 201 );
ph_assert( null === $unknown_created['task']->estimated_effort_seconds, 'REST creation did not retain an unknown estimate.' );
ph_request( 'PATCH', '/pandatask/v1/tasks/' . $estimate_id, array( 'estimated_effort_seconds' => -1 ), 400, 'rest_invalid_param' );
ph_request( 'PATCH', '/pandatask/v1/tasks/' . $estimate_id, array( 'estimated_effort_seconds' => 1.5 ), 400, 'rest_invalid_param' );
foreach ( array( 5400, 0, null ) as $estimate ) {
    ph_request( 'PATCH', '/pandatask/v1/tasks/' . $estimate_id, array( 'estimated_effort_seconds' => $estimate ) );
    $stored_estimate = $wpdb->get_var( $wpdb->prepare( "SELECT estimated_effort_seconds FROM {$tasks} WHERE id = %d", $estimate_id ) );
    $snapshot_estimate = $wpdb->get_var( $wpdb->prepare( "SELECT estimated_effort_seconds FROM {$occurrences} WHERE task_id = %d", $estimate_id ) );
    ph_assert( null === $estimate ? null === $stored_estimate : (string) $estimate === (string) $stored_estimate, 'REST update discarded an estimate or failed to clear it.' );
    ph_assert( null === $estimate ? null === $snapshot_estimate : (string) $estimate === (string) $snapshot_estimate, 'Open occurrence snapshot lost the updated estimate.' );
}
echo "PASS zero-estimate REST persistence, snapshot refresh and legacy backfill\n";

// Exercise protected storage with real WordPress attachment metadata and options.
define( 'PANDATASK_PROTECTED_MEDIA_DIR', sys_get_temp_dir() . '/pandatask-private-' . bin2hex( random_bytes( 8 ) ) );
$upload = wp_upload_bits( 'protected-fixture.txt', null, 'Private fixture bytes' );
ph_assert( empty( $upload['error'] ), 'Attachment fixture upload failed.' );
$attachment_id = wp_insert_attachment( array( 'post_title' => 'Protected fixture', 'post_mime_type' => 'text/plain', 'post_status' => 'inherit' ), $upload['file'], 0, true );
ph_assert( ! is_wp_error( $attachment_id ), 'Attachment metadata fixture failed.' );
update_attached_file( $attachment_id, $upload['file'] );
$media_task_id = 0;
try {
    ph_assert( 1 === $wpdb->insert( $tasks, array( 'board_name' => $board, 'name' => 'Protected attachment fixture', 'creator_id' => (int) $admin->ID, 'attachment_type' => 'file', 'attachment_post_id' => $attachment_id, 'attachment_filename' => 'protected-fixture.txt' ) ), 'Attachment task fixture insert failed.' );
    $media_task_id = (int) $wpdb->insert_id;
    $protected = \Pandatask\Infrastructure\Media\ProtectedAttachmentService::syncTask( $media_task_id );
    ph_assert( ! is_wp_error( $protected ) && true === $protected['protected'], 'WordPress storage sync failed.' );
    $registry = get_option( \Pandatask\Infrastructure\Media\ProtectedAttachmentService::OPTION_PREFIX . $media_task_id );
    $protected_path = PANDATASK_PROTECTED_MEDIA_DIR . '/' . $registry['key'];
    clearstatcache();
    ph_assert( 0750 === ( fileperms( PANDATASK_PROTECTED_MEDIA_DIR ) & 0777 ) && 0750 === ( fileperms( dirname( $protected_path ) ) & 0777 ) && 0640 === ( fileperms( $protected_path ) & 0777 ), 'WordPress storage persisted unsafe access modes.' );
    ph_assert( 'Private fixture bytes' === file_get_contents( $protected_path ) && is_file( $upload['file'] ), 'Protected copy differs or public original was removed.' );
    \Pandatask\Infrastructure\Media\ProtectedAttachmentService::deleteTaskFiles( $media_task_id );
    ph_assert( ! is_file( $protected_path ) && false === get_option( \Pandatask\Infrastructure\Media\ProtectedAttachmentService::OPTION_PREFIX . $media_task_id ) && is_file( $upload['file'] ), 'Protected cleanup removed the original or retained registry data.' );
} finally {
    if ( $media_task_id ) {
        \Pandatask\Infrastructure\Media\ProtectedAttachmentService::deleteTaskFiles( $media_task_id );
    }
    wp_delete_attachment( $attachment_id, true );
    if ( is_dir( PANDATASK_PROTECTED_MEDIA_DIR ) ) {
        rmdir( PANDATASK_PROTECTED_MEDIA_DIR );
    }
}
echo "PASS WordPress protected attachment modes, registry and original retention\n";

// Verify the two narrow analyzer contracts against real WordPress runtime behavior.
$attribute_originals = array();
$attribute_filter = static function ( $escaped, $original ) use ( &$attribute_originals ) {
    $attribute_originals[] = $original;
    return $escaped;
};
add_filter( 'attribute_escape', $attribute_filter, 10, 2 );
try {
    ph_assert( '42' === esc_attr( 42 ) && '0' === esc_attr( 0 ), 'Integer attribute escaping changed.' );
    ph_assert( '&quot;&lt;&gt;&amp;' === esc_attr( '"<>&' ), 'Text attribute escaping changed.' );
    ph_assert( array( 42, 0, '"<>&' ) === $attribute_originals, 'Attribute escaping lost the original filter input types.' );
} finally {
    remove_filter( 'attribute_escape', $attribute_filter );
}
require_once ABSPATH . 'wp-admin/includes/template.php';
$settings_page = 'pandatask-analyzer-contract';
add_settings_section( 'empty', '', null, $settings_page );
add_settings_section( 'callable', '', static function ( $section ) {
    ph_assert( 'callable' === $section['id'], 'Settings callback lost the section context.' );
    echo 'callback content';
}, $settings_page );
ob_start();
try {
    do_settings_sections( $settings_page );
    ph_assert( 'callback content' === ob_get_contents(), 'Null settings callbacks must be skipped and valid callbacks invoked.' );
} finally {
    ob_end_clean();
    unset( $GLOBALS['wp_settings_sections'][ $settings_page ] );
}
echo "PASS WordPress integer escaping/filter inputs and null settings callbacks (core " . get_bloginfo( 'version' ) . ")\n";

echo "PROJECT HIERARCHY INTEGRATION PASS\n";

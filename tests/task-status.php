<?php

/** Focused board status registry contract checks. Run with: php tests/task-status.php */

$GLOBALS['task_status_translations'] = array();
if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = null ) { unset( $domain ); return $GLOBALS['task_status_translations'][ $text ] ?? $text; }
}
if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private $code;
        private $message;
        private $data;
        public function __construct( $code, $message, $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message; }
        public function get_error_data() { return $this->data; }
    }
}
if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $value ) { return $value instanceof WP_Error; }
}
if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ); }
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
}
if ( ! function_exists( 'rest_sanitize_boolean' ) ) {
    function rest_sanitize_boolean( $value ) { return filter_var( $value, FILTER_VALIDATE_BOOLEAN ); }
}

require_once dirname( __DIR__ ) . '/src/Application/Task/TaskStatusService.php';

final class TaskStatusTestRepository {
    public $rows = array();
    public $race_label = null;
    public $task_counts = array();
    public $transaction_begins = 0;
    public $transaction_commits = 0;
    public $transaction_rollbacks = 0;

    public function findForBoard( $board_name ) {
        return array_values( array_filter( $this->rows, static function ( $row ) use ( $board_name ) {
            return $row->board_name === $board_name;
        } ) );
    }

    public function find( $board_name, $status_key ) {
        foreach ( $this->rows as $row ) {
            if ( $row->board_name === $board_name && $row->status_key === $status_key ) {
                return $row;
            }
        }
        return null;
    }

    public function insert( $board_name, $status_key, $label, $color, $is_active = 1, $version = 1, $sort_order = 0 ) {
        if ( $this->find( $board_name, $status_key ) ) {
            return false;
        }
        $this->rows[] = (object) array(
            'board_name' => $board_name,
            'status_key' => $status_key,
            'label'      => $label,
            'color'      => $color,
            'is_active'  => $is_active,
            'sort_order' => $sort_order,
            'version'    => $version,
        );
        return true;
    }

    public function delete( $board_name, $status_key ) {
        foreach ( $this->rows as $index => $row ) {
            if ( $row->board_name === $board_name && $row->status_key === $status_key ) {
                unset( $this->rows[ $index ] );
                return true;
            }
        }
        return false;
    }

    public function taskCountsForBoard( $board_name ) {
        unset( $board_name );
        return $this->task_counts;
    }

    public function begin_transaction() {
        $this->transaction_begins++;
        return true;
    }

    public function commit_transaction() {
        $this->transaction_commits++;
        return true;
    }

    public function rollback_transaction() {
        $this->transaction_rollbacks++;
        return true;
    }

    public function update( $board_name, $status_key, array $data, $expected_version ) {
        $row = $this->find( $board_name, $status_key );
        if ( ! $row || (int) $row->version !== (int) $expected_version ) {
            return 0;
        }
        if ( null !== $this->race_label ) {
            foreach ( $this->rows as $other ) {
                if ( $other->status_key !== $status_key && $other->board_name === $board_name ) {
                    $other->label = $this->race_label;
                    $this->race_label = null;
                    return false;
                }
            }
        }
        foreach ( $data as $field => $value ) {
            $row->{$field} = $value;
        }
        $row->version = (int) $expected_version + 1;
        return 1;
    }
}

$failures = array();
$assert = static function ( $condition, $message ) use ( &$failures ) {
    if ( ! $condition ) {
        $failures[] = $message;
    }
};

$repository = new TaskStatusTestRepository();
$service = new Pandatask\Application\Task\TaskStatusService( $repository );
$defaults = $service->getStatuses( 'group_demo' );
$assert( 5 === count( $defaults ), 'Every board must expose five logical defaults.' );
$assert( 0 === $defaults[0]['version'], 'An unoverridden default must begin at version zero.' );
$assert( '#b7791f' === $defaults[0]['color'], 'Pending must use the canonical default color.' );
$assert( 'In progress' === $defaults[1]['label'], 'Default in-progress label uses sentence case.' );

$custom = $service->createStatus( 'group_demo', array( 'label' => 'QA Ready', 'color' => '#ABCDEF' ) );
$assert( 'qa-ready' === ( $custom['key'] ?? '' ), 'Custom labels must generate a slug key.' );
$assert( 1 === ( $custom['version'] ?? 0 ), 'New custom statuses must begin at version one.' );
$assert( is_wp_error( $service->createStatus( 'group_demo', array( 'label' => 'qa ready', 'color' => '#abcdef' ) ) ), 'Duplicate labels must be rejected.' );
$assert( is_wp_error( $service->createStatus( 'group_demo', array( 'label' => 'Invalid color', 'color' => 'red' ) ) ), 'Colors must be strict hexadecimal values.' );

$pending = $service->updateStatus( 'group_demo', 'pending', array( 'expected_version' => 0, 'label' => 'Queued' ) );
$assert( 1 === ( $pending['version'] ?? 0 ) && 'Queued' === ( $pending['label'] ?? '' ), 'Updating a default must materialize a version-one override.' );
$repository->find( 'group_demo', 'pending' )->is_active = 0;
$assert( true === $service->isAllowed( 'group_demo', 'pending' ), 'Canonical pending must remain active even if an old row is corrupted.' );
$assert( is_wp_error( $service->updateStatus( 'group_demo', 'pending', array( 'expected_version' => 0, 'label' => 'Stale' ) ) ), 'Stale status updates must conflict.' );
$blocked = $service->updateStatus( 'group_demo', 'blocked', array( 'expected_version' => 0, 'is_active' => false ) );
$assert( false === ( $blocked['is_active'] ?? true ), 'Noncanonical defaults may be archived.' );
$assert( is_wp_error( $service->updateStatus( 'group_demo', 'done', array( 'expected_version' => 0, 'is_active' => false ) ) ), 'Done must remain active.' );

$repository->race_label = 'Concurrent label';
$race = $service->updateStatus( 'group_demo', 'qa-ready', array( 'expected_version' => 1, 'label' => 'Concurrent label' ) );
$assert( is_wp_error( $race ) && 409 === $race->get_error_data()['status'], 'A database label collision after preflight must return 409.' );
$assert( 'QA Ready' === $service->getDefinition( 'group_demo', 'qa-ready' )['label'], 'A rejected concurrent rename must preserve the previous label.' );

// Reorder is stored and returned in the new order, with Done fixed last
// even when the request puts it elsewhere.
$reordered = $service->reorderStatuses( 'group_demo', array( 'blocked', 'pending', 'qa-ready', 'done', 'in-progress', 'deferred' ) );
$assert( ! is_wp_error( $reordered ), 'Reordering every status must succeed.' );
$assert(
    array( 'blocked', 'pending', 'qa-ready', 'in-progress', 'deferred', 'done' ) === ( is_array( $reordered ) ? array_column( $reordered, 'key' ) : array() ),
    'Reordered statuses must be returned in the new order with Done last.'
);
$assert(
    array( 'blocked', 'pending', 'qa-ready', 'in-progress', 'deferred', 'done' ) === array_column( $service->getStatuses( 'group_demo' ), 'key' ),
    'Reordering must persist for later reads.'
);

// Localized defaults are display text only: cached rows and status changes
// keep the canonical source labels so another locale still translates them.
$GLOBALS['task_status_translations'] = array(
    'Pending'     => 'Ausstehend',
    'In progress' => 'In Bearbeitung',
    'Blocked'     => 'Blockiert',
    'Deferred'    => 'Zurueckgestellt',
    'Done'        => 'Erledigt',
);
$locale_repository = new TaskStatusTestRepository();
$locale_service = new Pandatask\Application\Task\TaskStatusService( $locale_repository );
$locale_defaults = $locale_service->getStatuses( 'group_locale' );
$assert( 'In Bearbeitung' === $locale_defaults[1]['label'], 'Default status labels translate at display time.' );
$locale_reordered = $locale_service->reorderStatuses( 'group_locale', array( 'pending', 'in-progress', 'blocked', 'deferred', 'done' ) );
$assert( ! is_wp_error( $locale_reordered ), 'A localized reorder must succeed.' );
$stored_in_progress = $locale_repository->find( 'group_locale', 'in-progress' );
$assert( $stored_in_progress && 'In progress' === $stored_in_progress->label, 'Reordering stores the canonical default label, not its translation.' );
$locale_updated = $locale_service->updateStatus( 'group_locale', 'pending', array( 'expected_version' => 1, 'label' => 'Ausstehend' ) );
$stored_pending = $locale_repository->find( 'group_locale', 'pending' );
$assert( ! is_wp_error( $locale_updated ) && 'Ausstehend' === $locale_updated['label'] && 'Pending' === $stored_pending->label, 'Saving a translated default status label keeps the canonical stored value.' );
$GLOBALS['task_status_translations'] = array();
$assert( 'In progress' === $locale_service->getStatuses( 'group_locale' )[1]['label'], 'A stored default label translates back when the locale changes.' );
$GLOBALS['task_status_translations'] = array( 'In progress' => 'In Bearbeitung' );
$legacy_locale_repository = new TaskStatusTestRepository();
$legacy_locale_repository->insert( 'group_legacy_locale', 'in-progress', 'In Progress', '#123456', 1, 1, 20 );
$legacy_locale_service = new Pandatask\Application\Task\TaskStatusService( $legacy_locale_repository );
$assert( 'In Bearbeitung' === $legacy_locale_service->getStatuses( 'group_legacy_locale' )[1]['label'], 'A stored pre-sentence-case default translates at display time.' );
$GLOBALS['task_status_translations'] = array();
// Rows stored with sort_order 0 by a rollback-window version sit after
// the highest stored order, not mid-list at their old fallback; Done
// stays last and several zero rows keep repository order.
$rollback_repository = new TaskStatusTestRepository();
$rollback_service = new Pandatask\Application\Task\TaskStatusService( $rollback_repository );
foreach ( array( array( 'pending', 'Pending', 10 ), array( 'in-progress', 'In Progress', 20 ), array( 'blocked', 'Blocked', 30 ), array( 'deferred', 'Deferred', 100 ), array( 'qa-ready', 'QA Ready', 60 ), array( 'rollback-made', 'Rollback Made', 0 ), array( 'second-rollback', 'Second Rollback', 0 ), array( 'done', 'Done', 50 ) ) as $rollback_row ) {
    $rollback_repository->insert( 'group_rollback', $rollback_row[0], $rollback_row[1], '#123456', 1, 1, $rollback_row[2] );
}
$assert(
    array( 'pending', 'in-progress', 'blocked', 'qa-ready', 'deferred', 'rollback-made', 'second-rollback', 'done' ) === array_column( $rollback_service->getStatuses( 'group_rollback' ), 'key' ),
    'Zero-order statuses must follow the highest stored order with Done last.'
);

// With no positive stored order anywhere, zero rows keep legacy order.
$legacy_repository = new TaskStatusTestRepository();
$legacy_service = new Pandatask\Application\Task\TaskStatusService( $legacy_repository );
$legacy_repository->insert( 'group_legacy', 'legacy-custom', 'Legacy Custom', '#123456', 1, 1, 0 );
$assert(
    array( 'pending', 'in-progress', 'blocked', 'deferred', 'legacy-custom', 'done' ) === array_column( $legacy_service->getStatuses( 'group_legacy' ), 'key' ),
    'An all-zero board must keep the legacy status order.'
);

// A reorder runs in one transaction when the repository offers one: a
// mid-loop conflict rolls back instead of committing a partial order.
$tx_repository = new TaskStatusTestRepository();
$tx_service = new Pandatask\Application\Task\TaskStatusService( $tx_repository );
$tx_service->createStatus( 'group_tx', array( 'label' => 'Tx Review', 'color' => '#123456' ) );
$tx_order = array( 'pending', 'in-progress', 'blocked', 'deferred', 'tx-review', 'done' );
$assert( ! is_wp_error( $tx_service->reorderStatuses( 'group_tx', $tx_order ) ), 'A transactional reorder must succeed.' );
$assert( 1 === $tx_repository->transaction_begins && 1 === $tx_repository->transaction_commits && 0 === $tx_repository->transaction_rollbacks, 'A successful reorder must commit its transaction once.' );
$tx_repository->race_label = 'Concurrent label';
$tx_conflict = $tx_service->reorderStatuses( 'group_tx', $tx_order );
$assert( is_wp_error( $tx_conflict ) && 409 === $tx_conflict->get_error_data()['status'], 'A conflicting reorder must still return 409.' );
$assert( 1 === $tx_repository->transaction_rollbacks && 1 === $tx_repository->transaction_commits, 'A conflicting reorder must roll back without committing.' );

$assert(
    is_wp_error( $service->reorderStatuses( 'group_demo', array( 'pending', 'done' ) ) ),
    'A partial status order must be refused.'
);
$assert(
    is_wp_error( $service->reorderStatuses( 'group_demo', array( 'pending', 'pending', 'blocked', 'deferred', 'in-progress', 'done' ) ) ),
    'A status order with a duplicate and a missing status must be refused.'
);

// A custom status no task uses can be deleted; a used one is refused with
// 409, and built-in statuses cannot be deleted at all.
$repository->task_counts = array( 'qa-ready' => 2 );
$used_delete = $service->deleteStatus( 'group_demo', 'qa-ready' );
$assert( is_wp_error( $used_delete ) && 409 === $used_delete->get_error_data()['status'], 'Deleting a used status must return 409.' );
$assert( false !== strpos( $used_delete->get_error_message(), 'cannot be deleted' ), 'The used-status refusal must say plainly why.' );
$assert( null !== $service->getDefinition( 'group_demo', 'qa-ready' ), 'A refused deletion must keep the status.' );

$unused = $service->createStatus( 'group_demo', array( 'label' => 'Spare Review', 'color' => '#123456' ) );
$assert( 'spare-review' === ( $unused['key'] ?? '' ), 'A spare custom status must be created for the delete check.' );
$assert( true === $service->deleteStatus( 'group_demo', 'spare-review' ), 'Deleting an unused custom status must succeed.' );
$assert( null === $service->getDefinition( 'group_demo', 'spare-review' ), 'A deleted status must no longer be returned.' );
$assert( is_wp_error( $service->deleteStatus( 'group_demo', 'blocked' ) ), 'A built-in status must not be deletable.' );
$assert( is_wp_error( $service->deleteStatus( 'group_demo', 'no-such-status' ) ), 'Deleting a missing status must be refused.' );

// Task counts ride along on the endpoint shape only.
$with_counts = $service->getStatusesWithTaskCounts( 'group_demo' );
$qa_ready = array_filter( $with_counts, static function ( $status ) { return 'qa-ready' === $status['key']; } );
$assert( 2 === ( array_values( $qa_ready )[0]['task_count'] ?? null ), 'Status counts must report the tasks using each status.' );

$repository_source = file_get_contents( dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskRepository.php' );
$assert( 3 === substr_count( $repository_source, "t.status <> 'done' AND t.deadline IS NOT NULL AND t.deadline < %s" ), 'Missed-deadline queries must include every non-done status across board, user, and visible task reads.' );
$assert( false !== strpos( $repository_source, "t.status IN ('pending', 'in-progress')" ), 'The explicit legacy pending_in-progress filter must remain available.' );
$route_source = file_get_contents( dirname( __DIR__ ) . '/src/Http/Rest/V1/TaskRouteHandler.php' );
$assert( false !== strpos( $route_source, "\$params['status_filter'] ?? 'open'" ), 'Board task reads must default to the open status filter.' );
$lifecycle_source = file_get_contents( dirname( __DIR__ ) . '/src/Infrastructure/Setup/DatabaseLifecycle.php' );
$assert( false !== strpos( $lifecycle_source, "status NOT REGEXP '^[a-z0-9][a-z0-9-]{0,19}$'" ), 'Malformed legacy statuses must be reset during upgrade.' );
$assert( false !== strpos( $lifecycle_source, "status IN ('open', 'all', 'pending_in-progress', 'missed-deadline', 'missed_deadline')" ), 'Reserved filter tokens must be reset instead of becoming status definitions.' );
$assert( false !== strpos( $lifecycle_source, "WHERE status NOT IN ('pending', 'in-progress', 'blocked', 'deferred', 'done',\n                                      'open', 'all', 'pending_in-progress', 'missed-deadline', 'missed_deadline')" ), 'Reserved filter tokens must be excluded from legacy status backfill.' );

if ( ! empty( $failures ) ) {
    fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
    exit( 1 );
}

echo "Task status tests passed.\n";

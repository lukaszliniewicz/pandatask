<?php
/**
 * I-16: discarding an inbox item archives it (nothing is deleted), and
 * restoring it for Undo brings the same item back. Permission follows
 * inbox triage: the owner or a triager, never a mere contributor.
 *
 * Run with: php tests/inbox-discard.php
 */

if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = null ) { unset( $domain ); return $text; }
}
if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private $code;
        private $data;
        public function __construct( $code, $message, $data = null ) { $this->code = $code; $this->data = $data; }
        public function get_error_code() { return $this->code; }
        public function get_error_data() { return $this->data; }
    }
}
if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $value ) { return $value instanceof WP_Error; }
}
if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $key ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $key ) ); }
}

require_once dirname( __DIR__ ) . '/src/Application/Security/InboxAccessPolicy.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/InboxService.php';

use Pandatask\Application\Task\InboxService;

$failures = array();
$assert = static function ( $condition, $message ) use ( &$failures ) {
    if ( ! $condition ) {
        $failures[] = $message;
    }
};

$inbox_task = (object) array(
    'id'          => 55,
    'board_name'  => 'user_7',
    'inbox_state' => 'untriaged',
    'archived'    => 0,
    'updated_at'  => '2026-12-01 09:00:00',
);
$plain_task = (object) array(
    'id'          => 56,
    'board_name'  => 'user_7',
    'inbox_state' => null,
    'archived'    => 0,
);

$fake_tasks = new class( $inbox_task, $plain_task ) {
    public $tasks;
    public function __construct( $inbox_task, $plain_task ) {
        $this->tasks = array( $inbox_task->id => $inbox_task, $plain_task->id => $plain_task );
    }
    public function getTaskForAuthorization( $task_id ) { return $this->tasks[ (int) $task_id ] ?? null; }
    public function getTask( $task_id ) { return $this->tasks[ (int) $task_id ] ?? null; }
};
$fake_mutations = new class {
    public $calls = array();
    public function updateTask( $task_id, $data, $reason, $actor_id ) {
        $this->calls[] = array(
            'task_id'   => (int) $task_id,
            'data'      => $data,
            'reason'    => $reason,
            'actor_id'  => (int) $actor_id,
        );
        return true;
    }
};
$fake_policy = new class {
    public $allowed = true;
    public function canTriageInbox( $owner_user_id, $actor_id ) {
        unset( $owner_user_id, $actor_id );
        return $this->allowed ? true : new WP_Error( 'rest_forbidden_inbox', 'No triage access.', array( 'status' => 403 ) );
    }
};

$service = new InboxService( $fake_tasks, $fake_mutations, $fake_policy, new stdClass() );

$discarded = $service->setDiscarded( 55, true, 7 );
$assert( ! is_wp_error( $discarded ) && 55 === (int) $discarded->id, 'Discarding must return the item.' );
$assert(
    1 === count( $fake_mutations->calls )
    && 1 === $fake_mutations->calls[0]['data']['archived']
    && 7 === $fake_mutations->calls[0]['actor_id'],
    'Discarding must archive (not delete) the item as the actor.'
);

$restored = $service->setDiscarded( 55, false, 7 );
$assert( ! is_wp_error( $restored ), 'Restoring must succeed for Undo.' );
$assert(
    2 === count( $fake_mutations->calls )
    && 0 === $fake_mutations->calls[1]['data']['archived'],
    'Restoring must un-archive the same item.'
);

$assert( '2026-12-01 09:00:00' === ( $fake_mutations->calls[0]['data']['expected_updated_at'] ?? null ), 'Discarding must apply only to the task it was authorised against.' );

$fake_mutations->calls = array();
$service->setState( 55, 'reviewed', 7 );
$assert(
    array( 'inbox_state' => 'reviewed', 'expected_updated_at' => '2026-12-01 09:00:00' ) === $fake_mutations->calls[0]['data'],
    'Marking as reviewed must not put an item back in the inbox that was filed in the meantime.'
);
$fake_mutations->calls = array( 1, 2 );

$missing = $service->setDiscarded( 56, true, 7 );
$assert( is_wp_error( $missing ) && 404 === $missing->get_error_data()['status'], 'A task that is not in the inbox must be a 404.' );
$assert( 2 === count( $fake_mutations->calls ), 'A non-inbox task must not be written.' );

$fake_policy->allowed = false;
$denied = $service->setDiscarded( 55, true, 9 );
$assert( is_wp_error( $denied ) && 403 === $denied->get_error_data()['status'], 'A contributor without triage access must not discard.' );
$assert( 2 === count( $fake_mutations->calls ), 'A refused discard must not be written.' );

if ( ! empty( $failures ) ) {
    fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
    exit( 1 );
}

echo "Inbox discard tests passed.\n";

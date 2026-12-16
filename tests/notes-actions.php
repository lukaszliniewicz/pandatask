<?php
/**
 * Dependency-free atomic note action and failure checks.
 *
 * Run: php tests/notes-actions.php
 */

declare(strict_types=1);

namespace {
	final class WP_Error {
		public function __construct( public string $code, public string $message = '', public array $data = array() ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_data(): array { return $this->data; }
	}
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
	function __( string $value, string $domain = '' ): string { return $value; }
	function absint( mixed $value ): int { return abs( (int) $value ); }
	function sanitize_key( mixed $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
	function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
	function esc_url_raw( mixed $value ): string { return (string) $value; }
	function rest_sanitize_boolean( mixed $value ): bool { return (bool) $value; }
	function wp_kses_allowed_html( string $context ): array { return array(); }
	function wp_kses( string $value, array $allowed ): string { return strip_tags( $value, '<p><strong>' ); }
	function wp_timezone(): \DateTimeZone { return new \DateTimeZone( 'UTC' ); }
	function apply_filters( string $hook, mixed $value ): mixed { return $value; }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function current_time( string $type, bool $gmt = false ): string { return '2026-10-15 00:00:00'; }
	function get_current_user_id(): int { return 3; }
	function get_userdata( int $id ): object { return (object) array( 'display_name' => 'Synthetic actor ' . $id ); }
	function delete_transient( string $key ): bool { return true; }
	function do_action( string $hook, mixed ...$args ): void {
		ActionHarness::check( ! ActionHarness::$in_transaction, 'Lifecycle event dispatched before commit.' );
		ActionHarness::$events[] = 'notification';
	}
	const ARRAY_A = 'ARRAY_A';

	final class ActionHarness {
		public static array $saved;
		public static array $working;
		public static array $events;
		public static bool $in_transaction;
		public static string $fail;
		public static bool $source_allowed;
		public static bool $target_allowed;
		public static bool $task_allowed;
		public static bool $project_valid;
		public static bool $revoke_at_insert;
		public static bool $revoke_target_at_insert;
		public static bool $project_moves_at_insert;
		public static bool $throw_callback;
		public static bool $lose_response;
		public static int $insert_attempts;
		public static function reset(): void {
			self::$saved = array( 'note' => array( 'id' => 7, 'version' => 1, 'scope' => 'private', 'owner_user_id' => 3, 'board_name' => 'user_3', 'content' => 'PRIVATE SENTINEL', 'trashed_at' => null ), 'tasks' => array(), 'receipts' => array(), 'refs' => array(), 'revisions' => array(), 'history' => array(), 'occurrences' => array(), 'assignments' => array() );
			self::$working = self::$saved;
			self::$events = array();
			self::$in_transaction = false;
			self::$fail = '';
			self::$source_allowed = self::$target_allowed = self::$task_allowed = self::$project_valid = true;
			self::$revoke_at_insert = self::$revoke_target_at_insert = self::$project_moves_at_insert = self::$throw_callback = self::$lose_response = false;
			self::$insert_attempts = 0;
			$GLOBALS['wpdb']->last_error = '';
		}
		public static function check( bool $condition, string $message ): void { if ( ! $condition ) { throw new \RuntimeException( $message ); } }
		public static function query( string $step ): bool {
			$GLOBALS['wpdb']->last_error = self::$fail === $step ? 'synthetic sql failure' : '';
			return '' === $GLOBALS['wpdb']->last_error;
		}
		public static function error( mixed $result, string $code ): void { self::check( is_wp_error( $result ) && $code === $result->get_error_code(), 'Expected ' . $code . ', received ' . json_encode( $result ) ); }
	}
	$wpdb = new class() {
		public string $last_error = '';
		public array $parameters = array();
		public function prepare( string $query, mixed ...$parameters ): string { $this->parameters = $parameters; return $query; }
		public function get_row( string $query, string $mode ): ?array {
			if ( str_contains( $query, 'SELECT id, name, board_name' ) ) {
				if ( ActionHarness::$lose_response ) { ActionHarness::$lose_response = false; $this->last_error = 'synthetic lost response'; return null; }
				if ( ! ActionHarness::query( 'task_receipt_read' ) ) { return null; }
				$task = ActionHarness::$saved['tasks'][ $this->parameters[0] ] ?? null;
				return null === $task ? null : array( 'id' => $this->parameters[0], 'name' => $task['name'], 'board_name' => $task['board_name'] );
			}
			if ( ! ActionHarness::query( 'receipt_lookup' ) ) { return null; }
			return ActionHarness::$saved['receipts'][ $this->parameters[0] . ':' . $this->parameters[1] ] ?? null;
		}
		public function insert( string $table, array $values, array $formats ): int|false {
			if ( ! ActionHarness::query( 'receipt_insert' ) ) { return false; }
			$key = $values['actor_id'] . ':' . $values['capture_id'];
			if ( isset( ActionHarness::$working['receipts'][ $key ] ) ) { return false; }
			ActionHarness::$working['receipts'][ $key ] = $values;
			return 1;
		}
	};
}

namespace Pandatask\Infrastructure\Persistence {
	use ActionHarness as H;
	final class DatabaseContext {
		public static function getDbPrefix(): string { return 'synthetic_'; }
		public static function acquireDependencyGraphLock(): bool { H::$events[] = 'dependency_lock'; return true; }
		public static function releaseDependencyGraphLock(): bool { H::$events[] = 'dependency_unlock'; return true; }
		public static function acquireProjectHierarchyLock(): bool { H::$events[] = 'hierarchy_lock'; return true; }
		public static function releaseProjectHierarchyLock(): bool { H::$events[] = 'hierarchy_unlock'; return true; }
		public static function beginTransaction(): bool { H::$events[] = 'begin'; H::$working = H::$saved; H::$in_transaction = true; return true; }
		public static function commit(): bool {
			if ( ! H::query( 'commit' ) ) { return false; }
			H::$events[] = 'commit'; H::$saved = H::$working; H::$in_transaction = false; return true;
		}
		public static function rollback(): bool { H::$events[] = 'rollback'; H::$working = H::$saved; H::$in_transaction = false; return true; }
	}
	final class NoteRepository {
		public function find_note( int $id ): ?array { return H::query( 'source_read' ) && 7 === $id ? H::$saved['note'] : null; }
		public function lock_note( int $id ): ?array {
			H::$events[] = 'note_lock';
			if ( H::$throw_callback ) { throw new \RuntimeException( 'Synthetic callback exception' ); }
			return H::query( 'source_lock' ) && 7 === $id ? H::$working['note'] : null;
		}
		public static function query_failed(): bool { return '' !== $GLOBALS['wpdb']->last_error; }
		public static function storage_error(): \WP_Error { return new \WP_Error( 'pandatask_note_storage_failed', '', array( 'status' => 500 ) ); }
		public function references( int $id ): array { return H::query( 'reference_read' ) ? H::$working['refs'] : array(); }
		public function add_reference( int $id, string $type, int $target, string $relation, int $actor ): bool {
			if ( ! H::query( 'reference_insert' ) ) { return false; }
			H::$working['refs'][] = array( 'target_id' => $target, 'target_type' => $type, 'relation_type' => $relation ); return true;
		}
		public function update_note( int $id, array $fields, int $actor ): bool { if ( ! H::query( 'note_update' ) ) { return false; } ++H::$working['note']['version']; return true; }
		public function record_revision( int $id, int $actor, string $origin, string $event ): bool { if ( ! H::query( 'revision_insert' ) ) { return false; } H::$working['revisions'][] = $event; return true; }
	}
	final class TaskRepository {
		public function findById( int $id ): ?object {
			$result = H::query( 'task_read' ) ? ( H::$saved['tasks'][ $id ] ?? null ) : null;
			if ( 'task_read' === H::$fail ) { H::$fail = ''; }
			return null === $result ? null : (object) $result;
		}
	}
	final class ProjectRepository {
		public function existsOnBoard( int $id, string $board ): bool { return H::query( 'project_read' ) && H::$project_valid; }
	}
}

namespace Pandatask\Infrastructure\Media {
	final class ProtectedAttachmentService {
		public static function syncTask( int $id ): array { return array(); }
		public static function rollbackSync( mixed $sync ): void {}
		public static function finalizeSync( mixed $sync ): void {}
	}
}
namespace Pandatask\Infrastructure\Notifications {
	final class TaskBoardUrlResolver {
		public static function resolve_note( string $board, int $id ): string { return 'https://example.invalid/?note=' . $id; }
		public static function resolve( string $board, int $id ): string { return 'https://example.invalid/?task=' . $id; }
	}
}
namespace Pandatask\Application\Security {
	use ActionHarness as H;
	final class NoteAccessPolicy {
		public function __construct( mixed $notes = null ) {}
		public function can_write_note( array $note, int $actor ): bool { return H::$source_allowed && 3 === $actor; }
		public static function auth_error( int $actor ): \WP_Error { return new \WP_Error( 'rest_forbidden', '', array( 'status' => 403 ) ); }
		public static function not_found(): \WP_Error { return new \WP_Error( 'pandatask_note_not_found', '', array( 'status' => 404 ) ); }
	}
	final class BoardAccessPolicy {
		public function canWriteBoard( string $board, int $actor ): bool|\WP_Error { return H::$target_allowed ? true : NoteAccessPolicy::auth_error( $actor ); }
	}
	final class TaskAccessPolicy {
		public function canReadTask( int $id, int $actor ): bool|\WP_Error { return H::$task_allowed ? true : NoteAccessPolicy::auth_error( $actor ); }
	}
	final class MediaAttachmentAccessPolicy {}
}
namespace Pandatask\Domain\Note {
	final class NoteInput {
		public static function invalid( string $field ): \WP_Error { return new \WP_Error( 'pandatask_note_invalid', $field, array( 'status' => 400 ) ); }
	}
}
namespace Pandatask\Http\Rest\V1\Support {
	final class RequestHelper { public static function parseIdList( mixed $value ): array { return array(); } }
}
namespace Pandatask\Application\Note {
	final class NoteReader {
		public function __construct( mixed $notes = null, mixed $policy = null ) {}
		public function get_note( int $id, int $actor ): array|\WP_Error {
			return \ActionHarness::query( 'full_note_read' ) ? array( 'note' => \ActionHarness::$saved['note'] ) : \Pandatask\Infrastructure\Persistence\NoteRepository::storage_error();
		}
	}
}
namespace Pandatask\Application\Task {
	final class TaskRecurrenceMutationCoordinator {
		public function __construct( mixed $service = null, mixed $calculator = null ) {}
		public function attach_created_task( int $id, int $actor, int $recurring ): void {}
	}
}
namespace {
	use ActionHarness as H;
	use Pandatask\Application\Note\NoteActionService;
	use Pandatask\Application\Task\TaskMutationService;
	require_once dirname( __DIR__ ) . '/src/Application/Task/TaskDescriptionService.php';
	require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/Support/TaskInputNormalizer.php';
	require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/NoteActionRepository.php';
	require_once dirname( __DIR__ ) . '/src/Application/Note/NoteWriter.php';
	require_once dirname( __DIR__ ) . '/src/Application/Notification/MentionNotificationService.php';
	require_once dirname( __DIR__ ) . '/src/Application/Task/TaskMutationService.php';
	require_once dirname( __DIR__ ) . '/src/Application/Note/NoteActionService.php';

	$commands = new class() {
		public function insertTask( array $data, array $formats ): int {
			++H::$insert_attempts;
			H::$working['tasks'][42] = $data;
			if ( H::$revoke_at_insert ) { H::$source_allowed = false; }
			if ( H::$revoke_target_at_insert ) { H::$target_allowed = false; }
			if ( H::$project_moves_at_insert ) { H::$project_valid = false; }
			return 42;
		}
		public function findRoleAssignmentUserIds( int $id, string $role ): array { return array(); }
		public function insertRoleAssignment( int $id, int $actor, string $role ): bool {
			H::$events[] = 'assignment_insert';
			H::$working['assignments'][] = array( $id, $actor, $role );
			return true;
		}
	};
	$tasks = new \Pandatask\Infrastructure\Persistence\TaskRepository();
	$history = new class() {
		public function addEntry( int $id, int $actor, string $event, string $old, string $new ): bool { H::$working['history'][] = $event; return true; }
	};
	$invariants = new class() { public function applyAndValidate( array $data ): array { return $data; } };
	$cache = new class() { public function invalidateTask( mixed ...$args ): void {} };
	$occurrences = new class() {
		public function createForTask( object $task, int $sequence, string $state, int $actor ): int { H::$working['occurrences'][] = 12; return 12; }
		public function setCurrentOccurrence( int $task, int $occurrence ): bool { return true; }
	};
	$mutations = new TaskMutationService( $commands, $tasks, $history, $invariants, new \stdClass(), null, $cache, $occurrences, new \stdClass(), new \stdClass() );
	$service = new NoteActionService( mutations: $mutations );
	$input = array( 'expected_version' => 1, 'capture_id' => 'action-capture-1', 'board_name' => 'shared', 'name' => 'Explicit title' );

	H::reset();
	$first = $service->create( 7, $input, 3 );
	H::check( ! is_wp_error( $first ) && $first['persisted'] && ! $first['replayed'], 'Initial receipt missing.' );
	H::check( array_keys( $first['task'] ) === array( 'id', 'name', 'board_name', 'frontend_url' ) && 42 === $first['task']['id'], 'Authoritative task receipt shape changed.' );
	H::check( '' === H::$saved['tasks'][42]['description'] && 'PRIVATE SENTINEL' === H::$saved['note']['content'], 'Private body was copied or modified.' );
	H::check( 'note' === H::$saved['tasks'][42]['capture_source'] && array( 'task_created' ) === H::$saved['revisions'], 'Provenance or revision missing.' );
	H::check( array_slice( H::$events, 0, 3 ) === array( 'dependency_lock', 'hierarchy_lock', 'begin' ) && 1 === count( array_keys( H::$events, 'dependency_lock', true ) ), 'Locks reordered or reacquired.' );
	H::$saved['note']['trashed_at'] = '2026-10-15 01:00:00';
	$retry = $service->create( 7, $input, 3 );
	H::check( ! is_wp_error( $retry ) && $retry['replayed'] && 1 === H::$insert_attempts && 1 === count( H::$saved['refs'] ), 'Replay after stale version/trash duplicated task.' );
	H::error( $service->create( 7, array_merge( $input, array( 'name' => 'Different' ) ), 3 ), 'pandatask_note_capture_conflict' );
	H::$source_allowed = false;
	H::error( $service->create( 7, $input, 3 ), 'rest_forbidden' );
	H::$source_allowed = true; H::$task_allowed = false;
	H::error( $service->create( 7, $input, 3 ), 'rest_forbidden' );

	H::reset(); H::$lose_response = true;
	H::error( $service->create( 7, $input, 3 ), 'pandatask_note_storage_failed' );
	$recovered = $service->create( 7, $input, 3 );
	H::check( ! is_wp_error( $recovered ) && $recovered['replayed'] && 1 === H::$insert_attempts && 1 === count( H::$saved['receipts'] ) && 1 === count( H::$saved['refs'] ), 'Lost response recovery was not durable.' );

	H::reset();
	$before = H::$saved;
	$stale = $service->create( 7, array_merge( $input, array( 'expected_version' => 2 ) ), 3 );
	H::error( $stale, 'pandatask_note_conflict' );
	H::check( H::$saved === $before && 1 === H::$insert_attempts && ! in_array( 'notification', H::$events, true ), 'CAS failed to roll back task/history/occurrence/receipt.' );
	H::reset(); $before = H::$saved;
	H::error( $service->create( 7, array_merge( $input, array( 'expected_version' => 2, 'board_name' => 'user_3' ) ), 3 ), 'pandatask_note_conflict' );
	H::check( H::$saved === $before && in_array( 'assignment_insert', H::$events, true ), 'CAS did not roll back an actual personal-board assignment insert.' );
	H::reset(); H::$fail = 'commit'; $before = H::$saved;
	H::error( $service->create( 7, $input, 3 ), 'pandatask_create_failed' );
	H::check( H::$saved === $before && ! in_array( 'notification', H::$events, true ), 'Failed COMMIT retained rows or dispatched a lifecycle event.' );
	foreach ( array( 'receipt_lookup', 'source_read', 'source_lock', 'reference_read', 'reference_insert', 'note_update', 'revision_insert', 'receipt_insert', 'project_read' ) as $failure ) {
		H::reset(); H::$fail = $failure; $before = H::$saved;
		H::error( $service->create( 7, array_merge( $input, array( 'project_id' => 9 ) ), 3 ), 'pandatask_note_storage_failed' );
		H::check( H::$saved === $before && ! in_array( 'notification', H::$events, true ), 'Fault ' . $failure . ' escaped atomic rollback.' );
	}
	foreach ( array( 'revoke_at_insert', 'revoke_target_at_insert', 'project_moves_at_insert' ) as $revocation ) {
		H::reset(); H::$$revocation = true; $before = H::$saved;
		H::error( $service->create( 7, array_merge( $input, array( 'project_id' => 9 ) ), 3 ), 'project_moves_at_insert' === $revocation ? 'pandatask_note_invalid' : 'rest_forbidden' );
		H::check( H::$saved === $before, 'Transaction-time permission/project recheck failed.' );
	}
	H::reset(); H::$project_valid = false;
	H::error( $service->create( 7, array_merge( $input, array( 'project_id' => 9 ) ), 3 ), 'pandatask_note_invalid' );
	H::check( 0 === H::$insert_attempts, 'Cross-board destination reached task creation.' );
	H::reset(); H::$throw_callback = true; $before = H::$saved;
	H::error( $service->create( 7, $input, 3 ), 'pandatask_create_failed' );
	H::check( H::$saved === $before, 'Callback throw did not roll back.' );
	H::reset();
	$explicit = $service->create( 7, array_merge( $input, array( 'description' => '<p>Deliberately shared</p>' ) ), 3 );
	H::check( ! is_wp_error( $explicit ) && '<p>Deliberately shared</p>' === H::$saved['tasks'][42]['description'], 'Explicit description was not preserved.' );

	$invalid = array( array( 'unknown' => true ), array( 'expected_version' => '1' ), array( 'capture_id' => 'bad' ), array( 'board_name' => 'SHARED' ), array( 'name' => '' ), array( 'name' => str_repeat( 'ą', 256 ) ), array( 'name' => "\xff" ), array( 'description' => str_repeat( 'ą', 100001 ) ), array( 'description' => null ), array( 'priority' => null ), array( 'priority' => 11 ), array( 'priority' => '5' ), array( 'project_id' => 0 ), array( 'deadline' => '2026-02-30' ), array( 'deadline' => ' 2026-10-15' ), array( 'origin' => 'invalid' ), array( 'origin' => null ) );
	foreach ( $invalid as $patch ) {
		H::reset(); $result = $service->create( 7, array_merge( $input, $patch ), 3 );
		H::check( is_wp_error( $result ) && 0 === H::$insert_attempts, 'Invalid input reached mutation: ' . json_encode( array_keys( $patch ) ) );
	}
	H::reset();
	$unicode = $service->create( 7, array_merge( $input, array( 'name' => str_repeat( 'ą', 255 ), 'description' => str_repeat( 'ż', 100000 ) ) ), 3 );
	H::check( ! is_wp_error( $unicode ), 'Unicode boundary was counted as bytes.' );
	H::reset();
	H::error( $mutations->createTask( array(), array( 'before_commit' => 'not_callable' ) ), 'pandatask_invalid_task_callback' );
	H::check( array() === H::$events, 'Invalid callback acquired locks or began a transaction.' );
	H::reset();
	$marker = new WP_Error( 'exact_callback_error', '', array( 'status' => 409 ) );
	$task_data = ( new \Pandatask\Http\Rest\V1\Support\TaskInputNormalizer() )->buildCreateData( 'shared', array( 'name' => 'Callback error propagation' ) );
	unset( $task_data['predecessors'] );
	$before = H::$saved;
	$failed_callback = $mutations->createTask( $task_data, array( 'actor_id' => 3, 'before_commit' => static function ( int $id, int $actor ) use ( $marker ): WP_Error {
		H::check( 42 === $id && 3 === $actor && array( 'task_created' ) === H::$working['history'] && H::$in_transaction, 'Callback did not run after history inside the task transaction.' );
		return $marker;
	} ) );
	H::check( $failed_callback === $marker && H::$saved === $before && ! in_array( 'notification', H::$events, true ), 'Task callback WP_Error was wrapped or did not abort atomically.' );
	echo "PASS note actions: atomic rollback, durable replay, permissions, explicit content, strict Unicode input, lock ordering and callback contract\n";
}

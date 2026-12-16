<?php
/**
 * Legacy BuddyPress activity migration: bounded batches, recorded progress,
 * resume across runs, and no work left on bp_init.
 *
 * Run with: php tests/legacy-activity-migration.php
 */

$GLOBALS['mig_options'] = array();
$GLOBALS['mig_hooks'] = array();
$GLOBALS['mig_scheduled'] = array();
$GLOBALS['mig_activity_store'] = array();
$GLOBALS['mig_activity_meta'] = array();
$GLOBALS['mig_next_activity_id'] = 1000;
$GLOBALS['mig_actions'] = array();
$GLOBALS['mig_group_meta'] = array();
$GLOBALS['mig_queries'] = array();

function __( $text, $domain = null ) { return $text; }
function _n( $single, $plural, $number, $domain = null ) { return 1 === (int) $number ? $single : $plural; }
function esc_html__( $text, $domain = null ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $url ) { return (string) $url; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function add_action( $hook, $callback = null, $priority = 10, $args = 1 ) {
	$GLOBALS['mig_hooks'][] = array( $hook, $callback, $priority, $args );
}
function do_action( $hook, ...$args ) { $GLOBALS['mig_actions'][] = array( $hook, $args ); }
function apply_filters( $hook, $value ) { return $value; }
function wp_cache_delete() { return true; }
function bp_activity_reset_cache_incrementor() {}
function bp_is_active( $component ) { return 'groups' === $component && ! empty( $GLOBALS['mig_bp_active'] ); }
function buddypress() { return (object) array( 'activity' => (object) array( 'table_name' => 'wp_bp_activity' ) ); }
function groups_get_groupmeta( $group_id, $key, $single = true ) {
	if ( isset( $GLOBALS['mig_group_meta'][ $group_id ] ) && array_key_exists( $key, $GLOBALS['mig_group_meta'][ $group_id ] ) ) {
		return $GLOBALS['mig_group_meta'][ $group_id ][ $key ];
	}
	return 'pandat69_task_activity_preview_count' === $key ? '3' : '1';
}
function groups_get_group( $group_id ) { return (object) array( 'id' => (int) $group_id, 'slug' => 'group-' . (int) $group_id, 'name' => 'Group ' . (int) $group_id, 'status' => 'public' ); }
function bp_get_group_url( $group ) { return 'https://example.test/groups/' . $group->slug . '/'; }
function get_transient( $key ) { return $GLOBALS['mig_options'][ '_transient_' . $key ] ?? false; }
function set_transient( $key, $value, $ttl = 0 ) { $GLOBALS['mig_options'][ '_transient_' . $key ] = $value; return true; }
function add_query_arg( $key, $value, $url ) { return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . rawurlencode( $key ) . '=' . rawurlencode( $value ); }
function trailingslashit( $value ) { return rtrim( $value, '/' ) . '/'; }
function bp_activity_set_action() { return true; }
function get_current_user_id() { return 8; }
function get_option( $key, $default = false ) { return $GLOBALS['mig_options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['mig_options'][ $key ] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['mig_options'][ $key ] ); return true; }
function bp_activity_update_meta( $activity_id, $key, $value ) { $GLOBALS['mig_activity_meta'][ $activity_id ][ $key ] = $value; return true; }
function bp_activity_delete( $args ) { unset( $GLOBALS['mig_activity_store'][ (int) $args['id'] ] ); return true; }
function bp_activity_add( $args ) {
	$id = $GLOBALS['mig_next_activity_id']++;
	if ( isset( $args['recorded_time'] ) ) {
		$args['date_recorded'] = $args['recorded_time'];
		unset( $args['recorded_time'] );
	}
	$GLOBALS['mig_activity_store'][ $id ] = (object) array_merge( array( 'id' => $id ), $args );
	return $id;
}
function wp_next_scheduled( $hook ) { return in_array( $hook, $GLOBALS['mig_scheduled'], true ) ? time() : false; }
function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
	$GLOBALS['mig_scheduled'][] = $hook;
	$GLOBALS['mig_queries'][] = array( 'schedule', $hook, $args );
	return true;
}

final class WP_CLI {
	public static $commands = array();
	public static $lines = array();
	public static function add_command( $name, $callback ) { self::$commands[ $name ] = $callback; }
	public static function line( $message ) { self::$lines[] = $message; }
	public static function error( $message ) { throw new RuntimeException( $message ); }
}
define( 'WP_CLI', true );

class BP_Activity_Activity {
	public $id = 0;
	public $user_id = 0;
	public $action = '';
	public $content = '';
	public $component = '';
	public $type = '';
	public $item_id = 0;
	public $secondary_item_id = 0;
	public $hide_sitewide = true;
	public $date_recorded = '';
	public function __construct( $id ) {
		if ( isset( $GLOBALS['mig_activity_store'][ $id ] ) ) {
			foreach ( get_object_vars( $GLOBALS['mig_activity_store'][ $id ] ) as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
	public function save() {
		$GLOBALS['mig_activity_store'][ $this->id ] = clone $this;
		return true;
	}
}

final class MigWpdb {
	public $prefix = 'wp_';
	public $posts = 'wp_posts';
	public $tasks = array();
	public function prepare( $query, ...$args ) {
		foreach ( $args as $arg ) {
			$replacement = is_numeric( $arg ) ? (string) (int) $arg : "'" . addslashes( (string) $arg ) . "'";
			$query = preg_replace( '/%[sd]/', $replacement, $query, 1 );
		}
		return $query;
	}
	public function get_results( $query ) {
		$GLOBALS['mig_queries'][] = array( 'results', $query );
		if ( false !== strpos( $query, "'pandatask_task'" ) ) {
			$rows = array_values( array_filter( $GLOBALS['mig_activity_store'], static function ( $row ) {
				return 'groups' === $row->component && 'pandatask_task' === $row->type;
			} ) );
			usort( $rows, static function ( $a, $b ) {
				$by_date = strcmp( (string) $a->date_recorded, (string) $b->date_recorded );
				return 0 !== $by_date ? $by_date : ( (int) $a->id <=> (int) $b->id );
			} );
			if ( preg_match( "/date_recorded > '([^']+)' OR \\(date_recorded = '([^']+)' AND id > (\\d+)\\)/", $query, $m ) ) {
				$rows = array_values( array_filter( $rows, static function ( $row ) use ( $m ) {
					return strcmp( (string) $row->date_recorded, $m[1] ) > 0
						|| ( (string) $row->date_recorded === $m[2] && (int) $row->id > (int) $m[3] );
				} ) );
			}
			if ( preg_match( '/LIMIT (\d+)/', $query, $m ) ) {
				$rows = array_slice( $rows, 0, (int) $m[1] );
			}
			return $rows;
		}
		return array();
	}
	public function get_row( $query ) {
		if ( preg_match( '/FROM wp_pandat69_tasks WHERE id = (\d+)/', $query, $m ) ) {
			return $this->tasks[ (int) $m[1] ] ?? null;
		}
		return null;
	}
	public function get_var( $query ) {
		if ( false !== strpos( $query, "'pandatask_board_activity'" ) && preg_match( '/item_id = (\d+)/', $query, $match ) ) {
			foreach ( $GLOBALS['mig_activity_store'] as $activity ) {
				if ( 'groups' === $activity->component && 'pandatask_board_activity' === $activity->type && (int) $activity->item_id === (int) $match[1] ) {
					return (int) $activity->id;
				}
			}
		}
		return null;
	}
}
$GLOBALS['wpdb'] = new MigWpdb();

define( 'DAY_IN_SECONDS', 86400 );
define( 'YEAR_IN_SECONDS', 31536000 );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

use Pandatask\Integration\BuddyPress\BoardActivityProjector;

final class MigBoardEventRepository {
	public $events = array();
	public $tasks = array();
	public $source_ids = array();
	private $next_id = 1;
	public function addEvent( $board_name, $task, $actor_id, $event_type, $promote = false, array $event_data = array(), $created_at = null, $source_activity_id = null ) {
		$task_id = (int) $task->id;
		if ( ! in_array( 'task_moved_out', array( $event_type ), true ) && 'task_deleted' !== $event_type ) {
			$this->tasks[ $board_name ][ $task_id ] = clone $task;
		}
		$event = (object) array(
			'id' => $this->next_id++,
			'board_name' => $board_name,
			'task_id' => $task_id,
			'actor_id' => (int) $actor_id,
			'actor_name' => 'User ' . (int) $actor_id,
			'event_type' => $event_type,
			'task_name' => (string) $task->name,
			'task_status' => (string) $task->status,
			'event_data' => $event_data,
			'promote' => (bool) $promote,
			'source_activity_id' => $source_activity_id,
			'created_at' => $created_at ?: gmdate( 'Y-m-d H:i:s' ),
			'current_board_name' => (string) $task->board_name,
			'task_exists' => 'task_deleted' !== $event_type,
		);
		if ( null !== $source_activity_id ) {
			$this->source_ids[] = (int) $source_activity_id;
		}
		$this->events[ $board_name ][] = $event;
		return $event->id;
	}
	public function getBoardEvents( $board_name, $limit = 20 ) {
		$events = array_reverse( $this->events[ $board_name ] ?? array() );
		return array_slice( $events, 0, $limit );
	}
	public function getBoardSummary( $board_name ) {
		$summary = array( 'pending' => 0, 'in_progress' => 0, 'open' => 0, 'due_today' => 0, 'overdue' => 0 );
		foreach ( $this->tasks[ $board_name ] ?? array() as $task ) {
			if ( 'done' === $task->status ) {
				continue;
			}
			++$summary['open'];
			if ( 'pending' === $task->status ) {
				++$summary['pending'];
			}
			if ( 'in-progress' === $task->status ) {
				++$summary['in_progress'];
			}
		}
		return $summary;
	}
	public function hasSourceActivity( $activity_id ) {
		return in_array( (int) $activity_id, $this->source_ids, true );
	}
}

function mig_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function mig_seed( $count, $starting_id = 101 ) {
	$GLOBALS['mig_bp_active'] = true;
	$GLOBALS['mig_activity_store'] = array();
	$GLOBALS['mig_activity_meta'] = array();
	$GLOBALS['mig_options'] = array();
	$GLOBALS['mig_scheduled'] = array();
	$GLOBALS['mig_queries'] = array();
	$GLOBALS['wpdb']->tasks = array(
		243 => (object) array( 'id' => 243, 'board_name' => 'group_10', 'name' => 'Task one', 'status' => 'pending', 'priority' => 5, 'created_at' => '2026-01-01 00:00:00', 'creator_id' => 8 ),
		266 => (object) array( 'id' => 266, 'board_name' => 'group_12', 'name' => 'Task two', 'status' => 'pending', 'priority' => 5, 'created_at' => '2026-01-01 00:00:00', 'creator_id' => 8 ),
	);
	$base = strtotime( '2026-01-01 00:00:00 UTC' );
	for ( $i = 0; $i < $count; $i++ ) {
		$id        = $starting_id + $i;
		$task_id   = 0 === $i % 2 ? 243 : 266;
		$group_id  = 243 === $task_id ? 10 : 12;
		$GLOBALS['mig_activity_store'][ $id ] = (object) array(
			'id' => $id,
			'user_id' => 8,
			'component' => 'groups',
			'type' => 'pandatask_task',
			'item_id' => $group_id,
			'secondary_item_id' => $task_id,
			'date_recorded' => gmdate( 'Y-m-d H:i:s', $base + $i * 60 ),
		);
	}
}

function mig_legacy_remaining() {
	return count( array_filter( $GLOBALS['mig_activity_store'], static function ( $row ) {
		return 'pandatask_task' === $row->type;
	} ) );
}

// Registration: the migration must not run on bp_init, and a scheduled hook exists.
mig_seed( 250 );
$events    = new MigBoardEventRepository();
$projector = new BoardActivityProjector( $events );
$projector->register();
$bp_init_migration = false;
$hook_registered   = false;
foreach ( $GLOBALS['mig_hooks'] as $hook_registration ) {
	if ( 'bp_init' === $hook_registration[0] && is_array( $hook_registration[1] ) && 'migrateLegacyActivities' === ( $hook_registration[1][1] ?? '' ) ) {
		$bp_init_migration = true;
	}
	if ( 'pandatask_migrate_board_activity' === $hook_registration[0] ) {
		$hook_registered = true;
	}
}
mig_assert( ! $bp_init_migration, 'Legacy migration is still registered on bp_init.' );
mig_assert( $hook_registered, 'Legacy migration scheduled hook is not registered.' );
mig_assert( isset( WP_CLI::$commands['pandatask migrate-board-activity'] ), 'Legacy migration WP-CLI command is not registered.' );

// Without BuddyPress groups there is nothing to migrate and no event is queued.
$GLOBALS['mig_bp_active'] = false;
$projector->scheduleMigration();
$GLOBALS['mig_bp_active'] = true;
mig_assert( 0 === count( array_filter( $GLOBALS['mig_scheduled'], static function ( $hook ) {
	return 'pandatask_migrate_board_activity' === $hook;
} ) ), 'Migration was scheduled while BuddyPress groups were inactive.' );

// First batch: exactly 100 rows (the stated batch size), progress recorded, not done.
$first = $projector->migrateLegacyActivities();
mig_assert( 100 === (int) ( $first['processed'] ?? 0 ), 'First legacy migration batch did not process exactly 100 rows.' );
mig_assert( false === ( $first['done'] ?? true ), 'First legacy migration batch wrongly reported completion.' );
mig_assert( 150 === mig_legacy_remaining(), 'First legacy migration batch left the wrong number of legacy rows.' );
mig_assert( '1' !== (string) ( $GLOBALS['mig_options']['pandat69_board_activity_migration_v1'] ?? '0' ), 'Migration completion option was set after the first batch.' );
$progress = $GLOBALS['mig_options']['pandat69_board_activity_migration_progress_v1'] ?? null;
mig_assert( is_array( $progress ) && 100 === (int) ( $progress['processed'] ?? 0 ) && false === ( $progress['done'] ?? true ), 'Migration progress was not recorded in an option after the first batch.' );
mig_assert( 200 === (int) ( $progress['last_id'] ?? 0 ), 'Migration progress cursor did not record the last processed activity id.' );
$limit_seen = false;
foreach ( $GLOBALS['mig_queries'] as $query_record ) {
	if ( 'results' === $query_record[0] && false !== strpos( $query_record[1], 'LIMIT 100' ) ) {
		$limit_seen = true;
	}
}
mig_assert( $limit_seen, 'Legacy migration batch query did not use the stated limit of 100.' );

// Scheduling while incomplete queues one continuation; calling again adds none.
$projector->scheduleMigration();
$projector->scheduleMigration();
mig_assert( 1 === count( array_filter( $GLOBALS['mig_scheduled'], static function ( $hook ) {
	return 'pandatask_migrate_board_activity' === $hook;
} ) ), 'Incomplete migration did not schedule exactly one continuation event.' );

// Resume: second and third batches finish the remaining rows without duplicates.
$second = $projector->migrateLegacyActivities();
mig_assert( 100 === (int) ( $second['processed'] ?? 0 ) && false === ( $second['done'] ?? true ), 'Second legacy migration batch did not resume from progress.' );
$third = $projector->migrateLegacyActivities();
mig_assert( 50 === (int) ( $third['processed'] ?? 0 ) && true === ( $third['done'] ?? false ), 'Final legacy migration batch did not finish the remaining rows.' );
mig_assert( 0 === mig_legacy_remaining(), 'Legacy activities remain after the final batch.' );
mig_assert( '1' === (string) ( $GLOBALS['mig_options']['pandat69_board_activity_migration_v1'] ?? '0' ), 'Migration completion option was not set when the migration finished.' );
$progress = $GLOBALS['mig_options']['pandat69_board_activity_migration_progress_v1'] ?? null;
mig_assert( is_array( $progress ) && 250 === (int) ( $progress['processed'] ?? 0 ) && true === ( $progress['done'] ?? false ), 'Final migration progress does not record all processed rows.' );
$all_events = array_merge( $events->events['group_10'] ?? array(), $events->events['group_12'] ?? array() );
mig_assert( 250 === count( $all_events ), 'Migration did not record exactly one board event per legacy activity.' );
mig_assert( 250 === count( array_unique( $events->source_ids ) ), 'Migration duplicated a legacy activity across batches.' );
$board_activities = array_filter( $GLOBALS['mig_activity_store'], static function ( $row ) {
	return 'pandatask_board_activity' === $row->type;
} );
mig_assert( 2 === count( $board_activities ), 'Migration did not leave one projected board activity per group.' );

// A further call with the completion option set is a no-op.
$again = $projector->migrateLegacyActivities();
mig_assert( 0 === (int) ( $again['processed'] ?? -1 ) && true === ( $again['done'] ?? false ), 'Completed migration did not stop cleanly on a later call.' );

// WP-CLI command drains the migration in batches by itself.
mig_seed( 5 );
$cli_events    = new MigBoardEventRepository();
$cli_projector = new BoardActivityProjector( $cli_events );
WP_CLI::$lines = array();
$cli_projector->cliMigrateLegacyActivities( array(), array() );
mig_assert( 0 === mig_legacy_remaining(), 'WP-CLI migration command did not drain the legacy activities.' );
mig_assert( '1' === (string) ( $GLOBALS['mig_options']['pandat69_board_activity_migration_v1'] ?? '0' ), 'WP-CLI migration command did not set the completion option.' );
mig_assert( ! empty( WP_CLI::$lines ), 'WP-CLI migration command reported nothing.' );

echo "Legacy activity migration checks passed.\n";

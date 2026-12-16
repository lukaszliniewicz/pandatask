<?php
/**
 * Board activity cards keep actor ownership, but reassign a departed
 * owner by group role rules, and the one-off pass only reassigns cards
 * whose owner is no longer a group member.
 *
 * Run with: php tests/member-departure-activity.php
 */

$GLOBALS['act_store']         = array();
$GLOBALS['act_meta']          = array();
$GLOBALS['act_next_id']       = 1;
$GLOBALS['act_cache_calls']   = array();
$GLOBALS['act_actions']       = array();
$GLOBALS['act_options']       = array();
$GLOBALS['act_groups']        = array();
$GLOBALS['act_group_members'] = array();

function __( $text, $domain = null ) { unset( $domain ); return $text; }
function _n( $single, $plural, $number, $domain = null ) { unset( $domain ); return 1 === (int) $number ? $single : $plural; }
function esc_html__( $text, $domain = null ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $url ) { return (string) $url; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_date( $format ) { return '2026-08-19'; }
function add_action() {}
function do_action( $hook, ...$args ) { $GLOBALS['act_actions'][] = array( $hook, $args ); }
function apply_filters( $hook, $value ) { unset( $hook ); return $value; }
function wp_cache_delete( $key, $group = '' ) { $GLOBALS['act_cache_calls'][] = array( $key, $group ); return true; }
function bp_activity_reset_cache_incrementor() {}
function bp_is_active( $component ) { return 'groups' === $component; }
function buddypress() {
	return (object) array(
		'activity' => (object) array( 'table_name' => 'wp_bp_activity' ),
		'groups'   => (object) array(
			'table_name'         => 'wp_bp_groups',
			'table_name_members' => 'wp_bp_groups_members',
		),
	);
}
function groups_get_groupmeta( $group_id, $key, $single = true ) {
	unset( $group_id, $single );
	return 'pandat69_task_activity_preview_count' === $key ? '3' : '1';
}
function groups_get_group( $group_id ) {
	return (object) array( 'id' => (int) $group_id, 'slug' => 'group-' . (int) $group_id, 'name' => 'Group ' . (int) $group_id, 'status' => 'private' );
}
function groups_is_user_member( $user_id, $group_id ) {
	$membership = $GLOBALS['act_group_members'][ (int) $group_id ][ (int) $user_id ] ?? null;
	return is_array( $membership ) && ! empty( $membership['is_confirmed'] ) && empty( $membership['is_banned'] );
}
function get_option( $key, $default = false ) { return $GLOBALS['act_options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) { unset( $autoload ); $GLOBALS['act_options'][ $key ] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['act_options'][ $key ] ); return true; }
function get_transient( $key ) { unset( $key ); return false; }
function set_transient( $key, $value, $ttl ) { unset( $key, $value, $ttl ); return true; }
function trailingslashit( $value ) { return rtrim( (string) $value, '/' ) . '/'; }
function add_query_arg( $key, $value, $url ) { return $url . ( false === strpos( (string) $url, '?' ) ? '?' : '&' ) . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value ); }
function bp_activity_set_action() { return true; }
function get_current_user_id() { return 8; }
function bp_activity_update_meta( $activity_id, $key, $value ) { $GLOBALS['act_meta'][ $activity_id ][ $key ] = $value; return true; }
function bp_activity_delete( $args ) { unset( $GLOBALS['act_store'][ (int) $args['id'] ] ); return true; }
function bp_activity_add( $args ) {
	$id = $GLOBALS['act_next_id']++;
	if ( isset( $args['recorded_time'] ) ) {
		$args['date_recorded'] = $args['recorded_time'];
		unset( $args['recorded_time'] );
	}
	$GLOBALS['act_store'][ $id ] = (object) array_merge( array( 'id' => $id ), $args );
	return $id;
}
function bp_get_group_url( $group ) { return 'https://example.test/groups/' . $group->slug . '/'; }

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
		if ( isset( $GLOBALS['act_store'][ $id ] ) ) {
			foreach ( get_object_vars( $GLOBALS['act_store'][ $id ] ) as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
	public function save() {
		$GLOBALS['act_store'][ $this->id ] = clone $this;
		return true;
	}
}

class ActFakeWpdb {
	public $posts = 'wp_posts';
	public function prepare( $query, ...$args ) {
		foreach ( $args as $arg ) {
			$replacement = is_numeric( $arg ) ? (string) (int) $arg : "'" . addslashes( (string) $arg ) . "'";
			$query = preg_replace( '/%[sd]/', $replacement, $query, 1 );
		}
		return $query;
	}
	public function get_var( $query ) {
		if ( preg_match( '/SELECT creator_id FROM wp_bp_groups WHERE id = (\d+)/', $query, $match ) ) {
			$group = $GLOBALS['act_groups'][ (int) $match[1] ] ?? null;
			return is_array( $group ) ? (int) $group['creator_id'] : null;
		}
		if ( preg_match( "/type = 'pandatask_board_activity'/", $query ) && preg_match( '/item_id = (\d+)/', $query, $match ) ) {
			$group_id = (int) $match[1];
			foreach ( $GLOBALS['act_store'] as $activity ) {
				if ( 'groups' === $activity->component && 'pandatask_board_activity' === $activity->type && (int) $activity->item_id === $group_id ) {
					return (int) $activity->id;
				}
			}
		}
		return null;
	}
	public function get_col( $query ) {
		if ( false !== strpos( $query, 'FROM wp_bp_groups_members' ) && preg_match( '/group_id = (\d+)/', $query, $group_match ) ) {
			$group_id = (int) $group_match[1];
			$exclude  = preg_match( '/user_id <> (\d+)/', $query, $exclude_match ) ? (int) $exclude_match[1] : 0;
			$admins_only = false !== strpos( $query, 'is_admin = 1' );
			$ids = array();
			foreach ( $GLOBALS['act_group_members'][ $group_id ] ?? array() as $user_id => $membership ) {
				$user_id = (int) $user_id;
				if ( $user_id === $exclude || empty( $membership['is_confirmed'] ) || ! empty( $membership['is_banned'] ) ) {
					continue;
				}
				if ( $admins_only && empty( $membership['is_admin'] ) ) {
					continue;
				}
				$ids[] = (string) $user_id;
			}
			sort( $ids, SORT_NUMERIC );
			return $ids;
		}
		if ( false !== strpos( $query, "'pandatask_board_activity'" ) && preg_match( '/item_id = (\d+)/', $query, $group_match ) ) {
			$group_id = (int) $group_match[1];
			$user_id  = preg_match( '/user_id = (\d+)/', $query, $user_match ) ? (int) $user_match[1] : null;
			$ids = array();
			foreach ( $GLOBALS['act_store'] as $activity ) {
				if ( 'groups' === $activity->component && in_array( $activity->type, act_query_types( $query ), true ) && (int) $activity->item_id === $group_id && ( null === $user_id || (int) $activity->user_id === $user_id ) ) {
					$ids[] = (string) $activity->id;
				}
			}
			return $ids;
		}
		return array();
	}
	public function get_results( $query ) {
		if ( false !== strpos( $query, 'SELECT id, user_id, item_id' ) && false !== strpos( $query, "'pandatask_board_activity'" ) ) {
			$rows = array();
			foreach ( $GLOBALS['act_store'] as $activity ) {
				if ( 'groups' !== $activity->component || ! in_array( $activity->type, act_query_types( $query ), true ) ) {
					continue;
				}
				$rows[] = (object) array( 'id' => (int) $activity->id, 'user_id' => (int) $activity->user_id, 'item_id' => (int) $activity->item_id );
			}
			return $rows;
		}
		return array();
	}
	public function query( $query ) {
		if ( false !== strpos( $query, 'UPDATE wp_bp_activity' ) && false !== strpos( $query, 'SET user_id = 0' ) ) {
			$count = 0;
			foreach ( $GLOBALS['act_store'] as $activity ) {
				if ( 'groups' === $activity->component && in_array( $activity->type, array( 'pandatask_board_activity', 'pandatask_task' ), true ) && 0 !== (int) $activity->user_id ) {
					$activity->user_id = 0;
					++$count;
				}
			}
			return $count;
		}
		return 0;
	}
}
/**
 * Activity types a stubbed query names, so the stub filters as SQL would.
 *
 * @param string $query Prepared SQL.
 * @return string[]
 */
function act_query_types( $query ) {
	return array_values( array_filter( array( 'pandatask_board_activity', 'pandatask_task' ), static fn( $type ) => false !== strpos( $query, "'" . $type . "'" ) ) );
}
$GLOBALS['wpdb'] = new ActFakeWpdb();

define( 'DAY_IN_SECONDS', 86400 );
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

use Pandatask\Integration\BuddyPress\BoardActivityProjector;

final class ActBoardEventRepository {
	public $events = array();
	public $tasks = array();
	private $next_id = 1;
	public function addEvent( $board_name, $task, $actor_id, $event_type, $promote = false, array $event_data = array(), $created_at = null, $source_activity_id = null ) {
		$task_id = (int) $task->id;
		$this->tasks[ $board_name ][ $task_id ] = clone $task;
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
			'task_exists' => true,
		);
		$this->events[ $board_name ][] = $event;
		return $event->id;
	}
	public function getBoardEvents( $board_name, $limit = 20 ) { return array_slice( array_reverse( $this->events[ $board_name ] ?? array() ), 0, $limit ); }
	public function getBoardSummary( $board_name ) {
		$summary = array( 'pending' => 0, 'in_progress' => 0, 'open' => 0, 'due_today' => 0, 'overdue' => 0 );
		foreach ( $this->tasks[ $board_name ] ?? array() as $task ) {
			if ( 'done' !== $task->status ) {
				++$summary['open'];
			}
		}
		return $summary;
	}
	public function hasSourceActivity( $activity_id ) { unset( $activity_id ); return false; }
}

$failures = array();
$assert = static function ( $condition, $message ) use ( &$failures ) {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};
$seed_card = static function ( $id, $group_id, $owner_id, $type = 'pandatask_board_activity' ) {
	$GLOBALS['act_store'][ (int) $id ] = (object) array(
		'id'               => (int) $id,
		'user_id'          => (int) $owner_id,
		'component'        => 'groups',
		'type'             => $type,
		'item_id'          => (int) $group_id,
		'secondary_item_id' => 0,
		'action'           => '',
		'content'          => 'Card ' . (int) $id,
		'hide_sitewide'    => 1,
		'date_recorded'    => '2026-08-19 04:00:00',
	);
};

$events    = new ActBoardEventRepository();
$projector = new BoardActivityProjector( $events );

// 1. Creating and promoting a card keeps actor ownership.
$GLOBALS['act_groups'] = array(
	10 => array( 'id' => 10, 'creator_id' => 7 ),
);
$GLOBALS['act_group_members'] = array(
	10 => array(
		7 => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 1 ),
		8 => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 0 ),
	),
);
$task_one = (object) array( 'id' => 243, 'board_name' => 'group_10', 'name' => 'Private task', 'status' => 'pending', 'priority' => 5, 'created_at' => '2026-08-19 04:00:00', 'creator_id' => 8 );
$projector->onTaskCreated( 243, $task_one, 7 );
$created_id = array_key_first( $GLOBALS['act_store'] );
$assert( null !== $created_id && 7 === (int) $GLOBALS['act_store'][ $created_id ]->user_id, 'Creating a card must keep its actor as user_id; got ' . ( null === $created_id ? 'no activity' : (string) $GLOBALS['act_store'][ $created_id ]->user_id ) . '.' );
$before = clone $task_one;
$task_one->status = 'done';
$projector->onTaskChanged( 243, $before, $task_one, array( array( 'field' => 'status', 'from' => 'pending', 'to' => 'done' ) ), 8, '' );
$assert( 8 === (int) $GLOBALS['act_store'][ $created_id ]->user_id, 'A promoting edit by a member must set the card user_id to that member; got ' . (string) $GLOBALS['act_store'][ $created_id ]->user_id . '.' );

// 2. Departure of the owner reassigns by the group role rules.
$GLOBALS['act_store'] = array();
$GLOBALS['act_groups'] = array(
	20 => array( 'id' => 20, 'creator_id' => 11 ),
	21 => array( 'id' => 21, 'creator_id' => 15 ),
	22 => array( 'id' => 22, 'creator_id' => 15 ),
	23 => array( 'id' => 23, 'creator_id' => 7 ),
	24 => array( 'id' => 24, 'creator_id' => 8 ),
);
$GLOBALS['act_group_members'] = array(
	20 => array(
		11 => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 1 ),
		12 => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 1 ),
		7  => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 0 ),
	),
	21 => array(
		4  => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 1 ),
		6  => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 1 ),
		15 => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 0 ),
		7  => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 0 ),
	),
	22 => array(
		3  => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 0 ),
		9  => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 0 ),
		7  => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 0 ),
	),
	23 => array(
		7  => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 0 ),
	),
	24 => array(
		8  => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 0 ),
		9  => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 0 ),
	),
);
$seed_card( 201, 20, 7 );
$seed_card( 202, 21, 7 );
$seed_card( 203, 22, 7 );
$seed_card( 204, 23, 7 );
$seed_card( 205, 24, 8 );
unset( $GLOBALS['act_group_members'][20][7], $GLOBALS['act_group_members'][21][7], $GLOBALS['act_group_members'][22][7], $GLOBALS['act_group_members'][23][7], $GLOBALS['act_group_members'][24][9] );
$GLOBALS['act_cache_calls'] = array();
$projector->scrub_departed_member_activity( 20, 7 );
$assert( 11 === (int) $GLOBALS['act_store'][201]->user_id, 'Departing owner card must go to the group creator when the creator is still an admin; got ' . (string) $GLOBALS['act_store'][201]->user_id . '.' );
$projector->scrub_departed_member_activity( 21, 7 );
$assert( 4 === (int) $GLOBALS['act_store'][202]->user_id, 'Without a creator-admin, a departing owner card must go to the lowest-id admin; got ' . (string) $GLOBALS['act_store'][202]->user_id . '.' );
$projector->scrub_departed_member_activity( 22, 7 );
$assert( 3 === (int) $GLOBALS['act_store'][203]->user_id, 'Without admins, a departing owner card must go to the lowest-id member; got ' . (string) $GLOBALS['act_store'][203]->user_id . '.' );
$projector->scrub_departed_member_activity( 23, 7 );
$assert( 7 === (int) $GLOBALS['act_store'][204]->user_id, 'A card on a group with no remaining members must be left as it is; got ' . (string) $GLOBALS['act_store'][204]->user_id . '.' );
$GLOBALS['act_cache_calls'] = array();
$projector->scrub_departed_member_activity( 24, 9 );
$assert( 8 === (int) $GLOBALS['act_store'][205]->user_id, 'Departure of a non-owner must not change the card owner; got ' . (string) $GLOBALS['act_store'][205]->user_id . '.' );
$assert( array() === $GLOBALS['act_cache_calls'], 'Departure of a non-owner must not clear that card caches.' );
$assert( in_array( array( 'bp_activity_user_7', 'bp_activity' ), $GLOBALS['act_cache_calls'], true ) === false, 'Non-owner departure must not clear the departed user cache for another card.' );
$assert( in_array( array( 'bp_activity_user_11', 'bp_activity' ), $GLOBALS['act_cache_calls'], true ) === false, 'Reassignment cache check should happen on the owner-departure scenarios.' );
$GLOBALS['act_cache_calls'] = array();
$projector->scrub_departed_member_activity( 20, 7 );
$assert( in_array( array( 'bp_activity_user_11', 'bp_activity' ), $GLOBALS['act_cache_calls'], true ) === false, 'Repeating a departure check should not reassign an already-reassigned card.' );

// 3. The one-off pass only touches cards whose owner is no longer a member.
$GLOBALS['act_store'] = array();
$GLOBALS['act_groups'] = array(
	30 => array( 'id' => 30, 'creator_id' => 5 ),
	31 => array( 'id' => 31, 'creator_id' => 9 ),
);
$GLOBALS['act_group_members'] = array(
	30 => array(
		5 => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 1 ),
		6 => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 1 ),
	),
	31 => array(
		4 => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 1 ),
		6 => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 1 ),
		8 => array( 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 0 ),
	),
);
$seed_card( 301, 30, 7 );
$seed_card( 302, 30, 7, 'pandatask_task' );
$seed_card( 303, 31, 8 );
unset( $GLOBALS['act_options']['pandat69_board_activity_author_scrub_v1'] );
$GLOBALS['act_cache_calls'] = array();
$reassigned = $projector->scrub_activity_authors();
$assert( 1 === $reassigned, 'The one-off pass must reassign only board cards whose owner is no longer a member; reassigned ' . (int) $reassigned . '.' );
$assert( 5 === (int) $GLOBALS['act_store'][301]->user_id, 'The one-off pass must reassign current-type cards to the replacement owner.' );
$assert( 7 === (int) $GLOBALS['act_store'][302]->user_id, 'The one-off pass must leave legacy pandatask_task rows with their original author.' );
$assert( 8 === (int) $GLOBALS['act_store'][303]->user_id, 'The one-off pass must not touch a card whose owner is still a member.' );
$assert( '1' === (string) get_option( 'pandat69_board_activity_author_scrub_v1' ), 'The one-off pass must record completion.' );
$assert( in_array( array( 'bp_activity_user_7', 'bp_activity' ), $GLOBALS['act_cache_calls'], true ), 'Reassignment must clear the old owner cache.' );
$assert( in_array( array( 'bp_activity_user_5', 'bp_activity' ), $GLOBALS['act_cache_calls'], true ), 'Reassignment must clear the new owner cache.' );
$again = $projector->scrub_activity_authors();
$assert( 0 === $again, 'The one-off pass must be idempotent; second run reassigned ' . (int) $again . '.' );
$assert( 5 === (int) $GLOBALS['act_store'][301]->user_id && 7 === (int) $GLOBALS['act_store'][302]->user_id && 8 === (int) $GLOBALS['act_store'][303]->user_id, 'A repeated one-off pass must leave every owner unchanged.' );

if ( ! empty( $failures ) ) {
	fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
	exit( 1 );
}

echo "Member departure activity tests passed.\n";

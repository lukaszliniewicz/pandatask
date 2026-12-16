<?php
/**
 * Departure side effects use post-change BuddyPress hooks, run once per
 * group/user per request, and isolate notices and cache invalidation from
 * \Throwable failures.
 *
 * Run with: php tests/member-departure-hooks.php
 */

namespace Pandatask\Infrastructure\Persistence {
	final class DatabaseContext {
		public static function invalidateUserCache( $user_id ) {
			$GLOBALS['h_cache_calls'][] = (int) $user_id;
			if ( ! empty( $GLOBALS['h_throw_cache'] ) ) {
				throw new \RuntimeException( 'cache invalidation failed' );
			}
			return true;
		}
	}

	final class WorkLogShareRepository {
		public static function deleteForUserGroup( $user_id, $group_id ) {
			$GLOBALS['h_worklog_calls'][] = array( (int) $user_id, (int) $group_id );
			if ( ! empty( $GLOBALS['h_throw_worklog'] ) ) {
				throw new \RuntimeException( 'work log delete failed' );
			}
			return true;
		}

		public static function deleteForGroup( $group_id ) {
			$GLOBALS['h_group_worklog_calls'][] = (int) $group_id;
			return true;
		}
	}
}

namespace Pandatask\Integration\BuddyPress {
	final class BuddyPressSupport {
		public static function isLoaded() { return true; }
		public static function isGroupsActive() { return true; }
	}

	require_once dirname( __DIR__ ) . '/src/Integration/BuddyPress/BuddyPressRegistrar.php';
}

namespace {
	$GLOBALS['h_actions']             = array();
	$GLOBALS['h_cache_calls']         = array();
	$GLOBALS['h_worklog_calls']       = array();
	$GLOBALS['h_group_worklog_calls'] = array();
	$GLOBALS['h_transient_deletes']   = array();
	$GLOBALS['h_throw_cache']         = false;
	$GLOBALS['h_throw_notice']        = false;
	$GLOBALS['h_throw_projector']     = false;
	$GLOBALS['h_throw_worklog']       = false;

	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['h_actions'][] = array(
			'hook' => $hook,
			'callback' => $callback,
			'priority' => $priority,
			'args' => $accepted_args,
		);
		return true;
	}

	function delete_transient( $key ) {
		$GLOBALS['h_transient_deletes'][] = (string) $key;
		if ( ! empty( $GLOBALS['h_throw_cache'] ) && 0 === strpos( (string) $key, 'pandat69_writable_boards' ) ) {
			throw new RuntimeException( 'transient delete failed' );
		}
		return true;
	}

	function absint( $value ) { return abs( (int) $value ); }

	// BuddyPress's members table, read the way the registrar reads it.
	$GLOBALS['h_members'] = array();
	function buddypress() {
		return (object) array( 'groups' => (object) array( 'table_name_members' => 'wp_bp_groups_members' ) );
	}
	final class HookTestWpdb {
		public function prepare( $query, ...$args ) {
			return vsprintf( str_replace( '%d', '%d', $query ), $args );
		}
		public function get_var( $query ) {
			if ( preg_match( '/FROM wp_bp_groups_members WHERE group_id = (\d+) AND user_id = (\d+) AND is_confirmed = 1 AND is_banned = 0/', $query, $m ) ) {
				return ! empty( $GLOBALS['h_members'][ (int) $m[1] ][ (int) $m[2] ] ) ? '1' : null;
			}
			return null;
		}
	}
	$GLOBALS['wpdb'] = new HookTestWpdb();

	final class HookTestBoardService {
		public function clearGroupBoardNameCache( $group_id ) { unset( $group_id ); }
		public function clearAllBoardNamesCache() {}
	}
	final class HookTestProjector {
		public function register() {}
		public function scrub_departed_member_activity( $group_id, $user_id ) {
			$GLOBALS['h_projector_calls'][] = array( (int) $group_id, (int) $user_id );
			if ( ! empty( $GLOBALS['h_throw_projector'] ) ) {
				throw new RuntimeException( 'activity scrub failed' );
			}
		}
	}
	final class HookTestNoticeService {
		public function notify_admins( $group_id, $user_id ) {
			$GLOBALS['h_notice_calls'][] = array( (int) $group_id, (int) $user_id );
			if ( ! empty( $GLOBALS['h_throw_notice'] ) ) {
				throw new RuntimeException( 'notice failed' );
			}
		}
	}

	use Pandatask\Integration\BuddyPress\BuddyPressRegistrar;

	$failures = array();
	$assert = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};
	$reset = static function () {
		$GLOBALS['h_actions']             = array();
		$GLOBALS['h_cache_calls']         = array();
		$GLOBALS['h_worklog_calls']       = array();
		$GLOBALS['h_group_worklog_calls'] = array();
		$GLOBALS['h_transient_deletes']   = array();
		$GLOBALS['h_notice_calls']        = array();
		$GLOBALS['h_projector_calls']     = array();
		$GLOBALS['h_throw_cache']         = false;
		$GLOBALS['h_throw_notice']        = false;
		$GLOBALS['h_throw_projector']     = false;
		$GLOBALS['h_throw_worklog']       = false;
		$GLOBALS['h_members']             = array();
	};
	$register = static function () {
		$registrar = new BuddyPressRegistrar( new HookTestBoardService(), new HookTestProjector(), new HookTestNoticeService() );
		$registrar->registerCacheHooks();
		return $registrar;
	};
	// Callbacks run in priority order, as WordPress runs them.
	$dispatch = static function ( $hook, ...$args ) {
		$actions = array_values( array_filter( $GLOBALS['h_actions'], static fn( $action ) => $action['hook'] === $hook ) );
		usort( $actions, static fn( $a, $b ) => $a['priority'] <=> $b['priority'] );
		foreach ( $actions as $action ) {
			call_user_func_array( $action['callback'], array_slice( $args, 0, (int) $action['args'] ) );
		}
	};
	$hooks = static function () {
		$names = array();
		foreach ( $GLOBALS['h_actions'] as $action ) {
			$names[] = $action['hook'];
		}
		return array_values( array_unique( $names ) );
	};

	// 1. Verified post-change hooks replace the premature remove/ban hooks.
	$reset();
	$register();
	$registered = $hooks();
	$assert( in_array( 'groups_member_after_remove', $registered, true ), 'Removal must hook groups_member_after_remove after BP_Groups_Member::remove() succeeds.' );
	$assert( in_array( 'group_member_banned', $registered, true ), 'Banning must hook group_member_banned after groups_ban_member() succeeds.' );
	$assert( in_array( 'groups_member_after_save', $registered, true ), 'Banning via BP_Groups_Member::ban()/WP-CLI must be observed through groups_member_after_save.' );
	$assert( in_array( 'groups_leave_group', $registered, true ), 'Leaving must keep the post-success groups_leave_group hook.' );
	$assert( ! in_array( 'groups_remove_member', $registered, true ), 'The premature groups_remove_member hook must not be registered.' );
	$assert( ! in_array( 'groups_ban_member', $registered, true ), 'The premature groups_ban_member hook must not be registered.' );
	$assert( ! in_array( 'bp_groups_member_after_delete', $registered, true ), 'The failure-prone bp_groups_member_after_delete hook must not drive departure side effects.' );

	// Premature hook dispatch must not trigger side effects.
	$reset();
	$register();
	try {
		$dispatch( 'groups_remove_member', 12, 7 );
		$dispatch( 'groups_ban_member', 12, 7 );
		$dispatch( 'shutdown' );
	} catch ( Throwable $error ) {
		$assert( false, 'Premature hook dispatch must be inert; threw ' . $error->getMessage() . '.' );
	}
	$assert( array() === $GLOBALS['h_notice_calls'] && array() === $GLOBALS['h_cache_calls'] && array() === $GLOBALS['h_worklog_calls'], 'Premature remove/ban hooks must not run departure side effects.' );

	// 2. Removal membership object runs all side effects once per request.
	$reset();
	$register();
	$membership = (object) array( 'group_id' => 12, 'user_id' => 7, 'is_banned' => 0 );
	try {
		$dispatch( 'groups_member_after_remove', $membership );
		$dispatch( 'groups_member_after_remove', $membership );
		$assert( array() === $GLOBALS['h_notice_calls'] && array() === $GLOBALS['h_worklog_calls'] && array() === $GLOBALS['h_projector_calls'], 'Departure side effects other than cache invalidation must wait for the end of the request.' );
		$dispatch( 'shutdown' );
	} catch ( Throwable $error ) {
		$assert( false, 'Post-removal hook threw: ' . $error->getMessage() );
	}
	$assert( array( array( 12, 7 ) ) === $GLOBALS['h_notice_calls'], 'Post-removal hook must notify admins once with group and user IDs; got ' . json_encode( $GLOBALS['h_notice_calls'] ) . '.' );
	$assert( array( array( 7, 12 ) ) === $GLOBALS['h_worklog_calls'], 'Post-removal hook must delete the work-log share once; got ' . json_encode( $GLOBALS['h_worklog_calls'] ) . '.' );
	$assert( array( 7 ) === $GLOBALS['h_cache_calls'], 'Post-removal hook must invalidate the user cache once; got ' . json_encode( $GLOBALS['h_cache_calls'] ) . '.' );
	$assert( array( array( 12, 7 ) ) === $GLOBALS['h_projector_calls'], 'Post-removal hook must scrub the departed actor from the board activity card.' );

	// 3. Leave then a lower-level removal hook for the same group/user is deduplicated.
	$reset();
	$register();
	try {
		$dispatch( 'groups_leave_group', 12, 7, new stdClass() );
		$dispatch( 'groups_member_after_remove', $membership );
		$dispatch( 'groups_member_after_remove', $membership );
		$dispatch( 'shutdown' );
	} catch ( Throwable $error ) {
		$assert( false, 'Leave/post-remove duplicate hook threw: ' . $error->getMessage() );
	}
	$assert( array( array( 12, 7 ) ) === $GLOBALS['h_notice_calls'], 'Leave and post-remove hooks for the same group/user must notify admins once; got ' . json_encode( $GLOBALS['h_notice_calls'] ) . '.' );
	$assert( array( 7 ) === $GLOBALS['h_cache_calls'], 'Leave and post-remove hooks for the same group/user must invalidate the cache once.' );
	$assert( array( array( 7, 12 ) ) === $GLOBALS['h_worklog_calls'], 'Leave and post-remove hooks for the same group/user must delete the share once.' );
	$assert( array( array( 12, 7 ) ) === $GLOBALS['h_projector_calls'], 'Leave and post-remove hooks for the same group/user must scrub the activity actor once.' );

	// 4. Ban hooks swap args correctly, deduplicate wrapper + CLI paths, and
	// ignore non-ban membership saves.
	$reset();
	$register();
	try {
		$dispatch( 'groups_member_after_save', (object) array( 'group_id' => 12, 'user_id' => 8, 'is_banned' => 1 ) );
		$dispatch( 'group_member_banned', 8, 12 );
		$dispatch( 'groups_member_after_save', (object) array( 'group_id' => 12, 'user_id' => 9, 'is_banned' => 0 ) );
		$dispatch( 'shutdown' );
	} catch ( Throwable $error ) {
		$assert( false, 'Ban hook dispatch threw: ' . $error->getMessage() );
	}
	$assert( array( array( 12, 8 ) ) === $GLOBALS['h_notice_calls'], 'Ban hooks must notify admins once with (group_id, user_id); got ' . json_encode( $GLOBALS['h_notice_calls'] ) . '.' );
	$assert( array( array( 8, 12 ) ) === $GLOBALS['h_worklog_calls'], 'Ban hooks must delete the work-log share once; got ' . json_encode( $GLOBALS['h_worklog_calls'] ) . '.' );
	$assert( array( 8 ) === $GLOBALS['h_cache_calls'], 'Ban hooks must invalidate only the banned user once; got ' . json_encode( $GLOBALS['h_cache_calls'] ) . '.' );
	$assert( array( array( 12, 8 ) ) === $GLOBALS['h_projector_calls'], 'Ban hooks must scrub the banned actor once.' );

	// 5. Failed deletion marker and non-ban saves have no departure side effects.
	$reset();
	$register();
	try {
		$dispatch( 'bp_groups_member_after_delete', 7, 12 );
		$dispatch( 'groups_member_after_save', (object) array( 'group_id' => 12, 'user_id' => 7, 'is_banned' => 0 ) );
		$dispatch( 'shutdown' );
	} catch ( Throwable $error ) {
		$assert( false, 'Failed deletion/ban dispatch threw: ' . $error->getMessage() );
	}
	$assert( array() === $GLOBALS['h_notice_calls'] && array() === $GLOBALS['h_cache_calls'] && array() === $GLOBALS['h_worklog_calls'] && array() === $GLOBALS['h_projector_calls'], 'Failed deletion markers and ordinary non-ban saves must not trigger departure side effects.' );

	// 6. Notices, cache invalidation and activity scrubbing isolate \Throwable failures.
	foreach ( array( 'h_throw_notice', 'h_throw_cache', 'h_throw_projector' ) as $throw_flag ) {
		$reset();
		$GLOBALS[ $throw_flag ] = true;
		$register();
		try {
			$dispatch( 'groups_member_after_remove', $membership );
			$dispatch( 'shutdown' );
		} catch ( Throwable $error ) {
			$assert( false, $throw_flag . ' must not escape the departure hook; got ' . get_class( $error ) . ': ' . $error->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test failure output text only.
		}
		$assert( array( array( 12, 7 ) ) === $GLOBALS['h_notice_calls'], $throw_flag . ' must not prevent the admin notice from running; got ' . json_encode( $GLOBALS['h_notice_calls'] ) . '.' );
		$assert( array( 7 ) === $GLOBALS['h_cache_calls'], $throw_flag . ' must not prevent cache invalidation from running; got ' . json_encode( $GLOBALS['h_cache_calls'] ) . '.' );
		$assert( array( array( 7, 12 ) ) === $GLOBALS['h_worklog_calls'], $throw_flag . ' must not prevent work-log share cleanup from running.' );
		$assert( array( array( 12, 7 ) ) === $GLOBALS['h_projector_calls'], $throw_flag . ' must not prevent activity scrubbing from running.' );
		$assert( in_array( 'pandat69_writable_boards_v2_7', $GLOBALS['h_transient_deletes'], true ), $throw_flag . ' must still attempt writable-board cache invalidation.' );
	}

	// 7. A host plugin that keeps subgroup memberships in step with their
	// parent groups can handle the same hooks at a later priority (20 here)
	// and put a member straight back while they still hold another grant, by
	// saving a new BP_Groups_Member (groups_member_after_save, confirmed, not
	// banned).
	$hierarchy_readd = static function ( $group_id, $user_id ) use ( &$dispatch ) {
		$GLOBALS['h_members'][ $group_id ][ $user_id ] = true;
		$dispatch( 'groups_member_after_save', (object) array( 'group_id' => $group_id, 'user_id' => $user_id, 'is_confirmed' => 1, 'is_banned' => 0 ) );
	};

	// 7a. BuddyPress removal of a member who still has an inherited grant.
	$reset();
	$register();
	$GLOBALS['h_members'][12][7] = true;
	add_action( 'groups_member_after_remove', static function ( $member ) use ( $hierarchy_readd ) { $hierarchy_readd( (int) $member->group_id, (int) $member->user_id ); }, 20, 1 );
	try {
		unset( $GLOBALS['h_members'][12][7] ); // BP_Groups_Member::remove() deletes the row first.
		$dispatch( 'groups_member_after_remove', $membership );
		$dispatch( 'shutdown' );
	} catch ( Throwable $error ) {
		$assert( false, 'Hierarchy re-add after removal threw: ' . $error->getMessage() );
	}
	$assert( array() === $GLOBALS['h_worklog_calls'], 'A member the hierarchy puts back in the same request must keep their work-log share; got ' . json_encode( $GLOBALS['h_worklog_calls'] ) . '.' );
	$assert( array() === $GLOBALS['h_notice_calls'], 'A member the hierarchy puts back must not be reported to admins as departed.' );
	$assert( array() === $GLOBALS['h_projector_calls'], 'A member the hierarchy puts back must keep their activity card.' );

	// 7b. Leaving a subgroup the member also inherits: the hierarchy re-adds on bp_groups_member_after_delete.
	$reset();
	$register();
	add_action( 'bp_groups_member_after_delete', static function ( $user_id, $group_id ) use ( $hierarchy_readd ) { $hierarchy_readd( (int) $group_id, (int) $user_id ); }, 20, 2 );
	try {
		$dispatch( 'bp_groups_member_after_delete', 7, 12 );
		$dispatch( 'groups_leave_group', 12, 7 );
		$dispatch( 'shutdown' );
	} catch ( Throwable $error ) {
		$assert( false, 'Hierarchy re-add after leave threw: ' . $error->getMessage() );
	}
	$assert( array() === $GLOBALS['h_worklog_calls'] && array() === $GLOBALS['h_notice_calls'] && array() === $GLOBALS['h_projector_calls'], 'Leaving a group the member still inherits must change nothing at the end of the request.' );

	// 7c. A reconcile pass that removes a member with no grant left
	// (remove_effective_membership_silently, BP_Groups_Member::remove()) is a real departure.
	$reset();
	$register();
	try {
		$dispatch( 'groups_member_after_remove', (object) array( 'group_id' => 14, 'user_id' => 7, 'is_banned' => 0 ) );
		$dispatch( 'shutdown' );
	} catch ( Throwable $error ) {
		$assert( false, 'Silent hierarchy removal threw: ' . $error->getMessage() );
	}
	$assert( array( array( 7, 14 ) ) === $GLOBALS['h_worklog_calls'] && array( array( 14, 7 ) ) === $GLOBALS['h_notice_calls'] && array( array( 14, 7 ) ) === $GLOBALS['h_projector_calls'], 'A silent hierarchy removal with no re-add must run every departure side effect once; got ' . json_encode( array( $GLOBALS['h_worklog_calls'], $GLOBALS['h_notice_calls'], $GLOBALS['h_projector_calls'] ) ) . '.' );

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "Member departure hook tests passed.\n";
}

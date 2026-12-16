<?php
/**
 * I-16 / C-12: turning a group's shared work logs off hides the surface
 * but keeps members' sharing grants dormant; turning it back on restores
 * exactly the logs that were shared, with no fresh consent round.
 *
 * Run with: php tests/group-work-log-grants.php
 */

namespace Pandatask\Infrastructure\Persistence {
	final class DatabaseContext {
		public static function getDbPrefix() { return 'wp_'; }
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__ ) . '/' );
	}

	class WP_Error {
		private $code;
		private $data;
		public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; $this->data = $data; }
		public function get_error_code() { return $this->code; }
		public function get_error_data() { return $this->data; }
	}

	class BP_Group_Extension {
		public $slug;
		public function init( $args ) { $this->slug = $args['slug'] ?? null; }
	}

	final class GrantsFakeWpdb {
		public $grants = array(
			array( 'id' => 1, 'user_id' => 7, 'group_id' => 42 ),
			array( 'id' => 2, 'user_id' => 8, 'group_id' => 42 ),
		);
		public $delete_calls = array();
		private $last_args = array();

		public function prepare( $sql, ...$args ) {
			$this->last_args = $args;
			return $sql;
		}

		public function get_var( $sql ) {
			unset( $sql );
			list( $user_id, $group_id ) = $this->last_args;
			foreach ( $this->grants as $grant ) {
				if ( $grant['user_id'] === (int) $user_id && $grant['group_id'] === (int) $group_id ) {
					return (string) $grant['id'];
				}
			}
			return null;
		}

		public function delete( $table, $where, $formats = null ) {
			unset( $formats );
			$this->delete_calls[] = array( 'table' => $table, 'where' => $where );
			$before = count( $this->grants );
			$this->grants = array_values(
				array_filter(
					$this->grants,
					static function ( $grant ) use ( $where ) {
						foreach ( $where as $key => $value ) {
							if ( (int) $grant[ $key ] !== (int) $value ) {
								return true;
							}
						}
						return false;
					}
				)
			);
			return count( $this->grants ) !== $before;
		}
	}

	$GLOBALS['wpdb'] = new GrantsFakeWpdb();
	$GLOBALS['grants_group_meta'] = array( 42 => array( 'pandat69_work_logs_enabled' => '1' ) );

	function __( $text, $domain = null ) { unset( $domain ); return $text; }
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function absint( $value ) { return abs( (int) $value ); }
	function get_option( $key, $default = false ) { unset( $key ); return $default; }
	function apply_filters( $tag, $value ) { unset( $tag ); return $value; }
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { unset( $hook, $callback, $priority, $accepted_args ); return true; }
	function check_admin_referer( $action ) { unset( $action ); return true; }
	function bp_is_item_admin() { return true; }
	function bp_is_item_mod() { return false; }
	function bp_get_current_group_id() { return 42; }
	function groups_get_current_group() { return (object) array( 'id' => 42, 'slug' => 'example-group' ); }
	function groups_update_groupmeta( $group_id, $key, $value ) {
		$GLOBALS['grants_group_meta'][(int) $group_id][ $key ] = (string) $value;
		return true;
	}
	function groups_get_groupmeta( $group_id, $key, $single = true ) {
		unset( $single );
		return $GLOBALS['grants_group_meta'][(int) $group_id][ $key ] ?? '';
	}
	function groups_is_user_member( $user_id, $group_id ) {
		return in_array( (int) $user_id, array( 7, 8 ), true ) && 42 === (int) $group_id;
	}
	function groups_is_user_admin( $user_id, $group_id ) { unset( $user_id, $group_id ); return false; }
	function groups_is_user_mod( $user_id, $group_id ) { unset( $user_id, $group_id ); return false; }
	function bp_core_add_message( $message, $type = 'success' ) { unset( $message, $type ); }
	function trailingslashit( $value ) { return rtrim( (string) $value, '/' ) . '/'; }
	function bp_core_redirect( $url ) { throw new RuntimeException( 'redirect:' . $url ); }
	function get_current_user_id() { return 7; }
	function is_user_logged_in() { return true; }
	function user_can( $user_id, $capability ) { unset( $user_id, $capability ); return false; }

	require_once dirname( __DIR__ ) . '/src/Application/Settings/FeatureSettings.php';
	require_once dirname( __DIR__ ) . '/src/Application/Security/WorkLogShareAccessPolicy.php';
	require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/WorkLogShareRepository.php';
	require_once dirname( __DIR__ ) . '/src/Integration/BuddyPress/BuddyPressSupport.php';
	require_once dirname( __DIR__ ) . '/src/Integration/BuddyPress/GroupWorkLogsExtension.php';

	$extension  = new \Pandatask\Integration\BuddyPress\GroupWorkLogsExtension();
	$repository = new \Pandatask\Infrastructure\Persistence\WorkLogShareRepository();
	$policy     = new \Pandatask\Application\Security\WorkLogShareAccessPolicy( $repository );

	$failures = array();
	$assert = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};

	$save_with = static function ( $extension, $post ) {
		$_POST = $post;
		try {
			$extension->edit_screen_save( 42 );
		} catch ( RuntimeException $redirect ) {
			unset( $redirect );
		}
	};

	$assert( $repository->hasGrant( 7, 42 ), 'Fixture grant must exist before toggling.' );
	$assert( true === $policy->hasValidGrant( 7, 42 ), 'Grant must be valid while the surface is on.' );

	// Off: the meta flips, no grant row is deleted, and the grant is dormant.
	$save_with( $extension, array( 'save' => '1' ) );
	$assert( '0' === (string) groups_get_groupmeta( 42, 'pandat69_work_logs_enabled', true ), 'Toggling off must store the off state.' );
	$assert( array() === $GLOBALS['wpdb']->delete_calls, 'Toggling off must not delete any sharing grants.' );
	$assert( $repository->hasGrant( 7, 42 ) && $repository->hasGrant( 8, 42 ), 'Grants must survive the toggle off.' );
	$assert( false === $policy->hasValidGrant( 7, 42 ), 'Grants must be dormant while the surface is off.' );

	// On again: the same grants are immediately valid, untouched.
	$save_with( $extension, array( 'save' => '1', 'pandat69_work_logs_enabled' => '1' ) );
	$assert( '1' === (string) groups_get_groupmeta( 42, 'pandat69_work_logs_enabled', true ), 'Toggling back on must store the on state.' );
	$assert( array() === $GLOBALS['wpdb']->delete_calls, 'Toggling back on must not delete any sharing grants.' );
	$assert( $repository->hasGrant( 7, 42 ) && $repository->hasGrant( 8, 42 ), 'Grants must still be intact after the round trip.' );
	$assert( true === $policy->hasValidGrant( 7, 42 ), 'Grants must be valid again once the surface is back on.' );

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "Group work-log dormant grants tests passed.\n";
}

<?php
/**
 * Protected attachment public copies: status on the task response, removal
 * only when nothing else references the Media Library original, and a
 * 409 with reasons otherwise.
 *
 * Run with: php tests/public-copy-removal.php
 */

namespace Pandatask\Infrastructure\Persistence {
	final class TaskRepository {
		public function findById( $id ) {
			return $GLOBALS['pc_tasks'][ $id ] ?? null;
		}
	}
}

namespace Pandatask\Application\Security {
	final class BoardAccessPolicy {
		public function canReadBoard( $board_name, $user_id ) {
			return true;
		}
	}
	final class TaskAccessPolicy {
		public function canUpdateTask( $task_id, $user_id = null ) {
			if ( in_array( (int) $task_id, $GLOBALS['pc_can_update'] ?? array(), true ) ) {
				return true;
			}
			return new \WP_Error( 'rest_forbidden', 'You do not have permission.', array( 'status' => 403 ) );
		}
	}
}

namespace {
	use Pandatask\Infrastructure\Media\ProtectedAttachmentService;

	final class WP_Error {
		private $code;
		private $message;
		private $data;
		public function __construct( $code, $message = '', $data = null ) {
			$this->code = $code;
			$this->message = $message;
			$this->data = $data;
		}
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
	final class WP_REST_Request implements ArrayAccess {
		private $params;
		public function __construct( $params = array() ) { $this->params = $params; }
		public function get_param( $key ) { return $this->params[ $key ] ?? null; }
		public function get_header( $header ) { unset( $header ); return ''; }
		public function offsetExists( mixed $offset ): bool { return isset( $this->params[ $offset ] ); }
		public function offsetGet( mixed $offset ): mixed { return $this->params[ $offset ] ?? null; }
		public function offsetSet( mixed $offset, mixed $value ): void { $this->params[ $offset ] = $value; }
		public function offsetUnset( mixed $offset ): void { unset( $this->params[ $offset ] ); }
	}

	function __( $message, $domain = null ) { unset( $domain ); return $message; }
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function get_option( $key, $default = array() ) { return $GLOBALS['pc_options'][ $key ] ?? $default; }
	function update_option( $key, $value, $autoload = false ) { $GLOBALS['pc_options'][ $key ] = $value; return true; }
	function delete_option( $key ) { unset( $GLOBALS['pc_options'][ $key ] ); return true; }
	function get_attached_file( $id ) { return $GLOBALS['pc_sources'][ $id ] ?? false; }
	function get_post_type( $id ) { return isset( $GLOBALS['pc_posts'][ $id ] ) ? $GLOBALS['pc_posts'][ $id ]['type'] : false; }
	function wp_get_attachment_url( $id ) { return $GLOBALS['pc_posts'][ $id ]['url'] ?? false; }
	function wp_delete_attachment( $id, $force_delete = false ) {
		unset( $force_delete );
		$GLOBALS['pc_deleted_attachments'][] = (int) $id;
		$source = $GLOBALS['pc_sources'][ $id ] ?? null;
		if ( $source && is_file( $source ) ) {
			unlink( $source );
		}
		unset( $GLOBALS['pc_posts'][ $id ] );
		return true;
	}
	function get_current_user_id() { return (int) ( $GLOBALS['pc_current_user'] ?? 0 ); }
	function get_post_field( $field, $post_id ) { return 'post_author' === $field ? (int) ( $GLOBALS['pc_posts'][ (int) $post_id ]['author'] ?? 0 ) : ''; }
	function current_user_can( $capability, ...$args ) { return 'delete_post' === $capability && in_array( (int) ( $args[0] ?? 0 ), $GLOBALS['pc_can_delete_post'] ?? array(), true ); }
	function user_can( $user_id, $capability, ...$args ) { unset( $user_id ); return 'delete_post' === $capability && in_array( (int) ( $args[0] ?? 0 ), $GLOBALS['pc_can_delete_post'] ?? array(), true ); }
	function apply_filters( $name, $value ) { unset( $name ); return $value; }
	function wp_normalize_path( $path ) { return str_replace( '\\', '/', $path ); }
	function wp_get_upload_dir() { return array( 'basedir' => ABSPATH . 'uploads', 'error' => false ); }
	function trailingslashit( $path ) { return rtrim( $path, '/' ) . '/'; }
	function wp_mkdir_p( $path ) { return is_dir( $path ) || mkdir( $path, 0755, true ); }
	function wp_generate_password( $length, $special = false, $extra = false ) {
		unset( $length, $special, $extra );
		return 'fixture' . ++$GLOBALS['pc_key_count'];
	}
	function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
	function sanitize_file_name( $value ) { return preg_replace( '/[^A-Za-z0-9._-]/', '', $value ); }
	function get_post_mime_type( $id ) { unset( $id ); return 'text/plain'; }
	function wp_basename( $path ) { return basename( $path ); }
	function size_format( $size ) { return (string) $size; }
	function wp_salt( $scheme = '' ) { unset( $scheme ); return 'fixture-salt'; }
	function wp_create_nonce( $action ) { unset( $action ); return 'fixture-nonce'; }
	function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( $path, '/' ); }
	function add_query_arg( $args, $url = null ) {
		if ( is_array( $args ) ) {
			$pairs = array();
			foreach ( $args as $key => $value ) {
				$pairs[] = rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
			}
			return ( $url ?? '' ) . ( false === strpos( (string) $url, '?' ) ? '?' : '&' ) . implode( '&', $pairs );
		}
		return $url;
	}
	function add_action() {}
	function register_rest_route( $namespace, $route, $args ) {
		$GLOBALS['pc_routes'][] = array( $namespace, $route, $args );
	}

	final class PcWpdb {
		public $prefix = 'wp_';
		public $posts = 'wp_posts';
		public $postmeta = 'wp_postmeta';
		public $options = 'wp_options';
		public function prepare( $query, ...$args ) {
			foreach ( $args as $arg ) {
				$replacement = is_numeric( $arg ) ? (string) (int) $arg : "'" . addslashes( (string) $arg ) . "'";
				$query = preg_replace( '/%[sd]/', $replacement, $query, 1 );
			}
			return $query;
		}
		public function esc_like( $value ) { return addcslashes( (string) $value, '_%\\' ); }
		public function get_results( $query ) {
			if ( false !== strpos( $query, 'wp_pandat69_tasks' ) && false !== strpos( $query, 'attachment_post_id' ) && false !== strpos( $query, 'SELECT id' ) ) {
				preg_match( '/attachment_post_id = (\d+)/', $query, $m );
				$rows = array();
				foreach ( $GLOBALS['pc_tasks'] as $task ) {
					if ( (int) $task->attachment_post_id === (int) $m[1] ) {
						$rows[] = (object) array( 'id' => (int) $task->id );
					}
				}
				return $rows;
			}
			return array();
		}
		public function get_var( $query ) {
			if ( false !== strpos( $query, 'wp_pandat69_tasks' ) && preg_match( '/attachment_post_id = (\d+) AND id <> (\d+)/', $query, $m ) ) {
				$count = 0;
				foreach ( $GLOBALS['pc_tasks'] as $task ) {
					if ( (int) $task->attachment_post_id === (int) $m[1] && (int) $task->id !== (int) $m[2] ) {
						++$count;
					}
				}
				return (string) $count;
			}
			if ( false !== strpos( $query, 'wp_postmeta' ) ) {
				preg_match( "/meta_value = '?([^' ]+)'? AND post_id <> (\d+)/", $query, $m );
				$count = 0;
				foreach ( $GLOBALS['pc_postmeta'] as $row ) {
					if ( (string) $row['meta_value'] === $m[1] && (int) $row['post_id'] !== (int) $m[2] ) {
						++$count;
					}
				}
				return (string) $count;
			}
			if ( preg_match( "/FROM wp_pandat69_notes/", $query ) ) {
				$count = 0;
				foreach ( $GLOBALS['pc_notes'] as $note ) {
					if ( false !== strpos( (string) $note, $GLOBALS['pc_probe_url'] ) ) {
						++$count;
					}
				}
				return (string) $count;
			}
			if ( false !== strpos( $query, 'wp_posts' ) ) {
				$count = 0;
				foreach ( $GLOBALS['pc_content_posts'] as $post ) {
					if ( false !== strpos( (string) $post, $GLOBALS['pc_probe_url'] ) ) {
						++$count;
					}
				}
				return (string) $count;
			}
			return null;
		}
		public function get_col( $query ) {
			if ( false !== strpos( $query, 'attachment_post_id' ) ) {
				$rows = $this->get_results( $query );
				return array_map( static function ( $row ) {
					return (int) $row->id;
				}, $rows );
			}
			return array();
		}
	}

	function pc_assert( $condition, $message ) {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
	}
	function pc_remove_tree( $path ) {
		if ( ! is_dir( $path ) ) {
			return;
		}
		foreach ( scandir( $path ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$child = $path . '/' . $entry;
			if ( is_dir( $child ) ) {
				pc_remove_tree( $child );
			} else {
				unlink( $child );
			}
		}
		rmdir( $path );
	}
	function pc_task( $id, $attachment_id ) {
		return (object) array(
			'id' => $id,
			'board_name' => 'user_8',
			'attachment_type' => 'file',
			'attachment_post_id' => $attachment_id,
			'attachment_filename' => 'private.txt',
			'creator_id' => 8,
			'assigned_user_ids' => array(),
			'supervisor_user_ids' => array(),
		);
	}

	$scratch = sys_get_temp_dir() . '/pandatask-public-copy-' . bin2hex( random_bytes( 8 ) );
	mkdir( $scratch, 0700 );
	mkdir( $scratch . '/public', 0755 );
	define( 'ABSPATH', $scratch . '/public/' );
	define( 'PANDATASK_PROTECTED_MEDIA_DIR', $scratch . '/protected' );

	$GLOBALS['pc_options'] = array();
	$GLOBALS['pc_tasks'] = array();
	$GLOBALS['pc_sources'] = array();
	$GLOBALS['pc_posts'] = array();
	$GLOBALS['pc_content_posts'] = array();
	$GLOBALS['pc_postmeta'] = array();
	$GLOBALS['pc_notes'] = array();
	$GLOBALS['pc_deleted_attachments'] = array();
	$GLOBALS['pc_routes'] = array();
	$GLOBALS['pc_can_update'] = array();
	$GLOBALS['pc_current_user'] = 8;
	$GLOBALS['pc_key_count'] = 0;
	$GLOBALS['pc_probe_url'] = 'https://example.test/wp-content/uploads/private.txt';
	$GLOBALS['wpdb'] = new PcWpdb();

	$source = $scratch . '/source.txt';
	file_put_contents( $source, 'private fixture' );
	$GLOBALS['pc_sources'][9] = $source;
	$GLOBALS['pc_posts'][9] = array( 'type' => 'attachment', 'url' => $GLOBALS['pc_probe_url'], 'author' => 8 );

	require_once dirname( __DIR__ ) . '/src/Infrastructure/Media/ProtectedAttachmentService.php';

	try {
		$GLOBALS['pc_tasks'][1] = pc_task( 1, 9 );
		$sync = ProtectedAttachmentService::syncTask( 1 );
		pc_assert( ! is_wp_error( $sync ) && true === $sync['protected'], 'Sync did not protect the attachment.' );
		pc_assert( isset( $sync['public_copy'] ) && true === $sync['public_copy']['exists'], 'Sync result did not report the public copy.' );

		$prepared = ProtectedAttachmentService::prepareTask( clone $GLOBALS['pc_tasks'][1], 8 );
		pc_assert( isset( $prepared->public_copy ), 'Task response has no public_copy field.' );
		pc_assert( true === $prepared->public_copy['exists'] && true === $prepared->public_copy['removable'], 'Public copy was not removable while unreferenced.' );
		pc_assert( true === $prepared->attachment_public_source_retained, 'Existing retained flag changed.' );

		// Route and permission: DELETE /attachments/{id}/public-copy.
		$GLOBALS['pc_routes'] = array();
		ProtectedAttachmentService::registerRoutes();
		$delete_route = null;
		foreach ( $GLOBALS['pc_routes'] as $route ) {
			if ( '/attachments/(?P<id>\\d+)/public-copy' === $route[1] ) {
				$delete_route = $route;
			}
		}
		pc_assert( null !== $delete_route, 'Public-copy DELETE route is not registered.' );
		pc_assert( 'pandatask/v1' === $delete_route[0], 'Public-copy route is outside pandatask/v1.' );
		$methods = $delete_route[2]['methods'] ?? array();
		pc_assert( in_array( 'DELETE', (array) $methods, true ), 'Public-copy route is not a DELETE route.' );

		$request = new WP_REST_Request( array( 'id' => 9 ) );
		$state_before = array( $GLOBALS['pc_options'], $GLOBALS['pc_deleted_attachments'], array_keys( $GLOBALS['pc_posts'] ) );
		$not_found    = static function ( $result ) {
			return is_wp_error( $result )
				&& 'pandatask_attachment_not_found' === $result->get_error_code()
				&& 404 === (int) ( $result->get_error_data()['status'] ?? 0 );
		};

		// Anonymous: 401 before any lookup, for a task attachment and for an unknown ID alike.
		$GLOBALS['pc_current_user'] = 0;
		$GLOBALS['pc_can_update']   = array( 1 );
		foreach ( array( 9, 777 ) as $probe_id ) {
			$anonymous = ProtectedAttachmentService::checkPublicCopyPermission( new WP_REST_Request( array( 'id' => $probe_id ) ) );
			pc_assert( is_wp_error( $anonymous ) && 'rest_not_logged_in' === $anonymous->get_error_code() && 401 === (int) ( $anonymous->get_error_data()['status'] ?? 0 ), "Anonymous request for attachment {$probe_id} did not answer 401 rest_not_logged_in." );
		}
		$anonymous = ProtectedAttachmentService::handlePublicCopyRemoval( $request );
		pc_assert( is_wp_error( $anonymous ) && 'rest_not_logged_in' === $anonymous->get_error_code(), 'Anonymous removal callback did not refuse with 401.' );
		$GLOBALS['pc_current_user'] = 8;

		// Signed in without update rights: the same 404 as a non-task attachment.
		$GLOBALS['pc_can_update'] = array();
		$denied = ProtectedAttachmentService::checkPublicCopyPermission( $request );
		pc_assert( $not_found( $denied ), 'A member without update rights did not get the uniform 404.' );
		$unknown = ProtectedAttachmentService::checkPublicCopyPermission( new WP_REST_Request( array( 'id' => 777 ) ) );
		pc_assert( $not_found( $unknown ), 'A non-task attachment did not answer 404.' );
		pc_assert( $denied->get_error_message() === $unknown->get_error_message(), 'The refusal and the not-found answers differ, so a member could tell them apart.' );
		$GLOBALS['pc_can_update'] = array( 99 );
		pc_assert( $not_found( ProtectedAttachmentService::checkPublicCopyPermission( $request ) ), 'Update rights on an unrelated task allowed the route.' );

		// A non-positive ID is still a 400 for a signed-in member.
		$invalid = ProtectedAttachmentService::checkPublicCopyPermission( new WP_REST_Request( array( 'id' => 0 ) ) );
		pc_assert( is_wp_error( $invalid ) && 400 === (int) ( $invalid->get_error_data()['status'] ?? 0 ), 'A non-positive attachment ID did not answer 400.' );

		pc_assert( $state_before === array( $GLOBALS['pc_options'], $GLOBALS['pc_deleted_attachments'], array_keys( $GLOBALS['pc_posts'] ) ), 'A refused request changed stored state.' );
		$GLOBALS['pc_can_update'] = array( 1 );
		pc_assert( true === ProtectedAttachmentService::checkPublicCopyPermission( $request ), 'Permission callback denied a user who can update the owning task.' );

		// Another task references the same original.
		$GLOBALS['pc_tasks'][2] = pc_task( 2, 9 );
		$result = ProtectedAttachmentService::removePublicCopy( 9, 1 );
		pc_assert( is_wp_error( $result ) && 409 === (int) ( $result->get_error_data()['status'] ?? 0 ), 'Removal with another task reference did not answer 409.' );
		pc_assert( in_array( 'other_task', $result->get_error_data()['reasons'] ?? array(), true ), '409 reasons did not name the other task.' );
		pc_assert( 0 === count( $GLOBALS['pc_deleted_attachments'] ) && isset( $GLOBALS['pc_posts'][9] ), 'Refused removal deleted the Media Library original.' );
		unset( $GLOBALS['pc_tasks'][2] );

		// Another post embeds the original.
		$GLOBALS['pc_content_posts'] = array( 'See <img src="' . $GLOBALS['pc_probe_url'] . '">' );
		$result = ProtectedAttachmentService::removePublicCopy( 9, 1 );
		pc_assert( is_wp_error( $result ) && in_array( 'other_post', $result->get_error_data()['reasons'] ?? array(), true ), 'Removal with a referencing post was not refused as other_post.' );
		$GLOBALS['pc_content_posts'] = array();

		// Another post uses it as featured-image style meta.
		$GLOBALS['pc_postmeta'] = array( array( 'post_id' => 44, 'meta_value' => '9' ) );
		$result = ProtectedAttachmentService::removePublicCopy( 9, 1 );
		pc_assert( is_wp_error( $result ) && in_array( 'other_post', $result->get_error_data()['reasons'] ?? array(), true ), 'Removal with referencing post meta was not refused.' );
		$GLOBALS['pc_postmeta'] = array();

		// A note embeds the original.
		$GLOBALS['pc_notes'] = array( 'Note with ' . $GLOBALS['pc_probe_url'] );
		$result = ProtectedAttachmentService::removePublicCopy( 9, 1 );
		pc_assert( is_wp_error( $result ) && in_array( 'note', $result->get_error_data()['reasons'] ?? array(), true ), 'Removal with a referencing note was not refused as note.' );
		$GLOBALS['pc_notes'] = array();

		// Unreferenced: removal deletes the original and updates the registry.
		pc_assert( is_file( $source ), 'Protected source fixture vanished before removal.' );
		$result = ProtectedAttachmentService::removePublicCopy( 9, 1 );
		pc_assert( ! is_wp_error( $result ) && true === ( $result['removed'] ?? false ), 'Unreferenced public copy was not removed.' );
		pc_assert( array( 9 ) === $GLOBALS['pc_deleted_attachments'], 'Removal did not delete attachment 9 exactly once.' );
		pc_assert( ! isset( $GLOBALS['pc_posts'][9] ), 'Removal left the Media Library post behind.' );
		pc_assert( false === ( $result['public_copy']['exists'] ?? true ), 'Removal result still reports a public copy.' );

		$prepared = ProtectedAttachmentService::prepareTask( clone $GLOBALS['pc_tasks'][1], 8 );
		pc_assert( false === $prepared->public_copy['exists'] && false === $prepared->public_copy['removable'], 'Task still reports a removable public copy after removal.' );
		pc_assert( false === $prepared->attachment_public_source_retained, 'Retained flag did not clear after removal.' );

		// A later sync keeps the recorded removal instead of reviving the copy.
		$sync = ProtectedAttachmentService::syncTask( 1 );
		pc_assert( ! is_wp_error( $sync ), 'Sync after removal failed.' );
		$registry = $GLOBALS['pc_options'][ ProtectedAttachmentService::OPTION_PREFIX . '1' ] ?? array();
		pc_assert( true === ( $registry['public_removed'] ?? false ), 'Sync revived a removed public copy.' );

		// REST callback end to end for a second attachment.
		$source2 = $scratch . '/source2.txt';
		file_put_contents( $source2, 'second fixture' );
		$GLOBALS['pc_sources'][10] = $source2;
		$GLOBALS['pc_posts'][10] = array( 'type' => 'attachment', 'url' => 'https://example.test/wp-content/uploads/second.txt' );
		$GLOBALS['pc_probe_url'] = 'https://example.test/wp-content/uploads/second.txt';
		$GLOBALS['pc_tasks'][3] = pc_task( 3, 10 );
		ProtectedAttachmentService::syncTask( 3 );
		$GLOBALS['pc_can_update'] = array( 3 );

		// Updating the task is not enough to delete someone else's original.
		$GLOBALS['pc_posts'][10]['author'] = 4242;
		$deleted_before = $GLOBALS['pc_deleted_attachments'];
		$refused = ProtectedAttachmentService::handlePublicCopyRemoval( new WP_REST_Request( array( 'id' => 10 ) ) );
		pc_assert( is_wp_error( $refused ) && 'pandatask_public_copy_forbidden' === $refused->get_error_code() && 403 === ( $refused->get_error_data()['status'] ?? 0 ), 'A task updater who did not upload the original and cannot delete it must get 403.' );
		pc_assert( $deleted_before === $GLOBALS['pc_deleted_attachments'] && isset( $GLOBALS['pc_posts'][10] ), 'A refused removal must delete nothing.' );

		// The uploader may remove it.
		$GLOBALS['pc_posts'][10]['author'] = (int) $GLOBALS['pc_current_user'];
		$response = ProtectedAttachmentService::handlePublicCopyRemoval( new WP_REST_Request( array( 'id' => 10 ) ) );
		pc_assert( ! is_wp_error( $response ) && true === ( $response['removed'] ?? false ), 'REST public-copy removal did not remove the second original for its uploader.' );
		pc_assert( in_array( 10, $GLOBALS['pc_deleted_attachments'], true ), 'REST removal did not delete attachment 10.' );

		// Someone WordPress lets delete the attachment may remove it too.
		$source3 = $scratch . '/source3.txt';
		file_put_contents( $source3, 'third fixture' );
		$GLOBALS['pc_sources'][11] = $source3;
		$GLOBALS['pc_posts'][11]   = array( 'type' => 'attachment', 'url' => 'https://example.test/wp-content/uploads/third.txt', 'author' => 4242 );
		$GLOBALS['pc_probe_url']   = 'https://example.test/wp-content/uploads/third.txt';
		$GLOBALS['pc_tasks'][4]    = pc_task( 4, 11 );
		ProtectedAttachmentService::syncTask( 4 );
		$GLOBALS['pc_can_update']      = array( 4 );
		$GLOBALS['pc_can_delete_post'] = array( 11 );
		$response = ProtectedAttachmentService::handlePublicCopyRemoval( new WP_REST_Request( array( 'id' => 11 ) ) );
		pc_assert( ! is_wp_error( $response ) && true === ( $response['removed'] ?? false ), 'Someone who can delete the attachment must be able to remove its public copy.' );

		// The removable flag follows the viewing user, like the endpoint.
		$source4 = $scratch . '/source4.txt';
		file_put_contents( $source4, 'fourth fixture' );
		$GLOBALS['pc_sources'][12] = $source4;
		$GLOBALS['pc_posts'][12]   = array( 'type' => 'attachment', 'url' => 'https://example.test/wp-content/uploads/fourth.txt', 'author' => 4242 );
		$GLOBALS['pc_probe_url']   = 'https://example.test/wp-content/uploads/fourth.txt';
		$GLOBALS['pc_tasks'][5]    = pc_task( 5, 12 );
		$GLOBALS['pc_current_user'] = 8;
		$GLOBALS['pc_can_delete_post'] = array();
		ProtectedAttachmentService::syncTask( 5 );

		$prepared = ProtectedAttachmentService::prepareTask( clone $GLOBALS['pc_tasks'][5], 8 );
		pc_assert( true === $prepared->public_copy['exists'] && false === $prepared->public_copy['removable'], 'A task editor who did not upload the original must not be offered removal.' );
		$prepared = ProtectedAttachmentService::prepareTask( clone $GLOBALS['pc_tasks'][5], 4242 );
		pc_assert( true === $prepared->public_copy['removable'], 'The uploader must be offered removal in the same request.' );
		$prepared = ProtectedAttachmentService::prepareTask( clone $GLOBALS['pc_tasks'][5] );
		pc_assert( false === $prepared->public_copy['removable'], 'The current user default must follow the same rule.' );
		$GLOBALS['pc_can_delete_post'] = array( 12 );
		$prepared = ProtectedAttachmentService::prepareTask( clone $GLOBALS['pc_tasks'][5], 9 );
		pc_assert( true === $prepared->public_copy['removable'], 'Someone who can delete the attachment must be offered removal.' );
		$GLOBALS['pc_can_delete_post'] = array();

		// A Media Library original deleted outside Pandatask (Z02-04):
		// the endpoint reaches the exists:false path and marks the
		// registry, instead of refusing a non-uploader with 403. The
		// removable flag follows the same rule while it is unmarked.
		$source5 = $scratch . '/source5.txt';
		file_put_contents( $source5, 'fifth fixture' );
		$GLOBALS['pc_sources'][13] = $source5;
		$GLOBALS['pc_posts'][13]   = array( 'type' => 'attachment', 'url' => 'https://example.test/wp-content/uploads/fifth.txt', 'author' => 4242 );
		$GLOBALS['pc_probe_url']   = 'https://example.test/wp-content/uploads/fifth.txt';
		$GLOBALS['pc_tasks'][6]    = pc_task( 6, 13 );
		$GLOBALS['pc_current_user'] = 8;
		$GLOBALS['pc_can_delete_post'] = array();
		ProtectedAttachmentService::syncTask( 6 );
		unset( $GLOBALS['pc_posts'][13] );

		$sync_missing = ProtectedAttachmentService::syncTask( 6 );
		pc_assert( is_array( $sync_missing ) && false === $sync_missing['public_copy']['exists'] && true === $sync_missing['public_copy']['removable'], 'A missing original must report exists false and removable true for a task editor.' );

		$deleted_before = $GLOBALS['pc_deleted_attachments'];
		$GLOBALS['pc_can_update'] = array( 6 );
		$response = ProtectedAttachmentService::handlePublicCopyRemoval( new WP_REST_Request( array( 'id' => 13 ) ) );
		pc_assert( ! is_wp_error( $response ) && false === ( $response['removed'] ?? true ) && false === ( $response['public_copy']['exists'] ?? true ), 'Removal for a missing original must reach the exists:false path, not 403.' );
		pc_assert( $deleted_before === $GLOBALS['pc_deleted_attachments'], 'Removal for a missing original must delete no attachment.' );
		$registry6 = $GLOBALS['pc_options'][ ProtectedAttachmentService::OPTION_PREFIX . '6' ] ?? array();
		pc_assert( true === ( $registry6['public_removed'] ?? false ), 'Removal for a missing original must mark the registry public_removed.' );

		$prepared = ProtectedAttachmentService::prepareTask( clone $GLOBALS['pc_tasks'][6], 8 );
		pc_assert( false === $prepared->public_copy['exists'] && false === $prepared->public_copy['removable'] && false === $prepared->attachment_public_source_retained, 'Marked missing original must report no copy, not removable, and not retained.' );

		// An existing original still refuses a non-uploader without
		// delete_post, and the refusal marks nothing.
		$source6 = $scratch . '/source6.txt';
		file_put_contents( $source6, 'sixth fixture' );
		$GLOBALS['pc_sources'][14] = $source6;
		$GLOBALS['pc_posts'][14]   = array( 'type' => 'attachment', 'url' => 'https://example.test/wp-content/uploads/sixth.txt', 'author' => 4242 );
		$GLOBALS['pc_probe_url']   = 'https://example.test/wp-content/uploads/sixth.txt';
		$GLOBALS['pc_tasks'][7]    = pc_task( 7, 14 );
		ProtectedAttachmentService::syncTask( 7 );
		$GLOBALS['pc_can_update'] = array( 7 );
		$refused = ProtectedAttachmentService::handlePublicCopyRemoval( new WP_REST_Request( array( 'id' => 14 ) ) );
		pc_assert( is_wp_error( $refused ) && 'pandatask_public_copy_forbidden' === $refused->get_error_code() && 403 === ( $refused->get_error_data()['status'] ?? 0 ), 'An existing original must still refuse a non-uploader without delete_post.' );
		$registry7 = $GLOBALS['pc_options'][ ProtectedAttachmentService::OPTION_PREFIX . '7' ] ?? array();
		pc_assert( empty( $registry7['public_removed'] ) && isset( $GLOBALS['pc_posts'][14] ), 'A refused removal for an existing original must mark and delete nothing.' );
		$prepared = ProtectedAttachmentService::prepareTask( clone $GLOBALS['pc_tasks'][7], 8 );
		pc_assert( true === $prepared->public_copy['exists'] && false === $prepared->public_copy['removable'], 'An existing original must not be offered to a non-uploader.' );

		echo "Public copy removal checks passed.\n";
	} finally {
		pc_remove_tree( $scratch );
	}
}

<?php

namespace Pandatask\Infrastructure\Media;

use Pandatask\Application\Security\BoardAccessPolicy;
use Pandatask\Application\Security\GroupBoardAccess;
use Pandatask\Application\Security\TaskAccessPolicy;
use Pandatask\Infrastructure\Persistence\TaskRepository;
use WP_Error;
use WP_REST_Request;

require_once __DIR__ . '/ProtectedStorage.php';
require_once dirname( __DIR__, 2 ) . '/Application/Security/GroupBoardAccess.php';

final class ProtectedAttachmentService {
    const OPTION_PREFIX = 'pandatask_protected_attachment_';

    const DEFAULT_MAX_BYTES = 26214400;

	/**
	 * Per-request public-copy status cache, keyed by attachment and task.
	 *
	 * @var array<string,array{exists: bool, removable: bool}>
	 */
	private static $public_copy_status_cache = array();

    public static function registerHooks() {
        add_action( 'rest_api_init', array( __CLASS__, 'registerRoutes' ) );
		add_action( 'admin_notices', array( __CLASS__, 'renderStorageNotice' ) );
        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            \WP_CLI::add_command( 'pandatask migrate-protected-attachments', array( __CLASS__, 'cliMigrate' ) );
        }
    }

	/**
	 * Warn administrators when the protected root sits inside the web
	 * root, so task attachment and note image writes are refused
	 * (P08-03). The notice names the wp-config constant to set.
	 *
	 * @return void
	 */
	public static function renderStorageNotice() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$status = ProtectedStorage::status();
		if ( empty( $status['inside_web_root'] ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Pandatask protected file storage sits inside the web root, so protected task attachments and note images are refused. Set PANDATASK_PROTECTED_MEDIA_DIR in wp-config.php to a private directory outside the web root.', 'pandatask' );
		if ( ! ProtectedStorage::inside_web_root( ProtectedStorage::default_dir() ) ) {
			echo ' <code>' . esc_html( ProtectedStorage::suggested_config_line() ) . '</code>';
		}
		echo '</p></div>';
	}

    public static function registerRoutes() {
        register_rest_route( 'pandatask/v1', '/protected-attachments/(?P<task_id>\d+)', array(
            'methods'             => array( 'GET', 'HEAD' ),
            'callback'            => array( __CLASS__, 'serve' ),
            'permission_callback' => '__return_true',
        ) );
		register_rest_route(
			'pandatask/v1',
			'/attachments/(?P<id>\d+)/public-copy',
			array(
				'methods'             => array( 'DELETE' ),
				'callback'            => array( __CLASS__, 'handlePublicCopyRemoval' ),
				'permission_callback' => array( __CLASS__, 'checkPublicCopyPermission' ),
				'args'                => array(
					'id' => array(
						'description' => __( 'Media Library attachment ID of the public copy.', 'pandatask' ),
						'type'        => 'integer',
						'required'    => true,
					),
				),
			)
		);
    }

    public static function syncTask( $task_id ) {
        $task_id = (int) $task_id;
        $task = ( new TaskRepository() )->findById( $task_id );
        $previous_registry = self::registry( $task_id );
        $previous_key = (string) ( $previous_registry['key'] ?? '' );

        if ( ! $task || 'file' !== (string) $task->attachment_type || empty( $task->attachment_post_id ) ) {
            delete_option( self::OPTION_PREFIX . $task_id );

            return array(
                'protected'    => false,
                'obsolete_keys' => $previous_key ? array( $previous_key ) : array(),
                'created_keys' => array(),
				'public_copy'   => array(
					'exists'    => false,
					'removable' => false,
				),
            );
        }

        $attachment_id = (int) $task->attachment_post_id;
        $registry = $previous_registry;
        $existing = (int) ( $registry['attachment_id'] ?? 0 ) === $attachment_id && $previous_key
            ? self::pathForKey( $previous_key, true )
            : false;
        $created_keys = array();
        $obsolete_keys = array();

        if ( ! $existing ) {
            $source = get_attached_file( $attachment_id );
            if ( ! $source || ! is_readable( $source ) ) {
                $source = self::findProtectedSourceForAttachment( $attachment_id, $task_id );
            }
            if ( ! $source ) {
				return new WP_Error( 'pandatask_attachment_source_missing', __( 'The task attachment source file is missing.', 'pandatask' ) );
            }

            $source_size = @filesize( $source );
            $maximum_bytes = max(
                1,
                (int) apply_filters(
                    'pandatask_max_protected_attachment_bytes',
                    defined( 'PANDATASK_MAX_PROTECTED_ATTACHMENT_BYTES' )
                        ? PANDATASK_MAX_PROTECTED_ATTACHMENT_BYTES
                        : self::DEFAULT_MAX_BYTES
                )
            );

			if ( false === $source_size ) {
				return new WP_Error( 'pandatask_attachment_source_missing', __( 'The task attachment source file is missing.', 'pandatask' ) );
			}

			if ( $source_size > $maximum_bytes ) {
                return new WP_Error(
                    'pandatask_attachment_too_large',
                    sprintf(
                        /* translators: %s: maximum attachment size. */
                        __( 'The task attachment exceeds the protected-storage limit of %s.', 'pandatask' ),
                        size_format( $maximum_bytes )
                    ),
                    array( 'status' => 413, 'maximum_bytes' => $maximum_bytes )
                );
            }

            $extension = strtolower( pathinfo( $source, PATHINFO_EXTENSION ) ) ?: 'bin';
            $generation = time();
            $key = $task_id . '/original-' . $generation . '-' . wp_generate_password( 8, false, false ) . '.' . sanitize_key( $extension );
            $target = self::pathForKey( $key, false );
			if ( is_wp_error( $target ) ) {
				return $target;
			}

			$task_directory = dirname( $target );
			if ( ! wp_mkdir_p( $task_directory ) ) {
				return new WP_Error( 'pandatask_storage_unavailable', __( 'Protected storage is unavailable.', 'pandatask' ) );
			}
			if ( ! self::normalizePermissions( $task_directory ) ) {
				return new WP_Error( 'pandatask_storage_permissions', __( 'Protected storage permissions could not be secured.', 'pandatask' ), array( 'status' => 500 ) );
			}
			if ( ! copy( $source, $target ) ) {
				// A failed copy may leave a partial destination; never remove the public source.
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Native protected-storage cleanup is best-effort after a failed copy.
				@unlink( $target );
				return new WP_Error( 'pandatask_attachment_copy_failed', __( 'The task attachment could not be copied into protected storage.', 'pandatask' ) );
            }
			if ( ! self::normalizePermissions( $target ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Native protected-storage cleanup is best-effort after a failed mode check.
				@unlink( $target );
				return new WP_Error( 'pandatask_storage_permissions', __( 'Protected storage permissions could not be secured.', 'pandatask' ), array( 'status' => 500 ) );
			}
            $registry = array(
                'task_id'        => $task_id,
                'attachment_id'  => $attachment_id,
                'key'            => $key,
                'filename'       => (string) ( $task->attachment_filename ?: wp_basename( $source ) ),
                'mime_type'      => (string) get_post_mime_type( $attachment_id ),
                'generation'     => $generation,
                'public_removed' => false,
            );
            $created_keys[] = $key;

            if ( $previous_key && $previous_key !== $key ) {
                $obsolete_keys[] = $previous_key;
            }
        } else {
			if ( ! self::normalizePermissions( $existing ) ) {
				return new WP_Error( 'pandatask_storage_permissions', __( 'Protected storage permissions could not be secured.', 'pandatask' ), array( 'status' => 500 ) );
			}
            $registry['filename'] = (string) ( $task->attachment_filename ?: ( $registry['filename'] ?? 'attachment' ) );
            $registry['mime_type'] = (string) ( get_post_mime_type( $attachment_id ) ?: ( $registry['mime_type'] ?? '' ) );
        }

		// Never remove Media Library originals automatically. A selected attachment may
		// be referenced outside post content (templates, options, drafts, CSS, or another
		// plugin), so automatic unlinking is not a recoverable ownership boundary. The
		// only removal path is the explicit public-copy endpoint, and its recorded
		// outcome is preserved here instead of being reset on every sync.
		$registry['public_removed'] = ! empty( $previous_registry['public_removed'] )
			&& (int) ( $previous_registry['attachment_id'] ?? 0 ) === $attachment_id;
		self::saveRegistry( $task_id, $registry );
		self::clearPublicCopyStatusCache( $attachment_id, $task_id );

		return array(
			'protected'      => true,
			'public_removed' => (bool) $registry['public_removed'],
			'public_copy'    => self::publicCopyStatusForAttachment( $attachment_id, $task_id, $registry ),
			'obsolete_keys'  => $obsolete_keys,
			'created_keys'   => $created_keys,
		);
    }

    /**
     * Remove only superseded files after the database transaction commits.
     */
    public static function finalizeSync( $sync_result ) {
        if ( is_array( $sync_result ) ) {
            self::deleteStorageKeys( (array) ( $sync_result['obsolete_keys'] ?? array() ) );
        }
    }

    /**
     * Remove newly copied files if the database transaction rolls back.
     */
    public static function rollbackSync( $sync_result ) {
        if ( is_array( $sync_result ) ) {
            self::deleteStorageKeys( (array) ( $sync_result['created_keys'] ?? array() ) );
        }
    }

    public static function prepareTask( $task, $viewer_id = null ) {
        if ( ! $task || empty( $task->id ) || 'file' !== (string) $task->attachment_type ) return $task;
        $registry = self::registry( (int) $task->id );
        if ( empty( $registry['key'] ) || ! self::pathForKey( $registry['key'], true ) ) return $task;
        $viewer_id = null === $viewer_id ? get_current_user_id() : (int) $viewer_id;
        $task->attachment_url = self::viewerCanAccess( $task, $viewer_id )
            ? self::signedUrl( (int) $task->id, $viewer_id, $registry )
            : '';
        $task->attachment_protected = true;
        $task->attachment_public_source_retained = empty( $registry['public_removed'] );
		$task->public_copy                       = self::publicCopyStatusForAttachment(
			(int) ( $task->attachment_post_id ?? $registry['attachment_id'] ?? 0 ),
			(int) $task->id,
			$registry,
			false,
			$viewer_id
		);
        return $task;
    }

    public static function prepareTasks( $tasks, $viewer_id = null ) {
        foreach ( (array) $tasks as $task ) self::prepareTask( $task, $viewer_id );
        return $tasks;
    }

	/**
	 * Public-copy status for one task attachment.
	 *
	 * @param int $task_id Owning task ID.
	 * @return array{exists: bool, removable: bool}
	 */
	public static function publicCopyStatus( $task_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$task_id  = (int) $task_id;
		$task     = ( new TaskRepository() )->findById( $task_id );
		$registry = self::registry( $task_id );
		if ( ! $task ) {
			return array(
				'exists'    => false,
				'removable' => false,
			);
		}
		return self::publicCopyStatusForAttachment( (int) ( $task->attachment_post_id ?? 0 ), $task_id, $registry );
	}

	/**
	 * Permission callback for the public-copy route.
	 *
	 * The actor must be able to update an owning task. The actor is checked
	 * before any lookup, and every refusal after that answers the same 404 as
	 * an attachment that is not a task attachment, so neither an anonymous
	 * caller nor a member can use the route to learn which IDs are task
	 * attachments.
	 *
	 * @param WP_REST_Request $request Route request.
	 * @return bool|WP_Error True when the actor may update an owning task.
	 */
	public static function checkPublicCopyPermission( $request ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return new WP_Error( 'rest_not_logged_in', __( 'You must be logged in.', 'pandatask' ), array( 'status' => 401 ) );
		}
		$attachment_id = (int) $request['id'];
		if ( $attachment_id <= 0 ) {
			return new WP_Error(
				'rest_invalid_param',
				__( 'Attachment ID must be a positive integer.', 'pandatask' ),
				array(
					'status' => 400,
					'param'  => 'id',
				)
			);
		}
		$access_policy = new TaskAccessPolicy();
		foreach ( self::owningTaskIdsForAttachment( $attachment_id ) as $task_id ) {
			if ( true === $access_policy->canUpdateTask( $task_id, $user_id ) ) {
				return true;
			}
		}
		return new WP_Error( 'pandatask_attachment_not_found', __( 'Protected task attachment was not found.', 'pandatask' ), array( 'status' => 404 ) );
	}

	/**
	 * REST callback for DELETE /attachments/{id}/public-copy.
	 *
	 * @param WP_REST_Request $request Route request.
	 * @return array|WP_Error Removal receipt, or a 409 naming every reference.
	 */
	public static function handlePublicCopyRemoval( $request ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$permission = self::checkPublicCopyPermission( $request );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		$attachment_id = (int) $request['id'];
		// Updating a task is not enough to delete a Media Library original
		// for good: the file's uploader may, or anyone WordPress lets delete
		// that attachment (16 Dec 2026). An original that no longer exists
		// falls through to removePublicCopy, which only marks the registry.
		if ( ! self::viewerCanRemovePublicCopy( $attachment_id, get_current_user_id() ) ) {
			return new WP_Error(
				'pandatask_public_copy_forbidden',
				__( 'Only the person who uploaded this file, or someone who can delete it from the Media Library, can remove its public copy.', 'pandatask' ),
				array( 'status' => 403 )
			);
		}
		$task_ids = self::owningTaskIdsForAttachment( $attachment_id );
		return self::removePublicCopy( $attachment_id, (int) ( $task_ids[0] ?? 0 ) );
	}

	/**
	 * Whether a viewer may remove a public copy: the file's uploader,
	 * or anyone WordPress lets delete that attachment. This is the same
	 * rule the removal endpoint enforces, applied per viewing user so
	 * the task response only offers Remove where it would be accepted.
	 *
	 * A Media Library original that no longer exists has nothing to
	 * delete, so any viewer passes and the removal endpoint can mark
	 * the registry public_removed through its exists:false path
	 * (Z02-04); the endpoint's task-update permission still applies
	 * there. When existence cannot be proved, the uploader rule stands.
	 *
	 * @param int $attachment_id Media Library attachment ID.
	 * @param int $viewer_id Viewing user ID.
	 * @return bool Whether the viewer may remove the public copy.
	 */
	private static function viewerCanRemovePublicCopy( $attachment_id, $viewer_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$attachment_id = (int) $attachment_id;
		$viewer_id     = (int) $viewer_id;
		if ( $attachment_id <= 0 || $viewer_id <= 0 ) {
			return false;
		}
		if ( ! self::attachment_post_exists( $attachment_id ) ) {
			return true;
		}
		$author = function_exists( 'get_post_field' ) ? (int) get_post_field( 'post_author', $attachment_id ) : 0;
		if ( $author > 0 && $author === $viewer_id ) {
			return true;
		}
		if ( function_exists( 'user_can' ) ) {
			return (bool) user_can( $viewer_id, 'delete_post', $attachment_id );
		}
		return function_exists( 'current_user_can' ) && function_exists( 'get_current_user_id' )
			&& (int) get_current_user_id() === $viewer_id && current_user_can( 'delete_post', $attachment_id );
	}

	/**
	 * Whether the Media Library attachment post still exists. When
	 * get_post_type is unavailable the post is treated as existing, so
	 * the uploader rule still applies instead of guessing.
	 *
	 * @param int $attachment_id Media Library attachment ID.
	 * @return bool Whether the attachment post exists.
	 */
	private static function attachment_post_exists( $attachment_id ) {
		return ! function_exists( 'get_post_type' ) || 'attachment' === get_post_type( (int) $attachment_id );
	}

	/**
	 * Drop cached public-copy statuses for one attachment and task,
	 * across every viewer.
	 *
	 * @param int $attachment_id Media Library attachment ID.
	 * @param int $owning_task_id Owning task ID.
	 * @return void
	 */
	private static function clearPublicCopyStatusCache( $attachment_id, $owning_task_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$prefix = (int) $attachment_id . ':' . (int) $owning_task_id . ':';
		foreach ( array_keys( self::$public_copy_status_cache ) as $cache_key ) {
			if ( 0 === strpos( (string) $cache_key, $prefix ) ) {
				unset( self::$public_copy_status_cache[ $cache_key ] );
			}
		}
	}

	/**
	 * Delete the Media Library original of a protected task attachment.
	 *
	 * The original is deleted only when no other post, task, note or
	 * attachment row references it. Otherwise a 409 error names the
	 * reference kinds that block removal, and nothing is deleted.
	 *
	 * @param int $attachment_id Media Library attachment ID.
	 * @param int $owning_task_id Task the removal was requested from.
	 * @return array|WP_Error Removal receipt or a blocking WP_Error.
	 */
	public static function removePublicCopy( $attachment_id, $owning_task_id = 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$attachment_id  = (int) $attachment_id;
		$owning_task_id = (int) $owning_task_id;
		if ( $attachment_id <= 0 ) {
			return new WP_Error( 'pandatask_attachment_not_found', __( 'Protected task attachment was not found.', 'pandatask' ), array( 'status' => 404 ) );
		}
		if ( $owning_task_id <= 0 ) {
			$task_ids       = self::owningTaskIdsForAttachment( $attachment_id );
			$owning_task_id = (int) ( $task_ids[0] ?? 0 );
		}
		$registry = $owning_task_id > 0 ? self::registry( $owning_task_id ) : array();
		$status   = self::publicCopyStatusForAttachment( $attachment_id, $owning_task_id, $registry, true );
		if ( ! $status['exists'] ) {
			if ( ! empty( $registry ) ) {
				$registry['public_removed'] = true;
				self::saveRegistry( $owning_task_id, $registry );
			}
			self::clearPublicCopyStatusCache( $attachment_id, $owning_task_id );
			return array(
				'removed'       => false,
				'attachment_id' => $attachment_id,
				'task_id'       => $owning_task_id,
				'public_copy'   => array(
					'exists'    => false,
					'removable' => false,
				),
			);
		}

		$reasons = self::publicCopyReasons( $attachment_id, $owning_task_id );
		if ( ! empty( $reasons ) ) {
			return new WP_Error(
				'pandatask_public_copy_in_use',
				__( 'The public copy is still in use.', 'pandatask' ),
				array(
					'status'      => 409,
					'reasons'     => $reasons,
					'public_copy' => array(
						'exists'    => true,
						'removable' => false,
					),
				)
			);
		}

		if ( function_exists( 'wp_delete_attachment' ) ) {
			$deleted = wp_delete_attachment( $attachment_id, true );
			if ( ! $deleted ) {
				return new WP_Error( 'pandatask_public_copy_remove_failed', __( 'The public copy could not be removed.', 'pandatask' ), array( 'status' => 500 ) );
			}
		}
		if ( ! empty( $registry ) ) {
			$registry['public_removed'] = true;
			self::saveRegistry( $owning_task_id, $registry );
		}
		self::clearPublicCopyStatusCache( $attachment_id, $owning_task_id );

		return array(
			'removed'       => true,
			'attachment_id' => $attachment_id,
			'task_id'       => $owning_task_id,
			'public_copy'   => array(
				'exists'    => false,
				'removable' => false,
			),
		);
	}

	/**
	 * Compute public-copy status for one attachment and owning task.
	 *
	 * Removable applies the removal endpoint's uploader or delete_post
	 * rule to the viewing user, so other task editors are not offered a
	 * removal the endpoint would refuse with 403. It is based on the
	 * registry rather than on exists, so a missing Media Library
	 * original (exists false) is still removable: calling the endpoint
	 * marks the registry public_removed (Z02-04).
	 *
	 * @param int      $attachment_id Media Library attachment ID.
	 * @param int      $owning_task_id Owning task ID.
	 * @param array    $registry Protected-attachment registry for the task.
	 * @param bool     $fresh Recompute references instead of using the request cache.
	 * @param int|null $viewer_id Viewing user ID, or null for the current user.
	 * @return array{exists: bool, removable: bool}
	 */
	private static function publicCopyStatusForAttachment( $attachment_id, $owning_task_id, $registry, $fresh = false, $viewer_id = null ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$attachment_id  = (int) $attachment_id;
		$owning_task_id = (int) $owning_task_id;
		$viewer_id      = null === $viewer_id
			? ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 )
			: (int) $viewer_id;
		$cache_key      = $attachment_id . ':' . $owning_task_id . ':' . $viewer_id;
		if ( ! $fresh && isset( self::$public_copy_status_cache[ $cache_key ] ) ) {
			return self::$public_copy_status_cache[ $cache_key ];
		}
		$exists = $attachment_id > 0
			&& ! empty( $registry['key'] )
			&& empty( $registry['public_removed'] );
		if ( $exists && ! self::attachment_post_exists( $attachment_id ) ) {
			$exists = false;
		}
		self::$public_copy_status_cache[ $cache_key ] = array(
			'exists'    => (bool) $exists,
			'removable' => self::public_copy_is_removable( $attachment_id, $owning_task_id, $registry, $viewer_id ),
		);
		return self::$public_copy_status_cache[ $cache_key ];
	}

	/**
	 * Whether the public copy may be removed for this viewer: the
	 * registry is present and not yet marked removed, the viewer
	 * passes the uploader or delete_post rule (or the original is
	 * missing, see viewerCanRemovePublicCopy), and nothing else
	 * references the original.
	 *
	 * @param int   $attachment_id Media Library attachment ID.
	 * @param int   $owning_task_id Owning task ID.
	 * @param array $registry Protected-attachment registry for the task.
	 * @param int   $viewer_id Viewing user ID.
	 * @return bool Whether the public copy is removable for the viewer.
	 */
	private static function public_copy_is_removable( $attachment_id, $owning_task_id, $registry, $viewer_id ) {
		return $attachment_id > 0
			&& ! empty( $registry['key'] )
			&& empty( $registry['public_removed'] )
			&& self::viewerCanRemovePublicCopy( $attachment_id, $viewer_id )
			&& empty( self::publicCopyReasons( $attachment_id, $owning_task_id ) );
	}

	/**
	 * Reference kinds that block removing a public copy.
	 *
	 * @param int $attachment_id Media Library attachment ID.
	 * @param int $owning_task_id Task the removal was requested from.
	 * @return string[] Blocking reason codes.
	 */
	private static function publicCopyReasons( $attachment_id, $owning_task_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		global $wpdb;
		if ( empty( $wpdb ) || ! is_object( $wpdb ) ) {
			return array( 'unknown' );
		}
		$attachment_id  = (int) $attachment_id;
		$owning_task_id = (int) $owning_task_id;
		$reasons        = array();
		$tasks_table    = $wpdb->prefix . 'pandat69_tasks';
		$notes_table    = $wpdb->prefix . 'pandat69_notes';
		$url            = function_exists( 'wp_get_attachment_url' ) ? (string) wp_get_attachment_url( $attachment_id ) : '';
		$like_url       = '' !== $url ? '%' . $wpdb->esc_like( $url ) . '%' : '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Pandatask table names from the site prefix; every value is prepared.
		$other_tasks = (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Pandatask table name from the site prefix; every value is prepared.
				"SELECT COUNT(*) FROM {$tasks_table} WHERE attachment_post_id = %d AND id <> %d",
				$attachment_id,
				$owning_task_id
			)
		);
		if ( $other_tasks > 0 ) {
			$reasons[] = 'other_task';
		} elseif ( '' !== $url ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Pandatask table from the site prefix; the URL pattern is escaped and prepared.
			$described = (int) $wpdb->get_var(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Pandatask table name from the site prefix; the URL pattern is escaped and prepared.
					"SELECT COUNT(*) FROM {$tasks_table} WHERE id <> %d AND description LIKE %s",
					$owning_task_id,
					$like_url
				)
			);
			if ( $described > 0 ) {
				$reasons[] = 'other_task';
			}
		}

		if ( '' !== $url ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core posts table from wpdb; every value is prepared.
			$other_posts = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID <> %d AND (guid = %s OR post_content LIKE %s)",
					$attachment_id,
					$url,
					$like_url
				)
			);
			if ( $other_posts > 0 ) {
				$reasons[] = 'other_post';
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core postmeta table from wpdb; every value is prepared.
			$meta_posts = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_value = %s AND post_id <> %d",
					(string) $attachment_id,
					$attachment_id
				)
			);
			if ( $meta_posts > 0 && ! in_array( 'other_post', $reasons, true ) ) {
				$reasons[] = 'other_post';
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Pandatask notes table from the site prefix; the URL pattern is escaped and prepared.
			$notes = (int) $wpdb->get_var(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Pandatask table name from the site prefix; the URL pattern is escaped and prepared.
					"SELECT COUNT(*) FROM {$notes_table} WHERE (content LIKE %s OR content_text LIKE %s OR instructions LIKE %s)",
					$like_url,
					$like_url,
					$like_url
				)
			);
			if ( $notes > 0 ) {
				$reasons[] = 'note';
			}
		}

		return $reasons;
	}

	/**
	 * Task IDs whose attachment_post_id is the given attachment.
	 *
	 * @param int $attachment_id Media Library attachment ID.
	 * @return int[]
	 */
	private static function owningTaskIdsForAttachment( $attachment_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		global $wpdb;
		if ( empty( $wpdb ) || ! is_object( $wpdb ) ) {
			return array();
		}
		$table = $wpdb->prefix . 'pandat69_tasks';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Pandatask table from the site prefix; the attachment ID is prepared.
		$task_ids = $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Pandatask table name from the site prefix; the attachment ID is prepared.
				"SELECT id FROM {$table} WHERE attachment_post_id = %d ORDER BY id ASC",
				(int) $attachment_id
			)
		);
		return array_map( 'intval', is_array( $task_ids ) ? $task_ids : array() );
	}

    public static function serve( WP_REST_Request $request ) {
        $task_id = (int) $request['task_id'];
        $task = ( new TaskRepository() )->findById( $task_id );
        $registry = self::registry( $task_id );
        if ( ! $task || empty( $registry['key'] ) ) return self::notFound();
        $viewer_id = self::resolveSignedViewer( $request, $task_id, $registry );
        $current_user_id = get_current_user_id();
        if ( $viewer_id <= 0 || $current_user_id <= 0 || $viewer_id !== $current_user_id || ! self::viewerCanAccess( $task, $viewer_id ) ) return self::notFound();
        $path = self::pathForKey( $registry['key'], true );
        if ( ! $path || ! is_readable( $path ) ) return self::notFound();
        return self::streamFile( $request, $path, (string) ( $registry['mime_type'] ?? '' ), (string) ( $registry['filename'] ?? 'attachment' ) );
    }

    public static function deleteTaskFiles( $task_id ) {
        $task_id = (int) $task_id;
        $registry = self::registry( $task_id );
        $path = ! empty( $registry['key'] ) ? self::pathForKey( $registry['key'], true ) : false;
        if ( $path ) @unlink( $path );
        $directory = self::baseDir() . '/' . $task_id;
        if ( is_dir( $directory ) ) @rmdir( $directory );
        delete_option( self::OPTION_PREFIX . $task_id );
    }

    private static function deleteStorageKeys( array $keys ) {
        $directories = array();

        foreach ( array_unique( array_filter( $keys ) ) as $key ) {
            $path = self::pathForKey( $key, true );

            if ( $path ) {
                $directories[] = dirname( $path );
                @unlink( $path );
            }
        }

        foreach ( array_unique( $directories ) as $directory ) {
            if ( is_dir( $directory ) ) {
                @rmdir( $directory );
            }
        }
    }

    public static function cliMigrate( $args, $assoc_args ) {
        unset( $args );
        global $wpdb;
        $limit = max( 1, min( 500, (int) ( $assoc_args['limit'] ?? 100 ) ) );
        $cursor = max( 0, (int) ( $assoc_args['cursor'] ?? 0 ) );
        $write = isset( $assoc_args['write'] );
        $table = $wpdb->prefix . 'pandat69_tasks';
        $tasks = $wpdb->get_results( $wpdb->prepare(
            "SELECT id FROM {$table} WHERE id > %d AND attachment_type = 'file' AND COALESCE(attachment_post_id, 0) > 0 ORDER BY id ASC LIMIT %d",
            $cursor,
            $limit
        ) );
        $stats = array( 'dry_run' => ! $write, 'scanned' => 0, 'protected' => 0, 'failed' => 0, 'next_cursor' => $cursor, 'done' => count( $tasks ) < $limit );
        foreach ( $tasks as $task ) {
            $stats['scanned']++;
            $stats['next_cursor'] = (int) $task->id;
            if ( ! $write ) continue;
            $result = self::syncTask( (int) $task->id );
            if ( is_wp_error( $result ) ) {
                $stats['failed']++;
                \WP_CLI::warning( 'Task ' . (int) $task->id . ': ' . $result->get_error_message() );
            } else {
                $stats['protected']++;
            }
        }
        \WP_CLI::line( wp_json_encode( $stats, JSON_PRETTY_PRINT ) );
    }

    private static function streamFile( $request, $path, $mime_type, $filename ) {
        $size = (int) filesize( $path );
        $header = trim( (string) $request->get_header( 'range' ) );
        if ( '' === $header && isset( $_SERVER['HTTP_RANGE'] ) ) $header = trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) );
        $range = self::parseRange( $header, $size );
        if ( is_wp_error( $range ) ) {
            status_header( 416 ); header( 'Content-Range: bytes */' . $size ); exit;
        }
        $handle = fopen( $path, 'rb' );
        if ( ! $handle ) return self::notFound();
        $start = $range['start']; $length = $range['length'];
        status_header( $range['partial'] ? 206 : 200 );
        header( 'Content-Type: ' . ( sanitize_mime_type( $mime_type ) ?: 'application/octet-stream' ) );
        header( 'Content-Length: ' . $length );
        header( 'Accept-Ranges: bytes' );
        header( 'Cache-Control: private, no-store, max-age=0' );
        header( 'Content-Disposition: attachment; filename*=UTF-8\'\'' . rawurlencode( sanitize_file_name( $filename ) ) );
        header( 'X-Content-Type-Options: nosniff' ); header( 'X-Robots-Tag: noindex' );
        if ( $range['partial'] ) header( sprintf( 'Content-Range: bytes %d-%d/%d', $start, $start + $length - 1, $size ) );
        $request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'get';
        if ( 'head' !== $request_method ) {
            fseek( $handle, $start ); $remaining = $length;
            while ( $remaining > 0 && ! feof( $handle ) ) {
                $chunk = fread( $handle, min( 1048576, $remaining ) );
                if ( false === $chunk || '' === $chunk ) break;
                echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                $remaining -= strlen( $chunk );
            }
        }
        fclose( $handle ); exit;
    }

    private static function parseRange( $header, $size ) {
        if ( '' === $header ) return array( 'start' => 0, 'length' => $size, 'partial' => false );
        if ( ! preg_match( '/^bytes=(\d*)-(\d*)$/', $header, $matches ) || ( '' === $matches[1] && '' === $matches[2] ) ) return new WP_Error( 'invalid_range' );
        if ( '' === $matches[1] ) {
            $length = min( (int) $matches[2], $size );
            return $length > 0 ? array( 'start' => $size - $length, 'length' => $length, 'partial' => true ) : new WP_Error( 'invalid_range' );
        }
        $start = (int) $matches[1]; $end = '' === $matches[2] ? $size - 1 : min( (int) $matches[2], $size - 1 );
        return $start < $size && $end >= $start ? array( 'start' => $start, 'length' => $end - $start + 1, 'partial' => true ) : new WP_Error( 'invalid_range' );
    }

    private static function viewerCanAccess( $task, $viewer_id ) {
        if ( $viewer_id <= 0 || ! $task ) return false;
        if ( user_can( $viewer_id, 'manage_options' ) ) return true;
		$board_name = (string) ( $task->board_name ?? '' );

		$board_policy = new BoardAccessPolicy();
		$participant  = ( ! empty( $task->assigned_user_ids ) && in_array( $viewer_id, array_map( 'intval', $task->assigned_user_ids ), true ) )
			|| ( ! empty( $task->supervisor_user_ids ) && in_array( $viewer_id, array_map( 'intval', $task->supervisor_user_ids ), true ) )
			|| (int) ( $task->creator_id ?? 0 ) === $viewer_id;

		if ( GroupBoardAccess::group_id_from_board( $board_name ) > 0 ) {
			if ( true === $board_policy->canReadBoard( $board_name, $viewer_id ) ) {
				return true;
			}
			// A former member loses the participant shortcut while the group
			// exists; on a deleted group's board the shortcut survives (D24).
			return $participant && GroupBoardAccess::group_is_deleted( $board_name );
		}

		return $participant || true === $board_policy->canReadBoard( $board_name, $viewer_id );
    }

    private static function signedUrl( $task_id, $viewer_id, $registry ) {
        $expires = time() + 900; $generation = (int) ( $registry['generation'] ?? 1 );
        $payload = implode( '|', array( $task_id, $viewer_id, $expires, $generation ) );
        return add_query_arg(
            array(
                'viewer'     => $viewer_id,
                'expires'    => $expires,
                'generation' => $generation,
                'signature'  => hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) ),
                '_wpnonce'   => wp_create_nonce( 'wp_rest' ),
            ),
            rest_url( 'pandatask/v1/protected-attachments/' . $task_id )
        );
    }

    private static function resolveSignedViewer( $request, $task_id, $registry ) {
        $viewer = (int) $request->get_param( 'viewer' ); $expires = (int) $request->get_param( 'expires' );
        $generation = (int) $request->get_param( 'generation' ); $signature = (string) $request->get_param( 'signature' );
        if ( $viewer <= 0 || $expires < time() || $generation !== (int) ( $registry['generation'] ?? 1 ) || '' === $signature ) return 0;
        $expected = hash_hmac( 'sha256', implode( '|', array( $task_id, $viewer, $expires, $generation ) ), wp_salt( 'auth' ) );
        return hash_equals( $expected, $signature ) ? $viewer : 0;
    }

    private static function registry( $task_id ) {
        $value = get_option( self::OPTION_PREFIX . (int) $task_id, array() ); return is_array( $value ) ? $value : array();
    }
    private static function saveRegistry( $task_id, $value ) { update_option( self::OPTION_PREFIX . (int) $task_id, $value, false ); }
    private static function baseDir() {
		// One storage rule for protected files (O-07, SA-01), shared with
		// note images: the configured root when set, otherwise the default.
		return ProtectedStorage::root();
    }

    private static function pathForKey( $key, $must_exist ) {
        $key = ltrim( wp_normalize_path( (string) $key ), '/' ); if ( '' === $key || false !== strpos( $key, '..' ) ) return false;
		$base = self::baseDir();
		if ( self::pathIsPublic( $base ) ) {
			return $must_exist ? false : new WP_Error( 'pandatask_storage_public', __( 'Protected storage is not set up yet; ask your site administrator.', 'pandatask' ), array( 'status' => 500 ) );
		}
		if ( ! is_dir( $base ) && ! $must_exist && ! wp_mkdir_p( $base ) ) {
			return new WP_Error( 'pandatask_storage_unavailable', __( 'Protected storage is not set up yet; ask your site administrator.', 'pandatask' ), array( 'status' => 500 ) );
		}
		if ( ! $must_exist && is_dir( $base ) ) {
			ProtectedStorage::ensure_guards( $base );
		}
		if ( is_dir( $base ) && ! self::normalizePermissions( $base ) ) {
			return $must_exist
				? false
				: new WP_Error( 'pandatask_storage_permissions', __( 'Protected storage permissions could not be secured.', 'pandatask' ), array( 'status' => 500 ) );
		}
        $path = wp_normalize_path( $base . '/' . $key ); if ( 0 !== strpos( $path, trailingslashit( $base ) ) ) return false;
        return $must_exist && ! is_file( $path ) ? false : $path;
    }

	/**
	 * Secure the protected directory chain and an optional file.
	 *
	 * Ownership changes are advisory; access modes are required.
	 *
	 * @param string $path Directory or file to secure.
	 * @return bool Whether all required access modes were applied or already present.
	 */
    private static function normalizePermissions( $path ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Native ownership probes may fail; owner/group changes are best-effort.
		$owner = @fileowner( ABSPATH );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Native ownership probes may fail; owner/group changes are best-effort.
		$group       = @filegroup( ABSPATH );
		$base        = wp_normalize_path( self::baseDir() );
		$directory   = is_dir( $path ) ? $path : dirname( $path );
		$directories = array();
        while ( $directory ) {
            $normalized = wp_normalize_path( $directory );
            if ( $normalized !== $base && 0 !== strpos( $normalized . '/', trailingslashit( $base ) ) ) break;
            $directories[] = $directory; if ( $normalized === $base ) break; $directory = dirname( $directory );
        }
		foreach ( array_reverse( $directories ) as $item ) {
			if ( ! self::apply_restricted_mode( $item, 0750 ) ) {
				return false;
			}
			if ( false !== $owner ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chown -- Native protected-storage ownership is best-effort.
				@chown( $item, $owner );
			}
			if ( false !== $group ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chgrp -- Native protected-storage group ownership is best-effort.
				@chgrp( $item, $group );
			}
		}
		if ( is_file( $path ) ) {
			if ( ! self::apply_restricted_mode( $path, 0640 ) ) {
				return false;
			}
			if ( false !== $owner ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chown -- Native protected-storage ownership is best-effort.
				@chown( $path, $owner );
			}
			if ( false !== $group ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chgrp -- Native protected-storage group ownership is best-effort.
				@chgrp( $path, $group );
			}
		} elseif ( ! is_dir( $path ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Apply a native protected-storage mode, accepting an already safe exact mode.
	 *
	 * @param string $path Filesystem path to secure.
	 * @param int    $mode Required permission bits.
	 * @return bool Whether the mode was applied or is already exact.
	 */
	private static function apply_restricted_mode( $path, $mode ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Native protected-storage chmod is checked below.
		if ( @chmod( $path, $mode ) ) {
			return true;
		}

		clearstatcache( true, $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Native mode probe may fail after chmod failure.
		$actual_mode = @fileperms( $path );

		return false !== $actual_mode && ( $actual_mode & 0777 ) === $mode;
    }

    private static function pathIsPublic( $path ) {
		// One shared realpath and DOCUMENT_ROOT check (P08-03), the same
		// rule note storage refuses with. The previous lexical prefix
		// check missed subdirectory and Bedrock installs, where the
		// default root sits inside the document root, and symlinked
		// configured roots pointing into a public directory.
		return ProtectedStorage::inside_web_root( (string) $path );
    }

    private static function findProtectedSourceForAttachment( $attachment_id, $exclude_task_id ) {
        global $wpdb;
        $table = $wpdb->prefix . 'pandat69_tasks';
        $task_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM {$table} WHERE attachment_post_id = %d AND id <> %d ORDER BY id ASC",
            $attachment_id,
            $exclude_task_id
        ) );
        foreach ( $task_ids as $task_id ) {
            $registry = self::registry( (int) $task_id );
            if ( empty( $registry['key'] ) ) continue;
            $path = self::pathForKey( $registry['key'], true );
            if ( $path && is_readable( $path ) ) return $path;
        }
        return false;
    }

	/**
	 * Return the protected attachment not-found response.
	 *
	 * @return WP_Error
	 */
	private static function notFound() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Existing camelCase helper name preserved.
		return new WP_Error( 'pandatask_attachment_not_found', __( 'Protected task attachment was not found.', 'pandatask' ), array( 'status' => 404 ) );
	}
}

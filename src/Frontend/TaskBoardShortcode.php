<?php
namespace Pandatask\Frontend;

use Pandatask\Application\Security\BoardAccessPolicy;
use Pandatask\Bootstrap\AssetRegistrar;
use Pandatask\Integration\BuddyPress\BuddyPressSupport;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class TaskBoardShortcode {

    public function register() {
        add_shortcode( 'task_board', array( $this, 'render_shortcode' ) );
        add_shortcode( 'pandatask_bug_tracker', array( $this, 'render_bug_tracker_shortcode' ) );
        add_shortcode( 'pandatask_group_work_logs', array( $this, 'render_group_work_logs_shortcode' ) );
    }

    public function render_group_work_logs_shortcode( $atts ) {
        $atts     = shortcode_atts( array( 'group_id' => 0 ), $atts, 'pandatask_group_work_logs' );
        $group_id = absint( $atts['group_id'] );

		// Without BuddyPress groups this shortcode has nothing to show (O-07,
		// SA-06). Editors get a short notice; other visitors get nothing.
		if ( ! BuddyPressSupport::isGroupsActive() ) {
			if ( ! current_user_can( 'edit_posts' ) ) {
				return '';
			}
			return '<div class="pandat69-shortcode-notice" role="note"><p>' . esc_html__( 'Shared work logs need BuddyPress groups. Turn on BuddyPress groups to show them here.', 'pandatask' ) . '</p></div>';
		}

        if ( ! $group_id ) {
            return '';
        }

        $this->enqueue_assets();

		$mount_attributes = AssetRegistrar::mount_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in AssetRegistrar::mount_attributes().
		return sprintf(
			'<div class="%s"%s data-pandatask-group-work-logs-root data-group-id="%s"></div>',
			esc_attr( AssetRegistrar::mount_classes( 'pandat69-mount pandat69-root' ) ),
			$mount_attributes,
			esc_attr( $group_id )
		);
    }

    public function render_bug_tracker_shortcode( $atts ) {
        $atts = shortcode_atts( array(
            'board_name' => 'default_board',
            'default_assignee_id' => 0,
        ), $atts, 'pandatask_bug_tracker' );

        $this->enqueue_assets();

        $board_name = sanitize_key($atts['board_name']);
        $default_assignee_id = absint($atts['default_assignee_id']);
        
        // Output React mounting point
		$mount_attributes = AssetRegistrar::mount_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in AssetRegistrar::mount_attributes().
		return sprintf(
			'<div class="%s" id="pandat69-bug-tracker-%s"%s data-board-name="%s" data-default-assignee-id="%s"></div>',
			esc_attr( AssetRegistrar::mount_classes( 'pandat69-bug-tracker-container pandat69-root' ) ),
			esc_attr($board_name),
			$mount_attributes,
			esc_attr($board_name),
			esc_attr($default_assignee_id)
		);
    }

    public function render_shortcode( $atts ) {
        $atts = shortcode_atts( array(
            'board_name' => 'default_board',
            'group_id' => 0,
            'page_name' => '',
        ), $atts, 'task_board' );
    
        $board_name = sanitize_key( $atts['board_name'] );
        $group_id = absint( $atts['group_id'] );
        $page_name = sanitize_title( $atts['page_name'] );
        $is_user_board = preg_match('/^user_(\d+)$/', $board_name);

		// Refuse to mount on WordPress older than 6.6 instead of leaving a
		// blank board (O-07). The bundle needs the react-jsx-runtime handle.
		if ( self::wordpress_too_old() ) {
			return '<div class="pandat69-shortcode-notice" role="note"><p>' . esc_html__( 'Pandatask needs WordPress 6.6 or newer. Please update WordPress to use Pandatask.', 'pandatask' ) . '</p></div>';
		}

		// Signed-out and no-access visitors get a plain notice and no board
		// mount, so no REST requests are made (O-07, SA-05).
		$access_notice = $this->board_access_notice( $board_name );
		if ( '' !== $access_notice ) {
			return $access_notice;
		}

        // Ensure scripts are enqueued in case the shortcode is rendered from a widget or another late path.
        $this->enqueue_assets();

        $attributes = sprintf(
            'id="pandat69-container-%1$s" data-pandatask-board-root data-board-name="%1$s" data-is-user-board="%2$s"',
            esc_attr($board_name),
            $is_user_board ? 'true' : 'false'
        );

        if ($group_id > 0) {
            $attributes .= ' data-group-id="' . esc_attr($group_id) . '"';
        }
        if (!empty($page_name)) {
            $attributes .= ' data-page-name="' . esc_attr($page_name) . '"';
        }
        
        // Output clean container for React to mount into
		$mount_attributes = AssetRegistrar::mount_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in AssetRegistrar::mount_attributes().
		return '<div class="' . esc_attr( AssetRegistrar::mount_classes( 'pandat69-mount pandat69-root' ) ) . '"' . $mount_attributes . ' ' . $attributes . '></div>';
    }

	/**
	 * Whether the running WordPress is older than the 6.6 floor (O-07).
	 *
	 * @return bool Whether the version is too old to load the bundle.
	 */
	private static function wordpress_too_old() {
		$wp_version = isset( $GLOBALS['wp_version'] ) ? (string) $GLOBALS['wp_version'] : '';
		return '' !== $wp_version && version_compare( $wp_version, '6.6', '<' );
	}

	/**
	 * Plain notice for visitors who may not read this board, or empty string
	 * when the board may mount (O-07, SA-05).
	 *
	 * @param string $board_name Sanitised board name.
	 * @return string Notice markup, or empty when access is allowed.
	 */
	private function board_access_notice( $board_name ) {
		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			$redirect_to = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( (string) wp_unslash( $_SERVER['REQUEST_URI'] ) ) : home_url( '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Escaped with esc_url_raw before use in the login link.
			$login_url   = wp_login_url( $redirect_to );
			return '<div class="pandat69-shortcode-notice" role="note"><p>' . esc_html__( 'Sign in to view this board.', 'pandatask' ) . '</p><p><a href="' . esc_url( $login_url ) . '">' . esc_html__( 'Sign in', 'pandatask' ) . '</a></p></div>';
		}

		$access = ( new BoardAccessPolicy() )->canReadBoard( $board_name, $user_id );
		if ( true !== $access ) {
			return '<div class="pandat69-shortcode-notice" role="note"><p>' . esc_html__( 'You do not have access to this board.', 'pandatask' ) . '</p></div>';
		}

		return '';
	}

    private function enqueue_assets() {
        AssetRegistrar::enqueueFrontendAssetHandles();
    }
}

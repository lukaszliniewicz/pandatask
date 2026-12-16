<?php

namespace Pandatask\Bootstrap;

use Pandatask\Application\Board\BoardService;
use Pandatask\Application\Security\BoardAccessPolicy;
use Pandatask\Infrastructure\Notifications\TaskBoardUrlResolver;
use WP_Error;

final class FrontendRegistrar {

    public function register() {
        add_action( 'init', array( $this, 'addRewriteRules' ) );
        add_filter( 'query_vars', array( $this, 'addQueryVars' ) );
        add_action( 'template_redirect', array( $this, 'renderFullscreenTemplate' ) );
        add_action( 'wp_footer', array( $this, 'renderFloatingBugReporter' ) );
    }

    public function addRewriteRules() {
        add_rewrite_rule(
            '^pandatask-fullscreen/?$',
            'index.php?pandatask_fullscreen_page=1',
            'top'
        );
    }

    public function addQueryVars( $vars ) {
        $vars[] = 'pandatask_fullscreen_page';

        return $vars;
    }

    public function renderFullscreenTemplate() {
        if ( ! get_query_var( 'pandatask_fullscreen_page' ) ) {
            return;
        }

        $fullscreen_template = PANDAT69_PLUGIN_DIR . 'templates/fullscreen-template.php';

        if ( ! file_exists( $fullscreen_template ) ) {
            return;
        }

        $board_name = isset( $_GET['board_name'] )
            ? sanitize_key( wp_unslash( $_GET['board_name'] ) )
            : '';
        $access     = '' !== $board_name
            ? ( new BoardAccessPolicy() )->canReadBoard( $board_name, get_current_user_id() )
            : new WP_Error( 'pandatask_missing_board', __( 'No board specified.', 'pandatask' ), array( 'status' => 400 ) );
		$status     = true === $access ? 200 : 0;
		if ( true !== $access ) {
			$error_data = $access->get_error_data();
			$status     = is_array( $error_data ) ? (int) ( $error_data['status'] ?? 0 ) : 0;
		}

        if ( $status < 400 ) {
            $status = true === $access ? 200 : 403;
        }

		// I-18: when the board has a host page (its BuddyPress Tasks tab,
		// the Network Tasks tab behind it, or a page carrying the
		// shortcode), the compatibility page is only a doorway. Send the
		// member to that page with Focus mode switched on there, instead
		// of showing a second board without its host chrome. A refused
		// request never redirects: it keeps the sign-in and access pages
		// below, which name no board.
		$redirect_url = self::fullscreenFocusRedirectUrl(
			$board_name,
			$access,
			wp_unslash( $_GET ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing parameters, never form processing.
			static function ( $name ) {
				return TaskBoardUrlResolver::resolve( $name );
			}
		);

		if ( $redirect_url ) {
			nocache_headers();
			header( 'X-Robots-Tag: noindex, nofollow, noarchive', true );
			wp_safe_redirect( $redirect_url, 302 );
			exit;
		}

        // This compatibility endpoint contains private, user-specific application
        // state and must never enter search indexes or shared caches.
        status_header( $status );
        nocache_headers();
        header( 'X-Robots-Tag: noindex, nofollow, noarchive', true );
        add_filter( 'wp_robots', array( $this, 'disableFullscreenIndexing' ) );
		$this->suppressThemeTitle();

        $pandatask_fullscreen_board_name = $board_name;
        $pandatask_fullscreen_access     = $access;

        include $fullscreen_template;
        exit;
    }

	/**
	 * Heading for the focus-mode page title.
	 *
	 * The board's display name is looked up only after access was granted. A
	 * refused request (a private or hidden group, another member) gets the plain
	 * heading, so the 403 page cannot be used to read a group or member name.
	 *
	 * @param string        $board_name Sanitised board name from the request.
	 * @param true|WP_Error $access     Result of BoardAccessPolicy::canReadBoard().
	 * @return string Heading, not yet escaped.
	 */
	public static function fullscreenHeading( $board_name, $access ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$tasks = __( 'Tasks', 'pandatask' );
		if ( true !== $access || '' === $board_name ) {
			return $tasks;
		}
		$display = ( new BoardService() )->getBoardDisplayName( $board_name );
		return preg_match( '/^group_\d+$/', $board_name ) ? $display . ' · ' . $tasks : $display;
	}

	/**
	 * Focus-mode redirect target for the compatibility page (I-18).
	 *
	 * Returns the board's host page URL with pandatask_focus_mode=1 added,
	 * carrying the caller's other scalar parameters (a view, an open task)
	 * over and dropping the compatibility page's own. Returns null when
	 * the request was refused, when no host page resolves, or when the
	 * host would be this page itself; the caller then renders the
	 * standalone template below. The host is resolved by the caller
	 * through TaskBoardUrlResolver, the same canonical URL the
	 * notifications use, so it is the board's own page or its BuddyPress
	 * (and therefore Network) Tasks tab.
	 *
	 * @param string        $board_name    Sanitised board name from the request.
	 * @param true|WP_Error $access        Result of BoardAccessPolicy::canReadBoard().
	 * @param array         $query_params  Unslashed request parameters.
	 * @param callable      $resolve_host  Returns the host URL for a board name, or a falsy value.
	 * @return string|null
	 */
	public static function fullscreenFocusRedirectUrl( $board_name, $access, $query_params, $resolve_host ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		if ( true !== $access || '' === $board_name ) {
			return null;
		}

		$host_url = $resolve_host( $board_name );
		if ( ! is_string( $host_url ) || '' === $host_url ) {
			return null;
		}

		$host_path = wp_parse_url( $host_url, PHP_URL_PATH );
		if ( is_string( $host_path ) && in_array( rtrim( $host_path, '/' ), array( 'pandatask-fullscreen', '/pandatask-fullscreen' ), true ) ) {
			return null;
		}

		$args = array();
		foreach ( (array) $query_params as $key => $value ) {
			if ( ! is_string( $key ) || ! is_scalar( $value ) ) {
				continue;
			}
			if ( 'board_name' === $key || 'pandatask_fullscreen_page' === $key || 'pandatask_focus_mode' === $key ) {
				continue;
			}
			// add_query_arg() merges new values without encoding them
			// (it only re-encodes the host URL's existing query), so a
			// raw & or # in a carried value would add parameters to the
			// destination. Encode here; the destination decodes once.
			$args[ rawurlencode( $key ) ] = rawurlencode( (string) $value );
		}
		$args['pandatask_focus_mode'] = '1';

		return add_query_arg( $args, $host_url );
	}

	/**
	 * The focus-mode template prints its own <title>; stop WordPress printing a
	 * second one from wp_head.
	 *
	 * @return void
	 */
	public function suppressThemeTitle() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		remove_action( 'wp_head', '_wp_render_title_tag', 1 );
	}

    public function disableFullscreenIndexing( $robots ) {
        $robots['noindex']   = true;
        $robots['nofollow']  = true;
        $robots['noarchive'] = true;

        return $robots;
    }

    public function renderFloatingBugReporter() {
        if ( is_admin() ) {
            return;
        }

        $settings = get_option( 'pandatask_bug_tracker_settings', array() );

        $default_visibility = isset( $settings['enable'] ) && $settings['enable'] ? 'logged_in' : 'off';
        $visibility         = isset( $settings['visibility'] ) ? $settings['visibility'] : $default_visibility;

        if ( 'off' === $visibility ) {
            return;
        }

        if ( 'logged_in' === $visibility && ! is_user_logged_in() ) {
            return;
        }

        if ( 'logged_out' === $visibility && is_user_logged_in() ) {
            return;
        }

        if ( empty( $settings['board'] ) ) {
            return;
        }

		$board_name          = $settings['board'];
		$default_assignee_id = isset( $settings['assignee'] ) ? $settings['assignee'] : 0;
		$mount_attributes    = AssetRegistrar::mount_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in AssetRegistrar::mount_attributes().
		?>
		<div id="pandat69-floating-bug-reporter-root"
			class="<?php echo esc_attr( AssetRegistrar::mount_classes( 'pandat69-root' ) ); ?>"<?php echo $mount_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in AssetRegistrar::mount_attributes(). ?>
			data-board-name="<?php echo esc_attr( $board_name ); ?>"
			data-default-assignee-id="<?php echo esc_attr( $default_assignee_id ); ?>">
		</div>
        <?php
    }
}

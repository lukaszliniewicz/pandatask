<?php
/**
 * Focus-mode page title: the board display name is read only after access was
 * granted, so a refused request cannot learn a private group or member name.
 *
 * Renders templates/fullscreen-template.php itself.
 *
 * Run with: php tests/fullscreen-title.php
 */

namespace Pandatask\Application\Board {
	final class BoardService {
		public function getBoardDisplayName( $board_name ) {
			$GLOBALS['ft_lookups'][] = $board_name;
			$names = array(
				'group_7'    => 'Hidden Elders Circle',
				'user_5'     => 'Jo Private-Member',
				'plain_list' => 'Plain List',
			);
			return $names[ $board_name ] ?? $board_name;
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	final class WP_Error {
		private $code;
		private $message;
		private $data;
		public function __construct( $code, $message = '', $data = null ) {
			$this->code = $code;
			$this->message = $message;
			$this->data = $data;
		}
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}

	function __( $message, $domain = null ) { unset( $domain ); return $message; }
	function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( $value ) { return esc_html( $value ); }
	function language_attributes() { echo 'lang="en"'; }
	function bloginfo() { echo 'UTF-8'; }
	function get_bloginfo( $show = '' ) { unset( $show ); return 'Example Site'; }
	function wp_head() {}
	function wp_footer() {}
	function body_class() {}
	function esc_url( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
	function home_url( $path = '' ) { return 'https://example.test' . $path; }
	function do_shortcode( $content ) { return $content; }
	function remove_action( $hook, $callback, $priority = 10 ) { $GLOBALS['ft_removed'][] = array( $hook, $callback, $priority ); return true; }

	require __DIR__ . '/../src/Bootstrap/FrontendRegistrar.php';

	function ft_assert( $condition, $message ) {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
	}

	function ft_render( $board_name, $access ) {
		$pandatask_fullscreen_board_name = $board_name;
		$pandatask_fullscreen_access     = $access;
		ob_start();
		include __DIR__ . '/../templates/fullscreen-template.php';
		return (string) ob_get_clean();
	}

	function ft_title( $html ) {
		preg_match( '#<title>(.*?)</title>#s', $html, $matches );
		return html_entity_decode( $matches[1] ?? '', ENT_QUOTES, 'UTF-8' );
	}

	$forbidden = new WP_Error( 'rest_forbidden', 'You do not have permission.', array( 'status' => 403 ) );
	$signed_out = new WP_Error( 'rest_not_logged_in', 'You must be logged in.', array( 'status' => 401 ) );

	// Refused: no group or member name anywhere in the page, and no lookup at all.
	foreach ( array( 'group_7', 'user_5', 'plain_list', '' ) as $board ) {
		foreach ( array( $forbidden, $signed_out ) as $refusal ) {
			$GLOBALS['ft_lookups'] = array();
			$html = ft_render( $board, $refusal );
			ft_assert( 'Tasks · Focus mode' === ft_title( $html ), "Refused request for '{$board}' did not get the plain title: " . ft_title( $html ) );
			ft_assert( array() === $GLOBALS['ft_lookups'], "Refused request for '{$board}' looked up a display name." );
			foreach ( array( 'Hidden Elders Circle', 'Jo Private-Member', 'Plain List' ) as $secret ) {
				ft_assert( false === strpos( $html, $secret ), "Refused page for '{$board}' contains '{$secret}'." );
			}
		}
	}

	// Allowed: the group name, then the tab title for a member board and an ordinary board.
	$GLOBALS['ft_lookups'] = array();
	ft_assert( 'Hidden Elders Circle · Tasks · Focus mode' === ft_title( ft_render( 'group_7', true ) ), 'Allowed group board did not get "<group> · Tasks · Focus mode".' );
	ft_assert( 'Jo Private-Member · Focus mode' === ft_title( ft_render( 'user_5', true ) ), 'Allowed member board title changed.' );
	ft_assert( 'Plain List · Focus mode' === ft_title( ft_render( 'plain_list', true ) ), 'Allowed ordinary board title changed.' );
	ft_assert( array( 'group_7', 'user_5', 'plain_list' ) === $GLOBALS['ft_lookups'], 'Allowed requests did not look up each display name once.' );

	// The standalone bar does not repeat an allowed board's name (the
	// board heading and the page title carry it) and always offers the
	// way back by site name; a refused request gets the refusal in the
	// bar and no board name anywhere.
	foreach ( array( 'group_7' => 'Hidden Elders Circle', 'user_5' => 'Jo Private-Member', 'plain_list' => 'Plain List' ) as $allowed_board => $allowed_name ) {
		$allowed_html = ft_render( $allowed_board, true );
		preg_match( '#<header class="pandat69-fullscreen-bar">(.*?)</header>#s', $allowed_html, $bar_matches );
		$bar = $bar_matches[1] ?? '';
		ft_assert( false === strpos( $bar, '<h1>' ), "Standalone bar for '{$allowed_board}' repeats the board heading." );
		ft_assert( false === strpos( $bar, $allowed_name ), "Standalone bar for '{$allowed_board}' repeats the board name." );
		ft_assert( false !== strpos( $bar, '<a href="https://example.test/">Back to Example Site</a>' ), "Standalone bar for '{$allowed_board}' has no named way back." );
	}
	$refused_html = ft_render( 'group_7', $forbidden );
	preg_match( '#<header class="pandat69-fullscreen-bar">\s*<h1>(.*?)</h1>#s', $refused_html, $bar_matches );
	ft_assert( 'Access denied' === html_entity_decode( $bar_matches[1] ?? '', ENT_QUOTES, 'UTF-8' ), 'Refused standalone bar did not show the refusal.' );
	ft_assert( false !== strpos( $refused_html, '<a href="https://example.test/">Back to Example Site</a>' ), 'Refused standalone page has no named way back.' );
	$signed_out_html = ft_render( 'group_7', $signed_out );
	preg_match( '#<header class="pandat69-fullscreen-bar">\s*<h1>(.*?)</h1>#s', $signed_out_html, $bar_matches );
	ft_assert( 'Sign in required' === html_entity_decode( $bar_matches[1] ?? '', ENT_QUOTES, 'UTF-8' ), 'Signed-out standalone bar did not ask for sign-in.' );

	// The helper itself gives the plain heading for a refused request.
	ft_assert( 'Tasks' === \Pandatask\Bootstrap\FrontendRegistrar::fullscreenHeading( 'group_7', $forbidden ), 'Helper leaked a name for a refused request.' );

	// WordPress must not print a second <title> from wp_head on this page.
	$GLOBALS['ft_removed'] = array();
	( new \Pandatask\Bootstrap\FrontendRegistrar() )->suppressThemeTitle();
	ft_assert( array( array( 'wp_head', '_wp_render_title_tag', 1 ) ) === $GLOBALS['ft_removed'], 'The theme title tag is not removed from wp_head.' );
	ft_assert( 1 === substr_count( ft_render( 'group_7', true ), '<title>' ), 'The page prints more than one <title>.' );

	echo "Fullscreen title checks passed.\n";
}

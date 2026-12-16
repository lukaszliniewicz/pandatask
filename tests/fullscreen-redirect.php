<?php
/**
 * Focus-mode redirect for the compatibility page (I-18): an allowed
 * request for a board with a host page goes to that page in Focus mode,
 * carrying other parameters across; a refused request, a board with no
 * host page, and a loop back to this page never redirect.
 *
 * Run with: php tests/fullscreen-redirect.php
 */

namespace Pandatask\Application\Board {
	final class BoardService {
		public function getBoardDisplayName( $board_name ) {
			return $board_name;
		}
	}
}

namespace Pandatask\Application\Security {
	final class BoardAccessPolicy {
		public function canReadBoard( $board_name, $user_id ) {
			unset( $board_name, $user_id );
			return true;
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
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
	// Mirrors WordPress add_query_arg(): the host URL's existing query
	// values are re-encoded, but new values are merged raw and are
	// expected to arrive already encoded by the caller. A stub that
	// encoded everything (http_build_query) hid exactly that gap.
	function add_query_arg( $args, $url ) {
		$parts = parse_url( $url );
		$query = array();
		if ( isset( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
			foreach ( $query as $key => $value ) {
				$query[ $key ] = urlencode( (string) $value );
			}
		}
		foreach ( (array) $args as $key => $value ) {
			$query[ $key ] = $value;
		}
		$base  = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? 'example.test' ) . ( $parts['path'] ?? '/' );
		$pairs = array();
		foreach ( $query as $key => $value ) {
			$pairs[] = $key . '=' . $value;
		}
		$fragment = isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';
		return $base . '?' . implode( '&', $pairs ) . $fragment;
	}

	require __DIR__ . '/../src/Bootstrap/FrontendRegistrar.php';

	function fr_assert( $condition, $message ) {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
	}

	function fr_query( $url ) {
		$query = array();
		parse_str( (string) parse_url( (string) $url, PHP_URL_QUERY ), $query );
		return $query;
	}

	$forbidden = new WP_Error( 'rest_forbidden', 'You do not have permission.', array( 'status' => 403 ) );

	// Allowed with a host page: the other parameters cross over, the
	// compatibility parameters do not, and Focus mode is switched on.
	$calls = array();
	$resolver = static function ( $board_name ) use ( &$calls ) {
		$calls[] = $board_name;
		return 'https://example.test/groups/test-env/tasks';
	};
	$url = \Pandatask\Bootstrap\FrontendRegistrar::fullscreenFocusRedirectUrl(
		'group_19',
		true,
		array(
			'board_name'               => 'group_19',
			'pandatask_view'           => 'kanban',
			'open_task'                => '967',
			'pandatask_focus_mode'     => '0',
			'pandatask_fullscreen_page' => '1',
			'nested'                   => array( 'not-a-scalar' ),
		),
		$resolver
	);
	fr_assert( is_string( $url ), 'Allowed board with a host page did not redirect.' );
	fr_assert( 0 === strpos( $url, 'https://example.test/groups/test-env/tasks?' ), 'Redirect did not target the host page: ' . $url );
	$query = fr_query( $url );
	fr_assert( '1' === ( $query['pandatask_focus_mode'] ?? '' ), 'Redirect did not switch Focus mode on.' );
	fr_assert( 'kanban' === ( $query['pandatask_view'] ?? '' ), 'Redirect dropped the view parameter.' );
	fr_assert( '967' === ( $query['open_task'] ?? '' ), 'Redirect dropped the open task parameter.' );
	fr_assert( ! isset( $query['board_name'] ), 'Redirect kept the compatibility board_name parameter.' );
	fr_assert( ! isset( $query['pandatask_fullscreen_page'] ), 'Redirect kept the compatibility page flag.' );
	fr_assert( ! isset( $query['nested'] ), 'Redirect carried a non-scalar parameter.' );
	fr_assert( array( 'group_19' ) === $calls, 'Host resolver was not asked once for the board.' );

	// A host URL that already carries a query keeps it.
	$url = \Pandatask\Bootstrap\FrontendRegistrar::fullscreenFocusRedirectUrl(
		'plain_list',
		true,
		array(),
		static function () {
			return 'https://example.test/board/?page_id=12';
		}
	);
	$query = fr_query( $url );
	fr_assert( '12' === ( $query['page_id'] ?? '' ), 'Redirect dropped the host page query.' );
	fr_assert( '1' === ( $query['pandatask_focus_mode'] ?? '' ), 'Shortcode host redirect did not switch Focus mode on.' );

	// Carried values are encoded: an & or # in a view or open-task value
	// must not add parameters (or a fragment) to the destination.
	$url = \Pandatask\Bootstrap\FrontendRegistrar::fullscreenFocusRedirectUrl(
		'group_19',
		true,
		array(
			'pandatask_view' => 'kanban&open_task=999#frag',
			'open_task'      => '967&pandatask_focus_mode=0#x',
			'label'          => 'a&b#c=d',
		),
		$resolver
	);
	fr_assert( is_string( $url ), 'A redirect with special characters did not build a URL.' );
	fr_assert( false === strpos( $url, '#' ), 'A carried # reached the destination as a fragment: ' . $url );
	fr_assert( false !== strpos( $url, '%26' ) && false !== strpos( $url, '%23' ), 'Carried & and # were not percent-encoded: ' . $url );
	$query = fr_query( $url );
	fr_assert( 'kanban&open_task=999#frag' === ( $query['pandatask_view'] ?? '' ), 'The view parameter did not round-trip as one value.' );
	fr_assert( '967&pandatask_focus_mode=0#x' === ( $query['open_task'] ?? '' ), 'The open task parameter did not round-trip as one value.' );
	fr_assert( 'a&b#c=d' === ( $query['label'] ?? '' ), 'A carried parameter did not round-trip as one value.' );
	fr_assert( '1' === ( $query['pandatask_focus_mode'] ?? '' ), 'A carried value overrode Focus mode on the destination.' );
	fr_assert( 4 === count( $query ), 'Carried values added parameters to the destination: ' . $url );

	// Refused, missing, loopback and hostless requests never redirect,
	// and the host is not even resolved for a refusal.
	$calls = array();
	fr_assert(
		null === \Pandatask\Bootstrap\FrontendRegistrar::fullscreenFocusRedirectUrl( 'group_19', $forbidden, array(), $resolver ),
		'Refused request redirected.'
	);
	fr_assert( array() === $calls, 'Refused request resolved a host page.' );
	fr_assert(
		null === \Pandatask\Bootstrap\FrontendRegistrar::fullscreenFocusRedirectUrl( '', true, array(), $resolver ),
		'Nameless request redirected.'
	);
	fr_assert(
		null === \Pandatask\Bootstrap\FrontendRegistrar::fullscreenFocusRedirectUrl(
			'plain_list',
			true,
			array(),
			static function () {
				return false;
			}
		),
		'Board with no host page redirected instead of the standalone page.'
	);
	fr_assert(
		null === \Pandatask\Bootstrap\FrontendRegistrar::fullscreenFocusRedirectUrl(
			'plain_list',
			true,
			array(),
			static function () {
				return 'https://example.test/pandatask-fullscreen/';
			}
		),
		'Redirect loops back to the compatibility page.'
	);

	echo "Fullscreen redirect checks passed.\n";
}

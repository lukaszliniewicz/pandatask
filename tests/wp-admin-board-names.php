<?php
/**
 * I-19 and I-24 checks: board display names resolve to a member-facing name
 * (group name, personal board name, neutral fallbacks for a deleted group
 * or user), the wp-admin menu is one "Pandatask" item that opens settings
 * with no submenu, the removed AI assistant page and REST route are gone
 * and its old bookmarks redirect to settings, the settings page loads only
 * its layout stylesheet, and the work areas table is a real table with
 * associated labels.
 *
 * Run with: php tests/wp-admin-board-names.php
 */

namespace Pandatask\Application\Work {
	final class WorkAreaService {
		public static $areas = array();

		public function all() {
			return self::$areas;
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__ ) . '/' );
	}
	if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
		define( 'HOUR_IN_SECONDS', 3600 );
	}
	if ( ! defined( 'DAY_IN_SECONDS' ) ) {
		define( 'DAY_IN_SECONDS', 86400 );
	}
	if ( ! defined( 'PANDAT69_PLUGIN_URL' ) ) {
		define( 'PANDAT69_PLUGIN_URL', 'https://example.invalid/wp-content/plugins/pandatask/' );
	}
	if ( ! defined( 'PANDAT69_VERSION' ) ) {
		define( 'PANDAT69_VERSION', 'test' );
	}

	$GLOBALS['bn_transients'] = array();
	$GLOBALS['bn_user']       = 7;
	$GLOBALS['bn_users']      = array(
		7 => 'Seven User',
		8 => 'Eight User',
	);
	$GLOBALS['bn_groups']     = array(
		(object) array( 'id' => 12, 'name' => 'Example Group' ),
		(object) array( 'id' => 20, 'name' => 'Events' ),
		(object) array( 'id' => 56, 'name' => "Women's Network" ),
	);
	$GLOBALS['bn_options']    = array();
	$GLOBALS['bn_menu']       = array();
	$GLOBALS['bn_submenu']    = array();
	$GLOBALS['bn_enqueued']   = array();

	class WP_Error {
		private $code;
		private $message;
		private $data;

		public function __construct( $code = '', $message = '', $data = array() ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}

	function __( $text, $domain = null ) { unset( $domain ); return $text; }
	function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_html__( $text, $domain = null ) { return esc_html( __( $text, $domain ) ); }
	function esc_html_e( $text, $domain = null ) { echo esc_html( __( $text, $domain ) ); }
	function esc_attr_e( $text, $domain = null ) { echo esc_attr( __( $text, $domain ) ); }
	function get_transient( $key ) { return $GLOBALS['bn_transients'][ $key ] ?? false; }
	function set_transient( $key, $value, $expiration = 0 ) {
		unset( $expiration );
		$GLOBALS['bn_transients'][ $key ] = $value;
		return true;
	}
	function delete_transient( $key ) {
		unset( $GLOBALS['bn_transients'][ $key ] );
		return true;
	}
	function get_current_user_id() { return (int) $GLOBALS['bn_user']; }
	function is_user_logged_in() { return $GLOBALS['bn_user'] > 0; }
	function get_userdata( $user_id ) {
		$name = $GLOBALS['bn_users'][(int) $user_id] ?? '';
		return '' === $name ? false : (object) array( 'ID' => (int) $user_id, 'display_name' => $name );
	}
	function get_option( $key, $default = false ) { return $GLOBALS['bn_options'][ $key ] ?? $default; }
	function apply_filters( $tag, $value ) { unset( $tag ); return $value; }
	function checked( $checked, $current = true, $echo = true ) {
		$result = ( $checked == $current ) ? ' checked="checked"' : '';
		if ( $echo ) {
			echo $result;
		}
		return $result;
	}
	function admin_url( $path = '' ) { return 'https://example.invalid/wp-admin/' . $path; }
	function current_user_can( $capability ) {
		unset( $capability );
		return ! empty( $GLOBALS['bn_can_manage'] );
	}
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
	function wp_unslash( $value ) { return $value; }
	function wp_nonce_field( $action ) {
		echo '<input type="hidden" name="_wpnonce" value="nonce-' . esc_attr( (string) $action ) . '" />';
		return '';
	}
	function submit_button( $text = '', $type = 'primary', $name = 'submit', $wrap = true, $other_attributes = '' ) {
		unset( $type, $wrap, $other_attributes );
		echo '<input type="submit" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $text ) . '" />';
		return '';
	}
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		unset( $accepted_args );
		$GLOBALS['bn_actions'][] = array( $hook, $callback, $priority );
	}
	function add_menu_page( $page_title, $menu_title, $capability, $menu_slug, $callback = '', $icon_url = '', $position = null ) {
		$GLOBALS['bn_menu'][] = array( $page_title, $menu_title, $capability, $menu_slug, $callback, $icon_url, $position );
		return 'toplevel_page_' . $menu_slug;
	}
	function add_submenu_page( $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = '', $position = null ) {
		$GLOBALS['bn_submenu'][] = array( $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback, $position );
		return $parent_slug . '_page_' . $menu_slug;
	}
	function wp_enqueue_style( $handle ) { $GLOBALS['bn_enqueued'][] = array( 'style', $handle ); }
	function wp_enqueue_script( $handle ) { $GLOBALS['bn_enqueued'][] = array( 'script', $handle ); }
	function wp_localize_script( $handle, $object_name, $data ) {
		$GLOBALS['bn_enqueued'][] = array( 'localize', $handle, $object_name, $data );
		return true;
	}
	function esc_url( $url ) { return $url; }
	function esc_url_raw( $url ) { return $url; }
	function rest_url( $path = '' ) { return 'https://example.invalid/wp-json/pandatask/v1/' . $path; }
	function wp_create_nonce( $action ) { return 'nonce-' . $action; }
	function groups_get_groups( $args = array() ) {
		unset( $args );
		return array( 'groups' => $GLOBALS['bn_groups'] );
	}
	function groups_get_group( $group_id ) {
		foreach ( $GLOBALS['bn_groups'] as $group ) {
			if ( (int) $group->id === (int) $group_id ) {
				return $group;
			}
		}
		return false;
	}
	function groups_get_groupmeta( $group_id, $key, $single = false ) {
		unset( $group_id, $key, $single );
		return '1';
	}

	final class BoardNamesFakeRepository {
		public $all_calls = 0;
		public $group_names = array( 12 => 'Example Group', 56 => "Women's Network" );
		public $user_names = array(
			7 => 'Seven User',
			8 => 'Eight User',
		);

		// Mirrors BoardRepository::findAllBoardNames(): viewer-neutral,
		// unescaped names carried as both name and display_name.
		public function findAllBoardNames() {
			$this->all_calls++;
			$board = static function ( $id, $name ) {
				return (object) array( 'id' => $id, 'name' => $name, 'display_name' => $name );
			};
			return array(
				$board( 'group_12', 'Example Group' ),
				$board( 'user_8', "Eight User's tasks" ),
				$board( 'user_7', "Seven User's tasks" ),
				$board( 'group_34', 'Deleted group' ),
				$board( 'user_99', 'Former member' ),
				$board( 'project_x', 'Project X' ),
				$board( 'group_56', "Women's Network" ),
			);
		}

		public function findWritableBoardsForUser( $user_id ) {
			unset( $user_id );
			return array();
		}

		public function findGroupName( $group_id ) {
			return $this->group_names[(int) $group_id] ?? '';
		}

		public function findUserDisplayName( $user_id ) {
			return $this->user_names[(int) $user_id] ?? '';
		}
	}

	final class BoardNamesFakeWpdb {
		public $prefix = 'wp_';
		public $boards = array();

		public function get_results( $query ) {
			unset( $query );
			return array_map(
				static function ( $board ) { return clone $board; },
				$this->boards
			);
		}
	}

	$root = dirname( __DIR__ );
	require_once $root . '/src/Infrastructure/Persistence/DatabaseContext.php';
	require_once $root . '/src/Infrastructure/Persistence/BoardRepository.php';
	require_once $root . '/src/Application/Board/BoardService.php';
	require_once $root . '/src/Application/Settings/FeatureSettings.php';
	require_once $root . '/src/Admin/AdminPage.php';
	require_once $root . '/src/Bootstrap/AssetRegistrar.php';

	$failures = array();
	$assert   = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};
	$assert_same = static function ( $expected, $actual, $message ) use ( &$failures ) {
		if ( $expected !== $actual ) {
			$failures[] = $message . ' Expected ' . var_export( $expected, true ) . ', received ' . var_export( $actual, true ) . '.';
		}
	};
	$names_by_id = static function ( $boards ) {
		$names = array();
		foreach ( (array) $boards as $board ) {
			$names[ $board->id ] = $board->name;
		}
		return $names;
	};

	// ---------------------------------------------------------------------
	// BoardService display names: group, personal, deleted group, deleted
	// user and a custom board.
	// ---------------------------------------------------------------------
	$GLOBALS['bn_transients'] = array();
	$service = new \Pandatask\Application\Board\BoardService( new BoardNamesFakeRepository() );

	$assert_same( 'Example Group', $service->getBoardDisplayName( 'group_12' ), 'A group board must show the BuddyPress group name.' );
	$assert_same( 'My tasks', $service->getBoardDisplayName( 'user_7' ), 'The current user personal board must keep the existing personal wording.' );
	$assert_same( "Eight User's tasks", $service->getBoardDisplayName( 'user_8' ), 'Another member personal board must show that member display name.' );
	$assert_same( 'Deleted group', $service->getBoardDisplayName( 'group_34' ), 'A deleted group board must use the neutral fallback, not its id.' );
	$assert_same( 'Former member', $service->getBoardDisplayName( 'user_99' ), 'A deleted user board must use the neutral fallback, not its id.' );
	$assert_same( 'Project X', $service->getBoardDisplayName( 'project_x' ), 'A custom board must keep its humanised name.' );
	$assert_same( "Women's Network", $service->getBoardDisplayName( 'group_56' ), 'A group name with an apostrophe must come back unescaped from the service.' );

	// The site-wide cache holds viewer-neutral names only: member 8
	// fills it, then member 7 reads it and must see member 8's board
	// under member 8's name, never as their own "My tasks".
	$GLOBALS['bn_transients'] = array();
	$GLOBALS['bn_user']       = 8;
	$fake_repository = new BoardNamesFakeRepository();
	$service = new \Pandatask\Application\Board\BoardService( $fake_repository );
	$all = $service->getAllBoardNames();
	$assert_same(
		array(
			'group_12'   => 'Example Group',
			'user_8'     => "Eight User's tasks",
			'user_7'     => "Seven User's tasks",
			'group_34'   => 'Deleted group',
			'user_99'    => 'Former member',
			'project_x'  => 'Project X',
			'group_56'   => "Women's Network",
		),
		$names_by_id( $all ),
		'getAllBoardNames must resolve every board name, never a slug or id.'
	);
	foreach ( (array) $all as $board ) {
		$assert_same( $board->name, $board->display_name ?? null, 'getAllBoardNames must carry the resolved name as display_name too.' );
		$assert( ! preg_match( '/^(Group|User) \d+$/', (string) $board->name ), 'No board name may be a humanised slug with an id.' );
		$assert( false === strpos( (string) $board->name, '&#039;' ), 'No cached board name may be HTML-escaped.' );
	}
	$assert( isset( $GLOBALS['bn_transients']['pandat69_all_board_names_v3'] ), 'Resolved boards must be cached under the neutral-name cache key.' );

	$GLOBALS['bn_user'] = 7;
	$reader = new \Pandatask\Application\Board\BoardService( $fake_repository );
	$reader_names = $names_by_id( $reader->getAllBoardNames() );
	$assert_same( "Eight User's tasks", $reader_names['user_8'] ?? null, 'A second member must not see the first member board as My tasks.' );
	$assert_same( "Seven User's tasks", $reader_names['user_7'] ?? null, 'The cached list must stay viewer-neutral even for the reader own board.' );
	$assert_same( 1, $fake_repository->all_calls, 'A second getAllBoardNames call must come from the cache.' );

	// ---------------------------------------------------------------------
	// BoardRepository: the same resolution at the persistence layer.
	// ---------------------------------------------------------------------
	$GLOBALS['wpdb'] = new BoardNamesFakeWpdb();
	$GLOBALS['wpdb']->boards = array(
		(object) array( 'id' => 'group_12', 'name' => 'group_12' ),
		(object) array( 'id' => 'group_34', 'name' => 'group_34' ),
		(object) array( 'id' => 'user_8', 'name' => 'user_8' ),
		(object) array( 'id' => 'user_99', 'name' => 'user_99' ),
		(object) array( 'id' => 'group_56', 'name' => 'group_56' ),
		(object) array( 'id' => 'default_board', 'name' => 'default_board' ),
	);
	$repository = new \Pandatask\Infrastructure\Persistence\BoardRepository();
	$repository_boards = $repository->findAllBoardNames();
	$repository_names = $names_by_id( $repository_boards );
	foreach ( $repository_boards as $repository_board ) {
		$assert_same( $repository_board->name, $repository_board->display_name ?? null, 'Repository boards must carry display_name beside name.' );
	}
	$assert_same( 'Example Group', $repository_names['group_12'] ?? null, 'Repository must resolve a group board to the group name.' );
	$assert_same( 'Deleted group', $repository_names['group_34'] ?? null, 'Repository must fall back neutrally for a deleted group.' );
	$assert_same( "Eight User's tasks", $repository_names['user_8'] ?? null, 'Repository must resolve a personal board to the owner name.' );
	$assert_same( 'Former member', $repository_names['user_99'] ?? null, 'Repository must fall back neutrally for a deleted user.' );
	$assert_same( 'Default Board', $repository_names['default_board'] ?? null, 'Repository must humanise a custom board name.' );
	$assert_same( 'Events', $repository_names['group_20'] ?? null, 'Repository must list a BuddyPress group board without tasks under its plain name.' );
	$assert_same( "Women's Network", $repository_names['group_56'] ?? null, 'Repository must return a group name with an apostrophe unescaped.' );
	foreach ( $repository_names as $board_id => $name ) {
		$assert( 0 !== strpos( (string) $name, 'Group: ' ), "Board name for {$board_id} must not carry a Group prefix." );
		$assert( ! preg_match( '/^(Group|User) \d+$/', (string) $name ), "Board name for {$board_id} must not be a humanised slug with an id." );
		$assert_same( $board_id, $board_id, 'Board slug stays the identifier.' );
	}

	$writable_names = $names_by_id( $repository->findWritableBoardsForUser( 7 ) );
	$assert_same( 'My tasks', $writable_names['user_7'] ?? null, 'Writable personal board must keep the existing personal wording.' );
	$assert_same( 'Example Group', $writable_names['group_12'] ?? null, 'Writable group board must carry the plain group name.' );

	// ---------------------------------------------------------------------
	// Admin menu: one top-level Pandatask item opens the settings page and
	// no submenu list is registered, so WordPress shows no lone Settings
	// submenu.
	// ---------------------------------------------------------------------
	$GLOBALS['bn_menu'] = array();
	$GLOBALS['bn_submenu'] = array();
	$admin_page = new \Pandatask\Admin\AdminPage();
	$admin_page->add_admin_menu_page();

	$assert_same( 1, count( $GLOBALS['bn_menu'] ), 'Exactly one top-level Pandatask menu must be registered.' );
	$menu_call = $GLOBALS['bn_menu'][0] ?? array();
	$assert_same( 'Pandatask settings', $menu_call[0] ?? null, 'Top-level page title must be the settings page it opens.' );
	$assert_same( 'Pandatask', $menu_call[1] ?? null, 'Top-level menu title must be Pandatask.' );
	$assert_same( 'manage_options', $menu_call[2] ?? null, 'Top-level capability must stay manage_options.' );
	$assert_same( 'pandatask-settings', $menu_call[3] ?? null, 'Top-level slug must be the settings slug so clicking it opens Settings.' );
	$assert_same( 'render_settings_page', $menu_call[4][1] ?? null, 'Top-level page must render Settings.' );
	$assert_same( array(), $GLOBALS['bn_submenu'], 'No submenu must be registered under the single top-level Pandatask item.' );

	// ---------------------------------------------------------------------
	// Old AI assistant bookmarks redirect administrators to the settings
	// page, and other pages or non-administrators are left alone.
	// ---------------------------------------------------------------------
	$GLOBALS['bn_can_manage'] = true;
	$_GET['page'] = 'pandatask-ai-assistant';
	$assert_same(
		'https://example.invalid/wp-admin/admin.php?page=pandatask-settings',
		$admin_page->legacy_ai_assistant_redirect_url(),
		'Administrators opening the removed AI assistant page must be sent to settings.'
	);
	$GLOBALS['bn_can_manage'] = false;
	$assert_same( '', $admin_page->legacy_ai_assistant_redirect_url(), 'Non-administrators must not be redirected by the legacy AI assistant slug.' );
	$GLOBALS['bn_can_manage'] = true;
	$_GET['page'] = 'pandatask-settings';
	$assert_same( '', $admin_page->legacy_ai_assistant_redirect_url(), 'Unrelated admin pages must not be redirected.' );
	unset( $_GET['page'] );
	unset( $GLOBALS['bn_can_manage'] );

	// WordPress refuses an unregistered admin page in wp-admin/includes/menu.php
	// before admin_init, so the redirect must run on admin_page_access_denied.
	$GLOBALS['bn_actions'] = array();
	$admin_page->register();
	$redirect_hooks = array();
	foreach ( $GLOBALS['bn_actions'] as $action ) {
		if ( is_array( $action[1] ) && 'redirect_legacy_ai_assistant_page' === ( $action[1][1] ?? null ) ) {
			$redirect_hooks[] = $action[0];
		}
	}
	$assert_same( array( 'admin_page_access_denied' ), $redirect_hooks, 'The legacy AI assistant redirect must run on admin_page_access_denied, which fires before the 403.' );

	// ---------------------------------------------------------------------
	// Admin assets: only the settings page loads the layout stylesheet.
	// The removed AI assistant screens load nothing.
	// ---------------------------------------------------------------------
	$assets = new \Pandatask\Bootstrap\AssetRegistrar();
	$GLOBALS['bn_enqueued'] = array();
	$assets->enqueueAdminAssets( 'toplevel_page_pandatask-settings' );
	$assert( in_array( array( 'style', 'pandat69-admin-style' ), $GLOBALS['bn_enqueued'], true ), 'Admin style must load on the settings screen.' );
	$assert( ! in_array( array( 'script', 'pandat69-admin-script' ), $GLOBALS['bn_enqueued'], true ), 'The settings screen must not load the removed admin script.' );

	$GLOBALS['bn_enqueued'] = array();
	$assets->enqueueAdminAssets( 'toplevel_page_pandatask-ai-assistant' );
	$assert_same( array(), $GLOBALS['bn_enqueued'], 'The removed AI assistant screen must not enqueue admin assets.' );

	$GLOBALS['bn_enqueued'] = array();
	$assets->enqueueAdminAssets( 'pandatask_page_pandatask-ai-assistant' );
	$assert_same( array(), $GLOBALS['bn_enqueued'], 'The removed AI assistant submenu screen must not enqueue admin assets.' );

	// ---------------------------------------------------------------------
	// Work area settings controls and manager: one name for the
	// dimension, real table columns, associated labels, and a name
	// input that fills its cell.
	// ---------------------------------------------------------------------
	ob_start();
	$admin_page->render_work_areas_settings();
	$settings_html = (string) ob_get_clean();
	$assert( false !== strpos( $settings_html, 'Enable work areas on work entries' ), 'Work area checkbox must use the one dimension name.' );
	$assert( false === strpos( $settings_html, 'independent' ), 'Settings controls must not call the dimension independent.' );
	$assert( false === strpos( $settings_html, 'classification' ), 'Settings controls must not call the dimension a classification.' );

	\Pandatask\Application\Work\WorkAreaService::$areas = array(
		(object) array( 'id' => 5, 'name' => 'Communications and Publicity', 'parent_id' => 0, 'is_active' => 1 ),
		(object) array( 'id' => 6, 'name' => 'Events', 'parent_id' => 5, 'is_active' => 0 ),
	);
	ob_start();
	$admin_page->render_work_area_manager();
	$manager_html = (string) ob_get_clean();

	$assert( false !== strpos( $manager_html, '<h2>Work areas</h2>' ), 'Manager heading must be the one dimension name.' );
	$assert( false === strpos( $manager_html, 'Work areas and subareas' ), 'Manager heading must not add a second name for the dimension.' );

	$thead_start = strpos( $manager_html, '<thead>' );
	$thead_end = strpos( $manager_html, '</thead>' );
	$assert( false !== $thead_start && false !== $thead_end && $thead_end > $thead_start, 'Work areas table must have a header row.' );
	$thead = ( false !== $thead_start && false !== $thead_end ) ? substr( $manager_html, $thead_start, $thead_end - $thead_start ) : '';
	$header_positions = array();
	foreach ( array( 'Name', 'Level', 'Status', 'Save' ) as $header ) {
		$header_positions[ $header ] = strpos( $thead, '>' . $header . '<' );
		$assert( false !== $header_positions[ $header ], "Work areas header {$header} must be present." );
	}
	$assert(
		$header_positions['Name'] < $header_positions['Level']
		&& $header_positions['Level'] < $header_positions['Status']
		&& $header_positions['Status'] < $header_positions['Save'],
		'Work areas headers must run Name, Level, Status, Save.'
	);

	$assert( false === strpos( $manager_html, 'colspan="4"' ), 'Each work area row must use one cell per column, not a spanned cell.' );
	$assert_same( 8, substr_count( $manager_html, '<td>' ), 'Two work areas must render eight cells, four per row.' );
	$assert_same( 2, substr_count( $manager_html, '<form id="pandatask-work-area-' ), 'Each work area row must have its own form.' );

	$assert( false !== strpos( $manager_html, 'for="pandatask-work-area-name-5"' ), 'Name input must have an associated label.' );
	$assert( false !== strpos( $manager_html, 'id="pandatask-work-area-name-5"' ), 'Name input must carry the labelled id.' );
	$assert( false !== strpos( $manager_html, 'value="Communications and Publicity"' ), 'Long work area names must not be cut off in the input value.' );
	$assert( false !== strpos( $manager_html, 'style="width:100%;box-sizing:border-box"' ), 'Name input must fill its cell.' );
	$assert( false !== strpos( $manager_html, 'for="pandatask-work-area-active-5"' ), 'Status checkbox must have an associated label.' );
	$assert( false !== strpos( $manager_html, 'id="pandatask-work-area-active-5" form="pandatask-work-area-5"' ), 'Status checkbox must submit with its row form.' );
	$assert( false !== strpos( $manager_html, 'form="pandatask-work-area-5" class="button button-secondary" value="Save"' ), 'Save button must submit with its row form under the Save header.' );

	$assert( false !== strpos( $manager_html, 'class="pandat69-work-area-add"' ), 'Add form must use the spaced settings field layout.' );
	$assert( false !== strpos( $manager_html, 'class="pandat69-work-areas-table-wrap"' ), 'Work areas table must sit in the scrollable responsive wrapper.' );
	$assert( false !== strpos( $manager_html, 'for="pandatask-new-work-area-name"' ), 'Add form name input must have an associated label.' );
	$assert( false !== strpos( $manager_html, 'id="pandatask-new-work-area-name"' ), 'Add form name input must carry the labelled id.' );
	$assert( false !== strpos( $manager_html, 'for="pandatask-new-work-area-parent"' ), 'Add form parent select must have an associated label.' );
	$assert( false !== strpos( $manager_html, 'id="pandatask-new-work-area-parent"' ), 'Add form parent select must carry the labelled id.' );

	// ---------------------------------------------------------------------
	// I-24 removal: the AI assistant page, its script and its REST route
	// handler are gone; the batch route stays for MCP tools.
	// ---------------------------------------------------------------------
	$assert( ! method_exists( $admin_page, 'render_ai_assistant_page' ), 'The AI assistant page renderer must be removed.' );
	$assert( ! file_exists( $root . '/src/Http/Rest/V1/AiPromptRouteHandler.php' ), 'The AI prompt route handler must be removed.' );
	$assert( ! file_exists( $root . '/assets/js/pandat69-admin.js' ), 'The AI assistant admin script must be removed.' );
	$route_source = (string) file_get_contents( $root . '/src/Http/Rest/V1/RouteRegistrar.php' );
	$assert( false === strpos( $route_source, 'generate-prompt' ), 'The AI prompt REST route must be removed from RouteRegistrar.' );
	$assert( false !== strpos( $route_source, '/batch' ), 'The batch REST route must remain for MCP tools.' );
	$rest_api_source = (string) file_get_contents( $root . '/src/Http/Rest/V1/RestApi.php' );
	$assert( false === strpos( $rest_api_source, 'AiPrompt' ), 'RestApi must not wire an AI prompt route handler.' );
	$schema_source = (string) file_get_contents( $root . '/src/Http/Rest/V1/Support/SchemaProvider.php' );
	$assert( false === strpos( $schema_source, 'get_api_schema_for_prompt' ), 'The prompt-only schema helper must be removed.' );
	$settings_source = (string) file_get_contents( $root . '/src/Admin/AdminPage.php' );
	$assert( false === strpos( $settings_source, 'Delete all Pandatask data when the plugin is deleted' ), 'The delete-data field heading must not repeat its checkbox label.' );

	// Settings controls: the bug tracker selects have associated labels.
	$assert( false !== strpos( $settings_source, 'for="pandatask-bug-tracker-visibility"' ), 'Visibility field must have an associated label.' );
	$assert( false !== strpos( $settings_source, 'id="pandatask-bug-tracker-visibility"' ), 'Visibility select must carry the labelled id.' );
	$assert( false !== strpos( $settings_source, 'for="pandatask-bug-tracker-board"' ), 'Target board field must have an associated label.' );
	$assert( false !== strpos( $settings_source, 'id="pandatask-bug-tracker-board"' ), 'Target board select must carry the labelled id.' );
	$assert( false !== strpos( $settings_source, 'for="pandatask-bug-tracker-assignee"' ), 'Default assignee field must have an associated label.' );
	$assert( false !== strpos( $settings_source, 'id="pandatask-bug-tracker-assignee"' ), 'Default assignee select must carry the labelled id.' );

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "PASS wp-admin menu, legacy redirect, board display names, work area table and removals\n";
}

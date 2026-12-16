<?php
/**
 * M04-01 checks: the OAuth initial scope setting, its install/upgrade
 * seeding, and the conditional settings field. No WordPress bootstrap.
 *
 * Run with: php tests/oauth-scope-setting.php
 */

namespace WpMcpConnect\WordPress {
	final class Plugin {
		public static function instance(): ?self {
			$instance = $GLOBALS['oauth_setting_companion_instance'] ?? null;
			return $instance instanceof self ? $instance : null;
		}
	}
}

namespace {

	use Pandatask\Admin\AdminPage;
	use Pandatask\Application\Settings\OAuthScopeSetting;
	use Pandatask\Infrastructure\Setup\DatabaseLifecycle;
	use Pandatask\Mcp\OAuthOperationManifest;

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', sys_get_temp_dir() . '/pandatask-oauth-scope-absent-' . getmypid() . '/' );
	}
	if ( ! defined( 'DAY_IN_SECONDS' ) ) {
		define( 'DAY_IN_SECONDS', 86400 );
	}

	$GLOBALS['oauth_setting_options']        = array();
	$GLOBALS['oauth_setting_option_writes']  = array();
	$GLOBALS['oauth_setting_companion_instance'] = null;
	$GLOBALS['oauth_setting_registered']    = array();
	$GLOBALS['oauth_setting_sections']      = array();
	$GLOBALS['oauth_setting_fields']        = array();

	function get_option( $key, $default = false ) {
		return array_key_exists( $key, $GLOBALS['oauth_setting_options'] ) ? $GLOBALS['oauth_setting_options'][ $key ] : $default;
	}

	function add_option( $key, $value = '', $deprecated = '', $autoload = 'yes' ) {
		if ( array_key_exists( $key, $GLOBALS['oauth_setting_options'] ) ) {
			return false;
		}
		$GLOBALS['oauth_setting_options'][ $key ] = $value;
		$GLOBALS['oauth_setting_option_writes'][] = array( 'add', $key, $value, $autoload );
		return true;
	}

	function update_option( $key, $value, $autoload = null ) {
		$GLOBALS['oauth_setting_options'][ $key ] = $value;
		$GLOBALS['oauth_setting_option_writes'][] = array( 'update', $key, $value, $autoload );
		return true;
	}

	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}

	function wp_normalize_path( $path ) {
		return str_replace( '\\', '/', (string) $path );
	}

	function __( $text, $domain = null ) {
		unset( $domain );
		return $text;
	}

	function esc_html( $value ) {
		return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
	}

	function esc_attr( $value ) {
		return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
	}

	function esc_html__( $text, $domain = null ) {
		return esc_html( __( $text, $domain ) );
	}

	function esc_html_e( $text, $domain = null ) {
		echo esc_html__( $text, $domain );
	}

	function esc_attr__( $text, $domain = null ) {
		return esc_attr( __( $text, $domain ) );
	}

	function esc_attr_e( $text, $domain = null ) {
		echo esc_attr__( $text, $domain );
	}

	function checked( $checked, $current = true, $echo = true ) {
		$result = (string) $checked === (string) $current ? ' checked="checked"' : '';
		if ( $echo ) {
			echo $result;
		}
		return $result;
	}

	function register_setting( $group, $name, $args = array() ) {
		$GLOBALS['oauth_setting_registered'][ $name ] = array(
			'group' => $group,
			'args'  => $args,
		);
	}

	function add_settings_section( $id, $title, $callback, $page ) {
		$GLOBALS['oauth_setting_sections'][ $id ] = array(
			'title'    => $title,
			'callback' => $callback,
			'page'     => $page,
		);
	}

	function add_settings_field( $id, $title, $callback, $page, $section = null ) {
		$GLOBALS['oauth_setting_fields'][ $id ] = array(
			'title'    => $title,
			'callback' => $callback,
			'page'     => $page,
			'section'  => $section,
		);
	}

	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		unset( $hook, $callback, $priority, $accepted_args );
	}

	class OAuthScopeSettingWpdb {
		public $prefix = 'wp_';

		public function get_charset_collate() {
			return '';
		}
	}

	$GLOBALS['wpdb'] = new OAuthScopeSettingWpdb();

	require dirname( __DIR__ ) . '/vendor/autoload.php';

	$checks = 0;
	function oauth_setting_assert( bool $condition, string $message ): void {
		global $checks;
		++$checks;
		if ( ! $condition ) {
			throw new RuntimeException( 'FAIL: ' . $message );
		}
	}

	$manifest = new OAuthOperationManifest();

	// ---------------------------------------------------------------------
	// The setting class: absent, read_write, all and junk.
	// ---------------------------------------------------------------------
	$narrow = array( 'pandatask.read', 'pandatask.write' );
	$full   = $manifest->scopes();
	$GLOBALS['oauth_setting_options'] = array();
	oauth_setting_assert( 'read_write' === OAuthScopeSetting::value(), 'An absent setting reads as read_write.' );
	oauth_setting_assert(
		$narrow === OAuthScopeSetting::initial_scopes( $narrow, $full ),
		'An absent setting registers the narrow initial scopes.'
	);

	$GLOBALS['oauth_setting_options'][ OAuthScopeSetting::OPTION ] = 'read_write';
	oauth_setting_assert( 'read_write' === OAuthScopeSetting::value(), 'read_write is preserved.' );
	oauth_setting_assert(
		$narrow === OAuthScopeSetting::initial_scopes( $narrow, $full ),
		'read_write registers the narrow initial scopes.'
	);

	$GLOBALS['oauth_setting_options'][ OAuthScopeSetting::OPTION ] = 'all';
	oauth_setting_assert( 'all' === OAuthScopeSetting::value(), 'all is preserved.' );
	oauth_setting_assert(
		$full === OAuthScopeSetting::initial_scopes( $narrow, $full ),
		'all registers the complete scope vocabulary.'
	);

	foreach ( array( 'junk', '', 'READ_WRITE', 'everything' ) as $junk ) {
		$GLOBALS['oauth_setting_options'][ OAuthScopeSetting::OPTION ] = $junk;
		oauth_setting_assert( 'read_write' === OAuthScopeSetting::value(), 'An unknown stored value reads as read_write: ' . var_export( $junk, true ) );
		oauth_setting_assert(
			$narrow === OAuthScopeSetting::initial_scopes( $narrow, $full ),
			'An unknown stored value registers the narrow initial scopes.'
		);
	}

	oauth_setting_assert( 'read_write' === OAuthScopeSetting::sanitize( 'read_write' ), 'read_write sanitises to itself.' );
	oauth_setting_assert( 'all' === OAuthScopeSetting::sanitize( 'all' ), 'all sanitises to itself.' );
	foreach ( array( 'junk', '', 'everything', array( 'all' ), null, 1 ) as $junk ) {
		oauth_setting_assert( 'read_write' === OAuthScopeSetting::sanitize( $junk ), 'A junk submission sanitises to read_write: ' . var_export( $junk, true ) );
	}

	// ---------------------------------------------------------------------
	// Install and upgrade rule.
	// ---------------------------------------------------------------------
	$GLOBALS['oauth_setting_options']       = array();
	$GLOBALS['oauth_setting_option_writes'] = array();
	DatabaseLifecycle::activate();
	oauth_setting_assert( 'read_write' === ( $GLOBALS['oauth_setting_options'][ OAuthScopeSetting::OPTION ] ?? null ), 'Fresh activation seeds read_write.' );
	oauth_setting_assert( array() === array_filter( $GLOBALS['oauth_setting_option_writes'], static fn( $write ) => 'pandat69_db_version' === $write[1] ), 'The seed precedes table creation and no database version is written when tables cannot be created.' );

	$GLOBALS['oauth_setting_options']       = array( 'pandat69_db_version' => '1.0.32' );
	$GLOBALS['oauth_setting_option_writes'] = array();
	DatabaseLifecycle::activate();
	oauth_setting_assert( 'all' === ( $GLOBALS['oauth_setting_options'][ OAuthScopeSetting::OPTION ] ?? null ), 'Reactivation of an existing installation seeds all.' );
	oauth_setting_assert( '1.0.32' === $GLOBALS['oauth_setting_options']['pandat69_db_version'], 'Reactivation leaves the stored database version alone when tables cannot be created.' );

	foreach ( array( 'read_write', 'all', 'junk' ) as $stored ) {
		$GLOBALS['oauth_setting_options']       = array(
			'pandat69_db_version'                  => '1.0.32',
			OAuthScopeSetting::OPTION              => $stored,
		);
		$GLOBALS['oauth_setting_option_writes'] = array();
		DatabaseLifecycle::activate();
		oauth_setting_assert( $stored === $GLOBALS['oauth_setting_options'][ OAuthScopeSetting::OPTION ], 'Activation never overwrites a stored value: ' . $stored );
		oauth_setting_assert( array() === $GLOBALS['oauth_setting_option_writes'], 'Activation writes no option when the setting is already stored.' );
	}

	$GLOBALS['oauth_setting_options']       = array( 'pandat69_db_version' => '1.0.33' );
	$GLOBALS['oauth_setting_option_writes'] = array();
	DatabaseLifecycle::updateDbCheck();
	oauth_setting_assert( 'all' === ( $GLOBALS['oauth_setting_options'][ OAuthScopeSetting::OPTION ] ?? null ), 'Load-time backfill on an existing installation seeds all before the version check.' );
	oauth_setting_assert( array( array( 'add', OAuthScopeSetting::OPTION, 'all', 'yes' ) ) === $GLOBALS['oauth_setting_option_writes'], 'The load-time backfill performs one autoloaded add and nothing else.' );

	$GLOBALS['oauth_setting_options']       = array();
	$GLOBALS['oauth_setting_option_writes'] = array();
	DatabaseLifecycle::updateDbCheck();
	oauth_setting_assert( 'read_write' === ( $GLOBALS['oauth_setting_options'][ OAuthScopeSetting::OPTION ] ?? null ), 'Load-time check on a fresh install that skipped activation pins read_write.' );
	oauth_setting_assert( ! array_key_exists( 'pandat69_db_version', $GLOBALS['oauth_setting_options'] ), 'Load-time check does not record a database version when tables cannot be created.' );

	// Two loads of a fresh install without activation: the first load's table
	// creation records a database version (simulated here), and the second load
	// must not read that as an existing installation.
	$GLOBALS['oauth_setting_options']       = array();
	$GLOBALS['oauth_setting_option_writes'] = array();
	DatabaseLifecycle::updateDbCheck();
	$GLOBALS['oauth_setting_options']['pandat69_db_version'] = '1.0.33';
	DatabaseLifecycle::updateDbCheck();
	oauth_setting_assert( 'read_write' === ( $GLOBALS['oauth_setting_options'][ OAuthScopeSetting::OPTION ] ?? null ), 'A fresh install without activation stays read_write on its second load.' );
	oauth_setting_assert( 1 === count( array_filter( $GLOBALS['oauth_setting_option_writes'], static fn( $write ) => OAuthScopeSetting::OPTION === $write[1] ) ), 'The setting is written once across both loads.' );

	$GLOBALS['oauth_setting_options']       = array(
		'pandat69_db_version'     => '1.0.33',
		OAuthScopeSetting::OPTION => 'read_write',
	);
	$GLOBALS['oauth_setting_option_writes'] = array();
	DatabaseLifecycle::updateDbCheck();
	oauth_setting_assert( 'read_write' === $GLOBALS['oauth_setting_options'][ OAuthScopeSetting::OPTION ], 'Load-time check after fresh activation keeps read_write.' );
	oauth_setting_assert( array() === $GLOBALS['oauth_setting_option_writes'], 'Load-time check after fresh activation writes nothing.' );

	// ---------------------------------------------------------------------
	// Settings field: shown only with the companion, sanitised, and in the
	// existing settings group whose options.php form carries the nonce and
	// manage_options check.
	// ---------------------------------------------------------------------
	$GLOBALS['oauth_setting_options']           = array();
	$GLOBALS['oauth_setting_registered']        = array();
	$GLOBALS['oauth_setting_sections']          = array();
	$GLOBALS['oauth_setting_fields']            = array();
	$GLOBALS['oauth_setting_companion_instance'] = null;
	$admin_page                                 = new AdminPage();
	$admin_page->register_settings();

	oauth_setting_assert(
		isset( $GLOBALS['oauth_setting_registered'][ OAuthScopeSetting::OPTION ] )
		&& 'pandatask_settings_group' === $GLOBALS['oauth_setting_registered'][ OAuthScopeSetting::OPTION ]['group']
		&& array( $admin_page, 'sanitize_oauth_initial_scopes' ) === $GLOBALS['oauth_setting_registered'][ OAuthScopeSetting::OPTION ]['args']['sanitize_callback'],
		'The OAuth setting is registered in the existing settings group with its sanitize callback.'
	);
	oauth_setting_assert( ! isset( $GLOBALS['oauth_setting_sections']['pandatask_ai_connections_section'] ), 'The AI connections section is not registered without the companion.' );
	oauth_setting_assert( ! isset( $GLOBALS['oauth_setting_fields']['pandatask_oauth_initial_scopes'] ), 'The OAuth setting field is not registered without the companion.' );

	ob_start();
	$admin_page->render_oauth_initial_scopes_field();
	oauth_setting_assert( '' === (string) ob_get_clean(), 'The OAuth setting field renders nothing without the companion.' );

	$GLOBALS['oauth_setting_sections'] = array();
	$GLOBALS['oauth_setting_fields']   = array();
	$GLOBALS['oauth_setting_companion_instance'] = new \WpMcpConnect\WordPress\Plugin();
	$admin_page->register_settings();

	oauth_setting_assert(
		isset( $GLOBALS['oauth_setting_sections']['pandatask_ai_connections_section'] )
		&& 'AI connections (MCP)' === $GLOBALS['oauth_setting_sections']['pandatask_ai_connections_section']['title'],
		'The AI connections (MCP) section appears with the companion.'
	);
	oauth_setting_assert(
		isset( $GLOBALS['oauth_setting_fields']['pandatask_oauth_initial_scopes'] )
		&& 'pandatask_ai_connections_section' === $GLOBALS['oauth_setting_fields']['pandatask_oauth_initial_scopes']['section']
		&& array( $admin_page, 'render_oauth_initial_scopes_field' ) === $GLOBALS['oauth_setting_fields']['pandatask_oauth_initial_scopes']['callback'],
		'The OAuth setting field appears under the AI connections section with the companion.'
	);

	$GLOBALS['oauth_setting_options'] = array();
	ob_start();
	$admin_page->render_oauth_initial_scopes_field();
	$field_html = (string) ob_get_clean();
	foreach (
		array(
			'Read and write tasks (recommended)',
			'Everything the account may do',
			'New connections ask for the chosen permissions at first consent.',
			'claude.ai',
			'Claude Code',
			'Existing connections keep what they were granted.',
			'name="pandatask_oauth_initial_scopes"',
			'value="read_write"',
			'value="all"',
			'for="pandatask-oauth-initial-scopes-read-write"',
			'for="pandatask-oauth-initial-scopes-all"',
		) as $expected_copy
	) {
		oauth_setting_assert( str_contains( $field_html, $expected_copy ), 'The OAuth setting field renders: ' . $expected_copy );
	}
	oauth_setting_assert(
		1 === preg_match( '/id="pandatask-oauth-initial-scopes-read-write"[^>]*\schecked="checked"/', $field_html )
		&& 1 !== preg_match( '/id="pandatask-oauth-initial-scopes-all"[^>]*\schecked="checked"/', $field_html ),
		'An absent setting selects read_write.'
	);

	$GLOBALS['oauth_setting_options'][ OAuthScopeSetting::OPTION ] = 'all';
	ob_start();
	$admin_page->render_oauth_initial_scopes_field();
	$all_html = (string) ob_get_clean();
	oauth_setting_assert(
		1 === preg_match( '/id="pandatask-oauth-initial-scopes-all"[^>]*\schecked="checked"/', $all_html )
		&& 1 !== preg_match( '/id="pandatask-oauth-initial-scopes-read-write"[^>]*\schecked="checked"/', $all_html ),
		'A stored all value selects the all radio.'
	);

	oauth_setting_assert( 'all' === $admin_page->sanitize_oauth_initial_scopes( 'all' ), 'The settings sanitize callback keeps all.' );
	oauth_setting_assert( 'read_write' === $admin_page->sanitize_oauth_initial_scopes( 'read_write' ), 'The settings sanitize callback keeps read_write.' );
	oauth_setting_assert( 'read_write' === $admin_page->sanitize_oauth_initial_scopes( 'public' ), 'The settings sanitize callback maps any other value to read_write.' );

	$admin_source = (string) file_get_contents( dirname( __DIR__ ) . '/src/Admin/AdminPage.php' );
	oauth_setting_assert(
		false !== strpos( $admin_source, "settings_fields( 'pandatask_settings_group' )" )
		&& false !== strpos( $admin_source, 'action="options.php"' ),
		'The field posts through the existing options.php form and its settings group nonce.'
	);
	oauth_setting_assert( false === strpos( $admin_source, 'admin_post_nopriv_' ), 'No unauthenticated settings save handler is added.' );

	echo "OAuth initial scope setting checks passed ({$checks} assertions).\n";
}

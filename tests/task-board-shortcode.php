<?php
/**
 * Shortcode access and BuddyPress notices (O-07, SA-05 and SA-06), plus the
 * WordPress 6.6 floor. Synthetic WordPress stubs, no database.
 *
 * Run with: php tests/task-board-shortcode.php
 */
declare(strict_types=1);

namespace Pandatask\Bootstrap {
	final class AssetRegistrar {
		public static function enqueueFrontendAssetHandles(): void {}
		public static function mount_classes( string $base ): string { return $base; }
		public static function mount_attributes( string $context = 'mount' ): string { return ''; }
	}
}

namespace {
	final class WP_Error {
		public function __construct( public string $code, public string $message = '', public array $data = array() ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): mixed { return $this->data; }
	}

	function get_current_user_id(): int { return (int) ( $GLOBALS['shortcode_uid'] ?? 0 ); }
	function current_user_can( string $cap ): bool { return ! empty( $GLOBALS['shortcode_caps'][ $cap ] ); }
	function user_can( int $user_id, string $cap ): bool {
		return $user_id === (int) ( $GLOBALS['shortcode_uid'] ?? 0 ) && ! empty( $GLOBALS['shortcode_caps'][ $cap ] );
	}
	function groups_is_user_member( int $user_id, int $group_id ): bool {
		return ! empty( $GLOBALS['shortcode_group_member'] );
	}
	function __( string $value, string $domain = '' ): string { return $value; }
	function esc_html__( string $value, string $domain = '' ): string { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( string $value ): string { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_url( string $url ): string { return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ); }
	function esc_url_raw( string $url ): string { return $url; }
	function absint( mixed $value ): int { return abs( (int) $value ); }
	function sanitize_key( string $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
	function sanitize_title( string $value ): string { return preg_replace( '/[^a-z0-9-]/', '-', strtolower( $value ) ); }
	function shortcode_atts( array $defaults, mixed $atts, string $tag = '' ): array {
		$atts = is_array( $atts ) ? $atts : array();
		return array_merge( $defaults, array_intersect_key( $atts, $defaults ) );
	}
	function home_url( string $path = '' ): string { return 'https://example.test' . $path; }
	function wp_login_url( string $redirect_to = '' ): string { return 'https://example.test/wp-login.php?redirect_to=' . urlencode( $redirect_to ); }
	function wp_unslash( mixed $value ): mixed { return is_string( $value ) ? stripslashes( $value ) : $value; }

	define( 'ABSPATH', '/tmp/pandatask-shortcode-test/' );
	$checks = 0;
	function shortcode_check( bool $condition, string $label ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $label );
		}
		$GLOBALS['checks']++;
	}

	function shortcode_as( int $uid, array $caps, bool $group_member = false ): void {
		$GLOBALS['shortcode_uid']           = $uid;
		$GLOBALS['shortcode_caps']          = $caps;
		$GLOBALS['shortcode_group_member']  = $group_member;
	}

	require dirname( __DIR__ ) . '/src/Application/Security/BoardAccessPolicy.php';
	require dirname( __DIR__ ) . '/src/Integration/BuddyPress/BuddyPressSupport.php';
	require dirname( __DIR__ ) . '/src/Frontend/TaskBoardShortcode.php';

	use Pandatask\Frontend\TaskBoardShortcode;

	$shortcode = new TaskBoardShortcode();
	$GLOBALS['wp_version'] = '7.0';

	// WordPress floor: an older site refuses to mount.
	$GLOBALS['wp_version'] = '6.5';
	shortcode_as( 1, array( 'manage_options' => true, 'edit_posts' => true ) );
	$old = $shortcode->render_shortcode( array( 'board_name' => 'team' ) );
	shortcode_check( str_contains( $old, 'WordPress 6.6 or newer' ) && ! str_contains( $old, 'data-pandatask-board-root' ), 'Board refuses to mount below WordPress 6.6.' );
	$GLOBALS['wp_version'] = '7.0';

	// Signed out: sign-in prompt, no board root.
	shortcode_as( 0, array() );
	$signed_out = $shortcode->render_shortcode( array( 'board_name' => 'team' ) );
	shortcode_check( str_contains( $signed_out, 'Sign in to view this board.' ) && str_contains( $signed_out, 'wp-login.php' ), 'Signed-out visitor gets a sign-in prompt.' );
	shortcode_check( ! str_contains( $signed_out, 'data-pandatask-board-root' ), 'Signed-out visitor gets no board mount.' );

	// Subscriber on a standard board: plain notice, no mount.
	shortcode_as( 5, array() );
	$subscriber = $shortcode->render_shortcode( array( 'board_name' => 'team' ) );
	shortcode_check( str_contains( $subscriber, 'You do not have access to this board.' ) && ! str_contains( $subscriber, 'data-pandatask-board-root' ), 'Subscriber gets a plain no-access notice.' );

	// Editor on a standard board mounts.
	shortcode_as( 6, array( 'edit_posts' => true ) );
	$editor = $shortcode->render_shortcode( array( 'board_name' => 'team' ) );
	shortcode_check( str_contains( $editor, 'data-pandatask-board-root' ), 'Editor mounts the board.' );

	// Group board: member without edit_posts mounts, non-member does not.
	shortcode_as( 5, array(), true );
	$member = $shortcode->render_shortcode( array( 'board_name' => 'group_3' ) );
	shortcode_check( str_contains( $member, 'data-pandatask-board-root' ), 'Group member mounts the group board.' );
	shortcode_as( 5, array(), false );
	$non_member = $shortcode->render_shortcode( array( 'board_name' => 'group_3' ) );
	shortcode_check( str_contains( $non_member, 'You do not have access to this board.' ) && ! str_contains( $non_member, 'data-pandatask-board-root' ), 'Group non-member gets a plain notice.' );

	// Another person's personal board.
	shortcode_as( 6, array( 'edit_posts' => true ) );
	$other_personal = $shortcode->render_shortcode( array( 'board_name' => 'user_5' ) );
	shortcode_check( ! str_contains( $other_personal, 'data-pandatask-board-root' ), 'Personal board of another user does not mount.' );

	// Group work logs without BuddyPress (no buddypress() stub is defined):
	// editors see a notice, other visitors see nothing.
	shortcode_as( 6, array( 'edit_posts' => true ) );
	$editor_logs = $shortcode->render_group_work_logs_shortcode( array( 'group_id' => 3 ) );
	shortcode_check( str_contains( $editor_logs, 'BuddyPress groups' ) && ! str_contains( $editor_logs, 'data-pandatask-group-work-logs-root' ), 'Editor sees the BuddyPress notice for shared work logs.' );
	shortcode_as( 5, array() );
	shortcode_check( '' === $shortcode->render_group_work_logs_shortcode( array( 'group_id' => 3 ) ), 'Subscriber sees nothing for shared work logs without BuddyPress.' );
	shortcode_as( 0, array() );
	shortcode_check( '' === $shortcode->render_group_work_logs_shortcode( array( 'group_id' => 3 ) ), 'Signed-out visitor sees nothing for shared work logs without BuddyPress.' );

	echo 'task-board-shortcode: ' . $GLOBALS['checks'] . " checks passed\n";
}

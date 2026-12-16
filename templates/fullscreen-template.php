<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$pandatask_fullscreen_heading = \Pandatask\Bootstrap\FrontendRegistrar::fullscreenHeading(
	(string) ( $pandatask_fullscreen_board_name ?? '' ),
	$pandatask_fullscreen_access ?? false
);
$pandatask_fullscreen_allowed = true === ( $pandatask_fullscreen_access ?? false );
$pandatask_bar_heading        = $pandatask_fullscreen_heading;
$pandatask_error_message      = '';

if ( ! $pandatask_fullscreen_allowed ) {
	$pandatask_error_data              = $pandatask_fullscreen_access->get_error_data();
	$pandatask_error_status            = is_array( $pandatask_error_data ) ? (int) ( $pandatask_error_data['status'] ?? 0 ) : 0;
	$pandatask_is_authentication_error = 401 === $pandatask_error_status;
	$pandatask_is_missing_board        = 400 === $pandatask_error_status;
	if ( $pandatask_is_authentication_error ) {
		$pandatask_bar_heading   = __( 'Sign in required', 'pandatask' );
		$pandatask_error_message = __( 'Sign in to view this board.', 'pandatask' );
	} elseif ( $pandatask_is_missing_board ) {
		$pandatask_bar_heading   = __( 'No board specified', 'pandatask' );
		$pandatask_error_message = __( 'No board specified.', 'pandatask' );
	} else {
		$pandatask_bar_heading   = __( 'Access denied', 'pandatask' );
		$pandatask_error_message = __( 'You do not have access to this board.', 'pandatask' );
	}
}
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<link rel="profile" href="https://gmpg.org/xfn/11">
	<title><?php echo esc_html( sprintf( '%s · %s', $pandatask_fullscreen_heading, __( 'Focus mode', 'pandatask' ) ) ); ?></title>
	<?php wp_head(); ?>
</head>
<?php
$pandatask_body_attributes = class_exists( '\Pandatask\Bootstrap\AssetRegistrar' )
	? \Pandatask\Bootstrap\AssetRegistrar::mount_attributes( 'fullscreen-body' )
	: '';
?>
<body<?php echo $pandatask_body_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in AssetRegistrar::mount_attributes(). ?> <?php body_class( 'pandat69-fullscreen-body' ); ?>>
	<!-- Standalone installs keep this page (I-18). The board heading
		inside the board already names the board, so the bar only offers
		the way back; on a refusal the bar carries the refusal instead,
		never a refused board's name. With a host page the registrar
		redirects above. -->
	<header class="pandat69-fullscreen-bar">
		<?php if ( ! $pandatask_fullscreen_allowed ) : ?>
		<h1><?php echo esc_html( $pandatask_bar_heading ); ?></h1>
		<?php endif; ?>
		<?php // translators: %s is the site name the link goes back to. ?>
		<a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php echo esc_html( sprintf( __( 'Back to %s', 'pandatask' ), get_bloginfo( 'name' ) ) ); ?></a>
	</header>
	<?php
	if ( $pandatask_fullscreen_allowed ) {
		echo do_shortcode(
			sprintf(
				'[task_board board_name="%s"]',
				esc_attr( $pandatask_fullscreen_board_name )
			)
		);
	} else {
		echo '<main class="pandat69-permission-error">';
		echo '<p>' . esc_html( $pandatask_error_message ) . '</p>';
		echo '</main>';
	}
	?>
	<?php wp_footer(); ?>
</body>
</html>

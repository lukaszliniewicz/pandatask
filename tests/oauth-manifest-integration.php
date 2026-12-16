<?php
/** Manifest/permission parity in the disposable real-WordPress fixture. */

use Pandatask\Mcp\OAuthOperationManifest;

if ( ! defined( 'ABSPATH' ) || '1' !== getenv( 'PANDATASK_SYNTHETIC_NATIVE_MCP_TEST' )
	|| 'pandatask_test' !== DB_NAME || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Refusing OAuth manifest checks outside the disposable fixture.' );
}

$manifest = new OAuthOperationManifest();
$owner    = get_user_by( 'login', 'pandatask_test_owner' );
$other    = get_user_by( 'login', 'pandatask_test_other' );
if ( ! $owner instanceof WP_User || ! $other instanceof WP_User ) {
	throw new RuntimeException( 'Synthetic manifest principals are unavailable.' );
}

$prior_actor = get_current_user_id();
$checks      = 0;
try {
	wp_set_current_user( $owner->ID );
	if ( current_user_can( 'edit_posts' ) || current_user_can( 'manage_options' ) ) {
		throw new RuntimeException( 'Ordinary fixture principal unexpectedly has editorial/admin authority.' );
	}
	foreach ( array( '', '0', '!!!', '<>' ) as $selector ) {
		$scopes  = $manifest->required_scopes( 'user_search', array( 'board_name' => $selector ), 'core' );
		$request = new WP_REST_Request( 'GET', '/pandatask/v1/users' );
		$request->set_param( 'board_name', $selector );
		$response = rest_do_request( $request );
		if ( ! in_array( 'pandatask.admin', $scopes, true ) || 403 !== $response->get_status() ) {
			throw new RuntimeException( 'Directory scope did not preserve the canonical admin branch.' );
		}
		++$checks;
	}
	foreach ( array( $owner->ID => 200, $other->ID => 403 ) as $board_owner => $expected_status ) {
		$board   = 'user_' . $board_owner;
		$scopes  = $manifest->required_scopes( 'user_search', array( 'board_name' => $board ), 'core' );
		$request = new WP_REST_Request( 'GET', '/pandatask/v1/users' );
		$request->set_param( 'board_name', $board );
		$response = rest_do_request( $request );
		if ( in_array( 'pandatask.admin', $scopes, true ) || $expected_status !== $response->get_status() ) {
			throw new RuntimeException( 'Board directory did not retain current owner/object authority.' );
		}
		++$checks;
	}
} finally {
	wp_set_current_user( $prior_actor );
}
echo 'OAuth manifest real WordPress parity: ' . $checks . " checks passed.\n";

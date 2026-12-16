<?php
/**
 * App-owned OAuth manifest checks; no WordPress bootstrap or external services.
 *
 * @package Pandatask
 */

declare(strict_types=1);

use Pandatask\Mcp\Catalog;
use Pandatask\Mcp\OAuthOperationManifest;

require dirname( __DIR__ ) . '/vendor/autoload.php';

/** Default WordPress key semantics, verified again in the native integration lane. */
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
}

$checks = 0;
function oauth_manifest_assert( bool $condition, string $label ): void {
	global $checks;
	++$checks;
	if ( ! $condition ) {
		throw new RuntimeException( 'FAIL: ' . $label );
	}
}

function oauth_manifest_rejects( callable $operation, string $label ): void {
	try {
		$operation();
	} catch ( InvalidArgumentException $error ) {
		oauth_manifest_assert( true, $label );
		return;
	}
	throw new RuntimeException( 'FAIL: ' . $label );
}

$manifest = new OAuthOperationManifest();
$catalog  = new Catalog();
$scopes   = $manifest->scopes();
oauth_manifest_assert( $manifest->initial_scopes() === array( 'pandatask.read', 'pandatask.write' ), 'Initial consent requests read and ordinary write only.' );
oauth_manifest_assert( $scopes && ! array_diff( $manifest->initial_scopes(), $scopes ) && ! in_array( 'pandatask.admin', $manifest->initial_scopes(), true ), 'Initial consent is a subset of the vocabulary excluding administration.' );
foreach ( array( 'pandatask.files.read', 'pandatask.files.write', 'pandatask.notes.read', 'pandatask.notes.write', 'pandatask.sharing.write', 'pandatask.task_notes.read', 'pandatask.task_notes.write' ) as $step_up_scope ) {
	oauth_manifest_assert( ! in_array( $step_up_scope, $manifest->initial_scopes(), true ), 'Step-up scope ' . $step_up_scope . ' is not requested initially.' );
}
$counts   = array( 'core' => 36, 'full' => 106, 'admin' => 110 );
foreach ( $counts as $profile => $expected ) {
	$tools = $catalog->tools( $profile );
	oauth_manifest_assert( count( $tools ) === $expected, 'Unchanged profile count.' );
	foreach ( $tools as $tool ) {
		$name       = $tool['name'];
		$definition = $manifest->definition( $name );
		$input      = 'batch_execute' === $name ? array( 'actions' => array( array( 'action' => 'create_task' ) ) ) : array();
		$required   = $manifest->required_scopes( $name, $input, $profile );
		oauth_manifest_assert( in_array( $profile, $definition['profiles'], true ), 'Every tool profile is explicit.' );
		oauth_manifest_assert( ! array_diff( $definition['base_scopes'], $required ), 'Base scopes cannot be omitted.' );
		oauth_manifest_assert( count( $required ) === count( array_unique( $required ) ), 'Scope set has no duplicates.' );
		if ( ! in_array( $name, array( 'board_list', 'batch_execute', 'user_search', 'work_area_create', 'work_area_update' ), true ) ) {
			oauth_manifest_assert( ! in_array( 'pandatask.admin', $required, true ), 'Domain/group actions do not need installation admin scope.' );
		}
	}
}

foreach ( array( '', '0', '<>', '!!!' ) as $board ) {
	oauth_manifest_assert(
		in_array( 'pandatask.admin', $manifest->required_scopes( 'user_search', array( 'board_name' => $board ), 'full' ), true ),
		'Empty, false or stripped board follows the actual directory admin branch.'
	);
}
oauth_manifest_assert(
	! in_array( 'pandatask.admin', $manifest->required_scopes( 'user_search', array( 'board_name' => 'group_10' ), 'full' ), true ),
	'Board-scoped user search permits a domain-only grant.'
);
oauth_manifest_assert(
	! in_array( 'pandatask.files.read', $manifest->required_scopes( 'note_asset_get', array(), 'full' ), true ),
	'Asset metadata does not imply byte access.'
);
oauth_manifest_assert(
	in_array( 'pandatask.files.read', $manifest->required_scopes( 'note_asset_get', array( 'include_content' => true ), 'full' ), true ),
	'Base64 byte access requires file-read scope.'
);
oauth_manifest_assert(
	! in_array( 'pandatask.files.read', $manifest->required_scopes( 'note_export', array(), 'full' ), true ),
	'Text export does not export asset bytes.'
);
oauth_manifest_assert(
	! in_array( 'pandatask.sharing.write', $manifest->required_scopes( 'note_capture', array( 'scope' => 'private' ), 'core' ), true ),
	'Private capture does not publish.'
);
oauth_manifest_assert(
	in_array( 'pandatask.sharing.write', $manifest->required_scopes( 'note_capture', array( 'scope' => 'board' ), 'core' ), true ),
	'Board note capture requires explicit audience delegation.'
);
oauth_manifest_assert(
	in_array( 'pandatask.files.read', $manifest->required_scopes( 'note_publish', array(), 'full' ), true ),
	'Publication default includes existing asset bytes.'
);
oauth_manifest_assert(
	! in_array( 'pandatask.files.read', $manifest->required_scopes( 'note_publish', array( 'include_assets' => false ), 'full' ), true ),
	'Explicit text-only publication omits file-read scope.'
);
foreach ( array( 'task_time_resolve' => 'core', 'project_plan' => 'full' ) as $tool => $tool_profile ) {
	oauth_manifest_assert( in_array( 'pandatask.write', $manifest->required_scopes( $tool, array(), $tool_profile ), true ), 'Compound/misleading read callback still requires write delegation.' );
}
oauth_manifest_assert(
	in_array( 'pandatask.sharing.write', $manifest->required_scopes( 'task_private_note_update', array(), 'core' ), true ),
	'Private note compound writer includes both audience flags.'
);
oauth_manifest_assert(
	in_array( 'pandatask.task_notes.read', $manifest->required_scopes( 'task_private_note_get', array(), 'core' ), true ),
	'Generic read does not grant private-note text.'
);
$bulk = array( 'updates' => array( array( 'task_id' => 3, 'changes' => array( 'assigned_persons' => array() ) ) ) );
oauth_manifest_assert(
	in_array( 'pandatask.sharing.write', $manifest->required_scopes( 'task_bulk_update', $bulk, 'full' ), true ),
	'Nested empty assignment set is still an audience change.'
);
oauth_manifest_assert(
	! in_array( 'pandatask.sharing.write', $manifest->required_scopes( 'task_update', array( 'name' => 'Synthetic task' ), 'core' ), true ),
	'Ordinary task edit does not manufacture audience changes.'
);
foreach ( array( 'project_create', 'project_update' ) as $tool ) {
	oauth_manifest_assert(
		! in_array( 'pandatask.sharing.write', $manifest->required_scopes( $tool, array( 'name' => 'Synthetic project' ), 'full' ), true ),
		'Project text fields alone do not change assignments.'
	);
	foreach ( array( 'assigned_persons', 'supervisor_persons' ) as $field ) {
		foreach ( array( array(), array( 12 ) ) as $people ) {
			oauth_manifest_assert(
				in_array( 'pandatask.sharing.write', $manifest->required_scopes( $tool, array( $field => $people ), 'full' ), true ),
				'Project assignment replacement or removal requires sharing delegation.'
			);
		}
	}
}
foreach ( array( array(), array( 'assigned_persons' => array(), 'supervisor_persons' => array() ) ) as $input ) {
	oauth_manifest_assert(
		in_array( 'pandatask.sharing.write', $manifest->required_scopes( 'task_follow_up_create', $input, 'full' ), true ),
		'Follow-up creation can copy source participants and always requires sharing delegation.'
	);
}
oauth_manifest_rejects( fn () => $manifest->required_scopes( 'missing', array(), 'core' ), 'Unknown operations fail.' );
oauth_manifest_rejects( fn () => $manifest->required_scopes( 'board_list', array(), 'core' ), 'Profile restrictions remain.' );
oauth_manifest_rejects( fn () => $manifest->required_scopes( 'note_capture', array( 'scope' => 'public' ), 'core' ), 'Unknown audience fails.' );
oauth_manifest_rejects( fn () => $manifest->required_scopes( 'note_asset_get', array( 'include_content' => 'false' ), 'full' ), 'Unnormalized boolean fails.' );
oauth_manifest_rejects( fn () => $manifest->required_scopes( 'user_search', array( 'board_name' => array() ), 'full' ), 'Unnormalized directory selector fails.' );
oauth_manifest_rejects( fn () => $manifest->required_scopes( 'batch_execute', array( 'actions' => array( array( 'action' => 'get_note' ) ) ), 'admin' ), 'Unknown nested action cannot inherit admin scope.' );
oauth_manifest_rejects( fn () => $manifest->required_scopes( 'batch_execute', array( 'actions' => array() ), 'admin' ), 'Empty batch fails.' );

echo 'Native MCP OAuth manifest: ' . $checks . " checks passed.\n";

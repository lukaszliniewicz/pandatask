<?php
/**
 * Note summary SQL acceptance for a disposable WordPress fixture.
 *
 * Run through WP-CLI eval-file after the native MCP fixture is initialized.
 * Inserts are rolled back; no request to a deployed service is made.
 */

use Pandatask\Application\Note\NoteReader;
use Pandatask\Application\Note\NoteTitleCleanup;
use Pandatask\Application\Security\BoardAccessPolicy;
use Pandatask\Application\Security\TaskAccessPolicy;
use Pandatask\Domain\Note\NoteSourceGroup;
use Pandatask\Infrastructure\Persistence\DatabaseContext;

global $wpdb;
if ('1' !== getenv('PANDATASK_SYNTHETIC_NATIVE_MCP_TEST') || 'local' !== wp_get_environment_type() || 'pandatask_test' !== DB_NAME) {
 throw new RuntimeException('Refusing query tests outside the disposable fixture.');
}
$checks = 0;
$check = static function ( bool $condition, string $message ) use ( &$checks ): void {
	++$checks;
	if ( ! $condition ) { throw new RuntimeException( $message ); }
};
$owner = get_user_by( 'login', 'pandatask_test_owner' );
$other = get_user_by( 'login', 'pandatask_test_other' );
$assignee = get_user_by( 'login', 'pandatask_test_assignee' );
$admin = get_user_by( 'login', 'pandatask_test_admin' );
$check( $owner instanceof WP_User && $other instanceof WP_User && $assignee instanceof WP_User && $admin instanceof WP_User, 'Disposable native MCP test users are required.' );
$actor = (int) $owner->ID;
$other_id = (int) $other->ID;
$assignee_id = (int) $assignee->ID;
$prefix = DatabaseContext::getDbPrefix();
$marker = 'notes-query-' . wp_generate_uuid4();
$group_id = 900003;
$GLOBALS['pandatask_notes_query_members'] = array();
$synthetic_groups = ! function_exists( 'groups_is_user_member' );
if ( $synthetic_groups ) {
	function groups_is_user_member( $user_id, $group_id ) {
		return ! empty( $GLOBALS['pandatask_notes_query_members'][ (int) $group_id ][ (int) $user_id ] );
	}
}
$custom_cap = static function ( array $caps, array $requested, array $args, WP_User $user ) use ( $actor ): array {
	if ( $actor === (int) $user->ID ) { $caps['edit_posts'] = true; }
	return $caps;
};
add_filter( 'user_has_cap', $custom_cap, 10, 4 );
$insert = static function ( string $table, array $fields ) use ( $wpdb, $check ): int {
	$check( false !== $wpdb->insert( $table, $fields ), 'Synthetic insert failed: ' . $table );
	return (int) $wpdb->insert_id;
};
$make_note = static function ( string $label, array $override = array() ) use ( $insert, $prefix, $actor, $marker ): int {
	return $insert( $prefix . 'notes', array_replace( array(
		'scope' => 'private', 'board_name' => 'user_' . $actor, 'owner_user_id' => $actor,
		'created_by' => $actor, 'updated_by' => $actor, 'title' => $marker . '-' . $label,
		'content' => str_repeat( 'PRIVATE_FULL_BODY_', 100 ), 'content_text' => 'Body excerpt',
		'instructions' => str_repeat( 'PRIVATE_INSTRUCTIONS_', 100 ), 'format_version' => 1,
		'category_id' => null, 'capture_id' => wp_generate_uuid4(), 'capture_hash' => str_repeat( 'a', 64 ),
		'version' => 1, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00', 'trashed_at' => null,
	), $override ) );
};
$make_task = static function ( string $label, array $override = array() ) use ( $insert, $prefix, $other_id, $marker ): int {
	return $insert( $prefix . 'tasks', array_replace( array( 'name' => $marker . '-' . $label, 'board_name' => 'user_' . $other_id, 'creator_id' => $other_id ), $override ) );
};
$reference = static function ( int $note, string $type, int $target, string $relation = 'related' ) use ( $insert, $prefix, $actor ): void {
	$insert( $prefix . 'note_references', array( 'note_id' => $note, 'target_type' => $type, 'target_id' => $target, 'relation_type' => $relation, 'created_by' => $actor, 'created_at' => '2026-01-01 00:00:00' ) );
};
$reader = new NoteReader();
$list = static function ( array $filters = array(), ?int $user = null ) use ( $reader, $actor, $marker, $check ): array {
	$result = $reader->list_notes( array_replace( array( 'search' => $marker, 'per_page' => 100 ), $filters ), $user ?? $actor );
	$check( is_array( $result ), 'List must succeed.' );
	return $result;
};
$check( false !== $wpdb->query( 'START TRANSACTION' ), 'Start isolated fixture transaction.' );
try {
	$tasks = array();
	$tasks['hidden'] = $make_task( 'hidden' );
	$tasks['creator'] = $make_task( 'creator', array( 'creator_id' => $actor ) );
	$tasks['assignee'] = $make_task( 'assignee' );
	$tasks['supervisor'] = $make_task( 'supervisor' );
	$tasks['board'] = $make_task( 'board', array( 'board_name' => 'query_custom_task_only' ) );
	$tasks['group'] = $make_task( 'group', array( 'board_name' => 'group_' . $group_id ) );
	$tasks['triager'] = $make_task( 'triager', array( 'inbox_state' => 'new' ) );
	$tasks['contributor'] = $make_task( 'contributor', array( 'board_name' => 'user_' . $assignee_id, 'inbox_state' => 'new' ) );
	$tasks['missing-owner'] = $make_task( 'missing-owner', array( 'board_name' => 'user_900000099', 'inbox_state' => 'new' ) );
	$tasks['empty-inbox'] = $make_task( 'empty-inbox', array( 'inbox_state' => '' ) );
	$tasks['archived-completed'] = $make_task( 'archived-completed', array( 'archived' => 1, 'status' => 'completed' ) );
	foreach ( array( 'assignee' => 'assignee', 'supervisor' => 'supervisor', 'archived-completed' => 'assignee' ) as $label => $role ) {
		$insert( $prefix . 'assignments', array( 'task_id' => $tasks[ $label ], 'user_id' => $actor, 'role' => $role ) );
	}
	foreach ( array( $other_id => 'triager', $assignee_id => 'contributor', 900000099 => 'triager' ) as $inbox_owner => $role ) {
		$check( false !== $wpdb->delete( $prefix . 'inbox_delegates', array( 'owner_user_id' => $inbox_owner, 'user_id' => $actor ) ), 'Reset synthetic delegate inside rollback transaction.' );
		$insert( $prefix . 'inbox_delegates', array( 'owner_user_id' => $inbox_owner, 'user_id' => $actor, 'role' => $role, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00' ) );
	}
	$task_notes = array();
	$oracle = new TaskAccessPolicy();
	foreach ( $tasks as $label => $task_id ) {
		$note_id = $make_note( 'task-' . $label );
		$task_notes[ $label ] = $note_id;
		$reference( $note_id, 'task', $task_id );
		$visible = true === $oracle->canReadTask( $task_id, $actor );
		$filtered = $list( array( 'target_type' => 'task', 'target_id' => $task_id ) );
		$check( $filtered['total'] === ( $visible ? 1 : 0 ), 'Task target SQL disagrees with TaskAccessPolicy: ' . $label );
	}
	$check( 1 === $list( array( 'target_type' => 'task', 'target_id' => $tasks['triager'] ) )['total'], 'Inbox triager can filter linked notes.' );
	$check( 0 === $list( array( 'target_type' => 'task', 'target_id' => $tasks['contributor'] ) )['total'], 'Inbox contributor cannot read target.' );
	$check( 1 === $list( array( 'target_type' => 'task', 'target_id' => $tasks['archived-completed'] ) )['total'], 'Archived completed tasks still make related notes filed.' );
	$visible_task_ids = array();
	foreach ( $tasks as $label => $id ) { if ( true === $oracle->canReadTask( $id, $actor ) ) { $visible_task_ids[] = $task_notes[ $label ]; } }
	$unfiled = array_column( $list( array( 'unfiled' => true ) )['notes'], 'id' );
	foreach ( $task_notes as $label => $id ) {
		$check( in_array( $id, $unfiled, true ) === ! in_array( $id, $visible_task_ids, true ), 'Unfiled task visibility mismatch: ' . $label );
	}
	$project_custom = $insert( $prefix . 'projects', array( 'name' => $marker, 'board_name' => 'query_custom_project_only' ) );
	$project_hidden = $insert( $prefix . 'projects', array( 'name' => $marker, 'board_name' => 'user_' . $other_id ) );
	$project_note = $make_note( 'project-only-board' );
	$hidden_note = $make_note( 'hidden-project' );
	$reference( $project_note, 'project', $project_custom );
	$reference( $hidden_note, 'project', $project_hidden );
	$check( 1 === $list( array( 'target_type' => 'project', 'target_id' => $project_custom ) )['total'], 'Project-only custom board is inventoried.' );
	$check( 0 === $list( array( 'target_type' => 'project', 'target_id' => $project_hidden ) )['total'], 'Hidden project filter has no count leak.' );
	$unfiled = array_column( $list( array( 'unfiled' => true ) )['notes'], 'id' );
	$check( ! in_array( $project_note, $unfiled, true ) && in_array( $hidden_note, $unfiled, true ), 'Hidden project reference does not affect unfiled.' );

	$private_other = $make_note( 'other-private', array( 'owner_user_id' => $other_id ) );
	$note_edge = $make_note( 'note-edge' );
	$reference( $note_edge, 'note', $private_other, 'published_from' );
	$check( 0 === $list( array( 'target_type' => 'note', 'target_id' => $private_other ) )['total'], 'Hidden note target has no count leak.' );
	$check( ! in_array( $private_other, array_column( $list( array(), (int) $admin->ID )['notes'], 'id' ), true ), 'Admin cannot list someone else private notes.' );
	$board_note = $make_note( 'board-only', array( 'scope' => 'board', 'owner_user_id' => null, 'board_name' => 'query_notes_only' ) );
	$personal_board_note = $make_note( 'invalid-personal-audience', array( 'scope' => 'board', 'owner_user_id' => null ) );
	$check( in_array( $board_note, array_column( $list( array( 'scope' => 'board' ) )['notes'], 'id' ), true ), 'Notes-only custom board is inventoried.' );
	$check( ! in_array( $personal_board_note, array_column( $list( array(), (int) $admin->ID )['notes'], 'id' ), true ), 'Admin cannot list a board-scope note on a personal board.' );

	if ( $synthetic_groups ) {
		$group_note = $make_note( 'group-board', array( 'scope' => 'board', 'owner_user_id' => null, 'board_name' => 'group_' . $group_id ) );
		$GLOBALS['pandatask_notes_query_members'][ $group_id ][ $actor ] = true;
		$check( 1 === $list( array( 'target_type' => 'task', 'target_id' => $tasks['group'] ) )['total'], 'Fresh group membership grants target access.' );
		$check( in_array( $group_note, array_column( $list()['notes'], 'id' ), true ), 'Fresh group membership grants board note access.' );
		unset( $GLOBALS['pandatask_notes_query_members'][ $group_id ][ $actor ] );
		$check( 0 === $list( array( 'target_type' => 'task', 'target_id' => $tasks['group'] ) )['total'], 'Revoked group membership removes target access.' );
		$check( ! in_array( $group_note, array_column( $list()['notes'], 'id' ), true ), 'Revoked group membership removes board note access.' );
	}

	$source_note = $make_note( 'source-only', array( 'content' => '', 'content_text' => '' ) );
	foreach ( array( '', str_repeat( 'ż', 300 ), 'later source' ) as $position => $excerpt ) {
		$insert( $prefix . 'note_sources', array( 'note_id' => $source_note, 'kind' => 'manual', 'namespace' => 'fixture', 'url' => '', 'external_id' => '', 'title' => '', 'excerpt' => $excerpt, 'source_version' => '', 'locator_json' => '{}', 'captured_at' => '2026-01-01 00:00:00', 'position' => $position ) );
	}
	$source_page = $list( array( 'search' => $marker . '-source-only' ) );
	$check( str_repeat( 'ż', 240 ) === $source_page['notes'][0]['excerpt'], 'Source-only excerpt selects first nonempty passage and clips Unicode in SQL.' );
	$display_text_note = $make_note( 'display-text', array( 'title' => '', 'content_text' => 'Label ' . $marker . ' body' ) );
	$display_text_page = $list( array( 'search' => 'Label ' . $marker ) );
	$check( 1 === $display_text_page['total'] && '' === $display_text_page['notes'][0]['title'] && 'Label ' . $marker . ' body' === $display_text_page['notes'][0]['display_title'], 'Empty title summary derives display_title from text inside the list query.' );
	$display_source_note = $make_note( 'display-source', array( 'title' => '', 'content' => '', 'content_text' => '' ) );
	$insert( $prefix . 'note_sources', array( 'note_id' => $display_source_note, 'kind' => 'manual', 'namespace' => 'fixture', 'url' => '', 'external_id' => '', 'title' => 'Source ' . $marker, 'excerpt' => '', 'source_version' => '', 'locator_json' => '{}', 'captured_at' => '2026-01-01 00:00:00', 'position' => 0 ) );
	$display_source_page = $list( array( 'search' => 'Source ' . $marker ) );
	$check( 1 === $display_source_page['total'] && 'Source ' . $marker === $display_source_page['notes'][0]['display_title'], 'Empty title and body summary derives display_title from the first source title.' );
	$display_asset_note = $make_note( 'display-asset', array( 'title' => '', 'content' => '', 'content_text' => '' ) );
	$display_asset_id = $insert( $prefix . 'note_assets', array( 'note_id' => $display_asset_note, 'capture_id' => wp_generate_uuid4(), 'capture_hash' => str_repeat( 'c', 64 ), 'storage_key' => 'synthetic/display.png', 'kind' => 'screenshot', 'filename' => 'display.png', 'alt' => '', 'mime_type' => 'image/png', 'bytes' => 1, 'created_by' => $actor, 'created_at' => '2026-01-01 00:00:00' ) );
	$insert( $prefix . 'note_asset_links', array( 'note_id' => $display_asset_note, 'asset_id' => $display_asset_id, 'position' => 0 ) );
	$all_private = $list( array( 'search' => '' ) );
	$display_rows = array_column( $all_private['notes'], null, 'id' );
	$expected_asset_label = 'Screenshot, ' . wp_date( (string) get_option( 'date_format' ), strtotime( '2026-01-01 00:00:00 UTC' ) );
	$check( isset( $display_rows[ $display_asset_note ] ) && $expected_asset_label === $display_rows[ $display_asset_note ]['display_title'], 'Empty note summary derives display_title from its first asset.' );
	$asset = static function ( int $note, string $kind, ?int $position, string $alt = '', ?string $override = null ) use ( $insert, $prefix, $actor ): int {
		$id = $insert( $prefix . 'note_assets', array( 'note_id' => $note, 'capture_id' => wp_generate_uuid4(), 'capture_hash' => str_repeat( 'b', 64 ), 'storage_key' => wp_generate_uuid4(), 'kind' => $kind, 'filename' => $kind, 'alt' => $alt, 'mime_type' => 'audio' === $kind ? 'audio/wav' : 'image/png', 'bytes' => 1234, 'created_by' => $actor, 'created_at' => '2026-01-01 00:00:00' ) );
		if ( null !== $position ) { $insert( $prefix . 'note_asset_links', array( 'note_id' => $note, 'asset_id' => $id, 'position' => $position, 'alt_override' => $override ) ); }
		return $id;
	};
	$image_note = $make_note( 'with-images' );
	$asset( $image_note, 'image', null, 'Detached' );
	$asset( $image_note, 'image', 2, 'Later' );
	$asset( $image_note, 'audio', 0 );
	$first_image = $asset( $image_note, 'screenshot', 1, 'Original', 'Edited' );
	$image_row = $list( array( 'search' => $marker . '-with-images' ) )['notes'][0];
	$check( 2 === $image_row['image_count'] && array( $first_image, 'screenshot', 'Edited', 1234 ) === array( $image_row['image']['id'], $image_row['image']['kind'], $image_row['image']['alt'], $image_row['image']['bytes'] ), 'A summary names the first current image, with its edited text, and counts neither audio nor detached images.' );
	$check( str_contains( $image_row['image']['download_url'], '/notes/' . $image_note . '/assets/' . $first_image . '/content' ), 'The summary image is served by the protected route.' );
	$check( null === $source_page['notes'][0]['image'] && 0 === $source_page['notes'][0]['image_count'], 'A note without images says so.' );
	$make_note( 'literal-100%_\\-needle' );
	$make_note( 'literal-100AB-needle' );
	$check( 1 === $list( array( 'search' => '100%_\\-needle' ) )['total'], 'LIKE metacharacters remain literal.' );
	$foreign_text = str_repeat( 'Zażółć gęślą jaźń 🐈 ', 20 ) . $marker;
	$foreign_note = $make_note( 'foreign', array( 'title' => mb_substr( $foreign_text, 0, 255 ), 'content_text' => $foreign_text ) );
	foreach ( array( 'gęślą', '🐈 zażółć' ) as $term ) {
		$found = $reader->list_notes( array( 'search' => $term, 'per_page' => 100 ), $actor );
		$check( is_array( $found ) && in_array( $foreign_note, array_column( $found['notes'], 'id' ), true ), 'Notes are found by text beyond ASCII: ' . $term );
	}
	$cleaned = ( new NoteTitleCleanup() )->run( false, $foreign_note - 1, 1 );
	$check( is_array( $cleaned ) && 1 === $cleaned['cleared'], 'The clean-up clears an automatic title beyond ASCII: ' . ( is_array( $cleaned ) ? (string) wp_json_encode( $cleaned ) : $wpdb->last_error ) );
	// get_var() turns an empty string into null, so count the row instead.
	$check( '1' === $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$prefix}notes WHERE id = %d AND title = '' AND version = 1", $foreign_note ) ), 'The cleared title is stored empty, and nothing else marks the note as edited.' );
	foreach ( array( 'notes' => 'content_text', 'note_assets' => 'alt', 'note_actions' => 'capture_hash', 'capture_ingest' => 'manifest_json' ) as $table => $column ) {
		$count = static function ( string $value ) use ( $wpdb, $prefix, $table, $column ): string {
			$wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$prefix}{$table} WHERE {$column} = %s", $value ) );
			return $wpdb->last_error;
		};
		$check( '' === $count( 'żółw' ), 'Text beyond ASCII can be queried in ' . $table );
		$check( '' !== $count( "\xc5" ), 'Invalid text is still refused in ' . $table );
	}
	$grouped = static function ( string $label, string $url, string $excerpt, string $created, string $text = '' ) use ( $make_note, $insert, $prefix, $marker ): int {
		$sources = array( array( 'kind' => 'web', 'namespace' => 'web', 'url' => $url, 'external_id' => '', 'title' => 'Article ' . $marker, 'excerpt' => $excerpt, 'source_version' => '', 'locator_json' => '{}', 'captured_at' => '2026-01-01 00:00:00' ) );
		$note = $make_note( $label, array( 'title' => '', 'content_text' => $text, 'created_at' => $created, 'updated_at' => $created ) + ( '' === $url ? array() : NoteSourceGroup::from_sources( $sources ) ) );
		if ( '' !== $url ) { $insert( $prefix . 'note_sources', array( 'note_id' => $note, 'position' => 0 ) + $sources[0] ); }
		return $note;
	};
	$article = 'https://www.example.test/' . $marker;
	$first   = $grouped( 'g1', $article, 'First passage', '2026-03-01 10:00:00', 'groups ' . $marker . ' first remark' );
	$second  = $grouped( 'g2', $article . '/?utm_source=mail#part-2', 'Second passage', '2026-03-01 11:00:00', 'groups ' . $marker . ' “Second passage” kept' );
	$whole   = $grouped( 'g3', $article . '#top', '', '2026-03-01 12:00:00', 'groups ' . $marker . ' on the whole text' );
	$single  = $grouped( 'g4', '', '', '2026-03-01 11:30:00', 'groups ' . $marker . ' on its own' );
	$groups  = static function ( array $filters = array() ) use ( $reader, $actor, $marker, $check ): array {
		$result = $reader->list_groups( $filters + array( 'search' => 'groups ' . $marker ), $actor );
		$check( is_array( $result ), 'Grouped list failed.' );
		return $result;
	};
	$page = $groups();
	$check( 2 === $page['total'] && array( 3, 1 ) === array_column( $page['groups'], 'count' ), 'Notes from one page form one entry, whatever tracking or anchor the address carries.' );
	$check( $whole === $page['groups'][0]['latest']['id'] && 'Article ' . $marker === $page['groups'][0]['source']['title'] && $single === $page['groups'][1]['latest']['id'] && null === $page['groups'][1]['source'], 'A group shows its latest note and its text; a note without a source stands alone.' );
	$check( array( $whole ) === array_map( static fn( array $group ): int => $group['latest']['id'], $groups( array( 'per_page' => 1 ) )['groups'] ) && array( $single ) === array_map( static fn( array $group ): int => $group['latest']['id'], $groups( array( 'per_page' => 1, 'page' => 2 ) )['groups'] ), 'Pages count entries.' );
	$check( array( 3, 1 ) === array_column( $groups( array( 'sort' => 'oldest' ) )['groups'], 'count' ), 'Oldest first goes by the first note of a group.' );
	$key  = $page['groups'][0]['source']['key'];
	$rows = $list( array( 'source_key' => $key, 'sort' => 'reading' ) )['notes'];
	$check( array( $whole, $first, $second ) === array_column( $rows, 'id' ), 'Reading order starts with the note on the whole text.' );
	$check( array( '', 'First passage', '' ) === array_column( $rows, 'quote' ), 'A passage is shown beside a remark, once.' );
	$check( array( $second, $first ) === array_slice( array_column( $list( array( 'source_key' => $key, 'sort' => 'newest' ) )['notes'], 'id' ), 1 ), 'Newest first goes by creation.' );
	$check( is_wp_error( $reader->list_groups( array( 'sort' => 'title' ), $actor ) ) && is_wp_error( $reader->list_notes( array( 'source_key' => 'x' ), $actor ) ), 'Unknown order and malformed group are refused.' );
	$check( 0 === $reader->list_groups( array( 'search' => 'groups ' . $marker ), $other_id )['total'], 'Someone else sees neither the notes nor their number.' );
	$trash = $make_note( 'trash-category', array( 'trashed_at' => '2026-01-02 00:00:00', 'category_id' => 87654321 ) );
	$check( 0 === $list( array( 'category_id' => 87654321 ) )['total'] && 1 === $list( array( 'category_id' => 87654321, 'state' => 'trash' ) )['total'], 'Category and state filters remain exact.' );
	$check( 0 === $list( array( 'category_id' => 87654321, 'state' => 'all', 'unfiled' => true ) )['total'], 'Categorized notes are not unfiled.' );

	for ( $i = 0; $i < 1000; ++$i ) { $make_note( 'budget-' . $i ); }
	$sql_reads = array();
	$capture_query = static function ( string $sql ) use ( &$sql_reads, $prefix ): string {
		if ( preg_match( '/^SELECT/i', $sql ) && str_contains( $sql, $prefix ) ) { $sql_reads[] = $sql; }
		return $sql;
	};
	add_filter( 'query', $capture_query );
	try { $budget = $list( array( 'search' => $marker . '-budget-', 'per_page' => 1 ) ); }
	finally { remove_filter( 'query', $capture_query ); }
	$check( 1000 === $budget['total'] && 1 === count( $budget['notes'] ), '1000-row count is accurate and page stays bounded.' );
	$check( count( $sql_reads ) <= 6, '1000-row list exceeded six repository queries: ' . count( $sql_reads ) );
	foreach ( $sql_reads as $sql ) {
		$check( ! preg_match( '/SELECT\s+(?:n\.)?\*/i', $sql ) && ! str_contains( $sql, 'instructions' ) && ! str_contains( $sql, 'n.content,' ), 'List hydrated full content/instructions.' );
	}
	$check( ! array_key_exists( 'content', $budget['notes'][0] ) && ! array_key_exists( 'instructions', $budget['notes'][0] ), 'Public list stays a summary projection.' );
	echo 'notes-query-integration: ' . $checks . ' checks passed; 1000-note list used ' . count( $sql_reads ) . " repository queries\n";
} finally {
	$wpdb->query( 'ROLLBACK' );
	remove_filter( 'user_has_cap', $custom_cap, 10 );
	unset( $GLOBALS['pandatask_notes_query_members'] );
}

<?php
/**
 * Focused note-tool route and payload contracts using synthetic REST responses.
 *
 * @package Pandatask
 */

declare(strict_types=1);

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = null ) { unset( $domain ); return $text; }
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

use Pandatask\Mcp\Catalog;
use Pandatask\Mcp\Config;
use Pandatask\Mcp\DirectTools;
use Pandatask\Mcp\NoteTools;
use Pandatask\Mcp\RestClient;
use Pandatask\Mcp\ToolExecutor;
use Pandatask\Mcp\ToolInput;
use Pandatask\Mcp\ToolResult;
use Pandatask\Mcp\WorkflowTools;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\ClientGateway;

$make_client = static function ( bool $default_dry_run = false ) {
	return new class( $default_dry_run ) extends RestClient {
		/** Recorded read and live mutation REST requests.
		 *
		 * @var array<int,array<string,mixed>>
		 */
		public array $requests = array();

		/** Recorded mutation options, including requested/global dry-run state.
		 *
		 * @var array<int,array<string,mixed>>
		 */
		public array $mutations = array();

		/** Synthetic REST response returned by the mock.
		 *
		 * @var array<string,mixed>
		 */
		public array $response = array( 'synthetic' => true );

		/**
		 * Initializes only the REST configuration; no WordPress runtime is needed.
		 *
		 * @param bool $default_dry_run Whether global dry-run is configured.
		 */
		public function __construct( bool $default_dry_run = false ) {
			$this->config = new Config(
				array(
					'siteUrl'       => 'https://notes.example.test',
					'apiBaseUrl'    => 'https://notes.example.test/wp-json/pandatask/v1',
					'defaultDryRun' => $default_dry_run,
					'toolProfile'   => 'core',
				)
			);
		}

		/** Records an internal REST request and returns the synthetic response.
		 *
		 * @param array<string,mixed> $options Internal REST request options.
		 * @return mixed Synthetic REST response.
		 */
		public function request( array $options ): mixed {
			$this->requests[] = $options;
			return $this->response;
		}

		/** Records mutation dispatch before using the shared preview behavior.
		 *
		 * @param array<string,mixed> $options Internal REST request options.
		 * @param bool                $requested_dry_run Whether the call requested dry-run.
		 * @return mixed Preview or synthetic REST response.
		 */
		public function mutate( array $options, bool $requested_dry_run = false ): mixed {
			$this->mutations[] = array(
				'options'           => $options,
				'requested_dry_run' => $requested_dry_run,
				'effective_dry_run' => $this->isDryRun( $requested_dry_run ),
			);
			return parent::mutate( $options, $requested_dry_run );
		}

		/** Clears recorded calls between independent tool cases. */
		public function clear_calls(): void {
			$this->requests  = array();
			$this->mutations = array();
		}
	};
};

$failures          = array();
$assert_same       = static function ( mixed $expected, mixed $actual, string $message ) use ( &$failures ): void {
	if ( $expected !== $actual ) {
		$failures[] = $message . ' Expected and actual values differ.';
	}
};
$assert_true       = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};
	$assert_throws = static function ( callable $callback, string $expected, string $must_not_contain, string $message ) use ( &$failures ): void {
		try {
			$callback();
			$failures[] = $message . ' Expected an exception.';
		} catch ( InvalidArgumentException $error ) {
			if ( $expected !== $error->getMessage() ) {
				$failures[] = $message . ' Unexpected generic error message: ' . $error->getMessage();
			}
			if ( '' !== $must_not_contain && str_contains( $error->getMessage(), $must_not_contain ) ) {
				$failures[] = $message . ' Error message included private input.';
			}
		} catch ( Throwable $error ) {
			$failures[] = $message . ' Unexpected exception class: ' . get_class( $error );
		}
	};
// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The standalone test has no WordPress runtime or wp_json_encode().
	$json = static fn( mixed $value ): string => json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );

$catalog = new Catalog();
$schemas = array();
$definitions = array();
foreach ( $catalog->tools( 'full' ) as $definition ) {
	$schemas[ $definition['name'] ]     = $definition['inputSchema'];
	$definitions[ $definition['name'] ] = $definition;
}
foreach ( array( 'note_capture', 'note_list', 'note_get' ) as $note_description_name ) {
	$description = (string) ( $definitions[ $note_description_name ]['description'] ?? '' );
	$assert_true( str_contains( $description, 'display_title' ), $note_description_name . ' must describe display_title.' );
	$assert_true( str_contains( $description, 'empty' ), $note_description_name . ' must say that the stored title can be empty.' );
}

	$tool_names = array(
		'note_capture',
		'note_asset_add',
		'note_asset_get',
		'note_asset_remove',
		'note_list',
		'note_get',
		'note_update',
		'note_link',
		'note_unlink',
		'note_publish',
		'note_history',
		'note_revision_restore',
		'note_trash',
		'note_restore',
		'note_action_create',
		'note_asset_update',
		'note_export',
		'note_delete',
	);
	$client     = $make_client();
	$tools      = new NoteTools( $client );

	$assert_same( 18, count( $tool_names ), 'The note contract must cover the complete 18-tool surface.' );
	foreach ( $tool_names as $name ) {
		$assert_true( $tools->supports( $name ), 'NoteTools must support ' . $name . '.' );
		$assert_true( isset( $schemas[ $name ] ), 'The full catalog must define ' . $name . '.' );
	}
	$assert_true( ! $tools->supports( 'task_private_note_get' ), 'Task-private notes must remain outside NoteTools.' );

	$run                     = static function ( string $name, array $arguments ) use ( $schemas, $tools ): array {
		$input = ToolInput::parse( $name, $arguments, $schemas[ $name ] );
		return array( $input, $tools->execute( $name, $input, $arguments ) );
	};

	$invalid_note_cases          = array(
		array(
			'note_capture',
			array(
				'capture_id' => 'note-capture-board',
				'scope'      => 'board',
			),
			'note_capture scope=board requires board_name.',
			'Board note capture without a destination',
		),
		array(
			'note_capture',
			array(
				'capture_id' => 'note-capture-private-explicit',
				'scope'      => 'private',
				'board_name' => 'group_1',
			),
			'note_capture board_name is allowed only with scope=board.',
			'Explicit private note capture with a board destination',
		),
		array(
			'note_capture',
			array(
				'capture_id' => 'note-capture-private',
				'board_name' => 'group_1',
			),
			'note_capture board_name is allowed only with scope=board.',
			'Private note capture with a board destination',
		),
		array(
			'note_capture',
			array(
				'capture_id' => 'note-capture-source',
				'sources'    => array(
					array(
						'kind'      => 'web',
						'namespace' => 'web',
						'url'       => " \t",
						'title'     => 'Synthetic',
						'excerpt'   => 'No identity.',
					),
				),
			),
			'Each note source requires a nonempty URL or external identity.',
			'Capture source without a nonempty identity',
		),
		array(
			'note_update',
			array(
				'note_id'          => 23,
				'expected_version' => 6,
			),
			'Provide at least one note field to update.',
			'Note update with no mutable field',
		),
		array(
			'note_update',
			array(
				'note_id'          => 23,
				'expected_version' => 6,
				'content_format'   => 'plain',
			),
			'Note content format requires content.',
			'Note update with content_format only',
		),
		array(
			'note_update',
			array(
				'note_id'          => 23,
				'expected_version' => 6,
				'sources'          => array(
					array(
						'url'         => '',
						'external_id' => " \t",
					),
				),
			),
			'Each note source requires a nonempty URL or external identity.',
			'Update source without a nonempty identity',
		),
	);
	$assert_invalid_pre_dispatch = static function ( callable $runner, RestClient $recorded, array $cases, string $context, bool $dry_run ) use ( $assert_throws, $assert_same ): void {
		foreach ( $cases as $case ) {
			[ $name, $arguments, $error_message, $description ] = $case;
			$recorded->clear_calls();
			if ( $dry_run ) {
				$arguments['dry_run'] = true;
			}
			$assert_throws(
				static fn() => $runner( $name, $arguments ),
				$error_message,
				'',
				$context . ': ' . $description
			);
			$assert_same( 0, count( $recorded->requests ), $context . ': ' . $description . ' must be rejected before any REST request.' );
			$assert_same( 0, count( $recorded->mutations ), $context . ': ' . $description . ' must be rejected before any mutation or preview.' );
		}
	};
	$assert_invalid_pre_dispatch( $run, $client, $invalid_note_cases, 'Normal dispatch', false );
	$assert_request          = static function ( array $expected, RestClient $recorded, string $name ) use ( $assert_same, $assert_true, $json ): void {
		$assert_same( 1, count( $recorded->requests ), $name . ' must issue exactly one internal REST request.' );
		$options = $recorded->requests[0] ?? array();
		$assert_same( $expected['method'], $options['method'] ?? null, $name . ' REST method mismatch.' );
		$assert_same( $expected['path'], $options['path'] ?? null, $name . ' REST path mismatch.' );
		if ( array_key_exists( 'query', $expected ) ) {
			$assert_same( $expected['query'], $options['query'] ?? null, $name . ' REST query mismatch.' );
		} else {
			$assert_true( ! array_key_exists( 'query', $options ), $name . ' must not add a query object.' );
		}
		if ( array_key_exists( 'body', $expected ) ) {
			$assert_same( $json( $expected['body'] ), $json( $options['body'] ?? null ), $name . ' REST body mismatch.' );
		} else {
			$assert_true( ! array_key_exists( 'body', $options ), $name . ' must not add a request body.' );
		}
		$assert_true( ! array_key_exists( 'idempotencyKey', $options ), $name . ' must not use transient idempotency headers.' );
		$assert_same( 0, count( $recorded->mutations ), $name . ' read route must not use the mutation client.' );
	};
	$assert_mutation_options = static function ( array $expected, RestClient $recorded, string $name ) use ( $assert_same, $assert_true, $json ): void {
		$assert_same( 1, count( $recorded->mutations ), $name . ' must call RestClient::mutate exactly once.' );
		$options = $recorded->mutations[0]['options'] ?? array();
		$assert_same( $expected['method'], $options['method'] ?? null, $name . ' mutation method mismatch.' );
		$assert_same( $expected['path'], $options['path'] ?? null, $name . ' mutation path mismatch.' );
		$assert_same( $json( $expected['body'] ), $json( $options['body'] ?? null ), $name . ' mutation body mismatch.' );
		$assert_true( ! array_key_exists( 'idempotencyKey', $options ), $name . ' must not request an idempotency header.' );
		$assert_same( 1, count( $recorded->requests ), $name . ' live mutation must dispatch once through the REST client.' );
	};

	// Read routes retain only the documented filters and pagination values.
	$client->clear_calls();
	[ , $list_result ] = $run(
		'note_list',
		array(
			'scope'       => 'board',
			'board_name'  => 'group_9',
			'search'      => 'literal search',
			'category_id' => 7,
			'target_type' => 'task',
			'target_id'   => 19,
			'unfiled'     => false,
			'state'       => 'trash',
			'page'        => 2,
			'per_page'    => 40,
		)
	);
	$assert_request(
		array(
			'method' => 'GET',
			'path'   => '/notes',
			'query'  => array(
				'scope'       => 'board',
				'board_name'  => 'group_9',
				'search'      => 'literal search',
				'category_id' => 7,
				'target_type' => 'task',
				'target_id'   => 19,
				'unfiled'     => false,
				'state'       => 'trash',
				'page'        => 2,
				'per_page'    => 40,
			),
		),
		$client,
		'note_list'
	);
	$assert_true( ! array_key_exists( 'persisted', $list_result ), 'Read results must not claim a persistence receipt.' );

	$client->clear_calls();
	[ , $get_result ] = $run( 'note_get', array( 'note_id' => 23 ) );
	$assert_request(
		array(
			'method' => 'GET',
			'path'   => '/notes/23',
		),
		$client,
		'note_get'
	);
	$assert_true( ! array_key_exists( 'persisted', $get_result ), 'note_get must not claim a persistence receipt.' );

	$client->clear_calls();
	$run(
		'note_history',
		array(
			'note_id'  => 23,
			'page'     => 2,
			'per_page' => 15,
		)
	);
	$assert_request(
		array(
			'method' => 'GET',
			'path'   => '/notes/23/revisions',
			'query'  => array(
				'page'     => 2,
				'per_page' => 15,
			),
		),
		$client,
		'note_history page'
	);

	$client->clear_calls();
	$run(
		'note_history',
		array(
			'note_id' => 23,
			'version' => 4,
		)
	);
	$assert_request(
		array(
			'method' => 'GET',
			'path'   => '/notes/23/revisions/4',
			'query'  => array(),
		),
		$client,
		'note_history revision'
	);

	// This is the shape produced by the SDK's associative JSON decoder. It turns
	// a root empty locator object into [], so NoteTools must re-emit that known
	// schema object as {}. Nonempty nested keys survive; nested empty object/list
	// distinction is inherently unavailable here and is left untouched.
	$wire_arguments   = json_decode(
		'{"capture_id":"note-capture-0001","title":"Source capture","content":"# Captured note\\n\\nOriginal content.","sources":[{"kind":"web","namespace":"web","url":"https://source.example.test/page","title":"Synthetic page","excerpt":"The connector source fields must survive normalization.","source_version":"edition-4","captured_at":"2026-10-15T09:30:00Z","locator":{}},{"kind":"library","external_id":"library:row-7","source_version":"revision-7","captured_at":"2026-10-15T09:31:00Z","locator":{"page":{"number":4},"selection":{"anchor":"quote"},"empty_list":[],"nested_empty_object":{}}}],"references":[{"target_type":"project","target_id":11}]}',
		true,
		512,
		JSON_THROW_ON_ERROR
	);
	$client->response = array(
		'note'     => array(
			'id'         => 41,
			'version'    => 9,
			'scope'      => 'private',
			'board_name' => 'user_7',
			'capture_id' => 'note-capture-0001',
		),
		'replayed' => true,
	);
	$client->clear_calls();
	[ $capture_input, $capture_result ] = $run( 'note_capture', $wire_arguments );
	$assert_same( 'private', $capture_input['scope'], 'Catalog defaults must make capture private.' );
	$assert_same( 'markdown', $capture_input['content_format'], 'Catalog defaults must keep MCP capture format as Markdown.' );
	$capture_body = array(
		'capture_id'     => 'note-capture-0001',
		'scope'          => 'private',
		'title'          => 'Source capture',
		'sources'        => array(
			array(
				'kind'      => 'web',
				'namespace' => 'web',
				'url'       => 'https://source.example.test/page',
				'title'     => 'Synthetic page',
				'excerpt'        => 'The connector source fields must survive normalization.',
				'source_version' => 'edition-4',
				'captured_at'    => '2026-10-15T09:30:00Z',
				'locator'        => new stdClass(),
			),
			array(
				'kind'        => 'library',
				'external_id'   => 'library:row-7',
				'source_version' => 'revision-7',
				'captured_at'    => '2026-10-15T09:31:00Z',
				'locator'        => array(
					'page'                => array( 'number' => 4 ),
					'selection'           => array( 'anchor' => 'quote' ),
					'empty_list'          => array(),
					'nested_empty_object' => array(),
				),
			),
		),
		'references'     => array(
			array(
				'target_type' => 'project',
				'target_id'   => 11,
			),
		),
		'content'        => "<h1>Captured note</h1>\n<p>Original content.</p>\n",
		'content_format' => 'html',
		'origin'         => 'agent',
	);
	$assert_mutation_options(
		array(
			'method' => 'POST',
			'path'   => '/notes',
			'body'   => $capture_body,
		),
		$client,
		'note_capture'
	);
	$assert_same( true, $capture_result['persisted'] ?? null, 'A successful durable replay must report persisted=true.' );
	$assert_same( true, $capture_result['replayed'] ?? null, 'The REST replay receipt must be retained.' );
	$assert_same( 41, $capture_result['note']['id'] ?? null, 'The persisted note ID must be retained.' );
	$assert_same( 9, $capture_result['note']['version'] ?? null, 'The persisted note version must be retained.' );
	$assert_same( 41, $capture_result['note_id'] ?? null, 'The receipt note ID must come from the saved note.' );
	$assert_same( 9, $capture_result['version'] ?? null, 'The receipt version must come from the saved note.' );
	$assert_same( 'private', $capture_result['scope'] ?? null, 'The receipt scope must come from the saved note.' );
	$assert_same( 'user_7', $capture_result['board_name'] ?? null, 'The receipt board must come from the saved note.' );
	$assert_same( 'note-capture-0001', $capture_result['capture_id'] ?? null, 'The receipt capture ID must come from the saved note.' );
	$assert_true( ! array_key_exists( 'idempotencyKey', $client->mutations[0]['options'] ), 'Capture must use body capture_id without an idempotency header.' );
	$capture_sources = $client->requests[0]['body']['sources'] ?? array();

	$client->clear_calls();
	$run(
		'note_capture',
		array(
			'capture_id' => 'note-capture-id-only',
			'sources'    => array(
				array(
					'kind'        => 'manual',
					'url'         => '',
					'external_id' => 'manual:empty-url',
				),
			),
		)
	);
	$assert_same(
		'[{"kind":"manual","url":"","external_id":"manual:empty-url"}]',
		$json( $client->requests[0]['body']['sources'] ?? null ),
		'An external identity must permit an empty URL and reach the REST client.'
	);

	// Asset upload keeps durable capture identity and base64 bytes in the body.
	$client->response = array(
		'note'     => array(
			'id'         => 23,
			'version'    => 10,
			'scope'      => 'private',
			'board_name' => 'user_7',
		),
		'asset'    => array(
			'id'   => 81,
			'kind' => 'screenshot',
		),
		'replayed' => false,
	);
	$client->clear_calls();
	[ $asset_add_input, $asset_add_result ] = $run(
		'note_asset_add',
		array(
			'note_id'          => 23,
			'expected_version' => 9,
			'asset_capture_id' => 'asset-capture-001',
			'content_base64'   => 'AQID',
			'filename'         => 'diagram.png',
			'alt'              => 'Synthetic diagram',
			'kind'             => 'screenshot',
		)
	);
	$assert_same( 'image', $schemas['note_asset_add']['properties']['kind']['default'] ?? null, 'Asset kind must default to image.' );
	$assert_same(
		6990508,
		$schemas['note_asset_add']['properties']['content_base64']['maxLength'] ?? null,
		'Asset content must retain the documented encoded-size limit.'
	);
	$assert_same( 'screenshot', $asset_add_input['kind'], 'Explicit asset kind must survive catalog normalization.' );
	$default_asset_input = ToolInput::parse(
		'note_asset_add',
		array(
			'note_id'          => 23,
			'expected_version' => 9,
			'asset_capture_id' => 'asset-capture-default',
			'content_base64'   => 'AQID',
		),
		$schemas['note_asset_add']
	);
	$assert_same( 'image', $default_asset_input['kind'] ?? null, 'Catalog normalization must apply the default image kind.' );
	$assert_mutation_options(
		array(
			'method' => 'POST',
			'path'   => '/notes/23/assets',
			'body'   => array(
				'expected_version' => 9,
				'asset_capture_id' => 'asset-capture-001',
				'content_base64'   => 'AQID',
				'filename'         => 'diagram.png',
				'alt'              => 'Synthetic diagram',
				'kind'             => 'screenshot',
				'origin'           => 'agent',
			),
		),
		$client,
		'note_asset_add'
	);
	$assert_same( 81, $asset_add_result['asset_id'] ?? null, 'Successful asset add must receipt the saved asset ID.' );
	$assert_same( 23, $asset_add_result['note_id'] ?? null, 'Asset add receipt must identify its owning saved note.' );
	$assert_same( 10, $asset_add_result['version'] ?? null, 'Asset add receipt must use the saved note version.' );
	$assert_same( true, $asset_add_result['persisted'] ?? null, 'Successful asset add must report persisted=true.' );

	// Asset retrieval is metadata-only by default and sends bytes only when requested.
	$client->response = array(
		'asset' => array(
			'id'             => 81,
			'content_base64' => 'AQID',
			'filename'       => 'diagram.png',
		),
	);
	$client->clear_calls();
	[ , $asset_metadata_result ] = $run(
		'note_asset_get',
		array(
			'note_id'  => 23,
			'asset_id' => 81,
		)
	);
	$assert_request(
		array(
			'method' => 'GET',
			'path'   => '/notes/23/assets/81',
			'query'  => array( 'include_content' => false ),
		),
		$client,
		'note_asset_get metadata'
	);
	$assert_same( 'AQID', $asset_metadata_result['asset']['content_base64'] ?? null, 'The synthetic REST response must remain unmodified.' );

	$client->clear_calls();
	$run(
		'note_asset_get',
		array(
			'note_id'         => 23,
			'asset_id'        => 81,
			'include_content' => true,
		)
	);
	$assert_request(
		array(
			'method' => 'GET',
			'path'   => '/notes/23/assets/81',
			'query'  => array( 'include_content' => true ),
		),
		$client,
		'note_asset_get content'
	);

	$client->response = array(
		'note' => array(
			'id'         => 23,
			'version'    => 11,
			'scope'      => 'private',
			'board_name' => 'user_7',
		),
	);
	$client->clear_calls();
	$run(
		'note_asset_remove',
		array(
			'note_id'          => 23,
			'asset_id'         => 81,
			'expected_version' => 10,
		)
	);
	$assert_mutation_options(
		array(
			'method' => 'DELETE',
			'path'   => '/notes/23/assets/81',
			'body'   => array(
				'expected_version' => 10,
				'origin'           => 'agent',
			),
		),
		$client,
		'note_asset_remove'
	);

	// Task actions use only explicit input and return a compact durable receipt.
	$client->response = array(
		'note'     => array(
			'id'         => 23,
			'version'    => 12,
			'scope'      => 'private',
			'board_name' => 'user_7',
		),
		'task'     => array( 'id' => 91 ),
		'replayed' => true,
	);
	$client->clear_calls();
	[ $action_input, $action_result ] = $run(
		'note_action_create',
		array(
			'note_id'          => 23,
			'expected_version' => 11,
			'capture_id'       => 'action-capture-001',
			'board_name'       => 'group_9',
			'name'             => 'Review the source',
			'description'      => '**Check** the cited claim.',
			'project_id'       => null,
			'deadline'         => '2026-10-20',
		)
	);
	$assert_same( 'markdown', $action_input['description_format'] ?? null, 'Task action descriptions default to Markdown.' );
	$assert_same( 5, $action_input['priority'] ?? null, 'Task action priority defaults to five.' );
	$assert_mutation_options(
		array(
			'method' => 'POST',
			'path'   => '/notes/23/actions',
			'body'   => array(
				'expected_version' => 11,
				'capture_id'       => 'action-capture-001',
				'board_name'       => 'group_9',
				'name'             => 'Review the source',
				'description'      => "<p><strong>Check</strong> the cited claim.</p>\n",
				'project_id'       => null,
				'priority'         => 5,
				'deadline'         => '2026-10-20',
				'origin'           => 'agent',
			),
		),
		$client,
		'note_action_create'
	);
	$assert_same( 23, $action_result['note_id'] ?? null, 'Task action receipt identifies the source note.' );
	$assert_same( 12, $action_result['version'] ?? null, 'Task action receipt uses the saved note revision.' );
	$assert_same( 91, $action_result['task_id'] ?? null, 'Task action receipt exposes the created task ID.' );
	$assert_same( true, $action_result['replayed'] ?? null, 'Task action receipt preserves durable replay state.' );
	$assert_same( true, $action_result['persisted'] ?? null, 'Task action receipt reports persistence only after REST succeeds.' );
	$minimal_action = ToolResult::success(
		$action_result,
		array(
			'operation'    => 'note_action_create',
			'responseMode' => 'minimal',
		)
	);
	$assert_same( 91, $minimal_action['structuredContent']['data']['task_id'] ?? null, 'Minimal action receipts retain task_id.' );
	$assert_same( true, $minimal_action['structuredContent']['data']['replayed'] ?? null, 'Minimal action receipts retain replay state.' );

	$client->response = array(
		'note' => array( 'id' => 23, 'version' => 13 ),
		'task' => (object) array( 'id' => 92 ),
	);
	$client->clear_calls();
	[ , $object_action_result ] = $run(
		'note_action_create',
		array(
			'note_id'          => 23,
			'expected_version' => 12,
			'capture_id'       => 'action-capture-002',
			'board_name'       => 'group_9',
			'name'             => 'Follow up',
		)
	);
	$assert_mutation_options(
		array(
			'method' => 'POST',
			'path'   => '/notes/23/actions',
			'body'   => array(
				'expected_version' => 12,
				'capture_id'       => 'action-capture-002',
				'board_name'       => 'group_9',
				'name'             => 'Follow up',
				'priority'         => 5,
				'origin'           => 'agent',
			),
		),
		$client,
		'note_action_create without a description'
	);
	$assert_same( 92, $object_action_result['task_id'] ?? null, 'Task action receipt can project task_id from an object-shaped task value.' );

	// Asset metadata updates preserve the bytes and allow alt text to be cleared.
	$client->response = array(
		'note'  => array( 'id' => 23, 'version' => 14 ),
		'asset' => array( 'id' => 81, 'alt' => '' ),
	);
	$client->clear_calls();
	[ , $asset_update_result ] = $run(
		'note_asset_update',
		array(
			'note_id'          => 23,
			'asset_id'         => 81,
			'expected_version' => 13,
			'alt'              => '',
		)
	);
	$assert_mutation_options(
		array(
			'method' => 'PATCH',
			'path'   => '/notes/23/assets/81',
			'body'   => array(
				'expected_version' => 13,
				'alt'              => '',
				'origin'           => 'agent',
			),
		),
		$client,
		'note_asset_update'
	);
	$assert_true( ! array_key_exists( 'content_base64', $client->requests[0]['body'] ?? array() ), 'Asset metadata updates must not include or replace protected bytes.' );
	$assert_same( true, $asset_update_result['persisted'] ?? null, 'Asset metadata update reports a saved mutation.' );

	// Export is an exact read and does not add mutation receipts.
	$client->response = array(
		'note_id' => 23,
		'version' => 14,
		'format'  => 'pandatask-note-v1',
		'content' => '<p>Current snapshot</p>',
	);
	$client->clear_calls();
	[ , $export_result ] = $run( 'note_export', array( 'note_id' => 23 ) );
	$assert_request(
		array(
			'method' => 'GET',
			'path'   => '/notes/23/export',
		),
		$client,
		'note_export'
	);
	$assert_same( $client->response, $export_result, 'Note export returns the exact versioned JSON response.' );
	$assert_true( ! array_key_exists( 'persisted', $export_result ), 'Note export must not claim a write receipt.' );

	// Permanent deletion passes only the explicit version and confirmation body.
	$client->response = array(
		'deleted'    => true,
		'id'         => 23,
		'scope'      => 'private',
		'board_name' => 'user_7',
	);
	$client->clear_calls();
	[ $delete_input, $delete_result ] = $run(
		'note_delete',
		array(
			'note_id'          => 23,
			'expected_version' => 14,
			'confirmation'     => 'delete_permanently',
		)
	);
	$assert_mutation_options(
		array(
			'method' => 'DELETE',
			'path'   => '/notes/23',
			'body'   => array(
				'expected_version' => 14,
				'confirmation'     => 'delete_permanently',
			),
		),
		$client,
		'note_delete'
	);
	$assert_same( 23, $delete_result['note_id'] ?? null, 'Delete receipt maps the returned ID to note_id.' );
	$assert_same( true, $delete_result['deleted'] ?? null, 'Delete receipt preserves the server deletion result.' );
	$assert_same( true, $delete_result['persisted'] ?? null, 'Delete receipt reports persistence after REST success.' );
	$minimal_delete = ToolResult::success(
		$delete_result,
		array(
			'operation'    => 'note_delete',
			'responseMode' => 'minimal',
			'input'        => $delete_input,
		)
	);
	$assert_same( 23, $minimal_delete['structuredContent']['data']['note_id'] ?? null, 'Minimal delete receipts retain note_id.' );
	$assert_same( 'private', $minimal_delete['structuredContent']['data']['scope'] ?? null, 'Minimal delete receipts retain scope.' );
	$assert_same( 'user_7', $minimal_delete['structuredContent']['data']['board_name'] ?? null, 'Minimal delete receipts retain board_name.' );
	$assert_same( true, $minimal_delete['structuredContent']['data']['persisted'] ?? null, 'Minimal delete receipts retain persistence state.' );

	// New Note mutations expose the same response-mode contract and use the
	// existing ToolExecutor projection without adding transport fields.
	$full_client = $make_client();
	$full_tools  = new NoteTools( $full_client );
	$direct      = new DirectTools( $full_client );
	$workflows   = new WorkflowTools( $full_client );
	$gateway     = ( new ReflectionClass( ClientGateway::class ) )->newInstanceWithoutConstructor();
	$cases       = array(
		'note_action_create' => array(
			'arguments' => array(
				'note_id'          => 23,
				'expected_version' => 14,
				'capture_id'       => 'action-full-0001',
				'board_name'       => 'group_9',
				'name'             => 'Full action result',
			),
			'response'  => array(
				'note'          => array( 'id' => 23, 'version' => 15, 'content' => '<p>Complete note content</p>' ),
				'task'          => array( 'id' => 93, 'name' => 'Full task result', 'description' => '<p>Complete task description</p>' ),
				'replayed'      => false,
				'server_detail' => 'full action detail',
			),
			'full_marker' => 'note.content',
		),
		'note_asset_update' => array(
			'arguments' => array(
				'note_id'          => 23,
				'asset_id'         => 81,
				'expected_version' => 14,
				'alt'              => 'Updated diagram',
			),
			'response'  => array(
				'note'          => array( 'id' => 23, 'version' => 15, 'content' => '<p>Complete note content</p>' ),
				'asset'         => array( 'id' => 81, 'alt' => 'Updated diagram', 'mime_type' => 'image/png' ),
				'server_detail' => 'full asset detail',
			),
			'full_marker' => 'asset.mime_type',
		),
		'note_delete' => array(
			'arguments' => array(
				'note_id'          => 23,
				'expected_version' => 14,
				'confirmation'     => 'delete_permanently',
			),
			'response'  => array(
				'deleted'       => true,
				'id'            => 23,
				'scope'         => 'private',
				'board_name'    => 'user_7',
				'server_detail' => 'full delete detail',
			),
			'full_marker' => 'server_detail',
		),
	);
	foreach ( $cases as $name => $case ) {
		$property = $schemas[ $name ]['properties']['response_mode'] ?? null;
		$assert_same( $schemas['note_capture']['properties']['response_mode'], $property, $name . ' must use the same response_mode schema as note_capture.' );
		$default_input = ToolInput::parse( $name, $case['arguments'], $schemas[ $name ] );
		$assert_same( 'minimal', $default_input['response_mode'] ?? null, $name . ' response_mode must default to minimal.' );
		$assert_true( ! in_array( 'response_mode', $schemas[ $name ]['required'] ?? array(), true ), $name . ' response_mode must remain optional.' );

		$full_client->response = $case['response'];
		$arguments             = $case['arguments'];
		$arguments['response_mode'] = 'full';
		$result = ( new ToolExecutor( $definitions[ $name ], $direct, $workflows, $full_tools ) )->execute( $arguments, $gateway );
		$assert_true( $result instanceof CallToolResult, $name . ' must execute through the native ToolExecutor.' );
		$data = $result instanceof CallToolResult ? ( $result->structuredContent['data'] ?? array() ) : array();
		$assert_same( $case['response']['server_detail'], $data['server_detail'] ?? null, $name . ' full response must preserve unprojected REST detail.' );
		if ( 'note.content' === $case['full_marker'] ) {
			$assert_same( '<p>Complete note content</p>', $data['note']['content'] ?? null, $name . ' full response must preserve complete note data.' );
		} elseif ( 'asset.mime_type' === $case['full_marker'] ) {
			$assert_same( 'image/png', $data['asset']['mime_type'] ?? null, $name . ' full response must preserve complete asset metadata.' );
		}
		$body = $full_client->mutations[0]['options']['body'] ?? array();
		$assert_true( ! array_key_exists( 'response_mode', $body ), $name . ' response_mode must not be sent to REST.' );
	}

	// Metadata-only updates omit content and format, including when clearing category.
	$client->clear_calls();
	[ , $metadata_result ] = $run(
		'note_update',
		array(
			'note_id'          => 23,
			'expected_version' => 6,
			'title'            => 'Renamed note',
			'instructions'     => '',
			'category_id'      => null,
			'sources'          => array(),
		)
	);
	$metadata_body         = array(
		'expected_version' => 6,
		'title'            => 'Renamed note',
		'instructions'     => '',
		'category_id'      => null,
		'sources'          => array(),
		'origin'           => 'agent',
	);
	$assert_mutation_options(
		array(
			'method' => 'PATCH',
			'path'   => '/notes/23',
			'body'   => $metadata_body,
		),
		$client,
		'note_update metadata-only'
	);
	$assert_true( ! array_key_exists( 'content', $client->requests[0]['body'] ), 'Metadata-only updates must not inject content.' );
	$assert_true( ! array_key_exists( 'content_format', $client->requests[0]['body'] ), 'Metadata-only updates must not inject a content format.' );
	$assert_same( true, $metadata_result['persisted'] ?? null, 'Successful metadata updates must report persisted=true.' );

	// Markdown and Mermaid are converted before the PATCH body is built.
	$client->clear_calls();
	$run(
		'note_update',
		array(
			'note_id'          => 23,
			'expected_version' => 6,
			'content'          => "# Updated\n\n```mermaid\ngraph TD\nA-->B\n```",
			'content_format'   => 'markdown',
		)
	);
	$updated_html = "<h1>Updated</h1>\n"
	. '<figure class="pandat69-mermaid iarf-mermaid"><div class="pandat69-mermaid-header iarf-mermaid-header"><span class="pandat69-mermaid-badge iarf-mermaid-badge">Diagram</span><strong class="pandat69-mermaid-title iarf-mermaid-title">Imported diagram</strong></div><div class="pandat69-mermaid-stage iarf-mermaid-stage"><pre class="pandat69-mermaid-source iarf-mermaid-source"><code class="language-mermaid">graph TD' . "\n" . 'A--&gt;B</code></pre></div><span class="pandat69-mermaid-description iarf-mermaid-description">Mermaid diagram imported from Markdown.</span></figure>'
	. "\n";
	$assert_mutation_options(
		array(
			'method' => 'PATCH',
			'path'   => '/notes/23',
			'body'   => array(
				'expected_version' => 6,
				'content'          => $updated_html,
				'content_format'   => 'html',
				'origin'           => 'agent',
			),
		),
		$client,
		'note_update Markdown/Mermaid'
	);

	// Plain text and explicit HTML formats are accepted; all REST content is HTML.
	$client->clear_calls();
	$run(
		'note_update',
		array(
			'note_id'          => 23,
			'expected_version' => 6,
			'content'          => "alpha\n\nbeta",
			'content_format'   => 'plain',
		)
	);
	$assert_same( '<p>alpha</p><p>beta</p>', $client->requests[0]['body']['content'] ?? null, 'Plain note content must convert to HTML.' );
	$assert_same( 'html', $client->requests[0]['body']['content_format'] ?? null, 'Plain note content must be labeled as HTML for REST.' );

	$client->clear_calls();
	$run(
		'note_update',
		array(
			'note_id'          => 23,
			'expected_version' => 6,
			'content'          => '<p>Supplied</p>',
			'content_format'   => 'html',
		)
	);
	$assert_same( '<p>Supplied</p>', $client->requests[0]['body']['content'] ?? null, 'Explicit HTML note content must pass through.' );

	// An explicitly supplied stdClass locator also remains a JSON object.
	$direct_locator_input = array(
		'capture_id' => 'note-capture-stdclass',
		'sources'    => array(
			array(
				'kind'        => 'manual',
				'external_id' => 'manual:empty',
				'locator'     => new stdClass(),
			),
		),
	);
	$client->clear_calls();
	$run( 'note_capture', $direct_locator_input );
	$assert_same(
		'[{"kind":"manual","external_id":"manual:empty","locator":{}}]',
		$json( $client->requests[0]['body']['sources'] ?? null ),
		'Directly supplied empty stdClass locators must remain JSON objects.'
	);
	$assert_same(
		'{"page":{"number":4},"selection":{"anchor":"quote"},"empty_list":[],"nested_empty_object":[]}',
		$json( $capture_sources[1]['locator'] ?? null ),
		'Nonempty locator values and empty lists must remain unchanged; SDK-decoded nested empty objects are indistinguishable from empty lists.'
	);

	$client->clear_calls();
	$run(
		'note_link',
		array(
			'note_id'          => 23,
			'expected_version' => 6,
			'target_type'      => 'task',
			'target_id'        => 19,
		)
	);
	$assert_mutation_options(
		array(
			'method' => 'POST',
			'path'   => '/notes/23/references',
			'body'   => array(
				'expected_version' => 6,
				'target_type'      => 'task',
				'target_id'        => 19,
				'origin'           => 'agent',
			),
		),
		$client,
		'note_link'
	);

	$client->clear_calls();
	$run(
		'note_unlink',
		array(
			'note_id'          => 23,
			'expected_version' => 6,
			'target_type'      => 'task',
			'target_id'        => 19,
		)
	);
	$assert_mutation_options(
		array(
			'method' => 'DELETE',
			'path'   => '/notes/23/references/task/19',
			'body'   => array(
				'expected_version' => 6,
				'origin'           => 'agent',
			),
		),
		$client,
		'note_unlink'
	);

	$client->response = array(
		'note'     => array(
			'id'         => 57,
			'version'    => 1,
			'scope'      => 'board',
			'board_name' => 'group_9',
			'capture_id' => 'publish-capture-001',
		),
		'replayed' => false,
	);
	$client->clear_calls();
	[ , $publish_result ] = $run(
		'note_publish',
		array(
			'note_id'          => 23,
			'expected_version' => 6,
			'capture_id'       => 'publish-capture-001',
			'board_name'       => 'group_9',
		)
	);
	$assert_mutation_options(
		array(
			'method' => 'POST',
			'path'   => '/notes/23/publish',
			'body'   => array(
				'expected_version'     => 6,
				'capture_id'           => 'publish-capture-001',
				'board_name'           => 'group_9',
				'include_sources'      => true,
				'include_assets'       => true,
				'include_references'   => false,
				'include_instructions' => false,
				'include_device_context' => false,
				'origin'               => 'agent',
			),
		),
		$client,
		'note_publish defaults'
	);
	$assert_same( 57, $publish_result['note_id'] ?? null, 'Publication receipt must use the new board snapshot ID.' );
	$assert_true( 23 !== ( $publish_result['note_id'] ?? null ), 'Publication receipt must not identify the private source note.' );
	$assert_same( 1, $publish_result['version'] ?? null, 'Publication receipt version must come from the board snapshot.' );
	$assert_same( 'board', $publish_result['scope'] ?? null, 'Publication receipt scope must come from the board snapshot.' );
	$assert_same( 'group_9', $publish_result['board_name'] ?? null, 'Publication receipt board must come from the board snapshot.' );
	$assert_same( 'publish-capture-001', $publish_result['capture_id'] ?? null, 'Publication receipt capture ID must come from the board snapshot.' );

	$client->clear_calls();
	$client->response['note']['capture_id'] = 'publish-capture-device-context';
	$run(
		'note_publish',
		array(
			'note_id'                => 23,
			'expected_version'       => 6,
			'capture_id'             => 'publish-capture-device-context',
			'board_name'             => 'group_9',
			'include_device_context' => true,
		)
	);
	$assert_mutation_options(
		array(
			'method' => 'POST',
			'path'   => '/notes/23/publish',
			'body'   => array(
				'expected_version'       => 6,
				'capture_id'             => 'publish-capture-device-context',
				'board_name'             => 'group_9',
				'include_sources'        => true,
				'include_assets'         => true,
				'include_references'     => false,
				'include_instructions'   => false,
				'include_device_context' => true,
				'origin'                 => 'agent',
			),
		),
		$client,
		'note_publish explicit device context'
	);
	$client->response['note']['capture_id'] = 'publish-capture-001';

	$client->clear_calls();
	$run(
		'note_revision_restore',
		array(
			'note_id'          => 23,
			'version'          => 4,
			'expected_version' => 6,
		)
	);
	$assert_mutation_options(
		array(
			'method' => 'POST',
			'path'   => '/notes/23/revisions/4/restore',
			'body'   => array(
				'expected_version' => 6,
				'origin'           => 'agent',
			),
		),
		$client,
		'note_revision_restore'
	);

	$client->clear_calls();
	$run(
		'note_trash',
		array(
			'note_id'          => 23,
			'expected_version' => 6,
		)
	);
	$assert_mutation_options(
		array(
			'method' => 'POST',
			'path'   => '/notes/23/trash',
			'body'   => array(
				'expected_version' => 6,
				'origin'           => 'agent',
			),
		),
		$client,
		'note_trash'
	);

	$client->clear_calls();
	$run(
		'note_restore',
		array(
			'note_id'          => 23,
			'expected_version' => 6,
		)
	);
	$assert_mutation_options(
		array(
			'method' => 'POST',
			'path'   => '/notes/23/restore',
			'body'   => array(
				'expected_version' => 6,
				'origin'           => 'agent',
			),
		),
		$client,
		'note_restore'
	);

	// Configured and per-call dry-run both build previews without dispatching REST.
	$global_dry_run_client = $make_client( true );
	$global_dry_run_tools  = new NoteTools( $global_dry_run_client );
	$global_run            = static function ( string $name, array $arguments ) use ( $schemas, $global_dry_run_tools ): mixed {
		$input = ToolInput::parse( $name, $arguments, $schemas[ $name ] );
		return $global_dry_run_tools->execute( $name, $input, $arguments );
	};
	$assert_invalid_pre_dispatch( $global_run, $global_dry_run_client, $invalid_note_cases, 'Global dry-run', true );

	$global_preview        = $global_run( 'note_capture', array( 'capture_id' => 'note-capture-global' ) );
	$assert_same( 0, count( $global_dry_run_client->requests ), 'Global dry-run must send no REST request.' );
	$assert_same( false, $global_preview['persisted'] ?? null, 'Global dry-run must report persisted=false.' );
	$assert_same( true, $global_preview['dry_run'] ?? null, 'Global dry-run must retain the preview receipt.' );
	$assert_same( 'POST', $global_preview['would_execute']['method'] ?? null, 'Global preview must retain the planned method.' );
	$assert_same( 'https://notes.example.test/wp-json/pandatask/v1/notes', $global_preview['would_execute']['url'] ?? null, 'Global preview must retain the planned route.' );
	$assert_true( ! array_key_exists( 'idempotency_key', $global_preview['would_execute'] ?? array() ), 'Global preview must not plan an idempotency header.' );

	$local_dry_run_client = $make_client();
	$local_dry_run_tools  = new NoteTools( $local_dry_run_client );
	$local_input          = ToolInput::parse(
		'note_trash',
		array(
			'note_id'          => 23,
			'expected_version' => 6,
			'dry_run'          => true,
		),
		$schemas['note_trash']
	);
	$local_preview        = $local_dry_run_tools->execute(
		'note_trash',
		$local_input,
		array(
			'note_id'          => 23,
			'expected_version' => 6,
			'dry_run'          => true,
		)
	);
	$assert_same( 0, count( $local_dry_run_client->requests ), 'Per-call dry-run must send no REST request.' );
	$assert_same( false, $local_preview['persisted'] ?? null, 'Per-call dry-run must report persisted=false.' );
	$assert_same( 'https://notes.example.test/wp-json/pandatask/v1/notes/23/trash', $local_preview['would_execute']['url'] ?? null, 'Per-call preview must retain the planned route.' );
	$assert_same(
		array(
			'expected_version' => 6,
			'origin'           => 'agent',
		),
		$local_preview['would_execute']['body'] ?? null,
		'Per-call preview must omit transport fields from the REST body.'
	);
	$dry_run_cases = array(
		array(
			'name' => 'note_action_create',
			'arguments' => array(
				'note_id'          => 23,
				'expected_version' => 14,
				'capture_id'       => 'action-capture-preview',
				'board_name'       => 'group_9',
				'name'             => 'Preview action',
				'dry_run'          => true,
			),
			'method' => 'POST',
			'path'   => '/notes/23/actions',
			'body'   => array(
				'expected_version' => 14,
				'capture_id'       => 'action-capture-preview',
				'board_name'       => 'group_9',
				'name'             => 'Preview action',
				'priority'         => 5,
				'origin'           => 'agent',
			),
		),
		array(
			'name' => 'note_asset_update',
			'arguments' => array(
				'note_id'          => 23,
				'asset_id'         => 81,
				'expected_version' => 14,
				'alt'              => 'Preview only',
				'dry_run'          => true,
			),
			'method' => 'PATCH',
			'path'   => '/notes/23/assets/81',
			'body'   => array(
				'expected_version' => 14,
				'alt'              => 'Preview only',
				'origin'           => 'agent',
			),
		),
		array(
			'name' => 'note_delete',
			'arguments' => array(
				'note_id'          => 23,
				'expected_version' => 14,
				'confirmation'     => 'delete_permanently',
				'dry_run'          => true,
			),
			'method' => 'DELETE',
			'path'   => '/notes/23',
			'body'   => array(
				'expected_version' => 14,
				'confirmation'     => 'delete_permanently',
			),
		),
	);
	foreach ( $dry_run_cases as $case ) {
		$local_dry_run_client->clear_calls();
		$input   = ToolInput::parse( $case['name'], $case['arguments'], $schemas[ $case['name'] ] );
		$preview = $local_dry_run_tools->execute( $case['name'], $input, $case['arguments'] );
		$assert_same( 0, count( $local_dry_run_client->requests ), $case['name'] . ' dry-run must send no REST request.' );
		$assert_same( false, $preview['persisted'] ?? null, $case['name'] . ' dry-run must report persisted=false.' );
		$assert_same( true, $preview['dry_run'] ?? null, $case['name'] . ' dry-run must retain its preview receipt.' );
		$assert_same( $case['method'], $preview['would_execute']['method'] ?? null, $case['name'] . ' dry-run method mismatch.' );
		$assert_same( 'https://notes.example.test/wp-json/pandatask/v1' . $case['path'], $preview['would_execute']['url'] ?? null, $case['name'] . ' dry-run route mismatch.' );
		$assert_same( $case['body'], $preview['would_execute']['body'] ?? null, $case['name'] . ' dry-run body mismatch.' );
		$assert_true( ! array_key_exists( 'content_base64', $preview['would_execute']['body'] ?? array() ), $case['name'] . ' dry-run must not expose base64 bytes.' );
	}

	$asset_preview_client = $make_client();
	$asset_preview_tools  = new NoteTools( $asset_preview_client );
	$asset_preview_args   = array(
		'note_id'          => 23,
		'expected_version' => 9,
		'asset_capture_id' => 'asset-capture-preview',
		'content_base64'   => 'AQID',
		'dry_run'          => true,
	);
	$asset_preview_input  = ToolInput::parse( 'note_asset_add', $asset_preview_args, $schemas['note_asset_add'] );
	$asset_preview        = $asset_preview_tools->execute( 'note_asset_add', $asset_preview_input, $asset_preview_args );
	$assert_same( 0, count( $asset_preview_client->requests ), 'Asset preview must send no REST request.' );
	$assert_same( false, $asset_preview['persisted'] ?? null, 'Asset preview must report persisted=false.' );
	$assert_same(
		array(
			'expected_version' => 9,
			'asset_capture_id' => 'asset-capture-preview',
			'kind'             => 'image',
			'origin'           => 'agent',
		),
		$asset_preview['would_execute']['body'] ?? null,
		'Asset preview must preserve metadata while omitting image bytes.'
	);
	$assert_same(
		array(
			'encoded_characters' => 4,
			'sha256'             => 'b70035bb783a47bf61ac3ff70b005308e167ee984365690e638c1481b8ca2936',
		),
		$asset_preview['would_execute']['omitted_fields']['content_base64'] ?? null,
		'Asset preview must describe the omitted base64 payload without decoding it.'
	);
	$assert_true( ! array_key_exists( 'content_base64', $asset_preview['would_execute']['body'] ?? array() ), 'Asset preview must not return the full binary transport text.' );
	$assert_true( ! array_key_exists( 'asset_id', $asset_preview ), 'Asset preview must not claim a persisted asset ID.' );

	// Invalid content errors stay generic and never include proposed private text.
	$secret_text    = 'private-note-content-do-not-echo';
	$invalid_client = $make_client();
	$invalid_tools  = new NoteTools( $invalid_client );
	$assert_throws(
		static fn() => $invalid_tools->execute(
			'note_capture',
			array(
				'capture_id'     => 'note-capture-invalid',
				'content'        => $secret_text,
				'content_format' => 'invalid',
			)
		),
		'Invalid note content.',
		$secret_text,
		'Invalid note format errors must remain generic.'
	);
	$assert_same( 0, count( $invalid_client->requests ), 'Invalid note content must not dispatch REST.' );
	$assert_same( 0, count( $invalid_client->mutations ), 'Invalid note content must be rejected before mutation planning.' );

	$assert_throws(
		static fn() => $invalid_tools->execute(
			'note_update',
			array(
				'note_id'          => 23,
				'expected_version' => 6,
				'content_format'   => 'markdown',
			)
		),
		'Note content format requires content.',
		'',
		'Update content_format without content must be rejected.'
	);
	$oversize_action_description = str_repeat( '&', 21000 );
	$assert_throws(
		static fn() => $invalid_tools->execute(
			'note_action_create',
			array(
				'note_id'          => 23,
				'expected_version' => 6,
				'capture_id'       => 'action-capture-oversize',
				'board_name'       => 'group_9',
				'name'             => 'Oversized converted description',
				'description'      => $oversize_action_description,
				'description_format' => 'plain',
			)
		),
		'Invalid note content.',
		$oversize_action_description,
		'Converted task action descriptions above 100000 Unicode characters must be rejected generically.'
	);
	$assert_same( 0, count( $invalid_client->requests ), 'Oversized task action descriptions must not dispatch REST.' );
	$assert_same( 0, count( $invalid_client->mutations ), 'Oversized task action descriptions must be rejected before mutation planning.' );

	$oversize_text = str_repeat( 'x', 200001 );
	$assert_throws(
		static fn() => $invalid_tools->execute(
			'note_capture',
			array(
				'capture_id'     => 'note-capture-oversize',
				'content'        => $oversize_text,
				'content_format' => 'html',
			)
		),
		'Invalid note content.',
		$oversize_text,
		'Converted note content above 200000 Unicode characters must be rejected generically.'
	);

	if ( ! empty( $failures ) ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Failure details are controlled contract assertion text in CLI output.
		echo 'FAIL native MCP note contract: ' . implode( "\n", $failures ) . "\n";
		exit( 1 );
	}

	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Contract progress is emitted to the CLI.
	echo 'PASS native MCP note contract (' . count( $tool_names ) . ' tools; synthetic REST only)' . "\n";

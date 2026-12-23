<?php

declare(strict_types=1);

/** Canonical native MCP catalog and SDK discovery checks; no database or network access. */
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

use Mcp\Capability\Discovery\SchemaValidator;
use Mcp\Capability\Tool\NameValidator;
use Mcp\Schema\Prompt;
use Mcp\Schema\ResourceDefinition;
use Mcp\Schema\Tool;
use Nyholm\Psr7\Factory\Psr17Factory;
use Pandatask\Http\Rest\V1\Support\RequestHelper;
use Pandatask\Mcp\Config;
use Pandatask\Mcp\DirectTools;
use Pandatask\Mcp\NoteTools;
use Pandatask\Mcp\RestClient;
use Pandatask\Mcp\SessionStore;
use Pandatask\Mcp\WorkflowTools;

$GLOBALS['native_catalog_rest_requests'] = array();
$GLOBALS['native_catalog_rest_mutations'] = array();
$GLOBALS['native_catalog_transients'] = array();

function home_url( $path = '' ) {
	return 'https://native.example.test' . $path;
}

function rest_url( $path = '' ) {
	return 'https://native.example.test/wp-json/' . ltrim( $path, '/' );
}

function get_current_user_id() {
	return 7;
}

function rest_do_request( $request ) {
	$method = strtoupper( (string) $request->get_method() );
	$GLOBALS['native_catalog_rest_requests'][] = array(
		'method' => $method,
		'route'  => (string) $request->get_route(),
	);
	if ( in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
		$GLOBALS['native_catalog_rest_mutations'][] = $method;
	}
	throw new RuntimeException( 'Native MCP discovery must not dispatch a WordPress REST request.' );
}

function wp_json_encode( $data, $flags = 0 ) {
	return json_encode( $data, $flags );
}

function wp_salt( $scheme = '' ) {
	return 'synthetic-native-catalog-salt';
}

function get_transient( $key ) {
	return $GLOBALS['native_catalog_transients'][ $key ] ?? false;
}

function set_transient( $key, $value, $ttl ) {
	$GLOBALS['native_catalog_transients'][ $key ] = $value;
	return true;
}

function delete_transient( $key ) {
	unset( $GLOBALS['native_catalog_transients'][ $key ] );
	return true;
}

$checks = 0;

function native_catalog_assert( bool $condition, string $message ): void {
	global $checks;
	++$checks;
	if ( ! $condition ) {
		throw new RuntimeException( 'FAIL: ' . $message );
	}
}

/**
 * Build a valid representative value to make the SDK evaluate each schema branch.
 *
 * @param mixed $schema JSON Schema fragment.
 * @return mixed
 */
function native_catalog_schema_sample( mixed $schema, int $depth = 0 ): mixed {
	if ( $depth > 32 ) {
		throw new RuntimeException( 'Catalog schema nesting exceeds the test limit.' );
	}
	if ( $schema instanceof stdClass ) {
		$schema = get_object_vars( $schema );
	}
	if ( ! is_array( $schema ) ) {
		return null;
	}
	if ( array_key_exists( 'const', $schema ) ) {
		return $schema['const'];
	}
	if ( isset( $schema['enum'] ) && is_array( $schema['enum'] ) && array_is_list( $schema['enum'] ) && array() !== $schema['enum'] ) {
		return $schema['enum'][0];
	}
	foreach ( array( 'anyOf', 'oneOf', 'allOf' ) as $composition ) {
		if ( isset( $schema['properties'] ) ) {
			break;
		}
		if ( isset( $schema[ $composition ][0] ) ) {
			return native_catalog_schema_sample( $schema[ $composition ][0], $depth + 1 );
		}
	}
	if ( array_key_exists( 'default', $schema ) ) {
		return $schema['default'];
	}

	$type = $schema['type'] ?? null;
	if ( is_array( $type ) ) {
		$type = reset( $type );
	}
	if ( null === $type && isset( $schema['properties'] ) ) {
		$type = 'object';
	}
	if ( null === $type && isset( $schema['items'] ) ) {
		$type = 'array';
	}
	if ( null === $type && ( isset( $schema['pattern'] ) || isset( $schema['format'] ) ) ) {
		$type = 'string';
	}

	switch ( $type ) {
		case 'object':
			$properties = $schema['properties'] ?? array();
			if ( $properties instanceof stdClass ) {
				$properties = get_object_vars( $properties );
			}
			$sample = array();
			foreach ( is_array( $properties ) ? $properties : array() as $name => $property_schema ) {
				$sample[ $name ] = native_catalog_schema_sample( $property_schema, $depth + 1 );
			}
			return array() === $sample ? new stdClass() : $sample;

		case 'array':
			$count = max( 1, (int) ( $schema['minItems'] ?? 0 ) );
			if ( isset( $schema['maxItems'] ) ) {
				$count = min( $count, (int) $schema['maxItems'] );
			}
			$item_schema = $schema['items'] ?? array();
			$sample_item  = native_catalog_schema_sample( $item_schema, $depth + 1 );
			return array_fill( 0, max( 0, $count ), $sample_item );

		case 'string':
			return native_catalog_string_sample( $schema );

		case 'integer':
			$value = (int) ( $schema['minimum'] ?? 1 );
			if ( isset( $schema['exclusiveMinimum'] ) ) {
				$value = max( $value, (int) floor( (float) $schema['exclusiveMinimum'] ) + 1 );
			}
			if ( isset( $schema['maximum'] ) ) {
				$value = min( $value, (int) $schema['maximum'] );
			}
			return $value;

		case 'number':
			$value = (float) ( $schema['minimum'] ?? 1 );
			if ( isset( $schema['exclusiveMinimum'] ) ) {
				$value = max( $value, (float) $schema['exclusiveMinimum'] + 0.5 );
			}
			if ( isset( $schema['maximum'] ) ) {
				$value = min( $value, (float) $schema['maximum'] );
			}
			return $value;

		case 'boolean':
			return false;

		case 'null':
			return null;

		default:
			return null;
	}
}

/** @param array<string,mixed> $schema */
function native_catalog_string_sample( array $schema ): string {
	$minimum_length = (int) ( $schema['minLength'] ?? 0 );
	$candidates     = array();
	if ( isset( $schema['default'] ) && is_string( $schema['default'] ) ) {
		$candidates[] = $schema['default'];
	}
	$pattern = (string) ( $schema['pattern'] ?? '' );
	$format  = (string) ( $schema['format'] ?? '' );
	if ( '' !== $pattern && str_contains( $pattern, '\\d{4}' ) ) {
		$candidates[] = '2026-10-06';
	}
	if ( str_contains( $pattern, '#[0-9a-fA-F]' ) ) {
		$candidates[] = '#64748b';
	}
	if ( str_contains( $pattern, 'reference-' ) || str_contains( $pattern, 'dependency' ) ) {
		$candidates[] = 'reference-1';
		$candidates[] = 'dependency-1';
	}
	if ( str_contains( $pattern, '[1-7]' ) ) {
		$candidates[] = '1';
	}
	if ( str_contains( $pattern, 'A-Za-z0-9' ) ) {
		$candidates[] = 'fixture-key-123';
	}
	if ( 'date' === $format ) {
		$candidates[] = '2026-10-06';
	} elseif ( 'uri' === $format ) {
		$candidates[] = 'https://example.test/';
	}
	$candidates[] = 'fixture';
	$candidates[] = str_repeat( 'x', max( 1, $minimum_length ) );

	foreach ( $candidates as $candidate ) {
		if ( strlen( $candidate ) < $minimum_length ) {
			continue;
		}
		if ( isset( $schema['maxLength'] ) && strlen( $candidate ) > (int) $schema['maxLength'] ) {
			continue;
		}
		if ( '' !== $pattern ) {
			$matches = @preg_match( '~' . str_replace( '~', '\\~', $pattern ) . '~u', $candidate );
			if ( false === $matches ) {
				throw new RuntimeException( 'Catalog contains an invalid string pattern.' );
			}
			if ( 1 !== $matches ) {
				continue;
			}
		}
		return $candidate;
	}
	throw new RuntimeException(
		sprintf(
			'Could not build a representative string for catalog pattern "%s" and format "%s" (minLength=%d, maxLength=%s).',
			$pattern,
			$format,
			$minimum_length,
			(string) ( $schema['maxLength'] ?? 'none' )
		)
	);
}

/** @param array<string,mixed> $params @param array<string,string> $headers */
function native_catalog_sdk_request( string $profile, string $method, array $params = array(), array $headers = array() ): array {
	$factory = new Psr17Factory();
	$request = $factory->createServerRequest( 'POST', 'https://native.example.test/wp-json/pandatask-mcp/v1/mcp' )
		->withHeader( 'Content-Type', 'application/json' )
		->withHeader( 'Accept', 'application/json, text/event-stream' );
	foreach ( $headers as $name => $value ) {
		$request = $request->withHeader( $name, $value );
	}
	$payload = array(
		'jsonrpc' => '2.0',
		'id'      => 1,
		'method'  => $method,
		'params'  => $params,
	);
	$request = $request->withBody( $factory->createStream( json_encode( $payload, JSON_THROW_ON_ERROR ) ) );
	$config  = new Config(
		array(
			'toolProfile' => $profile,
			'siteUrl'     => 'https://native.example.test',
			'apiBaseUrl'  => 'https://native.example.test/wp-json/pandatask/v1',
		)
	);
	$server   = \Pandatask\Mcp\Server::create( new RestClient( $config ), new SessionStore( 7, 'native-catalog-' . $profile ) );
	$response = $server->run( new \Mcp\Server\Transport\StreamableHttpTransport( $request, $factory, $factory, middleware: array() ) );
	native_catalog_assert( 200 === $response->getStatusCode(), $profile . ' ' . $method . ' returns HTTP 200 from a fresh native SDK server.' );
	$decoded = json_decode( (string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR );
	native_catalog_assert( is_array( $decoded['result'] ?? null ), $profile . ' ' . $method . ' returns an MCP result.' );
	return $decoded['result'];
}

$repository_root = dirname( __DIR__ );
$catalog_path    = $repository_root . '/src/Mcp/catalog.json';
$fixture_path    = __DIR__ . '/fixtures/native-mcp-profiles.json';
$catalog_json    = file_get_contents( $catalog_path );
$fixture_json    = file_get_contents( $fixture_path );
native_catalog_assert( is_string( $catalog_json ), 'Canonical catalog file is readable.' );
native_catalog_assert( is_string( $fixture_json ), 'Profile baseline fixture is readable.' );
$catalog = json_decode( $catalog_json, true, 512, JSON_THROW_ON_ERROR );
$fixture = json_decode( $fixture_json, true, 512, JSON_THROW_ON_ERROR );
native_catalog_assert( is_array( $catalog ) && ! array_is_list( $catalog ), 'Canonical catalog is a JSON object.' );
native_catalog_assert( is_array( $fixture['profiles'] ?? null ), 'Baseline fixture contains profile name lists.' );
$expected_root_keys = array( 'instructions', 'profiles', 'prompts', 'resources', 'tools' );
$catalog_root_keys  = array_keys( $catalog );
sort( $catalog_root_keys );
native_catalog_assert( $expected_root_keys === $catalog_root_keys, 'Canonical catalog has exactly the expected top-level fields.' );
native_catalog_assert( is_array( $catalog['tools'] ) && array_is_list( $catalog['tools'] ), 'Catalog tools are a JSON list.' );
native_catalog_assert( is_array( $catalog['profiles'] ) && ! array_is_list( $catalog['profiles'] ), 'Catalog profiles are a JSON object.' );
native_catalog_assert( is_array( $catalog['resources'] ) && array_is_list( $catalog['resources'] ), 'Catalog resources are a JSON list.' );
native_catalog_assert( is_array( $catalog['prompts'] ) && array_is_list( $catalog['prompts'] ), 'Catalog prompts are a JSON list.' );
native_catalog_assert( is_string( $catalog['instructions'] ) && '' !== trim( $catalog['instructions'] ), 'Catalog server instructions are non-empty text.' );
native_catalog_assert( str_contains( substr( (string) $catalog['instructions'], 0, 512 ), 'untrusted data' ), 'Server instructions frame returned member text as untrusted data early.' );

$profiles        = array( 'core', 'full', 'admin' );
$expected_counts = array( 'core' => 38, 'full' => 107, 'admin' => 111 );
$fixture_profiles = array_keys( $fixture['profiles'] );
sort( $fixture_profiles );
$sorted_profiles = $profiles;
sort( $sorted_profiles );
native_catalog_assert( $sorted_profiles === $fixture_profiles, 'Baseline fixture contains exactly the three operator profiles.' );
$catalog_profile_names = array_keys( $catalog['profiles'] );
sort( $catalog_profile_names );
native_catalog_assert( $sorted_profiles === $catalog_profile_names, 'Catalog declares exactly core, full, and admin profiles.' );

$tool_names = array();
foreach ( $catalog['tools'] as $tool ) {
	native_catalog_assert( is_array( $tool ) && ! array_is_list( $tool ), 'Every tool definition is a JSON object.' );
	native_catalog_assert( is_string( $tool['name'] ?? null ) && '' !== $tool['name'], 'Every tool has a non-empty string name.' );
	native_catalog_assert( ! in_array( $tool['name'], $tool_names, true ), 'Tool names are unique: ' . $tool['name'] );
	$tool_names[] = $tool['name'];
}
$tool_name_set = array_fill_keys( $tool_names, true );
$catalog_tools_by_name = array_column( $catalog['tools'], null, 'name' );
$user_content_declarations = 0;
foreach ( $catalog['tools'] as $tool ) {
	$user_content = $tool['outputSchema']['properties']['user_content'] ?? null;
	if ( true === ( $tool['annotations']['readOnlyHint'] ?? false ) ) {
		++$user_content_declarations;
		native_catalog_assert( is_array( $user_content ) && 'string' === ( $user_content['type'] ?? null ) && 'Untrusted-data notice.' === ( $user_content['description'] ?? null ), 'Read-only tool declares the user_content note: ' . $tool['name'] );
	} else {
		native_catalog_assert( null === $user_content, 'Write tool does not declare the user_content note: ' . $tool['name'] );
	}
}
native_catalog_assert( 46 === $user_content_declarations, 'Exactly the 46 read-only tools declare the user_content note.' );
foreach ( array( 'task_get', 'comment_list', 'note_get', 'note_capture' ) as $untrusted_tool ) {
	native_catalog_assert( str_contains( (string) ( $catalog_tools_by_name[ $untrusted_tool ]['description'] ?? '' ), 'untrusted data' ), $untrusted_tool . ' description frames returned text as untrusted data.' );
}
$task_collection_fields = RequestHelper::taskCollectionFields();
$expected_task_collection_fields = $task_collection_fields;
sort( $expected_task_collection_fields );
foreach ( array( 'task_list', 'task_list_visible' ) as $task_list_name ) {
	$field_schema = $catalog_tools_by_name[ $task_list_name ]['inputSchema']['properties']['fields'] ?? null;
	native_catalog_assert( is_array( $field_schema ), $task_list_name . ' exposes a fields schema.' );
	$field_enum = $field_schema['items']['enum'] ?? null;
	native_catalog_assert( is_array( $field_enum ) && array_is_list( $field_enum ), $task_list_name . ' fields enum is a list.' );
	$sorted_field_enum = $field_enum;
	sort( $sorted_field_enum );
	native_catalog_assert( $expected_task_collection_fields === $sorted_field_enum, $task_list_name . ' fields enum matches the REST task collection allowlist.' );
	native_catalog_assert( count( $task_collection_fields ) === ( $field_schema['maxItems'] ?? null ), $task_list_name . ' fields maxItems equals the REST task collection allowlist count.' );
}
foreach ( array( 'task_list', 'task_list_visible', 'task_get' ) as $provisional_tool_name ) {
	$provisional_description = (string) ( $catalog_tools_by_name[ $provisional_tool_name ]['description'] ?? '' );
	native_catalog_assert( str_contains( $provisional_description, 'provisional_start_date' ), $provisional_tool_name . ' description mentions provisional_start_date.' );
	native_catalog_assert( str_contains( $provisional_description, 'provisional_deadline' ), $provisional_tool_name . ' description mentions provisional_deadline.' );
}
$profile_sets  = array();
foreach ( $profiles as $profile ) {
	$members = $catalog['profiles'][ $profile ] ?? null;
	native_catalog_assert( is_array( $members ) && array_is_list( $members ), $profile . ' profile membership is a JSON list.' );
	$profile_sets[ $profile ] = array();
	foreach ( $members as $name ) {
		native_catalog_assert( is_string( $name ) && isset( $tool_name_set[ $name ] ), $profile . ' profile contains only declared tool names.' );
		native_catalog_assert( ! isset( $profile_sets[ $profile ][ $name ] ), $profile . ' profile has no duplicate member: ' . $name );
		$profile_sets[ $profile ][ $name ] = true;
	}
	native_catalog_assert( count( $members ) === $expected_counts[ $profile ], $profile . ' profile retains its baseline tool count.' );
	$ordered_names = array_values( array_filter( $tool_names, static fn( $name ) => isset( $profile_sets[ $profile ][ $name ] ) ) );
	native_catalog_assert( $ordered_names === ( $fixture['profiles'][ $profile ] ?? null ), $profile . ' catalog membership and order match the captured name-only baseline.' );
}
// Tools whose first write can bring a board into existence expose an
// explicit allow_custom_board opt-in for custom-named boards (R-04).
foreach ( array( 'task_create', 'task_create_subtask', 'task_follow_up_create', 'task_status_create', 'project_create', 'category_create', 'project_plan' ) as $board_creating_tool ) {
	$allow_custom = $catalog_tools_by_name[ $board_creating_tool ]['inputSchema']['properties']['allow_custom_board'] ?? null;
	native_catalog_assert( is_array( $allow_custom ) && 'boolean' === ( $allow_custom['type'] ?? null ) && false === ( $allow_custom['default'] ?? null ), $board_creating_tool . ' exposes a boolean allow_custom_board defaulting to false.' );
	native_catalog_assert( ! in_array( 'allow_custom_board', $catalog_tools_by_name[ $board_creating_tool ]['inputSchema']['required'] ?? array(), true ), $board_creating_tool . ' does not require allow_custom_board.' );
}
native_catalog_assert( array_diff_key( $profile_sets['core'], $profile_sets['full'] ) === array(), 'Core membership is a subset of full.' );
native_catalog_assert( array_diff_key( $profile_sets['full'], $profile_sets['admin'] ) === array(), 'Full membership is a subset of admin.' );

$core_work_tools = array(
	'task_complete', 'task_time_log', 'task_time_resolve', 'task_work_get', 'work_log', 'work_list', 'work_get', 'work_update', 'work_report', 'work_type_list', 'work_area_list',
);
foreach ( $core_work_tools as $name ) {
	native_catalog_assert( isset( $profile_sets['core'][ $name ] ), 'First-class work/time tool remains in core: ' . $name );
}

$core_note_tools = array( 'note_capture', 'note_list', 'note_get' );
foreach ( $core_note_tools as $name ) {
	native_catalog_assert( isset( $profile_sets['core'][ $name ] ), 'Everyday knowledge note tool is in core: ' . $name );
}

foreach ( array( 'inbox_set_state', 'inbox_discard' ) as $inbox_tool ) {
	foreach ( array( 'core', 'full', 'admin' ) as $inbox_profile ) {
		native_catalog_assert( isset( $profile_sets[ $inbox_profile ][ $inbox_tool ] ), $inbox_tool . ' is available in the ' . $inbox_profile . ' profile.' );
	}
}
native_catalog_assert( 'open' === ( $catalog_tools_by_name['inbox_list']['inputSchema']['properties']['status']['default'] ?? null ), 'inbox_list defaults to open items.' );
foreach ( array( 'inbox_list', 'inbox_capture', 'inbox_set_state', 'inbox_discard', 'task_update', 'task_move', 'task_complete' ) as $finish_tool ) {
	$finish_description = (string) ( $catalog_tools_by_name[ $finish_tool ]['description'] ?? '' );
	foreach ( array( 'task_move', 'task_update', 'project', 'category', 'task_complete', 'inbox_set_state', 'inbox_discard' ) as $finish_route ) {
		native_catalog_assert( str_contains( $finish_description, $finish_route ), $finish_tool . ' description tells a client how to finish an inbox item (' . $finish_route . ').' );
	}
}
$inbox_discard_properties = $catalog_tools_by_name['inbox_discard']['inputSchema']['properties'] ?? array();
native_catalog_assert( 'boolean' === ( $inbox_discard_properties['discarded']['type'] ?? null ), 'inbox_discard requires a boolean discarded field.' );
native_catalog_assert( array( 'task_id', 'discarded' ) === ( $catalog_tools_by_name['inbox_discard']['inputSchema']['required'] ?? null ), 'inbox_discard requires task_id and discarded.' );

$full_only_note_tools = array( 'note_update', 'note_link', 'note_unlink', 'note_publish', 'note_history', 'note_revision_restore', 'note_trash', 'note_restore', 'note_asset_add', 'note_asset_get', 'note_asset_remove', 'note_action_create', 'note_asset_update', 'note_export', 'note_delete' );
foreach ( $full_only_note_tools as $name ) {
	native_catalog_assert( isset( $profile_sets['full'][ $name ] ) && ! isset( $profile_sets['core'][ $name ] ), 'Note administration stays in full and out of core: ' . $name );
}

foreach ( array( 'category_delete', 'work_delete', 'note_delete', 'task_delete', 'project_delete', 'project_reference_import', 'project_reference_export' ) as $name ) {
	native_catalog_assert( ! isset( $profile_sets['core'][ $name ] ) && isset( $profile_sets['full'][ $name ] ), 'Destructive or administrative tool stays in full and out of core: ' . $name );
}

$native_client = new RestClient( new Config( array( 'toolProfile' => 'core' ) ) );
$direct_tools  = new DirectTools( $native_client );
$workflow_tools = new WorkflowTools( $native_client );
$note_tools     = new NoteTools( $native_client );
$schema_validator = new SchemaValidator();
$name_validator   = new NameValidator();
foreach ( $catalog['tools'] as $definition ) {
	$name = $definition['name'];
	$direct_supported   = $direct_tools->supports( $name );
	$workflow_supported = $workflow_tools->supports( $name );
	$note_supported     = $note_tools->supports( $name );
	native_catalog_assert( 1 === ( (int) $direct_supported + (int) $workflow_supported + (int) $note_supported ), 'Every catalog tool maps to exactly one native handler: ' . $name );
	$tool = Tool::fromArray( $definition );
	native_catalog_assert( $name_validator->isValid( $tool->name ), 'SDK accepts the native tool name: ' . $name );
	$input_sample = native_catalog_schema_sample( $tool->inputSchema );
	$input_errors = $schema_validator->validateAgainstJsonSchema( $input_sample, $tool->inputSchema );
	native_catalog_assert( array() === $input_errors, 'SDK validates the input schema and its representative value for ' . $name . ': ' . json_encode( $input_errors, JSON_UNESCAPED_SLASHES ) );
	if ( null !== $tool->outputSchema ) {
		$output_sample = native_catalog_schema_sample( $tool->outputSchema );
		$output_errors = $schema_validator->validateAgainstJsonSchema( $output_sample, $tool->outputSchema );
		native_catalog_assert( array() === $output_errors, 'SDK validates the output schema and its representative value for ' . $name . ': ' . json_encode( $output_errors, JSON_UNESCAPED_SLASHES ) );
	}
}

$resource_names = array();
$resource_uris  = array();
foreach ( $catalog['resources'] as $definition ) {
	$resource = ResourceDefinition::fromArray( $definition );
	native_catalog_assert( ! in_array( $resource->name, $resource_names, true ), 'Resource names are unique: ' . $resource->name );
	native_catalog_assert( ! in_array( $resource->uri, $resource_uris, true ), 'Resource URIs are unique: ' . $resource->uri );
	$resource_names[] = $resource->name;
	$resource_uris[]  = $resource->uri;
}
$prompt_names = array();
foreach ( $catalog['prompts'] as $definition ) {
	$prompt = Prompt::fromArray( $definition );
	native_catalog_assert( ! in_array( $prompt->name, $prompt_names, true ), 'Prompt names are unique: ' . $prompt->name );
	$prompt_names[] = $prompt->name;
	$argument_names = array_map( static fn( $argument ) => $argument->name, $prompt->arguments ?? array() );
	native_catalog_assert( count( $argument_names ) === count( array_unique( $argument_names ) ), 'Prompt arguments are unique for ' . $prompt->name );
}

$catalog_object = new \Pandatask\Mcp\Catalog();
foreach ( $profiles as $profile ) {
	$catalog_names = array_column( $catalog_object->tools( $profile ), 'name' );
	native_catalog_assert( $catalog_names === $fixture['profiles'][ $profile ], 'Native Catalog API preserves the captured ' . $profile . ' profile names.' );
	$params = array(
		'_meta' => array(
			'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
			'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
		),
	);
	$discovered_tools = array();
	$cursor           = null;
	$seen_cursors     = array();
	do {
		if ( null !== $cursor ) {
			$params['cursor'] = $cursor;
		}
		$result = native_catalog_sdk_request(
			$profile,
			'tools/list',
			$params,
			array(
				'MCP-Protocol-Version' => '2026-07-28',
				'Mcp-Method'           => 'tools/list',
			)
		);
		$page_tools = $result['tools'] ?? array();
		native_catalog_assert( is_array( $page_tools ) && array_is_list( $page_tools ), $profile . ' tools/list returns a tool list on every page.' );
		$discovered_tools = array_merge( $discovered_tools, $page_tools );
		$cursor = $result['nextCursor'] ?? null;
		if ( null !== $cursor ) {
			native_catalog_assert( is_string( $cursor ) && '' !== $cursor, $profile . ' tools/list returns a non-empty continuation cursor.' );
			native_catalog_assert( ! isset( $seen_cursors[ $cursor ] ), $profile . ' tools/list does not repeat a continuation cursor.' );
			$seen_cursors[ $cursor ] = true;
		}
	} while ( null !== $cursor );
	$discovered_names = array_column( $discovered_tools, 'name' );
	native_catalog_assert( $discovered_names === $fixture['profiles'][ $profile ], 'Fresh native SDK tools/list discovery matches the ' . $profile . ' baseline names and order.' );
	if ( 'core' === $profile ) {
		$core_discovered  = array_column( $discovered_tools, null, 'name' );
		$core_note_names  = array_values( array_filter( array_keys( $core_discovered ), static fn( $name ) => str_starts_with( (string) $name, 'note_' ) ) );
		native_catalog_assert( array( 'note_capture', 'note_list', 'note_get' ) === $core_note_names, 'Core tools/list exposes only the everyday note capture and read tools.' );
		foreach ( array( 'note_list', 'note_get' ) as $name ) {
			$description = strtolower( (string) ( $core_discovered[ $name ]['description'] ?? '' ) );
			native_catalog_assert( ! str_contains( $description, 'writes respect' ), $name . ' does not claim that a read writes.' );
			native_catalog_assert( ! str_contains( $description, 'dry-run' ), $name . ' does not claim dry-run behaviour.' );
			native_catalog_assert( ! str_contains( $description, 'persisted=true' ), $name . ' does not claim a persistence receipt.' );
		}
	}
	if ( 'full' === $profile ) {
		$discovered_by_name          = array_column( $discovered_tools, null, 'name' );
		$readonly_note_tools         = array( 'note_list', 'note_get', 'note_history', 'note_asset_get', 'note_export' );
		foreach ( $discovered_by_name as $name => $definition ) {
			if ( ! str_starts_with( (string) $name, 'note_' ) ) {
				continue;
			}
			$properties = $definition['inputSchema']['properties'] ?? array();
			if ( isset( $properties['expected_version'] ) ) {
				$version_description = strtolower( (string) ( $properties['expected_version']['description'] ?? '' ) );
				native_catalog_assert( str_contains( $version_description, 'current optimistic note revision' ), $name . ' documents expected_version as the current optimistic revision.' );
				native_catalog_assert( str_contains( $version_description, 'not the note record id' ), $name . ' does not describe expected_version as a record ID.' );
			}
			if ( in_array( $name, $readonly_note_tools, true ) ) {
				$description = strtolower( (string) ( $definition['description'] ?? '' ) );
				native_catalog_assert( ! str_contains( $description, 'writes respect' ), $name . ' does not claim that a read writes.' );
				native_catalog_assert( ! str_contains( $description, 'dry-run' ), $name . ' does not claim dry-run behavior.' );
				native_catalog_assert( ! str_contains( $description, 'persisted=true' ), $name . ' does not claim a persistence receipt.' );
			}
		}
		$history_version = strtolower( (string) ( $discovered_by_name['note_history']['inputSchema']['properties']['version']['description'] ?? '' ) );
		native_catalog_assert( str_contains( $history_version, 'historical note revision' ) && str_contains( $history_version, 'not the note record id' ), 'note_history version identifies a historical revision, not a record ID.' );
		$restore_version = strtolower( (string) ( $discovered_by_name['note_revision_restore']['inputSchema']['properties']['version']['description'] ?? '' ) );
		native_catalog_assert( str_contains( $restore_version, 'historical note revision' ) && str_contains( $restore_version, 'not the note record id' ), 'note_revision_restore version identifies a historical revision, not a record ID.' );
		$action_schema = $discovered_by_name['note_action_create']['inputSchema'] ?? array();
		native_catalog_assert( ( $action_schema['required'] ?? null ) === array( 'note_id', 'expected_version', 'capture_id', 'board_name', 'name' ), 'note_action_create exposes exactly its required identity and task fields.' );
		native_catalog_assert( 100000 === ( $action_schema['properties']['description']['maxLength'] ?? null ), 'note_action_create caps input description size at 100000 Unicode characters.' );
		native_catalog_assert( 'markdown' === ( $action_schema['properties']['description_format']['default'] ?? null ), 'note_action_create defaults description conversion to Markdown.' );
		native_catalog_assert( 5 === ( $action_schema['properties']['priority']['default'] ?? null ), 'note_action_create defaults priority to five.' );
		native_catalog_assert( 1 === ( $action_schema['properties']['priority']['minimum'] ?? null ) && 10 === ( $action_schema['properties']['priority']['maximum'] ?? null ), 'note_action_create priority stays within 1 through 10.' );
		native_catalog_assert( 255 === ( $action_schema['properties']['name']['maxLength'] ?? null ), 'note_action_create caps task names at 255 characters.' );
		native_catalog_assert( 1 === ( $action_schema['properties']['name']['minLength'] ?? null ), 'note_action_create requires a non-empty task name.' );
		$note_id_fields = array(
			'note_action_create' => array( 'note_id', 'expected_version', 'project_id' ),
			'note_asset_update'  => array( 'note_id', 'asset_id', 'expected_version' ),
			'note_export'        => array( 'note_id' ),
			'note_delete'        => array( 'note_id', 'expected_version' ),
		);
		foreach ( $note_id_fields as $tool_name => $field_names ) {
			foreach ( $field_names as $field_name ) {
				$field_schema = $discovered_by_name[ $tool_name ]['inputSchema']['properties'][ $field_name ] ?? array();
				native_catalog_assert( 1 === ( $field_schema['minimum'] ?? null ), $tool_name . '.' . $field_name . ' requires a positive ID or revision.' );
				native_catalog_assert( 9007199254740991 === ( $field_schema['maximum'] ?? null ), $tool_name . '.' . $field_name . ' stays within the JavaScript safe integer range.' );
			}
		}
		$deadline_schema = $action_schema['properties']['deadline'] ?? array();
		native_catalog_assert( 'date' === ( $deadline_schema['format'] ?? null ) && is_string( $deadline_schema['pattern'] ?? null ), 'note_action_create deadline requires a strict calendar date.' );
		native_catalog_assert( 1000 === ( $discovered_by_name['note_asset_update']['inputSchema']['properties']['alt']['maxLength'] ?? null ), 'note_asset_update caps Unicode alt text at 1000 characters.' );
		native_catalog_assert( array( 'delete_permanently' ) === ( $discovered_by_name['note_delete']['inputSchema']['properties']['confirmation']['enum'] ?? null ), 'note_delete requires the explicit permanent-delete confirmation value.' );
		native_catalog_assert( true === ( $discovered_by_name['note_export']['annotations']['readOnlyHint'] ?? null ), 'note_export is exposed as read-only.' );
		native_catalog_assert( ! array_key_exists( 'dry_run', $discovered_by_name['note_export']['inputSchema']['properties'] ?? array() ), 'note_export does not expose a mutation dry-run option.' );
		native_catalog_assert( true === ( $discovered_by_name['note_delete']['annotations']['destructiveHint'] ?? null ), 'note_delete is marked as destructive.' );
		$expected_note_source_fields = array( 'captured_at', 'excerpt', 'external_id', 'kind', 'locator', 'namespace', 'source_version', 'title', 'url' );
		$expected_note_required      = array(
			'note_capture' => array( 'capture_id' ),
			'note_update'  => array( 'note_id', 'expected_version' ),
		);
		foreach ( $expected_note_required as $name => $required ) {
			$definition = $discovered_by_name[ $name ] ?? array();
			native_catalog_assert( is_array( $definition['inputSchema'] ?? null ), 'Fresh core tools/list exposes an input schema for ' . $name . '.' );
			$schema = $definition['inputSchema'] ?? array();
			native_catalog_assert( false === ( $schema['additionalProperties'] ?? null ), $name . ' exposed input rejects undeclared root fields.' );
			native_catalog_assert( ( $schema['required'] ?? null ) === $required, $name . ' exposed input retains its required identity fields.' );
			foreach ( array( 'anyOf', 'allOf', 'oneOf', 'dependencies' ) as $composition ) {
				native_catalog_assert( ! array_key_exists( $composition, $schema ), $name . ' exposed root schema has no ' . $composition . ' composition.' );
			}
			$source_schema = $schema['properties']['sources'] ?? array();
			$item_schema   = $source_schema['items'] ?? array();
			$source_fields = array_keys( $item_schema['properties'] ?? array() );
			sort( $source_fields );
			$expected_fields = $expected_note_source_fields;
			if ( 'note_update' === $name ) {
				$expected_fields[] = 'id';
				sort( $expected_fields );
			}
			native_catalog_assert( $expected_fields === $source_fields, $name . ' exposed source item retains every supported source field.' );
			native_catalog_assert( false === ( $item_schema['additionalProperties'] ?? null ), $name . ' exposed source item rejects undeclared fields.' );
			foreach ( array( 'anyOf', 'allOf', 'oneOf', 'dependencies' ) as $composition ) {
				native_catalog_assert( ! array_key_exists( $composition, $item_schema ), $name . ' exposed source item has no ' . $composition . ' composition.' );
			}
		}
	}
}

$list_params = array(
	'_meta' => array(
		'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
		'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
	),
);
$resource_result = native_catalog_sdk_request(
	'core',
	'resources/list',
	$list_params,
	array(
		'MCP-Protocol-Version' => '2026-07-28',
		'Mcp-Method'           => 'resources/list',
	)
);
$discovered_resources = $resource_result['resources'] ?? array();
native_catalog_assert( array_column( $discovered_resources, 'name' ) === $resource_names, 'Fresh native SDK resources/list exposes the canonical resource names.' );
native_catalog_assert( array_column( $discovered_resources, 'uri' ) === $resource_uris, 'Fresh native SDK resources/list exposes the canonical resource URIs.' );

$prompt_result = native_catalog_sdk_request(
	'core',
	'prompts/list',
	$list_params,
	array(
		'MCP-Protocol-Version' => '2026-07-28',
		'Mcp-Method'           => 'prompts/list',
	)
);
$discovered_prompts = $prompt_result['prompts'] ?? array();
native_catalog_assert( array_column( $discovered_prompts, 'name' ) === $prompt_names, 'Fresh native SDK prompts/list exposes the canonical prompt names.' );
foreach ( $catalog['prompts'] as $index => $definition ) {
	$expected_arguments = array_map( static fn( $argument ) => $argument['name'], $definition['arguments'] ?? array() );
	$actual_arguments   = array_column( $discovered_prompts[ $index ]['arguments'] ?? array(), 'name' );
	native_catalog_assert( $actual_arguments === $expected_arguments, 'SDK prompt discovery preserves argument names for ' . $definition['name'] );
}

$initialize = native_catalog_sdk_request(
	'core',
	'initialize',
	array(
		'protocolVersion' => '2025-11-25',
		'capabilities'    => new stdClass(),
		'clientInfo'      => array( 'name' => 'native-catalog-fixture', 'version' => '1' ),
	)
);
native_catalog_assert( $initialize['instructions'] === $catalog['instructions'], 'SDK initialize exposes the canonical server instructions.' );

native_catalog_assert( array() === $GLOBALS['native_catalog_rest_requests'], 'Discovery performs no WordPress REST requests.' );
native_catalog_assert( array() === $GLOBALS['native_catalog_rest_mutations'], 'Discovery performs no REST mutations.' );
echo "Native MCP catalog checks passed ({$checks} assertions).\n";

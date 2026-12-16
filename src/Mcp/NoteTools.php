<?php
/**
 * Native note operations over the Pandatask REST routes.
 *
 * @package Pandatask
 */

declare(strict_types=1);

namespace Pandatask\Mcp;

/** Handles the first-class knowledge note MCP tools. */
final class NoteTools {
	private const TOOLS = array(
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

	private const LIST_FILTERS = array(
		'scope',
		'board_name',
		'search',
		'category_id',
		'target_type',
		'target_id',
		'unfiled',
		'state',
		'page',
		'per_page',
	);

	/**
	 * REST client used for all note reads and writes.
	 *
	 * @var RestClient
	 */
	private RestClient $client;

	/**
	 * Creates a note handler for the authenticated native MCP request.
	 *
	 * @param RestClient $client Client for internal REST calls.
	 */
	public function __construct( RestClient $client ) {
		$this->client = $client;
	}

	/**
	 * Reports whether this handler owns a tool name.
	 *
	 * @param string $name Candidate tool name.
	 * @return bool Whether this handler supports the name.
	 */
	public function supports( string $name ): bool {
		return in_array( $name, self::TOOLS, true );
	}

	/**
	 * Executes one catalog-validated note tool input.
	 *
	 * @param string              $name Tool name.
	 * @param array<string,mixed> $input Normalized input.
	 * @param array<string,mixed> $raw Input before defaults are inserted.
	 *
	 * @return mixed REST result or local mutation preview.
	 * @throws \InvalidArgumentException When the tool name or content is invalid.
	 * @throws \LogicException When an internal tool route is missing.
	 */
	public function execute( string $name, array $input, array $raw = array() ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Handler contract preserves raw input for focused refinements.
		if ( ! $this->supports( $name ) ) {
			throw new \InvalidArgumentException( 'NoteTools does not support the requested tool.' );
		}

		switch ( $name ) {
			case 'note_list':
				return $this->client->request(
					array(
						'method' => 'GET',
						'path'   => '/notes',
						'query'  => $this->fields( $input, self::LIST_FILTERS ),
					)
				);

			case 'note_get':
				return $this->client->request(
					array(
						'method' => 'GET',
						'path'   => $this->note_path( $input['note_id'] ),
					)
				);

			case 'note_history':
				$path  = $this->note_path( $input['note_id'] ) . '/revisions';
				$query = array();
				if ( array_key_exists( 'version', $input ) ) {
					$path .= '/' . rawurlencode( (string) $input['version'] );
				} else {
					$query = $this->fields( $input, array( 'page', 'per_page' ) );
				}
				return $this->client->request(
					array(
						'method' => 'GET',
						'path'   => $path,
						'query'  => $query,
					)
				);

			case 'note_capture':
				$body = $this->fields(
					$input,
					array( 'capture_id', 'scope', 'board_name', 'title', 'instructions', 'category_id', 'sources', 'references' )
				);
				if ( array_key_exists( 'sources', $body ) ) {
					$body['sources'] = $this->source_payload( $body['sources'] );
				}
				$body['scope']          = $input['scope'] ?? 'private';
				$body['content']        = $this->convert_content( $input['content'] ?? '', $input['content_format'] ?? 'markdown' );
				$body['content_format'] = 'html';
				$body['origin']         = 'agent';
				return $this->write(
					array(
						'method' => 'POST',
						'path'   => '/notes',
						'body'   => $body,
					),
					$input
				);

			case 'note_asset_add':
				$body           = $this->fields(
					$input,
					array( 'expected_version', 'asset_capture_id', 'content_base64', 'filename', 'alt', 'kind' )
				);
				$body['origin'] = 'agent';
				return $this->write(
					array(
						'method' => 'POST',
						'path'   => $this->note_path( $input['note_id'] ) . '/assets',
						'body'   => $body,
					),
					$input
				);

			case 'note_asset_get':
				return $this->client->request(
					array(
						'method' => 'GET',
						'path'   => $this->note_path( $input['note_id'] ) . '/assets/' . rawurlencode( (string) $input['asset_id'] ),
						'query'  => $this->fields( $input, array( 'include_content' ) ),
					)
				);

			case 'note_asset_remove':
				$body = array(
					'expected_version' => $input['expected_version'],
					'origin'           => 'agent',
				);
				return $this->write(
					array(
						'method' => 'DELETE',
						'path'   => $this->note_path( $input['note_id'] ) . '/assets/' . rawurlencode( (string) $input['asset_id'] ),
						'body'   => $body,
					),
					$input
				);

			case 'note_update':
				if ( array_key_exists( 'content_format', $input ) && ! array_key_exists( 'content', $input ) ) {
					throw new \InvalidArgumentException( 'Note content format requires content.' );
				}
				$body = $this->fields( $input, array( 'expected_version', 'title', 'instructions', 'category_id', 'sources' ) );
				if ( array_key_exists( 'sources', $body ) ) {
					$body['sources'] = $this->source_payload( $body['sources'] );
				}
				if ( array_key_exists( 'content', $input ) ) {
					$body['content']        = $this->convert_content( $input['content'], $input['content_format'] ?? 'markdown' );
					$body['content_format'] = 'html';
				}
				$body['origin'] = 'agent';
				return $this->write(
					array(
						'method' => 'PATCH',
						'path'   => $this->note_path( $input['note_id'] ),
						'body'   => $body,
					),
					$input
				);

			case 'note_link':
				$body = array(
					'expected_version' => $input['expected_version'],
					'target_type'      => $input['target_type'],
					'target_id'        => $input['target_id'],
					'origin'           => 'agent',
				);
				return $this->write(
					array(
						'method' => 'POST',
						'path'   => $this->note_path( $input['note_id'] ) . '/references',
						'body'   => $body,
					),
					$input
				);

			case 'note_unlink':
				$body = array(
					'expected_version' => $input['expected_version'],
					'origin'           => 'agent',
				);
				return $this->write(
					array(
						'method' => 'DELETE',
						'path'   => $this->note_path( $input['note_id'] )
							. '/references/' . rawurlencode( (string) $input['target_type'] )
							. '/' . rawurlencode( (string) $input['target_id'] ),
						'body'   => $body,
					),
					$input
				);

			case 'note_publish':
				$body                           = $this->fields( $input, array( 'expected_version', 'capture_id', 'board_name', 'category_id' ) );
				$body['include_sources']        = $input['include_sources'] ?? true;
				$body['include_assets']         = $input['include_assets'] ?? true;
				$body['include_references']     = $input['include_references'] ?? false;
				$body['include_instructions']   = $input['include_instructions'] ?? false;
				$body['include_device_context'] = $input['include_device_context'] ?? false;
				$body['origin']                 = 'agent';
				return $this->write(
					array(
						'method' => 'POST',
						'path'   => $this->note_path( $input['note_id'] ) . '/publish',
						'body'   => $body,
					),
					$input
				);

			case 'note_revision_restore':
				$body = array(
					'expected_version' => $input['expected_version'],
					'origin'           => 'agent',
				);
				return $this->write(
					array(
						'method' => 'POST',
						'path'   => $this->note_path( $input['note_id'] )
						. '/revisions/' . rawurlencode( (string) $input['version'] ) . '/restore',
						'body'   => $body,
					),
					$input
				);

			case 'note_trash':
			case 'note_restore':
				$action = 'note_trash' === $name ? 'trash' : 'restore';
				$body   = array(
					'expected_version' => $input['expected_version'],
					'origin'           => 'agent',
				);
				return $this->write(
					array(
						'method' => 'POST',
						'path'   => $this->note_path( $input['note_id'] ) . '/' . $action,
						'body'   => $body,
					),
					$input
				);

			case 'note_action_create':
				$body = $this->fields( $input, array( 'expected_version', 'capture_id', 'board_name', 'name' ) );
				if ( array_key_exists( 'description', $input ) ) {
					$body['description'] = $this->convert_content( $input['description'], $input['description_format'] ?? 'markdown', 100000 );
				}
				$body           = array_merge( $body, $this->fields( $input, array( 'project_id', 'priority', 'deadline' ) ) );
				$body['origin'] = 'agent';
				return $this->write(
					array(
						'method' => 'POST',
						'path'   => $this->note_path( $input['note_id'] ) . '/actions',
						'body'   => $body,
					),
					$input,
					'note_action_create'
				);

			case 'note_asset_update':
				$body           = $this->fields( $input, array( 'expected_version', 'alt' ) );
				$body['origin'] = 'agent';
				return $this->write(
					array(
						'method' => 'PATCH',
						'path'   => $this->note_path( $input['note_id'] ) . '/assets/' . rawurlencode( (string) $input['asset_id'] ),
						'body'   => $body,
					),
					$input
				);

			case 'note_export':
				return $this->client->request(
					array(
						'method' => 'GET',
						'path'   => $this->note_path( $input['note_id'] ) . '/export',
					)
				);

			case 'note_delete':
				return $this->write(
					array(
						'method' => 'DELETE',
						'path'   => $this->note_path( $input['note_id'] ),
						'body'   => array(
							'expected_version' => $input['expected_version'],
							'confirmation'     => $input['confirmation'],
						),
					),
					$input,
					'note_delete'
				);
		}

		throw new \LogicException( 'Note tool implementation is missing.' );
	}

	/**
	 * Selects the allowed fields from normalized input.
	 *
	 * @param array<string,mixed> $input Normalized tool input.
	 * @param array<int,string>   $names Allowed input field names.
	 * @return array<string,mixed> Selected fields.
	 */
	private function fields( array $input, array $names ): array {
		$fields = array();
		foreach ( $names as $name ) {
			if ( array_key_exists( $name, $input ) ) {
				$fields[ $name ] = $input[ $name ];
			}
		}
		return $fields;
	}

	/**
	 * Builds the path for a note ID validated by the catalog schema.
	 *
	 * @param mixed $note_id Positive note ID from normalized input.
	 * @return string Encoded note route.
	 */
	private function note_path( mixed $note_id ): string {
		return '/notes/' . rawurlencode( (string) $note_id );
	}

	/**
	 * Converts source payloads where the SDK collapsed a known empty object.
	 *
	 * @param mixed $sources Source list from normalized tool input.
	 * @return mixed Source list with empty root locator objects represented as objects.
	 */
	private function source_payload( mixed $sources ): mixed {
		if ( ! is_array( $sources ) ) {
			return $sources;
		}

		foreach ( $sources as &$source ) {
			if ( is_array( $source ) && array_key_exists( 'locator', $source ) && is_array( $source['locator'] ) && array() === $source['locator'] ) {
				// The MCP SDK decodes nested JSON objects as associative arrays,
				// so an empty locator object otherwise becomes a JSON list.
				$source['locator'] = new \stdClass();
			}
		}
		unset( $source );

		return $sources;
	}

	/**
	 * Executes a note mutation and adds a receipt derived from the saved note.
	 *
	 * @param array<string,mixed> $options Internal REST request options.
	 * @param array<string,mixed> $input Normalized tool input.
	 * @param string              $operation Note operation with specialized receipt fields.
	 *
	 * @return mixed Mutation result or preview.
	 */
	private function write( array $options, array $input, string $operation = '' ): mixed {
		$requested_dry_run = ! empty( $input['dry_run'] );
		$preview           = $this->client->isDryRun( $requested_dry_run );
		$result            = $this->client->mutate( $options, $requested_dry_run );
		if ( ! is_array( $result ) ) {
			return array(
				'result'    => $result,
				'persisted' => ! $preview,
			);
		}
		if ( $preview && is_string( $options['body']['content_base64'] ?? null ) && is_array( $result['would_execute']['body'] ?? null ) ) {
			$content_base64 = $options['body']['content_base64'];
			unset( $result['would_execute']['body']['content_base64'] );
			$result['would_execute']['omitted_fields']['content_base64'] = array(
				'encoded_characters' => strlen( $content_base64 ),
				'sha256'             => hash( 'sha256', $content_base64 ),
			);
		}
		if ( ! $preview && is_array( $result['note'] ?? null ) ) {
			$note = $result['note'];
			if ( array_key_exists( 'id', $note ) ) {
				$result['note_id'] = (int) $note['id'];
			}
			foreach ( array( 'version', 'scope', 'board_name', 'capture_id' ) as $receipt_field ) {
				if ( array_key_exists( $receipt_field, $note ) ) {
					$result[ $receipt_field ] = $note[ $receipt_field ];
				}
			}
		}
		if ( ! $preview && is_array( $result['asset'] ?? null ) && array_key_exists( 'id', $result['asset'] ) ) {
			$result['asset_id'] = (int) $result['asset']['id'];
		}
		if ( ! $preview && 'note_action_create' === $operation ) {
			$task = $result['task'] ?? null;
			if ( is_array( $task ) && array_key_exists( 'id', $task ) ) {
				$result['task_id'] = $task['id'];
			} elseif ( is_object( $task ) ) {
				$task_fields = get_object_vars( $task );
				if ( array_key_exists( 'id', $task_fields ) ) {
					$result['task_id'] = $task_fields['id'];
				}
			}
		}
		if ( ! $preview && 'note_delete' === $operation && array_key_exists( 'id', $result ) ) {
			$result['note_id'] = (int) $result['id'];
		}
		$result['persisted'] = ! $preview;
		return $result;
	}

	/**
	 * Converts accepted MCP note formats and enforces the converted size cap.
	 *
	 * @param mixed $content Note text supplied by the caller.
	 * @param mixed $format Format tag supplied by the caller.
	 * @param int   $maximum_length Maximum converted Unicode length.
	 *
	 * @return string HTML for the REST API.
	 * @throws \InvalidArgumentException When content is invalid or oversized.
	 */
	private function convert_content( mixed $content, mixed $format, int $maximum_length = 200000 ): string {
		if ( ! is_string( $content ) || ! mb_check_encoding( $content, 'UTF-8' ) || ! in_array( $format, array( 'markdown', 'html', 'plain' ), true ) ) {
			throw new \InvalidArgumentException( 'Invalid note content.' );
		}

		try {
			$converted = match ( $format ) {
				'markdown' => RichContent::markdownToHtml( $content ),
				'plain'    => RichContent::plainTextToHtml( $content ),
				'html'     => $content,
			};
		} catch ( \InvalidArgumentException ) {
			throw new \InvalidArgumentException( 'Invalid note content.' );
		}

		if ( mb_strlen( $converted, 'UTF-8' ) > $maximum_length ) {
			throw new \InvalidArgumentException( 'Invalid note content.' );
		}

		return $converted;
	}
}

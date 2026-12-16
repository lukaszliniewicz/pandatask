<?php
/**
 * Explicit manual orphan Note image collection.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Cli;

use Pandatask\Application\Note\NoteLifecycleService;

/** Defaults to preview and reports a bounded key cursor for subsequent batches. */
final class NoteGarbageCollectionCommand {
	/**
	 * Construct.
	 *
	 * @param ?NoteLifecycleService $service Lifecycle service.
	 */
	public function __construct( private ?NoteLifecycleService $service = null ) {
		$this->service = $service ?? new NoteLifecycleService();
	}

	/**
	 * Register the explicit command only in WP-CLI.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'pandatask notes-gc', $this );
		}
	}

	/**
	 * Preview orphan immutable images; use --write to delete unreferenced bytes.
	 *
	 * ## OPTIONS
	 *
	 * [--write]
	 * : Delete zero-reference candidates instead of previewing them.
	 *
	 * [--after=<key>]
	 * : Continue after the opaque key returned by a prior batch.
	 *
	 * [--limit=<count>]
	 * : Batch size from 1 to 1000. Default 100.
	 *
	 * @param array $args Positional arguments.
	 * @param array $assoc_args Explicit options.
	 * @return void
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$limit = $assoc_args['limit'] ?? '100';
		if ( ! is_scalar( $limit ) || ! ctype_digit( (string) $limit ) || (int) $limit < 1 || (int) $limit > 1000 ) {
			\WP_CLI::error( 'The batch limit must be between 1 and 1000.' );
			return;
		}
		$result = $this->service->collect_orphans( array_key_exists( 'write', $assoc_args ), (string) ( $assoc_args['after'] ?? '' ), (int) $limit );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
			return;
		}
		\WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}
}

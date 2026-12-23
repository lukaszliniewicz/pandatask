<?php
/**
 * Character set of the tables that keep ASCII identifiers beside UTF-8 text.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Persistence;

/**
 * Tells wpdb which character set the text in these tables has.
 *
 * WordPress treats a table with more than one character set as ASCII, and then
 * refuses every written-out query that contains another letter, so a search
 * for "żółw" failed. Naming the text columns' own character set keeps its check
 * for invalid text and lets valid text through.
 */
final class TextCharset {
	/** One text column of each table that also has ASCII columns. */
	private const TEXT_COLUMNS = array(
		'notes'          => 'content_text',
		'note_assets'    => 'alt',
		'note_actions'   => 'capture_hash',
		'capture_ingest' => 'manifest_json',
	);

	/**
	 * Whether wpdb is being asked, which asks this filter again.
	 *
	 * @var bool
	 */
	private static $asking = false;

	/**
	 * Hook into wpdb before the first query on these tables.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'pre_get_table_charset', array( self::class, 'filter' ), 10, 2 );
	}

	/**
	 * Answer for the mixed tables only.
	 *
	 * @param mixed $charset Answer of an earlier filter, or null.
	 * @param mixed $table   Full table name.
	 * @return mixed Character set of the table's text, or the value received.
	 */
	public static function filter( $charset, $table ) {
		global $wpdb;
		$prefix = strtolower( DatabaseContext::getDbPrefix() );
		$name   = strtolower( (string) $table );
		if ( null !== $charset || self::$asking || ! str_starts_with( $name, $prefix ) ) {
			return $charset;
		}
		$column = self::TEXT_COLUMNS[ substr( $name, strlen( $prefix ) ) ] ?? null;
		if ( null === $column ) {
			return $charset;
		}
		self::$asking = true;
		try {
			$text = $wpdb->get_col_charset( $table, $column );
		} finally {
			self::$asking = false;
		}
		return in_array( $text, array( 'utf8', 'utf8mb3', 'utf8mb4' ), true ) ? $text : $charset;
	}
}

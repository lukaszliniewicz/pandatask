<?php
/**
 * Builds one all-day calendar event (.ics) for a task.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Task;

use DateTimeImmutable;

/**
 * Builds one all-day calendar event (.ics) for a task.
 *
 * Task dates are plain calendar dates with no time of day, so every event
 * uses VALUE=DATE dates and the exclusive DTEND of the following day.
 */
final class TaskCalendarExportService {

	/**
	 * Build the calendar file body for a task, or null when the task has
	 * neither a start date nor a deadline to put in a calendar.
	 *
	 * A recurrence rule is emitted only for a series' current open
	 * occurrence while the series is active; every other export is one
	 * plain event. Stopping a series only marks it inactive and every
	 * occurrence keeps its own recurrence fields, so the task alone
	 * cannot say whether the series is still running: the caller passes
	 * the series row from pandat69_task_recurrence_series (id, active and
	 * current_task_id) for tasks linked to a series. Without that verified
	 * row (including a legacy recurring task the setup migration has not
	 * linked yet) the export is one plain event for this occurrence.
	 *
	 * @param mixed  $task Task record.
	 * @param string $task_url Link back to the task, when known.
	 * @param mixed  $series Series row for the task, when known.
	 * @return string|null
	 */
	public function build_calendar( $task, $task_url = '', $series = null ) {
		$start_date    = self::valid_date( self::field( $task, 'start_date' ) );
		$deadline_date = self::valid_date( self::field( $task, 'deadline' ) );

		if ( ! $start_date && ! $deadline_date ) {
			return null;
		}

		$dtstart_date = $start_date ? $start_date : $deadline_date;
		$dtend_base   = ( $deadline_date && $deadline_date >= $dtstart_date ) ? $deadline_date : $dtstart_date;

		$name = trim( (string) ( self::field( $task, 'name' ) ?? '' ) );
		if ( '' === $name ) {
			$name = __( 'Task', 'pandatask' );
		}

		$task_url = trim( (string) $task_url );
		$task_url = (string) preg_replace( '/[\r\n]+/', '', $task_url );

		$host = '';
		if ( '' !== $task_url ) {
			$parsed_url = wp_parse_url( $task_url );
			$host       = is_array( $parsed_url ) && isset( $parsed_url['host'] ) ? (string) $parsed_url['host'] : '';
		}
		if ( '' === $host ) {
			$host = 'pandatask.local';
		}

		$series_id     = (int) ( self::field( $task, 'recurrence_series_id' ) ?? 0 );
		$series_row_id = null !== $series ? (int) ( self::field( $series, 'id' ) ?? 0 ) : 0;
		$is_open       = self::is_open_occurrence( $task );
		// Only a verified series row can make this a recurring export: a
		// linked task with no row, and an unlinked legacy recurring task,
		// both stay one plain event.
		$recurring_export = $series_id > 0
			&& null !== $series
			&& ( 0 === $series_row_id || $series_row_id === $series_id )
			&& ! empty( self::field( $series, 'active' ) )
			&& (int) self::field( $series, 'current_task_id' ) === (int) self::field( $task, 'id' )
			&& $is_open;
		$recurrence_rule  = $recurring_export ? self::recurrence_rule( $task ) : null;

		// A recurring export carries the series UID, so re-importing a
		// later occurrence updates the same calendar event instead of
		// adding an overlapping series. A plain event keeps the
		// per-task UID.
		$uid_subject = ( $series_id > 0 && null !== $recurrence_rule )
			? 'pandatask-recurrence-series-' . $series_id
			: 'pandatask-task-' . (int) self::field( $task, 'id' );

		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Pandatask//Calendar Export//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:' . $uid_subject . '@' . $host,
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
			'DTSTART;VALUE=DATE:' . str_replace( '-', '', $dtstart_date ),
			'DTEND;VALUE=DATE:' . str_replace( '-', '', self::add_days( $dtend_base, 1 ) ),
			'SUMMARY:' . self::escape_text( $name ),
		);

		$description = self::plain_text_description( self::field( $task, 'description' ) );
		if ( '' !== $description ) {
			$lines[] = 'DESCRIPTION:' . self::escape_text( $description );
		}

		if ( '' !== $task_url ) {
			$lines[] = 'URL:' . $task_url;
		}

		if ( null !== $recurrence_rule ) {
			$lines[] = 'RRULE:' . $recurrence_rule;
		}

		$lines[] = 'END:VEVENT';
		$lines[] = 'END:VCALENDAR';

		$folded = array_map( static fn ( $line ) => self::fold_line( $line ), $lines );

		return implode( "\r\n", $folded ) . "\r\n";
	}

	/**
	 * Convert a stored HTML description to plain text, keeping paragraph,
	 * list and line breaks. This mirrors the conversion the Google Calendar
	 * link uses, so both exports read the same.
	 *
	 * @param mixed $description Stored task description.
	 * @return string
	 */
	public static function plain_text_description( $description ) {
		$html = (string) ( $description ?? '' );

		if ( '' === trim( $html ) ) {
			return '';
		}

		// Diagrams keep their label, as in notification excerpts, instead of
		// leaking Mermaid source into a calendar description.
		$html = (string) preg_replace_callback(
			'/<figure\b[^>]*class=(?:"[^"]*\b(?:pandat69|iarf)-mermaid\b[^"]*"|\'[^\']*\b(?:pandat69|iarf)-mermaid\b[^\']*\')[^>]*>[\s\S]*?<\/figure>/i',
			static function ( $matches ) {
				$title = '';
				if ( preg_match( '/<[^>]*class=(?:"[^"]*\b(?:pandat69|iarf)-mermaid-title\b[^"]*"|\'[^\']*\b(?:pandat69|iarf)-mermaid-title\b[^\']*\')[^>]*>([\s\S]*?)<\//i', $matches[0], $title_match ) ) {
					$title = trim( wp_strip_all_tags( html_entity_decode( $title_match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
				}

				return "\n" . ( '' !== $title
					? sprintf(
						/* translators: %s: diagram title. */
						__( '[Diagram: %s]', 'pandatask' ),
						$title
					)
					: __( '[Diagram]', 'pandatask' ) ) . "\n";
			},
			$html
		);

		$html = (string) preg_replace( '/<br\b[^>]*>/i', "\n", $html );
		$html = (string) preg_replace( '/<\/(?:td|th)\s*>/i', ' ', $html );
		$html = (string) preg_replace( '/<li\b[^>]*>/i', "\n- ", $html );
		$html = (string) preg_replace( '/<\/(?:p|h[1-6]|div|blockquote|pre|ul|ol|figure|figcaption|tr)\s*>/i', "\n", $html );

		$text = wp_strip_all_tags( $html );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( "\xC2\xA0", ' ', $text );
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );

		$lines = array_map(
			static fn ( $line ) => trim( (string) preg_replace( '/[ \t]+/', ' ', $line ) ),
			explode( "\n", $text )
		);

		$text = implode( "\n", $lines );
		$text = (string) preg_replace( '/\n{2,}/', "\n", $text );

		return trim( $text );
	}

	/**
	 * Whether a task occurrence is still open: not completed and not
	 * archived. Completed occurrences keep their recurrence fields, so
	 * this check is what stops a past occurrence exporting as a series.
	 *
	 * @param mixed $task Task record.
	 * @return bool
	 */
	private static function is_open_occurrence( $task ) {
		$status = strtolower( trim( (string) ( self::field( $task, 'status' ) ?? '' ) ) );

		return 'done' !== $status && empty( self::field( $task, 'archived' ) );
	}

	/**
	 * Build the RRULE value for a recurring task, or null when the task
	 * does not recur or its rule cannot be represented. Callers gate this
	 * on the series still running; see build_calendar().
	 *
	 * @param mixed $task Task record.
	 * @return string|null
	 */
	private static function recurrence_rule( $task ) {
		if ( empty( self::field( $task, 'is_recurring' ) ) ) {
			return null;
		}

		$frequency = strtolower( trim( (string) ( self::field( $task, 'recurrence_frequency' ) ?? '' ) ) );
		if ( '' === $frequency ) {
			return null;
		}

		$parsed_interval = filter_var( self::field( $task, 'recurrence_interval' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$interval        = false === $parsed_interval ? 1 : (int) $parsed_interval;
		$weekday_codes   = array(
			1 => 'MO',
			2 => 'TU',
			3 => 'WE',
			4 => 'TH',
			5 => 'FR',
			6 => 'SA',
			7 => 'SU',
		);
		$days            = self::recurrence_weekdays( self::field( $task, 'recurrence_days' ) );

		$parts       = array();
		$month_week  = '';
		$month_weeks = array();
		switch ( $frequency ) {
			case 'weekly':
				$parts[] = 'FREQ=WEEKLY';
				break;
			case 'bi-weekly':
				// Legacy alias for a weekly rule with an interval of two.
				$parts[]  = 'FREQ=WEEKLY';
				$interval = 2;
				break;
			case 'custom_weekly':
				if ( empty( $days ) ) {
					return null;
				}
				$parts[] = 'FREQ=WEEKLY';
				break;
			case 'monthly':
				$parts[] = 'FREQ=MONTHLY';
				break;
			case 'monthly_weekday':
				if ( empty( $days ) ) {
					return null;
				}
				$month_weeks = array(
					'first'  => '1',
					'second' => '2',
					'third'  => '3',
					'fourth' => '4',
					'last'   => '-1',
				);
				$month_week  = strtolower( trim( (string) ( self::field( $task, 'recurrence_month_week' ) ?? '' ) ) );
				if ( ! isset( $month_weeks[ $month_week ] ) ) {
					return null;
				}
				$parts[] = 'FREQ=MONTHLY';
				break;
			default:
				return null;
		}

		$parts[] = 'INTERVAL=' . $interval;

		if ( 'custom_weekly' === $frequency ) {
			$parts[] = 'BYDAY=' . implode( ',', array_map( static fn ( $day ) => $weekday_codes[ $day ], $days ) );
		} elseif ( 'monthly' === $frequency ) {
			$anchor_day = filter_var(
				self::field( $task, 'recurrence_anchor_day' ),
				FILTER_VALIDATE_INT,
				array(
					'options' => array(
						'min_range' => 1,
						'max_range' => 31,
					),
				)
			);
			if ( false !== $anchor_day ) {
				$anchor_day = (int) $anchor_day;
				if ( $anchor_day > 28 ) {
					// Pandatask clamps monthly recurrence to the month end
					// (RecurrenceCalculator), which a plain BYMONTHDAY cannot
					// express: it would skip short months. Taking the last
					// of every day from the 28th to the anchor gives the
					// anchor day where it exists and the month's last day
					// where it does not.
					$parts[] = 'BYMONTHDAY=' . implode( ',', range( 28, $anchor_day ) );
					$parts[] = 'BYSETPOS=-1';
				} else {
					$parts[] = 'BYMONTHDAY=' . $anchor_day;
				}
			}
		} elseif ( 'monthly_weekday' === $frequency ) {
			$parts[] = 'BYDAY=' . $month_weeks[ $month_week ] . $weekday_codes[ $days[0] ];
		}

		$ends_on = self::valid_date( self::field( $task, 'recurrence_ends_on' ) );
		if ( $ends_on ) {
			$parts[] = 'UNTIL=' . str_replace( '-', '', $ends_on );
		}

		return implode( ';', $parts );
	}

	/**
	 * Escape calendar text per RFC 5545: backslashes, semicolons and
	 * commas are escaped, and line breaks become the two characters \n.
	 *
	 * @param string $text Plain text value.
	 * @return string
	 */
	private static function escape_text( $text ) {
		return strtr(
			(string) $text,
			array(
				'\\'   => '\\\\',
				';'    => '\;',
				','    => '\,',
				"\r\n" => '\n',
				"\n"   => '\n',
				"\r"   => '\n',
			)
		);
	}

	/**
	 * Fold one content line to at most 75 octets per RFC 5545, with
	 * continuation lines starting with a single space. Multi-byte
	 * characters are never split across a fold.
	 *
	 * @param string $line One logical content line.
	 * @return string
	 */
	private static function fold_line( $line ) {
		$line   = (string) $line;
		$output = '';
		$first  = true;

		while ( '' !== $line ) {
			$limit = $first ? 75 : 74;
			if ( strlen( $line ) <= $limit ) {
				$chunk = $line;
				$line  = '';
			} else {
				$cut = $limit;
				while ( $cut > 0 && ( ord( $line[ $cut ] ) & 0xC0 ) === 0x80 ) {
					--$cut;
				}
				if ( 0 === $cut ) {
					$cut = $limit;
				}
				$chunk = substr( $line, 0, $cut );
				$line  = substr( $line, $cut );
			}
			$output .= ( $first ? '' : "\r\n " ) . $chunk;
			$first   = false;
		}

		return $output;
	}

	/**
	 * Read a field from a task object or array.
	 *
	 * @param mixed  $task Task record.
	 * @param string $name Field name.
	 * @return mixed
	 */
	private static function field( $task, $name ) {
		if ( is_array( $task ) ) {
			return $task[ $name ] ?? null;
		}
		if ( is_object( $task ) ) {
			return $task->{$name} ?? null;
		}

		return null;
	}

	/**
	 * Return a canonical YYYY-MM-DD date, or null for anything else.
	 *
	 * @param mixed $value Candidate date.
	 * @return string|null
	 */
	private static function valid_date( $value ) {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = trim( $value );
		if ( 1 !== preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $matches ) ) {
			return null;
		}
		if ( ! checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * Add whole days to a YYYY-MM-DD date.
	 *
	 * @param string $date Date in YYYY-MM-DD form.
	 * @param int    $days Days to add.
	 * @return string
	 */
	private static function add_days( $date, $days ) {
		return ( new DateTimeImmutable( $date ) )->modify( '+' . (int) $days . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * Parse recurrence weekdays (ISO 1 to 7) from a string or a list.
	 *
	 * @param mixed $value Stored recurrence_days value.
	 * @return array<int>
	 */
	private static function recurrence_weekdays( $value ) {
		$values = array();
		if ( is_array( $value ) ) {
			$values = $value;
		} elseif ( is_string( $value ) && '' !== trim( $value ) ) {
			$values = explode( ',', $value );
		}

		$days = array();
		foreach ( $values as $candidate ) {
			$day = filter_var(
				trim( (string) $candidate ),
				FILTER_VALIDATE_INT,
				array(
					'options' => array(
						'min_range' => 1,
						'max_range' => 7,
					),
				)
			);
			if ( false !== $day ) {
				$days[] = (int) $day;
			}
		}
		$days = array_values( array_unique( $days ) );
		sort( $days );

		return $days;
	}
}

<?php

namespace Pandatask\Application\Security;

final class PublicBugSubmissionPolicy {

    const RATE_LIMIT_WINDOW = 10 * MINUTE_IN_SECONDS;

    const RATE_LIMIT_MAX_SUBMISSIONS = 5;

	const LOGGED_IN_RATE_LIMIT_MAX_SUBMISSIONS = 20;

    public function canSubmit( $board_name, $task_type, $is_logged_in ) {
        $settings = $this->getSettings();
        $visibility = $settings['visibility'];

        if ( 'bug' !== $task_type || empty( $settings['board'] ) || $settings['board'] !== $board_name ) {
            return false;
        }

        if ( $is_logged_in ) {
            return 'both' === $visibility || 'logged_in' === $visibility;
        }

        return 'both' === $visibility || 'logged_out' === $visibility;
    }

    public function getConfiguredAssigneeId() {
        $settings = $this->getSettings();

        return absint( $settings['assignee'] ?? 0 );
    }

	/**
	 * Consume one submission from the caller's budget.
	 *
	 * Anonymous submissions are limited by address (salted and hashed before
	 * it is used as a transient key); logged-in submissions are limited per
	 * account. The address is REMOTE_ADDR only: proxy headers are not
	 * trusted here, because anyone who can reach the origin server directly
	 * can forge them. A site behind Cloudflare must restore the real
	 * visitor address at the server level before enabling logged-out
	 * reporting, or every visitor shares one budget. The counter is
	 * incremented atomically so concurrent submissions cannot all read the
	 * same count and slip past the limit (E-17, R-04).
	 *
	 * @return bool|\WP_Error True when the submission may proceed.
	 */
	public function consume_submission_budget() {
		$window = max( MINUTE_IN_SECONDS, (int) apply_filters( 'pandatask_public_bug_rate_window', self::RATE_LIMIT_WINDOW ) );

		if ( is_user_logged_in() ) {
			$user_id = get_current_user_id();

			if ( $user_id > 0 ) {
				$maximum = max( 1, (int) apply_filters( 'pandatask_public_bug_logged_in_rate_limit', self::LOGGED_IN_RATE_LIMIT_MAX_SUBMISSIONS ) );
				$count   = $this->increment_submission_counter( 'pandatask_public_bug_user_' . $user_id, $window );

				if ( false === $count ) {
					return $this->counter_unavailable_error();
				}

				if ( $count > $maximum ) {
					return new \WP_Error(
						'pandatask_rate_limited',
						__( 'Too many bug reports were submitted. Please try again later.', 'pandatask' ),
						array(
							'status'      => 429,
							'retry_after' => $window,
						),
					);
				}

				return true;
			}
		}

		$remote_address = isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';

		if ( '' === $remote_address ) {
			return new \WP_Error(
				'pandatask_rate_limited',
				__( 'Unable to verify this anonymous submission. Please try again after signing in.', 'pandatask' ),
				array(
					'status' => 429,
				),
			);
		}

		$key     = 'pandatask_public_bug_' . hash_hmac( 'sha256', $remote_address, wp_salt( 'auth' ) );
		$maximum = max( 1, (int) apply_filters( 'pandatask_public_bug_rate_limit', self::RATE_LIMIT_MAX_SUBMISSIONS ) );
		$count   = $this->increment_submission_counter( $key, $window );

		if ( false === $count ) {
			return $this->counter_unavailable_error();
		}

		if ( $count > $maximum ) {
			return new \WP_Error(
				'pandatask_rate_limited',
				__( 'Too many bug reports were submitted from this address. Please try again later.', 'pandatask' ),
				array(
					'status'      => 429,
					'retry_after' => $window,
				),
			);
		}

		return true;
	}

	/**
	 * Kept for existing callers; budgets now apply to logged-in accounts too.
	 *
	 * @return bool|\WP_Error True when the submission may proceed.
	 */
	public function consumeAnonymousSubmissionBudget() {
		return $this->consume_submission_budget();
	}

	/**
	 * Error used when the submission counter cannot be updated.
	 *
	 * @return \WP_Error Fail-closed rate-limit error.
	 */
	private function counter_unavailable_error() {
		return new \WP_Error(
			'pandatask_rate_limited',
			__( 'Unable to verify this submission. Please try again later.', 'pandatask' ),
			array(
				'status' => 429,
			),
		);
	}

	/**
	 * Atomically increment the submission counter for one window.
	 *
	 * WordPress has no `add_transient()`. Without a persistent object
	 * cache the counter is a transient option row. It is created with
	 * one prepared `INSERT IGNORE` that fails atomically on the unique
	 * option_name key when the row already exists: `add_option` cannot
	 * be used, because it checks `get_option` (and the notoptions
	 * cache) first and then upserts, so concurrent first submissions
	 * that all pass the check would each overwrite the count with 1
	 * and pass. Later submissions increment the row in a single
	 * prepared UPDATE and read back the new value with LAST_INSERT_ID,
	 * so there is no read-modify-write race either. The direct writes
	 * bypass the options cache, so its entries for both rows are
	 * cleared before `get_transient` is consulted: that call is only
	 * for expiry (it removes an expired row pair and reports a miss,
	 * so a stale row cannot keep incrementing), and its value is never
	 * used as the count, because a concurrent reader may see a stale
	 * one.
	 *
	 * With a persistent object cache the transient lives in the cache
	 * instead of the options table, so the row is created with
	 * `wp_cache_add` (in the transient group, with the window as its
	 * expiry) and later submissions use `wp_cache_incr`, which keeps
	 * that expiry. Writing option rows there would count submissions
	 * in a store a cached site never reads for transients.
	 *
	 * @param string $key Transient key for this submitter.
	 * @param int    $window Window length in seconds.
	 * @return int|false The new count, or false when it cannot be updated.
	 */
	private function increment_submission_counter( $key, $window ) {
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			if ( function_exists( 'wp_cache_add' ) && function_exists( 'wp_cache_incr' ) ) {
				for ( $attempt = 0; $attempt < 3; $attempt++ ) {
					if ( wp_cache_add( $key, 1, 'transient', $window ) ) {
						return 1;
					}

					$count = wp_cache_incr( $key, 1, 'transient' );

					if ( false !== $count ) {
						return (int) $count;
					}

					// The entry expired between the add and the increment: retry the add.
				}

				return false;
			}
		}

		global $wpdb;

		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) ) {
			$transient_row = '_transient_' . $key;
			$timeout_row   = '_transient_timeout_' . $key;

			for ( $attempt = 0; $attempt < 3; $attempt++ ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Creation must fail atomically on the unique option_name key; add_option would overwrite a concurrent creator's count with 1.
				$created = $wpdb->query(
					$wpdb->prepare(
						"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'off')",
						$transient_row
					)
				);

				if ( 1 === (int) $created ) {
					$this->set_counter_timeout( $timeout_row, $window );
					$this->clear_option_cache_entries( array( $transient_row, $timeout_row ) );
					return 1;
				}

				// The row already exists (or the insert failed). Drop any
				// cached options view of it before the expiry check, so
				// get_transient cannot be misled into seeing a miss.
				$this->clear_option_cache_entries( array( $transient_row, $timeout_row ) );

				if ( function_exists( 'get_transient' ) && false === get_transient( $key ) ) {
					// Missing or expired: the expired row pair has been
					// removed, so the next attempt creates the counter.
					continue;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The increment itself must be one atomic statement; caching it would reintroduce the race.
				$updated = $wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->options} SET option_value = LAST_INSERT_ID(option_value + 1) WHERE option_name = %s",
						$transient_row
					)
				);

				if ( 1 === (int) $updated ) {
					return (int) $wpdb->insert_id;
				}

				// The row expired or was removed between the check and the update: retry.
			}

			return false;
		}

		if ( function_exists( 'wp_cache_add' ) && function_exists( 'wp_cache_incr' ) ) {
			if ( wp_cache_add( $key, 1, 'transient', $window ) ) {
				return 1;
			}

			$count = wp_cache_incr( $key, 1, 'transient' );

			return false === $count ? false : (int) $count;
		}

		return false;
	}

	/**
	 * Set the expiry row for a newly created counter, without autoloading it.
	 *
	 * @param string $timeout_row Transient timeout option name.
	 * @param int    $window Window length in seconds.
	 */
	private function set_counter_timeout( $timeout_row, $window ) {
		$expires = time() + $window;

		global $wpdb;

		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The timeout row belongs to the counter row just created by direct SQL, so it is written the same way, as one upsert.
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
					$timeout_row,
					(string) $expires
				)
			);
			return;
		}

		if ( function_exists( 'add_option' ) && add_option( $timeout_row, $expires, '', false ) ) {
			return;
		}

		if ( function_exists( 'update_option' ) ) {
			update_option( $timeout_row, $expires, false );
		}
	}

	/**
	 * Drop cached option entries for rows written by direct SQL above.
	 *
	 * Direct inserts and updates bypass the options cache, which may
	 * still say a row is missing (notoptions) or hold its old value.
	 *
	 * @param string[] $option_names Option names to clear.
	 */
	private function clear_option_cache_entries( $option_names ) {
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			return;
		}

		foreach ( $option_names as $option_name ) {
			wp_cache_delete( $option_name, 'options' );
		}
	}

    private function getSettings() {
        $settings = get_option( 'pandatask_bug_tracker_settings', array() );

        if ( ! is_array( $settings ) ) {
            $settings = array();
        }

        $default_visibility = ! empty( $settings['enable'] ) ? 'logged_in' : 'off';
        $visibility = $settings['visibility'] ?? $default_visibility;

        if ( ! in_array( $visibility, array( 'off', 'logged_in', 'logged_out', 'both' ), true ) ) {
            $visibility = 'off';
        }

        return array(
            'visibility' => $visibility,
            'board'      => isset( $settings['board'] ) ? sanitize_key( $settings['board'] ) : '',
            'assignee'   => absint( $settings['assignee'] ?? 0 ),
        );
    }
}

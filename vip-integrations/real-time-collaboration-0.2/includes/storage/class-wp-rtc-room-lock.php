<?php
/**
 * Core-style advisory room lock.
 *
 * @package WPRealTimeCollaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_RTC_Room_Lock' ) ) {
	/**
	 * A per-room advisory lock built the way WordPress Core builds locks.
	 *
	 * The primitive is the WP_Upgrader::create_lock() pattern: an atomic
	 * `INSERT IGNORE` of an options row claims the lock, a TTL lets a
	 * crashed holder's claim expire, and release deletes the row. This
	 * replaces MySQL GET_LOCK deliberately: GET_LOCK is connection-scoped
	 * and quietly loses mutual exclusion under connection pooling or
	 * multiplexing, under read/write-splitting drop-ins (`SELECT
	 * GET_LOCK(...)` pattern-matches as a read and can land on a replica),
	 * on multi-primary clusters (user locks are node-local), and on SQLite
	 * builds (the function does not exist). Options-row INSERTs are writes,
	 * so every topology routes them to the primary, and the SQLite
	 * integration supports INSERT IGNORE (Core's upgrader lock depends on
	 * it).
	 *
	 * All access is direct $wpdb — never get_option()/update_option() — so
	 * external object caches cannot serve a stale view of the lock row.
	 */
	class WP_RTC_Room_Lock {

		/**
		 * Seconds after which a held lock is treated as abandoned. Holders
		 * do millisecond-scale work; this only covers a crashed worker.
		 */
		const TTL_SECONDS = 30;

		/**
		 * Base milliseconds to sleep between claim attempts (jitter added).
		 * Holders do millisecond-scale work, so the spin must be fine-grained
		 * or waiters pay far more than the actual hold time; each probe is a
		 * primary-key options lookup, cheap even at this cadence.
		 */
		const RETRY_SLEEP_MS = 5;

		/**
		 * A resolved substitute backend, null for the built-in options
		 * implementation, or false while unresolved.
		 *
		 * @var WP_RTC_Lock_Backend|null|false
		 */
		private static $backend = false;

		/**
		 * Resolves the lock backend once per request.
		 *
		 * @return WP_RTC_Lock_Backend|null Substitute backend, or null for
		 *                                   the built-in implementation.
		 */
		private static function backend(): ?WP_RTC_Lock_Backend {
			if ( false === self::$backend ) {
				/**
				 * Filters the room-lock backend, so a drop-in plugin can
				 * hold these locks somewhere other than the options table
				 * (memcached, Redis). Return a WP_RTC_Lock_Backend; its
				 * contract is documented on the interface.
				 *
				 * @since 0.4.0
				 *
				 * @param WP_RTC_Lock_Backend|null $backend Substitute
				 *        backend, or null for the options-table default.
				 */
				$backend       = apply_filters( 'wp_rtc_lock_backend', null );
				self::$backend = $backend instanceof WP_RTC_Lock_Backend ? $backend : null;
			}
			return self::$backend;
		}

		/**
		 * Clears the resolved backend. Test use only.
		 *
		 * @return void
		 */
		public static function reset_backend_for_testing(): void {
			self::$backend = false;
		}

		/**
		 * The name of the lock that guards one room's stored rows.
		 * Everything that changes those rows takes it: a commit, the
		 * making of the room's first document, and a reset. It carries the
		 * table prefix, so sites that share a database do not share
		 * locks, and a hash keeps its length bounded.
		 *
		 * @since 0.0.3
		 *
		 * @global wpdb $wpdb WordPress database abstraction object.
		 *
		 * @param string $room Room identifier.
		 * @return string Lock name.
		 */
		public static function name_for_room( string $room ): string {
			global $wpdb;

			return $wpdb->prefix . 'sync_ingest_' . md5( $room );
		}

		/**
		 * Runs a piece of work while holding a room's lock.
		 *
		 * The lock cannot be taken twice, also not by one process. A
		 * caller that already holds the room's lock must not use this.
		 *
		 * @since 0.0.3
		 *
		 * @param string   $room         Room identifier.
		 * @param callable $work         The work. Its result is returned.
		 * @param float    $wait_seconds How long to wait for the lock.
		 * @return mixed|WP_Error The work's result, or the lock's error
		 *                        when it was not free in time. The work
		 *                        did not run then.
		 */
		public static function run_for_room( string $room, callable $work, float $wait_seconds = 5.0 ) {
			$name  = self::name_for_room( $room );
			$token = self::acquire( $name, $wait_seconds );
			if ( is_wp_error( $token ) ) {
				return $token;
			}
			try {
				return $work();
			} finally {
				self::release( $name, $token );
			}
		}

		/**
		 * Attempts to acquire the named lock within the wait budget.
		 *
		 * @global wpdb $wpdb WordPress database abstraction object.
		 *
		 * @param string $name         Lock option name.
		 * @param float  $wait_seconds Wait budget in seconds; 0 means one
		 *                             non-blocking attempt.
		 * @return string|WP_Error Holder token on success, retryable
		 *                         rest_sync_room_busy (503) otherwise.
		 */
		public static function acquire( string $name, float $wait_seconds = 5.0 ) {
			global $wpdb;

			/**
			 * Limits lock waits. The socket daemon uses zero to keep serving peers.
			 *
			 * @since 0.0.3
			 * @param float $wait_seconds Maximum wait in seconds.
			 * @param string $name Lock name.
			 */
			$wait_seconds = max( 0.0, (float) apply_filters( 'wp_rtc_room_lock_wait_seconds', $wait_seconds, $name ) );

			$backend = self::backend();
			if ( null !== $backend ) {
				return $backend->acquire( $name, $wait_seconds );
			}

			$token    = sprintf( '%.6F:%s', microtime( true ), wp_generate_password( 12, false ) );
			$deadline = microtime( true ) + $wait_seconds;

			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotSimple -- Atomic lock claim; deliberately bypasses the options cache.
				$claimed = $wpdb->query(
					$wpdb->prepare(
						"INSERT IGNORE INTO `{$wpdb->options}` ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'no' ) /* LOCK */", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotSimple
						$name,
						$token
					)
				);
				if ( $claimed ) {
					return $token;
				}

				/*
				 * Held. Expire an abandoned holder by compare-and-swap so two
				 * waiters cannot both take the same stale lock over.
				 */
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotSimple -- Deliberately bypasses the options cache.
				$existing = $wpdb->get_var(
					$wpdb->prepare( "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $name ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotSimple
				);
				if ( is_string( $existing ) && '' !== $existing && microtime( true ) - (float) $existing > self::TTL_SECONDS ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotSimple -- CAS takeover of an abandoned lock.
					$taken = $wpdb->query(
						$wpdb->prepare( "UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s AND option_value = %s", $token, $name, $existing ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotSimple
					);
					if ( $taken ) {
						return $token;
					}
				}

				if ( microtime( true ) >= $deadline ) {
					break;
				}
				usleep( 1000 * ( self::RETRY_SLEEP_MS + wp_rand( 0, self::RETRY_SLEEP_MS ) ) );
			} while ( true );

			return new WP_Error(
				'rest_sync_room_busy',
				__( 'The room is busy processing another request. Retry shortly.', 'real-time-collaboration' ),
				array( 'status' => 503 )
			);
		}

		/**
		 * Releases a held lock. Token-checked: a lock taken over after this
		 * holder's TTL expiry is not disturbed.
		 *
		 * @global wpdb $wpdb WordPress database abstraction object.
		 *
		 * @param string $name  Lock option name.
		 * @param string $token Token returned by acquire().
		 * @return void
		 */
		public static function release( string $name, string $token ): void {
			global $wpdb;

			if ( '' === $token ) {
				return;
			}
			$backend = self::backend();
			if ( null !== $backend ) {
				$backend->release( $name, $token );
				return;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotSimple -- Token-checked lock release.
			$wpdb->query(
				$wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE option_name = %s AND option_value = %s", $name, $token ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotSimple
			);
		}
	}
}

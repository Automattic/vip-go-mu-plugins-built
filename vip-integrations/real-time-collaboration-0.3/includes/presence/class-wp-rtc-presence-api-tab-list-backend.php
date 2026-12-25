<?php
/**
 * WP_RTC_Presence_API_Tab_List_Backend class
 *
 * @package WPRealTimeCollaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_RTC_Presence_API_Tab_List_Backend' ) ) {

	/**
	 * Keeps each tab as its own `wp-rtctab-` row in the Presence API table.
	 *
	 * @since 0.0.3
	 */
	final class WP_RTC_Presence_API_Tab_List_Backend implements WP_RTC_Tab_List_Backend {
		/**
		 * Client id prefix, distinct from awareness's `wp-rtc-`.
		 *
		 * @since 0.0.3
		 * @var string
		 */
		const CLIENT_PREFIX = 'wp-rtctab-';

		/**
		 * Whether the Presence API can hold the list.
		 *
		 * @since 0.0.3
		 *
		 * @return bool Whether this backend can serve.
		 */
		public static function is_available(): bool {
			return WP_RTC_Presence_API_Awareness_Backend::is_available();
		}

		/**
		 * Every live tab in a room.
		 *
		 * @since 0.0.3
		 *
		 * @param string $room    Room identifier.
		 * @param int    $timeout Seconds before a tab is gone.
		 * @return array<string, array<string, mixed>> token => tab.
		 */
		public function tabs( string $room, int $timeout ): array {
			$tabs = array();

			$rows = self::takes_args()
				? wp_get_presence(
					$room,
					array(
						'timeout'       => $timeout,
						'client_prefix' => self::CLIENT_PREFIX,
					)
				)
				: wp_get_presence( $room, $timeout, self::CLIENT_PREFIX );

			foreach ( $rows as $row ) {
				$client_id = (string) $row->client_id;
				// Presence API versions before 0.7.0 ignore the prefix argument.
				if ( ! str_starts_with( $client_id, self::CLIENT_PREFIX ) ) {
					continue;
				}

				$tabs[ substr( $client_id, strlen( self::CLIENT_PREFIX ) ) ] = array(
					'state'      => is_array( $row->data ) ? $row->data : array(),
					'updated_at' => (int) strtotime( $row->date_gmt . ' UTC' ),
					'user_id'    => (int) $row->user_id,
				);
			}

			return $tabs;
		}

		/**
		 * Records one tab, stamped now.
		 *
		 * @since 0.0.3
		 *
		 * @param string               $room    Room identifier.
		 * @param string               $token   The tab's token.
		 * @param array<string, mixed> $state   What the caller keeps for the tab.
		 * @param int                  $user_id The tab's user.
		 * @param int                  $timeout Seconds before the tab is gone.
		 * @return void
		 */
		public function put( string $room, string $token, array $state, int $user_id, int $timeout ): void {
			// An explicit date is never skipped as too recent; the lifetime
			// outlasts the site's default, which can be shorter than $timeout.
			$date_gmt = gmdate( 'Y-m-d H:i:s' );
			if ( self::takes_args() ) {
				wp_set_presence(
					$room,
					self::CLIENT_PREFIX . $token,
					$state,
					array(
						'user_id'    => $user_id,
						'date_gmt'   => $date_gmt,
						'expires_in' => $timeout,
					)
				);
			} else {
				wp_set_presence( $room, self::CLIENT_PREFIX . $token, $state, $user_id, $date_gmt, $timeout );
			}
		}

		/**
		 * Removes one tab.
		 *
		 * @since 0.0.3
		 *
		 * @param string $room  Room identifier.
		 * @param string $token The tab's token.
		 * @return void
		 */
		public function forget( string $room, string $token ): void {
			wp_remove_presence( $room, self::CLIENT_PREFIX . $token );
		}

		/**
		 * Whether the Presence API takes its optional arguments as an `$args` array, as it does from 0.17.0.
		 *
		 * Older versions read an array there as a user ID, so they keep the positional form.
		 *
		 * @since 0.0.3
		 *
		 * @return bool
		 */
		private static function takes_args(): bool {
			return defined( 'WP_PRESENCE_VERSION' ) && version_compare( WP_PRESENCE_VERSION, '0.17.0', '>=' );
		}
	}
}

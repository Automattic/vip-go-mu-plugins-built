<?php
/**
 * WP_WebSocket_Sync_Transport class
 *
 * @package gutenberg
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_WebSocket_Sync_Transport' ) ) {

	/**
	 * The WebSocket transport's WEB-PROCESS half: the part that runs on
	 * ordinary requests. It reports the socket URL for the client
	 * announcement. The socket itself is served by a separate long-running
	 * daemon (WP_WebSocket_Sync_Server, started via
	 * `wp collaboration sync-server`), which drives rooms through the same
	 * engine seam as the REST transports.
	 *
	 * Because the transport is out-of-band, it registers no /updates-style
	 * route. Selecting it (the single config
	 * value = 'websocket') announces the socket URL to the client, which then
	 * connects to the daemon.
	 *
	 * @since 7.2.0
	 * @access private
	 */
	class WP_WebSocket_Sync_Transport implements WP_RTC_Transport {
		/**
		 * Transport slug (matches the client provider registration).
		 *
		 * @since 7.2.0
		 * @var string
		 */
		const TRANSPORT_SLUG = 'websocket';

		/**
		 * Transport protocol version.
		 *
		 * @since 7.2.0
		 * @var int
		 */
		const TRANSPORT_PROTOCOL = 1;

		/**
		 * Constructor. Storage and the engine registry are accepted for a
		 * uniform transport signature; the socket daemon (not this web-process
		 * half) drives them.
		 *
		 * @since 7.2.0
		 *
		 * @param WP_RTC_Storage         $storage Storage backend (unused here).
		 * @param WP_RTC_Engine_Registry $engines Engine registry (unused here).
		 */
		public function __construct( WP_RTC_Storage $storage, WP_RTC_Engine_Registry $engines ) {
			unset( $storage, $engines );
		}

		/**
		 * The transport slug.
		 *
		 * @since 7.2.0
		 *
		 * @return string Slug.
		 */
		public function get_slug(): string {
			return self::TRANSPORT_SLUG;
		}

		/**
		 * The transport protocol version.
		 *
		 * @since 7.2.0
		 *
		 * @return int Protocol version.
		 */
		public function get_protocol_version(): int {
			return self::TRANSPORT_PROTOCOL;
		}

		/**
		 * The WebSocket transport registers no REST routes.
		 *
		 * @since 7.2.0
		 *
		 * @return void
		 */
		public function register_routes(): void {
		}

		/**
		 * Whether the site says where its sync daemon is: the "WebSocket
		 * transport server" setting holds an address, or the host or port
		 * constant is defined, or code answers the `wp_rtc_websocket_url`
		 * filter.
		 *
		 * WebSocket is the default transport, and most sites run no
		 * daemon. Without an address the browser gets none and polls. The address that
		 * `get_socket_url()` falls back to (`127.0.0.1:8787`) only suits a
		 * browser on the server itself, so it does not count.
		 *
		 * @since 0.0.3
		 *
		 * @return bool Whether a daemon address is set.
		 */
		public static function has_socket_address(): bool {
			if ( class_exists( 'WP_RTC_Settings' ) && '' !== WP_RTC_Settings::websocket_url() ) {
				return true;
			}

			return defined( 'WP_RTC_WEBSOCKET_HOST' ) || defined( 'WP_RTC_WEBSOCKET_PORT' ) || (bool) has_filter( 'wp_rtc_websocket_url' );
		}

		/**
		 * The socket URL the client should connect to: the "WebSocket URL"
		 * setting (Settings → Collaboration) when one is entered, else a
		 * `ws://` URL on the configured host/port. The
		 * `wp_rtc_websocket_url` filter applies last, for hosts that set
		 * it in code.
		 *
		 * @since 7.2.0
		 * @since 0.0.1 Reads the WebSocket URL setting first.
		 *
		 * @return string WebSocket URL.
		 */
		public static function get_socket_url(): string {
			$url = class_exists( 'WP_RTC_Settings' ) ? WP_RTC_Settings::websocket_url() : '';
			if ( '' === $url ) {
				$host = defined( 'WP_RTC_WEBSOCKET_HOST' ) ? (string) WP_RTC_WEBSOCKET_HOST : '127.0.0.1';
				$port = defined( 'WP_RTC_WEBSOCKET_PORT' ) ? (int) WP_RTC_WEBSOCKET_PORT : 8787;
				$url  = sprintf( 'ws://%s:%d', $host, $port );
			}

			/**
			 * Filters the WebSocket URL announced to clients. Production
			 * deployments MUST terminate TLS and return a `wss://` URL.
			 *
			 * @since 7.2.0
			 *
			 * @param string $url WebSocket URL.
			 */
			return (string) apply_filters( 'wp_rtc_websocket_url', $url );
		}
	}
}

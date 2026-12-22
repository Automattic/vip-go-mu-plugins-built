<?php
/**
 * WP_RTC_Server_CLI_Command class
 *
 * @package gutenberg
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_RTC_Server_CLI_Command' ) && defined( 'WP_CLI' ) && WP_CLI ) {

	/**
	 * WP-CLI commands for the experimental collaboration sync server.
	 *
	 * @since 7.4.0
	 * @access private
	 */
	class WP_RTC_Server_CLI_Command {
		/**
		 * Starts the experimental PHP WebSocket sync server.
		 *
		 * EXPERIMENTAL. This server speaks plain ws:// and must be run behind
		 * TLS termination (wss://) in production: without TLS the handshake
		 * and every frame are visible to any on-path observer. The proxy must
		 * forward the WordPress login cookie and Origin header. It is intended
		 * for evaluating the 'websocket' collaboration transport.
		 *
		 * ## OPTIONS
		 *
		 * [--host=<host>]
		 * : Host or IP address to bind.
		 * ---
		 * default: 127.0.0.1
		 * ---
		 *
		 * [--port=<port>]
		 * : TCP port to bind.
		 * ---
		 * default: 8787
		 * ---
		 *
		 * [--max-lifetime=<seconds>]
		 * : Stop after 90–100% of this many seconds, chosen randomly, so the
		 * process manager starts a fresh daemon. 0 means never.
		 * ---
		 * default: 0
		 * ---
		 *
		 * [--metrics-port=<port>]
		 * : Answer `GET /metrics` on this TCP port with the daemon's metrics
		 * in the Prometheus text format. The port needs no login, so do not
		 * route it to the public. 0 means no metrics port.
		 * ---
		 * default: 0
		 * ---
		 *
		 * ## EXAMPLES
		 *
		 *     wp collaboration sync-server --host=127.0.0.1 --port=8787
		 *     wp collaboration sync-server --host=0.0.0.0 --max-lifetime=3600
		 *     wp collaboration sync-server --host=0.0.0.0 --metrics-port=9090
		 *
		 * @since 7.4.0
		 *
		 * @param array $args       Positional arguments (unused).
		 * @param array $assoc_args Associative arguments.
		 */
		public function sync_server( $args, $assoc_args ) {
			if ( ! wp_rtc_is_collaboration_enabled() ) {
				WP_CLI::error( 'Real-time collaboration is not enabled on this site. Switch it on under Settings, Collaboration, or with: wp option update wp_rtc_enabled 1' );
			}

			$host = isset( $assoc_args['host'] ) ? (string) $assoc_args['host'] : '127.0.0.1';
			$port = isset( $assoc_args['port'] ) ? (int) $assoc_args['port'] : 8787;

			if ( $port < 1 || $port > 65535 ) {
				WP_CLI::error( 'Invalid port.' );
			}

			$metrics_port = (int) ( $assoc_args['metrics-port'] ?? 0 );

			if ( $metrics_port < 0 || $metrics_port > 65535 || $metrics_port === $port ) {
				WP_CLI::error( 'Invalid metrics port.' );
			}

			$storage = wp_rtc_get_storage();
			$sync    = new WP_RTC_HTTP_Polling_Sync_Server( $storage );
			$server  = new WP_WebSocket_Sync_Server( $sync, $host, $port );
			$server->set_max_lifetime( (int) ( $assoc_args['max-lifetime'] ?? 0 ) );
			$server->set_metrics_port( $metrics_port );

			WP_CLI::log( 'Starting experimental collaboration WebSocket sync server. Press Ctrl+C to stop.' );

			$result = $server->run();

			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
			}
		}
	}

	WP_CLI::add_command( 'collaboration sync-server', array( new WP_RTC_Server_CLI_Command(), 'sync_server' ) );
}

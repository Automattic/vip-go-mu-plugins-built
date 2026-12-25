<?php
/**
 * WP_WebSocket_Sync_Server class
 *
 * @package gutenberg
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_WebSocket_Connection' ) ) {
	require_once __DIR__ . '/class-wp-websocket-connection.php';
}
if ( ! class_exists( 'WP_RTC_Metrics' ) ) {
	require_once __DIR__ . '/class-wp-rtc-metrics.php';
}
if ( ! class_exists( 'WP_WebSocket_Sync_Server' ) ) {

	/**
	 * Experimental dependency-free PHP WebSocket server for collaborative
	 * editing.
	 *
	 * Runs a stream_select() event loop over non-blocking sockets. The wire
	 * protocol is JSON text frames sharing the HTTP polling semantics: the
	 * client sends `{type: 'sync', rooms: [...]}` room requests and the
	 * server replies with the same room-response shape as the REST endpoint.
	 * Updates are persisted through WP_RTC_Storage so late joiners and
	 * reconnecting clients catch up via their cursor, and new updates are
	 * pushed immediately to other connected sockets subscribed to the room.
	 *
	 * One more message type, `caret`, carries where a person is in the
	 * text. The daemon passes it on to the room's other sockets and stores
	 * nothing (see relay_caret()).
	 *
	 * Auth: the handshake requires a valid WordPress logged_in cookie, an
	 * allowed Origin, and permission to edit posts. Per-room permission
	 * checks identical to the REST server run
	 * when a socket first references a room.
	 *
	 * @since 7.4.0
	 * @access private
	 */
	class WP_WebSocket_Sync_Server {
		/**
		 * Maximum number of rooms allowed per sync message.
		 *
		 * @since 7.4.0
		 * @var int
		 */
		const MAX_ROOMS_PER_MESSAGE = 50;

		/**
		 * Maximum length of a single update data string.
		 *
		 * @since 7.4.0
		 * @var int
		 */
		const MAX_UPDATE_DATA_SIZE = MB_IN_BYTES;

		/**
		 * Interval (in seconds) between keepalive pings.
		 *
		 * @since 7.4.0
		 * @var int
		 */
		const PING_INTERVAL_S = 15;

		/**
		 * Idle timeout (in seconds) after which an unresponsive socket is closed.
		 *
		 * @since 7.4.0
		 * @var int
		 */
		const IDLE_TIMEOUT_S = 45;

		/**
		 * Interval (in seconds) between awareness expiry sweeps.
		 *
		 * @since 7.4.0
		 * @var int
		 */
		const AWARENESS_SWEEP_INTERVAL_S = 10;

		/**
		 * Interval (in seconds) between out-of-band room scans. Rows can land
		 * in a room WITHOUT a socket message touching it: a tab that fell
		 * back to polling, a script save, or a room reset all write through
		 * ordinary web requests. A
		 * push-only-on-message daemon never delivers those rows to its
		 * subscribers, so the scan re-reads each subscribed room on the
		 * polling transports' cadence and broadcasts when new rows exist.
		 * One DB read per subscribed room per interval — strictly cheaper
		 * than every client polling for itself.
		 *
		 * @since 0.3.0
		 * @var float
		 */
		const ROOM_SCAN_INTERVAL_S = 1;

		/**
		 * Default maximum number of concurrent connections. Filterable via
		 * 'wp_rtc_websocket_max_connections'.
		 *
		 * @since 7.4.0
		 * @var int
		 */
		const DEFAULT_MAX_CONNECTIONS = 512;

		/**
		 * Default maximum number of concurrent connections per client IP.
		 * Filterable via 'wp_rtc_websocket_max_connections_per_ip'.
		 *
		 * @since 7.4.0
		 * @var int
		 */
		const DEFAULT_MAX_CONNECTIONS_PER_IP = 20;

		/**
		 * Additional sockets reserved for HTTP probes and pending handshakes.
		 *
		 * @since 0.0.3
		 */
		const HANDSHAKE_RESERVE = 16;

		/**
		 * Maximum seconds of uninterrupted work before the watchdog exits.
		 *
		 * @since 0.0.3
		 */
		const WORK_TIMEOUT_S = 5;

		/**
		 * Seconds between database readiness checks.
		 *
		 * @since 0.0.3
		 */
		const DATABASE_CHECK_INTERVAL_S = 5;

		/**
		 * Whether the last database check succeeded.
		 *
		 * @since 0.0.3
		 * @var bool
		 */
		private bool $database_ready = false;

		/**
		 * Time of the last completed database readiness check.
		 *
		 * @since 0.0.3
		 * @var float
		 */
		private float $database_checked_at = 0.0;

		/**
		 * Whether the process has installed its wall-clock watchdog.
		 *
		 * @since 0.0.3
		 * @var bool
		 */
		private bool $watchdog = false;

		/**
		 * Deadline (in seconds) for a socket to complete the WebSocket
		 * handshake. Enforced independently of read activity so a dribbling
		 * pre-upgrade connection cannot hold a socket open indefinitely.
		 *
		 * @since 7.4.0
		 * @var int
		 */
		const HANDSHAKE_TIMEOUT_S = 10;

		/**
		 * The base WebSocket subprotocol the client offers and the server
		 * echoes on accept.
		 */
		const SUBPROTOCOL = 'wp-rtc';

		/**
		 * Maximum number of sync messages allowed per socket within the
		 * rolling MESSAGE_RATE_WINDOW_S window. Sockets exceeding the budget
		 * are closed with policy-violation code 1008.
		 *
		 * The client coalesces sends behind a 50 ms debounce, so its worst
		 * sustained rate is ~20 messages/second (100 per 5 s window); this
		 * budget leaves 2x headroom above that.
		 *
		 * @since 7.4.0
		 * @var int
		 */
		const MESSAGE_RATE_LIMIT = 200;

		/**
		 * Rolling window (in seconds) for the per-socket message rate budget.
		 *
		 * @since 7.4.0
		 * @var int
		 */
		const MESSAGE_RATE_WINDOW_S = 5;

		/**
		 * The message types the daemon understands besides `sync`, sent
		 * with every answer to a socket's own request. A tab sends such a
		 * message only after it has seen its name here, so a tab with
		 * newer code never sends one to a daemon that is still running
		 * older code.
		 *
		 * @since 0.3.0
		 * @var string[]
		 */
		const FEATURES = array( 'caret' );

		/**
		 * Maximum length, in bytes, of one caret message. A caret names a
		 * block, a text field and an offset for each end of a selection.
		 *
		 * @since 0.3.0
		 * @var int
		 */
		const MAX_CARET_SIZE = 2048;

		/**
		 * Maximum number of caret messages the daemon passes on per socket
		 * within the rolling MESSAGE_RATE_WINDOW_S window. The daemon
		 * sends each one to every other socket of the room, so the limit
		 * is lower than the one for messages as a whole. A tab sends at
		 * most four per second. A caret over the limit is dropped, and
		 * the socket stays open.
		 *
		 * @since 0.3.0
		 * @var int
		 */
		const CARET_RATE_LIMIT = 50;

		/**
		 * Transport-agnostic sync server core.
		 *
		 * @since 7.4.0
		 * @var WP_RTC_HTTP_Polling_Sync_Server
		 */
		private WP_RTC_HTTP_Polling_Sync_Server $sync;

		/**
		 * Host to bind.
		 *
		 * @since 7.4.0
		 * @var string
		 */
		private string $host;

		/**
		 * Port to bind.
		 *
		 * @since 7.4.0
		 * @var int
		 */
		private int $port;

		/**
		 * Listening socket.
		 *
		 * @since 7.4.0
		 * @var resource|null
		 */
		private $listener = null;

		/**
		 * Connected clients keyed by stream id.
		 *
		 * Each entry:
		 * - conn:          WP_WebSocket_Connection
		 * - user_id:       int WordPress user authenticated during the handshake.
		 * - cookie:        string Raw logged_in cookie value captured at the
		 *                  handshake, re-validated during the periodic sweep.
		 * - ip:            string Peer IP address, used for per-IP caps.
		 * - rooms:         array<string, array{client_id: int, cursor: int}>
		 *                  The rooms this socket syncs (the websocket TRANSPORT).
		 * - connected_at:  float Time the socket was accepted (handshake deadline).
		 * - opened_at:     float Time the WebSocket handshake completed; 0 for
		 *                  a socket that never became a WebSocket (a probe, a
		 *                  scrape, a refused handshake).
		 * - peak_rooms:    int Most rooms the socket synced at one time.
		 * - metrics:       bool Whether the socket arrived on the metrics port.
		 * - last_seen:     float Last time bytes arrived from the peer.
		 * - message_times: float[] Recent sync-message timestamps (rate budget).
		 * - caret_times:   float[] Recent caret-message timestamps (their own
		 *                  budget). Absent until the socket sends a caret.
		 * - closing:       bool Whether to close once the write buffer drains.
		 *
		 * @since 7.4.0
		 * @var array<int, array<string, mixed>>
		 */
		private array $clients = array();

		/**
		 * Whether the event loop should keep running.
		 *
		 * @since 7.4.0
		 * @var bool
		 */
		private bool $running = false;

		/**
		 * When run() started, as a Unix timestamp with microseconds.
		 *
		 * @since 0.0.3
		 * @var float
		 */
		private float $started_at = 0.0;

		/**
		 * Seconds the daemon runs before it stops by itself; 0 for no limit.
		 *
		 * @since 0.0.3
		 * @var int
		 */
		private int $max_lifetime = 0;

		/**
		 * Last time keepalive pings were sent.
		 *
		 * @since 7.4.0
		 * @var float
		 */
		private float $last_ping_at = 0;

		/**
		 * Last time the awareness expiry sweep ran.
		 *
		 * @since 7.4.0
		 * @var float
		 */
		private float $last_sweep_at = 0;

		/**
		 * Client ids each room held at the last sweep, so the next one can
		 * tell that somebody has since gone.
		 *
		 * @since 0.0.2
		 * @var array<string, array<int, int>>
		 */
		private array $swept_client_ids = array();

		/**
		 * Timestamp of the last out-of-band room scan.
		 *
		 * @since 0.3.0
		 * @var float
		 */
		private float $last_room_scan_at = 0;

		/**
		 * Port of the metrics listener; 0 for none.
		 *
		 * @since 0.0.3
		 * @var int
		 */
		private int $metrics_port = 0;

		/**
		 * Listening socket for metrics scrapes.
		 *
		 * @since 0.0.3
		 * @var resource|null
		 */
		private $metrics_listener = null;

		/**
		 * The daemon's metrics, created on first use.
		 *
		 * @since 0.0.3
		 * @var WP_RTC_Metrics|null
		 */
		private ?WP_RTC_Metrics $metrics = null;

		/**
		 * The tasks the loop is inside, outermost first. Work time goes to
		 * the innermost one, and to `other` when there is none.
		 *
		 * @since 0.0.3
		 * @var string[]
		 */
		private array $task_stack = array();

		/**
		 * The hrtime() value up to which work time has been counted; 0
		 * while the loop waits for socket activity.
		 *
		 * @since 0.0.3
		 * @var int
		 */
		private int $work_mark = 0;

		/**
		 * Nanoseconds of work in the current pass of the loop.
		 *
		 * @since 0.0.3
		 * @var int
		 */
		private int $tick_work_ns = 0;

		/**
		 * Unique identity for benchmark snapshots from this server instance.
		 *
		 * @var string
		 */
		private string $benchmark_id = '';

		/**
		 * Opt-in whole-process counters. No credentials or room data are exposed.
		 *
		 * @return array|null Counters, or null when measurement is disabled.
		 */
		public function benchmark_snapshot(): ?array {
			if ( '1' !== getenv( 'WP_RTC_BENCH_METRICS' ) ) {
				return null;
			}
			global $wpdb;
			if ( '' === $this->benchmark_id ) {
				$this->benchmark_id = wp_generate_uuid4();
			}
			$usage = function_exists( 'getrusage' ) ? getrusage() : false;
			$cpu   = false === $usage ? null :
				( $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] ) * 1000 +
				( $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'] ) / 1000;
			return array(
				'version'      => 1,
				'process_id'   => $this->benchmark_id,
				'kind'         => 'php-websocket',
				'elapsed_ms'   => hrtime( true ) / 1000000,
				'cpu_ms'       => $cpu,
				'queries'      => (int) $wpdb->num_queries,
				'memory_bytes' => memory_get_usage( true ),
				'memory_kind'  => 'php-allocated',
			);
		}

		/**
		 * Constructor.
		 *
		 * @since 7.4.0
		 *
		 * @param WP_RTC_HTTP_Polling_Sync_Server $sync Transport seam driving rooms
		 *                                          through the engine registry.
		 * @param string                          $host Host to bind.
		 * @param int                             $port Port to bind.
		 */
		public function __construct( WP_RTC_HTTP_Polling_Sync_Server $sync, string $host = '127.0.0.1', int $port = 8787 ) {
			$this->sync = $sync;
			$this->host = $host;
			$this->port = $port;
		}

		/**
		 * Starts the event loop. Blocks until stop() is called or the
		 * process is terminated.
		 *
		 * @since 7.4.0
		 *
		 * @return true|WP_Error True when the loop exits cleanly, WP_Error if
		 *                       the listening socket could not be created.
		 */
		public function run() {
			$errno  = 0;
			$errstr = '';

			$this->listener = stream_socket_server(
				sprintf( 'tcp://%s:%d', $this->host, $this->port ),
				$errno,
				$errstr
			);

			if ( ! $this->listener ) {
				return new WP_Error(
					'websocket_listen_failed',
					sprintf( 'Could not listen on %s:%d: [%d] %s', $this->host, $this->port, $errno, $errstr )
				);
			}

			stream_set_blocking( $this->listener, false );

			$this->log( sprintf( 'Listening on ws://%s:%d', $this->host, $this->port ) );

			if ( $this->metrics_port > 0 ) {
				$this->metrics_listener = stream_socket_server(
					sprintf( 'tcp://%s:%d', $this->host, $this->metrics_port ),
					$errno,
					$errstr
				);

				if ( ! $this->metrics_listener ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- A socket, not a file.
					fclose( $this->listener );
					$this->listener         = null;
					$this->metrics_listener = null;

					return new WP_Error(
						'websocket_listen_failed',
						sprintf( 'Could not listen for metrics on %s:%d: [%d] %s', $this->host, $this->metrics_port, $errno, $errstr )
					);
				}

				stream_set_blocking( $this->metrics_listener, false );

				$this->log( sprintf( 'Metrics on http://%s:%d/metrics', $this->host, $this->metrics_port ) );
			}

			$this->install_signal_handlers();

			$this->running           = true;
			$this->started_at        = microtime( true );
			$this->last_ping_at      = microtime( true );
			$this->last_sweep_at     = microtime( true );
			$this->last_room_scan_at = microtime( true );

			// Never wait for another request's room lock in the socket loop.
			add_filter( 'wp_rtc_room_lock_wait_seconds', '__return_zero', PHP_INT_MAX );
			try {
				$this->arm_watchdog();
				/**
				 * Configures host-specific database timeouts before serving sockets.
				 *
				 * @since 0.0.3
				 */
				do_action( 'wp_rtc_daemon_starting' );
				if ( ! $this->refresh_object_cache() ) {
					return new WP_Error( 'websocket_cache_refresh_failed', 'The daemon requires a process-local cache refresh.' );
				}
				$this->check_database();
				$this->disarm_watchdog();
				while ( $this->running ) {
					$this->poll_once();
				}
			} finally {
				$this->disarm_watchdog();
				remove_filter( 'wp_rtc_room_lock_wait_seconds', '__return_zero', PHP_INT_MAX );
				// Shutdown must not wait on storage. Presence expires normally;
				// clients reconnect or poll with their existing room cursor.
				foreach ( $this->clients as $client ) {
					$client['conn']->send_close( 1001, 'Server restarting' );
					$client['conn']->close();
				}
				$this->clients = array();
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- A socket, not a file.
				fclose( $this->listener );
				$this->listener = null;
				if ( $this->metrics_listener ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- A socket, not a file.
					fclose( $this->metrics_listener );
					$this->metrics_listener = null;
				}
			}

			return true;
		}

		/**
		 * Runs one pass of the event loop: waits up to a second for socket
		 * activity, serves it, then runs the periodic work.
		 *
		 * @since 0.0.3
		 */
		private function poll_once(): void {
			$this->arm_watchdog();
			$this->begin_work();
			$this->reap_closed_clients();

			$read  = array( $this->listener );
			$write = array();

			if ( $this->metrics_listener ) {
				$read[] = $this->metrics_listener;
			}

			foreach ( $this->clients as $client ) {
				$stream = $client['conn']->get_stream();

				$read[] = $stream;

				if ( $client['conn']->has_pending_writes() ) {
					$write[] = $stream;
				}
			}

			$except = null;

			// Building the lists is work too, and it grows with the number
			// of sockets. Only the wait below is not work.
			$this->end_work();
			$this->disarm_watchdog();

			// Intentional silencing: stream_select() raises a warning when
			// interrupted by a signal; a false return is handled below.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$changed = @stream_select( $read, $write, $except, 1 );

			$this->arm_watchdog();
			$this->begin_work();
			if ( false !== $changed ) {
				foreach ( $read as $stream ) {
					if ( $stream === $this->listener ) {
						$this->accept_connection();
						continue;
					}

					if ( $stream === $this->metrics_listener ) {
						$this->accept_connection( true );
						continue;
					}

					$this->handle_readable( (int) $stream );
				}

				foreach ( $write as $stream ) {
					$key = (int) $stream;
					if ( ! isset( $this->clients[ $key ] ) ) {
						continue;
					}

					// A failed write means the peer is gone: drop the client
					// now instead of holding its slot until the idle sweep.
					if ( ! $this->clients[ $key ]['conn']->flush_writes() ) {
						$this->disconnect( $key );
					}
				}
			}

			$this->tick();
			$this->end_work();
			$this->record_loop_tick();
			$this->disarm_watchdog();
		}

		/**
		 * Disconnects every client whose stream is already closed.
		 *
		 * A write that fails closes its stream on the spot, and writes
		 * happen everywhere: a broadcast or a keepalive. None of
		 * those callers can drop the client then, because they are often
		 * looping over the client table. So the entry stays until here,
		 * and stream_select() must never see it: a closed stream makes it
		 * throw, which ends the daemon and drops every connection.
		 *
		 * Disconnecting a client tells its rooms' other clients, and a
		 * write to one of them can fail too. So this repeats until a pass
		 * finds nothing to remove.
		 *
		 * @since 0.0.3
		 */
		private function reap_closed_clients(): void {
			do {
				$reaped = false;

				foreach ( array_keys( $this->clients ) as $key ) {
					if ( isset( $this->clients[ $key ] ) && $this->clients[ $key ]['conn']->is_closed() ) {
						$this->disconnect( $key );
						$reaped = true;
					}
				}
			} while ( $reaped );
		}

		/**
		 * Sets how long the daemon runs before it stops by itself, so the
		 * host's process manager starts a fresh one. A long-lived process
		 * keeps the code and constants it started with; no cache refresh
		 * reaches those. Tabs poll while it restarts and
		 * return to the socket from the last row they received.
		 *
		 * @since 0.0.3
		 *
		 * @param int $seconds Maximum seconds; runs for 90–100% of this, or forever at 0.
		 */
		public function set_max_lifetime( int $seconds ): void {
			$seconds            = max( 0, $seconds );
			$this->max_lifetime = $seconds > 0 ? wp_rand( max( 1, (int) ceil( $seconds * 0.9 ) ), $seconds ) : 0;
		}

		/**
		 * Sets the port that answers `GET /metrics` with the daemon's
		 * metrics in the Prometheus text format. It is a second listener on
		 * the same host, so the port the proxy forwards never serves them.
		 *
		 * @since 0.0.3
		 *
		 * @param int $port TCP port, or 0 for no metrics listener.
		 */
		public function set_metrics_port( int $port ): void {
			$this->metrics_port = max( 0, $port );
		}

		/**
		 * Drops this process's own copy of the object cache, and nothing
		 * else. With a shared cache (Memcached, Redis) every PHP process
		 * keeps a private copy in front of it; web requests keep the shared
		 * cache right, so only the private copy goes stale here.
		 *
		 * `wp_cache_flush()` must never run in this process: on a shared
		 * cache it empties the cache for the whole site.
		 *
		 * @since 0.0.3
		 */
		private function refresh_object_cache(): bool {
			/**
			 * Replaces the process-local cache refresh for a host's cache drop-in.
			 * Return true on success, false on failure, or null for the default.
			 * A replacement must never flush the shared cache.
			 *
			 * @since 0.0.3
			 * @param bool|null $refreshed Host result, or null to use flush_runtime.
			 */
			$refreshed = apply_filters( 'wp_rtc_daemon_refresh_runtime_cache', null );
			if ( null === $refreshed ) {
				$refreshed = wp_cache_supports( 'flush_runtime' ) && wp_cache_flush_runtime();
			}
			if ( true !== $refreshed ) {
				return false;
			}
			// WP_User and role definitions are outside the object cache.
			wp_set_current_user( 0 );
			wp_roles()->for_site();
			return true;
		}

		/**
		 * Checks storage without making probes themselves wait for a query.
		 *
		 * @since 0.0.3
		 */
		private function check_database(): void {
			global $wpdb;

			/**
			 * Replaces the daemon's database readiness check for a host's drop-in.
			 * Return a boolean after checking the connection used for sync writes.
			 * Null runs the default query. Do not print credentials or query errors.
			 *
			 * @since 0.0.3
			 *
			 * @param bool|null $ready Host result, or null for the default check.
			 */
			$ready = apply_filters( 'wp_rtc_daemon_database_ready', null );
			if ( null === $ready ) {
				$previous = $wpdb->suppress_errors();
				try {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Probe the connection, never cache the answer in the object cache.
					$ready = false !== $wpdb->query( 'SELECT 1' );
				} finally {
					$wpdb->suppress_errors( $previous );
				}
			}
			$this->database_ready      = true === $ready;
			$this->database_checked_at = microtime( true );
		}

		/**
		 * Whether the daemon can accept editing traffic.
		 *
		 * @since 0.0.3
		 * @return bool Readiness state.
		 */
		private function is_ready(): bool {
			return $this->running && $this->database_ready
				&& microtime( true ) - $this->database_checked_at < 2 * self::DATABASE_CHECK_INTERVAL_S;
		}

		/**
		 * Arms the wall-clock work deadline, including database waits.
		 *
		 * @since 0.0.3
		 */
		private function arm_watchdog(): void {
			if ( $this->watchdog ) {
				pcntl_alarm( self::WORK_TIMEOUT_S );
			}
		}

		/**
		 * Disarms the deadline while the loop waits for socket traffic.
		 *
		 * @since 0.0.3
		 */
		private function disarm_watchdog(): void {
			if ( $this->watchdog ) {
				pcntl_alarm( 0 );
			}
		}

		/**
		 * Stops the event loop after the current iteration.
		 *
		 * @since 7.4.0
		 */
		public function stop(): void {
			$this->running = false;
		}

		/**
		 * Asks the loop to finish when the process is interrupted or asked to
		 * quit, so open connections are closed and the port is released.
		 *
		 * Registering a handler also decides whether the signal arrives at
		 * all when the daemon is PID 1 inside a container: the kernel drops
		 * signals that still carry their default action. Best effort — the
		 * pcntl extension is optional and absent from some CLI images, and
		 * without it Ctrl+C cannot be caught here.
		 *
		 * @since 0.0.1
		 */
		private function install_signal_handlers(): void {
			if ( ! function_exists( 'pcntl_signal' ) || ! function_exists( 'pcntl_async_signals' ) ) {
				$this->log( 'pcntl is unavailable: the host must enforce database and process timeouts' );
				return;
			}

			pcntl_async_signals( true );

			$handler = function () {
				if ( $this->running ) {
					$this->log( 'Stopping: closing connections.' );
				}
				$this->stop();
			};

			pcntl_signal( SIGINT, $handler );
			pcntl_signal( SIGTERM, $handler );
			// PHP container images can use SIGQUIT as their stop signal.
			pcntl_signal( SIGQUIT, $handler );
			if ( function_exists( 'pcntl_alarm' ) && 1 !== getmypid() ) {
				// A PHP callback can be delayed by a blocking database call.
				// The default signal action terminates the process immediately,
				// without PHP shutdown hooks or more database work. Linux ignores
				// default actions for PID 1: run PHP under an init or supervisor.
				pcntl_signal( SIGALRM, SIG_DFL );
				$this->watchdog = true;
			} else {
				$this->log( 'Work deadline unavailable: run PHP with pcntl under an init or supervisor' );
			}
		}

		/**
		 * Accepts a pending connection on the listening socket, enforcing
		 * total and per-IP connection caps.
		 *
		 * @since 7.4.0
		 *
		 * @param bool $metrics Whether to accept from the metrics listener.
		 */
		private function accept_connection( bool $metrics = false ): void {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$stream = @stream_socket_accept( $metrics ? $this->metrics_listener : $this->listener, 0 );

			if ( ! $stream ) {
				return;
			}

			/**
			 * Filters the maximum number of concurrent WebSocket connections.
			 *
			 * @since 7.4.0
			 *
			 * @param int $max_connections Maximum concurrent connections.
			 */
			$max_connections = (int) apply_filters( 'wp_rtc_websocket_max_connections', self::DEFAULT_MAX_CONNECTIONS );

			if ( count( $this->clients ) >= $max_connections + self::HANDSHAKE_RESERVE ) {
				// Not counted as a refused WebSocket: the request is unread,
				// so this can be a health check. socket_refusal() counts the
				// requests known to ask for a WebSocket.
				$this->log( 'Connection refused: total connection cap reached' );
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- A socket, not a file.
				@fclose( $stream );
				return;
			}

			$ip = $this->get_peer_ip( $stream );

			$this->clients[ (int) $stream ] = array(
				'closing'       => false,
				'conn'          => new WP_WebSocket_Connection( $stream ),
				'connected_at'  => microtime( true ),
				'cookie'        => '',
				'ip'            => $ip,
				'last_seen'     => microtime( true ),
				'message_times' => array(),
				'metrics'       => $metrics,
				'opened_at'     => 0.0,
				'peak_rooms'    => 0,
				'request'       => null,
				'rooms'         => array(),
				'user_id'       => 0,
			);
		}

		/**
		 * Gets the peer IP address for a stream.
		 *
		 * @since 7.4.0
		 *
		 * @param resource $stream Client stream.
		 * @return string IP address, or empty string if unavailable.
		 */
		private function get_peer_ip( $stream ): string {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$name = @stream_socket_get_name( $stream, true );

			if ( ! is_string( $name ) || '' === $name ) {
				return '';
			}

			// The peer name is "ip:port"; IPv6 addresses contain colons, so
			// strip only the final ":port" segment.
			$colon = strrpos( $name, ':' );

			return false === $colon ? $name : substr( $name, 0, $colon );
		}

		/**
		 * Handles readable bytes on a client socket.
		 *
		 * @since 7.4.0
		 *
		 * @param int $key Client key.
		 */
		private function handle_readable( int $key ): void {
			if ( ! isset( $this->clients[ $key ] ) ) {
				return;
			}

			$conn = $this->clients[ $key ]['conn'];

			if ( ! $conn->read_from_socket() ) {
				$this->disconnect( $key );
				return;
			}

			$this->clients[ $key ]['last_seen'] = microtime( true );

			if ( ! $conn->is_open() ) {
				$this->enter_task( 'handshake' );
				try {
					$this->handle_handshake( $key );
				} finally {
					$this->leave_task();
				}

				if ( ! isset( $this->clients[ $key ] ) || ! $conn->is_open() ) {
					return;
				}
			}

			$frames = $conn->read_messages();

			if ( is_wp_error( $frames ) ) {
				$this->log( 'Protocol error: ' . $frames->get_error_message() );
				$conn->send_close( 1002, 'Protocol error' );
				$this->disconnect( $key, 1002 );
				return;
			}

			foreach ( $frames as $frame ) {
				switch ( $frame['opcode'] ) {
					case WP_WebSocket_Connection::OPCODE_TEXT:
						$this->metrics()->inc( 'messages_total' );
						$this->metrics()->inc( 'message_bytes_total', array(), strlen( $frame['payload'] ) );
						$this->enter_task( 'message' );
						try {
							$this->handle_message( $key, $frame['payload'] );
						} finally {
							$this->leave_task();
						}
						break;

					case WP_WebSocket_Connection::OPCODE_PING:
						$conn->send_pong( $frame['payload'] );
						break;

					case WP_WebSocket_Connection::OPCODE_PONG:
						// last_seen was already refreshed above.
						break;

					case WP_WebSocket_Connection::OPCODE_CLOSE:
						$conn->send_close();
						// The peer's code; 1005 is the code for a close frame without one.
						$this->disconnect( $key, strlen( $frame['payload'] ) >= 2 ? unpack( 'n', $frame['payload'] )[1] : 1005 );
						return;

					default:
						$conn->send_close( 1003, 'Unsupported frame type' );
						$this->disconnect( $key, 1003 );
						return;
				}

				if ( ! isset( $this->clients[ $key ] ) ) {
					return;
				}
			}
		}

		/**
		 * Attempts to complete the handshake for a connection.
		 *
		 * @since 7.4.0
		 *
		 * @param int $key Client key.
		 */
		private function handle_handshake( int $key ): void {
			$conn = $this->clients[ $key ]['conn'];

			/*
			 * The head is parsed once and kept on the client entry. A
			 * connection that was answered and is waiting to close can
			 * become readable again, and the bytes after its head are not
			 * a new request.
			 */
			$request = $this->clients[ $key ]['request'];

			if ( null === $request ) {
				$request = $conn->parse_handshake_request();
			}

			if ( null === $request ) {
				// Incomplete request; wait for more bytes.
				return;
			}

			if ( is_wp_error( $request ) ) {
				$conn->send_http_response( 400, 'Bad Request' );
				$this->disconnect( $key );
				return;
			}

			$this->clients[ $key ]['request'] = $request;

			// The metrics port answers scrapes and nothing else: no socket
			// that arrives on it can become a WebSocket.
			if ( ! empty( $this->clients[ $key ]['metrics'] ) ) {
				if ( 'GET' === $request['method'] && '/metrics' === $request['path'] ) {
					$conn->send_http_response( 200, 'OK', $this->render_metrics(), WP_RTC_Metrics::CONTENT_TYPE );
				} else {
					$conn->send_http_response( 404, 'Not Found', 'Not Found' );
				}
				$this->finish_or_mark_closing( $key );
				return;
			}

			$headers    = $request['headers'];
			$is_upgrade = isset( $headers['sec-websocket-key'] )
				&& isset( $headers['upgrade'] )
				&& 'websocket' === strtolower( $headers['upgrade'] );

			if ( ! $is_upgrade && '/bench-metrics' === $request['path'] && 'GET' === $request['method'] ) {
				$snapshot = $this->benchmark_snapshot();
				$conn->send_http_response( null === $snapshot ? 404 : 200, null === $snapshot ? 'Not Found' : 'OK', null === $snapshot ? '' : wp_json_encode( $snapshot ) );
				$this->finish_or_mark_closing( $key );
				return;
			}

			// Plain HTTP health checks used by test harnesses and monitoring.
			// Readiness depends on storage; liveness only proves the loop runs.
			if ( ! $is_upgrade && in_array( $request['path'], array( '/health', '/ready' ), true ) && 'GET' === $request['method'] ) {
				$ready = '/health' === $request['path'] || $this->is_ready();
				$conn->send_http_response( $ready ? 200 : 503, $ready ? 'OK' : 'Service Unavailable', $ready ? 'OK' : 'Not ready' );
				$this->finish_or_mark_closing( $key );
				return;
			}

			// Everything else must ask to upgrade to a WebSocket.
			if ( ! $is_upgrade ) {
				$conn->send_http_response( 400, 'Bad Request' );
				$this->finish_or_mark_closing( $key );
				return;
			}

			$refusal = $this->is_ready() ? $this->socket_refusal( $key ) : 'not_ready';
			if ( '' !== $refusal ) {
				$this->metrics()->inc( 'connection_failures_total', array( 'reason' => $refusal ) );
				$conn->send_http_response( 503, 'Service Unavailable' );
				$this->finish_or_mark_closing( $key );
				return;
			}

			/*
			 * Sessions, users, and permissions change in other processes
			 * (web requests) without reaching this process's own copy of
			 * the object cache, so drop that copy before authenticating.
			 */
			if ( ! $this->refresh_object_cache() ) {
				$this->stop();
				$this->metrics()->inc( 'connection_failures_total', array( 'reason' => 'cache_refresh_failed' ) );
				$conn->send_http_response( 503, 'Service Unavailable' );
				$this->finish_or_mark_closing( $key );
				return;
			}

			// Keep the cookie for periodic session revalidation.
			$auth = $this->authenticate_handshake( $request );

			if ( is_wp_error( $auth ) ) {
				$this->log( 'Handshake rejected: ' . $auth->get_error_message() );
				$this->metrics()->inc( 'connection_failures_total', array( 'reason' => self::handshake_failure_reason( $auth ) ) );
				$conn->send_http_response( 403, 'Forbidden', 'Forbidden' );
				$this->finish_or_mark_closing( $key );
				return;
			}

			$this->clients[ $key ]['user_id'] = $auth['user_id'];
			$this->clients[ $key ]['cookie']  = $auth['cookie'];
			// Echo the protocol only when the client offered it.
			$offered_protocols = (string) ( $headers['sec-websocket-protocol'] ?? '' );
			$echoed_protocol   = in_array( self::SUBPROTOCOL, array_map( 'trim', explode( ',', $offered_protocols ) ), true ) ? self::SUBPROTOCOL : '';

			$conn->accept_request( $request, array( 'subprotocol' => $echoed_protocol ) );

			$this->clients[ $key ]['opened_at'] = microtime( true );
			$this->metrics()->inc( 'connections_opened_total' );
		}

		/**
		 * Checks editing limits after HTTP health checks have been served.
		 *
		 * @since 0.0.3
		 * @param int $key Pending connection.
		 * @return string '' when another socket may open, otherwise the
		 *                limit that refuses it, as a metric label:
		 *                `connection_limit_exceeded` or `ip_limit_exceeded`.
		 */
		private function socket_refusal( int $key ): string {
			$total  = 0;
			$per_ip = 0;
			foreach ( $this->clients as $client ) {
				if ( $client['conn']->is_open() ) {
					++$total;
					if ( $client['ip'] === $this->clients[ $key ]['ip'] ) {
						++$per_ip;
					}
				}
			}
			/**
			 * Filters the maximum concurrent WebSocket connections per peer IP.
			 *
			 * @since 7.4.0
			 * @param int $limit Maximum connections from one peer address.
			 */
			$ip_limit = (int) apply_filters( 'wp_rtc_websocket_max_connections_per_ip', self::DEFAULT_MAX_CONNECTIONS_PER_IP );
			if ( $total >= (int) apply_filters( 'wp_rtc_websocket_max_connections', self::DEFAULT_MAX_CONNECTIONS ) ) {
				return 'connection_limit_exceeded';
			}
			if ( '' !== $this->clients[ $key ]['ip'] && $per_ip >= $ip_limit ) {
				return 'ip_limit_exceeded';
			}
			return '';
		}

		/**
		 * The request's Origin, when it is one this daemon serves.
		 *
		 * @since 0.0.3
		 *
		 * @param array $request Parsed request head.
		 * @return string The allowed origin, or '' when it is not allowed.
		 */
		private function allowed_origin( array $request ): string {
			$origin = (string) ( $request['headers']['origin'] ?? '' );
			if ( '' === $origin ) {
				return '';
			}

			$default_origins = array_values(
				array_unique(
					array_filter(
						array(
							$this->get_url_origin( home_url() ),
							$this->get_url_origin( admin_url() ),
						)
					)
				)
			);

			/**
			 * Filters the origins allowed to open collaboration WebSocket
			 * connections.
			 *
			 * @since 7.4.0
			 *
			 * @param string[] $origins Allowed origins (scheme://host[:port]).
			 */
			$allowed_origins = apply_filters( 'wp_rtc_websocket_allowed_origins', $default_origins );

			if ( ! is_array( $allowed_origins ) || ! in_array( $origin, $allowed_origins, true ) ) {
				return '';
			}

			return $origin;
		}

		/**
		 * Authenticates a WebSocket handshake request.
		 *
		 * Requires all of:
		 * 1. A valid logged_in auth cookie.
		 * 2. An allowed Origin header.
		 * 3. Permission to edit posts.
		 *
		 * @since 7.4.0
		 *
		 * @param array{headers: array<string, string>, query: array<string, mixed>} $request Parsed handshake request.
		 * @return array{user_id: int, cookie: string}|WP_Error
		 *         Authenticated user and cookie retained for session checks, or an error.
		 */
		private function authenticate_handshake( array $request ) {
			$headers = $request['headers'];

			// 1. Origin allowlist.
			$origin = $this->allowed_origin( $request );
			if ( '' === $origin ) {
				return new WP_Error( 'websocket_bad_origin', 'Origin not allowed: ' . ( $headers['origin'] ?? '' ) );
			}

			$cookie_header = $headers['cookie'] ?? '';
			$cookie_value  = $this->get_cookie_value( $cookie_header, LOGGED_IN_COOKIE );

			// 2. WordPress logged_in auth cookie.
			if ( '' === $cookie_value ) {
				return new WP_Error(
					'websocket_invalid_cookie',
					'' === $cookie_header
						? 'Missing Cookie header.'
						: 'Auth cookie not present in Cookie header.',
					// A proxy that does not forward cookies shows up as this.
					array( 'reason' => 'missing_cookie' )
				);
			}

			$cookie_user = wp_validate_auth_cookie( $cookie_value, 'logged_in' );

			if ( ! $cookie_user ) {
				return new WP_Error( 'websocket_invalid_cookie', 'Invalid auth cookie.' );
			}

			// 3. Check permission before admitting the connection.
			wp_set_current_user( 0 );
			wp_set_current_user( (int) $cookie_user );
			if ( ! current_user_can( 'edit_posts' ) ) {
				return new WP_Error( 'rest_cannot_edit', 'You do not have permission to edit posts.' );
			}

			return array(
				'cookie'  => $cookie_value,
				'user_id' => (int) $cookie_user,
			);
		}

		/**
		 * Handles a decoded text message from an open connection.
		 *
		 * @since 7.4.0
		 *
		 * @param int    $key     Client key.
		 * @param string $payload JSON message payload.
		 */
		private function handle_message( int $key, string $payload ): void {
			// Per-socket rolling rate budget. A well-behaved client
			// coalesces sends behind a debounce and stays far below this.
			$recent_times                           = $this->times_in_rate_window( $this->clients[ $key ]['message_times'] );
			$recent_times[]                         = microtime( true );
			$this->clients[ $key ]['message_times'] = $recent_times;

			if ( count( $recent_times ) > self::MESSAGE_RATE_LIMIT ) {
				$this->log( 'Closing connection: message rate budget exceeded' );
				$this->clients[ $key ]['conn']->send_close( 1008, 'Message rate exceeded' );
				$this->disconnect( $key, 1008 );
				return;
			}

			$message = json_decode( $payload, true );

			if ( is_array( $message ) && 'caret' === ( $message['type'] ?? '' ) ) {
				$this->relay_caret( $key, $message, strlen( $payload ) );
				return;
			}

			if ( ! is_array( $message ) || 'sync' !== ( $message['type'] ?? '' ) || ! isset( $message['rooms'] ) || ! is_array( $message['rooms'] ) ) {
				$this->send_error( $key, new WP_Error( 'websocket_invalid_message', 'Expected a sync message.' ) );
				return;
			}

			$rooms = array_slice( array_values( $message['rooms'] ), 0, self::MAX_ROOMS_PER_MESSAGE );

			// Establish the current user before any capability checks.
			wp_set_current_user( (int) $this->clients[ $key ]['user_id'] );

			$responses     = array();
			$touched_rooms = array();
			// The timing of the first stored request for each touched room.
			$unpushed = array();

			foreach ( $rooms as $room_request ) {
				$started = hrtime( true );
				$type    = 'other';
				$labels  = self::UNKNOWN_ROOM_LABELS;
				$touched = null;
				try {
					$validated = $this->validate_room_request( $room_request );

					if ( is_wp_error( $validated ) ) {
						$this->send_error( $key, $validated );
						continue;
					}

					$room = $validated['room'];

					// What the request is, for the timing: the socket's first
					// request for a room also reads the room from its start.
					if ( null === $validated['awareness'] ) {
						$type = 'unsubscribe';
					} elseif ( ! isset( $this->clients[ $key ]['rooms'][ $room ] ) ) {
						$type = 'subscribe';
					} else {
						$type = array() === $validated['updates'] ? 'awareness' : 'update';
					}

					// Per-room permission checks when the socket first references
					// the room, mirroring the REST permission callback.
					if ( ! isset( $this->clients[ $key ]['rooms'][ $room ] ) ) {
						$refused = $this->check_subscription( $key, $room, $validated['client_id'] );
						if ( is_wp_error( $refused ) ) {
							$this->metrics()->inc( 'room_connections_closed_total', array( 'reason' => 'authorization_rejected' ) );
							$this->send_error( $key, $refused );
							continue;
						}

						$this->clients[ $key ]['rooms'][ $room ] = array(
							'client_id'      => $validated['client_id'],
							'cursor'         => 0,
							// Remembered so a closed socket can leave the room
							// the way a closing tab's beacon does.
							'presence_token' => $validated['presence_token'] ?? '',
						);
						$this->clients[ $key ]['peak_rooms']     = max(
							(int) ( $this->clients[ $key ]['peak_rooms'] ?? 0 ),
							count( $this->clients[ $key ]['rooms'] )
						);
					} elseif ( $this->clients[ $key ]['rooms'][ $room ]['client_id'] !== $validated['client_id'] ) {
						/*
						 * The client_id is bound to this (socket, room) pair at
						 * first subscribe. A different client_id afterwards is a
						 * protocol/policy violation: it could hijack or evict
						 * another user's awareness entry. Close the socket.
						 */
						$this->log( 'Closing connection: client_id changed for a subscribed room' );
						$this->clients[ $key ]['conn']->send_close( 1008, 'client_id mismatch' );
						$this->disconnect( $key, 1008 );
						// The earlier requests of this message are finished,
						// and no push follows them.
						foreach ( $unpushed as $timing ) {
							$this->metrics()->observe( 'message_duration_seconds', $timing['ns'] / 1e9, $timing['labels'] );
						}
						return;
					}

					// Only a room the socket may sync is a real room of its kind.
					$labels = self::room_metric_labels( $room );

					/*
					 * Deliver monotonically per socket. A broadcast triggered by
					 * ANOTHER socket's message advances this socket's server-side
					 * cursor while the client's own frame — stamped with the older
					 * cursor it knew when it sent — is still in flight. Honoring
					 * that stale `after` would redeliver rows the broadcast
					 * already pushed. Log-based engines (intent-log) count every
					 * delivered row as a new log entry, so a duplicate permanently
					 * desyncs the replica: its local head passes the server's and
					 * all its later intents void as invalid-payload. max() keeps
					 * client-driven resync working (a reconnect is a new socket,
					 * which subscribes fresh at cursor 0) while making each
					 * socket's delivery window monotonic.
					 */
					$validated['afterRowId'] = max(
						$validated['afterRowId'],
						(int) $this->clients[ $key ]['rooms'][ $room ]['cursor']
					);

					$this->refresh_engine_state( $room );
					$room_response = $this->sync->process_room_request( $validated );

					if ( is_wp_error( $room_response ) ) {
						$this->send_error( $key, $room_response );
						continue;
					}

					$this->clients[ $key ]['rooms'][ $room ]['cursor'] = $room_response['lastRowId'];

					// A null awareness state is a disconnect signal for the room.
					if ( null === $validated['awareness'] ) {
						unset( $this->clients[ $key ]['rooms'][ $room ] );
						$this->metrics()->inc( 'room_connections_closed_total', array( 'reason' => 'client_unsubscribe' ) );
					}

					$responses[]     = $room_response;
					$touched_rooms[] = $room;
					$touched         = $room;
				} finally {
					$timing = array(
						'labels' => array_merge( $labels, array( 'type' => $type ) ),
						'ns'     => hrtime( true ) - $started,
					);
					// A stored request is finished when its room's other sockets
					// have the rows, so its time is recorded after that push.
					if ( null !== $touched && ! isset( $unpushed[ $touched ] ) ) {
						$unpushed[ $touched ] = $timing;
					} else {
						$this->metrics()->observe( 'message_duration_seconds', $timing['ns'] / 1e9, $timing['labels'] );
					}
				}
			}

			if ( ! empty( $responses ) ) {
				$this->clients[ $key ]['conn']->send_text(
					wp_json_encode(
						array(
							'features' => self::FEATURES,
							'rooms'    => $responses,
							'type'     => 'sync',
						)
					)
				);
			}

			// Push new updates and awareness to the other sockets in the room.
			foreach ( array_unique( $touched_rooms ) as $room ) {
				$started = hrtime( true );
				$this->broadcast_room( $room, $key );
				$this->metrics()->observe(
					'message_duration_seconds',
					( $unpushed[ $room ]['ns'] + hrtime( true ) - $started ) / 1e9,
					$unpushed[ $room ]['labels']
				);
			}
		}

		/**
		 * The timestamps that still count toward a rate limit: the ones
		 * within the last MESSAGE_RATE_WINDOW_S seconds.
		 *
		 * @since 0.3.0
		 *
		 * @param float[] $times Timestamps.
		 * @return float[] The recent ones.
		 */
		private function times_in_rate_window( array $times ): array {
			$window_start = microtime( true ) - self::MESSAGE_RATE_WINDOW_S;

			return array_values( array_filter( $times, static fn( $time ) => $time > $window_start ) );
		}

		/**
		 * Passes one tab's caret (where the person is in the text) on to
		 * the room's other sockets, with the sender's client id.
		 *
		 * Nothing is stored and nothing is read: a caret is only useful
		 * while it is fresh, and one daemon holds every socket of the
		 * site. A null state takes the tab's caret away.
		 *
		 * A caret the daemon will not pass on is dropped without an
		 * answer. An error answer makes a tab leave the socket for
		 * polling, which is too much for a caret.
		 *
		 * @since 0.3.0
		 *
		 * @param int   $key     Client key.
		 * @param array $message The decoded message: `room`, `client_id`, `state`.
		 * @param int   $size    The message's length in bytes.
		 */
		private function relay_caret( int $key, array $message, int $size ): void {
			$room      = $message['room'] ?? null;
			$client_id = $message['client_id'] ?? null;
			$state     = $message['state'] ?? null;

			/*
			 * The socket must sync the room already, which is where its
			 * permission to see the post was checked. The client id must
			 * be the one the socket joined the room with: the same
			 * ownership rule as for presence, so no tab can move another
			 * person's caret.
			 */
			if (
				! is_string( $room )
				|| ! isset( $this->clients[ $key ]['rooms'][ $room ] )
				|| $this->clients[ $key ]['rooms'][ $room ]['client_id'] !== $client_id
			) {
				$this->metrics()->inc( 'carets_total', array( 'result' => 'refused' ) );
				return;
			}

			if ( $size > self::MAX_CARET_SIZE || ( null !== $state && ! is_array( $state ) ) ) {
				$this->metrics()->inc( 'carets_total', array( 'result' => 'invalid' ) );
				return;
			}

			// A relay multiplies what it is given, so carets have a
			// rate limit of their own.
			$recent_times = $this->times_in_rate_window( $this->clients[ $key ]['caret_times'] ?? array() );

			if ( count( $recent_times ) >= self::CARET_RATE_LIMIT ) {
				$this->metrics()->inc( 'carets_total', array( 'result' => 'rate_limited' ) );
				return;
			}

			$recent_times[]                       = microtime( true );
			$this->clients[ $key ]['caret_times'] = $recent_times;

			$frame = wp_json_encode(
				array(
					'client_id' => $client_id,
					'room'      => $room,
					'state'     => $state,
					'type'      => 'caret',
				)
			);

			// JSON can hold a number PHP reads as infinite and cannot
			// write again, such as 1e999.
			if ( false === $frame ) {
				$this->metrics()->inc( 'carets_total', array( 'result' => 'invalid' ) );
				return;
			}

			foreach ( $this->clients as $other_key => $other ) {
				if ( $other_key === $key || ! isset( $other['rooms'][ $room ] ) || ! $other['conn']->is_open() ) {
					continue;
				}

				$other['conn']->send_text( $frame );
			}

			$this->metrics()->inc( 'carets_total', array( 'result' => 'relayed' ) );
		}

		/**
		 * The checks a socket passes before it first syncs or follows a
		 * room, mirroring the REST permission callback: the user may edit
		 * posts and sync this room, and no other user's live awareness
		 * already holds the client id. Expects the socket's user to be the
		 * current user.
		 *
		 * @since 0.0.3
		 *
		 * @param int    $key       Client key.
		 * @param string $room      Room identifier.
		 * @param int    $client_id The client id the socket names for the room.
		 * @return true|WP_Error True when allowed, otherwise why not.
		 */
		private function check_subscription( int $key, string $room, int $client_id ) {
			$data = array( 'rooms' => array( $room ) );

			if ( ! current_user_can( 'edit_posts' ) ) {
				return new WP_Error( 'rest_cannot_edit', 'You do not have permission to perform this action', $data );
			}

			if ( ! $this->sync->can_user_sync_room( $room ) ) {
				return new WP_Error( 'rest_cannot_edit', 'You do not have permission to sync this room.', $data );
			}

			if ( $this->sync->is_client_id_owned_by_another_user( $room, $client_id, (int) $this->clients[ $key ]['user_id'] ) ) {
				return new WP_Error( 'rest_cannot_edit', 'Client ID is already in use by another user.', $data );
			}

			return true;
		}

		/**
		 * The room's head cursor (its newest row id), read through the
		 * storage API: a read past every row returns nothing but refreshes
		 * the storage's cursor cache, the API's only refresh path.
		 *
		 * @since 0.0.1
		 *
		 * @param string $room Room identifier.
		 * @return int Head cursor.
		 */
		private function room_head_cursor( string $room ): int {
			$storage = $this->sync->get_storage();
			$storage->get_updates_after_cursor( $room, PHP_INT_MAX );
			return (int) $storage->get_cursor( $room );
		}

		/**
		 * Validates a room request against the same constraints as the REST
		 * route schema.
		 *
		 * @since 7.4.0
		 *
		 * @param mixed $room_request Raw room request from the message.
		 * @return array|WP_Error Normalized room request, or WP_Error if invalid.
		 */
		private function validate_room_request( $room_request ) {
			if ( ! is_array( $room_request ) ) {
				return new WP_Error( 'websocket_invalid_room', 'Room request must be an object.' );
			}

			$room = $room_request['room'] ?? null;
			if ( ! is_string( $room ) || ! preg_match( '#^[^/]+/[^/:]+(?::\S+)?$#', $room ) ) {
				return new WP_Error( 'websocket_invalid_room', 'Invalid room identifier.' );
			}

			$client_id = $room_request['client_id'] ?? null;
			if ( ! is_int( $client_id ) || $client_id < 1 ) {
				return new WP_Error( 'websocket_invalid_room', 'Invalid client_id.', array( 'rooms' => array( $room ) ) );
			}

			$after = $room_request['afterRowId'] ?? null;
			if ( ! is_int( $after ) || $after < 0 ) {
				return new WP_Error( 'websocket_invalid_room', 'Invalid after cursor.', array( 'rooms' => array( $room ) ) );
			}

			$awareness = $room_request['awareness'] ?? null;
			if ( null !== $awareness && ! is_array( $awareness ) ) {
				return new WP_Error( 'websocket_invalid_room', 'Invalid awareness state.', array( 'rooms' => array( $room ) ) );
			}

			/*
			 * Optional engine handshake stamps, forwarded VERBATIM to
			 * process_room_request like the HTTP transports forward them:
			 * they power the stale-tab engine fence (409
			 * rest_sync_engine_mismatch) and the switched-engine
			 * collection-room healing (reset_switched_room). Stripping them
			 * here used to disable both over websocket.
			 */
			$engine = $room_request['engine'] ?? null;
			if ( null !== $engine && ( ! is_string( $engine ) || '' === $engine ) ) {
				return new WP_Error( 'websocket_invalid_room', 'Invalid engine stamp.', array( 'rooms' => array( $room ) ) );
			}
			$engine_protocol = $room_request['engine_protocol'] ?? null;
			if ( null !== $engine_protocol && ( ! is_int( $engine_protocol ) || $engine_protocol < 1 ) ) {
				return new WP_Error( 'websocket_invalid_room', 'Invalid engine protocol.', array( 'rooms' => array( $room ) ) );
			}

			$presence_token = $room_request['presence_token'] ?? null;
			if ( null !== $presence_token && ( ! is_string( $presence_token ) || '' === $presence_token || strlen( $presence_token ) > 64 ) ) {
				return new WP_Error( 'websocket_invalid_room', 'Invalid presence token.', array( 'rooms' => array( $room ) ) );
			}

			$updates = $room_request['updates'] ?? null;
			if ( ! is_array( $updates ) ) {
				return new WP_Error( 'websocket_invalid_room', 'Invalid updates list.', array( 'rooms' => array( $room ) ) );
			}

			$valid_types = $this->sync->get_engine_registry()->get_all_update_types();

			$validated_updates = array();
			foreach ( $updates as $update ) {
				if ( ! is_array( $update )
					|| ! isset( $update['data'], $update['type'] )
					|| ! is_string( $update['data'] )
					|| strlen( $update['data'] ) > self::MAX_UPDATE_DATA_SIZE
					|| ! in_array( $update['type'], $valid_types, true )
				) {
					return new WP_Error( 'websocket_invalid_room', 'Invalid update.', array( 'rooms' => array( $room ) ) );
				}

				$validated_updates[] = array(
					'data' => $update['data'],
					'type' => $update['type'],
				);
			}

			$validated = array(
				'afterRowId' => $after,
				'awareness'  => $awareness,
				'client_id'  => $client_id,
				// The inspector's opt-in server envelope; process_room_request
				// gates it behind is_debug_allowed() like the REST transports.
				'debug'      => ! empty( $room_request['debug'] ),
				'room'       => $room,
				'updates'    => $validated_updates,
			);
			// Optional keys stay ABSENT when unset (the fence and the
			// healing both key on presence, mirroring the REST schema).
			if ( null !== $engine ) {
				$validated['engine'] = $engine;
			}
			if ( null !== $engine_protocol ) {
				$validated['engine_protocol'] = $engine_protocol;
			}
			if ( null !== $presence_token ) {
				$validated['presence_token'] = $presence_token;
			}

			return $validated;
		}

		/**
		 * Pushes new updates and current awareness for a room to its
		 * subscribed sockets.
		 *
		 * @since 7.4.0
		 *
		 * @param string   $room        Room identifier.
		 * @param int|null $exclude_key Client key to skip (the sender), or null.
		 */
		private function broadcast_room( string $room, ?int $exclude_key = null ): void {
			$this->enter_task( 'broadcast' );
			try {
				$this->push_room( $room, $exclude_key );
			} finally {
				$this->leave_task();
			}
		}

		/**
		 * Does the work of broadcast_room().
		 *
		 * @since 0.0.3
		 *
		 * @param string   $room        Room identifier.
		 * @param int|null $exclude_key Client key to skip (the sender), or null.
		 */
		private function push_room( string $room, ?int $exclude_key = null ): void {
			$this->refresh_engine_state( $room );

			// Convert the raw storage entries to the client_id => state map
			// clients expect (the shape process_awareness_update() responds
			// with on the REST transports); the raw entry list crashes the
			// editor's collaborator UI.
			$awareness_map = array();
			foreach ( $this->awareness()->entries( $room, WP_RTC_HTTP_Polling_Sync_Server::AWARENESS_TIMEOUT ) as $entry ) {
				$awareness_map[ $entry['client_id'] ] = $entry['state'];
			}

			foreach ( $this->clients as $other_key => $other ) {
				if ( $other_key === $exclude_key || ! isset( $other['rooms'][ $room ] ) || ! $other['conn']->is_open() ) {
					continue;
				}

				$client_id = $other['rooms'][ $room ]['client_id'];
				$cursor    = $other['rooms'][ $room ]['cursor'];

				$room_response              = $this->sync->get_engine_registry()->get_engine_for_room( $room )->get_updates_since( $room, $client_id, $cursor, array() );
				$room_response['awareness'] = $awareness_map;

				// The room generation rides pushed frames too, so a socket
				// client notices a room restart between its own requests.
				$generation = $this->sync->room_generation( $room, (int) ( $room_response['lastRowId'] ?? 0 ) );
				if ( null !== $generation ) {
					$room_response['roomResetId'] = $generation;
				}

				$this->clients[ $other_key ]['rooms'][ $room ]['cursor'] = $room_response['lastRowId'];

				$other['conn']->send_text(
					wp_json_encode(
						array(
							'rooms' => array( $room_response ),
							'type'  => 'sync',
						)
					)
				);
			}
		}

		/**
		 * Restores the web process's per-request state boundary for one
		 * room's engine. The registry holds ONE engine instance for this
		 * process's lifetime, and engines cache room state per "request";
		 * in this long-lived process that cache goes stale the moment
		 * another process (a web request, for example a tab on polling)
		 * advances the room. Called before every message-driven
		 * process_room_request and every broadcast read.
		 *
		 * An engine opts in by offering `flush_room_state_cache()`. The
		 * intent-log engine does not need it: it checks its kept copy of
		 * a room against the storage before every use.
		 *
		 * @since 0.3.0
		 *
		 * @param string $room Room identifier.
		 */
		private function refresh_engine_state( string $room ): void {
			$engine = $this->sync->get_engine_registry()->get_engine_for_room( $room );
			if ( null !== $engine && method_exists( $engine, 'flush_room_state_cache' ) ) {
				$engine->flush_room_state_cache();
			}
		}

		/**
		 * Sends an error message to a client.
		 *
		 * @since 7.4.0
		 *
		 * @param int      $key   Client key.
		 * @param WP_Error $error Error to send.
		 */
		private function send_error( int $key, WP_Error $error ): void {
			if ( ! isset( $this->clients[ $key ] ) ) {
				return;
			}

			$data = $error->get_error_data();

			$this->clients[ $key ]['conn']->send_text(
				wp_json_encode(
					array(
						'code'    => $error->get_error_code(),
						'message' => $error->get_error_message(),
						'rooms'   => is_array( $data ) && isset( $data['rooms'] ) ? $data['rooms'] : array(),
						'type'    => 'error',
					)
				)
			);
		}

		/**
		 * Runs periodic tasks: keepalive pings, idle timeouts, awareness
		 * expiry sweeps, and deferred closes.
		 *
		 * @since 7.4.0
		 */
		private function tick(): void {
			$now = microtime( true );

			if ( $this->max_lifetime > 0 && $now - $this->started_at >= $this->max_lifetime ) {
				$this->log( 'Stopping: reached the maximum lifetime' );
				$this->stop();
				return;
			}

			if ( $now - $this->database_checked_at >= self::DATABASE_CHECK_INTERVAL_S ) {
				$this->check_database();
			}
			if ( ! $this->database_ready ) {
				foreach ( $this->clients as $key => $client ) {
					if ( $client['conn']->is_open() ) {
						$client['conn']->send_close( 1013, 'Storage unavailable' );
						$client['conn']->close();
						unset( $this->clients[ $key ] );
						$this->record_connection_closed( $client, 1013 );
					}
				}
			}

			// Close connections whose write buffer has drained after a
			// deferred close (e.g. health checks and rejected handshakes).
			foreach ( $this->clients as $key => $client ) {
				if ( $client['closing'] && ! $client['conn']->has_pending_writes() ) {
					$this->disconnect( $key );
				}
			}

			/*
			 * Drop sockets that never completed the WebSocket handshake
			 * within the deadline. This is independent of last_seen, which a
			 * slow-dripping pre-upgrade connection could keep refreshing.
			 */
			foreach ( $this->clients as $key => $client ) {
				if (
					! $client['conn']->is_open()
					&& ! $client['closing']
					&& $now - $client['connected_at'] > self::HANDSHAKE_TIMEOUT_S
				) {
					$this->log( 'Closing connection: handshake deadline exceeded' );
					if ( empty( $client['metrics'] ) ) {
						$this->metrics()->inc( 'connection_failures_total', array( 'reason' => 'handshake_timeout' ) );
					}
					$this->disconnect( $key );
				}
			}

			/*
			 * Out-of-band room scan (see ROOM_SCAN_INTERVAL_S): deliver rows
			 * that landed through web requests rather than socket messages.
			 * Without this, an edit stored by a tab on polling reaches no
			 * peer on a socket, and the two never show the same document.
			 */
			if ( $now - $this->last_room_scan_at >= self::ROOM_SCAN_INTERVAL_S ) {
				$this->last_room_scan_at = $now;
				$this->enter_task( 'room_scan' );

				// The lowest received cursor among each room's subscribers.
				$sync_floors = array();
				foreach ( $this->clients as $client ) {
					if ( ! $client['conn']->is_open() ) {
						continue;
					}
					foreach ( $client['rooms'] as $room => $subscription ) {
						$cursor = (int) $subscription['cursor'];
						if ( ! isset( $sync_floors[ $room ] ) || $cursor < $sync_floors[ $room ] ) {
							$sync_floors[ $room ] = $cursor;
						}
					}
				}

				foreach ( array_keys( $sync_floors ) as $room ) {
					// One aggregate storage read per room (the head, no
					// rows); deliver only when something landed past a floor.
					$head = $this->room_head_cursor( (string) $room );
					if ( isset( $sync_floors[ $room ] ) && $head > $sync_floors[ $room ] ) {
						$this->broadcast_room( (string) $room );
					}
				}
				$this->leave_task();
			}

			// Keepalive pings and idle timeouts.
			if ( $now - $this->last_ping_at >= self::PING_INTERVAL_S ) {
				$this->last_ping_at = $now;

				foreach ( $this->clients as $key => $client ) {
					if ( $now - $client['last_seen'] > self::IDLE_TIMEOUT_S ) {
						$this->log( 'Closing idle connection' );
						$this->disconnect( $key );
						continue;
					}

					if ( $client['conn']->is_open() ) {
						$client['conn']->send_keepalive();
					}
				}
			}

			// Awareness expiry sweep.
			if ( $now - $this->last_sweep_at >= self::AWARENESS_SWEEP_INTERVAL_S ) {
				$this->last_sweep_at = $now;

				// Bound staleness of this process's own copy of the object
				// cache against changes made by web requests.
				if ( ! $this->database_ready ) {
					return;
				}
				$this->enter_task( 'sweep' );
				try {
					if ( ! $this->refresh_object_cache() ) {
						$this->stop();
						return;
					}

					$this->revalidate_clients();
					$this->sweep_awareness();
				} finally {
					$this->leave_task();
				}
			}
		}

		/**
		 * Re-validates authentication for every open socket.
		 *
		 * The handshake authenticates once, but sessions can be revoked and
		 * capabilities can change while a socket stays open. The surrounding
		 * sweep has already flushed the object cache, so these checks run
		 * against fresh data. Sockets that fail are closed with policy
		 * violation code 1008.
		 *
		 * @since 7.4.0
		 */
		private function revalidate_clients(): void {
			foreach ( $this->clients as $key => $client ) {
				if ( ! $client['conn']->is_open() || $client['user_id'] <= 0 ) {
					continue;
				}

				$cookie_user = '' !== $client['cookie']
					? wp_validate_auth_cookie( $client['cookie'], 'logged_in' )
					: false;

				if ( ! $cookie_user || (int) $cookie_user !== (int) $client['user_id'] ) {
					$this->log( 'Closing connection: session no longer valid' );
					$client['conn']->send_close( 1008, 'Session expired' );
					$this->disconnect( $key, 1008 );
					continue;
				}

				wp_set_current_user( 0 );
				wp_set_current_user( (int) $client['user_id'] );
				$allowed = current_user_can( 'edit_posts' );
				foreach ( array_keys( $client['rooms'] ) as $room ) {
					if ( ! $this->sync->can_user_sync_room( $room ) ) {
						$allowed = false;
						break;
					}
				}

				if ( ! $allowed ) {
					$this->log( 'Closing connection: user lost required capability' );
					$client['conn']->send_close( 1008, 'Insufficient permissions' );
					$this->disconnect( $key, 1008 );
				}
			}
		}

		/**
		 * Who is in a room, over whichever store is serving this process.
		 *
		 * @since 0.0.2
		 *
		 * @return WP_RTC_Awareness The awareness reader and writer.
		 */
		private function awareness(): WP_RTC_Awareness {
			return new WP_RTC_Awareness( $this->sync->get_storage() );
		}

		/**
		 * Refreshes awareness for connected clients and expires stale peers.
		 *
		 * Connected WebSocket clients only send awareness on change (unlike
		 * HTTP polling clients that refresh on every poll), so the server
		 * refreshes their timestamps while a socket remains open. Entries
		 * belonging to disconnected clients expire via the shared timeout and
		 * the removal is broadcast to the room.
		 *
		 * @since 7.4.0
		 */
		private function sweep_awareness(): void {
			$connected_clients_by_room = array();

			foreach ( $this->clients as $client ) {
				if ( ! $client['conn']->is_open() ) {
					continue;
				}

				foreach ( $client['rooms'] as $room => $room_state ) {
					$connected_clients_by_room[ $room ][ $room_state['client_id'] ] = true;
				}
			}

			$awareness = $this->awareness();
			$timeout   = WP_RTC_HTTP_Polling_Sync_Server::AWARENESS_TIMEOUT;

			foreach ( $connected_clients_by_room as $room => $connected_client_ids ) {
				$entries = $awareness->entries( $room, $timeout );

				foreach ( $entries as $entry ) {
					if ( ! isset( $connected_client_ids[ $entry['client_id'] ] ) ) {
						continue;
					}

					// Re-record the state so a quiet but connected socket is
					// not expired; the store skips the write if it can.
					$entries = $awareness->put( $room, $entry['client_id'], $entry['state'], $entry['wp_user_id'], $timeout );
				}

				// The store expires entries, so a departure shows up only as
				// a client id the last sweep had and this one does not.
				$present = array_column( $entries, 'client_id' );
				sort( $present );

				$gone                            = array_diff( $this->swept_client_ids[ $room ] ?? array(), $present );
				$this->swept_client_ids[ $room ] = $present;

				if ( ! empty( $gone ) ) {
					$this->broadcast_room( $room );
				}
			}

			// Rooms nobody is connected to no longer need a memo.
			$this->swept_client_ids = array_intersect_key( $this->swept_client_ids, $connected_clients_by_room );
		}

		/**
		 * Disconnects a client, removing its awareness entries and notifying
		 * room peers.
		 *
		 * @since 7.4.0
		 *
		 * @param int $key  Client key.
		 * @param int $code The WebSocket close code, for the metrics: the
		 *                  one the daemon sent or the peer sent. The default
		 *                  1006 is the code for a socket that ended without
		 *                  a close frame.
		 */
		private function disconnect( int $key, int $code = 1006 ): void {
			if ( ! isset( $this->clients[ $key ] ) ) {
				return;
			}

			$client = $this->clients[ $key ];

			$client['conn']->close();
			unset( $this->clients[ $key ] );
			$this->record_connection_closed( $client, $code );

			$this->enter_task( 'disconnect' );
			try {
				$this->leave_rooms( $client );
			} finally {
				$this->leave_task();
			}
		}

		/**
		 * Removes a closed socket's awareness and presence from its rooms
		 * and tells each room's other sockets. A room the same tab already
		 * joined on a newer socket is left alone: the person is still there.
		 *
		 * @since 0.0.3
		 *
		 * @param array $client The closed socket's client entry.
		 */
		private function leave_rooms( array $client ): void {
			$rooms = array_keys( $client['rooms'] );

			foreach ( $rooms as $room ) {
				if ( $this->is_client_id_connected( $room, $client['rooms'][ $room ]['client_id'] ) ) {
					continue;
				}

				// Removing the client's awareness entry immediately mirrors
				// the REST disconnect signal (awareness: null).
				if ( $client['user_id'] > 0 ) {
					wp_set_current_user( (int) $client['user_id'] );
				}
				$this->sync->update_awareness( $room, $client['rooms'][ $room ]['client_id'], null );
				// Remove presence without changing the stored working copy.
				$presence = $this->sync->get_presence();
				$token    = $client['rooms'][ $room ]['presence_token'] ?? '';
				if ( null !== $presence && '' !== $token ) {
					$presence->leave( $room, $token, (int) $client['rooms'][ $room ]['client_id'] );
				}
				$this->broadcast_room( $room );
			}
		}

		/**
		 * Whether an open socket holds a client id in a room.
		 *
		 * @since 0.3.0
		 *
		 * @param string $room      Room identifier.
		 * @param int    $client_id The client id.
		 * @return bool True when one does.
		 */
		private function is_client_id_connected( string $room, int $client_id ): bool {
			foreach ( $this->clients as $client ) {
				if ( ( $client['rooms'][ $room ]['client_id'] ?? null ) === $client_id && $client['conn']->is_open() ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Disconnects immediately if the write buffer has drained, otherwise
		 * marks the connection for closing once it does.
		 *
		 * @since 7.4.0
		 *
		 * @param int $key Client key.
		 */
		private function finish_or_mark_closing( int $key ): void {
			if ( ! isset( $this->clients[ $key ] ) ) {
				return;
			}

			if ( ! $this->clients[ $key ]['conn']->has_pending_writes() ) {
				$this->disconnect( $key );
				return;
			}

			$this->clients[ $key ]['closing'] = true;
		}

		/**
		 * The daemon's metrics, registered on first use.
		 *
		 * Names and labels follow WPVIP's Node.js collaboration server
		 * where the two servers do the same thing, so one dashboard reads
		 * both. Label values come from fixed lists: a value taken from a
		 * request would let a client create series without limit.
		 *
		 * @since 0.0.3
		 *
		 * @return WP_RTC_Metrics The metrics.
		 */
		private function metrics(): WP_RTC_Metrics {
			if ( null !== $this->metrics ) {
				return $this->metrics;
			}

			/**
			 * Filters the prefix of the sync daemon's metric names. Read
			 * once, when the daemon records its first metric.
			 *
			 * @since 0.0.3
			 *
			 * @param string $prefix Prefix without the joining underscore:
			 *                       `wp_rtc` gives `wp_rtc_messages_total`.
			 */
			$metrics = new WP_RTC_Metrics(
				(string) apply_filters( 'wp_rtc_metrics_prefix', WP_RTC_Metrics::DEFAULT_PREFIX ),
				array( 'server' => self::METRICS_SERVER )
			);

			$metrics->gauge( 'active_connections', 'Number of currently active WebSocket connections' );
			$metrics->gauge( 'active_collaborators', 'Number of active collaborators (unique WordPress users by user_id)' );
			$metrics->gauge( 'active_room_connections', 'Number of rooms synced, counted once per connection' );
			$metrics->histogram(
				'peak_rooms_per_connection',
				'Peak number of rooms synced at one time per connection',
				array( 0, 1, 2, 3, 4, 5, 6, 7, 8, 10, 12, 16, 20, 40 )
			);
			$metrics->counter( 'messages_total', 'Total number of WebSocket messages received' );
			$metrics->counter( 'message_bytes_total', 'Total bytes of WebSocket messages received' );
			$metrics->counter( 'carets_total', 'Total number of caret messages received, by what the daemon did with them', array( 'result' ) );
			$metrics->counter( 'connections_opened_total', 'Total number of WebSocket connections opened' );
			$metrics->counter( 'connections_closed_total', 'Total number of WebSocket connections closed', array( 'code' ) );
			$metrics->counter( 'room_connections_closed_total', 'Total number of room connections closed or refused', array( 'reason' ) );
			$metrics->counter( 'connection_failures_total', 'Total number of WebSocket connection failures', array( 'reason' ) );
			$metrics->histogram(
				'connection_duration_seconds',
				'Duration of WebSocket connections in seconds',
				array( 1, 5, 15, 30, 60, 300, 900, 1800, 3600, 14400 )
			);
			$metrics->histogram(
				'message_duration_seconds',
				'Time to handle one room request of an inbound message, by request type and room kind. Includes the push to the room\'s other connections.',
				array( 0.0001, 0.0005, 0.001, 0.005, 0.01, 0.05, 0.1, 0.5, 1, 3, 10 ),
				array( 'type', 'room_kind', 'is_collection' )
			);
			$metrics->counter( 'loop_busy_seconds_total', 'Total seconds the event loop spent working instead of waiting for socket activity' );
			$metrics->histogram(
				'loop_tick_duration_seconds',
				'Seconds of work in one pass of the event loop. Every connection waits for the pass to end.',
				array( 0.0001, 0.00025, 0.0005, 0.001, 0.0025, 0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5 )
			);
			$metrics->counter( 'work_seconds_total', 'Total seconds the event loop spent working, by task. The tasks add up to the busy seconds.', array( 'task' ) );
			$metrics->counter( 'db_queries_total', 'Total number of database queries the process has run' );

			$this->metrics = $metrics;
			return $metrics;
		}

		/**
		 * The scrape body: the numbers the daemon counts as it works, plus
		 * the ones it reads at this moment.
		 *
		 * @since 0.0.3
		 *
		 * @global wpdb $wpdb WordPress database abstraction object.
		 *
		 * @return string Metrics in the Prometheus text format.
		 */
		public function render_metrics(): string {
			global $wpdb;

			$connections = 0;
			$rooms       = 0;
			$users       = array();
			foreach ( $this->clients as $client ) {
				if ( ! $client['conn']->is_open() ) {
					continue;
				}
				++$connections;
				$rooms += count( $client['rooms'] );
				if ( $client['user_id'] > 0 ) {
					$users[ (int) $client['user_id'] ] = true;
				}
			}

			$metrics = $this->metrics();
			$metrics->set( 'active_connections', $connections );
			$metrics->set( 'active_collaborators', count( $users ) );
			$metrics->set( 'active_room_connections', $rooms );
			$metrics->set( 'db_queries_total', (int) $wpdb->num_queries );

			return $metrics->render();
		}

		/**
		 * The value of the `server` label on every metric. A host that
		 * gives the metrics the names of another server's metrics uses the
		 * label to tell the two servers apart: the other server's series
		 * have no `server` label.
		 *
		 * @since 0.0.3
		 * @var string
		 */
		const METRICS_SERVER = 'wp-wss';

		/**
		 * Metric labels of a room that is not one a socket may sync.
		 *
		 * @since 0.0.3
		 * @var array<string, string>
		 */
		const UNKNOWN_ROOM_LABELS = array(
			'is_collection' => 'false',
			'room_kind'     => 'other',
		);

		/**
		 * The metric labels for a room: its kind from a fixed list, and
		 * whether it is a list of items instead of one item. The text of
		 * a room name never becomes a label value, because a client
		 * chooses that text.
		 *
		 * @since 0.0.3
		 *
		 * @param string $room Room identifier, `kind/name` or `kind/name:id`.
		 * @return array{room_kind: string, is_collection: string} The labels.
		 */
		public static function room_metric_labels( string $room ): array {
			if ( ! preg_match( '#^([^/]+)/([^/:]+)(:\S+)?$#', $room, $match ) ) {
				return self::UNKNOWN_ROOM_LABELS;
			}

			$entity = $match[1] . '/' . $match[2];
			if ( in_array( $entity, array( 'postType/post', 'taxonomy/category', 'taxonomy/post_tag', 'root/comment' ), true ) ) {
				$room_kind = $entity;
			} elseif ( in_array( $match[1], array( 'postType', 'taxonomy', 'root' ), true ) ) {
				$room_kind = $match[1] . '/other';
			} else {
				return self::UNKNOWN_ROOM_LABELS;
			}

			return array(
				'is_collection' => isset( $match[3] ) ? 'false' : 'true',
				'room_kind'     => $room_kind,
			);
		}

		/**
		 * The metric label for a refused handshake.
		 *
		 * @since 0.0.3
		 *
		 * @param WP_Error $error What authenticate_handshake() returned.
		 * @return string The reason.
		 */
		private static function handshake_failure_reason( WP_Error $error ): string {
			$data = $error->get_error_data();
			if ( is_array( $data ) && isset( $data['reason'] ) ) {
				return (string) $data['reason'];
			}

			$reasons = array(
				'rest_cannot_edit'         => 'cannot_edit',
				'websocket_bad_origin'     => 'origin_not_allowed',
				'websocket_invalid_cookie' => 'invalid_cookie',
			);

			return $reasons[ $error->get_error_code() ] ?? 'other';
		}

		/**
		 * Counts the end of a socket that had become a WebSocket. A socket
		 * that never did (a probe, a scrape, a refused handshake) is not a
		 * closed connection.
		 *
		 * @since 0.0.3
		 *
		 * @param array $client The socket's client entry.
		 * @param int   $code   The WebSocket close code.
		 */
		private function record_connection_closed( array $client, int $code ): void {
			$opened_at = (float) ( $client['opened_at'] ?? 0 );
			if ( $opened_at <= 0 ) {
				return;
			}

			$metrics = $this->metrics();
			// A peer can send any code, so only the standard ones are labels.
			$metrics->inc( 'connections_closed_total', array( 'code' => $code >= 1000 && $code <= 1015 ? (string) $code : 'other' ) );
			$metrics->observe( 'connection_duration_seconds', microtime( true ) - $opened_at );
			$metrics->observe( 'peak_rooms_per_connection', (int) ( $client['peak_rooms'] ?? 0 ) );
			if ( ! empty( $client['rooms'] ) ) {
				$metrics->inc( 'room_connections_closed_total', array( 'reason' => 'physical_connection_close' ), count( $client['rooms'] ) );
			}
		}

		/**
		 * Starts counting work time: the loop has stopped waiting.
		 *
		 * @since 0.0.3
		 */
		private function begin_work(): void {
			$this->task_stack = array();
			$this->work_mark  = hrtime( true );
		}

		/**
		 * Stops counting work time: the loop is about to wait.
		 *
		 * @since 0.0.3
		 */
		private function end_work(): void {
			$this->count_work();
			$this->work_mark = 0;
		}

		/**
		 * Adds the work time since the last count to the task the loop is
		 * inside. Does nothing while the loop is not counting, which is
		 * also the case when a test calls one of the loop's steps directly.
		 *
		 * @since 0.0.3
		 */
		private function count_work(): void {
			if ( 0 === $this->work_mark ) {
				return;
			}

			$now                 = hrtime( true );
			$elapsed             = $now - $this->work_mark;
			$this->work_mark     = $now;
			$this->tick_work_ns += $elapsed;

			$task = array() === $this->task_stack ? 'other' : $this->task_stack[ count( $this->task_stack ) - 1 ];
			$this->metrics()->inc( 'work_seconds_total', array( 'task' => $task ), $elapsed / 1e9 );
		}

		/**
		 * Enters a task. Work time from here to the matching leave_task()
		 * goes to this task, except the time inside a task entered later.
		 *
		 * @since 0.0.3
		 *
		 * @param string $task One of `handshake`, `message`, `broadcast`,
		 *                     `room_scan`, `sweep`, `disconnect`.
		 */
		private function enter_task( string $task ): void {
			$this->count_work();
			$this->task_stack[] = $task;
		}

		/**
		 * Leaves the task entered last.
		 *
		 * @since 0.0.3
		 */
		private function leave_task(): void {
			$this->count_work();
			array_pop( $this->task_stack );
		}

		/**
		 * Records the work of one finished pass of the loop.
		 *
		 * @since 0.0.3
		 */
		private function record_loop_tick(): void {
			$seconds            = $this->tick_work_ns / 1e9;
			$this->tick_work_ns = 0;

			$this->metrics()->inc( 'loop_busy_seconds_total', array(), $seconds );
			$this->metrics()->observe( 'loop_tick_duration_seconds', $seconds );
		}

		/**
		 * Extracts scheme://host[:port] from a URL.
		 *
		 * @since 7.4.0
		 *
		 * @param string $url URL to parse.
		 * @return string Origin, or empty string if the URL is unparsable.
		 */
		private function get_url_origin( string $url ): string {
			$parts = wp_parse_url( $url );

			if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
				return '';
			}

			$origin = $parts['scheme'] . '://' . $parts['host'];

			if ( ! empty( $parts['port'] ) ) {
				$origin .= ':' . $parts['port'];
			}

			return $origin;
		}

		/**
		 * Reads a cookie value from a raw Cookie header.
		 *
		 * @since 7.4.0
		 *
		 * @param string $cookie_header Raw Cookie header value.
		 * @param string $name          Cookie name to find.
		 * @return string Cookie value (URL-decoded), or empty string.
		 */
		private function get_cookie_value( string $cookie_header, string $name ): string {
			foreach ( explode( ';', $cookie_header ) as $pair ) {
				$parts = explode( '=', trim( $pair ), 2 );

				if ( 2 === count( $parts ) && $parts[0] === $name ) {
					return rawurldecode( $parts[1] );
				}
			}

			return '';
		}

		/**
		 * Logs a message to WP-CLI when available, or the PHP error log.
		 *
		 * @since 7.4.0
		 *
		 * @param string $message Message to log.
		 */
		private function log( string $message ): void {
			if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
				WP_CLI::log( '[wp-rtc-ws] ' . $message );
				return;
			}

			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[wp-rtc-ws] ' . $message );
		}
	}
}

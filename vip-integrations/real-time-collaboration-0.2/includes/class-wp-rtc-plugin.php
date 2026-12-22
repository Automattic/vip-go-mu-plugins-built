<?php
/**
 * WP_RTC_Plugin class
 *
 * @package WPRealTimeCollaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_RTC_Plugin' ) ) {

	/**
	 * Plugin bootstrap: loads and registers the sync engines and transports
	 * this plugin provides, and the admin settings screen for selecting them.
	 *
	 * The plugin owns the whole server side: the WP_RTC_Engine,
	 * WP_RTC_Transport and WP_RTC_Storage contracts, the two registries,
	 * room names and permissions, the REST routes, and the settings printed
	 * for the browser (all under `includes/server/`), plus the engine and
	 * the transports that register through the `wp_rtc_engines` and
	 * `wp_rtc_transports` filters. Gutenberg supplies the editor, a filter
	 * to switch collaboration on, and the one place where the plugin's
	 * browser code registers.
	 *
	 * @since 0.1.0
	 */
	final class WP_RTC_Plugin {
		/**
		 * Singleton instance.
		 *
		 * @since 0.1.0
		 * @var WP_RTC_Plugin|null
		 */
		private static ?WP_RTC_Plugin $instance = null;

		/**
		 * Returns the singleton instance.
		 *
		 * @since 0.1.0
		 *
		 * @return WP_RTC_Plugin Instance.
		 */
		public static function instance(): WP_RTC_Plugin {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Private constructor (use instance()).
		 *
		 * @since 0.1.0
		 */
		private function __construct() {}

		/**
		 * Boots the plugin: upgrades the storage tables when needed, then
		 * loads and registers everything.
		 *
		 * @since 0.1.0
		 *
		 * @return void
		 */
		public function boot(): void {
			/*
			 * The storage tables come first: a plugin update that ships a
			 * newer schema upgrades here (activation hooks do not fire on
			 * updates). A site that cannot create the tables keeps working
			 * on the fallback storage (see wp_rtc_get_storage()) and is
			 * told so.
			 */
			if ( ! WP_RTC_Table_Schema::maybe_upgrade() ) {
				add_action( 'admin_notices', array( $this, 'render_storage_unavailable_notice' ) );
			}
			if ( defined( 'WP_CLI' ) && WP_CLI ) {
				require_once WP_RTC_PATH . 'includes/storage/class-wp-rtc-table-storage-cli-command.php';
			}

			$this->load();
			$this->register();
		}

		/**
		 * Requires the plugin's PHP classes.
		 *
		 * @since 0.1.0
		 *
		 * @return void
		 */
		private function load(): void {
			// The server contracts and registries. Gutenberg used to
			// provide these (the functions file is loaded by the plugin
			// entry, ahead of activation).
			$server = WP_RTC_PATH . 'includes/server/';
			require_once $server . 'interface-wp-rtc-storage.php';
			require_once $server . 'class-wp-rtc-post-meta-storage.php';
			require_once $server . 'class-wp-rtc-config.php';
			require_once $server . 'interface-wp-rtc-engine.php';
			require_once $server . 'class-wp-rtc-engine-registry.php';
			require_once $server . 'interface-wp-rtc-transport.php';
			require_once $server . 'class-wp-rtc-transport-registry.php';

			// Room storage over the plugin's own tables (the schema class is
			// loaded by the plugin entry, ahead of activation).
			require_once WP_RTC_PATH . 'includes/storage/class-wp-rtc-table-storage.php';

			// Shared concurrency primitives (Core-style lock + optimistic
			// CAS), each with a filterable drop-in backend seam.
			require_once WP_RTC_PATH . 'includes/storage/interface-wp-rtc-lock-backend.php';
			require_once WP_RTC_PATH . 'includes/storage/interface-wp-rtc-cas-backend.php';
			require_once WP_RTC_PATH . 'includes/storage/class-wp-rtc-room-lock.php';
			require_once WP_RTC_PATH . 'includes/storage/class-wp-rtc-atomic-option.php';

			// Awareness and the tab list, behind the same kind of drop-in seam as the lock.
			require_once WP_RTC_PATH . 'includes/presence/interface-wp-rtc-awareness-backend.php';
			require_once WP_RTC_PATH . 'includes/presence/class-wp-rtc-awareness.php';
			require_once WP_RTC_PATH . 'includes/presence/class-wp-rtc-presence-api-awareness-backend.php';
			require_once WP_RTC_PATH . 'includes/presence/interface-wp-rtc-tab-list-backend.php';
			require_once WP_RTC_PATH . 'includes/presence/class-wp-rtc-presence-api-tab-list-backend.php';

			// Code the base provides to more than one engine.
			require_once WP_RTC_PATH . 'includes/shared/class-wp-rtc-block-identity.php';
			require_once WP_RTC_PATH . 'includes/shared/class-wp-rtc-post-genesis-props.php';

			/*
			 * The Delta library the intent-log engine does its text math
			 * with (a copy, pinned in delta-php-pin.json). Another plugin
			 * may ship the same library under the same namespace, and
			 * loading it twice is a fatal error. So the first copy loaded
			 * wins.
			 */
			if ( ! class_exists( 'Automattic\\Delta\\Delta' ) ) {
				$delta = WP_RTC_PATH . 'includes/lib/delta-php/';
				require_once $delta . 'EncodingException.php';
				require_once $delta . 'Utf16.php';
				require_once $delta . 'Util.php';
				require_once $delta . 'AttributeMap.php';
				require_once $delta . 'Op.php';
				require_once $delta . 'OpIterator.php';
				require_once $delta . 'EmbedHandler.php';
				require_once $delta . 'Delta.php';
			}

			$engines = WP_RTC_PATH . 'includes/engines/';
			require_once $engines . 'intent-log/class-wp-intent-log-text-ops.php';
			require_once $engines . 'intent-log/class-wp-intent-log-document.php';
			require_once $engines . 'intent-log/class-wp-intent-log-planner.php';
			require_once $engines . 'intent-log/class-wp-intent-log-rich-text.php';
			require_once $engines . 'intent-log/class-wp-intent-log-engine.php';
			require_once $engines . 'intent-log/class-wp-intent-log-document-diff.php';
			require_once $engines . 'intent-log/class-wp-intent-log-base-seq-preflight.php';

			$transports = WP_RTC_PATH . 'includes/transports/';
			require_once $transports . 'class-wp-rtc-connection.php';
			require_once $transports . 'class-wp-rtc-http-polling-sync-server.php';
			require_once $transports . 'websocket/class-wp-websocket-connection.php';
			require_once $transports . 'websocket/class-wp-websocket-sync-server.php';
			require_once $transports . 'websocket/class-wp-websocket-sync-transport.php';
			if ( defined( 'WP_CLI' ) && WP_CLI ) {
				require_once $transports . 'websocket/class-wp-rtc-server-cli-command.php';
			}
			require_once WP_RTC_PATH . 'includes/presence/class-wp-rtc-advisory-presence.php';

			/*
			 * Diagnostics are development tools, deliberately kept OUT of the
			 * production path: these files only load on local/development
			 * sites (wp-env reports 'local'), or when a site opts in
			 * explicitly by defining the WP_RTC_DIAGNOSTICS
			 * constant. The room CLI is WP-CLI-only; session capture and the
			 * per-request benchmark log hook web requests too (both are
			 * no-ops until a capture session is started / a request carries
			 * the X-RTC-Test tag).
			 */
			$diagnostics_allowed = in_array( wp_get_environment_type(), array( 'local', 'development' ), true )
				|| ( defined( 'WP_RTC_DIAGNOSTICS' ) && WP_RTC_DIAGNOSTICS );
			if ( $diagnostics_allowed ) {
				$diagnostics = WP_RTC_PATH . 'includes/diagnostics/';
				require_once $diagnostics . 'class-wp-rtc-request-log.php';
				require_once $diagnostics . 'class-wp-rtc-session-capture.php';
				( new WP_RTC_Request_Log() )->register();
				( new WP_RTC_Session_Capture() )->register();
				if ( defined( 'WP_CLI' ) && WP_CLI ) {
					require_once $diagnostics . 'class-wp-rtc-rooms-cli-command.php';
					require_once $diagnostics . 'class-wp-rtc-capture-cli-command.php';
					require_once $diagnostics . 'class-wp-rtc-bench-log-cli-command.php';
				}
			}

			require_once WP_RTC_PATH . 'includes/admin/class-wp-rtc-settings.php';
		}

		/**
		 * Registers the server hooks, the engine and the transports, and
		 * wires the admin settings screen.
		 *
		 * @since 0.1.0
		 *
		 * @return void
		 */
		private function register(): void {
			// The on/off switch. Gutenberg follows the plugin's setting.
			add_filter( 'wp_is_collaboration_enabled', 'wp_rtc_filter_collaboration_enabled' );

			// What Gutenberg used to do for the server side.
			add_action( 'init', 'wp_rtc_register_storage_post_type' );
			add_action( 'rest_api_init', 'wp_rtc_register_rest_routes' );
			add_action( 'admin_init', 'wp_rtc_print_client_settings' );

			add_filter( 'wp_rtc_awareness_backend', array( $this, 'filter_awareness_backend' ) );
			add_filter( 'wp_rtc_tab_list_backend', array( $this, 'filter_tab_list_backend' ) );
			add_filter( 'wp_rtc_engines', array( $this, 'register_engines' ), 10, 2 );
			WP_Intent_Log_Base_Seq_Preflight::register();
			add_filter( 'wp_rtc_transports', array( $this, 'register_transports' ), 10, 3 );
			add_filter( 'wp_rtc_transport_client_config', array( $this, 'filter_transport_client_config' ), 10, 2 );
			add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_assets' ) );
			( new WP_RTC_Advisory_Presence() )->register();

			( new WP_RTC_Settings() )->register();
		}

		/**
		 * Hands awareness to the Presence API plugin when that plugin is
		 * active and recording, replacing only the default the way storage
		 * does, so another plugin's backend is respected.
		 *
		 * @since 0.0.2
		 *
		 * @param WP_RTC_Awareness_Backend|null $backend The backend so far.
		 * @return WP_RTC_Awareness_Backend|null Backend to use.
		 */
		public function filter_awareness_backend( $backend ) {
			if ( null === $backend && WP_RTC_Presence_API_Awareness_Backend::is_available() ) {
				return new WP_RTC_Presence_API_Awareness_Backend();
			}
			return $backend;
		}

		/**
		 * Hands the tab list to the Presence API when it is available.
		 *
		 * @since 0.0.3
		 *
		 * @param WP_RTC_Tab_List_Backend|null $backend The backend so far.
		 * @return WP_RTC_Tab_List_Backend|null Backend to use.
		 */
		public function filter_tab_list_backend( $backend ) {
			if ( null === $backend && WP_RTC_Presence_API_Tab_List_Backend::is_available() ) {
				return new WP_RTC_Presence_API_Tab_List_Backend();
			}
			return $backend;
		}

		/**
		 * Adds this plugin's engines to the framework's engine registry.
		 *
		 * @since 0.1.0
		 *
		 * @param WP_RTC_Engine[] $engines Engines to register.
		 * @param WP_RTC_Storage  $storage Storage backend.
		 * @return WP_RTC_Engine[] Engines including this plugin's.
		 */
		public function register_engines( array $engines, WP_RTC_Storage $storage ): array {
			// The framework's conventional default is intent-log
			// (WP_RTC_Engine_Registry::DEFAULT_ENGINE), used when the
			// room has no code override. Registration order only
			// matters as the fallback when a CONFIGURED slug is not
			// registered (misconfiguration degrades to the first engine).
			$engines[] = new WP_Intent_Log_Engine( $storage );
			return $engines;
		}

		/**
		 * Adds this plugin's transports to the framework's transport registry.
		 *
		 * @since 0.1.0
		 *
		 * @param WP_RTC_Transport[]     $transports Transports to register.
		 * @param WP_RTC_Storage         $storage    Storage backend.
		 * @param WP_RTC_Engine_Registry $engines    Engine registry.
		 * @return WP_RTC_Transport[] Transports including this plugin's.
		 */
		public function register_transports( array $transports, WP_RTC_Storage $storage, WP_RTC_Engine_Registry $engines ): array {
			$transports[] = new WP_RTC_HTTP_Polling_Sync_Server( $storage, $engines );
			$transports[] = new WP_WebSocket_Sync_Transport( $storage, $engines );
			return $transports;
		}

		/**
		 * Supplies transport-specific client connection metadata for the
		 * framework's collaboration announcement
		 * (`window._wpCollaborationTransportConfig`): the framework carries no
		 * transport-specific knowledge, so the WebSocket transport's socket
		 * URL must be announced from here. Without it the client's socket
		 * provider has no URL to connect to, and its rooms stay on polling.
		 *
		 * @since 0.1.0
		 *
		 * @param array    $config     Client config keyed by transport slug.
		 * @param string[] $transports Announced transport slugs.
		 * @return array Config including the socket URL when announced.
		 */
		public function filter_transport_client_config( $config, $transports ): array {
			$config = is_array( $config ) ? $config : array();
			if ( in_array( WP_WebSocket_Sync_Transport::TRANSPORT_SLUG, (array) $transports, true ) ) {
				// No address set means no daemon: the browser gets an empty
				// address, does not try the socket, and polls.
				$config[ WP_WebSocket_Sync_Transport::TRANSPORT_SLUG ] = array(
					'url' => WP_WebSocket_Sync_Transport::has_socket_address() ? WP_WebSocket_Sync_Transport::get_socket_url() : '',
				);
			}
			return $config;
		}

		/**
		 * Enqueues the plugin's browser script in the editor when
		 * collaboration is on.
		 *
		 * The script registers the plugin's engine and transports with the
		 * editor as it loads. Without it the editor has nothing to sync
		 * with and falls back to the post lock.
		 *
		 * @since 0.1.0
		 *
		 * @return void
		 */
		public function enqueue_editor_assets(): void {
			if ( ! wp_rtc_is_collaboration_enabled() ) {
				return;
			}

			$bundle = WP_RTC_PATH . 'build/wp-rtc.js';
			$asset  = WP_RTC_PATH . 'build/wp-rtc.asset.php';
			if ( file_exists( $bundle ) && file_exists( $asset ) ) {
				$meta = require $asset;

				/*
				 * Plugin-owned client settings (the framework announcement
				 * stays untouched): the short-polling interval and the
				 * slow awareness mode, both stored in seconds and passed
				 * in milliseconds for the client's timers.
				 */
				$polling_interval   = 0;
				$awareness_interval = 0;
				if ( class_exists( 'WP_RTC_Settings' ) ) {
					$polling_interval   = WP_RTC_Settings::polling_interval();
					$awareness_interval = WP_RTC_Settings::awareness_interval();
				}

				$dependencies = isset( $meta['dependencies'] ) ? $meta['dependencies'] : array();

				wp_enqueue_script(
					'wp-rtc',
					WP_RTC_URL . 'build/wp-rtc.js',
					$dependencies,
					isset( $meta['version'] ) ? $meta['version'] : WP_RTC_VERSION,
					true
				);

				// The conflict review dialogs' stylesheet (the in-canvas
				// cards carry their own styles inline).
				$style = WP_RTC_PATH . 'build/style-wp-rtc.css';
				if ( file_exists( $style ) ) {
					wp_enqueue_style(
						'wp-rtc',
						WP_RTC_URL . 'build/style-wp-rtc.css',
						array( 'wp-components' ),
						isset( $meta['version'] ) ? $meta['version'] : WP_RTC_VERSION
					);
				}

				$settings = array(
					'httpPollingIntervalMs' => max( 0, min( 25, $polling_interval ) ) * 1000,
					'awarenessIntervalMs'   => $awareness_interval * 1000,
				);

				/*
				 * Whether the user may approve markup held for
				 * unfiltered-HTML review. This only decides what the review
				 * UI shows: the server checks the authoring user's capability
				 * again on every write. The framework prints the same flag
				 * as a global of its own. The plugin reads this one so the
				 * UI outlives the framework's globals.
				 */
				$settings['canUnfilteredHtml'] = current_user_can( 'unfiltered_html' );

				/*
				 * The advisory channel's per-tab settings: this tab's
				 * presence token (stamped now, so a joiner is visible to the
				 * first tab's next heartbeat), whether anyone else is already
				 * there, and the WebRTC configuration. Only on a single-post
				 * editor screen; other block-editor screens (widgets, site
				 * editor) have no per-post room to discover peers in, and
				 * keep the always-on polling cadence.
				 */
				$post = get_post();
				if ( $post instanceof WP_Post ) {
					$advisory = ( new WP_RTC_Advisory_Presence() )->editor_settings( $post );
					if ( null !== $advisory ) {
						$settings['advisory'] = $advisory;
					}
				}

				wp_add_inline_script(
					'wp-rtc',
					'window._wpRtcSettings = ' . wp_json_encode( $settings ) . ';',
					'before'
				);
			}
		}

		/**
		 * Admin notice shown when the storage tables could not be created:
		 * collaboration keeps working on the framework's post-meta storage
		 * until they can be.
		 *
		 * @since 0.0.1
		 *
		 * @return void
		 */
		public function render_storage_unavailable_notice(): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( 'Real-Time Collaboration could not create its collaboration storage tables (the database user may lack the CREATE TABLE privilege). Real-time collaboration is running on the slower post-meta storage until they exist; run "wp collaboration storage install" once the privilege is granted.', 'real-time-collaboration' );
			echo '</p></div>';
		}
	}
}

<?php
/**
 * WP_RTC_Settings class
 *
 * @package WPRealTimeCollaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_RTC_Settings' ) ) {

	/**
	 * Settings for collaboration, transport, and block presence.
	 * The transport field stores the transport and WebRTC advisory options.
	 * WordPress cookies and an exact Origin check authenticate WebSockets.
	 *
	 * @since 0.1.0
	 */
	final class WP_RTC_Settings {
		/**
		 * Settings group / page slug.
		 *
		 * @since 0.1.0
		 * @var string
		 */
		const PAGE = 'wp-rtc';

		/**
		 * Option holding the on/off switch for real-time collaboration.
		 * Unset means on. wp_rtc_is_enabled_setting() reads it.
		 *
		 * @since 0.0.3
		 * @var string
		 */
		const ENABLED_OPTION = 'wp_rtc_enabled';

		/**
		 * Option storing the active transport slug.
		 *
		 * @since 0.1.0
		 * @var string
		 */
		const TRANSPORT_OPTION = 'wp_rtc_transport';

		/**
		 * The plugin's own default transport: WebSocket, with polling as
		 * its backup. A site can set another default in code (see
		 * `wp_rtc_get_default_transport_slug()`).
		 *
		 * @since 0.0.3
		 * @var string
		 */
		const TRANSPORT_DEFAULT = 'websocket';

		/**
		 * The form field behind the "Transport" list. NOT an option: its
		 * sanitize callback writes the transport and advisory options and
		 * the value itself is never stored (see register()).
		 *
		 * @since 0.0.1
		 * @var string
		 */
		const DELIVERY_FIELD = 'wp_rtc_delivery';

		const DELIVERY_POLLING        = 'polling';
		const DELIVERY_POLLING_WEBRTC = 'polling-webrtc';
		const DELIVERY_WEBSOCKET      = 'websocket';

		/**
		 * Option storing the HTTP short-polling interval in SECONDS: how
		 * often a tab asks the server for changes while collaborating
		 * without an advisory channel covering every peer. Unset (or 0,
		 * the first release's "built-in") means POLLING_INTERVAL_DEFAULT.
		 * Capped at 25 so polling always beats the server's 30-second
		 * awareness timeout.
		 *
		 * @since 0.4.0
		 * @var string
		 */
		const POLLING_INTERVAL_OPTION = 'wp_rtc_polling_interval';

		/**
		 * The polling interval in seconds when none is set.
		 *
		 * @since 0.0.1
		 * @var int
		 */
		const POLLING_INTERVAL_DEFAULT = 5;

		/**
		 * Option enabling the WebRTC advisory channel, or empty for off.
		 *
		 * @since 0.0.1
		 * @var string
		 */
		const ADVISORY_OPTION  = 'wp_rtc_advisory_channel';
		const ADVISORY_WEBRTC  = 'webrtc-advisory';
		const ADVISORY_DEFAULT = self::ADVISORY_WEBRTC;

		/**
		 * Option: the WebSocket URL editor tabs connect to for the
		 * WebSocket TRANSPORT — the plugin's sync daemon. Empty (the
		 * default) means `ws://<WP_RTC_WEBSOCKET_HOST>:<WP_RTC_WEBSOCKET_PORT>`;
		 * the `wp_rtc_websocket_url` filter still applies last.
		 *
		 * @since 0.0.1
		 * @var string
		 */
		const WEBSOCKET_URL_OPTION = 'wp_rtc_websocket_url';

		/**
		 * Option holding the slow awareness interval in SECONDS. 0 keeps
		 * live carets: each person sees where the others are in the text.
		 * Carets are passed on and never stored. Any other value switches
		 * every editor tab to block-level presence exchanged once per
		 * interval: each tab names the block its selection is in and
		 * peers draw an outline and an avatar on it. A site uses one of
		 * the two. See docs/transports.md.
		 *
		 * @since 0.0.1
		 * @var string
		 */
		const AWARENESS_INTERVAL_OPTION = 'wp_rtc_awareness_interval';

		/**
		 * The largest interval between block presence updates, in seconds.
		 *
		 * @since 0.0.1
		 * @var int
		 */
		const AWARENESS_INTERVAL_MAX = 120;

		/**
		 * Registers the admin page, settings, and the transport filter.
		 *
		 * @since 0.1.0
		 *
		 * @return void
		 */
		public function register(): void {
			add_action( 'admin_menu', array( $this, 'add_menu' ) );
			add_action( 'init', array( $this, 'register_options' ) );
			add_action( 'admin_init', array( $this, 'register_settings' ) );

			// The "Transport" list writes two options and stores nothing
			// itself: answering with the old value makes update_option()
			// a no-op for the field's own name.
			add_filter(
				'pre_update_option_' . self::DELIVERY_FIELD,
				static function ( $value, $old_value ) {
					unset( $value );
					return $old_value;
				},
				10,
				2
			);

			// Feed the stored transport choice to the framework.
			add_filter(
				'wp_collaboration_transport',
				function ( $default_slug ) {
					$stored = self::stored_transport();
					return '' !== $stored ? $stored : $default_slug;
				}
			);
		}

		/**
		 * The stored transport slug.
		 *
		 * @since 0.0.2
		 *
		 * @return string The transport slug, or '' when none is stored.
		 */
		public static function stored_transport(): string {
			return (string) get_option( self::TRANSPORT_OPTION, '' );
		}

		/**
		 * The transport choices, read from the framework's transport registry
		 * so every registered transport appears.
		 *
		 * @since 0.1.0
		 *
		 * @return array<string, string> Transport choices (slug => label).
		 */
		public static function transport_choices(): array {
			$labels  = array(
				'http-polling' => __( 'Short-polling', 'real-time-collaboration' ),
				'websocket'    => __( 'WebSocket (default)', 'real-time-collaboration' ),
			);
			$choices = array();

			foreach ( array_keys( wp_rtc_get_transport_registry()->get_transports() ) as $slug ) {
				$choices[ $slug ] = $labels[ $slug ] ?? $slug;
			}
			if ( empty( $choices ) ) {
				$choices = $labels;
			}
			return $choices;
		}

		/**
		 * The "Transport" list: each entry is one (transport, advisory
		 * channel) pair. The WebSocket transport carries everything
		 * itself while connected; the WebRTC advisory channel it stores is
		 * what serves when the connection is down and tabs fall back to
		 * polling.
		 *
		 * @since 0.0.1
		 *
		 * @return array<string, array{transport: string, advisory: string, label: string, description: string}> Choices.
		 */
		public static function delivery_choices(): array {
			return array(
				self::DELIVERY_POLLING        => array(
					'transport'   => 'http-polling',
					'advisory'    => '',
					'label'       => __( 'Polling', 'real-time-collaboration' ),
					'description' => __( 'The editor polls the server on an interval.', 'real-time-collaboration' ),
				),
				self::DELIVERY_POLLING_WEBRTC => array(
					'transport'   => 'http-polling',
					'advisory'    => self::ADVISORY_WEBRTC,
					'label'       => __( 'Polling with a WebRTC advisory channel', 'real-time-collaboration' ),
					'description' => __( 'Peers connect to each other to share announcements and poll for updates only when needed. WebRTC connectivity is not guaranteed. Peers fall back to polling on failure.', 'real-time-collaboration' ),
				),
				self::DELIVERY_WEBSOCKET      => array(
					'transport'   => 'websocket',
					'advisory'    => self::ADVISORY_WEBRTC,
					'label'       => __( 'WebSocket, with polling as the backup (default)', 'real-time-collaboration' ),
					'description' => __( 'Updates are exchanged over a persistent socket connection to the sync daemon. A tab polls until its socket opens and whenever the socket is down. A site with no sync daemon address set does not try the socket: its tabs poll, with a WebRTC advisory channel.', 'real-time-collaboration' ),
				),
			);
		}

		/**
		 * The list entry the stored transport and advisory options amount
		 * to. The WebSocket transport maps to its entry whatever advisory
		 * channel is stored (it only serves as fallback).
		 *
		 * @since 0.0.1
		 *
		 * @return string A DELIVERY_* value.
		 */
		public static function delivery(): string {
			$transport = self::stored_transport();
			if ( '' === $transport ) {
				// Nothing stored: show what the site really uses, which a
				// constant or an environment variable may set.
				$transport = wp_rtc_get_default_transport_slug();
			}
			if ( 'websocket' === $transport ) {
				return self::DELIVERY_WEBSOCKET;
			}
			switch ( self::advisory_channel() ) {
				case self::ADVISORY_WEBRTC:
					return self::DELIVERY_POLLING_WEBRTC;
				default:
					return self::DELIVERY_POLLING;
			}
		}

		/**
		 * Adds the Settings → Collaboration submenu.
		 *
		 * @since 0.1.0
		 *
		 * @return void
		 */
		public function add_menu(): void {
			add_options_page(
				__( 'Collaboration', 'real-time-collaboration' ),
				__( 'Collaboration', 'real-time-collaboration' ),
				'manage_options',
				self::PAGE,
				array( $this, 'render_page' )
			);
		}

		/**
		 * Registers the collaboration and transport options on init so they
		 * are also available to REST requests.
		 *
		 * @since 0.1.0
		 *
		 * @return void
		 */
		public function register_options(): void {
			register_setting(
				self::PAGE,
				self::ENABLED_OPTION,
				array(
					'type'              => 'boolean',
					'description'       => __( 'Whether real-time collaboration is switched on', 'real-time-collaboration' ),
					'sanitize_callback' => 'rest_sanitize_boolean',
					'show_in_rest'      => true,
					'default'           => true,
				)
			);

			/*
			 * The transport and advisory options are NOT in the page's
			 * settings group: options.php writes every option of the group
			 * on save, posted or not (an unposted one arrives as null and
			 * would be sanitized to its default), and these two are written
			 * by the "Transport" list's sanitize callback instead.
			 */
			register_setting(
				self::PAGE . '-stored',
				self::TRANSPORT_OPTION,
				array(
					'type'              => 'string',
					'sanitize_callback' => array( $this, 'sanitize_transport' ),
				)
			);
			register_setting(
				self::PAGE,
				self::DELIVERY_FIELD,
				array(
					'type'              => 'string',
					'sanitize_callback' => array( $this, 'sanitize_delivery' ),
				)
			);
			register_setting(
				self::PAGE . '-stored',
				self::ADVISORY_OPTION,
				array(
					'type'              => 'string',
					'description'       => __( 'Advisory channel between editor tabs (webrtc-advisory or empty for off)', 'real-time-collaboration' ),
					'sanitize_callback' => array( $this, 'sanitize_advisory' ),
					'show_in_rest'      => true,
					'default'           => self::ADVISORY_DEFAULT,
				)
			);
			register_setting(
				self::PAGE,
				self::WEBSOCKET_URL_OPTION,
				array(
					'type'              => 'string',
					'description'       => __( 'WebSocket transport server URL (ws:// or wss://; empty for the default host and port)', 'real-time-collaboration' ),
					'sanitize_callback' => array( __CLASS__, 'sanitize_websocket_url' ),
					'show_in_rest'      => true,
					'default'           => '',
				)
			);
			register_setting(
				self::PAGE,
				self::POLLING_INTERVAL_OPTION,
				array(
					'type'              => 'integer',
					'description'       => __( 'HTTP short-polling interval in seconds, 1 to 25 (0 = the default of 5)', 'real-time-collaboration' ),
					'sanitize_callback' => array( $this, 'sanitize_polling_interval' ),
					'show_in_rest'      => true,
					'default'           => self::POLLING_INTERVAL_DEFAULT,
				)
			);
			register_setting(
				self::PAGE,
				self::AWARENESS_INTERVAL_OPTION,
				array(
					'type'              => 'integer',
					'description'       => __( 'Block presence interval in seconds, 0 to 120 (0 = live carets)', 'real-time-collaboration' ),
					'sanitize_callback' => array( $this, 'sanitize_awareness_interval' ),
					'show_in_rest'      => true,
					'default'           => 0,
				)
			);
		}

		/**
		 * Sanitizes the polling interval: whole seconds, 0-25 (0 and
		 * unset both mean the default).
		 *
		 * @since 0.4.0
		 *
		 * @param mixed $value Submitted value.
		 * @return int Interval in seconds.
		 */
		public function sanitize_polling_interval( $value ): int {
			return max( 0, min( 25, (int) $value ) );
		}

		/**
		 * The polling interval in effect, in seconds.
		 *
		 * @since 0.0.1
		 *
		 * @return int 1-25.
		 */
		public static function polling_interval(): int {
			$value = (int) get_option( self::POLLING_INTERVAL_OPTION, self::POLLING_INTERVAL_DEFAULT );
			return $value > 0 ? min( 25, $value ) : self::POLLING_INTERVAL_DEFAULT;
		}

		/**
		 * Sanitizes the awareness interval: whole seconds, 0 to
		 * AWARENESS_INTERVAL_MAX.
		 *
		 * @since 0.0.1
		 *
		 * @param mixed $value Submitted value.
		 * @return int Interval in seconds.
		 */
		public function sanitize_awareness_interval( $value ): int {
			return max( 0, min( self::AWARENESS_INTERVAL_MAX, (int) $value ) );
		}

		/**
		 * The slow awareness interval in effect, in seconds (0 = off).
		 *
		 * @since 0.0.1
		 *
		 * @return int 0 to AWARENESS_INTERVAL_MAX.
		 */
		public static function awareness_interval(): int {
			return max( 0, min( self::AWARENESS_INTERVAL_MAX, (int) get_option( self::AWARENESS_INTERVAL_OPTION, 0 ) ) );
		}

		/**
		 * Registers the settings sections and fields.
		 *
		 * @since 0.1.0
		 *
		 * @return void
		 */
		public function register_settings(): void {
			// One untitled section: the field labels are the headings.
			add_settings_section( 'wp_rtc_main', '', '__return_null', self::PAGE );
			$fields = array(
				array( self::ENABLED_OPTION, __( 'Real-time collaboration', 'real-time-collaboration' ), 'render_enabled_field' ),
				array( self::DELIVERY_FIELD, __( 'Transport', 'real-time-collaboration' ), 'render_delivery_field' ),
				array( self::WEBSOCKET_URL_OPTION, __( 'WebSocket server', 'real-time-collaboration' ), 'render_websocket_url_field' ),
				array( self::POLLING_INTERVAL_OPTION, __( 'Polling interval', 'real-time-collaboration' ), 'render_polling_interval_field' ),
				array( self::AWARENESS_INTERVAL_OPTION, __( 'Awareness interval', 'real-time-collaboration' ), 'render_awareness_interval_field' ),
				array( 'wp_rtc_unsaved_information', __( 'Unsaved changes', 'real-time-collaboration' ), 'render_unsaved_field' ),
			);
			foreach ( $fields as list( $id, $label, $renderer ) ) {
				add_settings_field( $id, $label, array( $this, $renderer ), self::PAGE, 'wp_rtc_main' );
			}
		}

		/**
		 * Renders the on/off switch.
		 *
		 * The hidden field makes an unticked box arrive as "0". Without it
		 * the form would not post the option at all.
		 *
		 * @since 0.0.3
		 *
		 * @return void
		 */
		public function render_enabled_field(): void {
			printf(
				'<input type="hidden" name="%1$s" value="0" /><label><input type="checkbox" name="%1$s" id="%1$s" value="1" %2$s /> %3$s</label><p class="description">%4$s</p>',
				esc_attr( self::ENABLED_OPTION ),
				checked( wp_rtc_is_enabled_setting(), true, false ),
				esc_html__( 'Let several people edit the same post at the same time.', 'real-time-collaboration' ),
				esc_html__( 'When this is off, the editor uses the usual post lock, and the settings below have no effect.', 'real-time-collaboration' )
			);
		}

		/**
		 * Renders the "Transport" radio list.
		 *
		 * @since 0.0.1
		 *
		 * @return void
		 */
		public function render_delivery_field(): void {
			$current = self::delivery();
			echo '<fieldset>';
			foreach ( self::delivery_choices() as $value => $choice ) {
				printf(
					'<p><label><input type="radio" name="%1$s" value="%2$s" %3$s /> <strong>%4$s</strong><br /><span class="description">%5$s</span></label></p>',
					esc_attr( self::DELIVERY_FIELD ),
					esc_attr( $value ),
					checked( $current, $value, false ),
					esc_html( $choice['label'] ),
					esc_html( $choice['description'] )
				);
			}
			echo '</fieldset>';

			if ( defined( 'WP_COLLABORATION_TRANSPORT' ) && is_string( WP_COLLABORATION_TRANSPORT ) && '' !== WP_COLLABORATION_TRANSPORT ) {
				printf(
					'<p class="description">%s</p>',
					esc_html(
						sprintf(
							/* translators: %s: the transport slug the constant names. */
							__( 'The WP_COLLABORATION_TRANSPORT constant supplies "%s" as the default. Saving a choice above overrides it.', 'real-time-collaboration' ),
							WP_COLLABORATION_TRANSPORT
						)
					)
				);
			}
		}

		/**
		 * Renders the polling interval field.
		 *
		 * @since 0.4.0
		 *
		 * @return void
		 */
		public function render_polling_interval_field(): void {
			printf(
				'<input type="number" min="1" max="25" step="1" name="%1$s" id="%1$s" value="%2$d" class="small-text" /> %3$s<p class="description">%4$s</p>',
				esc_attr( self::POLLING_INTERVAL_OPTION ),
				(int) self::polling_interval(),
				esc_html__( 'seconds', 'real-time-collaboration' ),
				wp_kses(
					__( 'How often a tab asks WordPress for changes, in seconds (1 to 25; the default is <code>5</code>). It applies only while another editor is present whom the tab cannot reach directly through the channel between tabs. When it can reach every editor, it asks only when told to. A background tab asks every 25 seconds.', 'real-time-collaboration' ),
					array( 'code' => array() )
				)
			);
			$this->show_row_for( self::POLLING_INTERVAL_OPTION, array( self::DELIVERY_POLLING, self::DELIVERY_POLLING_WEBRTC ) );
		}

		/**
		 * Sanitizes the transport slug against the registered choices.
		 *
		 * @since 0.1.0
		 *
		 * @param mixed $value Submitted value.
		 * @return string Transport slug.
		 */
		public function sanitize_transport( $value ): string {
			$value   = sanitize_key( (string) $value );
			$choices = self::transport_choices();
			// A slug that is not offered becomes polling, which needs
			// nothing beside WordPress.
			return isset( $choices[ $value ] ) ? $value : 'http-polling';
		}

		/**
		 * Sanitizes the "Transport" list's value and writes the pair of
		 * options it stands for. The value itself is not stored.
		 *
		 * @since 0.0.1
		 *
		 * @param mixed $value Submitted value.
		 * @return string The DELIVERY_* value applied.
		 */
		public function sanitize_delivery( $value ): string {
			$choices = self::delivery_choices();
			$value   = (string) $value;
			if ( ! isset( $choices[ $value ] ) ) {
				$value = self::DELIVERY_WEBSOCKET;
			}
			update_option( self::TRANSPORT_OPTION, $choices[ $value ]['transport'] );
			update_option( self::ADVISORY_OPTION, $choices[ $value ]['advisory'] );
			return $value;
		}

		/**
		 * Sanitizes a WebSocket URL: a `ws://` or `wss://` URL, or the
		 * empty string for the default.
		 *
		 * @since 0.0.1
		 *
		 * @param mixed $value Submitted value.
		 * @return string The URL, or ''.
		 */
		public static function sanitize_websocket_url( $value ): string {
			$value = trim( (string) $value );
			if ( '' === $value ) {
				return '';
			}
			return (string) esc_url_raw( $value, array( 'ws', 'wss' ) );
		}

		/**
		 * The configured WebSocket transport URL, or '' for the default.
		 *
		 * @since 0.0.1
		 *
		 * @return string The URL, or ''.
		 */
		public static function websocket_url(): string {
			return self::sanitize_websocket_url( get_option( self::WEBSOCKET_URL_OPTION, '' ) );
		}

		/**
		 * Renders the WebSocket transport server URL field.
		 *
		 * @since 0.0.1
		 *
		 * @return void
		 */
		public function render_websocket_url_field(): void {
			$effective = class_exists( 'WP_WebSocket_Sync_Transport' ) ? WP_WebSocket_Sync_Transport::get_socket_url() : '';
			$this->render_url_input( self::WEBSOCKET_URL_OPTION, self::websocket_url(), $effective );
			echo '<p class="description">' . wp_kses(
				__( 'The address of the PHP sync daemon for edits and presence. The proxy must forward WordPress login cookies (use <code>wss://</code> behind TLS in production). If empty, the daemon\'s own host and port are used when either is defined: <code>WP_RTC_WEBSOCKET_HOST</code> and <code>WP_RTC_WEBSOCKET_PORT</code>. If this field is empty and neither is defined, the editor takes the site to have no daemon: it does not try the socket, and polls. The <code>wp_rtc_websocket_url</code> filter overrides this field and makes it read-only.', 'real-time-collaboration' ),
				array( 'code' => array() )
			) . '</p>';
			$this->show_row_for( self::WEBSOCKET_URL_OPTION, array( self::DELIVERY_WEBSOCKET ) );
		}

		/**
		 * Renders a server URL input with a "Test" button that opens a
		 * WebSocket from THIS browser (the one that has to reach the
		 * server) with its WordPress login cookie, and
		 * reports whether the handshake succeeded.
		 *
		 * @since 0.0.1
		 *
		 * @param string $name      Option name (input name and id).
		 * @param string $value     Stored value ('' for the default).
		 * @param string $effective The URL in effect, tested when the
		 *                          input is empty.
		 * @return void
		 */
		private function render_url_input( string $name, string $value, string $effective ): void {
			printf(
				'<input type="url" class="regular-text code" name="%1$s" id="%1$s" value="%2$s" placeholder="%3$s" %4$s /> <button type="button" class="button" data-test-url="%1$s">%5$s</button> <span class="description" id="%1$s-result" role="status"></span>',
				esc_attr( $name ),
				esc_attr( $value ),
				esc_attr( $effective ),
				has_filter( 'wp_rtc_websocket_url' ) && self::WEBSOCKET_URL_OPTION === $name ? 'readonly' : '',
				esc_html__( 'Test', 'real-time-collaboration' )
			);
		}

		/**
		 * Shows a field's row only while one of the given "Transport" list
		 * entries is selected. The row is hidden, not disabled: a disabled
		 * input drops out of the POST and saving would reset the stored
		 * value. Without JS the row simply stays visible.
		 *
		 * @since 0.0.1
		 *
		 * @param string   $input_id   The field's input id.
		 * @param string[] $deliveries DELIVERY_* values that show it.
		 * @return void
		 */
		private function show_row_for( string $input_id, array $deliveries ): void {
			printf(
				'<script>( function () {
					var input  = document.getElementById( %1$s );
					var radios = document.querySelectorAll( "input[name=" + %2$s + "]" );
					if ( ! input || ! radios.length ) {
						return;
					}
					var row    = input.closest( "tr" );
					var shown  = %3$s;
					var toggle = function () {
						var checked = document.querySelector( "input[name=" + %2$s + "]:checked" );
						row.style.display = checked && -1 !== shown.indexOf( checked.value ) ? "" : "none";
					};
					radios.forEach( function ( radio ) {
						radio.addEventListener( "change", toggle );
					} );
					toggle();
				} )();</script>',
				wp_json_encode( $input_id ),
				wp_json_encode( self::DELIVERY_FIELD ),
				wp_json_encode( array_values( $deliveries ) )
			);
		}

		/**
		 * Sanitizes the advisory channel choice.
		 *
		 * @since 0.0.1
		 *
		 * @param mixed $value Submitted value.
		 * @return string `webrtc-advisory` or the empty
		 *                string (off).
		 */
		public function sanitize_advisory( $value ): string {
			return self::normalize_advisory( $value );
		}

		/**
		 * Maps a stored advisory value to a known slug.
		 *
		 * @since 0.0.1
		 *
		 * @param mixed $value Raw value.
		 * @return string `webrtc-advisory` or the empty
		 *                string (off).
		 */
		public static function normalize_advisory( $value ): string {
			$value = (string) $value;
			return in_array( $value, array( self::ADVISORY_WEBRTC ), true ) ? $value : '';
		}

		/**
		 * The WebRTC advisory channel, or the empty string for off.
		 *
		 * @since 0.0.1
		 *
		 * @return string The advisory channel slug, or the empty string.
		 */
		public static function advisory_channel(): string {
			return self::normalize_advisory( get_option( self::ADVISORY_OPTION, self::ADVISORY_DEFAULT ) );
		}

		/**
		 * Explains how the shared working copy is kept.
		 *
		 * @since 0.0.3
		 */
		public function render_unsaved_field(): void {
			echo '<p>' . esc_html__( 'Changes received by the server are kept when editors leave or lose their connection. The next editor continues from the shared working copy. Save or publish to update the post.', 'real-time-collaboration' ) . '</p>';
		}

		/**
		 * Renders the awareness interval field.
		 *
		 * @since 0.0.1
		 *
		 * @return void
		 */
		public function render_awareness_interval_field(): void {
			printf(
				'<input type="number" min="0" max="%5$d" step="1" name="%1$s" id="%1$s" value="%2$d" class="small-text" /> %3$s<p class="description">%4$s</p>',
				esc_attr( self::AWARENESS_INTERVAL_OPTION ),
				(int) self::awareness_interval(),
				esc_html__( 'seconds', 'real-time-collaboration' ),
				esc_html__( '0 shows live carets: each editor sees where the others are in the text. Carets travel over the WebSocket, or between the browsers when the WebRTC advisory channel is on. With plain polling, no carets are shown. Each person can also outline the blocks others are in, under Preferences in the editor. Any other value, up to 120 seconds, replaces carets with block presence. Once per interval, each editor shares the block they are in, and others see an outline and an avatar on that block. Use this on connections too slow for carets.', 'real-time-collaboration' ),
				(int) self::AWARENESS_INTERVAL_MAX
			);
		}

		/**
		 * Renders the settings page.
		 *
		 * @since 0.1.0
		 *
		 * @return void
		 */
		public function render_page(): void {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			echo '<div class="wrap">';
			echo '<h1>' . esc_html( get_admin_page_title() ) . '</h1>';
			echo '<p>' . esc_html__( 'Choose how editors exchange changes and how often they share their position in the post.', 'real-time-collaboration' ) . '</p>';

			/*
			 * The switch on this screen works through a filter that
			 * Gutenberg applies. An editor that does not apply it (no
			 * Gutenberg, or one too old to have the filter) leaves the
			 * switch saying "on" while nothing happens, so say so.
			 */
			$collaboration_enabled = wp_rtc_is_collaboration_enabled();
			if ( ! $collaboration_enabled && wp_rtc_is_enabled_setting() ) {
				printf(
					'<div class="notice notice-warning"><p>%1$s</p></div>',
					esc_html__( 'Real-time collaboration is switched on here, but the editor on this site does not support it, so these settings have no effect yet. It needs a version of the Gutenberg plugin that lets another plugin switch collaboration on.', 'real-time-collaboration' )
				);
			}

			echo '<form action="options.php" method="post">';
			settings_fields( self::PAGE );
			do_settings_sections( self::PAGE );
			submit_button();
			echo '</form>';
			$this->render_test_script( $collaboration_enabled );
			echo '</div>';
		}

		/**
		 * The "Test" buttons' script: open a WebSocket to the URL in
		 * the field (or its placeholder, the URL in effect) from this
		 * browser, and report whether the handshake succeeded within five
		 * seconds. A refused handshake means the server is unreachable
		 * from here, is not the PHP sync daemon, or did not receive a valid
		 * WordPress cookie and allowed Origin.
		 *
		 * @since 0.0.1
		 *
		 * @param bool $collaboration_enabled Whether collaboration is enabled.
		 * @return void
		 */
		private function render_test_script( bool $collaboration_enabled ): void {
			printf(
				'<script>( function () {
					var enabled  = %1$s;
					var messages = %2$s;
					document.querySelectorAll( "button[data-test-url]" ).forEach( function ( button ) {
						var input  = document.getElementById( button.getAttribute( "data-test-url" ) );
						var result = document.getElementById( button.getAttribute( "data-test-url" ) + "-result" );
						button.addEventListener( "click", function () {
							var url = input.value.trim() || input.placeholder;
							result.textContent = messages.testing;
							if ( ! enabled ) {
								result.textContent = messages.disabled;
								return;
							}
							new Promise( function ( resolve, reject ) {
								var socket  = new WebSocket( url, [ "wp-rtc" ] );
								var timer   = setTimeout( function () { socket.close(); reject( new Error( "timeout" ) ); }, 5000 );
								socket.onopen = function () { clearTimeout( timer ); socket.close(); resolve(); };
								socket.onerror = function () { clearTimeout( timer ); reject( new Error( "refused" ) ); };
								socket.onclose = function ( event ) { if ( ! event.wasClean ) { clearTimeout( timer ); reject( new Error( "refused" ) ); } };
							} ).then( function () {
								result.textContent = messages.ok.replace( "%%s", url );
							}, function ( error ) {
								result.textContent = ( messages[ error.message ] || messages.refused ).replace( "%%s", url );
							} );
						} );
					} );
				} )();</script>',
				$collaboration_enabled ? 'true' : 'false',
				wp_json_encode(
					array(
						'testing'  => __( 'Connecting…', 'real-time-collaboration' ),
						'disabled' => __( 'Turn on real-time collaboration first.', 'real-time-collaboration' ),
						/* translators: %s: the WebSocket URL tested. */
						'timeout'  => __( 'No answer from %s within five seconds.', 'real-time-collaboration' ),
						/* translators: %s: the WebSocket URL tested. */
						'refused'  => __( 'Could not connect to %s from this browser.', 'real-time-collaboration' ),
						/* translators: %s: the WebSocket URL tested. */
						'ok'       => __( 'Connected to %s.', 'real-time-collaboration' ),
					)
				)
			);
		}
	}
}

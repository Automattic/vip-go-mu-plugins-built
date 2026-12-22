<?php
/**
 * Plugin Name:       Real-Time Collaboration
 * Plugin URI:        https://github.com/WordPress/real-time-collaboration
 * Description:       Server-aware real-time collaboration for the block editor.
 * Requires at least: 7.1
 * Requires PHP:      7.4
 * Requires Plugins:  presence-api
 * Version:           0.2.1
 * Author:            WordPress Contributors
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       real-time-collaboration
 *
 * @package WPRealTimeCollaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * The storage schema (table names + create/upgrade/drop) loads before
 * everything else, including the double-mount guard below: the activation
 * hook creates the tables, `uninstall.php` drops them, and neither needs
 * the collaboration framework. The file guards its own class declaration.
 */
require_once __DIR__ . '/includes/storage/class-wp-rtc-table-schema.php';

/*
 * The plugin's server functions load this early for the same reason: the
 * activation hook switches collaboration on through them. The file only
 * declares functions, each behind its own guard.
 */
require_once __DIR__ . '/includes/server/functions.php';

if ( ! function_exists( 'wp_rtc_activate' ) ) {
	/**
	 * Sets a site up for collaboration when this plugin is activated:
	 * creates the storage tables and switches real-time collaboration on.
	 *
	 * A site that installs this plugin wants collaboration, so activation
	 * turns on the plugin's own setting (`wp_rtc_enabled`). Gutenberg asks
	 * that setting through its `wp_is_collaboration_enabled` filter.
	 * Switching collaboration off later is honored until the plugin is
	 * activated again.
	 *
	 * The storage tables are per site and are created here (dbDelta, so a
	 * re-activation is harmless). Deactivation leaves them and every
	 * room's rows in place; `uninstall.php` and
	 * `wp collaboration storage drop` are what remove them.
	 *
	 * On a network-wide activation both steps run for every site in the
	 * network, because the option and the tables are per site.
	 *
	 * @since 0.0.1
	 *
	 * @param bool $network_wide Whether the plugin is being activated for
	 *                           the whole network.
	 * @return void
	 */
	function wp_rtc_activate( $network_wide = false ) {
		if ( $network_wide && is_multisite() ) {
			WP_RTC_Table_Schema::for_each_site( 'wp_rtc_activate_site' );
			return;
		}
		wp_rtc_activate_site();
	}
}

if ( ! function_exists( 'wp_rtc_activate_site' ) ) {
	/**
	 * The per-site activation steps: storage tables, then the setting
	 * that switches collaboration on.
	 *
	 * @since 0.0.1
	 *
	 * @return void
	 */
	function wp_rtc_activate_site() {
		WP_RTC_Table_Schema::install();
		update_option( 'wp_rtc_enabled', '1' );
	}
}

if ( ! function_exists( 'wp_rtc_initialize_site' ) ) {
	/**
	 * Sets up a site created on a network where this plugin is
	 * network-active: the activation hook ran before the site existed, so
	 * its tables and setting are created here instead. A site on a
	 * network where the plugin is active per site gets them when it
	 * activates the plugin itself.
	 *
	 * @since 0.0.1
	 *
	 * @param WP_Site $new_site The site just created.
	 * @return void
	 */
	function wp_rtc_initialize_site( $new_site ) {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( __FILE__ ) ) ) {
			return;
		}
		switch_to_blog( (int) $new_site->id );
		wp_rtc_activate_site();
		restore_current_blog();
	}
}

/*
 * Registered BEFORE the double-mount guard below: a worktree's second copy
 * returns early from this file, and activating that copy should still turn
 * collaboration on.
 */
register_activation_hook( __FILE__, 'wp_rtc_activate' );

/*
 * In a git worktree, wp-env mounts this plugin TWICE (under the checkout's
 * directory name and as real-time-collaboration), and both copies can end up
 * activated — wp-env re-activates its plugins list on every start. Loading
 * a second copy used to be a fatal redeclare; instead, let the first loaded
 * copy win and make any other mount a no-op. (The bootstrap declaration
 * below must stay inside its function_exists guard: PHP early-binds
 * unconditional top-level functions at COMPILE time, before this return
 * could run.)
 */
if ( function_exists( 'wp_rtc_bootstrap' ) ) {
	return;
}

define( 'WP_RTC_VERSION', '0.2.1' );
define( 'WP_RTC_PATH', plugin_dir_path( __FILE__ ) );
define( 'WP_RTC_URL', plugin_dir_url( __FILE__ ) );
define( 'WP_RTC_FILE', __FILE__ );

// Before anything reads $wpdb->sync_updates / $wpdb->sync_room_meta.
WP_RTC_Table_Schema::register_tables();

if ( is_multisite() ) {
	add_action( 'wp_initialize_site', 'wp_rtc_initialize_site', 10, 1 );
}

if ( ! function_exists( 'wp_rtc_load_bundled_gutenberg' ) ) {
	/**
	 * Loads the bundled Gutenberg plugin (the collaborative-editing framework)
	 * when no other copy of Gutenberg is present, so the release zip works on
	 * any WordPress installation with nothing else installed.
	 *
	 * The standalone-Gutenberg check must read the active-plugins options, not
	 * just look for loaded symbols: a checkout folder whose name sorts BEFORE
	 * 'gutenberg/gutenberg.php' in the active-plugins list (the old
	 * 'gutenberg-sync-engines/…' did; 'real-time-collaboration/…' sorts after) makes
	 * this plugin load first, and loading the bundled copy while a standalone
	 * Gutenberg is about to load would fatal with duplicate declarations. (Corollary:
	 * activating a standalone Gutenberg while the bundled copy is already
	 * loaded fails that activation request safely — WordPress's plugin
	 * sandbox catches the redeclare — and the next request defers to it.)
	 *
	 * @since 0.0.1
	 *
	 * @return void
	 */
	function wp_rtc_load_bundled_gutenberg() {
		if ( defined( 'GUTENBERG_VERSION' ) || function_exists( 'gutenberg_pre_init' ) ) {
			return; // Gutenberg is already loaded.
		}

		$entry = WP_RTC_PATH . 'gutenberg/gutenberg.php';
		if ( ! file_exists( $entry ) ) {
			return;
		}

		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge(
				$active,
				array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) )
			);
		}
		if (
			in_array( 'gutenberg/gutenberg.php', $active, true )
			// A stale activation entry whose plugin file is gone (deleted
			// over FTP, an unmounted dev checkout) must not disable bundled
			// loading — WordPress itself skips missing active plugins.
			&& file_exists( WP_PLUGIN_DIR . '/gutenberg/gutenberg.php' )
		) {
			return; // A standalone Gutenberg will load; defer to it.
		}

		require_once $entry;
	}
}
wp_rtc_load_bundled_gutenberg();

require_once WP_RTC_PATH . 'includes/class-wp-rtc-plugin.php';

if ( ! function_exists( 'wp_rtc_bootstrap' ) ) {
	/**
	 * Boots the plugin once all plugins are loaded, so the collaborative-editing
	 * framework (shipped in Gutenberg / WordPress core) is already available to
	 * feature-detect.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	function wp_rtc_bootstrap() {
		WP_RTC_Plugin::instance()->boot();
	}
}
add_action( 'plugins_loaded', 'wp_rtc_bootstrap' );

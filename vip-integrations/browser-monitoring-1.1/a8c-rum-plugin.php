<?php
/*
 * Plugin Name: A8C RUM Plugin
 * Version: 1.1.0
 */

declare( strict_types = 1 );

namespace Automattic\RUM_Plugin;

// Load once, even when both the site and the VIP platform load a copy, including an older copy
// that doesn't define the constant. The code stays inside this block, because a second copy
// would otherwise fail on redeclared functions.
if ( ! defined( 'VIP_BROWSER_MONITORING_LOADED' ) && ! function_exists( __NAMESPACE__ . '\\initialize_data_collection' ) ) :

define( 'VIP_BROWSER_MONITORING_LOADED', true );

$script_tag_extra = '';

/**
 * Initialize RUM data collection.
 */
function initialize_data_collection() {
	// Handle script rewriting plugins.
	add_action( 'plugins_loaded', __NAMESPACE__ . '\\handle_script_rewriting_plugins' );
	// Regular page views.
	add_action( 'wp_footer', __NAMESPACE__ . '\\insert_rum_html' );
	// Admin page views.
	add_action( 'admin_footer', __NAMESPACE__ . '\\insert_rum_html' );
}

/**
 * Some plugins invasively rewrite <script> tags in an attempt to improve performance.
 *
 * This can cause problems for our RUM script, since it will no longer run when
 * expected, potentially compromising its ability to capture most data.
 * Our RUM script is designed to be lightweight and not interfere with work in the
 * critical path, so this is entirely unnecessary.
 *
 * This function works around known script rewriting plugins, by modifying the script
 * tag as needed for the plugins to ignore it.
 */
function handle_script_rewriting_plugins() {
	global $script_tag_extra;

	$all_plugins = get_option( 'active_plugins' );

	// WP Rocket
	if ( false !== array_search( 'wp-rocket/wp-rocket.php', $all_plugins ) ) {
		$script_tag_extra .= ' nowprocket ';
	}
}

/**
 * Add the RUM config data and script to the page, when appropriate.
 */
function insert_rum_html(): void {
	// Do nothing unless we're in a production environment.
	if ( 'production' !== wp_get_environment_type() ) {
		return;
	}

	// On WordPress VIP, default to the VIP provider and service. Constants defined by the site win.
	if ( is_vip() ) {
		defined( 'A8C_RUM_PROVIDER' ) || define( 'A8C_RUM_PROVIDER', 'wpvip.com' );
		defined( 'A8C_RUM_SERVICE' ) || define( 'A8C_RUM_SERVICE', 'vip' );
	}

	// Check if we have valid provider and service constants.
	if ( ! defined( 'A8C_RUM_PROVIDER' ) || ! defined( 'A8C_RUM_SERVICE' ) ) {
		error_log( 'A8C RUM Plugin: missing A8C_RUM_PROVIDER and/or A8C_RUM_SERVICE constants.' );
		return;
	}
	if ( empty( \A8C_RUM_PROVIDER ) || empty( \A8C_RUM_SERVICE ) ) {
		error_log( 'A8C RUM Plugin: empty A8C_RUM_PROVIDER and/or A8C_RUM_SERVICE constants.' );
		return;
	}

	insert_rum_config();
	insert_rum_script();
}

/**
 * Whether the site runs on WordPress VIP, which always defines its site ID as `FILES_CLIENT_SITE_ID`.
 */
function is_vip(): bool {
	return defined( 'FILES_CLIENT_SITE_ID' );
}

/**
 * Insert the RUM configuration that the data collection script will pick up.
 */
function insert_rum_config(): void {
	// Pick up any service-defined custom properties.
	$custom_properties = defined( 'A8C_RUM_CUSTOM_PROPERTIES' ) ? \A8C_RUM_CUSTOM_PROPERTIES : array();

	// Is the user logged in?
	$custom_properties['logged_in'] = is_user_logged_in() ? '1' : '0';

	// Is the WooCommerce plugin active?
	$woo_active = class_exists( 'WooCommerce' ) ? '1' : '0';
	$custom_properties['woo_active'] = $woo_active;

	// Tag the page view with the VIP site, and with the subsite on multisite.
	if ( is_vip() ) {
		$custom_properties['vip_site_id'] = (string) \FILES_CLIENT_SITE_ID;
		if ( is_multisite() ) {
			$custom_properties['vip_blog_id'] = (string) get_current_blog_id();
		}
	}

	$current_screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	$is_block_editor = ( $current_screen instanceof \WP_Screen ) && $current_screen->is_block_editor();

	// Use a different service string for admin screens.
	$service = \A8C_RUM_SERVICE;
	if ( is_admin() || is_customize_preview() || $is_block_editor ) {
		$service = $service . '-admin';
	}

	?>
		<meta
			id="bilmur"
			property="bilmur:data"
			content=""
			data-provider="<?php echo esc_attr( \A8C_RUM_PROVIDER ); ?>"
			data-service="<?php echo esc_attr( $service ); ?>"
			data-custom-props="<?php echo esc_attr( wp_json_encode( $custom_properties ) ); ?>"
			data-site-tz="<?php echo esc_attr( stats_timezone_string() ); ?>"
		>
	<?php
}

/**
 * Insert the RUM data collection script.
 */
function insert_rum_script(): void {
	global $script_tag_extra;

	$script_params = array();

	// Request a new version of the script every week.
	// This keeps bilmur up-to-date independently of CDN caching times.
	$script_params['m'] = gmdate( 'YW' );

	// Allow for manually forcing a new version of bilmur with a plugin update.
	// Useful in case the script needs to be updated outside of the weekly schedule.
	// Just increment this number if that's the case.
	$script_params['v'] = 1;

	// Base URL for bilmur script.
	$base_url = 'https://s0.wp.com/wp-content/js/bilmur.min.js';

	?>
		<script defer <?php echo $script_tag_extra ?> src="<?php echo esc_attr( add_query_arg( $script_params, $base_url ) ); ?>" ></script>
	<?php
}

/**
 * Return a standardized timezone string.
 *
 * `wp_timezone_string()` sometimes returns offsets (e.g. "-07:00"), which are
 * a non-standard representation of a UTC offset that only works in PHP.
 * This function returns a standardized timezone string instead, of the form
 * "Etc/GMT+7" for integer hour offsets, or a matching "<Area>/<City>" form for
 * fractional hour offsets (used e.g. in India).
 */
function stats_timezone_string(): string {
	$wp_tz = wp_timezone_string();

	// Handle empty strings.
	if ( ! $wp_tz ) {
		return 'Etc/UTC';
	}

	// Did we get back an offset?
	if ( preg_match( '/^([+-])?(\d{1,2}):(\d{2})$/', $wp_tz, $matches ) ) {
		$sign    = '-' === $matches[1] ? -1 : 1;
		$hours   = intval( $matches[2], 10 );
		$minutes = intval( $matches[3], 10 );

		// For fractional hour offsets, use `timezone_name_from_abbr` to get a
		// matching "<Area>/<City>" timezone.
		if ( $minutes > 0 ) {
			$offset  = $sign * ( $hours * 3600 + $minutes * 60 );
			$city_tz = timezone_name_from_abbr( '', $offset, 0 );

			if ( ! empty( $city_tz ) ) {
				return $city_tz;
			}
		}

		// For integer hour offsets, use "Etc/GMT(+|-)<offset>".
		//
		// This codepath is also followed if no city exists to match a
		// fractional offset, by simply discarding the fractional part.
		// This isn't ideal, but there's no standard way of describing
		// these offsets, and is likely to be an extreme edge case.
		return get_tz_offset_string( $sign, $hours );
	}

	// Handle legacy `UTC±N` offsets as well.
	if ( preg_match( '/^UTC([+-])(\d{1,2})$/i', $wp_tz, $matches ) ) {
		$sign  = '-' === $matches[1] ? -1 : 1;
		$hours = intval( $matches[2], 10 );

		return get_tz_offset_string( $sign, $hours );
	}

	// For anything that's not an offset, return the string we got from WP.
	return $wp_tz;
}

/**
 * Generate a valid timezone offset string, based on the sign and the hour offset.
 *
 * The sign is flipped, to match how the `Etc` area is specced
 * (which sadly is the opposite of how PHP and most other systems do it).
 */
function get_tz_offset_string( int $sign, int $hours ): string {
	if ( 0 === $hours ) {
		return 'Etc/UTC';
	}

	return 'Etc/GMT' . ( -1 === $sign ? '+' : '-' ) . $hours;
}

initialize_data_collection();

endif;

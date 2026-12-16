<?php
/**
 * Plugin Name:       Encypher Provenance
 * Plugin URI:        https://encypher.com/wordpress
 * Update URI:        false
 * Description:       Prove your newsroom published it. Encypher signs each article and image as you publish, and readers can check that what they are reading still matches what you signed. Built on C2PA, the standard used by Adobe, the BBC, Google, Microsoft and OpenAI.
 * Version:           2.6.8
 * Requires at least: 6.0
 * Requires PHP:      8.2
 * Author:            Encypher Corporation
 * Author URI:        https://encypher.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       encypher-provenance
 */

if (! defined('ABSPATH')) {
    exit;
}

// Load once. WordPress VIP's integration loader checks this constant to tell
// that a copy of the plugin is already loaded, e.g. one the site activated
// itself, and skips its own. Define it before any other constant.
if (defined('VIP_ENCYPHER_PROVENANCE_LOADED')) {
    return;
}
define('VIP_ENCYPHER_PROVENANCE_LOADED', true);

if (! defined('ENCYPHER_PROVENANCE_VERSION')) {
    define('ENCYPHER_PROVENANCE_VERSION', '2.6.8');
}

if (! defined('ENCYPHER_PROVENANCE_MANAGED')) {
    define('ENCYPHER_PROVENANCE_MANAGED', true);
}

define('ENCYPHER_PROVENANCE_PLUGIN_FILE', __FILE__);
define('ENCYPHER_PROVENANCE_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('ENCYPHER_PROVENANCE_PLUGIN_URL', plugin_dir_url(__FILE__));

require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-provenance.php';

\EncypherProvenance\Plugin::get_instance();

/**
 * Put the Encypher screens one click from the plugins list.
 *
 * @param array<int,string> $links Existing action links.
 * @return array<int,string>
 */
add_filter('plugin_action_links_' . plugin_basename(__FILE__), static function (array $links): array {
    $settings_link = sprintf(
        '<a href="%s">%s</a>',
        esc_url(admin_url('admin.php?page=encypher')),
        esc_html__('Settings', 'encypher-provenance')
    );
    array_unshift($links, $settings_link);
    return $links;
});

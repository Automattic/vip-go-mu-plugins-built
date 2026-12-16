<?php
/**
 * WP-CLI front end for the uninstall cleanup engine.
 *
 * Two entry points share it. `wp encypher uninstall-data` exists while the
 * plugin is active. `wp eval-file .../uninstall-cli.php yes [network]` works
 * whether or not it is active, and it is the one recovery command the
 * uninstall hook names when a Delete cannot finish in one request; on VIP,
 * where plugin files come from Git, it is the only path.
 *
 * Both deactivate the plugin before anything is deleted, because an active
 * plugin would schedule its work and write its settings again on the next
 * request. Both print each site's choice about signed-content records before
 * that site is touched, and both resume from the engine's saved progress.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

final class CleanupCli
{
    public const PLUGIN = 'encypher-provenance/encypher-provenance.php';

    /**
     * @param bool   $confirmed    The operator confirmed the deletion.
     * @param bool   $network      Clean every site of a network.
     * @param string $confirm_hint How this entry point spells the confirmation.
     */
    public static function run(bool $confirmed, bool $network, string $confirm_hint): void
    {
        $multisite = is_multisite();
        $url = trim((string) \WP_CLI::get_config('url'));
        if ($multisite && ! $network && '' === $url) {
            \WP_CLI::error(__('This is a network. Add network to clean every site, or --url=<site> to clean one site.', 'encypher-provenance'));
        }
        if (get_current_user_id() > 0 && ! current_user_can($multisite && $network ? 'manage_network_plugins' : 'delete_plugins')) {
            \WP_CLI::error(__('The current WordPress user is not allowed to delete plugins.', 'encypher-provenance'));
        }
        if (! $confirmed) {
            \WP_CLI::error(sprintf(
                /* translators: %s: how to confirm, for example "yes" or "--yes". */
                __('This permanently deletes Encypher settings, the stored credential, scheduled work, caches and tables, and signed-content records on any site whose administrator asked for that. Run again with %s to confirm.', 'encypher-provenance'),
                $confirm_hint
            ));
        }

        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $whole_install = ! $multisite || $network;
        if ($multisite && is_plugin_active_for_network(self::PLUGIN)) {
            if (! $whole_install) {
                \WP_CLI::error(__('Encypher Provenance is active across the network. Clean the whole network with network.', 'encypher-provenance'));
            }
            deactivate_plugins(self::PLUGIN, true, true);
            \WP_CLI::line(__('Deactivated Encypher Provenance across the network.', 'encypher-provenance'));
        }

        $on_site = static function (int $site_id, bool $delete_signed, bool $resumed): void {
            if (is_plugin_active(self::PLUGIN)) {
                deactivate_plugins(self::PLUGIN, true, false);
                \WP_CLI::line(sprintf(
                    /* translators: %d: site ID. */
                    __('Site %d: deactivated Encypher Provenance.', 'encypher-provenance'),
                    $site_id
                ));
            }
            \WP_CLI::line(sprintf(
                /* translators: 1: site ID, 2: site address, 3: what happens to signed-content records. */
                __('Site %1$d (%2$s): %3$s', 'encypher-provenance'),
                $site_id,
                home_url('/'),
                ($delete_signed
                    ? __('signed-content records on posts will be deleted, as this site\'s administrator asked.', 'encypher-provenance')
                    : __('signed-content records on posts will be kept.', 'encypher-provenance'))
                    . ($resumed ? ' ' . __('Resuming where the last run stopped.', 'encypher-provenance') : '')
            ));
        };

        $result = OwnedData::run_cleanup(null, $on_site, $whole_install ? null : (int) get_current_blog_id());
        if ('progress_write_failed' === $result['error']) {
            \WP_CLI::error(__('Cleanup stopped because its progress could not be saved to the database, so nothing more was deleted. Check the database, then run the same command again to resume.', 'encypher-provenance'));
        }
        if (! $result['done']) {
            \WP_CLI::error(__('Cleanup stopped before it finished. Run the same command again to resume.', 'encypher-provenance'));
        }
        if ($whole_install) {
            if (! $multisite) {
                // A single site re-checks in one quick pass, so no completion
                // record is kept. A network keeps one row (done) so the next
                // Delete does not walk every site again; activation clears it.
                OwnedData::forget_cleanup_progress();
            }
            \WP_CLI::success(__('Encypher data is removed. Delete the plugin now; the delete will finish at once.', 'encypher-provenance'));
            return;
        }
        \WP_CLI::success(sprintf(
            /* translators: %s: site address. */
            __('Encypher data is removed from %s. Other sites of the network are unchanged.', 'encypher-provenance'),
            home_url('/')
        ));
    }
}

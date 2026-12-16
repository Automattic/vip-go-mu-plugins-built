<?php
/**
 * One-time cleanup for the retired, unlaunched advertising experiment.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

final class AdvertisingRetirement
{
    private const MIGRATION_OPTION = 'encypher_advertising_retirement_v1';

    /**
     * Clear legacy executable state without deleting settings or content.
     *
     * This method makes no remote request and performs no enrollment mutation.
     * It runs on activation, on admin_init and in cron, never on a reader's
     * page view. admin_init and cron both run after every active component
     * has registered its rewrite rules on init, so the soft flush retains
     * every current public route. Activation flushes the rules itself, so it
     * passes $flush false.
     */
    public static function run(bool $flush = true): void
    {
        if ('1' === (string) get_option(self::MIGRATION_OPTION, '')) {
            return;
        }

        if (! self::unschedule_retired_hooks()) {
            return;
        }
        if ($flush) {
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules -- One-time plugin upgrade, after route registration; soft flush removes the retired seller route.
            flush_rewrite_rules(false);
        }

        update_option(self::MIGRATION_OPTION, '1', true);
    }

    /**
     * Remove the retired advertising cron events. Also used by deactivation
     * and uninstall so no retired hook outlives the plugin.
     */
    public static function unschedule_retired_hooks(): bool
    {
        $probe_cleared = wp_unschedule_hook('encypher_adcp_enrollment_probe');
        $sync_cleared = wp_unschedule_hook('encypher_ad_layouts_sync');
        return false !== $probe_cleared && false !== $sync_cleared;
    }
}

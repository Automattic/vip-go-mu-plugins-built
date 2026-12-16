<?php
/**
 * The single inventory of what this plugin stores on a WordPress site.
 *
 * Deactivation stops the scheduled work declared here; uninstall removes
 * everything declared here. Both read this one list, so a subsystem that adds
 * an option, a prefix, a cron hook or a table declares it once and cleanup
 * follows automatically.
 *
 * Signed-content post meta is the publisher's own record of what was signed
 * and when, so it survives deletion unless an administrator turned on
 * "Delete Encypher data when the plugin is deleted".
 *
 * Deletes run in bounded batches. A newsroom with a million posts must not see
 * one statement hold locks across its options or postmeta table.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

final class OwnedData
{
    /**
     * Exact per-site option names.
     *
     * @var list<string>
     */
    public const OPTIONS = [
        'encypher_provenance_settings',
        'encypher_provenance_signing_enabled',
        'encypher_provenance_public_media_checks_enabled',
        'encypher_provenance_credentials',
        'encypher_provenance_site_operations_connection',
        'encypher_provenance_installation_identity',
        'encypher_provenance_full_asset_upload_consent',
        'encypher_watermark_consent',
        'encypher_provenance_install_id',
        'encypher_provenance_upgrade_260',
        'encypher_provenance_version',
        'encypher_provenance_server_entitlements',
        'encypher_provenance_server_entitlements_by_organization',
        'encypher_provenance_account_projection',
        'encypher_provenance_domain_proof',
        'encypher_provenance_ai_notice',
        'encypher_provenance_offsite_notices',
        'encypher_provenance_tos_acceptance',
        'encypher_provenance_network_id',
        'encypher_error_log',
        'encypher_tos_accepted',
        'encypher_first_sign_receipt',
        'encypher_cli_backfill_state',
        'encypher_signing_job_index',
        'encypher_signing_migration',
        'encypher_media_scan_state',
        'encypher_media_scan_lease',
        'encypher_media_verify_queue',
        'encypher_media_verify_queue_lock',
        'encypher_media_verify_queue_worker',
        'encypher_wordpress_status_sync_state',
        'encypher_wordpress_registration_state',
        'encypher_credential_renewal_state',
        'encypher_connection_expiry_lock',
        'encypher_support_draft_cleanup_cursor',
        'encypher_verify_hits',
        'encypher_verify_hits_daily',
        'encypher_verify_outcomes',
        'encypher_verify_external_referrers',
        'encypher_advertising_retirement_v1',
        'encypher_publication_evidence_schema_version',
        'encypher_publication_evidence_cursor',
        'encypher_publication_row_recovery_cursor',
        'encypher_publication_actor_redactions',
        'encypher_publication_outcomes_migrated_v1',
        'encypher_newsroom_operation_log',
        'encypher_archive_run',
        'encypher_archive_run_history',
        'encypher_archive_run_lease',
        'encypher_archive_content_generation',
        'encypher_archive_signing_minute',
        'encypher_drift_cursor',
        'encypher_view_rows_retired',
        'encypher_rsl_feed_generation',
        // Delivered by the status sync for the current connection.
        'encypher_plugin_alerts',
        'encypher_runtime_config',
        // Coverage query facts: snapshot token, repair receipt, the repair
        // single-flight lock and the force-refresh admission lock.
        'encypher_coverage_generation',
        'encypher_coverage_receipt',
        'encypher_coverage_repair',
        'encypher_coverage_refresh_admission',
        // Retired rows. Still removed, so a site that upgraded from the
        // per-batch sweep or the per-view drift queue leaves nothing behind.
        'encypher_drift_queue',
        'encypher_drift_queue_full_on',
        'encypher_newsroom_archive_cursor',
        'encypher_newsroom_archive_actor',
        'encypher_attach_network_cursor',
    ];

    /**
     * Option families written under a generated suffix: one row per post,
     * attachment, batch, day, or one-time export.
     *
     * @var list<string>
     */
    public const OPTION_PREFIXES = [
        'encypher_attachment_commit_',
        'encypher_claim_',
        'encypher_handoff_',
        'encypher_media_batch_',
        'encypher_publication_outcome_',
        'encypher_signing_worker_',
        'encypher_support_drafts_',
        'encypher_support_send_',
        'encypher_text_generation_',
        'encypher_verify_hits_day_',
        'encypher_verify_outcomes_',
    ];

    /**
     * Per-site transient families written through set_transient().
     *
     * These are deliberately narrower than the shared `encypher_` vendor
     * prefix so uninstall cannot remove another Encypher component's cache.
     *
     * @var list<string>
     */
    public const TRANSIENT_PREFIXES = [
        'encypher_activation_redirect',
        'encypher_archive_counts_',
        'encypher_hash_capabilities_',
        'encypher_license_catalog_',
        'encypher_provenance_local_coverage_v2',
        'encypher_provenance_update_manifest',
        'encypher_rl_',
        'encypher_site_health_integrity',
        'encypher_verify_',
        'encypher_vip_purge_retry_',
    ];

    /**
     * Network-aware transient families written through set_site_transient().
     *
     * @var list<string>
     */
    public const SITE_TRANSIENT_PREFIXES = [
        'encypher_account_',
        'encypher_usage_',
    ];

    /**
     * Every hook this plugin schedules. Retired advertising hooks are
     * cleared through AdvertisingRetirement::unschedule_retired_hooks().
     *
     * @var list<string>
     */
    public const CRON_HOOKS = [
        'encypher_deferred_sign',
        'encypher_signing_worker',
        'encypher_signing_worker_now',
        'encypher_signing_watchdog',
        'encypher_verify_attachment_provenance',
        'encypher_verify_media_background',
        'encypher_media_staging_cleanup',
        'encypher_detect_c2pa_attachment',
        'encypher_retry_publisher_publication',
        'encypher_live_delivery_verify',
        'encypher_wordpress_status_sync',
        'encypher_refresh_usage_snapshot',
        'encypher_refresh_account_entitlements',
        'encypher_support_draft_cleanup',
        'encypher_media_scan_batch',
        'encypher_cleanup_media_batch',
        'encypher_publication_evidence_provision_network',
        'encypher_attach_network_batch',
        'encypher_archive_batch',
        'encypher_render_drift_queue',
        'encypher_page_record_refresh',
        'encypher_coverage_repair',
        // Retired sweep hook, still unscheduled on uninstall.
        'encypher_newsroom_archive_batch',
        'encypher_newsroom_handoff_expire',
    ];

    /**
     * Network-level options, stored once for a multisite install with
     * update_site_option(). The two batch cursors are also listed in OPTIONS,
     * which covers a single site, where site options live in the options table.
     *
     * @var list<string>
     */
    public const NETWORK_OPTIONS = [
        'encypher_provenance_network_id',
        'encypher_publication_evidence_cursor',
        'encypher_attach_network_cursor',
    ];

    /**
     * Custom tables, without the site table prefix.
     *
     * @var list<string>
     */
    public const TABLES = [
        'encypher_publication_events',
        'encypher_publication_receipts',
        'encypher_edit_log',
        'encypher_provenance_lookup',
        'encypher_signing_jobs',
    ];

    /**
     * Post meta written by signing. Removed only on explicit opt-in.
     *
     * @var list<string>
     */
    public const SIGNED_POST_META_PREFIXES = ['_encypher_'];

    /**
     * Derived post meta. Rebuilt from the signed records on demand, so it
     * is always removed, even when the signed records are kept.
     *
     * @var list<string>
     */
    public const DERIVED_POST_META_PREFIXES = ['_encypher_coverage_v1'];

    /**
     * User meta keys, removed for every user. User meta is shared by every
     * site of a network, so it is swept once, after the sites.
     *
     * @var list<string>
     */
    public const USER_META_KEYS = ['encypher_alert_dismissals'];

    /** Rows removed per statement, so no single delete holds long locks. */
    public const DELETE_BATCH = 500;

    /**
     * The install-wide record of a cleanup: its epoch, the site cursor, the
     * network phase and, once everything is gone, completion.
     *
     * Stored with update_site_option(), so a single site keeps it in its
     * options table and a network in sitemeta. No swept family matches the
     * name, so cleanup never deletes its own progress mid-run.
     */
    public const CLEANUP_PROGRESS = 'encypher_uninstall_progress';

    /**
     * Each site's own record: its phase, its family cursor and the retention
     * choice captured before its settings were deleted. One record per site,
     * shared by whole-install and one-site runs, honoured only while its
     * epoch matches the install-wide record, and removed when the site is
     * finished.
     */
    public const SITE_PROGRESS = 'encypher_uninstall_site_progress';

    /** Seconds the uninstall hook works before it stops and keeps the files. */
    public const UNINSTALL_SECONDS = 20;

    /** Per-site phases, in order. */
    private const SITE_PHASES = ['start', 'schedule', 'options', 'postmeta', 'tables'];

    /**
     * Stop every scheduled job this plugin owns.
     */
    public static function clear_scheduled_work(): void
    {
        foreach (self::CRON_HOOKS as $hook) {
            wp_unschedule_hook($hook);
        }
        if (class_exists(AdvertisingRetirement::class)) {
            AdvertisingRetirement::unschedule_retired_hooks();
        }
    }

    /**
     * Remove everything this plugin owns, resuming where an earlier run stopped.
     *
     * The work is a sequence of bounded steps. For each site: capture its
     * choice about signed-content records, stop its scheduled work and delete
     * its named options, sweep each generated option and transient family one
     * batch at a time, remove signed post meta if the site opted in, and drop
     * its tables one at a time. Then the network records. Inside a family the
     * deleted rows are the progress: each batch removes what it selected.
     *
     * Every step is followed by a checkpoint, and the next step runs only once
     * that checkpoint is confirmed stored. A checkpoint that cannot be stored
     * stops the run with error 'progress_write_failed', so no destructive step
     * ever runs ahead of the record that would let it resume correctly.
     *
     * The uninstall hook passes a deadline; WP-CLI passes none and runs to the
     * end. Both share this one engine and its records.
     *
     * @param float|null    $deadline  microtime(true) after which no further
     *                                 step starts. At least one step always runs.
     * @param callable|null $on_site   fn(int $site_id, bool $delete_signed_meta,
     *                                 bool $resumed): void, called once per site
     *                                 and run, before anything on it is deleted.
     * @param int|null      $only_site Clean this one site of a network and leave
     *                                 the network cursor alone.
     * @return array{done:bool,sites:int,steps:int,error:string}
     */
    public static function run_cleanup(?float $deadline = null, ?callable $on_site = null, ?int $only_site = null): array
    {
        $result = ['done' => false, 'sites' => 0, 'steps' => 0, 'error' => ''];
        $install = self::install_progress();
        if (null === $install) {
            $install = [
                'epoch' => bin2hex(random_bytes(8)),
                'last_site' => 0,
                'phase' => 'sites',
                'family' => 0,
                'done' => false,
            ];
            if (! self::checkpoint_install($install, $result)) {
                return $result;
            }
        }
        if (null === $only_site && $install['done']) {
            $result['done'] = true;
            return $result;
        }

        $announced = 0;
        $site_id = null;
        while (true) {
            if ($result['steps'] > 0 && null !== $deadline && microtime(true) >= $deadline) {
                return $result;
            }
            $result['steps']++;

            if (null === $only_site && 'network' === $install['phase']) {
                $install['done'] = self::network_step($install);
                if (! self::checkpoint_install($install, $result)) {
                    return $result;
                }
                if ($install['done']) {
                    $result['done'] = true;
                    return $result;
                }
                continue;
            }

            $site_id = $site_id ?? (null !== $only_site ? $only_site : self::next_site_after((int) $install['last_site']));
            if (null === $site_id) {
                $install['phase'] = 'network';
                $install['family'] = 0;
                if (! self::checkpoint_install($install, $result)) {
                    return $result;
                }
                continue;
            }

            $outcome = '';
            self::in_site($site_id, static function () use ($site_id, $install, $on_site, &$announced, &$outcome): void {
                $site = self::site_progress((string) $install['epoch']);
                if ($announced !== $site_id && 'start' !== $site['phase'] && null !== $on_site) {
                    $on_site($site_id, $site['delete_signed_meta'], true);
                }
                $announced = $site_id;
                if (self::site_step($site, $site_id, $on_site)) {
                    delete_option(self::SITE_PROGRESS);
                    $outcome = 'finished';
                    return;
                }
                $outcome = self::store_checked(false, self::SITE_PROGRESS, $site) ? 'stepped' : 'failed';
            });

            if ('failed' === $outcome) {
                $result['error'] = 'progress_write_failed';
                return $result;
            }
            if ('finished' !== $outcome) {
                continue;
            }
            $result['sites']++;
            if (null !== $only_site) {
                $result['done'] = true;
                return $result;
            }
            $install['last_site'] = $site_id;
            $site_id = null;
            if (! self::checkpoint_install($install, $result)) {
                return $result;
            }
        }
    }

    /**
     * Store the install-wide record, or mark the run as stopped by a failed
     * write.
     *
     * @param array<string,mixed> $install
     * @param array<string,mixed> $result
     */
    private static function checkpoint_install(array $install, array &$result): bool
    {
        if (self::store_checked(true, self::CLEANUP_PROGRESS, $install)) {
            return true;
        }
        $result['error'] = 'progress_write_failed';
        return false;
    }

    /**
     * Forget every cleanup record this site can reach. Uninstall calls this
     * once its work is done; activation calls it so an interrupted cleanup
     * cannot vouch for data written after it. Removing the install-wide record
     * retires its epoch, so a per-site record left on any other site of a
     * network is ignored from then on.
     */
    public static function forget_cleanup_progress(): void
    {
        delete_site_option(self::CLEANUP_PROGRESS);
        delete_option(self::SITE_PROGRESS);
    }

    /** How long the uninstall hook may work before it stops. */
    public static function uninstall_seconds(): float
    {
        $seconds = function_exists('apply_filters')
            ? apply_filters('encypher_uninstall_seconds', self::UNINSTALL_SECONDS)
            : self::UNINSTALL_SECONDS;

        return max(0.0, (float) $seconds);
    }

    /**
     * The one command that finishes cleanup, with or without the plugin
     * active, naming this site's copy by absolute path. WP-CLI still has to
     * find WordPress: run from the WordPress installation directory, or
     * supply --path=<wordpress-root>. WP-CLI refuses unknown --flags on
     * eval-file, so the confirmation and the scope are plain words.
     */
    public static function recovery_command(): string
    {
        return 'wp eval-file ' . dirname(__DIR__) . '/uninstall-cli.php yes'
            . (is_multisite() ? ' network' : '');
    }

    /**
     * Whether this site asked for its signed-content records to go too.
     */
    public static function delete_data_requested(): bool
    {
        $settings = get_option('encypher_provenance_settings', []);

        return is_array($settings) && ! empty($settings['delete_data_on_uninstall']);
    }

    /**
     * Store a checkpoint and confirm it is the stored value.
     *
     * update_option() and update_site_option() answer false both for a failed
     * write and for a value that was already stored, so a false answer is
     * settled by reading the record back.
     *
     * @param array<string,mixed> $value
     */
    private static function store_checked(bool $network, string $key, array $value): bool
    {
        if ($network ? update_site_option($key, $value) : update_option($key, $value, false)) {
            return true;
        }

        return $value === ($network ? get_site_option($key, null) : get_option($key, null));
    }

    /**
     * The stored install-wide record, or null when there is none.
     *
     * @return array{epoch:string,last_site:int,phase:string,family:int,done:bool}|null
     */
    private static function install_progress(): ?array
    {
        $saved = get_site_option(self::CLEANUP_PROGRESS, null);
        if (! is_array($saved) || '' === (string) ($saved['epoch'] ?? '')) {
            return null;
        }

        return [
            'epoch' => (string) $saved['epoch'],
            'last_site' => max(0, (int) ($saved['last_site'] ?? 0)),
            'phase' => 'network' === ($saved['phase'] ?? '') ? 'network' : 'sites',
            'family' => max(0, (int) ($saved['family'] ?? 0)),
            'done' => true === ($saved['done'] ?? false),
        ];
    }

    /**
     * The current site's record for this epoch, or a fresh one. A record
     * from another epoch predates an activation and is ignored.
     *
     * @return array{epoch:string,phase:string,family:int,delete_signed_meta:bool}
     */
    private static function site_progress(string $epoch): array
    {
        $saved = get_option(self::SITE_PROGRESS, null);
        $current = is_array($saved) && $epoch === (string) ($saved['epoch'] ?? '');
        $phase = $current ? (string) ($saved['phase'] ?? '') : 'start';

        return [
            'epoch' => $epoch,
            'phase' => in_array($phase, self::SITE_PHASES, true) ? $phase : 'start',
            'family' => $current ? max(0, (int) ($saved['family'] ?? 0)) : 0,
            'delete_signed_meta' => $current && true === ($saved['delete_signed_meta'] ?? false),
        ];
    }

    /**
     * One step on the current site.
     *
     * @param array<string,mixed> $site
     * @return bool True when the site is finished.
     */
    private static function site_step(array &$site, int $site_id, ?callable $on_site): bool
    {
        switch ($site['phase']) {
            case 'start':
                // Captured and stored before any settings row is deleted, so an
                // interrupted run keeps honouring the administrator's choice.
                $site['delete_signed_meta'] = self::delete_data_requested();
                if (null !== $on_site) {
                    $on_site($site_id, $site['delete_signed_meta'], false);
                }
                self::advance($site, 'schedule');
                return false;

            case 'schedule':
                self::clear_scheduled_work();
                foreach (self::OPTIONS as $option) {
                    delete_option($option);
                }
                self::advance($site, 'options');
                return false;

            case 'options':
                $families = self::site_option_families();
                if (isset($families[$site['family']])) {
                    if (self::delete_options_batch($families[$site['family']]) < self::DELETE_BATCH) {
                        $site['family']++;
                    }
                }
                if ($site['family'] >= count($families)) {
                    self::advance($site, 'postmeta');
                }
                return false;

            case 'postmeta':
                $prefixes = $site['delete_signed_meta'] ? self::SIGNED_POST_META_PREFIXES : self::DERIVED_POST_META_PREFIXES;
                if (isset($prefixes[$site['family']])) {
                    if (self::delete_post_meta_batch($prefixes[$site['family']]) < self::DELETE_BATCH) {
                        $site['family']++;
                    }
                }
                if ($site['family'] >= count($prefixes)) {
                    self::advance($site, 'tables');
                }
                return false;
        }

        // 'tables', the last phase.
        if (isset(self::TABLES[$site['family']])) {
            self::drop_table(self::TABLES[$site['family']]);
            $site['family']++;
        }
        return $site['family'] >= count(self::TABLES);
    }

    /**
     * One step of network-level cleanup, after every site.
     *
     * @param array<string,mixed> $install
     * @return bool True when the network records are gone.
     */
    private static function network_step(array &$install): bool
    {
        // User meta first: it exists on a single site too.
        if (isset(self::USER_META_KEYS[$install['family']])) {
            if (self::delete_user_meta_batch(self::USER_META_KEYS[$install['family']]) < self::DELETE_BATCH) {
                $install['family']++;
            }
            return false;
        }
        if (! is_multisite()) {
            return true;
        }
        $families = self::network_transient_families();
        $family = $install['family'] - count(self::USER_META_KEYS);
        if (isset($families[$family])) {
            if (self::delete_network_site_transients_batch($families[$family]) < self::DELETE_BATCH) {
                $install['family']++;
            }
            return false;
        }
        foreach (self::NETWORK_OPTIONS as $option) {
            delete_site_option($option);
        }
        return true;
    }

    /**
     * Delete one batch of user meta rows with one key, and invalidate the
     * user meta cache of every user touched.
     *
     * @return int Rows found in this batch.
     */
    private static function delete_user_meta_batch(string $meta_key): int
    {
        global $wpdb;

        if (! is_object($wpdb) || ! isset($wpdb->usermeta)) {
            return 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded uninstall sweep of this plugin's own user meta key; the rows found are deleted by id and their user meta caches are invalidated below.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT umeta_id, user_id FROM {$wpdb->usermeta} WHERE meta_key = %s LIMIT %d",
                $meta_key,
                self::DELETE_BATCH
            ),
            ARRAY_A
        );
        $rows = is_array($rows) ? $rows : [];
        if ([] === $rows) {
            return 0;
        }
        $meta_ids = [];
        $user_ids = [];
        foreach ($rows as $row) {
            $meta_ids[] = (int) ($row['umeta_id'] ?? 0);
            $user_ids[(int) ($row['user_id'] ?? 0)] = true;
        }
        $id_list = implode(',', array_map('intval', $meta_ids));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- deletes exactly the row ids selected above, cast to integers; the affected user meta caches are cleared immediately after.
        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE umeta_id IN ({$id_list})");
        foreach (array_keys($user_ids) as $user_id) {
            wp_cache_delete($user_id, 'user_meta');
        }

        return count($rows);
    }

    /** @param array<string,mixed> $progress */
    private static function advance(array &$progress, string $phase): void
    {
        $progress['phase'] = $phase;
        $progress['family'] = 0;
    }

    /** Run work inside one site of a network, and come back. */
    private static function in_site(int $site_id, callable $work): void
    {
        $switch = is_multisite() && get_current_blog_id() !== $site_id;
        if ($switch) {
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- private callers perform plugin-owned data cleanup only, not rendering; the paired finally always restores the original site.
            switch_to_blog($site_id);
        }
        try {
            $work();
        } finally {
            if ($switch) {
                restore_current_blog();
            }
        }
    }

    /**
     * The next site to clean, by id, after the last finished one.
     *
     * WP_Site_Query has no id range argument, and an offset would skip a site
     * if one were added or removed between runs, so the cursor reads the
     * blogs table by primary key.
     */
    private static function next_site_after(int $last_site): ?int
    {
        if (! is_multisite()) {
            return 0 === $last_site ? (int) get_current_blog_id() : null;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall site cursor: one primary-key lookup on the blogs table per site; WP_Site_Query cannot express an id range and an offset would skip sites added or removed between resumed runs.
        $next = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT blog_id FROM {$wpdb->blogs} WHERE blog_id > %d ORDER BY blog_id ASC LIMIT 1",
                $last_site
            )
        );

        return null === $next ? null : (int) $next;
    }

    /**
     * Every option-row family a site sweeps, in order. On a network,
     * site transients live in sitemeta and are swept once, by
     * network_step(), so only a single site sweeps them here.
     *
     * @return list<string>
     */
    private static function site_option_families(): array
    {
        $families = self::OPTION_PREFIXES;
        foreach (self::TRANSIENT_PREFIXES as $prefix) {
            $families[] = '_transient_' . $prefix;
            $families[] = '_transient_timeout_' . $prefix;
        }
        if (! is_multisite()) {
            array_push($families, ...self::network_transient_families());
        }
        return $families;
    }

    /** @return list<string> */
    private static function network_transient_families(): array
    {
        $families = [];
        foreach (self::SITE_TRANSIENT_PREFIXES as $prefix) {
            $families[] = '_site_transient_' . $prefix;
            $families[] = '_site_transient_timeout_' . $prefix;
        }
        return $families;
    }

    /**
     * Delete one batch of option rows whose name starts with a prefix.
     *
     * Names are read first and removed through delete_option(), so a site
     * running a persistent object cache does not keep serving rows that are
     * no longer in the database.
     *
     * @return int Rows found in this batch.
     */
    private static function delete_options_batch(string $prefix): int
    {
        global $wpdb;

        if (! is_object($wpdb)) {
            return 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded uninstall sweep for this plugin's own generated option names, which no API can enumerate; each name found is then deleted through delete_option().
        $names = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT %d",
                $wpdb->esc_like($prefix) . '%',
                self::DELETE_BATCH
            )
        );
        $names = is_array($names) ? $names : [];
        foreach ($names as $name) {
            delete_option((string) $name);
        }

        return count($names);
    }

    /**
     * Delete one batch of multisite site-transient rows in a declared family.
     *
     * WordPress stores these in network sitemeta rather than each blog's
     * options table. Names are removed through delete_site_transient() so the
     * network object cache is invalidated.
     *
     * @return int Rows found in this batch.
     */
    private static function delete_network_site_transients_batch(string $row_prefix): int
    {
        global $wpdb;

        if (! is_object($wpdb) || ! isset($wpdb->sitemeta)) {
            return 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded uninstall sweep over this plugin's declared network transient families; each transient is removed through the cache-aware API below.
        $names = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s LIMIT %d",
                $wpdb->esc_like($row_prefix) . '%',
                self::DELETE_BATCH
            )
        );
        $names = is_array($names) ? $names : [];
        foreach ($names as $name) {
            $name = (string) $name;
            $transient = str_starts_with($name, '_site_transient_timeout_')
                ? substr($name, strlen('_site_transient_timeout_'))
                : substr($name, strlen('_site_transient_'));
            delete_site_transient($transient);
        }

        return count($names);
    }

    /**
     * Delete one batch of post meta rows whose key starts with a prefix.
     *
     * The batch invalidates the meta cache of the posts it touched.
     *
     * @return int Rows found in this batch.
     */
    private static function delete_post_meta_batch(string $prefix): int
    {
        global $wpdb;

        if (! is_object($wpdb)) {
            return 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded uninstall sweep of this plugin's own post meta after an explicit administrator opt-in; the rows found are deleted by id and their post meta caches are invalidated below.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT meta_id, post_id FROM {$wpdb->postmeta} WHERE meta_key LIKE %s LIMIT %d",
                $wpdb->esc_like($prefix) . '%',
                self::DELETE_BATCH
            ),
            ARRAY_A
        );
        $rows = is_array($rows) ? $rows : [];
        if ([] === $rows) {
            return 0;
        }
        $meta_ids = [];
        $post_ids = [];
        foreach ($rows as $row) {
            $meta_ids[] = (int) ($row['meta_id'] ?? 0);
            $post_ids[(int) ($row['post_id'] ?? 0)] = true;
        }
        $id_list = implode(',', array_map('intval', $meta_ids));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- deletes exactly the row ids selected above, cast to integers; the affected post meta caches are cleared immediately after.
        $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_id IN ({$id_list})");
        foreach (array_keys($post_ids) as $post_id) {
            wp_cache_delete($post_id, 'post_meta');
        }

        return count($rows);
    }

    /**
     * Drop one of this plugin's custom tables for the current site.
     */
    private static function drop_table(string $table): void
    {
        global $wpdb;

        if (! is_object($wpdb)) {
            return;
        }

        $name = $wpdb->prefix . $table;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- dropping this plugin's own evidence tables is the point of uninstall; the name is the site prefix plus a class constant.
        $wpdb->query("DROP TABLE IF EXISTS {$name}");
    }
}

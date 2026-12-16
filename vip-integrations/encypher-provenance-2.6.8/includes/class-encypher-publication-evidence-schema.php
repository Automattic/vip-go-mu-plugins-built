<?php
/**
 * Site-local, indexed publication evidence. Publication events and receipts
 * are append-only. The edit log is a local query convenience, and the compact
 * provenance lookup binds public instance and document identifiers to posts
 * without an unindexed postmeta scan.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

if (! class_exists(SigningQueue::class, false)) {
    require_once __DIR__ . '/class-encypher-signing-queue.php';
}

final class PublicationEvidenceSchema
{
    /**
     * 4 adds the signing-queue `lane` column, so backfill volume cannot
     * delay a live publish. The column carries a default, so the upgrade is
     * one ALTER and existing rows stay live work.
     */
    public const SCHEMA_VERSION = 4;
    public const VERSION_OPTION = 'encypher_publication_evidence_schema_version';

    /** Bounded network-provisioning cursor, network-wide. */
    private const NETWORK_CURSOR_OPTION = 'encypher_publication_evidence_cursor';

    /** Sentinel for "never", so date lookups stay pure AND queries. */
    public const NEVER = '1970-01-01 00:00:00';

    /** @var array<string,bool> Prefixes whose tables were verified this request. */
    private static array $verified = [];

    public static function events_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'encypher_publication_events';
    }

    public static function receipts_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'encypher_publication_receipts';
    }

    public static function edit_log_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'encypher_edit_log';
    }

    public static function lookup_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'encypher_provenance_lookup';
    }

    /**
     * The one durable store of signing work still owed.
     *
     * It lives with the evidence tables so a single versioned installer, run
     * only from admin, cron, activation, or CLI, owns every plugin table.
     */
    public static function signing_jobs_table(): string
    {
        return SigningQueue::table();
    }

    /**
     * Install or upgrade all custom tables for the current blog. Idempotent.
     */
    public static function install(): void
    {
        global $wpdb;

        if (! function_exists('dbDelta')) {
            $upgrade_file = ABSPATH . 'wp-admin/includes/upgrade.php';
            if (! is_file($upgrade_file)) {
                return;
            }
            // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable -- fixed core bootstrap path built from trusted ABSPATH, checked for existence above; no request input.
            require_once $upgrade_file;
        }

        dbDelta(self::table_definitions($wpdb->get_charset_collate()));
        SigningQueue::forget_verified();
        unset(self::$verified[$wpdb->prefix]);
        if (! self::tables_exist()) {
            return;
        }
        update_option(self::VERSION_OPTION, self::SCHEMA_VERSION, false);
        self::$verified[$wpdb->prefix] = true;
        SigningQueue::forget_verified();
        SigningQueue::migrate_legacy();
        // Provisioning can run while switched to a quiet subsite, which may
        // never serve a request that would arm its worker. Its migrated jobs
        // still have to drain, so the recurring worker is armed here.
        SigningQueue::ensure_worker_scheduled();
    }

    /**
     * Inspect and upgrade only from an administrative, cron, activation, or
     * CLI context. Public and ordinary REST bootstrap never inspect tables.
     */
    public static function maybe_install(): void
    {
        global $wpdb;
        if (! SigningQueue::background_context()) {
            return;
        }
        if ((int) get_option(self::VERSION_OPTION, 0) === self::SCHEMA_VERSION) {
            if (! empty(self::$verified[$wpdb->prefix])) {
                return;
            }
            if (self::tables_exist()) {
                self::$verified[$wpdb->prefix] = true;
                return;
            }
        }
        $lock_key = 'evidence_schema_' . md5((string) $wpdb->prefix);
        // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.LowCacheTime -- a crashed schema repair must become retryable within 60 seconds; this is an admission lock, not a content cache, and normal completion deletes it in finally.
        if (function_exists('wp_cache_add') && ! wp_cache_add($lock_key, 1, 'encypher', 60)) {
            return;
        }
        try {
            self::install();
        } finally {
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete($lock_key, 'encypher');
            }
        }
    }

    /**
     * One verification per prefix per request, immediately before a write.
     */
    public static function ensure_tables_once(): void
    {
        global $wpdb;
        if (! empty(self::$verified[$wpdb->prefix])) {
            return;
        }
        if (self::tables_exist()) {
            self::$verified[$wpdb->prefix] = true;
        } elseif (SigningQueue::background_context()) {
            self::install();
        }
    }

    public static function tables_exist(): bool
    {
        global $wpdb;
        foreach (
            [
                self::events_table(),
                self::receipts_table(),
                self::edit_log_table(),
                self::lookup_table(),
                self::signing_jobs_table(),
            ] as $table
        ) {
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- schema existence check for plugin-owned custom tables.
            if ((string) $found !== $table) {
                return false;
            }
        }
        return SigningQueue::lane_column_exists();
    }

    /**
     * Provision existing network sites in bounded batches.
     *
     * Returns the number of sites provisioned by this batch, or 0 when the
     * network is fully provisioned, so a long network activation resumes from
     * the stored cursor instead of restarting.
     */
    public static function install_network(int $batch = 20): int
    {
        if (! is_multisite()) {
            self::install();
            return 1;
        }

        $batch = max(1, $batch);
        $offset = (int) get_site_option(self::NETWORK_CURSOR_OPTION, 0);
        $site_ids = get_sites(['number' => $batch, 'offset' => $offset, 'fields' => 'ids']);
        if (! $site_ids) {
            delete_site_option(self::NETWORK_CURSOR_OPTION);
            return 0;
        }

        $provisioned = 0;
        foreach ($site_ids as $blog_id) {
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- data-only table provisioning, legacy-job migration and worker scheduling for this prefix; no theme rendering, and finally restores context.
            switch_to_blog((int) $blog_id);
            try {
                self::install();
                $provisioned++;
            } finally {
                restore_current_blog();
            }
        }

        update_site_option(self::NETWORK_CURSOR_OPTION, $offset + $provisioned);
        return $provisioned;
    }

    /**
     * Provision a newly created site, always restoring the prior blog.
     *
     * @param mixed $site WP_Site, site-like object, or blog id.
     */
    public static function install_for_new_site($site): void
    {
        $blog_id = is_object($site) ? (int) ($site->blog_id ?? 0) : (int) $site;
        if ($blog_id <= 0) {
            return;
        }

        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- new-site table provisioning and worker scheduling use only site data; no target theme/plugin loading is required, and finally restores context.
        switch_to_blog($blog_id);
        try {
            self::install();
        } finally {
            restore_current_blog();
        }
    }

    /**
     * Forget the per-request verification cache. Test and recovery seam.
     */
    public static function forget_verified(): void
    {
        self::$verified = [];
    }


    /**
     * Bind one public provenance identifier to its post.
     */
    public static function bind_provenance_id(string $provenance_id, int $post_id, string $kind): bool
    {
        global $wpdb;
        $provenance_id = trim($provenance_id);
        $kind = in_array($kind, ['instance', 'document'], true) ? $kind : '';
        if ('' === $provenance_id || strlen($provenance_id) > 191 || $post_id <= 0 || '' === $kind) {
            return false;
        }
        if (! is_object($wpdb) || ! method_exists($wpdb, 'replace')) {
            return false;
        }
        self::ensure_tables_once();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- durable indexed binding in a plugin-owned table; object cache is updated below.
        $written = $wpdb->replace(
            self::lookup_table(),
            [
                'provenance_id' => $provenance_id,
                'post_id' => $post_id,
                'id_kind' => $kind,
                'updated_at' => current_time('mysql', true),
            ],
            ['%s', '%d', '%s', '%s']
        );
        if (false === $written) {
            return false;
        }
        if (function_exists('wp_cache_set')) {
            wp_cache_set('provenance_' . md5($provenance_id), $post_id, 'encypher', 86400);
        }
        return true;
    }

    /**
     * Resolve a provenance identifier by primary key. Never installs schema.
     */
    public static function post_for_provenance_id(string $provenance_id): int
    {
        global $wpdb;
        $provenance_id = trim($provenance_id);
        if ('' === $provenance_id || strlen($provenance_id) > 191) {
            return 0;
        }
        $cache_key = 'provenance_' . md5($provenance_id);
        if (function_exists('wp_cache_get')) {
            $found = null;
            $cached = wp_cache_get($cache_key, 'encypher', false, $found);
            if ($found) {
                return max(0, (int) $cached);
            }
        }
        if (
            ! is_object($wpdb)
            || ! method_exists($wpdb, 'prepare')
            || ! method_exists($wpdb, 'get_var')
        ) {
            return 0;
        }
        $lookup_table = self::lookup_table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table name is constructed from the trusted wpdb prefix.
        $lookup_sql = $wpdb->prepare(
            "SELECT post_id FROM {$lookup_table} WHERE provenance_id = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table name uses the trusted wpdb prefix.
            $provenance_id
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- prepared indexed lookup in a plugin-owned table; cached below.
        $post_id = (int) $wpdb->get_var($lookup_sql);
        if ($post_id <= 0) {
            // The evidence ledger indexes both identifiers, so pre-upgrade
            // signed posts remain resolvable without scanning postmeta.
            $events_table = self::events_table();
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table name is constructed from the trusted wpdb prefix.
            $instance_sql = $wpdb->prepare(
                "SELECT post_id FROM {$events_table} WHERE instance_id = %s ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table name uses the trusted wpdb prefix.
                $provenance_id
            );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- prepared indexed legacy lookup; cached below.
            $post_id = (int) $wpdb->get_var($instance_sql);
        }
        if ($post_id <= 0) {
            $events_table = self::events_table();
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table name is constructed from the trusted wpdb prefix.
            $document_sql = $wpdb->prepare(
                "SELECT post_id FROM {$events_table} WHERE document_id = %s ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table name uses the trusted wpdb prefix.
                $provenance_id
            );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- prepared indexed legacy lookup; cached below.
            $post_id = (int) $wpdb->get_var($document_sql);
        }
        if (function_exists('wp_cache_set')) {
            if ($post_id > 0) {
                wp_cache_set($cache_key, $post_id, 'encypher', 86400);
            } else {
                wp_cache_set($cache_key, 0, 'encypher', 300);
            }
        }
        return max(0, $post_id);
    }
    /**
     * @return array<int,string>
     */
    private static function table_definitions(string $charset_collate): array
    {
        return [
            'CREATE TABLE ' . self::events_table() . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event_id varchar(191) NOT NULL,
            chain_seq bigint(20) unsigned NOT NULL DEFAULT 0,
            prev_hash char(64) NOT NULL,
            entry_hash char(64) NOT NULL,
            site_id bigint(20) unsigned NOT NULL DEFAULT 0,
            post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            event_type varchar(48) NOT NULL,
            generation varchar(64) NOT NULL DEFAULT '',
            instance_id varchar(191) NOT NULL DEFAULT '',
            document_id varchar(191) NOT NULL DEFAULT '',
            receipt_token varchar(32) NOT NULL DEFAULT '',
            requested_status varchar(20) NOT NULL DEFAULT '',
            observed_status varchar(20) NOT NULL DEFAULT '',
            actor_kind varchar(10) NOT NULL DEFAULT 'system',
            actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
            reason_code varchar(64) NOT NULL DEFAULT '',
            reason_text text NULL,
            canonical_url varchar(255) NOT NULL DEFAULT '',
            payload_json longtext NULL,
            occurred_at datetime NOT NULL DEFAULT '" . self::NEVER . "',
            PRIMARY KEY  (id),
            UNIQUE KEY event_id (event_id),
            UNIQUE KEY chain_prev (prev_hash),
            KEY post_sequence (post_id,chain_seq),
            KEY type_sequence (event_type,chain_seq),
            KEY instance_id (instance_id),
            KEY document_id (document_id),
            KEY chain_order (chain_seq)
        ) {$charset_collate};",
            'CREATE TABLE ' . self::receipts_table() . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            receipt_token varchar(32) NOT NULL,
            version int(10) unsigned NOT NULL DEFAULT 1,
            event_id varchar(191) NOT NULL,
            site_id bigint(20) unsigned NOT NULL DEFAULT 0,
            post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            generation varchar(64) NOT NULL DEFAULT '',
            instance_id varchar(191) NOT NULL DEFAULT '',
            document_id varchar(191) NOT NULL DEFAULT '',
            canonical_input_digest varchar(191) NOT NULL DEFAULT '',
            publisher varchar(255) NOT NULL DEFAULT '',
            canonical_url varchar(255) NOT NULL DEFAULT '',
            integrity varchar(40) NOT NULL DEFAULT '',
            availability_policy varchar(32) NOT NULL DEFAULT 'post_public_only',
            signed_at varchar(40) NOT NULL DEFAULT '',
            live_verified_at varchar(40) NOT NULL DEFAULT '',
            superseded_at varchar(40) NOT NULL DEFAULT '',
            error_text text NULL,
            recorded_at datetime NOT NULL DEFAULT '" . self::NEVER . "',
            PRIMARY KEY  (id),
            UNIQUE KEY receipt_event (event_id),
            UNIQUE KEY token_version (receipt_token,version),
            KEY post_token (post_id,receipt_token),
            KEY post_order (post_id,id)
        ) {$charset_collate};",
            'CREATE TABLE ' . self::edit_log_table() . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            post_id bigint(20) unsigned NOT NULL,
            block_id varchar(64) NULL,
            action varchar(64) NOT NULL,
            actor_id bigint(20) unsigned NULL,
            content_hash char(64) NULL,
            manifest_id varchar(191) NULL,
            prev_manifest_id varchar(191) NULL,
            instance_id varchar(191) NULL,
            mirrored tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY post_id (post_id),
            KEY block_id (block_id),
            KEY created_at (created_at),
            UNIQUE KEY post_manifest (post_id,manifest_id)
        ) {$charset_collate};",
            'CREATE TABLE ' . self::lookup_table() . " (
            provenance_id varchar(191) NOT NULL,
            post_id bigint(20) unsigned NOT NULL,
            id_kind varchar(16) NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (provenance_id),
            KEY post_id (post_id)
        ) {$charset_collate};",
            SigningQueue::table_definition($charset_collate),
        ];
    }
}

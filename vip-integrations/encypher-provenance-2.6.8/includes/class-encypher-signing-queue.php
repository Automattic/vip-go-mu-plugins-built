<?php
/**
 * The one durable store of signing work that is still owed.
 *
 * A row exists only while a job is unfinished. One recurring worker claims a
 * bounded batch of due rows with a single atomic UPDATE, so a 48-hour outage
 * or a million-post backfill grows an indexed table rather than a serialized
 * option and a core cron array. Post meta stays the readable projection of a
 * job; this table is the only thing that decides what runs next.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

require_once __DIR__ . '/class-encypher-access.php';

final class SigningQueue
{
    /** Recurring bounded worker. Replaces per-post events and the watchdog. */
    public const WORKER_HOOK = 'encypher_signing_worker';
    public const WORKER_SCHEDULE = 'encypher_signing_minute';
    public const WORKER_INTERVAL = 60;

    /** Rows claimed by one worker run. */
    public const CLAIM_BATCH = 25;
    /** Seconds one worker run keeps claiming due work before it yields. */
    public const RUN_BUDGET_SECONDS = 20;
    /**
     * One pending immediate worker pass, on its own hook because core refuses
     * a single event that duplicates a recurring one inside ten minutes.
     */
    public const WORKER_KICK_HOOK = 'encypher_signing_worker_now';

    /**
     * How long a claim keeps a row out of other workers' reach.
     *
     * Matches the lease staleness window, so a worker that dies mid-sign is
     * reclaimed at exactly the moment its post lease is considered stale.
     */
    public const LEASE_SECONDS = 660;

    /** Legacy scheduling authorities retired by this table. */
    public const LEGACY_INDEX_OPTION = 'encypher_signing_job_index';
    public const LEGACY_SIGN_HOOK = 'encypher_deferred_sign';
    public const LEGACY_WATCHDOG_HOOK = 'encypher_signing_watchdog';

    /** Legacy rows migrated, and legacy events unscheduled, per worker run. */
    public const MIGRATION_BATCH = 100;

    /**
     * Per-site migration checkpoint: `cursor` is the last post id whose job
     * projection was offered to the table, `checked` the last retired-index
     * entry reconciled, and `done` records that nothing legacy is left.
     */
    public const MIGRATION_STATE_OPTION = 'encypher_signing_migration';
    /** Revisit checkpoints that skipped durable jobs when the index was absent. */
    private const MIGRATION_VERSION = 2;

    /**
     * States a worker may claim. Terminal work carries no row at all.
     *
     * `account_required` is a hold, not a failure: the credential is not
     * linked to an Encypher account yet, so the row stays claimable and the
     * work is owed as soon as somebody connects one.
     */
    public const CLAIMABLE_STATES = ['queued', 'retrying', 'signing', 'claimed', 'paused_quota', 'account_required'];

    /**
     * Work lanes. Live is a publish, an update, or a person pressing Retry.
     * Backfill is archive volume: the newsroom archive sweep, the WP-CLI
     * backfill, and bulk retries. A backlog of backfill rows can never delay
     * a live one, because every claim fills itself from the live lane first.
     */
    public const LANE_LIVE = 'live';
    public const LANE_BACKFILL = 'backfill';

    /**
     * How many backfill rows may be owed before the archive stops enqueueing.
     *
     * The backlog is the queue's own memory of work still owed. Past this
     * many rows, adding more buys nothing: the same worker drains them at the
     * same rate, and the table only grows. Filterable for publishers who
     * deliberately stage a very large archive run.
     */
    public const BACKFILL_BACKLOG_CAP = 5000;

    /**
     * When the backfill lane may be claimed again.
     *
     * Set from a capacity refusal's Retry-After, so a site that Encypher has
     * asked to slow down stops sending archive volume while it keeps
     * publishing live.
     */
    public const BACKFILL_RESUME_OPTION = 'encypher_backfill_resume_at';

    /** Sentinel for "no deadline", so date comparisons stay pure AND queries. */
    public const NEVER = '1970-01-01 00:00:00';

    /** @var array<string,bool> Prefixes whose jobs table was verified this request. */
    private static array $verified = [];

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'encypher_signing_jobs';
    }

    /**
     * Whether this runtime can reach the queue table.
     *
     * Standalone regression harnesses replace $wpdb with a narrow fake. A
     * runtime that cannot query simply has no durable queue, and callers fall
     * back to the same failure they already report for an unwritable index.
     */
    public static function available(): bool
    {
        global $wpdb;
        return is_object($wpdb)
            && isset($wpdb->prefix)
            && method_exists($wpdb, 'prepare')
            && method_exists($wpdb, 'query')
            && method_exists($wpdb, 'get_results');
    }

    public static function to_sql(int $timestamp): string
    {
        return $timestamp > 0 ? gmdate('Y-m-d H:i:s', $timestamp) : self::NEVER;
    }

    public static function from_sql(?string $value): int
    {
        if (null === $value || '' === $value || self::NEVER === $value) {
            return 0;
        }
        $parsed = strtotime($value . ' UTC');
        return is_int($parsed) && $parsed > 0 ? $parsed : 0;
    }

    /**
     * Column definition used by the versioned evidence-schema installer.
     *
     * `lane` arrives with a default, so the upgrade is one ALTER: every row
     * already in the table is live work, which is what it was queued as.
     * Nothing walks the rows, however large the backlog is.
     */
    public static function table_definition(string $charset_collate): string
    {
        return 'CREATE TABLE ' . self::table() . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            post_id bigint(20) unsigned NOT NULL,
            kind varchar(32) NOT NULL DEFAULT 'post',
            generation varchar(64) NOT NULL DEFAULT '',
            state varchar(20) NOT NULL DEFAULT 'queued',
            lane varchar(16) NOT NULL DEFAULT '" . self::LANE_LIVE . "',
            attempts int(10) unsigned NOT NULL DEFAULT 0,
            due_at datetime NOT NULL DEFAULT '" . self::NEVER . "',
            lease_token varchar(64) NOT NULL DEFAULT '',
            lease_until datetime NULL DEFAULT NULL,
            last_error_code varchar(64) NOT NULL DEFAULT '',
            retryable tinyint(1) NOT NULL DEFAULT 0,
            expires_at datetime NOT NULL DEFAULT '" . self::NEVER . "',
            args_json text NULL,
            updated_at datetime NOT NULL DEFAULT '" . self::NEVER . "',
            PRIMARY KEY  (id),
            UNIQUE KEY post_kind (post_id,kind),
            KEY due_at (due_at),
            KEY lane_due (lane,due_at),
            KEY lease_token (lease_token)
        ) {$charset_collate};";
    }

    /** Normalize any caller-supplied lane to one of the two real lanes. */
    public static function lane(string $lane): string
    {
        return self::LANE_BACKFILL === strtolower(trim($lane)) ? self::LANE_BACKFILL : self::LANE_LIVE;
    }

    /** @var string Claim token this request holds, when it is a worker. */
    private static string $held_token = '';
    private static int $held_post_id = 0;
    private static string $held_kind = '';
    private static string $held_generation = '';

    /**
     * Whether the jobs table is present, checked read-only and cached.
     *
     * A publish never creates schema. Provisioning happens at activation and,
     * for upgrades, in admin, cron, or WP-CLI contexts. Anywhere else a
     * missing table is reported as unavailable and the caller surfaces the
     * visible queue error rather than running DDL on a front-end request.
     */
    public static function table_available(): bool
    {
        global $wpdb;
        if (! self::available()) {
            return false;
        }
        if (isset(self::$verified[$wpdb->prefix])) {
            return self::$verified[$wpdb->prefix];
        }
        $present = self::table_exists();
        if (! $present && self::background_context() && class_exists(PublicationEvidenceSchema::class)) {
            PublicationEvidenceSchema::install();
            $present = self::table_exists();
        }
        self::$verified[$wpdb->prefix] = $present;
        return $present;
    }

    private static function table_exists(): bool
    {
        global $wpdb;
        if (! method_exists($wpdb, 'get_var')) {
            return false;
        }
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only existence check for a plugin-owned table.
        return (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table
            && self::lane_column_exists();
    }

    public static function lane_column_exists(): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh SHOW COLUMNS must observe completed schema installation, not a stale cached readiness result.
        return 'lane' === (string) $wpdb->get_var(
            $wpdb->prepare('SHOW COLUMNS FROM `' . self::table() . '` LIKE %s', 'lane') // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifier is only the trusted wpdb prefix plus the fixed plugin table suffix; the column value is prepared. Keep SHOW for routed databases and WP 6.0.
        );
    }

    /**
     * Whether this request may do the plugin's background writes: DDL, a
     * recurring event repaired, a one-time migration. An authenticated admin
     * request with settings authority, a cron run or WP-CLI. WordPress also
     * calls anonymous admin-ajax requests admin requests; those cannot write.
     */
    public static function background_context(): bool
    {
        return (function_exists('wp_doing_cron') && wp_doing_cron())
            || (defined('DOING_CRON') && DOING_CRON)
            || (defined('WP_CLI') && WP_CLI)
            || (function_exists('is_admin') && is_admin()
                && function_exists('is_user_logged_in') && is_user_logged_in()
                && function_exists('current_user_can') && current_user_can(Access::MANAGE_SETTINGS));
    }

    /** Test and recovery seam. */
    public static function forget_verified(): void
    {
        self::$verified = [];
    }

    /**
     * Fence worker writes to the exact claimed post, kind and generation.
     *
     * A worker holds its token for as long as it is working on the row. Any
     * mutation it makes afterwards matches only while the row still carries
     * that token, so a worker that overran its lease can never clear or
     * overwrite its successor's claim.
     * Claim scopes must not nest: release_hold() clears this single scope.
     * Genuine nested publications enqueue work without entering another
     * claimed-job scope.
     */
    public static function hold(string $token, int $post_id, string $kind, string $generation): void
    {
        self::$held_token = $token;
        self::$held_post_id = $post_id;
        self::$held_kind = $kind;
        self::$held_generation = $generation;
    }

    public static function release_hold(): void
    {
        self::$held_token = '';
        self::$held_post_id = 0;
        self::$held_kind = '';
        self::$held_generation = '';
    }

    public static function held_token(): string
    {
        return self::$held_token;
    }

    private static function token_for(int $post_id, string $kind): string
    {
        return $post_id === self::$held_post_id && ('' === $kind || $kind === self::$held_kind)
            ? self::$held_token : '';
    }

    /**
     * Keep a held claim alive while a long sign is still running.
     */
    public static function renew(int $post_id, string $kind, ?int $now = null, int $lease_seconds = self::LEASE_SECONDS): bool
    {
        global $wpdb;
        $token = self::token_for($post_id, $kind);
        if ('' === $token || ! self::table_available() || $post_id <= 0) {
            return false;
        }
        $now = $now ?? time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- token-fenced lease renewal in a plugin-owned table.
        return 1 === (int) $wpdb->update(
            self::table(),
            ['lease_until' => self::to_sql($now + max(1, $lease_seconds)), 'updated_at' => self::to_sql($now)],
            ['post_id' => $post_id, 'kind' => substr($kind, 0, 32), 'lease_token' => $token],
            ['%s', '%s'],
            ['%d', '%s', '%s']
        );
    }

    /** Outcomes of a queue write. */
    public const WRITE_OK = 'written';
    public const WRITE_SUPERSEDED = 'superseded';
    public const WRITE_FAILED = 'failed';

    /**
     * Record, or move, the one row that owes work for this post and kind.
     *
     * A worker's own in-flight states keep their lease columns; every other
     * state clears them, so rescheduling a row also hands it back. While a
     * claim token is held, the write matches only a row still carrying that
     * token: a worker that overran its lease reports `superseded` instead of
     * overwriting its replacement.
     *
     * @param array<int,mixed> $args Exact worker arguments.
     * @param string           $lane LANE_LIVE or LANE_BACKFILL.
     * @param array<string,mixed>|null $expected_row For unchanged work, compare
     *        the observed row atomically. An empty array means insert only.
     * @return string One of WRITE_OK, WRITE_SUPERSEDED, WRITE_FAILED.
     */
    public static function upsert(
        int $post_id,
        string $kind,
        array $args,
        string $state,
        int $due_at,
        int $expires_at,
        int $attempts,
        string $generation = '',
        string $error_code = '',
        bool $retryable = false,
        ?int $now = null,
        string $lane = self::LANE_LIVE,
        ?array $expected_row = null
    ): string {
        global $wpdb;
        if ($post_id <= 0 || '' === $kind || ! self::table_available()) {
            return self::WRITE_FAILED;
        }
        $now = $now ?? time();
        $in_flight = in_array($state, ['signing', 'claimed'], true);
        $data = [
            'post_id' => $post_id,
            'kind' => substr($kind, 0, 32),
            'generation' => substr($generation, 0, 64),
            'state' => substr($state, 0, 20),
            'attempts' => max(0, $attempts),
            'due_at' => self::to_sql(max(1, $due_at)),
            'last_error_code' => substr($error_code, 0, 64),
            'retryable' => $retryable ? 1 : 0,
            'expires_at' => self::to_sql(max(0, $expires_at)),
            'args_json' => self::encode_args($args),
            'updated_at' => self::to_sql($now),
            'lane' => self::lane($lane),
        ];
        $formats = ['%d', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s'];
        if (! $in_flight) {
            $data['lease_token'] = '';
            $data['lease_until'] = null;
            $formats[] = '%s';
            $formats[] = '%s';
        }

        $table = self::table();
        // A callback may enqueue another post or a newly authorized hold on
        // this post. Neither operation inherits the outer generation's claim.
        $token = $generation === self::$held_generation ? self::token_for($post_id, $kind) : '';
        $where = ['post_id' => $post_id, 'kind' => $data['kind']];
        $where_formats = ['%d', '%s'];
        if ('' !== $token && null === $expected_row) {
            $where['lease_token'] = $token;
            $where_formats[] = '%s';
        }
        if (null !== $expected_row && [] !== $expected_row) {
            if ('' !== $token && $token !== (string) $expected_row['lease_token']) {
                return self::WRITE_SUPERSEDED;
            }
            // The row can be claimed or rescheduled after its earlier read.
            // Match every mutable field, not just a second-resolution time.
            foreach (['generation', 'state', 'lane', 'lease_token', 'last_error_code'] as $column) {
                $where[$column] = (string) $expected_row[$column];
                $where_formats[] = '%s';
            }
            $where['attempts'] = (int) $expected_row['attempts'];
            $where_formats[] = '%d';
            $where['retryable'] = ! empty($expected_row['retryable']) ? 1 : 0;
            $where_formats[] = '%d';
            $where['args_json'] = self::encode_args($expected_row['args']);
            $where_formats[] = '%s';
            foreach (['due_at', 'expires_at', 'updated_at', 'lease_until'] as $column) {
                $value = (int) $expected_row[$column];
                $where[$column] = 'lease_until' === $column && 0 === $value ? null : self::to_sql($value);
                $where_formats[] = '%s';
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- durable queue row in a plugin-owned table; the unique key, claim token and optional complete row comparison are concurrency guards.
        $updated = [] === $expected_row ? 0 : $wpdb->update($table, $data, $where, $formats, $where_formats);
        if (is_int($updated) && $updated > 0) {
            return self::WRITE_OK;
        }
        $current = self::row($post_id, $kind);
        if (null !== $current) {
            if ('' !== $token && $token !== (string) $current['lease_token']) {
                // This worker no longer owns the row. Its replacement does.
                return self::WRITE_SUPERSEDED;
            }
            // An identical value updates zero rows; the row is still correct.
            return false === $updated ? self::WRITE_FAILED : self::WRITE_OK;
        }
        if (null !== $expected_row && [] !== $expected_row) {
            // A row that disappeared after observation is finished work,
            // not permission for an old request to recreate its obligation.
            return self::WRITE_SUPERSEDED;
        }
        if ('' !== $token) {
            // The row this worker held is gone, so its work is finished or
            // was taken over. Recreating it would resurrect terminal work.
            return self::WRITE_SUPERSEDED;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- durable queue row in a plugin-owned table.
        $inserted = $wpdb->insert($table, $data, $formats);
        if (false !== $inserted) {
            return self::WRITE_OK;
        }
        // A concurrent enqueue won the unique key. Its row owes the same work.
        return null !== self::row($post_id, $kind) ? self::WRITE_OK : self::WRITE_FAILED;
    }

    /**
     * Drop the row for finished work. Terminal jobs keep no queue presence.
     *
     * While a claim token is held the delete matches only a row still
     * carrying it, so a worker that lost its lease cannot delete the claim
     * its replacement now owns.
     */
    public static function forget(int $post_id, string $kind = ''): bool
    {
        global $wpdb;
        if ($post_id <= 0 || ! self::table_available() || ! method_exists($wpdb, 'delete')) {
            return false;
        }
        $where = ['post_id' => $post_id];
        $formats = ['%d'];
        if ('' !== $kind) {
            $where['kind'] = substr($kind, 0, 32);
            $formats[] = '%s';
        }
        $token = self::token_for($post_id, $kind);
        if ('' !== $token) {
            $where['lease_token'] = $token;
            $formats[] = '%s';
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- durable queue row in a plugin-owned table.
        return false !== $wpdb->delete(self::table(), $where, $formats);
    }

    /**
     * Claim up to $limit due rows for this worker, live work first.
     *
     * The live lane is filled to the batch limit before a single backfill row
     * is looked at, so an archive of a million posts cannot put a publish
     * behind it. Each UPDATE is the whole mutual exclusion for its lane:
     * MySQL locks each matching row, and the WHERE clause skips anything
     * another worker still holds. The follow-up SELECT is fenced to this
     * run's token, so two workers can never read the same job.
     *
     * A caller that names one lane gets only that lane. The worker uses this
     * to take archive rows a few at a time while it rechecks the live lane
     * between them.
     *
     * @param string|null $lane LANE_LIVE, LANE_BACKFILL, or null for both.
     * @return list<array<string,mixed>>
     */
    public static function claim(
        string $token,
        ?int $now = null,
        int $limit = self::CLAIM_BATCH,
        int $lease_seconds = self::LEASE_SECONDS,
        ?string $lane = null
    ): array {
        global $wpdb;
        if ('' === $token || ! self::table_available()) {
            return [];
        }
        $now = $now ?? time();
        $limit = max(1, $limit);
        $lane = null === $lane ? null : self::lane($lane);
        $claimed = self::LANE_BACKFILL === $lane
            ? 0
            : self::claim_lane($token, self::LANE_LIVE, $now, $limit, $lease_seconds);
        if (
            self::LANE_LIVE !== $lane
            && $claimed < $limit
            && self::backfill_admitted($now)
        ) {
            $claimed += self::claim_lane($token, self::LANE_BACKFILL, $now, $limit - $claimed, $lease_seconds);
        }
        if ($claimed < 1) {
            return [];
        }
        $table = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from the trusted wpdb prefix.
        $read_sql = $wpdb->prepare(
            "SELECT * FROM {$table} WHERE lease_token = %s ORDER BY due_at ASC, id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
            $token,
            $limit
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- prepared token-fenced read of rows this run just claimed.
        $rows = $wpdb->get_results($read_sql, ARRAY_A);
        if (! is_array($rows)) {
            return [];
        }
        $claims = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $claims[] = self::normalize_row($row);
            }
        }
        // The read is already in due order. PHP's sort is stable, so running
        // the live rows of one batch before its backfill rows keeps that
        // order inside each lane.
        usort(
            $claims,
            static fn(array $a, array $b): int => (self::LANE_BACKFILL === $a['lane'] ? 1 : 0)
                <=> (self::LANE_BACKFILL === $b['lane'] ? 1 : 0)
        );
        return $claims;
    }

    /** Claim due rows from exactly one lane. Returns how many it took. */
    private static function claim_lane(
        string $token,
        string $lane,
        int $now,
        int $limit,
        int $lease_seconds
    ): int {
        global $wpdb;
        $limit = max(0, $limit);
        if ($limit < 1) {
            return 0;
        }
        $table = self::table();
        $states = "'" . implode("','", self::CLAIMABLE_STATES) . "'";
        $now_sql = self::to_sql($now);
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name comes from the trusted wpdb prefix and the state list is a fixed class constant; every value is a placeholder.
        $claim_sql = $wpdb->prepare(
            "UPDATE {$table} SET state = 'claimed', lease_token = %s, lease_until = %s, updated_at = %s
             WHERE state IN ({$states})
               AND lane = %s
               AND due_at <= %s
               AND (lease_until IS NULL OR lease_until < %s)
             ORDER BY due_at ASC, id ASC
             LIMIT %d",
            $token,
            self::to_sql($now + max(1, $lease_seconds)),
            $now_sql,
            self::lane($lane),
            $now_sql,
            $now_sql,
            $limit
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- prepared atomic claim against a plugin-owned queue table.
        $claimed = $wpdb->query($claim_sql);
        return is_int($claimed) && $claimed > 0 ? $claimed : 0;
    }

    /**
     * Hold the backfill lane until $until, after a capacity refusal.
     *
     * Encypher answering "not now" is about the whole site, not about one
     * article, so the rest of the archive stops asking while live publishing
     * carries on.
     */
    public static function defer_backfill(int $until): void
    {
        if (! function_exists('update_option')) {
            return;
        }
        $current = self::backfill_resume_at();
        if ($until > $current) {
            update_option(self::BACKFILL_RESUME_OPTION, $until, false);
        }
    }

    /** When the backfill lane may be claimed again, or 0. */
    public static function backfill_resume_at(): int
    {
        if (! function_exists('get_option')) {
            return 0;
        }
        return max(0, (int) get_option(self::BACKFILL_RESUME_OPTION, 0));
    }

    public static function backfill_admitted(?int $now = null): bool
    {
        return self::backfill_resume_at() <= ($now ?? time());
    }

    /** Rows still owed in one lane, whether or not they are due yet. */
    public static function lane_pending(string $lane): int
    {
        global $wpdb;
        if (! self::available() || ! method_exists($wpdb, 'get_var')) {
            return 0;
        }
        $table = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from the trusted wpdb prefix.
        $sql = $wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE lane = %s", self::lane($lane)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- prepared indexed COUNT over a plugin-owned table.
        return max(0, (int) $wpdb->get_var($sql));
    }

    /** Rows in one lane that are due now. */
    public static function lane_due(string $lane, ?int $now = null): int
    {
        global $wpdb;
        if (! self::available() || ! method_exists($wpdb, 'get_var')) {
            return 0;
        }
        $table = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from the trusted wpdb prefix.
        $sql = $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE lane = %s AND due_at <= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
            self::lane($lane),
            self::to_sql($now ?? time())
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- prepared indexed COUNT over a plugin-owned table.
        return max(0, (int) $wpdb->get_var($sql));
    }

    /**
     * How many backfill rows may be owed before enqueueing more is pointless.
     */
    public static function backfill_backlog_cap(): int
    {
        $cap = self::BACKFILL_BACKLOG_CAP;
        if (function_exists('apply_filters')) {
            $cap = (int) apply_filters('encypher_backfill_backlog_cap', $cap);
        }
        return max(1, $cap);
    }

    /** Whether the backfill backlog is at or above its cap. */
    public static function backfill_backlog_full(): bool
    {
        return self::lane_pending(self::LANE_BACKFILL) >= self::backfill_backlog_cap();
    }

    /**
     * Post ids whose row sits in one state, oldest first. Bounded.
     *
     * @return list<int>
     */
    public static function post_ids_in_state(string $state, int $limit = self::CLAIM_BATCH): array
    {
        global $wpdb;
        if (! self::available() || '' === $state) {
            return [];
        }
        $table = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from the trusted wpdb prefix.
        $sql = $wpdb->prepare(
            "SELECT post_id FROM {$table} WHERE state = %s ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
            substr($state, 0, 20),
            max(1, $limit)
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- prepared bounded read of a plugin-owned table.
        $rows = $wpdb->get_results($sql, ARRAY_A);
        $ids = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $post_id = (int) (is_array($row) ? ($row['post_id'] ?? 0) : 0);
            if ($post_id > 0) {
                $ids[] = $post_id;
            }
        }
        return $ids;
    }

    /**
     * Hand a claimed row back without running it, at an explicit due time.
     *
     * Fenced to the held claim token, so only the worker that still owns the
     * row can hand it back.
     */
    public static function release(int $post_id, string $kind, string $state, int $due_at): bool
    {
        global $wpdb;
        if ($post_id <= 0 || ! self::table_available()) {
            return false;
        }
        $where = ['post_id' => $post_id, 'kind' => substr($kind, 0, 32)];
        $where_formats = ['%d', '%s'];
        $token = self::token_for($post_id, $kind);
        if ('' !== $token) {
            $where['lease_token'] = $token;
            $where_formats[] = '%s';
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- durable queue row in a plugin-owned table.
        return 1 === (int) $wpdb->update(
            self::table(),
            [
                'state' => substr($state, 0, 20),
                'due_at' => self::to_sql(max(1, $due_at)),
                'lease_token' => '',
                'lease_until' => null,
                'updated_at' => self::to_sql(time()),
            ],
            $where,
            ['%s', '%s', '%s', '%s', '%s'],
            $where_formats
        );
    }

    /**
     * How many jobs one worker run may claim.
     *
     * A publisher draining a very large backfill raises this, and the
     * `encypher_signing_worker_budget` filter bounds how long one run works
     * before handing the request back. Capacity is reported so an operator
     * can see whether the backlog is shrinking.
     */
    public static function claim_batch(): int
    {
        $batch = self::CLAIM_BATCH;
        if (function_exists('apply_filters')) {
            $batch = (int) apply_filters('encypher_signing_worker_batch', $batch);
        }
        return max(1, min(1000, $batch));
    }

    /** Seconds one worker run keeps claiming due work before it yields. */
    public static function run_budget(): int
    {
        $budget = self::RUN_BUDGET_SECONDS;
        if (function_exists('apply_filters')) {
            $budget = (int) apply_filters('encypher_signing_worker_budget', $budget);
        }
        return max(1, min(300, $budget));
    }

    /**
     * Observable capacity, for the Status card, the CLI, and diagnostics.
     *
     * @return array<string,mixed>
     */
    public static function capacity(?int $now = null): array
    {
        $now = $now ?? time();
        $states = self::state_counts();
        $pending = array_sum($states);
        $due = self::due_count($now);
        $batch = self::claim_batch();
        // One recurring run a minute, claiming batches until its time budget.
        $per_minute = $batch;
        $next_due = self::next_due_at();
        return [
            'pending' => $pending,
            'due_now' => $due,
            'by_state' => $states,
            'batch_per_run' => $batch,
            'runs_per_minute' => 1,
            'jobs_per_minute' => $per_minute,
            'next_due_at' => $next_due,
            'backfill_pending' => self::lane_pending(self::LANE_BACKFILL),
            'backfill_backlog_cap' => self::backfill_backlog_cap(),
            'backfill_resume_at' => self::backfill_resume_at(),
            'estimated_drain_minutes' => $per_minute > 0 ? (int) ceil($pending / $per_minute) : 0,
            'worker_scheduled_at' => function_exists('wp_next_scheduled')
                ? (int) wp_next_scheduled(self::WORKER_HOOK)
                : 0,
        ];
    }

    /** Rows due at or before $now. */
    public static function due_count(?int $now = null): int
    {
        global $wpdb;
        if (! self::available() || ! method_exists($wpdb, 'get_var')) {
            return 0;
        }
        $table = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from the trusted wpdb prefix.
        $sql = $wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE due_at <= %s", self::to_sql($now ?? time())); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- prepared indexed COUNT over a plugin-owned table.
        return max(0, (int) $wpdb->get_var($sql));
    }

    /** When the next job becomes due, or 0 when nothing is owed. */
    public static function next_due_at(): int
    {
        global $wpdb;
        if (! self::available() || ! method_exists($wpdb, 'get_var')) {
            return 0;
        }
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- indexed MIN over a plugin-owned table whose name uses the trusted wpdb prefix.
        return self::from_sql((string) $wpdb->get_var("SELECT MIN(due_at) FROM {$table}"));
    }

    /**
     * Keep exactly one recurring worker event for the current site.
     *
     * Called while switched to each site during network provisioning, so a
     * subsite nobody has visited still drains its migrated jobs.
     */
    public static function ensure_worker_scheduled(): void
    {
        if (
            ! function_exists('wp_next_scheduled')
            || ! function_exists('wp_schedule_event')
            || wp_next_scheduled(self::WORKER_HOOK)
        ) {
            return;
        }
        wp_schedule_event(time() + self::WORKER_INTERVAL, self::WORKER_SCHEDULE, self::WORKER_HOOK);
    }

    /** @return array<string,mixed>|null */
    public static function row(int $post_id, string $kind): ?array
    {
        global $wpdb;
        if (! self::available() || ! method_exists($wpdb, 'get_row') || $post_id <= 0) {
            return null;
        }
        $table = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from the trusted wpdb prefix.
        $sql = $wpdb->prepare(
            "SELECT * FROM {$table} WHERE post_id = %d AND kind = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
            $post_id,
            substr($kind, 0, 32)
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- prepared primary-key read of a plugin-owned table.
        $row = $wpdb->get_row($sql, ARRAY_A);
        return is_array($row) ? self::normalize_row($row) : null;
    }

    /**
     * Post ids that owe work at or before $now, cheapest first.
     *
     * @return list<int>
     */
    public static function due_post_ids(int $now, int $limit = self::CLAIM_BATCH): array
    {
        global $wpdb;
        if (! self::available()) {
            return [];
        }
        $table = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from the trusted wpdb prefix.
        $sql = $wpdb->prepare(
            "SELECT post_id FROM {$table} WHERE due_at <= %s ORDER BY due_at ASC, id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
            self::to_sql($now),
            max(1, $limit)
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- prepared indexed read of a plugin-owned table.
        $rows = $wpdb->get_results($sql, ARRAY_A);
        $ids = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $post_id = (int) ($row['post_id'] ?? 0);
            if ($post_id > 0) {
                $ids[] = $post_id;
            }
        }
        return $ids;
    }

    /**
     * How many rows owe work, by state. At most one row per state, so the
     * result is bounded however large the backlog is.
     *
     * @return array<string,int>
     */
    public static function state_counts(): array
    {
        global $wpdb;
        if (! self::available()) {
            return [];
        }
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- grouped COUNT over a plugin-owned table whose name uses the trusted wpdb prefix.
        $rows = $wpdb->get_results("SELECT state, COUNT(*) AS total FROM {$table} GROUP BY state", ARRAY_A);
        $counts = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $state = (string) ($row['state'] ?? '');
            if ('' !== $state) {
                $counts[$state] = max(0, (int) ($row['total'] ?? 0));
            }
        }
        return $counts;
    }

    /** Rows still owing work. Bounded diagnostic and scale measurement. */
    public static function size(): int
    {
        global $wpdb;
        if (! self::available() || ! method_exists($wpdb, 'get_var')) {
            return 0;
        }
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- COUNT over a plugin-owned table whose name uses the trusted wpdb prefix.
        return max(0, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}"));
    }

    /**
     * Move legacy scheduling state into the table, in bounded batches.
     *
     * The migration walks the indexed `_encypher_signing_job` post meta by
     * post id and gives each unfinished job a row, verifying the write before
     * the cursor advances. The retired option is never rewritten: it is read
     * only to reconcile, and deleted only when every entry it still holds is
     * either represented in the table or owes no work. That delete matches the
     * exact value that was reconciled, so an old worker that wrote the option
     * during a rolling deployment keeps its entry and the pass starts again.
     *
     * Nothing here overwrites an existing row, so a repeated or overlapping
     * pass cannot undo progress a worker has already made.
     *
     * Returns the number of jobs migrated by this pass. Per site: on multisite
     * the caller runs it while switched to each site.
     */
    public static function migrate_legacy(int $limit = self::MIGRATION_BATCH): int
    {
        if (! function_exists('get_option')) {
            return 0;
        }
        $limit = max(1, $limit);
        $state = self::migration_state();
        $present = self::legacy_index_present();
        if (! $present && ! empty($state['done'])) {
            return 0;
        }
        if (! empty($state['done'])) {
            // An old worker wrote the retired index again mid-rollout. Its
            // entries are owed a table row, so the pass reopens.
            $state = ['cursor' => 0, 'checked' => 0, 'done' => false];
        }
        if (! self::table_available()) {
            return 0;
        }

        $migrated = 0;
        $candidates = self::legacy_job_post_ids($state['cursor'], $limit);
        foreach ($candidates as $post_id) {
            $written = self::migrate_one_job($post_id);
            if ($written < 0) {
                // The write that was owed failed. The cursor stays where it
                // is, so nothing is dropped and the next pass retries it.
                self::save_migration_state($state);
                return $migrated;
            }
            $state['cursor'] = $post_id;
            $migrated += $written;
        }
        if (count($candidates) >= $limit) {
            // More job projections to walk before reconciliation can start.
            self::save_migration_state($state);
            return $migrated;
        }
        $migrated += self::reconcile_legacy_index($state, max(1, $limit - count($candidates)));
        self::save_migration_state($state);
        return $migrated;
    }

    /**
     * Verify the retired index holds nothing the table does not, then retire
     * it. Bounded per pass, and resumable from the stored checkpoint.
     *
     * Returns the number of entries that still needed a row.
     *
     * @param array{cursor:int,checked:int,done:bool} $state
     */
    private static function reconcile_legacy_index(array &$state, int $limit): int
    {
        $raw = get_option(self::LEGACY_INDEX_OPTION, null);
        if (! is_array($raw)) {
            $state = [
                'cursor' => 0,
                'checked' => 0,
                'done' => 0 === self::unschedule_legacy_events(self::MIGRATION_BATCH),
            ];
            return 0;
        }
        $pending = [];
        foreach (array_keys($raw) as $key) {
            $post_id = (int) $key;
            if ($post_id > $state['checked']) {
                $pending[] = $post_id;
            }
        }
        sort($pending);
        $migrated = 0;
        $verified = 0;
        foreach ($pending as $post_id) {
            if ($verified >= $limit) {
                // The rest is verified by the next pass.
                return $migrated;
            }
            $written = self::migrate_one_job($post_id);
            if ($written < 0) {
                return $migrated;
            }
            $state['checked'] = $post_id;
            $migrated += $written;
            $verified++;
        }
        if (! self::delete_legacy_index_if_matches($raw)) {
            // The option changed while it was being reconciled. Whatever was
            // added is owed a row, so both cursors go back to the start.
            $state['cursor'] = 0;
            $state['checked'] = 0;
            return $migrated;
        }
        $state = [
            'cursor' => 0,
            'checked' => 0,
            'done' => 0 === self::unschedule_legacy_events(self::MIGRATION_BATCH),
        ];
        return $migrated;
    }

    /**
     * Give one legacy job a row, or confirm it does not need one.
     *
     * Returns 1 when a row was written, 0 when none was owed, and -1 when a
     * write that was owed failed, which is what holds the cursor in place.
     */
    private static function migrate_one_job(int $post_id): int
    {
        if ($post_id <= 0) {
            return 0;
        }
        $job = function_exists('get_post_meta')
            ? get_post_meta($post_id, SigningStatus::JOB_META, true)
            : [];
        $job = is_array($job) ? $job : [];
        if ([] === $job) {
            // Nothing authorizes work for this post. A row here would be
            // dropped by the worker on sight.
            return 0;
        }
        $kind = (string) ($job['kind'] ?? 'post');
        $kind = '' !== $kind ? $kind : 'post';
        if (null !== self::row($post_id, $kind)) {
            // The table already owns this job and may have moved it on.
            return 0;
        }
        $now = time();
        $state = (string) ($job['state'] ?? 'queued');
        if (in_array($state, ['signed', 'expired', 'abandoned'], true)) {
            return 0;
        }
        if ('failed' === $state && ! SigningStatus::awaiting_retry($job, $now)) {
            return 0;
        }
        $args = is_array($job['args'] ?? null) && [] !== $job['args']
            ? array_values($job['args'])
            : [$post_id];
        $error = is_array($job['error'] ?? null) ? $job['error'] : [];
        $updated_at = max(1, (int) ($job['updated_at'] ?? 0) ?: $now);
        $due_at = 'signing' === $state
            ? $updated_at + SigningStatus::STALE_AFTER_SECONDS + 1
            : max(1, (int) ($job['next_retry_at'] ?? 0) ?: $updated_at);
        return self::WRITE_OK === self::upsert(
            $post_id,
            $kind,
            $args,
            'failed' === $state ? 'retrying' : $state,
            $due_at,
            SigningStatus::job_expires_at($job),
            max(0, (int) ($job['attempts'] ?? 0)),
            (string) ($args[4] ?? ''),
            (string) ($error['code'] ?? ''),
            ! empty($error['retryable']),
            $now,
            // A job queued before lanes existed is live work, which is what
            // it was queued as.
            self::lane((string) ($job['lane'] ?? self::LANE_LIVE)),
            [] // Admit only; a concurrent enqueue or claim owns its newer row.
        ) ? 1 : -1;
    }

    /**
     * Post ids carrying a legacy job projection, after the cursor.
     *
     * One indexed range scan per pass, so an upgrade costs the same whether
     * the site owes ten jobs or a million.
     *
     * @return list<int>
     */
    private static function legacy_job_post_ids(int $after, int $limit): array
    {
        global $wpdb;
        if (! self::available() || empty($wpdb->postmeta)) {
            return [];
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from the trusted wpdb property.
        $sql = $wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
            SigningStatus::JOB_META,
            max(0, $after),
            max(1, $limit)
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- prepared indexed cursor over core post meta; a cached read cannot page a migration.
        $rows = $wpdb->get_results($sql, ARRAY_A);
        $ids = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $post_id = (int) (is_array($row) ? ($row['post_id'] ?? 0) : 0);
            if ($post_id > 0) {
                $ids[] = $post_id;
            }
        }
        return $ids;
    }

    /**
     * Whether the retired index still exists, without unserializing it.
     */
    private static function legacy_index_present(): bool
    {
        global $wpdb;
        if (self::available() && ! empty($wpdb->options) && method_exists($wpdb, 'get_var')) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from the trusted wpdb property.
            $sql = $wpdb->prepare(
                "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
                self::LEGACY_INDEX_OPTION
            );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- existence probe that deliberately avoids reading a possibly huge option body.
            $found = $wpdb->get_var($sql);
            return null !== $found && '' !== (string) $found;
        }
        return is_array(get_option(self::LEGACY_INDEX_OPTION, null));
    }

    /**
     * Delete the retired index only while it is exactly what was reconciled.
     *
     * WordPress has no compare-and-delete option API, so this mirrors the
     * conditional SQL the signing leases already use. A concurrent old worker
     * that added an entry leaves the option in place.
     *
     * @param array<mixed,mixed> $expected
     */
    private static function delete_legacy_index_if_matches(array $expected): bool
    {
        global $wpdb;
        if (
            self::available()
            && ! empty($wpdb->options)
            && method_exists($wpdb, 'delete')
            && function_exists('maybe_serialize')
        ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-delete; WordPress exposes no atomic option primitive for this.
            $deleted = $wpdb->delete(
                $wpdb->options,
                ['option_name' => self::LEGACY_INDEX_OPTION, 'option_value' => maybe_serialize($expected)],
                ['%s', '%s']
            );
            if (1 !== $deleted) {
                return false;
            }
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete(self::LEGACY_INDEX_OPTION, 'options');
                wp_cache_delete('notoptions', 'options');
                wp_cache_delete('alloptions', 'options');
            }
            return true;
        }
        if (! function_exists('delete_option') || get_option(self::LEGACY_INDEX_OPTION, null) !== $expected) {
            return false;
        }
        return delete_option(self::LEGACY_INDEX_OPTION);
    }

    /** @return array{cursor:int,checked:int,done:bool} */
    private static function migration_state(): array
    {
        $stored = get_option(self::MIGRATION_STATE_OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        if ((int) ($stored['version'] ?? 0) !== self::MIGRATION_VERSION) {
            return ['cursor' => 0, 'checked' => 0, 'done' => false];
        }
        return [
            'cursor' => max(0, (int) ($stored['cursor'] ?? 0)),
            'checked' => max(0, (int) ($stored['checked'] ?? 0)),
            'done' => ! empty($stored['done']),
        ];
    }

    /** @param array{cursor:int,checked:int,done:bool} $state */
    private static function save_migration_state(array $state): void
    {
        if (! function_exists('update_option')) {
            return;
        }
        update_option(
            self::MIGRATION_STATE_OPTION,
            [
                'version' => self::MIGRATION_VERSION,
                'cursor' => max(0, (int) ($state['cursor'] ?? 0)),
                'checked' => max(0, (int) ($state['checked'] ?? 0)),
                'done' => ! empty($state['done']),
            ],
            false
        );
    }

    /**
     * Remove up to $limit legacy per-post events and the retired watchdog.
     *
     * Returns the number of per-post events removed, so a very large legacy
     * cron array drains across worker runs instead of in one request.
     */
    public static function unschedule_legacy_events(int $limit = self::MIGRATION_BATCH): int
    {
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(self::LEGACY_WATCHDOG_HOOK);
        }
        if (! function_exists('_get_cron_array') || ! function_exists('wp_unschedule_event')) {
            return 0;
        }
        $cron = _get_cron_array();
        if (! is_array($cron)) {
            return 0;
        }
        $removed = 0;
        $limit = max(1, $limit);
        foreach ($cron as $timestamp => $hooks) {
            if ($removed >= $limit) {
                break;
            }
            if (! is_array($hooks) || ! isset($hooks[self::LEGACY_SIGN_HOOK]) || ! is_array($hooks[self::LEGACY_SIGN_HOOK])) {
                continue;
            }
            foreach ($hooks[self::LEGACY_SIGN_HOOK] as $event) {
                if ($removed >= $limit) {
                    break;
                }
                $args = (is_array($event) && isset($event['args']) && is_array($event['args'])) ? $event['args'] : [];
                wp_unschedule_event((int) $timestamp, self::LEGACY_SIGN_HOOK, $args);
                $removed++;
            }
        }
        return $removed;
    }

    /**
     * @param array<int,mixed> $args
     */
    private static function encode_args(array $args): string
    {
        $args = array_values($args);
        $encoded = function_exists('wp_json_encode')
            ? wp_json_encode($args)
            : json_encode($args); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- standalone test fallback; WordPress always provides wp_json_encode().
        return is_string($encoded) ? $encoded : '[]';
    }

    /**
     * Restore the exact worker argument list a row was queued with.
     *
     * @return array<int,mixed>
     */
    public static function decode_args($raw, int $post_id): array
    {
        $decoded = is_string($raw) && '' !== $raw ? json_decode($raw, true) : null;
        if (! is_array($decoded) || [] === $decoded) {
            return [$post_id];
        }
        $args = array_values($decoded);
        // JSON has no integer/boolean drift for these values, but a row written
        // by an older build may carry numeric strings.
        $args[0] = (int) $args[0];
        if (array_key_exists(1, $args)) {
            $args[1] = (bool) $args[1];
        }
        if (array_key_exists(2, $args)) {
            $args[2] = (int) $args[2];
        }
        return $args;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function normalize_row(array $row): array
    {
        $post_id = (int) ($row['post_id'] ?? 0);
        return [
            'post_id' => $post_id,
            'kind' => (string) ($row['kind'] ?? 'post'),
            'generation' => (string) ($row['generation'] ?? ''),
            'state' => (string) ($row['state'] ?? ''),
            'lane' => self::lane((string) ($row['lane'] ?? self::LANE_LIVE)),
            'attempts' => max(0, (int) ($row['attempts'] ?? 0)),
            'due_at' => self::from_sql(isset($row['due_at']) ? (string) $row['due_at'] : null),
            'lease_token' => (string) ($row['lease_token'] ?? ''),
            'lease_until' => self::from_sql(isset($row['lease_until']) ? (string) $row['lease_until'] : null),
            'last_error_code' => (string) ($row['last_error_code'] ?? ''),
            'retryable' => ! empty($row['retryable']),
            'expires_at' => self::from_sql(isset($row['expires_at']) ? (string) $row['expires_at'] : null),
            'args' => self::decode_args($row['args_json'] ?? '', $post_id),
            'updated_at' => self::from_sql(isset($row['updated_at']) ? (string) $row['updated_at'] : null),
        ];
    }
}

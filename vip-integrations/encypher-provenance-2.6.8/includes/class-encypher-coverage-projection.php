<?php
namespace EncypherProvenance;

if (! class_exists(SigningQueue::class, false)) {
    require_once __DIR__ . '/class-encypher-signing-queue.php';
}

/**
 * Coverage query facts: one small derived record per post, so the coverage
 * aggregate and the native Posts filter classify every post in SQL with the
 * same rules ContentStatus::details_for_post() applies in PHP.
 *
 * The record stores facts, never a verdict: digests of the stored status
 * (exact and trimmed) and of the assurance state, the pending and error
 * flags, the two times and the lease heartbeat. The SQL renderer compares
 * those digests with the current ContentStatus groups at read time, so a
 * changed group never leaves an old decision valid.
 *
 * Every record is bound to the exact bytes of the six source rows through
 * an SQL SHA2 digest that the reader recomputes. A missing, stale, malformed
 * or conflicting record reads as unknown, never as a state. Nothing here
 * rewrites or deletes source metadata, and nothing here runs inside a
 * primary transaction: writers only note the post in memory, and the
 * refresh runs after the request's own transactions have closed.
 *
 * Record grammar, at most 512 ASCII bytes:
 *   v1|context|source|status|trim_status|assurance|pending|error|signed|error_time|lease_kind|heartbeat
 *   v1u|context|source|reason
 */
final class CoverageProjection
{
    /** The derived post meta key. Never a source of any decision but coverage. */
    public const META_KEY = '_encypher_coverage_v1';

    /** The one focused repair hook. */
    public const REPAIR_HOOK = 'encypher_coverage_repair';

    /** Per-site random token that changes after each known source change. */
    public const GENERATION_OPTION = 'encypher_coverage_generation';

    /** Per-site repair receipt: run, cursor, rescan generation, completion. */
    public const RECEIPT_OPTION = 'encypher_coverage_receipt';

    /** OptionLock row that keeps repair ticks single-flight. */
    public const REPAIR_LOCK_OPTION = 'encypher_coverage_repair';

    /** Reasons a source-bound terminal record may carry. */
    public const TERMINAL_REASONS = ['source_size', 'source_depth', 'source_decode', 'source_shape', 'memory_budget'];

    private const SCHEMA = 'v1';
    private const SOURCE_PREFIX = 'encypher-coverage-source-v1';
    private const EMPTY_SHA = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
    private const DIRTY_LIMIT = 100;
    private const TICK_POSTS = 100;
    private const SCAN_ROWS = 600;
    private const TICK_SECONDS = 20;
    /**
     * Shutdown flush deadline. The flush runs inside the user's request, so
     * it starts no refresh after this long; the repair worker owns the rest.
     */
    private const FLUSH_SECONDS = 2;
    private const SOURCE_MAX_BYTES = 8388608;
    private const WORK_MAX_BYTES = 33554432;
    private const DECODE_DEPTH = 64;
    private const HEADROOM_FACTOR = 16;
    private const HEADROOM_BASE = 4194304;
    private const RECORD_MAX_BYTES = 512;
    private const REPAIR_ROWS = 8;
    private const LOCK_SECONDS = 120;
    private const RETRY_SECONDS = 60;
    private const SRC = 'encypher_cov_src';
    private const REC = 'encypher_cov_rec';

    /** @var array<string,array<int,true>> Dirty posts by "blog|postmeta table". */
    private static array $dirty = [];

    private static int $dirty_count = 0;

    /** @var array<string,true> Retained contexts that lost a dirty post to the bound. */
    private static array $overflow = [];

    /** @var array<string,true> Contexts whose coverage snapshot must be invalidated. */
    private static array $touched = [];

    /** @var array<string,array{depth:int,uncertain:bool,pending:?string}> */
    private static array $transactions = [];

    private static bool $registered = false;

    /** Whether the current repair tick changed any derived row. */
    private static bool $mutated = false;

    /** Most post IDs one scoped bundle binds. */
    private const SCOPE_MAX_IDS = 1000;

    /** Last local failure class, for progress() only. Never raw data. */
    private static string $failure = '';

    /**
     * Register the source hooks, the shutdown flush and the repair worker.
     * Called unconditionally by the plugin bootstrap.
     */
    public static function init(): void
    {
        if (self::$registered || ! function_exists('add_action')) {
            return;
        }
        self::$registered = true;
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            add_action($hook, [self::class, 'meta_changed'], 10, 3);
        }
        // Status, type and visibility changes alter which posts a snapshot
        // counts, even when no source key moves.
        foreach (['save_post', 'trashed_post', 'untrashed_post', 'before_delete_post', 'deleted_post'] as $hook) {
            add_action($hook, [self::class, 'post_changed'], 10, 0);
        }
        add_action('shutdown', [self::class, 'flush'], 100);
        add_action(self::REPAIR_HOOK, [self::class, 'run_repair']);
        add_action('admin_init', [self::class, 'schedule_upgrade']);
    }

    /**
     * Note that a post's source rows may have changed. Memory only: no
     * query, cache or schedule, so it is safe inside any transaction.
     */
    public static function mark_dirty(int $post_id): void
    {
        if ($post_id <= 0) {
            return;
        }
        $context = self::context_key();
        self::touch($context);
        if (isset(self::$dirty[$context][$post_id]) || isset(self::$overflow[$context])) {
            return;
        }
        if (self::$dirty_count >= self::DIRTY_LIMIT) {
            // A retained context asks for a successor sweep at flush. An
            // unretained one heals on its next fresh coverage read, which
            // sees the digest mismatch and asks for repair itself.
            if (isset(self::$dirty[$context])) {
                self::$overflow[$context] = true;
            }
            return;
        }
        self::$dirty[$context][$post_id] = true;
        self::$dirty_count++;
    }

    /**
     * Metadata hook callback for the six source keys.
     *
     * @param mixed $meta_ids
     * @param mixed $object_id
     * @param mixed $meta_key
     */
    public static function meta_changed($meta_ids, $object_id = 0, $meta_key = ''): void
    {
        if (! is_string($meta_key) || ! in_array($meta_key, ContentStatus::SOURCE_KEYS, true)) {
            return;
        }
        $post_id = is_numeric($object_id) ? (int) $object_id : 0;
        if ($post_id > 0) {
            self::mark_dirty($post_id);
            return;
        }
        // delete_metadata(..., delete_all) names no single post.
        $context = self::context_key();
        self::touch($context);
        if (isset(self::$dirty[$context])) {
            self::$overflow[$context] = true;
        }
    }

    /** Post lifecycle hook callback: invalidate this site's snapshot. */
    public static function post_changed(): void
    {
        self::touch(self::context_key());
    }

    /**
     * Record one plugin-owned transaction control statement. With a null
     * outcome the statement is about to run; with a boolean it has run.
     * Memory only. A failed or unconfirmed statement makes the context
     * uncertain until a successful ROLLBACK closes every owned scope.
     */
    public static function transaction_event(string $statement, ?bool $outcome = null): void
    {
        $context = self::context_key();
        $state = self::$transactions[$context] ?? ['depth' => 0, 'uncertain' => false, 'pending' => null];
        $statement = strtoupper(trim($statement));
        if (null === $outcome) {
            $state['pending'] = $statement;
            self::$transactions[$context] = $state;
            return;
        }
        $state['pending'] = null;
        if ('START TRANSACTION' === $statement) {
            if ($outcome) {
                $state['depth']++;
            } else {
                $state['uncertain'] = true;
            }
        } elseif ('COMMIT' === $statement || 'ROLLBACK' === $statement) {
            if ($state['depth'] < 1) {
                $state['uncertain'] = true;
            }
            $state['depth'] = max(0, $state['depth'] - 1);
            if (! $outcome) {
                $state['uncertain'] = true;
            } elseif ('ROLLBACK' === $statement && 0 === $state['depth']) {
                $state['uncertain'] = false;
            }
        } else {
            $state['uncertain'] = true;
        }
        self::$transactions[$context] = $state;
    }

    /**
     * This site's snapshot generation: the context digest and a random
     * token, read from the options row on the writer. Null when coverage
     * cannot be read safely now.
     */
    public static function generation(): ?string
    {
        if (! self::options_usable() || ! self::context_safe()) {
            return null;
        }
        $saved = self::begin_optional();
        try {
            self::pin_writer();
            $token = self::read_token();
            if (null === $token) {
                if (! self::rotate_generation()) {
                    return null;
                }
                $token = self::read_token();
            }

            return is_string($token) && '' !== $token ? self::context_sha() . ':' . $token : null;
        } finally {
            self::end_optional($saved);
        }
    }

    /**
     * The shared SQL bundle. `join` adds two independently reduced derived
     * tables, one row per post each; `state` is a display state or
     * 'unknown'; `unknown_reason` is NULL for a known post or one of
     * repairable, terminal, deferred; `next_transition` is NULL or the
     * first second a contributing active lease turns stale.
     *
     * $scope restricts both derived tables before they are grouped, so a
     * query pays only for the posts it can return. Keys: `post_ids` (list
     * of positive integers, at most 1000), `post_types` and `post_statuses`
     * (lists of strings). Every value is bound. Cardinality and digests stay
     * complete for each selected post. A post the outer query selects
     * outside the scope reads as terminal unknown, never as a state, so a
     * scope that is narrower than its query cannot undercount. An empty
     * list matches no post.
     *
     * @param array<string,list<int|string>> $scope
     * @return array{join:string,state:string,unknown_reason:string,next_transition:string}
     */
    public static function sql_context(string $post_alias, int $as_of, array $scope = []): array
    {
        global $wpdb;
        if (1 !== preg_match('/\A[A-Za-z0-9_]+\z/D', $post_alias)) {
            throw new \InvalidArgumentException('Coverage SQL needs a trusted post table alias.');
        }
        $scope = self::normalize_scope($scope);
        if (! self::usable()) {
            return ['join' => '', 'state' => "'unknown'", 'unknown_reason' => "'repairable'", 'next_transition' => 'NULL'];
        }
        $as_of = max(0, $as_of);
        $cut = $as_of - SigningStatus::STALE_AFTER_SECONDS;
        $s = self::SRC;
        $r = self::REC;
        $join = ' LEFT JOIN (' . self::source_derived_sql(null, $scope) . ") {$s} ON {$s}.post_id = {$post_alias}.ID"
            . ' LEFT JOIN (' . self::record_derived_sql($scope) . ") {$r} ON {$r}.post_id = {$post_alias}.ID";
        $guard = self::scope_guard($scope, $post_alias);
        $outside = '' === $guard ? '' : "WHEN NOT ({$guard}) THEN 'unknown' ";

        $absent = "({$s}.post_id IS NULL OR {$s}.c0 + {$s}.c1 + {$s}.c2 + {$s}.c3 + {$s}.c4 + {$s}.c5 = 0)";
        $multi = "GREATEST({$s}.c0, {$s}.c1, {$s}.c2, {$s}.c3, {$s}.c4, {$s}.c5) > 1";
        $unmatched = "({$r}.rkind IS NULL OR {$r}.rsrc <> CAST({$s}.source_sha AS BINARY))";

        $whens = [];
        foreach (ContentStatus::display_rules() as $rule) {
            foreach (self::rule_sql($rule, $cut) as $when) {
                $whens[] = $when;
            }
        }
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- $absent, $multi and $unmatched are fixed predicates over the class-constant aliases; $whens holds only rule_sql() clauses already passed through prepare(); the default state, cutoff, bound and offset are bound here.
        $state = $wpdb->prepare(
            "CASE {$outside}WHEN {$absent} THEN %s WHEN {$multi} THEN 'unknown' WHEN {$unmatched} THEN 'unknown'"
            . " WHEN {$r}.rkind <> 'v1' THEN 'unknown' " . implode(' ', $whens) . ' ELSE %s END',
            ContentStatus::DEFAULT_DISPLAY_STATE,
            ContentStatus::DEFAULT_DISPLAY_STATE
        );
        $outside_reason = '' === $guard ? '' : "WHEN NOT ({$guard}) THEN 'terminal' ";
        $reason = "CASE WHEN ({$state}) = 'unknown' THEN CASE {$outside_reason}WHEN {$multi} THEN 'terminal'"
            . " WHEN {$unmatched} THEN IF({$r}.n > " . self::REPAIR_ROWS . ", 'terminal', 'repairable')"
            . " WHEN {$r}.rkind = 'v1u' THEN IF({$r}.rreason = 'memory_budget', 'deferred', 'terminal')"
            . " ELSE 'terminal' END END";
        $outside_transition = '' === $guard ? '' : "WHEN NOT ({$guard}) THEN NULL ";
        $transition = $wpdb->prepare(
            "CASE {$outside_transition}WHEN {$absent} THEN NULL WHEN {$multi} THEN NULL WHEN {$unmatched} THEN NULL"
            . " WHEN {$r}.rkind = 'v1' AND {$r}.pend = 0 AND {$r}.lk = 'v' AND {$r}.hb >= %d AND {$r}.hb <= %d"
            . " THEN {$r}.hb + %d END",
            $cut,
            PHP_INT_MAX - SigningStatus::STALE_AFTER_SECONDS - 1,
            SigningStatus::STALE_AFTER_SECONDS + 1
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

        return ['join' => $join, 'state' => $state, 'unknown_reason' => $reason, 'next_transition' => $transition];
    }

    /**
     * Ask for one bounded repair sweep. A running sweep gains at most one
     * pending successor. $reconsider_deferred re-evaluates memory_budget
     * records once, even when their source is unchanged. True when the
     * request is recorded and a worker event is scheduled.
     */
    public static function request_repair(bool $reconsider_deferred = false): bool
    {
        if (! self::usable() || ! self::context_safe()) {
            return false;
        }
        $saved = self::begin_optional();
        try {
            self::pin_writer();
            if (! self::record_request($reconsider_deferred)) {
                self::$failure = 'receipt_write';
                return false;
            }
            if (! self::ensure_scheduled(time())) {
                self::$failure = 'schedule';
                return false;
            }
            return true;
        } finally {
            self::end_optional($saved);
        }
    }

    /**
     * This site's repair receipt as a small diagnostic. A finished walk is
     * not readiness: only the coverage query's own unknown count is.
     *
     * @return array<string,mixed>
     */
    public static function progress(): array
    {
        $progress = [
            'available' => false,
            'run' => null,
            'cursor' => 0,
            'rescan' => 0,
            'walk_complete' => false,
            'unresolved' => 0,
            'successor' => false,
            'reconsider' => false,
            'next_run' => null,
            'cron_disabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
            'failure' => self::$failure,
        ];
        if (! self::usable() || ! self::context_safe()) {
            return $progress;
        }
        $saved = self::begin_optional();
        try {
            self::pin_writer();
            if (function_exists('wp_next_scheduled')) {
                $next = wp_next_scheduled(self::REPAIR_HOOK);
                $progress['next_run'] = is_int($next) ? $next : null;
            }
            $receipt = self::read_receipt();
        } finally {
            self::end_optional($saved);
        }
        if (null === $receipt) {
            return $progress;
        }
        $progress['available'] = true;
        $data = $receipt['data'];
        if (null === $data || ! self::receipt_current($data)) {
            return $progress;
        }
        $progress['run'] = $data['run'];
        $progress['cursor'] = $data['cursor'];
        $progress['rescan'] = $data['rescan'];
        $progress['walk_complete'] = $data['complete'];
        $progress['unresolved'] = $data['unresolved'];
        $progress['successor'] = $data['successor'];
        $progress['reconsider'] = $data['reconsider'] || $data['successor_reconsider'];
        if ((! $data['complete'] || $data['successor']) && null === $progress['next_run'] && '' === $progress['failure']) {
            // Work is owed and no worker event exists: continuation could
            // not be scheduled. schedule_upgrade() and request_repair() retry.
            $progress['failure'] = 'schedule';
        }

        return $progress;
    }

    /**
     * Shutdown: refresh the retained dirty posts and invalidate each
     * touched site's snapshot, only where every plugin-owned transaction
     * is known to have closed. Overflow and failures ask for a sweep.
     */
    public static function flush(): void
    {
        if (! self::context_safe()) {
            return;
        }
        $dirty = self::$dirty;
        $overflow = self::$overflow;
        $touched = self::$touched;
        self::$dirty = [];
        self::$dirty_count = 0;
        self::$overflow = [];
        self::$touched = [];
        $contexts = array_keys($touched + $dirty + $overflow);
        if ([] === $contexts || ! self::usable() || ! self::refresh_usable()) {
            return;
        }
        $saved = self::begin_optional();
        try {
            self::pin_writer();
            // One raw-byte budget and one short request deadline for the
            // whole flush, however many sites it visits.
            $budget = self::WORK_MAX_BYTES;
            $deadline = microtime(true) + self::FLUSH_SECONDS;
            foreach ($contexts as $context) {
                $blog = (int) strstr($context, '|', true);
                self::in_blog($blog, static function () use ($context, $dirty, $overflow, &$budget, $deadline): void {
                    if (self::context_key() !== $context || ! self::context_safe()) {
                        return;
                    }
                    $sweep = isset($overflow[$context]);
                    $deferred = false;
                    foreach (array_keys($dirty[$context] ?? []) as $post_id) {
                        if (microtime(true) > $deadline) {
                            $sweep = true;
                            break;
                        }
                        $outcome = self::refresh_post((int) $post_id, false, $budget);
                        if ('budget' === $outcome || 'retry' === $outcome) {
                            $sweep = true;
                        } elseif ('deferred' === $outcome) {
                            $deferred = true;
                        }
                    }
                    // Invalidate even when a refresh failed: the snapshot
                    // must not outlive the committed change.
                    if (! self::rotate_generation()) {
                        self::$failure = 'generation';
                    }
                    if ($sweep || $deferred) {
                        self::request_repair($deferred);
                    }
                });
            }
        } finally {
            self::end_optional($saved);
        }
    }

    /** One bounded repair tick. Cron callback for REPAIR_HOOK. */
    public static function run_repair(): void
    {
        if (! self::usable() || ! self::refresh_usable() || ! self::context_safe()) {
            return;
        }
        if (! class_exists(OptionLock::class, false)) {
            require_once __DIR__ . '/class-encypher-option-lock.php';
        }
        $saved = self::begin_optional();
        $lock = null;
        try {
            self::pin_writer();
            $lock = OptionLock::acquire(self::REPAIR_LOCK_OPTION, self::LOCK_SECONDS);
            if (null !== $lock) {
                self::$mutated = false;
                self::tick();
                // A tick that changed derived rows invalidates cached
                // snapshots once; a read-only tick leaves them alone.
                if (self::$mutated && ! self::rotate_generation()) {
                    self::$failure = 'generation';
                }
            }
        } finally {
            if (null !== $lock) {
                OptionLock::release(self::REPAIR_LOCK_OPTION, $lock);
            }
            self::end_optional($saved);
        }
    }

    /**
     * admin_init: start a sweep when this site has no current receipt, and
     * resume a current, unfinished walk whose worker event is missing.
     */
    public static function schedule_upgrade(): void
    {
        if (! SigningQueue::background_context() || ! self::usable() || ! self::context_safe()) {
            return;
        }
        $saved = self::begin_optional();
        try {
            self::pin_writer();
            $receipt = self::read_receipt();
            if (null === $receipt) {
                return;
            }
            $data = $receipt['data'];
            if (null === $data || ! self::receipt_current($data)) {
                self::request_repair();
                return;
            }
            if (($data['complete'] && ! $data['successor'])
                || ! function_exists('wp_next_scheduled')
                || false !== wp_next_scheduled(self::REPAIR_HOOK)) {
                return;
            }
            // Same run, same cursor: only the missing event is replaced.
            self::continue_later(time());
        } finally {
            self::end_optional($saved);
        }
    }

    // -----------------------------------------------------------------
    // SQL fragments
    // -----------------------------------------------------------------

    /** SQL digest of one stored value; NULL has its own fixed token. */
    private static function row_hash_sql(string $column): string
    {
        return "IF({$column} IS NULL, 'null', SHA2({$column}, 256))";
    }

    /**
     * Source rows reduced to one row per post: the exact-key count of each
     * source and the composite source digest over their SQL digests. A
     * scope restricts the rows before grouping; every row of a selected
     * post still counts.
     *
     * @param array<string,list<int|string>> $scope
     */
    private static function source_derived_sql(?int $post_id, array $scope = []): string
    {
        global $wpdb;
        $counts = [];
        $digests = ['%s'];
        $args_counts = [];
        $args_digests = [self::SOURCE_PREFIX];
        foreach (ContentStatus::SOURCE_KEYS as $i => $key) {
            $counts[] = "SUM(CAST(s.meta_key AS BINARY) = CAST(%s AS BINARY)) AS c{$i}";
            $args_counts[] = $key;
            $digests[] = 'IF(SUM(CAST(s.meta_key AS BINARY) = CAST(%s AS BINARY)) = 0, %s, MAX(IF(CAST(s.meta_key AS BINARY) = CAST(%s AS BINARY), '
                . self::row_hash_sql('s.meta_value') . ', NULL)))';
            array_push($args_digests, $key, self::EMPTY_SHA, $key);
        }
        $in = implode(', ', array_fill(0, count(ContentStatus::SOURCE_KEYS), '%s'));
        [$scope_join, $scope_where] = self::scope_filter($scope, 's');
        $from = "{$wpdb->postmeta} s{$scope_join}";
        $where = "s.meta_key IN ({$in})"
            . (null === $post_id ? '' : ' AND s.post_id = %d')
            . $scope_where;
        if ('' !== $scope_join) {
            // Select only source identities before reading payloads. Grouping
            // by the unique meta_id prevents derived merging without losing
            // duplicate source rows. The inner planner can still choose a
            // metadata-key scan when eligible posts have sparse source data.
            $from = "(SELECT s.meta_id FROM {$from} WHERE {$where} GROUP BY s.meta_id) eligible_source"
                . " STRAIGHT_JOIN {$wpdb->postmeta} s ON s.meta_id = eligible_source.meta_id";
            $where = '1 = 1';
        }
        $sql = 'SELECT s.post_id, ' . implode(', ', $counts)
            . ", SHA2(CONCAT_WS('|', " . implode(', ', $digests) . '), 256) AS source_sha'
            . " FROM {$from} WHERE {$where} GROUP BY s.post_id";
        $args = array_merge($args_counts, $args_digests, ContentStatus::SOURCE_KEYS);
        if (null !== $post_id) {
            $args[] = $post_id;
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the fragment holds only the wpdb-owned table name and fixed SQL; every value is bound here.
        return (string) $wpdb->prepare($sql, ...$args);
    }

    /**
     * Projection rows reduced to one row per post, then parsed: the record
     * every row agrees on byte for byte, its kind when its grammar and
     * context are exact, and its typed fields. A scope restricts the rows
     * before grouping.
     *
     * @param array<string,list<int|string>> $scope
     */
    private static function record_derived_sql(array $scope = []): string
    {
        global $wpdb;
        $max = self::RECORD_MAX_BYTES;
        $field = static fn(int $k): string => "SUBSTRING_INDEX(SUBSTRING_INDEX(g.lo, '|', {$k}), '|', -1)";
        $fields = [];
        for ($k = 1; $k <= 12; $k++) {
            $fields[] = $field($k) . " AS f{$k}";
        }
        $hex = static fn(string $c): string => "(LENGTH({$c}) = 64 AND LOWER(HEX(UNHEX({$c}))) = {$c})";
        $int = static fn(string $c): string => "(LENGTH({$c}) BETWEEN 1 AND 20 AND CAST(CAST({$c} AS SIGNED) AS BINARY) = {$c})";
        $tok = static fn(string $c): string => "({$c} IN ('n', 'u') OR " . $int($c) . ')';
        $reasons = implode(', ', array_fill(0, count(self::TERMINAL_REASONS), '%s'));

        [$scope_join, $scope_where] = self::scope_filter($scope, 'r');
        $grouped = "SELECT r.post_id, COUNT(*) AS n, SUM(r.meta_value IS NULL OR LENGTH(r.meta_value) > {$max}) AS bad,"
            . " MIN(CAST(LEFT(r.meta_value, {$max}) AS BINARY)) AS lo, MAX(CAST(LEFT(r.meta_value, {$max}) AS BINARY)) AS hi"
            . " FROM {$wpdb->postmeta} r{$scope_join} WHERE r.meta_key = %s AND CAST(r.meta_key AS BINARY) = CAST(%s AS BINARY){$scope_where} GROUP BY r.post_id";
        $parsed = "SELECT g.post_id, g.n, (g.bad = 0 AND g.lo = g.hi) AS agree,"
            . " LENGTH(g.lo) - LENGTH(REPLACE(g.lo, '|', '')) AS pipes, " . implode(', ', $fields)
            . " FROM ({$grouped}) g";
        $kinds = 'SELECT p.post_id, p.n, p.f3, p.f4, p.f5, p.f6, p.f7, p.f8, p.f9, p.f10, p.f11, p.f12, CASE'
            . " WHEN p.agree = 1 AND p.pipes = 11 AND p.f1 = 'v1' AND p.f2 = %s"
            . ' AND ' . $hex('p.f3') . ' AND ' . $hex('p.f4') . ' AND ' . $hex('p.f5') . ' AND ' . $hex('p.f6')
            . " AND p.f7 IN ('0', '1') AND p.f8 IN ('0', '1') AND " . $tok('p.f9') . ' AND ' . $tok('p.f10')
            . " AND ((p.f11 IN ('n', 'i') AND p.f12 = 'n') OR (p.f11 = 'v' AND " . $int('p.f12') . "))"
            . " THEN 'v1'"
            . " WHEN p.agree = 1 AND p.pipes = 3 AND p.f1 = 'v1u' AND p.f2 = %s AND " . $hex('p.f3')
            . " AND p.f4 IN ({$reasons}) THEN 'v1u' END AS rkind"
            . " FROM ({$parsed}) p";
        $typed = 'SELECT k.post_id, k.n, k.rkind, k.f3 AS rsrc, k.f4 AS rreason, k.f4 AS st, k.f5 AS ts, k.f6 AS asr,'
            . " (k.f7 = '1') AS pend, (k.f8 = '1') AS err, k.f9 AS sgk, k.f10 AS erk, k.f11 AS lk,"
            . " CASE WHEN k.rkind = 'v1' AND k.f9 NOT IN ('n', 'u') THEN CAST(k.f9 AS SIGNED) END AS sg,"
            . " CASE WHEN k.rkind = 'v1' AND k.f10 NOT IN ('n', 'u') THEN CAST(k.f10 AS SIGNED) END AS er,"
            . " CASE WHEN k.rkind = 'v1' AND k.f11 = 'v' THEN CAST(k.f12 AS SIGNED) END AS hb"
            . " FROM ({$kinds}) k";
        $context = self::context_sha();

        // Placeholders appear in text order: the two context digests and the
        // reasons in the kind CASE, then the record key in the grouped scan.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $typed holds only the wpdb-owned table name, the integer RECORD_MAX_BYTES and fixed SQL; every value is bound here.
        return (string) $wpdb->prepare($typed, $context, $context, ...array_merge(self::TERMINAL_REASONS, [self::META_KEY, self::META_KEY]));
    }

    /**
     * Compile one ContentStatus display rule to WHEN clauses over the
     * record's typed facts.
     *
     * @param array{fact:string,state:string,in?:list<string>} $rule
     * @return list<string>
     */
    private static function rule_sql(array $rule, int $cut): array
    {
        global $wpdb;
        $r = self::REC;
        $then = $rule['state'];
        switch ($rule['fact']) {
            case 'active':
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed derived-table alias; the cutoff and state are bound.
                return [$wpdb->prepare("WHEN ({$r}.pend = 1 OR ({$r}.lk = 'v' AND {$r}.hb >= %d)) THEN %s", $cut, $then)];
            case 'stale':
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed derived-table alias; the cutoff and state are bound.
                return [$wpdb->prepare("WHEN ({$r}.lk = 'i' OR ({$r}.lk = 'v' AND {$r}.hb < %d)) THEN %s", $cut, $then)];
            case 'current_error':
                // A time whose reading depends on the day decides the
                // bucket only when both times exist and an error is present;
                // with either time missing the error can never be superseded.
                return [
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed derived-table alias; the state is bound.
                    $wpdb->prepare("WHEN {$r}.err = 1 AND ({$r}.sgk = 'n' OR {$r}.erk = 'n') THEN %s", $then),
                    "WHEN {$r}.err = 1 AND ({$r}.sgk = 'u' OR {$r}.erk = 'u') THEN 'unknown'",
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed derived-table alias; the state is bound.
                    $wpdb->prepare("WHEN {$r}.err = 1 AND NOT ({$r}.sg > {$r}.er) THEN %s", $then),
                ];
        }
        $columns = ['status' => 'st', 'trim_status' => 'ts', 'assurance' => 'asr'];
        $members = $rule['in'] ?? [];
        if (! isset($columns[$rule['fact']]) || [] === $members) {
            return [];
        }
        $digests = array_map(static fn(string $member): string => hash('sha256', $member), $members);
        $in = implode(', ', array_fill(0, count($digests), '%s'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the alias is a class constant, the column comes from the fixed $columns map and $in is a generated %s list; the digests and state are bound.
        return [$wpdb->prepare("WHEN {$r}.{$columns[$rule['fact']]} IN ({$in}) THEN %s", ...array_merge($digests, [$then]))];
    }

    // -----------------------------------------------------------------
    // Refresh
    // -----------------------------------------------------------------

    /**
     * Bring one post's record in line with its current source rows.
     *
     * @return string known | unresolved | deferred | retry | budget
     */
    private static function refresh_post(int $post_id, bool $reconsider, int &$budget): string
    {
        $identity = self::source_identity($post_id);
        $records = null === $identity ? null : self::record_rows($post_id);
        if (null === $identity || null === $records) {
            self::$failure = 'source_read';
            return 'retry';
        }
        if ([] === $identity) {
            $orphans = array_map(static fn(array $row): int => $row['meta_id'], $records);
            if ([] !== $records && ! self::delete_orphans($post_id, $orphans)) {
                self::$failure = 'record_write';
                return 'retry';
            }
            return 'known';
        }
        $hashes = [];
        $total = 0;
        $oversize = false;
        foreach (ContentStatus::SOURCE_KEYS as $key) {
            $rows = $identity[$key] ?? [];
            if (count($rows) > 1) {
                // Duplicate source rows are unknown directly in SQL; source
                // rows are never repaired here.
                return 'unresolved';
            }
            $hashes[] = [] === $rows ? self::EMPTY_SHA : $rows[0]['h'];
            $length = [] === $rows ? 0 : $rows[0]['len'];
            $total += $length;
            $oversize = $oversize || $length > self::SOURCE_MAX_BYTES;
        }
        $source = self::source_sha($hashes);
        $context = self::context_sha();
        $existing = self::agreed_record($records);
        if (null !== $existing && $existing['context'] === $context && $existing['source'] === $source) {
            if ('v1' === $existing['kind']) {
                return 'known';
            }
            if ('memory_budget' !== $existing['reason']) {
                return 'unresolved';
            }
            if (! $reconsider) {
                return 'deferred';
            }
        }
        if (count($records) > self::REPAIR_ROWS) {
            // More conflicting rows than one repair may touch stay unknown.
            return 'unresolved';
        }
        $record_ids = array_map(static fn(array $row): int => $row['meta_id'], $records);
        if ($oversize || $total > self::WORK_MAX_BYTES) {
            return self::write_terminal($post_id, $context, $source, 'source_size', $record_ids);
        }
        if ($total > $budget) {
            return 'budget';
        }
        if (! self::headroom($total)) {
            return self::write_terminal($post_id, $context, $source, 'memory_budget', $record_ids);
        }
        $budget -= $total;
        $raw = self::source_values($post_id, $identity);
        if (null === $raw) {
            self::$failure = 'source_moved';
            return 'retry';
        }
        $decoded = [];
        foreach (ContentStatus::SOURCE_KEYS as $key) {
            $reason = '';
            $decoded[$key] = array_key_exists($key, $raw) ? self::decode($raw[$key], $reason) : '';
            unset($raw[$key]);
            if ('' !== $reason) {
                return self::write_terminal($post_id, $context, $source, $reason, $record_ids);
            }
        }
        $facts = ContentStatus::facts($decoded);
        unset($decoded);
        if (empty($facts['supported'])) {
            return self::write_terminal($post_id, $context, $source, 'source_shape', $record_ids);
        }

        if (! self::write_record($post_id, self::record_for($context, $source, $facts), $source, $record_ids)) {
            self::$failure = 'record_write';
            return 'retry';
        }
        return 'known';
    }

    /**
     * Exact-key source rows: at most two per key, their lengths and SQL
     * digests, never the values.
     *
     * @return array<string,list<array{meta_id:int,len:int,h:string}>>|null
     */
    private static function source_identity(int $post_id): ?array
    {
        global $wpdb;
        $selects = [];
        $args = [];
        foreach (ContentStatus::SOURCE_KEYS as $i => $key) {
            $selects[] = '(SELECT %d AS k, m.meta_id, LENGTH(m.meta_value) AS len, ' . self::row_hash_sql('m.meta_value')
                . " AS h FROM {$wpdb->postmeta} m WHERE m.post_id = %d AND m.meta_key = %s"
                . ' AND CAST(m.meta_key AS BINARY) = CAST(%s AS BINARY) ORDER BY m.meta_id LIMIT 2)';
            array_push($args, $i, $post_id, $key, $key);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- bounded writer read of source identity for the derived coverage record; the table is wpdb-owned and every value is bound.
        $rows = $wpdb->get_results($wpdb->prepare(implode(' UNION ALL ', $selects), ...$args), ARRAY_A);
        if (! is_array($rows) || self::db_error()) {
            return null;
        }
        $identity = [];
        foreach ($rows as $row) {
            $key = ContentStatus::SOURCE_KEYS[(int) ($row['k'] ?? -1)] ?? null;
            if (null === $key) {
                return null;
            }
            $identity[$key][] = [
                'meta_id' => (int) $row['meta_id'],
                'len' => (int) ($row['len'] ?? 0),
                'h' => (string) $row['h'],
            ];
        }

        return $identity;
    }

    /**
     * The post's projection rows, at most one more than can be repaired.
     *
     * @return list<array{meta_id:int,len:int,value:?string}>|null
     */
    private static function record_rows(int $post_id): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded writer read of this plugin's derived coverage rows; values are bound.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT meta_id, LENGTH(meta_value) AS len, LEFT(meta_value, %d) AS v FROM {$wpdb->postmeta}"
            . ' WHERE post_id = %d AND meta_key = %s AND CAST(meta_key AS BINARY) = CAST(%s AS BINARY) ORDER BY meta_id LIMIT %d',
            self::RECORD_MAX_BYTES + 1,
            $post_id,
            self::META_KEY,
            self::META_KEY,
            self::REPAIR_ROWS + 1
        ), ARRAY_A);
        if (! is_array($rows) || self::db_error()) {
            return null;
        }

        return array_map(static fn(array $row): array => [
            'meta_id' => (int) $row['meta_id'],
            'len' => (int) ($row['len'] ?? 0),
            'value' => isset($row['v']) ? (string) $row['v'] : null,
        ], $rows);
    }

    /**
     * Raw source values for the rows already identified. Each row is
     * returned only while its length and SQL digest are still the ones
     * measured, and its bytes are capped at that length in SQL, so a value
     * that changed or grew since the identity read never reaches PHP.
     *
     * @param array<string,list<array{meta_id:int,len:int,h:string}>> $identity
     * @return array<string,?string>|null
     */
    private static function source_values(int $post_id, array $identity): ?array
    {
        global $wpdb;
        $expected = [];
        $selects = [];
        $args = [];
        foreach ($identity as $key => $rows) {
            $row = $rows[0];
            $expected[$row['meta_id']] = $key;
            $selects[] = '(SELECT meta_id, meta_value IS NULL AS is_null, LEFT(meta_value, %d) AS v'
                . " FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_id = %d"
                . ' AND IFNULL(LENGTH(meta_value), 0) = %d AND ' . self::row_hash_sql('meta_value') . ' = %s)';
            array_push($args, $row['len'], $post_id, $row['meta_id'], $row['len'], $row['h']);
        }
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- at most six fixed row selects over the wpdb-owned table; row_hash_sql() returns fixed SQL over a literal column; every id, length and digest is bound.
        $rows = $wpdb->get_results($wpdb->prepare(implode(' UNION ALL ', $selects), ...$args), ARRAY_A);
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if (! is_array($rows) || self::db_error() || count($rows) !== count($expected)) {
            return null;
        }
        $values = [];
        foreach ($rows as $row) {
            $id = (int) $row['meta_id'];
            if (! isset($expected[$id]) || array_key_exists($expected[$id], $values)) {
                return null;
            }
            $values[$expected[$id]] = ! empty($row['is_null']) ? null : (string) $row['v'];
        }

        return $values;
    }

    /**
     * Decode like maybe_unserialize(), with no classes and a depth limit.
     *
     * @return mixed
     */
    private static function decode(?string $raw, string &$reason)
    {
        if (null === $raw || ! is_serialized($raw)) {
            return $raw;
        }
        $trimmed = trim($raw);
        $failure = '';
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- scoped to one bounded decode and restored in finally; the first warning decides depth versus malformed.
        set_error_handler(static function (int $number, string $message) use (&$failure): bool {
            // A refused depth is followed by a generic offset warning; the
            // first warning names the cause.
            if ('' === $failure) {
                $failure = false !== stripos($message, 'depth') ? 'source_depth' : 'source_decode';
            }
            return true;
        });
        try {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- stored post meta decoded with classes disabled and a depth limit, never invoking object code.
            $value = unserialize($trimmed, ['allowed_classes' => false, 'max_depth' => self::DECODE_DEPTH]);
        } catch (\Throwable $error) {
            $failure = 'source_decode';
            $value = false;
        } finally {
            restore_error_handler();
        }
        if ('' === $failure && false === $value && 'b:0;' !== $trimmed) {
            $failure = 'source_decode';
        }
        if ('' !== $failure) {
            $reason = $failure;
            return null;
        }

        return $value;
    }

    /** Remaining configured memory covers this decode conservatively. */
    private static function headroom(int $bytes): bool
    {
        $limit = wp_convert_hr_to_bytes((string) ini_get('memory_limit'));
        if ($limit <= 0) {
            return true;
        }

        return $limit - memory_get_usage(true) >= self::HEADROOM_FACTOR * $bytes + self::HEADROOM_BASE;
    }

    /** @return string unresolved | deferred | retry */
    private static function write_terminal(int $post_id, string $context, string $source, string $reason, array $record_ids): string
    {
        if (! self::write_record($post_id, implode('|', ['v1u', $context, $source, $reason]), $source, $record_ids)) {
            self::$failure = 'record_write';
            return 'retry';
        }

        return 'memory_budget' === $reason ? 'deferred' : 'unresolved';
    }

    /** @param array<string,mixed> $facts */
    private static function record_for(string $context, string $source, array $facts): string
    {
        $lease = ContentStatus::lease_fact($facts['lease']);
        $status = (string) $facts['status'];

        return implode('|', [
            'v1',
            $context,
            $source,
            hash('sha256', $status),
            hash('sha256', trim($status)),
            hash('sha256', (string) $facts['assurance_state']),
            $facts['pending'] ? '1' : '0',
            $facts['error_present'] ? '1' : '0',
            (string) $facts['signed_token'],
            (string) $facts['error_token'],
            $lease['kind'],
            null === $lease['heartbeat'] ? 'n' : (string) $lease['heartbeat'],
        ]);
    }

    /**
     * Write the record to every existing projection row (at most eight), or
     * insert one, in a statement fenced on the source identity still being
     * the one read. Then verify by reading back, whatever the row count.
     *
     * @param list<int> $record_ids
     */
    private static function write_record(int $post_id, string $record, string $source, array $record_ids): bool
    {
        global $wpdb;
        $s = 'src';
        $fence = "GREATEST({$s}.c0, {$s}.c1, {$s}.c2, {$s}.c3, {$s}.c4, {$s}.c5) <= 1"
            . " AND {$s}.c0 + {$s}.c1 + {$s}.c2 + {$s}.c3 + {$s}.c4 + {$s}.c5 > 0"
            . " AND CAST({$s}.source_sha AS BINARY) = CAST(%s AS BINARY)";
        $derived = self::source_derived_sql($post_id);
        if ([] === $record_ids) {
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- conditional insert of the derived record fenced on the current source digest: $s is a literal alias, $derived is the output of prepare() and $fence is fixed SQL with one %s; every value is bound.
            $result = $wpdb->query($wpdb->prepare(
                "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value)"
                . " SELECT {$s}.post_id, %s, %s FROM ({$derived}) {$s}"
                . " LEFT JOIN (SELECT x.post_id FROM {$wpdb->postmeta} x WHERE x.post_id = %d AND x.meta_key = %s"
                . " AND CAST(x.meta_key AS BINARY) = CAST(%s AS BINARY) GROUP BY x.post_id) existing ON existing.post_id = {$s}.post_id"
                . " WHERE existing.post_id IS NULL AND {$fence}",
                self::META_KEY,
                $record,
                $post_id,
                self::META_KEY,
                self::META_KEY,
                $source
            ));
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        } else {
            $ids = implode(',', array_map('intval', $record_ids));
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- conditional update of at most eight derived rows fenced on the current source digest: $s is a literal alias, $derived is the output of prepare(), $ids holds intval() row ids and $fence is fixed SQL with one %s; every value is bound.
            $result = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->postmeta} r INNER JOIN ({$derived}) {$s} ON {$s}.post_id = r.post_id"
                . " SET r.meta_value = %s WHERE r.post_id = %d AND r.meta_key = %s AND r.meta_id IN ({$ids}) AND {$fence}",
                $record,
                $post_id,
                self::META_KEY,
                $source
            ));
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
        $failed = false === $result || self::db_error();
        if (is_numeric($result) && (int) $result > 0) {
            self::$mutated = true;
        }
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'post_meta');
        }
        if ($failed) {
            return false;
        }

        // Zero rows may mean unchanged, a lost fence or a racing writer.
        $records = self::record_rows($post_id);
        $identity = self::source_identity($post_id);
        if (null === $records || null === $identity || [] === $records || count($records) > self::REPAIR_ROWS) {
            return false;
        }
        foreach ($records as $row) {
            if ($row['value'] !== $record || $row['len'] !== strlen($record)) {
                return false;
            }
        }
        $hashes = [];
        foreach (ContentStatus::SOURCE_KEYS as $key) {
            $rows = $identity[$key] ?? [];
            if (count($rows) > 1) {
                return false;
            }
            $hashes[] = [] === $rows ? self::EMPTY_SHA : $rows[0]['h'];
        }

        return hash_equals($source, self::source_sha($hashes));
    }

    /**
     * Delete at most the selected orphan records, only while every source
     * row is still absent. More orphans than one repair touches stay inert
     * for a later pass: with every source absent they never classify.
     *
     * @param list<int> $record_ids
     */
    private static function delete_orphans(int $post_id, array $record_ids): bool
    {
        global $wpdb;
        $s = 'src';
        $derived = self::source_derived_sql($post_id);
        $ids = implode(',', array_map('intval', array_slice($record_ids, 0, self::REPAIR_ROWS)));
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- deletes only this plugin's derived rows fenced on source absence: $s is a literal alias, $derived is the output of prepare() and $ids holds at most eight intval() row ids; every value is bound.
        $result = $wpdb->query($wpdb->prepare(
            "DELETE r FROM {$wpdb->postmeta} r LEFT JOIN ({$derived}) {$s} ON {$s}.post_id = r.post_id"
            . " WHERE r.post_id = %d AND r.meta_key = %s AND CAST(r.meta_key AS BINARY) = CAST(%s AS BINARY) AND r.meta_id IN ({$ids})"
            . " AND ({$s}.post_id IS NULL OR {$s}.c0 + {$s}.c1 + {$s}.c2 + {$s}.c3 + {$s}.c4 + {$s}.c5 = 0)",
            $post_id,
            self::META_KEY,
            self::META_KEY
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $failed = false === $result || self::db_error();
        if (is_numeric($result) && (int) $result > 0) {
            self::$mutated = true;
        }
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'post_meta');
        }

        return ! $failed;
    }

    /**
     * The one record every row holds, parsed, or null.
     *
     * @param list<array{meta_id:int,len:int,value:?string}> $records
     * @return array<string,string>|null
     */
    private static function agreed_record(array $records): ?array
    {
        if ([] === $records) {
            return null;
        }
        $value = $records[0]['value'];
        foreach ($records as $row) {
            if (null === $row['value'] || $row['value'] !== $value || $row['len'] > self::RECORD_MAX_BYTES) {
                return null;
            }
        }

        return self::parse_record((string) $value);
    }

    /**
     * Parse a record at least as strictly as the SQL renderer does.
     *
     * @return array<string,string>|null
     */
    private static function parse_record(string $value): ?array
    {
        if (strlen($value) > self::RECORD_MAX_BYTES) {
            return null;
        }
        $hex = static fn(string $v): bool => 1 === preg_match('/\A[0-9a-f]{64}\z/D', $v);
        $int = static fn(string $v): bool => 1 === preg_match('/\A(?:0|-?[1-9][0-9]{0,18})\z/D', $v)
            && (string) (int) $v === $v;
        $f = explode('|', $value);
        if (4 === count($f) && 'v1u' === $f[0] && $hex($f[1]) && $hex($f[2]) && in_array($f[3], self::TERMINAL_REASONS, true)) {
            return ['kind' => 'v1u', 'context' => $f[1], 'source' => $f[2], 'reason' => $f[3]];
        }
        if (
            12 === count($f) && 'v1' === $f[0]
            && $hex($f[1]) && $hex($f[2]) && $hex($f[3]) && $hex($f[4]) && $hex($f[5])
            && in_array($f[6], ['0', '1'], true) && in_array($f[7], ['0', '1'], true)
            && (in_array($f[8], ['n', 'u'], true) || $int($f[8]))
            && (in_array($f[9], ['n', 'u'], true) || $int($f[9]))
            && ((in_array($f[10], ['n', 'i'], true) && 'n' === $f[11]) || ('v' === $f[10] && $int($f[11])))
        ) {
            return ['kind' => 'v1', 'context' => $f[1], 'source' => $f[2], 'reason' => ''];
        }

        return null;
    }

    /** @param list<string> $hashes Six SQL digests in SOURCE_KEYS order. */
    private static function source_sha(array $hashes): string
    {
        return hash('sha256', implode('|', array_merge([self::SOURCE_PREFIX], $hashes)));
    }

    /**
     * Schema, normalization version, the timezone strtotime() reads, the
     * integer width, and the site and post meta table the record lives in,
     * so a record or receipt copied to another site never matches there.
     */
    private static function context_sha(): string
    {
        return hash('sha256', 'encypher-coverage-context|' . self::SCHEMA . '|' . date_default_timezone_get()
            . '|' . PHP_INT_SIZE . '|' . self::context_key());
    }

    // -----------------------------------------------------------------
    // Repair receipt and worker
    // -----------------------------------------------------------------

    private static function tick(): void
    {
        global $wpdb;
        $receipt = self::read_receipt();
        if (null === $receipt) {
            self::continue_later(time() + self::RETRY_SECONDS);
            return;
        }
        $run = $receipt['data'];
        $raw = $receipt['raw'];
        if (null === $run || ! self::receipt_current($run) || $run['complete']) {
            if (null !== $run && self::receipt_current($run) && ! $run['successor']) {
                return;
            }
            $current = null !== $run && self::receipt_current($run);
            $next = self::fresh_run(
                $current && $run['successor_reconsider'],
                $current ? $run['rescan'] + 1 : 0,
                null === $run ? 0 : $run['seq']
            );
            $raw = self::cas_receipt($raw, $next);
            if (null === $raw) {
                self::continue_later(time());
                return;
            }
            $run = $next;
        }

        $keys = array_merge(ContentStatus::SOURCE_KEYS, [self::META_KEY]);
        $in = implode(', ', array_fill(0, count($keys), '%s'));
        $cursor = $run['cursor'];
        $unresolved = $run['unresolved'];
        $budget = self::WORK_MAX_BYTES;
        $deadline = microtime(true) + self::TICK_SECONDS;
        $visited = [];
        $scanned = 0;
        $complete = false;
        $failed = false;
        $stopped = false;
        while (! $stopped && $scanned < self::SCAN_ROWS) {
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- bounded id/key page for the repair cursor; $in is a generated %s list for the fixed source and record keys, which are bound with the cursor and limit.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT meta_id, post_id FROM {$wpdb->postmeta} WHERE meta_id > %d AND meta_key IN ({$in}) ORDER BY meta_id LIMIT %d",
                $cursor,
                ...array_merge($keys, [self::SCAN_ROWS - $scanned])
            ), ARRAY_A);
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            // An empty page completes the walk only when the read succeeded.
            if (! is_array($rows) || self::db_error()) {
                $failed = true;
                self::$failure = 'page_read';
                break;
            }
            if ([] === $rows) {
                $complete = true;
                break;
            }
            foreach ($rows as $row) {
                $post_id = (int) $row['post_id'];
                if (! isset($visited[$post_id])) {
                    if (count($visited) >= self::TICK_POSTS || microtime(true) > $deadline) {
                        $stopped = true;
                        break;
                    }
                    $outcome = self::refresh_post($post_id, $run['reconsider'], $budget);
                    if ('budget' === $outcome) {
                        $stopped = true;
                        break;
                    }
                    // Visited but unresolved rows never block later rows.
                    if ('known' !== $outcome) {
                        $unresolved++;
                    }
                    $visited[$post_id] = true;
                }
                $cursor = max($cursor, (int) $row['meta_id']);
                $scanned++;
            }
        }

        for ($attempt = 0; $attempt < 3 && null !== $raw; $attempt++) {
            $next = $run;
            $next['cursor'] = max($run['cursor'], $cursor);
            $next['unresolved'] = max($run['unresolved'], $unresolved);
            if ($complete) {
                $next = $run['successor']
                    ? self::fresh_run($run['successor_reconsider'], $run['rescan'] + 1, $run['seq'])
                    : array_merge($next, ['complete' => true, 'reconsider' => false]);
            }
            $next['seq'] = $run['seq'] + 1;
            $next['updated_at'] = time();
            if (null !== self::cas_receipt($raw, $next)) {
                if (! $next['complete']) {
                    self::continue_later($failed ? time() + self::RETRY_SECONDS : time());
                }
                return;
            }
            // A request or another worker moved the receipt. Merge into the
            // same run; a newer run owns everything after this point.
            $latest = self::read_receipt();
            if (null === $latest || null === $latest['data'] || ! self::receipt_current($latest['data'])
                || $latest['data']['run'] !== $run['run'] || $latest['data']['complete']) {
                return;
            }
            $raw = $latest['raw'];
            $run = $latest['data'];
        }
        self::continue_later(time() + self::RETRY_SECONDS);
    }

    private static function record_request(bool $reconsider): bool
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $receipt = self::read_receipt();
            if (null === $receipt) {
                return false;
            }
            $run = $receipt['data'];
            $current = null !== $run && self::receipt_current($run);
            if ($current && ! $run['complete']) {
                if ($run['successor'] && ($run['successor_reconsider'] || ! $reconsider)) {
                    return true;
                }
                $next = $run;
                $next['successor'] = true;
                $next['successor_reconsider'] = $run['successor_reconsider'] || $reconsider;
                $next['rescan'] = $run['rescan'] + 1;
            } else {
                $next = self::fresh_run($reconsider, $current ? $run['rescan'] + 1 : 0, null === $run ? 0 : $run['seq']);
            }
            $next['seq'] = (null === $run ? 0 : $run['seq']) + 1;
            $next['updated_at'] = time();
            if (null !== self::cas_receipt($receipt['raw'], $next)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string,mixed> */
    private static function fresh_run(bool $reconsider, int $rescan, int $seq): array
    {
        return [
            'schema' => self::SCHEMA,
            'context' => self::context_sha(),
            'run' => bin2hex(random_bytes(8)),
            'cursor' => 0,
            'rescan' => $rescan,
            'complete' => false,
            'unresolved' => 0,
            'reconsider' => $reconsider,
            'successor' => false,
            'successor_reconsider' => false,
            'seq' => $seq + 1,
            'updated_at' => time(),
        ];
    }

    /** @param array<string,mixed> $run */
    private static function receipt_current(array $run): bool
    {
        return self::SCHEMA === $run['schema'] && self::context_sha() === $run['context'];
    }

    /**
     * The receipt row read past the cache. Null on a database error; data
     * null when the row is absent or unreadable.
     *
     * @return array{raw:?string,data:?array<string,mixed>}|null
     */
    private static function read_receipt(): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the receipt is compare-and-swapped on its exact bytes, so it is read from the row, never from a cache.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::RECEIPT_OPTION
        ), ARRAY_A);
        if (self::db_error()) {
            return null;
        }
        if (! is_array($row) || ! array_key_exists('option_value', $row)) {
            return ['raw' => null, 'data' => null];
        }
        $raw = (string) $row['option_value'];
        $data = json_decode($raw, true);
        if (
            ! is_array($data)
            || ! is_string($data['schema'] ?? null) || ! is_string($data['context'] ?? null) || ! is_string($data['run'] ?? null)
            || ! is_int($data['cursor'] ?? null) || ! is_int($data['rescan'] ?? null) || ! is_int($data['unresolved'] ?? null)
            || ! is_int($data['seq'] ?? null) || ! is_bool($data['complete'] ?? null) || ! is_bool($data['reconsider'] ?? null)
            || ! is_bool($data['successor'] ?? null) || ! is_bool($data['successor_reconsider'] ?? null)
        ) {
            $data = null;
        }

        return ['raw' => $raw, 'data' => $data];
    }

    /**
     * Replace the receipt only while it still holds the bytes read.
     *
     * @param array<string,mixed> $next
     * @return string|null The stored bytes, or null when the swap lost.
     */
    private static function cas_receipt(?string $expected, array $next): ?string
    {
        global $wpdb;
        $value = function_exists('wp_json_encode') ? wp_json_encode($next) : json_encode($next); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- standalone fallback; WordPress always provides wp_json_encode().
        if (! is_string($value)) {
            return null;
        }
        if (null === $expected) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- insert-if-absent of the receipt row; the option cache is flushed below.
            $result = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                self::RECEIPT_OPTION,
                $value
            ));
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-swap on the exact receipt bytes; the option cache is flushed below.
            $result = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)",
                $value,
                self::RECEIPT_OPTION,
                $expected
            ));
        }
        $ok = is_numeric($result) && 1 === (int) $result && ! self::db_error();
        self::forget_option(self::RECEIPT_OPTION);

        return $ok ? $value : null;
    }

    private static function ensure_scheduled(int $at): bool
    {
        if (! function_exists('wp_next_scheduled') || ! function_exists('wp_schedule_single_event')) {
            return false;
        }
        if (false !== wp_next_scheduled(self::REPAIR_HOOK)) {
            return true;
        }

        return true === wp_schedule_single_event($at, self::REPAIR_HOOK, [], true);
    }

    // -----------------------------------------------------------------
    // Generation token
    // -----------------------------------------------------------------

    /** @return string|false|null Token, false on error, null when absent or unreadable. */
    private static function read_token()
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the snapshot token must come from the row on the writer, never a request-local cache.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::GENERATION_OPTION
        ), ARRAY_A);
        if (self::db_error()) {
            return false;
        }
        $token = is_array($row) ? (string) ($row['option_value'] ?? '') : '';

        return 1 === preg_match('/\A[0-9a-f]{64}\z/D', $token) ? $token : null;
    }

    private static function rotate_generation(): bool
    {
        global $wpdb;
        $token = bin2hex(random_bytes(32));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- replaces the snapshot token on the writer; the option cache is flushed below.
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s",
            $token,
            self::GENERATION_OPTION
        ));
        $ok = is_numeric($updated) && (int) $updated > 0 && ! self::db_error();
        if (! $ok && false !== $updated && ! self::db_error()) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- first token for this site; the option cache is flushed below.
            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                self::GENERATION_OPTION,
                $token
            ));
            // Zero rows: a concurrent writer created the token, which
            // invalidates every older snapshot just the same.
            $ok = is_numeric($inserted) && ! self::db_error();
        }
        self::forget_option(self::GENERATION_OPTION);

        return $ok;
    }

    /** Drop cached copies of an option row written behind the options API. */
    private static function forget_option(string $option): void
    {
        if (! function_exists('wp_cache_delete')) {
            return;
        }
        wp_cache_delete($option, 'options');
        if (function_exists('wp_cache_get') && function_exists('wp_cache_set')) {
            $notoptions = wp_cache_get('notoptions', 'options');
            if (is_array($notoptions) && isset($notoptions[$option])) {
                unset($notoptions[$option]);
                wp_cache_set('notoptions', $notoptions, 'options');
            }
        }
    }

    // -----------------------------------------------------------------
    // Context and safety
    // -----------------------------------------------------------------

    private static function context_key(): string
    {
        global $wpdb;
        $blog = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 0;
        $table = is_object($wpdb) && isset($wpdb->postmeta) && is_string($wpdb->postmeta) ? $wpdb->postmeta : '';

        return $blog . '|' . $table;
    }

    private static function touch(string $context): void
    {
        if (! isset(self::$touched[$context]) && count(self::$touched) < self::DIRTY_LIMIT) {
            self::$touched[$context] = true;
        }
    }

    /**
     * No plugin-owned transaction is open, pending or uncertain anywhere in
     * this request. Sites of a network share one connection, so one site's
     * open transaction makes optional SQL unsafe for every site.
     */
    private static function context_safe(): bool
    {
        foreach (self::$transactions as $state) {
            if (0 !== $state['depth'] || $state['uncertain'] || null !== $state['pending']) {
                return false;
            }
        }

        return true;
    }

    /** Route this request's reads to the writer, where the database class can. */
    private static function pin_writer(): void
    {
        global $wpdb;
        if (is_callable([$wpdb, 'send_reads_to_masters'])) {
            $wpdb->send_reads_to_masters();
        }
    }

    /** Schedule the next tick, surfacing a refusal as the schedule failure. */
    private static function continue_later(int $at): bool
    {
        if (self::ensure_scheduled($at)) {
            return true;
        }
        self::$failure = 'schedule';

        return false;
    }

    /**
     * Validate a bundle scope: known keys, lists, positive integer IDs and
     * string types and statuses only.
     *
     * @param array<mixed> $scope
     * @return array<string,list<int|string>>
     */
    private static function normalize_scope(array $scope): array
    {
        $normal = [];
        foreach ($scope as $key => $values) {
            if (! in_array($key, ['post_ids', 'post_types', 'post_statuses'], true) || ! is_array($values) || array_values($values) !== $values) {
                throw new \InvalidArgumentException('Coverage scope accepts only post_ids, post_types and post_statuses lists.');
            }
            foreach ($values as $value) {
                $ok = 'post_ids' === $key ? is_int($value) && $value > 0 : is_string($value);
                if (! $ok) {
                    throw new \InvalidArgumentException('Coverage scope values must be positive post IDs or strings.');
                }
            }
            if ('post_ids' === $key && count($values) > self::SCOPE_MAX_IDS) {
                throw new \InvalidArgumentException('Coverage scope binds at most 1000 post IDs.');
            }
            $normal[$key] = array_values(array_unique($values));
        }

        return $normal;
    }

    /**
     * The scope as SQL over one post-ID column and one posts-table alias.
     * An empty list matches nothing.
     *
     * @param array<string,list<int|string>> $scope
     * @return list<string> Prepared predicates.
     */
    private static function scope_predicates(array $scope, string $id_column, string $posts_alias): array
    {
        global $wpdb;
        $columns = ['post_ids' => [$id_column, '%d'], 'post_types' => [$posts_alias . '.post_type', '%s'], 'post_statuses' => [$posts_alias . '.post_status', '%s']];
        $predicates = [];
        foreach ($scope as $key => $values) {
            if ([] === $values) {
                $predicates[] = '1 = 0';
                continue;
            }
            [$column, $placeholder] = $columns[$key];
            $in = implode(', ', array_fill(0, count($values), $placeholder));
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- $column is one of three fixed column references over a literal or validated alias; every value is bound.
            $predicates[] = (string) $wpdb->prepare("{$column} IN ({$in})", ...$values);
        }

        return $predicates;
    }

    /**
     * Early restriction for one derived table over a postmeta alias: an
     * eligibility join when types or statuses are scoped, then predicates.
     *
     * @param array<string,list<int|string>> $scope
     * @return array{0:string,1:string} Join and AND-prefixed predicates.
     */
    private static function scope_filter(array $scope, string $meta_alias): array
    {
        global $wpdb;
        if ([] === $scope) {
            return ['', ''];
        }
        $posts = 'cov_scope';
        $join = isset($scope['post_types']) || isset($scope['post_statuses'])
            ? " INNER JOIN {$wpdb->posts} {$posts} ON {$posts}.ID = {$meta_alias}.post_id"
            : '';

        return [$join, ' AND ' . implode(' AND ', self::scope_predicates($scope, $meta_alias . '.post_id', $posts))];
    }

    /**
     * The scope over the caller's post alias, or '' when unscoped.
     *
     * @param array<string,list<int|string>> $scope
     */
    private static function scope_guard(array $scope, string $post_alias): string
    {
        return [] === $scope ? '' : implode(' AND ', self::scope_predicates($scope, $post_alias . '.ID', $post_alias));
    }

    private static function options_usable(): bool
    {
        global $wpdb;

        return isset($wpdb) && is_object($wpdb)
            && isset($wpdb->options) && is_string($wpdb->options)
            && 1 === preg_match('/\A[A-Za-z0-9_]+\z/D', $wpdb->options)
            && is_callable([$wpdb, 'prepare'])
            && is_callable([$wpdb, 'get_row'])
            && is_callable([$wpdb, 'query']);
    }

    private static function usable(): bool
    {
        global $wpdb;

        return self::options_usable()
            && isset($wpdb->postmeta) && is_string($wpdb->postmeta)
            && 1 === preg_match('/\A[A-Za-z0-9_]+\z/D', $wpdb->postmeta)
            && is_callable([$wpdb, 'get_results']);
    }

    /** The WordPress functions a refresh decodes and sizes with. */
    private static function refresh_usable(): bool
    {
        return function_exists('is_serialized') && function_exists('wp_convert_hr_to_bytes');
    }

    private static function db_error(): bool
    {
        global $wpdb;

        return is_object($wpdb) && isset($wpdb->last_error) && '' !== (string) $wpdb->last_error;
    }

    /**
     * Keep optional coverage SQL from printing errors or leaving its own
     * last_error behind for the request's code.
     *
     * @return array{0:mixed,1:mixed}
     */
    private static function begin_optional(): array
    {
        global $wpdb;
        $last_error = is_object($wpdb) && isset($wpdb->last_error) ? $wpdb->last_error : null;
        $suppress = is_object($wpdb) && is_callable([$wpdb, 'suppress_errors']) ? $wpdb->suppress_errors(true) : null;

        return [$last_error, $suppress];
    }

    /** @param array{0:mixed,1:mixed} $saved */
    private static function end_optional(array $saved): void
    {
        global $wpdb;
        if (null !== $saved[1] && is_callable([$wpdb, 'suppress_errors'])) {
            $wpdb->suppress_errors((bool) $saved[1]);
        }
        if (null !== $saved[0] && is_object($wpdb)) {
            $wpdb->last_error = $saved[0];
        }
    }

    /** Run data-only work inside one site of a network, and come back. */
    private static function in_blog(int $blog, callable $work): void
    {
        $switch = $blog > 0
            && function_exists('is_multisite') && is_multisite()
            && function_exists('get_current_blog_id') && get_current_blog_id() !== $blog
            && function_exists('switch_to_blog');
        if ($switch) {
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- data-only projection refresh and repair on that site's postmeta/options, no theme or plugin rendering; finally restores context.
            switch_to_blog($blog);
        }
        try {
            $work();
        } finally {
            if ($switch) {
                restore_current_blog();
            }
        }
    }
}

<?php
namespace EncypherProvenance;

if (! class_exists(SigningQueue::class, false)) {
    require_once __DIR__ . '/class-encypher-signing-queue.php';
}
if (! class_exists(CoverageProjection::class, false)) {
    require_once __DIR__ . '/class-encypher-coverage-projection.php';
}

/**
 * Tokenized worker leases and durable signing-job lifecycle.
 *
 * Leases carry `started_at`, `heartbeat_at`, and `owner`. Legacy timestamp
 * values remain readable so queued work self-heals after upgrade. Durable job
 * states are monotonic: duplicate queue or worker events cannot reset an
 * active attempt or reopen signed and terminal work.
 *
 * Value helpers remain dependency-free for standalone tests. Post meta is the
 * readable projection of a job; the signing jobs table is the one store that
 * decides what runs next.
 */
class SigningStatus
{
    /** Bounded signing POST, including provider work, signing and delivery. */
    public const REQUEST_TIMEOUT_SECONDS = 600;
    /** The claim must outlive a blocking signing request and commit cleanup. */
    public const STALE_AFTER_SECONDS = self::REQUEST_TIMEOUT_SECONDS + 60;
    public const JOB_META = '_encypher_signing_job';
    /**
     * How long a queued signing job keeps trying before it expires.
     *
     * Settings promises that an article published while Encypher is
     * unreachable is signed as soon as Encypher is available. A retryable
     * outage therefore ends the job only when this window closes, never at a
     * fixed attempt count.
     */
    public const MAX_JOB_AGE_SECONDS = 172800;
    public const RETRY_BACKOFF_BASE_SECONDS = 15;
    /**
     * Lease owners that only reserve a post for the queue.
     *
     * Enqueueing takes a lease so the editor sees the article as busy from
     * the moment it is queued. That reservation is not a running attempt, so
     * the worker may take it over; a worker's own lease is not.
     */
    public const QUEUE_LEASE_OWNERS = ['post-queue', 'media-queue', 'post-media-queue'];
    public const MAX_RETRY_BACKOFF_SECONDS = 1800;
    /**
     * Consecutive actor hand-backs that are due again at once. Each one after
     * these waits retry_backoff_seconds() for the bounces beyond them.
     */
    public const ACTOR_HANDBACKS_BEFORE_BACKOFF = 2;
    /**
     * Pause length when a quota refusal names a reset that has already
     * passed, so the figures behind it were stale.
     *
     * The first few rechecks are quick, because the allowance is probably
     * already back. A server that keeps naming a past reset is misreporting,
     * and polling it every five minutes for the rest of the retry window
     * would be a loop, so the pause falls back to hourly and the job records
     * that its reset is unconfirmed.
     */
    public const QUOTA_RECHECK_SECONDS = 300;
    public const QUOTA_RECHECK_LIMIT = 3;
    public const QUOTA_RECHECK_FALLBACK_SECONDS = 3600;
    /**
     * How long a job waits before it asks again whether the site has been
     * connected to an Encypher account. Connecting resumes held work at once,
     * so this is only the floor for a site nobody has connected yet.
     */
    public const ACCOUNT_LINK_RECHECK_SECONDS = 900;
    /**
     * How long a capacity refusal parks a job when the server named no
     * Retry-After. Encypher is up and answering; it is busy.
     */
    public const CAPACITY_RETRY_SECONDS = 30;
    /** Longest a single capacity refusal may park a job. */
    public const MAX_CAPACITY_RETRY_SECONDS = 900;
    // account_required holds two waits: for an account link
    // (Rest::ACCOUNT_LINK_ERROR_CODE) and for the site to be connected again
    // (Rest::NOT_CONNECTED_ERROR_CODE). Connecting releases both.
    private const ACTIVE_JOB_STATES = ['queued', 'signing', 'retrying', 'paused_quota', 'account_required'];
    /** States a claimed worker may legitimately start. */
    public const RESUMABLE_JOB_STATES = ['queued', 'retrying', 'paused_quota', 'account_required'];
    /** States that wait for an external event rather than for a backoff. */
    private const HELD_JOB_STATES = ['paused_quota', 'account_required'];
    private const PUBLICATION_ASSURANCE_META = '_encypher_publication_assurance';
    private const HELD_PUBLICATION_STATES = ['preparing', 'preparing_update'];

    /**
     * Whether this post's job is held for the site to be connected, so a
     * screen can say it is waiting rather than stalled or failed.
     */
    public static function waiting_for_connection(int $post_id): bool
    {
        $job = self::job($post_id);
        return 'account_required' === (string) ($job['state'] ?? '')
            && Rest::NOT_CONNECTED_ERROR_CODE === (string) ($job['error']['code'] ?? '');
    }

    /**
     * Create a new tokenized lease.
     *
     * @return array{token:string,started_at:int,heartbeat_at:int,owner:string}
     */
    public static function new_lease(string $owner, int $now, ?string $token = null): array
    {
        if (null === $token || '' === $token) {
            $token = function_exists('wp_generate_uuid4')
                ? wp_generate_uuid4()
                : bin2hex(random_bytes(16));
        }

        return [
            'token'        => $token,
            'started_at'   => $now,
            'heartbeat_at' => $now,
            'owner'        => $owner,
        ];
    }

    /**
     * Return a renewed lease only when the caller still owns it.
     *
     * @param mixed $raw_meta_value Raw value as returned by get_post_meta().
     * @return array{token:string,started_at:int,heartbeat_at:int,owner:string}|null
     */
    public static function renew($raw_meta_value, string $token, int $now): ?array
    {
        if (! self::token_matches($raw_meta_value, $token)) {
            return null;
        }

        $lease = $raw_meta_value;
        $lease['heartbeat_at'] = $now;
        return $lease;
    }

    /**
     * Whether a raw lease value is stale.
     *
     * Empty values mean no work is in progress. Legacy numeric timestamps use
     * their timestamp as the heartbeat. Malformed values fail closed as stale.
     *
     * @param mixed $raw_meta_value Raw value as returned by get_post_meta().
     */
    public static function flag_is_stale($raw_meta_value, int $now): bool
    {
        if (empty($raw_meta_value)) {
            return false;
        }

        $heartbeat = self::heartbeat_at($raw_meta_value);
        if (null === $heartbeat) {
            return true;
        }

        return ($now - $heartbeat) > self::STALE_AFTER_SECONDS;
    }

    /**
     * Return the lease start time for stall/error ordering.
     *
     * @param mixed $raw_meta_value Raw value as returned by get_post_meta().
     */
    public static function started_at($raw_meta_value): int
    {
        if (is_array($raw_meta_value)) {
            return max(0, (int) ($raw_meta_value['started_at'] ?? 0));
        }
        return is_numeric($raw_meta_value) ? max(0, (int) $raw_meta_value) : 0;
    }

    /**
     * Return the owner token for a valid tokenized lease.
     *
     * @param mixed $raw_meta_value Raw value as returned by get_post_meta().
     */
    public static function token($raw_meta_value): string
    {
        if (! is_array($raw_meta_value)) {
            return '';
        }
        $token = $raw_meta_value['token'] ?? '';
        return is_string($token) ? $token : '';
    }

    /**
     * Return the current lease owner label.
     *
     * @param mixed $raw_meta_value Raw value as returned by get_post_meta().
     */
    public static function owner($raw_meta_value): string
    {
        if (! is_array($raw_meta_value)) {
            return '';
        }
        $owner = $raw_meta_value['owner'] ?? '';
        return is_string($owner) ? $owner : '';
    }

    /**
     * Whether a lease only reserves the post for the queue.
     *
     * @param mixed $raw_meta_value Raw value as returned by get_post_meta().
     */
    public static function is_queue_reservation($raw_meta_value): bool
    {
        return in_array(self::owner($raw_meta_value), self::QUEUE_LEASE_OWNERS, true);
    }

    /**
     * Whether the raw lease belongs to the supplied token.
     *
     * @param mixed $raw_meta_value Raw value as returned by get_post_meta().
     */
    public static function token_matches($raw_meta_value, string $token): bool
    {
        $stored = self::token($raw_meta_value);
        return '' !== $stored && '' !== $token && hash_equals($stored, $token);
    }

    /**
     * Acquire the current fresh lease or replace an absent/stale legacy value.
     */
    public static function acquire(int $post_id, string $owner, ?int $now = null): string
    {
        $now = $now ?? time();
        $raw = get_post_meta($post_id, '_encypher_signing_in_progress', true);
        $token = self::token($raw);
        if ('' !== $token && ! self::flag_is_stale($raw, $now)) {
            $renewed = self::renew($raw, $token, $now);
            if (null !== $renewed) {
                update_post_meta($post_id, '_encypher_signing_in_progress', $renewed);
                return $token;
            }
        }

        $lease = self::new_lease($owner, $now);
        update_post_meta($post_id, '_encypher_signing_in_progress', $lease);
        return $lease['token'];
    }

    /**
     * Transition a queued lease to its worker while preserving the token.
     */
    public static function claim(int $post_id, string $owner, ?int $now = null): string
    {
        $now = $now ?? time();
        $raw = get_post_meta($post_id, '_encypher_signing_in_progress', true);
        $token = self::token($raw);
        if ('' === $token || self::flag_is_stale($raw, $now)) {
            return self::acquire($post_id, $owner, $now);
        }

        $renewed = self::renew($raw, $token, $now);
        if (null !== $renewed) {
            $renewed['owner'] = $owner;
            update_post_meta($post_id, '_encypher_signing_in_progress', $renewed, $raw);
        }
        return $token;
    }

    /**
     * Renew a lease only while the caller still owns the stored token.
     *
     * A worker heartbeat also renews the queue claim it holds, so a sign that
     * outlives the lease window keeps its row instead of being reclaimed by a
     * second worker mid-request.
     */
    public static function heartbeat(int $post_id, string $token, ?int $now = null): bool
    {
        $raw = get_post_meta($post_id, '_encypher_signing_in_progress', true);
        $now = $now ?? time();
        $renewed = self::renew($raw, $token, $now);
        if (null === $renewed) {
            return false;
        }
        if ('' !== SigningQueue::held_token()) {
            $job = self::job($post_id);
            SigningQueue::renew($post_id, (string) ($job['kind'] ?? 'post'), $now);
        }
        return $renewed === $raw || false !== update_post_meta($post_id, '_encypher_signing_in_progress', $renewed, $raw);
    }

    /**
     * Release a lease only while the caller still owns the stored token.
     */
    public static function release(int $post_id, string $token): bool
    {
        $raw = get_post_meta($post_id, '_encypher_signing_in_progress', true);
        if (! self::token_matches($raw, $token)) {
            return false;
        }

        return self::delete_lease_if_unchanged($post_id, $raw);
    }

    /**
     * Remove the exact stale value observed by a status reader.
     *
     * A concurrent heartbeat or replacement changes the serialized value, so
     * the renewed or replacement lease stays intact.
     *
     * @param mixed $raw_meta_value Raw value already read by the caller.
     */
    public static function clear_if_stale(int $post_id, $raw_meta_value, int $now): bool
    {
        if (! self::flag_is_stale($raw_meta_value, $now)) {
            return false;
        }

        return self::delete_lease_if_unchanged($post_id, $raw_meta_value);
    }

    /**
     * Delete the in-progress lease only while its stored value is exactly the
     * one the caller observed, in one statement.
     *
     * Core's delete_post_meta($id, $key, $value) selects the matching meta
     * ids and then deletes by id, so a replacement written to the same row
     * in between would be deleted with it. Here the observed value is a
     * predicate of the DELETE itself; the meta cache is invalidated after.
     *
     * @param mixed $observed Exact get_post_meta() value.
     */
    public static function delete_lease_if_unchanged(int $post_id, $observed): bool
    {
        global $wpdb;
        if (
            ! class_exists('wpdb', false)
            || ! ($wpdb instanceof \wpdb)
            || ! is_string($wpdb->postmeta)
            || 1 !== preg_match('/\A[A-Za-z0-9_]+\z/D', $wpdb->postmeta)
        ) {
            // Standalone value tests stub the database layer; WordPress
            // always provides the real wpdb, which takes the atomic path.
            return false !== delete_post_meta($post_id, '_encypher_signing_in_progress', $observed);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- the table name passed the strict allowlist above; the observed value is a predicate of the one DELETE and the meta cache is invalidated below.
        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND BINARY meta_value = BINARY %s",
            $post_id,
            '_encypher_signing_in_progress',
            maybe_serialize($observed)
        ));
        if (is_numeric($deleted) && (int) $deleted > 0) {
            CoverageProjection::mark_dirty($post_id);
        }
        if (! is_numeric($deleted) || (int) $deleted < 1) {
            return false;
        }
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'post_meta');
        }
        return true;
    }

    /**
     * Post ids that owe work at or before $now, cheapest first.
     *
     * @return list<int>
     */
    public static function due_job_ids(int $now, int $limit = SigningQueue::CLAIM_BATCH): array
    {
        return array_values(array_unique(SigningQueue::due_post_ids($now, max(1, $limit))));
    }

    /** @return mixed */
    private static function raw_job(int $post_id)
    {
        return get_post_meta($post_id, self::JOB_META, true);
    }

    /**
     * When a job stops trying, or 0 when it has no deadline yet.
     *
     * The window measures an outage, not time spent waiting in a healthy
     * backlog: a job that has never been attempted has no deadline, so a
     * million-post backfill cannot expire before the worker reaches it. The
     * deadline is set on the first attempt. Jobs written before this rule
     * existed keep their stored deadline, and a pre-window job that has
     * already been attempted falls back to its queue time so an upgrade
     * never strands it without one.
     *
     * @param array<string,mixed> $job
     */
    public static function job_expires_at(array $job): int
    {
        $explicit = (int) ($job['expires_at'] ?? 0);
        if ($explicit > 0) {
            return $explicit;
        }
        if (max(0, (int) ($job['attempts'] ?? 0)) < 1) {
            return 0;
        }
        $anchor = (int) ($job['queued_at'] ?? 0);
        if ($anchor <= 0) {
            $anchor = (int) ($job['updated_at'] ?? 0);
        }
        return $anchor > 0 ? $anchor + self::MAX_JOB_AGE_SECONDS : 0;
    }

    /**
     * Capped exponential backoff for the next automatic attempt.
     *
     * The `encypher_signing_retry_backoff` filter exists so an operator or a
     * runtime test can compress the schedule without changing the policy.
     */
    public static function retry_backoff_seconds(int $attempts, int $post_id = 0): int
    {
        $delay = min(
            self::MAX_RETRY_BACKOFF_SECONDS,
            self::RETRY_BACKOFF_BASE_SECONDS * (2 ** min(16, max(0, $attempts - 1)))
        );
        if (function_exists('apply_filters')) {
            $delay = (int) apply_filters('encypher_signing_retry_backoff', $delay, $attempts, $post_id);
        }
        return max(1, (int) $delay);
    }

    /**
     * How long a new job may keep retrying.
     *
     * The `encypher_signing_retry_window` filter lets an operator shorten or
     * extend the promise the Settings screen makes.
     */
    public static function retry_window(int $post_id = 0): int
    {
        $window = self::MAX_JOB_AGE_SECONDS;
        if (function_exists('apply_filters')) {
            $window = (int) apply_filters('encypher_signing_retry_window', $window, $post_id);
        }
        return max(60, $window);
    }

    /**
     * Whether a terminal-looking job is really an outage still inside its
     * retry window, so the worker owes it another attempt.
     *
     * @param array<string,mixed> $job
     */
    public static function awaiting_retry(array $job, int $now): bool
    {
        if ('failed' !== (string) ($job['state'] ?? '')) {
            return false;
        }
        $error = is_array($job['error'] ?? null) ? $job['error'] : [];
        $expires_at = self::job_expires_at($job);
        return ! empty($error['retryable']) && (0 === $expires_at || $now < $expires_at);
    }

    /**
     * Whether the queue is running this post's attempt and still owes it
     * another one.
     *
     * Answered from a job that is actually there and actually working, never
     * from the absence of evidence to the contrary. No job row means nobody
     * has undertaken to try again, which is the opposite conclusion from "a
     * job is queued", and a caller that reads the two the same way leaves an
     * article looking busy with nothing behind it. A job that has stopped,
     * `signed`, `failed`, `expired` or `abandoned`, promises nothing either,
     * whatever deadline it still carries.
     *
     * A job that has never been attempted has no deadline yet, which is why
     * an unset window counts as open: the window measures an outage, not time
     * spent waiting in a healthy backlog.
     */
    public static function queue_will_retry(int $post_id, ?int $now = null): bool
    {
        $job = self::raw_job($post_id);
        if (! is_array($job)) {
            return false;
        }
        if (! in_array((string) ($job['state'] ?? ''), ['signing', 'retrying'], true)) {
            return false;
        }
        $now = $now ?? time();
        $expires_at = self::job_expires_at($job);

        return 0 === $expires_at || $now < $expires_at;
    }

    /**
     * Return a retryable failed job to the retry queue.
     *
     * A worker that already holds the row's claim keeps it and starts the
     * returned job under that claim; an unclaimed or expired row is
     * rescheduled due now.
     *
     * @return array<string,mixed>|null Null when the job moved on meanwhile.
     */
    public static function requeue_job(int $post_id, ?int $now = null): ?array
    {
        $now = $now ?? time();
        for ($attempt = 0; $attempt < 16; $attempt++) {
            $observed = self::raw_job($post_id);
            $job = is_array($observed) ? $observed : [];
            if (! self::awaiting_retry($job, $now)) {
                return null;
            }
            $requeued = $job;
            $requeued['state'] = 'retrying';
            $requeued['updated_at'] = $now;
            $requeued['next_retry_at'] = $now;
            $stored = self::replace_job_if_current($post_id, $observed, $requeued, $now);
            if (null !== $stored) {
                return $stored;
            }
        }
        return null;
    }

    /**
     * Project one job onto the durable queue.
     *
     * A job that still owes work holds exactly one row; terminal work holds
     * none. The row carries the due time, so the worker never reads post meta
     * to decide what runs next.
     *
     * @param array<string,mixed> $job
     * @param array<string,mixed>|null $expected_row An unchanged schedule uses a
     *        conditional row write so a concurrent worker cannot lose its lease.
     */
    private static function persist_job_index(int $post_id, array $job, ?array $expected_row = null): array
    {
        $state = (string) ($job['state'] ?? '');
        $updated_at = max(1, (int) ($job['updated_at'] ?? time()));
        $active = in_array($state, self::ACTIVE_JOB_STATES, true)
            // A retryable failure keeps its row so the worker can re-queue it
            // rather than leave an outage stranded in a terminal-looking state.
            || self::awaiting_retry($job, $updated_at);
        $kind = self::job_kind($job);
        if (! SigningQueue::available()) {
            // No durable queue in this runtime. Post meta still records the
            // job; nothing schedules it, exactly as before it was queued.
            return $job;
        }
        if (! $active) {
            SigningQueue::forget($post_id, $kind);
            return $job;
        }
        $due_at = self::job_due_at($job);
        $args = is_array($job['args'] ?? null) ? array_values($job['args']) : [$post_id];
        $error = is_array($job['error'] ?? null) ? $job['error'] : [];
        $written = SigningQueue::upsert(
            $post_id,
            $kind,
            $args,
            $state,
            $due_at,
            self::job_expires_at($job),
            max(0, (int) ($job['attempts'] ?? 0)),
            (string) ($args[4] ?? ''),
            (string) ($error['code'] ?? ''),
            ! empty($error['retryable']),
            $updated_at,
            self::lane($job),
            $expected_row
        );
        if (SigningQueue::WRITE_SUPERSEDED === $written) {
            // A replacement worker owns this job now. Reporting our own
            // outcome over its claim would undo work that is already running.
            return $job;
        }
        if (SigningQueue::WRITE_FAILED === $written) {
            $failed = $job;
            $failed['state'] = 'failed';
            $failed['next_retry_at'] = 0;
            $failed['error'] = [
                'code' => 'signing_queue_write_failed',
                'message' => 'WordPress could not durably queue this signing job.',
                'time' => $updated_at,
            ];
            update_post_meta($post_id, self::JOB_META, $failed, $job);
            $current = self::job($post_id);
            return $current === $failed ? $failed : $current;
        }
        return $job;
    }

    /**
     * Project a job without taking its row from a worker that holds it: the
     * same work asked for again, a moved actor, a live promotion, a pass
     * count, or held or failed work brought forward by Retry or a reconnect.
     *
     * A worker that has claimed the row owns it until its lease runs out,
     * so the row and its claim stay exactly as they are and the claimant
     * starts and settles the job as usual. It reads the job only after
     * claiming, so it sees this write. A row that already says what the
     * job says is left alone too. Only a missing row, or one that no longer
     * matches the job and is not under a live claim, is written, and only
     * while it still matches the row read here: a claim taken after that
     * read keeps the row.
     *
     * @param array<string,mixed> $job
     */
    private static function retain_job_index(int $post_id, array $job, int $now): array
    {
        if (! SigningQueue::available()) {
            return $job;
        }
        $row = SigningQueue::row($post_id, self::job_kind($job));
        // A worker can settle after our caller read the job but before this
        // row read. Never repair a newer row from that stale job snapshot.
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'post_meta');
        }
        $current = self::raw_job($post_id);
        if ($current !== $job) {
            return is_array($current) ? $current : [];
        }
        if (null !== $row) {
            $claimed = '' !== (string) ($row['lease_token'] ?? '')
                && (int) ($row['lease_until'] ?? 0) >= $now;
            if ($claimed || self::row_projects_job($row, $job, $post_id)) {
                return $job;
            }
        }
        return self::persist_job_index($post_id, $job, $row ?? []);
    }

    /**
     * Whether a durable row already carries everything the job would write.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $job
     */
    private static function row_projects_job(array $row, array $job, int $post_id): bool
    {
        $error = is_array($job['error'] ?? null) ? $job['error'] : [];
        $args = is_array($job['args'] ?? null) ? array_values($job['args']) : [$post_id];
        return in_array((string) ($job['state'] ?? ''), self::ACTIVE_JOB_STATES, true)
            && (string) $job['state'] === ($row['state'] ?? null)
            && self::job_due_at($job) === ($row['due_at'] ?? null)
            && self::job_expires_at($job) === ($row['expires_at'] ?? null)
            && max(0, (int) ($job['attempts'] ?? 0)) === ($row['attempts'] ?? null)
            && $args === ($row['args'] ?? null)
            && self::lane($job) === ($row['lane'] ?? null)
            && (string) ($error['code'] ?? '') === ($row['last_error_code'] ?? null)
            && ! empty($error['retryable']) === ($row['retryable'] ?? null);
    }

    /** @param array<string,mixed> $job */
    private static function job_kind(array $job): string
    {
        $kind = (string) ($job['kind'] ?? 'post');
        return '' !== $kind ? $kind : 'post';
    }

    /**
     * When the queue row of an owed job comes due.
     *
     * @param array<string,mixed> $job
     */
    private static function job_due_at(array $job): int
    {
        $updated_at = max(1, (int) ($job['updated_at'] ?? time()));
        return 'signing' === (string) ($job['state'] ?? '')
            ? $updated_at + self::STALE_AFTER_SECONDS + 1
            : max(1, (int) ($job['next_retry_at'] ?? 0) ?: $updated_at);
    }

    /** @param array<string,mixed> $job */
    private static function persist_job(int $post_id, array $job): array
    {
        update_post_meta($post_id, self::JOB_META, $job);
        return self::persist_job_index($post_id, $job);
    }

    /**
     * Replace exactly the job value the caller observed.
     *
     * @param mixed               $observed
     * @param array<string,mixed> $replacement
     * @param int|null            $retained_at Set when a live row claim must
     *                                         survive the replacement; the
     *                                         claimant runs the replaced job.
     * @return array<string,mixed>|null
     */
    private static function replace_job_if_current(
        int $post_id,
        $observed,
        array $replacement,
        ?int $retained_at = null
    ): ?array {
        if ($observed !== $replacement) {
            $updated = update_post_meta($post_id, self::JOB_META, $replacement, $observed);
            if (false === $updated && self::raw_job($post_id) !== $replacement) {
                return null;
            }
        }
        return null === $retained_at
            ? self::persist_job_index($post_id, $replacement)
            : self::retain_job_index($post_id, $replacement, $retained_at);
    }

    /** @param array<int,mixed> $args */
    private static function protected_publication_generation(string $kind, array $args): string
    {
        if ('post' !== $kind || 'post' !== ($args[3] ?? null)) {
            return '';
        }
        $generation = $args[4] ?? '';
        return is_string($generation) ? trim($generation) : '';
    }

    /** @param array<int,mixed> $args */
    private static function current_assurance_authorizes(int $post_id, string $kind, array $args): bool
    {
        $generation = self::protected_publication_generation($kind, $args);
        if ('' === $generation) {
            return false;
        }
        $assurance = get_post_meta($post_id, self::PUBLICATION_ASSURANCE_META, true);
        return is_array($assurance)
            && in_array((string) ($assurance['state'] ?? ''), self::HELD_PUBLICATION_STATES, true)
            && hash_equals($generation, (string) ($assurance['publication_generation'] ?? ''));
    }

    /**
     * Abandon an owed protected job that its publication hold no longer
     * authorizes, so the queue drops it instead of claiming it for ever.
     *
     * start_job() refuses such a job every time it is asked, and a protected
     * Retry answers that the work is already running while it is owed. Only
     * the exact job is abandoned, and only while no hold or committed
     * evidence authorizes it. The failed or released hold keeps its own
     * remedies (Retry, Cancel, Publish without signing).
     *
     * @param array<int,mixed> $args
     */
    public static function abandon_unauthorized_protected_job(int $post_id, string $kind, array $args): bool
    {
        $args = array_values($args);
        if ('' === self::protected_publication_generation($kind, $args)) {
            return false;
        }
        $job = self::job($post_id);
        if (
            [] === $job
            || ! in_array((string) ($job['state'] ?? ''), self::RESUMABLE_JOB_STATES, true)
            || ! self::job_identity_matches($job, $kind, $args)
            || self::current_assurance_authorizes($post_id, $kind, $args)
            || self::committed_evidence_authorizes($post_id, $kind, $args)
        ) {
            return false;
        }
        $abandoned = self::abandon_job(
            $post_id,
            'The publication this signing job was for no longer waits for it.',
            null,
            $kind,
            $args
        );
        return 'abandoned' === (string) ($abandoned['state'] ?? '');
    }

    /** @param array<int,mixed> $args */
    private static function committed_evidence_authorizes(int $post_id, string $kind, array $args): bool
    {
        $publication_generation = self::protected_publication_generation($kind, $args);
        if ('' === $publication_generation || ! class_exists(PublicationAssurance::class)) {
            return false;
        }
        $assurance = get_post_meta($post_id, self::PUBLICATION_ASSURANCE_META, true);
        if (
            ! is_array($assurance)
            || empty($assurance['terminal_evidence_pending'])
            || ! hash_equals(
                $publication_generation,
                (string) ($assurance['publication_generation'] ?? '')
            )
        ) {
            return false;
        }
        $signing_generation = (string) ($assurance['terminal_swap_generation'] ?? '');
        $committed_instance = (string) ($assurance['committed_instance_id'] ?? '');
        return '' !== $signing_generation
            && '' !== $committed_instance
            && hash_equals(
                $signing_generation,
                (string) get_post_meta($post_id, '_encypher_provenance_generation', true)
            )
            && hash_equals(
                $committed_instance,
                (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true)
            )
            && PublicationAssurance::OUTCOME_COMMITTED === PublicationAssurance::publication_outcome(
                $post_id,
                $publication_generation
            );
    }

    /**
     * @param array<string,mixed> $job
     * @param array<int,mixed>    $args
     */
    private static function job_identity_matches(array $job, string $kind, array $args): bool
    {
        return $kind === (string) ($job['kind'] ?? '')
            && is_array($job['args'] ?? null)
            && $args === array_values($job['args']);
    }

    /**
     * Whether $job is the work a request with these hook arguments asks for.
     *
     * That is the exact job, or the job for the same protected publication
     * generation of the same post asked for again under other routing: a
     * different editor or is_update value. The publication generation names
     * the work; who asked for it is the actor, which refresh_job_actor()
     * moves without touching the job's identity.
     *
     * @param array<string,mixed> $job
     * @param array<int,mixed>    $args
     */
    public static function job_serves(array $job, string $kind, array $args): bool
    {
        $args = array_values($args);
        if (self::job_identity_matches($job, $kind, $args)) {
            return true;
        }
        $generation = self::protected_publication_generation($kind, $args);
        if ('' === $generation || ! is_array($job['args'] ?? null)) {
            return false;
        }
        $job_args = array_values($job['args']);
        return ($args[0] ?? null) === ($job_args[0] ?? null)
            && hash_equals(
                $generation,
                self::protected_publication_generation((string) ($job['kind'] ?? ''), $job_args)
            );
    }

    /**
     * @param array<string,mixed>   $job
     * @param array<int,mixed>|null $expected_args
     */
    private static function expected_identity_matches(
        array $job,
        ?string $expected_kind,
        ?array $expected_args
    ): bool {
        if (null === $expected_kind && null === $expected_args) {
            return true;
        }
        return null !== $expected_kind
            && null !== $expected_args
            && self::job_identity_matches($job, $expected_kind, array_values($expected_args));
    }

    /**
     * Which lane a job runs in. Anything unmarked is live work.
     *
     * @param array<string,mixed> $job
     */
    public static function lane(array $job): string
    {
        return SigningQueue::lane((string) ($job['lane'] ?? SigningQueue::LANE_LIVE));
    }

    /**
     * Move an unfinished job out of the archive lane.
     *
     * Somebody is publishing this post now, so it stops being archive volume
     * however it was queued. A worker already holding the row keeps its
     * claim. Returns whether anything moved.
     */
    public static function promote_job_to_live(int $post_id, ?int $now = null): bool
    {
        $now = $now ?? time();
        for ($attempt = 0; $attempt < 16; $attempt++) {
            $observed = self::raw_job($post_id);
            $job = is_array($observed) ? $observed : [];
            if (
                ! in_array((string) ($job['state'] ?? ''), self::ACTIVE_JOB_STATES, true)
                || SigningQueue::LANE_LIVE === self::lane($job)
            ) {
                return false;
            }
            $promoted = $job;
            $promoted['lane'] = SigningQueue::LANE_LIVE;
            if (null !== self::replace_job_if_current($post_id, $observed, $promoted, $now)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Persist one durable job projection for posts and attachments.
     *
     * An active job is idempotent for its exact kind and hook arguments, and
     * for its protected publication generation asked for again under other
     * routing (job_serves()). Either keeps the job exactly as it is: its
     * identity, attempts, retry deadline, hand-back streak, media progress,
     * queue row due time, and any worker claim on that row. Asking again is
     * not progress, so it cannot erase a backoff or take a claimed row back
     * from its worker. The actor is not part of that identity; callers move
     * it with refresh_job_actor() under their own authority rules.
     *
     * A different protected-publication generation may replace an active job
     * only while the current assurance row authorizes that incoming
     * generation.
     *
     * A live request for a post the archive already queued promotes that row
     * out of the backfill lane: somebody is publishing it now, so it stops
     * being archive volume.
     *
     * @param array<int,mixed> $args Exact deferred-hook arguments.
     * @param string           $lane SigningQueue::LANE_LIVE or LANE_BACKFILL.
     * @return array<string,mixed>
     */
    public static function queue_job(
        int $post_id,
        string $kind,
        array $args,
        ?int $now = null,
        string $lane = SigningQueue::LANE_LIVE
    ): array {
        $now = $now ?? time();
        $args = array_values($args);
        $lane = SigningQueue::lane($lane);
        $incoming_generation = self::protected_publication_generation($kind, $args);
        for ($attempt = 0; $attempt < 16; $attempt++) {
            $observed = self::raw_job($post_id);
            $existing = is_array($observed) ? $observed : [];
            $continuing = in_array((string) ($existing['state'] ?? ''), self::ACTIVE_JOB_STATES, true);
            if ($continuing && self::job_serves($existing, $kind, $args)) {
                // The same work asked for again retains its identity, attempt
                // count, state, retry deadline, progress, and queue time.
                if (SigningQueue::LANE_LIVE === $lane && self::promote_job_to_live($post_id, $now)) {
                    $existing = self::job($post_id);
                }
                return self::retain_job_index($post_id, $existing, $now);
            }
            if ($continuing) {
                $may_supersede = '' !== $incoming_generation
                    && self::current_assurance_authorizes($post_id, $kind, $args);
                if (! $may_supersede) {
                    return $existing;
                }
            } elseif (
                '' !== $incoming_generation
                && ! self::current_assurance_authorizes($post_id, $kind, $args)
            ) {
                // A stale protected queue request cannot reopen terminal work
                // or create a job after its publication hold has moved on.
                return $existing;
            }

            $job = [
                'state' => 'queued',
                'kind' => $kind,
                'lane' => $lane,
                'args' => $args,
                'attempts' => 0,
                'queued_at' => $now,
                'updated_at' => $now,
                // No deadline until the first attempt: waiting in a healthy
                // backlog is not an outage.
                'expires_at' => 0,
                'next_retry_at' => 0,
                'error' => null,
            ];
            $stored = self::replace_job_if_current($post_id, $observed, $job);
            if (null !== $stored) {
                return $stored;
            }
        }
        return self::job($post_id);
    }

    /** @return array<string,mixed> */
    public static function job(int $post_id): array
    {
        $job = self::raw_job($post_id);
        return is_array($job) ? $job : [];
    }

    /**
     * The user whose authority governs this job's next attempt.
     *
     * The hook arguments record whoever first queued the job and stay its
     * identity. A later live save or run request by another editor moves
     * the actor without touching that identity.
     *
     * @param array<string,mixed> $job
     */
    public static function job_actor(array $job): int
    {
        if (array_key_exists('actor_id', $job)) {
            return max(0, (int) $job['actor_id']);
        }
        $args = is_array($job['args'] ?? null) ? array_values($job['args']) : [];
        return max(0, (int) ($args[2] ?? 0));
    }

    /**
     * How many times the actor has moved. A running attempt keeps the value
     * it started under and stops once it no longer matches.
     *
     * @param array<string,mixed> $job
     */
    public static function actor_version(array $job): int
    {
        return max(0, (int) ($job['actor_version'] ?? 0));
    }

    /**
     * Make $actor_id the user an unfinished job runs for.
     *
     * Called when a signed-in user saves the post, asks to retry it, or asks
     * to run its pending signature. Media authorization then follows the
     * latest person to touch the article, never only the first one to queue
     * it. A queued, retrying or held job simply runs as the new actor; a
     * running attempt sees the version move and hands the attempt back.
     *
     * @return array<string,mixed>|null The job as stored, or null when no
     *                                  unfinished job needed the change.
     */
    public static function refresh_job_actor(int $post_id, int $actor_id): ?array
    {
        if ($post_id <= 0 || $actor_id <= 0) {
            return null;
        }
        for ($attempt = 0; $attempt < 16; $attempt++) {
            $observed = self::raw_job($post_id);
            $job = is_array($observed) ? $observed : [];
            if (
                ! in_array((string) ($job['state'] ?? ''), self::ACTIVE_JOB_STATES, true)
                || 'attachment' === (string) ($job['kind'] ?? '')
                || self::job_actor($job) === $actor_id
            ) {
                return null;
            }
            $moved = $job;
            $moved['actor_id'] = $actor_id;
            $moved['actor_version'] = self::actor_version($job) + 1;
            // The actor is not on the queue row, so a worker that has
            // claimed it keeps its claim and sees the move when it starts.
            if (null !== self::replace_job_if_current($post_id, $observed, $moved, time())) {
                return $moved;
            }
        }
        return null;
    }

    /**
     * Start a queued job, optionally bound to the exact fired event identity.
     *
     * Legacy callers may omit the expected identity. Protected publication
     * workers supply both fields so a stale event cannot mutate a newer job.
     *
     * @param array<int,mixed>|null $expected_args Exact deferred-hook arguments.
     * @return array<string,mixed>|null
     */
    public static function start_job(
        int $post_id,
        ?int $now = null,
        ?string $expected_kind = null,
        ?array $expected_args = null
    ): ?array {
        $now = $now ?? time();
        $identity_bound = null !== $expected_kind || null !== $expected_args;
        if ($identity_bound && (null === $expected_kind || null === $expected_args)) {
            return null;
        }
        if (null !== $expected_args) {
            $expected_args = array_values($expected_args);
        }

        for ($attempt = 0; $attempt < 16; $attempt++) {
            $observed = self::raw_job($post_id);
            $job = is_array($observed) ? $observed : [];
            if (empty($job)) {
                if ($identity_bound) {
                    // A fired event with no matching durable queue record is
                    // stale. Refusing it must not recreate work.
                    return null;
                }
                self::queue_job($post_id, 'post', [$post_id], $now);
                continue;
            }
            $recovery_authorized = false;
            if ($identity_bound) {
                if (! self::job_identity_matches($job, $expected_kind, $expected_args)) {
                    return null;
                }
                $protected_generation = self::protected_publication_generation(
                    $expected_kind,
                    $expected_args
                );
                if ('' !== $protected_generation) {
                    $recovery_authorized = self::committed_evidence_authorizes(
                        $post_id,
                        $expected_kind,
                        $expected_args
                    );
                    if (
                        ! $recovery_authorized
                        && ! self::current_assurance_authorizes(
                            $post_id,
                            $expected_kind,
                            $expected_args
                        )
                    ) {
                        return null;
                    }
                }
            }
            $state = (string) ($job['state'] ?? '');
            if ($recovery_authorized && 'signing' === $state) {
                // The remote commit already won. Let Rest finish only the
                // missing local evidence without incrementing or reopening.
                return $job;
            }
            if (! in_array($state, self::RESUMABLE_JOB_STATES, true)) {
                // A duplicate event cannot reopen terminal work or increment a
                // second worker while one is already signing.
                return null;
            }
            if (
                in_array($state, self::HELD_JOB_STATES, true)
                && $now < max(0, (int) ($job['next_retry_at'] ?? 0))
            ) {
                // The allowance has not reset, or nobody has connected an
                // account yet. Asking again before then spends a request on
                // an answer that cannot have changed.
                return null;
            }
            $attempts = max(0, (int) ($job['attempts'] ?? 0));
            $expires_at = self::job_expires_at($job);
            if ($expires_at > 0 && $now >= $expires_at) {
                $failed = $job;
                $failed['state'] = 'failed';
                $failed['updated_at'] = $now;
                $failed['next_retry_at'] = 0;
                $failed['error'] = [
                    'code' => 'signing_retry_exhausted',
                    'message' => 'Signing kept failing until the retry window closed.',
                    'time' => $now,
                    'retryable' => false,
                ];
                if (null !== self::replace_job_if_current($post_id, $observed, $failed)) {
                    return null;
                }
                continue;
            }
            $started = $job;
            $started['state'] = 'signing';
            $started['attempts'] = $attempts + 1;
            $started['updated_at'] = $now;
            $started['next_retry_at'] = 0;
            $started['error'] = null;
            if ($expires_at <= 0) {
                // The retry window opens on the first real attempt, so the
                // 48 hours are spent on the outage rather than on the wait.
                $started['expires_at'] = $now + self::retry_window($post_id);
            }
            $stored = self::replace_job_if_current($post_id, $observed, $started);
            if (null !== $stored) {
                return $stored;
            }
        }
        return null;
    }

    /** @return array<string,mixed> */
    public static function complete_job(
        int $post_id,
        ?int $now = null,
        ?string $expected_kind = null,
        ?array $expected_args = null
    ): array {
        $now = $now ?? time();
        for ($attempt = 0; $attempt < 16; $attempt++) {
            $observed = self::raw_job($post_id);
            $job = is_array($observed) ? $observed : [];
            if (! self::expected_identity_matches($job, $expected_kind, $expected_args)) {
                return $job;
            }
            $state = (string) ($job['state'] ?? '');
            if ('signed' === $state || in_array($state, ['failed', 'expired', 'abandoned'], true)) {
                return $job;
            }
            $completed = self::attempt_settled($job);
            $completed['state'] = 'signed';
            $completed['updated_at'] = $now;
            $completed['next_retry_at'] = 0;
            $completed['error'] = null;
            $stored = self::replace_job_if_current($post_id, $observed, $completed);
            if (null !== $stored) {
                return $stored;
            }
        }
        return self::job($post_id);
    }

    /** @return array<string,mixed> */
    public static function fail_job(
        int $post_id,
        string $code,
        string $message,
        bool $retryable,
        ?int $now = null,
        ?string $expected_kind = null,
        ?array $expected_args = null
    ): array {
        $now = $now ?? time();
        for ($attempt = 0; $attempt < 16; $attempt++) {
            $observed = self::raw_job($post_id);
            $job = is_array($observed) ? $observed : [];
            if (! self::expected_identity_matches($job, $expected_kind, $expected_args)) {
                return $job;
            }
            $state = (string) ($job['state'] ?? '');
            if (in_array($state, ['signed', 'failed', 'expired', 'abandoned'], true)) {
                return $job;
            }
            $attempts = max(0, (int) ($job['attempts'] ?? 0));
            // Encypher being unreachable is not a reason to stop. Only the
            // retry window ends an automatic retry; a request the article
            // itself cannot satisfy stops on its first answer.
            $expires_at = self::job_expires_at($job);
            $will_retry = $retryable && (0 === $expires_at || $now < $expires_at);
            $failed = self::attempt_settled($job);
            if ($will_retry && 0 === $expires_at) {
                // A lease with no durable job record starts its window here.
                $failed['expires_at'] = $now + self::retry_window($post_id);
            }
            $failed['state'] = $will_retry ? 'retrying' : 'failed';
            $failed['updated_at'] = $now;
            $failed['next_retry_at'] = $will_retry
                ? $now + self::retry_backoff_seconds($attempts, $post_id)
                : 0;
            $failed['error'] = [
                'code' => $code,
                'message' => $message,
                'time' => $now,
                'retryable' => $retryable,
            ];
            $stored = self::replace_job_if_current($post_id, $observed, $failed);
            if (null !== $stored) {
                return $stored;
            }
        }
        return self::job($post_id);
    }

    /**
     * Hold a job until the signing allowance resets.
     *
     * A spent allowance is an account state, so repeating the request before
     * the reset cannot change the answer. The job keeps one queue row due at
     * the reset moment and nothing polls before then, which is what the
     * editor and Settings copy promise.
     *
     * @param int $resume_at Server-provided reset moment, or 0 when the
     *                       refusal named a reset that has already passed.
     *                       An unconfirmed reset takes a bounded recheck
     *                       instead, and never extends the retry window: a
     *                       server that keeps misreporting its reset ends the
     *                       job at the window it already had rather than
     *                       holding the article forever.
     * @return array<string,mixed>
     */
    public static function pause_job_for_quota(
        int $post_id,
        string $code,
        string $message,
        int $resume_at,
        ?int $now = null,
        ?string $expected_kind = null,
        ?array $expected_args = null
    ): array {
        $now = $now ?? time();
        $reset_known = $resume_at > 0;
        if ($reset_known) {
            $resume_at = max($now + 1, $resume_at);
        }
        for ($attempt = 0; $attempt < 16; $attempt++) {
            $observed = self::raw_job($post_id);
            $job = is_array($observed) ? $observed : [];
            if (! self::expected_identity_matches($job, $expected_kind, $expected_args)) {
                return $job;
            }
            $state = (string) ($job['state'] ?? '');
            if (in_array($state, ['signed', 'failed', 'expired', 'abandoned'], true)) {
                return $job;
            }
            $rechecks = $reset_known ? 0 : max(0, (int) ($job['quota_rechecks'] ?? 0)) + 1;
            $due_at = $reset_known
                ? $resume_at
                : $now + (
                    $rechecks > self::QUOTA_RECHECK_LIMIT
                        ? self::QUOTA_RECHECK_FALLBACK_SECONDS
                        : self::QUOTA_RECHECK_SECONDS
                );
            $paused = self::attempt_settled($job);
            $paused['state'] = 'paused_quota';
            $paused['updated_at'] = $now;
            $paused['next_retry_at'] = $due_at;
            $paused['quota_rechecks'] = $rechecks;
            // A named reset is a billing period, not an outage, so the retry
            // window moves with it: a pause that outlived its window would
            // strand the article the moment the allowance came back. An
            // unconfirmed reset moves nothing, so the loop it could otherwise
            // create is bounded by the window the job already has.
            $paused['expires_at'] = $reset_known
                ? max(self::job_expires_at($job), $due_at + self::retry_window($post_id))
                : (self::job_expires_at($job) ?: $now + self::retry_window($post_id));
            $paused['error'] = [
                'code' => $code,
                'message' => $message,
                'time' => $now,
                'retryable' => true,
                'resume_at' => $due_at,
                'reset_confirmed' => $reset_known,
            ];
            if (! $reset_known) {
                $paused['error']['rechecks'] = $rechecks;
            }
            $stored = self::replace_job_if_current($post_id, $observed, $paused);
            if (null !== $stored) {
                return $stored;
            }
        }
        return self::job($post_id);
    }

    /**
     * Park a job because Encypher is at capacity, not because anything is
     * wrong with the article or the account.
     *
     * Capacity is a "not now", so the job keeps its retry window and comes
     * back when the server said it may: `Retry-After`, bounded, rather than
     * the escalating backoff an outage earns. It is never a quota pause, so
     * the editor is never told the allowance is spent.
     *
     * @param int $retry_after Seconds the server asked the site to wait.
     * @return array<string,mixed>
     */
    public static function defer_job_for_capacity(
        int $post_id,
        string $code,
        string $message,
        int $retry_after,
        ?int $now = null,
        ?string $expected_kind = null,
        ?array $expected_args = null
    ): array {
        return self::defer_job(
            $post_id,
            $code,
            $message,
            self::capacity_delay($retry_after),
            ['capacity' => true],
            $now,
            $expected_kind,
            $expected_args
        );
    }

    /**
     * Park a job because the signature it is owed is still being made.
     *
     * This site stopped waiting for an answer it may already have been
     * given: its own HTTP timeout fired, or Encypher refused a repeat of the
     * request it is still working on. The next attempt sends the same
     * idempotency key and is answered with the finished signature, so the
     * job waits instead of failing, and the wait never counts against the
     * article.
     *
     * @param int $retry_after Seconds to wait before asking again.
     * @return array<string,mixed>
     */
    public static function defer_job_while_signing(
        int $post_id,
        string $code,
        string $message,
        int $retry_after,
        ?int $now = null,
        ?string $expected_kind = null,
        ?array $expected_args = null
    ): array {
        return self::defer_job(
            $post_id,
            $code,
            $message,
            self::capacity_delay($retry_after),
            ['signing_in_progress' => true],
            $now,
            $expected_kind,
            $expected_args
        );
    }

    /**
     * One fenced transition for every "not now" that keeps its retry window.
     *
     * @param array<string,mixed>  $error_extra Marker fields for this wait.
     * @param array<int,mixed>|null $expected_args
     * @return array<string,mixed>
     */
    private static function defer_job(
        int $post_id,
        string $code,
        string $message,
        int $delay,
        array $error_extra,
        ?int $now = null,
        ?string $expected_kind = null,
        ?array $expected_args = null
    ): array {
        $now = $now ?? time();
        for ($attempt = 0; $attempt < 16; $attempt++) {
            $observed = self::raw_job($post_id);
            $job = is_array($observed) ? $observed : [];
            if (! self::expected_identity_matches($job, $expected_kind, $expected_args)) {
                return $job;
            }
            $state = (string) ($job['state'] ?? '');
            if (in_array($state, ['signed', 'failed', 'expired', 'abandoned'], true)) {
                return $job;
            }
            $expires_at = self::job_expires_at($job);
            $deferred = self::attempt_settled($job);
            if ($expires_at <= 0) {
                $deferred['expires_at'] = $now + self::retry_window($post_id);
            }
            $deferred['state'] = 'retrying';
            $deferred['updated_at'] = $now;
            $deferred['next_retry_at'] = $now + $delay;
            $deferred['error'] = array_merge([
                'code' => $code,
                'message' => $message,
                'time' => $now,
                'retryable' => true,
                'resume_at' => $now + $delay,
            ], $error_extra);
            $stored = self::replace_job_if_current($post_id, $observed, $deferred);
            if (null !== $stored) {
                return $stored;
            }
        }
        return self::job($post_id);
    }

    /** Bound a server-named Retry-After to something a queue can honor. */
    public static function capacity_delay(int $retry_after): int
    {
        if ($retry_after < 1) {
            return self::CAPACITY_RETRY_SECONDS;
        }
        return min(self::MAX_CAPACITY_RETRY_SECONDS, $retry_after);
    }

    /**
     * Hold a job because the site's credential is not linked to an account.
     *
     * Nothing about the article is wrong and nothing is lost: the row stays,
     * the attempt does not count as a failure, and connecting an account
     * releases every held job at once.
     *
     * @return array<string,mixed>
     */
    public static function hold_job_for_account_link(
        int $post_id,
        string $code,
        string $message,
        ?int $now = null,
        ?string $expected_kind = null,
        ?array $expected_args = null
    ): array {
        $now = $now ?? time();
        $due_at = $now + self::ACCOUNT_LINK_RECHECK_SECONDS;
        for ($attempt = 0; $attempt < 16; $attempt++) {
            $observed = self::raw_job($post_id);
            $job = is_array($observed) ? $observed : [];
            if (! self::expected_identity_matches($job, $expected_kind, $expected_args)) {
                return $job;
            }
            $state = (string) ($job['state'] ?? '');
            if (in_array($state, ['signed', 'failed', 'expired', 'abandoned'], true)) {
                return $job;
            }
            $held = $job;
            $held['state'] = 'account_required';
            $held['updated_at'] = $now;
            $held['next_retry_at'] = $due_at;
            // Waiting for a person to connect an account is not an outage.
            // The window moves with the wait, so held work is still owed when
            // the account arrives.
            $held['expires_at'] = max(self::job_expires_at($job), $due_at + self::retry_window($post_id));
            $held['error'] = [
                'code' => $code,
                'message' => $message,
                'time' => $now,
                'retryable' => true,
                'account_required' => true,
                'resume_at' => $due_at,
            ];
            $stored = self::replace_job_if_current($post_id, $observed, $held);
            if (null !== $stored) {
                return $stored;
            }
        }
        return self::job($post_id);
    }

    /**
     * Hand back an attempt that a signing pause stopped before it was sent.
     *
     * A worker started this job and then found that a site administrator
     * had paused signing. Nothing left the site, so the attempt does not
     * count: the attempt counter goes back, a job that had never been tried
     * loses the retry deadline that attempt opened, and the job is due again
     * at once. The worker claims nothing while signing is paused, so being
     * due costs nothing until signing is turned back on.
     *
     * @param array<int,mixed>|null $expected_args
     * @return array<string,mixed>
     */
    public static function return_job_for_signing_pause(
        int $post_id,
        string $code,
        string $message,
        ?int $now = null,
        ?string $expected_kind = null,
        ?array $expected_args = null
    ): array {
        $now = $now ?? time();
        return self::hand_back_attempt($post_id, [
            'code' => $code,
            'message' => $message,
            'time' => $now,
            'retryable' => true,
            'signing_paused' => true,
        ], $now, $expected_kind, $expected_args);
    }

    /**
     * Hand back an attempt whose actor moved while it ran.
     *
     * Another signed-in user saved the article, or asked for its signature,
     * after this attempt started under the earlier actor. The attempt stops
     * before anything is authorized for it and does not count as a failed
     * attempt, so it never earns transport-failure backoff or uses up the
     * retry window.
     *
     * Consecutive hand-backs are counted in the job as `actor_handbacks`. The
     * first ACTOR_HANDBACKS_BEFORE_BACKOFF are due at once, which is what an
     * ordinary editor change needs. Every one after that waits the retry
     * schedule's delay for the bounces beyond that allowance, so repeated
     * saves or an autosave loop cannot keep a signature from ever running.
     * The count only goes back to zero when an attempt actually finishes or
     * makes progress; moving the actor again never resets it.
     *
     * Media progress recorded under the earlier actor is dropped: the new
     * actor's attempt decides for itself what it may sign.
     *
     * @param array<int,mixed>|null $expected_args
     * @return array<string,mixed>
     */
    public static function return_job_for_actor_change(
        int $post_id,
        ?int $now = null,
        ?string $expected_kind = null,
        ?array $expected_args = null
    ): array {
        $now = $now ?? time();
        return self::hand_back_attempt(
            $post_id,
            [
                'code' => 'signing_actor_changed',
                'message' => 'Another editor saved this article while it was being signed. It is signed again under their permissions.',
                'time' => $now,
                'retryable' => true,
            ],
            $now,
            $expected_kind,
            $expected_args,
            static function (array $returned, array $job) use ($post_id, $now): array {
                $handbacks = self::actor_handbacks($job) + 1;
                $returned['actor_handbacks'] = $handbacks;
                unset($returned['media_continuation']);
                if ($handbacks > self::ACTOR_HANDBACKS_BEFORE_BACKOFF) {
                    $returned['next_retry_at'] = $now + self::retry_backoff_seconds(
                        $handbacks - self::ACTOR_HANDBACKS_BEFORE_BACKOFF,
                        $post_id
                    );
                }
                if (is_array($returned['error'] ?? null)) {
                    $returned['error']['handbacks'] = $handbacks;
                    $returned['error']['resume_at'] = (int) $returned['next_retry_at'];
                }
                return $returned;
            }
        );
    }

    /**
     * Consecutive actor hand-backs since the job last made progress.
     *
     * @param array<string,mixed> $job
     */
    public static function actor_handbacks(array $job): int
    {
        return max(0, (int) ($job['actor_handbacks'] ?? 0));
    }

    /**
     * Hand back an attempt that signed part of its page media and stopped at
     * its pass bound with more still owed and nothing failed.
     *
     * The pass made progress, so it is neither a failure nor counted as an
     * attempt, and the job is due again at once to sign the rest. Media the
     * pass signed is reused through its recorded provenance, so the job only
     * counts its passes. A pass in which an item failed settles as an
     * ordinary failure instead, which ends the count.
     *
     * @param array<int,mixed>|null $expected_args
     * @return array<string,mixed>
     */
    public static function continue_job(
        int $post_id,
        ?int $now = null,
        ?string $expected_kind = null,
        ?array $expected_args = null
    ): array {
        $now = $now ?? time();
        return self::hand_back_attempt(
            $post_id,
            [
                'code' => 'signing_continues',
                'message' => 'Part of this article\'s media is signed. The rest is signed on the next pass.',
                'time' => $now,
                'retryable' => true,
                'continuation' => true,
            ],
            $now,
            $expected_kind,
            $expected_args,
            static function (array $returned, array $job): array {
                $returned['actor_handbacks'] = 0;
                $returned['media_continuation'] = [
                    'passes' => self::media_continuation($job)['passes'] + 1,
                ];
                return $returned;
            }
        );
    }

    /**
     * Give a job that is waiting to run the progress of a clean pass made
     * outside the queue: an inline WP-CLI run that signed part of the media
     * and queued the rest. Only the job that request is for (job_serves()),
     * and only while it waits, is changed; its state, due time and attempts
     * stay as they are.
     *
     * @param array<int,mixed> $args Hook arguments of the request.
     * @return array<string,mixed>|null The job as stored, or null when no
     *                                  matching waiting job took it.
     */
    public static function carry_media_continuation(int $post_id, string $kind, array $args): ?array
    {
        $args = array_values($args);
        for ($attempt = 0; $attempt < 16; $attempt++) {
            $observed = self::raw_job($post_id);
            $job = is_array($observed) ? $observed : [];
            if (
                ! self::job_serves($job, $kind, $args)
                || ! in_array((string) ($job['state'] ?? ''), ['queued', 'retrying'], true)
            ) {
                return null;
            }
            $carried = $job;
            $carried['media_continuation'] = [
                'passes' => self::media_continuation($job)['passes'] + 1,
            ];
            $stored = self::replace_job_if_current($post_id, $observed, $carried, time());
            if (null !== $stored) {
                return $stored;
            }
        }
        return null;
    }

    /**
     * How many clean media passes a continued job has made.
     *
     * @param array<string,mixed> $job
     * @return array{passes:int}
     */
    public static function media_continuation(array $job): array
    {
        $stored = is_array($job['media_continuation'] ?? null) ? $job['media_continuation'] : [];
        return ['passes' => max(0, (int) ($stored['passes'] ?? 0))];
    }

    /**
     * An attempt finished: its hand-back streak and media progress end.
     *
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    private static function attempt_settled(array $job): array
    {
        unset($job['actor_handbacks'], $job['media_continuation']);
        return $job;
    }

    /**
     * Put a started attempt back as if it had not been made.
     *
     * @param array<string,mixed>   $retry_error   Recorded when earlier attempts remain counted.
     * @param array<int,mixed>|null $expected_args
     * @param (callable(array<string,mixed>,array<string,mixed>):array<string,mixed>)|null $amend
     *        Adds the reason-specific fields to the returned job.
     * @return array<string,mixed>
     */
    private static function hand_back_attempt(
        int $post_id,
        array $retry_error,
        int $now,
        ?string $expected_kind,
        ?array $expected_args,
        ?callable $amend = null
    ): array {
        for ($attempt = 0; $attempt < 16; $attempt++) {
            $observed = self::raw_job($post_id);
            $job = is_array($observed) ? $observed : [];
            if (! self::expected_identity_matches($job, $expected_kind, $expected_args)) {
                return $job;
            }
            if ('signing' !== (string) ($job['state'] ?? '')) {
                return $job;
            }
            $attempts = max(0, (int) ($job['attempts'] ?? 0) - 1);
            $returned = $job;
            $returned['attempts'] = $attempts;
            $returned['updated_at'] = $now;
            $returned['next_retry_at'] = $now;
            if (0 === $attempts) {
                $returned['state'] = 'queued';
                $returned['expires_at'] = 0;
                $returned['error'] = null;
            } else {
                $returned['state'] = 'retrying';
                $returned['error'] = $retry_error;
            }
            if (null !== $amend) {
                $returned = $amend($returned, $job);
            }
            $stored = self::replace_job_if_current($post_id, $observed, $returned);
            if (null !== $stored) {
                return $stored;
            }
        }
        return self::job($post_id);
    }

    /**
     * Release every job held for an account link, in one bounded batch.
     *
     * Called the moment a site connects an account. The queue table knows
     * which rows are held, so this costs one indexed read however many posts
     * the site has.
     *
     * @return int Jobs released.
     */
    public static function resume_account_required_jobs(?int $now = null, int $limit = 200): int
    {
        $now = $now ?? time();
        $released = 0;
        foreach (SigningQueue::post_ids_in_state('account_required', $limit) as $post_id) {
            if (null !== self::resume_paused_job($post_id, $now)) {
                $released++;
            }
        }
        return $released;
    }

    /**
     * Bring a held job forward: an explicit human retry, or the account the
     * job was waiting for.
     *
     * A worker that already claimed the row keeps it and runs the resumed
     * job; an unclaimed or expired row is rescheduled due now.
     *
     * @return array<string,mixed>|null Null when the job was not held.
     */
    public static function resume_paused_job(int $post_id, ?int $now = null): ?array
    {
        $now = $now ?? time();
        for ($attempt = 0; $attempt < 16; $attempt++) {
            $observed = self::raw_job($post_id);
            $job = is_array($observed) ? $observed : [];
            if (! in_array((string) ($job['state'] ?? ''), self::HELD_JOB_STATES, true)) {
                return null;
            }
            $resumed = $job;
            $resumed['state'] = 'retrying';
            $resumed['updated_at'] = $now;
            $resumed['next_retry_at'] = $now;
            $stored = self::replace_job_if_current($post_id, $observed, $resumed, $now);
            if (null !== $stored) {
                return $stored;
            }
        }
        return null;
    }

    /** @return array<string,mixed> */
    public static function expire_stale_job(
        int $post_id,
        $raw_lease,
        bool $protected_publish,
        ?int $now = null
    ): array {
        $now = $now ?? time();
        if (! self::flag_is_stale($raw_lease, $now)) {
            return self::job($post_id);
        }
        self::clear_if_stale($post_id, $raw_lease, $now);
        $job = self::job($post_id);
        if (in_array((string) ($job['state'] ?? ''), ['signed', 'failed', 'expired', 'abandoned'], true)) {
            return $job;
        }
        $queued_at = max(0, (int) ($job['queued_at'] ?? self::started_at($raw_lease)));
        // A worker lease with no durable job record still carries a start
        // time; only work with no start time at all is beyond recovery.
        $expires_at = max(0, (int) ($job['expires_at'] ?? 0));
        if ($expires_at <= 0) {
            $expires_at = $queued_at > 0 ? $queued_at + self::MAX_JOB_AGE_SECONDS : 0;
        }
        $expired = $expires_at <= 0 || $now >= $expires_at;
        if (! $expired) {
            return self::fail_job(
                $post_id,
                'signing_lease_stale',
                'Signing stopped reporting progress and will retry automatically.',
                true,
                $now
            );
        }
        $code = $protected_publish ? 'protected_publish_signing_expired' : 'signing_job_expired';
        $message = $protected_publish
            ? 'Protected publishing could not complete before the signing job expired.'
            : 'Signing expired before it could complete.';
        $job['state'] = 'expired';
        $job['updated_at'] = $now;
        $job['next_retry_at'] = 0;
        $job['error'] = ['code' => $code, 'message' => $message, 'time' => $now, 'retryable' => false];
        return self::persist_job($post_id, $job);
    }

    /** @return array<string,mixed> */
    public static function abandon_job(
        int $post_id,
        string $reason,
        ?int $now = null,
        ?string $expected_kind = null,
        ?array $expected_args = null
    ): array {
        $now = $now ?? time();
        for ($attempt = 0; $attempt < 16; $attempt++) {
            $observed = self::raw_job($post_id);
            $job = is_array($observed) ? $observed : [];
            if (! self::expected_identity_matches($job, $expected_kind, $expected_args)) {
                return $job;
            }
            $state = (string) ($job['state'] ?? '');
            if (in_array($state, ['signed', 'failed', 'expired', 'abandoned'], true)) {
                return $job;
            }
            $abandoned = $job;
            $abandoned['state'] = 'abandoned';
            $abandoned['updated_at'] = $now;
            $abandoned['next_retry_at'] = 0;
            $abandoned['error'] = [
                'code' => 'signing_job_abandoned',
                'message' => $reason,
                'time' => $now,
            ];
            $stored = self::replace_job_if_current($post_id, $observed, $abandoned);
            if (null !== $stored) {
                return $stored;
            }
        }
        return self::job($post_id);
    }


    /**
     * The heartbeat a lease carries: a legacy numeric value is its own
     * heartbeat, a lease array needs a numeric heartbeat and start and a
     * token. Null means the value cannot be read as a lease.
     *
     * @param mixed $raw_meta_value Raw value as returned by get_post_meta().
     */
    public static function heartbeat_at($raw_meta_value): ?int
    {
        if (is_numeric($raw_meta_value)) {
            return (int) $raw_meta_value;
        }
        if (! is_array($raw_meta_value)) {
            return null;
        }

        $heartbeat = $raw_meta_value['heartbeat_at'] ?? null;
        $started = $raw_meta_value['started_at'] ?? null;
        if (! is_numeric($heartbeat) || ! is_numeric($started) || '' === self::token($raw_meta_value)) {
            return null;
        }

        return (int) $heartbeat;
    }
}

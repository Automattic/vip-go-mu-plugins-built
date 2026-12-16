<?php
/**
 * Retroactive media-library provenance scan.
 *
 * Walks the existing attachment library in cursor-batched WP-Cron passes and
 * records source C2PA provenance for assets uploaded before the plugin was
 * installed (or before source detection existed). Detection is LOCAL ONLY, via
 * {@see C2paDetector}: no Enterprise API calls, no signing, no cost. The scan
 * stores the same _encypher_source_* attachment meta the upload path stores,
 * plus a _encypher_source_scanned_at marker so the media UI can distinguish
 * "scanned and clean" from "not yet scanned".
 *
 * Cron shape: one self-rescheduling event, never one event per attachment.
 * STATE_OPTION holds cursor and counters. LEASE_OPTION is a cross-request
 * compare-and-swap lease, so manual and cron workers cannot both advance the
 * scan.
 *
 * This class is also the single source of truth for source-provenance meta
 * writers and media coverage/filter predicates. Coverage treats imported
 * source provenance and media signed by Encypher as provenance-bearing, so
 * the coverage card, media list filter, attachment UI, and reader agree.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

class MediaScan
{
    /**
     * Option holding the scan cursor and progress counters.
     */
    public const STATE_OPTION = 'encypher_media_scan_state';

    /**
     * Single recurring cron hook. Reschedules itself while work remains.
     */
    public const CRON_HOOK = 'encypher_media_scan_batch';

    /**
     * Attachments processed per cron run.
     */
    public const BATCH_SIZE = 25;

    /** One cross-request lease prevents cron and manual queue runs overlapping. */
    public const LEASE_OPTION = 'encypher_media_scan_lease';

    public const LEASE_SECONDS = 300;

    /**
     * Meta keys whose presence marks an attachment as already scanned for
     * source provenance, either by this retroactive scan
     * (_encypher_source_scanned_at) or the upload-time detection path
     * (_encypher_source_file_hash, written for every uploaded file). Used by
     * both the per-attachment classifier and the WP_Query predicates so the
     * coverage card, the list filter, and the attachment UI never disagree.
     */
    private const SCANNED_MARKER_KEYS = [
        '_encypher_source_scanned_at',
        '_encypher_source_file_hash',
        '_encypher_source_scan_unavailable',
    ];

    /**
     * Register the batch cron handler.
     */
    public function register_hooks(): void
    {
        add_action(self::CRON_HOOK, [$this, 'run_batch']);
    }

    // =========================================================================
    // State
    // =========================================================================

    /**
     * @return array<string,mixed> Normalized scan state (never partial).
     */
    public static function get_state(): array
    {
        $stored = get_option(self::STATE_OPTION, []);
        if (! is_array($stored)) {
            $stored = [];
        }

        $status = (string) ($stored['status'] ?? 'idle');
        $scanned = max(0, (int) ($stored['scanned'] ?? 0));
        $skipped = max(0, (int) ($stored['skipped_offloaded'] ?? 0));
        $processed = $scanned + $skipped;
        $total = max(0, (int) ($stored['total'] ?? 0));

        // Uploads can arrive during a cursor scan. Never expose a denominator
        // below work already processed, including files that could not be read.
        $total = max($total, $processed);

        return [
            'status'            => in_array($status, ['idle', 'running', 'complete', 'cancelled'], true) ? $status : 'idle',
            'cursor'            => max(0, (int) ($stored['cursor'] ?? 0)),
            'total'             => $total,
            'processed'         => $processed,
            'scanned'           => $scanned,
            'found'             => max(0, (int) ($stored['found'] ?? 0)),
            'skipped_offloaded' => $skipped,
            'started_at'        => (string) ($stored['started_at'] ?? ''),
            'completed_at'      => (string) ($stored['completed_at'] ?? ''),
            'updated_at'        => (string) ($stored['updated_at'] ?? ''),
        ];
    }

    /**
     * @param array<string,mixed> $state
     */
    private static function save_state(array $state): void
    {
        update_option(self::STATE_OPTION, $state, false);
    }

    // =========================================================================
    // Lifecycle
    // =========================================================================

    /**
     * (Re)start a full-library scan from the beginning. Resets counters, records
     * the total, and schedules the first batch. Returns the fresh state.
     *
     * @return array<string,mixed>
     */
    public static function start(): array
    {
        $current = self::get_state();
        $updated_at = strtotime((string) ($current['updated_at'] ?? '')) ?: 0;
        if ('running' === $current['status'] && $updated_at > time() - (2 * self::LEASE_SECONDS)) {
            self::schedule_next();
            return $current;
        }
        $now = gmdate('c');
        $total = self::count_attachments();
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(self::CRON_HOOK);
        }
        $state = [
            'status'            => 0 === $total ? 'complete' : 'running',
            'cursor'            => 0,
            'total'             => $total,
            'scanned'           => 0,
            'found'             => 0,
            'skipped_offloaded' => 0,
            'started_at'        => $now,
            'completed_at'      => 0 === $total ? $now : '',
            'updated_at'        => $now,
        ];
        self::save_state($state);
        if ($total > 0) {
            self::schedule_next();
        }

        return self::get_state();
    }

    /**
     * Stop an active scan without discarding its last-run counters.
     *
     * @return array<string,mixed> Normalized cancelled or existing state.
     */
    public static function cancel(): array
    {
        $state = self::get_state();
        if ('running' !== $state['status']) {
            return $state;
        }

        $now = gmdate('c');
        $state['status'] = 'cancelled';
        $state['completed_at'] = $now;
        $state['updated_at'] = $now;
        unset($state['processed']);
        self::save_state($state);
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(self::CRON_HOOK);
        }
        update_option(self::LEASE_OPTION, [], false);

        return self::get_state();
    }

    /**
     * Process one batch of attachments, advance the cursor, and reschedule while
     * work remains. Safe to call directly (WP-Cron does).
     */
    public function run_batch(): void
    {
        if ('running' !== self::get_state()['status']) {
            return;
        }

        $token = bin2hex(random_bytes(16));
        if (! self::claim_lease($token)) {
            return;
        }
        try {
            $this->process_batch($token);
        } finally {
            self::release_lease($token);
        }
    }

    /**
     * Process one batch while the caller owns the cross-request scan lease.
     */
    private function process_batch(string $token): void
    {
        $state = self::get_state();
        if ('running' !== $state['status']) {
            return;
        }

        $cursor = (int) $state['cursor'];
        $ids = $this->query_batch($cursor);
        $scanned = 0;
        $found = 0;
        $skipped = 0;

        foreach ($ids as $attachment_id) {
            $attachment_id = (int) $attachment_id;
            if ($attachment_id > $cursor) {
                $cursor = $attachment_id;
            }

            $file_path = get_attached_file($attachment_id);
            if (! is_string($file_path) || '' === $file_path || ! is_file($file_path) || ! is_readable($file_path)) {
                $skipped++;
                update_post_meta($attachment_id, '_encypher_source_scan_unavailable', [
                    'reason' => 'local_file_unavailable',
                    'checked_at' => gmdate('c'),
                ]);
                continue;
            }

            $mime_type = (string) get_post_mime_type($attachment_id);
            if (self::record_local_detection($attachment_id, $file_path, $mime_type)) {
                $found++;
            }
            update_post_meta($attachment_id, '_encypher_source_scanned_at', current_time('mysql'));
            $scanned++;
        }

        if (! self::holds_lease($token) || 'running' !== self::get_state()['status']) {
            return;
        }

        $state['cursor'] = $cursor;
        $state['scanned'] += $scanned;
        $state['found'] += $found;
        $state['skipped_offloaded'] += $skipped;
        $state['updated_at'] = gmdate('c');

        $processed = (int) $state['scanned'] + (int) $state['skipped_offloaded'];
        $has_more = count($ids) >= self::BATCH_SIZE;
        if ($has_more) {
            $state['status'] = 'running';
            $state['total'] = max($processed, self::count_attachments());
        } else {
            $state['status'] = 'complete';
            $state['total'] = $processed;
            $state['completed_at'] = gmdate('c');
        }
        self::save_state($state);

        if (class_exists(Admin::class)) {
            Admin::flush_local_coverage_cache();
        }
        if ($has_more) {
            self::schedule_next();
        }
    }

    private static function claim_lease(string $token): bool
    {
        if ('' === $token) {
            return false;
        }
        $now = time();
        $raw = get_option(self::LEASE_OPTION, null);
        $current = is_array($raw) ? $raw : [];
        $holder = (string) ($current['token'] ?? '');
        $expires_at = max(0, (int) ($current['expires_at'] ?? 0));
        if ('' !== $holder && $expires_at > $now) {
            return false;
        }

        $next = ['token' => $token, 'expires_at' => $now + self::LEASE_SECONDS];
        if ((null === $raw || false === $raw) && function_exists('add_option')) {
            if (add_option(self::LEASE_OPTION, $next, '', false)) {
                return true;
            }
            $raw = get_option(self::LEASE_OPTION, null);
            $current = is_array($raw) ? $raw : [];
            if (
                '' !== (string) ($current['token'] ?? '')
                && (int) ($current['expires_at'] ?? 0) > $now
            ) {
                return false;
            }
        }

        global $wpdb;
        if (
            isset($wpdb->options)
            && method_exists($wpdb, 'update')
            && function_exists('maybe_serialize')
        ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the options API has no exact-value compare-and-swap; the serialized lease read above is the concurrency guard and the option cache is invalidated below.
            $updated = $wpdb->update(
                $wpdb->options,
                ['option_value' => maybe_serialize($next)],
                [
                    'option_name' => self::LEASE_OPTION,
                    'option_value' => maybe_serialize($raw),
                ],
                ['%s'],
                ['%s', '%s']
            );
            if (1 === $updated && function_exists('wp_cache_delete')) {
                wp_cache_delete(self::LEASE_OPTION, 'options');
            }
            return 1 === $updated;
        }

        update_option(self::LEASE_OPTION, $next, false);
        return true;
    }

    private static function holds_lease(string $token): bool
    {
        $raw = get_option(self::LEASE_OPTION, []);
        return is_array($raw)
            && '' !== $token
            && hash_equals((string) ($raw['token'] ?? ''), $token)
            && (int) ($raw['expires_at'] ?? 0) > time();
    }

    private static function release_lease(string $token): bool
    {
        $raw = get_option(self::LEASE_OPTION, []);
        if (
            ! is_array($raw)
            || '' === $token
            || ! hash_equals((string) ($raw['token'] ?? ''), $token)
        ) {
            return false;
        }

        global $wpdb;
        if (
            isset($wpdb->options)
            && method_exists($wpdb, 'delete')
            && function_exists('maybe_serialize')
        ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the options API has no conditional delete; matching the serialized lease preserves ownership and the option cache is invalidated below.
            $deleted = $wpdb->delete(
                $wpdb->options,
                [
                    'option_name' => self::LEASE_OPTION,
                    'option_value' => maybe_serialize($raw),
                ],
                ['%s', '%s']
            );
            if (1 === $deleted && function_exists('wp_cache_delete')) {
                wp_cache_delete(self::LEASE_OPTION, 'options');
            }
            return 1 === $deleted;
        }

        update_option(self::LEASE_OPTION, [], false);
        return true;
    }

    /**
     * Schedule the next batch as a single self-rescheduling event (never one
     * event per attachment), and nudge cron so progress is prompt.
     */
    private static function schedule_next(): void
    {
        if (! wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_single_event(time(), self::CRON_HOOK);
        }

        if (class_exists(Rest::class)) {
            Rest::request_cron_run();
        }
    }

    /**
     * Fetch the next page of attachment IDs strictly after the cursor, ordered
     * by ascending ID (stable against concurrent uploads).
     *
     * @return int[]
     */
    private function query_batch(int $cursor): array
    {
        $where_filter = static function (string $where) use ($cursor): string {
            global $wpdb;
            if ($cursor > 0 && isset($wpdb->posts)) {
                $where .= ' AND ' . $wpdb->posts . '.ID > ' . (int) $cursor;
            }
            return $where;
        };

        add_filter('posts_where', $where_filter);
        $query = new \WP_Query([
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => self::BATCH_SIZE,
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'cache_results'  => false,
        ]);
        remove_filter('posts_where', $where_filter);

        $ids = is_array($query->posts) ? $query->posts : [];
        return array_map('intval', $ids);
    }

    /**
     * Total attachment count, used for the progress denominator.
     */
    public static function count_attachments(): int
    {
        $query = new \WP_Query([
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'no_found_rows'  => false,
        ]);

        return (int) $query->found_posts;
    }

    // =========================================================================
    // Shared source-provenance meta writers (single convention)
    // =========================================================================

    /**
     * Whether a verified upload snapshot must no longer follow the mutable file.
     *
     * Once Encypher signing starts, the attachment bytes become a child asset.
     * The source metadata must keep describing the verified parent ingredient.
     */
    public static function source_snapshot_is_locked(int $attachment_id): bool
    {
        $source_valid = get_post_meta($attachment_id, '_encypher_source_c2pa_valid', true);
        if (true !== $source_valid && 1 !== $source_valid && '1' !== $source_valid) {
            return false;
        }
        if (get_post_meta($attachment_id, '_encypher_signing_in_progress', true)) {
            return true;
        }

        $status = (string) get_post_meta($attachment_id, '_encypher_provenance_status', true);
        return in_array($status, ['signed', 'verified', 'c2pa_protected', 'c2pa_verified'], true);
    }

    /**
     * Run a local-only C2PA presence scan for retroactive inspection.
     * Fenced upload inspection commits the same source metadata through
     * store_source_provenance_meta() after checking its captured identity.
     *
     * @return bool True when a C2PA manifest was detected.
     */
    public static function record_local_detection(int $attachment_id, string $file_path, ?string $mime_type): bool
    {
        $unavailable = get_post_meta($attachment_id, '_encypher_source_scan_unavailable', true);
        if (
            is_array($unavailable)
            && 'local_file_unavailable' === ($unavailable['reason'] ?? '')
            && is_file($file_path)
            && is_readable($file_path)
        ) {
            delete_post_meta($attachment_id, '_encypher_source_scan_unavailable');
        }
        if (self::source_snapshot_is_locked($attachment_id)) {
            return true;
        }
        $detection = C2paDetector::detect($file_path, $mime_type);
        if (empty($detection['detected'])) {
            return false;
        }

        self::store_source_provenance_meta($attachment_id, [
            'detected'    => true,
            'valid'       => false,
            'media_type'  => '',
            'format'      => $detection['format'] ?? strtolower((string) $mime_type),
            'signer'      => (string) ($detection['claim_generator'] ?? ''),
            'signed_at'   => '',
            'instance_id' => '',
            'reason_code' => '',
            'source'      => 'local',
        ], $detection);

        return true;
    }

    /**
     * Project only source-attribution fields emitted by known verification
     * producers. The full upstream payload remains unchanged in details.
     *
     * @param array<string,mixed> $result Normalized verification result.
     * @param array<string,mixed> $summary Friendly verifier summary.
     * @return array<string,mixed>
     */
    private static function source_intake_summary(array $result, array $summary): array
    {
        $credits = [];
        $sources = [];
        self::append_source_fact($credits, $summary['credit_line'] ?? null);
        self::append_source_fact($sources, $summary['source'] ?? null);

        foreach (self::source_metadata_payloads($result) as $payload) {
            // The live CAWG metadata producer emits this exact JSON-LD key.
            self::append_source_fact($credits, $payload['schema:creditText'] ?? null);
        }

        if ([] !== $credits) {
            $summary['credit_lines'] = array_values($credits);
            if (1 === count($credits)) {
                $summary['credit_line'] = $credits[0];
            } else {
                unset($summary['credit_line']);
            }
        }
        if ([] !== $sources) {
            $summary['sources'] = array_values($sources);
            if (1 === count($sources)) {
                $summary['source'] = $sources[0];
            } else {
                unset($summary['source']);
            }
        }
        return $summary;
    }

    /**
     * Return known cawg.metadata/c2pa.metadata payloads from the live verifier
     * response shapes. No signing identity field is an attribution source.
     *
     * @param array<string,mixed> $result
     * @return list<array<string,mixed>>
     */
    private static function source_metadata_payloads(array $result): array
    {
        $details = isset($result['details']) && is_array($result['details']) ? $result['details'] : [];
        $payloads = [];
        $reported = $details['cawg_signals']['metadata']['payload'] ?? null;
        if (is_array($reported)) {
            $payloads[] = $reported;
        }

        $store = isset($details['c2pa_manifest']) && is_array($details['c2pa_manifest'])
            ? $details['c2pa_manifest']
            : [];
        $label = is_string($store['active_manifest'] ?? null) ? $store['active_manifest'] : '';
        $manifests = isset($store['manifests']) && is_array($store['manifests']) ? $store['manifests'] : [];
        $active = '' !== $label && isset($manifests[$label]) && is_array($manifests[$label])
            ? $manifests[$label]
            : [];
        $assertions = isset($active['assertions']) && is_array($active['assertions']) ? $active['assertions'] : [];
        foreach ($assertions as $assertion) {
            if (! is_array($assertion)) {
                continue;
            }
            $assertion_label = (string) ($assertion['label'] ?? '');
            if (! in_array($assertion_label, ['cawg.metadata', 'c2pa.metadata'], true)) {
                continue;
            }
            $data = $assertion['data'] ?? null;
            if (is_array($data)) {
                $payloads[] = $data;
            }
        }
        return $payloads;
    }

    /** @param list<string> $values */
    private static function append_source_fact(array &$values, $candidate): void
    {
        if (! is_string($candidate)) {
            return;
        }
        $value = sanitize_text_field($candidate);
        if ('' === $value) {
            return;
        }
        $value = function_exists('mb_substr') ? mb_substr($value, 0, 255) : substr($value, 0, 255);
        if (! in_array($value, $values, true)) {
            $values[] = $value;
        }
    }

    /**
     * Persist source-provenance detection meta for an attachment. The single
     * writer for these keys (provisional local scan AND authoritative API
     * verification both route here).
     *
     * @param int                 $attachment_id Attachment post ID.
     * @param array<string,mixed> $result        Normalized detection result.
     * @param array<string,mixed> $summary       Fallback payload for provisional local scans.
     */
    public static function store_source_provenance_meta(int $attachment_id, array $result, array $summary): void
    {
        $verified = true === ($result['valid'] ?? false)
            || 1 === ($result['valid'] ?? false)
            || '1' === ($result['valid'] ?? false);
        delete_post_meta($attachment_id, '_encypher_source_scan_unavailable');
        update_post_meta($attachment_id, '_encypher_source_has_c2pa', true);
        update_post_meta($attachment_id, '_encypher_source_c2pa_detected_at', current_time('mysql'));
        update_post_meta($attachment_id, '_encypher_source_c2pa_format', (string) (($result['media_type'] ?? '') !== '' ? $result['media_type'] : ($result['format'] ?? '')));
        update_post_meta($attachment_id, '_encypher_source_c2pa_valid', $verified);
        update_post_meta($attachment_id, '_encypher_source_c2pa_signer', (string) ($result['signer'] ?? ''));
        update_post_meta($attachment_id, '_encypher_source_c2pa_instance_id', (string) ($result['instance_id'] ?? ''));
        update_post_meta($attachment_id, '_encypher_source_c2pa_method', (string) ($result['source'] ?? ''));

        $source_summary = isset($result['summary']) && is_array($result['summary'])
            ? $result['summary']
            : $summary;
        $stored_summary = self::redact_secrets(
            self::source_intake_summary($result, $source_summary)
        );
        $details = self::redact_secrets(
            isset($result['details']) && is_array($result['details']) ? $result['details'] : $summary
        );
        $rights = self::redact_secrets(
            isset($result['rights']) && is_array($result['rights']) ? $result['rights'] : null
        );
        update_post_meta($attachment_id, '_encypher_source_c2pa_summary', wp_slash(wp_json_encode($stored_summary)));
        update_post_meta($attachment_id, '_encypher_source_c2pa_details', wp_slash(wp_json_encode($details)));
        if ($rights !== null && ! empty($rights)) {
            update_post_meta($attachment_id, '_encypher_source_c2pa_rights', wp_slash(wp_json_encode($rights)));
        } else {
            delete_post_meta($attachment_id, '_encypher_source_c2pa_rights');
        }
        if ($verified && class_exists(VipMediaDelivery::class)) {
            VipMediaDelivery::mark_verified_eligible($attachment_id);
        }
    }

    /** @param mixed $value @return mixed */
    private static function redact_secrets($value, string $key = '')
    {
        $secret_keys = ['api_key', 'apikey', 'authorization', 'credential', 'password', 'secret', 'token'];
        if (in_array(strtolower($key), $secret_keys, true)) {
            return '[redacted]';
        }
        if (is_array($value)) {
            $clean = [];
            foreach ($value as $child_key => $child_value) {
                $clean[$child_key] = self::redact_secrets($child_value, is_string($child_key) ? $child_key : '');
            }
            return $clean;
        }
        if (! is_string($value)) {
            return $value;
        }
        $value = preg_replace('/(authorization\s*:\s*bearer\s+)[^\s,;]+/iu', '$1[redacted]', $value) ?? '';
        $value = preg_replace('/((?:api[_ -]?key|authorization|token|secret|password|credential)"?\s*[:=]\s*"?)[^"\s,;}]+/iu', '$1[redacted]', $value) ?? '';
        return preg_replace('/\b(?:sk|pk|enc)_[A-Za-z0-9_-]{8,}\b/u', '[redacted]', $value) ?? '';
    }

    // =========================================================================
    // Shared media-coverage predicates (card + list filter + attachment UI)
    // =========================================================================

    /**
     * Classify a single attachment into the provenance bucket used by the
     * coverage card and the list filter.
     *
     * @return string 'carries' | 'none' | 'unavailable' | 'unscanned'
     */
    public static function source_bucket_for_attachment(int $attachment_id): string
    {
        $status = (string) get_post_meta($attachment_id, '_encypher_provenance_status', true);
        if (
            '' !== (string) get_post_meta($attachment_id, '_encypher_source_has_c2pa', true)
            || '' !== (string) get_post_meta($attachment_id, '_encypher_signed_at', true)
            || in_array($status, VipMediaDelivery::PROVENANCE_STATUSES, true)
        ) {
            return 'carries';
        }
        if (! empty(get_post_meta($attachment_id, '_encypher_source_scan_unavailable', true))) {
            return 'unavailable';
        }
        foreach (['_encypher_source_scanned_at', '_encypher_source_file_hash'] as $key) {
            if ('' !== (string) get_post_meta($attachment_id, $key, true)) {
                return 'none';
            }
        }
        return 'unscanned';
    }

    /**
     * Query fragment matching imported provenance or Encypher-signed media.
     *
     * @return array<int|string,mixed>
     */
    private static function carries_provenance_meta_query(): array
    {
        return [
            'relation' => 'OR',
            ['key' => '_encypher_source_has_c2pa', 'compare' => 'EXISTS'],
            ['key' => '_encypher_signed_at', 'compare' => 'EXISTS'],
            [
                'key' => '_encypher_provenance_status',
                'value' => VipMediaDelivery::PROVENANCE_STATUSES,
                'compare' => 'IN',
            ],
        ];
    }

    /**
     * Query fragment excluding every provenance-bearing media state.
     *
     * @return array<int|string,mixed>
     */
    private static function lacks_provenance_meta_query(): array
    {
        return [
            'relation' => 'AND',
            ['key' => '_encypher_source_has_c2pa', 'compare' => 'NOT EXISTS'],
            ['key' => '_encypher_signed_at', 'compare' => 'NOT EXISTS'],
            [
                'relation' => 'OR',
                ['key' => '_encypher_provenance_status', 'compare' => 'NOT EXISTS'],
                [
                    'key' => '_encypher_provenance_status',
                    'value' => VipMediaDelivery::PROVENANCE_STATUSES,
                    'compare' => 'NOT IN',
                ],
            ],
        ];
    }

    /**
     * WP_Query meta_query fragment for a media coverage/filter bucket. Derived
     * from the same provenance predicate as {@see source_bucket_for_attachment()}
     * so the card counts, the list filter, and the per-attachment UI agree.
     *
     * @param string $bucket 'carries' | 'none' | 'unavailable' | 'unscanned'
     * @return array<int|string,mixed>
     */
    public static function media_meta_query(string $bucket): array
    {
        $scanned_exists = [
            'relation' => 'OR',
            ['key' => '_encypher_source_scanned_at', 'compare' => 'EXISTS'],
            ['key' => '_encypher_source_file_hash', 'compare' => 'EXISTS'],
        ];
        $scanned_absent = ['relation' => 'AND'];
        foreach (self::SCANNED_MARKER_KEYS as $key) {
            $scanned_absent[] = ['key' => $key, 'compare' => 'NOT EXISTS'];
        }

        if ('carries' === $bucket) {
            return self::carries_provenance_meta_query();
        }

        if ('unavailable' === $bucket) {
            return [
                'relation' => 'AND',
                self::lacks_provenance_meta_query(),
                ['key' => '_encypher_source_scan_unavailable', 'compare' => 'EXISTS'],
            ];
        }

        if ('none' === $bucket) {
            return [
                'relation' => 'AND',
                self::lacks_provenance_meta_query(),
                ['key' => '_encypher_source_scan_unavailable', 'compare' => 'NOT EXISTS'],
                $scanned_exists,
            ];
        }

        // unscanned
        return [
            'relation' => 'AND',
            self::lacks_provenance_meta_query(),
            $scanned_absent,
        ];
    }
}

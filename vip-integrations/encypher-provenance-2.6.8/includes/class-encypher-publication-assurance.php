<?php
/**
 * Protected publication, cancellation, live delivery checks, and receipts.
 *
 * Publication assurance is its own status dimension. A held publication owns a
 * `publication_generation`. Terminal commit and operator cancellation compete
 * through a compare-and-swap on the assurance postmeta row; generation-named
 * option rows are a legacy fallback. Exactly one wins: a late signing response
 * cannot publish after cancellation, and cancellation cannot undo a commit.
 *
 * The post row is the only owner of the delivered bytes. During a protected
 * update the row carries all eight prior signed post fields for the whole held
 * window, and the candidate lives in this class's state meta until
 * signing commits the exact generation that covers it. Nothing releases until
 * that generation is confirmed, so unsigned candidate bytes are never public.
 * A retained row stays published at its prior signed dates even when the
 * candidate requests a future publication. Release writes the candidate's
 * dates and resolves its requested schedule then: future before it is due,
 * publish afterward. The committed released_status is durable recovery input.
 *
 * Live-delivery checks for publicly readable posts match an invariant marker
 * that binds the post id and committed signing generation on one element. The
 * marker renders independently of the optional reader badge. Password-gated
 * posts remain signed, operator-only evidence and are never probed anonymously.
 *
 * Durable evidence lives in {@see PublicationEventLog}, not post meta, so it
 * survives post deletion, is not capped, and is paged and hash-chained.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if (! defined('ABSPATH')) {
    exit;
}
if (! class_exists(Multisite::class, false)) {
    require_once __DIR__ . '/class-encypher-multisite.php';
}
if (! class_exists(EditorialMetadata::class, false)) {
    require_once __DIR__ . '/class-encypher-editorial-metadata.php';
}
if (! class_exists(ProvenanceCarrier::class, false)) {
    require_once __DIR__ . '/class-encypher-provenance-carrier.php';
}
require_once __DIR__ . '/class-encypher-runtime-config.php';
if (! class_exists(CoverageProjection::class, false)) {
    require_once __DIR__ . '/class-encypher-coverage-projection.php';
}
if (! class_exists(OptionLock::class, false)) {
    require_once __DIR__ . '/class-encypher-option-lock.php';
}

final class PublicationAssurance
{
    private const STATE_META = '_encypher_publication_assurance';
    private const LIVE_HOOK = 'encypher_live_delivery_verify';
    private const MAX_LIVE_ATTEMPTS = 4;

    /**
     * A live check the verifier could not answer (`encypher_check_unavailable`:
     * rate limited, unreachable, breaker open) decides nothing. It is asked
     * again at the same attempt after LIVE_DEFER_BASE seconds, doubling to
     * LIVE_DEFER_CAP, never sooner than the verifier's retry_after, at most
     * the runtime `live_check_max_deferrals` times in a row (ten by default,
     * about five hours; see RuntimeConfig).
     */
    private const LIVE_DEFER_BASE = 60;
    private const LIVE_DEFER_CAP = 3600;

    /** State fields a deferred live check records; any conclusion removes them. */
    private const LIVE_DEFERRAL_FIELDS = [
        'live_deferrals',
        'live_deferred_reason',
        'live_deferred_error',
        'live_deferred_until',
        'live_deferral_exhausted',
        'live_deferral_exhausted_at',
    ];

    /** HTTP answers from the site's own page that mean "busy, ask again". */
    private const LIVE_PAGE_BUSY_STATUSES = [429, 502, 503, 504];

    /**
     * Live-check reasons that say the public page did not carry this
     * signature. Any other recorded reason means the check could not finish.
     */
    private const FAILED_LIVE_CHECK_REASONS = [
        'public_generation_unknown',
        'public_generation_stale',
        'public_provenance_missing',
        'public_signed_media_missing',
        'public_integrity_invalid',
        'public_page_unmarked',
    ];

    /**
     * Pages of a paginated article one live check run fetches and verifies.
     * The rest are checked by a run scheduled at the same attempt, which
     * resumes where this one stopped (the state's `live_pages_progress`).
     */
    private const LIVE_PAGES_PER_RUN = 10;

    /** Seconds between the runs of one paginated live check. */
    private const LIVE_PAGES_RESUME_DELAY = 30;

    /** Legacy outcome options are migrated to the existing assurance row. */
    private const OUTCOME_OPTION_PREFIX = 'encypher_publication_outcome_';

    public const OUTCOME_COMMITTED = 'committed';
    public const OUTCOME_CANCELLED = 'cancelled';
    public const OUTCOME_BYPASSED = 'bypassed';
    private const OUTCOME_FAILED = 'failed';

    /** Receipt access policy states. */
    public const RECEIPT_PUBLIC = 'public';
    public const RECEIPT_OPERATOR_ONLY = 'operator_only';
    public const RECEIPT_UNAVAILABLE = 'unavailable';

    /** States whose publication is held and whose commit is still pending. */
    private const HELD_STATES = ['preparing', 'preparing_update'];

    /** States in which the candidate is not yet the public generation. */
    private const PENDING_STATES = ['preparing', 'preparing_update', 'signed_scheduled'];

    /** States an operator may cancel. */
    private const CANCELLABLE_STATES = ['preparing', 'preparing_update', 'signing_failed'];

    /**
     * Generation-owned projections replaced by a successful signer. A held
     * public update snapshots this set so remote verification failure or an
     * operator cancellation restores one coherent prior generation.
     */
    private const GENERATION_META_KEYS = [
        '_encypher_marked',
        '_encypher_provenance_status',
        '_encypher_provenance_signature',
        '_encypher_provenance_canonical_hash',
        '_encypher_provenance_declaration_digest',
        '_encypher_provenance_cached_content_hash',
        '_encypher_provenance_document_id',
        '_encypher_provenance_verification_url',
        '_encypher_provenance_total_sentences',
        '_encypher_provenance_last_signed',
        '_encypher_manifest_id',
        '_encypher_marked_date',
        '_encypher_provenance_signing_mode',
        ProvenanceCarrier::META_KEY,
        '_encypher_provenance_instance_id',
        '_encypher_signed_rights_evidence',
        '_encypher_rights_evidence_id',
        '_encypher_rights_resolution_url',
        '_encypher_applied_rights',
        '_encypher_rights_profile_version',
        '_encypher_provenance_signing_profile_id',
        '_encypher_action_type',
        '_encypher_provenance_sentence_segments',
        '_encypher_needs_marking',
        '_encypher_provenance_verification',
        '_encypher_consecutive_failures',
        '_encypher_sign_errors',
        '_encypher_last_sign_error',
        '_encypher_signed_text',
        '_encypher_signed_source_text',
        '_encypher_signed_editorial_ninjs',
        EditorialMetadata::SIGNED_BINDING_META_KEY,
        '_encypher_signed_reader_display_policy',
        '_encypher_signed_media_metadata',
        '_encypher_signed_package_generation',
        // Owned by SignedDelivery::PAGES_META.
        '_encypher_signed_pages',
        // Owned by PublisherPublication::SIGNED_SOURCE_TYPE_META.
        '_encypher_signed_digital_source_type',
        '_encypher_editor_review_reference',
        '_encypher_signing_method',
        '_encypher_composite_manifest_instance_id',
        '_encypher_composite_manifest_hash',
        '_encypher_composite_ingredient_count',
        '_encypher_parent_manifest_uri',
        '_encypher_manifest_url',
        '_encypher_compound_content_version',
        '_encypher_text_embedding_status',
        '_encypher_text_embedding_checked_at',
        '_encypher_provenance_generation',
        // Owned by Rest::INPUT_FINGERPRINT_META_KEY: the title, author, URL
        // and dates the committed generation binds. Restored with it.
        '_encypher_provenance_input_fingerprint',
    ];

    /**
     * Post meta indexing a live check owed by the assurance state. Its value
     * is `<attention timestamp>:<work token>`; the state's `live_intent`
     * owns the work and this row only makes it discoverable in bounded,
     * oldest-first batches without scanning every assurance row.
     */
    private const LIVE_MARKER_META = '_encypher_live_check_due';

    /** Seconds one live-check run owns its claimed work before takeover. */
    private const LIVE_LEASE_SECONDS = 300;

    /**
     * Seconds after an accepted event's due time before recovery looks
     * again, so a lost event is rescheduled without polling every minute.
     */
    private const LIVE_REPAIR_GRACE = 600;

    /** Seconds before recovery retries an event the scheduler refused. */
    private const LIVE_SCHEDULE_RETRY = 60;

    /** Owed live checks one recovery pass examines. */
    private const LIVE_REPAIR_BATCH = 20;

    private Rest $rest;

    /**
     * One frame per post insertion in flight, innermost last. A REST frame
     * is opened by the controller's prepared insertion and carries its
     * taxonomy and emergency intent; every native wp_insert_post() call gets
     * its own frame. The admission decided for a frame is bound to the
     * actual post id at `wp_insert_post` and consumed once by
     * `wp_after_insert_post`.
     *
     * @var list<array<string,mixed>>
     */
    private static array $frames = [];
    /** @var array<int,list<array<string,mixed>>> Admissions awaiting completion, innermost last. */
    private static array $bound = [];
    /** @var array<int,bool> Posts whose desk-exit publication is being restored. */
    private static array $scope_releases = [];
    /** @var array<int,string> Direct publications being re-saved through admission, with the status they left. */
    private static array $direct_publications = [];
    /** @var array<int,bool> Saves whose automatic-signing decision already ran. */
    private static array $automatic_signing_decided = [];
    /**
     * Lifecycle announcements this class is emitting for its own storage-
     * fenced writes, innermost last. Each names the exact post object it
     * announces; a callback is that announcement only when it receives that
     * very object. A genuine save nested inside those callbacks, of this or
     * any other post, builds its own post object and is decided normally.
     *
     * @var array<int,array{post_id:int,post:object,depth:int}>
     */
    private static array $synthetic_lifecycles = [];
    private static string $verified_emergency_reason = '';

    public function __construct(Rest $rest)
    {
        $this->rest = $rest;
    }

    public function register_hooks(): void
    {
        add_filter('wp_insert_post_data', [$this, 'protect_publication'], 8, 4);
        add_action('wp_after_insert_post', [$this, 'after_insert'], 20, 4);
        add_action('transition_post_status', [$this, 'after_status_transition'], 30, 3);
        add_action('encypher_signing_completed', [$this, 'release_after_signing'], 10, 2);
        add_action('encypher_signing_failed', [$this, 'record_signing_failure'], 10, 3);
        add_action(self::LIVE_HOOK, [$this, 'verify_live_delivery'], 10, 5);
        // No `the_content` or `the_title` filter: `protect_publication` writes
        // the prior signed title, excerpt, and body into the post row itself,
        // so the row is the last signed value for the whole held window and is
        // the single owner of the delivered bytes. A second copy served through
        // a content filter could only ever disagree with it, and did: a nested
        // reusable-block, embed, or secondary-loop pass reaches `the_content`
        // with the outer article still set as the global post, so the outer
        // held body was served as the inner content.
        add_filter('display_post_states', [$this, 'display_post_state'], 10, 2);
        add_filter('wp_prepare_revision_for_js', [$this, 'prepare_revision_for_js'], 10, 3);
        add_action('wp_restore_post_revision', [$this, 'after_revision_restore'], 10, 2);
        add_action('add_meta_boxes', [$this, 'register_emergency_metabox'], 10, 2);
        add_action('init', [$this, 'register_routes']);
        add_filter('query_vars', [$this, 'query_vars']);
        add_action('template_redirect', [$this, 'render_receipt']);
        add_action('rest_api_init', [$this, 'register_rest_frames'], PHP_INT_MAX);
        add_filter('rest_endpoints', [$this, 'emergency_rest_arguments']);
        add_filter('rest_request_after_callbacks', [$this, 'close_rest_frames'], PHP_INT_MAX, 3);
        add_action('wp_insert_post', [$this, 'bind_insert_frame'], PHP_INT_MIN, 3);
        // Before core's check_and_publish_future_post() (priority 10), which
        // publishes through wp_publish_post() without wp_insert_post_data.
        add_action('publish_future_post', [$this, 'admit_scheduled_publication'], 9, 1);
        // A held update keeps the `%category%` its prior signature binds;
        // only a candidate's own resolution reads its categories. The pin
        // covers get_permalink() calls only, in both of core's category
        // branches, and no other read of the post's terms.
        add_filter('pre_post_link', [self::class, 'open_permalink_pin'], PHP_INT_MAX, 3);
        add_filter('post_link', [self::class, 'close_permalink_pin'], PHP_INT_MIN, 3);
        add_filter('get_the_terms', [self::class, 'pinned_url_terms'], PHP_INT_MIN, 3);
        add_action('set_object_terms', [$this, 'restore_retained_relations'], PHP_INT_MIN, 4);
        add_action('template_redirect', [$this, 'redirect_held_category_alias'], 9, 0);
        // Live-check recovery runs on the recurring worker and a permitted
        // admin bootstrap, independent of the signing pause. Readers never.
        add_action(SigningQueue::WORKER_HOOK, [self::class, 'repair_live_checks'], 20, 0);
        add_action('admin_init', [self::class, 'repair_live_checks'], 20, 0);
        add_action('admin_init', [self::class, 'migrate_legacy_outcomes_on_admin'], 10, 0);
        add_action(SigningQueue::WORKER_HOOK, [self::class, 'migrate_legacy_outcomes']);
        add_action('deleted_post', [self::class, 'migrate_legacy_outcomes']);
        // A one-time, bounded upgrade pass; never on request traffic.
        add_action(SigningQueue::WORKER_HOOK, [$this, 'recover_unsnapshotted_holds'], 20, 0);
    }

    /**
     * Whether an admitted insertion of this post has not completed yet. Its
     * completion rechecks committed coverage once the row, terms and meta
     * are saved, and holds a protected article the signature no longer
     * covers, so meta written during the save is decided there.
     */
    public static function save_in_progress(int $post_id): bool
    {
        if ($post_id < 1) {
            return false;
        }
        if (! empty(self::$bound[$post_id])) {
            return true;
        }
        foreach (self::$frames as $frame) {
            if (! empty($frame['entered']) && ((int) $frame['post_id'] === $post_id || (int) $frame['bound'] === $post_id)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Core functions that write or announce a genuine post lifecycle change.
     * One of them running inside a synthetic announcement is a nested save,
     * whatever object it was handed.
     */
    private const GENUINE_LIFECYCLE_CALLS = [
        'wp_insert_post',
        'wp_publish_post',
        'wp_transition_post_status',
        'wp_trash_post',
        'wp_untrash_post',
    ];

    /**
     * Whether this callback is receiving one of this plugin's own synthetic
     * lifecycle announcements: the exact post object an active
     * {@see run_synthetic_lifecycle()} emits for that post id, delivered by
     * that announcement itself. A nested wp_insert_post() or
     * wp_update_post() loads a fresh object. A nested wp_publish_post() or
     * wp_transition_post_status() handed the announced object itself is a
     * core call running inside the announcement, and is never matched.
     *
     * @param mixed $post
     */
    public static function is_synthetic_lifecycle(int $post_id, $post): bool
    {
        if ($post_id < 1 || ! is_object($post)) {
            return false;
        }
        foreach (self::$synthetic_lifecycles as $operation) {
            if ($post_id !== $operation['post_id'] || $post !== $operation['post']) {
                continue;
            }
            $calls = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- call identity, not debugging; arguments are not captured.
            $total = count($calls);
            foreach ($calls as $index => $call) {
                if (
                    $total - $index > $operation['depth']
                    && ! isset($call['class'])
                    && in_array((string) ($call['function'] ?? ''), self::GENUINE_LIFECYCLE_CALLS, true)
                ) {
                    return false;
                }
            }
            return true;
        }
        return false;
    }

    /**
     * Whether any synthetic lifecycle announcement is running on this stack.
     * For recursion avoidance only (queue nested work instead of signing it
     * inline); it never exempts a save from protection.
     */
    public static function has_synthetic_lifecycle(): bool
    {
        return [] !== self::$synthetic_lifecycles;
    }

    /**
     * Announce a storage-fenced write of $post_id through WordPress
     * lifecycle hooks. $emit receives a private copy of $post_after and must
     * pass exactly that copy to every hook it fires, with do_action()
     * directly (never through a core lifecycle function, which is a genuine
     * save by definition). The copy is registered as this announcement
     * until $emit returns. A copy, so no object a cache or a nested save
     * hands out can ever be mistaken for it. Nestable.
     *
     * @param object                $post_after The announced post row.
     * @param callable(object):void $emit
     */
    public static function run_synthetic_lifecycle(int $post_id, object $post_after, callable $emit): void
    {
        $announced = clone $post_after;
        self::$synthetic_lifecycles[] = [
            'post_id' => $post_id,
            'post' => $announced,
            // This frame's depth: calls running inside the announcement are deeper.
            'depth' => count(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- call identity, not debugging; arguments are not captured.
        ];
        $index = array_key_last(self::$synthetic_lifecycles);
        try {
            $emit($announced);
        } finally {
            unset(self::$synthetic_lifecycles[$index]);
        }
    }

    /**
     * Whether this save's automatic-signing decision was already made by the
     * nested save that restored a protected-desk exit. Answered once, so the
     * outer save's barrier skips and the next save is decided normally.
     */
    public static function automatic_signing_decided(int $post_id): bool
    {
        if (empty(self::$automatic_signing_decided[$post_id])) {
            return false;
        }
        unset(self::$automatic_signing_decided[$post_id]);
        return true;
    }

    /**
     * The publication generation currently recorded for a post, or ''.
     *
     * One post-meta read, cheap enough for a front-end render that wants to
     * stamp the delivered document with the generation it is serving.
     */
    public static function publication_generation(int $post_id): string
    {
        if ($post_id <= 0) {
            return '';
        }
        $state = get_post_meta($post_id, self::STATE_META, true);
        return is_array($state) ? (string) ($state['publication_generation'] ?? '') : '';
    }

    /** @return array<string,array{exists:bool,value:mixed}> */
    private static function capture_generation_meta(int $post_id): array
    {
        $snapshot = [];
        foreach (self::GENERATION_META_KEYS as $meta_key) {
            $value = get_post_meta($post_id, $meta_key, true);
            $exists = function_exists('metadata_exists')
                ? metadata_exists('post', $post_id, $meta_key)
                : '' !== $value;
            $snapshot[$meta_key] = [
                'exists' => $exists,
                'value' => $value,
            ];
        }
        return $snapshot;
    }

    /**
     * Write or delete one generation projection only while the exact assurance
     * row still owns the rollback. The state join and projection mutation are
     * one database statement, so a newer hold cannot cross the boundary.
     *
     * @param mixed               $value
     * @param array<string,mixed> $state
     */
    private static function write_generation_meta_if_state(
        int $post_id,
        string $meta_key,
        bool $exists,
        $value,
        array $state
    ): bool {
        global $wpdb;

        if (
            ! in_array($meta_key, self::GENERATION_META_KEYS, true)
            || ! isset($wpdb->postmeta)
            || ! is_string($wpdb->postmeta)
            || '' === $wpdb->postmeta
            || ! is_callable([$wpdb, 'prepare'])
            || ! is_callable([$wpdb, 'query'])
        ) {
            return false;
        }
        $serialized_state = function_exists('maybe_serialize')
            ? maybe_serialize($state)
            : serialize($state); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- standalone fallback serializes plugin-owned assurance state only.
        $serialized_value = function_exists('maybe_serialize')
            ? maybe_serialize($value)
            : (is_array($value) || is_object($value) ? serialize($value) : (string) $value); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- standalone fallback mirrors WordPress meta serialization.
        $state_key = self::STATE_META;
        do_action('encypher_generation_restore_checkpoint', $meta_key, $post_id, $state);

        if (! $exists) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- wpdb owns the table name; the exact assurance row predicates this delete.
            $changed = $wpdb->query($wpdb->prepare(
                "DELETE terminal FROM {$wpdb->postmeta} terminal
                 INNER JOIN {$wpdb->postmeta} expected_assurance
                    ON expected_assurance.post_id = terminal.post_id
                   AND expected_assurance.meta_key = %s
                   AND BINARY expected_assurance.meta_value = BINARY %s
                 LEFT JOIN {$wpdb->postmeta} conflicting_assurance
                    ON conflicting_assurance.post_id = terminal.post_id
                   AND conflicting_assurance.meta_key = %s
                   AND BINARY conflicting_assurance.meta_value <> BINARY %s
                 WHERE terminal.post_id = %d
                   AND terminal.meta_key = %s
                   AND conflicting_assurance.meta_id IS NULL
                 /* encypher-generation-restore-delete */",
                $state_key,
                $serialized_state,
                $state_key,
                $serialized_state,
                $post_id,
                $meta_key
            ));
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- wpdb owns the table name; the exact assurance row predicates this update.
            $changed = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->postmeta} terminal
                 INNER JOIN {$wpdb->postmeta} expected_assurance
                    ON expected_assurance.post_id = terminal.post_id
                   AND expected_assurance.meta_key = %s
                   AND BINARY expected_assurance.meta_value = BINARY %s
                 LEFT JOIN {$wpdb->postmeta} conflicting_assurance
                    ON conflicting_assurance.post_id = terminal.post_id
                   AND conflicting_assurance.meta_key = %s
                   AND BINARY conflicting_assurance.meta_value <> BINARY %s
                 SET terminal.meta_value = %s
                 WHERE terminal.post_id = %d
                   AND terminal.meta_key = %s
                   AND conflicting_assurance.meta_id IS NULL
                 /* encypher-generation-restore-update */",
                $state_key,
                $serialized_state,
                $state_key,
                $serialized_state,
                $serialized_value,
                $post_id,
                $meta_key
            ));
            if (0 === (int) $changed) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- same exact-state boundary; NOT EXISTS prevents duplicate projection rows.
                $changed = $wpdb->query($wpdb->prepare(
                    "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value)
                     SELECT DISTINCT %d, %s, %s
                     FROM {$wpdb->postmeta} expected_assurance
                     LEFT JOIN {$wpdb->postmeta} conflicting_assurance
                        ON conflicting_assurance.post_id = expected_assurance.post_id
                       AND conflicting_assurance.meta_key = %s
                       AND BINARY conflicting_assurance.meta_value <> BINARY %s
                     WHERE expected_assurance.post_id = %d
                       AND expected_assurance.meta_key = %s
                       AND BINARY expected_assurance.meta_value = BINARY %s
                       AND conflicting_assurance.meta_id IS NULL
                       AND NOT EXISTS (
                           SELECT 1 FROM {$wpdb->postmeta} existing
                           WHERE existing.post_id = %d AND existing.meta_key = %s
                       )
                     /* encypher-generation-restore-insert */",
                    $post_id,
                    $meta_key,
                    $serialized_value,
                    $state_key,
                    $serialized_state,
                    $post_id,
                    $state_key,
                    $serialized_state,
                    $post_id,
                    $meta_key
                ));
            }
        }
        if (is_numeric($changed) && (int) $changed > 0) {
            CoverageProjection::mark_dirty($post_id);
        }
        if (false === $changed) {
            return false;
        }
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'post_meta');
        }
        return $state === get_post_meta($post_id, self::STATE_META, true);
    }

    /**
     * Restore only while the full assurance state still belongs to the caller.
     *
     * @param array<string,mixed> $state
     */
    private static function restore_generation_meta(int $post_id, array $state): bool
    {
        $snapshot = is_array($state['held_generation_meta'] ?? null)
            ? $state['held_generation_meta']
            : [];
        if ([] === $snapshot) {
            return false;
        }
        $restored = false;
        foreach ($snapshot as $meta_key => $entry) {
            if (
                ! is_string($meta_key)
                || ! is_array($entry)
                || ! array_key_exists('exists', $entry)
                || ! array_key_exists('value', $entry)
                || ! self::write_generation_meta_if_state(
                    $post_id,
                    $meta_key,
                    ! empty($entry['exists']),
                    $entry['value'],
                    $state
                )
            ) {
                return false;
            }
            $restored = true;
        }
        return $restored;
    }

    /**
     * Update public post fields only while the exact assurance state owns them
     * and, when $expected_row is given, only while the row still carries
     * exactly those column values. With an expected row the write succeeds
     * on a changing write the fence matched, or, when nothing changed, only
     * as a true no-op: the row read fresh equals both the expected row and
     * every written value. A statement the fence refused is a failure.
     *
     * @param array<string,string> $fields
     * @param array<string,mixed>  $state
     * @param array<string,string> $expected_row Column => exact value.
     */
    private static function write_post_if_state(int $post_id, array $fields, array $state, array $expected_row = []): bool
    {
        global $wpdb;

        $columns = [
            'post_status' => 'post_status',
            'post_title' => 'post_title',
            'post_excerpt' => 'post_excerpt',
            'post_content' => 'post_content',
            'post_author' => 'post_author',
            'post_name' => 'post_name',
            'post_parent' => 'post_parent',
            'post_date' => 'post_date',
            'post_date_gmt' => 'post_date_gmt',
            'post_modified' => 'post_modified',
            'post_modified_gmt' => 'post_modified_gmt',
        ];
        $set = [];
        $field_values = [];
        foreach ($fields as $field => $value) {
            if (! isset($columns[$field])) {
                return false;
            }
            $set[] = 'target.' . $columns[$field] . ' = %s';
            $field_values[] = (string) $value;
        }
        $fence = '';
        $fence_values = [];
        foreach ($expected_row as $field => $value) {
            if (! isset($columns[$field])) {
                return false;
            }
            $fence .= "\n               AND BINARY target." . $columns[$field] . ' = BINARY %s';
            $fence_values[] = (string) $value;
        }
        if (
            [] === $set
            || ! isset($wpdb->posts, $wpdb->postmeta)
            || ! is_string($wpdb->posts)
            || ! is_string($wpdb->postmeta)
            || '' === $wpdb->posts
            || '' === $wpdb->postmeta
            || ! is_callable([$wpdb, 'prepare'])
            || ! is_callable([$wpdb, 'query'])
        ) {
            return false;
        }
        $serialized_state = function_exists('maybe_serialize')
            ? maybe_serialize($state)
            : serialize($state); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- standalone fallback serializes plugin-owned assurance state only.
        do_action('encypher_generation_post_restore_checkpoint', $post_id, $state, $fields);
        $values = [
            self::STATE_META,
            $serialized_state,
            self::STATE_META,
            $serialized_state,
            ...$field_values,
            $post_id,
            ...$fence_values,
        ];

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- $set contains only fixed allowlisted wp_posts columns paired with literal %s placeholders; every value is passed separately to prepare().
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- wpdb owns table names; the exact assurance row predicates the same statement that restores public bytes/status.
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->posts} target
             INNER JOIN {$wpdb->postmeta} expected_assurance
                ON expected_assurance.post_id = target.ID
               AND expected_assurance.meta_key = %s
               AND BINARY expected_assurance.meta_value = BINARY %s
             LEFT JOIN {$wpdb->postmeta} conflicting_assurance
                ON conflicting_assurance.post_id = target.ID
               AND conflicting_assurance.meta_key = %s
               AND BINARY conflicting_assurance.meta_value <> BINARY %s
             SET " . implode(', ', $set) . "
             WHERE target.ID = %d
               AND conflicting_assurance.meta_id IS NULL" . $fence . "
             /* encypher-generation-post-restore */",
            $values
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
        if (false === $changed) {
            return false;
        }
        if (function_exists('clean_post_cache')) {
            clean_post_cache($post_id);
        }
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'post_meta');
        }
        if ([] !== $expected_row && (int) $changed < 1) {
            // No row changed: either the fence refused it, or the write was a
            // no-op. Only the latter succeeds, and only when the stored row is
            // still exactly the expected row and also already carries every
            // written value. Inside a caller's transaction an ordinary read
            // returns that transaction's snapshot, which predates a writer the
            // fence just lost to, so the row is read with a locking (current)
            // read: the same version the UPDATE's predicate evaluated.
            $required = $expected_row + $fields;
            foreach ($fields as $field => $value) {
                if (array_key_exists($field, $expected_row) && (string) $expected_row[$field] !== (string) $value) {
                    return false;
                }
            }
            $row = null;
            if (is_callable([$wpdb, 'get_row'])) {
                $select = [];
                foreach (array_keys($required) as $field) {
                    $select[] = $columns[$field];
                }
                // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- $select contains only fixed allowlisted wp_posts columns; the post id is passed separately to prepare().
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- wpdb owns the table; selected columns come from the fixed allowlist above.
                $row = $wpdb->get_row($wpdb->prepare(
                    'SELECT ' . implode(', ', $select) . " FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE /* encypher-row-current-read */",
                    $post_id
                ), defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A');
                // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
            }
            if (! is_array($row)) {
                return false;
            }
            foreach ($required as $field => $value) {
                if ((string) ($row[$columns[$field]] ?? '') !== (string) $value) {
                    return false;
                }
            }
        }
        return $state === get_post_meta($post_id, self::STATE_META, true);
    }

    /**
     * Release public post fields while $owner owns them and, when the owner
     * carries candidate categories, write those categories and replace the
     * owner with $final (dropping the held-URL pin) in the same routed
     * transaction. Caches and term counts are refreshed after COMMIT; a
     * rollback leaves the held URL, fields and state exactly as they were.
     *
     * @param array<string,string> $fields
     * @param array<string,mixed>  $owner
     * @param array<string,mixed>  $final
     * @param array<string,string> $expected_row See write_post_if_state().
     */
    private static function release_row_if_state(int $post_id, array $fields, array $owner, array $final, array $expected_row = []): bool
    {
        if (! is_array($owner['candidate_terms'] ?? null)) {
            return self::write_post_if_state($post_id, $fields, $owner, $expected_row)
                && ($final === $owner || self::compare_and_swap_state($post_id, $owner, $final));
        }
        if (! self::generation_restore_transaction('START TRANSACTION')) {
            return false;
        }
        $committed = false;
        try {
            if (
                ! self::write_post_if_state($post_id, $fields, $owner, $expected_row)
                || ! self::write_candidate_relations($post_id, $owner)
                || ($final !== $owner && ! self::compare_and_swap_state($post_id, $owner, $final))
                || ! self::generation_restore_transaction('COMMIT')
            ) {
                return false;
            }
            $committed = true;
        } finally {
            if (! $committed) {
                self::generation_restore_transaction('ROLLBACK');
                unset(self::$committed_relations[$post_id]);
            }
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete($post_id, 'post_meta');
            }
            if (function_exists('clean_post_cache')) {
                clean_post_cache($post_id);
            }
        }
        self::finish_committed_relations($post_id);
        return true;
    }

    /**
     * Emit the post-update hooks that WordPress emits after the storage-fenced
     * row update. The direct SQL replaces only the core write.
     *
     * @param mixed $post_before
     * @param mixed $post_after
     */
    private static function emit_conditional_post_update_hooks(int $post_id, $post_before, $post_after): void
    {
        // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- compare complete WP_Post field values, not object identity: core returns distinct objects for an unchanged row.
        if (! $post_before || ! $post_after || $post_before == $post_after || ! function_exists('do_action')) {
            return;
        }
        self::run_synthetic_lifecycle($post_id, $post_after, static function ($post_after) use ($post_id, $post_before): void {
            $post_type = (string) ($post_after->post_type ?? 'post');
            $old_status = (string) ($post_before->post_status ?? '');
            $new_status = (string) ($post_after->post_status ?? '');
            do_action('transition_post_status', $new_status, $old_status, $post_after);
            do_action($old_status . '_to_' . $new_status, $post_after);
            do_action($new_status . '_' . $post_type, $post_id, $post_after, $old_status);
            do_action('edit_post_' . $post_type, $post_id, $post_after);
            do_action('edit_post', $post_id, $post_after);
            do_action('post_updated', $post_id, $post_after, $post_before);
            do_action('save_post_' . $post_type, $post_id, $post_after, true);
            do_action('save_post', $post_id, $post_after, true);
            do_action('wp_insert_post', $post_id, $post_after, true);
            do_action('wp_after_insert_post', $post_id, $post_after, true, $post_before);
        });
    }

    /**
     * Prepare one transaction control statement for the database class in use.
     *
     * WordPress VIP loads HyperDB as db.php, and HyperDB keeps no transaction
     * state: it routes each statement on its own. A read goes to a replica,
     * outside the transaction, unless send_reads_to_masters() was called; and
     * START TRANSACTION, which names no table, goes to the default dataset
     * unless it carries an IN_TABLE hint. So a transaction first pins this
     * request's reads to the master, and every control statement names the
     * post meta table so it reaches the same connection as the fenced writes.
     * Core wpdb has one connection and reads the hint as a comment.
     * See docs/vip-review-notes.md, "Transactions under HyperDB".
     *
     * @param object $wpdb      The database object the statement runs on.
     * @param string $statement START TRANSACTION, COMMIT or ROLLBACK.
     */
    public static function routed_transaction_statement($wpdb, string $statement): string
    {
        if ('START TRANSACTION' === $statement && is_callable([$wpdb, 'send_reads_to_masters'])) {
            $wpdb->send_reads_to_masters();
        }
        $table = isset($wpdb->postmeta) ? (string) $wpdb->postmeta : '';

        return 1 === preg_match('/\A[\w-]+\z/', $table)
            ? $statement . ' /* IN_TABLE=' . $table . ' */'
            : $statement;
    }

    private static function generation_restore_transaction(string $statement): bool
    {
        global $wpdb;

        if (! in_array($statement, ['START TRANSACTION', 'COMMIT', 'ROLLBACK'], true)) {
            return false;
        }
        if (! is_object($wpdb) || ! is_callable([$wpdb, 'query'])) {
            return true;
        }
        $routed = self::routed_transaction_statement($wpdb, $statement);
        CoverageProjection::transaction_event($statement);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- private callers pass only fixed transaction control statements; the routing hint names the trusted post meta table.
        $ok = false !== $wpdb->query($routed);
        CoverageProjection::transaction_event($statement, $ok);
        return $ok;
    }

    /**
     * Restore one generation as a transaction. The first exact-state metadata
     * write locks the assurance row until the public post write commits.
     *
     * @param array<string,mixed>  $state
     * @param array<string,string> $post_fields
     * @param array<string,string> $expected_row See write_post_if_state().
     */
    private static function restore_generation_if_state(int $post_id, array $state, array $post_fields = [], array $expected_row = []): bool
    {
        $snapshot = is_array($state['held_generation_meta'] ?? null)
            ? $state['held_generation_meta']
            : [];
        if ([] === $snapshot && [] === $post_fields) {
            return $state === get_post_meta($post_id, self::STATE_META, true);
        }
        if (! self::generation_restore_transaction('START TRANSACTION')) {
            return false;
        }
        $committed = false;
        $post_before = get_post($post_id);
        $post_before = is_object($post_before) ? clone $post_before : $post_before;
        try {
            if ([] !== $snapshot && ! self::restore_generation_meta($post_id, $state)) {
                return false;
            }
            if ([] !== $post_fields && ! self::write_post_if_state($post_id, $post_fields, $state, $expected_row)) {
                return false;
            }
            if ($state !== get_post_meta($post_id, self::STATE_META, true)) {
                return false;
            }
            if (! self::generation_restore_transaction('COMMIT')) {
                return false;
            }
            $committed = true;
            // A shared object cache can be repopulated with pre-commit rows
            // after an earlier per-write invalidation. Evict only after the
            // transaction is visible to every connection.
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete($post_id, 'post_meta');
            }
            if (function_exists('clean_post_cache')) {
                clean_post_cache($post_id);
            }
            if ([] !== $post_fields) {
                self::emit_conditional_post_update_hooks($post_id, $post_before, get_post($post_id));
            }
            return true;
        } finally {
            if (! $committed) {
                self::generation_restore_transaction('ROLLBACK');
                if (function_exists('wp_cache_delete')) {
                    wp_cache_delete($post_id, 'post_meta');
                }
                if (function_exists('clean_post_cache')) {
                    clean_post_cache($post_id);
                }
            }
        }
    }

    /**
     * Reopen a failed publication for another signing attempt.
     *
     * The failed attempt's generation is replaced, so its outcome row can never
     * be claimed again and a late response from the failed run cannot publish.
     * A retained update that does not record both its published version and
     * its candidate is not reopened: no generation of it could commit.
     *
     * The caller MUST stop on a WP_Error and queue nothing: the failed hold
     * is still the post's publication decision, and signing outside it
     * would be an ordinary job for bytes that hold keeps off the site.
     *
     * @return true|WP_Error True when no failed hold exists or it was reopened.
     */
    public static function prepare_retry(int $post_id)
    {
        $state = get_post_meta($post_id, self::STATE_META, true);
        if (! is_array($state) || 'signing_failed' !== (string) ($state['state'] ?? '')) {
            return true;
        }
        if (! self::retry_can_authorize($state)) {
            return new WP_Error(
                self::UPDATE_UNRECORDED,
                __('This held update does not record both the published version and the change, so it cannot be signed, retried or released. Cancel it to keep the published version, then save the change again.', 'encypher-provenance'),
                ['status' => 409]
            );
        }
        $superseded = new WP_Error(
            'publication_retry_superseded',
            __('This publication moved on before the retry could start. Reload and try again.', 'encypher-provenance'),
            ['status' => 409]
        );

        $previous = (string) ($state['publication_generation'] ?? '');
        $generation = self::mint_generation($post_id);
        $retry = $state;
        $retry['state'] = ! empty($retry['was_public']) ? 'preparing_update' : 'preparing';
        $retry['publication_generation'] = $generation;
        unset($retry['error_code'], $retry['error_message'], $retry['failed_at'], $retry['publication_outcome']);
        if (empty($retry['was_public'])) {
            // The new generation signs the held row as it is now, and may
            // publish only that row. This also gives a hold recorded before
            // row snapshots existed the snapshot it needs.
            $row = self::first_publication_row($post_id);
            if (null === $row) {
                return $superseded;
            }
            $retry['held_row'] = $row;
        }
        if (! self::compare_and_swap_state($post_id, $state, $retry)) {
            return $superseded;
        }

        self::discard_outcome($post_id, $previous);
        self::append_event($post_id, 'signing_retry_requested', [
            'event_id' => 'retry:' . $post_id . ':' . $generation,
            'generation' => $generation,
            'requested_status' => (string) ($state['requested_status'] ?? ''),
            'payload' => ['previous_generation' => $previous],
        ]);
        return true;
    }

    /**
     * The fields of a held first publication's row as stored now.
     *
     * @return array<string,string>|null
     */
    private static function first_publication_row(int $post_id): ?array
    {
        if (function_exists('clean_post_cache')) {
            clean_post_cache($post_id);
        }
        $row = get_post($post_id);
        if (! is_object($row)) {
            return null;
        }
        $fields = [];
        foreach (self::FIRST_PUBLICATION_ROW_FIELDS as $field) {
            $fields[$field] = (string) ($row->{'post_' . $field} ?? '');
        }
        return $fields;
    }

    /**
     * Replace the assurance row only when its full serialized value is still
     * the value the caller observed.
     *
     * The bytewise SQL predicate preserves PHP's strict array ownership even
     * on the case-insensitive postmeta collations WordPress commonly installs.
     * The full array, rather than only `publication_generation`, is the
     * compare-and-swap token, so a concurrent state transition wins.
     *
     * @param array<string,mixed> $expected
     * @param array<string,mixed> $replacement
     */
    private static function compare_and_swap_state(int $post_id, array $expected, array $replacement): bool
    {
        global $wpdb;

        $current = get_post_meta($post_id, self::STATE_META, true);
        if (! is_array($current) || $current !== $expected) {
            return false;
        }
        if (
            isset($wpdb->postmeta)
            && is_string($wpdb->postmeta)
            && '' !== $wpdb->postmeta
            && is_callable([$wpdb, 'prepare'])
            && is_callable([$wpdb, 'query'])
        ) {
            $serialized_expected = function_exists('maybe_serialize')
                ? maybe_serialize($expected)
                : serialize($expected); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- standalone fallback serializes plugin-owned assurance state only.
            $serialized_replacement = function_exists('maybe_serialize')
                ? maybe_serialize($replacement)
                : serialize($replacement); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- standalone fallback serializes plugin-owned assurance state only.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- wpdb owns the table; BINARY predicates preserve PHP's strict array ownership across the actual state write.
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->postmeta} target
                 LEFT JOIN {$wpdb->postmeta} sibling
                    ON sibling.post_id = target.post_id
                   AND sibling.meta_key = target.meta_key
                   AND sibling.meta_id <> target.meta_id
                 SET target.meta_value = %s
                 WHERE target.post_id = %d
                   AND target.meta_key = %s
                   AND BINARY target.meta_value = BINARY %s
                   AND sibling.meta_id IS NULL
                 /* encypher-assurance-state-cas */",
                $serialized_replacement,
                $post_id,
                self::STATE_META,
                $serialized_expected
            ));
            if (is_numeric($updated) && (int) $updated > 0) {
                CoverageProjection::mark_dirty($post_id);
            }
            if (1 !== (int) $updated) {
                return false;
            }
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete($post_id, 'post_meta');
            }
            return $replacement === get_post_meta($post_id, self::STATE_META, true);
        }
        if (! update_post_meta($post_id, self::STATE_META, $replacement, $expected)) {
            return false;
        }
        return $replacement === get_post_meta($post_id, self::STATE_META, true);
    }

    // -----------------------------------------------------------------------
    // Publication outcome: one compare-and-swap boundary
    // -----------------------------------------------------------------------

    /**
     * Mint a publication generation. Distinct from the signing generation: this
     * one identifies the publication attempt whose commit or cancellation races.
     */
    private static function mint_generation(int $post_id): string
    {
        return substr(hash('sha256', $post_id . '|' . microtime(true) . '|' . uniqid('', true)), 0, 32);
    }

    private static function outcome_option_name(int $post_id, string $generation): string
    {
        return self::OUTCOME_OPTION_PREFIX . $post_id . '_'
            . (string) preg_replace('/[^A-Za-z0-9\-]/', '', $generation);
    }

    /**
     * The settled outcome for one publication generation, or '' when open.
     */
    public static function publication_outcome(int $post_id, string $generation): string
    {
        if ($post_id <= 0 || '' === $generation) {
            return '';
        }
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'post_meta');
        }
        $state = get_post_meta($post_id, self::STATE_META, true);
        if (! is_array($state) || $generation !== (string) ($state['publication_generation'] ?? '')) {
            return '';
        }
        if (isset($state['publication_outcome'])) {
            return (string) $state['publication_outcome'];
        }
        $decoded = self::decode_outcome(self::read_outcome(self::outcome_option_name($post_id, $generation)));
        return (string) ($decoded['outcome'] ?? '');
    }

    /**
     * Claim the terminal outcome for one publication generation.
     *
     * The exact serialized assurance row is the compare-and-swap. A claim
     * changes that row, so every later terminal write must own the claimed
     * state as well. No new option rows are created.
     *
     * @return string 'committed', 'cancelled', 'bypassed', 'failed', or '' when no outcome could be stored.
     */
    private static function claim_publication_outcome(int $post_id, string $generation, string $outcome, array &$state): string
    {
        if ('' === $generation || $generation !== (string) ($state['publication_generation'] ?? '')) {
            return '';
        }
        $winner = self::publication_outcome($post_id, $generation);
        if ('' !== $winner && $winner !== $outcome) {
            return $winner;
        }
        $claimed = $state;
        $claimed['publication_outcome'] = $outcome;
        if ($claimed === $state) {
            return $state === get_post_meta($post_id, self::STATE_META, true) ? $outcome : '';
        }
        if (! self::compare_and_swap_state($post_id, $state, $claimed)) {
            return '';
        }
        $state = $claimed;
        delete_option(self::outcome_option_name($post_id, $generation));
        return $outcome;
    }


    /**
     * Claim and materialize a protected publication inside the caller's
     * already-open terminal-swap transaction.
     *
     * The outcome CAS runs first, matching cancellation's lock order. One
     * multi-table update then replaces the exact held assurance row and the
     * title, excerpt, status, and timestamps. The caller writes the already
     * verified signed body and generation projections before the same COMMIT.
     * This method never starts a nested transaction or runs WordPress hooks.
     */
    public static function claim_terminal_swap(
        int $post_id,
        string $generation,
        string $signing_generation,
        string $committed_instance
    ): bool {
        global $wpdb;

        $state = get_post_meta($post_id, self::STATE_META, true);
        $post = get_post($post_id);
        if (
            ! is_array($state)
            || ! is_object($post)
            || ! in_array((string) ($state['state'] ?? ''), self::HELD_STATES, true)
            || '' === $generation
            || '' === $signing_generation
            || '' === $committed_instance
            || ! hash_equals($generation, (string) ($state['publication_generation'] ?? ''))
            // Nothing publishes without the complete row this hold
            // authorized; an older hold without one is failed for an
            // explicit retry by recover_unsnapshotted_holds().
            || ! self::has_authorized_row($state)
            || ! isset($wpdb->posts, $wpdb->postmeta)
            || ! is_string($wpdb->posts)
            || ! is_string($wpdb->postmeta)
            || '' === $wpdb->posts
            || '' === $wpdb->postmeta
            || ! is_callable([$wpdb, 'prepare'])
            || ! is_callable([$wpdb, 'query'])
            || self::OUTCOME_COMMITTED !== self::claim_publication_outcome(
                $post_id,
                $generation,
                self::OUTCOME_COMMITTED,
                $state
            )
        ) {
            return false;
        }

        $target = self::candidate_release_status($state);
        if (! in_array($target, ['publish', 'future'], true)) {
            return false;
        }
        $operator_only = 'publish' === $target && '' !== (string) ($post->post_password ?? '');
        $released = $state;
        // Recovery compares the committed status, not the original request:
        // a retained schedule can become due while its signature is prepared.
        $released['released_status'] = $target;
        $released['state'] = 'future' === $target
            ? 'signed_scheduled'
            : ($operator_only ? 'signed_operator_only' : 'published_pending_live_verification');
        $released['signed_at'] = gmdate('c');
        $released['committed_instance_id'] = $committed_instance;
        $released['terminal_swap_generation'] = $signing_generation;
        $released['terminal_evidence_pending'] = true;
        if ($operator_only) {
            $released['live_check_kind'] = 'operator_only';
            $released['live_check_reason'] = 'password_protected';
        }
        self::forget_held_fields($released);
        unset($released['error_code'], $released['error_message'], $released['failed_at']);
        if ('publish' === $target && ! $operator_only) {
            // The live check this publication owes is part of the same
            // committed transition, indexed before the caller commits. A
            // held first publication is still `pending` here, so eligibility
            // is the status this swap writes, not the status it replaces.
            $released = self::with_live_intent($post_id, $released, 1, $generation, $committed_instance, 5, $target);
        }

        $serialized_state = function_exists('maybe_serialize')
            ? maybe_serialize($state)
            : serialize($state); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- standalone fallback serializes plugin-owned assurance state only.
        $serialized_released = function_exists('maybe_serialize')
            ? maybe_serialize($released)
            : serialize($released); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- standalone fallback serializes plugin-owned assurance state only.
        $modified = function_exists('current_time') ? current_time('mysql') : gmdate('Y-m-d H:i:s');
        $modified_gmt = function_exists('current_time') ? current_time('mysql', true) : gmdate('Y-m-d H:i:s');
        // Every coverage-defining field the candidate carries becomes public
        // here, with the signature that binds it, and not before: a held
        // update's candidate fields, or a first publication's recorded row.
        $held_row = ! empty($state['was_public']) ? [] : $state['held_row'];
        $public = [];
        foreach (['title', 'excerpt', 'author', 'name', 'parent', 'date', 'date_gmt'] as $field) {
            $public[$field] = ! empty($state['was_public'])
                ? (string) $state['candidate_' . $field]
                : (string) $held_row[$field];
        }
        // The row must still be the one this hold authorized: the held
        // status (a withdrawal to draft, private or trash, or any other
        // status change, makes it no longer so) and every held editorial
        // field. For a retained public update those are the prior signed
        // fields including the body: signing writes nothing to the row and
        // the caller projects the candidate body only after this claim. For
        // a first publication they are the candidate row recorded when the
        // hold opened, which is what is signed. They are checked by the
        // same statement that publishes, so a write that lands after any
        // earlier check still wins.
        $fence = ['target.post_status = %s'];
        $fence_values = [self::held_row_status($state)];
        if (! empty($state['was_public'])) {
            foreach (['title', 'excerpt', 'content', 'name'] as $field) {
                $fence[] = 'BINARY target.post_' . $field . ' = BINARY %s';
                $fence_values[] = (string) $state['held_' . $field];
            }
            foreach (['author', 'parent', 'date', 'date_gmt'] as $field) {
                $fence[] = 'target.post_' . $field . ' = %s';
                $fence_values[] = (string) $state['held_' . $field];
            }
        } else {
            foreach (self::FIRST_PUBLICATION_ROW_FIELDS as $field) {
                $fence[] = 'BINARY target.post_' . $field . ' = BINARY %s';
                $fence_values[] = (string) $held_row[$field];
            }
        }
        // No earlier statement of the caller's transaction writes this post
        // row, so a concurrent withdrawal is never blocked behind this swap
        // and the UPDATE evaluates the row's latest committed values.

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- $fence holds only fixed wp_posts column predicates with literal %s placeholders; every value is passed separately to prepare().
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- wpdb owns both tables; one bytewise state and row predicate atomically materializes the terminal assurance and public editorial row inside the caller's transaction.
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->posts} target
             INNER JOIN {$wpdb->postmeta} assurance
                ON assurance.post_id = target.ID
               AND assurance.meta_key = %s
               AND BINARY assurance.meta_value = BINARY %s
             LEFT JOIN {$wpdb->postmeta} sibling
                ON sibling.post_id = assurance.post_id
               AND sibling.meta_key = assurance.meta_key
               AND sibling.meta_id <> assurance.meta_id
             SET target.post_status = %s,
                 target.post_title = %s,
                 target.post_excerpt = %s,
                 target.post_author = %s,
                 target.post_name = %s,
                 target.post_parent = %s,
                 target.post_date = %s,
                 target.post_date_gmt = %s,
                 target.post_modified = %s,
                 target.post_modified_gmt = %s,
                 assurance.meta_value = %s
             WHERE target.ID = %d
               AND sibling.meta_id IS NULL
               AND " . implode("\n               AND ", $fence) . "
             /* encypher-terminal-publication-swap */",
            self::STATE_META,
            $serialized_state,
            $target,
            $public['title'],
            $public['excerpt'],
            $public['author'],
            $public['name'],
            $public['parent'],
            $public['date'],
            $public['date_gmt'],
            $modified,
            $modified_gmt,
            $serialized_released,
            $post_id,
            ...$fence_values
        ));
        if (is_numeric($changed) && (int) $changed > 0) {
            CoverageProjection::mark_dirty($post_id);
        }
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
        if ((int) $changed < 1) {
            return false;
        }
        // The candidate's URL-defining categories become public in the same
        // transaction as its signed fields, generation and the removal of
        // the held-URL pin. A failed write fails the swap; the caller rolls
        // everything back and the held URL and signature stay public. The
        // signer refreshes caches and counts only after its COMMIT.
        if (! self::write_candidate_relations($post_id, $state)) {
            return false;
        }
        $intent = self::live_intent_of($released);
        if (null === $intent) {
            return true;
        }
        // Still inside the caller's transaction: no nested START or COMMIT.
        // A failed index write fails the swap, so the caller rolls back.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- wpdb owns the table; inside the caller's terminal transaction.
        $cleared = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s /* encypher-live-marker-clear */",
            $post_id,
            self::LIVE_MARKER_META
        ));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- same transaction as the swap above.
        $written = false === $cleared ? false : $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES (%d, %s, %s) /* encypher-live-marker-write */",
            $post_id,
            self::LIVE_MARKER_META,
            self::live_marker_value($intent)
        ));
        return 1 === (int) $written;
    }

    /** Coverage-defining post fields a held update keeps public as their prior signed values. */
    private const HELD_FIELDS = ['title', 'excerpt', 'content', 'author', 'name', 'parent', 'date', 'date_gmt'];

    /**
     * Row fields a held first publication's candidate is recorded and
     * fenced by: every field the signature binds and the swap publishes.
     * They are recorded once core has written the held row, so its dates
     * are the ones core settled for the requested publication.
     */
    private const FIRST_PUBLICATION_ROW_FIELDS = ['title', 'excerpt', 'content', 'author', 'name', 'parent', 'date', 'date_gmt'];

    /**
     * The physical retained row keeps its prior published status, independent
     * of the candidate's requested schedule. First publications stay pending.
     *
     * @param array<string,mixed> $state
     */
    private static function held_row_status(array $state): string
    {
        return ! empty($state['was_public']) ? (string) ($state['held_status'] ?? 'publish') : 'pending';
    }

    /** Resolve a retained candidate's requested schedule at the instant of release. */
    private static function candidate_release_status(array $state): string
    {
        $requested = (string) ($state['requested_status'] ?? 'publish');
        if ('future' === $requested && ! empty($state['was_public'])) {
            $due = strtotime((string) ($state['candidate_date_gmt'] ?? '') . ' GMT');
            if (false !== $due && $due <= time()) {
                return 'publish';
            }
        }
        return $requested;
    }

    /**
     * Whether the state holds a candidate whose publication is undecided:
     * signing, paused, waiting for a connection, or failed.
     *
     * @param mixed $state
     */
    private static function holds_candidate($state): bool
    {
        return is_array($state) && in_array((string) ($state['state'] ?? ''), self::CANCELLABLE_STATES, true);
    }

    /**
     * Whether a held state names the complete row its publication may
     * write and must find: every held and candidate field of a retained
     * public update, or every field of a first publication's recorded row.
     *
     * @param array<string,mixed> $state
     */
    private static function has_authorized_row(array $state): bool
    {
        if (! empty($state['was_public'])) {
            foreach (self::HELD_FIELDS as $field) {
                if (! array_key_exists('held_' . $field, $state) || ! array_key_exists('candidate_' . $field, $state)) {
                    return false;
                }
            }
            return true;
        }
        if (! is_array($state['held_row'] ?? null)) {
            return false;
        }
        foreach (self::FIRST_PUBLICATION_ROW_FIELDS as $field) {
            if (! array_key_exists($field, $state['held_row'])) {
                return false;
            }
        }
        return true;
    }

    /**
     * The physical row an unsigned release replaces, as column => exact
     * value: the held status and every held field. A retained update's row
     * is its recorded published version; a first publication's is its
     * recorded row or, for a hold recorded before rows were, the row as
     * stored now, read before any release authority is claimed and only
     * while it still has the held status. Null when it no longer does.
     *
     * @param array<string,mixed> $state
     * @return array<string,string>|null
     */
    private static function release_expected_row(int $post_id, array $state): ?array
    {
        $expected = ['post_status' => self::held_row_status($state)];
        if (! empty($state['was_public'])) {
            foreach (self::HELD_FIELDS as $field) {
                $expected['post_' . $field] = (string) $state['held_' . $field];
            }
            return $expected;
        }
        if (self::has_authorized_row($state)) {
            $recorded = $state['held_row'];
        } else {
            $row = self::first_publication_row($post_id);
            if (null === $row || $expected['post_status'] !== (string) (get_post($post_id)->post_status ?? '')) {
                return null;
            }
            $recorded = $row;
        }
        foreach (self::FIRST_PUBLICATION_ROW_FIELDS as $field) {
            $expected['post_' . $field] = (string) $recorded[$field];
        }
        return $expected;
    }

    /**
     * The one release policy for an explicit, audited unsigned release of a
     * held candidate, read by both editors' projection and the release
     * itself. The current held generation must still be undecided (or
     * already claimed by this same kind of release, so an interrupted
     * release can finish). A retained update must record its candidate and
     * published version, or the release would publish bytes nobody chose;
     * a first publication releases its own held row. Pausing or
     * disconnection grants nothing by itself; capability, reason and the
     * observed generation are checked separately by the release.
     *
     * @param array<string,mixed> $state
     */
    private static function held_release_eligible(array $state, string $outcome): bool
    {
        return self::holds_candidate($state)
            && '' !== (string) ($state['publication_generation'] ?? '')
            && in_array($outcome, ['', self::OUTCOME_BYPASSED], true)
            && self::retry_can_authorize($state);
    }

    /**
     * Whether saving the post with $status withdraws the publication its
     * held candidate waits for. The held row's own status is not a
     * withdrawal: a held first publication saved again as `pending` stays
     * held.
     *
     * @param mixed $state
     */
    private static function withdraws_hold($state, string $status): bool
    {
        return self::holds_candidate($state)
            && in_array($status, ['draft', 'pending', 'private', 'trash'], true)
            && $status !== self::held_row_status($state);
    }

    /**
     * Retire the publication authority of a held candidate its editor
     * withdrew. The generation's outcome is claimed as cancelled through
     * the same compare-and-swap a signer's commit claims, so a signer that
     * finishes later cannot publish it; the terminal swap's row predicate
     * covers a signer already past that claim. The row itself is the
     * editor's to write.
     *
     * @param array<string,mixed> $state
     */
    private static function retire_withdrawn_publication(int $post_id, array $state, string $status, string $reason_code = 'withdrawn'): void
    {
        $generation = (string) ($state['publication_generation'] ?? '');
        if (
            '' === $generation
            || self::OUTCOME_CANCELLED !== self::claim_publication_outcome($post_id, $generation, self::OUTCOME_CANCELLED, $state)
        ) {
            return;
        }
        $actor_id = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        $withdrawn = $state;
        $withdrawn['state'] = 'cancelled_restored_draft';
        $withdrawn['restored_status'] = $status;
        $withdrawn['cancelled_at'] = gmdate('c');
        $withdrawn['cancelled_by'] = $actor_id;
        $withdrawn['cancel_reason'] = $reason_code;
        self::forget_held_fields($withdrawn);
        if (is_array($state['held_generation_meta'] ?? null)) {
            // Kept so the projections can be restored below, as a
            // cancellation keeps it.
            $withdrawn['held_generation_meta'] = $state['held_generation_meta'];
        }
        unset($withdrawn['error_code'], $withdrawn['error_message'], $withdrawn['failed_at']);
        if (! self::compare_and_swap_state($post_id, $state, $withdrawn)) {
            return;
        }
        // Generation projections go back to the committed signature, as a
        // cancellation restores them; the row is left to the withdrawal.
        self::restore_generation_if_state($post_id, $withdrawn);
        self::append_event($post_id, 'publication_cancelled', [
            'event_id' => 'withdraw:' . $post_id . ':' . $generation,
            'generation' => $generation,
            'actor_id' => $actor_id,
            'requested_status' => (string) ($withdrawn['requested_status'] ?? ''),
            'observed_status' => $status,
            'reason_code' => $reason_code,
        ]);
        do_action('encypher_publication_cancelled', $post_id, $withdrawn);
    }

    /**
     * Drop the held and candidate snapshots once a decision made them moot.
     *
     * @param array<string,mixed> $state
     */
    private static function forget_held_fields(array &$state): void
    {
        foreach (self::HELD_FIELDS as $field) {
            unset($state['held_' . $field], $state['candidate_' . $field]);
        }
        // The category pin that keeps the held public URL goes with them.
        unset($state['held_generation_meta'], $state['held_terms'], $state['candidate_terms'], $state['held_row']);
    }

    /**
     * The post-row fields a held update's prior generation owns, from $prefix
     * (`held_`, `candidate_` or `restored_`) values in a state.
     *
     * @param array<string,mixed> $state
     * @return array<string,string>
     */
    private static function held_row_fields(array $state, string $prefix, bool $with_content = true): array
    {
        $fields = [];
        foreach (self::HELD_FIELDS as $field) {
            if (! $with_content && 'content' === $field) {
                continue;
            }
            if (array_key_exists($prefix . $field, $state)) {
                $fields['post_' . $field] = (string) $state[$prefix . $field];
            }
        }
        return $fields;
    }

    /**
     * Clear a superseded or explicitly reopened claim using the same state CAS.
     */
    private static function discard_outcome(int $post_id, string $generation, ?array &$state = null): void
    {
        if ('' === $generation) {
            return;
        }
        $current = get_post_meta($post_id, self::STATE_META, true);
        if (null !== $state && $current === $state && $generation === (string) ($current['publication_generation'] ?? '')
            && isset($current['publication_outcome'])) {
            $replacement = $current;
            unset($replacement['publication_outcome']);
            if (self::compare_and_swap_state($post_id, $current, $replacement) && null !== $state) {
                $state = $replacement;
            }
        }
        delete_option(self::outcome_option_name($post_id, $generation));
    }

    /**
     * Option of the one-time upgrade pass over held publications without
     * the complete row they may publish: the post id the next pass resumes
     * after, or {@see UNRECORDED_ROW_RECOVERY_COMPLETE} once every held
     * state has been visited.
     */
    private const UNRECORDED_ROW_CURSOR = 'encypher_publication_row_recovery_cursor';
    private const UNRECORDED_ROW_RECOVERY_COMPLETE = 'complete';

    /** Failure of a first publication whose row was not recorded; a retry records it. */
    private const ROW_UNRECORDED = 'publication_row_unrecorded';

    /**
     * Failure of a retained public update that does not record both its
     * prior signed version and its candidate. Nothing can reconstruct them,
     * so it is never retried or released; cancelling keeps the published
     * version and the change is saved again.
     */
    private const UPDATE_UNRECORDED = 'publication_update_unrecorded';

    /**
     * One-time upgrade pass, on the signing worker only: fail held
     * publications whose state does not record the complete row they may
     * publish (absent or partial), so their recovery is offered instead of
     * a hold that can never commit (the terminal swap refuses it either
     * way). Writers of this version always record it or fail the hold
     * themselves, so once every held state that existed has been visited
     * the pass is complete and never runs again.
     *
     * Each pass visits at most 100 held states in post id order after the
     * stored cursor, so complete holds cannot starve later ones, and
     * completion is recorded only by a pass that reached the end.
     */
    public function recover_unsnapshotted_holds(): void
    {
        global $wpdb;

        $stored = get_option(self::UNRECORDED_ROW_CURSOR, 0);
        if (
            self::UNRECORDED_ROW_RECOVERY_COMPLETE === $stored
            || ! isset($wpdb->postmeta)
            || ! is_string($wpdb->postmeta)
            || '' === $wpdb->postmeta
            || ! is_callable([$wpdb, 'prepare'])
            || ! is_callable([$wpdb, 'get_col'])
            || ! is_callable([$wpdb, 'esc_like'])
        ) {
            return;
        }
        $cursor = max(0, (int) $stored);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- wpdb owns the table; a bounded one-time upgrade pass over held states, each rechecked below.
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta}
             WHERE meta_key = %s
               AND post_id > %d
               AND (meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s)
             ORDER BY post_id ASC
             LIMIT 100
             /* encypher-unrecorded-row-holds */",
            self::STATE_META,
            $cursor,
            '%' . $wpdb->esc_like('s:5:"state";s:9:"preparing";') . '%',
            '%' . $wpdb->esc_like('s:5:"state";s:16:"preparing_update";') . '%',
            '%' . $wpdb->esc_like('s:5:"state";s:14:"signing_failed";') . '%'
        ));
        if (! is_array($ids) || self::database_error()) {
            // A failed scan reads as an empty list: keep the cursor.
            return;
        }
        $ids = array_map('intval', $ids);
        // Progress is the last id whose outcome is durable. A read or a
        // failure write that did not land stops the pass at that row, so
        // the next pass retries it and completion is never recorded past it.
        $settled_through = $cursor;
        foreach ($ids as $post_id) {
            $state = self::fresh_state($post_id);
            if (self::database_error()) {
                break;
            }
            if (
                is_array($state)
                && self::holds_candidate($state)
                && ! self::has_authorized_row($state)
                && ! $this->fail_unrecorded_row($post_id, $state)
            ) {
                break;
            }
            $settled_through = $post_id;
        }
        $finished = count($ids) < 100 && (0 === count($ids) || end($ids) === $settled_through);
        if ($finished) {
            update_option(self::UNRECORDED_ROW_CURSOR, self::UNRECORDED_ROW_RECOVERY_COMPLETE, false);
        } elseif ($settled_through > $cursor) {
            update_option(self::UNRECORDED_ROW_CURSOR, (string) $settled_through, false);
        }
    }

    /** Whether the last database query reported an error. */
    private static function database_error(): bool
    {
        global $wpdb;

        return is_object($wpdb) && isset($wpdb->last_error) && '' !== (string) $wpdb->last_error;
    }

    /** @return mixed The assurance state read from the database, not the cache. */
    private static function fresh_state(int $post_id)
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'post_meta');
        }
        return get_post_meta($post_id, self::STATE_META, true);
    }

    /**
     * Fail a held candidate whose state lacks the complete row it may
     * publish, with the recovery that can actually work: a retry that
     * records a first publication's row, or, for a retained public update,
     * cancellation and a new save. An already failed retained update is
     * relabelled so it no longer offers a retry that cannot succeed.
     *
     * @param array<string,mixed> $state The state observed before failing it.
     * @return bool Whether the post now durably needs nothing more: failed
     *              as intended, or moved on by another decision (deleted,
     *              superseded, committed, cancelled or newly recorded).
     */
    private function fail_unrecorded_row(int $post_id, array $state): bool
    {
        $error = empty($state['was_public'])
            ? new WP_Error(
                self::ROW_UNRECORDED,
                __('This held publication does not record exactly what may be published, so it cannot publish. Retry signing to record it and sign it again.', 'encypher-provenance')
            )
            : new WP_Error(
                self::UPDATE_UNRECORDED,
                __('This held update does not record both the published version and the change, so it cannot be signed, retried or released. Cancel it to keep the published version, then save the change again.', 'encypher-provenance')
            );
        $generation = (string) ($state['publication_generation'] ?? '');
        if ('' === $generation) {
            // A malformed older state with no generation has no outcome to
            // claim and nothing could cancel or retry it. It is failed under
            // a generation of its own, from exactly the state observed.
            $generation = self::mint_generation($post_id);
            $failed = $state;
            $failed['state'] = 'signing_failed';
            $failed['publication_generation'] = $generation;
            $failed['error_code'] = $error->get_error_code();
            $failed['error_message'] = $error->get_error_message();
            $failed['failed_at'] = gmdate('c');
            unset($failed['publication_outcome']);
            if (self::compare_and_swap_state($post_id, $state, $failed)) {
                self::append_event($post_id, 'signing_failed', [
                    'event_id' => 'signfail:' . $post_id . ':' . $generation . ':' . $error->get_error_code(),
                    'generation' => $generation,
                    'requested_status' => (string) ($failed['requested_status'] ?? ''),
                    'reason_code' => (string) $error->get_error_code(),
                    'reason_text' => (string) $error->get_error_message(),
                ]);
            }
        } elseif (in_array((string) ($state['state'] ?? ''), self::HELD_STATES, true)) {
            if (self::OUTCOME_BYPASSED === self::publication_outcome($post_id, $generation)) {
                if (empty($state['was_public'])) {
                    // An interrupted unsigned release of a first
                    // publication can still be finished by that release.
                    return true;
                }
                // A retained update without its record can never be
                // released, so a release claim it carries is stale and
                // would keep cancellation from it too.
                self::discard_outcome($post_id, $generation, $state);
            }
            $this->record_signing_failure($post_id, $error, $generation);
        } elseif ('signing_failed' === (string) ($state['state'] ?? '') && ! empty($state['was_public'])) {
            // A failed retained update without its record may carry a
            // release claim from before releases required that record. It
            // can never complete and would keep cancellation from the hold,
            // so it is dropped from exactly this state first.
            if (self::OUTCOME_BYPASSED === self::publication_outcome($post_id, $generation)) {
                self::discard_outcome($post_id, $generation, $state);
            }
            if (self::UPDATE_UNRECORDED !== (string) ($state['error_code'] ?? '')) {
                $relabelled = $state;
                $relabelled['error_code'] = $error->get_error_code();
                $relabelled['error_message'] = $error->get_error_message();
                self::compare_and_swap_state($post_id, $state, $relabelled);
            }
        }

        $now = self::fresh_state($post_id);
        if (self::database_error()) {
            return false;
        }
        if (
            ! is_array($now)
            || (string) ($now['publication_generation'] ?? '') !== (string) ($state['publication_generation'] ?? '')
            || ! self::holds_candidate($now)
            || self::has_authorized_row($now)
        ) {
            return true;
        }
        if ('signing_failed' !== (string) ($now['state'] ?? '')) {
            return false;
        }
        // A failed first publication is recovered by its retry, which
        // records the row, whatever failure it already carries. A failed
        // retained update is recovered by cancelling it, which needs its
        // outcome open and its failure saying so.
        return empty($now['was_public'])
            || (
                self::UPDATE_UNRECORDED === (string) ($now['error_code'] ?? '')
                && '' === self::publication_outcome($post_id, (string) ($now['publication_generation'] ?? ''))
            );
    }

    /**
     * Whether a held candidate can still be made publishable, by a retry
     * or by the audited release: a first publication's candidate is its
     * own held row (a retry records it), a retained update must already
     * record both its published version and its candidate.
     *
     * @param array<string,mixed> $state
     */
    private static function retry_can_authorize(array $state): bool
    {
        return empty($state['was_public']) || self::has_authorized_row($state);
    }

    /**
     * The admin bootstrap's share of the outcome migration. WordPress runs
     * admin_init for anonymous admin-ajax and for any signed-in user, so only
     * a request that may do background writes takes a pass; the worker and
     * deleted-post cleanup call the migration directly.
     */
    public static function migrate_legacy_outcomes_on_admin(): void
    {
        if (! class_exists(SigningQueue::class) || ! SigningQueue::background_context()) {
            return;
        }
        self::migrate_legacy_outcomes();
    }

    /** Move at most 100 legacy rows per background pass; deleted posts need no outcome. */
    public static function migrate_legacy_outcomes($deleted_post_id = 0): void
    {
        global $wpdb;
        $deleted_post_id = (int) $deleted_post_id;
        // Deleted-post cleanup is independent of the bounded site's migration.
        if ($deleted_post_id <= 0 && 1 === (int) get_option('encypher_publication_outcomes_migrated_v1', 0)) {
            return;
        }
        if (! self::options_table_available() || ! is_callable([$wpdb, 'get_col'])) {
            return;
        }
        $prefix = self::OUTCOME_OPTION_PREFIX . ($deleted_post_id > 0 ? $deleted_post_id . '_' : '');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded migration must select remaining rows after each delete_option (which invalidates option caches); the core table is trusted and the escaped prefix is prepared.
        $keys = $wpdb->get_col($wpdb->prepare(
            'SELECT option_name FROM `' . $wpdb->options . '` WHERE option_name LIKE %s ORDER BY option_name LIMIT 100',
            $wpdb->esc_like($prefix) . '%'
        ));
        // wpdb returns an empty array on SQL failure too. Only a clean,
        // genuinely empty pass proves that every legacy row was drained.
        if (! is_array($keys) || '' !== (string) $wpdb->last_error) {
            return;
        }
        if ([] === $keys && $deleted_post_id <= 0) {
            update_option('encypher_publication_outcomes_migrated_v1', 1, false);
            return;
        }
        foreach ($keys as $key) {
            if (! preg_match('/\Aencypher_publication_outcome_([0-9]+)_([A-Za-z0-9-]+)\z/', (string) $key, $match)) {
                continue;
            }
            $post_id = (int) $match[1];
            $generation = $match[2];
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete($post_id, 'post_meta');
            }
            $state = get_post_meta($post_id, self::STATE_META, true);
            if ($deleted_post_id !== $post_id && is_array($state)
                && $generation === (string) ($state['publication_generation'] ?? '')) {
                $legacy = self::decode_outcome(self::read_outcome((string) $key));
                $outcome = (string) ($legacy['outcome'] ?? '');
                if (! in_array($outcome, [self::OUTCOME_COMMITTED, self::OUTCOME_CANCELLED, self::OUTCOME_BYPASSED, self::OUTCOME_FAILED], true)
                    || $outcome !== self::claim_publication_outcome($post_id, $generation, $outcome, $state)) {
                    continue;
                }
            }
            delete_option((string) $key);
        }
    }

    private static function options_table_available(): bool
    {
        global $wpdb;
        return is_object($wpdb)
            && isset($wpdb->options)
            && is_string($wpdb->options)
            && '' !== $wpdb->options
            && is_callable([$wpdb, 'query'])
            && is_callable([$wpdb, 'prepare'])
            && is_callable([$wpdb, 'get_var']);
    }

    private static function read_outcome(string $key): string
    {
        global $wpdb;

        if (self::options_table_available()) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the outcome winner must be read past the option cache.
            $stored = $wpdb->get_var($wpdb->prepare(
                'SELECT option_value FROM `' . $wpdb->options . '` WHERE option_name = %s LIMIT 1',
                $key
            ));
            return is_string($stored) ? $stored : '';
        }

        $stored = function_exists('get_option') ? get_option($key, '') : '';
        return is_string($stored) ? $stored : '';
    }


    /**
     * @return array<string,mixed>
     */
    private static function decode_outcome(string $raw): array
    {
        if ('' === $raw) {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    // -----------------------------------------------------------------------
    // Evidence
    // -----------------------------------------------------------------------

    /**
     * Append one publication event. Callers own the stable event id so a
     * replayed hook or cron tick records the fact once.
     *
     * @param array<string,mixed> $event
     */
    private static function append_event(int $post_id, string $type, array $event): void
    {
        if (! class_exists(PublicationEventLog::class)) {
            return;
        }
        // Import any legacy post-meta history first so the imported facts keep
        // their place ahead of this new one in the ledger.
        PublicationEventLog::ensure_migrated($post_id);

        if (! array_key_exists('actor_id', $event)) {
            $event['actor_id'] = (int) get_current_user_id();
        }
        $appended = PublicationEventLog::append(array_merge($event, [
            'post_id' => $post_id,
            'event_type' => $type,
        ]));
        if (is_wp_error($appended) && function_exists('do_action')) {
            do_action('encypher_publication_evidence_unavailable', $post_id, $appended);
        }
    }

    // -----------------------------------------------------------------------
    // Holding a publication
    // -----------------------------------------------------------------------

    /**
     * Admit one post insertion before WordPress writes its row.
     *
     * Every call enters its own request frame first, so the admission it
     * decides is bound to exactly this insertion: a nested insertion, a
     * failed one, or another REST request cannot consume or contaminate it.
     *
     * @param array<string,mixed> $data                Slashed, as core passes it.
     * @param array<string,mixed> $postarr
     * @param array<string,mixed> $unsanitized_postarr
     * @return array<string,mixed>
     */
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- wp_insert_post_data's fourth callback argument is retained; admission uses the candidate row and request fields instead.
    public function protect_publication(array $data, array $postarr, array $unsanitized_postarr = [], bool $update = false): array
    {
        $frame = self::enter_frame($data, $postarr);
        $data = $this->admit_candidate(
            $data,
            $postarr,
            [] !== $unsanitized_postarr ? $unsanitized_postarr : $postarr,
            $frame
        );
        return $data;
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $postarr         Core's merged, sanitized insertion.
     * @param array<string,mixed> $request_postarr The caller's own insertion fields.
     * @return array<string,mixed>
     */
    private function admit_candidate(array $data, array $postarr, array $request_postarr, string $frame): array
    {
        // The Terms-page notice is a site setting written by this plugin, not an article.
        if (class_exists(TermsNotice::class) && TermsNotice::is_writing()) {
            return $data;
        }
        $status = (string) ($data['post_status'] ?? '');
        if (! in_array($status, ['publish', 'future'], true)) {
            return $this->admit_unpublished_save($data, $postarr, $request_postarr, $frame, $status);
        }

        $post_id = (int) ($postarr['ID'] ?? 0);
        if (! empty(self::$scope_releases[$post_id])) {
            // This class is restoring the requested publication of a desk
            // exit that core has confirmed. It is not a new candidate.
            return $data;
        }
        $previous = $post_id > 0 ? get_post($post_id) : null;
        $previous = is_object($previous) ? $previous : null;
        $post_type = (string) ($data['post_type'] ?? ($previous->post_type ?? 'post'));
        // The candidate's own taxonomy decides enrollment, before any public
        // row exists: the stored terms describe the article being replaced.
        $incoming_terms = self::incoming_policy_terms(
            $post_type,
            $post_id,
            $request_postarr,
            $postarr,
            self::frame($frame),
            (string) $data['post_status']
        );
        $incoming_applies = self::policy_applies_to($data, $post_id, $incoming_terms);
        // Leaving the protected desk is held until core confirms the new
        // assignment, so a failed or ignored assignment cannot publish an
        // article that is still protected.
        $scope_exit = ! $incoming_applies
            && null !== $incoming_terms
            && $post_id > 0
            && self::policy_applies_to($data, $post_id);
        if (! $incoming_applies && ! $scope_exit) {
            return $data;
        }

        if ($this->emergency_bypass_requested($post_id, $post_type, $data, $frame)) {
            self::set_frame_admission($frame, [
                'kind' => 'bypass',
                'requested_status' => (string) $data['post_status'],
                'reason' => self::$verified_emergency_reason,
            ]);
            return $data;
        }

        $requested_status = (string) $data['post_status'];
        $already_signed = $post_id > 0 && RslExport::has_current_committed_text_provenance($post_id);
        $pending_generation = $post_id > 0
            ? (string) get_post_meta($post_id, '_encypher_provenance_generation_pending', true)
            : '';
        $assurance = $post_id > 0 ? get_post_meta($post_id, self::STATE_META, true) : null;
        $publication_is_held = is_array($assurance)
            && in_array((string) ($assurance['state'] ?? ''), self::PENDING_STATES, true);
        // Under a `%category%` permalink the candidate's categories are part
        // of its URL. They are the categories core will store once this
        // insertion and its request finish, resolved by the same owner that
        // decides enrollment; an unreadable assignment is unresolved.
        $url_terms = $previous && self::category_shapes_url($post_type)
            ? [
                'category' => self::normalized_term_ids(self::incoming_taxonomy_terms(
                    'category',
                    $post_type,
                    $post_id,
                    $request_postarr + $postarr,
                    self::frame($frame),
                    $requested_status
                )),
            ]
            : null;
        if (
            ('' !== $pending_generation || $publication_is_held)
            && $previous
            && $this->is_gutenberg_meta_box_loader_request()
        ) {
            // The editor's legacy meta-box request can arrive after the REST
            // save has held a candidate but before the worker has claimed a
            // generation, or while rich signing is projecting signed output.
            // Keep the worker's current fields and held status; the signing
            // completion hook owns publication.
            $data['post_status'] = (string) $previous->post_status;
            self::retain_stored_relations($frame, $post_id, $url_terms, $assurance);
            return self::keep_row_fields($data, $previous);
        }
        if (
            $already_signed
            && $previous
            && 'publish' === (string) $previous->post_status
            && $this->is_gutenberg_meta_box_loader_request()
        ) {
            // Gutenberg's follow-up meta-box loader carries the unsigned editor
            // body that preceded the REST save. The first request may already
            // have replaced that body with signed text. Preserve the committed
            // document fields while allowing WordPress to process the meta boxes.
            // The byline, slug, parent and dates are bound as well, so they
            // are kept exactly as the title, excerpt and body are, and so is
            // a URL-defining category relationship.
            self::retain_stored_relations($frame, $post_id, $url_terms, $assurance);
            return self::keep_row_fields($data, $previous);
        }

        if (
            ! $scope_exit
            && $previous
            && in_array((string) $previous->post_status, ['publish', 'future'], true)
            && (null === $url_terms || null !== $url_terms['category'])
            && Rest::committed_signature_covers_candidate(self::candidate_post($previous, $data, $post_id, $url_terms))
        ) {
            // The committed signature already covers every byte and every
            // bound input of this candidate: the exact body, title, excerpt,
            // author, URL (with the candidate's own categories), slug and
            // dates. Gutenberg's duplicate REST and meta-box submissions and
            // an unchanged scheduled promotion are this case. Anything else,
            // including a kses rewrite, a metadata-only edit or a category
            // move, is a changed candidate and is held below.
            if ('publish' === (string) $previous->post_status) {
                // Signed declarations are saved after this row; the
                // completion rechecks coverage once they are.
                self::set_frame_admission($frame, ['kind' => 'covered']);
            }
            return $data;
        }

        $entry = [
            'kind' => 'hold',
            'scope_exit' => $scope_exit,
            'requested_status' => $requested_status,
            'requested_at' => gmdate('c'),
            'actor_id' => (int) get_current_user_id(),
            'was_public' => $previous && 'publish' === (string) $previous->post_status,
            'prior_status' => $previous ? (string) $previous->post_status : '',
            // The generation that is committed right now. A release must prove
            // signing produced a different one, or the candidate is not signed.
            'held_instance_id' => $post_id > 0
                ? (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true)
                : '',
        ];
        if (isset(self::$direct_publications[$post_id])) {
            // A direct publication this class fenced and is now saving the
            // way an editor publishes: the status it left is the prior one.
            $entry['prior_status'] = self::$direct_publications[$post_id];
            $entry['held_reason'] = 'direct_publication_uncovered';
        }
        if (! empty($entry['was_public']) && $previous) {
            $hold = $entry;
            $hold['held_status'] = (string) $previous->post_status;
            // The provisional state carries its publication generation from
            // the start, so a request that dies before its completion still
            // leaves a hold an editor can cancel.
            $hold['publication_generation'] = self::mint_generation($post_id);
            $hold['held_generation_meta'] = self::capture_generation_meta($post_id);
            // Core passes slashed fields; the state keeps the exact values.
            // Every field the signature binds is held: the row keeps the
            // prior signed title, body, byline, slug, parent and dates, and
            // the candidate's become public only with its own signature.
            foreach (self::HELD_FIELDS as $field) {
                $hold['candidate_' . $field] = array_key_exists('post_' . $field, $data)
                    ? self::unslashed($data['post_' . $field])
                    : (string) ($previous->{'post_' . $field} ?? '');
                // The post row is the exact signed HTML readers currently
                // receive. `_encypher_signed_text` is the signer's plain-text
                // transport and never replaces it while the candidate is held.
                $hold['held_' . $field] = (string) ($previous->{'post_' . $field} ?? '');
            }
            if (null !== $url_terms) {
                // The public URL keeps the categories it was signed with for
                // the whole hold; a hold already in progress keeps the ones it
                // pinned, whatever core has stored since.
                $hold['held_terms'] = is_array($assurance) && is_array($assurance['held_terms']['category'] ?? null)
                    ? ['category' => self::normalized_term_ids($assurance['held_terms']['category'])]
                    : ['category' => self::normalized_term_ids(self::stored_term_ids('category', $post_id))];
                $hold['candidate_terms'] = $url_terms;
            }
            $written = self::hold_state_from_entry($hold, 'preparing_update');
            self::store_state($post_id, $written);
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete($post_id, 'post_meta');
            }
            if ($written === get_post_meta($post_id, self::STATE_META, true)) {
                $entry = $hold;
                $entry['written_state'] = $written;
                $data['post_status'] = self::held_row_status($written);
                foreach (self::HELD_FIELDS as $field) {
                    $data['post_' . $field] = in_array($field, ['author', 'parent'], true)
                        ? (int) $entry['held_' . $field]
                        : self::slashed($entry['held_' . $field]);
                }
                if (null !== $url_terms && ! $scope_exit) {
                    self::retain_held_relations_for($frame, $post_id, $hold['held_terms']['category'], $url_terms['category']);
                }
                self::set_frame_admission($frame, $entry);
                return $data;
            }
            // The hold could not be made durable before core writes the row
            // and its relationships, so nothing can keep the prior signed
            // version public safely. Fail closed without losing the edit: the
            // candidate is stored exactly as submitted, off the public site,
            // and held as a first publication until it is signed.
            $entry['was_public'] = false;
            $entry['held_reason'] = 'protected_update_hold_unavailable';
        }
        $data['post_status'] = 'pending';
        $entry['held_as'] = 'pending';

        self::set_frame_admission($frame, $entry);
        return $data;
    }

    /**
     * A save that does not ask for publication.
     *
     * Gutenberg's legacy meta-box request carries the status the editor
     * loaded with, not a decision: while a candidate is held it keeps the
     * held row's status and fields, as for a publishing request. Any other
     * save that moves a held candidate's row to draft, private, trash, or
     * off a retained public update, or edits a held first publication in
     * place, withdraws it; its publication authority is retired once core
     * has written that row.
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed> $postarr
     * @param array<string,mixed> $request_postarr
     * @return array<string,mixed>
     */
    private function admit_unpublished_save(array $data, array $postarr, array $request_postarr, string $frame, string $status): array
    {
        $post_id = (int) ($postarr['ID'] ?? 0);
        if ($post_id < 1) {
            return $data;
        }
        $assurance = get_post_meta($post_id, self::STATE_META, true);
        if ($this->is_gutenberg_meta_box_loader_request()) {
            $previous = get_post($post_id);
            if (
                ! is_object($previous)
                || ! is_array($assurance)
                || (
                    ! self::holds_candidate($assurance)
                    && ! in_array((string) ($assurance['state'] ?? ''), self::PENDING_STATES, true)
                )
            ) {
                return $data;
            }
            $post_type = (string) ($previous->post_type ?? 'post');
            $url_terms = self::category_shapes_url($post_type)
                ? [
                    'category' => self::normalized_term_ids(self::incoming_taxonomy_terms(
                        'category',
                        $post_type,
                        $post_id,
                        $request_postarr + $postarr,
                        self::frame($frame),
                        (string) $previous->post_status
                    )),
                ]
                : null;
            $data['post_status'] = (string) $previous->post_status;
            self::retain_stored_relations($frame, $post_id, $url_terms, $assurance);
            return self::keep_row_fields($data, $previous);
        }
        // Decided only after core has written the row (see after_insert and
        // after_status_transition): a save that fails keeps the hold.
        if (self::withdraws_hold($assurance, $status)) {
            self::set_frame_admission($frame, self::retirement_entry($assurance, $status, 'withdrawn'));
        } elseif (self::edits_held_first_publication($assurance, $status, $data)) {
            // The signature being made covers the row as held; an edit
            // saved in place, still pending, is not what was signed. The
            // editor publishes the edited candidate again to hold it anew.
            self::set_frame_admission($frame, self::retirement_entry($assurance, $status, 'edited_while_held'));
        }
        return $data;
    }

    /**
     * Whether a save keeping a held first publication `pending` changes any
     * field its hold recorded as the candidate.
     *
     * @param mixed               $state
     * @param array<string,mixed> $data Slashed, as core passes it.
     */
    private static function edits_held_first_publication($state, string $status, array $data): bool
    {
        if (
            ! self::holds_candidate($state)
            || ! empty($state['was_public'])
            || $status !== self::held_row_status($state)
            || ! is_array($state['held_row'] ?? null)
        ) {
            return false;
        }
        foreach (self::FIRST_PUBLICATION_ROW_FIELDS as $field) {
            if (
                array_key_exists('post_' . $field, $data)
                && array_key_exists($field, $state['held_row'])
                && self::unslashed($data['post_' . $field]) !== (string) $state['held_row'][$field]
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The admission of a save that withdraws a held candidate, completed by
     * {@see retire_after_write()} once core has written the row.
     *
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private static function retirement_entry(array $state, string $status, string $reason_code): array
    {
        return [
            'kind' => 'retire',
            'status' => $status,
            'reason' => $reason_code,
            'generation' => (string) ($state['publication_generation'] ?? ''),
        ];
    }

    /**
     * Retire the hold a completed save withdrew: the same generation still
     * holds the candidate and the row carries the status the save wrote. A
     * withdrawal that changed the status was usually retired already by its
     * own status announcement; this completes an edit saved in place.
     *
     * @param array<string,mixed> $entry
     */
    private function retire_after_write(int $post_id, array $entry): void
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'post_meta');
        }
        $state = get_post_meta($post_id, self::STATE_META, true);
        $generation = (string) ($entry['generation'] ?? '');
        $status = (string) ($entry['status'] ?? '');
        $row = get_post($post_id);
        if (
            ! self::holds_candidate($state)
            || '' === $generation
            || ! hash_equals($generation, (string) ($state['publication_generation'] ?? ''))
            || ! is_object($row)
            || $status !== (string) ($row->post_status ?? '')
        ) {
            return;
        }
        self::retire_withdrawn_publication($post_id, $state, $status, (string) ($entry['reason'] ?? 'withdrawn'));
    }

    /**
     * The insertion with every coverage-defining field put back to the
     * stored row's value, slashed as core expects.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function keep_row_fields(array $data, object $previous): array
    {
        foreach (self::HELD_FIELDS as $field) {
            $value = (string) ($previous->{'post_' . $field} ?? '');
            $data['post_' . $field] = in_array($field, ['author', 'parent'], true)
                ? (int) $value
                : self::slashed($value);
        }
        return $data;
    }

    /**
     * The candidate WordPress is about to store, as an unslashed post object.
     * Under a `%category%` permalink it carries the candidate's own effective
     * categories, which only its own URL resolution reads.
     *
     * @param array<string,mixed>                     $data
     * @param array<string,array<int,int>|null>|null $url_terms
     */
    private static function candidate_post(object $previous, array $data, int $post_id, ?array $url_terms = null): object
    {
        $candidate = clone $previous;
        foreach (
            [
                'post_title',
                'post_excerpt',
                'post_content',
                'post_author',
                'post_name',
                'post_parent',
                'post_date',
                'post_date_gmt',
                'post_type',
                'post_status',
            ] as $field
        ) {
            if (array_key_exists($field, $data)) {
                $candidate->{$field} = self::unslashed($data[$field]);
            }
        }
        $candidate->ID = $post_id;
        if (null !== $url_terms) {
            $candidate->encypher_url_terms = $url_terms;
        }
        return $candidate;
    }

    // -----------------------------------------------------------------------
    // URL-defining category relationships
    // -----------------------------------------------------------------------
    //
    // Under a `%category%` permalink core builds a post's public URL from its
    // stored category relationships (get_permalink() -> get_the_category()).
    // A protected update keeps the URL its prior signature binds until the
    // candidate's signature commits:
    //
    // - The hold state names the prior (`held_terms`) and candidate
    //   (`candidate_terms`) categories. It is written and read back before
    //   core writes the row or any relationship, and while it names
    //   `held_terms` the public post's `%category%` resolves to them.
    // - Only an object built for the candidate (admission, the signer, the
    //   release check) carries `encypher_url_terms`, and only its own URL
    //   resolution reads it. Nothing global is switched.
    // - A REST insertion's category field is rewritten to the held ids in
    //   the request the controller assigns from, so the candidate's
    //   relationships are never written during the hold.
    // - A native insertion computes its categories before any filter can
    //   see the admission, and core's wp_set_object_terms() has no pre-write
    //   filter. Its relationships are put back from `set_object_terms`, in
    //   the same core call. Between core's relationship SQL and that restore
    //   has_term(), get_the_category() and archive membership can observe
    //   the candidate's categories. The permalink, the canonical URL and the
    //   served generation cannot: they resolve through the hold state.
    // - The candidate's relationships are written in the same transaction
    //   that releases its signed fields and drops the hold state, and caches
    //   and term counts are refreshed only after that commit.

    private static bool $restoring_relations = false;
    /** @var array<int,array<int,int>> Term-taxonomy ids a pending terminal transaction changed. */
    private static array $committed_relations = [];
    /**
     * Candidate category sets being resolved, innermost last. Only a
     * candidate's own URL resolution pushes one.
     *
     * @var list<array{post:int,ids:array<int,int>}>
     */
    private static array $url_category_scopes = [];
    /**
     * One entry per get_permalink() call in flight, innermost last: the
     * categories its `%category%` is built from, or null for the stored ones.
     *
     * @var list<array{post:int,ids:array<int,int>|null}>
     */
    private static array $permalink_pins = [];

    /** Whether `%category%` is part of this post type's public URL. */
    private static function category_shapes_url(string $post_type): bool
    {
        return 'post' === $post_type
            && taxonomy_exists('category')
            && str_contains((string) get_option('permalink_structure', ''), '%category%');
    }

    /**
     * @param mixed $ids
     * @return array<int,int>|null Sorted unique positive ids, or null when unresolved.
     */
    private static function normalized_term_ids($ids): ?array
    {
        if (! is_array($ids)) {
            return null;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        sort($ids);
        return $ids;
    }

    /**
     * Run $resolve with this post's URL built from $ids: a candidate's own
     * categories. A nested resolution restores the enclosing one.
     *
     * @param array<int,int> $ids
     * @return mixed
     */
    public static function with_url_categories(int $post_id, array $ids, callable $resolve)
    {
        self::$url_category_scopes[] = ['post' => $post_id, 'ids' => self::normalized_term_ids($ids) ?? []];
        try {
            return $resolve();
        } finally {
            array_pop(self::$url_category_scopes);
        }
    }

    /**
     * The categories this post's URL is built from right now: a candidate
     * resolution's own, else the held categories a protected update keeps
     * public. Null when neither applies.
     *
     * @return array<int,int>|null
     */
    private static function url_category_ids(int $post_id): ?array
    {
        for ($index = count(self::$url_category_scopes) - 1; $index >= 0; --$index) {
            if ($post_id === self::$url_category_scopes[$index]['post']) {
                return self::$url_category_scopes[$index]['ids'];
            }
        }
        $state = $post_id > 0 ? get_post_meta($post_id, self::STATE_META, true) : null;
        return is_array($state) ? self::normalized_term_ids($state['held_terms']['category'] ?? null) : null;
    }

    /**
     * `pre_post_link`: get_permalink() is building this post's URL. Its
     * `%category%` comes from get_the_category(), in both of core's
     * branches (a listed category, or the default when the list is empty),
     * so the pinned categories are what that read returns until `post_link`.
     *
     * @param mixed $permalink
     * @param mixed $post
     * @return mixed
     */
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- pre_post_link's third callback argument is retained; category pinning is independent of leave-name formatting.
    public static function open_permalink_pin($permalink, $post = null, $leavename = false)
    {
        $post_id = is_object($post) ? (int) ($post->ID ?? 0) : 0;
        self::$permalink_pins[] = ['post' => $post_id, 'ids' => $post_id > 0 ? self::url_category_ids($post_id) : null];
        return $permalink;
    }

    /**
     * `post_link`: the URL is built; its pin ends.
     *
     * @param mixed $permalink
     * @param mixed $post
     * @return mixed
     */
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- post_link's third callback argument is retained; closing the pin is independent of leave-name formatting.
    public static function close_permalink_pin($permalink, $post = null, $leavename = false)
    {
        $post_id = is_object($post) ? (int) ($post->ID ?? 0) : 0;
        $last = end(self::$permalink_pins);
        if (is_array($last) && $post_id === $last['post']) {
            array_pop(self::$permalink_pins);
        }
        return $permalink;
    }

    /**
     * `get_the_terms`: inside a get_permalink() call for a pinned post, the
     * post's categories are the pinned ones. Every other read of a post's
     * terms, including the editor's and REST's, sees what is stored.
     *
     * @param mixed $terms
     * @param mixed $post_id
     * @param mixed $taxonomy
     * @return mixed
     */
    public static function pinned_url_terms($terms, $post_id = 0, $taxonomy = '')
    {
        $pin = end(self::$permalink_pins);
        if ('category' !== $taxonomy || ! is_array($pin) || (int) $post_id !== $pin['post'] || null === $pin['ids']) {
            return $terms;
        }
        $pinned = [];
        foreach ($pin['ids'] as $id) {
            $term = function_exists('get_term') ? get_term($id, 'category') : null;
            if (is_object($term) && ! is_wp_error($term)) {
                $pinned[] = $term;
            }
        }
        // No category is what core reads as "use the default category".
        return [] === $pinned ? false : $pinned;
    }

    /**
     * The category path a held post's public URL is built from, chosen the
     * way get_permalink() chooses it (lowest id, then `post_link_category`).
     */
    private static function held_category_path(int $post_id): string
    {
        $post = get_post($post_id);
        if (! is_object($post) || ! function_exists('get_the_category')) {
            return '';
        }
        self::open_permalink_pin('', $post);
        try {
            $categories = get_the_category($post_id);
        } finally {
            self::close_permalink_pin('', $post);
        }
        if (! is_array($categories) || [] === $categories) {
            $term = get_term((int) get_option('default_category', 0), 'category');
            return is_object($term) && ! is_wp_error($term) ? (string) $term->slug : '';
        }
        usort($categories, static fn($a, $b): int => (int) $a->term_id <=> (int) $b->term_id);
        $term = get_term(apply_filters('post_link_category', $categories[0], $categories, $post), 'category');
        if (! is_object($term) || is_wp_error($term)) {
            return '';
        }
        $path = (string) $term->slug;
        if ((int) ($term->parent ?? 0) > 0 && function_exists('get_category_parents')) {
            $parents = get_category_parents((int) $term->parent, false, '/', true);
            $path = (is_string($parents) ? $parents : '') . $path;
        }
        return $path;
    }

    /**
     * Redirect a held post's alias URL to its held public URL.
     *
     * Core's canonical redirect compares the request's category with the
     * stored relationships, which a native writer changes for an instant
     * before they are put back. A held post's public URL is the held one,
     * so a request naming any other category is sent there. The pin is
     * temporary, so the redirect is too, and is never cached: once the
     * candidate's signature commits, the old URL redirects the other way.
     */
    public function redirect_held_category_alias(): void
    {
        if (
            ! function_exists('is_single')
            || ! is_single()
            || (function_exists('is_preview') && is_preview())
            || ! function_exists('get_queried_object_id')
            || ! str_contains((string) get_option('permalink_structure', ''), '%category%')
        ) {
            return;
        }
        $requested = strtolower(trim(rawurldecode((string) get_query_var('category_name')), '/'));
        $post_id = (int) get_queried_object_id();
        if ('' === $requested || $post_id < 1) {
            return;
        }
        $state = get_post_meta($post_id, self::STATE_META, true);
        if (! is_array($state) || null === self::normalized_term_ids($state['held_terms']['category'] ?? null)) {
            return;
        }
        $path = self::held_category_path($post_id);
        if ('' === $path || strtolower(trim($path, '/')) === $requested) {
            return;
        }
        $permalink = get_permalink($post_id);
        if (! is_string($permalink) || '' === $permalink) {
            return;
        }
        if (function_exists('nocache_headers')) {
            nocache_headers();
        }
        if (wp_safe_redirect($permalink, 302)) {
            exit;
        }
    }

    /**
     * Keep the stored categories through an insertion that must not move the
     * public URL (a duplicate meta-box submission).
     *
     * @param array<string,array<int,int>|null>|null $url_terms
     * @param mixed                                  $assurance
     */
    private static function retain_stored_relations(string $frame_id, int $post_id, ?array $url_terms, $assurance): void
    {
        if (null === $url_terms || $post_id < 1) {
            return;
        }
        $held = is_array($assurance) ? self::normalized_term_ids($assurance['held_terms']['category'] ?? null) : null;
        self::set_frame_retention(
            $frame_id,
            $held ?? (self::normalized_term_ids(self::stored_term_ids('category', $post_id)) ?? [])
        );
    }

    /**
     * Keep a held update's categories at their held ids for this insertion.
     *
     * @param array<int,int>      $held
     * @param array<int,int>|null $candidate
     */
    private static function retain_held_relations_for(string $frame_id, int $post_id, array $held, ?array $candidate): void
    {
        if ($candidate === $held) {
            return;
        }
        $frame = self::frame($frame_id);
        if (
            is_array($frame)
            && 'rest' === $frame['kind']
            && ($frame['request_object'] ?? null) instanceof WP_REST_Request
            && array_key_exists('category', $frame['terms'])
        ) {
            // The controller assigns REST terms from this request after the
            // row is written. It assigns the held ids, so the candidate's
            // relationships are never written while the update is held.
            $taxonomy = function_exists('get_taxonomy') ? get_taxonomy('category') : null;
            $base = is_object($taxonomy) && ! empty($taxonomy->rest_base) ? (string) $taxonomy->rest_base : 'categories';
            $frame['request_object']->set_param($base, $held);
        }
        // Core's own assignment inside wp_insert_post(), and any native
        // writer's, is put back from `set_object_terms`. The retention is
        // this insertion frame's own and ends with it.
        self::set_frame_retention($frame_id, $held);
    }

    /** @param array<int,int> $held */
    private static function set_frame_retention(string $frame_id, array $held): void
    {
        foreach (self::$frames as $index => $frame) {
            if ($frame['id'] === $frame_id) {
                self::$frames[$index]['retain'] = $held;
                return;
            }
        }
    }

    /**
     * The held categories the insertion now writing this post's terms
     * keeps, or null. Native frames deeper than the running call belong to
     * insertions that already failed and are dropped. The innermost live
     * frame for this post decides; an enclosing frame's retention never
     * applies to a nested insertion of the same post.
     *
     * @return array<int,int>|null
     */
    private static function frame_retention(int $post_id): ?array
    {
        $depth = self::insertion_depth();
        foreach (self::$frames as $index => $frame) {
            if ('native' === $frame['kind'] && (int) $frame['depth'] > $depth) {
                unset(self::$frames[$index]);
            }
        }
        self::$frames = array_values(self::$frames);
        for ($index = count(self::$frames) - 1; $index >= 0; --$index) {
            $frame = self::$frames[$index];
            if (empty($frame['entered'])) {
                continue;
            }
            if ($post_id === (int) $frame['post_id'] || $post_id === (int) $frame['bound']) {
                return is_array($frame['retain'] ?? null) ? $frame['retain'] : null;
            }
        }
        return null;
    }

    /**
     * `set_object_terms`: put a held post's categories back right after core
     * assigned others in the same insertion. Runs first on the action.
     *
     * @param mixed $object_id
     * @param mixed $terms
     * @param mixed $tt_ids
     * @param mixed $taxonomy
     */
    public function restore_retained_relations($object_id, $terms = [], $tt_ids = [], $taxonomy = ''): void
    {
        $object_id = (int) $object_id;
        if (self::$restoring_relations || 'category' !== $taxonomy || $object_id < 1) {
            return;
        }
        $held = self::frame_retention($object_id);
        if (null !== $held) {
            self::restore_category_relations($object_id, $held);
        }
    }

    /**
     * Make a post's stored categories exactly $held.
     *
     * @param array<int,int> $held
     */
    private static function restore_category_relations(int $post_id, array $held): bool
    {
        if (self::normalized_term_ids(self::stored_term_ids('category', $post_id)) === $held) {
            return true;
        }
        if (! function_exists('wp_set_object_terms')) {
            return false;
        }
        self::$restoring_relations = true;
        try {
            $result = wp_set_object_terms($post_id, $held, 'category');
        } finally {
            self::$restoring_relations = false;
        }
        return ! is_wp_error($result)
            && self::normalized_term_ids(self::stored_term_ids('category', $post_id)) === $held;
    }

    /**
     * Whether core stored exactly the candidate's categories. A desk exit
     * is confirmed only by the assignment it asked for actually landing.
     *
     * @param array<string,mixed> $admission
     */
    private static function candidate_relations_landed(int $post_id, array $admission): bool
    {
        if (! is_array($admission['candidate_terms'] ?? null)) {
            return true;
        }
        $candidate = self::normalized_term_ids($admission['candidate_terms']['category'] ?? null);
        return null !== $candidate
            && $candidate === self::normalized_term_ids(self::stored_term_ids('category', $post_id));
    }

    /**
     * Write a released candidate's categories inside the caller's open
     * transaction. Nothing is written for a state without candidate
     * categories.
     *
     * @param array<string,mixed> $state
     * @return bool False when the relationships could not be written; the
     *              caller rolls the whole release back.
     */
    private static function write_candidate_relations(int $post_id, array $state): bool
    {
        global $wpdb;

        unset(self::$committed_relations[$post_id]);
        if (! is_array($state['candidate_terms'] ?? null)) {
            return true;
        }
        $ids = self::normalized_term_ids($state['candidate_terms']['category'] ?? null);
        if (null === $ids) {
            return false;
        }
        if ([] === $ids) {
            $default = (int) get_option('default_category', 0);
            $ids = $default > 0 ? [$default] : [];
        }
        if (
            [] === $ids
            || ! isset($wpdb->term_relationships, $wpdb->term_taxonomy)
            || ! is_callable([$wpdb, 'prepare'])
            || ! is_callable([$wpdb, 'query'])
            || ! is_callable([$wpdb, 'get_col'])
        ) {
            return false;
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- wpdb owns the tables; inside the release transaction; one %d per id.
        $target = $wpdb->get_col($wpdb->prepare(
            "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy}
             WHERE taxonomy = %s AND term_id IN ({$placeholders}) /* encypher-candidate-relations-target */", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Generated %d placeholders only; every id is passed to prepare().
            'category',
            ...$ids
        ));
        $target = array_values(array_unique(array_map('intval', is_array($target) ? $target : [])));
        if (count($target) !== count($ids)) {
            // A candidate category no longer exists.
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- same transaction; reads the rows it replaces.
        $current = $wpdb->get_col($wpdb->prepare(
            "SELECT tr.term_taxonomy_id FROM {$wpdb->term_relationships} tr
             INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
             WHERE tr.object_id = %d AND tt.taxonomy = %s /* encypher-candidate-relations-current */",
            $post_id,
            'category'
        ));
        $current = array_values(array_unique(array_map('intval', is_array($current) ? $current : [])));
        $remove = array_values(array_diff($current, $target));
        $add = array_values(array_diff($target, $current));
        if ([] !== $remove) {
            $in = implode(', ', array_fill(0, count($remove), '%d'));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- same transaction; one %d per id.
            $deleted = $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->term_relationships}
                 WHERE object_id = %d AND term_taxonomy_id IN ({$in}) /* encypher-candidate-relations-delete */", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Generated %d placeholders only; every id is passed to prepare().
                $post_id,
                ...$remove
            ));
            if (false === $deleted) {
                return false;
            }
        }
        foreach ($add as $tt_id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- same transaction.
            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id, term_order)
                 VALUES (%d, %d, 0) /* encypher-candidate-relations-insert */",
                $post_id,
                $tt_id
            ));
            if (1 !== (int) $inserted) {
                return false;
            }
        }
        self::$committed_relations[$post_id] = array_values(array_merge($remove, $add));
        return true;
    }

    /**
     * After the release transaction committed: refresh the relationship and
     * post caches and the counts of every category it moved. A rolled-back
     * release leaves nothing here to apply.
     */
    public static function finish_committed_relations(int $post_id): void
    {
        $changed = self::$committed_relations[$post_id] ?? [];
        unset(self::$committed_relations[$post_id]);
        if ([] === $changed) {
            return;
        }
        if (function_exists('clean_post_cache')) {
            clean_post_cache($post_id);
        }
        if (function_exists('wp_update_term_count')) {
            wp_update_term_count($changed, 'category');
        }
    }

    /**
     * Drop a pinned public category once the stored relationships are the
     * held ones again (cancellation). Until they are, the pin stays and the
     * public URL stays the held one.
     *
     * @param array<string,mixed> $state The exact current state.
     * @return array<string,mixed> The state now stored.
     */
    private static function release_held_relations(int $post_id, array $state): array
    {
        $held = self::normalized_term_ids($state['held_terms']['category'] ?? null);
        if (null === $held || ! self::restore_category_relations($post_id, $held)) {
            return $state;
        }
        $settled = $state;
        unset($settled['held_terms'], $settled['candidate_terms']);
        return self::compare_and_swap_state($post_id, $state, $settled) ? $settled : $state;
    }

    /**
     * The assurance state a hold entry stores, without its request-local
     * bookkeeping.
     *
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     */
    private static function hold_state_from_entry(array $entry, string $state): array
    {
        unset($entry['kind'], $entry['frame'], $entry['scope_exit'], $entry['written_state']);
        $entry['state'] = $state;
        return $entry;
    }

    /**
     * Store an assurance state through the metadata API with its exact
     * values. The API unslashes what it is given, so values are slashed
     * first; quotes and backslashes in held bytes survive.
     *
     * @param array<string,mixed> $state
     */
    private static function store_state(int $post_id, array $state): void
    {
        update_post_meta($post_id, self::STATE_META, function_exists('wp_slash') ? wp_slash($state) : $state);
    }

    /** @param mixed $value */
    private static function unslashed($value): string
    {
        $value = (string) $value;
        return function_exists('wp_unslash') ? (string) wp_unslash($value) : stripslashes($value);
    }

    private static function slashed(string $value): string
    {
        return function_exists('wp_slash') ? (string) wp_slash($value) : $value;
    }

    private function is_gutenberg_meta_box_loader_request(): bool
    {
        return isset($_GET['meta-box-loader']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- request classification only.
            && '1' === sanitize_text_field(wp_unslash((string) $_GET['meta-box-loader'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- request classification only.
    }

    /**
     * Publishing never waits on Encypher unless a site admin asked it to.
     *
     * A new install has no stored value and therefore publishes immediately
     * and signs when the signer is available. An explicit stored value, in
     * either direction, is always honored: this is a local WordPress choice
     * and needs no server authorization.
     */
    public static function protected_publish_enabled(): bool
    {
        $settings = get_option('encypher_provenance_settings', []);
        if (! is_array($settings) || ! array_key_exists('protected_publish_enabled', $settings)) {
            return false;
        }

        return ! empty($settings['protected_publish_enabled']);
    }

    /**
     * True while the site publishes without waiting for a signature.
     */
    public static function fail_open(): bool
    {
        return ! self::protected_publish_enabled();
    }

    /**
     * WordPress authority for the audited emergency release of one item.
     * Releasing an unsigned change publishes it, so the caller needs the
     * site's release policy (by default site administration and publishing,
     * which a newsroom can map onto a desk role through the Encypher
     * capability filter), the publish capability core mapped for this post
     * type, and edit authority over the item once it exists. A post type
     * core does not know has no publish capability and is refused.
     */
    public static function may_publish_without_protection(string $post_type, int $post_id): bool
    {
        if (! current_user_can(Access::RELEASE_UNSIGNED)) {
            return false;
        }
        $type = function_exists('get_post_type_object') ? get_post_type_object($post_type) : null;
        $publish = is_object($type) && isset($type->cap->publish_posts) ? (string) $type->cap->publish_posts : '';
        if ('' === $publish || ! current_user_can($publish)) {
            return false;
        }
        return $post_id <= 0 || current_user_can('edit_post', $post_id);
    }


    /**
     * Whether the protected-publish policy covers this post right now.
     */
    public static function applies_to_post(int $post_id): bool
    {
        $post_type = $post_id > 0 ? (string) get_post_type($post_id) : 'post';

        return self::policy_applies_to(['post_type' => $post_type], $post_id);
    }

    /**
     * Whether the protected-publish policy covers a post.
     *
     * With no incoming terms the post's stored terms decide, as for a post
     * already on the desk. Publication admission passes the effective terms
     * the insertion will leave behind, keyed by taxonomy; an unresolved
     * taxonomy (null) fails closed, so an assignment this class cannot read
     * never weakens protection.
     *
     * @param array<string,mixed>                  $data
     * @param array<string,array<int,int>|null>|null $incoming_terms
     */
    private static function policy_applies_to(array $data, int $post_id, ?array $incoming_terms = null): bool
    {
        if (! self::protected_publish_enabled()) {
            return false;
        }
        $settings = get_option('encypher_provenance_settings', []);
        $settings = is_array($settings) ? $settings : [];
        // Plugin activation alone must not alter WordPress publication
        // semantics. Protected publishing starts only after a connection has
        // delivered a site or workspace credential.
        if (! ConnectionSecurity::site_connected()) {
            return false;
        }

        $post_type = sanitize_key((string) ($data['post_type'] ?? ($post_id > 0 ? get_post_type($post_id) : 'post')));
        $types = isset($settings['post_types']) && is_array($settings['post_types'])
            ? array_map('sanitize_key', $settings['post_types'])
            : ['post', 'page'];
        if (! in_array($post_type, $types, true)) {
            return false;
        }

        $roles = isset($settings['protected_publish_roles'])
            && is_array($settings['protected_publish_roles'])
            ? array_values(array_filter(array_map('sanitize_key', $settings['protected_publish_roles'])))
            : [];
        if (function_exists('wp_roles')) {
            $role_registry = wp_roles();
            $known_roles = is_object($role_registry) && isset($role_registry->roles) && is_array($role_registry->roles)
                ? array_keys($role_registry->roles)
                : [];
            $roles = array_values(array_intersect($roles, array_map('sanitize_key', $known_roles)));
        }
        if (! empty($roles) && get_current_user_id() > 0) {
            $user = wp_get_current_user();
            if (empty(array_intersect($roles, (array) $user->roles))) {
                return false;
            }
        }

        $term_policy = self::configured_term_policy($settings);
        if ([] !== $term_policy && ($post_id > 0 || null !== $incoming_terms)) {
            $matched = false;
            foreach ($term_policy as $taxonomy => $protected) {
                if (null !== $incoming_terms && array_key_exists($taxonomy, $incoming_terms)) {
                    $incoming = $incoming_terms[$taxonomy];
                    if (null === $incoming || [] !== array_intersect($incoming, array_keys($protected))) {
                        $matched = true;
                        break;
                    }
                    continue;
                }
                if ($post_id > 0 && has_term(array_values($protected), $taxonomy, $post_id)) {
                    $matched = true;
                    break;
                }
            }
            if (! $matched) {
                return false;
            }
        }

        return (bool) apply_filters('encypher_protected_publish_applies', true, $post_id, $data, $settings);
    }

    /**
     * The configured protected terms that still exist, by taxonomy, as
     * term id => slug. Configured slugs that resolve to nothing are no
     * policy, exactly as before.
     *
     * @param array<string,mixed> $settings
     * @return array<string,array<int,string>>
     */
    private static function configured_term_policy(array $settings): array
    {
        $configured = isset($settings['protected_publish_terms']) && is_array($settings['protected_publish_terms'])
            ? $settings['protected_publish_terms']
            : [];
        $policy = [];
        foreach ($configured as $taxonomy => $slugs) {
            $taxonomy = sanitize_key((string) $taxonomy);
            if (! taxonomy_exists($taxonomy) || ! is_array($slugs)) {
                continue;
            }
            $terms = [];
            foreach (array_unique(array_filter(array_map('sanitize_title', $slugs))) as $slug) {
                $term = function_exists('get_term_by') ? get_term_by('slug', $slug, $taxonomy) : null;
                if (is_object($term) && (int) ($term->term_id ?? 0) > 0) {
                    $terms[(int) $term->term_id] = (string) $slug;
                }
            }
            if ([] !== $terms) {
                $policy[$taxonomy] = $terms;
            }
        }
        return $policy;
    }

    /**
     * The terms each policy taxonomy will carry once this insertion and its
     * request finish, resolved with core's own precedence: an explicit REST
     * term field wins; then `tax_input`, when the user may assign that
     * taxonomy (it is applied after `post_category` and `tags_input`); then
     * `post_category` or `tags_input`; then the stored terms of an existing
     * post; then the taxonomy default core assigns to an empty set. An
     * explicit empty value clears.
     *
     * @param array<string,mixed>       $request_postarr The caller's own fields.
     * @param array<string,mixed>       $postarr         Core's merged insertion.
     * @param array<string,mixed>|null  $frame
     * @return array<string,array<int,int>|null>|null Null when no term policy is configured.
     */
    private static function incoming_policy_terms(
        string $post_type,
        int $post_id,
        array $request_postarr,
        array $postarr,
        ?array $frame,
        string $status
    ): ?array {
        $settings = get_option('encypher_provenance_settings', []);
        $term_policy = self::configured_term_policy(is_array($settings) ? $settings : []);
        if ([] === $term_policy) {
            return null;
        }
        $incoming = [];
        foreach (array_keys($term_policy) as $taxonomy) {
            if (function_exists('is_object_in_taxonomy') && ! is_object_in_taxonomy($post_type, $taxonomy)) {
                $incoming[$taxonomy] = [];
                continue;
            }
            $incoming[$taxonomy] = self::incoming_taxonomy_terms(
                $taxonomy,
                $post_type,
                $post_id,
                $request_postarr + $postarr,
                $frame,
                $status
            );
        }
        return $incoming;
    }

    /**
     * @param array<string,mixed>      $postarr
     * @param array<string,mixed>|null $frame
     * @return array<int,int>|null
     */
    private static function incoming_taxonomy_terms(
        string $taxonomy,
        string $post_type,
        int $post_id,
        array $postarr,
        ?array $frame,
        string $status
    ): ?array {
        // A REST term field is assigned by the controller after the row is
        // written, replacing whatever the insertion assigned.
        if (is_array($frame) && 'rest' === $frame['kind'] && array_key_exists($taxonomy, $frame['terms'])) {
            return $frame['terms'][$taxonomy];
        }
        $tax_input = $postarr['tax_input'] ?? null;
        if (is_array($tax_input) && array_key_exists($taxonomy, $tax_input)) {
            $object = function_exists('get_taxonomy') ? get_taxonomy($taxonomy) : null;
            $assign = is_object($object) && isset($object->cap->assign_terms) ? (string) $object->cap->assign_terms : '';
            if ('' !== $assign && current_user_can($assign)) {
                $resolved = self::resolve_term_values($taxonomy, $tax_input[$taxonomy]);
                return [] === $resolved && 'category' !== $taxonomy
                    ? self::default_terms($taxonomy, $post_type, $status, true)
                    : $resolved;
            }
            // Core ignores an assignment the user may not make.
        }
        if ('category' === $taxonomy) {
            $categories = $postarr['post_category'] ?? [];
            $categories = is_array($categories)
                ? array_values(array_unique(array_filter(array_map('intval', $categories))))
                : [];
            return [] === $categories
                ? self::default_terms('category', $post_type, $status, false)
                : $categories;
        }
        if ('post_tag' === $taxonomy && array_key_exists('tags_input', $postarr)) {
            return self::resolve_term_values('post_tag', $postarr['tags_input']);
        }
        $stored = $post_id > 0 ? self::stored_term_ids($taxonomy, $post_id) : [];
        return [] === $stored ? self::default_terms($taxonomy, $post_type, $status, true) : $stored;
    }

    /**
     * Term ids for raw term input as core's wp_set_post_terms() reads it:
     * ids for a hierarchical taxonomy, names or slugs otherwise. A name that
     * does not exist yet becomes a new term, which no configured slug names.
     *
     * @param mixed $values
     * @return array<int,int>|null Null when the value cannot be read.
     */
    private static function resolve_term_values(string $taxonomy, $values): ?array
    {
        if (is_string($values)) {
            $values = explode(',', trim($values, " \n\t\r\0\x0B,"));
        }
        if (! is_array($values)) {
            return null;
        }
        $hierarchical = function_exists('is_taxonomy_hierarchical') && is_taxonomy_hierarchical($taxonomy);
        $ids = [];
        foreach (array_filter($values) as $value) {
            if ($hierarchical || is_int($value)) {
                $id = (int) $value;
                if ($id > 0) {
                    $ids[] = $id;
                }
                continue;
            }
            if (! is_scalar($value)) {
                return null;
            }
            $name = trim((string) $value);
            if ('' === $name || ! function_exists('term_exists')) {
                continue;
            }
            $found = term_exists($name, $taxonomy);
            if (is_array($found)) {
                $ids[] = (int) ($found['term_id'] ?? 0);
            } elseif (is_numeric($found)) {
                $ids[] = (int) $found;
            }
        }
        return array_values(array_unique(array_filter($ids)));
    }

    /** @return array<int,int> */
    private static function stored_term_ids(string $taxonomy, int $post_id): array
    {
        if (! function_exists('wp_get_object_terms')) {
            return [];
        }
        $terms = wp_get_object_terms($post_id, $taxonomy, ['fields' => 'ids']);
        return is_array($terms) ? array_values(array_map('intval', $terms)) : [];
    }

    /**
     * The default core assigns to an empty set: the default category for the
     * post types core requires one for, and a registered taxonomy default.
     *
     * @return array<int,int>
     */
    private static function default_terms(string $taxonomy, string $post_type, string $status, bool $registered_default): array
    {
        if ('auto-draft' === $status) {
            return [];
        }
        if ('category' === $taxonomy) {
            $types = array_merge((array) apply_filters('default_category_post_types', []), ['post']);
            $default = (int) get_option('default_category', 0);
            return in_array($post_type, $types, true) && $default > 0 ? [$default] : [];
        }
        if (! $registered_default) {
            return [];
        }
        $default = (int) get_option('default_term_' . $taxonomy, 0);
        return $default > 0 ? [$default] : [];
    }

    /**
     * The terms core's wp_publish_post() leaves on a promoted scheduled
     * post: the stored terms, or the taxonomy default when there are none.
     *
     * @return array<string,array<int,int>|null>|null
     */
    private static function promotion_policy_terms(object $post): ?array
    {
        $settings = get_option('encypher_provenance_settings', []);
        $term_policy = self::configured_term_policy(is_array($settings) ? $settings : []);
        if ([] === $term_policy) {
            return null;
        }
        $terms = [];
        foreach (array_keys($term_policy) as $taxonomy) {
            $stored = self::stored_term_ids($taxonomy, (int) $post->ID);
            if ([] === $stored) {
                $default = (int) get_option('category' === $taxonomy ? 'default_category' : 'default_term_' . $taxonomy, 0);
                $stored = $default > 0 ? [$default] : [];
            }
            $terms[$taxonomy] = $stored;
        }
        return $terms;
    }

    /**
     * Whether this insertion is an authorized emergency publication, under
     * the same authority as the release. A new item has no id yet, so its
     * post type and the site policy decide.
     *
     * This is the pre-hold action only. A held candidate is released by the
     * generation-bound release ({@see publish_without_protection()}), never
     * replaced by a save. Gutenberg's legacy meta-box request carries the
     * classic form fields from page load, not a decision, so it is never a
     * bypass. A refused bypass falls through to ordinary protected admission,
     * which keeps the edit.
     */
    private function emergency_bypass_requested(int $post_id, string $post_type, array $data, string $frame_id): bool
    {
        self::$verified_emergency_reason = '';
        if ($post_id > 0 && self::holds_candidate(get_post_meta($post_id, self::STATE_META, true))) {
            return false;
        }
        $form_requested = false;
        if (isset($_POST['encypher_emergency_unsigned']) && ! $this->is_gutenberg_meta_box_loader_request()) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below before use.
            $nonce = isset($_POST['encypher_emergency_nonce']) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- this is the nonce, verified below.
                ? sanitize_text_field(wp_unslash((string) $_POST['encypher_emergency_nonce'])) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- this is the nonce, verified below.
                : '';
            $reason = isset($_POST['encypher_emergency_reason']) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- paired with the nonce below.
                ? sanitize_text_field(wp_unslash((string) $_POST['encypher_emergency_reason'])) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- used only after the nonce below verifies.
                : '';
            $form_requested = '' !== $reason && wp_verify_nonce($nonce, 'encypher_emergency_publish_' . $post_id);
            if ($form_requested) {
                self::$verified_emergency_reason = $reason;
            }
        }
        // The REST intent belongs to the frame the controller's own prepared
        // insertion carried here, never to a nested or later insertion.
        $frame = self::frame($frame_id);
        $rest_requested = is_array($frame)
            && 'rest' === $frame['kind']
            && '' !== (string) $frame['emergency'];
        if ($rest_requested) {
            self::$verified_emergency_reason = (string) $frame['emergency'];
        }
        $requested = (bool) apply_filters('encypher_protected_publish_bypass', $rest_requested || $form_requested, $post_id, $data);
        return $requested
            && '' !== self::$verified_emergency_reason
            && self::may_publish_without_protection($post_type, $post_id);
    }

    /**
     * Open a request frame for every REST post type a newsroom can publish
     * through, not only posts and pages.
     */
    public function register_rest_frames(): void
    {
        foreach (self::rest_post_types() as $type) {
            add_filter('rest_pre_insert_' . (string) $type->name, [$this, 'open_rest_frame'], 1000, 2);
        }
    }

    /** @return array<int,object> */
    private static function rest_post_types(): array
    {
        if (! function_exists('get_post_types')) {
            return [];
        }
        $types = [];
        foreach ((array) get_post_types(['show_in_rest' => true], 'objects') as $type) {
            if (is_object($type) && 'attachment' !== (string) ($type->name ?? '')) {
                $types[] = $type;
            }
        }
        return $types;
    }

    public function emergency_rest_arguments(array $endpoints): array
    {
        $routes = [];
        foreach (self::rest_post_types() as $type) {
            $namespace = ! empty($type->rest_namespace) ? (string) $type->rest_namespace : 'wp/v2';
            $base = ! empty($type->rest_base) ? (string) $type->rest_base : (string) $type->name;
            $routes[] = preg_quote('/' . trim($namespace, '/') . '/' . trim($base, '/'), '#');
        }
        $pattern = [] === $routes
            ? '#^/wp/v2/(posts|pages)(?:/|$)#'
            : '#^(?:' . implode('|', $routes) . ')(?:/|$)#';
        foreach ($endpoints as $route => &$handlers) {
            if (! preg_match($pattern, (string) $route)) {
                continue;
            }
            foreach ($handlers as &$handler) {
                if (! is_array($handler) || ! isset($handler['methods'])) {
                    continue;
                }
                $handler['args']['encypher_emergency_unsigned'] = ['type' => 'boolean', 'default' => false];
                $handler['args']['encypher_emergency_reason'] = [
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                    'description' => 'Required audit reason when encypher_emergency_unsigned is true.',
                ];
            }
            unset($handler);
        }
        unset($handlers);
        return $endpoints;
    }

    /**
     * Open the frame for one REST insertion and carry its private token on
     * the prepared insertion. The token is minted here; nothing a client
     * sends can name or forge it, because the controller builds the
     * prepared object from known fields only and the token is random.
     *
     * @param mixed $prepared_post
     * @return mixed
     */
    public function open_rest_frame($prepared_post, $request)
    {
        if (is_wp_error($prepared_post) || ! is_object($prepared_post) || ! $request instanceof WP_REST_Request) {
            return $prepared_post;
        }
        $reason = '';
        if ($request->get_param('encypher_emergency_unsigned')) {
            $raw = $request->get_param('encypher_emergency_reason');
            $reason = is_string($raw) ? sanitize_text_field($raw) : '';
            if ('' === trim($reason)) {
                return new WP_Error('unprotected_publish_reason_required', __('An audit reason is required to publish without protection.', 'encypher-provenance'), ['status' => 400]);
            }
        }
        $post_type = (string) ($prepared_post->post_type ?? '');
        $token = self::mint_token();
        $prepared_post->encypher_insertion_token = $token;
        self::$frames[] = [
            'id' => $token,
            'kind' => 'rest',
            'request' => spl_object_id($request),
            // The controller assigns this request's terms after the row is
            // written; a held update rewrites its URL-defining category here.
            'request_object' => $request,
            'post_id' => (int) ($prepared_post->ID ?? 0),
            'post_type' => $post_type,
            'emergency' => $reason,
            'terms' => self::rest_requested_terms($post_type, $request),
            'entered' => false,
            'depth' => 0,
            'bound' => 0,
            'admission' => null,
            'retain' => null,
        ];
        return $prepared_post;
    }

    /**
     * The term fields this REST request assigns, by taxonomy name, read from
     * each taxonomy's actual REST base. A field that is not a list of ids is
     * unresolved (null) and fails closed.
     *
     * @return array<string,array<int,int>|null>
     */
    private static function rest_requested_terms(string $post_type, WP_REST_Request $request): array
    {
        if ('' === $post_type || ! function_exists('get_object_taxonomies')) {
            return [];
        }
        $terms = [];
        foreach ((array) get_object_taxonomies($post_type, 'objects') as $taxonomy) {
            if (! is_object($taxonomy) || empty($taxonomy->show_in_rest)) {
                continue;
            }
            $base = ! empty($taxonomy->rest_base) ? (string) $taxonomy->rest_base : (string) $taxonomy->name;
            $value = $request->get_param($base);
            if (null === $value) {
                continue;
            }
            if (! is_array($value)) {
                $terms[(string) $taxonomy->name] = null;
                continue;
            }
            $ids = [];
            foreach ($value as $id) {
                if (! is_numeric($id)) {
                    $ids = null;
                    break;
                }
                if ((int) $id > 0) {
                    $ids[] = (int) $id;
                }
            }
            $terms[(string) $taxonomy->name] = null === $ids ? null : array_values(array_unique($ids));
        }
        return $terms;
    }

    /**
     * Close the frames this REST request opened, and drop any admission they
     * bound that its completion never consumed: a terms or meta failure ends
     * the request before `wp_after_insert_post`, and the candidate stays
     * held. Frames of an enclosing request are untouched.
     *
     * @param mixed $response
     * @param mixed $handler
     * @param mixed $request
     * @return mixed
     */
    public function close_rest_frames($response, $handler = null, $request = null)
    {
        if (! $request instanceof WP_REST_Request) {
            return $response;
        }
        $request_id = spl_object_id($request);
        $closed = [];
        foreach (self::$frames as $index => $frame) {
            if ('rest' === $frame['kind'] && $request_id === $frame['request']) {
                $closed[] = $frame['id'];
                unset(self::$frames[$index]);
            }
        }
        self::$frames = array_values(self::$frames);
        if ([] !== $closed) {
            foreach (self::$bound as $post_id => $admissions) {
                self::$bound[$post_id] = array_values(array_filter(
                    $admissions,
                    static fn(array $admission): bool => ! in_array((string) ($admission['frame'] ?? ''), $closed, true)
                ));
                if ([] === self::$bound[$post_id]) {
                    unset(self::$bound[$post_id]);
                }
            }
        }
        return $response;
    }

    /**
     * Enter this insertion's frame: the REST frame its prepared insertion
     * names, or a new native frame for any other wp_insert_post() call.
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed> $postarr
     */
    private static function enter_frame(array $data, array $postarr): string
    {
        $depth = self::insertion_depth();
        // A native frame at this depth or deeper that never reached its
        // `wp_insert_post` belongs to a call that already failed: no live
        // call can still be running at or below the one entering now.
        foreach (self::$frames as $index => $frame) {
            if ('native' === $frame['kind'] && (int) $frame['depth'] >= $depth) {
                unset(self::$frames[$index]);
            }
        }
        self::$frames = array_values(self::$frames);
        $token = (string) ($postarr['encypher_insertion_token'] ?? '');
        if ('' !== $token) {
            for ($index = count(self::$frames) - 1; $index >= 0; --$index) {
                $frame = self::$frames[$index];
                if ('rest' === $frame['kind'] && empty($frame['entered']) && hash_equals($frame['id'], $token)) {
                    self::$frames[$index]['entered'] = true;
                    self::$frames[$index]['depth'] = $depth;
                    return $frame['id'];
                }
            }
        }
        $id = self::mint_token();
        self::$frames[] = [
            'id' => $id,
            'kind' => 'native',
            'request' => 0,
            'request_object' => null,
            'post_id' => (int) ($postarr['ID'] ?? 0),
            'post_type' => (string) ($data['post_type'] ?? ($postarr['post_type'] ?? 'post')),
            'emergency' => '',
            'terms' => [],
            'entered' => true,
            'depth' => $depth,
            'bound' => 0,
            'admission' => null,
            'retain' => null,
        ];
        return $id;
    }

    /**
     * How many core wp_insert_post() calls are running on this stack. The
     * filter and the `wp_insert_post` action of one call see the same
     * number, and a call nested inside its hooks sees a larger one, so the
     * number is the call's identity among the frames in flight.
     */
    private static function insertion_depth(): int
    {
        $depth = 0;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $call) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- call identity, not debugging; arguments are not captured.
            if ('wp_insert_post' === ($call['function'] ?? '') && ! isset($call['class'])) {
                ++$depth;
            }
        }
        return $depth;
    }

    /** @return array<string,mixed>|null */
    private static function frame(string $id): ?array
    {
        foreach (self::$frames as $frame) {
            if ($frame['id'] === $id) {
                return $frame;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $admission */
    private static function set_frame_admission(string $id, array $admission): void
    {
        foreach (self::$frames as $index => $frame) {
            if ($frame['id'] === $id) {
                self::$frames[$index]['admission'] = $admission;
                return;
            }
        }
    }

    /**
     * Bind the frame of the insertion that just wrote $post_id to that id,
     * before its deferred completion. The frame is the one entered by this
     * same wp_insert_post() call: the innermost entered, unbound frame at
     * this call depth. There is no "nearest frame of this type" fallback;
     * an update frame that names another id binds nothing. Native frames
     * deeper than this call belong to nested insertions that never reached
     * their own `wp_insert_post`, so they failed, and are discarded without
     * consuming anything of this one.
     *
     * @param mixed $post
     */
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- wp_insert_post callback contract retains update; binding follows insertion depth and post identity.
    public function bind_insert_frame($post_id, $post = null, $update = false): void
    {
        $post_id = (int) $post_id;
        // Hooks this class emits after its own storage-fenced write are not
        // an insertion and bind nothing.
        if ($post_id < 1 || ! is_object($post) || self::is_synthetic_lifecycle($post_id, $post)) {
            return;
        }
        $depth = self::insertion_depth();
        foreach (self::$frames as $index => $frame) {
            if ('native' === $frame['kind'] && (int) $frame['depth'] > $depth) {
                unset(self::$frames[$index]);
            }
        }
        self::$frames = array_values(self::$frames);
        $index = -1;
        for ($candidate = count(self::$frames) - 1; $candidate >= 0; --$candidate) {
            $frame = self::$frames[$candidate];
            if (! empty($frame['entered']) && 0 === (int) $frame['bound'] && (int) $frame['depth'] === $depth) {
                $index = $candidate;
                break;
            }
        }
        if ($index < 0) {
            return;
        }
        $frame = self::$frames[$index];
        if ((int) $frame['post_id'] > 0 && (int) $frame['post_id'] !== $post_id) {
            return;
        }
        if (is_array($frame['admission'])) {
            self::$bound[$post_id][] = $frame['admission'] + ['frame' => $frame['id']];
        }
        if ('native' === $frame['kind']) {
            array_splice(self::$frames, $index, 1);
            return;
        }
        self::$frames[$index]['bound'] = $post_id;
        self::$frames[$index]['admission'] = null;
    }

    /** @return array<string,mixed>|null The innermost admission bound to this post. */
    private static function take_bound_entry(int $post_id): ?array
    {
        if (empty(self::$bound[$post_id])) {
            return null;
        }
        $admission = array_pop(self::$bound[$post_id]);
        if ([] === self::$bound[$post_id]) {
            unset(self::$bound[$post_id]);
        }
        return is_array($admission) ? $admission : null;
    }

    /**
     * A cryptographically random token. Without a secure source there is no
     * unforgeable frame or work identity, so the caller fails rather than
     * receive a predictable one.
     */
    private static function mint_token(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Complete the admission this insertion's frame decided. Core fires this
     * once the row, terms and meta are all saved; REST fires it itself only
     * after its terms and meta succeeded.
     */
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- wp_after_insert_post retains update and prior post; this callback completes the admission bound to this insertion's frame.
    public function after_insert(int $post_id, $post, bool $update, $post_before): void
    {
        if (self::is_synthetic_lifecycle($post_id, $post) || (class_exists(TermsNotice::class) && TermsNotice::is_writing()) || wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        $admission = self::take_bound_entry($post_id);
        if (null === $admission) {
            return;
        }
        $kind = (string) ($admission['kind'] ?? 'hold');
        if ('covered' === $kind) {
            $this->recheck_covered_save($post_id);
            return;
        }
        if ('bypass' === $kind) {
            $this->record_emergency_publication($post_id, $admission);
            return;
        }
        if ('retire' === $kind) {
            $this->retire_after_write($post_id, $admission);
            return;
        }
        // The admission describes a row this request held. If that row or
        // its provisional state is no longer what admission left, a newer
        // decision owns the post and this completion is stale.
        $written = is_array($admission['written_state'] ?? null) ? $admission['written_state'] : null;
        if (
            (null !== $written && $written !== get_post_meta($post_id, self::STATE_META, true))
            || (empty($admission['was_public']) && 'pending' !== (string) get_post_status($post_id))
        ) {
            return;
        }
        if (
            ! empty($admission['scope_exit'])
            && ! self::policy_applies_to(['post_type' => (string) get_post_type($post_id)], $post_id)
            && self::candidate_relations_landed($post_id, $admission)
        ) {
            // Core confirmed the assignment that takes the article off the
            // protected desk: the categories it asked for are the ones now
            // stored. It publishes as an ordinary article.
            $this->complete_scope_exit($post_id, $post, $admission);
            return;
        }
        if (! empty($admission['scope_exit']) && is_array($admission['held_terms'] ?? null)) {
            // A desk exit whose assignment did not land as asked is no
            // exit. Whatever core left behind is replaced by the categories
            // the held public URL is built from.
            self::restore_category_relations(
                $post_id,
                self::normalized_term_ids($admission['held_terms']['category'] ?? null) ?? []
            );
        }
        // Still protected: a failed or ignored scope reduction stays held,
        // and so does every protected candidate.
        $this->open_hold($post_id, $admission);
    }

    /**
     * Record an authorized pre-hold emergency publication. Admission only
     * admits one when no candidate is held. The record replaces exactly the
     * state observed here, or is inserted only while none exists, so a hold
     * written meanwhile by a nested save or a concurrent request owns the
     * post and its candidate and is never replaced. The prior outcome and
     * the audit event follow only a record this call actually wrote.
     *
     * @param array<string,mixed> $admission
     */
    private function record_emergency_publication(int $post_id, array $admission): void
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'post_meta');
        }
        $previous_state = get_post_meta($post_id, self::STATE_META, true);
        if (self::holds_candidate($previous_state)) {
            return;
        }
        $generation = self::mint_generation($post_id);
        $reason = (string) ($admission['reason'] ?? '');
        $post = get_post($post_id);
        $state = [
            'state' => 'emergency_unsigned',
            'publication_generation' => $generation,
            'requested_status' => (string) ($admission['requested_status'] ?? 'publish'),
            'requested_at' => gmdate('c'),
            'actor_id' => get_current_user_id(),
            'reason' => $reason,
        ];
        if (is_object($post)) {
            // The decision authorizes these exact bytes and inputs. A
            // scheduled release made of anything else is held at promotion.
            $state['authorized_body'] = md5((string) ($post->post_content ?? ''));
            $state['authorized_input'] = Rest::signing_input_fingerprint($post);
        }
        $recorded = is_array($previous_state)
            ? self::compare_and_swap_state($post_id, $previous_state, $state)
            : self::insert_state_if_absent($post_id, $state);
        if (! $recorded) {
            if (
                ! self::holds_candidate(get_post_meta($post_id, self::STATE_META, true))
                && class_exists(ErrorLog::class)
            ) {
                // No newer hold owns the post, yet the record could not be
                // written: the unsigned publication must not go unnoticed.
                ErrorLog::record_failure(
                    $post_id,
                    'emergency_record_unavailable',
                    __('The emergency publication could not be recorded.', 'encypher-provenance'),
                    'protected_publish'
                );
            }
            return;
        }
        if (is_array($previous_state)) {
            self::discard_outcome($post_id, (string) ($previous_state['publication_generation'] ?? ''));
        }
        self::append_event($post_id, 'emergency_unsigned_publish', [
            'event_id' => 'emergency:' . $post_id . ':' . $generation,
            'generation' => $generation,
            'requested_status' => (string) ($admission['requested_status'] ?? 'publish'),
            'reason_code' => 'authorized_emergency_publication',
            'reason_text' => $reason,
        ]);
    }

    /**
     * Insert the assurance row only while the post has none.
     *
     * @param array<string,mixed> $state
     */
    private static function insert_state_if_absent(int $post_id, array $state): bool
    {
        global $wpdb;

        if (
            ! isset($wpdb->postmeta)
            || ! is_string($wpdb->postmeta)
            || '' === $wpdb->postmeta
            || ! is_callable([$wpdb, 'prepare'])
            || ! is_callable([$wpdb, 'query'])
        ) {
            return false !== add_post_meta($post_id, self::STATE_META, function_exists('wp_slash') ? wp_slash($state) : $state, true)
                && $state === get_post_meta($post_id, self::STATE_META, true);
        }
        $serialized = function_exists('maybe_serialize')
            ? maybe_serialize($state)
            : serialize($state); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- standalone fallback serializes plugin-owned assurance state only.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- wpdb owns the table; NOT EXISTS makes the insert conditional on no assurance row.
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value)
             SELECT %d, %s, %s FROM DUAL
             WHERE NOT EXISTS (
                 SELECT 1 FROM {$wpdb->postmeta} existing
                 WHERE existing.post_id = %d AND existing.meta_key = %s
             )
             /* encypher-assurance-state-insert */",
            $post_id,
            self::STATE_META,
            $serialized,
            $post_id,
            self::STATE_META
        ));
        if (is_numeric($inserted) && (int) $inserted > 0) {
            CoverageProjection::mark_dirty($post_id);
        }
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'post_meta');
        }
        return 1 === (int) $inserted && $state === get_post_meta($post_id, self::STATE_META, true);
    }

    /**
     * Hold one admitted candidate under a new publication generation and ask
     * for its signature.
     *
     * @param array<string,mixed> $admission
     */
    private function open_hold(int $post_id, array $admission): void
    {
        // A protected update's provisional state already named its
        // generation; an editor may have seen it, so it is kept.
        $generation = (string) ($admission['publication_generation'] ?? '');
        $generation = '' !== $generation ? $generation : self::mint_generation($post_id);
        $previous_state = get_post_meta($post_id, self::STATE_META, true);
        if (is_array($previous_state) && $generation !== (string) ($previous_state['publication_generation'] ?? '')) {
            self::discard_outcome($post_id, (string) ($previous_state['publication_generation'] ?? ''));
        }
        $state = self::hold_state_from_entry(
            $admission,
            ! empty($admission['was_public']) ? 'preparing_update' : 'preparing'
        );
        $state['publication_generation'] = $generation;
        if (empty($state['was_public'])) {
            // A first publication's candidate is the held row itself, which
            // signing reads and never writes. Its terminal swap publishes
            // only this exact row.
            $row = self::first_publication_row($post_id);
            if (null !== $row) {
                $state['held_row'] = $row;
            }
        }
        self::store_state($post_id, $state);
        update_post_meta($post_id, '_encypher_protected_policy_applies', 1);
        self::append_event($post_id, 'publication_held', [
            'event_id' => 'hold:' . $post_id . ':' . $generation,
            'generation' => $generation,
            'requested_status' => (string) ($state['requested_status'] ?? 'publish'),
            'actor_id' => (int) ($state['actor_id'] ?? 0),
            'reason_code' => ! empty($state['was_public']) ? 'protected_update' : 'protected_publication',
            'payload' => ['was_public' => ! empty($state['was_public'])],
        ]);
        do_action('encypher_publication_held', $post_id, $state);
        if (! self::has_authorized_row($state)) {
            // A hold that does not record what it may publish could never
            // commit. It stays off the site and fails now, with the recovery
            // that can work, instead of waiting on a signature it cannot use.
            $this->fail_unrecorded_row($post_id, $state);
            return;
        }
        $this->rest->request_signing($post_id, ! empty($state['was_public']));
    }

    /**
     * A save admission found covered, rechecked once its signed declarations
     * are saved. Gutenberg writes REST meta and Classic writes its boxes
     * after the row, so a metadata-only edit is visible only here. A public
     * article the committed signature no longer covers is held as an update
     * whose candidate is the current row, and signed again; its bytes do not
     * change, so nothing unsigned becomes public.
     */
    private function recheck_covered_save(int $post_id): void
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'post_meta');
        }
        $post = get_post($post_id);
        if (! is_object($post) || 'publish' !== (string) ($post->post_status ?? '')) {
            return;
        }
        $state = get_post_meta($post_id, self::STATE_META, true);
        if (is_array($state) && in_array((string) ($state['state'] ?? ''), self::PENDING_STATES, true)) {
            return;
        }
        if (
            ! self::policy_applies_to(['post_type' => (string) ($post->post_type ?? 'post')], $post_id)
            || Rest::committed_signature_covers_candidate($post)
        ) {
            return;
        }
        $admission = [
            'requested_status' => 'publish',
            'requested_at' => gmdate('c'),
            'actor_id' => (int) get_current_user_id(),
            'was_public' => true,
            'prior_status' => 'publish',
            'held_status' => 'publish',
            'held_instance_id' => (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true),
            'held_generation_meta' => self::capture_generation_meta($post_id),
        ];
        foreach (self::HELD_FIELDS as $field) {
            $admission['candidate_' . $field] = (string) ($post->{'post_' . $field} ?? '');
            $admission['held_' . $field] = (string) ($post->{'post_' . $field} ?? '');
        }
        $this->open_hold($post_id, $admission);
    }

    /**
     * Restore the requested publication of a confirmed protected-desk exit.
     *
     * The restore is one nested WordPress save, so core's own publication
     * hooks run (including scheduling a future post) and so does ordinary
     * automatic signing, exactly once: defaults, opt-outs and the master
     * pause decide it there, and the enclosing save's barrier then skips.
     *
     * @param mixed               $post      The enclosing save's post object.
     * @param array<string,mixed> $admission
     */
    private function complete_scope_exit(int $post_id, $post, array $admission): void
    {
        $requested = (string) ($admission['requested_status'] ?? 'publish');
        $requested = in_array($requested, ['publish', 'future'], true) ? $requested : 'publish';
        $fields = ['ID' => $post_id, 'post_status' => $requested];
        $written = is_array($admission['written_state'] ?? null) ? $admission['written_state'] : null;
        $residual = null;
        if (! empty($admission['was_public'])) {
            if (null === $written) {
                return;
            }
            if (is_array($written['held_terms'] ?? null)) {
                // Core already stored the exit's categories. Until the
                // candidate's own row is written, the prior signed row must
                // keep its signed URL, so only the URL pin survives the claim.
                $residual = ['held_terms' => $written['held_terms']];
                if (! self::compare_and_swap_state($post_id, $written, $residual)) {
                    return;
                }
            } elseif (! self::delete_state_if($post_id, $written)) {
                // A newer decision owns this post now.
                return;
            }
            $fields = array_merge($fields, self::held_row_fields($admission, 'candidate_'));
            // A scheduled or back-dated candidate date is the requested one.
            $fields['edit_date'] = true;
        }
        self::$scope_releases[$post_id] = true;
        try {
            $result = wp_update_post(function_exists('wp_slash') ? wp_slash($fields) : $fields, true);
        } finally {
            unset(self::$scope_releases[$post_id]);
        }
        if (is_wp_error($result) || $post_id !== (int) $result) {
            if (null !== $written) {
                // The prior signed version stays public and the candidate
                // stays recoverable from the provisional hold.
                self::store_state($post_id, $written);
            }
            return;
        }
        if (null !== $residual) {
            // The candidate row and its categories are public together now.
            self::delete_state_if($post_id, $residual);
        }
        self::$automatic_signing_decided[$post_id] = true;
        // The enclosing save still holds the provisional row. REST builds
        // its response from that same object, so refresh it in place.
        $fresh = get_post($post_id);
        if (is_object($post) && is_object($fresh)) {
            foreach (get_object_vars($fresh) as $field => $value) {
                $post->{$field} = $value;
            }
        }
    }

    /**
     * Delete the assurance row only while it is exactly $expected.
     *
     * @param array<string,mixed> $expected
     */
    private static function delete_state_if(int $post_id, array $expected): bool
    {
        global $wpdb;

        if (
            isset($wpdb->postmeta)
            && is_string($wpdb->postmeta)
            && '' !== $wpdb->postmeta
            && is_callable([$wpdb, 'prepare'])
            && is_callable([$wpdb, 'query'])
        ) {
            $serialized = function_exists('maybe_serialize')
                ? maybe_serialize($expected)
                : serialize($expected); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- standalone fallback serializes plugin-owned assurance state only.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- wpdb owns the table; the bytewise predicate is the compare-and-delete.
            $deleted = $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->postmeta}
                 WHERE post_id = %d AND meta_key = %s AND BINARY meta_value = BINARY %s
                 /* encypher-assurance-state-delete */",
                $post_id,
                self::STATE_META,
                $serialized
            ));
            if (is_numeric($deleted) && (int) $deleted > 0) {
                CoverageProjection::mark_dirty($post_id);
            }
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete($post_id, 'post_meta');
            }
            return 1 === (int) $deleted;
        }
        if ($expected !== get_post_meta($post_id, self::STATE_META, true)) {
            return false;
        }
        return delete_post_meta($post_id, self::STATE_META);
    }

    public function after_status_transition(string $new_status, string $old_status, $post): void
    {
        if (! is_object($post)) {
            return;
        }
        $post_id = (int) ($post->ID ?? 0);
        // This class's own announcements of its storage-fenced writes are
        // decided already; a genuine save nested inside them is not one.
        if ($post_id <= 0 || self::is_synthetic_lifecycle($post_id, $post)) {
            return;
        }
        if (in_array($new_status, ['draft', 'pending', 'private', 'trash'], true) && $new_status !== $old_status) {
            // A withdrawal is decided once the row says so: core announces a
            // status change only after writing it, so a save that fails
            // leaves the hold and its candidate as they were. Moving a held
            // first publication to `pending` is no withdrawal, and a legacy
            // meta-box request never is one.
            $state = get_post_meta($post_id, self::STATE_META, true);
            if (self::withdraws_hold($state, $new_status) && ! $this->is_gutenberg_meta_box_loader_request()) {
                self::retire_withdrawn_publication($post_id, $state, $new_status);
            }
            return;
        }
        if ('publish' !== $new_status || 'publish' === $old_status) {
            return;
        }
        $state = get_post_meta($post_id, self::STATE_META, true);
        if (
            is_array($state)
            && 'signed_scheduled' === ($state['state'] ?? '')
            && RslExport::has_current_committed_text_provenance($post_id)
        ) {
            // Core promoted a covered scheduled publication. Its check was
            // already made durable before promotion; this keeps that work.
            // If this write fails, recovery finds the indexed work and
            // records the same transition.
            $released = self::promoted_schedule_state($post_id, $state, $post);
            if (self::persist_live_transition($post_id, $state, $released)) {
                self::dispatch_live_intent($post_id, $released);
            }
            return;
        }
        $this->hold_uncontrolled_publication($post_id, $old_status, $state);
    }

    /**
     * Backstop for a publication no admission saw.
     *
     * Core's wp_publish_post(), and any writer that changes the status row
     * directly and then announces it, reaches neither wp_insert_post_data
     * nor `publish_future_post`. This runs on the announcement. A protected
     * article that the committed signature does not cover is fenced back to
     * `pending`, then published the way an editor publishes it: one ordinary
     * wp_update_post() through admission, so core gives it the slug and
     * dates a publication gets, admission holds it, and it is signed once.
     *
     * This is not atomic non-exposure: the row was already public between
     * the writer's UPDATE and this hook, and a writer that never announces
     * the transition is not seen at all. It bounds the exposure to that
     * writer's own request. Insertions this class admitted, its own
     * releases, desk exits and a terminal swap's committed publication are
     * never touched.
     *
     * @param mixed $state
     */
    private function hold_uncontrolled_publication(int $post_id, string $old_status, $state): void
    {
        if (
            ! empty(self::$scope_releases[$post_id])
            || (class_exists(TermsNotice::class) && TermsNotice::is_writing())
            || (function_exists('wp_is_post_revision') && wp_is_post_revision($post_id))
            || (function_exists('wp_is_post_autosave') && wp_is_post_autosave($post_id))
            || self::insertion_owns_transition($post_id)
        ) {
            return;
        }
        if (
            is_array($state)
            && ! empty($state['terminal_evidence_pending'])
            && '' !== (string) ($state['committed_instance_id'] ?? '')
            && hash_equals(
                (string) $state['committed_instance_id'],
                (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true)
            )
        ) {
            // The signer's terminal swap just committed this publication.
            return;
        }
        $post = get_post($post_id);
        if (
            ! is_object($post)
            || 'publish' !== (string) ($post->post_status ?? '')
            || ! self::policy_applies_to(
                ['post_type' => (string) ($post->post_type ?? 'post')],
                $post_id,
                self::promotion_policy_terms($post)
            )
            || self::emergency_authorizes_release($state, $post, false)
            || Rest::committed_signature_covers_candidate($post)
        ) {
            return;
        }
        if (true !== self::fence_post_status($post_id, 'publish', 'pending')) {
            return;
        }
        // A nested save may edit this pending candidate without taking
        // ownership. Only a status or assurance decision supersedes us.
        $current = get_post($post_id);
        if (
            ! is_object($current)
            || 'pending' !== (string) ($current->post_status ?? '')
            || $state !== get_post_meta($post_id, self::STATE_META, true)
        ) {
            return;
        }
        if (is_array($state) && in_array((string) ($state['state'] ?? ''), self::HELD_STATES, true)) {
            // The existing hold still owns this candidate and its signing.
            return;
        }
        self::$direct_publications[$post_id] = $old_status;
        try {
            $result = function_exists('wp_update_post')
                ? wp_update_post(['ID' => $post_id, 'post_status' => 'publish'], true)
                : null;
        } finally {
            unset(self::$direct_publications[$post_id]);
        }
        $after = get_post_meta($post_id, self::STATE_META, true);
        if (is_array($after) && in_array((string) ($after['state'] ?? ''), self::CANCELLABLE_STATES, true)) {
            // Held and queued by that save, even if signing already failed.
            // The writer's remaining hooks must not queue it a second time.
            self::$automatic_signing_decided[$post_id] = true;
            return;
        }
        $current = get_post($post_id);
        if (
            null !== $result
            && ! is_wp_error($result)
            && (! is_object($current) || 'pending' !== (string) ($current->post_status ?? ''))
        ) {
            // Admission let that save through; it publishes as decided.
            return;
        }
        // The save could not run: the row stays off the site, held as is.
        $this->open_hold($post_id, [
            'requested_status' => 'publish',
            'requested_at' => gmdate('c'),
            'actor_id' => (int) get_current_user_id(),
            'was_public' => false,
            'prior_status' => $old_status,
            'held_instance_id' => (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true),
            'held_as' => 'pending',
            'held_reason' => 'direct_publication_uncovered',
        ]);
        self::$automatic_signing_decided[$post_id] = true;
    }

    /**
     * Whether this transition is core's own announcement inside the
     * wp_insert_post() call running on this stack, whose admission already
     * decided the publication. Only wp_insert_post() itself calling
     * wp_transition_post_status() qualifies: a wp_publish_post() or any
     * other writer running inside an insertion's hooks is not that
     * insertion, whatever post it names.
     */
    private static function insertion_owns_transition(int $post_id): bool
    {
        $depth = self::insertion_depth();
        if ($depth < 1) {
            return false;
        }
        $calls = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- call identity, not debugging; arguments are not captured.
        $announcer = '';
        foreach ($calls as $index => $call) {
            if ('wp_transition_post_status' === ($call['function'] ?? '') && ! isset($call['class'])) {
                $caller = $calls[$index + 1] ?? [];
                $announcer = isset($caller['class']) ? '' : (string) ($caller['function'] ?? '');
                break;
            }
        }
        if ('wp_insert_post' !== $announcer) {
            return false;
        }
        foreach (self::$frames as $frame) {
            if (
                ! empty($frame['entered'])
                && (int) $frame['depth'] === $depth
                && in_array((int) $frame['post_id'], [0, $post_id], true)
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Admit a due scheduled publication before core publishes it.
     *
     * Core's check_and_publish_future_post() runs next on this action and
     * publishes through wp_publish_post(), which never reaches
     * wp_insert_post_data. An early event is left to core, which reschedules
     * it. A date core cannot parse is due, because core publishes it. A due
     * candidate an explicit emergency decision authorized for these exact
     * bytes goes on through core. A due candidate the committed signature
     * covers exactly goes on only once the live check its publication owes
     * is durably recorded and indexed. Any other protected candidate is held
     * here, through the same hold the editor path uses, before core can
     * expose it.
     *
     * @param mixed $post_id
     */
    public function admit_scheduled_publication($post_id): void
    {
        $post_id = (int) $post_id;
        $post = $post_id > 0 ? get_post($post_id) : null;
        if (! is_object($post) || 'future' !== (string) ($post->post_status ?? '')) {
            return;
        }
        $due = strtotime((string) ($post->post_date_gmt ?? '') . ' GMT');
        if (false !== $due && $due > time()) {
            return;
        }
        if (
            ! self::policy_applies_to(
                ['post_type' => (string) ($post->post_type ?? 'post')],
                $post_id,
                self::promotion_policy_terms($post)
            )
        ) {
            return;
        }
        $state = get_post_meta($post_id, self::STATE_META, true);
        if (self::emergency_authorizes_release($state, $post, true)) {
            return;
        }
        if (Rest::committed_signature_covers_candidate($post)) {
            if (self::owe_promotion_live_check($post_id, $state, $post)) {
                return;
            }
            // The check this publication owes could not be made durable.
        } elseif ($this->hold_scheduled_candidate($post)) {
            return;
        }
        // Core must not publish this event: skip its handler for this run
        // only and ask again in a minute.
        if (function_exists('remove_action') && function_exists('add_action')
            && remove_action('publish_future_post', 'check_and_publish_future_post', 10)) {
            $restore = static function () use (&$restore): void {
                add_action('publish_future_post', 'check_and_publish_future_post', 10, 1);
                remove_action('publish_future_post', $restore, 11);
            };
            add_action('publish_future_post', $restore, 11, 0);
        }
        if (function_exists('wp_schedule_single_event')) {
            wp_schedule_single_event(time() + 60, 'publish_future_post', [$post_id]);
        }
    }

    /**
     * Record, before core promotes a covered scheduled publication, the live
     * check its publication will owe, with its index row, in one routed
     * transaction. The state stays `signed_scheduled`; the work is
     * discoverable by recovery whether or not the transition that follows
     * core's publication is ever recorded. A row that owes no public check
     * (password-gated, or not a held signed schedule) needs nothing.
     *
     * @param mixed $state
     */
    private static function owe_promotion_live_check(int $post_id, $state, object $post): bool
    {
        if (
            ! is_array($state)
            || 'signed_scheduled' !== (string) ($state['state'] ?? '')
            || '' !== (string) ($post->post_password ?? '')
        ) {
            return true;
        }
        $generation = (string) ($state['publication_generation'] ?? '');
        $instance = (string) ($state['committed_instance_id'] ?? '');
        $intent = self::live_intent_of($state);
        if (
            null !== $intent
            && hash_equals($generation, (string) ($intent['generation'] ?? ''))
            && hash_equals($instance, (string) ($intent['instance'] ?? ''))
        ) {
            // An earlier run of this event already recorded it.
            return true;
        }
        $owed = self::with_live_intent($post_id, $state, 1, $generation, $instance, 5, 'publish');
        if (null === self::live_intent_of($owed)) {
            return true;
        }
        return self::persist_live_transition($post_id, $state, $owed);
    }

    /**
     * Whether an explicit emergency decision authorized publishing this row
     * unsigned. The decision is bound to its publication generation and,
     * where recorded, to the exact bytes and inputs it saw. A scheduled
     * promotion additionally needs a decision made for a scheduled release.
     *
     * @param mixed $state
     */
    private static function emergency_authorizes_release($state, object $post, bool $scheduled): bool
    {
        if (
            ! is_array($state)
            || ! in_array((string) ($state['state'] ?? ''), ['emergency_unsigned', 'published_without_protection'], true)
            || ($scheduled && 'future' !== (string) ($state['requested_status'] ?? ''))
            || '' === (string) ($state['publication_generation'] ?? '')
        ) {
            return false;
        }
        if (
            array_key_exists('authorized_body', $state)
            && ! hash_equals((string) $state['authorized_body'], md5((string) ($post->post_content ?? '')))
        ) {
            return false;
        }
        return ! array_key_exists('authorized_input', $state)
            || hash_equals((string) $state['authorized_input'], Rest::signing_input_fingerprint($post));
    }

    /**
     * Move the status row from $from to $to only while it is still $from.
     *
     * @return bool|null True when this write moved it, false when a
     *                   concurrent writer already had, null when the write
     *                   could not be made.
     */
    private static function fence_post_status(int $post_id, string $from, string $to): ?bool
    {
        global $wpdb;

        if (
            ! isset($wpdb->posts)
            || ! is_string($wpdb->posts)
            || '' === $wpdb->posts
            || ! is_callable([$wpdb, 'prepare'])
            || ! is_callable([$wpdb, 'query'])
        ) {
            return null;
        }
        $post_before = get_post($post_id);
        $post_before = is_object($post_before) ? clone $post_before : $post_before;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- wpdb owns the table; the status predicate is the fence against a concurrent save.
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->posts} SET post_status = %s WHERE ID = %d AND post_status = %s /* encypher-scheduled-hold */",
            $to,
            $post_id,
            $from
        ));
        if (function_exists('clean_post_cache')) {
            clean_post_cache($post_id);
        }
        if (false === $changed) {
            return null;
        }
        if (1 === (int) $changed) {
            self::emit_conditional_post_update_hooks($post_id, $post_before, get_post($post_id));
        }
        return 1 === (int) $changed;
    }

    /**
     * Take a due scheduled candidate off the schedule into the protected
     * hold. The status write is fenced on the row still being `future`, so a
     * concurrent editor save or cancellation wins.
     */
    private function hold_scheduled_candidate(object $post): bool
    {
        $post_id = (int) $post->ID;
        $state_before = get_post_meta($post_id, self::STATE_META, true);
        $fenced = self::fence_post_status($post_id, 'future', 'pending');
        if (true !== $fenced) {
            // A concurrent save moved the row; core sees no `future` row.
            return false === $fenced;
        }
        // Sign the current pending row, including edits from nested saves,
        // unless another status or assurance decision now owns it.
        $current = get_post($post_id);
        if (
            ! is_object($current)
            || 'pending' !== (string) ($current->post_status ?? '')
            || $state_before !== get_post_meta($post_id, self::STATE_META, true)
        ) {
            return true;
        }
        $this->open_hold($post_id, [
            'requested_status' => 'publish',
            'requested_at' => gmdate('c'),
            'actor_id' => 0,
            'was_public' => false,
            'prior_status' => 'future',
            'held_instance_id' => (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true),
            'held_as' => 'pending',
            'held_reason' => 'scheduled_promotion_uncovered',
        ]);
        return true;
    }

    // -----------------------------------------------------------------------
    // Terminal commit
    // -----------------------------------------------------------------------

    /**
     * @param array<string,mixed> $response_data
     */
    public function release_after_signing(int $post_id, array $response_data = []): void
    {
        $state = get_post_meta($post_id, self::STATE_META, true);
        $state = is_array($state) ? $state : [];
        $current_state = (string) ($state['state'] ?? '');
        if (in_array($current_state, ['cancelled', 'cancelled_restored_public', 'cancelled_restored_draft'], true)) {
            // The operator cancelled this publication. A signing worker that
            // finished afterwards owns no publication outcome and gains no
            // receipt. It projected nothing onto the row either: a signer
            // writes a held candidate's body only after it wins the outcome
            // claim, inside the transaction that claim belongs to, so a
            // claim lost to the cancellation rolled that write back. The row
            // and anything written to it since the cancellation are left
            // exactly as they are.
            self::append_event($post_id, 'publication_commit_superseded', [
                'event_id' => 'commitsup-late:' . $post_id . ':'
                    . (string) ($state['publication_generation'] ?? '') . ':'
                    . (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true),
                'generation' => (string) ($state['publication_generation'] ?? ''),
                'requested_status' => (string) ($state['requested_status'] ?? ''),
                'observed_status' => (string) get_post_status($post_id),
                'reason_code' => 'cancelled_before_commit',
            ]);
            return;
        }
        if (in_array($current_state, ['published_without_protection', 'emergency_unsigned'], true)) {
            // The article went out unsigned and a later signature has now
            // committed on it. It is signed: move it onto the normal signed
            // path (receipt, then the public check). The release itself stays
            // in the publication record.
            $reported = trim((string) ($response_data['instance_id'] ?? ''));
            $generation = (string) ($state['publication_generation'] ?? '');
            if (
                '' === $reported
                || '' === $generation
                || ! hash_equals($reported, (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true))
            ) {
                // Without a publication identity the public check could never
                // be scheduled, so the article would read as checking for
                // ever. Fail closed, as the held path does.
                return;
            }
            $signed_state = $state;
            $signed_state['state'] = 'published_pending_live_verification';
            $signed_state['committed_instance_id'] = $reported;
            $signed_state['signed_after_release_at'] = gmdate('c');
            $signed_state = self::with_live_intent($post_id, $signed_state, 1, $generation, $reported, 5);
            if (! self::persist_live_transition($post_id, $state, $signed_state)) {
                return;
            }
            $this->record_receipt($post_id, $response_data, $generation, $reported);
            $this->link_latest_revision($post_id);
            self::dispatch_live_intent($post_id, $signed_state);
            return;
        }
        if (! in_array($current_state, self::HELD_STATES, true)) {
            $generation = (string) ($state['publication_generation'] ?? '');
            $committed_instance = (string) ($state['committed_instance_id'] ?? '');
            if (! empty($state['terminal_evidence_pending'])) {
                $this->finish_terminal_release($post_id, $state, $response_data);
                return;
            }
            if ('' !== $generation || '' !== $committed_instance) {
                $reported = (string) ($response_data['instance_id'] ?? '');
                if (
                    '' === $generation
                    || '' === $committed_instance
                    || '' === $reported
                    || ! hash_equals($committed_instance, $reported)
                    || ! hash_equals(
                        $committed_instance,
                        (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true)
                    )
                ) {
                    return;
                }
                $this->record_receipt($post_id, $response_data, $generation, $committed_instance);
                $this->link_latest_revision($post_id);
                return;
            }
            $this->record_receipt($post_id, $response_data);
            $this->link_latest_revision($post_id);
            return;
        }

        $generation = (string) ($state['publication_generation'] ?? '');
        if ('' === $generation) {
            // A release with no publication identity cannot be compared with a
            // cancellation or a newer hold. Fail closed rather than minting an
            // identity after signing has already finished.
            return;
        }

        $confirmed = $this->confirm_committed_generation($post_id, $state, $response_data);
        if ('confirmed' !== $confirmed['result']) {
            if ('superseded' === $confirmed['result']) {
                // Another signing generation owns the post. Publish nothing and
                // leave the held state for the generation that does own it.
                self::append_event($post_id, 'publication_commit_superseded', [
                    'event_id' => 'commitsup:' . $post_id . ':' . $generation . ':' . $confirmed['reported'],
                    'generation' => $generation,
                    'instance_id' => $confirmed['reported'],
                    'requested_status' => (string) ($state['requested_status'] ?? ''),
                    'reason_code' => 'signing_generation_superseded',
                ]);
                return;
            }
            // The exact generation covering the held candidate is not committed.
            // Keep the candidate held and expose operator recovery.
            $failure = new WP_Error($confirmed['code'], $confirmed['message']);
            if (class_exists(ErrorLog::class)) {
                ErrorLog::record_failure(
                    $post_id,
                    (string) $failure->get_error_code(),
                    $failure->get_error_message(),
                    'protected_publish'
                );
            }
            $this->record_signing_failure($post_id, $failure, $generation);
            return;
        }

        $candidate_instance = trim((string) get_post_meta($post_id, '_encypher_provenance_instance_id', true));
        $verification = $this->rest->verify_signed_candidate_before_release($post_id, $candidate_instance);
        if (is_wp_error($verification)) {
            if (class_exists(ErrorLog::class)) {
                ErrorLog::record_failure(
                    $post_id,
                    (string) $verification->get_error_code(),
                    $verification->get_error_message(),
                    'protected_publish'
                );
            }
            $this->record_signing_failure($post_id, $verification, $generation);
            return;
        }
        if (
            '' === $candidate_instance
            || ! hash_equals(
                $candidate_instance,
                trim((string) get_post_meta($post_id, '_encypher_provenance_instance_id', true))
            )
        ) {
            $failure = new WP_Error(
                'candidate_verification_mismatch',
                __('The verified artifact no longer matches the publication generation.', 'encypher-provenance')
            );
            if (class_exists(ErrorLog::class)) {
                ErrorLog::record_failure(
                    $post_id,
                    (string) $failure->get_error_code(),
                    $failure->get_error_message(),
                    'protected_publish'
                );
            }
            $this->record_signing_failure($post_id, $failure, $generation);
            return;
        }

        // The release goes through the same terminal owner as the signer's
        // staged swap: one routed transaction claims the outcome and writes
        // the public status and fields, the candidate's categories, the
        // released state and the live check it owes with its index row. A
        // process that stops after COMMIT leaves a public, signed article
        // whose check recovery can find; one that stops before leaves the
        // hold exactly as it was.
        $signing_generation = (string) get_post_meta($post_id, '_encypher_provenance_generation', true);
        $committed_instance = (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true);
        $post_before = get_post($post_id);
        $post_before = is_object($post_before) ? clone $post_before : $post_before;
        $swapped = false;
        if ('' !== $signing_generation && self::generation_restore_transaction('START TRANSACTION')) {
            try {
                $swapped = self::claim_terminal_swap($post_id, $generation, $signing_generation, $committed_instance)
                    && self::generation_restore_transaction('COMMIT');
            } finally {
                if (! $swapped) {
                    self::generation_restore_transaction('ROLLBACK');
                    unset(self::$committed_relations[$post_id]);
                }
                if (function_exists('wp_cache_delete')) {
                    wp_cache_delete($post_id, 'post_meta');
                }
                if (function_exists('clean_post_cache')) {
                    clean_post_cache($post_id);
                }
            }
        }
        if (! $swapped) {
            $winner = self::publication_outcome($post_id, $generation);
            // A cancellation that owns this generation keeps its row, and
            // the swap's rolled-back transaction wrote nothing to it.
            // Otherwise nothing was written and the hold stays as it was.
            $row = get_post($post_id);
            if (self::OUTCOME_CANCELLED === $winner) {
                $reason_code = 'cancelled_before_commit';
            } elseif (is_object($row) && self::held_row_status($state) !== (string) ($row->post_status ?? '')) {
                // The row predicate refused it: the held row was withdrawn
                // or changed by a writer this class never saw.
                $reason_code = 'held_row_changed';
            } else {
                $reason_code = 'outcome_storage_unavailable';
            }
            self::append_event($post_id, 'publication_commit_superseded', [
                'event_id' => 'commitsup:' . $post_id . ':' . $generation,
                'generation' => $generation,
                'requested_status' => (string) ($state['requested_status'] ?? ''),
                'reason_code' => $reason_code,
            ]);
            return;
        }
        self::finish_committed_relations($post_id);
        self::emit_conditional_post_update_hooks($post_id, $post_before, get_post($post_id));
        // Its receipt, revision and event follow exactly as after the
        // signer's own swap. A hold that began during the update hooks owns
        // the post now and is left alone.
        $released = get_post_meta($post_id, self::STATE_META, true);
        if (
            is_array($released)
            && ! empty($released['terminal_evidence_pending'])
            && $generation === (string) ($released['publication_generation'] ?? '')
        ) {
            $this->finish_terminal_release($post_id, $released, $response_data);
        }
    }

    /**
     * Record the evidence of a committed terminal swap: revision, receipt,
     * release event and hook, then clear the swap's pending marker and hand
     * the owed live check to cron. Runs once after this class's own swap and
     * again, idempotently, when the signer's completion arrives.
     *
     * @param array<string,mixed> $state         The exact stored state.
     * @param array<string,mixed> $response_data
     */
    private function finish_terminal_release(int $post_id, array $state, array $response_data): void
    {
        $current_state = (string) ($state['state'] ?? '');
        $generation = (string) ($state['publication_generation'] ?? '');
        $committed_instance = (string) ($state['committed_instance_id'] ?? '');
        $signing_generation = (string) ($state['terminal_swap_generation'] ?? '');
        $reported = trim((string) ($response_data['instance_id'] ?? $committed_instance));
        if (
            '' === $generation
            || '' === $signing_generation
            || '' === $committed_instance
            || self::OUTCOME_COMMITTED !== self::publication_outcome($post_id, $generation)
            || ! hash_equals(
                $signing_generation,
                (string) get_post_meta($post_id, '_encypher_provenance_generation', true)
            )
            || ! hash_equals($committed_instance, $reported)
            || ! hash_equals(
                $committed_instance,
                (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true)
            )
        ) {
            return;
        }
        if (! empty($state['was_public']) && function_exists('wp_save_post_revision')) {
            wp_save_post_revision($post_id);
        }
        $this->record_receipt($post_id, $response_data, $generation, $committed_instance);
        $this->link_latest_revision($post_id);
        self::append_event($post_id, 'publication_released', [
            'event_id' => 'release:' . $post_id . ':' . $generation,
            'generation' => $generation,
            'requested_status' => (string) ($state['requested_status'] ?? ''),
            'observed_status' => (string) get_post_status($post_id),
            'instance_id' => $committed_instance,
            'document_id' => (string) (
                $response_data['document_id']
                ?? get_post_meta($post_id, '_encypher_provenance_document_id', true)
            ),
            'payload' => [
                'canonical_input_digest' => (string) ($response_data['canonical_input_digest'] ?? ''),
            ],
        ]);
        do_action('encypher_publication_released', $post_id, $state);
        $completed = $state;
        unset($completed['terminal_evidence_pending'], $completed['terminal_swap_generation']);
        // The terminal swap committed the owed check and its index in the
        // same transaction; recovery owns it from there even if this never
        // runs. Only a state committed before that existed gets one now:
        // work that was tokened and has since concluded or exhausted is
        // never reopened.
        if (
            'published_pending_live_verification' === $current_state
            && null === self::live_intent_of($completed)
            && empty($completed['live_work_tokened'])
        ) {
            $completed = self::with_live_intent($post_id, $completed, 1, $generation, $committed_instance, 5);
        }
        if (self::persist_live_transition($post_id, $state, $completed)) {
            self::dispatch_live_intent($post_id, $completed);
        }
    }

    /**
     * Prove that the signing run that just finished committed the exact
     * generation covering the held candidate.
     *
     * The completion must belong to the post's new committed generation and a
     * committed text provenance must exist, and the generation's committed
     * input fingerprint must be the held candidate's: title, excerpt,
     * author, URL, slug, dates and declarations. An update must either
     * replace the held body or keep it byte for byte under the newly
     * reported generation.
     *
     * @param array<string,mixed> $state
     * @param array<string,mixed> $response_data
     * @return array{result:string,code:string,message:string,reported:string}
     */
    private function confirm_committed_generation(int $post_id, array $state, array $response_data): array
    {
        $instance = (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true);
        $reported = (string) ($response_data['instance_id'] ?? '');

        if ('' !== $reported && '' !== $instance && ! hash_equals($instance, $reported)) {
            return [
                'result' => 'superseded',
                'code' => 'publication_generation_superseded',
                'message' => '',
                'reported' => $reported,
            ];
        }

        if ('' === $instance || ! RslExport::has_current_committed_text_provenance($post_id)) {
            return [
                'result' => 'unconfirmed',
                'code' => 'publication_generation_uncommitted',
                'message' => __('Signing finished without committing a provenance generation, so the publication stays held.', 'encypher-provenance'),
                'reported' => $reported,
            ];
        }

        $held_instance = (string) ($state['held_instance_id'] ?? '');
        if ('' !== $held_instance && hash_equals($held_instance, $instance)) {
            return [
                'result' => 'unconfirmed',
                'code' => 'publication_generation_unconfirmed',
                'message' => __('Signing produced no new provenance generation for the held candidate, so the publication stays held.', 'encypher-provenance'),
                'reported' => $reported,
            ];
        }

        $post = get_post($post_id);
        $candidate = is_object($post) ? clone $post : null;
        if (null !== $candidate) {
            foreach (self::HELD_FIELDS as $field) {
                if (array_key_exists('candidate_' . $field, $state)) {
                    $candidate->{'post_' . $field} = (string) $state['candidate_' . $field];
                }
            }
            if (is_array($state['candidate_terms'] ?? null)) {
                // The release proves the signature binds the candidate's own
                // URL, built from its categories, not the held public one.
                $candidate->encypher_url_terms = $state['candidate_terms'];
            }
        }
        if (null === $candidate || ! Rest::committed_input_covers($candidate)) {
            // A new generation that does not bind this candidate's title,
            // author, URL or dates is not the candidate's signature.
            return [
                'result' => 'unconfirmed',
                'code' => 'publication_candidate_unsigned',
                'message' => __('The signer did not protect the edited candidate, so the prior signed version stays live.', 'encypher-provenance'),
                'reported' => $reported,
            ];
        }

        if (! empty($state['was_public']) && array_key_exists('held_content', $state)) {
            $current = (string) ($post->post_content ?? '');
            $held_content = (string) $state['held_content'];
            if ($current === $held_content) {
                $content_unchanged = array_key_exists('candidate_content', $state)
                    && hash_equals($held_content, (string) $state['candidate_content']);
                $exact_reported_instance = '' !== $reported && hash_equals($instance, $reported);
                if (! $content_unchanged || ! $exact_reported_instance) {
                    return [
                        'result' => 'unconfirmed',
                        'code' => 'publication_candidate_unsigned',
                        'message' => __('The signer did not protect the edited candidate, so the prior signed version stays live.', 'encypher-provenance'),
                        'reported' => $reported,
                    ];
                }
            }
        }

        return ['result' => 'confirmed', 'code' => '', 'message' => '', 'reported' => $reported];
    }

    public function record_signing_failure(int $post_id, WP_Error $error, string $generation): void
    {
        $state = get_post_meta($post_id, self::STATE_META, true);
        if (
            ! is_array($state)
            || '' === $generation
            || ! hash_equals($generation, (string) ($state['publication_generation'] ?? ''))
            || ! in_array((string) ($state['state'] ?? ''), array_merge(self::HELD_STATES, ['signed_scheduled']), true)
        ) {
            return;
        }

        $outcome = self::claim_publication_outcome($post_id, $generation, self::OUTCOME_FAILED, $state);
        if (self::OUTCOME_FAILED !== $outcome) {
            if (self::OUTCOME_CANCELLED === $outcome) {
                self::append_event($post_id, 'signing_failed', [
                    'event_id' => 'signfail:' . $post_id . ':' . $generation . ':' . $error->get_error_code(),
                    'generation' => $generation,
                    'reason_code' => (string) $error->get_error_code(),
                    'reason_text' => (string) $error->get_error_message(),
                    'payload' => ['suppressed_by' => 'cancellation'],
                ]);
            }
            return;
        }

        $failed_state = $state;
        $failed_state['state'] = 'signing_failed';
        $failed_state['error_code'] = $error->get_error_code();
        $failed_state['error_message'] = $error->get_error_message();
        $failed_state['failed_at'] = gmdate('c');
        if (! self::compare_and_swap_state($post_id, $state, $failed_state)) {
            return;
        }
        // The failure claim fences an in-flight terminal swap. Once the exact
        // assurance row is failed, the held generation can no longer commit,
        // so reopen the outcome slot for explicit cancel, retry, or bypass.
        self::discard_outcome($post_id, $generation, $failed_state);

        // A retained update puts back the prior signed row, but only while
        // the row is still exactly the held one; an editor's save that has
        // landed since is kept. An update that does not record its held row
        // completely restores no row fields at all.
        $restore = [];
        $expected_row = [];
        if (
            'preparing_update' === (string) ($state['state'] ?? '')
            && ! empty($state['was_public'])
            && self::has_authorized_row($state)
        ) {
            $expected_row = (array) self::release_expected_row($post_id, $state);
            foreach (self::HELD_FIELDS as $field) {
                $restore['post_' . $field] = (string) $state['held_' . $field];
            }
        }
        if (
            ! self::restore_generation_if_state($post_id, $failed_state, $restore, $expected_row)
            && ([] === $restore || ! self::restore_generation_if_state($post_id, $failed_state))
        ) {
            // Neither the row nor the generation projections could be put
            // back under this exact failed state: it is no longer this
            // failure's to record.
            return;
        }

        self::append_event($post_id, 'signing_failed', [
            'event_id' => 'signfail:' . $post_id . ':' . $generation . ':' . $error->get_error_code(),
            'generation' => $generation,
            'requested_status' => (string) ($failed_state['requested_status'] ?? ''),
            'reason_code' => (string) $error->get_error_code(),
            'reason_text' => (string) $error->get_error_message(),
        ]);
        do_action('encypher_publication_signing_failed', $post_id, $failed_state);
    }

    // -----------------------------------------------------------------------
    // Cancellation
    // -----------------------------------------------------------------------

    /**
     * Publish a held candidate unsigned. The caller must hold the site's
     * release policy, the publish capability of this item's post type, and
     * edit authority over this item, and must supply an audit reason that is
     * written to the permanent publication evidence ledger.
     *
     * @return array<string,mixed>|WP_Error
     */
    public static function publish_without_protection(int $post_id, string $generation, string $reason)
    {
        $reason = sanitize_text_field($reason);
        // A missing item has no post type and nobody's edit authority.
        $post = $post_id > 0 ? get_post($post_id) : null;
        if (! $post || ! self::may_publish_without_protection((string) $post->post_type, $post_id)) {
            return new WP_Error(
                'unprotected_publish_forbidden',
                __('You need permission to publish this item and release it without signing.', 'encypher-provenance'),
                ['status' => 403]
            );
        }
        if ('' === $reason) {
            return new WP_Error(
                'unprotected_publish_reason_required',
                __('An audit reason is required to publish without protection.', 'encypher-provenance')
            );
        }
        $state = get_post_meta($post_id, self::STATE_META, true);
        $current_generation = is_array($state) ? (string) ($state['publication_generation'] ?? '') : '';
        if (! self::holds_candidate($state) || '' === $current_generation) {
            return new WP_Error('publication_not_held', __('This publication is not held.', 'encypher-provenance'));
        }
        if ('' === $generation || ! hash_equals($current_generation, $generation)) {
            return new WP_Error(
                'publication_generation_mismatch',
                __('This publication moved on since that screen loaded. Reload and try again.', 'encypher-provenance')
            );
        }
        if (! self::retry_can_authorize($state)) {
            return new WP_Error(
                self::UPDATE_UNRECORDED,
                __('This held update does not record both the published version and the change, so it cannot be released. Cancel it to keep the published version, then save the change again.', 'encypher-provenance'),
                ['status' => 409]
            );
        }
        // The physical row this release replaces, fenced in the statement
        // that publishes: the held status and every held field. Captured
        // before the release claims authority, so a withdrawal or edit
        // landing after it is never overwritten by the release.
        $expected_row = self::release_expected_row($post_id, $state);
        if (null === $expected_row) {
            return new WP_Error(
                'publication_bypass_superseded',
                __('This publication moved on before the unsigned release completed.', 'encypher-provenance')
            );
        }
        if (
            ! self::held_release_eligible($state, self::publication_outcome($post_id, $current_generation))
            || self::OUTCOME_BYPASSED !== self::claim_publication_outcome($post_id, $current_generation, self::OUTCOME_BYPASSED, $state)
        ) {
            return new WP_Error(
                'publication_already_terminal',
                __('This publication already reached a terminal outcome.', 'encypher-provenance')
            );
        }

        $bypassed_state = $state;
        $bypassed_state['state'] = 'published_without_protection';
        $bypassed_state['bypassed_at'] = gmdate('c');
        $bypassed_state['bypassed_by'] = (int) get_current_user_id();
        $bypassed_state['bypass_reason'] = $reason;
        // The decision authorizes exactly this candidate: now, or at its
        // scheduled time. Any other row published later (a genuine save
        // nested in this release's hooks, or a scheduled row changed by
        // then) is held instead of riding on this decision.
        $authorized = clone $post;
        foreach (self::HELD_FIELDS as $field) {
            $authorized->{'post_' . $field} = (string) ($state['candidate_' . $field] ?? $expected_row['post_' . $field] ?? '');
        }
        if (is_array($state['candidate_terms'] ?? null)) {
            $authorized->encypher_url_terms = $state['candidate_terms'];
        }
        $bypassed_state['authorized_body'] = md5((string) $authorized->post_content);
        $bypassed_state['authorized_input'] = Rest::signing_input_fingerprint($authorized);
        foreach (self::HELD_FIELDS as $field) {
            unset($bypassed_state['held_' . $field]);
        }
        unset(
            $bypassed_state['error_code'],
            $bypassed_state['error_message'],
            $bypassed_state['failed_at']
        );
        if (! self::compare_and_swap_state($post_id, $state, $bypassed_state)) {
            return new WP_Error(
                'publication_bypass_superseded',
                __('This publication moved on before the unsigned release completed.', 'encypher-provenance')
            );
        }
        // The bypassed state keeps the held-URL pin until the release below
        // writes the candidate row and categories; the same transaction
        // drops it.
        $released_state = $bypassed_state;
        unset($released_state['held_terms'], $released_state['candidate_terms']);

        $post_before = get_post($post_id);
        $post_before = is_object($post_before) ? clone $post_before : $post_before;
        // The signing job of the generation being released, captured before
        // anything else can queue work for this post.
        $released_job = class_exists(SigningStatus::class) && method_exists(SigningStatus::class, 'job')
            ? SigningStatus::job($post_id)
            : [];
        if (! self::release_row_if_state($post_id, array_merge(
            [
                'post_status' => self::candidate_release_status($state),
                'post_title' => $expected_row['post_title'],
                'post_excerpt' => $expected_row['post_excerpt'],
                'post_content' => $expected_row['post_content'],
            ],
            self::held_row_fields($state, 'candidate_')
        ), $bypassed_state, $released_state, $expected_row)) {
            if (self::compare_and_swap_state($post_id, $bypassed_state, $state)) {
                self::discard_outcome($post_id, $current_generation, $state);
                // A withdrawal that landed while this release owned the
                // post saw no hold to retire; it is retired now.
                $row = get_post($post_id);
                $withdrawn_to = is_object($row) ? (string) ($row->post_status ?? '') : '';
                if (self::withdraws_hold($state, $withdrawn_to)) {
                    self::retire_withdrawn_publication($post_id, $state, $withdrawn_to);
                }
            }
            return new WP_Error(
                'publication_bypass_superseded',
                __('A newer publication candidate replaced this unsigned release.', 'encypher-provenance')
            );
        }
        // Abandon exactly the released generation's job, before the update
        // hooks run: a genuine save inside them may queue its own signing
        // obligation for this post, and that newer job must survive.
        if ([] !== $released_job && method_exists(SigningStatus::class, 'abandon_job')) {
            $identified = isset($released_job['kind']) && is_array($released_job['args'] ?? null);
            SigningStatus::abandon_job(
                $post_id,
                'Released unsigned by a site administrator.',
                null,
                $identified ? (string) $released_job['kind'] : null,
                $identified ? array_values($released_job['args']) : null
            );
        }
        self::emit_conditional_post_update_hooks($post_id, $post_before, get_post($post_id));
        $state = $released_state;
        // The event log stores only its typed vocabulary; an unsigned release
        // is an emergency unsigned publication, told apart by its reason.
        self::append_event($post_id, 'emergency_unsigned_publish', [
            'event_id' => 'bypass:' . $post_id . ':' . $current_generation,
            'generation' => $current_generation,
            'actor_id' => (int) get_current_user_id(),
            'reason_code' => 'administrator_emergency_release',
            'reason_text' => $reason,
        ]);
        return self::projection($post_id);
    }

    /**
     * Cancel a held publication, bound to the generation the caller observed.
     *
     * @return array<string,mixed>|WP_Error
     */
    public static function cancel_publication(int $post_id, string $generation, int $actor_id = 0, string $reason = '')
    {
        $post = $post_id > 0 ? get_post($post_id) : null;
        if (! $post) {
            return new WP_Error(
                'publication_post_missing',
                __('That post no longer exists.', 'encypher-provenance')
            );
        }

        $actor_id = $actor_id > 0 ? $actor_id : (int) get_current_user_id();
        if ($actor_id <= 0 || ! self::actor_may_cancel($actor_id, $post_id)) {
            return new WP_Error(
                'publication_cancel_forbidden',
                __('Cancelling a protected publication requires edit authority for this post.', 'encypher-provenance')
            );
        }

        $state = get_post_meta($post_id, self::STATE_META, true);
        if (! is_array($state) || ! in_array((string) ($state['state'] ?? ''), self::CANCELLABLE_STATES, true)) {
            $stored_generation = is_array($state) ? (string) ($state['publication_generation'] ?? '') : '';
            if (
                '' !== $generation
                && '' !== $stored_generation
                && hash_equals($generation, $stored_generation)
                && self::OUTCOME_COMMITTED === self::publication_outcome($post_id, $generation)
            ) {
                return new WP_Error(
                    'publication_already_committed',
                    __('This publication already committed and cannot be rolled back.', 'encypher-provenance')
                );
            }
            return new WP_Error(
                'publication_not_held',
                __('This publication is not held, so there is nothing to cancel.', 'encypher-provenance')
            );
        }

        $current_generation = (string) ($state['publication_generation'] ?? '');
        if ('' === $current_generation || '' === $generation || ! hash_equals($current_generation, $generation)) {
            return new WP_Error(
                'publication_generation_mismatch',
                __('This publication moved on since that screen loaded. Reload and try again.', 'encypher-provenance')
            );
        }
        // The physical row this cancellation may put back over, captured
        // before it claims anything: the row a complete hold recorded (a
        // retained update's held row, or a first publication's), or else
        // the row as stored now, which may only be put back over while it
        // still has the hold's own status. A withdrawal or edit that already
        // landed, or lands after this, is kept, never overwritten.
        $expected_row = self::has_authorized_row($state)
            ? self::release_expected_row($post_id, $state)
            : self::observed_row($post_id);
        if (null === $expected_row) {
            return new WP_Error(
                'publication_post_missing',
                __('That post no longer exists.', 'encypher-provenance')
            );
        }
        // An observed row already moved off the held status, or off any held
        // field an incomplete retained update did record, is a newer
        // decision: requiring the recorded values makes it fail the fence
        // below, so the cancellation revokes authority and keeps that row.
        $expected_row['post_status'] = self::held_row_status($state);
        if (! empty($state['was_public'])) {
            foreach (self::HELD_FIELDS as $field) {
                if (array_key_exists('held_' . $field, $state)) {
                    $expected_row['post_' . $field] = (string) $state['held_' . $field];
                }
            }
        }

        $winner = self::claim_publication_outcome($post_id, $current_generation, self::OUTCOME_CANCELLED, $state);
        if (self::OUTCOME_CANCELLED !== $winner) {
            self::append_event($post_id, 'publication_cancel_rejected', [
                'event_id' => 'cancelrej:' . $post_id . ':' . $current_generation,
                'generation' => $current_generation,
                'actor_id' => $actor_id,
                'reason_code' => '' === $winner ? 'outcome_storage_unavailable' : 'already_' . $winner,
                'reason_text' => $reason,
            ]);
            return new WP_Error(
                '' === $winner ? 'publication_outcome_unavailable' : 'publication_already_committed',
                '' === $winner
                    ? __('The publication outcome could not be recorded, so nothing was cancelled.', 'encypher-provenance')
                    : __('This publication already committed and cannot be rolled back.', 'encypher-provenance')
            );
        }

        $was_public = ! empty($state['was_public']);
        $restored_status = $was_public ? 'publish' : self::restorable_draft_status($state, $post);
        $cancelled_state = $state;
        $cancelled_state['state'] = $was_public ? 'cancelled_restored_public' : 'cancelled_restored_draft';
        $cancelled_state['restored_status'] = $restored_status;
        $cancelled_state['cancelled_at'] = gmdate('c');
        $cancelled_state['cancelled_by'] = $actor_id;
        $cancelled_state['cancel_reason'] = sanitize_text_field($reason);
        if ($was_public) {
            foreach (self::HELD_FIELDS as $field) {
                $key = 'held_' . $field;
                if (array_key_exists($key, $state)) {
                    $cancelled_state['restored_' . $field] = (string) $state[$key];
                }
            }
        }
        foreach (self::HELD_FIELDS as $field) {
            unset($cancelled_state['held_' . $field]);
        }
        unset(
            $cancelled_state['error_code'],
            $cancelled_state['error_message'],
            $cancelled_state['failed_at'],
            // The held-URL pin (`held_terms`) stays until the stored
            // categories are the held ones again, below.
            $cancelled_state['candidate_terms']
        );
        if (! self::compare_and_swap_state($post_id, $state, $cancelled_state)) {
            return new WP_Error(
                'publication_cancel_superseded',
                __('This publication moved on before cancellation completed. Reload and review the current candidate.', 'encypher-provenance')
            );
        }

        $restore = ['post_status' => $restored_status];
        if ($was_public) {
            foreach (self::HELD_FIELDS as $field) {
                $key = 'held_' . $field;
                if (array_key_exists($key, $state)) {
                    $restore['post_' . $field] = (string) $state[$key];
                }
            }
        }
        // A row already changed is never restored over, so its provenance
        // is not touched either; the restore statement's own row predicate
        // covers a change that lands after this read.
        $current_row = self::observed_row($post_id);
        $row_restored = null !== $current_row
            && self::row_matches($current_row, $expected_row)
            && self::restore_generation_if_state($post_id, $cancelled_state, $restore, $expected_row);
        $restore_failed = false;
        if (! $row_restored) {
            // Either a newer writer changed the row after it was captured, or
            // the restore could not be stored (the whole restore, projections
            // included, rolled back). Nothing is put back over the row either
            // way. The cancellation still revokes this generation, and its
            // state says truthfully that nothing was restored; that still
            // requires this exact cancelled state.
            $row = self::observed_row($post_id);
            if (null === $row) {
                return new WP_Error(
                    'publication_post_missing',
                    __('That post no longer exists.', 'encypher-provenance')
                );
            }
            $restore_failed = self::row_matches($row, $expected_row);
            $observed_status = (string) $row['post_status'];
            $restored_status = '';
            $kept_state = $cancelled_state;
            $kept_state['state'] = 'cancelled';
            $kept_state['observed_status'] = $observed_status;
            if ($restore_failed) {
                // The unchanged row is still the held one, so its URL keeps
                // the categories its signature binds: the pin stays.
                $kept_state['restore_failed'] = true;
            } else {
                // The newer writer owns the row and its categories.
                unset($kept_state['held_terms']);
            }
            unset($kept_state['restored_status']);
            foreach (self::HELD_FIELDS as $field) {
                unset($kept_state['restored_' . $field]);
            }
            if (! self::compare_and_swap_state($post_id, $cancelled_state, $kept_state)) {
                return new WP_Error(
                    'publication_cancel_superseded',
                    __('A newer publication candidate replaced this cancellation.', 'encypher-provenance')
                );
            }
            $state = $kept_state;
        } else {
            // The prior row is back. Its categories are made the held ones
            // while the pin still holds its URL, and only then is the pin
            // dropped; if they cannot be, the pin stays and so does the URL.
            $state = self::release_held_relations($post_id, $cancelled_state);
        }

        if ($row_restored) {
            $reason_code = $was_public ? 'restored_prior_public' : 'restored_draft';
        } else {
            $reason_code = $restore_failed ? 'cancelled_row_restore_failed' : 'cancelled_newer_row_kept';
        }
        self::append_event($post_id, 'publication_cancelled', [
            'event_id' => 'cancel:' . $post_id . ':' . $current_generation,
            'generation' => $current_generation,
            'actor_id' => $actor_id,
            'requested_status' => (string) ($state['requested_status'] ?? ''),
            'observed_status' => $row_restored ? $restored_status : $observed_status,
            'reason_code' => $reason_code,
            'reason_text' => $reason,
        ]);
        do_action('encypher_publication_cancelled', $post_id, $state);

        if ($restore_failed) {
            // Cancelled: this generation can never publish. Its row, which
            // nobody else changed, could not be put back.
            return new WP_Error(
                'publication_cancel_restore_failed',
                __('The publication was cancelled and will not be released, but the earlier version could not be restored. Reload and review the post.', 'encypher-provenance'),
                ['status' => 500, 'cancelled' => true, 'observed_status' => $observed_status]
            );
        }
        return [
            'cancelled' => true,
            'generation' => $current_generation,
            'state' => $state['state'],
            'assurance_state' => ContentStatus::assurance_state($state),
            'restored_status' => $restored_status,
            'row_restored' => $row_restored,
            'observed_status' => $row_restored ? $restored_status : $observed_status,
        ];
    }

    /**
     * The row as stored now, as column => exact value: its status and every
     * field a held candidate binds. Read past the cache.
     *
     * @return array<string,string>|null
     */
    private static function observed_row(int $post_id): ?array
    {
        $fields = self::first_publication_row($post_id);
        $row = null === $fields ? null : get_post($post_id);
        if (! is_object($row)) {
            return null;
        }
        $observed = ['post_status' => (string) ($row->post_status ?? '')];
        foreach ($fields as $field => $value) {
            $observed['post_' . $field] = $value;
        }
        return $observed;
    }

    /**
     * Whether every column of $expected has exactly that value in $row.
     *
     * @param array<string,string> $row
     * @param array<string,string> $expected
     */
    private static function row_matches(array $row, array $expected): bool
    {
        foreach ($expected as $column => $value) {
            if (! array_key_exists($column, $row) || (string) $row[$column] !== (string) $value) {
                return false;
            }
        }
        return true;
    }

    /**
     * The status a cancelled, never-public publication returns to.
     *
     * `pending` is only honoured when the author chose it: a protected first
     * publish uses `pending` as the hold itself, so restoring to it would leave
     * a cancelled publication sitting in the review queue. `auto-draft` and
     * `future` are never restored: the first would hide the post from every
     * list, the second would republish on schedule.
     *
     * @param array<string,mixed> $state
     * @param object $post
     */
    private static function restorable_draft_status(array $state, $post): string
    {
        $prior = (string) ($state['prior_status'] ?? '');
        if (in_array($prior, ['draft', 'pending', 'private'], true)) {
            return $prior;
        }
        $held_as_pending = 'pending' === (string) ($state['held_as'] ?? '');
        $current = (string) ($post->post_status ?? '');
        if ($held_as_pending && 'pending' === $current) {
            return 'draft';
        }

        return in_array($current, ['draft', 'pending', 'private'], true) ? $current : 'draft';
    }

    private static function actor_may_cancel(int $actor_id, int $post_id): bool
    {
        if (! function_exists('user_can')) {
            return false;
        }
        return user_can($actor_id, 'edit_post', $post_id);
    }

    // -----------------------------------------------------------------------
    // Live delivery
    // -----------------------------------------------------------------------

    /**
     * The state, carrying the live check owed for it at $attempt after
     * $delay seconds, or carrying none when the post is not publicly
     * checkable. The intent is part of the assurance state, so it is
     * persisted by the same transition that makes the check owed, never
     * left only in memory between independent writes.
     *
     * The intent names the publication generation, signing instance,
     * attempt and not-before time, and a fresh work token. Recovery keeps
     * every one of them; only a lease is ever added or taken over. The
     * token is the fifth cron argument, so an event can only claim the
     * exact work it was scheduled for.
     *
     * $status is the status the post has once the caller's transition
     * commits. A terminal swap or a scheduled promotion records the owed
     * check before the row says `publish`; the stored status would wrongly
     * say nothing is owed.
     *
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private static function with_live_intent(
        int $post_id,
        array $state,
        int $attempt,
        string $generation,
        string $instance_id,
        int $delay,
        ?string $status = null
    ): array {
        unset($state['live_intent']);
        $post = get_post($post_id);
        if (
            '' === $generation
            || '' === $instance_id
            || ! is_object($post)
            || 'publish' !== ($status ?? (string) ($post->post_status ?? ''))
            || '' !== (string) ($post->post_password ?? '')
        ) {
            return $state;
        }
        $due = time() + max(0, $delay);
        $state['live_intent'] = [
            'generation' => $generation,
            'instance' => $instance_id,
            'attempt' => max(1, $attempt),
            'due' => $due,
            'token' => self::mint_token(),
            'scheduled' => false,
            'schedule_error' => '',
            'lease_owner' => '',
            'lease_until' => 0,
            'attention' => $due,
        ];
        // Work for this state is token-bound from now on. A pre-token
        // callback can never again be mistaken for outstanding legacy work.
        $state['live_work_tokened'] = true;
        return $state;
    }

    /**
     * The cron arguments of an intent's event, token last.
     *
     * @param array<string,mixed> $intent
     * @return array{0:int,1:int,2:string,3:string,4:string}
     */
    private static function live_event_args(int $post_id, array $intent): array
    {
        return [
            $post_id,
            (int) ($intent['attempt'] ?? 0),
            (string) ($intent['generation'] ?? ''),
            (string) ($intent['instance'] ?? ''),
            (string) ($intent['token'] ?? ''),
        ];
    }

    /**
     * Whether an event with these arguments names work this state owes.
     *
     * A tokened event must name the stored intent's exact token, attempt,
     * generation and instance. Completed, exhausted or replaced work has no
     * matching intent, so its replay is refused. A pre-token (four-argument)
     * event is accepted only for genuinely outstanding legacy work: the
     * state never carried a tokened intent, its deferrals are not spent, and
     * the attempt is exactly the next one the legacy scheduler owed.
     *
     * @param array<string,mixed> $state
     */
    private static function live_event_owed(
        array $state,
        int $attempt,
        string $generation,
        string $instance_id,
        string $token
    ): bool {
        $intent = self::live_intent_of($state);
        if (null !== $intent) {
            return '' !== $token
                && hash_equals((string) ($intent['token'] ?? ''), $token)
                && (int) ($intent['attempt'] ?? 0) === $attempt
                && hash_equals((string) ($intent['generation'] ?? ''), $generation)
                && hash_equals((string) ($intent['instance'] ?? ''), $instance_id);
        }
        if (
            '' !== $token
            || ! empty($state['live_work_tokened'])
            || ! empty($state['live_deferral_exhausted'])
            || $attempt < 1
            || $attempt > self::MAX_LIVE_ATTEMPTS
        ) {
            return false;
        }
        // A deferred legacy check is owed no sooner than its recorded
        // not-before time; an early duplicate event leaves it untouched.
        $not_before = '' !== (string) ($state['live_deferred_until'] ?? '')
            ? strtotime((string) $state['live_deferred_until'])
            : false;
        if (false !== $not_before && $not_before > time()) {
            return false;
        }
        $current = (string) ($state['state'] ?? '');
        if (1 === $attempt) {
            return 'published_pending_live_verification' === $current && ! array_key_exists('live_attempt', $state);
        }
        return 'public_delivery_failed' === $current && $attempt - 1 === (int) ($state['live_attempt'] ?? 0);
    }

    /** @param array<string,mixed> $intent */
    private static function live_marker_value(array $intent): string
    {
        return sprintf('%010d', max(0, (int) ($intent['attention'] ?? 0))) . ':' . (string) ($intent['token'] ?? '');
    }

    /** @return array<string,mixed>|null */
    private static function live_intent_of($state): ?array
    {
        return is_array($state) && is_array($state['live_intent'] ?? null) ? $state['live_intent'] : null;
    }

    /**
     * Replace the exact assurance state and its live-check index together.
     *
     * One routed transaction holds the state compare-and-swap and the marker
     * write, so a committed state that owes a check is always discoverable
     * and a marker never outlives its work. Callers are never inside another
     * transaction: this runs after a terminal swap or restore has committed.
     * Only the exact marker of the expected intent is deleted; a successor's
     * marker is written by its own transition.
     *
     * @param array<string,mixed> $expected
     * @param array<string,mixed> $replacement
     */
    private static function persist_live_transition(int $post_id, array $expected, array $replacement): bool
    {
        global $wpdb;

        $previous = self::live_intent_of($expected);
        $next = self::live_intent_of($replacement);
        $direct = isset($wpdb->postmeta)
            && is_string($wpdb->postmeta)
            && '' !== $wpdb->postmeta
            && is_callable([$wpdb, 'prepare'])
            && is_callable([$wpdb, 'query']);
        if (! $direct) {
            // Without the database there is no way to make the state and its
            // index one transaction. Acknowledging the work anyway would claim
            // a durable check that recovery can never find.
            return false;
        }
        if (! self::generation_restore_transaction('START TRANSACTION')) {
            return false;
        }
        $committed = false;
        try {
            if (! self::compare_and_swap_state($post_id, $expected, $replacement)) {
                return false;
            }
            if (null !== $next) {
                // The state row now owns this post's live work, so any other
                // marker row describes work that no longer exists.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- wpdb owns the table; the index rows are replaced inside the state transaction.
                $cleared = $wpdb->query($wpdb->prepare(
                    "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s /* encypher-live-marker-clear */",
                    $post_id,
                    self::LIVE_MARKER_META
                ));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- same transaction as the state write above.
                $written = false === $cleared ? false : $wpdb->query($wpdb->prepare(
                    "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES (%d, %s, %s) /* encypher-live-marker-write */",
                    $post_id,
                    self::LIVE_MARKER_META,
                    self::live_marker_value($next)
                ));
                if (1 !== (int) $written) {
                    return false;
                }
            } elseif (null !== $previous) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the exact completed marker only.
                $deleted = $wpdb->query($wpdb->prepare(
                    "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND BINARY meta_value = BINARY %s /* encypher-live-marker-delete */",
                    $post_id,
                    self::LIVE_MARKER_META,
                    self::live_marker_value($previous)
                ));
                if (false === $deleted) {
                    return false;
                }
            }
            if (! self::generation_restore_transaction('COMMIT')) {
                return false;
            }
            $committed = true;
            return true;
        } finally {
            if (! $committed) {
                self::generation_restore_transaction('ROLLBACK');
            }
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete($post_id, 'post_meta');
            }
        }
    }

    /**
     * Hand a persisted, unscheduled intent to cron and record the answer.
     *
     * The scheduler is asked for its error. A refusal is told apart from a
     * duplicate admission by looking for the matching event: a duplicate is
     * an accepted check, a veto or a failed cron write is not. A refused
     * check is recorded on the intent as attention, recovered on the next
     * permitted pass, and never reads as a check in progress.
     *
     * @param array<string,mixed> $state The exact state that was just persisted.
     */
    private static function dispatch_live_intent(int $post_id, array $state): void
    {
        $intent = self::live_intent_of($state);
        if (null === $intent || ! empty($intent['scheduled'])) {
            return;
        }
        $args = self::live_event_args($post_id, $intent);
        $result = function_exists('wp_schedule_single_event')
            ? wp_schedule_single_event(max(time(), (int) $intent['due']), self::LIVE_HOOK, $args, true)
            : new WP_Error('live_check_scheduler_unavailable', 'WordPress cron is unavailable.');
        $accepted = true === $result
            || (function_exists('wp_next_scheduled') && false !== wp_next_scheduled(self::LIVE_HOOK, $args));
        $recorded = $state;
        $recorded['live_intent']['scheduled'] = $accepted;
        $recorded['live_intent']['schedule_error'] = $accepted
            ? ''
            : (is_wp_error($result) ? (string) $result->get_error_code() : 'live_check_schedule_refused');
        $recorded['live_intent']['attention'] = $accepted
            ? max(time(), (int) $intent['due']) + self::LIVE_REPAIR_GRACE
            : time() + self::LIVE_SCHEDULE_RETRY;
        // A lost race leaves the earlier record; recovery reads the event.
        self::persist_live_transition($post_id, $state, $recorded);
    }

    /**
     * Claim the persisted live check this event names.
     *
     * The claim is a state transition: it records a lease owner and expiry
     * on the exact intent, and moves the index to the lease expiry so an
     * abandoned run is taken over. It refuses an event whose token, attempt
     * or identities are not the stored intent's, an early or stale event
     * (the intent is not yet due), and work another owner holds. Without a
     * stored intent only genuinely outstanding pre-token work is claimed,
     * and it is given a token now.
     *
     * @param array<string,mixed> $state
     * @return array<string,mixed>|null The claimed state.
     */
    private static function claim_live_intent(
        int $post_id,
        array $state,
        int $attempt,
        string $generation,
        string $instance_id,
        string $token
    ): ?array {
        $now = time();
        if (! self::live_event_owed($state, $attempt, $generation, $instance_id, $token)) {
            return null;
        }
        $intent = self::live_intent_of($state);
        if (null !== $intent) {
            if (
                (int) $intent['due'] > $now
                || ('' !== (string) $intent['lease_owner'] && (int) $intent['lease_until'] > $now)
            ) {
                return null;
            }
        } else {
            $intent = [
                'generation' => $generation,
                'instance' => $instance_id,
                'attempt' => max(1, $attempt),
                'due' => $now,
                'token' => self::mint_token(),
                'schedule_error' => '',
            ];
        }
        $intent['scheduled'] = true;
        $intent['schedule_error'] = '';
        $intent['lease_owner'] = self::mint_token();
        $intent['lease_until'] = $now + self::LIVE_LEASE_SECONDS;
        $intent['attention'] = $intent['lease_until'];
        $claimed = $state;
        $claimed['live_intent'] = $intent;
        $claimed['live_work_tokened'] = true;
        return self::persist_live_transition($post_id, $state, $claimed) ? $claimed : null;
    }

    /**
     * Whether the claimed run may still commit: its exact lease is the one
     * stored and has not expired. An expired owner never commits, even when
     * nobody has taken over yet; recovery will.
     *
     * @param array<string,mixed> $state   The state as just reread.
     * @param array<string,mixed> $claimed The state this run claimed.
     */
    private static function live_claim_current(array $state, array $claimed): bool
    {
        $current = self::live_intent_of($state);
        $mine = self::live_intent_of($claimed);
        return null !== $current
            && null !== $mine
            && '' !== (string) $mine['lease_owner']
            && hash_equals((string) $mine['token'], (string) ($current['token'] ?? ''))
            && hash_equals((string) $mine['lease_owner'], (string) ($current['lease_owner'] ?? ''))
            && (int) ($current['lease_until'] ?? 0) > time();
    }

    /**
     * Recover owed live checks in one bounded, fair batch.
     *
     * Runs on the recurring worker and on a permitted admin bootstrap,
     * whether or not signing is paused, and never for a reader's request.
     * Markers whose attention time has come are read oldest first; every
     * one examined moves its attention forward, so a backlog larger than
     * one batch is worked through in turn rather than starving its tail.
     * Due times, attempts and page progress are never reset.
     */
    public static function repair_live_checks(): void
    {
        global $wpdb;

        if (
            ! class_exists(SigningQueue::class)
            || ! SigningQueue::background_context()
            || (function_exists('wp_doing_ajax') && wp_doing_ajax())
            || (
                ! (function_exists('wp_doing_cron') && wp_doing_cron())
                && ! (defined('WP_CLI') && WP_CLI)
                && ! current_user_can('edit_posts')
            )
            || ! isset($wpdb->postmeta)
            || ! is_callable([$wpdb, 'prepare'])
            || ! is_callable([$wpdb, 'get_results'])
        ) {
            return;
        }
        $now = time();
        // Markers start with a ten-digit attention time, so "attention <=
        // now" is "value < now + 1"; the comparison stops inside the digits
        // and no collation rule can reorder it.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- wpdb owns the table; a bounded index read past the meta cache.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, meta_value FROM {$wpdb->postmeta}
             WHERE meta_key = %s AND meta_value < %s
             ORDER BY meta_value ASC, post_id ASC
             LIMIT %d /* encypher-live-marker-due */",
            self::LIVE_MARKER_META,
            sprintf('%010d', $now + 1),
            self::LIVE_REPAIR_BATCH
        ), ARRAY_A);
        foreach (is_array($rows) ? $rows : [] as $row) {
            self::repair_live_intent((int) ($row['post_id'] ?? 0), (string) ($row['meta_value'] ?? ''), $now);
        }
    }

    private static function repair_live_intent(int $post_id, string $marker, int $now): void
    {
        if ($post_id < 1) {
            return;
        }
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'post_meta');
        }
        $state = get_post_meta($post_id, self::STATE_META, true);
        $intent = self::live_intent_of($state);
        if (null === $intent || ! hash_equals(self::live_marker_value($intent), $marker)) {
            if (null === $intent) {
                // The work this marker indexed is finished or was replaced
                // by a new hold. Remove exactly this marker.
                delete_post_meta($post_id, self::LIVE_MARKER_META, $marker);
                return;
            }
            // The state is the owner; put its index back.
            delete_post_meta($post_id, self::LIVE_MARKER_META, $marker);
            if ('' === (string) get_post_meta($post_id, self::LIVE_MARKER_META, true)) {
                update_post_meta($post_id, self::LIVE_MARKER_META, self::live_marker_value($intent));
            }
            return;
        }
        if (is_array($state) && 'signed_scheduled' === (string) ($state['state'] ?? '')) {
            self::repair_promoted_schedule($post_id, $state, $intent, $now);
            return;
        }
        $generation = (string) $intent['generation'];
        $instance_id = (string) $intent['instance'];
        $owner_states = ['published_pending_live_verification', 'public_delivery_failed', 'live_verified'];
        $post = get_post($post_id);
        if (
            ! is_array($state)
            || ! in_array((string) ($state['state'] ?? ''), $owner_states, true)
            || ! hash_equals($generation, (string) ($state['publication_generation'] ?? ''))
            || ! hash_equals($instance_id, (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true))
            || ! is_object($post)
            || 'publish' !== (string) ($post->post_status ?? '')
            || '' !== (string) ($post->post_password ?? '')
        ) {
            // Superseded work: no check can be owed for it any more.
            $retired = $state;
            unset($retired['live_intent']);
            self::persist_live_transition($post_id, $state, $retired);
            return;
        }
        if ('' !== (string) $intent['lease_owner'] && (int) $intent['lease_until'] > $now) {
            return;
        }
        $args = self::live_event_args($post_id, $intent);
        $event = function_exists('wp_next_scheduled') ? wp_next_scheduled(self::LIVE_HOOK, $args) : false;
        $repaired = $state;
        // Takeover of an expired run: the lease goes, the work stays.
        $repaired['live_intent']['lease_owner'] = '';
        $repaired['live_intent']['lease_until'] = 0;
        if (false !== $event) {
            // Accepted and still waiting for a cron runner.
            $repaired['live_intent']['scheduled'] = true;
            $repaired['live_intent']['schedule_error'] = '';
            $repaired['live_intent']['attention'] = max($now, (int) $event, (int) $intent['due']) + self::LIVE_REPAIR_GRACE;
            self::persist_live_transition($post_id, $state, $repaired);
            return;
        }
        // Lost after acceptance, refused, or abandoned mid-run: ask again
        // at the original not-before time.
        $repaired['live_intent']['scheduled'] = false;
        // A refused, unclaimed intent is already exactly this. Writing the
        // same row again changes nothing, which MySQL reports as zero rows,
        // and the compare-and-swap would read that as a lost race.
        if ($repaired === $state || self::persist_live_transition($post_id, $state, $repaired)) {
            self::dispatch_live_intent($post_id, $repaired);
        }
    }

    /**
     * Recover the check a scheduled promotion owed before core published it.
     *
     * The intent was recorded at `publish_future_post`, before core's
     * promotion, so a failure of the transition that follows publication
     * cannot lose it. Once core has made the row public this records the
     * released state the transition would have recorded, keeping the same
     * work, and schedules it. A row core has not promoted yet keeps its
     * owed work and is looked at again after its due time. Any other row
     * owes nothing.
     *
     * @param array<string,mixed> $state
     * @param array<string,mixed> $intent
     */
    private static function repair_promoted_schedule(int $post_id, array $state, array $intent, int $now): void
    {
        $post = get_post($post_id);
        $status = is_object($post) ? (string) ($post->post_status ?? '') : '';
        $instance = (string) ($state['committed_instance_id'] ?? '');
        $same_work = '' !== $instance
            && hash_equals((string) ($state['publication_generation'] ?? ''), (string) ($intent['generation'] ?? ''))
            && hash_equals($instance, (string) ($intent['instance'] ?? ''))
            && hash_equals($instance, (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true));
        if ($same_work && 'publish' === $status && RslExport::has_current_committed_text_provenance($post_id)) {
            $released = self::promoted_schedule_state($post_id, $state, $post);
            if (self::persist_live_transition($post_id, $state, $released)) {
                self::dispatch_live_intent($post_id, $released);
            }
            return;
        }
        if ($same_work && 'future' === $status) {
            $due = strtotime((string) ($post->post_date_gmt ?? '') . ' GMT');
            $waiting = $state;
            $waiting['live_intent']['attention'] = max($now, false === $due ? $now : (int) $due) + self::LIVE_REPAIR_GRACE;
            self::persist_live_transition($post_id, $state, $waiting);
            return;
        }
        $retired = $state;
        unset($retired['live_intent']);
        self::persist_live_transition($post_id, $state, $retired);
    }

    /**
     * The state a promoted scheduled publication moves to once core has
     * made its row public. A check owed before promotion for the same
     * publication and signing pair is kept, token and all; otherwise one
     * is owed now. A password-gated row is operator-only and owes none.
     *
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private static function promoted_schedule_state(int $post_id, array $state, object $post): array
    {
        $released = $state;
        $released['published_at'] = gmdate('c');
        if ('' !== (string) ($post->post_password ?? '')) {
            $released['state'] = 'signed_operator_only';
            $released['live_check_kind'] = 'operator_only';
            $released['live_check_reason'] = 'password_protected';
            unset($released['live_intent']);
            return $released;
        }
        $released['state'] = 'published_pending_live_verification';
        $generation = (string) ($released['publication_generation'] ?? '');
        $instance = (string) ($released['committed_instance_id'] ?? '');
        $intent = self::live_intent_of($released);
        if (
            null === $intent
            || ! hash_equals($generation, (string) ($intent['generation'] ?? ''))
            || ! hash_equals($instance, (string) ($intent['instance'] ?? ''))
        ) {
            $released = self::with_live_intent($post_id, $released, 1, $generation, $instance, 5, 'publish');
        }
        return $released;
    }

    /**
     * A scheduled worker owns only one released publication and signing pair.
     *
     * @param array<string,mixed> $state
     */
    private static function live_worker_owns_state(
        int $post_id,
        array $state,
        string $generation,
        string $instance_id
    ): bool {
        $allowed = ['published_pending_live_verification', 'public_delivery_failed', 'live_verified'];
        $current_state = get_post_meta($post_id, self::STATE_META, true);
        $current_instance = (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true);
        return '' !== $generation
            && '' !== $instance_id
            && is_array($current_state)
            && $current_state === $state
            && in_array((string) ($state['state'] ?? ''), $allowed, true)
            && hash_equals($generation, (string) ($state['publication_generation'] ?? ''))
            && hash_equals($instance_id, (string) ($state['committed_instance_id'] ?? ''))
            && hash_equals($instance_id, $current_instance);
    }

    /**
     * Write one live-verification terminal value only while the exact
     * assurance state and committed signing instance still own the post.
     *
     * The metadata API cannot bind a write to rows for two other keys. These
     * statements make those predicates part of the storage write itself. The
     * conflicting-row joins fail closed if malformed duplicate post-meta rows
     * disagree about either owner.
     *
     * @param array<string,mixed> $state
     */
    private static function write_live_terminal_meta(
        int $post_id,
        string $meta_key,
        string $meta_value,
        array $state,
        string $generation,
        string $instance_id
    ): bool {
        global $wpdb;

        if (
            '' === $meta_key
            || ! self::live_worker_owns_state($post_id, $state, $generation, $instance_id)
            || ! isset($wpdb->postmeta)
            || ! is_string($wpdb->postmeta)
            || '' === $wpdb->postmeta
            || ! is_callable([$wpdb, 'prepare'])
            || ! is_callable([$wpdb, 'query'])
        ) {
            return false;
        }

        $serialized_state = function_exists('maybe_serialize')
            ? maybe_serialize($state)
            : serialize($state); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- standalone fallback serializes plugin-owned scalar/array assurance state, never objects or request data.
        $state_key = self::STATE_META;
        $instance_key = '_encypher_provenance_instance_id';
        do_action('encypher_live_terminal_meta_checkpoint', $meta_key, $post_id, $generation, $instance_id);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- wpdb owns the table name; the exact assurance state and instance are bound into the same statement as the terminal write.
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->postmeta} terminal
             INNER JOIN {$wpdb->postmeta} expected_assurance
                ON expected_assurance.post_id = terminal.post_id
               AND expected_assurance.meta_key = %s
               AND BINARY expected_assurance.meta_value = BINARY %s
             LEFT JOIN {$wpdb->postmeta} conflicting_assurance
                ON conflicting_assurance.post_id = terminal.post_id
               AND conflicting_assurance.meta_key = %s
               AND BINARY conflicting_assurance.meta_value <> BINARY %s
             INNER JOIN {$wpdb->postmeta} expected_instance
                ON expected_instance.post_id = terminal.post_id
               AND expected_instance.meta_key = %s
               AND BINARY expected_instance.meta_value = BINARY %s
             LEFT JOIN {$wpdb->postmeta} conflicting_instance
                ON conflicting_instance.post_id = terminal.post_id
               AND conflicting_instance.meta_key = %s
               AND BINARY conflicting_instance.meta_value <> BINARY %s
             SET terminal.meta_value = %s
             WHERE terminal.post_id = %d
               AND terminal.meta_key = %s
               AND conflicting_assurance.meta_id IS NULL
               AND conflicting_instance.meta_id IS NULL
             /* encypher-live-terminal-update */",
            $state_key,
            $serialized_state,
            $state_key,
            $serialized_state,
            $instance_key,
            $instance_id,
            $instance_key,
            $instance_id,
            $meta_value,
            $post_id,
            $meta_key
        ));
        if (is_numeric($updated) && (int) $updated > 0) {
            CoverageProjection::mark_dirty($post_id);
        }
        if (false === $updated) {
            return false;
        }

        $inserted = 0;
        if (0 === (int) $updated) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- same storage-level ownership boundary as the UPDATE; NOT EXISTS avoids adding another row for an existing key.
            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value)
                 SELECT DISTINCT %d, %s, %s
                 FROM {$wpdb->postmeta} expected_assurance
                 LEFT JOIN {$wpdb->postmeta} conflicting_assurance
                    ON conflicting_assurance.post_id = expected_assurance.post_id
                   AND conflicting_assurance.meta_key = %s
                   AND BINARY conflicting_assurance.meta_value <> BINARY %s
                 INNER JOIN {$wpdb->postmeta} expected_instance
                    ON expected_instance.post_id = expected_assurance.post_id
                   AND expected_instance.meta_key = %s
                   AND BINARY expected_instance.meta_value = BINARY %s
                 LEFT JOIN {$wpdb->postmeta} conflicting_instance
                    ON conflicting_instance.post_id = expected_assurance.post_id
                   AND conflicting_instance.meta_key = %s
                   AND BINARY conflicting_instance.meta_value <> BINARY %s
                 WHERE expected_assurance.post_id = %d
                   AND expected_assurance.meta_key = %s
                   AND BINARY expected_assurance.meta_value = BINARY %s
                   AND conflicting_assurance.meta_id IS NULL
                   AND conflicting_instance.meta_id IS NULL
                   AND NOT EXISTS (
                       SELECT 1 FROM {$wpdb->postmeta} existing
                       WHERE existing.post_id = %d AND existing.meta_key = %s
                   )
                 /* encypher-live-terminal-insert */",
                $post_id,
                $meta_key,
                $meta_value,
                $state_key,
                $serialized_state,
                $instance_key,
                $instance_id,
                $instance_key,
                $instance_id,
                $post_id,
                $state_key,
                $serialized_state,
                $post_id,
                $meta_key
            ));
            if (is_numeric($inserted) && (int) $inserted > 0) {
                CoverageProjection::mark_dirty($post_id);
            }
            if (false === $inserted) {
                return false;
            }
        }

        if ((int) $updated > 0 || (int) $inserted > 0) {
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete($post_id, 'post_meta');
            }
            return true;
        }

        return self::live_worker_owns_state($post_id, $state, $generation, $instance_id)
            && hash_equals($meta_value, (string) get_post_meta($post_id, $meta_key, true));
    }

    /**
     * The fetch target must be an HTTP(S) URL on the configured site origin.
     */
    private static function approved_live_url(string $url): bool
    {
        $target = wp_parse_url($url);
        $approved = wp_parse_url((string) home_url('/'));
        if (! is_array($target) || ! is_array($approved)) {
            return false;
        }
        $target_scheme = strtolower((string) ($target['scheme'] ?? ''));
        $approved_scheme = strtolower((string) ($approved['scheme'] ?? ''));
        $target_host = strtolower(rtrim((string) ($target['host'] ?? ''), '.'));
        $approved_host = strtolower(rtrim((string) ($approved['host'] ?? ''), '.'));
        if (
            ! in_array($target_scheme, ['http', 'https'], true)
            || $target_scheme !== $approved_scheme
            || '' === $target_host
            || $target_host !== $approved_host
            || isset($target['user'])
            || isset($target['pass'])
        ) {
            return false;
        }
        $target_port = (int) ($target['port'] ?? ('https' === $target_scheme ? 443 : 80));
        $approved_port = (int) ($approved['port'] ?? ('https' === $approved_scheme ? 443 : 80));
        return $target_port === $approved_port;
    }

    /**
     * Run one scheduled live check. The fifth argument is the persisted
     * work token; an event that does not name owed work (a replay after the
     * check concluded, exhausted or was replaced) returns before any page
     * request or state write.
     */
    public function verify_live_delivery(
        int $post_id,
        int $attempt = 1,
        string $generation = '',
        string $instance_id = '',
        string $token = ''
    ): void {
        $observed_state = get_post_meta($post_id, self::STATE_META, true);
        if (
            ! is_array($observed_state)
            || ! self::live_worker_owns_state($post_id, $observed_state, $generation, $instance_id)
            || ! self::live_event_owed($observed_state, $attempt, $generation, $instance_id, $token)
        ) {
            return;
        }

        $post = get_post($post_id);
        $url = get_permalink($post_id);
        if (
            ! $post
            || 'publish' !== (string) $post->post_status
            || '' !== (string) ($post->post_password ?? '')
            || ! is_string($url)
            || '' === $url
        ) {
            return;
        }
        // Cron execution and recovery share one claim boundary: this run
        // owns the work only after its lease is persisted on the exact
        // intent, and an early, stale or concurrently claimed event stops.
        $observed_state = self::claim_live_intent($post_id, $observed_state, $attempt, $generation, $instance_id, $token);
        if (null === $observed_state) {
            return;
        }
        $claimed_state = $observed_state;

        // An article split into pages is checked page by page: each page
        // carries only its own slice of the signature, or none by design.
        $plan = SignedDelivery::delivery_pages($post_id);
        $coverage = null;
        $progress = null;
        $error = null;
        if (null !== $plan) {
            $stop = false;
            $error = $this->check_delivered_pages(
                $post_id,
                $url,
                $plan,
                is_array($observed_state['live_pages_progress'] ?? null) ? $observed_state['live_pages_progress'] : null,
                $instance_id,
                static fn(): bool => self::live_worker_owns_state($post_id, $observed_state, $generation, $instance_id),
                $coverage,
                $progress,
                $stop
            );
            if ($stop) {
                self::retire_live_claim($post_id, $claimed_state);
                return;
            }
            if (! $error && null !== $progress) {
                // More pages remain. Nothing is decided yet: the progress is
                // kept under the same claim, and the rest are checked next at
                // the same attempt with a fresh work token.
                $current = get_post_meta($post_id, self::STATE_META, true);
                if (! is_array($current) || $current !== $observed_state || ! self::live_claim_current($current, $claimed_state)) {
                    return;
                }
                $state = $observed_state;
                $state['live_pages_progress'] = $progress;
                $state = self::with_live_intent($post_id, $state, $attempt, $generation, $instance_id, self::LIVE_PAGES_RESUME_DELAY);
                if (self::persist_live_transition($post_id, $observed_state, $state)) {
                    self::dispatch_live_intent($post_id, $state);
                }
                return;
            }
        } else {
            $body = self::fetch_live_page($url);
            if (is_wp_error($body)) {
                $error = $body;
            } else {
                $error = $this->match_delivered_generation($post_id, $body, $instance_id)
                    ?? self::missing_signed_media($post_id, $body);
            }
        }

        if (! $error && null === $plan) {
            // The permalink request can take seconds. Do not invoke the
            // verifier, which may write signing status, after ownership moved.
            if (! self::live_worker_owns_state($post_id, $observed_state, $generation, $instance_id)) {
                return;
            }
            $retracted = false;
            $error = $this->verify_delivered_page($post_id, $body, $instance_id, $retracted);
            if ($retracted) {
                // The publisher withdrew this signature while the check
                // was on its way. That is not a delivery failure and not
                // work owed, so the article is left as retracted and this
                // check stops here.
                self::retire_live_claim($post_id, $claimed_state);
                return;
            }
        }

        // The network and verification calls above may outlive their
        // generation. Re-read, validate both immutable identities, and CAS the
        // full state. A newer hold causes an immediate mutation-free exit.
        $observed_state = get_post_meta($post_id, self::STATE_META, true);
        if (
            ! is_array($observed_state)
            || ! self::live_worker_owns_state($post_id, $observed_state, $generation, $instance_id)
            // Only the unexpired owner of this exact claim may conclude it.
            || ! self::live_claim_current($observed_state, $claimed_state)
        ) {
            return;
        }
        if ($error && self::is_inconclusive_live_check($error)) {
            $this->defer_live_check($post_id, $observed_state, $attempt, $generation, $instance_id, $error);
            return;
        }
        $state = $observed_state;
        $state['state'] = $error ? 'public_delivery_failed' : 'live_verified';
        $state['live_checked_at'] = gmdate('c');
        $state['live_attempt'] = $attempt;
        $state['live_check_kind'] = 'scheduled';
        if ($error) {
            $state['live_error'] = $error->get_error_message();
            $state['live_check_reason'] = $error->get_error_code();
        } else {
            unset($state['live_error'], $state['live_check_reason']);
        }
        unset($state['live_pages_checked'], $state['live_pages_total'], $state['live_pages_progress']);
        foreach (self::LIVE_DEFERRAL_FIELDS as $field) {
            unset($state[$field]);
        }
        if (! $error && null !== $coverage) {
            $state['live_pages_checked'] = $coverage['checked'];
            $state['live_pages_total'] = $coverage['total'];
        }
        // A failed attempt owes the next one, recorded in this transition;
        // a conclusion owes nothing and its exact marker goes with it.
        if ($error && $attempt < self::MAX_LIVE_ATTEMPTS) {
            $state = self::with_live_intent($post_id, $state, $attempt + 1, $generation, $instance_id, 300 * $attempt);
        } else {
            unset($state['live_intent']);
        }
        if (! self::persist_live_transition($post_id, $observed_state, $state)) {
            return;
        }

        if ($error) {
            if (! self::live_worker_owns_state($post_id, $state, $generation, $instance_id)) {
                return;
            }
            self::append_event($post_id, 'live_check_failed', [
                'event_id' => 'live-fail:' . $post_id . ':' . $generation . ':' . $attempt . ':' . $error->get_error_code(),
                'generation' => $generation,
                'canonical_url' => (string) $url,
                'observed_status' => (string) $post->post_status,
                'instance_id' => $instance_id,
                'reason_code' => (string) $error->get_error_code(),
                'reason_text' => (string) $error->get_error_message(),
                'payload' => ['attempt' => $attempt],
            ]);
            if ($attempt >= self::MAX_LIVE_ATTEMPTS) {
                ErrorLog::record_failure($post_id, $error->get_error_code(), $error->get_error_message(), 'public_delivery');
            }
            $this->update_current_receipt_live_state($post_id, $generation, $instance_id, false, $error->get_error_message());
            self::dispatch_live_intent($post_id, $state);
            return;
        }

        if (! self::write_live_terminal_meta(
            $post_id,
            '_encypher_provenance_last_verified',
            current_time('mysql'),
            $state,
            $generation,
            $instance_id
        )) {
            return;
        }
        if (! self::write_live_terminal_meta(
            $post_id,
            '_encypher_provenance_status',
            'verified',
            $state,
            $generation,
            $instance_id
        )) {
            return;
        }
        $this->update_current_receipt_live_state($post_id, $generation, $instance_id, true, '', $coverage);
        if (! self::live_worker_owns_state($post_id, $state, $generation, $instance_id)) {
            return;
        }
        // A failure an earlier attempt logged for this article's public page
        // no longer describes it.
        ErrorLog::clear_public_delivery_failure($post_id);
        self::append_event($post_id, 'live_check_verified', [
            'event_id' => 'live-ok:' . $post_id . ':' . $generation . ':' . $attempt . ':' . $instance_id,
            'generation' => $generation,
            'canonical_url' => (string) $url,
            'observed_status' => (string) $post->post_status,
            'instance_id' => $instance_id,
            'reason_code' => 'live_verified',
            'payload' => null === $coverage
                ? ['attempt' => $attempt]
                : ['attempt' => $attempt, 'pages_checked' => $coverage['checked'], 'pages_total' => $coverage['total']],
        ]);
        do_action('encypher_live_delivery_verified', $post_id, $state);
    }

    /**
     * The editor's recheck of the article's public page, run now.
     *
     * This is the live check cron runs: the public page is fetched, its
     * delivery marker must name the committed signature, and the token that
     * page itself carried is verified through the site's own path. No
     * reader proof is minted here.
     *
     * A publication this class tracks records the recheck through its owed
     * work: the recheck becomes the check the state owes, so an attempt still
     * waiting for cron is replaced, a check another run holds is left to
     * finish, and the answer is the one the state recorded. An article signed
     * outside protected publication has no state to record on, so the same
     * check is run and answered without writing one.
     *
     * @return array{valid:bool,state:string,checked_at:string,reason:string,message:string,recorded:bool,pages_checked:int,pages_total:int}|WP_Error
     */
    public function editor_recheck(int $post_id)
    {
        $post = $post_id > 0 ? get_post($post_id) : null;
        $url = is_object($post) ? get_permalink($post_id) : false;
        if (
            ! is_object($post)
            || 'publish' !== (string) ($post->post_status ?? '')
            || ! is_string($url)
            || '' === $url
        ) {
            return new WP_Error(
                'recheck_not_public',
                __('This article is not published, so there is no public page to check.', 'encypher-provenance'),
                ['status' => 409]
            );
        }
        if ('' !== (string) ($post->post_password ?? '')) {
            return new WP_Error(
                'recheck_password_protected',
                __('This article is password protected, so readers are not served a signed page to check.', 'encypher-provenance'),
                ['status' => 409]
            );
        }
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'post_meta');
        }
        $instance_id = (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true);
        if ('' === $instance_id) {
            return new WP_Error(
                'recheck_not_signed',
                __('This article has no signature on record, so there is nothing to check yet.', 'encypher-provenance'),
                ['status' => 409]
            );
        }
        $state = get_post_meta($post_id, self::STATE_META, true);
        $generation = is_array($state) ? (string) ($state['publication_generation'] ?? '') : '';
        if (is_array($state) && self::live_worker_owns_state($post_id, $state, $generation, $instance_id)) {
            return $this->recorded_editor_recheck($post_id, $state, $generation, $instance_id);
        }

        return $this->unrecorded_editor_recheck($post_id, $url, $instance_id);
    }

    /**
     * Run the recheck as the owed work of a tracked publication.
     *
     * @param array<string,mixed> $state The state this publication owns now.
     * @return array{valid:bool,state:string,checked_at:string,reason:string,message:string,recorded:bool,pages_checked:int,pages_total:int}|WP_Error
     */
    private function recorded_editor_recheck(int $post_id, array $state, string $generation, string $instance_id)
    {
        $held = self::live_intent_of($state);
        if (null !== $held && '' !== (string) $held['lease_owner'] && (int) $held['lease_until'] > time()) {
            // Another run is checking this page now; its answer is recorded
            // on the state when it ends.
            return self::editor_recheck_answer('checking', true);
        }
        // The editor asked for a fresh check: earlier deferrals and page
        // progress belong to the check this one replaces.
        $fresh = $state;
        foreach (self::LIVE_DEFERRAL_FIELDS as $field) {
            unset($fresh[$field]);
        }
        unset($fresh['live_pages_progress']);
        $owed = self::with_live_intent($post_id, $fresh, 1, $generation, $instance_id, 0);
        $intent = self::live_intent_of($owed);
        $token = null === $intent ? '' : (string) $intent['token'];
        if ('' === $token || ! self::persist_live_transition($post_id, $state, $owed)) {
            return new WP_Error(
                'recheck_busy',
                __('This article changed while the check was starting. Check again.', 'encypher-provenance'),
                ['status' => 409]
            );
        }
        self::append_event($post_id, 'live_recheck_requested', [
            'event_id' => 'live-recheck:' . $post_id . ':' . $generation . ':' . $token,
            'generation' => $generation,
            'instance_id' => $instance_id,
        ]);

        $this->verify_live_delivery($post_id, 1, $generation, $instance_id, $token);

        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'post_meta');
        }
        $after = get_post_meta($post_id, self::STATE_META, true);
        $after = is_array($after) ? $after : [];
        $remaining = self::live_intent_of($after);
        if (
            (null !== $remaining && hash_equals($token, (string) ($remaining['token'] ?? '')))
            || ! empty($after['live_pages_progress'])
        ) {
            // Not concluded in this request: more pages remain, or the run
            // stopped before it could claim the work. Recovery owns the rest.
            return self::editor_recheck_answer('checking', true);
        }
        if ((int) ($after['live_deferrals'] ?? 0) > 0 || ! empty($after['live_deferral_exhausted'])) {
            return self::editor_recheck_answer(
                'unavailable',
                true,
                gmdate('c'),
                (string) ($after['live_deferred_reason'] ?? ''),
                (string) ($after['live_deferred_error'] ?? '')
            );
        }
        $concluded = (string) ($after['state'] ?? '');
        $coverage = isset($after['live_pages_total'])
            ? ['checked' => (int) ($after['live_pages_checked'] ?? 0), 'total' => (int) $after['live_pages_total']]
            : null;
        if ('live_verified' === $concluded) {
            return self::editor_recheck_answer('passed', true, (string) ($after['live_checked_at'] ?? ''), '', '', $coverage);
        }
        if ('public_delivery_failed' === $concluded) {
            $reason = (string) ($after['live_check_reason'] ?? '');
            return self::editor_recheck_answer(
                in_array($reason, self::FAILED_LIVE_CHECK_REASONS, true) ? 'failed' : 'unavailable',
                true,
                (string) ($after['live_checked_at'] ?? ''),
                $reason,
                (string) ($after['live_error'] ?? '')
            );
        }

        // The publication moved on while the check ran (a new hold or a
        // withdrawal); the check recorded nothing for it.
        return self::editor_recheck_answer('checking', true);
    }

    /**
     * Run one batch for a signed article with no tracked publication. Only
     * expiring page progress is saved; no publication verdict is recorded.
     *
     * @return array{valid:bool,state:string,checked_at:string,reason:string,message:string,recorded:bool,pages_checked:int,pages_scanned:int,pages_total:int}
     */
    private function unrecorded_editor_recheck(int $post_id, string $url, string $instance_id): array
    {
        // One fixed cache key and one mutex per post, never per signature.
        // These use the existing owned-data verify and claim families.
        $key = 'encypher_verify_editor_recheck_' . $post_id;
        $lock_key = 'encypher_claim_editor_recheck_' . $post_id;
        $lease_until = time() + self::LIVE_LEASE_SECONDS;
        $lock = OptionLock::acquire($lock_key, self::LIVE_LEASE_SECONDS);
        if (null === $lock) {
            return self::editor_recheck_answer(
                'unavailable', false, '', 'recheck_busy',
                __('Another public check is still running. Try again shortly.', 'encypher-provenance')
            );
        }

        try {
            $snapshot = self::editor_recheck_snapshot($post_id);
            $stopped = null === $snapshot
                || ! hash_equals($instance_id, $snapshot['instance_id'])
                || $url !== $snapshot['url'];
            $fingerprint = (string) ($snapshot['fingerprint'] ?? '');
            $still_signed = static function () use ($post_id, $fingerprint, $lease_until): bool {
                if (time() >= $lease_until || '' === $fingerprint) {
                    return false;
                }
                $current = self::editor_recheck_snapshot($post_id);
                return null !== $current && hash_equals($fingerprint, $current['fingerprint']);
            };
            $saved = get_transient($key);
            $resume = is_array($saved)
                && $fingerprint === ($saved['fingerprint'] ?? '')
                && is_array($saved['progress'] ?? null)
                ? $saved['progress']
                : null;
            // A crash, error or supersession cannot leave earlier coverage
            // available to a new check. Only a successful batch replaces it.
            delete_transient($key);
            $coverage = null;
            $progress = null;
            $error = null;
            if (! $stopped) {
                $plan = $snapshot['plan'];
                if (null !== $plan) {
                    $error = $this->check_delivered_pages(
                        $post_id, $url, $plan, $resume, $instance_id,
                        $still_signed, $coverage, $progress, $stopped
                    );
                } else {
                    $body = self::fetch_live_page($url);
                    if (is_wp_error($body)) {
                        $error = $body;
                    } else {
                        $error = $this->match_delivered_generation($post_id, $body, $instance_id)
                            ?? self::missing_signed_media($post_id, $body);
                        if (null === $error) {
                            $stopped = ! $still_signed();
                            if (! $stopped) {
                                $error = $this->verify_delivered_page($post_id, $body, $instance_id, $stopped);
                            }
                        }
                    }
                }
            }
            // The verifier can finish after a new signature, content edit,
            // page plan or lease takeover. Its old answer decides nothing.
            $stopped = $stopped || ! $still_signed();
            $checked_at = gmdate('c');
            if ($stopped) {
                return self::editor_recheck_answer(
                    'unavailable',
                    false,
                    $checked_at,
                    'recheck_superseded',
                    __('This article was signed again or its signature was withdrawn while the check ran. Check again.', 'encypher-provenance')
                );
            }
            if (null !== $error) {
                $reason = (string) $error->get_error_code();
                $failed = ! self::is_inconclusive_live_check($error) && in_array($reason, self::FAILED_LIVE_CHECK_REASONS, true);
                return self::editor_recheck_answer($failed ? 'failed' : 'unavailable', false, $checked_at, $reason, $error->get_error_message());
            }
            if (null !== $progress) {
                if (! set_transient($key, ['fingerprint' => $fingerprint, 'progress' => $progress], self::LIVE_LEASE_SECONDS)) {
                    return self::editor_recheck_answer(
                        'unavailable', false, $checked_at, 'recheck_progress_unavailable',
                        __('The page check could not save its progress. Check again.', 'encypher-provenance')
                    );
                }
                return self::editor_recheck_answer('checking', false, '', '', '', [
                    'checked' => (int) $progress['checked'],
                    'scanned' => (int) $progress['next'],
                    'total' => count($plan['pages']),
                ]);
            }

            return self::editor_recheck_answer('passed', false, $checked_at, '', '', $coverage);
        } finally {
            OptionLock::release($lock_key, $lock);
        }
    }

    /**
     * Pin resumable work to the currently public bytes and signature, not
     * just an instance id that a later signing commit may have retained.
     *
     * @return array{fingerprint:string,instance_id:string,url:string,plan:array<string,mixed>|null}|null
     */
    private static function editor_recheck_snapshot(int $post_id): ?array
    {
        $signature = Rest::committed_signature_fingerprint($post_id);
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'posts');
        }
        $post = get_post($post_id);
        $instance_id = (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true);
        $url = is_object($post) ? get_permalink($post_id) : false;
        if ('' === $signature || '' === $instance_id || ! is_object($post)
            || 'publish' !== (string) ($post->post_status ?? '')
            || '' !== (string) ($post->post_password ?? '')
            || ! is_string($url) || '' === $url) {
            return null;
        }
        $plan = SignedDelivery::delivery_pages($post_id);
        return [
            'fingerprint' => hash('sha256', (string) wp_json_encode([
                $signature, $instance_id, $url, (string) ($post->post_content ?? ''), $plan,
            ])),
            'instance_id' => $instance_id,
            'url' => $url,
            'plan' => $plan,
        ];
    }

    /**
     * Verify what one fetched single-page article proves it delivered: the
     * page's own delivery marker for this signature, asked through the
     * site's verify path outside the reader budget. $retracted reports a
     * withdrawal that arrived while the check was on its way.
     */
    private function verify_delivered_page(int $post_id, string $body, string $instance_id, bool &$retracted): ?WP_Error
    {
        $retracted = false;
        // Pin the signature before the verify reads the bytes it covers,
        // so the answer and the fence describe the same signature. The
        // pin drops the post meta cache, so the verify reads from after
        // that point too.
        $checked_signature = Rest::committed_signature_fingerprint($post_id);
        // The check asks about the page it just fetched, so it carries that
        // page's own proof of delivery. A published page with no delivery
        // marker did not carry the signature to a reader, which is the
        // failure this check exists to find.
        $delivery_token = '';
        $markers = self::delivered_markers($body);
        foreach (is_array($markers) ? $markers : [] as $marker) {
            if ((string) $post_id === $marker['post_id'] && hash_equals($instance_id, $marker['generation'])
                && 1 === preg_match('/\A[A-Za-z0-9-]+\z/', $marker['delivery'])) {
                $delivery_token = $marker['delivery'];
                break;
            }
        }
        if ('' === $delivery_token) {
            return new WP_Error(
                'public_delivery_unmarked',
                'The published page did not carry the signed article in full.'
            );
        }
        $request = new WP_REST_Request('POST', '/encypher-provenance/v1/verify');
        $request->set_param('post_id', $post_id);
        $request->set_param('delivery', $delivery_token);
        $verified = $this->rest->handle_site_verify_request($request);
        if (is_wp_error($verified)) {
            return $verified;
        }
        $payload = $verified instanceof WP_REST_Response ? (array) $verified->get_data() : [];
        if ($this->rest->record_retraction($post_id, $payload, $checked_signature)) {
            $retracted = true;
            return null;
        }
        if (empty($payload['valid']) && empty($payload['verified']) && 'verified' !== ($payload['status'] ?? '')) {
            return new WP_Error('public_integrity_invalid', 'The signing service could not verify the live publication.');
        }

        return null;
    }

    /**
     * @param array{checked:int,total:int,scanned?:int}|null $coverage
     * @return array{valid:bool,state:string,checked_at:string,reason:string,message:string,recorded:bool,pages_checked:int,pages_scanned:int,pages_total:int}
     */
    private static function editor_recheck_answer(
        string $state,
        bool $recorded,
        string $checked_at = '',
        string $reason = '',
        string $message = '',
        ?array $coverage = null
    ): array {
        return [
            'valid' => 'passed' === $state,
            'state' => $state,
            'checked_at' => $checked_at,
            'reason' => $reason,
            'message' => $message,
            'recorded' => $recorded,
            'pages_checked' => (int) ($coverage['checked'] ?? 0),
            'pages_scanned' => (int) ($coverage['scanned'] ?? $coverage['total'] ?? 0),
            'pages_total' => (int) ($coverage['total'] ?? 0),
        ];
    }

    /**
     * Nothing about the page is known: the verifier did not answer, the
     * page request never got an answer (a timeout or connection error), or
     * the site said it was busy. A missing page, an error page, a stale
     * marker or a failed verification is an answer, and fails the check.
     */
    private static function is_inconclusive_live_check(WP_Error $error): bool
    {
        $code = $error->get_error_code();
        if ('encypher_check_unavailable' === $code || 'http_request_failed' === $code) {
            return true;
        }
        $data = $error->get_error_data();

        return 'public_delivery_http' === $code
            && is_array($data)
            && in_array((int) ($data['status'] ?? 0), self::LIVE_PAGE_BUSY_STATUSES, true);
    }

    /**
     * Ask the same live check again later, or stop asking once the deferral
     * budget is spent. Neither changes the assurance state, the attempt
     * count, the receipt or the failure log: an unanswered check is not a
     * failed one. Page progress already made is kept.
     *
     * @param array<string,mixed> $observed_state The state this worker owns.
     */
    private function defer_live_check(
        int $post_id,
        array $observed_state,
        int $attempt,
        string $generation,
        string $instance_id,
        WP_Error $error
    ): void {
        $deferrals = (int) ($observed_state['live_deferrals'] ?? 0);
        $state = $observed_state;
        $state['live_deferred_reason'] = $error->get_error_code();
        $state['live_deferred_error'] = $error->get_error_message();
        if ($deferrals >= RuntimeConfig::get(RuntimeConfig::LIVE_CHECK_MAX_DEFERRALS)) {
            // The reader check of a still-unchecked publication reads
            // "unavailable" from here. A conclusion recorded earlier keeps
            // its own time.
            $state['live_deferral_exhausted'] = true;
            $state['live_deferral_exhausted_at'] = gmdate('c');
            unset($state['live_deferred_until'], $state['live_intent']);
            self::persist_live_transition($post_id, $observed_state, $state);
            return;
        }
        $data = $error->get_error_data();
        $retry_after = is_array($data) ? max(0, min(self::LIVE_DEFER_CAP, (int) ($data['retry_after'] ?? 0))) : 0;
        $delay = self::live_deferral_delay($post_id, $generation, $deferrals, $retry_after);
        $state['live_deferrals'] = $deferrals + 1;
        $state['live_deferred_until'] = gmdate('c', time() + $delay);
        // The not-before time is the intent's due time; recovery never moves it.
        $state = self::with_live_intent($post_id, $state, $attempt, $generation, $instance_id, $delay);
        if (self::persist_live_transition($post_id, $observed_state, $state)) {
            self::dispatch_live_intent($post_id, $state);
        }
    }

    /**
     * End a claimed run that must record nothing, such as a withdrawal that
     * arrived while the check was on its way. The claim's exact work goes
     * with it so recovery does not run the check again. A state that moved
     * on keeps whatever its new owner recorded.
     *
     * @param array<string,mixed> $claimed
     */
    private static function retire_live_claim(int $post_id, array $claimed): void
    {
        $current = get_post_meta($post_id, self::STATE_META, true);
        if (! is_array($current) || $current !== $claimed) {
            return;
        }
        $retired = $claimed;
        unset($retired['live_intent']);
        self::persist_live_transition($post_id, $claimed, $retired);
    }

    /**
     * Seconds before deferred live check number $deferrals + 1.
     *
     * Doubles from LIVE_DEFER_BASE to LIVE_DEFER_CAP, then moves by up to 10
     * percent either way, derived from the article, its generation and the
     * try. Sites behind one egress address that were refused together do not
     * come back together, and the schedule stays reproducible. Never sooner
     * than the verifier's retry_after.
     */
    private static function live_deferral_delay(int $post_id, string $generation, int $deferrals, int $retry_after): int
    {
        $base = min(self::LIVE_DEFER_CAP, self::LIVE_DEFER_BASE * (2 ** min($deferrals, 6)));
        $spread = ((int) sprintf('%u', crc32($post_id . '|' . $generation . '|' . $deferrals)) % 21) - 10;

        return max(1, $retry_after, (int) round($base * (100 + $spread) / 100));
    }

    /**
     * The public delivery check for an article split into pages.
     *
     * Every page is fetched at the URL core links it from. A page with a
     * recorded slice must carry the marker for this signature with that
     * page's own token, and the signing service must verify the passage the
     * token names. A page without a slice carries no marks by design; that
     * is recorded as a page not checked, never as a failure. It must still
     * be served, and it must not carry an older signature's marker.
     *
     * One run fetches and verifies at most LIVE_PAGES_PER_RUN pages. When
     * more remain, it hands back where to resume: the plan it worked from,
     * the next page, the pages checked so far and the signed media no page
     * has shown yet. A run that finds the plan changed starts again from the
     * first page. Each passage is verified through the site's own path,
     * outside the anonymous reader budget.
     *
     * @param array{pending:bool,pages:array<int,array<string,mixed>|null>} $plan From SignedDelivery::delivery_pages().
     * @param array<string,mixed>|null                                      $resume   Where an earlier run of this check stopped.
     * @param callable():bool                                               $owned    Whether the caller still owns this check, asked before any verify.
     * @param array{checked:int,total:int}|null                             $coverage Out: the pages checked, once every page was.
     * @param array<string,mixed>|null                                      $progress Out: where the next run resumes, while pages remain.
     * @param bool                                                          $stop     Out: the check must end and record nothing.
     */
    private function check_delivered_pages(
        int $post_id,
        string $permalink,
        array $plan,
        ?array $resume,
        string $instance_id,
        callable $owned,
        ?array &$coverage,
        ?array &$progress,
        bool &$stop
    ): ?WP_Error {
        $coverage = null;
        $progress = null;
        $stop = false;
        if (! empty($plan['pending'])) {
            return new WP_Error(
                'public_page_record_pending',
                'The pages of this article have no page record for its signature yet.'
            );
        }

        $pages = array_values($plan['pages']);
        $total = count($pages);
        $fingerprint = md5((string) wp_json_encode($pages));
        $from = 0;
        $checked = 0;
        $media = self::signed_media_urls($post_id);
        if (
            is_array($resume)
            && $fingerprint === ($resume['plan'] ?? '')
            && (int) ($resume['next'] ?? 0) > 0
            && (int) $resume['next'] < $total
            && is_array($resume['media_missing'] ?? null)
        ) {
            $from = (int) $resume['next'];
            $checked = (int) ($resume['checked'] ?? 0);
            $media = array_values(array_map('strval', $resume['media_missing']));
        }
        $to = min($total, $from + self::LIVE_PAGES_PER_RUN);

        $tokens = [];
        for ($index = $from; $index < $to; $index++) {
            $scope = $pages[$index];
            $number = $index + 1;
            $body = self::fetch_live_page(self::page_url($post_id, $permalink, $number));
            if (is_wp_error($body)) {
                return $body;
            }
            $media = self::media_not_in($media, $body);
            $markers = self::delivered_markers($body);
            if (is_wp_error($markers)) {
                return $markers;
            }
            $expected = null === $scope ? '' : SignedDelivery::delivery_token($post_id, $scope);
            $current = false;
            $delivered = false;
            $other = false;
            foreach ($markers as $marker) {
                if ((string) $post_id !== $marker['post_id']) {
                    continue;
                }
                if ('' === $marker['generation'] || ! hash_equals($instance_id, $marker['generation'])) {
                    $other = true;
                    continue;
                }
                $current = true;
                if ('' !== $expected && hash_equals($expected, $marker['delivery'])) {
                    $delivered = true;
                }
            }
            if ($other && ! $current) {
                return new WP_Error(
                    'public_generation_stale',
                    sprintf('Page %d of the public article did not contain the newly signed provenance generation.', $number)
                );
            }
            if (null === $scope) {
                continue;
            }
            if (! $delivered) {
                return new WP_Error(
                    'public_page_unmarked',
                    sprintf('Page %d of the published article did not carry its signed passage.', $number)
                );
            }
            $tokens[$number] = $expected;
        }
        if ($to === $total && [] !== $media) {
            return self::signed_media_missing_error();
        }

        // The page requests can take seconds. Do not invoke the verifier,
        // which may write signing status, after ownership moved.
        if (! $owned()) {
            $stop = true;
            return null;
        }
        $checked_signature = Rest::committed_signature_fingerprint($post_id);
        foreach ($tokens as $number => $token) {
            $request = new WP_REST_Request('POST', '/encypher-provenance/v1/verify');
            $request->set_param('post_id', $post_id);
            $request->set_param('delivery', $token);
            $verified = $this->rest->handle_site_verify_request($request);
            if (is_wp_error($verified)) {
                return $verified;
            }
            $payload = $verified instanceof WP_REST_Response ? (array) $verified->get_data() : [];
            if ($this->rest->record_retraction($post_id, $payload, $checked_signature)) {
                // Withdrawn while the check was on its way: not a delivery
                // failure, and the article stays retracted.
                $stop = true;
                return null;
            }
            // A page answer covers its passage only, and says so: `valid`
            // on it means that passage verified.
            if ('passage' !== ($payload['scope'] ?? '') || empty($payload['valid'])) {
                return new WP_Error(
                    'public_integrity_invalid',
                    sprintf('The signing service could not verify page %d of the live publication.', $number)
                );
            }
        }
        $checked += count($tokens);
        if ($to < $total) {
            $progress = [
                'plan' => $fingerprint,
                'next' => $to,
                'checked' => $checked,
                'media_missing' => $media,
            ];

            return null;
        }
        $coverage = ['checked' => $checked, 'total' => $total];

        return null;
    }

    /**
     * Fetch one public page for the delivery check.
     *
     * @return string|WP_Error The page body, or why it could not be read.
     */
    private static function fetch_live_page(string $url)
    {
        if (! self::approved_live_url($url)) {
            return new WP_Error('public_delivery_origin_invalid', 'The public URL is not on the approved site origin.');
        }
        // The safe transport blocks private-address targets. Redirects are
        // disabled, so an approved permalink cannot bounce the verifier to
        // an attacker-controlled origin or private service.
        $response = wp_safe_remote_get($url, [
            'timeout' => 3,
            'redirection' => 0,
            'headers' => ['Cache-Control' => 'no-cache'],
            'user-agent' => 'Encypher-WordPress-Live-Verification/' . ENCYPHER_PROVENANCE_VERSION,
        ]);
        if (is_wp_error($response)) {
            // Core reports a refused address as the same transport error a
            // timeout is, and answers a pre_http_request filter before it
            // checks the address at all. So the address is checked only
            // after a transport error: a refused one is a lasting answer,
            // not a check to retry.
            if ('http_request_failed' === $response->get_error_code() && false === wp_http_validate_url($url)) {
                return new WP_Error('public_delivery_url_rejected', 'The public URL resolves to an address this site does not request.');
            }
            return $response;
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        if (200 !== $status) {
            $retry_after = wp_remote_retrieve_header($response, 'retry-after');
            return new WP_Error(
                'public_delivery_http',
                sprintf('The public URL returned HTTP %d.', $status),
                [
                    'status' => $status,
                    'retry_after' => is_numeric($retry_after) ? max(0, (int) $retry_after) : 0,
                ]
            );
        }

        return (string) wp_remote_retrieve_body($response);
    }

    /** A signed media URL the delivered pages do not contain, as an error. */
    private static function missing_signed_media(int $post_id, string $body): ?WP_Error
    {
        return [] === self::media_not_in(self::signed_media_urls($post_id), $body)
            ? null
            : self::signed_media_missing_error();
    }

    /** @return list<string> The public URLs of this post's signed media. */
    private static function signed_media_urls(int $post_id): array
    {
        $urls = [];
        foreach (VipMediaDelivery::public_signed_media($post_id) as $media) {
            $media_url = (string) ($media['url'] ?? '');
            if ('' !== $media_url) {
                $urls[] = $media_url;
            }
        }

        return $urls;
    }

    /**
     * @param list<string> $urls
     * @return list<string> The URLs this delivered page does not contain.
     */
    private static function media_not_in(array $urls, string $body): array
    {
        if ([] === $urls) {
            return [];
        }
        $decoded = html_entity_decode($body, ENT_QUOTES, 'UTF-8');

        return array_values(array_filter($urls, static fn(string $url): bool => ! str_contains($decoded, $url)));
    }

    private static function signed_media_missing_error(): WP_Error
    {
        return new WP_Error('public_signed_media_missing', 'A signed media URL was not present in the delivered page.');
    }

    /**
     * The public URL of one page of an article, as core links it.
     *
     * Core's own link keeps the site's permalink shape, so the request is
     * not redirected to it; without core's helper, the `page` query
     * argument serves the same page.
     */
    private static function page_url(int $post_id, string $permalink, int $page): string
    {
        if (1 === $page) {
            return $permalink;
        }
        if (function_exists('_wp_link_page')) {
            // _wp_link_page() reads the global post, which a cron worker
            // does not have. It is set for the call and put back.
            $had_post = array_key_exists('post', $GLOBALS);
            $previous = $had_post ? $GLOBALS['post'] : null;
            $GLOBALS['post'] = get_post($post_id); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.
            try {
                $link = (string) _wp_link_page($page);
            } finally {
                if ($had_post) {
                    $GLOBALS['post'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the caller's own value.
                } else {
                    unset($GLOBALS['post']);
                }
            }
            if (1 === preg_match('/href="([^"]+)"/', $link, $match)) {
                return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
            }
        }

        return (string) add_query_arg('page', (string) $page, $permalink);
    }

    /**
     * Match the delivered document against the invariant provenance marker.
     *
     * The marker binds the post id and the committed signing generation on one
     * element, and it is rendered whenever signed content is served. The
     * optional reader badge is accepted as a second marker shape, so an older
     * cached page still verifies, but hiding the badge cannot fail a check.
     *
     * @return WP_Error|null Null when the current generation is delivered.
     */
    private function match_delivered_generation(int $post_id, string $body, string $expected)
    {
        if ('' === $expected) {
            return new WP_Error('public_generation_unknown', 'The worker has no committed provenance generation to match.');
        }

        $markers = self::delivered_markers($body);
        if (is_wp_error($markers)) {
            return $markers;
        }

        $for_this_post = 0;
        foreach ($markers as $marker) {
            if ((string) $post_id !== $marker['post_id']) {
                continue;
            }
            $for_this_post++;
            if ('' !== $marker['generation'] && hash_equals($expected, $marker['generation'])) {
                return null;
            }
        }

        return $for_this_post > 0
            ? new WP_Error('public_generation_stale', 'The public page did not contain the newly signed provenance generation.')
            : new WP_Error('public_provenance_missing', 'The public page did not carry the invariant provenance marker for this post.');
    }

    /**
     * Collect delivery markers from the fetched document.
     *
     * Only real attributes of real elements are read, and the post id and the
     * generation must sit on the same element, so a matching string in text, a
     * comment, or an unrelated node cannot satisfy a check.
     *
     * @return array<int,array{post_id:string,generation:string,delivery:string}>|WP_Error
     */
    private static function delivered_markers(string $body)
    {
        if ('' === trim($body)) {
            return new WP_Error('public_delivery_empty', 'The public URL returned an empty document.');
        }
        if (! class_exists('\DOMDocument')) {
            return new WP_Error('public_delivery_parser_unavailable', 'The PHP DOM extension is required to verify delivered provenance.');
        }

        $document = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML('<?xml encoding="UTF-8">' . $body, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $loaded) {
            return new WP_Error('public_delivery_unparsable', 'The delivered document could not be parsed as HTML.');
        }

        $markers = [];
        foreach ($document->getElementsByTagName('*') as $element) {
            if (! $element instanceof \DOMElement) {
                continue;
            }
            $post_id = trim($element->getAttribute('data-encypher-live-post'));
            if ('' !== $post_id) {
                $markers[] = [
                    'post_id' => $post_id,
                    'generation' => trim($element->getAttribute('data-encypher-live-signing-generation')),
                    'delivery' => trim($element->getAttribute('data-encypher-delivery')),
                ];
                continue;
            }
            $classes = preg_split('/\s+/', (string) $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY);
            if (is_array($classes) && in_array('encypher-c2pa-badge', $classes, true)) {
                $markers[] = [
                    'post_id' => trim($element->getAttribute('data-post-id')),
                    'generation' => trim($element->getAttribute('data-provenance-generation')),
                    'delivery' => '',
                ];
            }
        }

        return $markers;
    }

    /**
     * Whether a passed live check of a paginated article checked none of
     * its pages: every page is unmarked by design (a document-level carrier,
     * or each break inside a sentence). The article is public and nothing
     * failed, but no text was confirmed, so no surface may call it verified.
     * Read from the counts the check already records; there is no state of
     * its own.
     *
     * @param array<string,mixed> $reader_check The projection's `reader_check`.
     */
    public static function checked_no_page(array $reader_check): bool
    {
        return 'passed' === ($reader_check['state'] ?? '')
            && (int) ($reader_check['pages_total'] ?? 0) >= 2
            && 0 === (int) ($reader_check['pages_checked'] ?? 0);
    }

    /** checked_no_page() for one post, read from its recorded live check. */
    public static function checked_no_page_for_post(int $post_id): bool
    {
        $state = get_post_meta($post_id, self::STATE_META, true);

        return is_array($state)
            && 'live_verified' === ($state['state'] ?? '')
            && self::checked_no_page([
                'state' => 'passed',
                'pages_checked' => $state['live_pages_checked'] ?? 0,
                'pages_total' => $state['live_pages_total'] ?? 0,
            ]);
    }

    /**
     * @param array<string,string> $states
     * @return array<string,string>
     */
    public function display_post_state(array $states, $post): array
    {
        $state = get_post_meta((int) $post->ID, self::STATE_META, true);
        if (! is_array($state)) {
            return $states;
        }
        $value = (string) ($state['state'] ?? '');
        if (in_array($value, ['preparing', 'preparing_update'], true)) {
            $states['encypher-preparing'] = __('Held for signing', 'encypher-provenance');
        } elseif ('signed_scheduled' === $value) {
            $states['encypher-ready'] = __('Provenance ready', 'encypher-provenance');
        } elseif ('live_verified' === $value) {
            $states['encypher-live'] = self::checked_no_page_for_post((int) $post->ID)
                ? __('Public; no page carries marks', 'encypher-provenance')
                : __('Live provenance verified', 'encypher-provenance');
        } elseif ('signed_operator_only' === $value) {
            $states['encypher-ready'] = __('Provenance ready (operator only)', 'encypher-provenance');
        } elseif (in_array($value, ['signing_failed', 'public_delivery_failed'], true)) {
            $states['encypher-issue'] = __('Provenance issue', 'encypher-provenance');
        } elseif (in_array($value, ['cancelled', 'cancelled_restored_public', 'cancelled_restored_draft'], true)) {
            $states['encypher-cancelled'] = __('Publication cancelled', 'encypher-provenance');
        } elseif ('emergency_unsigned' === $value) {
            $states['encypher-unsigned'] = __('Published unsigned', 'encypher-provenance');
        }
        return $states;
    }

    // -----------------------------------------------------------------------
    // Operator read model
    // -----------------------------------------------------------------------

    /**
     * The publication-assurance status dimension for one post.
     *
     * Assurance is separate from the signing status, and a delivery failure
     * dominates a stale Signed or Verified label.
     *
     * @return array{state:string,assurance_state:string,severity:string,dominates_label:bool}
     */
    public static function assurance_dimension(int $post_id): array
    {
        $state = get_post_meta($post_id, self::STATE_META, true);
        $current = is_array($state) ? (string) ($state['state'] ?? '') : '';
        $canonical = ContentStatus::assurance_state($current);
        if ('failed' === $canonical) {
            $severity = 'failed';
        } elseif ('cancelled' === $canonical) {
            $severity = 'cancelled';
        } elseif ('bypassed' === $canonical) {
            $severity = 'bypassed';
        } elseif (in_array($canonical, ['live_verified', 'operator_only'], true)) {
            $severity = 'ok';
        } elseif (in_array($canonical, ['held', 'live_unverified'], true)) {
            $severity = 'pending';
        } else {
            $severity = 'none';
        }

        return [
            'state' => $current,
            'assurance_state' => $canonical,
            'severity' => $severity,
            // Only a failed assurance overrides a Signed or Verified label.
            'dominates_label' => 'failed' === $canonical,
        ];
    }

    /**
     * One authoritative projection of publication assurance for a post.
     *
     * @return array<string,mixed>
     */
    public static function projection(int $post_id): array
    {
        $raw = get_post_meta($post_id, self::STATE_META, true);
        $state = is_array($raw) ? $raw : [];
        $current = (string) ($state['state'] ?? '');
        $generation = (string) ($state['publication_generation'] ?? '');
        $post = $post_id > 0 ? get_post($post_id) : null;
        // The editors read "connected" from the same fact as Status, the
        // signing paths and the protected-publish policy: a stored key. A
        // pending network reconnect sets the key aside for requests, but the
        // site is still connected and its publications are still protected.
        $connected = ConnectionSecurity::site_connected();
        $dimension = self::assurance_dimension($post_id);
        $receipt = class_exists(PublicationEventLog::class)
            ? PublicationEventLog::current_receipt($post_id)
            : null;
        $receipt_token = is_array($receipt) ? (string) ($receipt['receipt_token'] ?? '') : '';
        $availability = self::receipt_availability($post_id);
        // The candidate bytes are still held while a commit is pending and
        // while a failed attempt waits for an operator. `assurance_state` says
        // whether that wait needs a human; this says whether bytes are public.
        $held = in_array($current, self::CANCELLABLE_STATES, true);
        $outcome = self::publication_outcome($post_id, $generation);
        $registry = class_exists(PublisherPublication::class)
            ? PublisherPublication::projection($post_id)
            : [];
        $receipt_url = self::receipt_url($post_id);
        $receipt_json_url = '' === $receipt_url
            ? ''
            : self::receipt_route_url($post_id, $receipt_token, true);
        $signed = RslExport::has_current_committed_text_provenance($post_id);
        // A candidate whose signing job waits for the site to be connected
        // again is neither stalled nor failed: it is signed and published on
        // reconnect, and meanwhile the author may cancel it or release it.
        $waiting_for_connection = in_array($current, self::HELD_STATES, true)
            && class_exists(SigningStatus::class)
            && method_exists(SigningStatus::class, 'waiting_for_connection')
            && SigningStatus::waiting_for_connection($post_id);
        $stalled = ! $waiting_for_connection && self::signing_stalled($post_id, $current);
        $phase = $waiting_for_connection
            ? [
                'phase' => 'waiting_for_connection',
                'blocked_reason' => __('This site is not connected. The change is signed and published when the site is connected again.', 'encypher-provenance'),
            ]
            : self::publish_phase($current, $state, $signed, $stalled);
        $chain = class_exists(PublicationEventLog::class)
            ? PublicationEventLog::chain($post_id)
            : ['available' => false, 'head_sequence' => 0, 'entries' => []];
        $chain_entries = is_array($chain['entries'] ?? null) ? $chain['entries'] : [];
        $last_successful_check_at = '';
        $recorded_failure_reason = '';
        for ($index = count($chain_entries) - 1; $index >= 0; --$index) {
            $entry = is_array($chain_entries[$index] ?? null) ? $chain_entries[$index] : [];
            if (
                '' !== $generation
                && ! hash_equals($generation, (string) ($entry['generation'] ?? ''))
            ) {
                continue;
            }
            $event_type = (string) ($entry['type'] ?? '');
            if ('' === $last_successful_check_at && 'live_check_verified' === $event_type) {
                $last_successful_check_at = (string) ($entry['at'] ?? '');
            }
            if ('' === $recorded_failure_reason && 'live_check_failed' === $event_type) {
                $recorded_failure_reason = (string) ($entry['reason_code'] ?? '');
            }
            if ('' !== $last_successful_check_at && '' !== $recorded_failure_reason) {
                break;
            }
        }
        $check_reason = 'public_delivery_failed' === $current
            ? (string) ($state['live_check_reason'] ?? $recorded_failure_reason)
            : (string) ($state['live_check_reason'] ?? '');
        // Only a publication that was never checked reads as "could not run":
        // an earlier pass or failure stays the current answer.
        $check_unanswered = 'published_pending_live_verification' === $current
            && ! empty($state['live_deferral_exhausted']);
        if ($check_unanswered && '' === $check_reason) {
            $check_reason = (string) ($state['live_deferred_reason'] ?? '');
        }
        if ('live_verified' === $current) {
            $reader_check_state = 'passed';
        } elseif ('published_pending_live_verification' === $current) {
            // A check the verifier could not answer is retried automatically;
            // once the retries are spent it could not run, which is not a
            // failed check.
            $reader_check_state = $check_unanswered ? 'unavailable' : 'checking';
        } elseif ('public_delivery_failed' === $current) {
            $reader_check_state = in_array($check_reason, self::FAILED_LIVE_CHECK_REASONS, true) ? 'failed' : 'unavailable';
        } elseif ('signed_operator_only' === $current) {
            $reader_check_state = 'not_applicable';
        } else {
            $reader_check_state = 'not_run';
        }
        // A check WordPress cron refused, or that could not be recorded as
        // scheduled, is retried by recovery. It is not a check in progress:
        // a never-checked publication reads "unavailable" with its reason,
        // and an earlier answer stays the answer, as history.
        $live_intent = self::live_intent_of($state);
        $schedule_attention = null !== $live_intent
            && '' !== (string) ($live_intent['schedule_error'] ?? '')
            && in_array($current, ['published_pending_live_verification', 'public_delivery_failed'], true);
        $check_error = (string) ($state['live_error'] ?? '');
        if ($schedule_attention && 'published_pending_live_verification' === $current) {
            $reader_check_state = 'unavailable';
            $check_reason = 'live_check_unscheduled';
            $check_error = __('The public check could not be scheduled. It is retried automatically; make sure WordPress cron runs on this site.', 'encypher-provenance');
        }
        $observed_status = is_object($post) ? (string) ($post->post_status ?? '') : '';
        $is_public = is_object($post)
            && 'publish' === $observed_status
            && '' === (string) ($post->post_password ?? '');
        if ($held) {
            $publication_state = 'held';
        } elseif ('cancelled' === $dimension['assurance_state']) {
            $publication_state = 'cancelled';
        } elseif ('superseded' === $dimension['assurance_state']) {
            $publication_state = 'superseded';
        } elseif ('operator_only' === $dimension['assurance_state']) {
            $publication_state = 'operator_only';
        } elseif ($is_public) {
            $publication_state = 'public';
        } elseif (is_object($post)) {
            $publication_state = 'private';
        } else {
            $publication_state = 'unknown';
        }
        $was_public = ! empty($state['was_public']);
        $candidate = [
            'title' => (string) ($state['candidate_title'] ?? ''),
            'excerpt' => (string) ($state['candidate_excerpt'] ?? ''),
            'content' => (string) ($state['candidate_content'] ?? ''),
        ];
        $current_live = [
            'title' => is_object($post) ? (string) ($post->post_title ?? '') : '',
            'excerpt' => is_object($post) ? (string) ($post->post_excerpt ?? '') : '',
            'content' => is_object($post) ? (string) ($post->post_content ?? '') : '',
        ];
        if ($held && ! $was_public) {
            // Older first-publication holds kept the candidate only in the
            // pending post row. Fill any absent snapshot fields from that
            // authoritative non-public row, and never expose it as current_live.
            foreach ($candidate as $field => $value) {
                if ('' === $value) {
                    $candidate[$field] = $current_live[$field];
                }
            }
            $current_live = ['title' => '', 'excerpt' => '', 'content' => ''];
        }

        return [
            'assurance_state' => $dimension['assurance_state'],
            'internal_state' => $current,
            'severity' => $dimension['severity'],
            'dominates_label' => $dimension['dominates_label'],
            'display_state_override' => $dimension['dominates_label'] ? 'needs_attention' : '',
            'needs_operator_attention' => in_array($dimension['severity'], ['failed', 'bypassed'], true)
                || 'failed' === (string) ($registry['delivery_state'] ?? '')
                || $schedule_attention,
            'publish_phase' => $phase['phase'],
            'blocked_reason' => $phase['blocked_reason'],
            'publish_facts' => [
                'protected_publish_enabled' => self::protected_publish_enabled(),
                // Read once per projection. While paused nothing new is
                // signed: a protected hold waits, an ordinary save publishes
                // unsigned, and already-admitted work stays as it is.
                'signing_paused' => class_exists(EnvironmentGuard::class) && EnvironmentGuard::signing_paused(),
                'connected' => $connected,
                'applies' => self::applies_to_post($post_id),
                'fail_open' => self::fail_open(),
                'candidate_status' => (string) ($state['requested_status'] ?? ''),
                'held' => $held,
                'signing_stalled' => $stalled,
                'waiting_for_connection' => $waiting_for_connection,
                // What a reader sees right now while this change is held:
                // nothing at all, an earlier signed version, or an earlier
                // version that was never signed.
                'held_public_version' => $held
                    ? (empty($state['was_public']) ? 'none' : ($signed ? 'signed' : 'unsigned'))
                    : 'not_applicable',
            ],
            'held' => $held,
            'requested_status' => (string) ($state['requested_status'] ?? ''),
            'publication_generation' => $generation,
            'publication_outcome' => $outcome,
            'was_public' => $was_public,
            'prior_status' => (string) ($state['prior_status'] ?? ''),
            'observed_status' => $observed_status,
            'publication' => [
                'state' => $publication_state,
                'is_public' => $is_public,
                'status' => $observed_status,
                'was_public' => $was_public,
            ],
            'signing_generation' => [
                'committed_instance_id' => (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true),
                'pending' => (string) get_post_meta($post_id, '_encypher_provenance_generation_pending', true),
                'held_instance_id' => (string) ($state['held_instance_id'] ?? ''),
            ],
            'candidate' => $candidate,
            'current_live' => $current_live,
            'failure' => [
                'code' => (string) ($state['error_code'] ?? ''),
                'message' => (string) ($state['error_message'] ?? ''),
                'at' => (string) ($state['failed_at'] ?? ''),
            ],
            'reader_check' => [
                'state' => $reader_check_state,
                'checked_at' => $check_unanswered
                    ? (string) ($state['live_deferral_exhausted_at'] ?? '')
                    : (string) ($state['live_checked_at'] ?? ''),
                'last_successful_at' => $last_successful_check_at,
                'attempt' => (int) ($state['live_attempt'] ?? 0),
                'max_attempts' => self::MAX_LIVE_ATTEMPTS,
                'error' => $check_error,
                'kind' => (string) ($state['live_check_kind'] ?? ''),
                'reason' => $check_reason,
                // A paginated article is checked page by page; a page with
                // no marks of its own by design is not counted as checked.
                // Both are 0 for an article with one page.
                'pages_checked' => 'live_verified' === $current ? (int) ($state['live_pages_checked'] ?? 0) : 0,
                'pages_total' => 'live_verified' === $current ? (int) ($state['live_pages_total'] ?? 0) : 0,
            ],
            'live' => [
                'checked_at' => (string) ($state['live_checked_at'] ?? ''),
                'attempt' => (int) ($state['live_attempt'] ?? 0),
                'max_attempts' => self::MAX_LIVE_ATTEMPTS,
                'error' => (string) ($state['live_error'] ?? ''),
                'kind' => (string) ($state['live_check_kind'] ?? ''),
                'reason' => $check_reason,
            ],
            'cancellation' => [
                'at' => (string) ($state['cancelled_at'] ?? ''),
                'actor_id' => (int) ($state['cancelled_by'] ?? 0),
                'reason' => (string) ($state['cancel_reason'] ?? ''),
                'restored_status' => (string) ($state['restored_status'] ?? ''),
            ],
            'bypass' => [
                'at' => (string) ($state['bypassed_at'] ?? ''),
                'actor_id' => (int) ($state['bypassed_by'] ?? 0),
                'actor_name' => self::actor_display_name((int) ($state['bypassed_by'] ?? 0)),
                'reason' => (string) ($state['bypass_reason'] ?? ''),
            ],
            'receipt' => [
                'availability' => $availability,
                'token' => $receipt_token,
                'url' => $receipt_url,
                'json_url' => $receipt_json_url,
                'integrity' => is_array($receipt) ? (string) $receipt['integrity'] : '',
                'signed_at' => is_array($receipt) ? (string) $receipt['signed_at'] : '',
                'live_verified_at' => is_array($receipt) ? (string) $receipt['live_verified_at'] : '',
                'version' => is_array($receipt) ? (int) $receipt['version'] : 0,
            ],
            'registry' => $registry,
            'chain' => $chain,
            'actions' => [
                'can_cancel' => in_array($current, self::CANCELLABLE_STATES, true)
                    && '' !== $generation
                    && '' === $outcome,
                // A publish-first article that failed to sign has no hold, but
                // its author still needs the action that starts signing again.
                // A refusal the one resolver calls terminal offers no retry:
                // both editors read this flag, and pressing it would spend
                // another signature reaching the same verdict. Nor does a
                // retained update that no retry could make publishable.
                'can_retry' => ('signing_failed' === $current
                    || (! $held && ! empty(get_post_meta($post_id, '_encypher_last_sign_error', true))))
                    && self::recorded_failure_is_retryable($post_id)
                    && self::retry_can_authorize($state),
                // The release's own policy: any undecided held generation,
                // signing, paused, waiting for a connection or failed, for
                // someone the release authorizes. Pausing grants nothing.
                'can_publish_without_protection' => is_object($post)
                    && self::held_release_eligible($state, $outcome)
                    && self::may_publish_without_protection((string) $post->post_type, $post_id),
                'can_recheck' => is_object($post)
                    && 'publish' === (string) ($post->post_status ?? '')
                    && '' === (string) ($post->post_password ?? '')
                    && $signed,
                'can_retry_registry' => (bool) ($registry['retryable'] ?? false),
            ],
            'evidence_available' => class_exists(PublicationEventLog::class) && PublicationEventLog::available(),
        ];
    }

    /**
     * The display name of a WordPress user, or an empty string when the user
     * is gone or WordPress is not loaded. Colleagues are named; nobody is
     * guessed at.
     */
    private static function actor_display_name(int $user_id): string
    {
        if ($user_id <= 0 || ! function_exists('get_userdata')) {
            return '';
        }
        $user = get_userdata($user_id);
        $name = is_object($user) ? trim((string) ($user->display_name ?? '')) : '';
        return function_exists('sanitize_text_field') ? sanitize_text_field($name) : $name;
    }

    /**
     * Whether the failure this article carries can be retried at all.
     *
     * Admin owns the one reader of the recorded failure and the one resolver
     * that answers this; without it loaded, nothing is withheld.
     */
    private static function recorded_failure_is_retryable(int $post_id): bool
    {
        if (! class_exists(Admin::class) || ! method_exists(Admin::class, 'failure_resolution')) {
            return true;
        }

        return (bool) Admin::failure_resolution(Admin::recorded_failure($post_id))['retryable'];
    }

    /**
     * Whether a held publication has no live signing worker behind it.
     *
     * A hold with no durable job, or a job whose last progress is older than
     * the worker lease window with no fresh lease on the post, is stalled. An
     * author must see that as stalled work needing an action, not as signing
     * still in progress.
     */
    private static function signing_stalled(int $post_id, string $current): bool
    {
        if (
            $post_id <= 0
            || ! in_array($current, self::HELD_STATES, true)
            || ! class_exists(SigningStatus::class)
            || ! method_exists(SigningStatus::class, 'job')
            || ! method_exists(SigningStatus::class, 'flag_is_stale')
        ) {
            return false;
        }

        $now = time();
        $lease = get_post_meta($post_id, '_encypher_signing_in_progress', true);
        if (! empty($lease) && ! SigningStatus::flag_is_stale($lease, $now)) {
            return false;
        }

        $job = SigningStatus::job($post_id);
        if ([] === $job) {
            return true;
        }

        $due = max((int) ($job['next_retry_at'] ?? 0), (int) ($job['updated_at'] ?? 0));
        return $due > 0 && ($now - $due) > SigningStatus::STALE_AFTER_SECONDS;
    }

    /**
     * The author-facing publish phase for the publish panel.
     *
     * @param array<string,mixed> $state
     * @return array{phase:string,blocked_reason:string}
     */
    private static function publish_phase(string $current, array $state, bool $signed, bool $stalled = false): array
    {
        if (in_array($current, ['signing_failed', 'public_delivery_failed'], true)) {
            $message = (string) ($state['error_message'] ?? '');
            if ('' === $message) {
                $message = (string) ($state['live_error'] ?? '');
            }
            return ['phase' => 'blocked', 'blocked_reason' => $message];
        }
        if (in_array($current, self::HELD_STATES, true)) {
            return [
                'phase' => $stalled ? 'signing_stalled' : 'held_for_signing',
                'blocked_reason' => '',
            ];
        }
        if ('signed_scheduled' === $current) {
            return ['phase' => 'held_for_signing', 'blocked_reason' => ''];
        }
        if (in_array($current, ['published_pending_live_verification', 'live_verified'], true) && $signed) {
            return ['phase' => 'signed_and_live', 'blocked_reason' => ''];
        }
        if ('signed_operator_only' === $current && $signed) {
            return ['phase' => 'signed_operator_only', 'blocked_reason' => ''];
        }
        return ['phase' => 'will_sign', 'blocked_reason' => ''];
    }

    // -----------------------------------------------------------------------
    // Emergency publication control
    // -----------------------------------------------------------------------

    /**
     * Offer the classic pre-hold emergency control on this edit screen only
     * to someone the release itself would authorize for this item.
     *
     * The block editor never gets it: it posts this form through the legacy
     * meta-box request after its own REST save, which is no decision, and it
     * releases a held candidate through the sidebar's generation-bound
     * action. A held candidate gets no form either, in any editor: the
     * release for it is the same generation-bound action, never a save.
     *
     * @param mixed $post The screen's object, as core passes it to add_meta_boxes.
     */
    public function register_emergency_metabox(string $post_type, $post): void
    {
        $post_id = is_object($post) && isset($post->ID) ? (int) $post->ID : 0;
        if (! self::may_publish_without_protection($post_type, $post_id)) {
            return;
        }
        if (! self::protected_publish_enabled()) {
            return;
        }
        if (is_object($post) && function_exists('use_block_editor_for_post') && use_block_editor_for_post($post)) {
            return;
        }
        if ($post_id > 0 && self::holds_candidate(get_post_meta($post_id, self::STATE_META, true))) {
            return;
        }
        add_meta_box(
            'encypher-emergency-publish',
            __('Emergency publication', 'encypher-provenance'),
            [$this, 'render_emergency_metabox'],
            $post_type,
            'side',
            'low'
        );
    }

    public function render_emergency_metabox($post): void
    {
        wp_nonce_field('encypher_emergency_publish_' . (int) $post->ID, 'encypher_emergency_nonce');
        echo '<label><input type="checkbox" name="encypher_emergency_unsigned" value="1"> ';
        echo esc_html__('Publish without signing', 'encypher-provenance') . '</label>';
        echo '<p><label for="encypher-emergency-reason">' . esc_html__('Reason', 'encypher-provenance') . '</label>';
        echo '<input class="widefat" id="encypher-emergency-reason" name="encypher_emergency_reason" type="text"></p>';
        // Nothing new is signed while signing is paused, so the copy only
        // promises later signing when it will happen.
        echo '<p class="description">' . (
            class_exists(EnvironmentGuard::class) && EnvironmentGuard::signing_paused()
                ? esc_html__('Use this when Encypher is unavailable. The article goes live now without a signature. Signing is paused on this site, so it is not signed automatically later. Your name and reason are kept in the publication record.', 'encypher-provenance')
                : esc_html__('Use this when Encypher is unavailable. The article goes live now and is signed when Encypher is back. Your name and reason are kept in the publication record.', 'encypher-provenance')
        ) . '</p>';
    }

    // -----------------------------------------------------------------------
    // Revisions
    // -----------------------------------------------------------------------

    public function after_revision_restore(int $post_id, int $revision_id): void
    {
        update_post_meta($post_id, '_encypher_action_type', 'c2pa.edited');
        self::append_event($post_id, 'revision_restored', [
            'event_id' => 'revrestore:' . $post_id . ':' . $revision_id,
            'reason_code' => 'revision_restored',
            'payload' => ['revision_id' => $revision_id],
        ]);
        $this->rest->request_signing($post_id, true);
    }

    private function link_latest_revision(int $post_id): void
    {
        $revisions = wp_get_post_revisions($post_id, ['numberposts' => 1, 'order' => 'DESC']);
        if (empty($revisions)) {
            return;
        }
        $revision = reset($revisions);
        if (! is_object($revision) || empty($revision->ID)) {
            return;
        }
        $receipt = class_exists(PublicationEventLog::class)
            ? PublicationEventLog::current_receipt($post_id)
            : null;
        $record = [
            'instance_id' => (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true),
            'document_id' => (string) get_post_meta($post_id, '_encypher_provenance_document_id', true),
            'manifest_hash' => (string) get_post_meta($post_id, '_encypher_provenance_canonical_hash', true),
            'action' => (string) get_post_meta($post_id, '_encypher_action_type', true) ?: 'c2pa.edited',
            'actor_id' => (int) get_current_user_id(),
            'signed_at' => gmdate('c'),
            // Empty until the receipt's access policy resolves, so a revision
            // never carries a link that would 404.
            'receipt_token' => is_array($receipt) ? (string) $receipt['receipt_token'] : '',
            'receipt_url' => self::receipt_url($post_id),
        ];
        update_post_meta((int) $revision->ID, '_encypher_revision_provenance', $record);
    }

    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- wp_prepare_revision_for_js supplies the parent post; provenance is read from the revision itself.
    public function prepare_revision_for_js(array $response, $revision, $post): array
    {
        $record = get_post_meta((int) $revision->ID, '_encypher_revision_provenance', true);
        if (is_array($record) && ! empty($record)) {
            $response['encypherProvenance'] = $record;
        }
        return $response;
    }

    public function register_routes(): void
    {
        add_rewrite_rule(
            '^provenance-receipt/([0-9]+)/([a-f0-9]{16})/?$',
            'index.php?encypher_receipt_post=$matches[1]&encypher_receipt_token=$matches[2]',
            'top'
        );
    }

    /**
     * @param array<int,string> $vars
     * @return array<int,string>
     */
    public function query_vars(array $vars): array
    {
        $vars[] = 'encypher_receipt_post';
        $vars[] = 'encypher_receipt_token';
        $vars[] = 'encypher_receipt_format';
        return $vars;
    }

    // -----------------------------------------------------------------------
    // Receipts
    // -----------------------------------------------------------------------

    /**
     * Who may read a receipt right now.
     *
     * A receipt describes a publication, so the public link exists only while
     * the post is publicly readable. Anything else is operator-only, and a
     * deleted post has no resolvable link at all even though its evidence is
     * retained.
     */
    public static function receipt_availability(int $post_id): string
    {
        $post = $post_id > 0 ? get_post($post_id) : null;
        if (! is_object($post)) {
            return self::RECEIPT_UNAVAILABLE;
        }
        $public = 'publish' === (string) ($post->post_status ?? '')
            && '' === (string) ($post->post_password ?? '')
            && is_post_publicly_viewable($post);

        return $public ? self::RECEIPT_PUBLIC : self::RECEIPT_OPERATOR_ONLY;
    }

    /**
     * The resolvable public receipt URL, or '' when the policy cannot resolve
     * one. Callers render the receipt action only for a non-empty URL.
     */
    public static function receipt_url(int $post_id): string
    {
        if (self::RECEIPT_PUBLIC !== self::receipt_availability($post_id)) {
            return '';
        }
        if (! class_exists(PublicationEventLog::class)) {
            return '';
        }
        $receipt = PublicationEventLog::current_receipt($post_id);
        $token = is_array($receipt) ? (string) $receipt['receipt_token'] : '';
        if (1 !== preg_match('/\A[a-f0-9]{16}\z/', $token)) {
            return '';
        }
        return self::receipt_route_url($post_id, $token);
    }

    private static function receipt_route_url(int $post_id, string $token, bool $json = false): string
    {
        if ($post_id <= 0 || 1 !== preg_match('/\A[a-f0-9]{16}\z/', $token)) {
            return '';
        }
        if ('' === (string) get_option('permalink_structure', '')) {
            $url = add_query_arg('encypher_receipt_post', (string) $post_id, home_url('/'));
            $url = add_query_arg('encypher_receipt_token', $token, $url);
            return $json ? add_query_arg('encypher_receipt_format', 'json', $url) : $url;
        }

        $url = user_trailingslashit(home_url('/provenance-receipt/' . $post_id . '/' . $token));
        return $json ? add_query_arg('format', 'json', $url) : $url;
    }

    private static function receipt_token(int $post_id, string $instance_id, string $document_id): string
    {
        return substr(hash('sha256', $post_id . '|' . $instance_id . '|' . $document_id), 0, 16);
    }

    /**
     * @param array<string,mixed> $response_data
     */
    private function record_receipt(
        int $post_id,
        array $response_data = [],
        string $expected_generation = '',
        string $expected_instance = ''
    ): void {
        $state = get_post_meta($post_id, self::STATE_META, true);
        $instance_id = (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true);
        $document_id = (string) get_post_meta($post_id, '_encypher_provenance_document_id', true);
        if ('' !== $expected_generation || '' !== $expected_instance) {
            if (
                ! is_array($state)
                || '' === $expected_generation
                || '' === $expected_instance
                || ! hash_equals($expected_generation, (string) ($state['publication_generation'] ?? ''))
                || ! hash_equals($expected_instance, (string) ($state['committed_instance_id'] ?? ''))
                || ! hash_equals($expected_instance, $instance_id)
            ) {
                return;
            }
        }
        if ('' === $instance_id && '' === $document_id) {
            return;
        }
        if (! class_exists(PublicationEventLog::class)) {
            return;
        }

        if ($state !== get_post_meta($post_id, self::STATE_META, true)) {
            return;
        }
        $stored = PublicationEventLog::record_receipt([
            'receipt_token' => self::receipt_token($post_id, $instance_id, $document_id),
            'post_id' => $post_id,
            'generation' => is_array($state) ? (string) ($state['publication_generation'] ?? '') : '',
            'instance_id' => $instance_id,
            'document_id' => $document_id,
            'canonical_input_digest' => (string) ($response_data['canonical_input_digest'] ?? ''),
            'publisher' => (string) get_bloginfo('name'),
            'canonical_url' => (string) get_permalink($post_id),
            'signed_at' => (string) get_post_meta($post_id, '_encypher_provenance_last_signed', true),
            'integrity' => 'signed_pending_live_verification',
        ]);
        if (is_wp_error($stored) && function_exists('do_action')) {
            do_action('encypher_publication_evidence_unavailable', $post_id, $stored);
        }
    }

    /**
     * @param array{checked:int,total:int}|null $coverage The pages a paginated
     *        article's check covered; the receipt names them
     *        (`live_verified_pages_<k>_of_<n>`), so it never claims a check
     *        of pages that carry no marks.
     */
    private function update_current_receipt_live_state(
        int $post_id,
        string $generation,
        string $instance_id,
        bool $valid,
        string $error,
        ?array $coverage = null
    ): void {
        if (! class_exists(PublicationEventLog::class)) {
            return;
        }
        $state = get_post_meta($post_id, self::STATE_META, true);
        if (! is_array($state) || ! self::live_worker_owns_state($post_id, $state, $generation, $instance_id)) {
            return;
        }
        $receipt = PublicationEventLog::current_receipt($post_id);
        if (
            ! is_array($receipt)
            || '' === (string) ($receipt['receipt_token'] ?? '')
            || ! hash_equals($generation, (string) ($receipt['generation'] ?? ''))
            || ! hash_equals($instance_id, (string) ($receipt['instance_id'] ?? ''))
        ) {
            return;
        }
        if (! self::live_worker_owns_state($post_id, $state, $generation, $instance_id)) {
            return;
        }
        PublicationEventLog::update_receipt_state((string) $receipt['receipt_token'], [
            'integrity' => ! $valid ? 'live_verification_failed'
                : (null === $coverage ? 'live_verified' : sprintf('live_verified_pages_%d_of_%d', $coverage['checked'], $coverage['total'])),
            'live_verified_at' => $valid ? gmdate('c') : '',
            'error_text' => $valid ? '' : $error,
        ]);
    }

    /**
     * The pages a paginated receipt's live check covered, read from its
     * integrity (`live_verified_pages_<k>_of_<n>`).
     *
     * @return array{checked:int,total:int}|null Null for any other integrity.
     */
    private static function receipt_page_coverage(string $integrity): ?array
    {
        if (1 !== preg_match('/\Alive_verified_pages_(\d{1,5})_of_(\d{1,5})\z/', $integrity, $match)) {
            return null;
        }
        $checked = (int) $match[1];
        $total = (int) $match[2];

        return $total >= 2 && $checked <= $total ? ['checked' => $checked, 'total' => $total] : null;
    }

    public function render_receipt(): void
    {
        $post_id = (int) get_query_var('encypher_receipt_post');
        $token = sanitize_key((string) get_query_var('encypher_receipt_token'));
        if ($post_id <= 0 || 1 !== preg_match('/\A[a-f0-9]{16}\z/', $token)) {
            return;
        }

        $receipt = class_exists(PublicationEventLog::class)
            ? PublicationEventLog::receipt_by_token($token)
            : null;
        $availability = self::receipt_availability($post_id);
        $resolvable = is_array($receipt)
            && $post_id === (int) $receipt['post_id']
            && (
                self::RECEIPT_PUBLIC === $availability
                || (self::RECEIPT_OPERATOR_ONLY === $availability && current_user_can('edit_post', $post_id))
            );
        if (! $resolvable) {
            status_header(404);
            nocache_headers();
            exit;
        }

        $integrity = '' !== (string) $receipt['integrity'] ? (string) $receipt['integrity'] : 'unknown';
        $receipt_url = self::receipt_route_url($post_id, $token);
        $receipt_json_url = self::receipt_route_url($post_id, $token, true);
        $payload = [
            'publisher' => (string) $receipt['publisher'],
            'canonicalUrl' => (string) $receipt['canonical_url'],
            'signedAt' => (string) $receipt['signed_at'],
            'liveVerifiedAt' => (string) $receipt['live_verified_at'],
            'integrity' => $integrity,
            'generationId' => (string) $receipt['instance_id'],
            'workId' => (string) $receipt['document_id'],
            'supersededAt' => (string) $receipt['superseded_at'],
            'availability' => $availability,
            'receiptVersion' => (int) $receipt['version'],
            'assuranceState' => self::assurance_dimension($post_id)['assurance_state'],
            'receiptUrl' => $receipt_url,
        ];
        $requested_format = isset($_GET['format']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only representation selector.
            ? sanitize_key(wp_unslash((string) $_GET['format'])) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only representation selector.
            : '';
        if ('json' === (string) get_query_var('encypher_receipt_format') || 'json' === $requested_format) {
            nocache_headers();
            wp_send_json($payload);
        }

        $document = self::receipt_document($payload, $availability, $integrity, $receipt_json_url);

        status_header(200);
        nocache_headers();
        header('Content-Type: text/html; charset=' . get_bloginfo('charset'));
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- receipt_document() escapes every value it renders.
        echo $document;
        exit;
    }

    /**
     * Build the publication receipt document.
     *
     * Separated from the route so the same markup a reader is served can be
     * rendered from a fixture, for the reader gallery and for tests, without
     * a live post, a token, or HTTP headers.
     *
     * @param array<string,mixed> $payload           The receipt facts.
     * @param string              $availability      Public or operator-only.
     * @param string              $integrity         Recorded delivery-check result.
     * @param string              $receipt_json_url  Machine-readable representation.
     */
    public static function receipt_document(
        array $payload,
        string $availability,
        string $integrity,
        string $receipt_json_url
    ): string {
        $format_timestamp = static function ($value): array {
            $raw = (string) $value;
            $candidate = trim($raw);
            if ('' === $candidate) {
                return ['raw' => '', 'display' => __('Not recorded', 'encypher-provenance'), 'valid' => false];
            }
            if (
                1 !== preg_match(
                    '/\A(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(Z|[+-]\d{2}:\d{2})?\z/',
                    $candidate,
                    $parts
                )
                || ! checkdate((int) ($parts[2] ?? 0), (int) ($parts[3] ?? 0), (int) ($parts[1] ?? 0))
                || (int) ($parts[4] ?? 24) > 23
                || (int) ($parts[5] ?? 60) > 59
                || (int) ($parts[6] ?? 60) > 59
            ) {
                return ['raw' => $raw, 'display' => __('Invalid recorded time', 'encypher-provenance'), 'valid' => false];
            }

            $has_timezone = '' !== (string) ($parts[7] ?? '');
            try {
                $parsed = $has_timezone
                    ? new \DateTimeImmutable($candidate)
                    : \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', str_replace('T', ' ', $candidate));
            } catch (\Throwable $exception) {
                $parsed = false;
            }
            if (! $parsed) {
                return ['raw' => $raw, 'display' => __('Invalid recorded time', 'encypher-provenance'), 'valid' => false];
            }
            $display_format = $has_timezone ? 'F j, Y, g:i:s a P' : 'F j, Y, g:i:s a';

            return [
                'raw' => $raw,
                'display' => function_exists('wp_date')
                    ? wp_date($display_format, $parsed->getTimestamp(), $parsed->getTimezone())
                    : $parsed->format($display_format),
                'valid' => true,
            ];
        };
        $render_timestamp = static function (array $timestamp): string {
            if (true === $timestamp['valid']) {
                return '<time datetime="' . esc_attr((string) $timestamp['raw']) . '">'
                    . esc_html((string) $timestamp['display'])
                    . '</time>';
            }
            if ('' === (string) $timestamp['raw']) {
                return esc_html((string) $timestamp['display']);
            }
            return esc_html((string) $timestamp['display'] . ': ' . (string) $timestamp['raw']);
        };

        $is_superseded = '' !== (string) $payload['supersededAt'];
        $version_status = $is_superseded
            ? __('Earlier signed version', 'encypher-provenance')
            : __('Latest signed version', 'encypher-provenance');
        $version_explanation = $is_superseded
            ? __('A later signed article version replaced this recorded version.', 'encypher-provenance')
            : __('This is the latest signed article version recorded in publication receipts.', 'encypher-provenance');
        $page_coverage = self::receipt_page_coverage($integrity);
        if ('live_verified' === $integrity) {
            $observation = __('A public delivery check passed for this signed version when this result was recorded.', 'encypher-provenance');
        } elseif (null !== $page_coverage && $page_coverage['checked'] === $page_coverage['total']) {
            $observation = sprintf(
                /* translators: %d: the number of pages of the article, two or more. */
                __('A public delivery check passed on each of the %d pages of this signed version when this result was recorded.', 'encypher-provenance'),
                $page_coverage['total']
            );
        } elseif (null !== $page_coverage && $page_coverage['checked'] > 0) {
            $observation = sprintf(
                /* translators: 1: pages the check passed on, 2: pages of the article. */
                __('A public delivery check passed on %1$d of %2$d pages of this signed version when this result was recorded. The other pages carry no marks of their own, by design, so their text was not checked.', 'encypher-provenance'),
                $page_coverage['checked'],
                $page_coverage['total']
            );
        } elseif (null !== $page_coverage) {
            $observation = sprintf(
                /* translators: %d: the number of pages of the article, two or more. */
                __('A public delivery check reached all %d pages of this signed version when this result was recorded. None of them carries marks of its own, so no page\'s text was checked against the signature.', 'encypher-provenance'),
                $page_coverage['total']
            );
        } elseif ('live_verification_failed' === $integrity) {
            $observation = __('A public delivery check failed for this signed version when this result was recorded.', 'encypher-provenance');
        } else {
            $observation = __('No completed public delivery check was recorded for this signed version.', 'encypher-provenance');
        }
        $signed_at = $format_timestamp($payload['signedAt']);
        $public_check_recorded_at = $format_timestamp($payload['liveVerifiedAt']);
        $superseded_at = $format_timestamp($payload['supersededAt']);


        ob_start();
        echo '<!doctype html><html ';
        language_attributes();
        echo '><head><meta charset="' . esc_attr(get_bloginfo('charset')) . '">';
        echo '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html__('Publication receipt', 'encypher-provenance') . '</title>';
        echo '<style>body{font:16px/1.5 system-ui,sans-serif;max-width:760px;margin:4rem auto;padding:0 1rem;color:#172033}h1{line-height:1.2}.receipt-intro,.receipt-note{color:#445066}.receipt-status{padding:1rem;border-left:4px solid #526f99;background:#f4f7fb}.receipt-status strong{display:block;margin-bottom:.25rem}dl{display:grid;grid-template-columns:13rem 1fr;gap:.6rem 1rem}dt{font-weight:700}dd{margin:0;overflow-wrap:anywhere}details{margin-top:1.5rem;border:1px solid #d7dee8;border-radius:.4rem}summary{padding:.8rem 1rem;font-weight:700;cursor:pointer}.technical-body{padding:0 1rem 1rem}.technical-body dl{margin-top:.5rem}@media(max-width:560px){body{margin:2rem auto}dl{grid-template-columns:1fr;gap:.2rem}dd{margin-bottom:.6rem}}@media print{a{color:inherit}}</style></head><body>';
        echo '<main data-encypher-receipt-root';
        echo ' data-encypher-assurance-state="' . esc_attr($payload['assuranceState']) . '"';
        echo ' data-encypher-receipt-integrity="' . esc_attr($integrity) . '"';
        echo ' data-encypher-generation="' . esc_attr($payload['generationId']) . '"';
        echo ' data-encypher-work-id="' . esc_attr($payload['workId']) . '"';
        echo ' data-encypher-receipt-version="' . esc_attr((string) $payload['receiptVersion']) . '"';
        echo ' data-encypher-availability="' . esc_attr($availability) . '">';
        echo '<h1>' . esc_html__('Publication receipt', 'encypher-provenance') . '</h1>';
        echo '<p class="receipt-intro">' . esc_html__('This receipt is a historical record of one signed article version. Check the current article from About this article.', 'encypher-provenance') . '</p>';
        if (self::RECEIPT_OPERATOR_ONLY === $availability) {
            echo '<p class="receipt-note" role="note">' . esc_html__('This article is not publicly readable. Only an editor who can access it can open this receipt.', 'encypher-provenance') . '</p>';
        }
        echo '<section aria-labelledby="encypher-receipt-article-details">';
        echo '<h2 id="encypher-receipt-article-details">' . esc_html__('Article details', 'encypher-provenance') . '</h2>';
        echo '<p class="receipt-status"><strong>' . esc_html($version_status) . '</strong>' . esc_html($version_explanation);
        if ($is_superseded) {
            echo '<br><span class="receipt-replacement">' . sprintf(
                /* translators: %s: safely rendered replacement-recorded time. */
                esc_html__('Replacement recorded at %s.', 'encypher-provenance'),
                wp_kses($render_timestamp($superseded_at), ['time' => ['datetime' => true]])
            ) . '</span>';
        }
        echo '</p><dl>';
        foreach ([
            __('Site', 'encypher-provenance') => $payload['publisher'],
            __('Article URL', 'encypher-provenance') => $payload['canonicalUrl'],
            __('Receipt version', 'encypher-provenance') => $payload['receiptVersion'],
        ] as $label => $value) {
            echo '<dt>' . esc_html($label) . '</dt><dd>' . esc_html((string) $value) . '</dd>';
        }
        echo '<dt>' . esc_html__('Signed version recorded at', 'encypher-provenance') . '</dt><dd>';
        echo wp_kses($render_timestamp($signed_at), ['time' => ['datetime' => true]]);
        echo '</dd></dl></section>';
        echo '<section aria-labelledby="encypher-receipt-verification-details">';
        echo '<h2 id="encypher-receipt-verification-details">' . esc_html__('Verification details', 'encypher-provenance') . '</h2>';
        echo '<p>' . esc_html($observation) . '</p><dl>';
        echo '<dt>' . esc_html__('Public check recorded at', 'encypher-provenance') . '</dt><dd>';
        echo wp_kses($render_timestamp($public_check_recorded_at), ['time' => ['datetime' => true]]);
        echo '</dd></dl>';
        echo '</section>';
        echo '<details class="technical-details"><summary>' . esc_html__('Technical details', 'encypher-provenance') . '</summary><div class="technical-body"><dl>';
        foreach ([
            __('Recorded result', 'encypher-provenance') => $integrity,
            __('Generation ID', 'encypher-provenance') => $payload['generationId'],
            __('Work ID', 'encypher-provenance') => $payload['workId'],
        ] as $label => $value) {
            echo '<dt>' . esc_html($label) . '</dt><dd>' . esc_html((string) $value) . '</dd>';
        }
        echo '</dl><p><a href="' . esc_url($receipt_json_url) . '">' . esc_html__('Machine-readable JSON', 'encypher-provenance') . '</a></p></div></details></main></body></html>';

        return (string) ob_get_clean();
    }
}

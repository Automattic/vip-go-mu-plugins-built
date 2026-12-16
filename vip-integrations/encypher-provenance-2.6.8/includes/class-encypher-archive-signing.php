<?php
/**
 * Archive signing: one resumable run that signs a publisher's back catalogue.
 *
 * A run holds the scope a publisher chose, where it has reached, and what it
 * has produced. Only one run exists per site at a time, so the counts on the
 * screen describe exactly one thing. Every signature it asks for is archive
 * volume, which means a publish never waits behind it.
 *
 * One run slot, one pass at a time. The slot is claimed by an atomic option
 * insert, and a per-run lease claimed the same way makes one pass exclusive,
 * so two passes can never offer the same window to the signing queue. Only
 * the pass that holds the run writes state, schedules the next pass, or
 * files the run in history. A control on the screen or a WP-CLI command
 * writes down the state it wants and nothing else; whichever pass holds the
 * run applies that together with its own counts in a single write, so a
 * pause never loses work already queued and a worker can never resurrect a
 * run somebody ended.
 *
 * Every scheduled pass names the run it belongs to, so a control can neither
 * remove another run's pass nor work a scope nobody asked for. A finished
 * run keeps the slot until its history entry is durable, and whoever takes
 * the slot next files it first.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/class-encypher-option-lock.php';

require_once __DIR__ . '/class-encypher-access.php';
if (! class_exists(SigningQueue::class, false)) {
    require_once __DIR__ . '/class-encypher-signing-queue.php';
}
if (! class_exists(AccountProjection::class, false)) {
    require_once __DIR__ . '/class-encypher-account-projection.php';
}
if (! class_exists(ContentStatus::class, false)) {
    require_once __DIR__ . '/class-encypher-content-status.php';
}
if (! class_exists(AttachmentStatus::class, false)) {
    require_once __DIR__ . '/class-encypher-attachment-status.php';
}
if (! class_exists(Capabilities::class, false)) {
    require_once __DIR__ . '/class-encypher-capabilities.php';
}
if (! class_exists(Watermark::class, false)) {
    require_once __DIR__ . '/class-encypher-watermark.php';
}
if (! class_exists(EnvironmentGuard::class, false)) {
    require_once __DIR__ . '/class-encypher-environment-guard.php';
}

final class ArchiveSigning
{
    public const START_ACTION = 'encypher_archive_start';
    public const CONTROL_ACTION = 'encypher_archive_control';
    public const RETRY_ACTION = 'encypher_archive_retry';
    public const FAILURES_CSV_ACTION = 'encypher_archive_failures_csv';

    public const CRON_HOOK = 'encypher_archive_batch';
    public const RUN_OPTION = 'encypher_archive_run';
    public const HISTORY_OPTION = 'encypher_archive_run_history';

    /**
     * The site's one archive pass, and how long it may hold the run.
     *
     * A pass is bounded by BATCH items, each of which only puts a row on the
     * signing queue, so this window covers a slow pass and then expires by
     * itself. WP-Cron removes a single event before it runs it, so every
     * scheduled pass first arms its successor for RUN_LEASE_SECONDS plus a
     * minute: a worker killed mid-pass costs one window, and the successor
     * carries the run on from the last checkpoint rather than leaving it
     * stopped for good.
     */
    public const RUN_LEASE_OPTION = 'encypher_archive_run_lease';
    public const RUN_LEASE_SECONDS = 300;

    /** Where the site's archive stands, for the estimate's cached counts. */
    public const CONTENT_GENERATION_OPTION = 'encypher_archive_content_generation';

    /** Minute of the latest signature commit, for the estimate's cached counts. */
    public const SIGNING_MINUTE_OPTION = 'encypher_archive_signing_minute';

    /** The run is working through its scope. */
    public const STATE_RUNNING = 'running';
    /** A person stopped it. Its place is kept. */
    public const STATE_PAUSED = 'paused';
    /** The archive allowance for this month is spent. */
    public const STATE_WAITING_ALLOWANCE = 'waiting_allowance';
    public const STATE_COMPLETED = 'completed';
    public const STATE_CANCELED = 'canceled';

    /** States that still own the site's single run slot. */
    public const ACTIVE_STATES = [self::STATE_RUNNING, self::STATE_PAUSED, self::STATE_WAITING_ALLOWANCE];

    /** Published items inspected per pass. */
    public const BATCH = 100;

    /**
     * Items a worker pass handles between checkpoints.
     *
     * Each checkpoint commits where the pass reached and re-reads the run's
     * own record, so a pause or a cancel takes hold within a bounded number
     * of items instead of at the end of a whole pass.
     */
    public const CHECKPOINT_ITEMS = 25;

    /** Finished runs kept for the history table. */
    public const MAX_HISTORY = 20;

    /** Failures kept for the failures table and its CSV. */
    public const MAX_FAILURES = 200;

    /**
     * Images taken from one article per pass.
     *
     * The estimate counts with this bound and the sweep queues with it, so
     * the screen and the run describe the same work.
     */
    public const IMAGES_PER_ITEM = 20;

    /**
     * Images one pass inspects at most, across whole articles.
     *
     * Each inspection of an already signed image hashes the original file,
     * which on VIP streams the whole object from the file service: its stat
     * reports only size and modification time, and neither proves the bytes
     * are the ones signed. A pass that includes images therefore takes whole
     * articles until their selected images would exceed this budget, and
     * the next pass starts at the next article. Articles without images cost
     * nothing and continue within the BATCH window. A text-only pass is
     * bounded by BATCH alone.
     *
     * This bounds the originals one pass reads, not the run: a run over N
     * selected images takes at least N / IMAGE_INSPECTIONS_PER_PASS passes,
     * a new run inspects already signed images again, and one large remote
     * object still costs whatever reading it costs. It equals
     * IMAGES_PER_ITEM so a whole article always fits in one pass.
     */
    public const IMAGE_INSPECTIONS_PER_PASS = self::IMAGES_PER_ITEM;

    /** Articles whose images one discovery statement looks up. */
    private const IMAGE_DISCOVERY_PARENTS = 25;

    /**
     * How many times a change is recomputed against a record that moved
     * under it before the caller is told nothing was written.
     */
    private const COMMIT_ATTEMPTS = 5;

    /**
     * Ceiling for the counting queries behind the estimate.
     *
     * Counting an unbounded archive is the one query that can hurt a large
     * site, so every count stops here and the screen says "more than".
     */
    public const ESTIMATE_CAP = 100000;

    /** Where a scope's counts are cached, and for how long. */
    public const COUNTS_TRANSIENT_PREFIX = 'encypher_archive_counts_';
    public const COUNTS_TTL = 300;

    /** Signatures an hour, per pace. Used only for the finish estimate. */
    public const STANDARD_PER_HOUR = 1200;
    public const ACCELERATED_PER_HOUR = 6000;

    /** How long a run waits when the queue already owes all it can drain. */
    private const THROTTLE_RETRY_SECONDS = 60;

    /**
     * How long a run waits while an administrator has paused signing.
     * Turning signing back on wakes the run at once, so this is only the
     * floor for a pause nobody lifts.
     */
    private const SIGNING_PAUSED_RETRY_SECONDS = 900;

    /** How long a run waits when the server named no allowance reset. */
    private const ALLOWANCE_RETRY_SECONDS = 3600;

    /** Plugin error code for a spent monthly archive allowance. */
    public const ALLOWANCE_ERROR_CODE = 'encypher_archive_allowance_exhausted';

    /**
     * Plugin error code for a change that lost its race.
     *
     * The run moved on between the read and the write, so nothing was
     * changed and the state that is stored is somebody else's.
     */
    public const MOVED_ERROR_CODE = 'encypher_archive_run_moved';

    /** Plugin error code for a pass WordPress refused to schedule. */
    public const SCHEDULE_ERROR_CODE = 'encypher_archive_schedule_failed';

    /**
     * The successor a scheduled pass armed for its run, by timestamp, while
     * that pass works. The pass's own scheduling decision replaces it even
     * when that decision is later, because the successor exists only for a
     * pass that never gets to decide.
     *
     * @var array<string,int>
     */
    private static array $armed_fallback = [];

    private Rest $rest;

    public function __construct(Rest $rest)
    {
        $this->rest = $rest;
    }

    public function register_hooks(): void
    {
        add_action('admin_post_' . self::START_ACTION, [$this, 'handle_start']);
        add_action('admin_post_' . self::CONTROL_ACTION, [$this, 'handle_control']);
        add_action('admin_post_' . self::RETRY_ACTION, [$this, 'handle_retry']);
        add_action('admin_post_' . self::FAILURES_CSV_ACTION, [$this, 'handle_failures_csv']);
        add_action(self::CRON_HOOK, [$this, 'run_scheduled_batch'], 10, 1);
        // What the estimate counts changes when a signature commits, when a
        // status asks for another one, and when an article joins or leaves
        // the archive. Each of those moves the generation its counts are
        // cached against.
        add_action('added_post_meta', [$this, 'note_meta_change'], 10, 3);
        add_action('updated_post_meta', [$this, 'note_meta_change'], 10, 3);
        add_action('deleted_post_meta', [$this, 'note_meta_change'], 10, 3);
        add_action('transition_post_status', [$this, 'note_content_change'], 10, 0);
        add_action('deleted_post', [$this, 'note_content_change'], 10, 0);
        add_filter('posts_where', [self::class, 'filter_before_id'], 10, 2);
    }

    /** Whether this account may sign its archive at all. */
    public static function available(): bool
    {
        return Capabilities::allows(Capabilities::BULK_OPERATIONS);
    }

    /**
     * Archive capacity this account holds: standard for every member,
     * accelerated while an Accelerated Archive Pass is live.
     *
     * The server decides. WordPress never asks for a pace, it reports the one
     * the account was granted. A pass whose signatures are spent, or whose
     * days are over, reads as standard even while the grant is still in the
     * projection: quoting an accelerated finish the pass can no longer buy
     * would promise a publisher hours it will not get.
     */
    public static function pace(): string
    {
        if (! Capabilities::allows(Capabilities::ACCELERATED_ARCHIVE)) {
            return 'standard';
        }
        $pass = AccountProjection::accelerated_archive_pass();
        $state = AccountProjection::archive_pass_state($pass);
        return in_array($state, ['used_up', 'expired'], true) ? 'standard' : 'accelerated';
    }

    /** Signatures an hour at the current pace, for the finish estimate. */
    public static function pace_per_hour(?string $pace = null): int
    {
        $pace = 'accelerated' === $pace || (null === $pace && 'accelerated' === self::pace())
            ? 'accelerated'
            : 'standard';
        $per_hour = 'accelerated' === $pace ? self::ACCELERATED_PER_HOUR : self::STANDARD_PER_HOUR;
        if (function_exists('apply_filters')) {
            $per_hour = (int) apply_filters('encypher_archive_pace_per_hour', $per_hour, $pace);
        }
        return max(1, $per_hour);
    }

    /** A run has to be this far along before its rate means anything. */
    public const OBSERVED_MIN_SIGNATURES = 5;
    public const OBSERVED_MIN_SECONDS = 60;

    /**
     * Signatures an hour this site has actually managed, or 0 if unknown.
     *
     * Taken from the run in progress, or from the last one filed. Both
     * record when they started and how many signatures have committed since,
     * so this is the real thing rather than a constant.
     *
     * @param array<string,mixed>|null $run
     */
    public static function observed_per_hour(?array $run = null): int
    {
        if (null === $run) {
            $run = self::current_run();
        }
        if (null === $run) {
            $history = self::history();
            $run = is_array($history[0] ?? null) ? $history[0] : null;
        }
        if (! is_array($run)) {
            return 0;
        }
        $counts = is_array($run['counts'] ?? null) ? $run['counts'] : [];
        $submitted = (int) ($counts['queued'] ?? 0)
            + (int) ($counts['already_running'] ?? 0)
            + (int) ($counts['completed'] ?? 0);
        $signed = max(0, $submitted - max(0, SigningQueue::lane_pending(SigningQueue::LANE_BACKFILL)));
        $started = (int) ($run['started_at'] ?? 0);
        $ended = (int) ($run['finished_at'] ?? 0);
        if ($ended < $started) {
            $ended = 0;
        }
        $elapsed = (0 !== $ended ? $ended : time()) - $started;
        if ($started <= 0 || $elapsed < self::OBSERVED_MIN_SECONDS || $signed < self::OBSERVED_MIN_SIGNATURES) {
            return 0;
        }
        return max(1, (int) round(($signed / $elapsed) * HOUR_IN_SECONDS));
    }

    /**
     * Signatures an hour to quote a publisher.
     *
     * The pace constants are what the server admits, not a rate a WordPress
     * site reaches: a production run of 300 articles measured 612 an hour
     * where the standard constant promised 1,200, because every signature
     * also costs WordPress its own work on this side. So the quote is the
     * rate this site has actually achieved whenever a run has measured one,
     * and the admission ceiling only until then. It is never higher than the
     * ceiling, because nothing local can beat what the server admits.
     */
    public static function quoted_per_hour(?string $pace = null): int
    {
        $ceiling = self::pace_per_hour($pace);
        $observed = self::observed_per_hour();

        return $observed > 0 ? max(1, min($ceiling, $observed)) : $ceiling;
    }

    /**
     * How many archive rows one worker pass may take before it rechecks the
     * live lane.
     *
     * Accelerated capacity buys a bigger local bite. Live work is still taken
     * first on every pass, so a publish never waits behind the archive.
     */
    public static function local_batch_size(?string $pace = null): int
    {
        $pace = null === $pace ? self::pace() : $pace;
        $size = 'accelerated' === $pace ? 5 : 1;
        if (function_exists('apply_filters')) {
            $size = (int) apply_filters('encypher_archive_local_batch', $size, $pace);
        }
        return max(1, min(25, $size));
    }

    // ---------------------------------------------------------------- scope

    /**
     * Reduce a submitted scope to the fields a run may hold.
     *
     * @param array<string,mixed> $raw
     * @return array{mode:string,from:string,to:string,post_types:list<string>,categories:list<int>,include_images:bool}
     */
    public static function normalize_scope(array $raw): array
    {
        $mode = 'range' === (string) ($raw['mode'] ?? 'all') ? 'range' : 'all';
        $from = self::normalize_date($raw['from'] ?? '');
        $to = self::normalize_date($raw['to'] ?? '');
        if ('range' !== $mode) {
            $from = '';
            $to = '';
        }
        if ('' !== $from && '' !== $to && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        $post_types = [];
        foreach (is_array($raw['post_types'] ?? null) ? $raw['post_types'] : [] as $post_type) {
            $post_type = function_exists('sanitize_key') ? sanitize_key((string) $post_type) : (string) $post_type;
            if ('' === $post_type || 'attachment' === $post_type || in_array($post_type, $post_types, true)) {
                continue;
            }
            if (function_exists('post_type_exists') && ! post_type_exists($post_type)) {
                continue;
            }
            $post_types[] = $post_type;
        }
        if ([] === $post_types) {
            $post_types = self::default_post_types();
        }

        $categories = [];
        foreach (is_array($raw['categories'] ?? null) ? $raw['categories'] : [] as $category) {
            $category = (int) $category;
            if ($category > 0 && ! in_array($category, $categories, true)) {
                $categories[] = $category;
            }
        }
        sort($categories);

        return [
            'mode' => $mode,
            'from' => $from,
            'to' => $to,
            'post_types' => $post_types,
            'categories' => $categories,
            'include_images' => ! empty($raw['include_images']),
        ];
    }

    /** Post types this site signs, from the everyday signing settings. */
    public static function default_post_types(): array
    {
        $settings = function_exists('get_option') ? get_option('encypher_provenance_settings', []) : [];
        $post_types = is_array($settings) && isset($settings['post_types']) && is_array($settings['post_types'])
            ? array_values(array_filter(array_map('sanitize_key', $settings['post_types'])))
            : [];
        return [] === $post_types ? ['post', 'page'] : $post_types;
    }

    /**
     * WP_Query arguments for one newest-first window of a scope.
     *
     * @param array<string,mixed> $scope
     * @param int                 $before_id Take only items below this ID, or 0 to start at the newest.
     * @return array<string,mixed>
     */
    public static function scope_query_args(array $scope, int $before_id, int $limit): array
    {
        $scope = self::normalize_scope($scope);
        $args = [
            'post_type' => $scope['post_types'],
            'post_status' => 'publish',
            'posts_per_page' => max(1, $limit),
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'DESC',
            'no_found_rows' => true,
            'cache_results' => false,
            'update_post_meta_cache' => true,
            'update_post_term_cache' => false,
            'ignore_sticky_posts' => true,
            'encypher_archive_before_id' => max(0, $before_id),
        ];
        if ([] !== $scope['categories']) {
            $args['category__in'] = $scope['categories'];
        }
        $date_query = [];
        if ('' !== $scope['from']) {
            $date_query['after'] = $scope['from'] . ' 00:00:00';
        }
        if ('' !== $scope['to']) {
            $date_query['before'] = $scope['to'] . ' 23:59:59';
        }
        if ([] !== $date_query) {
            $date_query['column'] = 'post_date_gmt';
            $date_query['inclusive'] = true;
            $args['date_query'] = [$date_query];
        }
        return $args;
    }

    /**
     * Newest-first ID cursor. Every scanned item lowers it, so a resumed run
     * never re-offers an item it has already passed.
     *
     * @param mixed $query
     */
    public static function filter_before_id(string $where, $query): string
    {
        $before_id = is_object($query) && method_exists($query, 'get')
            ? (int) $query->get('encypher_archive_before_id')
            : 0;
        if ($before_id <= 0) {
            return $where;
        }
        global $wpdb;
        return $where . $wpdb->prepare(" AND {$wpdb->posts}.ID < %d", $before_id);
    }

    // ------------------------------------------------------------- estimate

    /**
     * What a scope holds, counted before anything is signed.
     *
     * Three numbers decide whether a publisher starts a run: how much is in
     * the selection, how much of it still owes a signature, and whether that
     * fits the archive allowance the server says is left this month. The
     * items still owed one are counted directly, because they are what the
     * run costs in time and in allowance: an established site whose archive
     * is largely signed already must not be quoted for work the sweep will
     * skip. Items already signed and unchanged are reported separately as
     * the difference.
     *
     * Every count stops at ESTIMATE_CAP, so the screen can promise a number
     * without a full table scan on a million-post archive. `capped` says
     * every figure is a floor rather than an exact total, which is also why
     * a run is reported as fitting the allowance only when the counts are
     * exact: a floor can prove a run too large, never small enough.
     *
     * `recommended_pass` is the Accelerated Archive Pass size that covers the
     * signatures this selection needs, so a publisher buying one buys the
     * size their own archive asks for rather than guessing.
     *
     * @param array<string,mixed> $scope
     * @return array{items:int,signed_unchanged:int,eligible:int,images:int,signatures:int,allowance_known:bool,allowance_remaining:int,fits_allowance:bool,exceeds_allowance:bool,capped:bool,pace:string,per_hour:int,hours:float,recommended_pass:string}
     */
    public static function estimate(array $scope): array
    {
        $scope = self::normalize_scope($scope);
        $cap = self::estimate_cap();
        $counts = self::scope_counts($scope, $cap);
        $items = $counts['items'];
        $eligible = $counts['eligible'];
        $images = $counts['images'];
        $pace = self::pace();
        $per_hour = self::quoted_per_hour($pace);
        $measured = self::observed_per_hour() > 0;
        $signatures = $eligible + $images;
        $capped = $items >= $cap || $eligible >= $cap || $images >= $cap;
        $allowance = class_exists(AccountProjection::class) ? AccountProjection::archive_usage() : null;
        $remaining = null === $allowance ? 0 : max(0, (int) $allowance['remaining']);

        return [
            'items' => $items,
            'signed_unchanged' => max(0, $items - $eligible),
            'eligible' => $eligible,
            'images' => $images,
            'signatures' => $signatures,
            'allowance_known' => null !== $allowance,
            'allowance_remaining' => $remaining,
            'fits_allowance' => null === $allowance || (! $capped && $signatures <= $remaining),
            'exceeds_allowance' => null !== $allowance && $signatures > $remaining,
            'capped' => $capped,
            'pace' => $pace,
            'per_hour' => $per_hour,
            'per_hour_measured' => $measured,
            'hours' => round($signatures / $per_hour, 2),
            'recommended_pass' => self::recommended_pass($signatures),
        ];
    }

    /**
     * The pass size that covers a number of archive signatures.
     *
     * The smallest size that covers the work is the one recommended; a
     * selection larger than every size still points at the largest, because
     * that is the most a single pass can cover.
     */
    public static function recommended_pass(int $signatures): string
    {
        $sizes = AccountProjection::ARCHIVE_PASS_SIGNATURES;
        asort($sizes);
        $largest = '';
        foreach ($sizes as $size => $covers) {
            if ($signatures <= $covers) {
                return (string) $size;
            }
            $largest = (string) $size;
        }
        return $largest;
    }

    /**
     * What the Signing pace card says about the Accelerated Archive Pass.
     *
     * Pure, so the screen stays a template. Encypher sells the pass and owns
     * its price: this names what each size covers and how long it lasts,
     * takes the address to buy it from the server's own offer, and states no
     * price and no subscription. A pass that is spent or over says so and
     * offers the same one-time purchase again, because there is nothing to
     * renew and nothing to cancel.
     *
     * @param array<string,string> $access           control_access() for the accelerated archive capability.
     * @param bool                 $accelerated_held Whether the server currently grants the capability.
     * @param array<string,mixed>  $estimate         The current estimate, when the screen has one.
     * @return array{state:string,in_use:bool,summary:string,detail:string,action_label:string,action_url:string}
     */
    public static function pass_card(array $access, bool $accelerated_held, array $estimate = []): array
    {
        $pass = AccountProjection::accelerated_archive_pass();
        $state = AccountProjection::archive_pass_state($pass);
        $spent = in_array($state, ['used_up', 'expired'], true);
        $in_use = $accelerated_held && ! $spent;

        if ($in_use && null !== $pass) {
            $expires = self::date_label((string) $pass['expires_at']);
            return [
                'state' => 'active',
                'in_use' => true,
                'summary' => sprintf(
                    /* translators: 1: archive signatures left on the pass, 2: archive signatures the pass covers. */
                    __('%1$s of %2$s archive signatures left on your pass.', 'encypher-provenance'),
                    self::count_label((int) $pass['remaining']),
                    self::count_label((int) $pass['granted'])
                ),
                'detail' => ('' === $expires
                    ? __('Priority archive capacity while the pass lasts.', 'encypher-provenance')
                    : sprintf(
                        /* translators: %s: the date the pass ends. */
                        __('Priority archive capacity until %s.', 'encypher-provenance'),
                        $expires
                    ))
                    . ' ' . __('Archive signatures come off the pass first. When the pass is used up or its days are over, archive signing carries on at the standard pace.', 'encypher-provenance'),
                'action_label' => '',
                'action_url' => '',
            ];
        }

        if ($in_use) {
            return [
                'state' => 'granted',
                'in_use' => true,
                'summary' => __('Priority archive capacity is on for this site.', 'encypher-provenance'),
                'detail' => __('The figures for your pass have not arrived yet. Check the connection on the Status screen, then reload this page.', 'encypher-provenance'),
                'action_label' => '',
                'action_url' => '',
            ];
        }

        $summary = '';
        if ('used_up' === $state && null !== $pass) {
            $summary = sprintf(
                /* translators: %s: archive signatures the pass covered. */
                __('Your pass is used up: all %s archive signatures have been signed.', 'encypher-provenance'),
                self::count_label((int) $pass['granted'])
            );
        } elseif ('expired' === $state && null !== $pass) {
            $ended = self::date_label((string) $pass['expires_at']);
            $summary = '' === $ended
                ? __('Your pass has ended.', 'encypher-provenance')
                : sprintf(
                    /* translators: %s: the date the pass ended. */
                    __('Your pass ended on %s.', 'encypher-provenance'),
                    $ended
                );
        }
        if ('' !== $summary) {
            $summary .= ' ' . __('Archive signing carries on at the standard pace.', 'encypher-provenance');
        }

        return [
            'state' => '' === $state ? 'offer' : $state,
            'in_use' => false,
            'summary' => $summary,
            'detail' => self::pass_offer_copy($estimate),
            'action_label' => (string) ($access['action_label'] ?? ''),
            'action_url' => (string) ($access['action_url'] ?? ''),
        ];
    }

    /**
     * What a publisher is being offered: one purchase, two sizes, and the
     * size their own selection asks for when the screen has counted one.
     *
     * @param array<string,mixed> $estimate
     */
    private static function pass_offer_copy(array $estimate): string
    {
        $sizes = AccountProjection::ARCHIVE_PASS_SIGNATURES;
        $copy = sprintf(
            /* translators: 1: archive signatures the Standard pass covers, 2: archive signatures the Large pass covers, 3: days a pass lasts. */
            __('Sign your archive sooner with an Accelerated Archive Pass, bought once: Standard covers up to %1$s archive signatures, Large covers up to %2$s, and either one gives you priority archive capacity for %3$s days.', 'encypher-provenance'),
            self::count_label((int) $sizes['standard']),
            self::count_label((int) $sizes['large']),
            self::count_label(AccountProjection::ARCHIVE_PASS_DAYS)
        );
        $recommended = (string) ($estimate['recommended_pass'] ?? '');
        if ('standard' === $recommended) {
            $copy .= ' ' . __('The selection below fits the Standard pass.', 'encypher-provenance');
        } elseif ('large' === $recommended) {
            $copy .= ' ' . __('The selection below needs more than the Standard pass covers, so Large is the size to buy.', 'encypher-provenance');
        }
        return $copy;
    }

    /** A count as this site writes numbers. */
    private static function count_label(int $value): string
    {
        return function_exists('number_format_i18n')
            ? (string) number_format_i18n($value)
            : number_format($value);
    }

    /** A server timestamp as this site writes dates, or '' when unusable. */
    private static function date_label(string $value): string
    {
        $timestamp = '' === $value ? false : strtotime($value);
        if (! is_int($timestamp) || $timestamp <= 0) {
            return '';
        }
        $format = function_exists('get_option') ? (string) get_option('date_format', 'F j, Y') : 'F j, Y';
        return function_exists('date_i18n') ? (string) date_i18n($format, $timestamp) : gmdate('Y-m-d', $timestamp);
    }

    /**
     * The three counts a scope needs, cached for a few minutes.
     *
     * Counting what still owes a signature is the one query here that costs
     * real time on a large archive: it walks the selection against post meta
     * until it reaches the bound, which on a million published articles is
     * seconds rather than milliseconds. An archive does not change minute to
     * minute, and a publisher sizing a run reloads this screen and edits the
     * scope repeatedly, so the counts are cached per scope. The allowance
     * comparison is not cached: it is free, and it moves.
     *
     * The key carries the site's archive content generation, which every
     * signature, deletion and finished run moves on. A five-minute cache
     * therefore cannot tell a publisher that freshly signed articles still
     * owe a signature: the counts from before are simply a different key.
     *
     * @param array<string,mixed> $scope Already normalized.
     * @return array{items:int,eligible:int,images:int}
     */
    private static function scope_counts(array $scope, int $cap): array
    {
        $key = self::COUNTS_TRANSIENT_PREFIX
            . md5((string) wp_json_encode([$scope, $cap, self::content_generation()]));
        if (function_exists('get_transient')) {
            $cached = get_transient($key);
            if (
                is_array($cached)
                && isset($cached['items'], $cached['eligible'], $cached['images'])
            ) {
                return [
                    'items' => max(0, (int) $cached['items']),
                    'eligible' => max(0, (int) $cached['eligible']),
                    'images' => max(0, (int) $cached['images']),
                ];
            }
        }
        $items = self::count_items($scope, $cap);
        $counts = [
            'items' => $items,
            'eligible' => $items > 0 ? self::count_eligible($scope, $cap) : 0,
            'images' => $scope['include_images'] ? self::count_images($scope, $cap) : 0,
        ];
        if (function_exists('set_transient')) {
            set_transient($key, $counts, self::COUNTS_TTL);
        }
        return $counts;
    }

    /**
     * Where the site's archive stands.
     *
     * Every count the estimate caches is filed under this value. It has two
     * parts. The first moves on every run that finishes and every article
     * published, unpublished or deleted. The second is the minute of the
     * latest signature commit or status change: during a large run those
     * arrive once per article, so they move the value at most once a minute
     * instead of writing on every signature. Cached counts are therefore at
     * most a minute behind signing, and never behind a finished run.
     */
    public static function content_generation(): string
    {
        if (! function_exists('get_option')) {
            return '0:0';
        }
        return max(0, (int) get_option(self::CONTENT_GENERATION_OPTION, 0))
            . ':' . max(0, (int) get_option(self::SIGNING_MINUTE_OPTION, 0));
    }

    /**
     * A run finished or an article was published, unpublished or deleted.
     * Two writers that store the same next number are no loss: the value
     * only has to differ from the one the stale counts were filed under.
     */
    public static function bump_content_generation(): void
    {
        if (function_exists('update_option')) {
            $current = function_exists('get_option') ? max(0, (int) get_option(self::CONTENT_GENERATION_OPTION, 0)) : 0;
            update_option(self::CONTENT_GENERATION_OPTION, $current + 1, false);
        }
    }

    /**
     * A signature committed or a status changed: record the minute, writing
     * only when the stored minute is older.
     */
    public static function note_signing_minute(): void
    {
        if (! function_exists('update_option') || ! function_exists('get_option')) {
            return;
        }
        $minute = (int) floor(time() / 60);
        if ((int) get_option(self::SIGNING_MINUTE_OPTION, 0) < $minute) {
            update_option(self::SIGNING_MINUTE_OPTION, $minute, false);
        }
    }

    /**
     * A signature, or a change that asks for another one, landed on an item.
     *
     * @param int|string $meta_id
     * @param int|string $post_id
     */
    public function note_meta_change($meta_id, $post_id, string $meta_key): void
    {
        unset($meta_id, $post_id);
        if (in_array($meta_key, ['_encypher_provenance_generation', '_encypher_provenance_status'], true)) {
            self::note_signing_minute();
        }
    }

    /** Whether a status transition has already moved it in this request. */
    private static bool $transition_noted = false;

    /**
     * An article was published, unpublished, trashed or deleted.
     *
     * A signing pass comes through here for every article it writes, because
     * projecting a signature into post content emits the publish transition
     * again. The first one already tells the estimate its counts are stale,
     * so the rest are option writes that buy nothing.
     */
    public function note_content_change(): void
    {
        if (self::$transition_noted) {
            return;
        }
        self::$transition_noted = true;
        self::bump_content_generation();
    }

    public static function estimate_cap(): int
    {
        $cap = self::ESTIMATE_CAP;
        if (function_exists('apply_filters')) {
            $cap = (int) apply_filters('encypher_archive_estimate_cap', $cap);
        }
        return max(1, $cap);
    }

    /** @param array<string,mixed> $scope */
    public static function count_items(array $scope, int $cap): int
    {
        global $wpdb;
        if (! isset($wpdb) || ! is_object($wpdb) || ! method_exists($wpdb, 'get_var')) {
            return 0;
        }
        [$join, $where, $params] = self::scope_sql($scope, 'p');
        $params[] = max(1, $cap);
        $sql = "SELECT COUNT(*) FROM (SELECT p.ID FROM {$wpdb->posts} p {$join} WHERE {$where} GROUP BY p.ID LIMIT %d) c";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared, bounded count behind the archive estimate.
        return max(0, (int) $wpdb->get_var($wpdb->prepare($sql, ...$params)));
    }

    /**
     * Images the run can inspect for owed signing or a newly selected
     * transform, at most IMAGES_PER_ITEM from each selected article.
     *
     * Image work is independent of whether the parent text already has a
     * current signature. The count is therefore a bounded upper estimate of
     * child work across every selected parent; the sweep's image eligibility
     * check removes children that are already complete.
     *
     * @param array<string,mixed> $scope
     */
    public static function count_images(array $scope, int $cap): int
    {
        global $wpdb;
        if (! isset($wpdb) || ! is_object($wpdb) || ! method_exists($wpdb, 'get_var') || ! isset($wpdb->postmeta)) {
            return 0;
        }
        [$join, $where, $scope_params] = self::scope_sql($scope, 'p');
        $params = array_merge($scope_params, [max(1, $cap)]);
        $sql = 'SELECT COALESCE(SUM(LEAST(c.images, ' . (int) self::IMAGES_PER_ITEM . ')), 0) FROM ('
            . " SELECT a.post_parent AS parent, COUNT(DISTINCT a.ID) AS images FROM {$wpdb->posts} a"
            . " INNER JOIN {$wpdb->posts} p ON p.ID = a.post_parent {$join}"
            . " WHERE a.post_type = 'attachment' AND a.post_mime_type LIKE 'image/%'"
            . " AND {$where}"
            . ' GROUP BY a.post_parent LIMIT %d) c';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared, bounded count behind the archive estimate.
        return max(0, (int) $wpdb->get_var($wpdb->prepare($sql, ...$params)));
    }

    /**
     * Items in scope that still owe a signature: never signed, or signed and
     * changed since. This is what a run costs in time and in allowance, so
     * it is counted rather than inferred from the selection size.
     *
     * @param array<string,mixed> $scope
     */
    public static function count_eligible(array $scope, int $cap): int
    {
        global $wpdb;
        if (! isset($wpdb) || ! is_object($wpdb) || ! method_exists($wpdb, 'get_var') || ! isset($wpdb->postmeta)) {
            return 0;
        }
        [$join, $where, $scope_params] = self::scope_sql($scope, 'p');
        [$eligible_join, $eligible_where, $eligible_params] = self::eligible_sql('p');
        $params = array_merge($eligible_params[0], $scope_params, $eligible_params[1], [max(1, $cap)]);
        $sql = "SELECT COUNT(*) FROM (SELECT p.ID FROM {$wpdb->posts} p {$join} {$eligible_join}"
            . " WHERE {$where} AND {$eligible_where}"
            . ' GROUP BY p.ID LIMIT %d) c';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared, bounded count behind the archive estimate.
        return max(0, (int) $wpdb->get_var($wpdb->prepare($sql, ...$params)));
    }

    /**
     * The SQL form of eligible(): no committed generation, or a recorded
     * status that owes a signature.
     *
     * The statuses come from ContentStatus, which is where the signer's own
     * vocabulary lives. A list kept here instead drifted from the statuses
     * the plugin writes, and a failed re-sign then counted as signed and
     * unchanged for the whole life of the archive run.
     *
     * One definition serves both counts, so the images a run is quoted for
     * belong to exactly the articles it is quoted for.
     *
     * @return array{0:string,1:string,2:array{0:list<string>,1:list<string>}}
     */
    private static function eligible_sql(string $alias): array
    {
        global $wpdb;
        $owing = ContentStatus::statuses_owing_signature();
        $statuses = implode(',', array_fill(0, count($owing), '%s'));
        $join = "LEFT JOIN {$wpdb->postmeta} g ON g.post_id = {$alias}.ID AND g.meta_key = %s AND g.meta_value <> ''"
            . " LEFT JOIN {$wpdb->postmeta} s ON s.post_id = {$alias}.ID AND s.meta_key = %s";

        return [
            $join,
            "(g.post_id IS NULL OR s.meta_value IN ({$statuses}))",
            [
                ['_encypher_provenance_generation', '_encypher_provenance_status'],
                $owing,
            ],
        ];
    }

    /**
     * The one place the scope becomes SQL, so every count selects exactly
     * what the sweep will offer.
     *
     * @param array<string,mixed> $scope
     * @return array{0:string,1:string,2:list<mixed>}
     */
    private static function scope_sql(array $scope, string $alias): array
    {
        global $wpdb;
        $scope = self::normalize_scope($scope);
        $join = '';
        $params = [];
        $where = "{$alias}.post_status = 'publish'";

        $placeholders = implode(',', array_fill(0, count($scope['post_types']), '%s'));
        $where .= " AND {$alias}.post_type IN ({$placeholders})";
        foreach ($scope['post_types'] as $post_type) {
            $params[] = $post_type;
        }
        if ('' !== $scope['from']) {
            $where .= " AND {$alias}.post_date_gmt >= %s";
            $params[] = $scope['from'] . ' 00:00:00';
        }
        if ('' !== $scope['to']) {
            $where .= " AND {$alias}.post_date_gmt <= %s";
            $params[] = $scope['to'] . ' 23:59:59';
        }
        $taxonomy_ids = self::category_taxonomy_ids($scope['categories']);
        if ([] !== $taxonomy_ids) {
            $join .= " INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = {$alias}.ID";
            $where .= ' AND tr.term_taxonomy_id IN (' . implode(',', array_fill(0, count($taxonomy_ids), '%d')) . ')';
            foreach ($taxonomy_ids as $taxonomy_id) {
                $params[] = $taxonomy_id;
            }
        }

        return [$join, $where, $params];
    }

    /**
     * Term taxonomy IDs for the chosen categories. A category with no
     * taxonomy row selects nothing rather than everything.
     *
     * @param list<int> $categories
     * @return list<int>
     */
    private static function category_taxonomy_ids(array $categories): array
    {
        global $wpdb;
        if ([] === $categories || ! isset($wpdb) || ! is_object($wpdb) || ! method_exists($wpdb, 'get_col')) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($categories), '%d'));
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the interpolated string is a generated list of %d placeholders; every category is passed to prepare().
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'category' AND term_id IN ({$placeholders})",
            ...$categories
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $ids = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $id = (int) $row;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    // ------------------------------------------------------------ run state

    /**
     * The run that owns this site right now, or null.
     *
     * @return array<string,mixed>|null
     */
    public static function current_run(): ?array
    {
        $stored = self::stored_run();
        if (null === $stored || ! in_array((string) ($stored['state'] ?? ''), self::ACTIVE_STATES, true)) {
            return null;
        }
        return $stored;
    }

    /**
     * The run to report on: the one under way, or else the last one filed.
     *
     * Same slot the Archive screen reads, so a surface asking "where is the
     * archive run" never answers from somewhere else. current_run() answers a
     * narrower question - may this site start another - and a caller that
     * only wanted to report progress got an empty record the moment a run
     * finished, or whenever its state was not one of the three active ones.
     *
     * @return array<string,mixed>|null
     */
    public static function latest_run(): ?array
    {
        $stored = self::stored_run();
        if (null !== $stored) {
            return $stored;
        }
        $history = self::history();

        return isset($history[0]) && is_array($history[0]) ? $history[0] : null;
    }

    /**
     * The record in the site's one run slot, whatever state it is in.
     *
     * A finished record stays in the slot as the last thing that happened.
     * It is also the compare half of the swap the next start makes, which is
     * why this read keeps it rather than reporting an empty slot.
     *
     * @return array<string,mixed>|null
     */
    private static function stored_run(): ?array
    {
        $stored = function_exists('get_option') ? get_option(self::RUN_OPTION, null) : null;
        return is_array($stored) && '' !== (string) ($stored['id'] ?? '') ? $stored : null;
    }

    /**
     * Finished runs, newest first, including the ones WP-CLI drove.
     *
     * @return list<array<string,mixed>>
     */
    public static function history(): array
    {
        $stored = function_exists('get_option') ? get_option(self::HISTORY_OPTION, []) : [];
        if (! is_array($stored)) {
            return [];
        }
        return array_slice(array_values(array_filter($stored, 'is_array')), 0, self::MAX_HISTORY);
    }

    /**
     * Start a run over a scope.
     *
     * One run per site, settled by the storage layer rather than by timing:
     * two requests that both read an empty slot both try to create it, and
     * the one that loses reports the run that won instead of replacing it.
     *
     * A finished record hands the slot on only once its history entry is
     * durable. Whoever wants the slot files it first, so a run can never be
     * lost in the gap between leaving the slot and being written down.
     *
     * @param array<string,mixed> $raw_scope
     * @return array<string,mixed>|\WP_Error
     */
    public function start(array $raw_scope, int $actor_id, string $source = 'admin')
    {
        if (! self::available()) {
            return new \WP_Error(
                'encypher_archive_not_entitled',
                __('Archive signing is not switched on for this account.', 'encypher-provenance')
            );
        }
        if (EnvironmentGuard::signing_paused()) {
            // A run started now could offer nothing; the screen says why.
            return EnvironmentGuard::paused_error();
        }
        $stored = self::stored_run();
        if (null !== $stored && in_array((string) ($stored['state'] ?? ''), self::ACTIVE_STATES, true)) {
            return self::active_error();
        }
        if (null !== $stored) {
            $stored = self::file_history($stored);
            if (empty($stored['history_filed'])) {
                // The run that ended is not in the history table yet, and
                // taking its slot now would lose it. Nothing is started.
                return new \WP_Error(
                    'encypher_archive_history_pending',
                    __('The last archive run is still being filed. Reload the screen and start again in a moment.', 'encypher-provenance')
                );
            }
        }
        $scope = self::normalize_scope($raw_scope);
        $estimate = self::estimate($scope);
        $run = [
            'id' => self::new_run_id(),
            'version' => 1,
            'state' => self::STATE_RUNNING,
            'requested_state' => '',
            'source' => 'cli' === $source ? 'cli' : 'admin',
            'scope' => $scope,
            'estimate' => [
                'items' => (int) $estimate['items'],
                'signed_unchanged' => (int) $estimate['signed_unchanged'],
                'eligible' => (int) $estimate['eligible'],
                'images' => (int) $estimate['images'],
                'signatures' => (int) $estimate['signatures'],
                'capped' => (bool) $estimate['capped'],
            ],
            'cursor' => 0,
            'counts' => [
                'scanned' => 0,
                'queued' => 0,
                'already_running' => 0,
                'completed' => 0,
                'failed' => 0,
                'skipped' => 0,
                'images_queued' => 0,
            ],
            'failures' => [],
            'allowance_reset' => '',
            'actor_id' => max(0, $actor_id),
            'started_at' => time(),
            'updated_at' => time(),
            'finished_at' => 0,
        ];
        if (! self::compare_and_write(self::RUN_OPTION, $stored, $run)) {
            return self::active_error();
        }
        // A first pass WordPress refused is recorded on the run, and the
        // record returned says so.
        self::schedule_for_run((string) $run['id'], 5);
        return self::reread($run);
    }

    private static function active_error(): \WP_Error
    {
        return new \WP_Error(
            'encypher_archive_run_active',
            __('An archive run is already under way on this site. Cancel it before starting another.', 'encypher-provenance')
        );
    }

    /**
     * Stop the run without losing its place.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public static function pause()
    {
        return self::request_state(self::STATE_PAUSED);
    }

    /**
     * Carry on from the recorded cursor.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public static function resume()
    {
        return self::request_state(self::STATE_RUNNING);
    }

    /**
     * End the run. Work already on the signing queue still finishes: this
     * stops the run offering more, it does not unsign anything.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public static function cancel()
    {
        return self::request_state(self::STATE_CANCELED);
    }

    /**
     * The signing worker met a spent archive allowance.
     *
     * The run stops offering more work and says what it is waiting for. This
     * is never a failure: live publishing is untouched and the archive picks
     * up by itself when the allowance resets. A run somebody has meanwhile
     * paused, canceled, or already parked on its allowance keeps the state it
     * has.
     */
    public static function note_allowance_exhausted(string $reset_date): void
    {
        self::request_state(self::STATE_WAITING_ALLOWANCE, ['allowance_reset' => $reset_date]);
    }

    /**
     * Signing was turned back on: give a working run its next pass now.
     *
     * A run paused by a person, finished, or waiting on its allowance is
     * left exactly as it is. Only a running run that the signing pause was
     * holding back is brought forward from its long recheck.
     */
    public static function wake_after_signing_resumed(): void
    {
        $run = self::current_run();
        if (null === $run || self::STATE_RUNNING !== (string) ($run['state'] ?? '')) {
            return;
        }
        self::schedule_for_run((string) $run['id'], 5);
    }

    /**
     * Ask the run to reach a state.
     *
     * A control writes down what was asked for and nothing else: it never
     * schedules, never unschedules, and never files history. It then tries
     * to become the pass that holds the run, and applies the request itself
     * when it succeeds. When a worker holds the run instead, that worker
     * applies the request together with its own progress in a single write,
     * so a pause can neither lose the counts a pass already earned nor be
     * buried by them.
     *
     * @param array<string,mixed> $extra Fields the request carries with it.
     * @return array<string,mixed>|\WP_Error
     */
    private static function request_state(string $desired, array $extra = [])
    {
        $run = self::current_run();
        if (null === $run) {
            return new \WP_Error('encypher_archive_no_run', self::no_run_message($desired));
        }
        $run_id = (string) $run['id'];
        $recorded = self::commit($run_id, static function (array $stored) use ($desired, $extra): array {
            if (! in_array((string) ($stored['state'] ?? ''), self::request_from($desired), true)) {
                // The run is already where this control wanted it, or has
                // moved somewhere this control may not take it.
                return $stored;
            }
            $stored['requested_state'] = $desired;
            return [] === $extra ? $stored : array_merge($stored, $extra);
        });
        if (is_wp_error($recorded)) {
            return $recorded;
        }
        if ('' === (string) ($recorded['requested_state'] ?? '')) {
            if (self::STATE_RUNNING === $desired && self::STATE_RUNNING === (string) ($recorded['state'] ?? '')) {
                // Resume on a run that is already running: its pass may have
                // died, or never been scheduled. Reconciling gives it a pass
                // when nobody holds it, from the cursor it kept, and leaves
                // it to a pass that does.
                return self::reconcile($run_id);
            }
            return $recorded;
        }
        return self::reconcile($run_id);
    }

    /**
     * Apply what the run has been asked for, as the pass that holds it.
     *
     * @return array<string,mixed>|\WP_Error
     */
    private static function reconcile(string $run_id)
    {
        $token = OptionLock::acquire(self::RUN_LEASE_OPTION, self::RUN_LEASE_SECONDS);
        if (null === $token) {
            // A pass owns this run. It applies the request with its own
            // progress at its next checkpoint, within CHECKPOINT_ITEMS items.
            $stored = self::stored_run();
            return null === $stored ? self::moved_error(null) : $stored;
        }
        try {
            $applied = self::commit($run_id, self::writer([]));
            return is_wp_error($applied) ? $applied : self::after_commit($applied);
        } finally {
            OptionLock::release(self::RUN_LEASE_OPTION, $token);
        }
    }

    /**
     * The states a run may be in for a request to still mean something.
     *
     * @return list<string>
     */
    private static function request_from(string $desired): array
    {
        if (self::STATE_PAUSED === $desired) {
            return [self::STATE_RUNNING, self::STATE_WAITING_ALLOWANCE];
        }
        if (self::STATE_RUNNING === $desired) {
            return [self::STATE_PAUSED, self::STATE_WAITING_ALLOWANCE];
        }
        if (self::STATE_WAITING_ALLOWANCE === $desired) {
            return [self::STATE_RUNNING];
        }
        if (self::STATE_CANCELED === $desired) {
            return self::ACTIVE_STATES;
        }
        return [];
    }

    private static function no_run_message(string $desired): string
    {
        if (self::STATE_PAUSED === $desired) {
            return __('There is no archive run to pause.', 'encypher-provenance');
        }
        if (self::STATE_CANCELED === $desired) {
            return __('There is no archive run to cancel.', 'encypher-provenance');
        }
        return __('There is no archive run to resume.', 'encypher-provenance');
    }

    /**
     * The side effects a change owes, made by the pass that holds the run.
     *
     * A working run is given its next pass; a run that ended is filed before
     * anything else may take the site's run slot. Nothing here removes
     * another run's scheduled pass, so no control can leave a working run
     * with nothing coming. When WordPress refuses the pass, the run records
     * why, and the record returned carries it.
     *
     * @param array<string,mixed> $run
     * @return array<string,mixed>
     */
    private static function after_commit(array $run, int $delay = 5): array
    {
        $state = (string) ($run['state'] ?? '');
        if (self::STATE_RUNNING === $state) {
            self::schedule_for_run((string) $run['id'], $delay);
            return self::reread($run);
        }
        if (self::STATE_WAITING_ALLOWANCE === $state) {
            self::schedule_for_run(
                (string) $run['id'],
                self::allowance_retry_delay((string) ($run['allowance_reset'] ?? ''))
            );
            return self::reread($run);
        }
        if (self::STATE_PAUSED === $state) {
            return $run;
        }
        // A run that ended changed what the archive holds, so the next
        // estimate counts it again rather than answering from before it ran.
        self::bump_content_generation();
        return self::file_history($run);
    }

    /**
     * The run as stored now, when it is still this run; otherwise the copy
     * the caller had.
     *
     * @param array<string,mixed> $run
     * @return array<string,mixed>
     */
    private static function reread(array $run): array
    {
        $stored = self::stored_run();
        return null !== $stored && (string) ($stored['id'] ?? '') === (string) ($run['id'] ?? '') ? $stored : $run;
    }

    /**
     * Put a finished run in the history table, once.
     *
     * The record keeps the site's run slot until its entry is durable, so a
     * finisher that loses its race or dies cannot take a completed run with
     * it. Two writers cannot both append it either: the entry is keyed by
     * run id, and the table is written only while it still holds exactly the
     * rows the appender read.
     *
     * @param array<string,mixed> $run
     * @return array<string,mixed>
     */
    private static function file_history(array $run): array
    {
        $run_id = (string) ($run['id'] ?? '');
        if (
            '' === $run_id
            || ! empty($run['history_filed'])
            || in_array((string) ($run['state'] ?? ''), self::ACTIVE_STATES, true)
        ) {
            return $run;
        }
        for ($attempt = 0; $attempt < self::COMMIT_ATTEMPTS; $attempt++) {
            $stored = function_exists('get_option') ? get_option(self::HISTORY_OPTION, null) : null;
            $history = is_array($stored) ? array_values(array_filter($stored, 'is_array')) : [];
            if (! self::history_holds($history, $run_id)) {
                $entry = $run;
                unset($entry['requested_state'], $entry['history_filed']);
                array_unshift($history, $entry);
                $written = self::compare_and_write(
                    self::HISTORY_OPTION,
                    is_array($stored) ? $stored : null,
                    array_slice($history, 0, self::MAX_HISTORY)
                );
                if (! $written) {
                    continue;
                }
            }
            $marked = self::commit($run_id, static function (array $held): array {
                $held['history_filed'] = true;
                return $held;
            });
            return is_wp_error($marked) ? $run : $marked;
        }
        return $run;
    }

    /** @param list<array<string,mixed>> $history */
    private static function history_holds(array $history, string $run_id): bool
    {
        foreach ($history as $entry) {
            if ((string) ($entry['id'] ?? '') === $run_id) {
                return true;
            }
        }
        return false;
    }

    /**
     * The one place a run record changes.
     *
     * The caller names the run and what to change. The write lands only
     * while the slot still holds exactly the record the change was computed
     * from; when it does not, the change is computed again against the
     * record that is there now. Every change is therefore expressed against
     * the newest state - a pass's counts are added to it, an operator's
     * request is read out of it - rather than written over it.
     *
     * @param callable(array<string,mixed>):array<string,mixed> $apply
     * @return array<string,mixed>|\WP_Error
     */
    private static function commit(string $run_id, callable $apply)
    {
        $stored = null;
        for ($attempt = 0; $attempt < self::COMMIT_ATTEMPTS; $attempt++) {
            $stored = self::stored_run();
            if (null === $stored || (string) ($stored['id'] ?? '') !== $run_id) {
                return self::moved_error($stored);
            }
            $next = $apply($stored);
            if ($next === $stored) {
                return $stored;
            }
            $next['id'] = $run_id;
            $next['version'] = (int) ($stored['version'] ?? 0) + 1;
            $next['updated_at'] = time();
            if (self::compare_and_write(self::RUN_OPTION, $stored, $next)) {
                return $next;
            }
        }
        return self::moved_error($stored);
    }

    /** @param array<string,mixed>|null $stored */
    private static function moved_error(?array $stored): \WP_Error
    {
        return new \WP_Error(
            self::MOVED_ERROR_CODE,
            __('This archive run moved on while that change was being written, so nothing was changed. Reload the screen to see where it stands.', 'encypher-provenance'),
            ['run' => $stored]
        );
    }

    /**
     * The single change a pass writes.
     *
     * Three things land together or not at all: any state the run was asked
     * to reach while the pass worked, the work the pass actually did, and
     * the conclusion the pass reached. Counts are added rather than
     * replaced and failures are merged, so a record that moved under the
     * pass keeps everything both sides recorded. A request wins over the
     * pass's own conclusion, because an operator who pressed Pause is newer
     * information than the window this pass happened to finish.
     *
     * @param array{cursor?:int,counts?:array<string,int>,failures?:list<array<string,mixed>>,state?:string,from?:list<string>,extra?:array<string,mixed>} $pass
     * @return callable(array<string,mixed>):array<string,mixed>
     */
    private static function writer(array $pass): callable
    {
        return static function (array $stored) use ($pass): array {
            $next = $stored;
            if (isset($pass['cursor'])) {
                $next['cursor'] = (int) $pass['cursor'];
            }
            $counts = is_array($next['counts'] ?? null) ? $next['counts'] : [];
            foreach ($pass['counts'] ?? [] as $key => $delta) {
                $counts[(string) $key] = max(0, (int) ($counts[(string) $key] ?? 0) + (int) $delta);
            }
            $next['counts'] = $counts;
            foreach ($pass['failures'] ?? [] as $failure) {
                $next['failures'] = self::with_failure(
                    is_array($next['failures'] ?? null) ? $next['failures'] : [],
                    (int) ($failure['post_id'] ?? 0),
                    (string) ($failure['code'] ?? ''),
                    (string) ($failure['message'] ?? '')
                );
            }
            $requested = (string) ($next['requested_state'] ?? '');
            if ('' !== $requested) {
                $next['requested_state'] = '';
                if (in_array((string) ($stored['state'] ?? ''), self::request_from($requested), true)) {
                    $next['state'] = $requested;
                    return self::with_finished_at($next);
                }
            }
            if (
                isset($pass['state'])
                && in_array((string) ($stored['state'] ?? ''), $pass['from'] ?? [], true)
            ) {
                $next['state'] = (string) $pass['state'];
                $next = array_merge($next, $pass['extra'] ?? []);
            }
            return self::with_finished_at($next);
        };
    }

    /**
     * A record that has just ended records when, and that its history entry
     * is not written yet.
     *
     * @param array<string,mixed> $run
     * @return array<string,mixed>
     */
    private static function with_finished_at(array $run): array
    {
        if (
            in_array((string) ($run['state'] ?? ''), self::ACTIVE_STATES, true)
            || (int) ($run['finished_at'] ?? 0) > 0
        ) {
            return $run;
        }
        $run['finished_at'] = time();
        $run['history_filed'] = false;
        return $run;
    }

    /**
     * Write $next to $option only while it still holds exactly $expected.
     *
     * A null $expected means the row must not exist yet, which the unique
     * option name settles: the first insert wins and the rest fail.
     * Otherwise the stored bytes are the compare half of the swap, which is
     * the only such primitive the options API offers.
     *
     * @param array<string,mixed>|list<mixed>|null $expected
     * @param array<string,mixed>|list<mixed>      $next
     */
    private static function compare_and_write(string $option, $expected, array $next): bool
    {
        global $wpdb;
        if (null === $expected) {
            if (function_exists('add_option') && add_option($option, $next, '', false)) {
                return true;
            }
            if (function_exists('get_option') && null !== get_option($option, null)) {
                return false;
            }
            return function_exists('update_option') && (bool) update_option($option, $next, false);
        }
        if (
            isset($wpdb)
            && is_object($wpdb)
            && isset($wpdb->options)
            && method_exists($wpdb, 'update')
            && function_exists('maybe_serialize')
        ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the options API has no compare-and-swap; matching the exact stored bytes is the run fence, and flush_option_cache() invalidates the option cache below.
            $updated = $wpdb->update(
                $wpdb->options,
                ['option_value' => maybe_serialize($next)],
                [
                    'option_name' => $option,
                    'option_value' => maybe_serialize($expected),
                ],
                ['%s'],
                ['%s', '%s']
            );
            if (1 === $updated) {
                self::flush_option_cache($option);
            }
            return 1 === $updated;
        }
        if (! function_exists('get_option') || get_option($option, null) !== $expected) {
            return false;
        }
        return function_exists('update_option') && (bool) update_option($option, $next, false);
    }

    // ----------------------------------------------------------------- work

    /**
     * Cron entry point. Runs as the person who started the run.
     *
     * The event names the run it was scheduled for. An event left over from
     * a run that has since finished, or that a newer run replaced, does
     * nothing at all rather than working a scope nobody asked for; neither
     * does one for a run somebody paused.
     *
     * WP-Cron has removed this event before running it, so a working run's
     * successor is armed before the pass starts. A pass that dies cannot
     * leave the run with nothing coming.
     *
     * @param string $run_id The run this event was scheduled for.
     */
    public function run_scheduled_batch($run_id = ''): void
    {
        $run = self::current_run();
        if (null === $run) {
            return;
        }
        $run_id = (string) $run_id;
        if ('' !== $run_id && $run_id !== (string) $run['id']) {
            return;
        }
        if (self::STATE_WAITING_ALLOWANCE === (string) $run['state']) {
            // The allowance the server named has reset, so the run carries on
            // without anybody pressing anything.
            $reset = strtotime((string) ($run['allowance_reset'] ?? ''));
            if (is_int($reset) && $reset > time()) {
                self::schedule_for_run(
                    (string) $run['id'],
                    self::allowance_retry_delay((string) $run['allowance_reset'])
                );
                return;
            }
            $resumed = self::resume();
            $run = is_array($resumed) ? $resumed : $run;
        }
        if (self::STATE_RUNNING !== (string) $run['state']) {
            return;
        }
        $working_id = (string) $run['id'];
        self::arm_fallback($working_id);
        $actor_id = max(0, (int) ($run['actor_id'] ?? 0));
        $previous_id = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        if ($actor_id > 0 && function_exists('wp_set_current_user')) {
            wp_set_current_user($actor_id);
        }
        try {
            $this->advance(self::BATCH);
        } finally {
            // A pass that returned made its own decision or left the run to
            // another holder; what it armed is an ordinary event from here.
            unset(self::$armed_fallback[$working_id]);
            if ($actor_id > 0 && function_exists('wp_set_current_user')) {
                wp_set_current_user($previous_id);
            }
        }
    }

    /**
     * Offer one newest-first window of the run's scope to the archive lane.
     *
     * The pass takes the site's one archive lease first. Two passes reading
     * the same cursor would both offer that window to the signing queue, and
     * no later compare-and-swap can take those requests back.
     *
     * @return array<string,mixed>|null The run as it now stands, or null when
     *                                  no run is working.
     */
    public function advance(int $limit): ?array
    {
        $run = self::current_run();
        if (null === $run) {
            return null;
        }
        $token = OptionLock::acquire(self::RUN_LEASE_OPTION, self::RUN_LEASE_SECONDS);
        if (null === $token) {
            // Another pass is already working this run's window.
            return self::stored_run();
        }
        try {
            return $this->advance_held($run, $limit);
        } finally {
            OptionLock::release(self::RUN_LEASE_OPTION, $token);
        }
    }

    /**
     * One pass, while this process holds the run.
     *
     * Everything the pass writes - where it reached, what it counted, and
     * any state the run was asked to reach while it worked - lands in one
     * change every CHECKPOINT_ITEMS items. A pause or a cancel therefore
     * takes hold within a bounded number of items, and the work already
     * accepted by the queue is recorded with it rather than thrown away.
     *
     * A text-only pass visits its whole window of $limit articles. A pass
     * that includes images visits whole articles until their images would
     * exceed IMAGE_INSPECTIONS_PER_PASS, and records its cursor above the
     * first article it did not visit, so the next pass starts there.
     *
     * @param array<string,mixed> $run
     * @return array<string,mixed>|null
     */
    private function advance_held(array $run, int $limit): ?array
    {
        $run_id = (string) $run['id'];
        // Anything asked for since the last pass takes effect before work.
        $run = self::commit($run_id, self::writer([]));
        if (is_wp_error($run)) {
            return self::stored_run();
        }
        if (self::STATE_RUNNING !== (string) $run['state']) {
            return self::after_commit($run);
        }
        if (EnvironmentGuard::signing_paused()) {
            // An administrator paused signing. The run keeps its place and
            // offers nothing to the queue; turning signing on wakes it.
            return self::after_commit($run, self::SIGNING_PAUSED_RETRY_SECONDS);
        }
        if (SigningQueue::lane_pending(SigningQueue::LANE_BACKFILL) >= SigningQueue::backfill_backlog_cap()) {
            // The queue already owes everything it can usefully drain. Adding
            // more grows the table without signing anything sooner, so the
            // run keeps its place and asks again shortly.
            return self::after_commit($run, self::THROTTLE_RETRY_SECONDS);
        }

        $scope = self::normalize_scope(is_array($run['scope'] ?? null) ? $run['scope'] : []);
        $cursor = max(0, (int) ($run['cursor'] ?? 0));
        $limit = max(1, $limit);
        $query = new \WP_Query(self::scope_query_args($scope, $cursor, $limit));
        $post_ids = array_values(array_filter(array_map('intval', (array) $query->posts)));
        $images = [];
        $visit = count($post_ids);
        if ($scope['include_images']) {
            [$images, $visit, $discovery_failed] = self::select_images($post_ids);
            if ($discovery_failed && 0 === $visit) {
                // Nothing can be visited without knowing its images. The run
                // keeps its place and asks again shortly.
                return self::after_commit($run, self::THROTTLE_RETRY_SECONDS);
            }
        }
        $visiting = array_slice($post_ids, 0, $visit);
        update_meta_cache('post', $visiting);
        $actor_id = (int) ($run['actor_id'] ?? 0);
        $counts = [];
        $failures = [];
        $exhausted = null;
        $disconnected = false;
        $signing_paused = false;
        $since_checkpoint = 0;

        foreach ($visiting as $post_id) {
            $may_queue_images = false;
            if (! self::may_sign($post_id)) {
                $counts['skipped'] = (int) ($counts['skipped'] ?? 0) + 1;
            } elseif (! self::eligible($post_id)) {
                // A current article can still contain an image that owes a
                // newly selected transform. Inspect its children separately.
                $counts['skipped'] = (int) ($counts['skipped'] ?? 0) + 1;
                $may_queue_images = true;
            } else {
                $outcome = $this->request($post_id, $actor_id);
                if (is_wp_error($outcome) && self::ALLOWANCE_ERROR_CODE === $outcome->get_error_code()) {
                    // The allowance answered before this item reached the
                    // lane. The cursor stays above it, so the run offers it
                    // again once the allowance resets.
                    $exhausted = $outcome;
                    break;
                }
                if (is_wp_error($outcome) && Rest::NOT_CONNECTED_ERROR_CODE === $outcome->get_error_code()) {
                    // The site was disconnected during this pass. Same rule:
                    // the cursor stays above this item and nothing failed.
                    $disconnected = true;
                    break;
                }
                if (is_wp_error($outcome) && EnvironmentGuard::SIGNING_PAUSED_ERROR_CODE === $outcome->get_error_code()) {
                    // Signing was paused during this pass. The cursor stays
                    // above this item, nothing failed, and the run waits.
                    $signing_paused = true;
                    break;
                }
                if (is_wp_error($outcome)) {
                    $counts['failed'] = (int) ($counts['failed'] ?? 0) + 1;
                    $failures[] = [
                        'post_id' => $post_id,
                        'code' => $outcome->get_error_code(),
                        'message' => $outcome->get_error_message(),
                    ];
                } else {
                    $status = (string) ($outcome['status'] ?? '');
                    $key = in_array($status, ['already_running', 'completed'], true) ? $status : 'queued';
                    $counts[$key] = (int) ($counts[$key] ?? 0) + 1;
                    $may_queue_images = true;
                }
            }
            if ($may_queue_images && isset($images[$post_id])) {
                $image_outcome = $this->queue_images($images[$post_id], $actor_id);
                if (is_wp_error($image_outcome)) {
                    if (self::ALLOWANCE_ERROR_CODE === $image_outcome->get_error_code()) {
                        $exhausted = $image_outcome;
                    } elseif (Rest::NOT_CONNECTED_ERROR_CODE === $image_outcome->get_error_code()) {
                        $disconnected = true;
                    } elseif (EnvironmentGuard::SIGNING_PAUSED_ERROR_CODE === $image_outcome->get_error_code()) {
                        $signing_paused = true;
                    }
                    break;
                }
                $counts['images_queued'] = (int) ($counts['images_queued'] ?? 0) + $image_outcome;
            }
            $cursor = $post_id;
            $counts['scanned'] = (int) ($counts['scanned'] ?? 0) + 1;
            if (++$since_checkpoint < self::CHECKPOINT_ITEMS) {
                continue;
            }
            $since_checkpoint = 0;
            $checkpoint = self::commit($run_id, self::writer([
                'cursor' => $cursor,
                'counts' => $counts,
                'failures' => $failures,
            ]));
            if (is_wp_error($checkpoint)) {
                return self::stored_run();
            }
            $counts = [];
            $failures = [];
            if (self::STATE_RUNNING !== (string) $checkpoint['state']) {
                // Somebody paused or canceled this run while the pass
                // worked. Their decision stands, and what this pass already
                // put on the queue is recorded with it.
                return self::after_commit($checkpoint);
            }
        }

        if (null !== $exhausted) {
            // The monthly archive allowance is spent. Nothing failed: the run
            // waits for the reset the server named.
            $data = $exhausted->get_error_data();
            $reset = is_array($data) ? trim((string) ($data['reset_date'] ?? '')) : '';
            $waiting = self::commit($run_id, self::writer([
                'cursor' => $cursor,
                'counts' => $counts,
                'failures' => $failures,
                'state' => self::STATE_WAITING_ALLOWANCE,
                'from' => [self::STATE_RUNNING],
                'extra' => ['allowance_reset' => $reset],
            ]));
            return is_wp_error($waiting) ? self::stored_run() : self::after_commit($waiting);
        }

        $pass = ['cursor' => $cursor, 'counts' => $counts, 'failures' => $failures];
        if ($disconnected) {
            $held = self::commit($run_id, self::writer($pass));
            return is_wp_error($held) ? self::stored_run() : self::after_commit($held, self::THROTTLE_RETRY_SECONDS);
        }
        if ($signing_paused) {
            $held = self::commit($run_id, self::writer($pass));
            return is_wp_error($held) ? self::stored_run() : self::after_commit($held, self::SIGNING_PAUSED_RETRY_SECONDS);
        }
        // The window was the end of the scope only when it was short and the
        // image budget did not stop the pass before its end.
        if (count($post_ids) < $limit && count($visiting) === count($post_ids)) {
            $pass['state'] = self::STATE_COMPLETED;
            $pass['from'] = [self::STATE_RUNNING];
        }
        $advanced = self::commit($run_id, self::writer($pass));
        return is_wp_error($advanced) ? self::stored_run() : self::after_commit($advanced);
    }

    /**
     * Ask the canonical coordinator to sign one item as archive volume.
     *
     * @return array<string,mixed>|\WP_Error
     */
    private function request(int $post_id, int $actor_id)
    {
        $is_update = '' !== (string) get_post_meta($post_id, '_encypher_provenance_document_id', true);
        return $this->rest->request_signing($post_id, $is_update, $actor_id, SigningQueue::LANE_BACKFILL);
    }

    /**
     * Offer one article's selected images to the same lane. Returns how many
     * were accepted, or the transient refusal that requires this parent to
     * be retried.
     *
     * @param list<int> $attachment_ids Selected by select_images(), in order.
     * @return int|\WP_Error
     */
    private function queue_images(array $attachment_ids, int $actor_id)
    {
        $queued = 0;
        foreach ($attachment_ids as $attachment_id) {
            if (! self::image_eligible($attachment_id)) {
                continue;
            }
            $outcome = $this->rest->request_signing($attachment_id, false, $actor_id, SigningQueue::LANE_BACKFILL);
            if (
                is_wp_error($outcome)
                && in_array(
                    $outcome->get_error_code(),
                    [self::ALLOWANCE_ERROR_CODE, Rest::NOT_CONNECTED_ERROR_CODE, EnvironmentGuard::SIGNING_PAUSED_ERROR_CODE],
                    true
                )
            ) {
                return $outcome;
            }
            if (! is_wp_error($outcome)) {
                $queued++;
            }
        }
        return $queued;
    }

    /**
     * The images this pass inspects, and how many leading articles of the
     * window it may visit.
     *
     * Each article contributes at most IMAGES_PER_ITEM of its images, newest
     * first, the same bound the estimate counts with. Articles are taken
     * whole, in window order, until the next article's images would exceed
     * IMAGE_INSPECTIONS_PER_PASS; the pass stops before that article, so its
     * images are never split across passes and none is skipped. Articles
     * this run may not sign contribute nothing. The images are discovered
     * IMAGE_DISCOVERY_PARENTS articles at a time, and only the selected
     * ones have their post and meta caches primed.
     *
     * A discovery query that fails stops the pass before the articles it
     * could not see, so a database error never moves the cursor past an
     * article whose images were not inspected.
     *
     * @param list<int> $post_ids The pass's window, newest first.
     * @return array{0:array<int,list<int>>,1:int,2:bool} Selected images per
     *         article, the number of leading articles to visit, and whether
     *         discovery failed.
     */
    private static function select_images(array $post_ids): array
    {
        $selected = [];
        $taken = 0;
        $visit = 0;
        $failed = false;
        foreach (array_chunk($post_ids, self::IMAGE_DISCOVERY_PARENTS) as $parents) {
            $children = self::discover_images($parents);
            if (null === $children) {
                $failed = true;
                break;
            }
            foreach ($parents as $post_id) {
                $images = self::may_sign($post_id) ? ($children[$post_id] ?? []) : [];
                if ([] !== $images && $taken > 0 && $taken + count($images) > self::IMAGE_INSPECTIONS_PER_PASS) {
                    break 2;
                }
                if ([] !== $images) {
                    $selected[$post_id] = $images;
                    $taken += count($images);
                }
                $visit++;
            }
        }
        $ids = [] === $selected ? [] : array_merge(...array_values($selected));
        if ([] !== $ids) {
            if (function_exists('_prime_post_caches')) {
                _prime_post_caches($ids, false, true);
            } else {
                update_meta_cache('post', $ids);
            }
        }
        return [$selected, $visit, $failed];
    }

    /**
     * Each article's images, newest first and at most IMAGES_PER_ITEM of
     * them, in one statement for the group: one bounded subquery per
     * article, so a large gallery cannot crowd out the next article.
     *
     * The selection is the one get_children() made for each article -
     * inherit attachments with an image MIME type, newest first - with the
     * ID breaking ties in the date so the order is the same on every pass.
     *
     * @param list<int> $parents
     * @return array<int,list<int>>|null Images per article, or null when the
     *                                   query failed.
     */
    private static function discover_images(array $parents): ?array
    {
        global $wpdb;
        if ([] === $parents) {
            return [];
        }
        if (! isset($wpdb) || ! is_object($wpdb) || ! method_exists($wpdb, 'get_results')) {
            return null;
        }
        $parts = [];
        $params = [];
        foreach ($parents as $parent) {
            $parts[] = "(SELECT ID, post_parent, post_date FROM {$wpdb->posts}"
                . " WHERE post_parent = %d AND post_type = 'attachment' AND post_status = 'inherit'"
                . " AND post_mime_type LIKE 'image/%' ORDER BY post_date DESC, ID DESC LIMIT %d)";
            $params[] = (int) $parent;
            $params[] = self::IMAGES_PER_ITEM;
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one prepared statement of bounded per-article subqueries; WP_Query cannot bound each article's images, and the selected rows are primed into the object cache by select_images().
        $rows = $wpdb->get_results($wpdb->prepare(implode(' UNION ALL ', $parts), ...$params), ARRAY_A);
        if (! is_array($rows) || '' !== (string) ($wpdb->last_error ?? '')) {
            return null;
        }
        // UNION ALL promises no order across its parts, so each article's
        // images are put back in the order its own subquery selected.
        usort($rows, static function (array $a, array $b): int {
            return [(int) $a['post_parent'], (string) $b['post_date'], (int) $b['ID']]
                <=> [(int) $b['post_parent'], (string) $a['post_date'], (int) $a['ID']];
        });
        $images = [];
        foreach ($rows as $row) {
            $id = (int) ($row['ID'] ?? 0);
            if ($id > 0) {
                $images[(int) $row['post_parent']][] = $id;
            }
        }
        return $images;
    }

    /**
     * Whether an item still owes a signature.
     *
     * A committed generation with a healthy status is done. Anything failed,
     * changed, or never signed is owed one.
     */
    public static function eligible(int $post_id): bool
    {
        if ($post_id <= 0) {
            return false;
        }
        $generation = trim((string) get_post_meta($post_id, '_encypher_provenance_generation', true));
        if ('' === $generation) {
            return true;
        }
        return ContentStatus::owes_signature(
            (string) get_post_meta($post_id, '_encypher_provenance_status', true)
        );
    }

    /**
     * Whether one of an article's images still owes a signature or a newly
     * selected watermark transform.
     *
     * A current signature is complete only when it also carries the
     * effective image transform selected for this site. This lets an archive
     * run apply a newly enabled trustmark without needlessly re-signing
     * already complete images on later passes.
     *
     * An image that owes the selected transform is owed work whatever its
     * bytes are, so that is decided first, from metadata. Only an image
     * whose transform is complete or not wanted is asked the exact-byte
     * question, which hashes the original.
     */
    public static function image_eligible(int $attachment_id): bool
    {
        if ($attachment_id <= 0) {
            return false;
        }
        if (self::owes_selected_watermark($attachment_id)) {
            return true;
        }
        return ! AttachmentStatus::has_current_signed_commit($attachment_id);
    }

    /**
     * Whether the site selected an image watermark it is entitled to and
     * this image does not yet carry it with its continuity profile.
     */
    private static function owes_selected_watermark(int $attachment_id): bool
    {
        $settings = get_option('encypher_provenance_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $selected_and_entitled = Watermark::selected($settings)
            && Capabilities::allows(Watermark::CAPABILITIES['image']);
        if (! $selected_and_entitled) {
            return false;
        }
        $marked = 'image' === (string) get_post_meta(
            $attachment_id,
            '_encypher_watermark_applied',
            true
        );
        return ! $marked || 'wm-continuity/1' !== (string) get_post_meta(
            $attachment_id,
            '_encypher_watermark_continuity_profile',
            true
        );
    }

    /**
     * Whether the person this run acts for may edit this item.
     *
     * A run started by an editor with limited rights must not sign articles
     * that editor cannot touch. With no WordPress user in context - a system
     * cron on a site with no actor - the site's own settings authority
     * already decided, and nothing narrows it further.
     */
    public static function may_sign(int $post_id): bool
    {
        if (! function_exists('get_current_user_id') || (int) get_current_user_id() <= 0) {
            return true;
        }
        return ! function_exists('current_user_can') || current_user_can('edit_post', $post_id);
    }

    /**
     * Retry one recorded failure. It stays archive volume, so retrying a
     * thousand of them can still never delay a publish.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public function retry_failure(int $post_id, int $actor_id)
    {
        $run = self::current_run();
        if (null === $run) {
            return new \WP_Error('encypher_archive_no_run', __('There is no archive run to retry.', 'encypher-provenance'));
        }
        $failures = is_array($run['failures'] ?? null) ? $run['failures'] : [];
        $known = false;
        foreach ($failures as $failure) {
            if ((int) ($failure['post_id'] ?? 0) === $post_id) {
                $known = true;
                break;
            }
        }
        if (! $known) {
            return new \WP_Error('encypher_archive_unknown_failure', __('That item is not in this run\'s failure list.', 'encypher-provenance'));
        }
        $outcome = $this->request($post_id, $actor_id > 0 ? $actor_id : (int) ($run['actor_id'] ?? 0));
        if (is_wp_error($outcome)) {
            return $outcome;
        }
        return self::commit((string) $run['id'], static function (array $stored) use ($post_id): array {
            $failures = is_array($stored['failures'] ?? null) ? $stored['failures'] : [];
            $remaining = array_values(array_filter(
                $failures,
                static fn($failure): bool => is_array($failure) && (int) ($failure['post_id'] ?? 0) !== $post_id
            ));
            if ($remaining === $failures) {
                // A pass has already taken this item off the list.
                return $stored;
            }
            $counts = is_array($stored['counts'] ?? null) ? $stored['counts'] : [];
            $counts['failed'] = max(0, (int) ($counts['failed'] ?? 0) - 1);
            $counts['queued'] = (int) ($counts['queued'] ?? 0) + 1;
            $stored['counts'] = $counts;
            $stored['failures'] = $remaining;
            return $stored;
        });
    }

    /**
     * @param list<array<string,mixed>> $failures
     * @return list<array<string,mixed>>
     */
    private static function with_failure(array $failures, int $post_id, string $code, string $message): array
    {
        $failures = array_values(array_filter(
            $failures,
            static fn($failure): bool => is_array($failure) && (int) ($failure['post_id'] ?? 0) !== $post_id
        ));
        array_unshift($failures, [
            'post_id' => $post_id,
            'title' => function_exists('get_the_title') ? (string) get_the_title($post_id) : '',
            'code' => function_exists('sanitize_key') ? sanitize_key($code) : $code,
            'message' => function_exists('sanitize_text_field') ? sanitize_text_field($message) : $message,
            'at' => gmdate('c'),
        ]);
        return array_slice($failures, 0, self::MAX_FAILURES);
    }

    // ------------------------------------------------------------- progress

    /**
     * What the screen shows while a run works.
     *
     * Signed is derived rather than counted twice: the run knows what it put
     * on the archive lane, and the lane knows what it still owes.
     *
     * `pending_state` is a control the run has accepted but not reached yet,
     * because a pass was working when it arrived. It takes hold within
     * CHECKPOINT_ITEMS items, and the screen says so rather than showing a
     * state nobody asked for.
     *
     * `schedule_error` is the code WordPress gave when it refused the run's
     * next pass, so a run with nothing coming says so instead of looking
     * under way. It is empty whenever a pass is scheduled.
     *
     * @param array<string,mixed>|null $run
     * @return array<string,mixed>
     */
    public static function progress(?array $run = null): array
    {
        $run = null === $run ? self::current_run() : $run;
        if (null === $run) {
            return [
                'state' => '',
                'signed' => 0,
                'waiting' => 0,
                'failed' => 0,
                'pending_state' => '',
                'remaining' => 0,
                'total' => 0,
                'percent' => 0,
                'finish_seconds' => 0,
                'pace' => self::pace(),
                'allowance_reset' => '',
                'schedule_error' => '',
            ];
        }
        $counts = is_array($run['counts'] ?? null) ? $run['counts'] : [];
        $estimate = is_array($run['estimate'] ?? null) ? $run['estimate'] : [];
        $submitted = (int) ($counts['queued'] ?? 0)
            + (int) ($counts['already_running'] ?? 0)
            + (int) ($counts['completed'] ?? 0);
        $waiting = min($submitted, max(0, SigningQueue::lane_pending(SigningQueue::LANE_BACKFILL)));
        $failed = (int) ($counts['failed'] ?? 0);
        $signed = max(0, $submitted - $waiting);
        $total = max(0, (int) ($estimate['items'] ?? 0));
        $remaining = max(0, $total - (int) ($counts['scanned'] ?? 0));
        // The pace the next pass will actually get, not the one the run was
        // quoted at: a pass that runs out mid-run drops this site back to
        // standard capacity straight away, and the screen has to say so. The
        // rate is this run's own, once it has signed enough to have one.
        $pace = self::pace();
        $per_hour = self::quoted_per_hour($pace);
        $outstanding = $remaining + $waiting;

        return [
            'state' => (string) ($run['state'] ?? ''),
            'signed' => $signed,
            'waiting' => $waiting,
            'failed' => $failed,
            'pending_state' => (string) ($run['requested_state'] ?? ''),
            'remaining' => $remaining,
            'total' => $total,
            'percent' => $total > 0 ? min(100, (int) round(((int) ($counts['scanned'] ?? 0) / $total) * 100)) : 0,
            'finish_seconds' => (int) ceil(($outstanding / $per_hour) * HOUR_IN_SECONDS),
            'pace' => $pace,
            'allowance_reset' => (string) ($run['allowance_reset'] ?? ''),
            // Only a run that needs a next pass can be missing one.
            'schedule_error' => in_array((string) ($run['state'] ?? ''), [self::STATE_RUNNING, self::STATE_WAITING_ALLOWANCE], true)
                ? (string) ($run['schedule_error'] ?? '')
                : '',
        ];
    }

    /**
     * The failures of the current run, newest first.
     *
     * @return list<array<string,mixed>>
     */
    public static function failures(): array
    {
        $run = self::current_run();
        if (null === $run) {
            $history = self::history();
            $run = $history[0] ?? null;
        }
        $failures = is_array($run['failures'] ?? null) ? $run['failures'] : [];
        return array_values(array_filter($failures, 'is_array'));
    }

    /**
     * The failures of the current run as a CSV body.
     *
     * @param list<array<string,mixed>> $failures
     */
    public static function failures_csv(array $failures): string
    {
        $rows = ["post_id,title,code,message,failed_at"];
        foreach ($failures as $failure) {
            $rows[] = implode(',', [
                (int) ($failure['post_id'] ?? 0),
                self::csv_cell((string) ($failure['title'] ?? '')),
                self::csv_cell((string) ($failure['code'] ?? '')),
                self::csv_cell((string) ($failure['message'] ?? '')),
                self::csv_cell((string) ($failure['at'] ?? '')),
            ]);
        }
        return implode("\n", $rows) . "\n";
    }

    /**
     * One CSV cell, safe to open in a spreadsheet.
     *
     * A leading =, +, - or @ makes a spreadsheet treat text as a formula. A
     * spreadsheet also ignores whitespace and control characters in front of
     * that marker, and a byte-order mark with it, so those are removed before
     * the first meaningful character is tested: a title of "\t=HYPERLINK(...)"
     * is a formula to Excel and must be neutralized exactly like "=" at
     * position zero. The quote prefix makes the cell text; the surrounding
     * quotes and doubled quotes keep separators and quotes inside one field.
     */
    private static function csv_cell(string $value): string
    {
        // Every control character, newlines and tabs included, becomes a
        // space: one failure is one row, and a cell cannot open a new one.
        $value = (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $value);
        $trimmed = ltrim($value, ' ');
        while (0 === strncmp($trimmed, "\xEF\xBB\xBF", 3)) {
            $trimmed = ltrim(substr($trimmed, 3), ' ');
        }
        $value = $trimmed;
        if ('' !== $value && 1 === preg_match('/\A[=+\-@]/', $value)) {
            $value = "'" . $value;
        }
        return '"' . str_replace('"', '""', $value) . '"';
    }

    // --------------------------------------------------------- admin-post

    public function handle_start(): void
    {
        self::require_manager(self::START_ACTION);
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- require_manager() verified this handler's START_ACTION nonce immediately above.
        $scope = [
            'mode' => isset($_POST['scope_mode']) ? sanitize_key(wp_unslash($_POST['scope_mode'])) : 'all',
            'from' => isset($_POST['scope_from']) ? sanitize_text_field(wp_unslash($_POST['scope_from'])) : '',
            'to' => isset($_POST['scope_to']) ? sanitize_text_field(wp_unslash($_POST['scope_to'])) : '',
            'post_types' => isset($_POST['scope_post_types']) && is_array($_POST['scope_post_types'])
                ? array_map('sanitize_key', wp_unslash($_POST['scope_post_types']))
                : [],
            'categories' => isset($_POST['scope_categories']) && is_array($_POST['scope_categories'])
                ? array_map('absint', wp_unslash($_POST['scope_categories']))
                : [],
            'include_images' => ! empty($_POST['scope_include_images']),
        ];
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $outcome = $this->start($scope, (int) get_current_user_id());
        self::redirect_back(is_wp_error($outcome) ? $outcome->get_error_code() : '', 'started');
    }

    public function handle_control(): void
    {
        self::require_manager(self::CONTROL_ACTION);
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- require_manager() verified this handler's CONTROL_ACTION nonce immediately above.
        $control = isset($_POST['control']) ? sanitize_key(wp_unslash($_POST['control'])) : '';
        if ('pause' === $control) {
            $outcome = self::pause();
        } elseif ('resume' === $control) {
            $outcome = self::resume();
        } elseif ('cancel' === $control) {
            $outcome = self::cancel();
        } else {
            $outcome = new \WP_Error('encypher_archive_unknown_control', __('That archive control is not available.', 'encypher-provenance'));
        }
        self::redirect_back(is_wp_error($outcome) ? $outcome->get_error_code() : '', $control);
    }

    public function handle_retry(): void
    {
        self::require_manager(self::RETRY_ACTION);
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- require_manager() verified this handler's RETRY_ACTION nonce immediately above.
        $post_id = isset($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0;
        $outcome = $this->retry_failure($post_id, (int) get_current_user_id());
        self::redirect_back(is_wp_error($outcome) ? $outcome->get_error_code() : '', 'retried');
    }

    public function handle_failures_csv(): void
    {
        self::require_manager(self::FAILURES_CSV_ACTION);
        $failures = self::failures();
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="encypher-archive-failures.csv"');
        header('X-Content-Type-Options: nosniff');
        echo self::failures_csv($failures); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV body, quoted and escaped by failures_csv().
        exit;
    }

    private static function redirect_back(string $error, string $done): void
    {
        $args = ['page' => 'encypher-archive'];
        if ('' !== $error) {
            $args['encypher_archive_error'] = $error;
        } elseif ('' !== $done) {
            $args['encypher_archive_done'] = $done;
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    private static function require_manager(string $action): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS) || ! self::available()) {
            wp_die(esc_html__('You cannot run archive signing on this site.', 'encypher-provenance'));
        }
        check_admin_referer($action);
    }

    // -------------------------------------------------------------- storage

    private static function new_run_id(): string
    {
        try {
            return 'ar_' . bin2hex(random_bytes(8));
        } catch (\Throwable $error) {
            return 'ar_' . substr(hash('sha256', (string) time() . wp_rand()), 0, 16);
        }
    }

    /**
     * Make sure this run has a pass coming, no later than $delay from now.
     *
     * Every event names the run it belongs to. Nothing else can remove it,
     * and an event left over from a run that has since finished fires once
     * and does nothing, so a control can never leave a working run with no
     * pass scheduled. The only removal here replaces this run's own event
     * with an earlier one, which is why a resumed run does not wait out the
     * hour a spent allowance asked for. The successor a scheduled pass armed
     * for itself is the one exception: that pass's own decision replaces it,
     * earlier or later, because the successor stands in only for a pass
     * that never gets to decide.
     *
     * WordPress can refuse an event, and a refused pass leaves a working run
     * with nothing coming. The refusal is recorded on the run, where the
     * screen, the REST status and WP-CLI read it through progress(), until a
     * later schedule succeeds.
     *
     * @return bool Whether the run has a pass coming.
     */
    private static function schedule_for_run(string $run_id, int $delay): bool
    {
        if (
            '' === $run_id
            || ! function_exists('wp_next_scheduled')
            || ! function_exists('wp_schedule_single_event')
        ) {
            return false;
        }
        $args = [$run_id];
        $at = time() + max(1, $delay);
        $existing = wp_next_scheduled(self::CRON_HOOK, $args);
        $armed = self::$armed_fallback[$run_id] ?? 0;
        unset(self::$armed_fallback[$run_id]);
        if (is_int($existing) && $existing > 0) {
            if ($existing <= $at && $existing !== $armed) {
                self::record_schedule_error($run_id, '');
                return true;
            }
            if (function_exists('wp_unschedule_event')) {
                wp_unschedule_event($existing, self::CRON_HOOK, $args);
            }
        }
        $scheduled = wp_schedule_single_event($at, self::CRON_HOOK, $args, true);
        $refusal = is_wp_error($scheduled) ? (string) $scheduled->get_error_code() : '';
        $pending = wp_next_scheduled(self::CRON_HOOK, $args);
        if (false === $pending && is_int($existing) && $existing > 0) {
            // Put back the pass this one was to replace rather than leave
            // the run with none.
            wp_schedule_single_event($existing, self::CRON_HOOK, $args, true);
            $pending = wp_next_scheduled(self::CRON_HOOK, $args);
        }
        if (false === $pending) {
            self::record_schedule_error($run_id, '' === $refusal ? self::SCHEDULE_ERROR_CODE : $refusal);
            return false;
        }
        self::record_schedule_error($run_id, '');
        return true;
    }

    /**
     * Arm the run's successor before a scheduled pass works.
     *
     * WP-Cron has already removed the event that started this pass. A pass
     * that dies on a fatal, a timeout or a deploy leaves its lease to expire
     * after RUN_LEASE_SECONDS, so the successor comes a minute after that
     * and carries the run on from its last checkpoint. A pass that finishes
     * replaces it with its own decision.
     */
    private static function arm_fallback(string $run_id): void
    {
        if (! function_exists('wp_next_scheduled')) {
            return;
        }
        $before = wp_next_scheduled(self::CRON_HOOK, [$run_id]);
        self::schedule_for_run($run_id, self::RUN_LEASE_SECONDS + 60);
        $after = wp_next_scheduled(self::CRON_HOOK, [$run_id]);
        if (is_int($after) && $after !== $before) {
            self::$armed_fallback[$run_id] = $after;
        }
    }

    /**
     * Record why this run has no pass coming, or clear that record. Writes
     * only when the recorded value changes.
     */
    private static function record_schedule_error(string $run_id, string $error): void
    {
        $stored = self::stored_run();
        if (
            null === $stored
            || (string) ($stored['id'] ?? '') !== $run_id
            || (string) ($stored['schedule_error'] ?? '') === $error
        ) {
            return;
        }
        self::commit($run_id, static function (array $held) use ($error): array {
            if ('' === $error) {
                unset($held['schedule_error']);
            } else {
                $held['schedule_error'] = $error;
            }
            return $held;
        });
    }

    private static function flush_option_cache(string $option): void
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($option, 'options');
        }
    }

    /** Seconds until the named allowance reset, bounded to an hourly recheck. */
    private static function allowance_retry_delay(string $reset_date): int
    {
        $reset = '' === $reset_date ? false : strtotime($reset_date);
        if (! is_int($reset) || $reset <= time()) {
            return self::ALLOWANCE_RETRY_SECONDS;
        }
        return min(DAY_IN_SECONDS, max(60, $reset - time()));
    }

    /** @param mixed $value */
    private static function normalize_date($value): string
    {
        if (! is_string($value)) {
            return '';
        }
        $value = trim($value);
        if ('' === $value || 1 !== preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $value, $parts)) {
            return '';
        }
        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $value : '';
    }
}

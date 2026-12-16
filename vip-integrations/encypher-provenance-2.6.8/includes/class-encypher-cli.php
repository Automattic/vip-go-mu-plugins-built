<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-encypher-access.php';
require_once __DIR__ . '/class-encypher-account-projection.php';
require_once __DIR__ . '/class-encypher-reader-verdict.php';
require_once __DIR__ . '/class-encypher-signing-queue.php';
require_once __DIR__ . '/class-encypher-archive-signing.php';
require_once __DIR__ . '/class-encypher-signed-delivery.php';

/**
 * Bounded operator commands for large WordPress and multisite installations.
 */
final class Cli
{
    private const DEFAULT_BATCH_SIZE = 50;
    private const MAX_BATCH_SIZE = 100;
    private const DEFAULT_RETRY_LIMIT = 25;
    private const MAX_RETRY_LIMIT = 100;
    private const NETWORK_PAGE_SIZE = 50;

    private Rest $rest;
    private Multisite $multisite;
    private ArchiveSigning $archive;

    public function __construct(Rest $rest, Multisite $multisite)
    {
        $this->rest = $rest;
        $this->multisite = $multisite;
        $this->archive = new ArchiveSigning($rest);
    }

    /** Register commands only in a real WP-CLI process. */
    public function register_hooks(): void
    {
        if (! defined('WP_CLI') || ! WP_CLI || ! class_exists('WP_CLI')) {
            return;
        }

        \WP_CLI::add_command('encypher status', [$this, 'status']);
        \WP_CLI::add_command('encypher backfill', [$this, 'backfill']);
        \WP_CLI::add_command('encypher retry', [$this, 'retry']);
        \WP_CLI::add_command('encypher verify', [$this, 'verify']);
        \WP_CLI::add_command('encypher network status', [$this, 'network_status']);
        \WP_CLI::add_command('encypher network attach', [$this, 'network_attach']);
        \WP_CLI::add_command('encypher uninstall-data', [$this, 'uninstall_data']);
    }

    /**
     * Remove this plugin's data before you delete the plugin.
     *
     * Deactivates the plugin, then deletes its settings, stored credential,
     * scheduled work, caches and tables, and the signed-content records on
     * posts of any site whose administrator asked for that. Each site's choice
     * is printed before the site is touched. Work runs in bounded batches with
     * saved progress, so an interrupted run resumes where it stopped. With the
     * plugin already inactive, run
     * `wp eval-file wp-content/plugins/encypher-provenance/uninstall-cli.php yes [network]`.
     *
     * ## OPTIONS
     *
     * [--yes]
     * : Confirm the deletion.
     *
     * [--network]
     * : On multisite, clean every site. Without it, pass --url=<site> to clean one site.
     *
     * ## EXAMPLES
     *
     *     wp encypher uninstall-data --yes
     *     wp encypher uninstall-data --yes --network
     *
     * @param string[]            $args       Positional arguments.
     * @param array<string,mixed> $assoc_args Named arguments.
     */
    public function uninstall_data(array $args, array $assoc_args): void
    {
        unset($args);
        CleanupCli::run(self::flag($assoc_args, 'yes'), self::flag($assoc_args, 'network'), '--yes');
    }

    /**
     * Show the local connection, account projection, queue, and recent errors.
     *
     * ## EXAMPLES
     *
     *     wp encypher status
     *
     * @param string[]             $args       Positional arguments.
     * @param array<string,mixed>  $assoc_args Named arguments.
     */
    public function status(array $args, array $assoc_args): void
    {
        unset($args, $assoc_args);
        $this->require_capability(Access::MANAGE_SETTINGS);

        $settings = get_option(ConnectionSecurity::SETTINGS_KEY, []);
        $settings = is_array($settings) ? $settings : [];
        $connected = '' !== trim((string) ($settings['api_key'] ?? ''));
        \WP_CLI::line(__('Connection: ', 'encypher-provenance') . ($connected ? __('connected', 'encypher-provenance') : __('not connected', 'encypher-provenance')));
        \WP_CLI::line(__('Endpoint: ', 'encypher-provenance') . self::display_value((string) ($settings['api_base_url'] ?? '')));
        \WP_CLI::line(__('Organization: ', 'encypher-provenance') . self::display_value((string) ($settings['organization_name'] ?? '')));
        // The server does not always report a plan name. An absent line is
        // honest; "Plan: unavailable" reads like an outage.
        $plan_name = trim((string) ($settings['plan_name'] ?? ''));
        if ('' !== $plan_name) {
            \WP_CLI::line(__('Plan: ', 'encypher-provenance') . $plan_name);
        }

        $program = AccountProjection::publisher_program();
        $program_state = AccountProjection::program_state($program);
        $grant = is_array($program) ? trim((string) ($program['grant_status'] ?? '')) : '';
        $lapse = is_array($program) ? trim((string) ($program['lapse_reason'] ?? '')) : '';
        $program_summary = $program_state;
        if ('' !== $grant) {
            $program_summary .= __(' (grant: ', 'encypher-provenance') . $grant . ')';
        }
        if ('' !== $lapse) {
            $program_summary .= __(' (lapse: ', 'encypher-provenance') . $lapse . ')';
        }
        \WP_CLI::line(__('Publisher Program: ', 'encypher-provenance') . $program_summary);

        $signer = AccountProjection::signer_attribution();
        if (is_array($signer)) {
            $signer_name = trim((string) ($signer['display_name'] ?? ''));
            $signer_summary = (string) ($signer['mode'] ?? 'unknown');
            if ('' !== $signer_name) {
                $signer_summary .= ' - ' . $signer_name;
            }
            $signer_summary .= ! empty($signer['verified'])
                ? __(' (verified)', 'encypher-provenance')
                : __(' (not verified)', 'encypher-provenance');
            \WP_CLI::line(__('Signer attribution: ', 'encypher-provenance') . $signer_summary);
        } else {
            \WP_CLI::line(__('Signer attribution: unavailable', 'encypher-provenance'));
        }

        $usage = AccountProjection::usage();
        if (is_array($usage)) {
            $usage_summary = ! empty($usage['is_unlimited'])
                ? (string) ((int) ($usage['used'] ?? 0)) . __(' used, unlimited', 'encypher-provenance')
                : sprintf(
                    /* translators: 1: used count, 2: quota, 3: remaining count. */
                    __('%1$d of %2$d used, %3$d remaining', 'encypher-provenance'),
                    (int) ($usage['used'] ?? 0),
                    (int) ($usage['limit'] ?? 0),
                    (int) ($usage['remaining'] ?? 0)
                );
            $reset = trim((string) ($usage['reset_date'] ?? ''));
            if ('' !== $reset) {
                $usage_summary .= __(', resets ', 'encypher-provenance') . $reset;
            }
            \WP_CLI::line(__('Usage: ', 'encypher-provenance') . $usage_summary);
        } else {
            \WP_CLI::line(__('Usage: unavailable', 'encypher-provenance'));
        }

        $states = SigningQueue::state_counts();
        ksort($states);
        $queue_depth = SigningQueue::size();
        $queue_parts = [];
        foreach ($states as $state => $count) {
            $queue_parts[] = $state . ': ' . $count;
        }
        \WP_CLI::line(__('Queue depth: ', 'encypher-provenance') . $queue_depth . ([] === $queue_parts ? '' : ' (' . implode(', ', $queue_parts) . ')'));

        $errors = array_slice(ErrorLog::get_visible_log(), 0, 5);
        if ([] === $errors) {
            \WP_CLI::line(__('Recent errors: none', 'encypher-provenance'));
            return;
        }
        \WP_CLI::line(__('Recent errors:', 'encypher-provenance'));
        foreach ($errors as $error) {
            if (! is_array($error)) {
                continue;
            }
            \WP_CLI::line(sprintf(
                /* translators: 1: timestamp, 2: post ID, 3: error code, 4: redacted error message. */
                __('- %1$s post=%2$d code=%3$s %4$s', 'encypher-provenance'),
                self::display_value((string) ($error['timestamp'] ?? '')),
                (int) ($error['post_id'] ?? 0),
                self::display_value((string) ($error['error_code'] ?? 'unknown')),
                self::display_value((string) ($error['error_message'] ?? ''))
            ));
        }
    }

    /**
     * Sign the site's archive, one resumable run at a time.
     *
     * Signing never runs inline: every item is placed on the archive lane, so
     * a publish is never delayed by it. The run is the same one the Archive
     * signing screen drives, so a pass started here shows up there, and in
     * the run history, with its scope.
     *
     * ## OPTIONS
     *
     * [<control>]
     * : pause, resume, cancel or status. Omit it to run the next batch.
     *
     * [--batch-size=<count>]
     * : Published items to inspect in this pass. Default 50, maximum 100.
     *
     * [--post-type=<types>]
     * : Comma-separated published post types. Default: the types this site signs.
     *
     * [--since=<date>]
     * : Only items published on or after this UTC date (YYYY-MM-DD).
     *
     * [--until=<date>]
     * : Only items published on or before this UTC date (YYYY-MM-DD).
     *
     * [--category=<ids>]
     * : Comma-separated category IDs. Default: every category.
     *
     * [--include-images]
     * : Also sign the images in the selected items.
     *
     * [--dry-run]
     * : Report what the scope holds without starting or advancing a run.
     *
     * ## EXAMPLES
     *
     *     wp encypher backfill --since=2024-01-01 --category=12 --include-images
     *     wp encypher backfill pause
     *
     * @param string[]            $args       Positional arguments.
     * @param array<string,mixed> $assoc_args Named arguments.
     */
    public function backfill(array $args, array $assoc_args): void
    {
        $this->require_capability(Access::MANAGE_SETTINGS);
        if (! Capabilities::allows(Capabilities::BULK_OPERATIONS)) {
            \WP_CLI::error(__('Archive signing is not switched on for this account.', 'encypher-provenance'));
        }

        $control = isset($args[0]) ? sanitize_key((string) $args[0]) : '';
        if ('' !== $control) {
            $this->archive_control($control);
            return;
        }

        $batch_size = $this->bounded_integer($assoc_args, 'batch-size', self::DEFAULT_BATCH_SIZE, self::MAX_BATCH_SIZE);
        $scope = $this->archive_scope_from_args($assoc_args);

        if (self::flag($assoc_args, 'dry-run')) {
            $estimate = ArchiveSigning::estimate($scope);
            \WP_CLI::line(wp_json_encode([
                'items' => (int) $estimate['items'],
                'items_owed_a_signature' => (int) $estimate['eligible'],
                'already_signed_unchanged' => (int) $estimate['signed_unchanged'],
                'images' => (int) $estimate['images'],
                'signatures_required' => (int) $estimate['signatures'],
                'archive_allowance_remaining' => $estimate['allowance_known'] ? (int) $estimate['allowance_remaining'] : null,
                'exceeds_archive_allowance' => $estimate['allowance_known'] ? (bool) $estimate['exceeds_allowance'] : null,
                'counted_up_to_limit' => (bool) $estimate['capped'],
                'pace' => (string) $estimate['pace'],
                'recommended_pass' => (string) $estimate['recommended_pass'],
                'hours' => (float) $estimate['hours'],
            ]));
            \WP_CLI::success(__('Dry run complete. No run was started and nothing was queued.', 'encypher-provenance'));
            return;
        }

        $run = ArchiveSigning::current_run();
        if (null === $run) {
            $run = $this->deferred(fn() => $this->archive->start($scope, (int) get_current_user_id(), 'cli'));
            if (is_wp_error($run)) {
                \WP_CLI::error($run->get_error_message());
            }
            \WP_CLI::line(__('Archive run started: ', 'encypher-provenance') . (string) $run['id']);
        } elseif (ArchiveSigning::normalize_scope(is_array($run['scope'] ?? null) ? $run['scope'] : []) !== $scope) {
            \WP_CLI::error(__('A different archive run is already under way on this site. Cancel it first, or run this command without scope flags to carry it on.', 'encypher-provenance'));
        }

        $run = $this->deferred(fn() => $this->archive->advance($batch_size));
        $counts = is_array($run['counts'] ?? null) ? $run['counts'] : [];
        \WP_CLI::line(wp_json_encode([
            'run_id' => (string) ($run['id'] ?? ''),
            'state' => (string) ($run['state'] ?? ''),
            'scanned' => (int) ($counts['scanned'] ?? 0),
            'queued' => (int) ($counts['queued'] ?? 0),
            'already_running' => (int) ($counts['already_running'] ?? 0),
            'completed' => (int) ($counts['completed'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0),
            'skipped' => (int) ($counts['skipped'] ?? 0),
            'images_queued' => (int) ($counts['images_queued'] ?? 0),
            'backlog' => SigningQueue::lane_pending(SigningQueue::LANE_BACKFILL),
            'backlog_cap' => SigningQueue::backfill_backlog_cap(),
        ]));
        if (ArchiveSigning::STATE_WAITING_ALLOWANCE === (string) ($run['state'] ?? '')) {
            $reset = trim((string) ($run['allowance_reset'] ?? ''));
            \WP_CLI::warning(
                '' === $reset
                    ? __('Archive allowance used for this month. Archive signing resumes when it resets.', 'encypher-provenance')
                    : __('Archive allowance used for this month; resumes on ', 'encypher-provenance') . $reset . '.'
            );
            return;
        }
        if (! is_array($run) || ! in_array((string) ($run['state'] ?? ''), [ArchiveSigning::STATE_RUNNING, ArchiveSigning::STATE_COMPLETED], true)) {
            \WP_CLI::warning(__('Archive run is not running. Inspect its status before resuming.', 'encypher-provenance'));
            return;
        }
        if (ArchiveSigning::STATE_COMPLETED === (string) ($run['state'] ?? '')) {
            \WP_CLI::success(__('The archive run reached the end of its scope.', 'encypher-provenance'));
            return;
        }
        \WP_CLI::success(__('Archive batch accepted by the deferred signing queue.', 'encypher-provenance'));
    }

    /** pause, resume, cancel or status for the site's one archive run. */
    private function archive_control(string $control): void
    {
        if ('status' === $control) {
            // The run under way, or else the last one filed, from the slot the
            // Archive screen reads. Asking only for an active run printed an
            // empty record for the whole of a run whose state the screen was
            // showing perfectly well, and for every finished run.
            $run = ArchiveSigning::latest_run();
            $counts = is_array($run['counts'] ?? null) ? $run['counts'] : [];
            \WP_CLI::line(wp_json_encode(array_merge(
                [
                    'run_id' => (string) ($run['id'] ?? ''),
                    'source' => (string) ($run['source'] ?? ''),
                    'scanned' => (int) ($counts['scanned'] ?? 0),
                    'queued' => (int) ($counts['queued'] ?? 0),
                    'skipped' => (int) ($counts['skipped'] ?? 0),
                ],
                ArchiveSigning::progress($run)
            )));
            return;
        }
        if ('pause' === $control) {
            $outcome = ArchiveSigning::pause();
        } elseif ('resume' === $control) {
            $outcome = ArchiveSigning::resume();
        } elseif ('cancel' === $control) {
            $outcome = ArchiveSigning::cancel();
        } else {
            \WP_CLI::error(__('Use pause, resume, cancel or status.', 'encypher-provenance'));
            return;
        }
        if (is_wp_error($outcome)) {
            \WP_CLI::error($outcome->get_error_message());
        }
        $pending = (string) ($outcome['requested_state'] ?? '');
        if ('' !== $pending) {
            \WP_CLI::success(
                __('Archive run is now: ', 'encypher-provenance') . (string) $outcome['state']
                . __(', and becomes ', 'encypher-provenance') . $pending
                . __(' when the batch already under way finishes.', 'encypher-provenance')
            );
            return;
        }
        \WP_CLI::success(__('Archive run is now: ', 'encypher-provenance') . (string) $outcome['state']);
    }

    /**
     * Turn the command's flags into the same scope the screen writes.
     *
     * @param array<string,mixed> $assoc_args
     * @return array<string,mixed>
     */
    private function archive_scope_from_args(array $assoc_args): array
    {
        $post_types = [];
        foreach (explode(',', (string) ($assoc_args['post-type'] ?? '')) as $post_type) {
            $post_type = sanitize_key(trim($post_type));
            if ('' === $post_type) {
                continue;
            }
            if (function_exists('post_type_exists') && ! post_type_exists($post_type)) {
                \WP_CLI::error(__('The requested post type is not registered.', 'encypher-provenance'));
            }
            $post_types[] = $post_type;
        }
        $categories = [];
        foreach (explode(',', (string) ($assoc_args['category'] ?? '')) as $category) {
            $category = absint(trim($category));
            if ($category > 0) {
                $categories[] = $category;
            }
        }
        $from = $this->normalized_scope_date((string) ($assoc_args['since'] ?? ''), 'since');
        $to = $this->normalized_scope_date((string) ($assoc_args['until'] ?? ''), 'until');

        return ArchiveSigning::normalize_scope([
            'mode' => ('' === $from && '' === $to) ? 'all' : 'range',
            'from' => $from,
            'to' => $to,
            'post_types' => $post_types,
            'categories' => $categories,
            'include_images' => self::flag($assoc_args, 'include-images'),
        ]);
    }

    /**
     * Keep the CLI's deferred-queue guarantee while a whole batch runs: a
     * site that filters inline signing on cannot make archive volume run in
     * the middle of an operator's command.
     *
     * @param callable $work
     * @return mixed
     */
    private function deferred(callable $work)
    {
        $force_deferred = static fn(): bool => false;
        add_filter('encypher_sign_inline_cli', $force_deferred, PHP_INT_MAX);
        try {
            return $work();
        } finally {
            remove_filter('encypher_sign_inline_cli', $force_deferred, PHP_INT_MAX);
        }
    }

    private function normalized_scope_date(string $value, string $flag): string
    {
        $value = trim($value);
        if ('' === $value) {
            return '';
        }
        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception $error) {
            \WP_CLI::error(sprintf(
                /* translators: %s: the command flag that carried an unusable date. */
                __('--%s must be a valid date, such as 2024-01-31.', 'encypher-provenance'),
                $flag
            ));
            return '';
        }
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
    }

    /**
     * Requeue failed or stalled signing jobs. Signing never runs inline.
     *
     * ## OPTIONS
     *
     * [--post=<id>]
     * : Retry one failed or stalled post.
     *
     * [--all]
     * : Retry a bounded set of failed or stalled posts.
     *
     * [--limit=<count>]
     * : Maximum jobs for --all. Default 25, maximum 100.
     *
     * @param string[]            $args       Positional arguments.
     * @param array<string,mixed> $assoc_args Named arguments.
     */
    public function retry(array $args, array $assoc_args): void
    {
        unset($args);
        $this->require_capability(Access::MANAGE_SETTINGS);
        $post_id = isset($assoc_args['post']) ? absint($assoc_args['post']) : 0;
        $all = self::flag($assoc_args, 'all');
        if (($post_id > 0) === $all) {
            \WP_CLI::error(__('Specify exactly one of --post=<id> or --all.', 'encypher-provenance'));
        }
        if (EnvironmentGuard::signing_paused()) {
            // One answer for the whole command rather than a refusal per post.
            \WP_CLI::error(EnvironmentGuard::paused_error()->get_error_message());
        }

        $ids = [];
        if ($post_id > 0) {
            $ids = [$post_id];
        } else {
            $limit = $this->bounded_integer($assoc_args, 'limit', self::DEFAULT_RETRY_LIMIT, self::MAX_RETRY_LIMIT);
            $retry_post_types = function_exists('get_post_types')
                ? array_values(array_unique(array_merge(['attachment'], get_post_types(['show_ui' => true], 'names'))))
                : 'any';
            $query = new \WP_Query([
                'post_type' => $retry_post_types,
                'post_status' => 'any',
                'posts_per_page' => self::MAX_RETRY_LIMIT,
                'fields' => 'ids',
                'orderby' => 'ID',
                'order' => 'ASC',
                'no_found_rows' => true,
                'cache_results' => false,
                'update_post_meta_cache' => true,
                'update_post_term_cache' => false,
                'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Explicit operator command, capped at 100 IDs and restricted to the two queue-state keys.
                    'relation' => 'OR',
                    [
                        'key' => SigningStatus::JOB_META,
                        'value' => 's:5:"state";s:6:"failed"',
                        'compare' => 'LIKE',
                    ],
                    [
                        'key' => SigningStatus::JOB_META,
                        'value' => 's:5:"state";s:7:"expired"',
                        'compare' => 'LIKE',
                    ],
                    [
                        'key' => SigningStatus::JOB_META,
                        'value' => 's:5:"state";s:9:"abandoned"',
                        'compare' => 'LIKE',
                    ],
                    [
                        'key' => '_encypher_signing_in_progress',
                        'compare' => 'EXISTS',
                    ],
                ],
            ]);
            foreach (array_map('intval', (array) $query->posts) as $candidate) {
                if ($candidate > 0 && self::retryable($candidate)) {
                    $ids[] = $candidate;
                    if (count($ids) >= $limit) {
                        break;
                    }
                }
            }
        }

        if ($post_id > 0 && ! self::retryable($post_id)) {
            \WP_CLI::error(__('The selected post does not have a failed or stalled signing job.', 'encypher-provenance'));
        }
        if ([] === $ids) {
            \WP_CLI::success(__('No failed or stalled signing jobs were found.', 'encypher-provenance'));
            return;
        }

        $queued = 0;
        $failed = 0;
        // One named post is somebody waiting on that article. Retrying every
        // stalled job is volume, so it runs in the lane that yields.
        $lane = $all ? SigningQueue::LANE_BACKFILL : SigningQueue::LANE_LIVE;
        foreach ($ids as $candidate) {
            if ($this->has_user_context() && ! current_user_can('edit_post', $candidate)) {
                $failed++;
                \WP_CLI::warning(__('Post ', 'encypher-provenance') . $candidate . __(': current user cannot edit this post.', 'encypher-provenance'));
                continue;
            }
            $is_update = '' !== (string) get_post_meta($candidate, '_encypher_provenance_document_id', true);
            $outcome = $this->queue_signing($candidate, $is_update, $lane);
            if (is_wp_error($outcome)) {
                $failed++;
                \WP_CLI::warning(__('Post ', 'encypher-provenance') . $candidate . ': ' . $outcome->get_error_message());
                continue;
            }
            $queued++;
            \WP_CLI::line(__('Post ', 'encypher-provenance') . $candidate . ': ' . (string) ($outcome['status'] ?? 'queued'));
        }
        \WP_CLI::success(__('Retry complete: ', 'encypher-provenance') . $queued . __(' accepted, ', 'encypher-provenance') . $failed . __(' failed.', 'encypher-provenance'));
    }

    /**
     * Check a post's signed candidate through the credentialed verifier.
     *
     * ## OPTIONS
     *
     * <post-id>
     * : Post whose committed signed snapshot should be checked.
     *
     * @param string[]            $args       Positional arguments.
     * @param array<string,mixed> $assoc_args Named arguments.
     */
    public function verify(array $args, array $assoc_args): void
    {
        unset($assoc_args);
        $this->require_capability(Access::MANAGE_SETTINGS);
        $post_id = isset($args[0]) ? absint($args[0]) : 0;
        if ($post_id <= 0 || null === get_post($post_id)) {
            \WP_CLI::error(__('A valid post ID is required.', 'encypher-provenance'));
        }
        if ($this->has_user_context() && ! current_user_can('edit_post', $post_id)) {
            \WP_CLI::error(__('The current user cannot inspect this post.', 'encypher-provenance'));
        }

        // Pin the signature first, then read the bytes it covers. The other
        // order lets a signing run land between the two, so the answer would
        // be about one signature and the fence about another. Pinning drops
        // the post meta cache, so both reads come from after that point.
        $checked_signature = Rest::committed_signature_fingerprint($post_id);

        // The signer's own text: what the C2PA hard binding covers, and what
        // the render path places on the page. For an article signed before
        // either side store existed, it is read out of post_content.
        $signed_text = SignedDelivery::signer_text($post_id);
        if ('' === $signed_text) {
            \WP_CLI::error(__('This post has no signed candidate snapshot to verify.', 'encypher-provenance'));
        }

        $settings = ConnectionSecurity::migrate_current_site();
        $connection = Multisite::content_connection($settings);
        $base_url = rtrim((string) ($connection['api_base_url'] ?? ''), '/');
        $api_key = trim((string) ($connection['api_key'] ?? ''));
        if ('' === $base_url || '' === $api_key) {
            \WP_CLI::error(__('This site is not connected with a verification credential.', 'encypher-provenance'));
        }
        $url = $base_url . '/public/verify';
        if (! ApiUrlGuard::is_safe($url)) {
            \WP_CLI::error(__('The configured Encypher API URL is not approved.', 'encypher-provenance'));
        }

        $payload = wp_json_encode(['text' => $signed_text]);
        if (! is_string($payload)) {
            \WP_CLI::error(__('The verification request could not be encoded.', 'encypher-provenance'));
        }
        $headers = array_merge(
            [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . sanitize_text_field($api_key),
            ],
            InstallIdentity::headers($settings)
        );
        $response = ApiUrlGuard::guarded_remote_post($url, [
            'headers' => $headers,
            'body' => $payload,
            'timeout' => 3,
            'redirection' => 0,
        ]);
        if (is_wp_error($response)) {
            \WP_CLI::error(__('The verification request failed: ', 'encypher-provenance') . $response->get_error_message());
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300) {
            \WP_CLI::error(__('The verifier returned HTTP ', 'encypher-provenance') . $status . '.');
        }
        if (! is_array($decoded)) {
            \WP_CLI::error(__('The verifier returned an unreadable response.', 'encypher-provenance'));
        }

        $verdict = ReaderVerdict::verdict_from_payload($decoded);
        if (null === $verdict) {
            \WP_CLI::error(__('The verifier did not return a supported reader verdict.', 'encypher-provenance'));
        }
        $yes = __('yes', 'encypher-provenance');
        $no = __('no', 'encypher-provenance');
        \WP_CLI::line(__('Verdict: ', 'encypher-provenance') . (string) $verdict['status']);
        \WP_CLI::line(__('API status: ', 'encypher-provenance') . (string) $verdict['wire_status']);
        \WP_CLI::line(__('Provenance present: ', 'encypher-provenance') . (! empty($verdict['provenance_present']) ? $yes : $no));
        \WP_CLI::line(__('Content valid: ', 'encypher-provenance') . (! empty($verdict['valid']) ? $yes : $no));
        \WP_CLI::line(__('Tampered: ', 'encypher-provenance') . (! empty($verdict['tampered']) ? $yes : $no));
        \WP_CLI::line(__('Signer trust: ', 'encypher-provenance') . (string) $verdict['signer_trust']);
        if ((new Rest())->record_retraction($post_id, $verdict, $checked_signature)) {
            \WP_CLI::line(__('This article is recorded as retracted: its signature has been withdrawn, and nothing automatic signs it again.', 'encypher-provenance'));
        }
    }

    /**
     * Show one page of multisite connection status.
     *
     * ## OPTIONS
     *
     * [--page=<number>]
     * : One-based network page. Default 1.
     *
     * [--per-page=<count>]
     * : Sites per page. Default 50, maximum 100.
     *
     * @param string[]            $args       Positional arguments.
     * @param array<string,mixed> $assoc_args Named arguments.
     */
    public function network_status(array $args, array $assoc_args): void
    {
        unset($args);
        $this->require_network_access();
        $page = $this->bounded_integer($assoc_args, 'page', 1, PHP_INT_MAX);
        $per_page = $this->bounded_integer($assoc_args, 'per-page', self::NETWORK_PAGE_SIZE, self::MAX_BATCH_SIZE);
        $offset = ($page - 1) * $per_page;
        $site_count = (int) get_sites(['count' => true]);
        $site_ids = get_sites([
            'number' => $per_page,
            'offset' => $offset,
            'fields' => 'ids',
        ]);
        $site_ids = is_array($site_ids) ? array_map('intval', $site_ids) : [];

        \WP_CLI::line(__('Network sites: ', 'encypher-provenance') . $site_count . __('; page ', 'encypher-provenance') . $page . __(' of ', 'encypher-provenance') . max(1, (int) ceil($site_count / $per_page)));
        foreach ($site_ids as $site_id) {
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- reads/migrates site connection options and reads site identity for CLI text, not theme output; finally restores context.
            switch_to_blog($site_id);
            try {
                $settings = ConnectionSecurity::migrate_current_site();
                $connection = Multisite::content_connection($settings);
                $connected = '' !== trim((string) ($connection['api_key'] ?? ''));
                $needs_reconnect = ! empty($settings['network_connection_required']) || ! $connected;
                $name = (string) get_bloginfo('name');
                $url = (string) home_url();
                $organization = trim((string) ($settings['organization_name'] ?? $settings['organization_id'] ?? ''));
            } finally {
                restore_current_blog();
            }
            \WP_CLI::line(sprintf(
                '%1$d\t%2$s\t%3$s\t%4$s\t%5$s',
                $site_id,
                self::display_value($name),
                self::display_value($url),
                self::display_value($organization),
                $needs_reconnect ? __('reconnect required', 'encypher-provenance') : __('connected', 'encypher-provenance')
            ));
        }
    }

    /**
     * Prepare the next bounded multisite attach batch.
     *
     * The existing multisite cursor schedules later batches through WP-Cron.
     * Credentials are never copied to subsites.
     *
     * @param string[]            $args       Positional arguments.
     * @param array<string,mixed> $assoc_args Named arguments.
     */
    public function network_attach(array $args, array $assoc_args): void
    {
        unset($args, $assoc_args);
        $this->require_network_access();

        $main_site_id = (int) get_main_site_id();
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- reads primary-site connection/entitlement options to prepare a data-only attach batch; finally restores context.
        switch_to_blog($main_site_id);
        try {
            $settings = ConnectionSecurity::migrate_current_site();
            $connection = Multisite::content_connection($settings);
            if (! Capabilities::allows(Capabilities::MULTISITE)) {
                \WP_CLI::error(__('Network management is not enabled for this account.', 'encypher-provenance'));
            }
            $source = [
                'api_key' => (string) ($connection['api_key'] ?? ''),
                'api_base_url' => (string) ($connection['api_base_url'] ?? ''),
                'organization_id' => substr(sanitize_text_field((string) ($settings['organization_id'] ?? '')), 0, 128),
                'organization_name' => substr(sanitize_text_field((string) ($settings['organization_name'] ?? '')), 0, 200),
                'install_id' => InstallIdentity::ensure($settings),
                'entitlements' => Capabilities::snapshot(),
            ];
        } finally {
            restore_current_blog();
        }
        if ('' === trim($source['api_key']) || '' === trim($source['organization_id'])) {
            \WP_CLI::error(__('Connect the primary site before preparing network sites.', 'encypher-provenance'));
        }

        $prepared = $this->multisite->attach_all_sites($source);
        \WP_CLI::success(__('Prepared ', 'encypher-provenance') . $prepared . __(' network sites in this batch. The saved cursor will resume any remaining sites.', 'encypher-provenance'));
    }

    /** @param array<string,mixed> $assoc_args */
    private function bounded_integer(array $assoc_args, string $key, int $default, int $maximum): int
    {
        if (! array_key_exists($key, $assoc_args)) {
            return $default;
        }
        $raw = (string) $assoc_args[$key];
        if (1 !== preg_match('/\A[1-9][0-9]*\z/D', $raw)) {
            \WP_CLI::error('--' . $key . __(' must be a positive integer.', 'encypher-provenance'));
        }
        $value = (int) $raw;
        if ($value > $maximum) {
            \WP_CLI::error('--' . $key . __(' cannot exceed ', 'encypher-provenance') . $maximum . '.');
        }
        return $value;
    }

    private function require_capability(string $capability): void
    {
        if ($this->has_user_context() && ! current_user_can($capability)) {
            \WP_CLI::error(__('The current WordPress user is not allowed to run this Encypher command.', 'encypher-provenance'));
        }
    }

    private function require_network_access(): void
    {
        if (! function_exists('is_multisite') || ! is_multisite()) {
            \WP_CLI::error(__('This command requires WordPress Multisite.', 'encypher-provenance'));
        }
        $this->require_capability(Access::MANAGE_SETTINGS);
        if ($this->has_user_context() && ! current_user_can('manage_network_options')) {
            \WP_CLI::error(__('The current WordPress user cannot manage this network.', 'encypher-provenance'));
        }
    }

    private function has_user_context(): bool
    {
        return function_exists('get_current_user_id') && (int) get_current_user_id() > 0;
    }

    /**
     * @param string $lane SigningQueue::LANE_LIVE or LANE_BACKFILL.
     * @return array{status:string,post_id:int}|\WP_Error
     */
    private function queue_signing(int $post_id, bool $is_update, string $lane = SigningQueue::LANE_LIVE)
    {
        $force_deferred = static fn(): bool => false;
        add_filter('encypher_sign_inline_cli', $force_deferred, PHP_INT_MAX);
        try {
            return $this->rest->request_signing($post_id, $is_update, (int) get_current_user_id(), $lane);
        } finally {
            remove_filter('encypher_sign_inline_cli', $force_deferred, PHP_INT_MAX);
        }
    }

    private static function retryable(int $post_id): bool
    {
        if (null === get_post($post_id)) {
            return false;
        }
        $job = SigningStatus::job($post_id);
        $state = (string) ($job['state'] ?? '');
        if (in_array($state, ['failed', 'expired', 'abandoned'], true)) {
            return true;
        }
        $lease = get_post_meta($post_id, '_encypher_signing_in_progress', true);
        return ! empty($lease) && SigningStatus::flag_is_stale($lease, time());
    }

    /** @param array<string,mixed> $assoc_args */
    private static function flag(array $assoc_args, string $name): bool
    {
        if (! array_key_exists($name, $assoc_args)) {
            return false;
        }
        $value = $assoc_args[$name];
        return false !== $value && 'false' !== strtolower((string) $value) && '0' !== (string) $value;
    }

    private static function display_value(string $value): string
    {
        $value = trim($value);
        return '' === $value ? __('unavailable', 'encypher-provenance') : $value;
    }
}

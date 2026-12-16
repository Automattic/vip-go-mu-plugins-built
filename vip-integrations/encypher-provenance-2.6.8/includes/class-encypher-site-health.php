<?php
namespace EncypherProvenance;

use WP_Error;
use WP_Query;

if (! defined('ABSPATH')) {
    exit;
}

if (! class_exists(ReaderVerdict::class, false)) {
    require_once __DIR__ . '/class-encypher-reader-verdict.php';
}
if (! class_exists(SignedDelivery::class, false)) {
    require_once __DIR__ . '/class-encypher-signed-delivery.php';
}

/**
 * Site Health integration: end-to-end provenance integrity self-test.
 *
 * The render pipeline returns the signed snapshot at final the_content
 * priority, but later output-buffer plugins, page caches, and theme rendering
 * can still mutate what readers receive. The health check fetches the latest
 * signed post, isolates the exact canonical signed article sequence from the
 * surrounding page chrome when it survives intact, and round-trips that
 * sequence through the configured /verify API. If the exact sequence is gone,
 * it falls back to verifying the full rendered page so the verifier can still
 * accept supported normalizations or reject marker/content damage.
 */
class SiteHealth
{
    /**
     * Transient key caching the last test result, so Site Health refreshes
     * (and the async grade recalculation) don't hammer /verify.
     */
    private const RESULT_TRANSIENT = 'encypher_site_health_integrity';

    /**
     * Provenance statuses under which the render pipeline injects the signed
     * snapshot. MUST mirror the staleness guard in
     * Frontend::inject_provenance_markers() — a post outside these statuses
     * serves live clean content, so there is nothing byte-exact to check.
     */
    private const SIGNED_STATUSES = ['c2pa_protected', 'c2pa_verified', 'signed', 'verified'];

    /**
     * Register hooks for the Site Health screen.
     */
    public function register_hooks(): void
    {
        add_filter('site_status_tests', [$this, 'register_tests']);
        add_action('rest_api_init', [$this, 'register_rest_routes']);
    }

    public function register_rest_routes(): void
    {
        register_rest_route('encypher/v1', '/site-health/integrity', [
            'methods' => 'GET',
            'callback' => [$this, 'run_integrity_test'],
            'permission_callback' => static function (): bool {
                return current_user_can('view_site_health_checks');
            },
        ]);
    }

    /**
     * Register the provenance integrity test with Site Health.
     *
     * @param array $tests Site Health tests, keyed by direct/async.
     * @return array Tests with the integrity check added.
     */
    public function register_tests(array $tests): array
    {
        $tests['async']['encypher_provenance_integrity'] = [
            'label' => __('Encypher provenance integrity', 'encypher-provenance'),
            'test' => rest_url('encypher/v1/site-health/integrity'),
            'has_rest' => true,
            'async_direct_test' => [$this, 'run_integrity_test'],
        ];

        $tests['direct']['encypher_media_pipeline'] = [
            'label' => __('Encypher media pipeline', 'encypher-provenance'),
            'test'  => [$this, 'run_media_pipeline_test'],
        ];

        $tests['direct']['encypher_protection_paths'] = [
            'label' => __('Encypher protection paths', 'encypher-provenance'),
            'test'  => [$this, 'run_protection_paths_test'],
        ];

        return $tests;
    }

    /**
     * Summarize the frozen reader-verdict counters without treating transport
     * failures or changed content as successful checks.
     *
     * @return array<string,mixed>
     */
    public static function reader_path_summary(): array
    {
        $keys = ReaderVerdict::STATES;
        $normalize = static function ($raw) use ($keys): array {
            $raw = is_array($raw) ? $raw : [];
            $out = [];
            foreach ($keys as $key) {
                $out[$key] = max(0, (int) ($raw[$key] ?? 0));
            }
            return $out;
        };

        $lifetime_raw = get_option('encypher_verify_outcomes', null);
        $lifetime = $normalize($lifetime_raw);
        if (! is_array($lifetime_raw)) {
            // Migration: legacy counters contain only confirmed successes.
            $lifetime['trusted'] = max(0, (int) get_option('encypher_verify_hits', 0));
        }

        $day = gmdate('Y-m-d');
        $daily_raw = get_option('encypher_verify_outcomes_' . $day, null);
        $daily = $normalize($daily_raw);
        if (! is_array($daily_raw)) {
            $legacy_map = get_option('encypher_verify_hits_daily', []);
            $legacy_map = is_array($legacy_map) ? $legacy_map : [];
            $daily['trusted'] = max(0, (int) get_option('encypher_verify_hits_day_' . gmdate('Ymd'), 0))
                + max(0, (int) ($legacy_map[$day] ?? 0));
        }

        $success = $daily['trusted'] + $daily['valid_untrusted'];
        $failed = $daily['changed'] + $daily['not_present'];
        // An update this site published and has not signed yet is the
        // publisher's own order of work, not a broken reader path.
        $updated_unsigned = $daily['updated_unsigned'];
        $unavailable = $daily['unavailable'];
        // The reader control submits the whole article, so a scoped answer
        // means the page served fewer sentences than were signed: a theme,
        // excerpt or truncation problem for the publisher to fix. It is a
        // completed check, so it is not a failure, and it is not a healthy
        // reader check either.
        $excerpt_only = $daily['excerpt_verified'];
        // A marker from this site's signed article whose words could not be
        // checked: the page serves part of the signed article, not as signed,
        // and the signed text is no longer held to say whether a passage was
        // cut or a word was edited. Not a failure, not a healthy check, and
        // work for the publisher either way.
        $unconfirmed = $daily['excerpt_unconfirmed'];
        $status = ($failed > 0 || $unavailable > 0 || $excerpt_only > 0 || $unconfirmed > 0)
            ? 'broken'
            : ($success > 0 ? 'healthy' : 'unknown');

        return [
            'status' => $status,
            'success' => $success,
            'failed' => $failed,
            'unavailable' => $unavailable,
            'updated_unsigned' => $updated_unsigned,
            'excerpt_only' => $excerpt_only,
            'unconfirmed' => $unconfirmed,
            'daily' => $daily,
            'lifetime' => $lifetime,
            'lifetime_success' => $lifetime['trusted'] + $lifetime['valid_untrusted'],
            'lifetime_failed' => $lifetime['changed'] + $lifetime['not_present'],
            'lifetime_updated_unsigned' => $lifetime['updated_unsigned'],
            'lifetime_unavailable' => $lifetime['unavailable'],
            'lifetime_excerpt_only' => $lifetime['excerpt_verified'],
            'lifetime_unconfirmed' => $lifetime['excerpt_unconfirmed'],
        ];
    }

    /**
     * Report API reachability, protected publishing, queue delivery, and the
     * reader path as separate facts. A healthy API can never mask a broken
     * protection or reader path.
     *
     * @return array Site Health result array.
     */
    public function run_protection_paths_test(): array
    {
        $settings = get_option('encypher_provenance_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $api_healthy = 'connected' === (string) ($settings['connection_last_status'] ?? 'unknown');
        // D4: protected publishing is a local choice, not a graded feature.
        // Publishing without waiting for signing is the default, so it is not
        // by itself a broken protection path.
        $protected = ! empty($settings['protected_publish_enabled']);
        $queue = class_exists(Admin::class) ? Admin::detect_queue_stall() : ['stalled' => true];
        $reader = self::reader_path_summary();
        $broken = ! empty($queue['stalled'])
            || (int) ($queue['failed_count'] ?? 0) > 0
            || 'broken' === $reader['status'];

        $description = '<ul>';
        $description .= '<li>' . esc_html(sprintf(
            /* translators: %s: API connection health, either healthy or check required. */
            __('API connection: %s.', 'encypher-provenance'),
            $api_healthy ? __('healthy', 'encypher-provenance') : __('check required', 'encypher-provenance')
        )) . '</li>';
        $description .= '<li>' . esc_html(sprintf(
            /* translators: %s: whether publication waits for signing. */
            __('Protected publishing: %s.', 'encypher-provenance'),
            $protected
                ? __('on, publication waits for signing', 'encypher-provenance')
                : __('off, publication never waits for signing', 'encypher-provenance')
        )) . '</li>';
        $description .= '<li>' . esc_html(sprintf(
            /* translators: 1: number of pending signing jobs, 2: number of failed signing jobs. */
            __('Background queue: %1$s pending, %2$s failed.', 'encypher-provenance'),
            number_format_i18n((int) ($queue['pending_count'] ?? 0)),
            number_format_i18n((int) ($queue['failed_count'] ?? 0))
        )) . '</li>';
        $description .= '<li>' . esc_html(sprintf(
            /* translators: 1: successful reader checks today, 2: failed checks, 3: unavailable checks. */
            __('Reader checks today: %1$s successful, %2$s failed, %3$s unavailable.', 'encypher-provenance'),
            number_format_i18n((int) $reader['success']),
            number_format_i18n((int) $reader['failed']),
            number_format_i18n((int) $reader['unavailable'])
        )) . '</li>';
        if ((int) $reader['excerpt_only'] > 0) {
            $description .= '<li>' . esc_html(sprintf(
                /* translators: %s: number of reader checks answered for part of the article. */
                __('Reader checks answered for part of the article only: %s. The published page is serving fewer sentences than were signed.', 'encypher-provenance'),
                number_format_i18n((int) $reader['excerpt_only'])
            )) . '</li>';
        }
        if ((int) $reader['unconfirmed'] > 0) {
            $description .= '<li>' . esc_html(sprintf(
                /* translators: %s: number of reader checks whose words could not be checked against the signed article. */
                __('Reader checks that found this site\'s marker but could not check the words: %s. The published page does not serve the signed sentences exactly as they were signed.', 'encypher-provenance'),
                number_format_i18n((int) $reader['unconfirmed'])
            )) . '</li>';
        }
        // The site-wide daily cap on automatic re-signs held work back today
        // or yesterday: articles whose rendered text changed wait for the
        // next day, and stay marked as updated since they were signed. The
        // re-sign counter row says which day it last counted and how many.
        $cap_day = SignedDelivery::drift_cap_reached_on();
        $capped = '' !== $cap_day && $cap_day >= gmdate('Y-m-d', time() - 86400);
        if ($capped) {
            $description .= '<li>' . esc_html(sprintf(
                /* translators: %s: UTC date the cap was reached. */
                __('Automatic re-signing reached its daily limit on %s. Articles whose rendered text changed wait for the next day and read as updated since they were signed until then.', 'encypher-provenance'),
                $cap_day
            )) . '</li>';
        }
        $description .= '</ul>';

        if ($broken) {
            $description .= '<p>' . esc_html__('Signing delivery is not healthy. Process queued work, then retry failed or unavailable reader checks before treating this site as protected.', 'encypher-provenance') . '</p>';
        } elseif (! $api_healthy) {
            $description .= '<p>' . esc_html__('The protection settings are intact, but the saved API connection needs a successful check.', 'encypher-provenance') . '</p>';
        }

        return [
            'label' => $broken
                ? __('Encypher protection needs attention', 'encypher-provenance')
                : ($api_healthy
                    ? ($capped
                        ? __('Encypher automatic re-signing reached its daily limit', 'encypher-provenance')
                        : __('Encypher protection paths are healthy', 'encypher-provenance'))
                    : __('Encypher API connection needs a check', 'encypher-provenance')),
            'status' => $broken ? 'critical' : (($api_healthy && ! $capped) ? 'good' : 'recommended'),
            'badge' => [
                'label' => __('Encypher', 'encypher-provenance'),
                'color' => $broken ? 'red' : ($api_healthy ? 'blue' : 'orange'),
            ],
            'description' => $description,
            'actions' => '<p><a href="' . esc_url(admin_url('admin.php?page=encypher')) . '" class="button">'
                . esc_html__('Open Encypher Setup & Health', 'encypher-provenance') . '</a></p>',
            'test' => 'encypher_protection_paths',
        ];
    }

    /**
     * Run the integrity test, serving a cached verdict when fresh.
     *
     * @return array Site Health result array.
     */
    public function run_integrity_test(): array
    {
        $cached = get_transient(self::RESULT_TRANSIENT);
        if (is_array($cached) && isset($cached['status'])) {
            return $cached;
        }

        $result = $this->perform_integrity_test();
        set_transient(self::RESULT_TRANSIENT, $result, 5 * MINUTE_IN_SECONDS);

        return $result;
    }

    /**
     * Informational Site Health report on the media provenance pipeline: the
     * retroactive scan cursor state, how many attachments' last Encypher sign
     * attempt errored, and how many files were skipped as offloaded/missing
     * during the scan. Purely informational (never fails the grade); local
     * reads only.
     *
     * @return array Site Health result array.
     */
    public function run_media_pipeline_test(): array
    {
        $state = class_exists(MediaScan::class) ? MediaScan::get_state() : [
            'status'            => 'idle',
            'total'             => 0,
            'scanned'           => 0,
            'found'             => 0,
            'skipped_offloaded' => 0,
        ];

        $query = new WP_Query([
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'no_found_rows'  => false,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Site Health runs only on demand in wp-admin and needs an exact error count.
            'meta_query'     => [
                ['key' => '_encypher_last_sign_error', 'compare' => 'EXISTS'],
            ],
        ]);
        $sign_errors = (int) $query->found_posts;

        $status_labels = [
            'idle'      => __('not started', 'encypher-provenance'),
            'running'   => __('in progress', 'encypher-provenance'),
            'complete'  => __('complete', 'encypher-provenance'),
            'cancelled' => __('cancelled', 'encypher-provenance'),
        ];
        $scan_status = $status_labels[$state['status']] ?? (string) $state['status'];
        $processed = max(
            0,
            (int) ($state['processed'] ?? ((int) $state['scanned'] + (int) $state['skipped_offloaded']))
        );

        $description  = '<p>' . esc_html__('Informational summary of the media provenance pipeline on this site.', 'encypher-provenance') . '</p>';
        $description .= '<ul>';
        if ('complete' === $state['status'] && 0 === (int) $state['total']) {
            $description .= '<li>' . esc_html__('Library scan: No media to scan.', 'encypher-provenance') . '</li>';
        } else {
            $description .= '<li>' . sprintf(
                /* translators: 1: scan status, 2: processed count, 3: total count. */
                esc_html__('Library scan: %1$s (%2$s of %3$s attachments processed).', 'encypher-provenance'),
                esc_html($scan_status),
                esc_html(number_format_i18n($processed)),
                esc_html(number_format_i18n(max($processed, (int) $state['total'])))
            ) . '</li>';
        }
        $description .= '<li>' . sprintf(
            /* translators: %s: number of attachments carrying source C2PA provenance found by the scan. */
            esc_html__('Source provenance found by the scan: %s.', 'encypher-provenance'),
            esc_html(number_format_i18n((int) $state['found']))
        ) . '</li>';
        $description .= '<li>' . sprintf(
            /* translators: %s: number of attachments skipped as offloaded or missing. */
            esc_html__('Files skipped as offloaded or missing locally: %s.', 'encypher-provenance'),
            esc_html(number_format_i18n((int) $state['skipped_offloaded']))
        ) . '</li>';
        $description .= '<li>' . sprintf(
            /* translators: %s: number of attachments whose last sign attempt errored. */
            esc_html__('Attachments needing attention (last sign attempt errored): %s.', 'encypher-provenance'),
            esc_html(number_format_i18n($sign_errors))
        ) . '</li>';
        $description .= '</ul>';

        // Stall escalation: when the background queue is stalled because
        // WP-Cron is not firing, escalate from informational to critical and
        // explain both the cause and the remedy.
        $status  = $sign_errors > 0 ? 'recommended' : 'good';
        $color   = $sign_errors > 0 ? 'orange' : 'gray';
        $label   = $sign_errors > 0
            ? __('Encypher media signing needs attention', 'encypher-provenance')
            : __('Encypher media pipeline status', 'encypher-provenance');
        $actions = '';
        $stall = class_exists(Admin::class) ? Admin::detect_queue_stall() : ['stalled' => false];
        if (! empty($stall['stalled'])) {
            $status = 'critical';
            $color  = 'red';
            $label  = __('Encypher background signing is stalled', 'encypher-provenance');
            $description .= '<p>' . esc_html__('Encypher has queued signing or media-scan work that has not run for several minutes. WordPress cron (WP-Cron) fires only when your site receives a visitor request, so on a quiet site (or when DISABLE_WP_CRON is set without a replacement) queued work can wait indefinitely.', 'encypher-provenance') . '</p>';
            $description .= '<p>' . sprintf(
                /* translators: 1: DISABLE_WP_CRON constant name, 2: wp-cron.php filename */
                esc_html__('Remedy: define %1$s as true in wp-config.php and add a real system cron that runs %2$s on a fixed schedule (for example every five minutes). You can also use "Process queue now" on the Encypher Setup & Health screen to drain the backlog immediately.', 'encypher-provenance'),
                '<code>DISABLE_WP_CRON</code>',
                '<code>wp-cron.php</code>'
            ) . '</p>';
            $actions = sprintf(
                '<p><a href="%s" class="button button-primary">%s</a></p>',
                esc_url(admin_url('admin.php?page=encypher')),
                esc_html__('Open Encypher Setup &amp; Health', 'encypher-provenance')
            );
        }

        return [
            'label'       => $label,
            'status'      => $status,
            'badge'       => [
                'label' => __('Encypher', 'encypher-provenance'),
                'color' => $color,
            ],
            'description' => $description,
            'actions'     => $actions,
            'test'        => 'encypher_media_pipeline',
        ];
    }

    /**
     * Fetch a signed post like a reader would and verify the served text.
     *
     * @return array Site Health result array.
     */
    private function perform_integrity_test(): array
    {
        $result = [
            'label'       => __('Served article matches its signed version', 'encypher-provenance'),
            'status'      => 'good',
            'badge'       => [
                'label' => __('Security', 'encypher-provenance'),
                'color' => 'blue',
            ],
            'description' => '<p>' . esc_html__('The latest signed article was fetched from its public URL. Encypher checked the served article text against that signed version and found a match.', 'encypher-provenance') . '</p>',
            'actions'     => '',
            'test'        => 'encypher_provenance_integrity',
        ];

        $post_id = $this->find_latest_signed_post();
        if (! $post_id) {
            $result['status']      = 'recommended';
            $result['label']       = __('No signed article is available for a public content check', 'encypher-provenance');
            $result['description'] = '<p>' . esc_html__('Sign an article first. This test can then fetch the public article and check whether its text matches the signed version.', 'encypher-provenance') . '</p>';

            return $result;
        }

        // The signer's own text, which is what the render path places on the
        // page and what a reader's check asks about.
        $signed_page_text = SignedDelivery::signer_text($post_id);
        if ('' === $signed_page_text) {
            // Should not happen (the query requires the meta), but never
            // report a false PASS/FAIL on an empty snapshot.
            $result['status']      = 'recommended';
            $result['label']       = __('No signed article is available for a public content check', 'encypher-provenance');
            $result['description'] = '<p>' . esc_html__('Sign an article first. This test can then fetch the public article and check whether its text matches the signed version.', 'encypher-provenance') . '</p>';

            return $result;
        }

        $permalink = get_permalink($post_id);
        if (! $permalink) {
            $result['status']      = 'recommended';
            $result['label']       = __('The public content check could not run', 'encypher-provenance');
            $result['description'] = '<p>' . esc_html__('The latest signed article has no public permalink, so this test could not fetch its public text.', 'encypher-provenance') . '</p>';

            return $result;
        }

        $html = $this->fetch_rendered_page($permalink);
        if (is_wp_error($html)) {
            $result['status']      = 'recommended';
            $result['label']       = __('The public content check could not run', 'encypher-provenance');
            $result['description'] = '<p>' . sprintf(
                /* translators: 1: permalink URL, 2: transport error message */
                esc_html__('The signed article at %1$s could not be fetched from this server (%2$s). Loopback requests may be blocked. Review the loopback request test above.', 'encypher-provenance'),
                '<code>' . esc_url($permalink) . '</code>',
                esc_html($html->get_error_message())
            ) . '</p>';

            return $result;
        }

        // Raw HTML equality is diagnostic only: a theme may add harmless
        // structure around block content. Verification operates on canonical
        // text, and the full-page extraction also includes theme chrome.
        $bytes_exact = (false !== strpos($html, $signed_page_text));

        $parser = new HtmlParser();
        $page_text = $parser->extract_text_for_verify($html);
        [$verification_text, $canonical_exact] = self::select_served_verification_payload(
            $page_text,
            $signed_page_text
        );
        if ('' === $verification_text) {
            // The page carries text nobody signed between the signed
            // paragraphs - an ad, a related-post list, an embed - so this
            // test cannot isolate the signed article from the page. That is
            // not a failure: the reader's own check asks about the signed
            // text, and the render path marks the page only when it carries
            // that text whole.
            $result['status']      = 'recommended';
            $result['label']       = __('The signed article could not be isolated from the served page', 'encypher-provenance');
            $result['description'] = '<p>' . esc_html__('The public page carries text that is not part of the signed article, so this test could not compare the two. Open the article and use the Encypher check control to confirm what a reader is told.', 'encypher-provenance') . '</p>';

            return $result;
        }
        $verdict = $this->call_verify_api($verification_text);

        if (is_wp_error($verdict)) {
            $result['status']      = 'recommended';
            $result['label']       = __('The public content check could not finish', 'encypher-provenance');
            $result['description'] = '<p>' . sprintf(
                /* translators: %s: API error message */
                esc_html__('The signed article was fetched, but the Encypher check service could not be reached (%s). Check the API connection in Encypher settings and try again.', 'encypher-provenance'),
                esc_html($verdict->get_error_message())
            ) . '</p>';

            return $result;
        }

        if (true !== $verdict) {
            $result['status']      = 'critical';
            $result['label']       = __('Served article does not match its signed version', 'encypher-provenance');
            $result['description'] = '<p>' . esc_html__('The latest signed article was fetched from its public URL. Its served text did not match the signed version, so readers will receive a failed content check.', 'encypher-provenance') . '</p>'
                . '<p>' . esc_html__('Review HTML minification, page optimization, typography, and caching plugins that can change or serve stale article text. Purge the page cache, re-sign the current article if needed, then run this test again.', 'encypher-provenance') . '</p>';

            return $result;
        }

        if (! $bytes_exact) {
            $result['description'] .= '<p>' . (
                $canonical_exact
                    ? esc_html__('The theme changed surrounding HTML, but the exact signed article text reached readers and matched.', 'encypher-provenance')
                    : esc_html__('The served text differs from the stored bytes, but the Encypher check accepted its supported normalization.', 'encypher-provenance')
            ) . '</p>';
        }

        return $result;
    }

    /**
     * Take the signed article out of the served page.
     *
     * The page carries the theme's chrome, and may carry text nobody signed
     * between the signed paragraphs. Sending any of that to the check service
     * would ask it about text no signature was ever made over, so the payload
     * is the signed run or nothing.
     *
     * @return array{0:string,1:bool} Verification payload, and whether the
     *                                served text matched the signed text
     *                                exactly.
     */
    private static function select_served_verification_payload(
        string $page_text,
        string $signed_page_text
    ): array {
        if ('' === $signed_page_text) {
            return ['', false];
        }

        $offset = strpos($page_text, $signed_page_text);
        if (false === $offset) {
            return ['', false];
        }

        return [substr($page_text, $offset, strlen($signed_page_text)), true];
    }

    /**
     * Most recent published post whose provenance status is signed AND which
     * carries a signed-text snapshot (i.e. the render pipeline injects it).
     *
     * @return int Post ID, or 0 when no signed post exists.
     */
    private function find_latest_signed_post(): int
    {
        $query = new WP_Query([
            'post_type'              => 'any',
            'post_status'            => 'publish',
            'posts_per_page'         => 1,
            'orderby'                => 'date',
            'order'                  => 'DESC',
            'fields'                 => 'ids',
            'no_found_rows'          => true,
            'update_post_term_cache' => false,
            'update_post_meta_cache' => false,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- on-demand admin health check, cached 5 minutes.
            'meta_query'             => [
                'relation' => 'AND',
                [
                    'key'     => '_encypher_provenance_status',
                    'value'   => self::SIGNED_STATUSES,
                    'compare' => 'IN',
                ],
                [
                    'key'     => '_encypher_signed_text',
                    'compare' => 'EXISTS',
                ],
            ],
        ]);

        return $query->posts ? (int) $query->posts[0] : 0;
    }

    /**
     * Fetch a public permalink server-side, bypassing caches.
     *
     * Falls back to a loopback request against 127.0.0.1 with the original
     * Host header when the public host/port is not reachable from inside the
     * server itself (reverse proxies, container port mappings) — the page is
     * still rendered by this exact WordPress with all filters applied.
     *
     * @param string $permalink Public post URL.
     * @return string|WP_Error Response body, or transport error.
     */
    private function fetch_rendered_page(string $permalink)
    {
        $args = [
            'timeout'   => 15, // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- admin Site Health self-check fetching this site's own rendered page; not a front-end request.
            // Do not follow an auth gateway or canonical-host redirect into a
            // different 200 page. A non-200 response triggers the local
            // WordPress loopback below with the original Host header.
            'redirection' => 0,
            'sslverify' => false,
            'headers'   => [
                'Cache-Control' => 'no-cache',
                'Pragma'        => 'no-cache',
            ],
        ];

        $response = wp_remote_get($permalink, $args); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- admin Site Health self-check of this site's own public permalink; admin-triggered, bounded.
        $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);

        if (200 !== $code) {
            $parts = wp_parse_url($permalink);
            $host = isset($parts['host']) ? $parts['host'] : '';
            if ('' !== $host && '127.0.0.1' !== $host) {
                $loopback = 'http://127.0.0.1'
                    . (isset($parts['path']) ? $parts['path'] : '/')
                    . (isset($parts['query']) ? '?' . $parts['query'] : '');
                $args['headers']['Host'] = $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
                $retry = wp_remote_get($loopback, $args); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- admin Site Health loopback retry against 127.0.0.1 for this site's own page; admin-triggered.
                if (! is_wp_error($retry) && 200 === (int) wp_remote_retrieve_response_code($retry)) {
                    $response = $retry;
                    $code = 200;
                }
            }
        }

        if (is_wp_error($response)) {
            return $response;
        }

        if (200 !== $code) {
            return new WP_Error(
                'http_error',
                sprintf(
                    /* translators: %d: HTTP status code */
                    __('HTTP status %d', 'encypher-provenance'),
                    (int) wp_remote_retrieve_response_code($response)
                )
            );
        }

        return (string) wp_remote_retrieve_body($response);
    }

    /**
     * POST article text to the configured /verify endpoint.
     *
     * Same call shape as the badge backend (Rest::handle_verify_request):
     * JSON `{"text": ...}` against `{api_base_url}/public/verify`, no auth required.
     *
     * @param string $text Article text with VS markers preserved.
     * @return bool|WP_Error True when the API verdict is valid, false when
     *                       the API answered but the signature did not
     *                       verify, WP_Error on transport/configuration
     *                       failure.
     */
    private function call_verify_api(string $text)
    {
        $settings = get_option('encypher_provenance_settings', []);
        $base_url = isset($settings['api_base_url']) ? rtrim((string) $settings['api_base_url'], '/') : '';
        if ('' === $base_url) {
            return new WP_Error('missing_configuration', __('Please configure the Encypher API base URL.', 'encypher-provenance'));
        }

        $response = ApiUrlGuard::guarded_remote_post($base_url . '/public/verify', [
            'timeout' => 15, // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- admin Site Health verify probe to the configured API; not a front-end request.
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
            ],
            'body'    => wp_json_encode(['text' => $text]),
        ]);

        if (is_wp_error($response)) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $decoded = json_decode(wp_remote_retrieve_body($response), true);

        if ($code >= 400 || ! is_array($decoded)) {
            return new WP_Error(
                'backend_error',
                sprintf(
                    /* translators: %d: HTTP status code */
                    __('Verification API responded with status %d', 'encypher-provenance'),
                    $code
                )
            );
        }

        return ! empty($decoded['success']) && ! empty($decoded['valid']);
    }
}

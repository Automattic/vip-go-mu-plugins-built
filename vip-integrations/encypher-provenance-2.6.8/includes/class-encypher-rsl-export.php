<?php
/**
 * WS4: RSL (Really Simple Licensing) export with the Encypher provenance
 * extension.
 *
 * Emits an RSL 1.0 document that identifies signed content and its verifiable
 * provenance. Rights selections stored by WordPress are editor input, not
 * trusted public license terms, so this exporter does not project them.
 *
 * Two surfaces:
 *   - Site-wide feed at /.well-known/rsl.xml listing recently-signed content.
 *   - Per-post discovery via a <link rel="license" type="application/rsl+xml">
 *     tag in the document <head> pointing at the post's RSL fragment.
 *
 * The <provenance> element carries:
 *   verify      = the public verification endpoint
 *   type        = "c2pa watermark" (C2PA wrapper + VS256-RS granular markers)
 *   granularity = document | sentence (what the signer reported it signed with)
 *   embedded    = true (provenance travels inside the content)
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}
if (! class_exists(ReportUrl::class, false)) {
    require_once __DIR__ . '/class-encypher-report-url.php';
}
if (! class_exists(ProvenanceCarrier::class, false)) {
    require_once __DIR__ . '/class-encypher-provenance-carrier.php';
}

class RslExport
{
    const FEED_PATH = '/.well-known/rsl.xml';
    const RSL_NS    = 'https://rslstandard.org/rsl';

    /**
     * How many of the newest signed posts the site-wide feed enumerates.
     * The feed is a machine-readable index, not a front-end loop.
     */
    private const FEED_CANDIDATE_LIMIT = 200;

    /**
     * Bumped whenever something could change which posts fall inside that
     * window. The cache key carries it, so an invalidation is one option
     * write and never a cache walk. Not autoloaded: it is read on the feed
     * request and nowhere else.
     */
    private const FEED_GENERATION_OPTION = 'encypher_rsl_feed_generation';

    private const FEED_CACHE_GROUP = 'encypher';

    /**
     * A ceiling on how long a missed invalidation can persist. Correctness
     * does not depend on it; every eligibility check runs per request, and
     * only membership of the newest-200 window could lag.
     */
    private const FEED_CACHE_TTL = 900;

    /**
     * The post meta that decides whether a post is a feed candidate or is
     * still current. Writing any of these re-reads the candidate list.
     *
     * @var list<string>
     */
    private const FEED_META_KEYS = [
        '_encypher_signed_text',
        '_encypher_marked',
        '_encypher_provenance_status',
        '_encypher_provenance_cached_content_hash',
        '_encypher_provenance_generation_pending',
    ];

    /**
     * Whether public text provenance is a complete commit for the content
     * WordPress serves now.
     */
    public static function has_current_committed_text_provenance(int $post_id): bool
    {
        if (
            '' !== (string) get_post_meta($post_id, '_encypher_provenance_generation_pending', true)
            || ! get_post_meta($post_id, '_encypher_marked', true)
        ) {
            return false;
        }
        $signed_text = get_post_meta($post_id, '_encypher_signed_text', true);
        $status = (string) get_post_meta($post_id, '_encypher_provenance_status', true);
        $committed_hash = strtolower(trim((string) get_post_meta($post_id, '_encypher_provenance_cached_content_hash', true)));
        $post = get_post($post_id);
        if (
            ! is_string($signed_text)
            || '' === $signed_text
            || ! in_array($status, ['c2pa_protected', 'c2pa_verified', 'signed', 'verified'], true)
            || 1 !== preg_match('/\A[0-9a-f]{32}\z/', $committed_hash)
            || ! $post
        ) {
            return false;
        }
        return hash_equals($committed_hash, md5((string) $post->post_content));
    }

    /**
     * Whether a post's signature failed a check while the article is
     * unchanged: its signed text still covers the bytes this site serves, and
     * a reader's check is how it recovers.
     */
    public static function in_verification_recovery(int $post_id): bool
    {
        if (
            ! in_array((string) get_post_meta($post_id, '_encypher_provenance_status', true), ['verification_failed', 'not_signed'], true)
            || '' !== (string) get_post_meta($post_id, '_encypher_provenance_generation_pending', true)
            || ! get_post_meta($post_id, '_encypher_marked', true)
        ) {
            return false;
        }
        $signed_text = get_post_meta($post_id, '_encypher_signed_text', true);
        $committed_hash = strtolower(trim((string) get_post_meta($post_id, '_encypher_provenance_cached_content_hash', true)));
        $post = get_post($post_id);

        return is_string($signed_text)
            && '' !== $signed_text
            && 1 === preg_match('/\A[0-9a-f]{32}\z/', $committed_hash)
            && $post
            && hash_equals($committed_hash, md5((string) $post->post_content));
    }

    /**
     * Whether a post has signed text that covers what this site serves: a
     * current committed signature, or one in verification recovery. Exactly
     * these posts are marked on the page, carry a delivery token, and are
     * answered by the reader check route.
     */
    public static function has_checkable_signed_text(int $post_id): bool
    {
        return self::has_current_committed_text_provenance($post_id) || self::in_verification_recovery($post_id);
    }
    /**
     * Whether a post may be exposed through a public RSL surface.
     */
    private static function is_public_rsl_post(int $post_id): bool
    {
        $post = get_post($post_id);
        return $post
            && 'publish' === (string) $post->post_status
            && is_post_publicly_viewable($post)
            && '' === (string) $post->post_password;
    }


    public function register_hooks(): void
    {
        add_action('init', [$this, 'maybe_serve_feed'], 1);
        add_action('wp_head', [$this, 'output_post_license_link']);
        add_filter('query_vars', [$this, 'register_query_vars']);
        add_action('template_redirect', [$this, 'maybe_serve_post_rsl']);
        // Everything that can change which posts the feed enumerates.
        add_action('transition_post_status', [self::class, 'invalidate_feed_on_status'], 10, 3);
        add_action('post_updated', [self::class, 'invalidate_feed_on_update'], 10, 3);
        add_action('deleted_post', [self::class, 'invalidate_feed'], 10, 0);
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $meta_hook) {
            add_action($meta_hook, [self::class, 'invalidate_feed_on_meta'], 10, 3);
        }
    }

    /**
     * Forget the cached candidate list.
     *
     * One option write. The generation is part of the cache key, so no cache
     * key has to be found or walked, and a stale entry is simply never read
     * again.
     */
    public static function invalidate_feed(): void
    {
        if (! function_exists('update_option')) {
            return;
        }
        update_option(self::FEED_GENERATION_OPTION, self::feed_generation() + 1, false);
    }

    /**
     * A post entering or leaving the published set changes the newest-signed
     * window: publishing, unpublishing, going private and trashing all land
     * here.
     *
     * @param \WP_Post|object|null $post
     */
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- transition_post_status supplies the post as its third argument; invalidation depends only on the status transition.
    public static function invalidate_feed_on_status(string $new_status, string $old_status, $post = null): void
    {
        if ($new_status === $old_status) {
            return;
        }
        if ('publish' === $new_status || 'publish' === $old_status) {
            self::invalidate_feed();
        }
    }

    /**
     * An edit to a published post: its text, its password, its date or its
     * status can each change whether and where it appears.
     *
     * @param \WP_Post|object|null $post_after
     * @param \WP_Post|object|null $post_before
     */
    public static function invalidate_feed_on_update(int $post_id, $post_after = null, $post_before = null): void
    {
        if (! is_object($post_after) || ! is_object($post_before)) {
            return;
        }
        if ('publish' !== (string) ($post_after->post_status ?? '') && 'publish' !== (string) ($post_before->post_status ?? '')) {
            return;
        }
        foreach (['post_content', 'post_password', 'post_status', 'post_date_gmt'] as $field) {
            if (($post_after->$field ?? null) !== ($post_before->$field ?? null)) {
                self::invalidate_feed();
                return;
            }
        }
    }

    /**
     * A signature committed, a retraction recorded, or any other write to the
     * meta the feed reads.
     *
     * @param int|array<int,int> $meta_id
     */
    public static function invalidate_feed_on_meta($meta_id, int $object_id = 0, string $meta_key = ''): void
    {
        if (in_array($meta_key, self::FEED_META_KEYS, true)) {
            self::invalidate_feed();
        }
    }

    private static function feed_generation(): int
    {
        return function_exists('get_option') ? max(0, (int) get_option(self::FEED_GENERATION_OPTION, 0)) : 0;
    }

    /**
     * The newest signed post ids, cached per content generation.
     *
     * Only the candidate query is cached. Whether each candidate is public,
     * still current, and still signed is decided on every request from live
     * post data in build_rsl_document(), so a cache that is behind can list
     * a post late but can never advertise one that no longer qualifies.
     *
     * @return array<int,int>
     */
    public function feed_candidate_post_ids(): array
    {
        $cache_key = 'rsl_feed_candidates_' . self::feed_generation();
        if (function_exists('wp_cache_get')) {
            $cached = wp_cache_get($cache_key, self::FEED_CACHE_GROUP);
            if (is_array($cached)) {
                return array_map('intval', $cached);
            }
        }

        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts -- deterministic newest-signed feed window bypasses query filters; IDs are explicitly cached for 900 seconds under the invalidated feed generation below.
        $posts = get_posts([
            'post_type'      => ['post', 'page'],
            'post_status'    => 'publish',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded candidate query; each result is checked against the full current-commit predicate when the document is built.
            'meta_key'       => '_encypher_signed_text',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- require a non-empty side-store candidate before full current-commit validation.
            'meta_compare'   => 'EXISTS',
            // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded to 200; machine-readable RSL feed, not a front-end loop.
            'posts_per_page' => self::FEED_CANDIDATE_LIMIT,
            'fields'         => 'ids',
            // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- deterministic feed output; deliberately bypasses query filters.
            'suppress_filters' => true,
        ]);

        $ids = array_values(array_filter(
            array_map('intval', (array) $posts),
            static function (int $post_id): bool {
                return $post_id > 0;
            }
        ));
        if (function_exists('wp_cache_set')) {
            // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- FEED_CACHE_TTL is 900 seconds, well above the 300 second floor.
            wp_cache_set($cache_key, $ids, self::FEED_CACHE_GROUP, self::FEED_CACHE_TTL);
        }

        return $ids;
    }

    public function register_query_vars(array $vars): array
    {
        $vars[] = 'encypher_rsl_post';
        return $vars;
    }

    /**
     * Serve the site-wide RSL feed at /.well-known/rsl.xml.
     */
    public function maybe_serve_feed(): void
    {
        $request_uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        if ('' === $request_uri) {
            return;
        }
        $path = (string) wp_parse_url($request_uri, PHP_URL_PATH);
        if ($path !== self::FEED_PATH) {
            return;
        }

        // The candidate list is cached; every eligibility check still runs
        // here, on live post data, inside build_rsl_document().
        header('Content-Type: application/rsl+xml; charset=utf-8');
        echo $this->build_rsl_document($this->feed_candidate_post_ids()); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted RSL XML builder; dynamic values escaped via esc_url/esc_attr inside build_rsl_document().
        exit;
    }

    /**
     * Output a per-post RSL discovery <link> in the document head.
     */
    public function output_post_license_link(): void
    {
        if (! is_singular()) {
            return;
        }
        $post_id = get_the_ID();
        if (
            ! $post_id
            || ! self::is_public_rsl_post((int) $post_id)
            || ! self::has_current_committed_text_provenance((int) $post_id)
        ) {
            return;
        }
        $url = add_query_arg('encypher_rsl_post', $post_id, home_url('/'));
        printf(
            '<link rel="license" type="application/rsl+xml" href="%s" />' . "\n",
            esc_url($url)
        );
    }

    /**
     * Serve a single-post RSL fragment when ?encypher_rsl_post=<id> is set.
     */
    public function maybe_serve_post_rsl(): void
    {
        $post_id = (int) get_query_var('encypher_rsl_post');
        if ($post_id <= 0) {
            return;
        }
        if (
            ! self::is_public_rsl_post($post_id)
            || ! self::has_current_committed_text_provenance($post_id)
        ) {
            status_header(404);
            exit;
        }
        header('Content-Type: application/rsl+xml; charset=utf-8');
        echo $this->build_rsl_document([$post_id]); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted RSL XML builder; dynamic values escaped via esc_url/esc_attr inside build_rsl_document().
        exit;
    }

    /**
     * Build an RSL document for the given signed post ids.
     *
     * @param int[] $post_ids
     */
    public function build_rsl_document(array $post_ids): string
    {
        $verify_base = $this->verification_api_base();

        $lines = [];
        $lines[] = '<?xml version="1.0" encoding="UTF-8"?>';
        $lines[] = '<rsl xmlns="' . esc_attr(self::RSL_NS) . '">';

        foreach ($post_ids as $post_id) {
            $post_id = (int) $post_id;
            if (! self::is_public_rsl_post($post_id)) {
                continue;
            }
            if (! self::has_current_committed_text_provenance($post_id)) {
                continue;
            }
            $permalink = get_permalink($post_id);
            if (! $permalink) {
                continue;
            }

            // What the signature resolves to, as the signer reported it.
            $granularity     = ProvenanceCarrier::rsl_granularity($post_id);
            $instance_id     = (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true);
            if ('' === $instance_id) {
                $verify_url = (string) get_post_meta($post_id, '_encypher_provenance_verification_url', true);
            } elseif ('' !== $verify_base) {
                $verify_url = trailingslashit($verify_base) . rawurlencode($instance_id);
            } else {
                // This site's own report page, in the form its permalinks
                // can actually resolve.
                $verify_url = ReportUrl::build($instance_id);
            }

            $lines[] = '  <content url="' . esc_url($permalink) . '">';


            // Encypher provenance extension element.
            $lines[] = sprintf(
                '    <provenance verify="%s" type="c2pa watermark" granularity="%s" embedded="true" />',
                esc_attr((string) $verify_url),
                esc_attr($granularity)
            );

            $lines[] = '  </content>';
        }

        $lines[] = '</rsl>';
        return implode("\n", $lines) . "\n";
    }


    /**
     * Configured public verification endpoint base (for example
     * https://verify.encypher.com) used in the <provenance verify="">, or ''
     * when this site's own report page answers instead.
     */
    private function verification_api_base(): string
    {
        $settings = get_option('encypher_provenance_settings', []);
        if (is_array($settings) && ! empty($settings['verify_base_url'])) {
            return rtrim((string) $settings['verify_base_url'], '/');
        }
        return '';
    }
}

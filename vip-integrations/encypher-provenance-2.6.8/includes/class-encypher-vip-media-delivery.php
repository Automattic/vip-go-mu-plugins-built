<?php
namespace EncypherProvenance;

use WP_Error;

if (! defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/class-encypher-attachment-status.php';

/**
 * WordPress VIP original-only delivery and edge-purge adapter.
 *
 * The canonical attachment record owns every URL. No editor or request value
 * can select a purge target. Transformed media remains outside the Verified
 * claim because only the stored original carries the C2PA hard binding.
 */
final class VipMediaDelivery
{
    private const DELIVERY_META = '_encypher_public_delivery_state';
    private const CANONICAL_PURGE_META = '_encypher_public_delivery_canonical_purge';
    private const ORIGINAL_PURGE_META = '_encypher_public_delivery_original_purge';
    private const PURGE_ERROR = 'vip_cache_purge_failed';
    private const RETRY_TTL = 30;
    private const ELIGIBILITY_CACHE_GROUP = 'encypher_media_eligibility';

    /** @var array<int,bool> */
    private static array $request_eligibility = [];

    /** @var array<string,int> */
    private static array $url_attachment_ids = [];

    public const PROVENANCE_STATUSES = ['signed', 'verified', 'c2pa_protected', 'c2pa_verified'];

    /**
     * Read the stored delivery choice, defaulting to the signed original.
     *
     * WordPress serves a resized copy of an uploaded image, and a resized
     * copy carries no C2PA signature: a reader who downloads the image on
     * the page gets "no provenance" for an image this site signed. Since
     * 2.6.0 a site that never saved the Advanced checkbox gets the signed
     * original. Only an administrator who saved the box unchecked keeps
     * resized delivery for signed images.
     *
     * @param array<string,mixed> $settings Stored plugin settings.
     */
    public static function original_only_setting(array $settings): bool
    {
        if (! array_key_exists('vip_original_only_enabled', $settings)) {
            return true;
        }
        return ! empty($settings['vip_original_only_enabled']);
    }

    public static function original_only_enabled(): bool
    {
        $settings = get_option('encypher_provenance_settings', []);
        $enabled = self::original_only_setting(is_array($settings) ? $settings : []);
        return function_exists('apply_filters')
            ? (bool) apply_filters('encypher_vip_original_only_enabled', $enabled)
            : $enabled;
    }

    public static function signed_url(int $attachment_id): string
    {
        $url = wp_get_attachment_url($attachment_id);
        if (! is_string($url) || '' === $url) {
            return '';
        }
        if (! self::carries_provenance($attachment_id) || ! self::is_vip() || ! self::original_only_enabled()) {
            return $url;
        }

        $mime_type = function_exists('get_post_mime_type')
            ? (string) get_post_mime_type($attachment_id)
            : '';
        if ('' !== $mime_type && ! str_starts_with(strtolower($mime_type), 'image/')) {
            return $url;
        }

        // VIP documents ?original as the exact bypass for all image transforms,
        // including format negotiation. Canonical attachment URLs do not carry
        // transformation arguments; strip any stale query before adding it.
        $cut = strcspn($url, '?#');
        return substr($url, 0, $cut) . '?original';
    }

    /**
     * Match a stored media URL to its canonical signed delivery URL.
     *
     * WordPress image blocks often store generated names such as
     * photo-1024x768.jpg. The signed-media render filter replaces those with
     * canonical photo.jpg, so that exact core suffix is the only non-canonical
     * form accepted here.
     */
    public static function matches_rendered_url(string $rendered_url, string $expected_url): bool
    {
        $rendered = self::url_identity($rendered_url);
        $expected = self::url_identity($expected_url);
        if ('' === $rendered || '' === $expected) {
            return false;
        }
        if ($rendered === $expected) {
            return true;
        }
        if (dirname($rendered) !== dirname($expected)) {
            return false;
        }

        $rendered_name = basename($rendered);
        $expected_name = basename($expected);
        $extension = pathinfo($expected_name, PATHINFO_EXTENSION);
        $stem = pathinfo($expected_name, PATHINFO_FILENAME);
        if ('' === $extension || '' === $stem) {
            return false;
        }

        return 1 === preg_match(
            '/\A' . preg_quote($stem, '/') . '-[1-9][0-9]*x[1-9][0-9]*\.' . preg_quote($extension, '/') . '\z/i',
            $rendered_name
        );
    }

    private static function url_identity(string $url): string
    {
        $url = html_entity_decode(trim($url), ENT_QUOTES, 'UTF-8');
        $host = wp_parse_url($url, PHP_URL_HOST);
        $path = wp_parse_url($url, PHP_URL_PATH);
        $port = wp_parse_url($url, PHP_URL_PORT);
        if (! is_string($host) || '' === $host || ! is_string($path) || '' === $path) {
            return '';
        }

        return strtolower($host) . (is_int($port) ? ':' . $port : '') . $path;
    }

    /**
     * Preserve query semantics when binding non-image rendered media bytes.
     */
    private static function exact_url_identity(string $url): string
    {
        $identity = self::url_identity($url);
        if ('' === $identity) {
            return '';
        }
        $query = wp_parse_url(html_entity_decode(trim($url), ENT_QUOTES, 'UTF-8'), PHP_URL_QUERY);
        return $identity . (is_string($query) && '' !== $query ? '?' . $query : '');
    }
    public static function carries_provenance(int $attachment_id): bool
    {
        if ($attachment_id <= 0) {
            return false;
        }
        if (array_key_exists($attachment_id, self::$request_eligibility)) {
            return self::$request_eligibility[$attachment_id];
        }

        $cache_key = 'attachment:' . $attachment_id;
        if (function_exists('wp_cache_get')) {
            $found = false;
            $cached = wp_cache_get($cache_key, self::ELIGIBILITY_CACHE_GROUP, false, $found);
            if ($found) {
                return self::$request_eligibility[$attachment_id] = (bool) $cached;
            }
        }

        $status = AttachmentStatus::resolve($attachment_id, false);
        $eligible = ! empty($status['eligible']);
        if (! $eligible && ! empty($status['active'])) {
            // A signing attempt is in flight. This attachment is ineligible
            // because of the attempt, not because of the asset, and the
            // answer changes the moment the worker releases its lease.
            // Answering it is correct; remembering it is not: a verdict taken
            // mid-commit used to survive in the object cache for the whole
            // TTL and made a correctly signed image read as unsigned.
            return false;
        }
        self::$request_eligibility[$attachment_id] = $eligible;
        if (function_exists('wp_cache_set')) {
            wp_cache_set($cache_key, $eligible ? 1 : 0, self::ELIGIBILITY_CACHE_GROUP, 300);
        }
        return $eligible;
    }

    /**
     * Publish the eligibility of an attachment whose signature has just been
     * committed.
     *
     * A signing worker holds its lease (`_encypher_signing_in_progress`)
     * across the commit and releases it only after the commit returns, so
     * eligibility evaluated here reads state `signing` and answers false for
     * an attachment that is, by then, correctly signed. Caching that false
     * made the coverage loop that runs straight after the worker report the
     * image it had just signed as unsigned, and a persistent object cache
     * kept the same false for the whole 300 second TTL.
     *
     * So a commit publishes a positive verdict and never a negative one. When
     * eligibility is not yet true, the memo and the cached entry are simply
     * dropped, and the next consumer decides from live attachment state.
     */
    public static function mark_verified_eligible(int $attachment_id, ?callable $persist = null): bool
    {
        if (! self::persist_delivery_meta($attachment_id, '_encypher_media_identity_stale', null, true, $persist)) {
            return false;
        }
        self::forget_eligibility($attachment_id);
        if (! AttachmentStatus::reader_eligible($attachment_id)) {
            return true;
        }
        self::$request_eligibility[$attachment_id] = true;
        if (function_exists('wp_cache_set')) {
            wp_cache_set(
                'attachment:' . $attachment_id,
                1,
                self::ELIGIBILITY_CACHE_GROUP,
                300
            );
        }
        return true;
    }

    /**
     * Discard any memoised verdict for one attachment and answer from live
     * state. Callers that decide coverage right after a signing worker ran use
     * this so their decision cannot rest on a snapshot taken mid-commit.
     */
    public static function refresh_eligibility(int $attachment_id): bool
    {
        if ($attachment_id <= 0) {
            return false;
        }
        self::forget_eligibility($attachment_id);
        return self::carries_provenance($attachment_id);
    }

    public static function invalidate_eligibility(int $attachment_id): void
    {
        if ($attachment_id <= 0) {
            return;
        }
        $signed_hash = (string) get_post_meta($attachment_id, '_encypher_signed_file_hash', true);
        $source_valid = ! empty(get_post_meta($attachment_id, '_encypher_source_c2pa_valid', true));
        if ('' !== $signed_hash || $source_valid) {
            update_post_meta($attachment_id, '_encypher_media_identity_stale', '1');
        }
        self::forget_eligibility($attachment_id);
    }

    /**
     * Invalidate only attachment identity mutations, not Encypher status writes.
     *
     * @param int|string $meta_id
     * @param int|string $attachment_id
     */
    public static function on_attachment_meta_mutated($meta_id, $attachment_id, string $meta_key = ''): void
    {
        if (in_array($meta_key, ['_wp_attached_file', '_wp_attachment_metadata'], true)) {
            self::invalidate_eligibility((int) $attachment_id);
        }
    }


    /** Retire cached eligibility without declaring the attachment bytes stale. */
    public static function forget_eligibility(int $attachment_id): void
    {
        unset(self::$request_eligibility[$attachment_id]);
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete('attachment:' . $attachment_id, self::ELIGIBILITY_CACHE_GROUP);
        }
    }

    /**
     * Resolve every provenance-bearing attachment a public post actually
     * renders. This is the single authorization boundary shared by localized
     * reader overlays and the public verify-media route.
     *
     * @return array<int,array{id:int,url:string,type:string}>
     */
    public static function public_signed_media(int $post_id): array
    {
        if (! class_exists(MediaBlockExtractor::class) || ! function_exists('get_post')) {
            return [];
        }
        $post = get_post($post_id);
        if (
            ! $post
            || ! isset($post->post_content)
            || ! empty($post->post_password)
            || (function_exists('is_post_publicly_viewable') && ! is_post_publicly_viewable($post))
        ) {
            return [];
        }

        $extractor = new MediaBlockExtractor();
        $items = $extractor->extract_media_from_content((string) $post->post_content, $post_id, true, false);
        $payload = [];
        foreach ($items as $item) {
            $attachment_id = isset($item['attachment_id']) ? (int) $item['attachment_id'] : 0;
            if ($attachment_id <= 0 || ! self::carries_provenance($attachment_id)) {
                continue;
            }
            $url = self::signed_url($attachment_id);
            if ('' === $url) {
                continue;
            }

            $source_block = (string) ($item['source_block'] ?? '');
            $rendered_url = isset($item['rendered_url']) ? (string) $item['rendered_url'] : '';
            $featured = 'featured_image' === $source_block
                && function_exists('get_post_thumbnail_id')
                && $attachment_id === (int) get_post_thumbnail_id($post_id);
            $legacy_gallery = 'wp:gallery' === $source_block;
            $mime_type = function_exists('get_post_mime_type')
                ? strtolower((string) get_post_mime_type($attachment_id))
                : '';
            $is_image = str_starts_with($mime_type, 'image/')
                || 'image' === strtolower((string) ($item['media_type'] ?? ''))
                || str_contains(strtolower($source_block), 'image');
            $url_matches = $is_image
                ? self::matches_rendered_url($rendered_url, $url)
                : self::exact_url_identity($rendered_url) === self::exact_url_identity($url);
            if (
                ! $featured
                && ! $legacy_gallery
                && ('' === $rendered_url || ! $url_matches)
            ) {
                continue;
            }

            $type = str_starts_with($mime_type, 'audio/')
                ? 'audio'
                : (str_starts_with($mime_type, 'video/') ? 'video' : 'image');
            $payload[$attachment_id] = [
                'id'   => $attachment_id,
                'url'  => $url,
                'type' => $type,
            ];
        }

        return array_values($payload);
    }

    /**
     * Confirm that every media item in a rich-signed post still matches the
     * bytes committed when the compound manifest was created.
     */
    public static function post_media_intact(int $post_id): bool
    {
        if (! class_exists(MediaBlockExtractor::class) || ! function_exists('get_post')) {
            return false;
        }
        $post = get_post($post_id);
        if (! $post || ! isset($post->post_content)) {
            return false;
        }
        $extractor = new MediaBlockExtractor();
        foreach ($extractor->extract_media_from_content((string) $post->post_content, $post_id, true, false) as $item) {
            $attachment_id = isset($item['attachment_id']) ? (int) $item['attachment_id'] : 0;
            if ($attachment_id <= 0 || ! self::carries_provenance($attachment_id)) {
                return false;
            }
        }
        return true;
    }


    /**
     * Whether a rendered image URL is one of this attachment's own files.
     *
     * This is the ownership rule every URL-selection sink applies before it
     * swaps a src for the signed original. The attachment id alone is not
     * enough: a paywall or a lazy-image plugin that shows a placeholder often
     * keeps `wp-image-N`, and selecting from the id would restore the real
     * image it meant to hide. So the URL being replaced must already be this
     * attachment's: its original, a registered size, the pre-scaling original,
     * or core's `-scaled` and `-rotated` forms, alone or with the dimensions
     * of a size WordPress recorded for it, in the attachment's upload
     * directory on the upload host. A `-WxH` name with any other dimensions,
     * such as a `-1x1` placeholder uploaded into the same folder, is not its
     * own. Anything else was chosen by someone else and is left exactly as
     * rendered.
     *
     * A query string does not change which file is served from the upload
     * directory, so it is ignored: WordPress VIP serves sizes as
     * `photo.jpg?w=300`.
     */
    public static function is_attachment_file_url(int $attachment_id, string $url): bool
    {
        $canonical = $attachment_id > 0 ? wp_get_attachment_url($attachment_id) : false;
        if (! is_string($canonical) || '' === $canonical) {
            return false;
        }
        $expected = self::url_identity($canonical);
        $rendered = self::url_identity(self::absolute_media_url(html_entity_decode(trim($url), ENT_QUOTES, 'UTF-8')));
        if ('' === $expected || '' === $rendered || dirname($rendered) !== dirname($expected)) {
            return false;
        }
        $name = basename($rendered);
        $meta = function_exists('wp_get_attachment_metadata') ? wp_get_attachment_metadata($attachment_id) : false;
        $meta = is_array($meta) ? $meta : [];
        if (in_array($name, self::attachment_file_names($meta, basename($expected)), true)) {
            return true;
        }

        $extension = pathinfo(basename($expected), PATHINFO_EXTENSION);
        $stem = (string) preg_replace('/-(?:scaled|rotated)\z/i', '', pathinfo(basename($expected), PATHINFO_FILENAME));
        if ('' === $extension || '' === $stem) {
            return false;
        }
        $dimensions = [];
        foreach (is_array($meta['sizes'] ?? null) ? $meta['sizes'] : [] as $size) {
            if (is_array($size) && (int) ($size['width'] ?? 0) > 0 && (int) ($size['height'] ?? 0) > 0) {
                $dimensions[] = (int) $size['width'] . 'x' . (int) $size['height'];
            }
        }
        $sized = [] === $dimensions ? '' : '(?:-(?:' . implode('|', array_unique($dimensions)) . '))?';

        return 1 === preg_match(
            '/\A' . preg_quote($stem, '/') . '(?:-scaled|-rotated)?' . $sized . '\.' . preg_quote($extension, '/') . '\z/i',
            $name
        );
    }

    /**
     * The file names WordPress recorded for one attachment.
     *
     * @param array<string,mixed> $meta The attachment metadata.
     * @return list<string>
     */
    private static function attachment_file_names(array $meta, string $canonical_name): array
    {
        $names = [$canonical_name];
        if (isset($meta['file']) && is_string($meta['file'])) {
            $names[] = basename($meta['file']);
        }
        if (isset($meta['original_image']) && is_string($meta['original_image'])) {
            $names[] = basename($meta['original_image']);
        }
        foreach (is_array($meta['sizes'] ?? null) ? $meta['sizes'] : [] as $size) {
            if (is_array($size) && isset($size['file']) && is_string($size['file'])) {
                $names[] = basename($size['file']);
            }
        }

        return $names;
    }

    /**
     * Whether every URL an image selects is this attachment's own file.
     *
     * `src` decides when it is present; a placeholder there, a `data:` URI
     * included, means the image is not ours to change. Lazy-image markup
     * with no `src` at all is judged by its `data-src`. Every one of the
     * three that is present must pass.
     *
     * @param array<string,mixed> $sources Attribute name => value.
     */
    private static function selects_attachment_files(int $attachment_id, array $sources): bool
    {
        $judged = false;
        foreach (['src', 'data-src', 'data-lazy-src'] as $attribute) {
            if (! array_key_exists($attribute, $sources)) {
                continue;
            }
            if (! is_string($sources[$attribute]) || ! self::is_attachment_file_url($attachment_id, $sources[$attribute])) {
                return false;
            }
            $judged = true;
        }

        return $judged;
    }

    /**
     * Force signed images onto the exact original and remove browser-selectable
     * derivative candidates.
     *
     * Only while the src chosen so far is this attachment's own file: an
     * earlier filter that supplied a placeholder keeps it, with its srcset.
     *
     * @param array<string,mixed> $attributes
     * @param object              $attachment Object exposing ID.
     * @return array<string,mixed>
     */
    public static function filter_image_attributes(array $attributes, object $attachment): array
    {
        $attachment_id = isset($attachment->ID) ? (int) $attachment->ID : 0;
        if (
            $attachment_id <= 0
            || ! self::carries_provenance($attachment_id)
            || ! self::original_only_enabled()
            || ! self::selects_attachment_files($attachment_id, $attributes)
        ) {
            return $attributes;
        }

        $url = self::signed_url($attachment_id);
        if ('' !== $url) {
            $attributes['src'] = $url;
        }
        unset(
            $attributes['srcset'],
            $attributes['sizes'],
            $attributes['data-src'],
            $attributes['data-srcset'],
            $attributes['data-lazy-src'],
            $attributes['data-lazy-srcset']
        );
        return $attributes;
    }
    /**
     * Rewrite saved Gutenberg image markup after the signed text snapshot is
     * selected. Only URL-selection attributes change; visible signed text and
     * its provenance markers remain byte-for-byte intact.
     *
     * An image is rewritten only when the URLs it selects are already its
     * attachment's own files (is_attachment_file_url()). A placeholder that
     * kept `wp-image-N`, or any src an earlier filter pointed somewhere else,
     * is left exactly as rendered, srcset and `<picture>` sources included.
     * The caller decides which content this runs on.
     */
    public static function rewrite_signed_image_tags(string $html): string
    {
        if (
            '' === $html
            || ! str_contains(strtolower($html), '<img')
            || ! self::original_only_enabled()
        ) {
            return $html;
        }
        $html = (string) preg_replace_callback(
            '/<img\b[^>]*>/i',
            static function (array $match): string {
                $attachment_id = self::attachment_id_from_img_tag($match[0]);
                if (
                    $attachment_id <= 0
                    || ! self::carries_provenance($attachment_id)
                    || ! self::selects_attachment_files($attachment_id, self::tag_url_attributes($match[0]))
                ) {
                    return $match[0];
                }
                $url = self::signed_url($attachment_id);
                if ('' === $url) {
                    return $match[0];
                }
                $escaped_url = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $tag = (string) preg_replace(
                    "/\\s+(?:srcset|sizes|data-src|data-srcset|data-lazy-src|data-lazy-srcset)\\s*=\\s*(?:\"[^\"]*\"|'[^']*'|[^\\s>]+)/i",
                    '',
                    $match[0]
                );
                if (preg_match('/\ssrc\s*=/i', $tag)) {
                    $tag = (string) preg_replace_callback(
                        "/(\\ssrc\\s*=\\s*)(?:\"[^\"]*\"|'[^']*'|[^\\s>]+)/is",
                        static fn (array $src): string => $src[1] . '"' . $escaped_url . '"',
                        $tag,
                        1
                    );
                } else {
                    $tag = (string) preg_replace('/\s*\/?>$/', ' src="' . $escaped_url . '">', $tag, 1);
                }
                if (! str_contains($tag, 'data-encypher-signed-original=')) {
                    $tag = (string) preg_replace('/\s*\/?>$/', ' data-encypher-signed-original="1">', $tag, 1);
                }
                return $tag;
            },
            $html
        );
        $html = (string) preg_replace_callback(
            '/<picture\b[^>]*>.*?<\/picture>/is',
            static function (array $match): string {
                if (! str_contains($match[0], 'data-encypher-signed-original="1"')) {
                    return $match[0];
                }
                return (string) preg_replace('/<source\b[^>]*>/i', '', $match[0]);
            },
            $html
        );
        return str_replace(' data-encypher-signed-original="1"', '', $html);
    }

    /**
     * Read the attachment id WordPress already wrote into image markup.
     *
     * Pure: markup only, never the database. Every URL fallback goes through
     * the memoised resolver instead, so one image costs one lookup however
     * many times it is asked about.
     */
    private static function markup_attachment_id(string $tag): int
    {
        if (preg_match('/\bwp-image-(\d+)\b/i', $tag, $match)) {
            return (int) $match[1];
        }
        if (preg_match('/\bdata-(?:attachment-)?id=["\']?(\d+)/i', $tag, $match)) {
            return (int) $match[1];
        }
        return 0;
    }

    /**
     * The URL-selection attributes present on one `<img>` tag, decoded.
     *
     * @return array<string,string> Attribute name => value, for src, data-src and data-lazy-src.
     */
    private static function tag_url_attributes(string $tag): array
    {
        $found = [];
        foreach (['src', 'data-src', 'data-lazy-src'] as $attribute) {
            if (preg_match(
                '/(?<![\w-])' . preg_quote($attribute, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i',
                $tag,
                $match
            )) {
                // Exactly one of the three value forms matched.
                $found[$attribute] = ($match[1] ?? '') . ($match[2] ?? '') . ($match[3] ?? '');
            }
        }

        return $found;
    }

    private static function attachment_id_from_img_tag(string $tag): int
    {
        $attachment_id = self::markup_attachment_id($tag);
        if ($attachment_id > 0) {
            return $attachment_id;
        }
        foreach (['data-src', 'data-lazy-src', 'src'] as $attribute) {
            $url = self::tag_url_attributes($tag)[$attribute] ?? '';
            $attachment_id = '' === $url ? 0 : self::attachment_id_from_url($url);
            if ($attachment_id > 0) {
                return $attachment_id;
            }
        }
        return 0;
    }

    /**
     * Hook the documented bypass filters of third-party image CDNs.
     *
     * A signed image only verifies as the exact file that was signed, so a
     * CDN copy resized or re-encoded at the edge reaches the reader with no
     * C2PA signature at all. Each vendor below documents a filter that keeps
     * one image on its origin URL, and each callback answers only for signed
     * attachments while the Advanced setting is on; everything else gets the
     * incoming value back untouched.
     *
     * Jetpack Image CDN (Site Accelerator, i0.wp.com) and EWWW Easy IO
     * (ExactDN) share one shape: a per-image skip filter used by content,
     * srcset and background rewriting, an image_downsize override, and a
     * per-URL skip that every other rewrite, including attachment and
     * featured-image URLs, passes through. Optimole rewrites URLs in one
     * place and reads one filter there.
     */
    public static function register_image_cdn_bypass(): void
    {
        if (! function_exists('add_filter')) {
            return;
        }
        // Jetpack asks this for post content, for srcset candidates and at
        // its srcset entry point, in class-image-cdn.php, lines 428, 1016,
        // 1065 and 1164. Easy IO asks it for content, for CSS backgrounds
        // and for srcset, in class-exactdn.php, lines 1194, 1852, 2004
        // and 2948.
        foreach (['jetpack_photon_skip_image', 'exactdn_skip_image'] as $skip_image) {
            add_filter($skip_image, [self::class, 'skip_signed_image'], 10, 3);
        }
        // Jetpack asks this in class-image-cdn.php, line 806. Easy IO asks
        // it in class-exactdn.php, line 2560.
        foreach (['jetpack_photon_override_image_downsize', 'exactdn_override_image_downsize'] as $override) {
            add_filter($override, [self::class, 'override_signed_image_downsize'], 10, 2);
        }
        // Jetpack asks this in class-image-cdn-core.php, line 92, which
        // every jetpack_photon_url call reaches through the filter
        // registered in the same file at line 37. Easy IO asks it in
        // class-exactdn.php, line 4374, and Optimole asks its own in
        // url_replacer.php, line 73.
        foreach (['jetpack_photon_skip_for_url', 'exactdn_skip_for_url', 'optml_dont_replace_url'] as $skip_url) {
            add_filter($skip_url, [self::class, 'skip_signed_image_url'], 10, 2);
        }
    }

    /**
     * Answer a CDN's per-image skip filter for a signed attachment.
     *
     * @param mixed             $skip Incoming vendor decision.
     * @param mixed             $src  Image URL the CDN is about to rewrite.
     * @param string|array|null $tag  Image markup, or a srcset source array.
     * @return mixed
     */
    public static function skip_signed_image($skip, $src = '', $tag = null)
    {
        if (! self::original_only_enabled()) {
            return $skip;
        }
        $attachment_id = self::attachment_id_for_image(is_string($src) ? $src : '', $tag);
        return $attachment_id > 0 && self::carries_provenance($attachment_id) ? true : $skip;
    }

    /**
     * Answer a CDN's image_downsize override so core keeps the signed original.
     *
     * @param mixed $override Incoming vendor decision.
     * @param mixed $args     Vendor payload carrying image, attachment_id, size.
     * @return mixed
     */
    public static function override_signed_image_downsize($override, $args = [])
    {
        if (! self::original_only_enabled()) {
            return $override;
        }
        $attachment_id = is_array($args) && isset($args['attachment_id']) ? (int) $args['attachment_id'] : 0;
        return $attachment_id > 0 && self::carries_provenance($attachment_id) ? true : $override;
    }

    /**
     * Answer a CDN's per-URL skip filter for a signed attachment.
     *
     * @param mixed $skip Incoming vendor decision.
     * @param mixed $url  URL the CDN is about to rewrite.
     * @return mixed
     */
    public static function skip_signed_image_url($skip, $url = '')
    {
        if (! self::original_only_enabled()) {
            return $skip;
        }
        $attachment_id = self::attachment_id_for_image(is_string($url) ? $url : '');
        return $attachment_id > 0 && self::carries_provenance($attachment_id) ? true : $skip;
    }

    /**
     * Resolve the attachment a CDN candidate belongs to.
     *
     * The markup id is read first because it is free; a URL costs one lookup
     * per distinct URL per request, which is what the saved-markup rewrite
     * already spends. A CDN asks about the same image many times in a page:
     * once for the tag, once per srcset candidate, again for the featured
     * image, so the answer is memoised.
     *
     * @param string|array|null $tag Image markup, or a srcset source array.
     */
    private static function attachment_id_for_image(string $src, $tag = null): int
    {
        if (is_string($tag) && '' !== $tag) {
            $attachment_id = self::markup_attachment_id($tag);
            if ($attachment_id > 0) {
                return $attachment_id;
            }
        }
        return self::attachment_id_from_url($src);
    }

    /**
     * Resolve one URL to its attachment, at most one lookup per request.
     *
     * The key is a normalized form of the URL, never the URL handed back to
     * the vendor: a CDN asks about the same file as an absolute URL, as the
     * protocol-relative form Easy IO builds for CSS background images, and
     * as the root-relative form Optimole still carries when it reads its
     * exclusion filter. All three are one image and one lookup.
     */
    private static function attachment_id_from_url(string $url): int
    {
        if ('' === $url) {
            return 0;
        }
        $clean_url = (string) preg_replace(
            '/-\d+x\d+(\.\w+)$/',
            '$1',
            (string) strtok(html_entity_decode($url, ENT_QUOTES, 'UTF-8'), '?#')
        );
        $clean_url = self::absolute_media_url($clean_url);
        if ('' === $clean_url) {
            return 0;
        }
        if (array_key_exists($clean_url, self::$url_attachment_ids)) {
            return self::$url_attachment_ids[$clean_url];
        }

        if (function_exists('wpcom_vip_attachment_url_to_postid')) {
            $attachment_id = (int) wpcom_vip_attachment_url_to_postid($clean_url);
        } elseif (function_exists('attachment_url_to_postid')) {
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.attachment_url_to_postid_attachment_url_to_postid -- non-VIP fallback; one memoized lookup per distinct URL per request.
            $attachment_id = (int) attachment_url_to_postid($clean_url);
        } else {
            $attachment_id = 0;
        }
        return self::$url_attachment_ids[$clean_url] = max(0, $attachment_id);
    }

    /**
     * Give a relative media URL this site's own origin, for lookup only.
     */
    private static function absolute_media_url(string $url): string
    {
        if (! str_starts_with($url, '/')) {
            return $url;
        }
        $origin = self::site_origin();
        if ('' === $origin) {
            return $url;
        }
        if (str_starts_with($url, '//')) {
            $scheme = wp_parse_url($origin, PHP_URL_SCHEME);
            return is_string($scheme) && '' !== $scheme ? $scheme . ':' . $url : $url;
        }
        return $origin . $url;
    }

    private static function site_origin(): string
    {
        if (! function_exists('home_url') || ! function_exists('wp_parse_url')) {
            return '';
        }
        $home = (string) home_url('/');
        $scheme = wp_parse_url($home, PHP_URL_SCHEME);
        $host = wp_parse_url($home, PHP_URL_HOST);
        $port = wp_parse_url($home, PHP_URL_PORT);
        if (! is_string($scheme) || '' === $scheme || ! is_string($host) || '' === $host) {
            return '';
        }
        return $scheme . '://' . $host . (is_int($port) ? ':' . $port : '');
    }


    /**
     * Purge both VIP cache keys after a verified byte write.
     * Non-VIP hosts need no edge purge and retain their existing behavior.
     *
     * @return true|WP_Error
     * @param callable|null $persist fn(string $key, mixed $value, bool $delete): bool
     *                               Lease-owned callers supply atomic metadata projection.
     */
    public static function purge_after_verified_write(int $attachment_id, ?callable $persist = null)
    {
        if (! self::is_vip()) {
            foreach ([self::DELIVERY_META, self::CANONICAL_PURGE_META, self::ORIGINAL_PURGE_META] as $key) {
                if (! self::persist_delivery_meta($attachment_id, $key, null, true, $persist)) {
                    return new WP_Error('media_delivery_commit_failed', __('Public delivery metadata could not be saved.', 'encypher-provenance'));
                }
            }
            if (! self::mark_verified_eligible($attachment_id, $persist)) {
                return new WP_Error('media_delivery_commit_failed', __('Public delivery metadata could not be saved.', 'encypher-provenance'));
            }
            return true;
        }

        $url = wp_get_attachment_url($attachment_id);
        if (! is_string($url) || '' === $url || ! function_exists('wpcom_vip_purge_edge_cache_for_url')) {
            return self::record_purge_failure($attachment_id, $persist);
        }

        $canonical_url = substr($url, 0, strcspn($url, '?#'));
        $original_url = $canonical_url . '?original';
        if (! self::persist_delivery_meta($attachment_id, self::DELIVERY_META, 'signed_local_pending_purge', false, $persist)) {
            return new WP_Error('media_delivery_commit_failed', __('Public delivery metadata could not be saved.', 'encypher-provenance'));
        }
        $canonical_result = wpcom_vip_purge_edge_cache_for_url($canonical_url);
        if (! self::record_purge_target($attachment_id, self::CANONICAL_PURGE_META, $canonical_url, false !== $canonical_result, $persist)) {
            return new WP_Error('media_delivery_commit_failed', __('Public delivery metadata could not be saved.', 'encypher-provenance'));
        }
        $original_result = wpcom_vip_purge_edge_cache_for_url($original_url);
        if (! self::record_purge_target($attachment_id, self::ORIGINAL_PURGE_META, $original_url, false !== $original_result, $persist)) {
            return new WP_Error('media_delivery_commit_failed', __('Public delivery metadata could not be saved.', 'encypher-provenance'));
        }

        if (false === $canonical_result || false === $original_result) {
            return self::record_purge_failure($attachment_id, $persist);
        }

        if (! self::persist_delivery_meta($attachment_id, self::DELIVERY_META, 'purge_accepted', false, $persist)) {
            return new WP_Error('media_delivery_commit_failed', __('Public delivery metadata could not be saved.', 'encypher-provenance'));
        }
        $last_error = get_post_meta($attachment_id, '_encypher_last_sign_error', true);
        if (is_array($last_error) && self::PURGE_ERROR === ($last_error['code'] ?? '')) {
            if (! self::persist_delivery_meta($attachment_id, '_encypher_last_sign_error', null, true, $persist)) {
                return new WP_Error('media_delivery_commit_failed', __('Public delivery metadata could not be saved.', 'encypher-provenance'));
            }
        }
        if (! self::mark_verified_eligible($attachment_id, $persist)) {
            return new WP_Error('media_delivery_commit_failed', __('Public delivery metadata could not be saved.', 'encypher-provenance'));
        }
        return true;
    }

    /**
     * Retry one attachment purge. The caller owns nonce and capability checks;
     * this adapter supplies per-attachment throttling and the same target rules.
     *
     * @return true|WP_Error
     */
    public static function retry_purge(int $attachment_id)
    {
        $last_error = get_post_meta($attachment_id, '_encypher_last_sign_error', true);
        $delivery_state = (string) get_post_meta($attachment_id, self::DELIVERY_META, true);
        if ('purge_failed' !== $delivery_state || ! is_array($last_error) || self::PURGE_ERROR !== ($last_error['code'] ?? '')) {
            return new WP_Error(
                'purge_retry_not_failed',
                __('No failed media purge is pending for this attachment.', 'encypher-provenance')
            );
        }

        $transient = 'encypher_vip_purge_retry_' . $attachment_id;
        if (get_transient($transient)) {
            return new WP_Error(
                'purge_retry_limited',
                __('Public delivery was checked recently. Wait a moment, then try again.', 'encypher-provenance')
            );
        }
        set_transient($transient, 1, self::RETRY_TTL);
        return self::purge_after_verified_write($attachment_id);
    }

    private static function is_vip(): bool
    {
        $detected = defined('WPCOM_IS_VIP_ENV') || function_exists('wpcom_vip_purge_edge_cache_for_url');
        return function_exists('apply_filters')
            ? (bool) apply_filters('encypher_wordpress_vip_media', $detected)
            : $detected;
    }
    private static function record_purge_target(int $attachment_id, string $meta_key, string $url, bool $accepted, ?callable $persist = null): bool
    {
        return self::persist_delivery_meta($attachment_id, $meta_key, [
            'url' => $url,
            'status' => $accepted ? 'accepted' : 'failed',
            'checked_at' => time(),
        ], false, $persist);
    }


    private static function record_purge_failure(int $attachment_id, ?callable $persist = null): WP_Error
    {
        $message = __('Signed bytes were saved, but WordPress VIP did not accept the edge-cache purge. Retry public delivery.', 'encypher-provenance');
        if (! self::persist_delivery_meta($attachment_id, self::DELIVERY_META, 'purge_failed', false, $persist)
            || ! self::persist_delivery_meta($attachment_id, '_encypher_last_sign_error', [
                'code' => self::PURGE_ERROR,
                'message' => $message,
                'time' => time(),
            ], false, $persist)
        ) {
            return new WP_Error('media_delivery_commit_failed', __('Public delivery metadata could not be saved.', 'encypher-provenance'));
        }
        if (null === $persist && class_exists(ErrorLog::class)) {
            ErrorLog::record_failure($attachment_id, self::PURGE_ERROR, $message, 'public_delivery_purge');
        }
        self::forget_eligibility($attachment_id);
        return new WP_Error(self::PURGE_ERROR, $message);
    }

    /** Default callers retain core metadata behavior; lease owners supply their checked writer. */
    private static function persist_delivery_meta(
        int $attachment_id,
        string $key,
        $value,
        bool $delete,
        ?callable $persist
    ): bool {
        if (null !== $persist) {
            return (bool) $persist($key, $value, $delete);
        }
        if ($delete) {
            delete_post_meta($attachment_id, $key);
        } else {
            update_post_meta($attachment_id, $key, $value);
        }
        return true;
    }
}

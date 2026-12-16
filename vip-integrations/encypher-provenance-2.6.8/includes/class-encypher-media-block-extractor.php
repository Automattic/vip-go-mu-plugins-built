<?php
/**
 * Extracts media items from WordPress post content for composite C2PA signing.
 *
 * Parses Gutenberg block HTML and classic editor HTML to find all inline images,
 * audio, and video. Returns structured media descriptors with local file paths,
 * MIME types, and positions suitable for building a RichArticleSignRequest.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

class MediaBlockExtractor
{
    /**
     * Maximum counts per media type (matching RichArticleSignRequest schema limits).
     */
    private const MAX_IMAGES = 20;
    private const MAX_AUDIOS = 10;
    private const MAX_VIDEOS = 5;

    /**
     * Maximum file sizes per media type (matching API validation).
     */
    private const MAX_IMAGE_BYTES = 10_485_760;   // 10 MB
    private const MAX_AUDIO_BYTES = 52_428_800;   // 50 MB
    private const MAX_VIDEO_BYTES = 104_857_600;  // 100 MB

    /**
     * Supported MIME types per media category.
     */
    private const IMAGE_MIME_TYPES = [
        'image/jpeg', 'image/jpg', 'image/png', 'image/webp', 'image/tiff',
        'image/avif', 'image/heic', 'image/heif', 'image/heic-sequence',
        'image/heif-sequence', 'image/x-adobe-dng', 'image/gif', 'image/jxl',
    ];

    private const AUDIO_MIME_TYPES = [
        'audio/wav', 'audio/x-wav', 'audio/mpeg', 'audio/mp3',
        'audio/mp4', 'audio/x-m4a', 'audio/aac', 'audio/x-aiff',
    ];

    private const VIDEO_MIME_TYPES = [
        'video/mp4', 'video/quicktime', 'video/x-msvideo', 'video/x-m4v',
    ];

    /** @var int Running position counter for DOM-order assignment. */
    private int $position = 0;

    /** @var array<int, bool> Track seen attachment IDs to avoid duplicates. */
    private array $seen_attachments = [];

    /** @var array<string, int> Per-extraction memo of resolved media URL -> attachment id. */
    private array $url_to_id_cache = [];
    /** Whether signing-time API size limits apply to returned descriptors. */
    private bool $enforce_size_limits = true;

    /**
     * Attributes of every core File block the last extraction walked, in
     * document order. File blocks are visible publication assets outside the
     * image/audio/video contract, and coverage reports them as explicit
     * exclusions. They come from the same single parse as the media, so
     * nothing parses the content twice.
     *
     * @var array<int,array<string,mixed>>
     */
    private array $file_block_attributes = [];


    /**
     * Extract all media items from a WordPress post.
     *
     * Returns an array of media descriptors sorted by position (DOM order).
     * The featured image (if any) is included at position 0.
     *
     * @param string $post_content           The raw post_content HTML (with Gutenberg block comments).
     * @param int    $post_id                The WordPress post ID.
     * @param bool   $include_featured_image Whether to include the featured image.
     * @param bool   $enforce_size_limits    Whether to apply signing-request byte limits.
     * @return array<int, array{
     *   attachment_id: int,
     *   file_path: string,
     *   filename: string,
     *   mime_type: string,
     *   media_type: string,
     *   position: int,
     *   alt_text: string,
     *   source_block: string,
     *   file_size: int
     * }>
     */
    public function extract_media_from_content(
        string $post_content,
        int $post_id,
        bool $include_featured_image = true,
        bool $enforce_size_limits = true
    ): array {
        $this->position = 0;
        $this->seen_attachments = [];
        $this->enforce_size_limits = $enforce_size_limits;
        $items = [];

        // 1. Featured image first (position 0), when site behavior enables it.
        if ($include_featured_image) {
            $featured = $this->extract_featured_image($post_id);
            if ($featured !== null) {
                $items[] = $featured;
            }
        }

        // 2. One parse of the content decides everything below it.
        $blocks = parse_blocks($post_content);
        $this->file_block_attributes = [];
        $items = array_merge($items, $this->extract_from_block_tree($blocks));

        // 3. Classic editor HTML is what the parser could not attribute to a
        //    block: the freeform runs between blocks, and the whole document
        //    when it carries no blocks at all. Taking it from the parse rather
        //    than from the string is what keeps a block's own markup out of
        //    this pass, and it holds for shapes a regex cannot strip, such as
        //    an attributed self-closing block.
        $classic_html = '';
        foreach ($blocks as $block) {
            if (is_array($block) && null === ($block['blockName'] ?? null)) {
                $classic_html .= (string) ($block['innerHTML'] ?? '');
            }
        }
        $items = array_merge($items, $this->extract_from_classic_html($classic_html));

        // 4. Enforce per-type count limits.
        $items = $this->enforce_limits($items);

        // 5. Sort by position for deterministic ingredient ordering.
        usort($items, fn($a, $b) => $a['position'] <=> $b['position']);

        return $items;
    }

    // =========================================================================
    // Featured image
    // =========================================================================

    /**
     * Extract the featured image (thumbnail) for a post.
     */
    private function extract_featured_image(int $post_id): ?array
    {
        $thumbnail_id = get_post_thumbnail_id($post_id);
        if (! $thumbnail_id) {
            return null;
        }

        $descriptor = $this->build_descriptor_from_attachment(
            (int) $thumbnail_id,
            'featured_image',
            ''
        );

        return $descriptor;
    }

    // =========================================================================
    // Gutenberg block parsing
    // =========================================================================

    /**
     * Attributes of every core File block in the content last extracted.
     *
     * @return array<int,array<string,mixed>>
     */
    public function file_block_attributes(): array
    {
        return $this->file_block_attributes;
    }


    /**
     * Walk parsed blocks in document order, descending into inner blocks so
     * media inside group, columns, gallery and other container blocks is
     * found at any depth.
     *
     * @param array<int,mixed> $blocks
     * @return array<int,array<string,mixed>>
     */
    private function extract_from_block_tree(array $blocks): array
    {
        $items = [];

        foreach ($blocks as $block) {
            if (! is_array($block)) {
                continue;
            }
            $block_name = isset($block['blockName']) ? (string) $block['blockName'] : '';
            $attrs = isset($block['attrs']) && is_array($block['attrs']) ? $block['attrs'] : [];
            $inner_html = isset($block['innerHTML']) ? (string) $block['innerHTML'] : '';
            $inner_blocks = isset($block['innerBlocks']) && is_array($block['innerBlocks'])
                ? $block['innerBlocks']
                : [];

            // parse_blocks() reports core blocks as `core/<name>`; the
            // descriptors keep the `wp:<name>` form the serialized comment
            // uses, which is what every consumer of source_block reads.
            $block_type = str_starts_with($block_name, 'core/')
                ? substr($block_name, strlen('core/'))
                : $block_name;

            switch ($block_type) {
                case 'image':
                    $item = $this->parse_image_block($attrs, $inner_html);
                    if ($item !== null) {
                        $items[] = $item;
                    }
                    break;

                case 'gallery':
                    $items = array_merge($items, $this->parse_gallery_block($attrs, $inner_blocks));
                    break;

                case 'audio':
                    $item = $this->parse_audio_block($attrs, $inner_html);
                    if ($item !== null) {
                        $items[] = $item;
                    }
                    break;

                case 'video':
                    $item = $this->parse_video_block($attrs, $inner_html);
                    if ($item !== null) {
                        $items[] = $item;
                    }
                    break;

                case 'media-text':
                    $item = $this->parse_media_text_block($attrs, $inner_html);
                    if ($item !== null) {
                        $items[] = $item;
                    }
                    break;

                case 'cover':
                    $item = $this->parse_cover_block($attrs);
                    if ($item !== null) {
                        $items[] = $item;
                    }
                    break;

                case 'file':
                    // Outside the image/audio/video contract, but a visible
                    // publication asset: coverage reports it as an explicit
                    // exclusion rather than letting it vanish.
                    $this->file_block_attributes[] = $attrs;
                    break;
            }

            if ([] !== $inner_blocks) {
                $items = array_merge($items, $this->extract_from_block_tree($inner_blocks));
            }
        }

        return $items;
    }

    /**
     * Parse a wp:image block.
     */
    private function parse_image_block(array $attrs, string $inner_html): ?array
    {
        $attachment_id = $attrs['id'] ?? 0;
        $alt_text = '';
        $rendered_url = '';

        // Extract alt and src from the same block as the attachment id. Keeping
        // this URL in the descriptor lets public verification bind both values
        // to one rendered media element rather than matching them anywhere in
        // the post.
        if (preg_match('/<img\s[^>]*\balt=["\']([^"\']*)["\'][^>]*>/i', $inner_html, $m)) {
            $alt_text = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        }
        if (preg_match('/<img\b[^>]*>/i', $inner_html, $m)) {
            $rendered_url = self::media_url_from_tag($m[0]);
            if (! $attachment_id && '' !== $rendered_url) {
                $attachment_id = $this->url_to_attachment_id($rendered_url, $m[0]);
            }
        }

        if (! $attachment_id) {
            return null;
        }

        return $this->build_descriptor_from_attachment(
            (int) $attachment_id,
            'wp:image',
            $alt_text,
            $rendered_url
        );
    }

    /**
     * Parse a wp:gallery block.
     *
     * Modern galleries (WP 5.9+) use nested wp:image blocks, which the tree
     * walk reaches on its own; each image keeps its own wp:image source.
     * Legacy galleries store attachment IDs in the gallery attrs.
     *
     * @param array<string,mixed> $attrs
     * @param array<int,mixed>    $inner_blocks
     * @return array<int,array<string,mixed>>
     */
    private function parse_gallery_block(array $attrs, array $inner_blocks): array
    {
        $items = [];

        foreach ($inner_blocks as $inner_block) {
            if (is_array($inner_block) && 'core/image' === ($inner_block['blockName'] ?? '')) {
                return $items;
            }
        }

        // Legacy format: ids array in gallery attributes.
        $ids = $attrs['ids'] ?? [];
        if (is_array($ids)) {
            foreach ($ids as $attachment_id) {
                if (! $attachment_id) {
                    continue;
                }
                $descriptor = $this->build_descriptor_from_attachment(
                    (int) $attachment_id,
                    'wp:gallery',
                    ''
                );
                if ($descriptor !== null) {
                    $items[] = $descriptor;
                }
            }
        }

        return $items;
    }

    /**
     * Parse a wp:audio block.
     */
    private function parse_audio_block(array $attrs, string $inner_html): ?array
    {
        $attachment_id = $attrs['id'] ?? 0;
        $rendered_url = '';

        if (preg_match('/<audio\b[^>]*\bsrc=["\']([^"\']+)["\'][^>]*>/i', $inner_html, $m)) {
            $rendered_url = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        } elseif (preg_match('/<source\b[^>]*\bsrc=["\']([^"\']+)["\'][^>]*>/i', $inner_html, $m)) {
            $rendered_url = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        }
        if (! $attachment_id && '' !== $rendered_url) {
            $attachment_id = $this->url_to_attachment_id($rendered_url);
        }
        if (! $attachment_id) {
            return null;
        }

        return $this->build_descriptor_from_attachment(
            (int) $attachment_id,
            'wp:audio',
            '',
            $rendered_url
        );
    }

    /**
     * Parse a wp:video block.
     */
    private function parse_video_block(array $attrs, string $inner_html): ?array
    {
        $attachment_id = $attrs['id'] ?? 0;
        $rendered_url = '';

        if (preg_match('/<video\b[^>]*\bsrc=["\']([^"\']+)["\'][^>]*>/i', $inner_html, $m)) {
            $rendered_url = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        } elseif (preg_match('/<source\b[^>]*\bsrc=["\']([^"\']+)["\'][^>]*>/i', $inner_html, $m)) {
            $rendered_url = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        }
        if (! $attachment_id && '' !== $rendered_url) {
            $attachment_id = $this->url_to_attachment_id($rendered_url);
        }
        if (! $attachment_id) {
            return null;
        }

        return $this->build_descriptor_from_attachment(
            (int) $attachment_id,
            'wp:video',
            '',
            $rendered_url
        );
    }

    /**
     * Parse a wp:media-text block (side-by-side media + text layout).
     */
    private function parse_media_text_block(array $attrs, string $inner_html): ?array
    {
        $attachment_id = $attrs['mediaId'] ?? 0;
        if (! $attachment_id) {
            return null;
        }

        $rendered_url = isset($attrs['mediaUrl']) ? (string) $attrs['mediaUrl'] : '';
        if (
            '' === $rendered_url
            && preg_match('/<(?:img|video|audio|source)\b[^>]*\bsrc=["\']([^"\']+)["\'][^>]*>/i', $inner_html, $m)
        ) {
            $rendered_url = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        }

        return $this->build_descriptor_from_attachment(
            (int) $attachment_id,
            'wp:media-text',
            '',
            $rendered_url
        );
    }

    /**
     * Parse a wp:cover block (background image or video).
     */
    private function parse_cover_block(array $attrs): ?array
    {
        $attachment_id = $attrs['id'] ?? 0;
        if (! $attachment_id) {
            return null;
        }

        return $this->build_descriptor_from_attachment(
            (int) $attachment_id,
            'wp:cover',
            '',
            isset($attrs['url']) ? (string) $attrs['url'] : ''
        );
    }

    // =========================================================================
    // Classic editor HTML parsing
    // =========================================================================

    /**
     * Extract media from classic editor HTML.
     *
     * The caller passes only the freeform runs the block parser could not
     * attribute to a block, so a block's own markup never reaches here and
     * nothing is counted twice. This used to strip block regions with a
     * regex, which an attributed self-closing block defeated: `<!-- wp:block
     * {"ref":12} /-->` matched the opener pattern, and the strip then ate
     * everything up to the next closing comment, taking any freeform image
     * between them with it.
     */
    private function extract_from_classic_html(string $content): array
    {
        $items = [];

        // Images: standard, lazy-loaded, picture-contained, and theme-wrapped.
        if (preg_match_all('/<img\b[^>]*>/i', $content, $matches)) {
            foreach ($matches[0] as $full_tag) {
                $src = self::media_url_from_tag($full_tag);
                if ('' === $src) {
                    continue;
                }
                $attachment_id = $this->url_to_attachment_id($src, $full_tag);
                if (! $attachment_id) {
                    continue;
                }

                $alt_text = '';
                if (preg_match('/\balt=["\']([^"\']*)["\']/', $full_tag, $am)) {
                    $alt_text = html_entity_decode($am[1], ENT_QUOTES, 'UTF-8');
                }

                $descriptor = $this->build_descriptor_from_attachment(
                    $attachment_id,
                    'classic_img',
                    $alt_text,
                    $src
                );
                if ($descriptor !== null) {
                    $items[] = $descriptor;
                }
            }
        }

        // Audio: <audio src="..."> or <audio><source src="..."></audio>
        if (preg_match_all('/<audio\b([^>]*)>(.*?)<\/audio>/is', $content, $matches)) {
            foreach ($matches[0] as $idx => $full_tag) {
                $src = '';
                if (preg_match('/\b(?:data-src|data-lazy-src|src)=["\']([^"\']+)["\']/', $matches[1][$idx], $sm)) {
                    $src = $sm[1];
                }
                if (! $src && preg_match('/<source\b[^>]*\b(?:data-src|data-lazy-src|src)=["\']([^"\']+)["\']/', $matches[2][$idx], $sm)) {
                    $src = $sm[1];
                }
                if (! $src) {
                    continue;
                }
                $attachment_id = $this->url_to_attachment_id($src);
                if (! $attachment_id) {
                    continue;
                }
                $descriptor = $this->build_descriptor_from_attachment($attachment_id, 'classic_audio', '', $src);
                if ($descriptor !== null) {
                    $items[] = $descriptor;
                }
            }
        }

        // Video: <video src="..."> or <video><source src="..."></video>
        if (preg_match_all('/<video\b([^>]*)>(.*?)<\/video>/is', $content, $matches)) {
            foreach ($matches[0] as $idx => $full_tag) {
                $src = '';
                if (preg_match('/\b(?:data-src|data-lazy-src|src)=["\']([^"\']+)["\']/', $matches[1][$idx], $sm)) {
                    $src = $sm[1];
                }
                if (! $src && preg_match('/<source\b[^>]*\b(?:data-src|data-lazy-src|src)=["\']([^"\']+)["\']/', $matches[2][$idx], $sm)) {
                    $src = $sm[1];
                }
                if (! $src) {
                    continue;
                }
                $attachment_id = $this->url_to_attachment_id($src);
                if (! $attachment_id) {
                    continue;
                }
                $descriptor = $this->build_descriptor_from_attachment($attachment_id, 'classic_video', '', $src);
                if ($descriptor !== null) {
                    $items[] = $descriptor;
                }
            }
        }

        return $items;
    }

    private static function media_url_from_tag(string $tag): string
    {
        foreach (['data-src', 'data-lazy-src', 'src'] as $attribute) {
            if (preg_match('/\b' . preg_quote($attribute, '/') . '=["\']([^"\']+)["\']/', $tag, $match)) {
                $url = html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
                if ('' !== $url && ! str_starts_with($url, 'data:') && ! str_starts_with($url, 'blob:')) {
                    return $url;
                }
            }
        }
        return '';
    }

    // =========================================================================
    // Descriptor builder
    // =========================================================================

    /**
     * Build a media descriptor from a WordPress attachment ID.
     *
     * Returns null if the attachment is invalid, missing on disk, has an
     * unsupported MIME type, or exceeds the size limit for its media type.
     */
    private function build_descriptor_from_attachment(int $attachment_id, string $source_block, string $alt_text, string $rendered_url = ''): ?array
    {
        // Skip duplicates (same attachment referenced multiple times).
        if (isset($this->seen_attachments[$attachment_id])) {
            return null;
        }

        $file_path = get_attached_file($attachment_id);
        if (! $file_path) {
            return null;
        }

        $mime_type = get_post_mime_type($attachment_id);
        if (! $mime_type) {
            return null;
        }
        $mime_lower = strtolower($mime_type);

        // Classify media type and validate MIME + size.
        $media_type = $this->classify_media_type($mime_lower);
        if ($media_type === null) {
            return null;
        }

        // One stat, not two: a missing file answers false here exactly as a
        // separate existence check would, so an offloaded or empty file stays
        // out of the inventory. The MIME questions above are post meta and
        // settle most rejections without touching the filesystem at all.
        //
        // PHP caches stat results per path for the request, and one request
        // extracts the same post more than once: the editor's status poll,
        // the coverage projection and the signing pass. A signing commit
        // rewrites these files in between, so a cached size would describe
        // the bytes before the commit, and a cached existence would keep a
        // deleted attachment in the inventory. Clear this path first.
        clearstatcache(true, $file_path);
        $file_size = @filesize($file_path); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Forbidden -- attachment-owned path from get_attached_file(); false refuses inventory, and suppression prevents missing/offloaded storage warnings exposing the path.
        if ($file_size === false || $file_size === 0) {
            return null;
        }

        $max_bytes = match ($media_type) {
            'image' => self::MAX_IMAGE_BYTES,
            'audio' => self::MAX_AUDIO_BYTES,
            'video' => self::MAX_VIDEO_BYTES,
        };
        if ($this->enforce_size_limits && $file_size > $max_bytes) {
            return null;
        }

        $this->seen_attachments[$attachment_id] = true;

        $descriptor = [
            'attachment_id' => $attachment_id,
            'file_path'     => $file_path,
            'filename'      => basename($file_path),
            'mime_type'     => $mime_lower,
            'media_type'    => $media_type,
            'position'      => $this->position++,
            'alt_text'      => $alt_text,
            'source_block'  => $source_block,
            'rendered_url'  => $rendered_url,
            'file_size'     => (int) $file_size,
        ];

        // Flag assets with existing C2PA provenance (detected on upload).
        if (get_post_meta($attachment_id, '_encypher_source_has_c2pa', true)) {
            $descriptor['has_existing_c2pa'] = true;
        }
        if (
            get_post_meta($attachment_id, '_encypher_source_c2pa_valid', true)
            && get_post_meta($attachment_id, '_encypher_source_c2pa_rights', true)
        ) {
            // The verified source manifest is the authority for this asset.
            // Rich signing keeps those terms inside the immutable ingredient
            // instead of applying the current post/site policy over them.
            $descriptor['preserve_source_rights'] = true;
        }

        return $descriptor;
    }

    /**
     * Classify a MIME type into 'image', 'audio', 'video', or null (unsupported).
     */
    private function classify_media_type(string $mime_lower): ?string
    {
        if (in_array($mime_lower, self::IMAGE_MIME_TYPES, true)) {
            return 'image';
        }
        if (in_array($mime_lower, self::AUDIO_MIME_TYPES, true)) {
            return 'audio';
        }
        if (in_array($mime_lower, self::VIDEO_MIME_TYPES, true)) {
            return 'video';
        }
        return null;
    }

    /**
     * Resolve a media URL to an attachment, preferring the id WordPress
     * already emits in image markup.
     *
     * The markup id is read first, every time: it is free, it is specific to
     * the tag in hand, and the same URL can appear with and without one.
     * Only the database lookup is memoised, and only for this extraction, so
     * a URL that resolved to nothing in one pass never decides what another
     * pass makes of a tag that carries an id.
     */
    private function url_to_attachment_id(string $url, string $tag = ''): int
    {
        if ('' === $url) {
            return 0;
        }
        if (
            '' !== $tag
            && preg_match(
                '/(?:\bwp-image-|data-(?:attachment-)?id=["\'])(\d+)/i',
                $tag,
                $match
            )
        ) {
            $id = (int) $match[1];
            if ($id > 0) {
                return $id;
            }
        }
        if (isset($this->url_to_id_cache[$url])) {
            return $this->url_to_id_cache[$url];
        }

        $clean_url = (string) strtok($url, '?#');
        $clean_url = (string) preg_replace('/-\d+x\d+(\.\w+)$/', '$1', $clean_url);
        if (function_exists('wpcom_vip_attachment_url_to_postid')) {
            $id = (int) wpcom_vip_attachment_url_to_postid($clean_url);
        } else {
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.attachment_url_to_postid_attachment_url_to_postid -- exactly one memoized fallback lookup per extraction when markup has no attachment id.
            $id = (int) attachment_url_to_postid($clean_url);
        }
        $this->url_to_id_cache[$url] = max(0, $id);
        return $this->url_to_id_cache[$url];
    }

    /**
     * Enforce per-type count limits by dropping excess items (lowest priority = highest position).
     */
    private function enforce_limits(array $items): array
    {
        $images = [];
        $audios = [];
        $videos = [];

        foreach ($items as $item) {
            switch ($item['media_type']) {
                case 'image':
                    $images[] = $item;
                    break;
                case 'audio':
                    $audios[] = $item;
                    break;
                case 'video':
                    $videos[] = $item;
                    break;
            }
        }

        // Keep only up to the max per type (items are already in position order).
        return array_merge(
            array_slice($images, 0, self::MAX_IMAGES),
            array_slice($audios, 0, self::MAX_AUDIOS),
            array_slice($videos, 0, self::MAX_VIDEOS)
        );
    }
}

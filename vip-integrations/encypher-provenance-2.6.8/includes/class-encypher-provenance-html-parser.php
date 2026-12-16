<?php
/**
 * Comprehensive HTML parser for WordPress content.
 *
 * Handles all WordPress block types and HTML elements for:
 * 1. Extracting plain text from HTML (for signing via the Enterprise API)
 * 2. Extracting text fragments with byte offsets (for embedding signed text back)
 * 3. Embedding signed text (with invisible VS markers) back into HTML text nodes
 * 4. Extracting text for verification (preserving VS markers)
 *
 * Mirrors the architecture of tools/encypher-cms-signing-kit/encypher_sign_html.py
 * but handles WordPress-specific block comments and all Gutenberg block types.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-encypher-logger.php';
require_once __DIR__ . '/class-encypher-variation-sequences.php';

class HtmlParser
{
    /** Bytes of signed text decoded at a time while embedding. */
    private const SIGNED_TEXT_CHUNK_BYTES = 8192;

    /**
     * The two signed micro-marker variants, by exact character length.
     *
     * `vs256_rs` is 44 codec-range variation selectors. `legacy_safe_rs` is
     * 112 base-6 zero-width characters (ZWNJ, ZWJ, CGJ, MVS, LRM, RLM), which
     * share no codepoint with the selector variant: a check that knows only
     * selectors is blind to every Word-safe signature.
     */
    public const MICRO_MARKER_VS256_CHARS = 44;
    public const MICRO_MARKER_LEGACY_SAFE_CHARS = 112;

    /**
     * The four magic bytes (239, 240, 241, 242) every selector marker opens
     * with, encoded the way the codec encodes a byte above 15. A fabricated
     * run of identical invisible characters does not carry them.
     */
    private const MICRO_VS256_MAGIC = "\u{E01DF}\u{E01E0}\u{E01E1}\u{E01E2}";

    /** The same magic as a regex body, for scanning. */
    private const MICRO_VS256_MAGIC_PATTERN = '\x{E01DF}\x{E01E0}\x{E01E1}\x{E01E2}';

    /** One codec-range variation selector. */
    private const MICRO_VS_CHAR = '[\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]';

    /** Any codec-range variation selector, or ZWNBSP. */
    private const ANY_SELECTOR_PATTERN = '/[\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}\x{FEFF}]/u';

    /**
     * A run of whitespace, excluding the Word-safe marker alphabet.
     *
     * PCRE still classes U+180E (Mongolian Vowel Separator) as whitespace, as
     * Unicode did before 6.3 reclassified it as a format character. It is one
     * of the six base-6 marker symbols, so collapsing it as whitespace deleted
     * part of every Word-safe marker that passed through this normalization.
     */
    private const WHITESPACE_RUN_PATTERN = '/(?:(?![\x{200C}\x{200D}\x{034F}\x{180E}\x{200E}\x{200F}])\s)+/u';

    /**
     * The whitespace a run of HTML text collapses into one space.
     *
     * extract_text() collapses spaces and tabs and splits on newlines, and
     * leaves every other Unicode space alone, so a non-breaking space is part
     * of the canonical text. Anything that reads a text node back for the
     * hashed string must collapse exactly this set and no more.
     */
    private const COLLAPSIBLE_WS_PATTERN = '/[ \t\r\n\f\x0B]/';

    /**
     * One text node split into leading whitespace, visible core, and trailing
     * whitespace. The marker alphabet is excluded from both edges for the
     * reason WHITESPACE_RUN_PATTERN gives.
     */
    private const EDGE_WHITESPACE_PATTERN = '/\A((?:(?![\x{200C}\x{200D}\x{034F}\x{180E}\x{200E}\x{200F}])\s)*)(.*?)((?:(?![\x{200C}\x{200D}\x{034F}\x{180E}\x{200E}\x{200F}])\s)*)\z/su';

    /**
     * The containers whose contents are not visible article text, as one
     * pattern shared by fragment discovery and gap reading.
     */
    private const SKIPPED_CONTAINER_PATTERN = '/^<(script|style|noscript|svg|math|iframe|object|template|textarea|title|video|audio|canvas|select|button|map)(?=[\s\/>])/i';

    /** One base-6 zero-width character of the Word-safe alphabet. */
    private const MICRO_LEGACY_SAFE_CHAR = '[\x{200C}\x{200D}\x{034F}\x{180E}\x{200E}\x{200F}]';

    /**
     * LRM and RLM are absent from the older base-4 alphabet, so a Word-safe
     * marker must carry at least one of them. Without this a run of plain
     * joiners would read as a signature.
     */
    private const MICRO_LEGACY_SAFE_WITNESS = '[\x{200E}\x{200F}]';

    // =========================================================================
    // HTML element classification (matches Python CMS kit + WordPress extras)
    // =========================================================================

    /**
     * Block-level elements that introduce paragraph/line breaks in extracted text.
     * Comprehensive list covering HTML5 spec + WordPress Gutenberg output.
     */
    private const BLOCK_ELEMENTS = [
        // Sectioning
        'address', 'article', 'aside', 'body', 'footer', 'header', 'main',
        'nav', 'section',
        // Heading
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hgroup',
        // Flow / grouping
        'blockquote', 'dd', 'details', 'dialog', 'div', 'dl', 'dt',
        'fieldset', 'figcaption', 'figure', 'form', 'hr', 'legend',
        'menu', 'ol', 'p', 'pre', 'search', 'summary', 'ul',
        // List items
        'li',
        // Table
        'caption', 'col', 'colgroup', 'table', 'thead', 'tbody', 'tfoot',
        'tr', 'td', 'th',
        // Line break (treated as block boundary)
        'br',
    ];

    /**
     * Elements whose content is never visible text and should be skipped entirely.
     *
     * Note: 'img', 'picture' are intentionally NOT in this list. Image blocks
     * are now processed for CDN provenance — their src attributes are used by
     * the CDN provenance pipeline to register and track signed image variants.
     */
    private const SKIP_ELEMENTS = [
        'script', 'style', 'noscript', 'svg', 'math', 'video', 'audio',
        'canvas', 'iframe', 'object', 'embed', 'source', 'track',
        'template', 'input', 'select', 'textarea', 'button',
        'map', 'area', 'link', 'meta', 'base', 'head', 'title',
    ];

    /**
     * WordPress block types whose rendered output is not part of the canonical
     * article text. Media wrapper blocks are intentionally excluded here:
     * extract_text() skips the binary/player elements themselves via
     * SKIP_ELEMENTS, but captions and nested editorial copy remain visible text
     * and must be signed so embed_signed_text() can align every fragment.
     */
    public const WP_SKIP_BLOCKS = [
        'wp:file',
        'wp:cover',
        'wp:separator', 'wp:spacer', 'wp:more', 'wp:nextpage',
        'wp:buttons', 'wp:button',
        'wp:embed', 'wp:html', 'wp:shortcode', 'wp:archives',
        'wp:calendar', 'wp:categories', 'wp:latest-comments',
        'wp:latest-posts', 'wp:page-list', 'wp:rss', 'wp:search',
        'wp:social-links', 'wp:social-link', 'wp:tag-cloud',
        'wp:navigation', 'wp:navigation-link', 'wp:site-logo',
        'wp:site-title', 'wp:site-tagline', 'wp:query',
        'wp:post-template',
        'wp:post-navigation-link', 'wp:loginout',
        'wp:template-part', 'wp:pattern', 'wp:block',
        'wp:code',
    ];

    /**
     * WordPress block types that contain user-authored text.
     * These are processed normally for text extraction.
     */
    private const WP_TEXT_BLOCKS = [
        'wp:paragraph', 'wp:heading', 'wp:list', 'wp:list-item',
        'wp:quote', 'wp:pullquote', 'wp:verse', 'wp:preformatted',
        'wp:table', 'wp:freeform', 'wp:columns', 'wp:column',
        'wp:group', 'wp:details',
    ];

    // =========================================================================
    // Unicode Variation Selector helpers
    // =========================================================================

    /**
     * Check if a character is a Unicode Variation Selector or ZWNBSP (U+FEFF).
     */
    public function is_vs_char(string $ch): bool
    {
        $cp = mb_ord($ch, 'UTF-8');
        if ($cp === false) {
            return false;
        }
        return ($cp >= 0xFE00 && $cp <= 0xFE0F)
            || ($cp >= 0xE0100 && $cp <= 0xE01EF)
            || $cp === 0xFEFF;
    }

    /**
     * Whether a character belongs to the Word-safe base-6 marker alphabet.
     *
     * Membership alone means nothing: ZWJ and ZWNJ are ordinary text in emoji
     * sequences and Indic scripts. This is only a cheap gate before asking
     * whether a whole well-framed marker starts here.
     */
    public function is_legacy_safe_char(string $ch): bool
    {
        return 1 === preg_match('/\A' . self::MICRO_LEGACY_SAFE_CHAR . '\z/u', $ch);
    }

    /**
     * Check if a character is a VS char or any whitespace (including NBSP).
     */
    public function is_vs_or_whitespace(string $ch): bool
    {
        if ($this->is_vs_char($ch)) {
            return true;
        }
        return in_array($ch, [' ', "\t", "\n", "\r", "\xC2\xA0"], true);
    }

    // =========================================================================
    // 1. Extract plain text from HTML (for signing)
    // =========================================================================

    /**
     * Extract plain text from WordPress HTML post content.
     *
     * Strips WordPress block comments, HTML tags, and non-text blocks.
     * Preserves paragraph structure as spaces (matching the API's signing
     * pipeline which joins segments with spaces).
     *
     * Uses DOMDocument for correct handling of nested inline elements,
     * HTML entities, and complex block structures.
     *
     * @param string $html WordPress post_content HTML
     * @return string Plain text suitable for the /sign API
     */
    public function extract_text(string $html): string
    {
        // Phase 1: Strip WordPress block comments for non-text blocks
        $html = $this->strip_non_text_wp_blocks($html);

        // Phase 2: Strip remaining WP block comments (text blocks keep their HTML)
        $html = preg_replace('/<!--\s*\/?wp:\S.*?-->/s', '', $html) ?? $html;

        // Phase 3: Parse with DOMDocument for correct text extraction
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $wrapped = '<?xml encoding="UTF-8"><div>' . $html . '</div>';
        // Malformed post markup is expected here. Buffer libxml diagnostics
        // instead of raising PHP warnings, then restore the caller's mode.
        $previous_libxml_mode = libxml_use_internal_errors(true);
        try {
            $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            if (! $previous_libxml_mode) {
                libxml_clear_errors();
            }
            libxml_use_internal_errors($previous_libxml_mode);
        }

        if (! $dom->documentElement) {
            return trim(wp_strip_all_tags($html));
        }

        $chunks = [];
        // Stray closing tags can end the wrapper early. Its repaired siblings
        // are still authored article text, not a reason to truncate the claim.
        foreach ($dom->childNodes as $node) {
            $this->walk_dom_for_text($node, $chunks);
        }

        // Join chunks, collapse whitespace within lines, join paragraphs with spaces
        $raw = implode('', $chunks);
        $lines = explode("\n", $raw);
        $cleaned = [];
        foreach ($lines as $line) {
            $normalized = trim(preg_replace('/[ \t]+/', ' ', $line) ?? $line);
            if ('' !== $normalized) {
                $cleaned[] = $normalized;
            }
        }

        return implode(' ', $cleaned);
    }

    /**
     * Recursively walk DOM nodes collecting text content.
     *
     * Block elements insert newline boundaries. Skip elements are ignored.
     * Inline elements are traversed transparently.
     *
     * @param \DOMNode $node   Current DOM node
     * @param array    &$chunks Collected text chunks (modified in place)
     */
    private function walk_dom_for_text(\DOMNode $node, array &$chunks): void
    {
        if ($node instanceof \DOMText) {
            $text = $node->nodeValue;
            if ('' !== trim($text)) {
                $chunks[] = $text;
            } elseif ($text && $chunks && substr(end($chunks), -1) !== "\n") {
                // Preserve inter-element whitespace as a single space
                $chunks[] = ' ';
            }
            return;
        }

        if (!($node instanceof \DOMElement)) {
            return;
        }

        $tag = strtolower($node->tagName);

        if (in_array($tag, self::SKIP_ELEMENTS, true)) {
            return;
        }

        $is_block = in_array($tag, self::BLOCK_ELEMENTS, true);

        if ($is_block && $chunks && end($chunks) !== "\n") {
            $chunks[] = "\n";
        }

        foreach ($node->childNodes as $child) {
            $this->walk_dom_for_text($child, $chunks);
        }

        if ($is_block && $chunks && end($chunks) !== "\n") {
            $chunks[] = "\n";
        }
    }

    /**
     * Strip WordPress block comments and content for non-text blocks.
     *
     * Removes the entire block (opening comment + content + closing comment)
     * for blocks in WP_SKIP_BLOCKS. Text blocks are left intact.
     *
     * @param string $html WordPress post_content
     * @return string HTML with non-text blocks removed
     */
    private function strip_non_text_wp_blocks(string $html): string
    {
        foreach (self::WP_SKIP_BLOCKS as $block) {
            // Match <!-- wp:blockname ... --> ... <!-- /wp:blockname -->
            // The block name in comments doesn't have the wp: prefix in the closing tag
            $block_name = $block; // e.g. "wp:image"
            // Handle self-closing blocks: <!-- wp:image {...} /-->
            $html = preg_replace(
                '/<!--\s*' . preg_quote($block_name, '/') . '\b[^>]*?\/-->/s',
                '',
                $html
            ) ?? $html;
            // Handle paired blocks: <!-- wp:image --> ... <!-- /wp:image -->
            $html = preg_replace(
                '/<!--\s*' . preg_quote($block_name, '/') . '\b.*?-->.*?<!--\s*\/' . preg_quote($block_name, '/') . '\s*-->/s',
                '',
                $html
            ) ?? $html;
        }
        return $html;
    }


    /**
     * Return the byte offset after a skipped WordPress block, or null when the
     * comment does not open a block removed from the canonical text stream.
     */
    private function skipped_wp_block_end(string $html, string $comment, int $content_start): ?int
    {
        if (!preg_match('/^<!--\s*(wp:[^\s>\/]+)\b.*?-->\s*$/s', $comment, $m)) {
            return null;
        }

        $block = $m[1];
        if (!in_array($block, self::WP_SKIP_BLOCKS, true)) {
            return null;
        }

        if (preg_match('/\/\s*-->\s*$/s', $comment)) {
            return $content_start;
        }

        $close_pattern = '/<!--\s*\/' . preg_quote($block, '/') . '\s*-->/s';
        if (preg_match($close_pattern, $html, $close, PREG_OFFSET_CAPTURE, $content_start)) {
            return $close[0][1] + strlen($close[0][0]);
        }

        return null;
    }

    // =========================================================================
    // 2. Extract text fragments with byte offsets (for embedding)
    // =========================================================================

    /**
     * Extract text fragments from HTML with their byte offsets.
     *
     * Finds signable runs of text between HTML tags and comments, returning
     * each fragment's byte offset, byte length, and raw text content.
     * Skips content inside script/style/noscript tags and inside the same
     * WP_SKIP_BLOCKS that extract_text() removes. That invariant keeps the
     * signed visible-text stream and byte-level embedding fragments aligned.
     *
     * @param string $html HTML content
     * @return array List of [byte_offset, byte_length, raw_text] tuples
     */
    public function extract_fragments(string $html): array
    {
        $fragments = [];
        $len = strlen($html);
        $i = 0;

        while ($i < $len) {
            if ($html[$i] === '<') {
                // Comments, CDATA and the doctype are not text, and a
                // comment may open a WordPress block whose whole body is
                // outside the canonical text.
                if (substr($html, $i, 4) === '<!--') {
                    $end = strpos($html, '-->', $i + 4);
                    if ($end !== false) {
                        $comment = substr($html, $i, $end - $i + 3);
                        $skip_end = $this->skipped_wp_block_end($html, $comment, $end + 3);
                        $i = $skip_end ?? ($end + 3);
                    } else {
                        $i = $len;
                    }
                    continue;
                }
                if (0 === substr_compare($html, '<![CDATA[', $i, 9, true)) {
                    $end = strpos($html, ']]>', $i + 9);
                    $i = false === $end ? $len : $end + 3;
                    continue;
                }

                $tag_end = $this->tag_end_offset($html, $i);
                if ($tag_end === null) {
                    $i = $len;
                    continue;
                }

                // A container whose contents are not visible article text.
                // The list matches SKIP_ELEMENTS, so a fragment is never
                // offered for text the canonical stream leaves out: an oEmbed
                // iframe's provider copy, an <object> fallback, a <template>
                // body, and the raw-text elements whose contents are not
                // markup at all (script, style, textarea, title). Writing
                // into any of them would put visible characters, or literal
                // markup, in front of a reader.
                if (preg_match(self::SKIPPED_CONTAINER_PATTERN, substr($html, $i, min(16, $tag_end - $i + 1)), $tag_m)) {
                    $i = $this->raw_container_end($html, strtolower($tag_m[1]), $tag_end + 1);
                    continue;
                }

                $i = $tag_end + 1;
                continue;
            }

            // Text content — collect until next '<'
            $text_start = $i;
            while ($i < $len && $html[$i] !== '<') {
                $i++;
            }
            $text_len = $i - $text_start;
            $raw_text = substr($html, $text_start, $text_len);

            // Only include fragments with non-whitespace content
            if ('' !== trim($raw_text)) {
                $fragments[] = [$text_start, $text_len, $raw_text];
            }
        }

        return $fragments;
    }

    /**
     * Where one tag ends, honouring quoted attribute values.
     *
     * `<p title="a > b">` ends at the LAST angle bracket, not the one inside
     * the title. Ending at the first one made the attribute's tail look like
     * a text node, and writing signed text over it would have closed the
     * attribute and opened a new one: an attribute-injection hole with the
     * signed text as its payload.
     *
     * A quote opens a value only where HTML opens one: right after `=`, with
     * optional whitespace between. Anywhere else, as in `<p a"b>`, it is an
     * ordinary character and the tag ends where a browser ends it.
     *
     * @return int|null The offset of the closing '>', or null when the tag
     *                  never closes.
     */
    private function tag_end_offset(string $html, int $start): ?int
    {
        $len = strlen($html);
        $i = $start + 1;
        $quote = '';
        $after_equals = false;
        while ($i < $len) {
            $ch = $html[$i];
            if ('' !== $quote) {
                if ($ch === $quote) {
                    $quote = '';
                }
                $i++;
                continue;
            }
            if ($after_equals && ('"' === $ch || "'" === $ch)) {
                $quote = $ch;
                $after_equals = false;
                $i++;
                continue;
            }
            if ('>' === $ch) {
                return $i;
            }
            if ('=' === $ch) {
                $after_equals = true;
            } elseif (! ctype_space($ch)) {
                $after_equals = false;
            }
            $i++;
        }

        return null;
    }

    /**
     * Where a skipped container's contents end.
     *
     * The closing tag is matched as a tag, so `</textarea >` and a stray
     * `</scriptfoo>` are told apart, and an unclosed container swallows the
     * rest of the document rather than offering its contents as text.
     */
    private function raw_container_end(string $html, string $tag, int $from): int
    {
        $len = strlen($html);
        if (preg_match('#</' . preg_quote($tag, '#') . '\s*>#i', $html, $close, PREG_OFFSET_CAPTURE, $from)) {
            return (int) $close[0][1] + strlen($close[0][0]);
        }

        return $len;
    }

    // =========================================================================
    // 3. Embed signed text back into HTML
    // =========================================================================

    /**
     * Embed signed text (with invisible VS markers) back into HTML text nodes.
     *
     * Sign-time mode: every text fragment of the HTML must be part of the
     * signed text, in order, and reading the result back must return the
     * signed text exactly. Used on the stable render the signature covers.
     *
     * Uses a byte-level approach to avoid DOMDocument::saveHTML() mangling
     * invisible Unicode characters and stripping WordPress block comments.
     *
     * Algorithm:
     * 1. Extract text fragments from the HTML (byte offsets)
     * 2. For each fragment, decode entities and hold its edge whitespace aside
     * 3. Match the normalized core against the signed text sequentially
     * 4. Replace the raw HTML fragment with the signed chunk, between the
     *    fragment's own leading and trailing whitespace
     * 5. Apply replacements in reverse byte order to preserve offsets
     * 6. Read the result back and refuse to call it complete unless it
     *    returns the signed text exactly
     *
     * @param string $html   Original WordPress post_content HTML
     * @param string $signed Signed plain text from the Enterprise API (contains invisible VS markers)
     * @param array|null $stats  Out-param populated with mapping diagnostics:
     *                           ['matched'=>int,'total'=>int,'failed_nonempty'=>int,
     *                            'lost_markers'=>int,'roundtrip_failed'=>bool,'complete'=>bool].
     *                           'complete' is false when a non-empty fragment failed to
     *                           align, when a declared marker did not survive, or when
     *                           the result does not read back as the signed text.
     * @return string HTML with invisible markers embedded in text nodes
     */
    public function embed_signed_text(string $html, string $signed, ?array &$stats = null): string
    {
        return $this->map_signed_text($html, $signed, false, $stats);
    }

    /**
     * Place the signer's text onto a page that also carries text nobody
     * signed: ads, related posts, an oEmbed, an unsigned shortcode, a
     * dynamic block.
     *
     * The signed text must appear on the page as an ordered sequence of text
     * fragments. A fragment that does not continue the signed text is left
     * exactly as the page rendered it, and never carries a marker. The result
     * is `complete` only when every signed character and every marker has
     * been placed and the marked page reads back as carrying those exact
     * visible chunks, in order. A caller that gets `complete === false` must
     * serve its own input unchanged: a partly marked page reads as `changed`,
     * because the hard binding covers the whole article.
     *
     * @param string $html   The page as every other filter rendered it.
     * @param string $signed The signer's own text, markers included.
     * @param array|null $stats Out-param with the same keys as
     *                          embed_signed_text(), plus 'placed': how many
     *                          characters of the signed text were placed.
     */
    public function place_signed_text(string $html, string $signed, ?array &$stats = null): string
    {
        return $this->map_signed_text($html, $signed, true, $stats);
    }

    /**
     * One mapper for both modes.
     *
     * @param bool $skip_unmatched Whether a fragment that does not continue
     *                             the signed text is page text nobody signed
     *                             (true) or a mapping failure (false).
     */
    private function map_signed_text(
        string $html,
        string $signed,
        bool $skip_unmatched,
        ?array &$stats = null
    ): string {
        $fragments = $this->extract_fragments($html);

        if (empty($fragments)) {
            if ($skip_unmatched) {
                // The page carries no text to put the signature on, and the
                // page is never replaced by the signed text.
                $stats = [
                    'matched' => 0,
                    'total' => 0,
                    'failed_nonempty' => 0,
                    'lost_markers' => 0,
                    'roundtrip_failed' => true,
                    'placed' => 0,
                    'complete' => false,
                ];
                return $html;
            }
            // There is no HTML to embed into, so the signed text is the result
            // and the roundtrip is whatever reading that text back returns.
            $roundtrip_failed = ! $this->reproduces_signed_text($signed, $signed);
            $stats = [
                'matched' => 0,
                'total' => 0,
                'failed_nonempty' => 0,
                'lost_markers' => 0,
                'roundtrip_failed' => $roundtrip_failed,
                'placed' => 0,
                'complete' => ! $roundtrip_failed,
            ];
            return $signed;
        }

        // The signed text is read strictly forward, so it is materialized in
        // chunks: one pass over the string, holding only the characters from
        // the cursor to the fragment being matched. Reading it a character at
        // a time with mb_substr instead made the whole embed quadratic, and
        // mb_substr is what the string was read with above 50,000 characters -
        // which is where a long article lands, because that is also where the
        // signer stops issuing sentence pointers and returns one embedded
        // document manifest, making the text longer still. A 10,000-word
        // article took minutes there, so the worker was killed before it
        // committed anything, the post kept reading "signing", and the retry
        // signed it again.
        $signed_len = mb_strlen($signed, 'UTF-8');
        $buffer = [];
        $buffer_start = 0;
        $byte_offset = 0;
        $ensure = function (int $index) use (&$buffer, &$buffer_start, &$byte_offset, $signed): void {
            $total = strlen($signed);
            while ($buffer_start + count($buffer) <= $index && $byte_offset < $total) {
                $chunk = self::utf8_chunk($signed, $byte_offset, self::SIGNED_TEXT_CHUNK_BYTES);
                if ('' === $chunk) {
                    $byte_offset = $total;
                    break;
                }
                $byte_offset += strlen($chunk);
                foreach ($this->mb_str_split_safe($chunk) as $character) {
                    $buffer[] = $character;
                }
            }
        };
        $get_char = function (int $index) use (&$buffer, &$buffer_start, $ensure): ?string {
            if ($index < 0) {
                return null;
            }
            $ensure($index);
            $offset = $index - $buffer_start;
            return $offset >= 0 && isset($buffer[$offset]) ? $buffer[$offset] : null;
        };
        $get_slice = function (int $start, int $len) use (&$buffer, &$buffer_start, $ensure): string {
            if ($len <= 0 || $start < 0) {
                return '';
            }
            $ensure($start + $len - 1);
            return implode('', array_slice($buffer, $start - $buffer_start, $len));
        };
        // Nothing before the cursor is read again, so it is let go.
        $release = function (int $keep_from) use (&$buffer, &$buffer_start): void {
            $drop = $keep_from - $buffer_start;
            if ($drop > 0) {
                $buffer = array_slice($buffer, $drop);
                $buffer_start = $keep_from;
            }
        };
        // A Word-safe marker is 112 base-6 zero-width characters, and those
        // characters are ordinary text everywhere else: ZWJ and ZWNJ join emoji
        // sequences and Indic clusters. So they count as marker payload ONLY
        // where a whole well-framed marker begins. An ordinary joiner is never
        // recognised, never moved and never stripped.
        $legacy_marker_at = function (int $index) use ($get_slice, $signed_len): ?string {
            if ($index + self::MICRO_MARKER_LEGACY_SAFE_CHARS > $signed_len) {
                return null;
            }
            $candidate = $get_slice($index, self::MICRO_MARKER_LEGACY_SAFE_CHARS);
            return $this->is_micro_marker($candidate) ? $candidate : null;
        };
        $cursor = 0;

        $replacements = [];
        $placed_visible = [];
        $last_frag_idx = null;
        $last_end = null;
        $last_trailing_ws = '';
        $failed_nonempty = 0;

        foreach ($fragments as $frag_idx => [$offset, $length, $raw_text]) {
            $release($cursor);
            // Normalize fragment: decode HTML entities, collapse whitespace
            // (Unicode-aware). The whitespace at the fragment's own edges is
            // held aside rather than discarded: it is visible text, and the
            // signed stream carries it as the gap this loop consumes below.
            $decoded = html_entity_decode($raw_text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $decoded = wp_check_invalid_utf8($decoded, true);
            if (! is_string($decoded) || '' === $decoded) {
                continue;
            }
            [$leading_ws, $core, $trailing_ws] = $this->split_edge_whitespace($decoded);
            $normalized = preg_replace(self::WHITESPACE_RUN_PATTERN, ' ', $core);
            if (! is_string($normalized) || '' === $normalized) {
                continue;
            }

            // Collect inter-fragment VS chars and whitespace gap. In
            // subsequence mode the fragment may turn out to be text nobody
            // signed, so the gap is read on a copy of the cursor and kept only
            // once the fragment itself has aligned. Whether the signed text
            // has a space here is remembered: the page has to put one in the
            // same place, or the text a reader gets is not the text that was
            // signed.
            $gap_cursor = $cursor;
            $gap_vs = '';
            $gap_has_space = false;
            while ($gap_cursor < $signed_len) {
                $ch = $get_char($gap_cursor);
                if ($ch === null) {
                    break;
                }
                if ($this->is_legacy_safe_char($ch)) {
                    $marker = $legacy_marker_at($gap_cursor);
                    if ($marker === null) {
                        break;
                    }
                    $gap_vs .= $marker;
                    $gap_cursor += self::MICRO_MARKER_LEGACY_SAFE_CHARS;
                    continue;
                }
                if (! $this->is_vs_or_whitespace($ch)) {
                    break;
                }
                if ($this->is_vs_char($ch)) {
                    $gap_vs .= $ch;
                } else {
                    $gap_has_space = true;
                }
                $gap_cursor++;
            }

            // Match visible text, skipping embedded VS chars in the signed text
            $match_start = $gap_cursor;
            $norm_chars = $this->mb_str_split_safe($normalized);
            $ti = 0;
            $si = $gap_cursor;
            $norm_len = count($norm_chars);

            while ($si < $signed_len && $ti < $norm_len) {
                $ch = $get_char($si);
                if ($ch === null) {
                    break;
                }
                if ($this->is_vs_char($ch)) {
                    // A selector the fragment has too is the author's own:
                    // the emoji presentation selector that makes a heart red,
                    // or the selector that picks a Japanese glyph. It is part
                    // of the visible text on both sides and is consumed on
                    // both. Anything else is marker payload and is skipped.
                    if ($ch === $norm_chars[$ti]) {
                        $ti++;
                    }
                    $si++;
                    continue;
                }
                if ($this->is_legacy_safe_char($ch) && $legacy_marker_at($si) !== null) {
                    $si += self::MICRO_MARKER_LEGACY_SAFE_CHARS;
                    continue;
                }
                if ($ch === $norm_chars[$ti]) {
                    $ti++;
                    $si++;
                } elseif ($ch === "\xC2\xA0" && $norm_chars[$ti] === ' ') {
                    // NBSP in signed text matches space in fragment
                    $ti++;
                    $si++;
                } elseif ($norm_chars[$ti] === "\xC2\xA0" && $ch === ' ') {
                    // NBSP in fragment matches space in signed text
                    $ti++;
                    $si++;
                } elseif ($skip_unmatched && $this->page_carrier_at($norm_chars, $ti)) {
                    // A selector the page renders and the signed text does
                    // not have: a carrier pasted from another marked page,
                    // which signing leaves out (clean_author_content()). It
                    // is stepped over, and the fragment is written back from
                    // the signed chunk, so it leaves the served page.
                    $ti++;
                } else {
                    break;
                }
            }
            while ($skip_unmatched && $ti < $norm_len && $this->page_carrier_at($norm_chars, $ti)) {
                // The same, after the last signed character.
                $ti++;
            }

            // The boundary this page puts between the previous marked node
            // and this one, read from their actual positions: the whitespace
            // either node carries at that edge, or an element boundary that
            // the reader's own extraction counts as a space. It has to agree
            // with the signed text, or the reader is served "Helloworld" for
            // signed "Hello world", or a space the signature does not have.
            $page_space = '' !== $leading_ws
                || '' !== $last_trailing_ws
                || (
                    null !== $last_end
                    && $this->gap_requires_space(substr($html, $last_end, $offset - $last_end))
                );
            $boundary_lost = null !== $last_end && $gap_has_space !== $page_space;

            if ($ti !== $norm_len || $boundary_lost) {
                if ($skip_unmatched) {
                    // Text nobody signed: an ad, a related-post teaser, an
                    // unsigned shortcode's output. It stays exactly as the
                    // page rendered it, and the cursor has not moved, so the
                    // next fragment is still offered the same signed text.
                    $failed_nonempty++;
                    continue;
                }
                // WS0.3: a non-empty fragment failed to align with the signed
                // text. Track it so callers can fail closed — a partially
                // embedded post must never be persisted as a valid signature.
                $failed_nonempty++;
                $cursor = $gap_cursor;
                // Attach gap VS chars to the previous fragment.
                if ('' !== $gap_vs && $last_frag_idx !== null && isset($replacements[$last_frag_idx])) {
                    $replacements[$last_frag_idx][2] .= $gap_vs;
                }
                continue;
            }

            // Consume trailing VS chars after the matched text
            while ($si < $signed_len) {
                $ch = $get_char($si);
                if ($ch === null) {
                    break;
                }
                if ($this->is_vs_char($ch)) {
                    $si++;
                    continue;
                }
                if ($this->is_legacy_safe_char($ch) && $legacy_marker_at($si) !== null) {
                    $si += self::MICRO_MARKER_LEGACY_SAFE_CHARS;
                    continue;
                }
                break;
            }

            // Extract the signed chunk (visible text + embedded VS markers)
            $signed_chunk = $get_slice($match_start, $si - $match_start);
            $cursor = $si;

            // Write the fragment's own whitespace back on BOTH sides, exactly
            // as the HTML had it. Only the visible core is replaced by its
            // signed counterpart. Dropping the trailing run deleted the space
            // in "inference <strong>inside": the signed stream holds that
            // space as an inter-fragment gap, the gap loop above consumes it,
            // and the next fragment has no leading whitespace to restore it
            // with, so the space was lost from the rendered page and from the
            // stored snapshot while the embed still reported complete.
            //
            // Trailing markers stay inside the body, ahead of the whitespace,
            // so the byte order of the result matches the signed stream: a
            // marker always follows the character it was issued for.
            $replacements[$frag_idx] = [
                $offset,
                $length,
                $leading_ws . $this->as_html_text($gap_vs . $signed_chunk),
                $trailing_ws,
            ];
            // What a reader must be able to read back out of this node. The
            // markers are proved separately, so the visible chunk is what is
            // compared: it is the part a whitespace or entity defect eats.
            $visible_chunk = $this->strip_encypher_markers($signed_chunk);
            if ('' !== $visible_chunk) {
                $placed_visible[] = $visible_chunk;
            }
            $last_frag_idx = $frag_idx;
            $last_end = $offset + $length;
            $last_trailing_ws = $trailing_ws;
        }

        // Append any remaining VS chars (tail of C2PA manifest) to the last
        // replacement, and count what is left over that is NOT a marker: a
        // visible character the signed text has and the page did not carry.
        // That is what a truncated view looks like, and it is the difference
        // between "the whole signature is on the page" and "some of it is".
        $remaining_vs = '';
        $unplaced_visible = 0;
        while ($cursor < $signed_len) {
            $ch = $get_char($cursor);
            if ($ch === null) {
                break;
            }
            if ($this->is_legacy_safe_char($ch)) {
                $marker = $legacy_marker_at($cursor);
                if ($marker !== null) {
                    $remaining_vs .= $marker;
                    $cursor += self::MICRO_MARKER_LEGACY_SAFE_CHARS;
                    continue;
                }
            }
            if ($this->is_vs_char($ch)) {
                $remaining_vs .= $ch;
            } elseif ('' !== trim($ch)) {
                $unplaced_visible++;
            }
            $cursor++;
        }
        if ('' !== $remaining_vs && $last_frag_idx !== null && isset($replacements[$last_frag_idx])) {
            $replacements[$last_frag_idx][2] .= $remaining_vs;
        }

        // Keep the terminal full-document manifest contiguous with the final
        // signed fragment, but put it in a separate text node. A verifier that
        // anchors on the last paragraph can then resolve that paragraph's leaf
        // pointer without mistaking the co-located document wrapper for its
        // proof. The node remains selectable because `hidden` content is
        // omitted from browser text/plain clipboard data.
        if ($last_frag_idx !== null && isset($replacements[$last_frag_idx])) {
            $wrapper_prefix = mb_chr(0xFEFF, 'UTF-8') . $this->c2pa_wrapper_magic_chars();
            $wrapper_offset = strpos($replacements[$last_frag_idx][2], $wrapper_prefix);
            if ($wrapper_offset !== false) {
                $terminal_manifest = substr($replacements[$last_frag_idx][2], $wrapper_offset);
                $replacements[$last_frag_idx][2] = substr(
                    $replacements[$last_frag_idx][2],
                    0,
                    $wrapper_offset
                )
                    . '<span class="encypher-c2pa-terminal-manifest" aria-hidden="true">'
                    . $terminal_manifest
                    . '</span>';
            }
        }

        // Apply replacements in reverse byte-offset order to preserve positions
        $result = $html;
        $sorted = $replacements;
        usort($sorted, function ($a, $b) {
            return $b[0] - $a[0];
        });

        foreach ($sorted as [$off, $len, $rep, $tail]) {
            $result = substr_replace($result, $rep . $tail, $off, $len);
        }

        $matched = count($replacements);
        $total = count($fragments);
        // A marker the signed text carried and the result does not is a lost
        // signature, whatever the fragment arithmetic says. Reporting complete
        // there let a Word-safe article persist as signed with no marker in it.
        $lost_markers = 0;
        foreach ($this->micro_markers_in($signed) as $marker) {
            if (false === strpos($result, $marker)) {
                $lost_markers++;
            }
        }
        if ($skip_unmatched) {
            // The page keeps its own text, so reading the whole result back
            // never returns the signed text alone. What must hold is that
            // every signed character and marker was placed, and that each
            // placed chunk reads back out of the page intact and in order.
            $readback = $this->strip_encypher_markers($this->extract_text_for_verify($result));
            $readback_offset = 0;
            $readback_failed = false;
            foreach ($placed_visible as $visible_chunk) {
                $found = strpos($readback, $visible_chunk, $readback_offset);
                if (false === $found) {
                    $readback_failed = true;
                    break;
                }
                $readback_offset = $found + strlen($visible_chunk);
            }
            $stats = [
                'matched' => $matched,
                'total' => $total,
                'failed_nonempty' => $failed_nonempty,
                'lost_markers' => $lost_markers,
                'roundtrip_failed' => $readback_failed,
                'placed' => $cursor - $unplaced_visible,
                'unplaced' => $unplaced_visible,
                'complete' => (
                    0 === $unplaced_visible
                    && 0 === $lost_markers
                    && ! $readback_failed
                    && $matched > 0
                ),
            ];
            Logger::log(sprintf(
                'Encypher: placed the signed text across %d of %d page text fragments, %d signed characters unplaced',
                $matched,
                $total,
                $unplaced_visible
            ));

            return $result;
        }
        // The whole point of this method is that reading the result back
        // returns the signed text. Fragment arithmetic cannot prove that: the
        // mapper reported complete for years while every inline boundary lost
        // its space. So the result is read back and compared, and anything
        // short of the signed bytes fails closed. Callers must never serve or
        // store a result that is not complete.
        $roundtrip_failed = ! $this->reproduces_signed_text($result, $signed);
        $stats = [
            'matched' => $matched,
            'total' => $total,
            'failed_nonempty' => $failed_nonempty,
            'lost_markers' => $lost_markers,
            'roundtrip_failed' => $roundtrip_failed,
            'placed' => $cursor,
            'complete' => ($failed_nonempty === 0 && $lost_markers === 0 && ! $roundtrip_failed),
        ];
        Logger::log(sprintf('Encypher: Embedded signed text into %d of %d HTML text fragments', $matched, $total));

        return $result;
    }

    /**
     * One run of signed text, written back as HTML text and nothing else.
     *
     * The signed text is plain text: the fragment it replaces was read with
     * html_entity_decode(), so a page that said `&lt;script&gt;` hands the
     * mapper the five characters `<script>`. Writing those back raw would put
     * live markup into the page a reader is served, from a string the markup
     * rules never applied to.
     *
     * Both quote characters are escaped as well as the angle brackets and the
     * ampersand, the way esc_html() does it. A text node never needs a bare
     * quote, and if a scanning defect ever offered a span inside an attribute
     * as a text node, an escaped quote cannot close that attribute and open
     * an event handler. Reading the result back decodes all five, so the
     * visible text, the signed text and the canonical text are unchanged.
     */
    private function as_html_text(string $text): string
    {
        return strtr($text, [
            '&' => '&amp;',
            '<' => '&lt;',
            '>' => '&gt;',
            '"' => '&quot;',
            "'" => '&#039;',
        ]);
    }

    /**
     * Split one decoded text node into leading whitespace, visible core, and
     * trailing whitespace.
     *
     * @return array{0:string,1:string,2:string}
     */
    private function split_edge_whitespace(string $text): array
    {
        if (1 === preg_match(self::EDGE_WHITESPACE_PATTERN, $text, $matches)) {
            return [$matches[1], $matches[2], $matches[3]];
        }

        return ['', $text, ''];
    }

    /**
     * Whether reading this HTML back returns exactly the signed text.
     *
     * The comparison is byte-exact, with one allowance: the canonical text is
     * NFC-normalized on both the signing and the verifying side, so two
     * strings that differ only in Unicode composition are the same signed
     * text. Whitespace is never normalized away here, which is the whole
     * point of the check.
     */
    private function reproduces_signed_text(string $html, string $signed): bool
    {
        $read_back = $this->extract_text($html);
        if ($read_back === $signed) {
            return true;
        }
        if (! class_exists('Normalizer')) {
            return false;
        }
        $read_back_nfc = \Normalizer::normalize($read_back, \Normalizer::FORM_C);
        $signed_nfc    = \Normalizer::normalize($signed, \Normalizer::FORM_C);

        return is_string($read_back_nfc) && is_string($signed_nfc) && $read_back_nfc === $signed_nfc;
    }

    /**
     * The signer's text as a flat marker-bearing string.
     *
     * The rich signing lane stores a Gutenberg HTML artifact rather than plain
     * text, and that artifact's text nodes are what gets embedded.
     */
    public function signed_source_projection(string $signed_source): string
    {
        if ('' === $signed_source) {
            return '';
        }

        return $this->is_signed_html_artifact($signed_source)
            ? $this->extract_text_for_verify($signed_source)
            : $signed_source;
    }

    /**
     * Whether the signer returned the article's HTML with its characters
     * threaded through it, rather than text.
     *
     * The signer threads selectors through tag names too, so the shape is
     * read with every selector removed: a structural sniff, never a text
     * that is signed or hashed. The one rule for every caller.
     */
    public function is_signed_html_artifact(string $signed_text): bool
    {
        $shape = (string) preg_replace(self::ANY_SELECTOR_PATTERN, '', $signed_text);

        return $shape !== $signed_text
            && 1 === preg_match(
                '/<!--\s+wp:|<(?:p|h[1-6]|figure|blockquote|ul|ol|li)\b/i',
                $shape
            );
    }

    // =========================================================================
    // 4. Extract text for verification (preserving VS markers)
    // =========================================================================

    /**
     * Extract plain text from HTML for verification, preserving VS markers.
     *
     * Unlike extract_text() (which uses DOMDocument and may mangle invisible
     * Unicode chars), this method works at the byte level via extract_fragments().
     * It strips HTML tags and block comments while keeping all VS characters
     * intact — critical for C2PA content hash matching.
     *
     * The string it returns is what the plugin sends to /public/verify, so it
     * MUST equal canonical_visible_text() of the same HTML once the markers
     * are removed. Trimming each fragment and then asking only the tags
     * whether a space belonged there broke that equality at every inline
     * boundary: " <strong>" and "</a> " both carry their space inside a text
     * node, and both were deleted, so a correctly signed article verified as
     * CONTENT_MISMATCH. The fragment's own edge whitespace now decides the
     * boundary, and a non-breaking space is kept verbatim because the
     * canonical text keeps it.
     *
     * @param string $html WordPress post_content HTML with embedded VS markers
     * @return string Plain text with VS markers preserved
     */
    public function extract_text_for_verify(string $html): string
    {
        $fragments = $this->extract_fragments($html);
        if (empty($fragments)) {
            return '';
        }

        $parts = [];
        $prev_end = null;
        $prev_trailing_space = false;

        foreach ($fragments as [$offset, $length, $raw_text]) {
            $decoded = html_entity_decode($raw_text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $decoded = wp_check_invalid_utf8($decoded, true);
            if (! is_string($decoded) || '' === $decoded) {
                continue;
            }
            // Collapse runs of collapsible whitespace, preserve VS chars, and
            // leave every other Unicode space (U+00A0 above all) exactly as it
            // is: the canonical text collapses spaces and tabs and nothing
            // else, so collapsing a non-breaking space here would change the
            // hashed string.
            $chars = $this->mb_str_split_safe($decoded);
            $result_chars = [];
            $last_was_ws = false;
            foreach ($chars as $ch) {
                if ($this->is_vs_char($ch)) {
                    $result_chars[] = $ch;
                    $last_was_ws = false;
                } elseif (! $this->is_legacy_safe_char($ch) && 1 === preg_match(self::COLLAPSIBLE_WS_PATTERN, $ch)) {
                    if (!$last_was_ws) {
                        $result_chars[] = ' ';
                        $last_was_ws = true;
                    }
                } else {
                    $result_chars[] = $ch;
                    $last_was_ws = false;
                }
            }
            $collapsed = implode('', $result_chars);
            $content = trim($collapsed, ' ');
            if ('' !== $content) {
                $is_terminal_manifest = strpos(
                    $content,
                    mb_chr(0xFEFF, 'UTF-8') . $this->c2pa_wrapper_magic_chars()
                ) === 0;
                if ($prev_end !== null && ! $is_terminal_manifest) {
                    $gap_html = substr($html, $prev_end, $offset - $prev_end);
                    if (
                        $prev_trailing_space
                        || $collapsed !== ltrim($collapsed, ' ')
                        || $this->gap_requires_space((string) $gap_html)
                    ) {
                        $parts[] = ' ';
                    }
                }
                $parts[] = $content;
                $prev_trailing_space = $collapsed !== rtrim($collapsed, ' ');
                $prev_end = $offset + $length;
            }
        }

        return implode('', $parts);
    }

    // =========================================================================
    // WS0: Canonical visible-text contract
    //
    // ONE authoritative definition of the "visible text" of a post, used
    // IDENTICALLY at sign-time, render-time, and verify-time. The C2PA hard
    // binding hashes this exact string (NFC-normalized, VS markers excluded),
    // so all three call sites MUST route through canonical_visible_text() to
    // keep the digest stable. Editor-clean / render-time embedding (WS1)
    // depends on this: clean post_content is stored, markers are injected at
    // render, and the hash is computed over the canonical text both times.
    // =========================================================================

    /**
     * Return the canonical visible text of a post's content: the exact
     * string the C2PA hash binds to. NFC-normalized, whitespace-collapsed,
     * with all variation-selector / invisible provenance markers removed.
     *
     * This is the SINGLE source of truth. Sign-time, render-time, and
     * verify-time MUST all derive their hashed text from this method, so a
     * post signed clean and rendered with placed markers verifies because the
     * canonical text is identical on both sides.
     *
     * Only Encypher's own markers come out, and only from content that
     * carries them (clean_author_content()). An author's variation selectors
     * are their text: U+FE0F is what makes an emoji render in colour, and an
     * ideographic variation selector picks the right glyph. The verification
     * service removes the C2PA wrapper span and nothing else before hashing,
     * and its `strip_vs_v1` micro markers commit the selector-stripped
     * sentence on both sides, so those characters are safe to sign and must
     * not be taken out of the publisher's words.
     *
     * @param string $html WordPress post_content (clean or marker-bearing).
     * @return string Canonical NFC-normalized visible text.
     */
    public function canonical_visible_text(string $html): string
    {
        $clean = $this->clean_author_content($html);
        $text  = $this->extract_text($clean);
        if (! is_string($text)) {
            return '';
        }
        if (class_exists('Normalizer')) {
            $normalized = \Normalizer::normalize($text, \Normalizer::FORM_C);
            if (is_string($normalized)) {
                $text = $normalized;
            }
        }
        return $text;
    }

    /**
     * SHA-256 hex of the canonical visible text. Used by the content-hash
     * guard (WS1) to detect whether a post's signable content actually
     * changed, preventing phantom re-signs on autosave / REST re-save.
     *
     * @param string $html WordPress post_content.
     * @return string Lowercase hex SHA-256 of the canonical visible text.
     */
    public function canonical_text_hash(string $html): string
    {
        return hash('sha256', $this->canonical_visible_text($html));
    }
    /**
     * Determine whether HTML between text fragments implies a single space.
     *
     * This avoids false spaces across inline boundaries (e.g. "foo<em>bar</em>")
     * while still preserving block-level spacing (e.g. "</p><p>").
     *
     * Only whitespace a reader can see counts. The space in `<a href="x">`
     * sits inside the tag and renders nothing, so asking the raw gap whether
     * it holds whitespace put a space into "foo<a href=\"x\">bar</a>" that
     * the canonical text does not have. A whitespace-only text node between
     * two tags is real text and still counts.
     */
    private function gap_requires_space(string $gap_html): bool
    {
        if ('' === $gap_html) {
            return false;
        }

        // Read with the same tokenizer that finds the fragments, so a quoted
        // attribute cannot end a tag early. `<a title="x > y">` used to leave
        // the characters ` y">` behind as "text between the tags", and their
        // space then stood in for a space the signature has and the page does
        // not, so "Hello world" could be served as "Helloworld".
        $len = strlen($gap_html);
        $i = 0;
        $between_tags = '';
        $crosses_block = false;
        while ($i < $len) {
            if ('<' === $gap_html[$i]) {
                if (0 === substr_compare($gap_html, '<!--', $i, 4)) {
                    $end = strpos($gap_html, '-->', $i + 4);
                    $i = false === $end ? $len : $end + 3;
                    continue;
                }
                $tag_end = $this->tag_end_offset($gap_html, $i);
                if (null === $tag_end) {
                    break;
                }
                // A container the canonical text leaves out supplies nothing
                // at this boundary: a comment inside <script> is not a space
                // between two signed words, and a <div> inside <template> is
                // not a paragraph break a reader can see.
                if (preg_match(self::SKIPPED_CONTAINER_PATTERN, substr($gap_html, $i, min(16, $tag_end - $i + 1)), $skipped)) {
                    $i = $this->raw_container_end($gap_html, strtolower($skipped[1]), $tag_end + 1);
                    continue;
                }
                if (preg_match('/^<\/?\s*([a-zA-Z0-9:-]+)/', substr($gap_html, $i, $tag_end - $i + 1), $named)) {
                    $crosses_block = $crosses_block
                        || in_array(strtolower($named[1]), self::BLOCK_ELEMENTS, true);
                }
                $i = $tag_end + 1;
                continue;
            }
            $between_tags .= $gap_html[$i];
            $i++;
        }

        // Explicit whitespace between fragments should collapse to one space.
        if (preg_match('/\s/u', $between_tags)) {
            return true;
        }

        // If the boundary crosses block-level tags, preserve paragraph spacing.
        return $crosses_block;
    }

    // =========================================================================
    // WordPress block comment utilities
    // =========================================================================

    /**
     * Sanitize WordPress block comments that may have been corrupted.
     *
     * VS char stripping can leave stray spaces in block comment delimiters
     * (e.g. "<!-- /wp :paragraph -->" instead of "<!-- /wp:paragraph -->").
     *
     * @param string $content WordPress post_content
     * @return string Content with sanitized block comments
     */
    public function sanitize_wp_block_comments(string $content): string
    {
        // Fix corrupted opening comments: <!-- wp :blockname --> → <!-- wp:blockname -->
        $content = preg_replace(
            '/<!--\s+wp\s+:(\S+)/s',
            '<!-- wp:$1',
            $content
        ) ?? $content;

        // Fix corrupted closing comments: <!-- /wp :blockname --> → <!-- /wp:blockname -->
        $content = preg_replace(
            '/<!--\s+\/wp\s+:(\S+)/s',
            '<!-- /wp:$1',
            $content
        ) ?? $content;

        return $content;
    }

    /**
     * Encoded variation-selector magic for the C2PA text wrapper header.
     */
    private function c2pa_wrapper_magic_chars(): string
    {
        $magic_chars = '';
        foreach ([0x43, 0x32, 0x50, 0x41, 0x54, 0x58, 0x54, 0x00] as $byte) {
            $magic_chars .= mb_chr(
                $byte < 16 ? 0xFE00 + $byte : 0xE0100 + $byte - 16,
                'UTF-8'
            );
        }

        return $magic_chars;
    }

    /**
     * The text with every variation selector and ZWNBSP deleted: what a
     * reader sees, and nothing else.
     *
     * Lossy on purpose, and only for comparing two texts by identity, with
     * the same projection applied to both sides. It deletes the author's
     * selectors as well as the signer's (an emoji's U+FE0F, an ideographic
     * variation sequence), so it never prepares text to be signed, hashed or
     * compared with a hash: that is clean_author_content().
     *
     * @param string $content Text or HTML content.
     * @return string Content with every selector removed.
     */
    public function visible_identity_projection(string $content): string
    {
        return preg_replace(self::ANY_SELECTOR_PATTERN, '', $content) ?? $content;
    }

    /**
     * Remove the signer's output from a text, and nothing of the author's.
     *
     * visible_identity_projection() deletes every variation selector in the string.
     * In an author's text those characters are their words: U+FE0F is what
     * makes an emoji render in colour, U+E0100 and its neighbours select the
     * right glyph for a Japanese ideograph, U+FE00 after a digit or an
     * operator picks a mathematical variant, and U+FEFF can be in pasted copy.
     * Running that strip over post_content turned a red heart into a black
     * one and changed Japanese text, which is why signing must never use it
     * on an author's bytes.
     *
     * This removes the signer's output the way the signer wrote it: the C2PA
     * text wrapper, which is a ZWNBSP, the eight encoded magic bytes
     * "C2PATXT\0", and the encoded payload that follows them; every
     * well-framed micro marker, found by the same rules micro_markers_in()
     * uses; and the sentence-pointer carrier, read by the engine's own rule.
     *
     * Call it on the signer's text, or on content known to carry it. Content
     * an author wrote goes through clean_author_content(), which leaves it
     * alone unless it carries the signer's output.
     *
     * @param string $content Text or HTML content.
     * @return string The content with Encypher's markers removed.
     */
    public function strip_encypher_markers(string $content): string
    {
        if ('' === $content) {
            return '';
        }

        $stripped = $this->strip_c2pa_wrapper($content);
        foreach ($this->micro_markers_in($stripped) as $marker) {
            $stripped = str_replace($marker, '', $stripped);
        }

        return $this->strip_pointer_carriers($stripped);
    }

    /** Remove the terminal C2PA text wrapper, and nothing else. */
    public function strip_c2pa_wrapper(string $content): string
    {
        if ('' === $content) {
            return '';
        }
        $stripped = preg_replace(
            '/\x{FEFF}' . $this->c2pa_wrapper_magic_pattern() . self::MICRO_VS_CHAR . '*/u',
            '',
            $content
        );

        return is_string($stripped) ? $stripped : $content;
    }

    /**
     * Content an author wrote, with any signer output in it taken out, and
     * otherwise byte for byte.
     *
     * Builds before 2.6.1 wrote the signer's text into post_content. Such
     * content carries the signer's structure, a C2PA wrapper or a framed
     * micro marker, and all of it comes out. Content that carries neither
     * can still carry a pointer carrier: a quotation pasted from another
     * Encypher-marked page brings its sentence-pointer selectors and leaves
     * the wrapper behind. So author content is read by the verifier's own
     * rule as well (strip_pointer_carriers()): a selector after a base where
     * Unicode defines the sequence is the author's and stays, an emoji's
     * U+FE0F and an ideographic variation sequence included, and a selector
     * nothing licenses is a carrier and is not signed.
     */
    public function clean_author_content(string $content): string
    {
        return $this->carries_signer_output($content)
            ? $this->strip_encypher_markers($content)
            : $this->strip_pointer_carriers($content);
    }

    /**
     * Whether the signer's text is exactly a reference text with only the
     * signer's invisible characters added.
     *
     * Decided by alignment against the reference rather than by stripping:
     * every character of the reference must appear in the signed text, in
     * order, and every character the signed text has beyond them must be one
     * the signer writes (a codec-range variation selector, ZWNBSP, or a
     * character of the Word-safe marker alphabet). That holds whatever the
     * carrier and whatever the script, CJK sentence pointers included.
     * Composition is compared after NFC on both sides, as signing and
     * verifying both normalize.
     */
    public function visibly_equal(string $signed, string $reference): bool
    {
        if ($this->aligns($signed, $reference)) {
            return true;
        }
        if (! class_exists('Normalizer')) {
            return false;
        }
        $signed_nfc = \Normalizer::normalize($signed, \Normalizer::FORM_C);
        $reference_nfc = \Normalizer::normalize($reference, \Normalizer::FORM_C);

        return is_string($signed_nfc) && is_string($reference_nfc) && $this->aligns($signed_nfc, $reference_nfc);
    }

    private function aligns(string $signed, string $reference): bool
    {
        $wanted = $this->mb_str_split_safe($reference);
        $count = count($wanted);
        $at = 0;
        foreach ($this->mb_str_split_safe($signed) as $character) {
            if ($at < $count && $character === $wanted[$at]) {
                $at++;
                continue;
            }
            if (! $this->is_vs_char($character) && "\u{FEFF}" !== $character && ! $this->is_legacy_safe_char($character)) {
                return false;
            }
        }

        return $at === $count;
    }

    /** Whether a text carries the signer's output: a C2PA wrapper or a micro marker. */
    public function carries_signer_output(string $content): bool
    {
        return '' !== $content
            && (
                false !== strpos($content, $this->c2pa_wrapper_magic_chars())
                || [] !== $this->micro_markers_in($content)
            );
    }

    /**
     * Remove the signer's sentence-pointer carrier, by the engine's own rule.
     *
     * The `sentence_pointers` carrier writes one selector after almost every
     * visible character, so a pointer selector is not a framed run and cannot
     * be found by shape. The engine never writes a payload selector where its
     * base and the selector form a Unicode-defined variation sequence, and
     * the verifier reads a text by exactly that rule: a codec-range selector
     * directly after a non-selector base is the author's when the pair is
     * defined (StandardizedVariants, emoji variation sequences, the IVD), and
     * payload otherwise, as is any selector that follows another selector.
     * VariationSequences holds the engine's table, so this reads the text the
     * way the verifier does, in Latin, mathematical and CJK text alike.
     */
    private function strip_pointer_carriers(string $content): string
    {
        if ('' === $content || 1 !== preg_match('/' . self::MICRO_VS_CHAR . '/u', $content)) {
            return $content;
        }
        $kept = [];
        $previous = null;
        foreach ($this->mb_str_split_safe($content) as $character) {
            $code = mb_ord($character, 'UTF-8');
            if (false === $code || ! $this->is_carrier_selector($previous, $code)) {
                $kept[] = $character;
            }
            $previous = false === $code ? null : $code;
        }

        return implode('', $kept);
    }

    /**
     * Whether a character is a pointer carrier by the verifier's rule: a
     * codec-range selector that the character before it does not license,
     * because there is none, it is a selector itself, or Unicode defines no
     * sequence for the pair.
     */
    private function is_carrier_selector(?int $previous, int $code): bool
    {
        $byte = VariationSequences::codec_byte($code);

        return null !== $byte
            && (
                null === $previous
                || VariationSequences::is_any_selector($previous)
                || ! VariationSequences::is_defined($previous, $byte)
            );
    }

    /**
     * Whether the character at $at of a page fragment is a carrier, read
     * against the fragment character before it.
     *
     * @param array<int,string> $chars
     */
    private function page_carrier_at(array $chars, int $at): bool
    {
        $code = mb_ord($chars[$at], 'UTF-8');
        if (false === $code) {
            return false;
        }
        $previous = $at > 0 ? mb_ord($chars[$at - 1], 'UTF-8') : false;

        return $this->is_carrier_selector(false === $previous ? null : $previous, $code);
    }

    /**
     * The encoded "C2PATXT\0" magic as a regex body.
     */
    private function c2pa_wrapper_magic_pattern(): string
    {
        $pattern = '';
        foreach ([0x43, 0x32, 0x50, 0x41, 0x54, 0x58, 0x54, 0x00] as $byte) {
            $pattern .= sprintf(
                '\x{%X}',
                $byte < 16 ? 0xFE00 + $byte : 0xE0100 + $byte - 16
            );
        }

        return $pattern;
    }

    /**
     * Detect C2PA embeddings in text.
     *
     * Scans for C2PA text wrapper magic bytes encoded in Unicode variation selectors.
     *
     * @param string $text Text to scan
     * @return array ['count' => int, 'positions' => array]
     */
    public function detect_c2pa_embeddings(string $text): array
    {
        // C2PA magic: "C2PATXT\0", encoded after a ZWNBSP (U+FEFF) prefix.
        $magic_chars = $this->c2pa_wrapper_magic_chars();

        $positions = [];
        $pos = strpos($text, $magic_chars);
        while (false !== $pos) {
            $positions[] = $pos;
            $pos = strpos($text, $magic_chars, $pos + strlen($magic_chars));
        }

        return ['count' => count($positions), 'positions' => $positions];
    }

    /**
     * Confirm that the rendered text carries at least one marked leaf pointer
     * declared by the signing response.
     *
     * Visible characters split the pointer selectors across the sentence. The
     * verifier removes those carriers before resolving pointer windows, so this
     * check decodes the selector stream in the same order before matching.
     */
    public function has_leaf_pointer_presentation(array $layer, string $text): bool
    {
        if (empty($layer['leaf_records']) || !is_array($layer['leaf_records'])) {
            return false;
        }

        $selector_bytes = '';
        foreach ($this->mb_str_split_safe($text) as $ch) {
            $cp = mb_ord($ch, 'UTF-8');
            if ($cp >= 0xFE00 && $cp <= 0xFE0F) {
                $selector_bytes .= chr($cp - 0xFE00);
            } elseif ($cp >= 0xE0100 && $cp <= 0xE01EF) {
                $selector_bytes .= chr($cp - 0xE0100 + 16);
            }
        }

        foreach ($layer['leaf_records'] as $record) {
            if (!is_array($record) || empty($record['marked']) || empty($record['pointer'])) {
                continue;
            }
            $pointer_hex = (string) $record['pointer'];
            if (!preg_match('/\A[0-9a-f]{16,64}\z/i', $pointer_hex) || strlen($pointer_hex) % 2 !== 0) {
                continue;
            }
            $pointer = hex2bin($pointer_hex);
            if ($pointer !== false && strpos($selector_bytes, $pointer) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether one string is a well-framed signed micro marker.
     *
     * Framing, not provenance. A selector marker is exactly 44 codec-range
     * variation selectors opening with the engine's four magic bytes
     * (239, 240, 241, 242), so a run of identical invisible characters is not
     * one. A Word-safe marker is exactly 112 characters of the base-6 alphabet
     * carrying at least one LRM or RLM, which the older base-4 alphabet never
     * has. Whether a well-framed marker belongs to a given article is decided
     * by matching it against the markers that article's own signing response
     * returned, never by its shape.
     */
    public function is_micro_marker(string $candidate): bool
    {
        if (1 === preg_match('/\A' . self::MICRO_VS_CHAR . '{' . self::MICRO_MARKER_VS256_CHARS . '}\z/u', $candidate)) {
            return str_starts_with($candidate, self::MICRO_VS256_MAGIC);
        }

        return 1 === preg_match('/\A' . self::MICRO_LEGACY_SAFE_CHAR . '{' . self::MICRO_MARKER_LEGACY_SAFE_CHARS . '}\z/u', $candidate)
            && 1 === preg_match('/' . self::MICRO_LEGACY_SAFE_WITNESS . '/u', $candidate);
    }

    /**
     * Every well-framed micro marker the text carries.
     *
     * Selector markers are found by sliding to their magic prefix, the way the
     * engine's own scan does, not by cutting invisible runs into 44s from the
     * start of the run. A marker sits before its segment's terminal
     * punctuation, so an emoji presentation selector (U+FE0F) immediately
     * before one joins the same run; cutting from the start would then
     * misalign every marker in that run and find none of them. Word-safe
     * markers carry no magic, so their runs are cut at marker length and each
     * piece is framed-checked.
     *
     * @return array<int,string>
     */
    public function micro_markers_in(string $text): array
    {
        $markers = [];
        if (preg_match_all('/' . self::MICRO_VS256_MAGIC_PATTERN . '/u', $text, $found, PREG_OFFSET_CAPTURE)) {
            foreach ($found[0] as $match) {
                $candidate = mb_substr(substr($text, (int) $match[1]), 0, self::MICRO_MARKER_VS256_CHARS, 'UTF-8');
                if ($this->is_micro_marker($candidate)) {
                    $markers[$candidate] = true;
                }
            }
        }
        if (preg_match_all('/' . self::MICRO_LEGACY_SAFE_CHAR . '{' . self::MICRO_MARKER_LEGACY_SAFE_CHARS . ',}/u', $text, $runs)) {
            foreach ($runs[0] as $run) {
                foreach (mb_str_split($run, self::MICRO_MARKER_LEGACY_SAFE_CHARS, 'UTF-8') as $candidate) {
                    if ($this->is_micro_marker($candidate)) {
                        $markers[$candidate] = true;
                    }
                }
            }
        }

        return array_keys($markers);
    }

    // =========================================================================
    // Utility methods
    // =========================================================================

    /**
     * Split a string into an array of multibyte characters.
     *
     * @param string $str Input string
     * @return array Array of single characters
     */
    public function mb_str_split_safe(string $str): array
    {
        if (function_exists('mb_str_split')) {
            return mb_str_split($str);
        }
        $result = preg_split('//u', $str, -1, PREG_SPLIT_NO_EMPTY);
        return is_array($result) ? $result : [];
    }

    /**
     * Whole characters from a byte offset, never more than $max_bytes.
     *
     * Cutting by bytes and then dropping a trailing partial sequence costs
     * only the chunk, where taking characters by index costs the whole string
     * before them every time.
     *
     * @param string $str Input string
     * @param int $byte_offset Byte offset to read from
     * @param int $max_bytes Largest chunk to return
     */
    private static function utf8_chunk(string $str, int $byte_offset, int $max_bytes): string
    {
        $chunk = substr($str, $byte_offset, $max_bytes);
        if ('' === $chunk) {
            return '';
        }
        if ($byte_offset + strlen($chunk) >= strlen($str)) {
            return $chunk;
        }
        $start = strlen($chunk) - 1;
        while ($start > 0 && 0x80 === (ord($chunk[$start]) & 0xC0)) {
            --$start;
        }
        $lead = ord($chunk[$start]);
        if ($lead < 0x80) {
            $needed = 1;
        } elseif ($lead >= 0xF0) {
            $needed = 4;
        } elseif ($lead >= 0xE0) {
            $needed = 3;
        } elseif ($lead >= 0xC0) {
            $needed = 2;
        } else {
            // A continuation byte with no lead in this chunk: the string is
            // not valid UTF-8 here, so take the bytes as they came rather
            // than stall.
            return $chunk;
        }
        if (strlen($chunk) - $start >= $needed) {
            return $chunk;
        }
        $trimmed = substr($chunk, 0, $start);

        return '' === $trimmed ? $chunk : $trimmed;
    }
}

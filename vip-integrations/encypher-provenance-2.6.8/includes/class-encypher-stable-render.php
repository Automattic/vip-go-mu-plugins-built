<?php
/**
 * The article as every reader sees it, built the same way every time.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

if (! class_exists(HtmlParser::class, false)) {
    require_once __DIR__ . '/class-encypher-provenance-html-parser.php';
}

/**
 * The HTML a signature covers.
 *
 * Signing used to read raw post_content, so a shortcode was signed as the
 * literal string `[caption ...]`, a classic post without `<p>` was signed as
 * one run of text, and the page a reader got was the editor's saved markup.
 * Signing the fully filtered `the_content` is not the answer either: that runs
 * in cron with no reader, no paywall state and no logged-in user, and it calls
 * arbitrary third-party filters whose output changes between requests.
 *
 * So the signature covers the stable render: the deterministic core steps that
 * produce the same HTML for every reader of a given article, in the order core
 * runs them on the_content. Blocks are rendered, core's punctuation and
 * paragraph filters run, and then the shortcodes the publisher nominated. A
 * dynamic block's callback is never run unless the publisher nominated the
 * block; the block keeps only the markup the author saved. Everything whose
 * output is somebody else's, or changes with time or reader - an embed, a
 * dynamic block with nothing saved, a shortcode that is not on the list - is
 * replaced by a boundary placeholder: it stays on the page, it is never
 * signed, and the text either side of it does not run together.
 */
final class StableRender
{
    /** Recorded on a post whose signature covers this render. */
    public const BASIS = 'stable_render_v1';

    /** Post meta naming the basis a post's current signature was built on. */
    public const BASIS_META_KEY = '_encypher_signing_basis';

    /**
     * The canonical text of the stable render a signature was made over.
     *
     * Kept apart from `_encypher_provenance_canonical_hash`, which is the
     * hash of the saved markup and is what the save barrier compares to
     * decide whether an editor changed anything. A signature is reused only
     * when the article still RENDERS as the text it was signed on, which is
     * a different question and needs its own answer.
     */
    public const TEXT_HASH_META_KEY = '_encypher_provenance_render_hash';

    /**
     * What stands in for content the signature does not cover.
     *
     * A block-level element, so text extraction treats it as a paragraph
     * boundary rather than running the sentences on either side together, and
     * empty, so it contributes no character to the signed text.
     */
    public const PLACEHOLDER = '<div class="encypher-unsigned-region"></div>';

    /**
     * Core shortcodes whose output is the author's own words and is the same
     * for every reader.
     *
     * `caption` and `wp_caption` are the same shortcode under its two names.
     */
    private const CORE_SIGNABLE_SHORTCODES = [
        'caption',
        'wp_caption',
        'gallery',
        'audio',
        'video',
        'playlist',
    ];

    /**
     * Blocks the shortcode allowlist decides rather than the block rules: a
     * shortcode block holds a shortcode.
     */
    private const BLOCKS_LEFT_TO_SHORTCODE_RULE = ['core/shortcode'];

    /**
     * Core's own autoembed patterns (WP_Embed::autoembed): a URL alone on its
     * line, or alone in its own paragraph, becomes somebody else's embed at
     * render time, so it is not part of the signed text.
     */
    private const AUTOEMBED_LINE_PATTERN = '#^(\s*)(https?://[^\s<>"]+)(\s*)$#im';
    private const AUTOEMBED_PARAGRAPH_PATTERN = '#<p(?: [^>]*)?>\s*https?://[^\s<>"]+\s*</p>#i';

    /** The last render built in this request, by its inputs. */
    private static string $memo_key = '';

    private static string $memo_html = '';

    /**
     * The shortcodes this site signs.
     *
     * Empty by default: a shortcode's output is a plugin's, and a plugin can
     * change it on update or make it depend on the reader or the clock. A
     * publisher names the ones that are stable, on the Advanced screen or
     * through the `encypher_signable_shortcodes` filter.
     *
     * @return array<int,string>
     */
    public static function signable_shortcodes(): array
    {
        $tags = self::CORE_SIGNABLE_SHORTCODES;
        foreach (self::configured_list('signable_shortcodes') as $tag) {
            $tags[] = $tag;
        }
        $tags = self::filtered('encypher_signable_shortcodes', $tags);

        return self::clean_names($tags, '/\A[A-Za-z0-9_\-]+\z/');
    }

    /**
     * The dynamic blocks this site signs.
     *
     * Empty by default, for the same reason as the shortcode list: a dynamic
     * block's callback is a plugin's, and its output can change with the
     * reader, the clock or the next update. A publisher names the ones that
     * are stable, on the Advanced screen or through the
     * `encypher_signable_blocks` filter.
     *
     * @return array<int,string> Block names, such as `acme/fact-box`.
     */
    public static function signable_blocks(): array
    {
        $names = self::filtered('encypher_signable_blocks', self::configured_list('signable_blocks'));

        return self::clean_names($names, '/\A[a-z0-9][a-z0-9\-]*\/[a-z0-9][a-z0-9\-]*\z/');
    }

    /**
     * The stable render of one post's content.
     *
     * @param object|null $post    The post, set up as it would be on its own
     *                             page while the render runs.
     * @param string      $content The post's marker-free content.
     */
    public static function html(?object $post, string $content): string
    {
        if ('' === trim($content)) {
            return $content;
        }
        $key = (int) ($post->ID ?? 0) . '|' . md5($content) . '|' . self::fingerprint();
        if ($key === self::$memo_key) {
            return self::$memo_html;
        }

        // Core's the_content order: autoembed (8), do_blocks (9),
        // wptexturize, wpautop and shortcode_unautop (10), capital_P_dangit
        // and do_shortcode (11), convert_smilies (20). A shortcode's own
        // output is never texturized or given paragraphs by core, so it is
        // not here either. Core skips wpautop for content that has blocks,
        // and so does this.
        $has_blocks = function_exists('has_blocks') ? has_blocks($content) : false !== strpos($content, '<!-- wp:');
        $rendered = self::placeholder_unsigned_embeds($content);
        $rendered = self::placeholder_unsigned_blocks($rendered);
        $restore_user = self::enter_no_user();
        $restore = self::enter_post_context($post);
        try {
            $rendered = self::render_blocks($rendered);
            $rendered = self::placeholder_unsigned_shortcodes($rendered);
            foreach (
                [
                    'wptexturize',
                    'wpautop',
                    'shortcode_unautop',
                    'capital_P_dangit',
                    'do_shortcode',
                    'convert_smilies',
                ] as $step
            ) {
                if (function_exists($step) && ! ($has_blocks && 'wpautop' === $step)) {
                    $rendered = (string) $step($rendered);
                }
            }
        } finally {
            $restore();
            $restore_user();
        }

        self::$memo_key = $key;
        self::$memo_html = $rendered;

        return $rendered;
    }

    /**
     * Every top-level block rendered, the way do_blocks() renders them.
     *
     * Not do_blocks() itself: called while the_content runs, it unhooks
     * core's wpautop for the rest of that pass and restores it only on the
     * next the_content call, which then loses its paragraphs. Whether
     * wpautop runs here is decided in html(), as core decides it.
     */
    private static function render_blocks(string $content): string
    {
        if (! function_exists('parse_blocks') || ! function_exists('render_block')) {
            return $content;
        }
        $rendered = '';
        foreach (parse_blocks($content) as $block) {
            $rendered .= (string) render_block($block);
        }

        return $rendered;
    }

    /**
     * Render as nobody, and give back the undo.
     *
     * Rule: a sign-time render never runs as the user in the request. The
     * work this plugin schedules renders off the request: the signing
     * worker, the drift queue (SignedDelivery::run_drift_queue()) and the
     * page-record job, which a save that moves a page break schedules
     * rather than rendering in the editor's request. The one render that
     * can still reach a request with a user, an explicit inline sign, runs
     * through here as nobody. A block or shortcode that shows more to a
     * member or an editor must give every one of them the same answer, the
     * one a visitor with no account gets, or the signature would cover words
     * most readers never see and a drift check would disagree with the
     * signature it checks.
     *
     * The global user object, and the legacy globals setup_userdata() keeps
     * beside it, are swapped and then put back as they were, the original
     * object itself. wp_set_current_user() would fire 'set_current_user'
     * twice, re-initialising whatever listens to it for the rest of an
     * editor's save request, and would rebuild the user on the way back,
     * losing any capability change made to it in memory.
     *
     * @return callable():void
     */
    private static function enter_no_user(): callable
    {
        $previous = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        if ($previous < 1 || ! class_exists('WP_User') || ! ($GLOBALS['current_user'] ?? null) instanceof \WP_User) {
            return static function (): void {
            };
        }
        // What setup_userdata() leaves for a user who is not there.
        $nobody = [
            'current_user' => new \WP_User(0),
            'user_ID' => 0,
            'user_level' => 0,
            'userdata' => null,
            'user_login' => '',
            'user_email' => '',
            'user_url' => '',
            'user_identity' => '',
        ];
        $saved = [];
        foreach ($nobody as $name => $value) {
            if (array_key_exists($name, $GLOBALS)) {
                $saved[$name] = $GLOBALS[$name];
            }
            // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- swapped for the render and restored, the original objects, by the closure below.
            $GLOBALS[$name] = $value;
        }

        return static function () use ($nobody, $saved): void {
            foreach (array_keys($nobody) as $name) {
                if (array_key_exists($name, $saved)) {
                    // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- puts back exactly what enter_no_user() found.
                    $GLOBALS[$name] = $saved[$name];
                } else {
                    unset($GLOBALS[$name]);
                }
            }
        };
    }

    /**
     * The stable render of a post as it is stored now.
     *
     * The render is remembered by the article and by a fingerprint of the
     * plugins and shortcode names in play, and a plugin that changes what its
     * shortcode SAYS moves none of those. A caller asking "what does this
     * article render as right now" calls forget() first.
     */
    public static function for_post(int $post_id): string
    {
        $post = get_post($post_id);
        if (! $post) {
            return '';
        }
        $parser = new HtmlParser();

        return self::html(
            $post,
            $parser->sanitize_wp_block_comments($parser->clean_author_content((string) $post->post_content))
        );
    }

    /** Forget the render this request remembers. */
    public static function forget(): void
    {
        self::$memo_key = '';
        self::$memo_html = '';
    }

    /**
     * What this site's rendering depends on, cheaply.
     *
     * A shortcode or block plugin that is switched on or off, or a change to
     * the publisher's allowlists, changes the stable render without touching
     * the article, so a remembered render must not outlive it.
     */
    public static function fingerprint(): string
    {
        $tags = isset($GLOBALS['shortcode_tags']) && is_array($GLOBALS['shortcode_tags'])
            ? array_keys($GLOBALS['shortcode_tags'])
            : [];
        sort($tags);
        $plugins = function_exists('get_option') ? get_option('active_plugins', []) : [];
        $plugins = is_array($plugins) ? $plugins : [];
        sort($plugins);
        $dynamic = array_keys(self::dynamic_block_types());
        sort($dynamic);

        return md5(
            (defined('ENCYPHER_PROVENANCE_VERSION') ? ENCYPHER_PROVENANCE_VERSION : '')
            . '|' . implode(',', $tags)
            . '|' . implode(',', $plugins)
            . '|' . implode(',', $dynamic)
            . '|' . implode(',', self::signable_shortcodes())
            . '|' . implode(',', self::signable_blocks())
        );
    }

    /**
     * Whether a post's current signature was built on this basis.
     */
    public static function is_current_basis(int $post_id): bool
    {
        return self::BASIS === (string) get_post_meta($post_id, self::BASIS_META_KEY, true);
    }

    /**
     * Every global generate_postdata() describes, and the post itself.
     *
     * Core's `wp_reset_postdata()` restores from the main query, and does
     * nothing at all when that query has no post, which is exactly the
     * situation signing runs in: a cron or queue request with no loop. So
     * this context restores them itself, by value and by existence.
     *
     * @var list<string>
     */
    private const POSTDATA_GLOBALS = [
        'post',
        'id',
        'authordata',
        'currentday',
        'currentmonth',
        'page',
        'pages',
        'multipage',
        'more',
        'numpages',
    ];

    /**
     * Put the post in front of the render the way its own page does, and give
     * back the undo.
     *
     * A block or shortcode that reads the current post - a caption that asks
     * for the attachment, a gallery that defaults to this post's children -
     * gets the same answer here as it does on the page. The globals come from
     * generate_postdata(), not setup_postdata(), so the `the_post` action does
     * not fire: a view counter or an analytics listener has no business
     * seeing a signing worker. Nothing of this is left behind: a signing
     * worker runs many posts in one request, and the second must not inherit
     * the first's pagination counters or author.
     *
     * @return callable():void
     */
    private static function enter_post_context(?object $post): callable
    {
        $elements = null !== $post && function_exists('generate_postdata')
            ? generate_postdata($post)
            : false;
        if (! is_array($elements)) {
            return static function (): void {
            };
        }
        $snapshot = [];
        foreach (self::POSTDATA_GLOBALS as $name) {
            $snapshot[$name] = array_key_exists($name, $GLOBALS)
                ? ['set' => true, 'value' => $GLOBALS[$name]]
                : ['set' => false, 'value' => null];
        }
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the signed render must see the post it covers; every postdata global is restored below.
        $GLOBALS['post'] = $post;
        foreach ($elements as $name => $value) {
            if (in_array($name, self::POSTDATA_GLOBALS, true)) {
                // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- what setup_postdata() would set, restored below.
                $GLOBALS[$name] = $value;
            }
        }

        return static function () use ($snapshot): void {
            foreach ($snapshot as $name => $previous) {
                if ($previous['set']) {
                    // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restoring the exact value this render replaced.
                    $GLOBALS[$name] = $previous['value'];
                    continue;
                }
                // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the global did not exist before this render.
                unset($GLOBALS[$name]);
            }
        };
    }

    /**
     * Keep every block callback this site has not nominated out of the
     * signed text.
     *
     * The block tree is walked, nested blocks included. A block the parser
     * already leaves out of the canonical text becomes a placeholder. A
     * registered dynamic block that is not on the publisher's list never has
     * its callback run: what the author saved inside it is kept, and its
     * comment delimiters are dropped, so render_block() treats it as plain
     * markup. That keeps the words of core blocks whose callbacks only
     * decorate saved markup (heading, list, image, gallery) in the signature,
     * while a latest-posts list, an ad rotator or a price block, which save
     * nothing, contribute a placeholder and nothing else.
     */
    private static function placeholder_unsigned_blocks(string $content): string
    {
        if (
            false === strpos($content, '<!-- wp:')
            || ! function_exists('parse_blocks')
            || ! function_exists('serialize_blocks')
        ) {
            return $content;
        }
        $skipped = [];
        foreach (HtmlParser::WP_SKIP_BLOCKS as $comment) {
            $skipped[self::block_name($comment)] = true;
        }
        foreach (self::BLOCKS_LEFT_TO_SHORTCODE_RULE as $name) {
            unset($skipped[$name]);
        }
        $unrendered = self::dynamic_block_types();
        foreach (array_merge(self::signable_blocks(), self::BLOCKS_LEFT_TO_SHORTCODE_RULE) as $name) {
            unset($unrendered[$name]);
        }

        return (string) serialize_blocks(self::placeholder_blocks(parse_blocks($content), $skipped, $unrendered));
    }

    /**
     * @param array<int,array<string,mixed>> $blocks     Parsed blocks.
     * @param array<string,true>             $skipped    Blocks left out whole.
     * @param array<string,true>             $unrendered Dynamic blocks whose callback must not run.
     * @return array<int,array<string,mixed>>
     */
    private static function placeholder_blocks(array $blocks, array $skipped, array $unrendered): array
    {
        foreach ($blocks as $index => $block) {
            $name = is_string($block['blockName'] ?? null) ? $block['blockName'] : '';
            if ('' !== $name && isset($skipped[$name])) {
                $blocks[$index] = self::placeholder_block();
                continue;
            }
            if (! empty($block['innerBlocks']) && is_array($block['innerBlocks'])) {
                $blocks[$index]['innerBlocks'] = self::placeholder_blocks($block['innerBlocks'], $skipped, $unrendered);
            }
            if ('' === $name || ! isset($unrendered[$name])) {
                continue;
            }
            $saved = implode('', array_filter((array) ($block['innerContent'] ?? []), 'is_string'));
            if ('' === trim($saved) && empty($block['innerBlocks'])) {
                $blocks[$index] = self::placeholder_block();
                continue;
            }
            $blocks[$index]['blockName'] = null;
            $blocks[$index]['attrs'] = [];
        }

        return $blocks;
    }

    /** A parsed freeform block holding only the placeholder. */
    private static function placeholder_block(): array
    {
        return [
            'blockName' => null,
            'attrs' => [],
            'innerBlocks' => [],
            'innerHTML' => self::PLACEHOLDER,
            'innerContent' => [self::PLACEHOLDER],
        ];
    }

    /**
     * Every registered block type whose output a callback produces.
     *
     * @return array<string,true>
     */
    private static function dynamic_block_types(): array
    {
        if (! class_exists('WP_Block_Type_Registry')) {
            return [];
        }
        $dynamic = [];
        foreach (\WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type) {
            if (is_object($type) && method_exists($type, 'is_dynamic') && $type->is_dynamic()) {
                $dynamic[(string) $name] = true;
            }
        }

        return $dynamic;
    }

    /** `wp:file` is `core/file`; `wp:acme/box` is `acme/box`. */
    private static function block_name(string $comment_name): string
    {
        $name = substr($comment_name, 3);

        return false === strpos($name, '/') ? 'core/' . $name : $name;
    }

    /**
     * Replace the bare URLs core would turn into somebody else's embed.
     */
    private static function placeholder_unsigned_embeds(string $content): string
    {
        if (false === strpos($content, 'http')) {
            return $content;
        }
        $content = (string) preg_replace(self::AUTOEMBED_LINE_PATTERN, self::PLACEHOLDER, $content);

        return (string) preg_replace(self::AUTOEMBED_PARAGRAPH_PATTERN, self::PLACEHOLDER, $content);
    }

    /**
     * Replace every registered shortcode the publisher has not nominated.
     *
     * Only registered tags are touched. `[citation needed]` in an author's
     * sentence is text, and stays text, exactly as a reader sees it.
     */
    private static function placeholder_unsigned_shortcodes(string $content): string
    {
        if (false === strpos($content, '[')) {
            return $content;
        }
        $registered = isset($GLOBALS['shortcode_tags']) && is_array($GLOBALS['shortcode_tags'])
            ? array_keys($GLOBALS['shortcode_tags'])
            : [];
        if ([] === $registered) {
            return $content;
        }
        $unsigned = array_values(array_diff($registered, self::signable_shortcodes()));
        if ([] === $unsigned || ! function_exists('get_shortcode_regex')) {
            return $content;
        }
        $pattern = '/' . get_shortcode_regex($unsigned) . '/s';
        $replaced = preg_replace_callback(
            $pattern,
            static function (array $match): string {
                // An author escaped it with double brackets: it is text.
                if ('[' === ($match[1] ?? '') && ']' === ($match[6] ?? '')) {
                    return $match[0];
                }

                return self::PLACEHOLDER;
            },
            $content
        );

        return is_string($replaced) ? $replaced : $content;
    }

    /**
     * One comma list from the publisher's settings.
     *
     * @return array<int,string>
     */
    private static function configured_list(string $key): array
    {
        $settings = get_option('encypher_provenance_settings', []);
        $configured = is_array($settings) && isset($settings[$key]) ? (string) $settings[$key] : '';

        return array_values(array_filter(array_map('trim', explode(',', $configured)), 'strlen'));
    }

    /**
     * @param array<int,string> $values
     * @return array<int,mixed>
     */
    private static function filtered(string $hook, array $values): array
    {
        if (! function_exists('apply_filters')) {
            return $values;
        }
        $filtered = apply_filters($hook, $values);

        return is_array($filtered) ? $filtered : $values;
    }

    /**
     * @param array<int,mixed> $names
     * @return array<int,string>
     */
    private static function clean_names(array $names, string $pattern): array
    {
        $clean = [];
        foreach ($names as $name) {
            $name = trim((string) $name);
            if ('' !== $name && 1 === preg_match($pattern, $name)) {
                $clean[$name] = true;
            }
        }

        return array_keys($clean);
    }
}

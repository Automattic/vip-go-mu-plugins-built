<?php
/**
 * The Publisher Program notice on the site's Terms page.
 *
 * Members publish a short AI-use notice on their Terms page within 30 days of
 * joining. Encypher renders the text for the member (it names the publisher
 * and its license contact) and reports it in the account projection as
 * `publisher_program.ai_notice`. This screen puts that text on a page the
 * publisher picks, or on a new Terms page, between two marker comments:
 *
 *   <!-- encypher:ai-notice version="1.0" sha256="..." -->
 *   ...paragraph block...
 *   <!-- /encypher:ai-notice -->
 *
 * The markers let the plugin replace its own block when Encypher changes the
 * text, and never add a second one. The page address is reported to Encypher
 * with the next status sync, so the weekly notice check knows where to look.
 *
 * Writing the page must not trigger this plugin's own signing or its
 * publication hold: the notice is a site setting, not an article. A scoped
 * flag, restored in `finally`, tells those hooks to stand aside for exactly
 * this one write.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

use WP_Error;

if (! defined('ABSPATH')) {
    exit;
}

if (! class_exists(Access::class, false)) {
    require_once __DIR__ . '/class-encypher-access.php';
}

final class TermsNotice
{
    /**
     * The notice's own screen. Administrators manage the notice as a section
     * of Encypher > Advanced and are sent there. Writing the notice needs
     * only edit_pages, so an Editor, who cannot open Advanced, keeps this
     * address as a hidden notice-only screen. Encypher's dashboard and its
     * emails link sites here.
     */
    public const LEGACY_PAGE_SLUG = 'encypher-provenance-notice';
    /** Where the notice lives for administrators: a section of Encypher > Advanced. */
    public const SECTION_ANCHOR = 'encypher-terms-notice';
    public const OPTION_KEY = 'encypher_provenance_ai_notice';
    public const CAPABILITY = 'edit_pages';
    public const NONCE_ACTION = 'encypher_provenance_notice';
    public const POST_ACTION = 'encypher_provenance_notice';
    /** Fired after the notice is written, so the next status sync reports the page. */
    public const WRITTEN_ACTION = 'encypher_provenance_terms_notice_written';

    private const BLOCK_PATTERN = '/<!-- encypher:ai-notice version="[^"]*" sha256="[^"]*" -->.*?<!-- \/encypher:ai-notice -->\n?/s';

    private static bool $writing = false;

    public static function register_hooks(): void
    {
        // The notice is a section of Advanced, so it needs no menu entry of
        // its own and the menu matches the tab bar. The hidden screen keeps
        // the address working for an Editor.
        add_action('admin_menu', [self::class, 'register_notice_screen'], 13);
        add_action('admin_init', [self::class, 'redirect_legacy_screen'], 1);
        add_action('admin_post_' . self::POST_ACTION, [self::class, 'handle_save']);
        add_action('encypher_provenance_account_projection_updated', [self::class, 'maybe_refresh']);
    }

    /**
     * Whether the notice is being written right now. Signing and the
     * publication hold skip the save while this is true.
     */
    public static function is_writing(): bool
    {
        return self::$writing;
    }

    /**
     * The notice-only screen, registered with no parent so it appears in no
     * menu, under the capability writing the notice needs.
     */
    public static function register_notice_screen(): void
    {
        add_submenu_page(
            '',
            __('Terms-page notice', 'encypher-provenance'),
            __('Terms-page notice', 'encypher-provenance'),
            self::CAPABILITY,
            self::LEGACY_PAGE_SLUG,
            [self::class, 'render_notice_screen']
        );
    }

    /** Whether this user manages the notice from Encypher > Advanced. */
    private static function uses_advanced(): bool
    {
        return current_user_can(Access::MANAGE_SETTINGS);
    }

    /**
     * Where this user manages the notice, with the outcome of the last save
     * when there is one: the section on Advanced for an administrator, the
     * notice-only screen for everyone else.
     *
     * @param array<string,string> $outcome status and menu outcomes to show.
     */
    public static function section_url(array $outcome = []): string
    {
        if (! self::uses_advanced()) {
            return add_query_arg(
                array_merge(['page' => self::LEGACY_PAGE_SLUG], array_filter($outcome)),
                admin_url('admin.php')
            );
        }
        return add_query_arg(
            array_merge(['page' => 'encypher-advanced'], array_filter($outcome)),
            admin_url('admin.php')
        ) . '#' . self::SECTION_ANCHOR;
    }

    /**
     * Where an administrator who opens the notice screen belongs: the
     * section on Advanced, keeping any save outcome. '' for anyone else and
     * for any other screen.
     */
    public static function legacy_screen_redirect(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing of a GET for an admin screen; changes no state.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if (self::LEGACY_PAGE_SLUG !== $page || ! self::uses_advanced()) {
            return '';
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only outcome flags carried across the redirect.
        $outcome = array_map(static fn($value): string => sanitize_key(wp_unslash((string) $value)), array_intersect_key($_GET, array_flip(['encypher_notice', 'encypher_notice_menu'])));
        return self::section_url($outcome);
    }

    /** admin_init: send an administrator from the notice screen to Advanced. */
    public static function redirect_legacy_screen(): void
    {
        $target = self::legacy_screen_redirect();
        if ('' === $target) {
            return;
        }
        wp_safe_redirect($target);
        exit;
    }

    /** The notice-only screen: the heading and the notice section. */
    public static function render_notice_screen(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            return;
        }
        echo '<div class="wrap encypher-terms-notice-screen"><h1>' . esc_html__('Terms-page notice', 'encypher-provenance') . '</h1>';
        self::render_section();
        echo '</div>';
    }

    /**
     * The notice as block markup between its markers. The text is escaped;
     * `**bold**` is the only markup the server's text may carry.
     *
     * @param array{version:string,variant:string,sha256:string,text:string} $notice
     */
    public static function render_block(array $notice): string
    {
        $paragraphs = preg_split('/\R\s*\R/', trim((string) $notice['text'])) ?: [];
        $blocks = '';
        foreach ($paragraphs as $paragraph) {
            $paragraph = trim((string) preg_replace('/\s*\R\s*/', ' ', $paragraph));
            if ('' === $paragraph) {
                continue;
            }
            $html = (string) preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', esc_html($paragraph));
            $blocks .= "<!-- wp:paragraph -->\n<p>" . $html . "</p>\n<!-- /wp:paragraph -->\n";
        }
        return sprintf(
            '<!-- encypher:ai-notice version="%s" sha256="%s" -->' . "\n%s" . '<!-- /encypher:ai-notice -->' . "\n",
            esc_attr((string) $notice['version']),
            esc_attr((string) $notice['sha256']),
            $blocks
        );
    }

    /** Whether page content already carries a notice block. */
    public static function has_block(string $content): bool
    {
        return 1 === preg_match(self::BLOCK_PATTERN, $content);
    }

    /**
     * Content with exactly one current notice block: the first existing block
     * is replaced in place and any further copies are removed; a page with no
     * block gets it appended.
     *
     * @param array{version:string,variant:string,sha256:string,text:string} $notice
     */
    public static function apply_block(string $content, array $notice): string
    {
        $block = self::render_block($notice);
        if (! self::has_block($content)) {
            $trimmed = rtrim($content);
            return ('' === $trimmed ? '' : $trimmed . "\n\n") . $block;
        }
        $replaced = false;
        return (string) preg_replace_callback(
            self::BLOCK_PATTERN,
            static function () use ($block, &$replaced): string {
                if ($replaced) {
                    return '';
                }
                $replaced = true;
                return $block;
            },
            $content
        );
    }

    /**
     * Write the notice into one page.
     *
     * @param array{version:string,variant:string,sha256:string,text:string} $notice
     * @return true|WP_Error
     */
    public static function write_to_page(int $page_id, array $notice)
    {
        $page = get_post($page_id);
        if (! is_object($page) || 'page' !== (string) ($page->post_type ?? '')) {
            return new WP_Error('notice_page_missing', __('That page no longer exists. Choose another page.', 'encypher-provenance'));
        }
        $content = self::apply_block((string) $page->post_content, $notice);
        $previous = self::$writing;
        self::$writing = true;
        try {
            $result = wp_update_post(['ID' => $page_id, 'post_content' => $content], true);
        } finally {
            self::$writing = $previous;
        }
        if (is_wp_error($result)) {
            return $result;
        }
        self::remember($page_id, $notice);
        return true;
    }

    /**
     * Publish a new Terms page holding only the notice.
     *
     * @param array{version:string,variant:string,sha256:string,text:string} $notice
     * @return int|WP_Error The new page id.
     */
    public static function create_page(array $notice)
    {
        $previous = self::$writing;
        self::$writing = true;
        try {
            $page_id = wp_insert_post([
                'post_type' => 'page',
                'post_status' => 'publish',
                'post_title' => __('Terms', 'encypher-provenance'),
                'post_content' => self::render_block($notice),
            ], true);
        } finally {
            self::$writing = $previous;
        }
        if (is_wp_error($page_id)) {
            return $page_id;
        }
        self::remember((int) $page_id, $notice);
        return (int) $page_id;
    }

    /**
     * Rewrite the block when Encypher changed the notice text.
     *
     * Only a page that still carries the block is rewritten: a publisher who
     * removed it chose to, and the screen says the notice is missing instead
     * of putting it back behind their back.
     *
     * @return string One of none|current|missing|rewritten|failed.
     */
    public static function maybe_refresh(): string
    {
        $notice = AccountProjection::ai_notice();
        $state = self::stored();
        $page_id = (int) ($state['page_id'] ?? 0);
        if (null === $notice || $page_id <= 0) {
            return 'none';
        }
        if (hash_equals($notice['sha256'], (string) ($state['sha256'] ?? ''))) {
            return 'current';
        }
        $page = get_post($page_id);
        if (! is_object($page) || ! self::has_block((string) $page->post_content)) {
            return 'missing';
        }
        return true === self::write_to_page($page_id, $notice) ? 'rewritten' : 'failed';
    }

    /**
     * The published page that carries the notice, as an https URL on this
     * site's host or a subdomain of it, or '' when there is none to report.
     */
    public static function terms_page_url(): string
    {
        $page_id = (int) (self::stored()['page_id'] ?? 0);
        if ($page_id <= 0) {
            return '';
        }
        $page = get_post($page_id);
        if (! is_object($page) || 'publish' !== (string) ($page->post_status ?? '') || ! self::has_block((string) $page->post_content)) {
            return '';
        }
        $url = (string) get_permalink($page_id);
        $site_host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        $parts = wp_parse_url($url);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        if (
            ! is_array($parts)
            || 'https' !== ($parts['scheme'] ?? '')
            || '' === $site_host
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || strlen($url) > 2048
            || 1 === preg_match('/[\x00-\x20\x7f]/', $url)
            || ($host !== $site_host && ! str_ends_with($host, '.' . $site_host))
        ) {
            return '';
        }
        return $url;
    }

    /**
     * The registered menu location to use for a footer link: the first one
     * whose slug or label names a footer, or '' when the theme has none.
     *
     * @param array<string,string> $locations get_registered_nav_menus().
     */
    public static function footer_location(array $locations): string
    {
        foreach ($locations as $slug => $label) {
            if (false !== stripos((string) $slug, 'footer') || false !== stripos((string) $label, 'footer')) {
                return (string) $slug;
            }
        }
        return '';
    }

    /**
     * Link the Terms page from the theme's footer menu.
     *
     * @return string One of added|exists|no_location|failed.
     */
    public static function add_footer_link(int $page_id): string
    {
        $location = self::footer_location(get_registered_nav_menus());
        if ('' === $location) {
            return 'no_location';
        }
        $assigned = get_nav_menu_locations();
        $menu_id = (int) ($assigned[$location] ?? 0);
        if ($menu_id <= 0) {
            $menu_id = wp_create_nav_menu(__('Footer links', 'encypher-provenance'));
            if (is_wp_error($menu_id)) {
                return 'failed';
            }
            $assigned[$location] = (int) $menu_id;
            set_theme_mod('nav_menu_locations', $assigned);
        }
        $items = wp_get_nav_menu_items($menu_id);
        foreach (is_array($items) ? $items : [] as $item) {
            if ('page' === (string) ($item->object ?? '') && $page_id === (int) ($item->object_id ?? 0)) {
                return 'exists';
            }
        }
        $item_id = wp_update_nav_menu_item((int) $menu_id, 0, [
            'menu-item-object-id' => $page_id,
            'menu-item-object' => 'page',
            'menu-item-type' => 'post_type',
            'menu-item-status' => 'publish',
            'menu-item-title' => get_the_title($page_id),
        ]);
        return is_wp_error($item_id) ? 'failed' : 'added';
    }

    /**
     * Apply one submitted form. Capability and nonce are checked here, so
     * nothing reaches a page without both.
     *
     * @param array<string,mixed> $input Unslashed POST fields.
     * @return array{status:string,page_id:int,menu:string}
     */
    public static function process_save(array $input): array
    {
        $result = ['status' => 'forbidden', 'page_id' => 0, 'menu' => ''];
        if (! current_user_can(self::CAPABILITY)) {
            return $result;
        }
        $nonce = is_string($input['_wpnonce'] ?? null) ? $input['_wpnonce'] : '';
        if ('' === $nonce || ! wp_verify_nonce($nonce, self::NONCE_ACTION)) {
            $result['status'] = 'bad_nonce';
            return $result;
        }
        $notice = AccountProjection::ai_notice();
        if (null === $notice) {
            $result['status'] = 'no_notice';
            return $result;
        }

        if ('create' === ($input['mode'] ?? '')) {
            if (! current_user_can('publish_pages')) {
                return $result;
            }
            $created = self::create_page($notice);
            if (is_wp_error($created)) {
                $result['status'] = 'failed';
                return $result;
            }
            $page_id = $created;
        } else {
            $page_id = absint($input['page_id'] ?? 0);
            if ($page_id <= 0) {
                $result['status'] = 'no_page';
                return $result;
            }
            if (! current_user_can('edit_post', $page_id)) {
                return $result;
            }
            if (true !== self::write_to_page($page_id, $notice)) {
                $result['status'] = 'failed';
                return $result;
            }
        }

        $result['status'] = 'written';
        $result['page_id'] = $page_id;
        if (! empty($input['footer_link'])) {
            $result['menu'] = current_user_can('edit_theme_options') ? self::add_footer_link($page_id) : 'forbidden';
        }
        do_action(self::WRITTEN_ACTION, $page_id);
        return $result;
    }

    public static function handle_save(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- process_save() verifies the nonce before reading anything else.
        $input = wp_unslash($_POST);
        $result = self::process_save(is_array($input) ? $input : []);
        if ('forbidden' === $result['status'] || 'bad_nonce' === $result['status']) {
            wp_die(esc_html__('You are not allowed to change the Terms-page notice.', 'encypher-provenance'), '', ['response' => 403]);
        }
        wp_safe_redirect(self::section_url([
            'encypher_notice' => $result['status'],
            'encypher_notice_menu' => $result['menu'],
        ]));
        exit;
    }

    /**
     * The notice section on Encypher > Advanced. A user who cannot edit
     * pages gets nothing, because every action in it writes a page.
     */
    public static function render_section(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            return;
        }
        $notice = AccountProjection::ai_notice();
        $program = AccountProjection::publisher_program();
        $state = self::stored();
        $page_id = (int) ($state['page_id'] ?? 0);
        $page = $page_id > 0 ? get_post($page_id) : null;
        $page_has_block = is_object($page) && self::has_block((string) $page->post_content);
        $page_is_current = $page_has_block && null !== $notice && hash_equals($notice['sha256'], (string) ($state['sha256'] ?? ''));
        $footer_location = null === $notice ? '' : self::footer_location(get_registered_nav_menus());
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect outcome written by handle_save().
        $outcome = isset($_GET['encypher_notice']) ? sanitize_key(wp_unslash($_GET['encypher_notice'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect outcome written by handle_save().
        $menu_outcome = isset($_GET['encypher_notice_menu']) ? sanitize_key(wp_unslash($_GET['encypher_notice_menu'])) : '';

        include dirname(__DIR__) . '/admin/partials/terms-notice-page.php';
    }

    /**
     * @param array{version:string,variant:string,sha256:string,text:string} $notice
     */
    private static function remember(int $page_id, array $notice): void
    {
        update_option(self::OPTION_KEY, [
            'page_id' => $page_id,
            'version' => $notice['version'],
            'sha256' => $notice['sha256'],
            'written_at' => time(),
        ], false);
    }

    /**
     * @return array<string,mixed>
     */
    private static function stored(): array
    {
        $stored = get_option(self::OPTION_KEY, []);
        return is_array($stored) ? $stored : [];
    }
}

<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/class-encypher-vip-media-delivery.php';
if (! class_exists(ReportUrl::class, false)) {
    require_once __DIR__ . '/class-encypher-report-url.php';
}
require_once __DIR__ . '/class-encypher-rsl-export.php';
require_once __DIR__ . '/class-encypher-reader-verdict.php';
require_once __DIR__ . '/class-encypher-content-status.php';
require_once __DIR__ . '/class-encypher-capabilities.php';
require_once __DIR__ . '/class-encypher-publisher-publication.php';
require_once __DIR__ . '/class-encypher-signed-delivery.php';
require_once __DIR__ . '/class-encypher-rest-delivery.php';
require_once __DIR__ . '/class-encypher-stable-render.php';

/**
 * Handles frontend display of C2PA badges and verification links.
 *
 * Provides optional badges on posts to indicate C2PA protection
 * and links for public verification.
 */
class Frontend
{

    /**
     * Where the visible AI disclosure sits: under the headline, or beside the
     * About this article control.
     */
    public const AI_LABEL_PLACEMENTS = ['headline', 'control'];

    /**
     * Where the reader control sits on an article.
     *
     * `bottom` and `top` ride the content filter, so they land inside the
     * article column and inherit its padding. `below-title` puts the control
     * directly under the headline: after the core/post-title block on a block
     * theme, at the head of the content on a classic theme. `bottom-right`
     * floats, and is still held to the width of the content column so it never
     * sits against the window edge.
     *
     * This is the one list. The Reader experience screen and the settings
     * sanitizer both read it, so a position cannot be offered on one screen and
     * rejected by the other.
     */
    public const BADGE_POSITIONS = ['bottom', 'top', 'below-title', 'bottom-right'];

    /**
     * Register hooks for frontend display.
     */
    public function register_hooks(): void
    {
        // wptexturize asks this core filter once per request before rewriting
        // punctuation. An article signed on its stable render was signed with
        // wptexturize already applied, so smart quotes are part of the signed
        // text and the filter stays on. Only an article signed from raw
        // post_content, before 2.6.1, needs it off, because its signed text
        // carries the author's straight quotes.
        add_filter('run_wptexturize', [$this, 'allow_wptexturize'], 10, 1);

        // WS1: single final-priority render pipeline closes the mutation
        // window within each the_content pass.
        add_filter('the_content', [$this, 'render_provenance_output'], PHP_INT_MAX);
        // A headless site's reader gets the article from a REST post
        // response instead, which never passes through a template: its
        // `encypher` field carries the signature placed on content.rendered.
        add_action('rest_api_init', [RestDelivery::class, 'register_field']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_frontend_assets']);

        // The below-title position on a block theme. The headline is its own
        // block, rendered by the template before the content block, so the
        // control is appended to that block's own output rather than guessed
        // at from the content. Never the_title: that filter runs for menus,
        // widgets, the admin, feeds and REST, and the control belongs to none
        // of them.
        add_filter('render_block', [$this, 'maybe_add_below_title_control'], 10, 3);

        // Whether a headline is the article's own or one a listing is showing
        // cannot be read off the headline block: core/post-title declares
        // usesContext ["postId","postType","queryId"], and WP_Block copies only
        // declared keys, so the enclosing query's settings never reach it.
        // These two track the Query Loops that are open around it instead,
        // from each loop block's own attributes.
        add_filter('pre_render_block', [$this, 'note_query_block_start'], PHP_INT_MAX, 2);
        add_filter('render_block', [$this, 'note_query_block_end'], PHP_INT_MAX, 2);

        // The reader media payload is cached per post revision, but the facts
        // it depends on live on attachments and change without touching the
        // post. Editing a post, or writing any meta key that decides whether an
        // asset still has a resolvable claim, retires the cached payloads.
        add_action('clean_post_cache', [self::class, 'forget_reader_media']);
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $meta_action) {
            add_action($meta_action, [self::class, 'forget_reader_media_for_meta'], 10, 3);
        }
    }

    /**
     * Control WordPress smart punctuation for byte-bound signed content.
     */
    public function allow_wptexturize(bool $run_texturize): bool
    {
        if (! $run_texturize || ! is_singular()) {
            return $run_texturize;
        }

        $post_id = (int) get_queried_object_id();
        return $post_id <= 0
            || post_password_required($post_id)
            || ! RslExport::has_current_committed_text_provenance($post_id)
            || StableRender::is_current_basis($post_id);
    }

    /**
     * Final-priority render pipeline: place the signature on the page the
     * publisher rendered, then append the live-delivery marker and the badge
     * to the SAME result.
     *
     * The filter runs at PHP_INT_MAX so no later filter can move the markers,
     * and it takes the fully filtered content: the paywall has already
     * truncated it, the ad plugin has already inserted into it, the theme has
     * already added its own structure. None of that is thrown away. The
     * signer's text is placed onto it where it appears, or the page is served
     * exactly as it came in.
     *
     * The signed-original image rewrite belongs to the same main content and
     * nothing else: an archive, a widget or a related-posts block that runs
     * the_content keeps its images as rendered.
     *
     * An excerpt is not the article. wp_trim_excerpt() runs the_content to
     * build one, and SEO plugins build their descriptions the same way, so
     * while get_the_excerpt is running the content crosses this filter
     * untouched: no marks, no delivery marker, no control.
     *
     * @param string $content Content after every other the_content filter.
     * @return string Final provenance-bearing output.
     */
    public function render_provenance_output(string $content): string
    {
        if (function_exists('doing_filter') && doing_filter('get_the_excerpt')) {
            return $content;
        }
        $main_content = is_singular() && in_the_loop() && is_main_query();
        if ($main_content) {
            $post_id = (int) get_the_ID();
            if ($post_id > 0 && post_password_required($post_id)) {
                // WordPress supplied its password form instead of post content.
                // It must cross this final filter byte-for-byte, with no
                // markers, delivery marker, media rewrite, or reader control.
                return $content;
            }
        }

        $marked = false;
        $scope = null;
        $content = $this->inject_provenance_markers($content, $marked, $scope);
        if ($main_content) {
            $content = VipMediaDelivery::rewrite_signed_image_tags($content);
        }
        $content = $this->append_live_delivery_marker($content, $marked, $scope);

        return $this->maybe_add_c2pa_badge($content, $marked);
    }

    /**
     * Append the invariant live-delivery marker.
     *
     * The delivery check must be able to confirm from the served document that
     * this exact post's current signed generation is what went out. It may NOT
     * depend on the reader badge: the badge is an optional presentation control
     * a publisher can switch off, and switching off a badge is not a delivery
     * failure. So the marker renders whenever the signature was placed on this
     * page, regardless of show_badge or media_badges, and never when it was
     * not: a page served unmarked carries no claim that it was delivered.
     *
     * The marker is evidence, not UI. It carries no verdict, no trust language,
     * and no label; it is hidden, out of the accessibility tree, and not
     * focusable or interactive. It never renders for unsigned content, for a
     * signing run still in flight, or for a stale generation, because the
     * currentness predicate is false in all three cases.
     *
     * One page of a paginated article carries only its own slice of the
     * signature, and its marker says so: `data-encypher-delivery-scope` is
     * `page`, and its token names that page.
     *
     * @param string     $content Rendered content.
     * @param bool       $marked  Whether the signature was placed on this page.
     * @param array|null $scope   What the placed marks cover, from SignedDelivery::mark().
     * @return string Content with the marker appended, or unchanged.
     */
    private function append_live_delivery_marker(string $content, bool $marked, ?array $scope = null): string
    {
        if (! $marked || ! is_singular() || ! in_the_loop() || ! is_main_query()) {
            return $content;
        }

        $post_id = (int) get_the_ID();
        if (
            $post_id <= 0
            || post_password_required($post_id)
            || ! RslExport::has_checkable_signed_text($post_id)
        ) {
            return $content;
        }

        $signing_generation = (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true);
        if ('' === $signing_generation) {
            return $content;
        }

        // Omitted rather than emitted empty: a blank attribute could be read as
        // a matched generation by a checker comparing string equality.
        $publication_generation = class_exists(PublicationAssurance::class)
            && method_exists(PublicationAssurance::class, 'publication_generation')
                ? (string) PublicationAssurance::publication_generation($post_id)
                : '';

        // The token says what this view carried: the whole signature, or one
        // page's slice of it. The check route answers only for a token it can
        // recompute, so a truncated view - which never gets this marker -
        // cannot ask about an article nobody showed its reader.
        $page_scope = is_array($scope) && 'page' === ($scope['scope'] ?? '');
        $marker = '<span class="encypher-provenance-live"'
            . ' data-encypher-live-post="' . esc_attr((string) $post_id) . '"'
            . ' data-encypher-delivery="' . esc_attr(SignedDelivery::delivery_token($post_id, $page_scope ? $scope : null)) . '"'
            . ' data-encypher-delivery-scope="' . ($page_scope ? 'page' : 'article') . '"'
            . ' data-encypher-live-signing-generation="' . esc_attr($signing_generation) . '"';
        if ('' !== $publication_generation) {
            $marker .= ' data-encypher-live-publication-generation="' . esc_attr($publication_generation) . '"';
        }
        $marker .= ' aria-hidden="true" hidden style="display:none"></span>';

        return $content . $marker;
    }

    /**
     * The stored reader settings, always as an array.
     *
     * @return array<string,mixed>
     */
    public static function settings(): array
    {
        $settings = get_option('encypher_provenance_settings', []);

        return is_array($settings) ? $settings : [];
    }

    /**
     * The effective reader presentation for one set of stored settings.
     *
     * Storage is a publisher's preference; this is what a reader actually gets.
     * Suppressing or replacing Encypher's reader branding requires the current
     * server `white_label` grant, so an unentitled site keeps the standard
     * control, the standard mark, and the Powered by line whatever is stored.
     *
     * @param array<string,mixed> $settings Stored reader settings.
     * @param bool|null           $entitled Override for the white-label grant.
     * @return array{show_badge:bool,badge_position:string,media_badges:bool,brand_logo_url:string,show_powered_by:bool,ai_disclosure_label:bool,ai_label_placement:string,white_label:bool}
     */
    public static function reader_view(array $settings, ?bool $entitled = null): array
    {
        $white_label = null === $entitled
            ? Capabilities::allows(Capabilities::WHITE_LABEL)
            : $entitled;
        $position = isset($settings['badge_position']) ? (string) $settings['badge_position'] : 'bottom';
        $label_placement = isset($settings['ai_label_placement'])
            ? (string) $settings['ai_label_placement']
            : 'headline';

        return [
            'show_badge'          => $white_label
                ? (! isset($settings['show_badge']) || (bool) $settings['show_badge'])
                : true,
            'badge_position'      => in_array($position, self::BADGE_POSITIONS, true)
                ? $position
                : 'bottom',
            'media_badges'        => ! array_key_exists('media_badges', $settings)
                || ! empty($settings['media_badges']),
            'brand_logo_url'      => $white_label ? self::brand_logo_url($settings) : '',
            'show_powered_by'     => $white_label
                ? (! isset($settings['powered_by_encypher']) || (bool) $settings['powered_by_encypher'])
                : true,
            'ai_disclosure_label' => ! array_key_exists('ai_disclosure_label', $settings)
                || ! empty($settings['ai_disclosure_label']),
            // D6. The label is a disclosure about the article, so it defaults
            // to the top of the article rather than to wherever the optional
            // check control happens to sit.
            'ai_label_placement'  => in_array($label_placement, self::AI_LABEL_PLACEMENTS, true)
                ? $label_placement
                : 'headline',
            'white_label'         => $white_label,
        ];
    }

    /**
     * Enqueue the reader assets, and only where a reader has something to do.
     *
     * A page with no verification record and no provenance-bearing media offers
     * no check, so shipping the dialog script, its stylesheet, and the whole
     * localized label table to it is pure weight on every long-tail archive hit
     * a large newsroom serves.
     */
    public function enqueue_frontend_assets(): void
    {
        if (! is_singular()) {
            return;
        }

        $post_id = function_exists('get_queried_object_id') ? (int) get_queried_object_id() : 0;
        if ($post_id <= 0 || post_password_required($post_id)) {
            return;
        }

        $settings = self::settings();
        $view = self::reader_view($settings);
        $signed_media = $view['media_badges'] ? $this->reader_signed_media($post_id) : [];
        $carries_provenance = ReaderVerdict::post_carries_text_provenance($post_id);
        // Under publish-first an article can be publicly readable, and carry a
        // visible AI disclosure, before any signature exists. That label needs
        // its stylesheet; it does not need the dialog script, because nothing
        // on the page offers a check yet.
        $labels_only = ! $carries_provenance
            && empty($signed_media)
            && '' !== self::ai_disclosure_markup(self::current_ai_declaration($post_id), $view);
        if (! $carries_provenance && empty($signed_media) && ! $labels_only) {
            return;
        }

        $css_path = dirname(__DIR__) . '/assets/css/frontend.css';
        $js_path = dirname(__DIR__) . '/assets/js/frontend.js';
        $css_version = defined('WP_DEBUG') && WP_DEBUG && is_file($css_path)
            ? (string) filemtime($css_path)
            : self::reader_asset_version();
        $js_version = defined('WP_DEBUG') && WP_DEBUG && is_file($js_path)
            ? (string) filemtime($js_path)
            : self::reader_asset_version();

        wp_enqueue_style(
            'encypher-frontend',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/css/frontend.css',
            [],
            $css_version
        );

        if ($labels_only) {
            return;
        }

        wp_enqueue_script(
            'encypher-frontend',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/frontend.js',
            [],
            $js_version,
            ['in_footer' => true, 'strategy' => 'defer']
        );

        $config = self::reader_config($view);
        // The dialog names the publisher's current declaration and the signed
        // record separately, so it needs the current one as well as whatever
        // the check returns.
        $config['declaredSourceType'] = self::current_ai_declaration($post_id);

        // Reader-facing media verification marks are enabled by default. They
        // are CLIENT-SIDE overlays only: the served the_content markup is never
        // mutated (the signed region must stay byte-exact). When enabled and
        // the post references provenance-bearing image, audio, or video files
        // that STILL have a resolvable claim, ship their canonical delivery
        // URLs so the script can position clickable marks.
        if (! empty($signed_media)) {
            $config['mediaBadges'] = true;
            $config['signedMedia'] = $signed_media;
            $config['postId']      = $post_id;
            self::add_verification_modal($post_id);
        }

        wp_localize_script('encypher-frontend', 'EncypherProvenanceFrontend', $config);
    }

    /**
     * The cache version of the reader stylesheet and script.
     *
     * The live page and the Reader experience preview load the same two files
     * and must ask for the same revision, or a cached copy of one shows a
     * reader a dialog the other no longer renders. Raise the suffix whenever
     * the reader dialog changes between plugin releases.
     */
    public static function reader_asset_version(): string
    {
        return ENCYPHER_PROVENANCE_VERSION . '-reader-3';
    }

    /**
     * The localized reader configuration: one label table for the whole reader
     * surface, so the browser renders the same translated words as the
     * server-rendered control it replaces.
     *
     * @param array<string,mixed> $view Output of reader_view().
     * @return array<string,mixed>
     */
    public static function reader_config(array $view): array
    {
        return [
            'restUrl'      => esc_url_raw(rest_url('encypher-provenance/v1/')),
            // The public check routes are anonymous by design. A nonce baked
            // into a full-page-cached document is expired for most readers who
            // receive it, and core answers an expired nonce with 403 even for a
            // logged-out visitor, so a cached page would stop offering checks
            // entirely. Only a signed-in visitor, whose page is not shared
            // cache output, receives one.
            'nonce'        => is_user_logged_in() ? wp_create_nonce('wp_rest') : '',
            'readerUi'     => ReaderVerdict::localized_ui_table(),
            'toolIdentity' => 'WordPress/Encypher Plugin v' . ENCYPHER_PROVENANCE_VERSION,
            'brandLogoUrl' => (string) ($view['brand_logo_url'] ?? ''),
            'markUrl'      => ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-mark-navy.svg',
            'loaderUrl'    => ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-loader-navy.svg',
            'stateMarkUrls' => self::state_mark_urls(),
            'verdicts'     => ReaderVerdict::localized_table(),
            'reasons'      => ReaderVerdict::reason_copy(),
            'identity'     => ReaderVerdict::localized_identity_table(),
            'actionNames'  => self::action_names(),
            // D6: the publisher's own AI declaration, shown to readers as a
            // plain label rather than left inside a disclosure.
            'aiDisclosureLabel' => ! empty($view['ai_disclosure_label']),
            // The dialog resolves declarations through the same canonical
            // mapper the page label and the public registry use, so a browser
            // cannot invent a second answer for the same declaration.
            'aiDeclarations' => self::ai_declaration_kinds(),
            'declaredSourceType' => '',
            'labels'       => [
                'retry'          => __('Retry verification', 'encypher-provenance'),
                'viewProvenance' => __('View verification record', 'encypher-provenance'),
                'signedAt'       => __('Signed', 'encypher-provenance'),
                'checkedAt'      => __('Check recorded', 'encypher-provenance'),
                'rightsHeading'  => __('Usage rights', 'encypher-provenance'),
                'chainHeading'   => __('Edit history', 'encypher-provenance'),
                'recordedTermsHeading' => __('Recorded with this signed version', 'encypher-provenance'),
                'license'        => __('License', 'encypher-provenance'),
                'usageTerms'     => __('Usage terms', 'encypher-provenance'),
                'recordedTermsLink' => __('Recorded terms', 'encypher-provenance'),
                'recordedRightsLink' => __('Recorded rights reference', 'encypher-provenance'),
                'openRecordedTerms' => __('Open recorded terms', 'encypher-provenance'),
                'openRecordedRights' => __('Open recorded rights reference', 'encypher-provenance'),
                'historicalReferences' => __('Historical references', 'encypher-provenance'),
                'copyrightHolder' => __('Recorded rights holder', 'encypher-provenance'),
                'aiTraining'     => __('AI training', 'encypher-provenance'),
                'aiInference'    => __('AI inference', 'encypher-provenance'),
                'dataMining'     => __('Data mining', 'encypher-provenance'),
                'allowed'        => __('Recorded as allowed', 'encypher-provenance'),
                'notAllowed'     => __('Recorded as not allowed', 'encypher-provenance'),
                'notSpecified'   => __('Not specified in this version', 'encypher-provenance'),
                'licenseRequired' => __('Recorded as requiring a license', 'encypher-provenance'),
                'licensingInquiryHeading' => __('Licensing inquiry', 'encypher-provenance'),
                'recordedTermsNote' => __('These terms were recorded with this signed version. They do not state what permission or license is available today.', 'encypher-provenance'),
                'licensingInquiryNote' => __('This signed version recorded that at least one use required a license. Ask the publisher whether permission is available today; sending an inquiry does not grant permission.', 'encypher-provenance'),
                'licensingContact' => __('Licensing contact', 'encypher-provenance'),
                'emailPublisher' => __('Ask about current licensing', 'encypher-provenance'),
                'recordedContactNote' => __('This contact address was recorded with this version and may have changed.', 'encypher-provenance'),
                'noLicensingDestination' => __('No public licensing contact is provided in this record. Contact the publisher through its published contact details.', 'encypher-provenance'),
                'sourceType'     => __('Source type', 'encypher-provenance'),
                'ingredients'    => __('Built from', 'encypher-provenance'),
                'recordedAction' => __('Recorded action', 'encypher-provenance'),
                'ingredient'     => __('Ingredient', 'encypher-provenance'),
                'verificationEvidence' => __('Verification evidence', 'encypher-provenance'),
                'signedEditorialData' => __('Signed editorial data', 'encypher-provenance'),
                'technicalDataUnavailable' => __('Technical data could not be displayed.', 'encypher-provenance'),
                'editorialHeading' => __('Article details', 'encypher-provenance'),
                'publisherDetailsNote' => __('These details were supplied by the publisher.', 'encypher-provenance'),
                'sectionEditorialHeading' => __('Section details', 'encypher-provenance'),
                'format'           => __('File format', 'encypher-provenance'),
                'aiCreatedLabel'   => self::ai_disclosure_text('created'),
                'aiAssistedLabel'  => self::ai_disclosure_text('assisted'),
                'aiDeclaredPrefix' => __('Declared by the publisher', 'encypher-provenance'),
                'aiSignedPrefix'   => __('Included in the signed record', 'encypher-provenance'),
                'headlines'        => __('Headline', 'encypher-provenance'),
                'by'               => __('By', 'encypher-provenance'),
                'descriptions'     => __('Description', 'encypher-provenance'),
                'credit_line'      => __('Credit', 'encypher-provenance'),
                'source'           => __('Source', 'encypher-provenance'),
                'howMadeHeading' => __('How it was made', 'encypher-provenance'),
                'publisherDeclarationPrefix' => __('Publisher declaration', 'encypher-provenance'),
                'publisherHumanCreated' => __('Created by a person', 'encypher-provenance'),
                'publisherAiEdited' => __('Edited with generative AI', 'encypher-provenance'),
                'publisherAiCreated' => __('Created with generative AI', 'encypher-provenance'),
                'articleSubject' => __('This article', 'encypher-provenance'),
                'sectionSubject' => __('This section', 'encypher-provenance'),
                'pageSubject' => __('The text on this page', 'encypher-provenance'),
                'imageSubject' => __('This image', 'encypher-provenance'),
                'audioSubject' => __('This audio', 'encypher-provenance'),
                'videoSubject' => __('This video', 'encypher-provenance'),
                /* translators: %s: content being checked, such as "This article" or "This image". */
                'untrustedResultSummary' => __('%s matches the version recorded when it was signed, but the signing credential was not accepted.', 'encypher-provenance'),
                /* translators: %s: content being checked, such as "This article" or "This section". */
                'excerptResultSummary' => __('%s matches a passage of the signed article. The whole article was not checked.', 'encypher-provenance'),
                /* translators: %s: content being checked, such as "This article" or "This section". */
                'unconfirmedResultSummary' => __('%s carries a marker from a signed article, but its words could not be checked against it.', 'encypher-provenance'),
                /* translators: %s: content being checked, such as "This article" or "This image". */
                'changedResultSummary' => __('%s does not match the version recorded when it was signed.', 'encypher-provenance'),
                /* translators: %s: content being checked, such as "This article" or "This image". */
                'updatedUnsignedResultSummary' => __('%s was updated after it was signed. The update has not been signed yet.', 'encypher-provenance'),
                /* translators: %s: content being checked, such as "This article" or "This image". */
                'retractedResultSummary' => __('%s was retracted by the publisher, which withdrew its signature.', 'encypher-provenance'),
                /* translators: %s: content being checked, such as "This article" or "This image". */
                'invalidResultSummary' => __('%s has a verification record, but it failed its checks.', 'encypher-provenance'),
                /* translators: %s: content being checked, such as "This article" or "This image". */
                'revokedResultSummary' => __('%s was signed with a credential that has been revoked.', 'encypher-provenance'),
                /* translators: %s: content being checked, such as "This article" or "This image". */
                'unavailableResultSummary' => __('%s could not be checked.', 'encypher-provenance'),
                /* translators: %s: content being checked, such as "This article" or "This image". */
                'notPresentResultSummary' => __('%s has no verification record.', 'encypher-provenance'),
                'subjects'         => __('Subjects', 'encypher-provenance'),
                'genres'           => __('Genres', 'encypher-provenance'),
                'located'          => __('Location', 'encypher-provenance'),
                'language'         => __('Language', 'encypher-provenance'),
                'technicalDetails' => __('Technical details', 'encypher-provenance'),
                'whatChecked'      => __('Verification details', 'encypher-provenance'),
                'sections'         => __('Article sections', 'encypher-provenance'),
                /* translators: %s: title of the article section. */
                'sectionDetails'   => __('About section "%s"', 'encypher-provenance'),
            ],
            'mediaBadges'  => false,
            'signedMedia'  => [],
        ];
    }

    /**
     * Plain names for the recorded C2PA actions a reader may be shown. The raw
     * identifier stays in Technical details, where identifiers belong.
     *
     * @return array<string,string>
     */
    public static function action_names(): array
    {
        return [
            'c2pa.created'     => __('Created', 'encypher-provenance'),
            'c2pa.edited'      => __('Edited', 'encypher-provenance'),
            'c2pa.published'   => __('Published', 'encypher-provenance'),
            'c2pa.converted'   => __('Format converted', 'encypher-provenance'),
            'c2pa.cropped'     => __('Cropped', 'encypher-provenance'),
            'c2pa.resized'     => __('Resized', 'encypher-provenance'),
            'c2pa.filtered'    => __('Filtered', 'encypher-provenance'),
            'c2pa.placed'      => __('Placed into this work', 'encypher-provenance'),
            'c2pa.opened'      => __('Opened', 'encypher-provenance'),
            'c2pa.transcoded'  => __('Transcoded', 'encypher-provenance'),
            'c2pa.repackaged'  => __('Repackaged', 'encypher-provenance'),
        ];
    }

    /**
     * Put the signature on the rendered page.
     *
     * Invoked from render_provenance_output() (single the_content filter at
     * PHP_INT_MAX), never registered as its own filter.
     *
     * The editor stores CLEAN (marker-free) content, and the page a reader
     * gets is whatever the theme, the plugins and the paywall produced. The
     * signer's own text is placed onto that page: every signed sentence keeps
     * its markers, so copy and paste from the live site still carries
     * provenance, and text nobody signed is left untouched.
     *
     * When the signed text is not all present - a paywall truncated the
     * article, a shortcode plugin changed its output, a translation layer
     * rewrote it - nothing is marked, and the publisher's page is returned
     * exactly as it came in. Whether the article itself changed is decided
     * by SignedDelivery::run_drift_check(), in a background job that renders
     * the article as signing does, never as this reader. Every view asks for
     * that check, at most once per five minutes, because a change that only
     * ADDS a sentence still lets the old signed text place.
     *
     * One page of a paginated article is the exception: it carries its own
     * slice of the signature, worked out when the article was signed.
     *
     * @param string     $content Rendered post content.
     * @param bool       $marked  Out: whether the signature was placed.
     * @param array|null $scope   Out: what the placed marks cover.
     * @return string The marked page, or the rendered content unchanged.
     */
    public function inject_provenance_markers(string $content, bool &$marked = false, ?array &$scope = null): string
    {
        $marked = false;
        $scope = null;
        if (! is_singular() || ! in_the_loop() || ! is_main_query()) {
            return $content;
        }

        $post_id = (int) get_the_ID();
        if (! $post_id || post_password_required($post_id)) {
            return $content;
        }

        if (! RslExport::has_checkable_signed_text($post_id)) {
            // An article waiting to be signed again after its render drifted
            // stays under the check, so it is recovered, or protected again
            // when the render comes back, without an editor.
            if (SignedDelivery::drift_pending($post_id)) {
                SignedDelivery::check_drift($post_id, false);
            }
            return $content;
        }

        $served = SignedDelivery::mark($post_id, $content, $scope);
        $marked = '' !== $served;
        SignedDelivery::check_drift($post_id, $marked);

        return $marked ? $served : $content;
    }

    /**
     * Maybe add the C2PA badge and the AI disclosure to post content.
     *
     * Invoked from render_provenance_output() (single the_content filter at
     * PHP_INT_MAX) AFTER injection, never registered as its own filter: the
     * badge wrapper must land outside the byte-exact signed region.
     *
     * The badge gate is "does this post carry a provenance record", NOT "is
     * the served snapshot current". Those are different questions and
     * conflating them suppressed the badge on exactly the posts a reader most
     * needs it for: an edited post still carries a record, and hiding its
     * control hid the `changed` verdict instead of reporting it. Currentness
     * still decides which bytes are served and which pre-check state the badge
     * shows.
     *
     * The AI disclosure has a different gate again, and deliberately so. It is
     * the publisher's own statement about the article a reader is reading now,
     * not a result of any check, so it appears as soon as the article is
     * public. Under publish-first (D4) an article can be live for minutes
     * before it is signed, and an outage can keep it unsigned for longer; a
     * disclosure withheld until signing succeeds is a disclosure that fails
     * exactly when the publisher needs it.
     *
     * @param string $content Post content.
     * @return string Content with the badge wrapper and the label added.
     */
    public function maybe_add_c2pa_badge(string $content, bool $marked = true): string
    {
        if (! is_singular() || ! in_the_loop() || ! is_main_query()) {
            return $content;
        }

        $post_id = (int) get_the_ID();
        if ($post_id <= 0 || self::post_is_password_protected($post_id)) {
            // A passworded article carries no provenance output at all. The
            // anonymous verification routes return 404 for it, unlocked or
            // not, so a control here would offer a check that cannot answer.
            return $content;
        }

        $view = self::reader_view(self::settings());

        // The AI disclosure is a statement the publisher makes, not Encypher
        // branding, so a white-label site that switched the check control off
        // still discloses. Nothing is disclosed when the article declared no
        // generative AI, or declared nothing at all.
        $disclosure = self::ai_disclosure_markup(self::current_ai_declaration($post_id), $view);

        // A signed article whose signature could not be placed on THIS view -
        // a paywalled extract, a truncating theme - offers no check. The
        // check would answer about the whole signed article, which this
        // reader was not shown, and the route refuses a view without a
        // token. An article that is simply out of date still offers its
        // control, because "updated since it was signed" is the one verdict
        // a reader most needs; nothing was mapped there because nothing
        // current was there to map.
        $delivered = $marked || ! RslExport::has_checkable_signed_text($post_id);
        if (! $delivered || ! self::reader_control_allowed($post_id) || ! $view['show_badge']) {
            return self::place_ai_disclosure($content, $disclosure, $view);
        }

        $beside_control = 'control' === $view['ai_label_placement'];
        $badge_html = $this->get_badge_html($post_id, 'large') . ($beside_control ? $disclosure : '');

        self::add_verification_modal($post_id);

        if ('bottom-right' === $view['badge_position']) {
            add_action('wp_footer', function () use ($badge_html) {
                echo self::badge_wrapper($badge_html, 'floating'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted plugin-generated badge markup; dynamic values escaped inside get_badge_html().
            });

            return $beside_control ? $content : self::place_ai_disclosure($content, $disclosure, $view);
        }

        if ('below-title' === $view['badge_position']) {
            // A block theme has already emitted this control after its
            // core/post-title block, and claim_below_title_control() returns
            // '' the second time, so the reader sees exactly one. A classic
            // theme renders the headline from its template and never calls
            // that block, so the control lands at the head of the content,
            // which is the first thing under the headline there.
            $below_title = self::claim_below_title_control($post_id, $badge_html);

            return $beside_control
                ? $below_title . $content
                : self::place_ai_disclosure($below_title . $content, $disclosure, $view);
        }

        $placement = 'top' === $view['badge_position'] ? 'top' : 'bottom';
        $badge_wrapper = self::badge_wrapper($badge_html, $placement);
        $content = 'top' === $placement ? $badge_wrapper . $content : $content . $badge_wrapper;

        return $beside_control ? $content : self::place_ai_disclosure($content, $disclosure, $view);
    }

    /**
     * Append the reader control to the article headline on a block theme.
     *
     * Hooked on render_block and limited to core/post-title, so it fires for
     * the headline a reader is actually reading and nowhere else. The title
     * filter was the obvious alternative and is the wrong one: it also runs
     * for navigation items, widgets, list tables in the admin, feed item
     * titles and REST responses, every one of which would have carried a
     * control nobody asked for.
     *
     * Whether this reader may be offered a control at all is reader_control_allowed();
     * this method adds only what is specific to a block: it must be the
     * article's own headline, not one a Query Loop is listing.
     *
     * @param string               $block_content Rendered block markup.
     * @param array<string,mixed>  $block         Parsed block.
     * @param mixed                $instance      WP_Block carrying the post context.
     * @return string
     */
    public function maybe_add_below_title_control($block_content, $block = [], $instance = null)
    {
        if (! is_string($block_content) || 'core/post-title' !== (string) ($block['blockName'] ?? '')) {
            return $block_content;
        }

        $post_id = (int) get_queried_object_id();
        if ($post_id <= 0 || ! self::reader_control_allowed($post_id)) {
            return $block_content;
        }

        $context = is_object($instance) && isset($instance->context) && is_array($instance->context)
            ? $instance->context
            : [];

        // A Query Loop listing the article being read - a "Latest" strip above
        // the headline, a sidebar that includes the current post - renders a
        // post-title whose postId is the queried one, so the id alone does not
        // tell them apart. The control belongs to the headline, and claiming it
        // in a listing would leave the headline without one.
        //
        // A loop that inherits the main query is not a listing. A block theme
        // with no single.html falls back to index.html, which renders the
        // single view through an inheriting Query Loop, so on a singular view
        // that post-title IS the article's headline; refusing it would leave
        // such a theme with no control anywhere.
        //
        // The distinction is not readable from this block. core/post-title
        // declares usesContext ["postId","postType","queryId"] and WP_Block
        // copies only declared keys, so the enclosing query's `inherit` never
        // arrives here. The open loops are tracked separately, from each query
        // block's own attributes.
        if (self::inside_listing_query()) {
            return $block_content;
        }

        // A queryId with no loop tracked around it means the headline rendered
        // inside a query this filter never saw open. Refuse rather than guess:
        // a missing control is a smaller failure than one claimed by a listing.
        if (isset($context['queryId']) && [] === self::$query_loop_stack) {
            return $block_content;
        }

        // A Query Loop over other posts renders their titles with their own
        // postId context.
        if (isset($context['postId']) && (int) $context['postId'] !== $post_id) {
            return $block_content;
        }

        $view = self::reader_view(self::settings());
        if ('below-title' !== $view['badge_position'] || empty($view['show_badge'])) {
            return $block_content;
        }

        $badge_html = $this->get_badge_html($post_id, 'large');
        if ('' === $badge_html) {
            return $block_content;
        }
        if ('control' === $view['ai_label_placement']) {
            $badge_html .= self::ai_disclosure_markup(self::current_ai_declaration($post_id), $view);
        }

        $control = self::claim_below_title_control($post_id, $badge_html);
        if ('' === $control) {
            return $block_content;
        }
        self::add_verification_modal($post_id);

        // The headline block renders before the content filter, so whether
        // this reader's view carries the whole signature is not known yet.
        // For an article whose committed signature IS current the control
        // ships inert and hidden, and the page's own delivery marker - which
        // only a completed mapping emits - is what reveals it. An article
        // that is out of date needs no such proof: its verdict is "updated
        // since it was signed", and that control stands as it always has.
        if (RslExport::has_checkable_signed_text($post_id)) {
            $control = '<div class="encypher-control-pending" data-encypher-control-post="'
                . esc_attr((string) $post_id) . '" hidden>' . $control . '</div>';
        }

        return $block_content . $control;
    }

    /**
     * One entry per Query Loop currently open: does it inherit the main query.
     *
     * @var array<int,bool>
     */
    private static $query_loop_stack = [];

    /**
     * Record a Query Loop opening, with whether it runs a query of its own.
     *
     * `inherit` means the loop takes what WordPress already resolved for this
     * request rather than querying, which on a singular view is the one article
     * being read. The attribute is read from the query block itself, because
     * that is the only place it is reliably available: the context WordPress
     * forwards to a descendant is filtered to the keys that descendant declares.
     *
     * @param mixed               $pre_render   Null unless another filter supplied the block's output.
     * @param array<string,mixed> $parsed_block
     * @return mixed
     */
    public function note_query_block_start($pre_render, $parsed_block = [])
    {
        // A short-circuited block never renders its inner blocks and never
        // reaches the render_block filter that would close this entry, so
        // nothing is pushed for one.
        if (null !== $pre_render || 'core/query' !== (string) ($parsed_block['blockName'] ?? '')) {
            return $pre_render;
        }
        $attrs = isset($parsed_block['attrs']) && is_array($parsed_block['attrs']) ? $parsed_block['attrs'] : [];
        $query = isset($attrs['query']) && is_array($attrs['query']) ? $attrs['query'] : [];
        self::$query_loop_stack[] = ! empty($query['inherit']);

        return $pre_render;
    }

    /**
     * Record a Query Loop closing. Its whole subtree has rendered by now.
     *
     * @param string              $block_content
     * @param array<string,mixed> $parsed_block
     * @return string
     */
    public function note_query_block_end($block_content, $parsed_block = [])
    {
        if ('core/query' === (string) ($parsed_block['blockName'] ?? '') && [] !== self::$query_loop_stack) {
            array_pop(self::$query_loop_stack);
        }

        return $block_content;
    }

    /** Whether any Query Loop open around this block runs a query of its own. */
    private static function inside_listing_query(): bool
    {
        foreach (self::$query_loop_stack as $inherits) {
            if (! $inherits) {
                return true;
            }
        }

        return false;
    }

    /**
     * Should this reader be offered a check control for this article.
     *
     * One gate, because there are two render paths and they drifted. The
     * content filter refused any post carrying a password while the block
     * filter asked only whether this browser had unlocked it, so an unlocked
     * passworded article got a control on a block theme and none on a classic
     * one. Every rule that is about the reader and the article, rather than
     * about where the markup goes, lives here:
     *
     * - the request is a page served to a reader, not the admin, a feed or a
     *   REST response, each of which runs these same filters;
     * - it is the single view of this very article, under the main query;
     * - the article carries no password, locked or unlocked, because the
     *   anonymous verification routes return 404 for one either way; and
     * - there is a provenance record to offer a check against.
     *
     * Each caller adds only its own context test: the content filter checks
     * it is in the loop, the block filter checks it is the article's own
     * headline.
     */
    private static function reader_control_allowed(int $post_id): bool
    {
        if ($post_id <= 0 || is_admin() || is_feed()) {
            return false;
        }
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return false;
        }
        if (! is_singular() || ! is_main_query()) {
            return false;
        }
        if ((int) get_queried_object_id() !== $post_id) {
            return false;
        }
        if (self::post_is_password_protected($post_id)) {
            return false;
        }

        return ReaderVerdict::post_carries_text_provenance($post_id);
    }

    /**
     * Whether this article carries a password at all.
     *
     * Not "is it locked right now". A reader who has entered the password
     * holds the body, but the anonymous verification routes still answer 404
     * for that article, so a control offered here promises a check that cannot
     * run.
     */
    private static function post_is_password_protected(int $post_id): bool
    {
        if (post_password_required($post_id)) {
            return true;
        }
        $post = get_post($post_id);

        return ! $post || ! empty($post->post_password);
    }

    /**
     * The below-title control markup, once per post per request.
     *
     * Both render paths ask for it: the block theme path from the headline
     * block, the classic path from the content filter. Whichever runs first
     * gets the markup and the other gets '', so a theme that somehow reaches
     * both still shows the reader exactly one control.
     */
    private static function claim_below_title_control(int $post_id, string $badge_html): string
    {
        static $claimed = [];

        if ('' === $badge_html || isset($claimed[$post_id])) {
            return '';
        }
        $claimed[$post_id] = true;

        return self::badge_wrapper($badge_html, 'below-title');
    }

    /**
     * Put the standalone AI disclosure where the publisher asked for it.
     *
     * `headline` is the default and puts the label at the top of the article
     * body, which in a normal theme is directly under the headline, where a
     * reader meets it before the first paragraph.
     *
     * @param array<string,mixed> $view Output of reader_view().
     */
    public static function place_ai_disclosure(string $content, string $disclosure, array $view): string
    {
        if ('' === $disclosure) {
            return $content;
        }

        return 'control' === ($view['ai_label_placement'] ?? 'headline')
            ? $content . self::badge_wrapper($disclosure, 'bottom')
            : self::badge_wrapper($disclosure, 'top') . $content;
    }

    /**
     * Register the shared verification dialog for a post, once per request.
     */
    private static function add_verification_modal(int $post_id): void
    {
        static $modal_post_ids = [];

        if (isset($modal_post_ids[$post_id])) {
            return;
        }

        $view = self::reader_view(self::settings());
        add_action('wp_footer', function () use ($view) {
            echo self::modal_markup($view); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted plugin-generated modal markup; dynamic values escaped inside modal_markup().
        });

        $modal_post_ids[$post_id] = true;
    }

    /**
     * Wrap a reader control in its placement wrapper.
     *
     * @param string $badge_html Escaped control markup.
     * @param string $placement  bottom, top, below-title, or floating.
     */
    public static function badge_wrapper(string $badge_html, string $placement): string
    {
        $classes = 'encypher-c2pa-badge-wrapper';

        if ('floating' === $placement) {
            $classes .= ' encypher-c2pa-badge-floating';
        } elseif ('below-title' === $placement) {
            $classes .= ' encypher-c2pa-badge-below-title';
        } elseif ('top' === $placement) {
            $classes .= ' encypher-c2pa-badge-top';
        } else {
            $classes .= ' encypher-c2pa-badge-bottom';
        }

        return '<div class="' . esc_attr($classes) . '">' . $badge_html . '</div>';
    }

    /**
     * The reader-visible AI disclosure wording for a declaration kind.
     *
     * Plain words, because this is the one provenance fact a reader is meant to
     * read without opening anything.
     */
    public static function ai_disclosure_text(string $kind): string
    {
        return 'created' === $kind
            ? __('Created with AI', 'encypher-provenance')
            : __('Created with AI assistance', 'encypher-provenance');
    }

    /**
     * Which AI disclosure, if any, a declared digital source type carries.
     *
     * The declaration itself is resolved by the one canonical mapper, so the
     * reader label, the public registry and the editor cannot disagree about
     * the same article. Everything that is not a generative-AI declaration,
     * including an absent one, discloses nothing: a missing declaration is
     * never rewritten into a denial.
     *
     * @return string 'created', 'assisted', or ''.
     */
    public static function ai_disclosure_kind(string $declared_source_type): string
    {
        $declaration = PublisherPublication::declaration_for_source_type($declared_source_type);
        if ('ai_generated' === $declaration) {
            return 'created';
        }

        return 'ai_assisted' === $declaration ? 'assisted' : '';
    }

    /**
     * The declaration-to-disclosure table the dialog script reads.
     *
     * Built by running the canonical mapper over every value a reader payload
     * or an editor can carry, so the browser table cannot describe a mapping
     * the server no longer makes.
     *
     * @return array<string,string> Declared value to 'created' or 'assisted'.
     */
    public static function ai_declaration_kinds(): array
    {
        $declared = [
            'trainedAlgorithmicMedia',
            'compositeWithTrainedAlgorithmicMedia',
            'algorithmicallyEnhanced',
            'compositeSynthetic',
            'generative_ai_created',
            'generative_ai_edited',
        ];
        $kinds = [];
        foreach ($declared as $value) {
            $kind = self::ai_disclosure_kind($value);
            if ('' !== $kind) {
                $kinds[$value] = $kind;
            }
        }

        return $kinds;
    }

    /**
     * The reader-visible AI disclosure markup, or '' when nothing is disclosed.
     *
     * @param array<string,mixed> $view Output of reader_view().
     */
    public static function ai_disclosure_markup(string $declared_source_type, array $view): string
    {
        if (empty($view['ai_disclosure_label'])) {
            return '';
        }
        $kind = self::ai_disclosure_kind($declared_source_type);
        if ('' === $kind) {
            return '';
        }

        return '<p class="encypher-ai-disclosure" data-encypher-ai-disclosure="' . esc_attr($kind) . '">'
            . esc_html(self::ai_disclosure_text($kind))
            . '</p>';
    }

    /**
     * The digital source type the CURRENT signed generation declared, or ''.
     *
     * Read from the signed snapshot only. A declaration the publisher has typed
     * but not yet signed is a current setting, not a signed record, and a
     * reader-facing disclosure that claimed otherwise would be asserting
     * something no signature covers.
     */
    public static function signed_ai_declaration(int $post_id): string
    {
        if ($post_id <= 0 || ! class_exists(EditorialMetadata::class)) {
            return '';
        }
        $payload = EditorialMetadata::reader_payload_for_post($post_id);
        if (! is_array($payload) || empty($payload['binding_confirmed'])) {
            return '';
        }
        $summary = isset($payload['summary']) && is_array($payload['summary']) ? $payload['summary'] : [];

        return isset($summary['digital_source_type']) ? (string) $summary['digital_source_type'] : '';
    }

    /**
     * The digital source type the publisher declares for this article NOW.
     *
     * This is what the visible label reports, and the wording says so: it is a
     * publisher disclosure about the article on the page, not a verification
     * result and not a claim that any signature covers it. The dialog keeps the
     * two apart, naming the current declaration and the signed record
     * separately, so a reader is never told a signature says something it does
     * not.
     */
    public static function current_ai_declaration(int $post_id): string
    {
        if ($post_id <= 0) {
            return '';
        }

        return (string) get_post_meta($post_id, '_encypher_digital_source_type', true);
    }

    /**
     * Resolve the entitled brand-logo URL for the reader surfaces, or '' for
     * Encypher branding. The stored attachment is local presentation input;
     * Encypher's current server capability projection is the authority, and the
     * caller has already resolved it.
     *
     * @param array<string,mixed> $settings The provenance settings option.
     */
    public static function brand_logo_url(array $settings): string
    {
        $logo_id = isset($settings['brand_logo_id']) ? (int) $settings['brand_logo_id'] : 0;
        if ($logo_id <= 0) {
            return '';
        }

        $mime = (string) get_post_mime_type($logo_id);
        if (! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return '';
        }

        $url = (string) wp_get_attachment_image_url($logo_id, 'full');
        if ('' === $url) {
            return '';
        }

        $modified = (int) get_post_modified_time('U', true, $logo_id);
        if ($modified > 0) {
            $url = add_query_arg('v', $modified, $url);
        }

        return $url;
    }

    /** Packaged reader marks for successful, failed, and unresolved checks. */
    public static function state_mark_urls(): array
    {
        $brand = ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/';
        return [
            'success' => $brand . 'encypher-mark-navy.svg',
            'pending' => $brand . 'encypher-mark-amber.svg',
            'error'   => $brand . 'encypher-status-error.svg',
            'unknown' => $brand . 'encypher-mark-gray.svg',
        ];
    }

    /**
     * Meta keys that decide whether an asset still offers a reader mark.
     *
     * These are the keys AttachmentStatus::resolve() reads to decide reader
     * eligibility and the claim a mark resolves to, so a write to any of
     * them retires every cached payload.
     */
    private const MEDIA_STATE_META_KEYS = [
        '_encypher_provenance_status',
        '_encypher_c2pa_instance_id',
        '_encypher_last_sign_error',
        '_encypher_source_has_c2pa',
        '_encypher_source_c2pa_valid',
        '_encypher_source_file_hash',
        '_encypher_signed_file_hash',
        '_encypher_media_identity_stale',
        '_encypher_public_delivery_state',
        '_thumbnail_id',
    ];

    /**
     * Retire every cached reader media payload.
     *
     * Coarse on purpose. The alternative is tracking which posts embed which
     * attachment, which is the expensive question this cache exists to avoid
     * asking. Recomputing a page's marks after a publisher edits an asset costs
     * one resolution; serving a mark for an asset that no longer has a claim
     * costs a reader a dialog that cannot answer.
     */
    public static function forget_reader_media(): void
    {
        $current = (int) wp_cache_get('reader_media_generation', 'encypher_reader');
        wp_cache_set('reader_media_generation', $current + 1, 'encypher_reader');
    }

    /**
     * @param int|string $meta_id  Unused; the meta row identifier.
     * @param int|string $object_id The object the meta belongs to.
     * @param string     $meta_key The key that changed.
     */
    public static function forget_reader_media_for_meta($meta_id, $object_id, $meta_key = ''): void
    {
        if (! in_array((string) $meta_key, self::MEDIA_STATE_META_KEYS, true)) {
            return;
        }
        // Every article signature writes the article's own status too. Only
        // an attachment's status decides a reader mark, so an article's does
        // not retire every cached payload on the site.
        if (
            '_encypher_provenance_status' === (string) $meta_key
            && function_exists('get_post_type')
            && 'attachment' !== get_post_type((int) $object_id)
        ) {
            return;
        }
        // Retiring the payload alone would rebuild it from a cached verdict.
        // Status changes do not imply a mutation of the attachment's bytes.
        VipMediaDelivery::forget_eligibility((int) $object_id);
        self::forget_reader_media();
    }

    /**
     * The post's provenance-bearing media for the reader marks, resolved at
     * most once per post revision.
     *
     * Resolving this is expensive: it parses the post twice and can issue an
     * uncached attachment lookup per referenced file. Two guards keep that off
     * the hot path. A post with no featured image or inline image, audio, or
     * video cannot produce a mark, so it skips the extractor. Everything else
     * is cached against the post's modification time and the current
     * invalidation generation.
     *
     * @return array<int,array{id:int,url:string,type:string,claim:string,block_id?:string}>
     */
    private function reader_signed_media(int $post_id): array
    {
        $post = get_post($post_id);
        if (! $post || ! empty($post->post_password)) {
            // Public media verification rejects every passworded post, even
            // after WordPress has accepted the visitor's password cookie.
            // Do not render a control whose endpoint cannot serve its claim.
            return [];
        }

        $content = (string) $post->post_content;
        if (! get_post_thumbnail_id($post_id) && ! preg_match('/<(?:img|audio|video)\b|wp:(?:image|gallery|audio|video|cover|media-text)\b/i', $content)) {
            return [];
        }

        $generation = (int) wp_cache_get('reader_media_generation', 'encypher_reader');
        $cache_key = 'reader_media:' . $post_id . ':' . (string) $post->post_modified_gmt . ':' . $generation;
        $cached = wp_cache_get($cache_key, 'encypher_reader');
        if (is_array($cached)) {
            return $cached;
        }

        $payload = $this->get_signed_media_payload($post_id);
        wp_cache_set($cache_key, $payload, 'encypher_reader', HOUR_IN_SECONDS);

        return $payload;
    }

    /**
     * Build the small map of a post's provenance-bearing media for the optional
     * client-side info marks.
     *
     * Two independent gates must both hold before a mark may be offered, because
     * a mark is a promise that clicking it produces an answer:
     *
     * 1. RECORDED ELIGIBILITY AND EXACT URL. VipMediaDelivery::public_signed_media()
     *    returns only attachments whose recorded signing metadata still makes
     *    them reader eligible (AttachmentStatus::resolve()): a signed status
     *    with a well-formed signed-byte hash, or a validated source manifest
     *    with its hash, no unresolved signing error, no identity marked stale,
     *    and no public delivery still pending or failed. Nothing here hashes
     *    the file. A replaced file is caught by the stale-identity flag the
     *    plugin records when WordPress reports a change to the attachment's
     *    file or metadata. A file overwritten outside WordPress is not seen
     *    here. Bytes are not read on a page view. Each item is served from the
     *    canonical delivery URL. The browser then re-checks that the element it
     *    is about to mark actually loaded that exact URL, so a resized, cropped,
     *    re-encoded, or content-negotiated rendition is never marked: those
     *    renditions do not carry the original's hard binding.
     *
     * 2. RESOLVABLE CLAIM. The attachment must still have a claim the verify
     *    route can resolve. An asset whose signing run left an error, or which
     *    carries no claim identifier and no valid detected source manifest, has
     *    nothing to show; marking it produced a dialog that could only ever say
     *    verification was unavailable.
     *
     * @return array<int,array{id:int,url:string,type:string,claim:string,block_id?:string}>
     */
    private function get_signed_media_payload(int $post_id): array
    {
        $payload = [];
        $block_ids = $this->media_block_ids($post_id);
        foreach (VipMediaDelivery::public_signed_media($post_id) as $item) {
            $attachment_id = isset($item['id']) ? (int) $item['id'] : 0;
            $claim = self::resolvable_media_claim($attachment_id);
            if ('' === $claim) {
                continue;
            }
            $item['claim'] = $claim;
            if (
                isset($block_ids[$attachment_id])
                && 1 === count($block_ids[$attachment_id])
            ) {
                $item['block_id'] = $block_ids[$attachment_id][0];
            }
            $payload[] = $item;
        }

        return $payload;
    }

    /**
     * Resolve attachment IDs to unambiguous persisted block IDs.
     *
     * @return array<int,array<int,string>>
     */
    private function media_block_ids(int $post_id): array
    {
        $content = get_post_field('post_content', $post_id, 'raw');
        $blocks = function_exists('parse_blocks') && is_string($content)
            ? parse_blocks($content)
            : [];
        $result = [];
        $walk = static function (array $items) use (&$walk, &$result): void {
            foreach ($items as $block) {
                if (! is_array($block)) {
                    continue;
                }
                $name = (string) ($block['blockName'] ?? '');
                $attrs = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
                $block_id = sanitize_text_field((string) ($attrs['encypherBlockId'] ?? ''));
                $attachment_ids = [];
                if ('core/gallery' === $name && is_array($attrs['ids'] ?? null)) {
                    $attachment_ids = $attrs['ids'];
                } elseif ('core/media-text' === $name && ! empty($attrs['mediaId'])) {
                    $attachment_ids = [$attrs['mediaId']];
                } elseif (
                    in_array($name, ['core/image', 'core/audio', 'core/video', 'core/cover'], true)
                    && ! empty($attrs['id'])
                ) {
                    $attachment_ids = [$attrs['id']];
                }
                if ('' !== $block_id) {
                    foreach ($attachment_ids as $attachment_id) {
                        $id = (int) $attachment_id;
                        if ($id <= 0) {
                            continue;
                        }
                        $result[$id] = $result[$id] ?? [];
                        if (! in_array($block_id, $result[$id], true)) {
                            $result[$id][] = $block_id;
                        }
                    }
                }
                $walk(is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : []);
            }
        };
        $walk(is_array($blocks) ? $blocks : []);
        return $result;
    }

    /**
     * The claim identifier a reader mark for this attachment would resolve to,
     * or '' when there is nothing resolvable.
     *
     * A pending signing failure disqualifies the asset outright: the stored
     * claim, if any, describes a run that did not complete, so offering the
     * reader a check against it is offering a check that cannot succeed.
     *
     * An Encypher-signed asset resolves through its C2PA instance id. An asset
     * that arrived carrying provenance resolves through its detected source
     * manifest, but only when that manifest actually validated: an unverifiable
     * source manifest is a claim we cannot stand behind.
     */
    private static function resolvable_media_claim(int $attachment_id): string
    {
        if ($attachment_id <= 0) {
            return '';
        }
        $sign_error = get_post_meta($attachment_id, '_encypher_last_sign_error', true);
        if (! empty($sign_error)) {
            return '';
        }

        $instance_id = (string) get_post_meta($attachment_id, '_encypher_c2pa_instance_id', true);
        if ('' !== $instance_id) {
            return $instance_id;
        }

        $source_manifest = (string) get_post_meta($attachment_id, '_encypher_source_has_c2pa', true);
        $source_valid = ! empty(get_post_meta($attachment_id, '_encypher_source_c2pa_valid', true));
        if ('' !== $source_manifest && $source_valid) {
            $source_hash = (string) get_post_meta($attachment_id, '_encypher_source_file_hash', true);

            return '' !== $source_hash ? $source_hash : $source_manifest;
        }

        return '';
    }

    /**
     * Human report URL for the exact current committed post generation, or ''
     * when the public report route would reject the post.
     *
     * A recorded retraction is offered too. Recording one clears the
     * committed provenance, and withholding the link would leave a reader
     * told an article was retracted with no way to open the record that
     * says so. The route renders that state rather than rejecting it.
     *
     * The URL itself comes from ReportUrl::build(), the one builder that
     * knows which form this site's permalinks can resolve.
     */
    private function stored_provenance_report_url(int $post_id): string
    {
        $retracted = $post_id > 0 && ContentStatus::is_revoked(
            (string) get_post_meta($post_id, '_encypher_provenance_status', true)
        );
        if (
            $post_id <= 0
            || (! $retracted && ! RslExport::has_current_committed_text_provenance($post_id))
        ) {
            return '';
        }
        $post = get_post($post_id);
        $instance_id = trim((string) get_post_meta($post_id, '_encypher_provenance_instance_id', true));
        if (
            ! $post
            || ! is_post_publicly_viewable($post)
            || ! empty($post->post_password)
            || '' === $instance_id
        ) {
            return '';
        }

        return ReportUrl::build($instance_id);
    }

    /**
     * Get badge HTML for a post.
     *
     * The server NEVER renders a trusted verdict. Trust is the result of a live
     * check against a trust anchor; a stored `c2pa_verified` status with a
     * recent timestamp records that some past check succeeded, which is not a
     * statement about the bytes this request is serving. Rendering one as the
     * other is how a ten-minute-old timestamp became a green check on content
     * that had since been edited. The reachable pre-check states are therefore
     * `signed_unchecked`, `changed`, and `unavailable`, all conservative, and
     * the dialog's live check supplies every terminal verdict.
     *
     * @param int    $post_id Post ID.
     * @param string $size    Badge size: 'small' or 'large'.
     * @return string Badge HTML, or '' when no control may render.
     */
    private function get_badge_html(int $post_id, string $size = 'large'): string
    {
        if (! ReaderVerdict::post_carries_text_provenance($post_id)) {
            // There is no record to offer a check against.
            return '';
        }

        return self::badge_markup(
            [
                'post_id'    => $post_id,
                'generation' => (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true),
                'report_url' => $this->stored_provenance_report_url($post_id),
                'size'       => $size,
            ],
            self::reader_view(self::settings())
        );
    }

    /**
     * The reader entry control, for a described post and an explicit view.
     *
     * Taking the view as an argument is what lets the admin preview render the
     * control a reader would actually get under settings that are not saved
     * yet, using this exact builder rather than a second copy of the markup.
     *
     * @param array{post_id:int,generation?:string,report_url?:string,size?:string} $entry
     * @param array<string,mixed> $view Output of reader_view().
     */
    public static function badge_markup(array $entry, array $view): string
    {
        $post_id = isset($entry['post_id']) ? (int) $entry['post_id'] : 0;
        $size = 'small' === ($entry['size'] ?? 'large') ? 'small' : 'large';

        // A saved record is an entry point, not a live verification result.
        // The reader checks on click and reuses its target-scoped cache.
        $presentation = ReaderVerdict::presentation('signed_unchecked');
        $reader_ui = ReaderVerdict::localized_ui_table();
        $entry_label = $reader_ui['entryLabel'];
        $control_label = $entry_label;
        $no_js_detail = __('This article has a saved verification record.', 'encypher-provenance');
        $report_url = (string) ($entry['report_url'] ?? '');

        // A server-entitled, resolvable raster logo replaces the Encypher mark.
        // Otherwise the standard Encypher branding remains.
        $brand_logo_url = (string) ($view['brand_logo_url'] ?? '');
        $icon_url = ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-mark-navy.svg';
        $icon_size = 'small' === $size ? '18' : '24';
        $delivery_generation = (string) ($entry['generation'] ?? '');

        ob_start();
        ?>
        <button type="button"
                class="encypher-c2pa-badge encypher-c2pa-badge-<?php echo esc_attr($presentation['legacyClass']); ?> encypher-c2pa-badge--<?php echo esc_attr($size); ?>"
                data-post-id="<?php echo esc_attr($post_id); ?>"
                data-provenance-generation="<?php echo esc_attr($delivery_generation); ?>"
                data-encypher-verdict="<?php echo esc_attr($presentation['state']); ?>"
                data-encypher-tone="<?php echo esc_attr($presentation['tone']); ?>"
                data-encypher-entry-label="<?php echo esc_attr($entry_label); ?>"
                aria-label="<?php echo esc_attr($control_label); ?>"
                title="<?php echo esc_attr($control_label); ?>">
            <?php if ('' !== $brand_logo_url) : ?>
                <img src="<?php echo esc_url($brand_logo_url); ?>"
                     alt=""
                     class="encypher-c2pa-badge__icon encypher-c2pa-badge__icon--brand" width="<?php echo esc_attr($icon_size); ?>" height="<?php echo esc_attr($icon_size); ?>" />
            <?php else : ?>
                <img src="<?php echo esc_url($icon_url); ?>"
                     alt=""
                     class="encypher-c2pa-badge__icon" width="<?php echo esc_attr($icon_size); ?>" height="<?php echo esc_attr($icon_size); ?>" aria-hidden="true" />
            <?php endif; ?>

            <span class="encypher-c2pa-badge__status">
                <span class="encypher-c2pa-badge__action"><?php echo esc_html($entry_label); ?></span>
                <span class="encypher-c2pa-control-verdict" hidden></span>
            </span>
        </button>
        <noscript>
            <style>.encypher-c2pa-badge { display: none !important; }</style>
            <div class="encypher-c2pa-no-js"
                 data-encypher-verdict="<?php echo esc_attr($presentation['state']); ?>">
                <p class="encypher-c2pa-no-js__title"><strong><?php echo esc_html($entry_label); ?></strong></p>
                <p class="encypher-c2pa-no-js__result"><strong><?php echo esc_html($presentation['shortLabel']); ?>.</strong> <?php echo esc_html($no_js_detail); ?></p>
                <p><?php esc_html_e('No live check ran because JavaScript is not available on this page.', 'encypher-provenance'); ?></p>
                <?php if ('' !== $report_url) : ?>
                    <p><a href="<?php echo esc_url($report_url); ?>"><?php esc_html_e('View article details', 'encypher-provenance'); ?></a></p>
                <?php endif; ?>
            </div>
        </noscript>
        <?php
        return ob_get_clean();
    }

    /**
     * The shared verification dialog shell, for an explicit view.
     *
     * @param array<string,mixed> $view Output of reader_view().
     * @return string Modal HTML
     */
    public static function modal_markup(array $view): string
    {
        $logo_url = ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-lockup-navy.svg';
        $brand_logo_url  = (string) ($view['brand_logo_url'] ?? '');
        $show_powered_by = ! empty($view['show_powered_by']);

        ob_start();
        ?>
        <div
            id="encypher-c2pa-modal"
            class="encypher-c2pa-modal"
            role="dialog"
            aria-modal="true"
            aria-hidden="true"
            aria-labelledby="encypher-modal-title"
            aria-describedby="encypher-modal-scope"
            hidden>
            <div class="encypher-c2pa-modal-overlay" aria-hidden="true"></div>
            <div class="encypher-c2pa-modal-content" tabindex="-1">
                <div class="encypher-c2pa-modal-header">
                    <?php
                    // The dialog is hidden until a reader asks for it, and
                    // these two files are 65 KB of uncompressed SVG. The
                    // script fills in src when it opens; a reader without
                    // JavaScript never sees this dialog at all and reads the
                    // no-script block under the badge instead.
                    ?>
                    <?php if ('' !== $brand_logo_url) : ?>
                        <img data-encypher-src="<?php echo esc_url($brand_logo_url); ?>" alt="" class="encypher-c2pa-modal-logo encypher-c2pa-modal-logo--brand" />
                    <?php else : ?>
                        <img data-encypher-src="<?php echo esc_url($logo_url); ?>" alt="Encypher" class="encypher-c2pa-modal-logo" />
                    <?php endif; ?>
                    <button type="button" class="encypher-c2pa-modal-close" aria-label="<?php esc_attr_e('Close details', 'encypher-provenance'); ?>">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="encypher-c2pa-modal-body">
                    <h2 id="encypher-modal-title"><?php esc_html_e('About this article', 'encypher-provenance'); ?></h2>
                    <p id="encypher-modal-scope" class="encypher-c2pa-modal-scope" hidden></p>
                    <div class="encypher-c2pa-modal-loading" role="status" aria-live="polite">
                        <img data-encypher-src="<?php echo esc_url(ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-loader-navy.svg'); ?>" alt="" class="encypher-c2pa-loader" width="38" height="38" aria-hidden="true" />
                        <p><?php esc_html_e('Checking...', 'encypher-provenance'); ?></p>
                    </div>
                    <div class="encypher-c2pa-modal-result" role="status" aria-live="polite" hidden></div>
                    <?php if ($show_powered_by) : ?>
                        <p class="encypher-c2pa-modal-powered-by">
                            <a href="<?php echo esc_url('https://encypher.com'); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Powered by Encypher', 'encypher-provenance'); ?></a>
                        </p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

}

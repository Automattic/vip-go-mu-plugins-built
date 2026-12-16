<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-encypher-provenance-frontend.php';
require_once __DIR__ . '/class-encypher-reader-verdict.php';
require_once __DIR__ . '/class-encypher-capabilities.php';
require_once __DIR__ . '/class-encypher-access.php';

/**
 * Encypher > Reader experience: the reader surface, exactly as readers get it.
 *
 * A publisher deciding whether to switch a reader control on should not have to
 * publish an article to find out what it says. This screen renders every reader
 * state through the real renderer, from canned answers, inside sandboxed frames
 * that cannot reach the network.
 *
 * Three rules hold everywhere in this file:
 *
 * 1. NO CHECK EVER RUNS. A real reader check writes verification meta, sends a
 *    remote event, moves outcome counters and spends the anonymous per-IP
 *    budget. A preview doing any of that would corrupt the publisher's own
 *    evidence. Seeded outcomes, `connect-src 'none'` and an opaque frame origin
 *    each prevent it independently.
 * 2. CARDS SHOW EFFECTIVE VALUES. Branding preferences only take effect with
 *    the current server `white_label` grant, so an unentitled site sees the
 *    standard control and the Powered by line, and the caption says why.
 * 3. THIS SCREEN OWNS THE READER KEYS. Its save handler writes exactly the
 *    reader-output settings and nothing else, so it cannot disturb connection,
 *    signing or publication settings saved from other screens.
 */
class ReaderExperience
{
    public const PAGE_SLUG = 'encypher-reader-experience';

    /** admin-post action for the reader settings form. */
    public const SAVE_ACTION = 'encypher_reader_experience_save';

    /** admin-ajax action for the settings gallery's live preview documents. */
    public const PREVIEW_ACTION = 'encypher_reader_preview';

    /**
     * admin-ajax action for one editor's draft preview.
     *
     * Separate from the gallery on purpose. The gallery is a settings screen
     * for one site administrator; a draft preview belongs to whoever may edit
     * that post, takes a post id, and is authorized against it. One endpoint
     * serving both meant the draft preview demanded a settings capability no
     * ordinary editor has.
     */
    public const DRAFT_PREVIEW_ACTION = 'encypher_reader_draft_preview';

    /** The settings this screen owns. Nothing else is ever written here. */
    public const READER_KEYS = [
        'show_badge',
        'badge_position',
        'media_badges',
        'brand_logo_id',
        'powered_by_encypher',
        'ai_disclosure_label',
        'ai_label_placement',
    ];

    /** Reader keys that require the current server white-label grant. */
    public const BRANDING_KEYS = ['show_badge', 'brand_logo_id', 'powered_by_encypher'];

    /** The reader control positions this screen offers. One list, in Frontend. */
    public const BADGE_POSITIONS = Frontend::BADGE_POSITIONS;

    /**
     * The key of the section that is open when a publisher has no stored
     * preference. Everything else arrives collapsed, and no preview document
     * is built until its section is open.
     */
    public const DEFAULT_OPEN_SECTION = 'entry';

    /** Raster formats a reader control can display. */
    public const LOGO_MIME_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    public function register_hooks(): void
    {
        add_action('admin_menu', [$this, 'register_menu'], 11);
        add_action('admin_post_' . self::SAVE_ACTION, [$this, 'handle_save']);
        add_action('wp_ajax_' . self::PREVIEW_ACTION, [$this, 'handle_preview']);
        add_action('wp_ajax_' . self::DRAFT_PREVIEW_ACTION, [$this, 'handle_draft_preview']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('enqueue_block_editor_assets', [$this, 'enqueue_editor_preview']);
        add_action('add_meta_boxes', [$this, 'register_classic_preview_box']);
    }

    /**
     * Registered at admin_menu priority 11, between the screens registered at
     * 10 (Status, Settings) and 12 (Advanced, Newsroom). Submenu order follows
     * registration order: add_submenu_page's position argument is an array
     * index, not a weight, and is appended whenever it exceeds the current
     * count, so it cannot order this menu.
     */
    public function register_menu(): void
    {
        add_submenu_page(
            'encypher',
            __('Reader experience', 'encypher-provenance'),
            __('Reader experience', 'encypher-provenance'),
            Access::MANAGE_READER,
            self::PAGE_SLUG,
            [$this, 'render_page']
        );
    }

    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    /**
     * Apply a submitted reader form to the stored settings.
     *
     * Pure, so the access rule is testable without a request. Three properties
     * matter and are all enforced here:
     *
     * - Only reader keys are touched. Every other stored key is returned as it
     *   was, which is what makes this screen safe beside the other save paths.
     * - Branding keys need the current grant. Without it they are not written
     *   at all, so an unentitled save neither enables paid behavior nor
     *   destroys a stored preference the publisher paid for earlier.
     * - An absent checkbox is an explicit false, because a form always posts
     *   its checked boxes and never its unchecked ones.
     *
     * @param array<string,mixed> $stored    Current settings option.
     * @param array<string,mixed> $submitted The reader form's own field group.
     * @param bool                $entitled  Current white-label grant.
     * @return array{settings:array<string,mixed>,rejected:array<int,string>}
     */
    public static function apply_reader_settings(array $stored, array $submitted, bool $entitled): array
    {
        $settings = $stored;
        $rejected = [];

        $position = isset($submitted['badge_position']) ? (string) $submitted['badge_position'] : '';
        $settings['badge_position'] = in_array($position, self::BADGE_POSITIONS, true)
            ? $position
            : (string) ($stored['badge_position'] ?? 'bottom');
        $settings['media_badges'] = ! empty($submitted['media_badges']);
        $settings['ai_disclosure_label'] = ! empty($submitted['ai_disclosure_label']);
        $placement = isset($submitted['ai_label_placement']) ? (string) $submitted['ai_label_placement'] : '';
        $settings['ai_label_placement'] = in_array($placement, Frontend::AI_LABEL_PLACEMENTS, true)
            ? $placement
            : (string) ($stored['ai_label_placement'] ?? 'headline');

        if (! $entitled) {
            // The publisher cannot change reader branding on this plan. Say so
            // rather than writing a value that would never take effect.
            foreach (self::BRANDING_KEYS as $key) {
                if (array_key_exists($key, $submitted)) {
                    $rejected[] = $key;
                }
            }

            return ['settings' => $settings, 'rejected' => $rejected];
        }

        $settings['show_badge'] = ! empty($submitted['show_badge']);
        $settings['powered_by_encypher'] = ! empty($submitted['powered_by_encypher']);

        if (array_key_exists('brand_logo_id', $submitted)) {
            $logo_id = (int) $submitted['brand_logo_id'];
            if ($logo_id <= 0) {
                $settings['brand_logo_id'] = 0;
            } elseif (in_array((string) get_post_mime_type($logo_id), self::LOGO_MIME_TYPES, true)) {
                $settings['brand_logo_id'] = $logo_id;
            } else {
                // A vector or unknown file cannot be sized and recolored
                // predictably beside a status mark. Keep the working logo.
                $rejected[] = 'brand_logo_id';
            }
        }

        return ['settings' => $settings, 'rejected' => $rejected];
    }

    /**
     * Flatten a posted field group to plain scalar strings.
     *
     * Reader settings are checkboxes, a radio and one attachment id, so any
     * structure beyond one level is not something this screen posts and is
     * dropped rather than interpreted.
     *
     * @param mixed $raw
     * @return array<string,string>
     */
    public static function sanitize_submission($raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $clean = [];
        foreach ($raw as $key => $value) {
            if (is_scalar($value)) {
                $clean[sanitize_key((string) $key)] = sanitize_text_field(wp_unslash((string) $value));
            }
        }

        return $clean;
    }

    public function handle_save(): void
    {
        if (! current_user_can(Access::MANAGE_READER)) {
            wp_die(
                esc_html__('You do not have permission to change reader settings.', 'encypher-provenance'),
                '',
                ['response' => 403]
            );
        }
        check_admin_referer(self::SAVE_ACTION);

        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- check_admin_referer() above verifies this submission; sanitize_submission() sanitizes every value.
        $submitted = self::sanitize_submission($_POST['encypher_reader'] ?? []);

        $result = self::apply_reader_settings(
            Frontend::settings(),
            $submitted,
            Capabilities::allows(Capabilities::WHITE_LABEL)
        );
        // Every write to this option passes through Admin::sanitize_settings,
        // which keeps only the fields the submitting screen names. Post the
        // reader keys and the screen marker, and nothing else: resubmitting
        // the whole stored option would look like a credential submission and
        // rebind the connection on every reader save. The marker is not
        // stored.
        $payload = array_intersect_key(
            $result['settings'],
            array_flip(self::READER_KEYS)
        );
        $payload['_encypher_screen'] = 'reader';
        update_option('encypher_provenance_settings', $payload);

        wp_safe_redirect(
            add_query_arg(
                [
                    'page' => self::PAGE_SLUG,
                    'encypher-saved' => '1',
                    'encypher-rejected' => implode(',', array_unique($result['rejected'])),
                ],
                admin_url('admin.php')
            )
        );
        exit;
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    /** @return array<string,mixed> */
    public static function fixture_file(): array
    {
        static $cache = null;
        if (null !== $cache) {
            return $cache;
        }
        $path = dirname(__DIR__) . '/assets/reader-fixtures/fixtures.json';
        $raw = is_readable($path) ? (string) file_get_contents($path) : ''; // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- packaged plugin asset, not remote.
        $decoded = '' === $raw ? null : json_decode($raw, true);
        $cache = is_array($decoded) ? $decoded : [];

        return $cache;
    }

    /**
     * Every gallery card, with its canned answers resolved.
     *
     * Error cards are composed from the same `code` list the reader verdict
     * class maps, so a refusal a reader can actually receive always has a card
     * whose expected state comes from the shipping mapping rather than from a
     * second list written by hand.
     *
     * One card means one screen a reader can see, not one internal cause.
     * Several codes reach the same words, the same mark and the same Retry:
     * an unknown post id, a post a reader may not read and a malformed
     * request are all "Could not check right now", with nothing to try again.
     * Each still gets its own entry here, and collapse_by_headline() gathers
     * them behind one card as the causes a publisher can pick between, so a
     * code is always something somebody can select and preview.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function cards(): array
    {
        $file = self::fixture_file();
        $cards = [];
        foreach ((array) ($file['cards'] ?? []) as $card) {
            if (is_array($card) && ! empty($card['id'])) {
                $cards[] = $card;
            }
        }
        foreach ((array) ($file['error_cards'] ?? []) as $entry) {
            if (! is_array($entry) || empty($entry['code'])) {
                continue;
            }
            $code = (string) $entry['code'];
            $status = (int) ($entry['http_status'] ?? 409);
            $target = (string) ($entry['target'] ?? '101:0:');
            $verdict = ReaderVerdict::verdict_from_error($code, $status);
            $controls = ['article'];
            if (! empty($entry['media'])) {
                $controls[] = (string) $entry['media'];
            }
            $card = [
                'id' => 'refusal.' . $code,
                'section' => 'refusals',
                'controls' => $controls,
                'open' => $target,
                'error_code' => $code,
                'expect' => [
                    'state' => $verdict['status'],
                    'retry' => ! empty($verdict['retryable']),
                ],
                'outcomes' => [
                    $target => [
                        'http_status' => $status,
                        'body' => [
                            'code' => $code,
                            'message' => ReaderVerdict::detail_copy($verdict),
                            'data' => ['status' => $status],
                        ],
                    ],
                ],
            ];
            // A media refusal is about a marked file, so the card shows the
            // marks whatever the site's own media setting says. Without this
            // the seven media refusals rendered a sample article and no
            // result at all on any site with media marks switched off.
            if (is_array($entry['pinned'] ?? null)) {
                $card['pinned'] = $entry['pinned'];
            }
            $cards[] = $card;
        }

        return self::collapse_by_headline($cards);
    }

    /**
     * Where the one card for a collapsed headline lives.
     *
     * An outage is a refusal to answer. A failed check and an absent record
     * are answers about the article, so they stay with the article results.
     */
    private const HEADLINE_SECTIONS = [
        'unavailable' => 'refusals',
        'changed' => 'article',
        'not_present' => 'article',
    ];

    /**
     * One card per headline, for the cards whose whole screen is the verdict.
     *
     * A completed check fills the dialog with the record it found, so two
     * cards reading "Matches the signed version" show different things and
     * both are worth a card. A failure or an absence has nothing to show
     * beside the headline, so a gallery with nine "Could not check right now"
     * cards made a publisher read the same screen nine times to find the one
     * sentence that differed. Those become one card carrying every cause,
     * previewable one at a time through the same builder.
     *
     * @param array<int,array<string,mixed>> $cards
     * @return array<int,array<string,mixed>>
     */
    private static function collapse_by_headline(array $cards): array
    {
        $order = [];
        $groups = [];
        foreach ($cards as $card) {
            $headline = self::headline_state($card);
            if ('' === $headline) {
                $order[] = $card;
                continue;
            }
            if (! isset($groups[$headline])) {
                $groups[$headline] = [];
                $order[] = ['headline' => $headline];
            }
            $groups[$headline][] = $card;
        }

        $collapsed = [];
        foreach ($order as $entry) {
            if (! isset($entry['headline']) || ! isset($groups[$entry['headline']])) {
                $collapsed[] = $entry;
                continue;
            }
            $headline = (string) $entry['headline'];
            $variants = $groups[$headline];
            if (1 === count($variants)) {
                $collapsed[] = $variants[0];
                continue;
            }
            $causes = [];
            foreach ($variants as $variant) {
                $causes[] = [
                    'key' => (string) $variant['id'],
                    'label' => self::cause_label($variant),
                    'card' => $variant,
                ];
            }
            $card = $variants[0];
            $card['id'] = 'screen.' . $headline;
            $card['section'] = self::HEADLINE_SECTIONS[$headline] ?? (string) ($variants[0]['section'] ?? 'article');
            $card['causes'] = $causes;
            $collapsed[] = $card;
        }

        return $collapsed;
    }

    /**
     * The headline state one card produces, or '' when the card shows more
     * than its verdict and so is a screen of its own.
     *
     * @param array<string,mixed> $card
     */
    public static function headline_state(array $card): string
    {
        $target = (string) ($card['open'] ?? '');
        $outcome = (array) (($card['outcomes'] ?? [])[$target] ?? []);
        if ([] === $outcome || ! empty($outcome['pending'])) {
            return '';
        }
        $body = (array) ($outcome['body'] ?? []);
        if (
            isset($body['editorial']) || isset($body['summary'])
            || isset($body['cawg_identities']) || isset($body['signing_identity'])
        ) {
            return '';
        }
        if (! empty($outcome['transport_failed'])) {
            return 'unavailable';
        }
        $status = (int) ($outcome['http_status'] ?? 0);
        if ($status >= 200 && $status < 300) {
            $verdict = ReaderVerdict::verdict_from_payload($body);

            return null === $verdict ? 'unavailable' : (string) $verdict['status'];
        }

        return (string) ReaderVerdict::verdict_from_error(
            (string) ($body['code'] ?? ''),
            $status,
            is_array($body['data'] ?? null) ? $body['data'] : []
        )['status'];
    }

    /**
     * One card rendered for one of its causes.
     *
     * The card keeps its id, its place and its cause list, and takes the
     * cause's own controls, target, pins and canned answer. Everything after
     * this point is the ordinary single-card path, so a cause is built by the
     * same builder through the same endpoint as every other preview.
     *
     * @param array<string,mixed> $card
     * @return array<string,mixed>
     */
    public static function card_with_cause(array $card, string $key): array
    {
        foreach ((array) ($card['causes'] ?? []) as $cause) {
            if ((string) ($cause['key'] ?? '') !== $key) {
                continue;
            }
            $resolved = (array) $cause['card'];
            $resolved['id'] = (string) $card['id'];
            $resolved['section'] = (string) $card['section'];
            $resolved['causes'] = $card['causes'];
            $resolved['cause'] = $key;

            return $resolved;
        }

        return $card;
    }

    /**
     * The plain name of one cause, as a publisher would recognise it.
     *
     * Keyed by card id for the cards that are not refusals, and by refusal
     * code for the ones that are.
     *
     * @return array{ids:array<string,string>,codes:array<string,string>}
     */
    private static function cause_labels(): array
    {
        return [
            'ids' => [
                'article.unavailable' => __('The check did not finish: an outage, a timeout or a dropped connection', 'encypher-provenance'),
                'article.changed' => __('The check found the delivered text does not match the signature', 'encypher-provenance'),
                'article.invalid' => __('The verification record failed its own checks', 'encypher-provenance'),
                'article.revoked' => __('The signing credential was revoked', 'encypher-provenance'),
                'article.no_provenance' => __('The check found no record for this article', 'encypher-provenance'),
            ],
            'codes' => [
                'invalid_post' => __('The article is not one a reader may check', 'encypher-provenance'),
                'invalid_post_status' => __('The article is not publicly readable', 'encypher-provenance'),
                'rest_invalid_param' => __('The request was malformed', 'encypher-provenance'),
                'rate_limited' => __('Too many checks have run just now', 'encypher-provenance'),
                'signing_incomplete' => __('The saved record does not cover every item', 'encypher-provenance'),
                'media_delivery_unavailable' => __('The published file could not be fetched', 'encypher-provenance'),
                'media_unreadable' => __('The file could not be read', 'encypher-provenance'),
                'public_media_checks_disabled' => __('Public media checks are switched off for this site. A site administrator can enable them under Encypher > Settings > Images and media > Allow public media checks.', 'encypher-provenance'),
                'file_too_large' => __('The file is over the verification size limit', 'encypher-provenance'),
                'verify_media_bad_response' => __('The verification service answered unreadably', 'encypher-provenance'),
                'media_delivery_mismatch' => __('The published file does not match the signed original', 'encypher-provenance'),
                'media_not_signed' => __('This site never signed the file', 'encypher-provenance'),
                'provenance_not_current' => __('This site holds a signature that is not current for the text it serves', 'encypher-provenance'),
                'provenance_not_signed' => __('This site has never signed the article', 'encypher-provenance'),
            ],
        ];
    }

    /**
     * Every cause name this build can show, so a name for a cause that no
     * longer exists is caught rather than translated.
     *
     * @return array<int,string>
     */
    public static function cause_label_strings(): array
    {
        $labels = self::cause_labels();

        return array_values(array_merge(array_values($labels['ids']), array_values($labels['codes'])));
    }

    /**
     * The plain name of one cause, as a publisher would recognise it.
     *
     * @param array<string,mixed> $variant
     */
    public static function cause_label(array $variant): string
    {
        $labels = self::cause_labels();
        $id = (string) ($variant['id'] ?? '');
        if (isset($labels['ids'][$id])) {
            return $labels['ids'][$id];
        }
        $code = (string) ($variant['error_code'] ?? '');

        return $labels['codes'][$code] ?? $code;
    }

    /**
     * The cause list a card offers, or '' when the card has one cause.
     *
     * @param array<string,mixed> $card
     */
    public static function cause_select_markup(array $card): string
    {
        $causes = (array) ($card['causes'] ?? []);
        if (count($causes) < 2) {
            return '';
        }
        $id = 'encypher-reader-cause-' . sanitize_key((string) $card['id']);
        $selected = (string) ($card['cause'] ?? $causes[0]['key']);
        $markup = '<p class="encypher-reader-card__causes">'
            . '<label for="' . esc_attr($id) . '">' . esc_html__('Cause', 'encypher-provenance') . '</label> '
            . '<select id="' . esc_attr($id) . '" class="encypher-reader-card__cause">';
        foreach ($causes as $cause) {
            $key = (string) $cause['key'];
            $markup .= '<option value="' . esc_attr($key) . '"'
                . selected($key, $selected, false) . '>'
                . esc_html((string) $cause['label']) . '</option>';
        }

        return $markup . '</select></p>';
    }

    /**
     * Every refusal code one card accounts for: its own, and the causes it
     * offers behind the same headline.
     *
     * There is one way a code reaches a publisher, and it is this list, which
     * is also what the card's cause control is built from. A code that is
     * named somewhere and selectable nowhere is a code nobody can preview.
     *
     * @param array<string,mixed> $card
     * @return array<int,string>
     */
    public static function card_error_codes(array $card): array
    {
        $codes = [];
        $sources = [$card];
        foreach ((array) ($card['causes'] ?? []) as $cause) {
            $sources[] = (array) $cause['card'];
        }
        foreach ($sources as $source) {
            if (! empty($source['error_code'])) {
                $codes[] = (string) $source['error_code'];
            }
        }

        return array_values(array_unique($codes));
    }

    /**
     * The ordinary verified answer for each control a preview can render.
     *
     * A preview is a placement and branding sample, so a publisher who clicks
     * one of its controls must get the plain "Matches the signed version"
     * result rather than a refusal. These come from the cards that already
     * show that result, named in the fixture file, so the sample behind an
     * entry-point control is the same bytes as the card that documents it and
     * the two cannot drift.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function sample_outcomes(): array
    {
        $file = self::fixture_file();
        $by_id = [];
        foreach ((array) ($file['cards'] ?? []) as $card) {
            if (is_array($card) && ! empty($card['id'])) {
                $by_id[(string) $card['id']] = $card;
            }
        }

        $samples = [];
        foreach ((array) ($file['sample_cards'] ?? []) as $card_id) {
            $card = $by_id[(string) $card_id] ?? null;
            if (! is_array($card)) {
                continue;
            }
            foreach ((array) ($card['outcomes'] ?? []) as $target => $outcome) {
                $samples[(string) $target] = $outcome;
            }
        }

        return $samples;
    }

    /**
     * Sections in reader-hierarchy order, each with its plain caption.
     *
     * @return array<string,array{title:string,intro:string}>
     */
    public static function sections(): array
    {
        return [
            'entry' => [
                'title' => __('Entry points', 'encypher-provenance'),
                'intro' => __('What a reader sees before clicking anything. No check runs until a reader asks for one.', 'encypher-provenance'),
            ],
            'article' => [
                'title' => __('Article results', 'encypher-provenance'),
                'intro' => __('What the dialog says after a reader checks an article.', 'encypher-provenance'),
            ],
            'section' => [
                'title' => __('Section results', 'encypher-provenance'),
                'intro' => __('A reader can check one signed section on its own. The article result is not replaced by it.', 'encypher-provenance'),
            ],
            'media' => [
                'title' => __('Image, audio and video', 'encypher-provenance'),
                'intro' => __('Media marks appear only on files this site signed and still serves unchanged.', 'encypher-provenance'),
            ],
            'refusals' => [
                'title' => __('When a check cannot answer', 'encypher-provenance'),
                'intro' => __('Every refusal a reader can receive, and the wording it produces.', 'encypher-provenance'),
            ],
            'branding' => [
                'title' => __('Branding', 'encypher-provenance'),
                'intro' => __('Your logo and the Powered by Encypher line. Reader branding is a paid add-on, not part of the Publisher Program.', 'encypher-provenance'),
            ],
            'report' => [
                'title' => __('Report page', 'encypher-provenance'),
                'intro' => __('The page a reader reaches from a verification record link. It runs no scripts.', 'encypher-provenance'),
            ],
            'receipt' => [
                'title' => __('Publication receipt', 'encypher-provenance'),
                'intro' => __('The historical document for one signed version. Opening it does not run a new check.', 'encypher-provenance'),
            ],
        ];
    }

    /**
     * The plain caption for one card: when a reader sees this, and why.
     *
     * @param array<string,mixed> $card
     */
    public static function caption(array $card): string
    {
        $captions = [
            'entry.bottom' => __('The default. The control sits under the article text, at the end of the article column.', 'encypher-provenance'),
            'entry.top' => __('The control sits above the article text: under the byline and the main image, right before the first paragraph.', 'encypher-provenance'),
            'entry.below_title' => __('The control sits straight under the headline, above the byline and the main image.', 'encypher-provenance'),
            'entry.floating' => __('The control floats at the foot of the article column and follows the reader down the page. It stays within the column, so it never sits against the edge of the window.', 'encypher-provenance'),
            'entry.media' => __('Marks on signed image, audio and video files, alongside the article control.', 'encypher-provenance'),
            'entry.media.off' => __('Media marks switched off. The article control is unaffected.', 'encypher-provenance'),
            'article.trusted' => __('The article matches the version you signed and the signing credential was accepted.', 'encypher-provenance'),
            'article.ai.created' => __('The article declared that generative AI created it. The label follows your AI disclosure setting above.', 'encypher-provenance'),
            'article.ai.assisted' => __('The article declared generative AI assistance.', 'encypher-provenance'),
            'article.ai.off' => __('The same declaration with the AI label switched off. The declaration still appears in the article details.', 'encypher-provenance'),
            'article.human.declared' => __('A human-source declaration. No AI label is shown, because none was declared.', 'encypher-provenance'),
            'article.rights.allowed' => __('Recorded reuse permissions, including one that was recorded as not allowed.', 'encypher-provenance'),
            'article.rights.license_required' => __('A recorded decision that a license is required, with your public licensing contact.', 'encypher-provenance'),
            'article.rights.unknown' => __('A permission that was never recorded. Unknown stays unknown; it is not a denial.', 'encypher-provenance'),
            'article.identity.verified' => __('A named author whose identity credential was verified.', 'encypher-provenance'),
            'article.identity.claimed' => __('A named author whose identity credential was not verified.', 'encypher-provenance'),
            'article.valid_untrusted' => __('The content matches, but the signing credential was not accepted by the verifier.', 'encypher-provenance'),
            'article.excerpt_verified' => __('A reader checked a quoted passage and it matches the signed article. On your own article page the plugin checks the whole article, so this answer here means the page is serving fewer sentences than were signed: check the theme, the excerpt length and any truncation.', 'encypher-provenance'),
            'article.excerpt_unconfirmed' => __('A reader checked text carrying a marker from your signed article, but its words could not be checked against it. Signed text is kept for 24 hours, so after that a shortened quote, an edited quote and other words carrying a copied marker look the same. On your own article page the plugin checks the whole article, so this answer here means the page is serving fewer sentences than were signed: check the theme, the excerpt length and any truncation.', 'encypher-provenance'),
            'article.changed' => __('The article changed after signing. Readers see this until you sign again.', 'encypher-provenance'),
            'article.invalid' => __('A record exists but failed its own checks.', 'encypher-provenance'),
            'article.revoked' => __('The signing credential was revoked after this version was signed.', 'encypher-provenance'),
            'article.retracted' => __('You withdrew this article\'s signature. Readers are told the publisher retracted it, never that verification failed or that a credential was revoked.', 'encypher-provenance'),
            'article.updated_unsigned' => __('You published an update this site has not signed yet. It reads as publishing order, not as a failure.', 'encypher-provenance'),
            'article.unavailable' => __('The check could not be completed. No conclusion is claimed, and the reader can try again.', 'encypher-provenance'),
            'article.no_provenance' => __('No verification record was found for this article.', 'encypher-provenance'),
            'screen.unavailable' => __('The one screen a reader sees whenever a check cannot answer, for an article or for a file. Pick a cause to see the sentence it produces and whether Try again is offered. A reader is never told which cause it was.', 'encypher-provenance'),
            'screen.changed' => __('The one screen a reader sees when a check completes and rejects what was delivered. Pick a cause to see the sentence it produces. Readers see this until you sign again.', 'encypher-provenance'),
            'screen.not_present' => __('The one screen a reader sees when nothing was found to check against. Pick a cause to see the sentence it produces. It is an absence, never a finding against the content.', 'encypher-provenance'),
            'article.checking' => __('The check while it runs.', 'encypher-provenance'),
            'section.trusted' => __('A reader opened the article result, then checked one signed section.', 'encypher-provenance'),
            'media.image.trusted' => __('The image the reader clicked, with its own details and edit history.', 'encypher-provenance'),
            'media.audio.trusted' => __('An audio file the reader clicked.', 'encypher-provenance'),
            'media.video.trusted' => __('A video file the reader clicked, declared as made with generative AI.', 'encypher-provenance'),
            'branding.standard' => __('Standard Encypher branding: the reader control and the Powered by Encypher line. The paid branding add-on changes both.', 'encypher-provenance'),
            'branding.site_logo' => __('Your own logo in the control and the dialog.', 'encypher-provenance'),
            'branding.no_powered_by' => __('Your logo with the Powered by Encypher line switched off.', 'encypher-provenance'),
            'report.trusted' => __('The public report for a signed article, reached from the verification record link.', 'encypher-provenance'),
            'report.changed' => __('The public report for an article that changed after signing.', 'encypher-provenance'),
            'report.section' => __('The public report scoped to one signed section.', 'encypher-provenance'),
            'receipt.current' => __('The receipt for the version now published, whose public check passed.', 'encypher-provenance'),
            'receipt.superseded' => __('The receipt for an earlier version, replaced by a later signing.', 'encypher-provenance'),
        ];

        // Every refusal reaches a publisher through a collapsed screen card
        // and its cause control, so there is one caption per card and no
        // second place where a cause is described.
        return $captions[(string) ($card['id'] ?? '')] ?? '';
    }

    /**
     * The title a publisher reads on the card.
     *
     * @param array<string,mixed> $card
     */
    public static function card_title(array $card): string
    {
        $expected = isset($card['expect']['state']) ? (string) $card['expect']['state'] : '';
        if ('' !== $expected && ReaderVerdict::is_known_state($expected)) {
            $presentation = ReaderVerdict::presentation($expected);
            $label = (string) $presentation['shortLabel'];
        } else {
            $label = __('Entry point', 'encypher-provenance');
        }

        return $label;
    }

    // ------------------------------------------------------------------
    // Preview documents
    // ------------------------------------------------------------------

    /**
     * The sandboxed document for one card.
     *
     * It contains the real reader stylesheet, the real reader script, the real
     * server-rendered control and dialog markup, and a seeded answer. The only
     * code that is not shipped to readers is the few lines that open a named
     * target so the card is reproducible.
     *
     * Two properties hold for every card, not only the ones whose point they
     * are:
     *
     * - the sample article is laid out the way a theme lays out a real one, so
     *   every control sits inside the article column and in the order a reader
     *   meets it: headline, below-title control, byline, main image, the
     *   control above the article text, the text, then the control below it.
     *   The control markup used to be emitted around the article div, where it
     *   spanned the whole frame and told a publisher the live page would too.
     * - every control the document renders has an answer. A control with no
     *   seeded answer falls closed to "Could not check right now", so an
     *   entry-point card that is purely about placement showed a publisher a
     *   refusal as soon as they clicked it.
     *
     * @param array<string,mixed> $card
     * @param array<string,mixed> $view Output of Frontend::reader_view().
     */
    public static function document(array $card, array $view): string
    {
        $plugin_url = ENCYPHER_PROVENANCE_PLUGIN_URL;
        $nonce = wp_generate_password(16, false, false);
        $post_id = (int) (self::fixture_file()['post_id'] ?? 101);
        $controls = array_map('strval', (array) ($card['controls'] ?? ['article']));

        $declared = (string) ($card['declared_source_type'] ?? '');
        $config = Frontend::reader_config($view);
        $config['restUrl'] = '';
        $config['nonce'] = '';
        $config['postId'] = $post_id;
        // The reader script honors seeded answers only inside a document that
        // says it is a preview, so a published page can never be talked into
        // showing an answer nobody checked.
        $config['preview'] = true;
        $config['declaredSourceType'] = $declared;
        $signed_media = [];
        foreach ((array) (self::fixture_file()['media'] ?? []) as $item) {
            $type = (string) ($item['type'] ?? '');
            if (! in_array($type, $controls, true)) {
                continue;
            }
            $signed_media[] = [
                'id' => (int) ($item['id'] ?? 0),
                'url' => self::media_url($type),
                'type' => $type,
                'claim' => (string) ($item['claim'] ?? ''),
            ];
        }
        $media_enabled = ! empty($view['media_badges']) && ! empty($signed_media);
        $config['mediaBadges'] = $media_enabled;
        $config['signedMedia'] = $media_enabled ? $signed_media : [];

        // Every control this document renders gets an answer: the card's own
        // where it has one, and the ordinary verified sample everywhere else.
        $targets = [$post_id . ':0:'];
        if ($media_enabled) {
            foreach ($signed_media as $item) {
                $targets[] = $post_id . ':' . (int) $item['id'] . ':';
            }
        }
        $outcomes = (array) ($card['outcomes'] ?? []);
        $samples = self::sample_outcomes();
        foreach ($targets as $target) {
            if (! array_key_exists($target, $outcomes) && isset($samples[$target])) {
                $outcomes[$target] = $samples[$target];
            }
        }
        $config['previewOutcomes'] = (object) $outcomes;

        // The same placement rules the front end applies, so a card that says
        // "above the article" puts the control above the article text here too.
        $above = '';
        $below_title = '';
        $below = '';
        $floating = '';
        if (in_array('article', $controls, true)) {
            $disclosure = Frontend::ai_disclosure_markup($declared, $view);
            $beside_control = 'control' === ($view['ai_label_placement'] ?? 'headline');
            if (empty($view['show_badge'])) {
                if ('' !== $disclosure) {
                    if ($beside_control) {
                        $below = Frontend::badge_wrapper($disclosure, 'bottom');
                    } else {
                        $above = Frontend::badge_wrapper($disclosure, 'top');
                    }
                }
            } else {
                $entry_markup = Frontend::badge_markup(
                    ['post_id' => $post_id, 'generation' => 'urn:c2pa:preview-article', 'report_url' => ''],
                    $view
                ) . ($beside_control ? $disclosure : '');
                if ('bottom-right' === $view['badge_position']) {
                    $floating = Frontend::badge_wrapper($entry_markup, 'floating');
                } elseif ('top' === $view['badge_position']) {
                    $above = Frontend::badge_wrapper($entry_markup, 'top');
                } elseif ('below-title' === $view['badge_position']) {
                    $below_title = Frontend::badge_wrapper($entry_markup, 'below-title');
                } else {
                    $below = Frontend::badge_wrapper($entry_markup, 'bottom');
                }
                if (! $beside_control && '' !== $disclosure) {
                    $above = Frontend::badge_wrapper($disclosure, 'top') . $above;
                }
            }
        }

        $draft_backdrop = array_key_exists('preview_title', $card);

        // The main image goes where a theme puts a featured image: under the
        // byline, above the article text. It is what makes the order of the
        // control positions readable, because "above the article text" and
        // "below the title" are the same place without it. When the card
        // shows signed media, the signed image IS that image.
        $main_image = '';
        $media_markup = '';
        if ($media_enabled) {
            foreach ($signed_media as $item) {
                $element = self::media_element($item['type'], $item['url']);
                if ('image' === $item['type'] && '' === $main_image) {
                    $main_image = $element;
                    continue;
                }
                $media_markup .= $element;
            }
        }
        if ('' === $main_image && ! $draft_backdrop) {
            $main_image = self::sample_figure_markup();
        }

        $plan = [
            'id' => (string) ($card['id'] ?? ''),
            'postId' => $post_id,
            'open' => (string) ($card['open'] ?? ''),
            'then' => array_map('strval', (array) ($card['then'] ?? [])),
            // Offline comparison overrides; absent keys use the real default.
            'details' => array_intersect_key(
                (array) ($card['preview_details'] ?? []),
                ['verification' => true, 'technical' => true]
            ),
        ];

        $preview_title = $draft_backdrop
            ? (string) $card['preview_title']
            : __('Council passes budget after long debate', 'encypher-provenance');
        $preview_byline = $draft_backdrop
            ? (string) ($card['preview_byline'] ?? '')
            : __('Jane Reporter', 'encypher-provenance');
        $preview_opening = $draft_backdrop
            ? (string) ($card['preview_opening'] ?? '')
            : __('This is sample article text. Nothing on this page is a real article, and no check is performed.', 'encypher-provenance');

        // Each srcdoc is a separate document, not the parent admin page.
        // Isolated core queues keep dependency/tag handling without marking
        // another preview's assets done or draining the parent's resources.
        $preview_styles = new \WP_Styles();
        $preview_styles->add('encypher-reader-preview-frontend', $plugin_url . 'assets/css/frontend.css', [], Frontend::reader_asset_version());
        $preview_styles->enqueue('encypher-reader-preview-frontend');
        $preview_scripts = new \WP_Scripts();
        $preview_scripts->add('encypher-reader-preview-frontend', $plugin_url . 'assets/js/frontend.js', [], Frontend::reader_asset_version());
        $preview_scripts->enqueue('encypher-reader-preview-frontend');
        $preview_config = 'window.EncypherProvenanceFrontend = ' . wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . ';'
            . "\nwindow.EncypherPreviewPlan = " . wp_json_encode($plan, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . ';';

        $buffer_level = ob_get_level();
        ob_start();
        try {
        ?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr(str_replace('_', '-', get_locale())); ?>" dir="<?php echo is_rtl() ? 'rtl' : 'ltr'; ?>">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<meta http-equiv="Content-Security-Policy" content="<?php echo esc_attr(self::content_security_policy($nonce)); ?>" />
<title><?php echo esc_html(self::card_title($card)); ?></title>
<?php $preview_styles->do_items(['encypher-reader-preview-frontend']); ?>
<style nonce="<?php echo esc_attr($nonce); ?>">
body { margin: 0; padding: 24px; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #1f2933; background: #fff; }
.encypher-preview-article { max-width: 640px; margin: 0 auto; }
.encypher-preview-article h1 { font-size: 26px; line-height: 1.25; margin: 0 0 8px; }
.encypher-preview-article p.byline { color: #52606d; margin: 0 0 16px; }
.encypher-preview-article p { line-height: 1.6; }
.encypher-preview-article img, .encypher-preview-article video { max-width: 100%; height: auto; display: block; margin: 16px 0; }
.encypher-preview-figure { height: 240px; margin: 0 0 16px; border-radius: 3px; background: linear-gradient(135deg, #c6d4df 0%, #9fb3c8 45%, #829ab1 100%); }
.encypher-preview-figure::after { content: attr(data-encypher-figure-note); display: block; padding: 8px 10px; font-size: 12px; color: #243b53; }
</style>
</head>
<body>
<div class="encypher-preview-article">
<h1><?php echo esc_html($preview_title); ?></h1>
<?php echo $below_title; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plugin-generated control markup, escaped in Frontend. ?>
<?php if ('' !== $preview_byline) : ?>
<p class="byline"><?php
/* translators: %s: author byline shown in the article preview. */
echo esc_html(sprintf(__('By %s', 'encypher-provenance'), $preview_byline)); ?></p>
<?php endif; ?>
<?php echo $main_image; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plugin-generated markup with escaped URLs. ?>
<?php echo $above; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plugin-generated control markup, escaped in Frontend. ?>
<?php if ('' !== $preview_opening) : ?>
<p><?php echo esc_html($preview_opening); ?></p>
<?php endif; ?>
<?php echo $media_markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plugin-generated markup with escaped URLs. ?>
<?php if (! $draft_backdrop) : ?>
<p><?php echo esc_html__('The council approved the budget after two hours of debate.', 'encypher-provenance'); ?></p>
<?php endif; ?>
<?php echo $below; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plugin-generated control markup, escaped in Frontend. ?>
<?php echo $floating; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plugin-generated control markup, escaped in Frontend. ?>
</div>
<?php echo Frontend::modal_markup($view); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plugin-generated dialog markup, escaped in Frontend. ?>
<?php
        // WP 6.0's queue wraps inline data without the inline-attributes filter.
        // The core inline tag API (5.7+) accepts the document nonce directly;
        // keep only the external resource in the isolated dependency queue.
        wp_print_inline_script_tag($preview_config, ['nonce' => $nonce]);
        $preview_scripts->do_items(['encypher-reader-preview-frontend']);
        wp_print_inline_script_tag(<<<'JS'
(function () {
    var plan = window.EncypherPreviewPlan || {};
    // A preview that reached the network would be a lie about what it costs.
    // Report any attempt to the gallery instead of failing silently.
    document.addEventListener('securitypolicyviolation', function (event) {
        try {
            window.parent.postMessage({
                encypherPreview: plan.id,
                violation: String(event.violatedDirective || '')
            }, '*');
        } catch (error) { /* an opaque parent is not reachable; nothing to do */ }
    });
    function control(target) {
        var parts = String(target || '').split(':');
        var attachmentId = Number(parts[1] || 0);
        if (attachmentId > 0) {
            return document.querySelector('.encypher-c2pa-media-badge[data-attachment-id="' + attachmentId + '"]');
        }
        return document.querySelector('.encypher-c2pa-badge[data-post-id="' + Number(parts[0] || 0) + '"]');
    }
    function preparePreviewDetails() {
        var sections = Object.keys(plan.details || {});
        if (!sections.length) { return; }
        var modal = document.querySelector('.encypher-c2pa-modal');
        if (!modal) { return; }
        var selectors = {
            verification: '.encypher-verification-checks',
            technical: '.encypher-verification-technical'
        };
        var configured = new WeakSet();
        function configureNewDetails() {
            sections.forEach(function (section) {
                var details = modal.querySelector(selectors[section]);
                if (details && !configured.has(details)) {
                    details.open = plan.details[section] === true;
                    configured.add(details);
                }
            });
        }
        // Comparisons configure only new sections. Manual toggles on existing
        // sections stay untouched. The observer is absent from normal previews.
        new MutationObserver(configureNewDetails).observe(modal, { childList: true, subtree: true });
        configureNewDetails();
    }
    function run() {
        var reader = window.EncypherProvenanceReader;
        if (!reader || !plan.open) { return; }
        var entry = control(plan.open);
        if (!entry) { return; }
        preparePreviewDetails();
        // Nobody asked for this dialog: the gallery seeds it so the card has
        // something to show. It must not take the publisher's keyboard
        // position, in this frame or the screen around it.
        reader.open(entry, { focus: false });
        (plan.then || []).forEach(function (step) {
            var blockId = String(step).indexOf('section:') === 0 ? String(step).slice(8) : '';
            if (!blockId) { return; }
            window.setTimeout(function () {
                var button = document.querySelector('.encypher-editorial-section-button[data-block-id="' + blockId + '"]');
                if (button) { button.click(); }
            }, 0);
        });
    }
    // A publisher who has clicked into this preview is typing into a
    // sandboxed frame, and nothing they press reaches the screen that is
    // showing it, so Escape cannot close the window the preview sits in. Tell
    // the parent instead. The reader dialog keeps Escape for itself whenever
    // it is open, because inside the preview that is what Escape means.
    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') { return; }
        // The reader script is loaded above this one, so it hears Escape
        // first and consumes the press when its dialog was open. Reading the
        // dialog's own hidden flag is not enough: by the time this runs, the
        // dialog it has just closed is already hidden, and one press closed
        // both the dialog and the window around it.
        if (event.defaultPrevented) { return; }
        var modal = document.querySelector('.encypher-c2pa-modal');
        if (modal && !modal.hidden) { return; }
        try {
            window.parent.postMessage({ encypherPreviewEscape: plan.id || true }, '*');
        } catch (error) { /* an opaque parent is not reachable; nothing to do */ }
    });
    if (document.readyState === 'complete') { run(); } else { window.addEventListener('load', run); }
}());
JS,
            ['nonce' => $nonce]
        );
?>
</body>
</html>
        <?php
            return (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $buffer_level) {
                ob_end_clean();
            }
        }
    }

    /** The frame policy: a preview may render, and may not talk to anything. */
    public static function content_security_policy(string $nonce): string
    {
        $plugin = ENCYPHER_PROVENANCE_PLUGIN_URL;
        $uploads = function_exists('wp_get_upload_dir') ? (string) (wp_get_upload_dir()['baseurl'] ?? '') : '';

        return "default-src 'none'; connect-src 'none'; script-src " . $plugin . " 'nonce-" . $nonce . "';"
            . " style-src " . $plugin . " 'unsafe-inline'; img-src " . $plugin . ' ' . $uploads . " data:;"
            . ' media-src ' . $plugin . " data:; font-src 'none'; form-action 'none'; base-uri 'none'";
    }

    /**
     * The sample article's main image.
     *
     * Drawn in CSS rather than shipped as a file: a preview that fetched a
     * photograph would need a network rule for it, and the point of the image
     * is the space it occupies between the byline and the first paragraph,
     * which is where the "above the article text" control lands on a real
     * theme.
     */
    private static function sample_figure_markup(): string
    {
        return '<div class="encypher-preview-figure" role="img" data-encypher-figure-note="'
            . esc_attr__('Sample main image', 'encypher-provenance') . '" aria-label="'
            . esc_attr__('Sample main image', 'encypher-provenance') . '"></div>';
    }

    /** A packaged stand-in file for each media kind. */
    private static function media_url(string $type): string
    {
        if ('image' === $type) {
            return ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/reader-fixtures/sample-image.svg';
        }

        return 'data:' . ('audio' === $type ? 'audio/mpeg' : 'video/mp4') . ';base64,AAAAAA==';
    }

    private static function media_element(string $type, string $url): string
    {
        if ('image' === $type) {
            return '<img src="' . esc_url($url) . '" alt="' . esc_attr__('Sample signed image', 'encypher-provenance') . '" width="560" height="315" />';
        }
        if ('audio' === $type) {
            return '<audio src="' . esc_url($url, ['data', 'http', 'https']) . '" controls></audio>';
        }

        return '<video src="' . esc_url($url, ['data', 'http', 'https']) . '" controls width="560" height="315"></video>';
    }

    /**
     * The public report document for a canned report fixture.
     *
     * @param array<string,mixed> $report
     */
    public static function report_document(array $report): string
    {
        if (! class_exists('\WP_REST_Response')) {
            return '';
        }
        $data = new \WP_REST_Response((array) ($report['data'] ?? []));
        $buffer_level = ob_get_level();
        ob_start();
        try {
            include dirname(__DIR__) . '/templates/provenance-report.php';
            return (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $buffer_level) {
                ob_end_clean();
            }
        }
    }

    /**
     * The publication receipt document for a canned receipt fixture, or '' when
     * this build does not expose the receipt builder.
     *
     * @param array<string,mixed> $receipt
     */
    public static function receipt_document(array $receipt): string
    {
        if (
            ! class_exists(PublicationAssurance::class)
            || ! method_exists(PublicationAssurance::class, 'receipt_document')
        ) {
            return '';
        }
        $payload = (array) ($receipt['payload'] ?? []);

        return (string) PublicationAssurance::receipt_document(
            $payload,
            (string) ($payload['availability'] ?? 'public'),
            (string) ($payload['integrity'] ?? 'unknown'),
            ''
        );
    }

    // ------------------------------------------------------------------
    // Live preview endpoint
    // ------------------------------------------------------------------

    /**
     * Rebuild the settings gallery for settings that are not saved yet.
     *
     * Whoever may change the reader experience, nonce checked, and it never
     * calls Encypher, /verify or /verify-media: it renders markup from the
     * same canned answers the page already shipped.
     */
    public function handle_preview(): void
    {
        if (! current_user_can(Access::MANAGE_READER)) {
            wp_send_json_error(['code' => 'forbidden'], 403);
        }
        check_ajax_referer(self::SAVE_ACTION, 'nonce');

        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- check_ajax_referer() above verifies this request; sanitize_submission() sanitizes every value.
        $raw = self::sanitize_submission($_POST['settings'] ?? []);
        $entitled = Capabilities::allows(Capabilities::WHITE_LABEL);
        $applied = self::apply_reader_settings(Frontend::settings(), $raw, $entitled);

        // A caller may name the cards it needs. The gallery does that for the
        // cards it deferred, so scrolling costs one card rather than forty.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- check_ajax_referer() above verifies this request; each id is sanitized below.
        $wanted = isset($_POST['cards']) && is_array($_POST['cards'])
            ? array_map('sanitize_text_field', array_map('strval', wp_unslash($_POST['cards']))) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each id is sanitized here.
            : [];

        // A card that collapses several causes behind one reader headline is
        // built for the cause the publisher picked, through this same path.
        // A cause is one name; anything with structure in it is not one, and
        // is dropped rather than flattened into a string.
        $chosen = [];
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- check_ajax_referer() above verifies this request; each value is sanitized here.
        foreach ((array) wp_unslash($_POST['causes'] ?? []) as $card_id => $cause) {
            if (is_scalar($cause)) {
                $chosen[sanitize_text_field((string) $card_id)] = sanitize_text_field((string) $cause);
            }
        }

        $documents = [];
        $pinned = [];
        foreach (self::cards() as $card) {
            $id = (string) $card['id'];
            if ([] !== $wanted && ! in_array($id, $wanted, true)) {
                continue;
            }
            if (isset($chosen[$id])) {
                $card = self::card_with_cause($card, (string) $chosen[$id]);
            }
            $view = Frontend::reader_view(
                self::card_view_settings($card, $applied['settings']),
                self::card_entitlement($card, $entitled)
            );
            $documents[$id] = self::document($card, $view);
            $pinned[$id] = self::pinned_note($card);
        }

        // Reports and receipts are built only when a caller names them. They
        // are fixed documents that no reader setting changes, so a settings
        // rebuild must not pay for them; an opening section asks for its own
        // by id and gets them.
        if ([] !== $wanted) {
            foreach (['reports' => 'report', 'receipts' => 'receipt'] as $fixture_key => $kind) {
                foreach ((array) (self::fixture_file()[$fixture_key] ?? []) as $fixture) {
                    if (! is_array($fixture)) {
                        continue;
                    }
                    $id = (string) ($fixture['id'] ?? '');
                    if ('' === $id || ! in_array($id, $wanted, true)) {
                        continue;
                    }
                    $document = 'report' === $kind
                        ? self::report_document($fixture)
                        : self::receipt_document($fixture);
                    if ('' !== $document) {
                        $documents[$id] = $document;
                    }
                }
            }
        }

        // The pinned sentence belongs to the card as it was built: a cause
        // brings its own fixed settings, so a card rebuilt for a different
        // cause would otherwise keep describing the one before it.
        wp_send_json_success(['documents' => $documents, 'pinned' => $pinned]);
    }

    /**
     * Build the reader preview for one editor's unsaved draft.
     *
     * The subject is a post, so the question asked is the post's own question:
     * may this user edit it. A contributor who may edit a draft may see what
     * its readers would see. The site's saved reader settings are used as they
     * are, because this endpoint changes nothing and previews nothing the
     * publisher has not already chosen.
     */
    public function handle_draft_preview(): void
    {
        check_ajax_referer(self::DRAFT_PREVIEW_ACTION, 'nonce');

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_ajax_referer() above verifies this request.
        $post_id = isset($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0;
        if ($post_id <= 0 || ! current_user_can('edit_post', $post_id)) {
            wp_send_json_error(['code' => 'forbidden'], 403);
        }

        // The draft group is sanitized field by field in draft_card(), which is
        // where its shape is known.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- check_ajax_referer() above verifies this request; draft_card() sanitizes each field.
        $draft = isset($_POST['draft']) && is_array($_POST['draft']) ? (array) wp_unslash($_POST['draft']) : [];
        if (empty($draft)) {
            wp_send_json_error(['code' => 'missing_draft'], 400);
        }

        $entitled = Capabilities::allows(Capabilities::WHITE_LABEL);
        $card = self::draft_card((array) $draft);
        $documents = [
            (string) $card['id'] => self::document(
                $card,
                Frontend::reader_view(Frontend::settings(), $entitled)
            ),
        ];

        wp_send_json_success(['documents' => $documents]);
    }

    /**
     * The settings one card renders with.
     *
     * A card may pin a setting when its whole purpose is to show one fixed
     * state: the three entry-point cards each show one control position, and
     * the AI-label-off card shows what the label being off looks like. Those
     * pins are named on the card itself. Every other card follows the live
     * form, so switching a setting changes what the gallery shows, which is
     * what the screen promises.
     *
     * @param array<string,mixed> $card
     * @param array<string,mixed> $settings Current or unsaved reader settings.
     * @return array<string,mixed>
     */
    public static function card_view_settings(array $card, array $settings): array
    {
        $pinned = is_array($card['pinned'] ?? null) ? $card['pinned'] : [];

        return [] === $pinned ? $settings : array_merge($settings, $pinned);
    }

    /**
     * Whether a card renders under the white-label grant.
     *
     * A branding card that declares `white_label` shows the entitled result; it
     * is only ever offered to a site that holds the grant. Every other card
     * follows the site's real entitlement, so the gallery shows the publisher
     * what its own readers get.
     *
     * @param array<string,mixed> $card
     */
    public static function card_entitlement(array $card, bool $entitled): bool
    {
        if (array_key_exists('white_label', $card)) {
            return (bool) $card['white_label'] && $entitled;
        }

        return $entitled;
    }

    /**
     * A one-off card for the current editor draft.
     *
     * The labelled facts come from the existing editor-preview projection, so
     * the dialog shows what the draft would disclose, with no saving, signing
     * or publishing, and no invented signing time.
     *
     * @param array<string,mixed> $draft
     * @return array<string,mixed>
     */
    public static function draft_card(array $draft): array
    {
        $facts = [];
        foreach ((array) ($draft['facts'] ?? []) as $fact) {
            if (! is_array($fact)) {
                continue;
            }
            $label = sanitize_text_field((string) ($fact['label'] ?? ''));
            $value = sanitize_text_field((string) ($fact['value'] ?? ''));
            if ('' !== $label && '' !== $value && count($facts) < 40) {
                $facts[] = ['label' => $label, 'value' => $value];
            }
        }
        $title = wp_html_excerpt(
            sanitize_text_field(substr((string) ($draft['title'] ?? ''), 0, 1024)),
            200,
            '...'
        );
        if ('' === $title) {
            $title = __('Untitled draft', 'encypher-provenance');
        }
        $byline = wp_html_excerpt(
            sanitize_text_field(substr((string) ($draft['byline'] ?? ''), 0, 1024)),
            200,
            '...'
        );
        $opening_raw = substr((string) ($draft['opening'] ?? ''), 0, 8192);
        $opening = wp_html_excerpt(
            sanitize_text_field(wp_strip_all_tags($opening_raw, true)),
            600,
            '...'
        );
        $outcome = (string) ($draft['outcome'] ?? 'trusted');
        $wire = [
            'trusted' => ['status' => 'verified_trusted', 'signer_trust' => 'trusted', 'valid' => true],
            'valid_untrusted' => ['status' => 'valid_untrusted', 'signer_trust' => 'untrusted', 'valid' => true],
            'changed' => ['status' => 'changed', 'signer_trust' => 'trusted', 'tampered' => true],
            'unavailable' => ['status' => 'unavailable', 'signer_trust' => 'unknown', 'retryable' => true],
        ];
        $verdict = array_merge(
            [
                'schema_version' => 1,
                'provenance_present' => true,
                'valid' => false,
                'reason_code' => 'PREVIEW',
            ],
            $wire[$outcome] ?? $wire['trusted']
        );

        return [
            'id' => 'draft.preview',
            'section' => 'article',
            'controls' => ['article'],
            'open' => '101:0:',
            'declared_source_type' => sanitize_text_field((string) ($draft['digital_source_type'] ?? '')),
            'preview_title' => $title,
            'preview_byline' => $byline,
            'preview_opening' => $opening,
            'expect' => ['state' => ReaderVerdict::verdict_from_payload(['reader_verdict' => $verdict])['status'] ?? 'unavailable'],
            'outcomes' => [
                '101:0:' => [
                    'http_status' => 200,
                    'body' => [
                        'signing_identity' => sanitize_text_field((string) ($draft['signer'] ?? '')),
                        'reader_verdict' => $verdict,
                        'editorial' => [
                            'schema_version' => 1,
                            'binding_confirmed' => true,
                            'scope' => ['type' => 'article'],
                            'summary' => [
                                'digital_source_type' => sanitize_text_field((string) ($draft['digital_source_type'] ?? '')),
                            ],
                            'preview_facts' => $facts,
                            'technical' => ['ninjs' => []],
                        ],
                    ],
                ],
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Assets
    // ------------------------------------------------------------------

    public function enqueue_assets(string $hook = ''): void
    {
        if (false === strpos($hook, self::PAGE_SLUG)) {
            return;
        }
        wp_enqueue_media();
        // The shared screen header and tab bar are styled by the settings
        // stylesheet the other Encypher screens load.
        wp_enqueue_style(
            'encypher-provenance-settings',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/css/settings-page.css',
            [],
            ENCYPHER_PROVENANCE_VERSION
        );
        wp_enqueue_style(
            'encypher-reader-experience',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/css/reader-experience.css',
            ['encypher-provenance-settings'],
            ENCYPHER_PROVENANCE_VERSION
        );
        wp_enqueue_script(
            'encypher-reader-experience',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/reader-experience.js',
            [],
            ENCYPHER_PROVENANCE_VERSION,
            true
        );
        wp_localize_script(
            'encypher-reader-experience',
            'EncypherReaderExperience',
            [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'action' => self::PREVIEW_ACTION,
                'nonce' => wp_create_nonce(self::SAVE_ACTION),
                // Which sections a publisher left open is a preference, not
                // site data, so it stays in this browser and is keyed to the
                // account: two editors sharing a machine do not inherit each
                // other's screen.
                'sectionStateKey' => 'encypher-reader-sections-' . (int) get_current_user_id(),
                // The one answer to "which section is open by default", the
                // same one render_page() used, so the screen and the script
                // cannot disagree.
                'defaultSection' => self::default_open_section(self::rendered_section_keys()),
                'strings' => [
                    'interact' => __('Interact with this preview', 'encypher-provenance'),
                    'stop' => __('Stop interacting', 'encypher-provenance'),
                    'phoneWidth' => __('Phone width', 'encypher-provenance'),
                    'desktopWidth' => __('Desktop width', 'encypher-provenance'),
                    'updating' => __('Updating previews', 'encypher-provenance'),
                    'updated' => __('Previews updated', 'encypher-provenance'),
                    'failed' => __('The previews could not be updated. The saved settings are still shown.', 'encypher-provenance'),
                    'networkAttempt' => __('This preview tried to reach the network and was blocked. Report this to support.', 'encypher-provenance'),
                    'previewFailed' => __('This preview could not be built.', 'encypher-provenance'),
                    'previewRetry' => __('Retry', 'encypher-provenance'),
                    'previewExpired' => __('This screen has been open long enough that its security token expired. Reload the page to build the previews.', 'encypher-provenance'),
                ],
            ]
        );
    }

    /** The block editor entry point for the draft reader preview. */
    public function enqueue_editor_preview(): void
    {
        // The preview shows an article as a reader would receive it once
        // signed. The site editor and the synced-pattern editor hold no such
        // article, so it is offered exactly where the signing sidebar is: the
        // post editor, for a signed post type, to a user who may author it.
        if (! Admin::block_editor_screen_is_signable()) {
            return;
        }
        // The dialog renders a real reader document in an iframe. Without the
        // frame rule the browser falls back to 300x150 and cuts the verdict
        // off, so the same stylesheet the gallery uses ships here too.
        wp_enqueue_style(
            'encypher-reader-experience',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/css/reader-experience.css',
            [],
            ENCYPHER_PROVENANCE_VERSION
        );
        wp_enqueue_script(
            'encypher-editor-reader-preview',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/editor-reader-preview.js',
            ['wp-plugins', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-i18n', 'wp-api-fetch'],
            ENCYPHER_PROVENANCE_VERSION,
            true
        );
        wp_localize_script(
            'encypher-editor-reader-preview',
            'EncypherReaderPreview',
            [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'action' => self::DRAFT_PREVIEW_ACTION,
                'nonce' => wp_create_nonce(self::DRAFT_PREVIEW_ACTION),
                'restNonce' => wp_create_nonce('wp_rest'),
                'outcomes' => [
                    ['value' => 'trusted', 'label' => __('After signing, if the check passes', 'encypher-provenance')],
                    ['value' => 'valid_untrusted', 'label' => __('Signing credential not accepted', 'encypher-provenance')],
                    ['value' => 'changed', 'label' => __('Article changed after signing', 'encypher-provenance')],
                    ['value' => 'unavailable', 'label' => __('Check cannot run', 'encypher-provenance')],
                ],
                'strings' => [
                    'open' => __('Preview what readers see', 'encypher-provenance'),
                    'title' => __('Preview what readers see', 'encypher-provenance'),
                    'note' => self::editor_preview_note(),
                    'outcomeLabel' => __('Show the result for', 'encypher-provenance'),
                    'loading' => __('Building the preview', 'encypher-provenance'),
                    'failed' => __('The preview could not be built. Save the draft and try again.', 'encypher-provenance'),
                    'frame' => __('Reader preview of this draft', 'encypher-provenance'),
                    'close' => __('Close', 'encypher-provenance'),
                    'publishLink' => __('Preview what readers see', 'encypher-provenance'),
                ],
            ]
        );
    }

    /**
     * What this preview is, said accurately for the article being edited.
     *
     * On an article that already has a signed record, "nothing was signed"
     * reads as though the preview failed. What it actually shows is the
     * current draft, which is the distinction an editor needs.
     */
    public static function editor_preview_note(): string
    {
        $post_id = function_exists('get_the_ID') ? (int) get_the_ID() : 0;
        $signed = false;
        if ($post_id > 0 && class_exists(ContentStatus::class)) {
            $details = ContentStatus::details_for_post($post_id);
            $signed = in_array(
                (string) ($details['display_state'] ?? ''),
                ['signed', 'verified', 'edited'],
                true
            );
        }

        return $signed
            ? __('Preview of the current draft in this editor, not of the signed version. Nothing was saved or signed.', 'encypher-provenance')
            : __('Preview of the current draft. Nothing was saved or signed. Readers see this after the article is signed and checked.', 'encypher-provenance');
    }

    /** The Classic editor gets the same entry point as a link. */
    public function register_classic_preview_box(): void
    {
        if (! current_user_can(Access::MANAGE_READER) || ! function_exists('get_current_screen')) {
            return;
        }
        $screen = get_current_screen();
        if ($screen && 'post' === $screen->base && ! $screen->is_block_editor()) {
            add_meta_box(
                'encypher-reader-preview',
                __('Preview what readers see', 'encypher-provenance'),
                [$this, 'render_classic_preview_box'],
                null,
                'side',
                'low'
            );
        }
    }

    public function render_classic_preview_box(): void
    {
        if (! current_user_can(Access::MANAGE_READER)) {
            return;
        }
        printf(
            '<p>%s</p><p><a class="button" href="%s">%s</a></p>',
            esc_html__('See every reader result this site can produce, including the AI label and your branding.', 'encypher-provenance'),
            esc_url(admin_url('admin.php?page=' . self::PAGE_SLUG)),
            esc_html__('Open the reader experience', 'encypher-provenance')
        );
    }

    // ------------------------------------------------------------------
    // Page
    // ------------------------------------------------------------------

    public function render_page(): void
    {
        if (! current_user_can(Access::MANAGE_READER)) {
            wp_die(esc_html__('You do not have permission to view reader settings.', 'encypher-provenance'));
        }
        $settings = Frontend::settings();
        $entitled = Capabilities::allows(Capabilities::WHITE_LABEL);
        $view = Frontend::reader_view($settings, $entitled);
        $sections = self::sections();
        $cards = self::cards();

        echo '<div class="wrap encypher-reader-experience">';
        // The same lockup, screen name and tab bar as the other Encypher
        // screens, so this one does not read as a different plugin.
        $encypher_page_title = __('Reader experience', 'encypher-provenance');
        $encypher_page_description = __('Everything on this page is what a reader gets, rendered by the code that runs on your site. No article is checked and nothing is sent to Encypher.', 'encypher-provenance');
        $encypher_current_screen = 'reader';
        include dirname(__DIR__) . '/admin/partials/page-header.php';

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag from our own redirect.
        if (isset($_GET['encypher-saved'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag from our own redirect.
            $rejected = array_filter(explode(',', sanitize_text_field(wp_unslash((string) ($_GET['encypher-rejected'] ?? '')))));
            echo '<div class="notice notice-success"><p>'
                . esc_html__('Reader settings saved.', 'encypher-provenance') . '</p></div>';
            if (! empty($rejected)) {
                echo '<div class="notice notice-warning"><p>'
                    . esc_html__('Some branding choices were not saved. Reader branding is a paid add-on, and a logo must be a PNG, JPEG or WebP file.', 'encypher-provenance')
                    . '</p></div>';
            }
        }

        $this->render_settings_form($settings, $view, $entitled);

        // Every section arrives as a disclosure panel, and only one is open. A
        // reader surface is a sandboxed document carrying the whole reader
        // stylesheet and script, so the old screen built eleven of them into
        // the first response and then pulled the remaining thirty-nine in as
        // soon as anything moved the page. Nothing is built here now: the open
        // section asks for its own documents once the page is interactive, and
        // a closed section asks for nothing at all.
        //
        // The pattern is the one the WordPress admin uses for its own
        // accordions: a heading holding a button that owns the panel. A
        // details element would be less code, but several browser and screen
        // reader pairs expose a summary as a button whose children are
        // presentational, which would have hidden all eight section headings
        // from heading navigation on this screen.
        $rendered_keys = self::rendered_section_keys();
        $open_key = self::default_open_section($rendered_keys);

        foreach ($sections as $key => $section) {
            if (! in_array($key, $rendered_keys, true)) {
                continue;
            }
            $open = $key === $open_key;
            $panel_id = 'encypher-reader-' . $key . '-panel';
            echo '<section class="encypher-reader-section" id="encypher-reader-' . esc_attr($key) . '"'
                . ' data-encypher-section="' . esc_attr($key) . '">';
            echo '<h2 class="encypher-reader-section__heading">'
                . '<button type="button" class="encypher-reader-section__toggle"'
                . ' aria-expanded="' . ($open ? 'true' : 'false') . '"'
                . ' aria-controls="' . esc_attr($panel_id) . '">'
                . esc_html($section['title'])
                . '</button></h2>';
            echo '<div class="encypher-reader-section__panel" id="' . esc_attr($panel_id) . '"'
                . ($open ? '' : ' hidden') . '>';
            echo '<p class="encypher-reader-section__intro">' . esc_html($section['intro']) . '</p>';
            echo '<div class="encypher-reader-cards">';
            if ('report' === $key) {
                $this->render_document_cards('reports', 'report_document');
            } elseif ('receipt' === $key) {
                $this->render_document_cards('receipts', 'receipt_document');
            } else {
                foreach (self::section_cards($cards, $key) as $card) {
                    $this->render_card($card, $settings, $entitled);
                }
                if ('branding' === $key && ! $entitled) {
                    $this->render_locked_branding_card();
                }
            }
            echo '</div></div></section>';
        }

        // One dialog for the whole screen, after the sections so nothing
        // inside a panel can own it.
        echo self::popout_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup with escaped labels.

        echo '</div>';
    }

    /**
     * The cards belonging to one section.
     *
     * @param array<int,array<string,mixed>> $cards
     * @return array<int,array<string,mixed>>
     */
    private static function section_cards(array $cards, string $key): array
    {
        return array_values(array_filter($cards, static function (array $card) use ($key): bool {
            return $key === (string) ($card['section'] ?? 'article');
        }));
    }

    /**
     * The sections this build actually renders, in screen order.
     *
     * A section with no cards is not rendered, and the report and receipt
     * sections are always rendered because their documents come from fixtures
     * rather than cards.
     *
     * @return array<int,string>
     */
    public static function rendered_section_keys(): array
    {
        $cards = self::cards();
        $keys = [];
        foreach (array_keys(self::sections()) as $key) {
            if ('report' === $key || 'receipt' === $key || ! empty(self::section_cards($cards, $key))) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Which section is open for a publisher with no stored preference.
     *
     * The server decides it and the browser reads it back from the localized
     * config, so there is one answer rather than a server that opens whatever
     * renders first and a script that falls back to a named key. A build whose
     * fixtures leave the named section empty falls back to the first section
     * that rendered, so the screen is never entirely shut.
     *
     * @param array<int,string> $rendered_keys Sections this page actually has.
     */
    public static function default_open_section(array $rendered_keys): string
    {
        if (in_array(self::DEFAULT_OPEN_SECTION, $rendered_keys, true)) {
            return self::DEFAULT_OPEN_SECTION;
        }

        return (string) ($rendered_keys[0] ?? self::DEFAULT_OPEN_SECTION);
    }


    /**
     * @param array<string,mixed> $settings
     * @param array<string,mixed> $view
     */
    private function render_settings_form(array $settings, array $view, bool $entitled): void
    {
        $access = self::branding_access();
        $locked_note = self::branding_locked_note($access);
        echo '<form class="encypher-reader-settings" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(self::SAVE_ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::SAVE_ACTION) . '" />';
        echo '<h2>' . esc_html__('Reader settings', 'encypher-provenance') . '</h2>';
        echo '<p>' . esc_html__('Changing a setting updates the previews below straight away. Nothing is stored until you save.', 'encypher-provenance') . '</p>';
        echo '<table class="form-table" role="presentation"><tbody>';

        echo '<tr><th scope="row">' . esc_html__('Reader control', 'encypher-provenance') . '</th><td>';
        echo '<label><input type="checkbox" name="encypher_reader[show_badge]" value="1" '
            . checked(! empty($view['show_badge']), true, false)
            . ($entitled ? '' : ' disabled') . ' data-encypher-reader-field="show_badge" /> '
            . esc_html__('Show the About this article control', 'encypher-provenance') . '</label>';
        if (! $entitled) {
            echo '<p class="description">' . esc_html($locked_note) . ' '
                . esc_html__('Until then the control stays visible.', 'encypher-provenance') . '</p>';
        }
        echo '</td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Control position', 'encypher-provenance') . '</th><td>';
        // The stored values are unchanged. `top` is labelled for where it
        // actually lands on a theme: under the byline and the main image, at
        // the head of the article text. "Above the article" read as above the
        // headline, which no position does.
        $positions = [
            'bottom' => __('Below the article', 'encypher-provenance'),
            'top' => __('Above the article text', 'encypher-provenance'),
            'below-title' => __('Below the title', 'encypher-provenance'),
            'bottom-right' => __('Floating at the foot of the article', 'encypher-provenance'),
        ];
        foreach ($positions as $value => $text) {
            echo '<label class="encypher-reader-radio"><input type="radio" name="encypher_reader[badge_position]" value="'
                . esc_attr($value) . '" ' . checked($view['badge_position'], $value, false)
                . ' data-encypher-reader-field="badge_position" /> ' . esc_html($text) . '</label>';
        }
        echo '<p class="description">'
            . esc_html__('Below the title puts the control straight under the headline, above the byline and the main image. Above the article text puts it under the byline and the main image, right before the first paragraph. Every position stays inside the article column, including the floating one.', 'encypher-provenance')
            . '</p>';
        echo '</td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Media marks', 'encypher-provenance') . '</th><td>';
        echo '<label><input type="checkbox" name="encypher_reader[media_badges]" value="1" '
            . checked(! empty($view['media_badges']), true, false)
            . ' data-encypher-reader-field="media_badges" /> '
            . esc_html__('Mark signed images, audio and video', 'encypher-provenance') . '</label>';
        echo '</td></tr>';

        echo '<tr><th scope="row">' . esc_html__('AI disclosure label', 'encypher-provenance') . '</th><td>';
        echo '<label><input type="checkbox" name="encypher_reader[ai_disclosure_label]" value="1" '
            . checked(! empty($view['ai_disclosure_label']), true, false)
            . ' data-encypher-reader-field="ai_disclosure_label" /> '
            . esc_html__('Show a visible label on articles you declared as made with AI', 'encypher-provenance') . '</label>';
        echo '<p class="description">'
            . esc_html__('The label reports the declaration you publish with, so it appears as soon as the article is public, whether or not it has been signed yet. Articles with no AI declaration are unaffected.', 'encypher-provenance')
            . '</p></td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Where the AI label sits', 'encypher-provenance') . '</th><td>';
        $placements = [
            'headline' => __('Below the headline', 'encypher-provenance'),
            'control' => __('Next to the About this article control', 'encypher-provenance'),
        ];
        foreach ($placements as $value => $text) {
            echo '<label class="encypher-reader-radio"><input type="radio" name="encypher_reader[ai_label_placement]" value="'
                . esc_attr($value) . '" ' . checked($view['ai_label_placement'], $value, false)
                . ' data-encypher-reader-field="ai_label_placement" /> ' . esc_html($text) . '</label>';
        }
        echo '<p class="description">'
            . esc_html__('Below the headline puts the label where a reader meets it before the first paragraph.', 'encypher-provenance')
            . '</p></td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Your logo', 'encypher-provenance') . '</th><td>';
        echo '<label class="screen-reader-text" for="encypher-brand-logo-id">'
            . esc_html__('Media library ID of your logo', 'encypher-provenance') . '</label>';
        echo '<input type="number" min="0" step="1" class="small-text" name="encypher_reader[brand_logo_id]" value="'
            . esc_attr((string) ((int) ($settings['brand_logo_id'] ?? 0))) . '" '
            . ($entitled ? '' : 'disabled ') . 'data-encypher-reader-field="brand_logo_id" id="encypher-brand-logo-id" />';
        if ($entitled) {
            echo ' <button type="button" class="button" id="encypher-choose-logo">'
                . esc_html__('Choose logo', 'encypher-provenance') . '</button>';
            echo '<p class="description">' . esc_html__('PNG, JPEG or WebP. Set to 0 to return to the Encypher mark.', 'encypher-provenance') . '</p>';
        } else {
            echo '<p class="description">' . esc_html($locked_note) . '</p>';
            if ('' !== $access['action_label'] && '' !== $access['action_url']) {
                echo '<p><a class="button encypher-reader-branding-offer" href="' . esc_url($access['action_url']) . '">'
                    . esc_html($access['action_label']) . '</a></p>';
            }
        }
        echo '</td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Powered by Encypher', 'encypher-provenance') . '</th><td>';
        echo '<label><input type="checkbox" name="encypher_reader[powered_by_encypher]" value="1" '
            . checked(! empty($view['show_powered_by']), true, false)
            . ($entitled ? '' : ' disabled') . ' data-encypher-reader-field="powered_by_encypher" /> '
            . esc_html__('Show the Powered by Encypher line in the dialog', 'encypher-provenance') . '</label>';
        if (! $entitled) {
            echo '<p class="description">' . esc_html($locked_note) . '</p>';
        }
        echo '</td></tr>';

        echo '</tbody></table>';
        submit_button(__('Save reader settings', 'encypher-provenance'));
        echo '<p class="encypher-reader-status" role="status" aria-live="polite"></p>';
        echo '</form>';
    }

    /**
     * One card, with an empty frame.
     *
     * The document is deliberately not built here. It is built by the preview
     * endpoint when the card's section is open and the card comes into view,
     * from the same builder, so the page a publisher waits for carries markup
     * rather than forty reader surfaces.
     *
     * @param array<string,mixed> $card
     * @param array<string,mixed> $settings
     */
    private function render_card(array $card, array $settings, bool $entitled): void
    {
        if (! empty($card['requires']) && 'white_label' === $card['requires'] && ! $entitled) {
            return;
        }

        echo '<article class="encypher-reader-card" data-encypher-card="'
            . esc_attr((string) ($card['id'] ?? '')) . '">';
        echo self::card_body_markup($card); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped in card_body_markup().
        echo '</article>';
    }

    /**
     * Everything inside one card: heading, caption, the sentence naming what
     * it holds fixed, the cause list, the frame and the controls.
     *
     * The pinned sentence is always rendered, hidden when there is nothing to
     * say. A cause brings its own fixed settings, so the browser replaces that
     * sentence when the publisher picks one; a card that shipped without the
     * element had it appended below the preview instead of above it.
     *
     * @param array<string,mixed> $card
     */
    public static function card_body_markup(array $card): string
    {
        $id = (string) ($card['id'] ?? '');
        $title = self::card_title($card);
        $pinned = self::pinned_note($card);

        return '<h3>' . esc_html($title) . '</h3>'
            . '<p class="encypher-reader-card__caption">' . esc_html(self::caption($card)) . '</p>'
            . '<p class="encypher-reader-card__pinned"' . ('' === $pinned ? ' hidden' : '') . '>'
            . esc_html($pinned) . '</p>'
            . self::cause_select_markup($card)
            . self::frame_markup($id, $title)
            . self::card_actions_markup();
    }

    /**
     * The plain sentence naming what a card holds fixed, or '' when the card
     * follows the form.
     *
     * @param array<string,mixed> $card
     */
    public static function pinned_note(array $card): string
    {
        $pinned = is_array($card['pinned'] ?? null) ? $card['pinned'] : [];
        $names = [];
        foreach ($pinned as $key => $value) {
            $name = self::pinned_value_name((string) $key, $value);
            if ('' !== $name) {
                $names[] = $name;
            }
        }
        if ([] === $names) {
            return '';
        }

        return sprintf(
            /* translators: %s: comma separated list of settings this card holds fixed. */
            __('This card always shows %s, whatever you choose above.', 'encypher-provenance'),
            implode(', ', $names)
        );
    }

    /**
     * @param mixed $value
     */
    private static function pinned_value_name(string $key, $value): string
    {
        if ('badge_position' === $key) {
            $positions = [
                'bottom' => __('the control below the article', 'encypher-provenance'),
                'top' => __('the control above the article text', 'encypher-provenance'),
                'below-title' => __('the control below the title', 'encypher-provenance'),
                'bottom-right' => __('the control floating at the foot of the article', 'encypher-provenance'),
            ];

            return $positions[(string) $value] ?? '';
        }
        $switches = [
            'media_badges' => [
                __('media marks off', 'encypher-provenance'),
                __('media marks on', 'encypher-provenance'),
            ],
            'ai_disclosure_label' => [
                __('the AI label off', 'encypher-provenance'),
                __('the AI label on', 'encypher-provenance'),
            ],
            'show_badge' => [
                __('the control hidden', 'encypher-provenance'),
                __('the control shown', 'encypher-provenance'),
            ],
            'powered_by_encypher' => [
                __('the Powered by Encypher line off', 'encypher-provenance'),
                __('the Powered by Encypher line on', 'encypher-provenance'),
            ],
        ];
        if (! isset($switches[$key])) {
            return '';
        }

        return $value ? $switches[$key][1] : $switches[$key][0];
    }

    /**
     * One empty preview frame per card.
     *
     * A card used to ship the same document twice, once per screen width. On a
     * gallery of forty-odd cards that doubled a page a newsroom already waits
     * for. The phone view is now the same frame narrowed to 390 pixels, which
     * is what a phone actually does to the layout.
     *
     * The frame ships empty. A closed section is display:none, so a frame
     * inside one never comes into view and never costs anything; opening the
     * section is what asks the builder for its document.
     */
    public static function frame_markup(string $id, string $title): string
    {
        /* translators: %s: reader state name. */
        $label = sprintf(__('%s as a reader sees it', 'encypher-provenance'), $title);

        return '<div class="encypher-reader-card__frames">'
            . '<div class="encypher-reader-frame">'
            . '<iframe title="' . esc_attr($label) . '" loading="lazy" inert'
            . ' sandbox="' . esc_attr(self::FRAME_SANDBOX) . '"'
            . ' data-encypher-frame="' . esc_attr($id) . '"'
            . ' data-encypher-deferred="1"></iframe>'
            . '</div></div>';
    }

    /** The frame sandbox, one answer for the cards and the pop-out alike. */
    private const FRAME_SANDBOX = 'allow-scripts allow-popups allow-popups-to-escape-sandbox';

    /**
     * The controls under one card.
     *
     * Pop out is here rather than on a few cards because every card has the
     * same problem: a card renders the reader surface at about a third of its
     * size, which is enough to see where a control sits and not enough to read
     * what its dialog says.
     */
    public static function card_actions_markup(): string
    {
        return '<p class="encypher-reader-card__actions">'
            . '<button type="button" class="button encypher-reader-card__interact">'
            . esc_html__('Interact with this preview', 'encypher-provenance') . '</button> '
            . '<button type="button" class="button encypher-reader-card__width" aria-pressed="false">'
            . esc_html__('Phone width', 'encypher-provenance') . '</button> '
            . '<button type="button" class="button encypher-reader-card__popout">'
            . esc_html__('Pop out', 'encypher-provenance') . '</button>'
            . '</p>';
    }

    /**
     * The one pop-out dialog this screen ships.
     *
     * One dialog, not one per card: it is handed whichever document the card
     * already holds, so a publisher opening ten cards costs ten srcdoc
     * assignments and no extra builds. The frame carries the same sandbox a
     * card frame does, and unlike a card frame it is not inert, because using
     * the preview is the whole point of opening it.
     *
     * A native dialog opened with showModal(), not a div claiming to be one.
     * The browser then owns the things a hand-rolled overlay has to imitate
     * and usually gets wrong: the rest of the page goes inert, focus cannot
     * leave, the dialog is in the top layer above every admin stacking
     * context, and Escape closes it.
     */
    public static function popout_markup(): string
    {
        return '<dialog class="encypher-reader-popout" data-encypher-popout'
            . ' aria-labelledby="encypher-reader-popout-title">'
            . '<div class="encypher-reader-popout__dialog">'
            . '<div class="encypher-reader-popout__bar">'
            . '<h2 class="encypher-reader-popout__title" id="encypher-reader-popout-title"></h2>'
            . '<span class="encypher-reader-popout__actions">'
            // Filled from the card's own cause list when the card has one, so
            // a publisher reading a screen at full size can still walk the
            // causes behind it without closing the dialog.
            . '<label class="screen-reader-text" for="encypher-reader-popout-cause">'
            . esc_html__('Cause', 'encypher-provenance') . '</label>'
            . '<select id="encypher-reader-popout-cause" class="encypher-reader-popout__cause" hidden></select> '
            . '<button type="button" class="button encypher-reader-popout__width" aria-pressed="false">'
            . esc_html__('Phone width', 'encypher-provenance') . '</button> '
            . '<button type="button" class="button button-primary encypher-reader-popout__close">'
            . esc_html__('Close', 'encypher-provenance') . '</button>'
            . '</span></div>'
            . '<div class="encypher-reader-popout__frame">'
            . '<iframe title="' . esc_attr__('Reader preview', 'encypher-provenance') . '"'
            . ' sandbox="' . esc_attr(self::FRAME_SANDBOX) . '"'
            . ' data-encypher-popout-frame></iframe>'
            . '</div></div></dialog>';
    }

    /**
     * The heading a publisher reads above a report or receipt card.
     *
     * The fixture id is a machine key. It never reaches a screen.
     */
    public static function document_card_title(string $id): string
    {
        $titles = [
            'report.trusted' => __('Public report: signed article', 'encypher-provenance'),
            'report.changed' => __('Public report: article changed after signing', 'encypher-provenance'),
            'report.section' => __('Public report: one signed section', 'encypher-provenance'),
            'receipt.current' => __('Publication receipt: the version now public', 'encypher-provenance'),
            'receipt.superseded' => __('Publication receipt: an earlier version', 'encypher-provenance'),
        ];
        if (isset($titles[$id])) {
            return $titles[$id];
        }

        return 0 === strpos($id, 'receipt.')
            ? __('Publication receipt', 'encypher-provenance')
            : __('Public report', 'encypher-provenance');
    }

    /**
     * The report and receipt cards, with empty frames.
     *
     * Availability is answered from the same guards the builders use, so a
     * build without the report template or the receipt builder still says so
     * without rendering a document to find out.
     */
    private function render_document_cards(string $key, string $builder): void
    {
        $available = 'report_document' === $builder
            ? self::report_document_available()
            : self::receipt_document_available();

        foreach ((array) (self::fixture_file()[$key] ?? []) as $fixture) {
            if (! is_array($fixture)) {
                continue;
            }
            $id = (string) ($fixture['id'] ?? '');
            $title = self::document_card_title($id);
            echo '<article class="encypher-reader-card" data-encypher-card="' . esc_attr($id) . '">';
            echo '<h3>' . esc_html($title) . '</h3>';
            if (! $available) {
                echo '<p class="encypher-reader-card__caption">'
                    . esc_html__('This document is not available in this build.', 'encypher-provenance')
                    . '</p></article>';
                continue;
            }
            echo '<p class="encypher-reader-card__caption">' . esc_html(self::caption(['id' => $id])) . '</p>';
            echo self::frame_markup($id, $title); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped in frame_markup().
            echo self::card_actions_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup with escaped labels.
            echo '</article>';
        }
    }

    /** Whether this build can render the public report page. */
    public static function report_document_available(): bool
    {
        return class_exists('\WP_REST_Response');
    }

    /** Whether this build exposes the publication receipt builder. */
    public static function receipt_document_available(): bool
    {
        return class_exists(PublicationAssurance::class)
            && method_exists(PublicationAssurance::class, 'receipt_document');
    }

    /**
     * The branding card a site without the grant sees.
     *
     * D11: reader branding is a paid add-on, not a Publisher Program benefit.
     * The card says so, and offers whatever route the server reported for it,
     * rather than sending a publisher to a free application that would not
     * unlock it. The Program benefits are listed separately, as what joining
     * does include.
     */
    private function render_locked_branding_card(): void
    {
        echo '<article class="encypher-reader-card encypher-reader-card--locked">';
        echo '<h3>' . esc_html__('Your own branding', 'encypher-provenance') . '</h3>';
        echo '<p class="encypher-reader-card__caption">'
            . esc_html__('Your own logo in the reader control and dialog, a hidden control, and no Powered by Encypher line are part of the paid white-label add-on. Until it is on, readers see the standard Encypher control.', 'encypher-provenance')
            . '</p>';

        $benefits = self::program_benefit_labels();
        if (! empty($benefits)) {
            echo '<p class="encypher-reader-benefits__intro">'
                . esc_html__('The free Publisher Program is separate. It includes:', 'encypher-provenance') . '</p>';
            echo '<ul class="encypher-reader-benefits">';
            foreach ($benefits as $benefit) {
                echo '<li>' . esc_html($benefit) . '</li>';
            }
            echo '</ul>';
        }

        $access = self::branding_access();
        if ('' !== $access['reason']) {
            echo '<p class="encypher-reader-card__caption">' . esc_html($access['reason']) . '</p>';
        }
        if ('' !== $access['action_label'] && '' !== $access['action_url']) {
            echo '<p><a class="button button-primary" href="' . esc_url($access['action_url']) . '">'
                . esc_html($access['action_label']) . '</a></p>';
        }
        echo '</article>';
    }

    /**
     * Publisher-facing names for the Publisher Program benefits, from the
     * server projection only. A benefit this build has no name for is left
     * out rather than shown as a machine id.
     *
     * @return array<int,string>
     */
    private static function program_benefit_labels(): array
    {
        if (! class_exists(AccountProjection::class)) {
            return [];
        }
        $program = AccountProjection::publisher_program();
        $benefits = is_array($program) && isset($program['benefits']) && is_array($program['benefits'])
            ? $program['benefits']
            : [];

        $labels = [];
        foreach ($benefits as $benefit) {
            $label = AccountProjection::benefit_label((string) $benefit);
            if ('' !== $label) {
                $labels[] = $label;
            }
        }
        if (AccountProjection::program_includes_organizational_identity($program)) {
            $labels[] = AccountProjection::organizational_identity_label();
        }

        return array_values(array_unique($labels));
    }

    /**
     * What the locked branding rows say.
     *
     * D11: reader branding is sold, so the note names the route the server
     * reported for it - the paid add-on and its Subscribe link - and never
     * the free Publisher Program.
     *
     * @param array{state:string,reason:string,action_label:string,action_url:string}|null $access
     */
    public static function branding_locked_note(?array $access = null): string
    {
        $access = null === $access ? self::branding_access() : $access;
        $reason = trim((string) ($access['reason'] ?? ''));

        return '' === $reason
            ? __('Reader branding is a paid add-on.', 'encypher-provenance')
            : $reason;
    }

    /**
     * How this site can reach reader branding today.
     *
     * @return array{state:string,reason:string,action_label:string,action_url:string}
     */
    public static function branding_access(): array
    {
        $empty = ['state' => 'unavailable', 'reason' => '', 'action_label' => '', 'action_url' => ''];
        if (! class_exists(AccountProjection::class)) {
            return $empty;
        }
        $settings = Frontend::settings();
        $access = AccountProjection::control_access(
            Capabilities::WHITE_LABEL,
            Capabilities::allows(Capabilities::WHITE_LABEL),
            AccountProjection::publisher_program(),
            [] !== Capabilities::snapshot(),
            '' !== trim((string) ($settings['api_key'] ?? '')),
            AccountProjection::offers()
        );

        return is_array($access) ? array_merge($empty, $access) : $empty;
    }
}

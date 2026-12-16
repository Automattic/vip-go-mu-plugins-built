<?php
/**
 * Putting a signature on the page a reader actually gets.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

if (! class_exists(Logger::class, false)) {
    require_once __DIR__ . '/class-encypher-logger.php';
}
if (! class_exists(CoverageProjection::class, false)) {
    require_once __DIR__ . '/class-encypher-coverage-projection.php';
}
if (! class_exists(HtmlParser::class, false)) {
    require_once __DIR__ . '/class-encypher-provenance-html-parser.php';
}
if (! class_exists(StableRender::class, false)) {
    require_once __DIR__ . '/class-encypher-stable-render.php';
}
if (! class_exists(SigningQueue::class, false)) {
    require_once __DIR__ . '/class-encypher-signing-queue.php';
}
if (! class_exists(ProvenanceCarrier::class, false)) {
    require_once __DIR__ . '/class-encypher-provenance-carrier.php';
}
if (! class_exists(LeafSegmenter::class, false)) {
    require_once __DIR__ . '/class-encypher-leaf-segmenter.php';
}
if (! class_exists(ConnectionSecurity::class, false)) {
    require_once __DIR__ . '/class-encypher-connection-security.php';
}

/**
 * One answer to "where does this post's signature go on this page".
 *
 * The page a reader gets is the publisher's: every theme and plugin filter has
 * run, the paywall has truncated it, the ad is in the middle of it. Encypher
 * never replaces it. The signer's own text, kept verbatim in
 * `_encypher_signed_source_text`, is placed onto that page as an ordered
 * subsequence of its text, and the text nobody signed is left alone.
 *
 * When the signed text is not all there - a paywall cut the article, a
 * shortcode plugin changed its output - nothing is marked at all. A partly
 * marked page reads as `changed`, because the hard binding covers the whole
 * article, so the reader gets the publisher's page exactly as it rendered,
 * carrying no provenance claim.
 *
 * A paginated article (`<!--nextpage-->`) is the one exception. Each page
 * shows part of the signed text, so each page carries its own slice of the
 * signer's text: the sentences that page shows, with their markers and
 * without the document wrapper. Where each page's slice starts and ends is
 * worked out once, when the article is signed (page_record()), so serving a
 * page is a lookup and never a text search. Its token names the page, and
 * the check route answers for that passage only.
 */
final class SignedDelivery
{
    /**
     * When this post's last automatic re-sign was queued, as a unix time.
     * Written by the drift run, and only when a re-sign was actually queued:
     * it is the per-post daily limit.
     */
    public const DRIFT_RESIGNED_META = '_encypher_render_drift_resigned_at';

    /**
     * The signing generation (`_encypher_provenance_instance_id`) whose
     * render drifted, while it waits to be signed again. Its presence for the
     * current generation is what says a 'modified' status was set by the
     * drift check and not by an edit.
     */
    public const DRIFT_PENDING_META = '_encypher_render_drift_pending';

    /**
     * The render hash the last drift re-sign was asked for, kept when the
     * queue admitted it or Encypher refused that content for good. Either
     * way, asking again for the same render cannot change the answer.
     */
    public const DRIFT_HASH_META = '_encypher_render_drift_hash';

    /**
     * When the local signing queue last failed to admit this post's drift
     * re-sign, as a unix time: a failed queue write, or signing paused
     * between the drift run's check and the admission. That says nothing
     * about the content, so the same render is asked again once
     * RESIGN_INTERVAL has passed. Cleared by the next admitted re-sign.
     */
    public const DRIFT_REFUSED_META = '_encypher_render_drift_refused_at';

    /**
     * The status the drift check moved to 'modified'. It is written before
     * the drift flag and dropped with it, and a drift that resolves puts
     * exactly this status back.
     */
    public const DRIFT_FROM_META = '_encypher_render_drift_from';

    /** The one recurring cron event that works through the drift queue. */
    public const DRIFT_QUEUE_HOOK = 'encypher_render_drift_queue';

    /** The drift queue's recurrence: every DRIFT_CHECK_INTERVAL seconds. */
    public const DRIFT_QUEUE_SCHEDULE = 'encypher_drift_five_minutes';

    /**
     * The posts page views have asked to be checked, as a list of post ids
     * in the persistent object cache (group CACHE_GROUP). Only a site with a
     * persistent object cache has one; losing it to an eviction loses
     * nothing the bounded discovery pass does not find on its own.
     */
    public const DRIFT_LIST_KEY = 'encypher_drift_list';

    /**
     * Prefix of the object-cache key that remembers, for DRIFT_CHECK_INTERVAL
     * seconds, that one post is already on the drift list. wp_cache_add()
     * decides it, so of many simultaneous views one appends.
     */
    public const DRIFT_SEEN_PREFIX = 'encypher_drift_seen_';

    /** Posts the drift list holds at most. A view that finds it full appends nothing. */
    public const DRIFT_LIST_CAP = 200;

    /**
     * Posts one drift run takes off the list, and posts it then discovers by
     * id, at most each. With one run every DRIFT_CHECK_INTERVAL, the site
     * checks at most 480 articles an hour.
     */
    public const DRIFT_QUEUE_BATCH = 20;

    /**
     * Where the drift run's discovery pass resumes: the highest post id it
     * checked, or 0 to start again from the lowest. One non-autoloaded row,
     * written by the drift run only.
     */
    public const DRIFT_CURSOR_OPTION = 'encypher_drift_cursor';

    /** The object-cache group the drift list and the mapping cache live in. */
    private const CACHE_GROUP = 'encypher';

    /**
     * A mapped page bigger than this is not kept in the object cache: memcached
     * refuses values over 1 MB, and the attempt costs a round trip for nothing.
     */
    private const CACHE_VALUE_LIMIT = 921600;

    /**
     * Distinct inputs whose mapping one post's signing generation keeps in
     * the object cache. The rest are mapped per request.
     */
    private const CACHE_VARIANTS = 4;

    /** Retired per-view rows the one-time sweep removes. */
    private const RETIRED_VIEW_OPTIONS = ['encypher_drift_queue', 'encypher_drift_queue_full_on'];

    /** Retired per-post claim rows (`encypher_claim_<post>_<suffix>`) share this prefix. */
    private const RETIRED_CLAIM_PREFIX = 'encypher_claim_';

    /** Set once the retired view rows are all gone. */
    public const VIEW_ROWS_RETIRED_OPTION = 'encypher_view_rows_retired';

    /** Retired rows one sweep deletes at most. */
    private const RETIRE_BATCH = 1000;


    /**
     * Statuses of a committed signature that stands: what signing commits,
     * what the live publication check records over it, and what earlier
     * builds committed. RslExport::has_checkable_signed_text() reads the
     * same set as current.
     */
    private const CURRENT_STATUSES = ['c2pa_protected', 'c2pa_verified', 'signed', 'verified'];

    /** At most one automatic re-sign per post per day. */
    public const RESIGN_INTERVAL = 86400;

    /** Automatic re-signs the whole site may queue in one UTC day, unless filtered. */
    public const DAILY_RESIGN_CAP = 50;

    /** How long one post's mapping for one rendered page is remembered. */
    private const CACHE_TTL = 43200;

    /** How often one post's rendered text is compared with its signed text. */
    private const DRIFT_CHECK_INTERVAL = 300;

    /**
     * The site's re-sign counter: (UTC day as Ymd) * 100000 + slots used that
     * day, so one row and one atomic statement both count and roll over, and
     * the row alone says whether that day reached the cap.
     */
    private const SITE_RESIGNS_OPTION = 'encypher_claim_site_drift_resigns';

    /** @var array<string,string> Per-request memo, keyed by the inputs. */
    private static array $memo = [];

    /**
     * Post meta: where each page of a paginated article sits in the signer's
     * text, as JSON `{"v":2,"layout":"<md5>","generation":"<instance id>",
     * "signed":"<sha256 of _encypher_signed_source_text>","pages":[[start,end]|null,...]}`.
     * Byte offsets into signer_text(). A page whose slice cannot be checked
     * on its own is null. Absent or '' for an article with one page, or one
     * whose carrier cannot prove a single sentence. A record made for
     * another signature or another signer text is never read.
     */
    public const PAGES_META = '_encypher_signed_pages';

    /** The single cron event that works out a missing or stale page record. */
    public const PAGE_RECORD_HOOK = 'encypher_page_record_refresh';

    /** A page's text must end on one of these, after any closing quote or bracket. */
    private const SENTENCE_END_PATTERN = '/[.!?\x{2026}\x{3002}\x{FF01}\x{FF1F}]["\'\x{201D}\x{2019}\x{00BB}\x{300D}\x{300F})\]]*\z/u';

    /** A page token: `page-<n>-<32 hex>`. */
    private const PAGE_TOKEN_PATTERN = '/\Apage-([1-9][0-9]{0,4})-([0-9a-f]{32})\z/';

    private static ?HtmlParser $parser = null;

    /**
     * The signer's own text for this post: the exact string the C2PA hard
     * binding covers, with its markers.
     *
     * @return string '' when this post has no signed text to place.
     */
    public static function signer_text(int $post_id): string
    {
        $source = get_post_meta($post_id, '_encypher_signed_source_text', true);
        if (is_string($source) && '' !== $source) {
            return self::parser()->signed_source_projection($source);
        }

        // Signed before the signer's own text was kept beside the article.
        // The stored snapshot is the only record of it.
        $stored = get_post_meta($post_id, '_encypher_signed_text', true);
        if (is_string($stored) && '' !== $stored) {
            return self::parser()->extract_text_for_verify($stored);
        }

        // Signed before the snapshot was kept either: the signer's output is
        // still in the stored article itself, or there is none.
        $content = function_exists('get_post_field') ? (string) get_post_field('post_content', $post_id, 'raw') : '';

        return self::parser()->carries_signer_output($content)
            ? self::parser()->extract_text_for_verify($content)
            : '';
    }

    /**
     * The page with the signature on it.
     *
     * A view of the whole article, a view of every page ("show all pages")
     * included, carries the whole signer text. One page of a paginated
     * article cannot hold the whole text, so it is never tried: only that
     * page's own slice is placed, when the article was signed on the stable
     * render with a sentence-level carrier and its page record is current.
     *
     * @param int        $post_id The post being served.
     * @param string     $content The page as every other the_content filter left it.
     * @param array|null $scope   Out: what the marks on the result cover:
     *                            ['scope' => 'article'], or a page scope
     *                            (see page_scope()); null when unmarked.
     * @return string The marked page, or '' when the signed text is not all
     *                there and the caller must serve its own input unchanged.
     */
    public static function mark(int $post_id, string $content, ?array &$scope = null): string
    {
        $scope = null;
        $view = self::paginated_view($post_id);
        if (null === $view) {
            $served = self::mark_article($post_id, $content);
            if ('' !== $served) {
                $scope = ['scope' => 'article'];
            }
            return $served;
        }

        $page = '' === trim($content) ? null : self::current_page_scope($post_id, $view);
        $slice = null === $page ? '' : self::scoped_signer_text($post_id, $page);
        if ('' === $slice) {
            return '';
        }
        $generation = (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true);
        $served = self::place(
            $post_id,
            $content,
            $slice,
            $generation,
            $generation . '|' . self::scope_binding($page),
            true
        );
        if ('' !== $served) {
            $scope = $page;
        }

        return $served;
    }

    /**
     * The whole signer text placed on content that holds the whole article.
     *
     * A one-page view of the article (mark()) and a caller that renders
     * every page of a paginated article into one string, as the REST API's
     * `content.rendered` does: there is no page to slice for, so the article
     * scope is the only one, and the global postdata of whatever request is
     * running plays no part.
     *
     * @return string The marked content, or '' when the signed text is not
     *                all there.
     */
    public static function mark_article(int $post_id, string $content): string
    {
        $signed = self::signer_text($post_id);
        if ('' === $signed || '' === trim($content)) {
            return '';
        }
        $generation = (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true);

        return self::place($post_id, $content, $signed, $generation, $generation, true);
    }

    /**
     * One placement, remembered per request and, within a bound, in the
     * object cache.
     *
     * The key is the post, the binding (generation and scope) and the exact
     * HTML that came in, so a result is only ever reused for byte-identical
     * input: two readers whose pages differ only in a signed download link
     * or a form nonce each get their own markup back, never the other's.
     *
     * Because the input differs per reader on such a page, the object cache
     * would otherwise collect one entry per reader. One counter per post and
     * generation admits the first CACHE_VARIANTS distinct complete
     * placements; every later one is mapped per request and not stored. The
     * counter is wp_cache_add() then wp_cache_incr(), so simultaneous
     * requests cannot both take the last slot, and there is no index to
     * keep. An incomplete placement (a paywalled or truncated view) is
     * remembered for its own request only, so readers who see part of the
     * article never use up the slots a complete page needs.
     *
     * @param string $generation The signing generation the admission counter is per.
     * @param string $binding    What, besides the page, the result depends on.
     * @param bool   $log        Whether an incomplete placement is worth a log line.
     */
    private static function place(int $post_id, string $content, string $signed, string $generation, string $binding, bool $log): string
    {
        $cache_key = 'encypher_marked_' . $post_id . '_' . md5($binding . '|' . $content);
        if (isset(self::$memo[$cache_key])) {
            return self::$memo[$cache_key];
        }
        if (function_exists('wp_cache_get')) {
            $cached = wp_cache_get($cache_key, self::CACHE_GROUP);
            if (is_string($cached)) {
                self::$memo[$cache_key] = $cached;
                return $cached;
            }
        }

        $stats = null;
        $marked = self::parser()->place_signed_text($content, $signed, $stats);
        $complete = is_array($stats) && ! empty($stats['complete']);
        $served = $complete ? $marked : '';
        if (! $complete && $log) {
            Logger::log(sprintf(
                'Encypher: post %d served unmarked; placed %d of %d signed characters across %d of %d page fragments',
                $post_id,
                (int) ($stats['placed'] ?? 0),
                strlen($signed),
                (int) ($stats['matched'] ?? 0),
                (int) ($stats['total'] ?? 0)
            ));
        }

        self::$memo[$cache_key] = $served;
        if ($complete && strlen($served) <= self::CACHE_VALUE_LIMIT && self::admit_cache_variant($post_id, $generation)) {
            // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- CACHE_TTL is 43200 seconds.
            wp_cache_set($cache_key, $served, self::CACHE_GROUP, self::CACHE_TTL);
        }

        return $served;
    }

    /** Whether one more distinct input of this post's generation may be cached. */
    private static function admit_cache_variant(int $post_id, string $generation): bool
    {
        if (! function_exists('wp_cache_add') || ! function_exists('wp_cache_incr') || ! function_exists('wp_cache_set')) {
            return false;
        }
        $counter = 'encypher_marked_n_' . $post_id . '_' . md5($generation);
        // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- CACHE_TTL is 43200 seconds.
        wp_cache_add($counter, 0, self::CACHE_GROUP, self::CACHE_TTL);
        $taken = wp_cache_incr($counter, 1, self::CACHE_GROUP);

        return is_int($taken) && $taken > 0 && $taken <= self::CACHE_VARIANTS;
    }

    /**
     * Where each page of a paginated article sits in the signer's text.
     *
     * Worked out by whatever signs the article or moves its page breaks, or
     * in the background when the drift run or the live delivery check finds
     * no record for the current signature, never while a reader waits. Each page is built with
     * the same stable render the whole article was signed on, and the page
     * texts must compose the signer's text exactly, in order, with only
     * whitespace between them and only the signer's own invisible characters
     * added. The offsets come from walking that composition, so a sentence
     * that repeats on two pages is told apart by position.
     *
     * A page's slice is everything from its first visible character up to the
     * next page's separator: the markers that follow its last character are
     * its own, and the terminal C2PA wrapper never is. A page whose slice
     * carries no marker of its own is null, and so is each page beside a
     * break that does not fall between two of the signer's sentences: half a
     * sentence cannot be checked against a signature made over the whole of
     * it. When the pages do not compose the signer's text at all, every page
     * is null.
     *
     * The record names the signature it was made for, its generation and a
     * digest of the signer's text, and is read only while both still hold.
     *
     * @param object $post       The post as signed: the pages are its content's.
     * @param string $signed     The signer's text as stored
     *                           (`_encypher_signed_source_text`).
     * @param string $carrier    The carrier the signer used.
     * @param string $generation The signature's `_encypher_provenance_instance_id`.
     * @return string The JSON record, or '' for an article with one page or
     *                a carrier that cannot prove a single sentence.
     */
    public static function page_record(object $post, string $signed, string $carrier, string $generation): string
    {
        if (! ProvenanceCarrier::resolves_per_sentence($carrier) || '' === $signed) {
            return '';
        }
        $pages = self::pages_of($post);
        if (count($pages) < 2) {
            return '';
        }
        $bounds = self::page_bounds($post, $pages, self::parser()->signed_source_projection($signed), $carrier);
        $unmarked = [];
        foreach ($bounds as $index => $page) {
            if (null === $page) {
                $unmarked[] = $index + 1;
            }
        }
        if ([] !== $unmarked) {
            Logger::log(sprintf(
                'Encypher: post %d page(s) %s carry no marks of their own: a page break falls inside a signed sentence, or the page has no sentence of its own',
                (int) ($post->ID ?? 0),
                implode(', ', $unmarked)
            ));
        }
        $record = [
            'v' => 2,
            'layout' => self::layout_id($pages),
            'generation' => $generation,
            'signed' => hash('sha256', $signed),
            'pages' => $bounds,
        ];

        // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- standalone test fallback.
        return (string) (function_exists('wp_json_encode') ? wp_json_encode($record) : json_encode($record));
    }

    /**
     * Ask for the page record again after a save that moved a page break.
     *
     * Moving a break changes no signed word, so nothing signs the article
     * again, and the record must follow the breaks by itself. Working it out
     * renders every page, so it is not done in the editor's request: a save
     * whose page layout differs from the current record's schedules the
     * page-record job, run_page_record_refresh(); core keeps one pending
     * event per post.
     *
     * @param int   $post_id The saved post.
     * @param mixed $post    The saved post object, when the hook passes it.
     */
    public static function refresh_pages_after_save($post_id, $post = null): void
    {
        $post_id = (int) $post_id;
        if (
            $post_id < 1
            || (function_exists('wp_is_post_revision') && wp_is_post_revision($post_id))
            || (function_exists('wp_is_post_autosave') && wp_is_post_autosave($post_id))
            || ! self::page_record_owed($post_id)
        ) {
            return;
        }
        $post = is_object($post) ? $post : get_post($post_id);
        if (! is_object($post)) {
            return;
        }
        $pages = self::pages_of($post);
        $stored = self::stored_record($post_id);
        $layout = count($pages) > 1 ? self::layout_id($pages) : '';
        if ($layout === (null === $stored ? '' : $stored['layout'])) {
            return;
        }
        self::schedule_page_record_job($post_id);
    }

    /**
     * Work out a page record that is missing or stale: a page break moved,
     * an article signed before page records existed, or a refresh that lost
     * a race with a new signature. Run by the page-record job a save or the
     * live delivery check schedules, and by the drift run for every article
     * it reaches.
     *
     * @param int|string $post_id The post, as the cron event carries it.
     */
    public static function run_page_record_refresh($post_id): void
    {
        $post_id = (int) $post_id;
        if ($post_id < 1 || ! self::page_record_owed($post_id)) {
            return;
        }
        $post = get_post($post_id);
        if (! is_object($post)) {
            return;
        }
        $pages = self::pages_of($post);
        $stored = self::stored_record($post_id);
        if (count($pages) > 1 && null !== $stored && hash_equals($stored['layout'], self::layout_id($pages))) {
            return;
        }
        self::write_page_record($post_id, $post);
    }

    /** Whether this post's pages may have a record at all, right now. */
    private static function page_record_owed(int $post_id): bool
    {
        self::forget_post_meta($post_id);

        return ! empty(get_post_meta($post_id, '_encypher_marked', true))
            && StableRender::is_current_basis($post_id)
            // A signature in flight writes its own record when it commits.
            && '' === (string) get_post_meta($post_id, '_encypher_provenance_generation_pending', true)
            && '' !== (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true);
    }

    /**
     * Work out and store the record for the signature the post holds now.
     *
     * The write is a compare-and-set: it lands only while the generation it
     * was worked out for is still the committed one, no signature is
     * mid-commit, and the stored record is still the one read before the
     * render. A signature that commits meanwhile keeps its own record.
     */
    private static function write_page_record(int $post_id, object $post): void
    {
        $generation = (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true);
        $before = (string) get_post_meta($post_id, self::PAGES_META, true);
        $record = self::page_record(
            $post,
            (string) get_post_meta($post_id, '_encypher_signed_source_text', true),
            ProvenanceCarrier::for_post($post_id),
            $generation
        );
        if ($record === $before) {
            return;
        }
        self::compare_and_set_page_record($post_id, $generation, $before, $record);
    }

    /**
     * Replace the stored page record, only while the generation is the
     * committed one, nothing is mid-commit, and the record is still $before.
     * An empty $record deletes it.
     *
     * stored_record() already refuses a record made for another generation
     * or signer text, so a lost race would only cost unmarked pages until the
     * drift run reaches the article again. The write is guarded anyway: a
     * refresh that loses to a re-sign must not leave every page of a freshly
     * signed article unmarked meanwhile, and must never delete the record
     * the new signature wrote.
     */
    private static function compare_and_set_page_record(int $post_id, string $generation, string $before, string $record): bool
    {
        global $wpdb;
        if (! self::database_usable() || ! isset($wpdb->postmeta)) {
            // No database in this runtime (standalone contract tests). The
            // read-then-write fallback is not atomic, and says so.
            self::forget_post_meta($post_id);
            if (
                $generation !== (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true)
                || '' !== (string) get_post_meta($post_id, '_encypher_provenance_generation_pending', true)
                || $before !== (string) get_post_meta($post_id, self::PAGES_META, true)
            ) {
                return false;
            }
            if ('' === $record) {
                delete_post_meta($post_id, self::PAGES_META);
            } else {
                update_post_meta($post_id, self::PAGES_META, $record);
            }
            return true;
        }

        if ('' === $record) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a compare-and-delete fenced on the generation; a cached read cannot decide it.
            $changed = $wpdb->query($wpdb->prepare(
                "DELETE target FROM {$wpdb->postmeta} target
                 INNER JOIN {$wpdb->postmeta} generation
                    ON generation.post_id = target.post_id
                   AND generation.meta_key = '_encypher_provenance_instance_id' AND generation.meta_value = %s
                 LEFT JOIN {$wpdb->postmeta} pending
                    ON pending.post_id = target.post_id
                   AND pending.meta_key = '_encypher_provenance_generation_pending'
                   AND pending.meta_value <> ''
                 WHERE target.post_id = %d AND target.meta_key = %s AND target.meta_value = %s
                   AND pending.meta_id IS NULL",
                $generation,
                $post_id,
                self::PAGES_META,
                $before
            ));
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a compare-and-set fenced on the generation; a cached read cannot decide it.
            $changed = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->postmeta} target
                 INNER JOIN {$wpdb->postmeta} generation
                    ON generation.post_id = target.post_id
                   AND generation.meta_key = '_encypher_provenance_instance_id' AND generation.meta_value = %s
                 LEFT JOIN {$wpdb->postmeta} pending
                    ON pending.post_id = target.post_id
                   AND pending.meta_key = '_encypher_provenance_generation_pending'
                   AND pending.meta_value <> ''
                 SET target.meta_value = %s
                 WHERE target.post_id = %d AND target.meta_key = %s AND target.meta_value = %s
                   AND pending.meta_id IS NULL",
                $generation,
                $record,
                $post_id,
                self::PAGES_META,
                $before
            ));
            if ('' === $before && (! is_int($changed) || 0 === $changed)) {
                // No record row yet. The same fence decides the insert, and
                // an existing row, however it got there, refuses it.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the insert half of the same compare-and-set.
                $changed = $wpdb->query($wpdb->prepare(
                    "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value)
                     SELECT DISTINCT %d, %s, %s
                     FROM {$wpdb->postmeta} generation
                     LEFT JOIN {$wpdb->postmeta} pending
                        ON pending.post_id = generation.post_id
                       AND pending.meta_key = '_encypher_provenance_generation_pending'
                       AND pending.meta_value <> ''
                     WHERE generation.post_id = %d
                       AND generation.meta_key = '_encypher_provenance_instance_id'
                       AND generation.meta_value = %s
                       AND pending.meta_id IS NULL
                       AND NOT EXISTS (
                           SELECT 1 FROM {$wpdb->postmeta} existing
                           WHERE existing.post_id = %d AND existing.meta_key = %s
                       )",
                    $post_id,
                    self::PAGES_META,
                    $record,
                    $post_id,
                    $generation,
                    $post_id,
                    self::PAGES_META
                ));
            }
        }
        self::forget_post_meta($post_id);

        return is_int($changed) && $changed > 0;
    }

    /**
     * The page of a paginated article this view shows, as a scope, when
     * that page can carry its own slice.
     *
     * A view that finds no record for the signature the article holds now,
     * or one for other page breaks, serves its page unmarked and asks for
     * nothing: a page view writes nothing. The drift run's discovery pass
     * finds the article and builds its record (run_drift_queue()).
     *
     * @param array{pages:array<int,string>,page:int} $view
     * @return array{scope:string,page:int,start:int,end:int,layout:string}|null
     */
    private static function current_page_scope(int $post_id, array $view): ?array
    {
        if (! self::pages_markable($post_id)) {
            return null;
        }
        $record = self::stored_record($post_id);
        if (null === $record || ! hash_equals($record['layout'], self::layout_id($view['pages']))) {
            // No page of this layout has a slice yet.
            return null;
        }

        return self::page_scope($post_id, $view['page']);
    }

    /** Schedule the page-record job for this post, unless one is already waiting. */
    private static function schedule_page_record_job(int $post_id): void
    {
        if (! function_exists('wp_schedule_single_event')) {
            return;
        }
        $args = [$post_id];
        if (function_exists('wp_next_scheduled') && false !== wp_next_scheduled(self::PAGE_RECORD_HOOK, $args)) {
            return;
        }
        wp_schedule_single_event(time(), self::PAGE_RECORD_HOOK, $args);
    }

    /**
     * One recorded page as a scope, or null when it has no slice.
     *
     * @return array{scope:string,page:int,start:int,end:int,layout:string}|null
     */
    private static function page_scope(int $post_id, int $page): ?array
    {
        $record = self::stored_record($post_id);
        $bounds = null === $record ? null : ($record['pages'][$page - 1] ?? null);
        if (! is_array($bounds)) {
            return null;
        }

        return [
            'scope' => 'page',
            'page' => $page,
            'start' => $bounds[0],
            'end' => $bounds[1],
            'layout' => $record['layout'],
        ];
    }

    /**
     * Whether this article's pages may carry slices at all: signed on the
     * stable render, with a carrier that proves single sentences. A
     * document-level carrier has nothing to put on part of an article.
     */
    private static function pages_markable(int $post_id): bool
    {
        return StableRender::is_current_basis($post_id)
            && ProvenanceCarrier::resolves_per_sentence(ProvenanceCarrier::for_post($post_id));
    }

    /**
     * What each page of a paginated article must carry, for a check of its
     * public delivery.
     *
     * A page with a recorded slice must carry that slice with its own token.
     * A page without one carries no marks by design: a break inside a
     * sentence, a page with no sentence of its own, or a signature whose
     * carrier cannot prove part of an article.
     *
     * Called by the live delivery check, a cron job, never by a page view.
     *
     * @return array{pending:bool,pages:array<int,array{scope:string,page:int,start:int,end:int,layout:string}|null>}|null
     *         Null for an article with one page. Otherwise one entry per
     *         page, in order. `pending` is true when the pages could carry
     *         slices but no record exists yet for this signature and these
     *         page breaks; every page is then null, and the page-record job
     *         has been scheduled (one pending event per post).
     */
    public static function delivery_pages(int $post_id): ?array
    {
        $post = get_post($post_id);
        if (! is_object($post)) {
            return null;
        }
        $pages = self::pages_of($post);
        if (count($pages) < 2) {
            return null;
        }
        $plan = array_fill(0, count($pages), null);
        if (! self::pages_markable($post_id)) {
            return ['pending' => false, 'pages' => $plan];
        }
        $record = self::stored_record($post_id);
        if (null === $record || ! hash_equals($record['layout'], self::layout_id($pages))) {
            self::schedule_page_record_job($post_id);
            return ['pending' => true, 'pages' => $plan];
        }
        foreach (array_keys($plan) as $index) {
            $plan[$index] = self::page_scope($post_id, $index + 1);
        }

        return ['pending' => false, 'pages' => $plan];
    }

    /**
     * The signer's text a scope covers: the whole of it, or one page's slice
     * with the terminal C2PA wrapper left out.
     */
    public static function scoped_signer_text(int $post_id, array $scope): string
    {
        $signed = self::signer_text($post_id);
        if ('page' !== ($scope['scope'] ?? '')) {
            return $signed;
        }
        $start = (int) ($scope['start'] ?? -1);
        $end = (int) ($scope['end'] ?? -1);
        if ($start < 0 || $end <= $start || $end > strlen($signed)) {
            return '';
        }

        return self::parser()->strip_c2pa_wrapper(substr($signed, $start, $end - $start));
    }

    /**
     * The token a page carries when a signature was placed on it.
     *
     * The reader control is emitted, and revealed, only on a page the mapping
     * completed for, and the check route answers only for a token it can
     * recompute. This is a presentation gate, not an authorization boundary:
     * the token is the same for every reader of a signing generation, so it
     * survives a full page cache, and it proves that some view carried what
     * the token names, not that this reader saw one. Anyone can verify the
     * signed text by other means; the gate only stops the plugin's own
     * control from presenting a verdict about text the view did not carry.
     *
     * An article token is bound to the post and the signing generation, and,
     * on a paginated article, to its page layout as well. A page token,
     * `page-<n>-<hmac>`, is bound to the page and to the exact slice offsets
     * too, so a moved page break retires it. Both are keyed by the site's own
     * salt, so they stop being valid the moment the article is signed again.
     *
     * @param array|null $scope A page scope, or null for the article.
     * @return string '' when this post has no committed generation or this
     *                site has no key for it yet (delivery_key()).
     */
    public static function delivery_token(int $post_id, ?array $scope = null): string
    {
        if ($post_id < 1) {
            return '';
        }
        $generation = (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true);
        if ('' === $generation) {
            // Signed without an instance id by an older build. The committed
            // signed text is the only generation such a post has, and it
            // changes with every new signature, which is what the token needs.
            $stored = (string) get_post_meta($post_id, '_encypher_signed_text', true);
            $generation = '' === $stored ? '' : substr(hash('sha256', $stored), 0, 32);
        }
        if ('' === $generation) {
            return '';
        }
        $key = self::delivery_key();
        if ('' === $key) {
            return '';
        }

        if (null !== $scope && 'page' === ($scope['scope'] ?? '')) {
            return 'page-' . (int) $scope['page'] . '-'
                . substr(hash_hmac('sha256', $post_id . '|' . $generation . '|' . self::scope_binding($scope), $key), 0, 32);
        }
        $record = self::stored_record($post_id);
        $message = null === $record
            ? $post_id . '|' . $generation
            : $post_id . '|' . $generation . '|article|' . $record['layout'];

        return substr(hash_hmac('sha256', $message, $key), 0, 32);
    }

    /**
     * Create the key delivery tokens are made with, if it does not exist.
     * For activation, an administrator's request and cron: a reader's
     * request never creates it.
     */
    public static function ensure_delivery_secret(): void
    {
        if (function_exists('wp_salt') && SigningQueue::background_context()) {
            wp_salt('encypher_delivery');
        }
    }

    /**
     * The site's key for delivery tokens: core's wp_salt() for this plugin's
     * own scheme.
     *
     * For a scheme core does not know, wp_salt() keys with SECRET_KEY, or,
     * when that constant is unusable, with the site option `secret_key`,
     * which it creates the first time it is needed. A reader's request never
     * creates it, so until an administrator's request or a cron run has
     * (ensure_delivery_secret()), such a request has no key and its page
     * carries no token.
     */
    private static function delivery_key(): string
    {
        if (! function_exists('wp_salt')) {
            return defined('AUTH_SALT') ? (string) AUTH_SALT : '';
        }
        if (! SigningQueue::background_context() && ! self::delivery_secret_exists()) {
            return '';
        }

        return (string) wp_salt('encypher_delivery');
    }

    /**
     * Whether wp_salt() can key this plugin's scheme without writing.
     *
     * This mirrors core's wp_salt() (wp-includes/pluggable.php, as shipped
     * in WordPress 7.0.4) for a scheme it does not know. It keys with
     * SECRET_KEY when that constant is truthy and not a duplicate: not
     * equal to another of the eight key and salt constants, nor to the
     * sample placeholder, nor to its translation. Otherwise it reads the
     * site option `secret_key` and, when that is falsy, generates one and
     * stores it. The duplicate table is built in core's order and the two
     * truthiness tests are core's, so a '0' constant or option is treated
     * as core treats it.
     */
    private static function delivery_secret_exists(): bool
    {
        if (! function_exists('get_site_option')) {
            // No options API, so nothing wp_salt() could store either.
            return true;
        }
        $duplicated = [];
        foreach (['AUTH', 'SECURE_AUTH', 'LOGGED_IN', 'NONCE', 'SECRET'] as $first) {
            foreach (['KEY', 'SALT'] as $second) {
                if (defined("{$first}_{$second}")) {
                    $value = constant("{$first}_{$second}");
                    $duplicated[$value] = isset($duplicated[$value]);
                }
            }
        }
        $duplicated['put your unique phrase here'] = true;
        if (function_exists('__')) {
            // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- core's own sample-config placeholder, in core's text domain, exactly as wp_salt() reads it.
            $duplicated[__('put your unique phrase here')] = true;
        }
        if (defined('SECRET_KEY') && SECRET_KEY && empty($duplicated[SECRET_KEY])) {
            return true;
        }

        return (bool) get_site_option('secret_key');
    }

    /**
     * What a submitted token proves was delivered: the article, one page of
     * it, or nothing.
     *
     * A page token is recomputed from the recorded offsets of the page it
     * names, so it answers for that page's slice and no other. An article
     * token minted before the article had pages, or for another layout, is
     * refused on a paginated article.
     *
     * @return array{scope:string,page?:int,start?:int,end?:int,layout?:string}|null
     */
    public static function delivered_scope(int $post_id, string $token): ?array
    {
        if ($post_id < 1 || '' === $token) {
            return null;
        }
        if (1 === preg_match(self::PAGE_TOKEN_PATTERN, $token, $match)) {
            $scope = self::pages_markable($post_id) ? self::page_scope($post_id, (int) $match[1]) : null;
            $expected = null === $scope ? '' : self::delivery_token($post_id, $scope);

            return '' !== $expected && hash_equals($expected, $token) ? $scope : null;
        }
        $expected = self::delivery_token($post_id);

        return '' !== $expected && hash_equals($expected, $token) ? ['scope' => 'article'] : null;
    }

    /** The parts of a page scope its token and its mapping are bound to. */
    private static function scope_binding(array $scope): string
    {
        return 'page|' . (int) $scope['page'] . '|' . (int) $scope['start'] . '|' . (int) $scope['end'] . '|' . (string) $scope['layout'];
    }

    /**
     * The recorded page layout of a post, read once and validated.
     *
     * A record made for another signature, or over another signer text, is
     * not this post's record: offsets into one text say nothing about
     * another.
     *
     * @return array{layout:string,pages:array<int,array{0:int,1:int}|null>}|null
     */
    private static function stored_record(int $post_id): ?array
    {
        $raw = get_post_meta($post_id, self::PAGES_META, true);
        $record = is_string($raw) && '' !== $raw ? json_decode($raw, true) : null;
        if (
            ! is_array($record)
            || 2 !== ($record['v'] ?? null)
            || ! is_string($record['layout'] ?? null)
            || 1 !== preg_match('/\A[0-9a-f]{32}\z/', $record['layout'])
            || ! is_string($record['generation'] ?? null)
            || ! hash_equals((string) get_post_meta($post_id, '_encypher_provenance_instance_id', true), $record['generation'])
            || ! is_string($record['signed'] ?? null)
            || ! hash_equals(
                hash('sha256', (string) get_post_meta($post_id, '_encypher_signed_source_text', true)),
                $record['signed']
            )
            || ! is_array($record['pages'] ?? null)
        ) {
            return null;
        }
        $pages = [];
        foreach (array_values($record['pages']) as $bounds) {
            $pages[] = is_array($bounds) && 2 === count($bounds) && is_int($bounds[0] ?? null) && is_int($bounds[1] ?? null)
                && $bounds[0] >= 0 && $bounds[1] > $bounds[0]
                ? [$bounds[0], $bounds[1]]
                : null;
        }

        return ['layout' => $record['layout'], 'pages' => $pages];
    }

    /**
     * The pages this view of the post is one of, and which one, when it is
     * one page of several.
     *
     * Core's own postdata for the post being served, as get_the_content()
     * reads it, with the page number clamped the same way.
     *
     * @return array{pages:array<int,string>,page:int}|null
     */
    private static function paginated_view(int $post_id): ?array
    {
        if (
            ! isset($GLOBALS['id'], $GLOBALS['pages'])
            || $post_id !== (int) $GLOBALS['id']
            || empty($GLOBALS['multipage'])
            || ! is_array($GLOBALS['pages'])
            || count($GLOBALS['pages']) < 2
        ) {
            return null;
        }
        $pages = array_values(array_map('strval', $GLOBALS['pages']));
        $page = max(1, min(count($pages), (int) ($GLOBALS['page'] ?? 1)));

        return ['pages' => $pages, 'page' => $page];
    }

    /**
     * A post's content split into pages, as core splits it.
     *
     * @return array<int,string>
     */
    private static function pages_of(object $post): array
    {
        $split = function_exists('generate_postdata') ? generate_postdata($post) : false;
        if (! is_array($split) || ! isset($split['pages']) || ! is_array($split['pages'])) {
            return [(string) ($post->post_content ?? '')];
        }

        return array_values(array_map('strval', $split['pages']));
    }

    /** @param array<int,string> $pages */
    private static function layout_id(array $pages): string
    {
        return md5(implode("\0", $pages));
    }

    /**
     * The byte range of each page's slice in the signer's text.
     *
     * @param array<int,string> $pages   Raw page contents.
     * @param string            $carrier The carrier the signer used.
     * @return array<int,array{0:int,1:int}|null>
     */
    private static function page_bounds(object $post, array $pages, string $signed, string $carrier): array
    {
        $parser = self::parser();
        $none = array_fill(0, count($pages), null);
        $texts = [];
        foreach ($pages as $raw) {
            $clean = $parser->sanitize_wp_block_comments($parser->clean_author_content($raw));
            $texts[] = $parser->canonical_visible_text(StableRender::html($post, $clean));
        }
        StableRender::forget();

        $chars = $parser->mb_str_split_safe($signed);
        $count = count($chars);
        $offsets = [];
        $byte = 0;
        foreach ($chars as $index => $character) {
            $offsets[$index] = $byte;
            $byte += strlen($character);
        }
        $offsets[$count] = $byte;
        $signer = static function (int $at) use ($chars, $parser): bool {
            $character = $chars[$at];

            return "\u{FEFF}" === $character || $parser->is_vs_char($character) || $parser->is_legacy_safe_char($character);
        };

        $at = 0;
        $bounds = [];
        $ends = [];
        foreach ($texts as $k => $text) {
            if ('' === $text) {
                $bounds[$k] = null;
                continue;
            }
            // The separator between two pages is whitespace and nothing
            // else: the markers before it belong to the page before.
            while ($at < $count && 1 === preg_match('/\A\s\z/u', $chars[$at])) {
                $at++;
            }
            $start = $at;
            $carried = false;
            foreach ($parser->mb_str_split_safe($text) as $wanted) {
                while ($at < $count && $chars[$at] !== $wanted && $signer($at)) {
                    $carried = true;
                    $at++;
                }
                if ($at >= $count || $chars[$at] !== $wanted) {
                    return $none;
                }
                $at++;
            }
            // Every marker after the page's last character is the page's
            // own, up to the terminal wrapper, which never is.
            while ($at < $count && "\u{FEFF}" !== $chars[$at] && $signer($at)) {
                $carried = true;
                $at++;
            }
            $bounds[$k] = $carried ? [$offsets[$start], $offsets[$at]] : null;
            $ends[$k] = $at;
        }
        // Nothing may follow the last page but the signer's own characters.
        while ($at < $count && $signer($at)) {
            $at++;
        }
        if ($at !== $count) {
            return $none;
        }

        // A break must fall between two of the signer's sentences. A page
        // that carries no marker of its own still ends a sentence or splits
        // one. The sentence-pointer carrier signs one leaf per sentence as
        // the engine cuts them, so its pages are told by those cuts; a micro
        // marker says itself where its sentence is.
        $leaf_ends = ProvenanceCarrier::SENTENCE_POINTERS === $carrier ? self::leaf_ends($chars, $signed) : null;
        $located = $bounds;
        $previous = null;
        foreach ($texts as $k => $text) {
            if ('' === $text) {
                continue;
            }
            if (null !== $previous) {
                if (null !== $leaf_ends) {
                    $closes = isset($leaf_ends[$ends[$previous]]);
                } else {
                    $slice = null === $located[$previous]
                        ? ''
                        : substr($signed, $located[$previous][0], $located[$previous][1] - $located[$previous][0]);
                    $closes = self::closes_sentence(rtrim($texts[$previous]), $slice);
                }
                if (! $closes) {
                    $bounds[$previous] = null;
                    $bounds[$k] = null;
                }
            }
            $previous = $k;
        }

        return $bounds;
    }

    /**
     * Where the signing engine ends each sentence-pointer leaf, as code point
     * offsets into the signer's text (LeafSegmenter, the engine's own
     * splitter). The terminal C2PA wrapper is not part of any leaf.
     *
     * @param array<int,string> $chars  The signer's text, one code point each.
     * @return array<int,true>
     */
    private static function leaf_ends(array $chars, string $signed): array
    {
        $visible = self::parser()->strip_c2pa_wrapper($signed);
        $limit = 0 === strpos($signed, $visible) ? count(self::parser()->mb_str_split_safe($visible)) : 0;
        $ends = [];
        foreach (LeafSegmenter::spans(array_slice($chars, 0, $limit)) as $span) {
            $ends[$span[1]] = true;
        }

        return $ends;
    }

    /**
     * Whether a page ends where a micro-marked sentence ends.
     *
     * Its text must end on terminal punctuation. A slice carrying micro
     * markers must also end with its last sentence's marker: the signer puts
     * each one before its sentence's terminal punctuation, and marks every
     * segment it signs, so a letter or a digit after the last marker is a
     * sentence the next page finishes.
     */
    private static function closes_sentence(string $text, string $slice): bool
    {
        if (1 !== preg_match(self::SENTENCE_END_PATTERN, $text)) {
            return false;
        }
        $markers = self::parser()->micro_markers_in($slice);
        if ([] === $markers) {
            return true;
        }
        $last = (string) end($markers);
        $tail = substr($slice, (int) strrpos($slice, $last) + strlen($last));

        return 1 !== preg_match('/[\p{L}\p{N}]/u', self::parser()->strip_encypher_markers($tail));
    }

    /**
     * Whether this site re-signs an article whose rendered text has drifted.
     *
     * On by default: a shortcode plugin that changes its output leaves every
     * article using it unmarked until something signs the new text, and
     * nobody is watching for that.
     */
    public static function resign_on_drift_enabled(): bool
    {
        $settings = get_option('encypher_provenance_settings', []);
        if (! is_array($settings) || ! array_key_exists('resign_on_render_drift', $settings)) {
            return true;
        }

        return ! empty($settings['resign_on_render_drift']);
    }

    /**
     * Whether the current signing generation's render drifted and it is
     * waiting to be signed again. A flag left by an earlier generation is
     * not this one's.
     */
    public static function drift_pending(int $post_id): bool
    {
        $pending = (string) get_post_meta($post_id, self::DRIFT_PENDING_META, true);
        $generation = (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true);

        return '' !== $pending && '' !== $generation && hash_equals($generation, $pending);
    }

    /**
     * Ask for this article's render to be compared with its signature, at
     * most once per five minutes.
     *
     * Called on every view of a stable-render article, marked or not: a
     * signed shortcode that ADDS a sentence still lets the old signed text
     * place completely, and only the comparison sees it. A post signed on the
     * old basis is asked about only when its page could not be marked.
     *
     * The view decides nothing and writes nothing to the database or the
     * cron option. On a site with a persistent object cache, the first view
     * in each five-minute window, as wp_cache_add() decides, appends the post
     * to the drift list in the object cache, up to DRIFT_LIST_CAP entries.
     * On a site without one the view does nothing at all. Either way the one
     * recurring event, run_drift_queue(), finds the article, from the list or
     * by its own bounded discovery, and renders it the way signing does,
     * with no user. Rendering here would run every render_block filter as
     * this reader: a membership or role-gated block then renders differently
     * from what was signed, and any account, a self-registered subscriber
     * included, could mark a signed article as updated for everyone.
     *
     * @param bool $marked Whether the signature was placed on this view.
     */
    public static function check_drift(int $post_id, bool $marked): void
    {
        if (
            $post_id < 1
            || (! StableRender::is_current_basis($post_id) && $marked)
            || ! function_exists('wp_using_ext_object_cache')
            || ! wp_using_ext_object_cache()
            || ! function_exists('wp_cache_add')
            || ! function_exists('wp_cache_get')
            || ! function_exists('wp_cache_set')
        ) {
            return;
        }
        // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- DRIFT_CHECK_INTERVAL is 300 seconds, the drift window itself.
        if (! wp_cache_add(self::DRIFT_SEEN_PREFIX . $post_id, 1, self::CACHE_GROUP, self::DRIFT_CHECK_INTERVAL)) {
            return;
        }
        $list = wp_cache_get(self::DRIFT_LIST_KEY, self::CACHE_GROUP);
        $list = is_array($list) ? $list : [];
        if (count($list) >= self::DRIFT_LIST_CAP || in_array($post_id, $list, true)) {
            return;
        }
        // Read, then set: two views that win different posts' windows at the
        // same moment can lose one append. Discovery finds that post anyway.
        $list[] = $post_id;
        // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- CACHE_TTL is 43200 seconds.
        wp_cache_set(self::DRIFT_LIST_KEY, $list, self::CACHE_GROUP, self::CACHE_TTL);
    }

    /**
     * The recurring drift event.
     *
     * First, at most DRIFT_QUEUE_BATCH posts off the drift list, oldest
     * first. Then, at most DRIFT_QUEUE_BATCH published posts signed on the
     * stable render, found by id from where the last run stopped and wrapping
     * to the start at the end. Discovery is what reaches an article on a site
     * with no persistent object cache, an article whose list entry was
     * evicted, and a paginated article whose page record no view asked for.
     *
     * Each post is checked for its page record first (run_page_record_refresh()
     * builds a missing or stale one) and then for drift. A post that is gone,
     * or no longer signed, loses whatever drift bookkeeping it still had.
     */
    public static function run_drift_queue(): void
    {
        $checked = [];
        foreach (array_merge(self::take_drift_list(), self::discover_drift_batch()) as $post_id) {
            if (isset($checked[$post_id])) {
                continue;
            }
            $checked[$post_id] = true;
            self::check_queued_post($post_id);
        }
    }

    /**
     * Take the head of the drift list, as post ids.
     *
     * Entries are cast to integers, and anything that is not a positive id is
     * dropped: the list lives in a shared cache, and nothing read from it is
     * trusted further than that.
     *
     * @return list<int>
     */
    private static function take_drift_list(): array
    {
        if (! function_exists('wp_cache_get') || ! function_exists('wp_cache_set') || ! function_exists('wp_cache_delete')) {
            return [];
        }
        $list = wp_cache_get(self::DRIFT_LIST_KEY, self::CACHE_GROUP);
        if (! is_array($list) || [] === $list) {
            return [];
        }
        $list = array_values($list);
        $rest = array_slice($list, self::DRIFT_QUEUE_BATCH);
        if ([] === $rest) {
            wp_cache_delete(self::DRIFT_LIST_KEY, self::CACHE_GROUP);
        } else {
            // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- CACHE_TTL is 43200 seconds.
            wp_cache_set(self::DRIFT_LIST_KEY, $rest, self::CACHE_GROUP, self::CACHE_TTL);
        }
        $ids = [];
        foreach (array_slice($list, 0, self::DRIFT_QUEUE_BATCH) as $entry) {
            $id = is_scalar($entry) ? (int) $entry : 0;
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * The next batch of published posts signed on the stable render, by id.
     *
     * One indexed query from the stored cursor; the cursor moves to the last
     * id found, or back to 0 when the batch came up short. Nothing is written
     * per post. The cursor row is written by this run only.
     *
     * @return list<int>
     */
    private static function discover_drift_batch(): array
    {
        global $wpdb;
        if (! self::database_usable() || ! isset($wpdb->posts) || ! is_callable([$wpdb, 'get_col'])) {
            return [];
        }
        $cursor = max(0, (int) get_option(self::DRIFT_CURSOR_OPTION, 0));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a bounded keyset scan from a cursor, in the background run only; WP_Query would add a found-rows count and post cache priming this pass never reads.
        $found = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
             WHERE pm.meta_key = %s AND p.post_status = 'publish' AND p.ID > %d
             ORDER BY p.ID
             LIMIT %d",
            StableRender::BASIS_META_KEY,
            $cursor,
            self::DRIFT_QUEUE_BATCH
        ));
        $ids = array_values(array_filter(
            array_map('intval', is_array($found) ? $found : []),
            static fn(int $id): bool => $id > 0
        ));
        $next = count($ids) < self::DRIFT_QUEUE_BATCH ? 0 : (int) end($ids);
        if ($next !== $cursor) {
            update_option(self::DRIFT_CURSOR_OPTION, (string) $next, false);
        }

        return $ids;
    }

    /** One post the drift run reached: its page record, then its render. */
    private static function check_queued_post(int $post_id): void
    {
        self::forget_post_meta($post_id);
        $post = get_post($post_id);
        $signed = '' !== (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true)
            || in_array((string) get_post_meta($post_id, '_encypher_provenance_status', true), self::CURRENT_STATUSES, true);
        if (! is_object($post) || ! $signed) {
            self::cancel_drift($post_id);
            if ('' !== (string) get_post_meta($post_id, self::DRIFT_RESIGNED_META, true)) {
                delete_post_meta($post_id, self::DRIFT_RESIGNED_META);
            }
            return;
        }
        self::run_page_record_refresh($post_id);
        self::run_drift_check($post_id);
    }

    /**
     * Remove the per-view rows earlier 2.6.1 builds wrote: one
     * `encypher_claim_<post>_<suffix>` row per post and job, the drift queue
     * row, and its full-day record. Nothing reads them any more.
     *
     * A bounded batch per call, from an administrator's request, cron or the
     * activation hook, until a batch comes up short; then the remaining
     * named rows go and completion is recorded, so later calls cost one
     * cached option read. The site's re-sign counter shares the prefix and
     * is kept.
     */
    public static function retire_view_rows(): void
    {
        if ('1' === (string) get_option(self::VIEW_ROWS_RETIRED_OPTION, '') || ! self::database_usable()) {
            return;
        }
        global $wpdb;
        $prefix = is_callable([$wpdb, 'esc_like'])
            ? $wpdb->esc_like(self::RETIRED_CLAIM_PREFIX)
            : addcslashes(self::RETIRED_CLAIM_PREFIX, '_%\\');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one bounded delete of retired, non-autoloaded rows by indexed prefix; delete_option() would cost one query per row.
        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name <> %s LIMIT %d",
            $prefix . '%',
            self::SITE_RESIGNS_OPTION,
            self::RETIRE_BATCH
        ));
        if (! is_int($deleted) || $deleted >= self::RETIRE_BATCH) {
            return;
        }
        foreach (self::RETIRED_VIEW_OPTIONS as $option) {
            delete_option($option);
        }
        update_option(self::VIEW_ROWS_RETIRED_OPTION, '1', false);
    }

    /**
     * The drift queue's recurrence.
     *
     * @param mixed $schedules
     * @return mixed
     */
    public static function register_drift_schedule($schedules)
    {
        if (! is_array($schedules)) {
            return $schedules;
        }
        $schedules[self::DRIFT_QUEUE_SCHEDULE] = [
            'interval' => self::DRIFT_CHECK_INTERVAL,
            'display' => __('Every five minutes (Encypher render drift check)', 'encypher-provenance'),
        ];

        return $schedules;
    }

    /**
     * Keep exactly one recurring drift event for this site. Called on
     * activation, and on init only for an administrator's request, cron and
     * WP-CLI: repairing a missing event writes the cron option, and a
     * reader's page view writes nothing. Uninstall and deactivation remove
     * it with every other hook in OwnedData::CRON_HOOKS.
     */
    public static function ensure_drift_queue_scheduled(): void
    {
        if (
            ! SigningQueue::background_context()
            || ! function_exists('wp_next_scheduled')
            || ! function_exists('wp_schedule_event')
            || wp_next_scheduled(self::DRIFT_QUEUE_HOOK)
        ) {
            return;
        }
        // Activation runs before the plugin's own hooks are registered for
        // the request, so the recurrence is added here too. WordPress keeps
        // one copy of the same callback.
        // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- the interval is the fixed DRIFT_CHECK_INTERVAL constant (300 seconds); each run checks a bounded batch.
        add_filter('cron_schedules', [self::class, 'register_drift_schedule']);
        wp_schedule_event(time() + self::DRIFT_CHECK_INTERVAL, self::DRIFT_QUEUE_SCHEDULE, self::DRIFT_QUEUE_HOOK);
    }

    /**
     * The comparison of one queued article's render with its signature.
     *
     * The render is the one signing builds, under no user (StableRender sets
     * that up and puts the caller's user back), so a reader's role or
     * membership never reaches it.
     *
     * A stable render that no longer matches the committed render hash means
     * the words this site publishes changed since the signature was made.
     * Only a signature that stands (CURRENT_STATUSES: c2pa_protected as
     * signing commits it, 'verified' once the live publication check passed,
     * or an earlier build's status) is then marked as updated since it was
     * signed, and a re-sign is queued, at most once a day per article and
     * within the site's daily cap. A withdrawn signature, an editor's own
     * edit and a signature in flight are left alone. When the render matches
     * again and the 'modified' status is the drift check's own, for this
     * generation and over unchanged content, the article gets back the exact
     * status the drift check moved it from. Each status change is one
     * conditional write, guarded by the status it expects and by the
     * generation that drifted, so a retraction or a new signature that lands
     * meanwhile wins.
     *
     * A post signed on the old basis renders differently because of the
     * basis, not an edit: it is never marked as updated, and its migration
     * re-sign is queued quietly, or not at all when automatic re-signing is
     * off.
     *
     * @param int|string $post_id The post, as the drift queue carries it.
     */
    public static function run_drift_check($post_id): void
    {
        $post_id = (int) $post_id;
        if ($post_id < 1) {
            return;
        }
        self::forget_post_meta($post_id);
        if ('' !== (string) get_post_meta($post_id, '_encypher_provenance_generation_pending', true)) {
            // A signature in flight records its own render hash when it commits.
            return;
        }
        $stable = StableRender::is_current_basis($post_id);
        $status = (string) get_post_meta($post_id, '_encypher_provenance_status', true);
        $generation = (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true);
        if ($stable) {
            $drifted_here = 'modified' === $status && self::drift_pending($post_id);
            if ('' === $generation || (! in_array($status, self::CURRENT_STATUSES, true) && ! $drifted_here)) {
                self::cancel_drift($post_id);
                return;
            }
        } elseif (! in_array($status, self::CURRENT_STATUSES, true)) {
            return;
        }

        // Built again rather than remembered: a plugin that changed what its
        // shortcode says moved no key the memo is built from.
        StableRender::forget();
        $html = StableRender::for_post($post_id);
        StableRender::forget();
        if ('' === trim($html)) {
            return;
        }
        $current = self::parser()->canonical_text_hash($html);

        if ($stable) {
            self::compare_stable_render($post_id, $generation, $current);
            return;
        }

        // Signed on the old basis. The signer's own text, read past every
        // invisible character the signer added, is compared by alignment,
        // which holds for CJK sentence pointers as well as Latin text.
        $signed = self::signer_text($post_id);
        if ('' === $signed || self::parser()->visibly_equal($signed, self::parser()->extract_text($html))) {
            return;
        }
        if (self::resign_on_drift_enabled() && ! self::already_requested($post_id, $current)) {
            self::queue_resign($post_id, $current);
        }
    }

    /**
     * The stable-render comparison and what follows from it.
     *
     * The committed render hash is the signature's own record of the text it
     * was made over, so the comparison never has to strip the signer's
     * output. The status is read again here, after the render, because the
     * render takes time and the guarded writes below are what decide.
     */
    private static function compare_stable_render(int $post_id, string $generation, string $current): void
    {
        $committed = strtolower(trim((string) get_post_meta($post_id, StableRender::TEXT_HASH_META_KEY, true)));
        if (1 !== preg_match('/\A[0-9a-f]{64}\z/', $committed)) {
            return;
        }
        self::forget_post_meta($post_id);
        $status = (string) get_post_meta($post_id, '_encypher_provenance_status', true);

        if (hash_equals($committed, $current)) {
            // The article says what it was signed on again. A 'modified' the
            // drift check set for this generation, over content nobody has
            // edited since, goes back to the status it was moved from.
            $from = (string) get_post_meta($post_id, self::DRIFT_FROM_META, true);
            if (
                'modified' === $status
                && in_array($from, self::CURRENT_STATUSES, true)
                && self::drift_pending($post_id)
                && self::content_unchanged($post_id)
                && self::transition_status($post_id, $generation, 'modified', $from)
            ) {
                Logger::log(sprintf('Encypher: post %d renders the text it was signed on again', $post_id));
            }
            self::cancel_drift($post_id);
            return;
        }

        if (in_array($status, self::CURRENT_STATUSES, true)) {
            // The status it leaves is recorded, and then the flag; the status
            // write requires the flag, so a retraction that cancels the
            // drift state in between also stops the status from moving. The
            // write expects exactly the status read here, so one that changed
            // meanwhile, even to another current status, is not overwritten.
            update_post_meta($post_id, self::DRIFT_FROM_META, $status);
            update_post_meta($post_id, self::DRIFT_PENDING_META, $generation);
            if (! self::transition_status($post_id, $generation, $status, 'modified')) {
                self::forget_post_meta($post_id);
                if ('modified' !== (string) get_post_meta($post_id, '_encypher_provenance_status', true)) {
                    self::cancel_drift($post_id);
                }
                return;
            }
            Logger::log(sprintf('Encypher: post %d renders text that is not the text it was signed on', $post_id));
            delete_post_meta($post_id, '_encypher_provenance_verification');
        } elseif ('modified' !== $status || ! self::drift_pending($post_id)) {
            self::cancel_drift($post_id);
            return;
        }
        // The article stays under the check while it waits, so a second
        // change inside the day is re-signed when the per-post day is up, and
        // a re-sign the local queue failed to admit is asked again once
        // RESIGN_INTERVAL has passed. Only a render Encypher refused for good
        // is never asked again.
        if (self::resign_on_drift_enabled() && ! self::already_requested($post_id, $current)) {
            self::queue_resign($post_id, $current);
        }
    }

    /**
     * Forget that this post's render drifted. A retraction calls this, and
     * so does every check that finds the drift resolved or no longer its own.
     */
    public static function cancel_drift(int $post_id): void
    {
        foreach ([self::DRIFT_PENDING_META, self::DRIFT_FROM_META, self::DRIFT_HASH_META, self::DRIFT_REFUSED_META] as $key) {
            if ('' !== (string) get_post_meta($post_id, $key, true)) {
                delete_post_meta($post_id, $key);
            }
        }
    }

    /** Whether post_content is still the content the committed signature was made over. */
    private static function content_unchanged(int $post_id): bool
    {
        $committed = strtolower(trim((string) get_post_meta($post_id, '_encypher_provenance_cached_content_hash', true)));
        $post = get_post($post_id);

        return 1 === preg_match('/\A[0-9a-f]{32}\z/', $committed)
            && is_object($post)
            && hash_equals($committed, md5((string) ($post->post_content ?? '')));
    }

    /**
     * Move the status from one value to another, only while it still holds
     * the expected value, the generation that drifted is still the committed
     * one and is flagged as drifted, and no signature is mid-commit.
     *
     * One statement decides: reading those rows in PHP and then writing
     * leaves a window in which a retraction is recorded and overwritten. The
     * joins are against the table the UPDATE targets, which MySQL accepts;
     * a subquery there is error 1093.
     */
    private static function transition_status(int $post_id, string $generation, string $from, string $to): bool
    {
        if ('' === $generation) {
            return false;
        }
        global $wpdb;
        if (self::database_usable() && isset($wpdb->postmeta)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a compare-and-set on the status row; a cached read cannot decide it.
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->postmeta} target
                 INNER JOIN {$wpdb->postmeta} generation
                    ON generation.post_id = target.post_id
                   AND generation.meta_key = '_encypher_provenance_instance_id' AND generation.meta_value = %s
                 INNER JOIN {$wpdb->postmeta} drift
                    ON drift.post_id = target.post_id
                   AND drift.meta_key = %s AND drift.meta_value = %s
                 LEFT JOIN {$wpdb->postmeta} pending
                    ON pending.post_id = target.post_id
                   AND pending.meta_key = '_encypher_provenance_generation_pending'
                   AND pending.meta_value <> ''
                 SET target.meta_value = %s
                 WHERE target.post_id = %d
                   AND target.meta_key = '_encypher_provenance_status'
                   AND target.meta_value = %s
                   AND pending.meta_id IS NULL",
                $generation,
                self::DRIFT_PENDING_META,
                $generation,
                $to,
                $post_id,
                $from
            ));
            if (is_int($updated) && $updated > 0) {
                CoverageProjection::mark_dirty($post_id);
            }
            self::forget_post_meta($post_id);
            $moved = is_int($updated) && $updated > 0;
            if (! $moved) {
                return false;
            }
            if (class_exists(RslExport::class, false)) {
                RslExport::invalidate_feed();
            }
            // Direct SQL raises no meta hook. Every listener on this row
            // hears the move the way update_post_meta() would announce it.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the id of the row just written, for its meta hook.
            $meta_id = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1",
                $post_id,
                '_encypher_provenance_status'
            ));
            do_action('updated_post_meta', $meta_id, $post_id, '_encypher_provenance_status', $to);

            return true;
        }

        // No database in this runtime (standalone contract tests). The
        // read-then-write fallback is not atomic, and says so.
        if (
            $from !== (string) get_post_meta($post_id, '_encypher_provenance_status', true)
            || $generation !== (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true)
            || $generation !== (string) get_post_meta($post_id, self::DRIFT_PENDING_META, true)
            || '' !== (string) get_post_meta($post_id, '_encypher_provenance_generation_pending', true)
        ) {
            return false;
        }
        update_post_meta($post_id, '_encypher_provenance_status', $to);

        return true;
    }

    /** Drop the per-request post meta cache, so the next read is the row. */
    private static function forget_post_meta(int $post_id): void
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($post_id, 'post_meta');
        }
    }

    /**
     * Whether a re-sign was already asked for exactly this render.
     *
     * A re-sign that ran in a context that renders differently from the page
     * cannot fix the mismatch, and asking again every day would spend a
     * signature a day on it for nothing. The same holds for a render
     * Encypher refused for good. A render the local queue merely failed to
     * admit is not recorded here, so it is asked again.
     */
    private static function already_requested(int $post_id, string $render_hash): bool
    {
        $requested = (string) get_post_meta($post_id, self::DRIFT_HASH_META, true);

        return '' !== $requested && hash_equals($requested, $render_hash);
    }

    /**
     * Queue one automatic re-sign, within the per-post day and the site cap.
     *
     * Only the drift run calls this. The per-post day is the time the last
     * re-sign was queued, kept on the post and written only when one is.
     *
     * The render hash, the edit marker and a daily slot are taken before
     * admission, so a second drift run cannot ask for the same render while
     * this one waits. When admission fails, this attempt puts back only what
     * it wrote, and only where nobody has written since: the slot is
     * returned to the day it was taken, and each meta value is restored only
     * while it still holds this attempt's value. A terminal refusal
     * (`retry_refused`, Encypher's verdict on this content) keeps the render
     * hash so the same render is never asked again. Any other failure is
     * local admission and says nothing about the content: it keeps no render
     * hash and records when it failed, so the same render is asked again
     * after RESIGN_INTERVAL.
     */
    private static function queue_resign(int $post_id, string $render_hash): void
    {
        $now = time();
        $last = (int) get_post_meta($post_id, self::DRIFT_RESIGNED_META, true);
        if ($last > 0 && $now - $last < self::RESIGN_INTERVAL) {
            return;
        }
        $refused = (int) get_post_meta($post_id, self::DRIFT_REFUSED_META, true);
        if ($refused > 0 && $now - $refused < self::RESIGN_INTERVAL) {
            return;
        }
        if (! ConnectionSecurity::site_connected()) {
            // A site that is not connected cannot sign. Spending a daily
            // re-sign slot or marking the post edited would only lose the
            // slot; the next check after reconnecting asks again.
            return;
        }
        if (class_exists(EnvironmentGuard::class) && EnvironmentGuard::signing_paused()) {
            // Same rule while an administrator has paused signing: no slot
            // is spent and the post is not marked edited, so the next check
            // after signing is turned on asks again.
            return;
        }
        if (
            ! class_exists(Rest::class)
            || ! method_exists(Rest::class, 'request_signing')
            || self::already_requested($post_id, $render_hash)
            || ! self::claim_site_resign_slot($now)
        ) {
            return;
        }
        $previous_hash = (string) get_post_meta($post_id, self::DRIFT_HASH_META, true);
        $previous_action = (string) get_post_meta($post_id, '_encypher_action_type', true);
        update_post_meta($post_id, self::DRIFT_HASH_META, $render_hash);
        update_post_meta($post_id, '_encypher_action_type', 'c2pa.edited');
        $result = (new Rest())->request_signing($post_id, true, 0, SigningQueue::LANE_BACKFILL);
        if (function_exists('is_wp_error') && is_wp_error($result)) {
            self::release_site_resign_slot($now);
            self::restore_own_post_meta($post_id, '_encypher_action_type', 'c2pa.edited', $previous_action);
            if ('retry_refused' === $result->get_error_code()) {
                Logger::log(sprintf(
                    'Encypher: the automatic re-sign of post %d was refused for this render: %s',
                    $post_id,
                    $result->get_error_message()
                ));
                return;
            }
            self::restore_own_post_meta($post_id, self::DRIFT_HASH_META, $render_hash, $previous_hash);
            update_post_meta($post_id, self::DRIFT_REFUSED_META, (string) $now);
            Logger::log(sprintf(
                'Encypher: the automatic re-sign of post %d was not admitted and is asked again tomorrow: %s',
                $post_id,
                $result->get_error_message()
            ));
            return;
        }
        update_post_meta($post_id, self::DRIFT_RESIGNED_META, (string) time());
        if ('' !== (string) get_post_meta($post_id, self::DRIFT_REFUSED_META, true)) {
            delete_post_meta($post_id, self::DRIFT_REFUSED_META);
        }
    }

    /**
     * Put back one meta value this attempt wrote, only while the row still
     * holds that value: a write another process made since is kept.
     */
    private static function restore_own_post_meta(int $post_id, string $key, string $written, string $previous): void
    {
        if ($previous === $written) {
            return;
        }
        if ('' === $previous) {
            delete_post_meta($post_id, $key, $written);
            return;
        }
        update_post_meta($post_id, $key, $previous, $written);
    }

    /**
     * Claim one of the site's automatic re-signs for today, atomically.
     *
     * One option row holds the UTC day and the slots used on it, and one
     * statement takes a slot: the unique key inserts the row when there is
     * none, and otherwise the update rolls an older day over to today's
     * first slot, takes the next slot under the cap, or leaves a full day as
     * it is. A statement that changed nothing was refused. The row is read
     * first, so a site already at its cap writes nothing. The plugin runs on
     * $wpdb; without it there is no atomic slot, and none is granted.
     */
    public static function claim_site_resign_slot(?int $now = null): bool
    {
        $now = $now ?? time();
        $cap = self::daily_resign_cap();
        $base = (int) gmdate('Ymd', $now) * 100000;
        if ($cap < 1 || (int) get_option(self::SITE_RESIGNS_OPTION, 0) >= $base + $cap || ! self::database_usable()) {
            return false;
        }

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the unique key and the IF are the claim; a cached read cannot decide it.
        $changed = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
             VALUES (%s, %s, 'no')
             ON DUPLICATE KEY UPDATE option_value = IF(
                 CAST(option_value AS UNSIGNED) < %d,
                 %d,
                 IF(CAST(option_value AS UNSIGNED) < %d, CAST(option_value AS UNSIGNED) + 1, option_value)
             )",
            self::SITE_RESIGNS_OPTION,
            (string) ($base + 1),
            $base,
            $base + 1,
            $base + $cap
        ));
        self::forget_option(self::SITE_RESIGNS_OPTION);

        return is_int($changed) && $changed > 0;
    }

    /**
     * Give back one slot claimed at $claimed_at, atomically.
     *
     * One statement takes exactly one slot off the counter, and only while
     * the row still counts at least one slot on the UTC day the slot was
     * taken. Slots other callers took meanwhile stay counted, a day that has
     * rolled over is left alone, and the count never drops below that day's
     * zero.
     */
    public static function release_site_resign_slot(int $claimed_at): bool
    {
        if (! self::database_usable()) {
            return false;
        }
        $base = (int) gmdate('Ymd', $claimed_at) * 100000;

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the WHERE clause is the day fence and the floor; a cached read cannot decide it, and forget_option() drops the cached row below.
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options}
             SET option_value = CAST(option_value AS UNSIGNED) - 1
             WHERE option_name = %s
               AND CAST(option_value AS UNSIGNED) > %d
               AND CAST(option_value AS UNSIGNED) < %d",
            self::SITE_RESIGNS_OPTION,
            $base,
            $base + 100000
        ));
        self::forget_option(self::SITE_RESIGNS_OPTION);

        return is_int($changed) && $changed > 0;
    }

    /**
     * The UTC date ('Y-m-d') whose automatic re-signs reached the daily cap,
     * or '' when the last day counted did not. Read off the counter row
     * itself, which holds the last day a slot was taken and how many were.
     */
    public static function drift_cap_reached_on(): string
    {
        $row = (int) get_option(self::SITE_RESIGNS_OPTION, 0);
        $cap = self::daily_resign_cap();
        if ($cap < 1 || $row % 100000 < $cap || 1 !== preg_match('/\A(\d{4})(\d{2})(\d{2})\z/', (string) intdiv($row, 100000), $day)) {
            return '';
        }

        return $day[1] . '-' . $day[2] . '-' . $day[3];
    }

    /** Automatic re-signs the site may take in one UTC day. */
    private static function daily_resign_cap(): int
    {
        return function_exists('apply_filters')
            ? (int) apply_filters('encypher_drift_resign_daily_cap', self::DAILY_RESIGN_CAP)
            : self::DAILY_RESIGN_CAP;
    }

    private static function database_usable(): bool
    {
        global $wpdb;

        return is_object($wpdb)
            && isset($wpdb->options)
            && is_callable([$wpdb, 'prepare'])
            && is_callable([$wpdb, 'query']);
    }

    /**
     * Drop every cached reading of one option row.
     *
     * `notoptions` matters as much as the value: a row that did not exist
     * when this request started is remembered as missing, and a later read
     * would then answer from that memory rather than from the row the
     * statement just wrote. The rows are autoload 'no', so `alloptions`
     * never holds them.
     */
    private static function forget_option(string $option): void
    {
        if (! function_exists('wp_cache_delete')) {
            return;
        }
        wp_cache_delete($option, 'options');
        wp_cache_delete('notoptions', 'options');
    }

    private static function parser(): HtmlParser
    {
        if (null === self::$parser) {
            self::$parser = new HtmlParser();
        }

        return self::$parser;
    }
}

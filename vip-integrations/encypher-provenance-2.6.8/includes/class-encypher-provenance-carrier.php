<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * What actually carries an article's signature.
 *
 * A request asks for one sentence pointer per sentence, but the signer decides
 * what the returned bytes actually carry and reports that carrier. The site
 * records every non-empty carrier name the server states. Names matching the
 * server's bounded vocabulary shape are kept verbatim; malformed future names
 * become one fixed conservative value. Only sentence_pointers and
 * micro_sentences resolve at sentence level. Every other stated carrier
 * projects document granularity, so an unfamiliar future value cannot
 * overstate what a quotation can prove.
 *
 * A null or absent applied_carrier means the server did not state one. That is
 * what a row signed before the server recorded carriers looks like. It leaves
 * any stored carrier in place and preserves the older segment-count reading
 * when no carrier has ever been stored.
 */
final class ProvenanceCarrier
{
    /** Every sentence carries its own resolvable pointer window. */
    public const SENTENCE_POINTERS = 'sentence_pointers';

    /** One embedded C2PA manifest covers the whole article. */
    public const EMBEDDED_DOCUMENT = 'embedded_document';

    /** Every sentence carries its own micro manifest. */
    public const MICRO_SENTENCES = 'micro_sentences';

    /** One micro marker covering the whole document. */
    public const MICRO_DOCUMENT = 'micro_document';

    /** One micro marker per section, paragraph or word. */
    public const MICRO_SECTIONS = 'micro_sections';
    public const MICRO_PARAGRAPHS = 'micro_paragraphs';
    public const MICRO_WORDS = 'micro_words';

    /** A stated carrier whose name is unsafe to retain verbatim. */
    public const UNRECOGNISED = 'unrecognised';

    /** Where the applied carrier is recorded for a post. */
    public const META_KEY = '_encypher_provenance_carrier';

    /**
     * The carrier a signing response reports, or '' when it records none.
     *
     * Every valid non-empty name is retained verbatim. A malformed or
     * oversized name becomes UNRECOGNISED, so a newer server cannot cause this
     * client to keep stale metadata, infer sentence-level provenance, or store
     * an unbounded value.
     *
     * @param array<string,mixed> $result One signed document from the response.
     */
    public static function from_sign_result(array $result): string
    {
        if (! array_key_exists('applied_carrier', $result) || ! is_string($result['applied_carrier'])) {
            return '';
        }

        $applied = trim($result['applied_carrier']);

        if (! self::is_stated($applied)) {
            return '';
        }

        return self::is_valid_name($applied) ? $applied : self::UNRECOGNISED;
    }

    /**
     * The carrier to record for a post after one signing response.
     *
     * A null or absent carrier leaves what the post already holds in place.
     * Every stated non-empty string replaces it.
     *
     * @param array<string,mixed> $result One signed document from the response.
     */
    public static function recorded_for_post(int $post_id, array $result): string
    {
        $carrier = self::from_sign_result($result);

        return '' === $carrier ? self::for_post($post_id) : $carrier;
    }

    /** Whether the server or stored metadata states any carrier. */
    public static function is_stated(string $carrier): bool
    {
        return '' !== $carrier;
    }

    /** Whether a stated carrier name fits the server's VARCHAR(32) contract. */
    private static function is_valid_name(string $carrier): bool
    {
        return 1 === preg_match('/\A[a-z0-9_]{1,32}\z/D', $carrier);
    }

    /** Whether a carrier resolves to an individual sentence of the article. */
    public static function resolves_per_sentence(string $carrier): bool
    {
        return self::SENTENCE_POINTERS === $carrier || self::MICRO_SENTENCES === $carrier;
    }

    /**
     * What a carrier covers, as one of three closed classes, or '' when this
     * version does not recognise the carrier.
     *
     * This is the only place a reader learns what was actually signed, so an
     * unrecognised name returns '' and the caller says nothing rather than
     * guessing. A carrier added by a newer server could cover a part of the
     * article, and describing it as the whole article would be a claim about
     * text that was never checked.
     */
    public static function coverage_class(string $carrier): string
    {
        if (self::resolves_per_sentence($carrier)) {
            return 'sentence';
        }

        if (in_array($carrier, [self::EMBEDDED_DOCUMENT, self::MICRO_DOCUMENT], true)) {
            return 'whole';
        }

        $partial = [self::MICRO_SECTIONS, self::MICRO_PARAGRAPHS, self::MICRO_WORDS];

        return in_array($carrier, $partial, true) ? 'partial' : '';
    }

    /** The RSL granularity one carrier projects. */
    public static function rsl_granularity_for(string $carrier): string
    {
        return self::resolves_per_sentence($carrier) ? 'sentence' : 'document';
    }

    /**
     * The carrier recorded for a post, or '' for one signed before this site
     * recorded it. Unknown future names are retained so readers can fail
     * closed instead of falling back to the segment count.
     */
    public static function for_post(int $post_id): string
    {
        $carrier = trim((string) get_post_meta($post_id, self::META_KEY, true));

        if (! self::is_stated($carrier)) {
            return '';
        }

        return self::is_valid_name($carrier) ? $carrier : self::UNRECOGNISED;
    }

    /**
     * The RSL granularity for a post: what the signature resolves to, not how
     * many sentences the signer counted. A post signed before the carrier was
     * recorded keeps the older reading, its segment count.
     */
    public static function rsl_granularity(int $post_id): string
    {
        $carrier = self::for_post($post_id);
        if ('' !== $carrier) {
            return self::rsl_granularity_for($carrier);
        }

        return (int) get_post_meta($post_id, '_encypher_provenance_total_sentences', true) > 0
            ? 'sentence'
            : 'document';
    }
}

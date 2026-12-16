<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The reader provenance verdict, as this plugin renders it.
 *
 * ONE state table, ONE copy table, ONE glyph per state, shared by the PHP post
 * badge, the media-library column, the report template, and the reader
 * JavaScript (which receives this table localized, so a translated build and an
 * English build say the same thing).
 *
 * The verdict is READ, never re-derived. For the schema this build implements,
 * `verdict_from_payload()` reads the API's `reader_verdict.status` and nothing
 * outside that object. A future schema or unknown status enters one explicit,
 * conservative fallback that uses only exact boolean facts from that same
 * object. It can report revocation, tampering, absence, or signature validity,
 * but can never claim trust or an excerpt match. A missing or unusable verdict
 * falls closed to `unavailable`.
 *
 * Vocabulary
 * ----------
 * Terminal states are exactly the nine in the project contract:
 *
 *   trusted           valid provenance AND a trusted signing credential
 *   valid_untrusted   valid provenance, signer not anchored to a trust list
 *   excerpt_verified  the text checked is a passage of one signed rendition,
 *                     and every sentence of it matches that rendition
 *   excerpt_unconfirmed the text carries a marker from a signed article whose
 *                     signed record verified, but its words could not be
 *                     checked: the signed sentence is no longer held to
 *                     compare against
 *   changed           a record exists and does not vouch for these bytes
 *   updated_unsigned  this site signed the article, then published an update
 *                     it has not signed yet
 *   retracted         the publisher withdrew this article's signature
 *   unavailable       no check could be completed
 *   not_present       no provenance record exists at all
 *
 * `excerpt_verified` answers a narrower question than `trusted`: this passage
 * matches the signed article. It never says the article verified, because the
 * verifier accounted only for the sentences it was given. It is not
 * `valid_untrusted` either: that state is about the signing credential, while
 * this one is about scope. Credential trust is still read from `signer_trust`.
 *
 * `excerpt_unconfirmed` is what the verifier says once a signed sentence's
 * text has been released (24 hours after signing) and only its digest is
 * left: a shortened quote, an edited quote and different words carrying a
 * copied marker then look the same. A marker is found, the words are not
 * confirmed, and no publisher is named for them. It is never `changed`,
 * which would tell a reader the text was altered, and never a success.
 *
 * This plugin submits a whole article, so a scoped answer on a page of this
 * site means the page served fewer sentences than were signed. That is a
 * problem for the publisher to fix rather than a healthy reader check; see
 * SiteHealth::reader_path_summary().
 *
 * `updated_unsigned` is decided by this site about its own content and never
 * by the verifier: it is reached only when WordPress holds a committed
 * signature and knows the text it is serving is not the text that signature
 * covers. It is a plain statement about publishing order, not a finding
 * against the content, so it is neither a failure nor a success. Content
 * that matches no signature of this post while WordPress believes it does
 * is a different answer and stays `changed`.
 *
 * `retracted` is the publisher's own withdrawal of this article's signature.
 * The verifier reports it as wire status `revoked` with reason code
 * `DOC_REVOKED`, the same wire status it uses for a revoked signing
 * credential (`CERT_REVOKED`). They are different facts and readers are told
 * the true one: a retracted article never reads "verification failed" and
 * never reads "the signing credential has been revoked", and a revoked
 * credential never says the publisher retracted the article.
 *
 * `trusted` means the verifier accepted the signing credential under its trust
 * policy. It does not establish publisher, source, claim, or content truth.
 *
 * `checking` and `signed_unchecked` are LOCAL display states. They describe a
 * view, not an answer: neither may be stored on a post, returned by the API, or
 * counted as an outcome. `is_terminal_state()` is the gate for both.
 *
 * The API wire enum (enterprise_api/app/schemas/reader_verdict.py) carries nine
 * statuses. `invalid` and `revoked` both mean "a record exists and does not
 * vouch for these bytes", which is what `changed` denotes here; they are NOT
 * `unavailable` (a check DID complete) and NOT `not_present` (a record exists).
 * The raw wire status survives as `wire_status` so the visible sentence stays
 * specific: a revoked credential is never described as an edit.
 *
 * @see enterprise_api/app/schemas/reader_verdict.py The wire SSOT this consumes.
 */
final class ReaderVerdict
{
    /** Wire schema version this build implements. */
    public const SCHEMA_VERSION = 1;

    /** Terminal reader states. Contract-frozen; do not extend or alias. */
    public const STATES = [
        'trusted',
        'valid_untrusted',
        'excerpt_verified',
        'excerpt_unconfirmed',
        'changed',
        'updated_unsigned',
        'retracted',
        'unavailable',
        'not_present',
    ];

    /** Local display states. Never terminal, never stored, never in a payload. */
    public const LOCAL_STATES = ['checking', 'signed_unchecked'];

    /** Trust classification of the one claim signer, as the reader shows it. */
    public const SIGNER_TRUST_STATES = ['trusted', 'untrusted', 'unknown'];

    /** API wire statuses, in the order the schema declares them. */
    public const WIRE_STATUSES = [
        'verified_trusted',
        'valid_untrusted',
        'excerpt_verified',
        'excerpt_unconfirmed',
        'changed',
        'invalid',
        'revoked',
        'no_provenance',
        'unavailable',
    ];

    /**
     * Wire status to contract terminal state.
     *
     * `invalid` and `revoked` collapse onto `changed` because a completed
     * rejection is neither an incomplete check nor an absent record. Copy stays
     * distinguishable through `wire_status`; see detail_copy().
     *
     * The one exception is a withdrawn article signature: wire `revoked` with
     * reason code `DOC_REVOKED` is the publisher's own retraction, and it
     * takes the `retracted` state instead. See RETRACTION_REASON_CODE.
     *
     * `excerpt_verified` keeps its own terminal state. Collapsing it onto
     * `trusted` would tell a reader the whole article verified, and collapsing
     * it onto `unavailable` would throw away an answer the verifier gave.
     * `excerpt_unconfirmed` keeps its own state for the same reason, and
     * because `changed` would claim an alteration nobody established.
     */
    private const WIRE_STATUS_MAP = [
        'verified_trusted' => 'trusted',
        'valid_untrusted'  => 'valid_untrusted',
        'excerpt_verified' => 'excerpt_verified',
        'excerpt_unconfirmed' => 'excerpt_unconfirmed',
        'changed'          => 'changed',
        'invalid'          => 'changed',
        'revoked'          => 'changed',
        'no_provenance'    => 'not_present',
        'unavailable'      => 'unavailable',
    ];

    /**
     * The verifier reason code that means the publisher withdrew this
     * article's signature, as opposed to `CERT_REVOKED`, which means the
     * signing credential was revoked.
     *
     * One constant, read by the reader mapping and by the site's own record
     * of a retraction, so the two can never disagree about what a retraction
     * is.
     */
    public const RETRACTION_REASON_CODE = 'DOC_REVOKED';

    /** Whether a verifier reason code reports a withdrawn article signature. */
    public static function is_retraction_reason(string $reason_code): bool
    {
        return self::RETRACTION_REASON_CODE === strtoupper(trim($reason_code));
    }

    /**
     * This plugin's own reader-visible REST failure codes, mapped to a verdict.
     *
     * These never reach the verification API: they are local refusals raised
     * before or instead of a check. Each entry fixes the terminal state and
     * whether re-running could plausibly change the answer.
     *
     * `media_delivery_mismatch` is the transformed-rendition rule: the bytes the
     * public URL served are not the signed original, so the claim does not vouch
     * for what the reader is looking at. It fails closed to `changed` and is
     * never retried into a success.
     *
     * `provenance_update_pending` and `provenance_not_signed` are the two
     * halves of "this site has no signature for the text it is serving". One
     * has an earlier signature of this article and published past it; the
     * other never signed it. Neither is a finding against the content, and a
     * single code covering both told readers an ordinary update had failed
     * verification.
     *
     * `provenance_not_current` is the remaining failure: a recorded check
     * found the content does not match a signature this site holds for it.
     * That is a finding, and it stays `changed`.
     *
     * @var array<string,array{state:string,retryable:bool}>
     */
    private const ERROR_CODE_MAP = [
        'media_not_signed'           => ['state' => 'not_present', 'retryable' => false],
        'media_delivery_mismatch'    => ['state' => 'changed', 'retryable' => false],
        'provenance_not_current'     => ['state' => 'changed', 'retryable' => false],
        'provenance_update_pending'  => ['state' => 'updated_unsigned', 'retryable' => false],
        'provenance_not_signed'      => ['state' => 'not_present', 'retryable' => false],
        'media_delivery_unavailable' => ['state' => 'unavailable', 'retryable' => true],
        'media_unreadable'           => ['state' => 'unavailable', 'retryable' => false],
        'signing_incomplete'         => ['state' => 'unavailable', 'retryable' => false],
        'public_media_checks_disabled' => ['state' => 'unavailable', 'retryable' => false],
        'file_too_large'             => ['state' => 'unavailable', 'retryable' => false],
        'verify_media_bad_response'  => ['state' => 'unavailable', 'retryable' => true],
        'rest_invalid_param'         => ['state' => 'unavailable', 'retryable' => false],
        'invalid_post'               => ['state' => 'unavailable', 'retryable' => false],
        'invalid_post_status'        => ['state' => 'unavailable', 'retryable' => false],
        'rate_limited'               => ['state' => 'unavailable', 'retryable' => true],
    ];

    /**
     * Client-error statuses that report a temporary condition rather than a
     * rejected request: request timeout, too early, too many requests. An
     * unrecognized error carrying one stays retryable like a 5xx. The reader
     * media cache reads the same list, so its outage lifetime and this Retry
     * rule cannot disagree.
     *
     * @var array<int,int>
     */
    private const TRANSIENT_HTTP_STATUSES = [408, 425, 429];

    /**
     * Whether an unrecognized failure's HTTP status reports a temporary
     * condition: a dead transport (0), a 5xx, or a transient 4xx.
     */
    public static function http_status_is_transient(int $http_status): bool
    {
        return 0 === $http_status
            || $http_status >= 500
            || in_array($http_status, self::TRANSIENT_HTTP_STATUSES, true);
    }

    /**
     * Every reader-visible refusal code this build maps to a verdict.
     *
     * Exposed so a gallery or a coverage check can enumerate the states a
     * reader can actually reach, rather than keeping its own list that quietly
     * falls behind this one.
     *
     * @return array<int,string>
     */
    public static function error_codes(): array
    {
        return array_keys(self::ERROR_CODE_MAP);
    }

    /**
     * Canonical presentation for one reader state.
     *
     * `glyph` is the reader's status mark. The article action keeps success and
     * in-progress states visually neutral; caution, failure, and absence states
     * may expose this mark without changing the action text. Unknown states fail
     * closed to `unavailable` rather than rendering a raw state token at a reader.
     *
     * @return array{state:string,shortLabel:string,detailLabel:string,tone:string,glyph:string,trusted:bool,showCheck:bool,legacyClass:string}
     */
    public static function presentation(string $state): array
    {
        $table = self::table();

        return $table[$state] ?? $table['unavailable'];
    }
    /**
     * Presentation for a normalized verdict, including the conservative
     * validity-only wording used by future-schema fallback answers.
     *
     * @param array<string,mixed>|null $verdict
     * @return array{state:string,shortLabel:string,detailLabel:string,tone:string,glyph:string,trusted:bool,showCheck:bool,legacyClass:string}
     */
    public static function presentation_for_verdict(?array $verdict): array
    {
        $state = null === $verdict ? 'unavailable' : (string) ($verdict['status'] ?? 'unavailable');
        $view = self::presentation($state);
        if ('unavailable' === $state && 'public_media_checks_disabled' === ($verdict['reason_code'] ?? '')) {
            $view['shortLabel'] = self::detail_copy($verdict);
        }
        if (true === ($verdict['fallback'] ?? false) && 'valid_untrusted' === $state) {
            $view['shortLabel'] = __('Valid signature', 'encypher-provenance');
            $view['detailLabel'] = self::detail_copy($verdict);
            $view['tone'] = 'info';
        }
        return $view;
    }


    /**
     * Pre-existing public CSS class for one state.
     *
     * `verified`, `signed`, `changed_after_signing`, and
     * `verification_unavailable` are published names that themes and customer
     * CSS already target, so they keep working. They are NOT a verdict oracle:
     * several states share one legacy class. `data-encypher-verdict` carries the
     * full enum alongside, and that is what tests and integrations read.
     */
    public static function legacy_class(string $state): string
    {
        return self::presentation($state)['legacyClass'];
    }

    /** Whether a state is one this build may render at all. */
    public static function is_known_state(string $state): bool
    {
        return in_array($state, self::STATES, true) || in_array($state, self::LOCAL_STATES, true);
    }

    /** Whether a state is a completed answer, as opposed to a view. */
    public static function is_terminal_state(string $state): bool
    {
        return in_array($state, self::STATES, true);
    }

    /**
     * Whether a state is a completed trusted-credential success.
     *
     * The single predicate every trusted-credential success metric must use.
     * It never licenses publisher, source, authorship, or content-truth claims.
     */
    public static function is_success_state(string $state): bool
    {
        return 'trusted' === $state;
    }

    /**
     * Read and validate the whole `reader_verdict` object off a payload.
     *
     * Accepts the four envelopes the plugin's own REST layer produces: the
     * verdict flat at the top level, under `data`, under `details` (the raw API
     * payload that normalize_media_verify_response() preserves), or under
     * `metadata`. Those are lookup locations for one object, not four
     * precedences.
     *
     * A version-1 known status uses the version-1 mapping. A future schema, or
     * an unknown status under version 1, uses only stable boolean facts and is
     * marked as a fallback. Missing, zero, and non-integral schema versions
     * remain unavailable. JSON numbers such as 2.0 are integral and match the
     * browser classifier.
     *
     * @param mixed $payload Decoded response body, or null on transport failure.
     * @return array{status:string,wire_status:string,provenance_present:bool,valid:bool,tampered:bool,revoked:bool,reason_code:string,signer_trust:string,trust_policy:string,trust_anchor:string,trust_validation_time:string,retryable:bool,fallback?:bool}|null
     */
    public static function verdict_from_payload($payload): ?array
    {
        $verdict = self::verdict_object_from_payload($payload);
        if (null === $verdict) {
            return null;
        }
        $version = $verdict['schema_version'] ?? null;
        $integral_float = is_float($version) && is_finite($version) && floor($version) === $version;
        if ((! is_int($version) && ! $integral_float) || $version < 1) {
            return null;
        }
        $wire_status = is_string($verdict['status'] ?? null) ? $verdict['status'] : '';
        if ($version > self::SCHEMA_VERSION || ! isset(self::WIRE_STATUS_MAP[$wire_status])) {
            return self::fallback_verdict($verdict);
        }

        $trust = is_string($verdict['signer_trust'] ?? null) ? $verdict['signer_trust'] : 'unknown';
        $reason_code = is_string($verdict['reason_code'] ?? null) ? $verdict['reason_code'] : '';
        // A withdrawn article signature is the publisher's own act, not a
        // finding against the content and not a credential problem.
        $state = self::is_retraction_reason($reason_code)
            ? 'retracted'
            : self::WIRE_STATUS_MAP[$wire_status];

        return [
            'status'                => $state,
            'wire_status'           => $wire_status,
            'provenance_present'    => true === ($verdict['provenance_present'] ?? false),
            'valid'                 => true === ($verdict['valid'] ?? false),
            'tampered'              => true === ($verdict['tampered'] ?? false),
            'revoked'               => true === ($verdict['revoked'] ?? false),
            'reason_code'           => $reason_code,
            'signer_trust'          => in_array($trust, self::SIGNER_TRUST_STATES, true) ? $trust : 'unknown',
            'trust_policy'          => is_string($verdict['trust_policy'] ?? null) ? $verdict['trust_policy'] : '',
            'trust_anchor'          => is_string($verdict['trust_anchor'] ?? null) ? $verdict['trust_anchor'] : '',
            'trust_validation_time' => is_string($verdict['trust_validation_time'] ?? null) ? $verdict['trust_validation_time'] : '',
            'retryable'             => true === ($verdict['retryable'] ?? false),
        ];
    }

    /**
     * The `reader_verdict` object as the API sent it, before normalization.
     *
     * Reader display turns a missing field into its safe default, which is
     * right for a badge and wrong for a decision that has to tell "the
     * verifier said false" apart from "the verifier said nothing". A caller
     * that needs that difference reads this and inspects the keys itself.
     *
     * Returns null for a missing verdict, an unimplemented schema version,
     * or a status outside the wire enum, so the envelope and version rules
     * stay in one place.
     *
     * @param mixed $payload Decoded response body, or null on transport failure.
     * @return array<string,mixed>|null
     */
    public static function raw_verdict_from_payload($payload): ?array
    {
        $verdict = self::verdict_object_from_payload($payload);
        if (null === $verdict) {
            return null;
        }

        // Raw consumers use version-1 meanings for security decisions. Future
        // answers are display fallbacks only and never enter those gates.
        $version = $verdict['schema_version'] ?? null;
        if (self::SCHEMA_VERSION !== $version) {
            return null;
        }

        $wire_status = is_string($verdict['status'] ?? null) ? $verdict['status'] : '';
        if (! isset(self::WIRE_STATUS_MAP[$wire_status])) {
            return null;
        }

        return $verdict;
    }

    /** @param mixed $payload @return array<string,mixed>|null */
    private static function verdict_object_from_payload($payload): ?array
    {
        if (! is_array($payload)) {
            return null;
        }
        foreach ([$payload, $payload['data'] ?? null, $payload['details'] ?? null, $payload['metadata'] ?? null] as $envelope) {
            if (is_array($envelope) && isset($envelope['reader_verdict']) && is_array($envelope['reader_verdict'])) {
                return $envelope['reader_verdict'];
            }
        }
        return null;
    }

    /**
     * Reduce an unknown answer using stable facts only.
     *
     * @param array<string,mixed> $verdict
     * @return array<string,mixed>
     */
    private static function fallback_verdict(array $verdict): array
    {
        $revoked = true === ($verdict['revoked'] ?? null);
        $tampered = true === ($verdict['tampered'] ?? null);
        $not_present = false === ($verdict['provenance_present'] ?? null);
        $valid = true === ($verdict['valid'] ?? null);
        $not_tampered = false === ($verdict['tampered'] ?? null);
        $reason_code = is_string($verdict['reason_code'] ?? null) ? $verdict['reason_code'] : '';

        if ($revoked && self::is_retraction_reason($reason_code)) {
            $state = 'retracted';
        } elseif ($revoked || $tampered) {
            $state = 'changed';
        } elseif ($not_present) {
            $state = 'not_present';
        } elseif ($valid && $not_tampered) {
            $state = 'valid_untrusted';
        } else {
            $state = 'unavailable';
        }

        return [
            'status' => $state,
            'wire_status' => $revoked ? 'revoked' : '',
            'provenance_present' => true === ($verdict['provenance_present'] ?? null),
            'valid' => $valid,
            'tampered' => $tampered,
            'revoked' => $revoked,
            'reason_code' => $revoked && self::is_retraction_reason($reason_code) ? self::RETRACTION_REASON_CODE : '',
            'signer_trust' => 'unknown',
            'trust_policy' => '',
            'trust_anchor' => '',
            'trust_validation_time' => '',
            'retryable' => false,
            'fallback' => true,
        ];
    }

    /**
     * The terminal state for a payload, falling closed to `unavailable`.
     *
     * @param mixed $payload Decoded response body, or null on transport failure.
     */
    public static function state_from_payload($payload): string
    {
        $verdict = self::verdict_from_payload($payload);

        return null === $verdict ? 'unavailable' : $verdict['status'];
    }

    /**
     * Build a verdict from one of this plugin's own reader-visible REST errors.
     *
     * A local refusal is a fact about our own request handling, not a guess at a
     * verification result, so mapping it here does not reintroduce a second
     * precedence. An unrecognized code with a dead transport, a 5xx, or one of
     * the transient statuses 408, 425 and 429 is treated as a retryable outage;
     * any other unrecognized 4xx is a non-retryable outage, because repeating a
     * request the server already rejected returns the same answer.
     *
     * @param array<string,mixed> $error_data REST error data. Only explicit
     *                                       retryable=false may restrict Retry.
     * @return array{status:string,wire_status:string,provenance_present:bool,valid:bool,tampered:bool,revoked:bool,reason_code:string,signer_trust:string,trust_policy:string,trust_anchor:string,trust_validation_time:string,retryable:bool}
     */
    public static function verdict_from_error(string $error_code, int $http_status = 0, array $error_data = []): array
    {
        $mapped = self::ERROR_CODE_MAP[$error_code] ?? null;
        if (null === $mapped) {
            $mapped = [
                'state'     => 'unavailable',
                'retryable' => self::http_status_is_transient($http_status),
            ];
        }

        return [
            'status'                => $mapped['state'],
            'wire_status'           => '',
            'provenance_present'    => false,
            'valid'                 => false,
            'tampered'              => false,
            'revoked'               => false,
            'reason_code'           => $error_code,
            'signer_trust'          => 'unknown',
            'trust_policy'          => '',
            'trust_anchor'          => '',
            'trust_validation_time' => '',
            'retryable'             => $mapped['retryable'] && false !== ($error_data['retryable'] ?? null),
        ];
    }

    /**
     * Whether the reader may be offered a Retry control.
     *
     * Retry is offered ONLY for `unavailable`, and only when the failure is
     * actually retryable. A settled answer is not retried: a Retry button beside
     * "changed after signing" or "no provenance record" tells the reader the
     * answer is provisional, and re-running returns the same verdict. A null
     * verdict is retryable only when the transport itself died; a response that
     * arrived and was unreadable returns the same unreadable response next time.
     *
     * @param array<string,mixed>|null $verdict Output of verdict_from_payload().
     */
    public static function retry_allowed(?array $verdict, bool $transport_failed): bool
    {
        if (null === $verdict) {
            return $transport_failed;
        }
        if ('unavailable' !== ($verdict['status'] ?? '')) {
            return false;
        }

        return ! empty($verdict['retryable']);
    }

    /**
     * The reader explanation for a settled verdict, or an empty string when
     * the trusted-success headline is complete on its own.
     *
     * The state fixes the headline; a reason refines the explanation so it
     * never contradicts the evidence. Two invariants are enforced here:
     *
     * 1. Only `not_present` may state that no provenance record exists. Saying
     *    "no verification claim has been made" on a delivery outage told readers
     *    the publisher had signed nothing while the publisher was looking at the
     *    manifest in the admin screen. Every `unavailable` sentence describes the
     *    CHECK failing, and the delivery-outage sentence affirms the record.
     * 2. `changed` distinguishes an edit from a failed validation, a revoked
     *    credential, and a transformed rendition. All four are non-trusted, and
     *    none of them is the others.
     *
     * @param array<string,mixed>|null $verdict Output of verdict_from_payload()
     *                                          or verdict_from_error().
     */
    public static function detail_copy(?array $verdict): string
    {
        $state = null === $verdict ? 'unavailable' : (string) ($verdict['status'] ?? 'unavailable');
        $reasons = self::reason_copy();
        $reason_key = null === $verdict ? '' : strtolower((string) ($verdict['reason_code'] ?? ''));
        $wire = null === $verdict ? '' : (string) ($verdict['wire_status'] ?? '');
        if (true === ($verdict['fallback'] ?? false) && 'valid_untrusted' === $state) {
            return __('The signature is valid. This version of the plugin cannot show every detail of Encypher\'s answer.', 'encypher-provenance');
        }

        if ('' !== $reason_key && isset($reasons[$reason_key])) {
            return $reasons[$reason_key];
        }
        // A retraction shares the wire status `revoked` with a revoked
        // credential. Falling through to the wire sentence would tell a reader
        // the credential was revoked, which is a different fact.
        if ('' !== $wire && 'retracted' !== $state && isset($reasons['wire:' . $wire])) {
            return $reasons['wire:' . $wire];
        }

        return self::presentation($state)['detailLabel'];
    }

    /**
     * Reason-specific reader sentences, keyed by lowercased reason code and by
     * `wire:<status>` for the wire statuses that need their own words.
     *
     * Localized to the browser alongside the state table so PHP-rendered and
     * JS-rendered dialogs cannot drift.
     *
     * @return array<string,string>
     */
    public static function reason_copy(): array
    {
        return [
            'fallback:valid' => __('The signature is valid. This version of the plugin cannot show every detail of Encypher\'s answer.', 'encypher-provenance'),
            'fallback:valid_title' => __('Valid signature', 'encypher-provenance'),
            // Delivery outage. The record exists; the fetch did not. Never
            // phrase this as an absent claim.
            'media_delivery_unavailable' => __('This file has a verification record. The published file could not be fetched.', 'encypher-provenance'),
            // Transformed rendition: fail closed. A resize, crop, re-encode, or
            // format negotiation breaks the hard binding, so the claim cannot
            // vouch for the delivered bytes.
            'provenance_not_current' => __('This content does not match the signed version.', 'encypher-provenance'),
            'media_delivery_mismatch' => __('The published file does not match the signed original, so its verification record does not cover these delivered bytes.', 'encypher-provenance'),
            // The publisher's own publishing order, stated plainly. No
            // accusation, and no claim that the earlier record is gone.
            'provenance_update_pending' => __('This article was updated after it was signed. The update has not been signed yet.', 'encypher-provenance'),
            'provenance_not_signed' => __('No verification record was found for this article.', 'encypher-provenance'),
            'media_not_signed' => __('No verification record was found for this file.', 'encypher-provenance'),
            'media_unreadable' => __('This file could not be read.', 'encypher-provenance'),
            'signing_incomplete' => __('The saved record does not cover every item in this content.', 'encypher-provenance'),
            'public_media_checks_disabled' => __('Public media checks are switched off for this site. A site administrator can enable them under Encypher > Settings > Images and media > Allow public media checks.', 'encypher-provenance'),
            'file_too_large' => __('This file exceeds the verification size limit.', 'encypher-provenance'),
            'rate_limited' => __('Too many checks have run just now. Try again in a moment.', 'encypher-provenance'),
            'verify_media_bad_response' => __('The verification service returned an unreadable response.', 'encypher-provenance'),
            // Completed rejections that are not edits. The credential sentence
            // is reached only when the reason code is not a retraction: a
            // withdrawn article carries its own state and its own sentence.
            'wire:invalid' => __('The verification record failed its checks.', 'encypher-provenance'),
            'wire:revoked' => __('The signing credential has been revoked.', 'encypher-provenance'),
            // The publisher withdrew this article. Stated as the publisher's
            // act, with no claim that the content failed a check.
            'doc_revoked' => __('The publisher withdrew the signature for this article.', 'encypher-provenance'),
        ];
    }

    /**
     * Whether a post carries a text provenance record at all.
     *
     * Deliberately NOT a currentness check. Currentness answers "may we serve
     * the stored signed bytes as this post's content" and gates marker
     * injection. It must not gate whether a reader is offered a provenance
     * control: a post edited after signing still carries a record, and hiding
     * its badge suppressed the one state a reader most needs, `changed`, before
     * any check could report it. The live check decides every terminal state;
     * this predicate only decides whether there is anything to check.
     */
    public static function post_carries_text_provenance(int $post_id): bool
    {
        if ($post_id <= 0) {
            return false;
        }
        // A signing run still in flight has committed nothing yet, so there is
        // no record to offer a reader a control for.
        if ('' !== (string) get_post_meta($post_id, '_encypher_provenance_generation_pending', true)) {
            return false;
        }
        if (! get_post_meta($post_id, '_encypher_marked', true)) {
            return false;
        }
        $signed_text = get_post_meta($post_id, '_encypher_signed_text', true);

        return is_string($signed_text) && '' !== $signed_text;
    }


    /**
     * The presentation payload localized to reader JavaScript, so PHP and the
     * browser render the same words and the same glyph from the same table.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function localized_table(): array
    {
        return self::table();
    }

    /**
     * Translated labels for the named actor and the claim signer.
     *
     * The named actor is an editorial assertion. The signer is the credential
     * that signed the claim. They remain separate even when their names match.
     * A verified identity label requires explicit identity evidence; accepting
     * a signing credential does not supply it.
     *
     * `signedByLabel` names the signer plainly, and only the reader dialog
     * uses it, only when the verifier accepted the signing credential. Any
     * other credential result keeps the asserted-signer label, because the
     * name in an unaccepted credential is the signer's own claim.
     *
     * @return array<string,mixed>
     */
    public static function localized_identity_table(): array
    {
        return [
            'technicalHeading'   => __('Technical details', 'encypher-provenance'),
            'whatCheckedHeading' => __('Verification details', 'encypher-provenance'),
            'undisclosedName'    => __('Identity not disclosed', 'encypher-provenance'),
            'signedByLabel'      => __('Signed by', 'encypher-provenance'),
            'actorLabel'         => __('Claimed identity', 'encypher-provenance'),
            'actorTrust'         => [
                'trusted' => [
                    'nameLabel'  => __('Verified identity', 'encypher-provenance'),
                    'trustLabel' => __('Identity credential', 'encypher-provenance'),
                    'trustValue' => __('Verified', 'encypher-provenance'),
                    'tone'       => 'positive',
                ],
                'untrusted' => [
                    'nameLabel'  => __('Claimed identity', 'encypher-provenance'),
                    'trustLabel' => __('Identity credential', 'encypher-provenance'),
                    'trustValue' => __('Not verified', 'encypher-provenance'),
                    'tone'       => 'caution',
                ],
                'unknown' => [
                    'nameLabel'  => __('Claimed identity', 'encypher-provenance'),
                    'trustLabel' => __('Identity credential', 'encypher-provenance'),
                    'trustValue' => __('No verification result', 'encypher-provenance'),
                    'tone'       => 'neutral',
                ],
            ],
            'anchorLabel'        => __('Trust anchor', 'encypher-provenance'),
            'policyLabel'        => __('Trust policy', 'encypher-provenance'),
            'reasonLabel'        => __('Reason code', 'encypher-provenance'),
            'signerTrust'        => [
                'trusted' => [
                    'nameLabel'  => __('Asserted signer', 'encypher-provenance'),
                    'trustLabel' => __('Signing credential', 'encypher-provenance'),
                    'trustValue' => __('Accepted under the verifier policy', 'encypher-provenance'),
                    'tone'       => 'positive',
                ],
                'untrusted' => [
                    'nameLabel'  => __('Asserted signer', 'encypher-provenance'),
                    'trustLabel' => __('Signing credential', 'encypher-provenance'),
                    'trustValue' => __('Not accepted under the verifier policy', 'encypher-provenance'),
                    'tone'       => 'caution',
                ],
                'unknown' => [
                    'nameLabel'  => __('Asserted signer', 'encypher-provenance'),
                    'trustLabel' => __('Signing credential', 'encypher-provenance'),
                    'trustValue' => __('No policy result available', 'encypher-provenance'),
                    'tone'       => 'neutral',
                ],
            ],
            'checks'             => [
                'signatureLabel'      => __('Signature', 'encypher-provenance'),
                'contentMatchLabel'   => __('Content match', 'encypher-provenance'),
                'credentialLabel'     => __('Credential policy check', 'encypher-provenance'),
                'validSignature'      => __('Valid', 'encypher-provenance'),
                'invalidSignature'    => __('Invalid', 'encypher-provenance'),
                'signatureUnknown'    => __('Not established', 'encypher-provenance'),
                'noRecord'            => __('No record', 'encypher-provenance'),
                'checkIncomplete'     => __('Check not completed', 'encypher-provenance'),
                'contentMatches'      => __('Matches the signed version', 'encypher-provenance'),
                'contentMatchesExcerpt' => __('The passage checked matches the signed article', 'encypher-provenance'),
                'contentUnconfirmed'  => __('Wording not confirmed against the signed article', 'encypher-provenance'),
                'contentChanged'      => __('Does not match the signed version', 'encypher-provenance'),
                'credentialAccepted' => __('Accepted under the verifier policy', 'encypher-provenance'),
                'credentialRejected' => __('Not accepted under the verifier policy', 'encypher-provenance'),
                'credentialUnknown'  => __('No policy result available', 'encypher-provenance'),
            ],
        ];
    }

    /**
     * Stable action, result, target-title, media, and dialog-scope copy for
     * reader controls.
     *
     * The action does not turn into a verdict after a check. The result is a
     * separate value from presentation(), while the title names the target and
     * scope gives assistive technology its exact verification context.
     *
     * @return array<string,string>
     */
    public static function localized_ui_table(): array
    {
        return [
            'entryLabel'          => __('About this article', 'encypher-provenance'),
            /* translators: %s: title of the article section. */
            'sectionEntry'        => __('About section "%s"', 'encypher-provenance'),
            'sectionEntryGeneric' => __('About this section', 'encypher-provenance'),
            'articleScope'        => __('Scope: this article', 'encypher-provenance'),
            /* translators: %s: title of the article section being checked. */
            'sectionScope'        => __('Scope: section "%s"', 'encypher-provenance'),
            'sectionScopeGeneric' => __('Scope: this section', 'encypher-provenance'),
            'pageScope'           => __('Scope: the part of this article on this page', 'encypher-provenance'),
            'imageEntry'          => __('About this image', 'encypher-provenance'),
            'audioEntry'          => __('About this audio', 'encypher-provenance'),
            'videoEntry'          => __('About this video', 'encypher-provenance'),
            'imageScope'          => __('Scope: this image', 'encypher-provenance'),
            'audioScope'          => __('Scope: this audio', 'encypher-provenance'),
            'videoScope'          => __('Scope: this video', 'encypher-provenance'),
        ];
    }

    /**
     * @return array<string,array{state:string,shortLabel:string,detailLabel:string,tone:string,glyph:string,trusted:bool,showCheck:bool,legacyClass:string}>
     */
    private static function table(): array
    {
        return [
            'trusted' => [
                'state'       => 'trusted',
                'shortLabel'  => __('Matches the signed version', 'encypher-provenance'),
                'detailLabel' => '',
                'tone'        => 'positive',
                'glyph'       => 'check',
                'trusted'     => true,
                'showCheck'   => true,
                'legacyClass' => 'verified',
            ],
            'valid_untrusted' => [
                'state'       => 'valid_untrusted',
                'shortLabel'  => __('Matches the signed version (credential not accepted)', 'encypher-provenance'),
                'detailLabel' => __('The signing credential did not meet the verifier trust policy.', 'encypher-provenance'),
                'tone'        => 'caution',
                'glyph'       => 'caution',
                'trusted'     => false,
                'showCheck'   => false,
                // Deliberately NOT the `verified` class: existing theme CSS
                // paints that green, and this signer was not accepted.
                'legacyClass' => 'signed',
            ],
            'excerpt_verified' => [
                'state'       => 'excerpt_verified',
                'shortLabel'  => __('This passage matches the signed article', 'encypher-provenance'),
                'detailLabel' => __('The text checked here matches the article as it was signed. The rest of that article was not part of this check.', 'encypher-provenance'),
                'tone'        => 'info',
                // Its own mark, never the check: the check answers a question
                // about the whole article, and this answer covers a passage of
                // it.
                'glyph'       => 'excerpt',
                'trusted'     => false,
                'showCheck'   => false,
                'legacyClass' => 'signed',
            ],
            'excerpt_unconfirmed' => [
                'state'       => 'excerpt_unconfirmed',
                'shortLabel'  => __('Signed marker found, wording not confirmed', 'encypher-provenance'),
                'detailLabel' => __('This text carries a marker copied from a signed article, but its words could not be checked against that article. It may be a shortened quote, an edited quote, or different text with the marker attached.', 'encypher-provenance'),
                'tone'        => 'caution',
                // Its own mark: the credential caution answers a question
                // about the signer, and this one about the wording.
                'glyph'       => 'unconfirmed',
                'trusted'     => false,
                'showCheck'   => false,
                // Claims neither a match (`signed`) nor a change
                // (`changed_after_signing`): the words were not checked.
                'legacyClass' => 'verification_unavailable',
            ],
            'changed' => [
                'state'       => 'changed',
                'shortLabel'  => __('Verification failed', 'encypher-provenance'),
                'detailLabel' => __('The delivered content does not match the signed version.', 'encypher-provenance'),
                'tone'        => 'warning',
                'glyph'       => 'changed',
                'trusted'     => false,
                'showCheck'   => false,
                'legacyClass' => 'changed_after_signing',
            ],
            'updated_unsigned' => [
                'state'       => 'updated_unsigned',
                'shortLabel'  => __('Updated since it was signed', 'encypher-provenance'),
                'detailLabel' => __('This article was updated after it was signed. The update has not been signed yet.', 'encypher-provenance'),
                'tone'        => 'info',
                'glyph'       => 'record',
                'trusted'     => false,
                'showCheck'   => false,
                // The record-bearing neutral class, not `changed_after_signing`:
                // theme CSS paints that one as a failure, and this is not one.
                'legacyClass' => 'signed',
            ],
            'retracted' => [
                'state'       => 'retracted',
                'shortLabel'  => __('Retracted by the publisher', 'encypher-provenance'),
                'detailLabel' => __('The publisher withdrew the signature for this article.', 'encypher-provenance'),
                'tone'        => 'caution',
                // Its own mark: the credential caution answers a question
                // about the signer, and this answers one about the article.
                'glyph'       => 'retracted',
                'trusted'     => false,
                'showCheck'   => false,
                // The record-bearing class. `changed_after_signing` is painted
                // as a failed check by theme CSS, and a publisher withdrawing
                // its own article is not one.
                'legacyClass' => 'signed',
            ],
            'unavailable' => [
                'state'       => 'unavailable',
                'shortLabel'  => __('Could not check right now', 'encypher-provenance'),
                'detailLabel' => __('The check could not be completed right now.', 'encypher-provenance'),
                'tone'        => 'neutral',
                'glyph'       => 'unknown',
                'trusted'     => false,
                'showCheck'   => false,
                'legacyClass' => 'verification_unavailable',
            ],
            'not_present' => [
                'state'       => 'not_present',
                'shortLabel'  => __('No verification record', 'encypher-provenance'),
                'detailLabel' => __('No verification record was found.', 'encypher-provenance'),
                'tone'        => 'neutral',
                'glyph'       => 'absent',
                'trusted'     => false,
                'showCheck'   => false,
                'legacyClass' => 'verification_unavailable',
            ],
            'checking' => [
                'state'       => 'checking',
                'shortLabel'  => __('Checking...', 'encypher-provenance'),
                'detailLabel' => __('Checking this content against its signed version.', 'encypher-provenance'),
                'tone'        => 'neutral',
                'glyph'       => 'checking',
                'trusted'     => false,
                'showCheck'   => false,
                'legacyClass' => 'signed',
            ],
            'signed_unchecked' => [
                'state'       => 'signed_unchecked',
                'shortLabel'  => __('Not checked', 'encypher-provenance'),
                'detailLabel' => __('This content has a verification record. Open the details to check it now.', 'encypher-provenance'),
                'tone'        => 'info',
                'glyph'       => 'record',
                'trusted'     => false,
                'showCheck'   => false,
                'legacyClass' => 'signed',
            ],
        ];
    }
}

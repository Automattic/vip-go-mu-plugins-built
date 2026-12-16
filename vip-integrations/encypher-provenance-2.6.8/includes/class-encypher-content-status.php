<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Canonical operator status for post provenance and publication assurance.
 *
 * Provenance answers whether the candidate bytes are signed. Publication
 * assurance answers whether the expected signed generation is publicly live
 * or intentionally operator-only. They stay separate so a stale Signed or
 * Verified fact cannot hide failed delivery.
 */
final class ContentStatus
{
    /**
     * Recorded `_encypher_provenance_status` values, grouped by meaning.
     *
     * These are the exact strings this plugin writes to the meta key, and
     * they are the only place the groups are named. Anything that has to
     * decide "is this signed" or "does this owe a signature" - the authoring
     * state below, the archive estimate, the archive sweep - reads these,
     * so a status the signer starts writing can never mean one thing to the
     * editor screen and another to the archive.
     */
    public const SIGNED_STATUSES = ['c2pa_protected', 'signed'];

    /** Signed, and a later check confirmed the signature against the bytes. */
    public const VERIFIED_STATUSES = ['c2pa_verified', 'verified'];

    /** A signing run that ended without a signature covering the content. */
    public const FAILED_STATUSES = [
        'signing_failed',
        'media_signing_failed',
        'embedding_failed',
        'verification_failed',
        'tampered',
        'signing_stalled',
    ];

    /** Signed once, and the signed content changed after that signature. */
    public const EDITED_STATUSES = ['modified'];

    /**
     * Signed, and the publisher then withdrew that signature.
     *
     * A retraction is a deliberate act, so it is not a failure and it is not
     * work owed. Nothing automatic signs a retracted article again: the
     * archive sweep passes over it, and a save that changes nothing does not
     * queue it. Only an editor asking for it - by publishing an edit, or by
     * signing the article again on purpose - starts a new signature.
     */
    public const REVOKED_STATUSES = ['revoked'];

    /** Whether the publisher has withdrawn this article's signature. */
    public static function is_revoked(string $provenance_status): bool
    {
        return in_array(trim($provenance_status), self::REVOKED_STATUSES, true);
    }

    /**
     * Error codes whose refusal describes the article or this site rather
     * than a passing outage.
     *
     * These describe returned bytes, service limits or missing publication
     * authority. Another identical attempt cannot change the answer.
     * A production run signed one refused article four times, once per retry.
     * One list, read by the admin resolver that hides the Retry, by the
     * signing route that refuses one, and by the automatic retry schedule.
     */
    public const TERMINAL_FAILURE_CODES = [
        'c2pa_compliance_violation',
        'c2pa_embed_persist_failed',
        'fragment_pointers_cap_exceeded',
        'publication_update_unrecorded',
        'watermark_continuity_proof_unavailable',
        'watermark_continuity_unsupported_variant',
        'watermark_continuity_proof_invalid',
        'watermark_continuity_upgrade_required',
    ];

    /** Whether another identical signing attempt is refused the same way. */
    public static function failure_is_terminal(string $error_code): bool
    {
        return in_array(strtolower(trim($error_code)), self::TERMINAL_FAILURE_CODES, true);
    }

    /** A signing run this site started and has not finished. */
    public const IN_PROGRESS_STATUSES = ['signing'];

    /**
     * Recorded statuses that mean the content owes a signature it does not
     * have: a run that failed, or signed content that changed since.
     *
     * @return list<string>
     */
    public static function statuses_owing_signature(): array
    {
        return array_merge(self::FAILED_STATUSES, self::EDITED_STATUSES);
    }

    /** Whether one recorded status means the content owes a signature. */
    public static function owes_signature(string $provenance_status): bool
    {
        return in_array(trim($provenance_status), self::statuses_owing_signature(), true);
    }

    /**
     * Resolve stored provenance facts to the six authoring states.
     *
     * The optional assurance input is the stored publication-assurance state
     * or its state string. It exists to preserve the original four-argument
     * API while making the operator-facing aggregate fail closed.
     *
     * @param mixed $last_sign_error      Raw or normalized signing error.
     * @param mixed $publication_assurance Raw assurance state or state array.
     */
    public static function resolve(
        string $provenance_status,
        bool $generation_pending,
        bool $signing_in_progress,
        $last_sign_error,
        $publication_assurance = null
    ): string {
        if ($generation_pending || $signing_in_progress) {
            return 'signing';
        }

        // A withdrawn signature is what the publisher meant to happen, and it
        // is the last word on this article until somebody signs it again on
        // purpose. It is read before any failure, so a stale failed word left
        // by an earlier run cannot present a retraction as a broken signature
        // with a Retry beside it.
        if (self::is_revoked($provenance_status)) {
            return 'retracted';
        }

        // Publication or reader-check failures must not rewrite a known
        // signing fact. The conservative display state below still exposes
        // the blocker, while provenance_state remains about signed bytes.
        if (
            self::assurance_failed($publication_assurance)
            && in_array($provenance_status, self::VERIFIED_STATUSES, true)
        ) {
            return 'verified';
        }
        if (
            self::assurance_failed($publication_assurance)
            && in_array($provenance_status, self::SIGNED_STATUSES, true)
        ) {
            return 'signed';
        }

        if (
            ! empty($last_sign_error)
            || in_array($provenance_status, self::FAILED_STATUSES, true)
        ) {
            return 'needs_attention';
        }

        // A run that has not finished. The in-flight markers above catch the
        // attempt while it is running; this catches the gap between attempts,
        // when the queue is holding a retryable refusal and will ask again.
        // Without it a waiting article reads as never signed, which is the
        // same lie as reading it as failed, told the other way round.
        if (in_array($provenance_status, self::IN_PROGRESS_STATUSES, true)) {
            return 'signing';
        }

        if (in_array($provenance_status, self::VERIFIED_STATUSES, true)) {
            return 'verified';
        }

        if (in_array($provenance_status, self::SIGNED_STATUSES, true)) {
            return 'signed';
        }

        if (in_array($provenance_status, self::EDITED_STATUSES, true)) {
            return 'edited';
        }

        return 'not_signed';
    }

    /**
     * Stored publication-assurance states that record a terminal delivery
     * failure. assurance_state() maps them to failed, and the admin coverage
     * queries match them, so a failure means the same thing everywhere.
     */
    public const FAILED_ASSURANCE_STATES = [
        'signing_failed',
        'public_delivery_failed',
        'live_verification_failed',
        'delivery_failed',
        'publication_failed',
    ];

    /**
     * The one mapping from a stored assurance state to the canonical enum:
     * unknown | held | live_unverified | live_verified | operator_only |
     * bypassed | failed | cancelled | superseded.
     *
     * The publication side is normalized without collapsing it into
     * provenance. An unrecognized value stays unknown rather than being read
     * as successful delivery. A version released without signing is
     * bypassed: public, and never signed or verified. live_unverified means
     * a signed record waiting for its public check, which an unsigned
     * release never is.
     *
     * @param mixed $publication_assurance Raw assurance state or state array.
     */
    public static function assurance_state($publication_assurance): string
    {
        $state = is_array($publication_assurance)
            ? (string) ($publication_assurance['state'] ?? '')
            : (is_string($publication_assurance) ? $publication_assurance : '');

        if (in_array($state, self::FAILED_ASSURANCE_STATES, true)) {
            return 'failed';
        }
        if (in_array($state, ['preparing', 'preparing_update', 'signed_scheduled', 'held', 'signing'], true)) {
            return 'held';
        }
        if (in_array($state, ['live_verified', 'verified_live'], true)) {
            return 'live_verified';
        }
        if ('signed_operator_only' === $state) {
            return 'operator_only';
        }
        if (in_array($state, ['emergency_unsigned', 'published_without_protection'], true)) {
            return 'bypassed';
        }
        if (
            in_array(
                $state,
                ['published_pending_live_verification', 'released', 'published', 'live_check_pending'],
                true
            )
        ) {
            return 'live_unverified';
        }
        if (in_array($state, ['cancelled', 'cancelled_restored_public', 'cancelled_restored_draft'], true)) {
            return 'cancelled';
        }
        if ('superseded' === $state) {
            return 'superseded';
        }

        return 'unknown';
    }

    /**
     * Whether publication assurance carries a terminal delivery failure.
     *
     * @param mixed $publication_assurance Raw assurance state or state array.
     */
    public static function assurance_failed($publication_assurance): bool
    {
        return 'failed' === self::assurance_state($publication_assurance);
    }

    /**
     * The post meta keys the operator status reads, in the one order every
     * reader and the coverage projection use.
     *
     * @var list<string>
     */
    public const SOURCE_KEYS = [
        '_encypher_provenance_status',
        '_encypher_provenance_generation_pending',
        '_encypher_signing_in_progress',
        '_encypher_last_sign_error',
        '_encypher_provenance_last_signed',
        '_encypher_publication_assurance',
    ];

    /** The display state when no rule below applies. */
    public const DEFAULT_DISPLAY_STATE = 'not_signed';

    /**
     * The display precedence, first match wins.
     *
     * Every rule names one fact. `status` and `assurance` match the exact
     * stored string, `trim_status` the trimmed one, as resolve() does.
     * `active` is pending work or a fresh lease, `stale` a lease past its
     * deadline or one that cannot be read, and `current_error` a recorded
     * error that no later signature supersedes. details_for_post() reads
     * this list in PHP and the coverage projection compiles the same list
     * to SQL, so the two cannot drift.
     *
     * @return list<array{fact:string,state:string,in?:list<string>}>
     */
    public static function display_rules(): array
    {
        return [
            ['fact' => 'active', 'state' => 'signing'],
            ['fact' => 'trim_status', 'in' => self::REVOKED_STATUSES, 'state' => 'retracted'],
            ['fact' => 'stale', 'state' => 'needs_attention'],
            ['fact' => 'status', 'in' => self::FAILED_STATUSES, 'state' => 'needs_attention'],
            ['fact' => 'assurance', 'in' => self::FAILED_ASSURANCE_STATES, 'state' => 'needs_attention'],
            ['fact' => 'current_error', 'state' => 'needs_attention'],
            ['fact' => 'status', 'in' => self::IN_PROGRESS_STATUSES, 'state' => 'signing'],
            ['fact' => 'status', 'in' => self::VERIFIED_STATUSES, 'state' => 'verified'],
            ['fact' => 'status', 'in' => self::SIGNED_STATUSES, 'state' => 'signed'],
            ['fact' => 'status', 'in' => self::EDITED_STATUSES, 'state' => 'edited'],
        ];
    }

    /**
     * Normalize the six decoded source values into the facts the status
     * rules read. Pure: no database, no clock, and no cast of an array or
     * object, so a decoded value can never run a magic method here.
     *
     * `supported` is false when a value has a shape these rules were never
     * written for (an array status, an object error time). The per-post
     * reading still answers, as it always has, with the string PHP would
     * have produced for an array and an empty string for an object; the
     * coverage projection records such a post as unknown.
     *
     * Timestamps keep their existing reading in `*_at`. `*_token` is the
     * stable form: a canonical integer, `n` when the value cannot be read,
     * or `u` when the reading depends on the day it is evaluated.
     *
     * @param array<string,mixed> $values Decoded values keyed by SOURCE_KEYS.
     * @return array<string,mixed>
     */
    public static function facts(array $values): array
    {
        $supported = true;
        $status = self::scalar_text($values['_encypher_provenance_status'] ?? '', $supported);
        $pending = self::scalar_text($values['_encypher_provenance_generation_pending'] ?? '', $supported);
        $error = $values['_encypher_last_sign_error'] ?? '';
        $assurance = $values['_encypher_publication_assurance'] ?? '';
        $assurance = is_array($assurance) ? $assurance : [];
        $assurance_state = self::scalar_text($assurance['state'] ?? '', $supported);
        $signed = self::timestamp($values['_encypher_provenance_last_signed'] ?? '', $supported);
        $error_time = is_array($error) && isset($error['time'])
            ? self::timestamp($error['time'], $supported)
            : ['at' => false, 'token' => 'n'];

        return [
            'supported' => $supported,
            'status' => $status,
            'pending' => '' !== $pending,
            'lease' => $values['_encypher_signing_in_progress'] ?? '',
            'error' => $error,
            'error_present' => ! empty($error),
            'signed_at' => $signed['at'],
            'signed_token' => $signed['token'],
            'error_at' => $error_time['at'],
            'error_token' => $error_time['token'],
            'assurance' => $assurance,
            'assurance_state' => $assurance_state,
        ];
    }

    /**
     * The lease as a stable fact: `n` for no work, `i` for a lease that
     * cannot be read (always stale), `v` with its heartbeat otherwise.
     *
     * @param mixed $lease Decoded lease value.
     * @return array{kind:string,heartbeat:?int}
     */
    public static function lease_fact($lease): array
    {
        if (empty($lease)) {
            return ['kind' => 'n', 'heartbeat' => null];
        }
        $heartbeat = SigningStatus::heartbeat_at($lease);

        return null === $heartbeat
            ? ['kind' => 'i', 'heartbeat' => null]
            : ['kind' => 'v', 'heartbeat' => $heartbeat];
    }

    /**
     * Apply the status rules to facts() at one instant.
     *
     * @param array<string,mixed> $facts
     * @return array{display_state:string,provenance_state:string,signing_state:string,assurance_state:string,assurance:array<string,mixed>}
     */
    public static function evaluate(array $facts, int $now): array
    {
        $lease = $facts['lease'];
        $stalled = ! empty($lease) && SigningStatus::flag_is_stale($lease, $now);
        $signing_active = ! empty($lease) && ! $stalled;
        $generation_pending = (bool) $facts['pending'];
        $provenance_status = (string) $facts['status'];
        $internal_assurance = (string) $facts['assurance_state'];
        $assurance = ['state' => $internal_assurance];
        $last_error = $stalled ?: $facts['error'];
        if (! $stalled && self::error_superseded($facts)) {
            $last_error = false;
        }
        $provenance_state = self::resolve(
            $provenance_status,
            $generation_pending,
            $signing_active,
            $last_error,
            $assurance
        );
        $reader_check_failure = in_array(
            $internal_assurance,
            ['public_delivery_failed', 'live_verification_failed'],
            true
        );
        if ($generation_pending || $signing_active) {
            $signing_state = 'signing';
        } elseif ('retracted' === $provenance_state) {
            // The publisher withdrew this signature. A failure recorded before
            // that does not make the retraction a broken signing run.
            $signing_state = 'retracted';
        } elseif (
            'signing_failed' === $internal_assurance
            || 'needs_attention' === $provenance_state
            || (! empty($last_error) && ! $reader_check_failure)
        ) {
            $signing_state = 'failed';
        } else {
            $signing_state = $provenance_state;
        }

        return [
            'display_state' => self::display_state($facts, $now),
            'provenance_state' => $provenance_state,
            'signing_state' => $signing_state,
            'assurance_state' => self::assurance_state($assurance),
            'assurance' => $facts['assurance'],
        ];
    }

    /**
     * Return signing, publication assurance, and the conservative aggregate
     * without allowing one dimension to overwrite another.
     *
     * @return array{display_state:string,provenance_state:string,signing_state:string,assurance_state:string,assurance:array<string,mixed>}
     */
    public static function details_for_post(int $post_id): array
    {
        $values = [];
        foreach (self::SOURCE_KEYS as $key) {
            $values[$key] = get_post_meta($post_id, $key, true);
        }

        return self::evaluate(self::facts($values), time());
    }

    /** The first display rule that holds, or the default. */
    private static function display_state(array $facts, int $now): string
    {
        foreach (self::display_rules() as $rule) {
            if (self::rule_holds($rule, $facts, $now)) {
                return $rule['state'];
            }
        }

        return self::DEFAULT_DISPLAY_STATE;
    }

    /** @param array{fact:string,state:string,in?:list<string>} $rule */
    private static function rule_holds(array $rule, array $facts, int $now): bool
    {
        $lease = $facts['lease'];
        switch ($rule['fact']) {
            case 'active':
                return ! empty($facts['pending'])
                    || (! empty($lease) && ! SigningStatus::flag_is_stale($lease, $now));
            case 'stale':
                return ! empty($lease) && SigningStatus::flag_is_stale($lease, $now);
            case 'current_error':
                return ! empty($facts['error_present']) && ! self::error_superseded($facts);
            case 'status':
                return in_array((string) $facts['status'], $rule['in'] ?? [], true);
            case 'trim_status':
                return in_array(trim((string) $facts['status']), $rule['in'] ?? [], true);
            case 'assurance':
                return in_array((string) $facts['assurance_state'], $rule['in'] ?? [], true);
        }

        return false;
    }

    /**
     * A recorded error is history once a later signature exists: both times
     * read, and the signature strictly newer. Equal, newer or unreadable
     * errors stay current.
     */
    private static function error_superseded(array $facts): bool
    {
        return false !== $facts['signed_at']
            && false !== $facts['error_at']
            && $facts['signed_at'] > $facts['error_at'];
    }

    /**
     * PHP's string for a scalar, without ever casting an array or object.
     *
     * @param mixed $value
     */
    private static function scalar_text($value, bool &$supported): string
    {
        if (null === $value || is_scalar($value)) {
            return (string) $value;
        }
        $supported = false;

        // What (string) produced for an array, minus its warning. An object
        // is never cast.
        return is_array($value) ? 'Array' : '';
    }

    /**
     * Read one stored time the way the status has always read it, and say
     * whether that reading is stable.
     *
     * A numeric value is its integer. Other text goes to strtotime(); the
     * reading is stable only when date_parse() finds a whole calendar date
     * and nothing relative to the moment of parsing.
     *
     * @param mixed $raw
     * @return array{at:int|false,token:string}
     */
    private static function timestamp($raw, bool &$supported): array
    {
        if (is_numeric($raw)) {
            $at = (int) $raw;
            return ['at' => $at, 'token' => (string) $at];
        }
        if (null !== $raw && ! is_scalar($raw)) {
            $supported = false;
            return ['at' => false, 'token' => 'n'];
        }
        $text = (string) $raw;
        $at = strtotime($text);
        if (false === $at) {
            return ['at' => false, 'token' => 'n'];
        }
        $parsed = date_parse($text);
        $absolute = is_array($parsed)
            && 0 === (int) ($parsed['error_count'] ?? 1)
            && false !== ($parsed['year'] ?? false)
            && false !== ($parsed['month'] ?? false)
            && false !== ($parsed['day'] ?? false)
            && ! isset($parsed['relative']);

        return ['at' => $at, 'token' => $absolute ? (string) $at : 'u'];
    }

    /**
     * Read the canonical facts for one post without mutating them.
     */
    public static function for_post(int $post_id): string
    {
        $details = self::details_for_post($post_id);
        return $details['display_state'];
    }
}

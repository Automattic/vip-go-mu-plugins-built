<?php
/**
 * Proof that this WordPress site controls its own host.
 *
 * When an owner or admin of the Encypher organization approves the
 * connection, Encypher opens a domain claim for the exact home_url host and
 * hands the site a challenge token. The site serves that token as plain text
 * at /.well-known/encypher-provenance/<token>, then asks Encypher to fetch it.
 * Encypher re-fetches it later to confirm the site is still in the same
 * hands, so the token is served for as long as it is stored, not only until
 * the first success.
 *
 * Only the exact path for the stored token is answered. Any other path under
 * /.well-known/encypher-provenance/ falls through to WordPress untouched.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

final class DomainProof
{
    public const OPTION_KEY = 'encypher_provenance_domain_proof';
    public const PATH_PREFIX = '/.well-known/encypher-provenance/';

    /** No claim: the approving user was not an owner or admin, or Encypher refused. */
    public const STATE_OWNER_REQUIRED = 'owner_required';
    /** A claim exists and Encypher has not yet confirmed it. */
    public const STATE_PENDING = 'pending';
    /** Encypher fetched the token and confirmed the claim. */
    public const STATE_VERIFIED = 'verified';

    private const TOKEN_PATTERN = '/\A[A-Za-z0-9_-]{16,128}\z/D';
    private const CLAIM_ID_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/D';

    public static function register_hooks(): void
    {
        // Priority 0 on init: before themes, SEO plugins and the template
        // loader can answer the request with a page or a 404.
        add_action('init', [self::class, 'maybe_serve_challenge'], 0);
    }

    /**
     * Record what the connect redemption said about domain proof.
     *
     * A malformed proof object is treated as no proof at all, so the site
     * never serves a value Encypher did not issue in the expected shape.
     *
     * @param mixed $domain_proof The redeem response's domain_proof value.
     * @return string The resulting state.
     */
    public static function store_from_connect($domain_proof): string
    {
        $token = is_array($domain_proof) && is_string($domain_proof['well_known_token'] ?? null)
            ? $domain_proof['well_known_token']
            : '';
        $claim_id = is_array($domain_proof) && is_string($domain_proof['claim_id'] ?? null)
            ? $domain_proof['claim_id']
            : '';
        $path = is_array($domain_proof) && is_string($domain_proof['well_known_path'] ?? null)
            ? $domain_proof['well_known_path']
            : '';
        $status = is_array($domain_proof) && is_string($domain_proof['status'] ?? null)
            ? $domain_proof['status']
            : '';
        if (
            1 !== preg_match(self::TOKEN_PATTERN, $token)
            || 1 !== preg_match(self::CLAIM_ID_PATTERN, $claim_id)
            || ! hash_equals(self::PATH_PREFIX . $token, $path)
            || ! in_array($status, [self::STATE_PENDING, self::STATE_VERIFIED], true)
        ) {
            update_option(self::OPTION_KEY, ['state' => self::STATE_OWNER_REQUIRED, 'updated_at' => time()], false);
            return self::STATE_OWNER_REQUIRED;
        }
        update_option(self::OPTION_KEY, [
            'state' => $status,
            'token' => $token,
            'claim_id' => $claim_id,
            'updated_at' => time(),
        ], false);
        return $status;
    }

    /**
     * Record Encypher's answer to a verification request.
     */
    public static function record_verification(bool $verified): void
    {
        $stored = self::stored();
        if ('' === self::token($stored)) {
            return;
        }
        $stored['state'] = $verified ? self::STATE_VERIFIED : self::STATE_PENDING;
        $stored['checked_at'] = time();
        update_option(self::OPTION_KEY, $stored, false);
    }

    /**
     * Encypher holds no claim for this install, so the token is dropped and
     * an owner or admin has to verify the site.
     */
    public static function record_no_claim(): void
    {
        update_option(self::OPTION_KEY, ['state' => self::STATE_OWNER_REQUIRED, 'updated_at' => time()], false);
    }

    /**
     * The current proof state, or '' when this site has never connected
     * under the domain-proof flow.
     */
    public static function state(): string
    {
        $stored = self::stored();
        $state = is_string($stored['state'] ?? null) ? $stored['state'] : '';
        if (in_array($state, [self::STATE_PENDING, self::STATE_VERIFIED], true) && '' === self::token($stored)) {
            return '';
        }
        return in_array($state, [self::STATE_OWNER_REQUIRED, self::STATE_PENDING, self::STATE_VERIFIED], true) ? $state : '';
    }

    /** Whether the site holds a token Encypher has not yet confirmed. */
    public static function needs_verification(): bool
    {
        return self::STATE_PENDING === self::state();
    }

    public static function clear(): void
    {
        delete_option(self::OPTION_KEY);
    }

    /**
     * The body to serve for a request URI, or null when the request is not
     * the challenge for the stored token.
     *
     * The match is exact: the raw request URI must be the challenge path and
     * nothing else (no query string, no trailing slash, no other token).
     */
    public static function challenge_body(string $request_uri): ?string
    {
        $token = self::token(self::stored());
        if ('' === $token) {
            return null;
        }
        return hash_equals(self::PATH_PREFIX . $token, $request_uri) ? $token : null;
    }

    public static function maybe_serve_challenge(): void
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- compared byte for byte with a fixed path; never stored or echoed.
        $request_uri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
        if ('' === $request_uri || ! str_starts_with($request_uri, self::PATH_PREFIX)) {
            return;
        }
        $body = self::challenge_body($request_uri);
        if (null === $body) {
            return;
        }
        status_header(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo esc_html($body);
        exit;
    }

    /**
     * @param array<string,mixed> $stored
     */
    private static function token(array $stored): string
    {
        $token = is_string($stored['token'] ?? null) ? $stored['token'] : '';
        return 1 === preg_match(self::TOKEN_PATTERN, $token) ? $token : '';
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

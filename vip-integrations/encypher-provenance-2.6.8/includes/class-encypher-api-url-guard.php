<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-encypher-connection-security.php';

/**
 * Enforces the outbound API-origin policy and redirect boundary.
 *
 * A delegated subsite administrator may hold manage_options without having
 * authority over a network-owned bearer. Production requests therefore use
 * only approved Encypher origins. Development origins require explicit
 * network-admin approval, and every Authorization header is checked against
 * the endpoint binding before the first request. Redirects are followed
 * manually: an authenticated request never follows a hop to another origin,
 * and a framed-result request follows none at all.
 */
class ApiUrlGuard
{
    /**
     * Match WordPress's default redirect ceiling while validating every hop
     * through this class instead of delegating to reject_unsafe_urls.
     */
    private const MAX_REDIRECT_HOPS = 5;

    /**
     * The longest timeout WordPress VIP accepts for a safe remote request.
     * vip_safe_wp_remote_request() silently caps anything larger and raises
     * _doing_it_wrong(), so the plugin clamps before calling rather than
     * logging a stack trace on every API call.
     */
    private const VIP_MAX_REMOTE_TIMEOUT = 5;

    /**
     * Whether $url is an approved API URL.
     *
     * Production is restricted to the canonical Encypher API host. Arbitrary
     * public HTTPS origins are not accepted: a delegated subsite administrator
     * must not be able to turn a stored organization bearer into an outbound
     * request to a collector. Non-production origins require both the explicit
     * wp-config switch and either current network-admin authority or a matching
     * network-admin-approved stored credential binding.
     */
    public static function is_safe(string $url): bool
    {
        if (ConnectionSecurity::is_approved_production_url($url)) {
            return true;
        }

        if (! defined('ENCYPHER_ALLOW_INSECURE_API_BASE') || ! ENCYPHER_ALLOW_INSECURE_API_BASE) {
            return false;
        }

        $development_approved = ConnectionSecurity::development_configuration_allowed();
        if (! $development_approved && function_exists('get_option')) {
            $settings = get_option(ConnectionSecurity::SETTINGS_KEY, []);
            $development_approved = is_array($settings)
                && ConnectionSecurity::stored_url_allowed($settings, $url);
        }
        if (! $development_approved) {
            return false;
        }

        $scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
        $host = wp_parse_url($url, PHP_URL_HOST);
        return in_array($scheme, ['http', 'https'], true)
            && is_string($host)
            && '' !== $host;
    }


    /**
     * Force WordPress's HTTP client to return redirects to this wrapper.
     *
     * The initial URL and every resolved Location hop are checked by is_safe().
     * WordPress safe-URL validation remains enabled as defense in depth except
     * for the explicit local-development override, where it would otherwise
     * reject the private host that the override exists to permit. Automatic
     * redirects stay disabled so this guard remains the policy chokepoint.
     */
    private static function safe_http_args(array $args): array
    {
        $args['redirection'] = 0;
        $args['reject_unsafe_urls'] = ! (
            defined('ENCYPHER_ALLOW_INSECURE_API_BASE')
            && ENCYPHER_ALLOW_INSECURE_API_BASE
        );
        return $args;
    }

    /**
     * Guarded wrapper around wp_remote_get(). This is the ONE shared
     * chokepoint every class in the plugin that builds a URL from a stored
     * or request-supplied api_base_url should call through — Rest,
     * Coalition, EditLog, ErrorLog, SiteHealth, the WordPress/ai compat
     * layer, and the sign/verify Abilities API registrations. Centralizing
     * here (rather than duplicating a guard check at each of the ~10 call
     * sites across the plugin) means completeness is verifiable by grepping
     * for raw wp_remote_get()/wp_remote_post() calls instead of auditing
     * every class individually.
     */
    public static function guarded_remote_get(string $url, array $args = [])
    {
        return self::guarded_remote_request('GET', $url, $args);
    }

    /**
     * Guarded wrapper around wp_remote_post(). See guarded_remote_get().
     */
    public static function guarded_remote_post(string $url, array $args = [])
    {
        return self::guarded_remote_request('POST', $url, $args);
    }

    /**
     * Validate one request before a transport that cannot use this wrapper.
     *
     * @return array|\WP_Error Sanitized args or a fail-closed error.
     */
    public static function authorize_remote_args(string $url, array $args)
    {
        if (! self::is_safe($url)) {
            return new \WP_Error(
                'unsafe_api_base_url',
                __('The Encypher API URL is not approved for this connection.', 'encypher-provenance'),
                ['status' => 400]
            );
        }
        return self::authorize_initial_request($url, $args);
    }

    /**
     * Execute a guarded request and manually follow only safe redirect hops.
     *
     * The answer to a request that carried the stored site credential is
     * shown to ConnectionSecurity, which records a rejection (HTTP 401) or
     * clears one (an authenticated success). `_encypher_reader_request` marks
     * a reader's check, which never records or clears anything.
     *
     * A request that originally carried Authorization never follows a hop to
     * another origin: neither its body nor its credential leaves the origin
     * the credential is bound to, and no answer from elsewhere is accepted
     * for it. `_encypher_no_redirect` refuses every 3xx answer, same origin
     * included, so a framed result can only come from the original request.
     */
    private static function guarded_remote_request(string $method, string $url, array $args = [])
    {
        $reader_request = ! empty($args['_encypher_reader_request']);
        $no_redirect = ! empty($args['_encypher_no_redirect'])
            || 'POST' === strtoupper($method)
            || (isset($args['redirection']) && 0 === (int) $args['redirection']);
        $credential_check = self::authorize_remote_args($url, $args);
        if ($credential_check instanceof \WP_Error) {
            return $credential_check;
        }
        $args = $credential_check;
        $originally_credentialed = self::carries_authorization($args);
        // A reader's check never records or clears anything, so it is not bound.
        $binding = $reader_request ? null : ConnectionSecurity::stored_credential_binding($url, $args);

        $method = strtoupper($method);
        $current_url = $url;
        $current_args = self::safe_http_args($args);

        for ($hop = 0; ; $hop++) {
            $response = self::dispatch_remote_request($method, $current_url, $current_args);
            if (self::is_error_response($response)) {
                return $response;
            }

            $status = self::response_code($response);
            if ($no_redirect && $status >= 300 && $status < 400) {
                return new \WP_Error(
                    'api_redirect_refused',
                    __('The Encypher API answered with a redirect, which this request does not follow.', 'encypher-provenance'),
                    ['status' => 502, 'http_status' => $status]
                );
            }
            if (! self::is_redirect_status($status)) {
                if ('' !== ConnectionSecurity::request_bearer($current_args)) {
                    $rejected = ConnectionSecurity::observe_credentialed_response($binding, $current_url, $response, $reader_request);
                    if (null !== $rejected && is_array($response)) {
                        $response[ConnectionSecurity::REJECTED_SCOPE_KEY] = $rejected;
                    }
                }
                return $response;
            }

            if ($hop >= self::MAX_REDIRECT_HOPS) {
                return new \WP_Error(
                    'api_redirect_limit_exceeded',
                    __('The Encypher API redirect chain is too long.', 'encypher-provenance'),
                    ['status' => 400]
                );
            }

            $location = self::response_header($response, 'location');
            $next_url = self::resolve_redirect_url($current_url, $location);
            if (null === $next_url || ! self::is_safe($next_url)) {
                return new \WP_Error(
                    'unsafe_api_redirect_url',
                    __('The Encypher API redirect target is not allowed.', 'encypher-provenance'),
                    ['status' => 400]
                );
            }
            if ($originally_credentialed && ! self::same_origin($current_url, $next_url)) {
                return new \WP_Error(
                    'api_cross_origin_redirect_refused',
                    __('The Encypher API redirected an authenticated request to another origin, which is not followed.', 'encypher-provenance'),
                    ['status' => 400, 'http_status' => $status]
                );
            }

            $next_args = $current_args;

            if (! self::same_origin($current_url, $next_url)) {
                $next_args = self::strip_cross_origin_credentials($next_args);
            }

            $current_url = $next_url;
            $current_args = self::safe_http_args($next_args);
        }
    }

    /**
     * Dispatch one non-redirecting HTTP request with the original WP transport.
     */
    private static function dispatch_remote_request(string $method, string $url, array $args)
    {
        if ('GET' === $method) {
            // On WordPress VIP, prefer the platform's hardened fetcher (enforced
            // timeouts + circuit breaking). Its failure fallback is returned as-is,
            // so pass a WP_Error to keep the wp_remote_get response contract callers
            // rely on (is_wp_error() / wp_remote_retrieve_*()).
            if (function_exists('vip_safe_wp_remote_get')) {
                // VIP caps a safe remote request at 5 seconds and calls
                // _doing_it_wrong() on anything longer, so a plugin default of
                // 10 or 15 writes a stack trace into the site's log on EVERY
                // API call without buying a single extra second. Clamp here:
                // the platform's limit is the real limit, and the caller's
                // longer timeout is honoured on hosts that allow it.
                $requested = isset($args['timeout']) ? (int) $args['timeout'] : 3;
                $timeout = max(1, min(self::VIP_MAX_REMOTE_TIMEOUT, $requested));
                $args['timeout'] = $timeout;
                $fallback = new \WP_Error(
                    'http_request_failed',
                    __('The Encypher API request could not be completed.', 'encypher-provenance')
                );
                return vip_safe_wp_remote_get($url, $fallback, 3, $timeout, 20, $args);
            }

            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- SSRF-guarded via is_safe() above; vip_safe_wp_remote_get is preferred when available (VIP platform).
            return wp_remote_get($url, $args);
        }

        // One attempt only. Transport failures and server errors open a short,
        // bounded breaker; quota and credential refusals are normal responses.
        $key = 'encypher_post_breaker_' . md5(ConnectionSecurity::origin($url));
        $state = function_exists('get_transient') ? get_transient($key) : false;
        $state = is_array($state) ? $state : [];
        if ((int) ($state['until'] ?? 0) > time()) {
            return new \WP_Error('api_circuit_open', __('The Encypher API is temporarily unavailable. Try again shortly.', 'encypher-provenance'), ['status' => 503, 'retry_after' => max(1, (int) $state['until'] - time())]);
        }
        $response = wp_remote_post($url, $args);
        $failed = self::is_error_response($response) || self::response_code($response) >= 500;
        if (function_exists('set_transient')) {
            if ($failed) {
                $failures = (int) ($state['observed_at'] ?? 0) >= time() - 60 ? (int) ($state['failures'] ?? 0) + 1 : 1;
                set_transient($key, ['failures' => min(3, $failures), 'observed_at' => time(), 'until' => $failures >= 3 ? time() + 20 : 0], 60);
            } elseif (function_exists('delete_transient')) {
                delete_transient($key);
            }
        }
        return $response;
    }

    /**
     * Verify Authorization against the stored endpoint binding before the first
     * network call. A caller validating a replacement key may opt in only for
     * the exact origin already approved by its connection handler.
     *
     * @return array|\WP_Error
     */
    private static function authorize_initial_request(string $url, array $args)
    {
        $unbound_origin = isset($args['_encypher_unbound_credential_origin'])
            ? (string) $args['_encypher_unbound_credential_origin']
            : '';
        // Request classification for this guard, never transport arguments.
        unset(
            $args['_encypher_unbound_credential_origin'],
            $args['_encypher_reader_request'],
            $args['_encypher_no_redirect']
        );

        $bearer = ConnectionSecurity::request_bearer($args);
        if ('' === $bearer) {
            return $args;
        }

        $request_origin = ConnectionSecurity::origin($url);
        if (
            '' !== $unbound_origin
            && '' !== $request_origin
            && hash_equals($unbound_origin, $request_origin)
            && ConnectionSecurity::configuration_url_allowed($url)
        ) {
            return $args;
        }

        if (! function_exists('get_option')) {
            return new \WP_Error(
                'credential_origin_mismatch',
                __('The stored credential is not bound to this API origin.', 'encypher-provenance'),
                ['status' => 400]
            );
        }

        $settings = ConnectionSecurity::migrate_current_site();
        $stored = ConnectionSecurity::credential_for_request($settings, $url);
        if ('' !== $stored && hash_equals($stored, $bearer)) {
            return $args;
        }

        if (class_exists(Multisite::class)) {
            $operations = Multisite::operations_connection($settings);
            $operations_key = trim((string) ($operations['api_key'] ?? ''));
            $operations_origin = ConnectionSecurity::origin((string) ($operations['api_base_url'] ?? ''));
            if (
                '' !== $operations_key
                && '' !== $request_origin
                && hash_equals($operations_key, $bearer)
                && hash_equals($operations_origin, $request_origin)
            ) {
                return $args;
            }
        }

        return new \WP_Error(
            'credential_origin_mismatch',
            __('The stored credential is not bound to this API origin.', 'encypher-provenance'),
            ['status' => 400]
        );

    }
    private static function is_error_response($response): bool
    {
        if (function_exists('is_wp_error')) {
            return is_wp_error($response);
        }

        return $response instanceof \WP_Error;
    }

    private static function response_code($response): int
    {
        if (function_exists('wp_remote_retrieve_response_code')) {
            return (int) wp_remote_retrieve_response_code($response);
        }

        return is_array($response) && isset($response['response']['code'])
            ? (int) $response['response']['code']
            : 0;
    }

    private static function response_header($response, string $name): ?string
    {
        if (function_exists('wp_remote_retrieve_header')) {
            $header = wp_remote_retrieve_header($response, $name);
            if (is_array($header)) {
                $header = reset($header);
            }
            return is_string($header) && '' !== trim($header) ? trim($header) : null;
        }

        if (! is_array($response) || ! isset($response['headers']) || ! is_array($response['headers'])) {
            return null;
        }

        foreach ($response['headers'] as $key => $value) {
            if (is_string($key) && strtolower($key) === strtolower($name)) {
                if (is_array($value)) {
                    $value = reset($value);
                }
                return is_string($value) && '' !== trim($value) ? trim($value) : null;
            }
        }

        return null;
    }

    private static function is_redirect_status(int $status): bool
    {
        return in_array($status, [301, 302, 303, 307, 308], true);
    }

    private static function resolve_redirect_url(string $base_url, ?string $location): ?string
    {
        if (! is_string($location)) {
            return null;
        }

        $location = trim($location);
        if ('' === $location || preg_match('/[\r\n]/', $location)) {
            return null;
        }

        $base_parts = wp_parse_url($base_url);
        if (! is_array($base_parts) || empty($base_parts['scheme']) || empty($base_parts['host'])) {
            return null;
        }

        $scheme = wp_parse_url($location, PHP_URL_SCHEME);
        if (is_string($scheme) && '' !== $scheme) {
            return $location;
        }

        if (0 === strpos($location, '//')) {
            return strtolower((string) $base_parts['scheme']) . ':' . $location;
        }

        $origin = self::origin_from_parts($base_parts);
        if (null === $origin) {
            return null;
        }

        $base_path = isset($base_parts['path']) && '' !== $base_parts['path'] ? (string) $base_parts['path'] : '/';
        if (0 === strpos($location, '#')) {
            $query = isset($base_parts['query']) && '' !== $base_parts['query'] ? '?' . $base_parts['query'] : '';
            return $origin . $base_path . $query . $location;
        }
        if (0 === strpos($location, '?')) {
            return $origin . $base_path . $location;
        }

        $path_and_query = $location;
        if (0 !== strpos($location, '/')) {
            $dir = preg_replace('#/[^/]*$#', '/', $base_path);
            $path_and_query = (is_string($dir) && '' !== $dir ? $dir : '/') . $location;
        }

        $query = '';
        $path = $path_and_query;
        $query_pos = strpos($path_and_query, '?');
        if (false !== $query_pos) {
            $path = substr($path_and_query, 0, $query_pos);
            $query = substr($path_and_query, $query_pos);
        }

        return $origin . self::remove_dot_segments($path) . $query;
    }

    private static function remove_dot_segments(string $path): string
    {
        $leading_slash = 0 === strpos($path, '/');
        $trailing_slash = substr($path, -1) === '/';
        $segments = explode('/', $path);
        $out = [];

        foreach ($segments as $segment) {
            if ('' === $segment || '.' === $segment) {
                continue;
            }
            if ('..' === $segment) {
                array_pop($out);
                continue;
            }
            $out[] = $segment;
        }

        $normalized = ($leading_slash ? '/' : '') . implode('/', $out);
        if ($trailing_slash && '' !== $normalized && '/' !== $normalized) {
            $normalized .= '/';
        }

        return '' === $normalized ? '/' : $normalized;
    }

    private static function same_origin(string $left, string $right): bool
    {
        $left_origin = self::url_origin($left);
        $right_origin = self::url_origin($right);

        return null !== $left_origin && $left_origin === $right_origin;
    }

    private static function url_origin(string $url): ?string
    {
        $parts = wp_parse_url($url);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
        if ('' === $scheme || '' === $host) {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ('http' === $scheme ? 80 : 443);
        return $scheme . '://' . $host . ':' . $port;
    }

    private static function origin_from_parts(array $parts): ?string
    {
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $origin = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']);
        if (isset($parts['port'])) {
            $origin .= ':' . (int) $parts['port'];
        }

        return $origin;
    }

    /**
     * Request headers that carry a credential and never follow a redirect to
     * another origin: the bearer key, and the connect poll's redemption token
     * that proves a sign-up session belongs to this site. Lowercase; header
     * names compare case-insensitively.
     */
    private const CREDENTIAL_HEADERS = ['authorization', 'x-connect-redemption-token'];

    /** Whether a request carries an Authorization header of any scheme. */
    private static function carries_authorization(array $args): bool
    {
        $headers = $args['headers'] ?? null;
        if (is_array($headers)) {
            foreach ($headers as $key => $value) {
                if (is_string($key) && 'authorization' === strtolower(trim($key)) && '' !== trim((string) (is_array($value) ? reset($value) : $value))) {
                    return true;
                }
            }
            return false;
        }
        return is_string($headers) && 1 === preg_match('/(?:^|\r\n|\r|\n)\s*Authorization\s*:\s*\S/i', $headers);
    }

    private static function strip_cross_origin_credentials(array $args): array
    {
        if (! isset($args['headers'])) {
            return $args;
        }

        if (is_array($args['headers'])) {
            foreach (array_keys($args['headers']) as $key) {
                if (is_string($key) && in_array(strtolower($key), self::CREDENTIAL_HEADERS, true)) {
                    unset($args['headers'][$key]);
                }
            }
        } elseif (is_string($args['headers'])) {
            $lines = preg_split('/\r\n|\r|\n/', $args['headers']);
            if (is_array($lines)) {
                $kept = [];
                foreach ($lines as $line) {
                    $colon = strpos($line, ':');
                    $name = false === $colon ? '' : strtolower(trim(substr($line, 0, $colon)));
                    if (! in_array($name, self::CREDENTIAL_HEADERS, true)) {
                        $kept[] = $line;
                    }
                }
                $args['headers'] = implode("\r\n", $kept);
            }
        }

        return $args;
    }
}

<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/class-encypher-capabilities.php';

/**
 * Persistent error log ring buffer for Encypher signing/verification failures.
 *
 * Stores up to MAX_ENTRIES entries in wp_options. Every account can read the
 * last DISPLAY_FREE entries. The server's advanced_analytics capability grants
 * access to the full buffer and CSV export.
 *
 * Each entry:
 *   - timestamp  (ISO 8601 UTC)
 *   - post_id    (int, 0 for site-level errors)
 *   - post_title (string)
 *   - error_code (string)
 *   - error_message (string)
 *   - context    ('auto_sign' | 'manual_sign' | 'verify' | 'connection' | 'queue')
 *   - correlation_id (optional bounded backend reference)
 *   - consecutive_failures (int) - count of unbroken failures for this post
 */
class ErrorLog
{
    const OPTION_KEY       = 'encypher_error_log';
    const MAX_ENTRIES      = 50;
    const DISPLAY_FREE     = 10;
    const CONSECUTIVE_META = '_encypher_consecutive_failures';

    /** Post meta holding a refusal that is a wait rather than a failure. */
    const WAIT_META = '_encypher_signing_wait';

    /**
     * Refusals that mean "not yet", not "this did not work" (D14/D15).
     *
     * A credential with no Encypher account behind it, Encypher asking a busy
     * site to come back later, and a signature Encypher is still making all
     * leave the job queued and retryable. Counting any of them as a failure
     * would offer a Retry that changes nothing and would show a publisher a
     * problem they do not have.
     */
    const WAIT_CODES = [
        'encypher_account_required',
        'encypher_capacity_busy',
        'encypher_signing_in_progress',
        // Encypher rejected the stored credential; reconnecting releases it.
        'encypher_credential_rejected',
        // A site administrator paused signing; turning it on releases it.
        // Same value as EnvironmentGuard::SIGNING_PAUSED_ERROR_CODE.
        'encypher_signing_paused',
    ];

    public static function is_wait_code(string $code): bool
    {
        return in_array(trim($code), self::WAIT_CODES, true);
    }

    /**
     * The code builds before 2.6.1 logged when a connection code expired.
     * An expiry is not a failure: it is no longer logged, and an entry an
     * earlier build left is never shown as one. It ages out of the ring.
     */
    const CONNECT_EXPIRED_CODE = 'connect_session_expired';

    /**
     * Codes a signing attempt got only because the site had no API key.
     * Connecting removes their cause, so on a connected site they describe
     * a state that no longer holds and are never shown as a failure.
     * `missing_configuration` is not one of them: it also means a missing
     * API endpoint, which a stored key does not repair.
     */
    const NO_CREDENTIAL_CODES = ['missing_api_key', 'encypher_no_api_key', Rest::NOT_CONNECTED_ERROR_CODE];

    /**
     * Record a signing or verification failure.
     *
     * Writes the canonical `_encypher_last_sign_error` shape
     * (code/message/time/optional correlation_id, the same shape the REST sign
     * path writes and the /status normalizer expects), plus the
     * context/consecutive extras used by the post-editor failure notice.
     *
     * @param int    $post_id
     * @param string $error_code
     * @param string $error_message Optional; derived from $error_code when empty.
     * @param string $context  'auto_sign' | 'manual_sign' | 'verify' | 'connection'
     * @param string $correlation_id Bounded backend reference; never remote diagnostic detail.
     * @param bool|null $retryable Whether another attempt could succeed, when
     *                             the caller classified it. Null means the
     *                             caller did not decide, and the surfaces read
     *                             that as retryable, which is what they did
     *                             before anything recorded it.
     * @param bool $record_post_error Whether to write `_encypher_last_sign_error`.
     *                             A caller that projects that meta itself,
     *                             through the generation-staging path, passes
     *                             false: writing it here as well would replace
     *                             a committed generation's state with a
     *                             candidate's while a protected publication is
     *                             held. The ring entry and the failure streak
     *                             describe the attempt and are recorded either
     *                             way.
     */
    public static function record_failure(
        int $post_id,
        string $error_code,
        string $error_message = '',
        string $context = 'auto_sign',
        string $correlation_id = '',
        ?bool $retryable = null,
        bool $record_post_error = true
    ): void
    {
        if (self::is_wait_code($error_code)) {
            self::record_wait($post_id, $error_code, $error_message);
            return;
        }
        if ($post_id > 0) {
            delete_post_meta($post_id, self::WAIT_META);
        }
        if ('' === trim($error_message)) {
            $error_message = sprintf(
                /* translators: %s: machine-readable error code. */
                __('Signing failed (%s).', 'encypher-provenance'),
                $error_code
            );
        }

        $correlation_id = self::correlation_id($correlation_id);
        $post_exists = $post_id > 0 && null !== get_post($post_id);
        $consecutive = 0;
        if ($post_exists) {
            $consecutive = (int) get_post_meta($post_id, self::CONSECUTIVE_META, true);
            $consecutive++;
            update_post_meta($post_id, self::CONSECUTIVE_META, $consecutive);
            $post_error = [
                'code'        => sanitize_text_field($error_code),
                'message'     => sanitize_text_field($error_message),
                'time'        => time(),
                'context'     => sanitize_text_field($context),
                'consecutive' => $consecutive,
            ];
            if ('' !== $correlation_id) {
                $post_error['correlation_id'] = $correlation_id;
            }
            if (null !== $retryable) {
                $post_error['retryable'] = $retryable;
            }
            if ($record_post_error) {
                update_post_meta($post_id, '_encypher_last_sign_error', $post_error);
            }
        }

        $post_title = $post_id > 0 ? (get_the_title($post_id) ?: sprintf('Post #%d', $post_id)) : '';

        $entry = [
            'timestamp'           => gmdate('c'),
            'post_id'             => $post_id,
            'post_title'          => sanitize_text_field($post_title),
            'error_code'          => sanitize_text_field($error_code),
            'error_message'       => sanitize_text_field($error_message),
            'context'             => sanitize_text_field($context),
            'consecutive_failures' => $consecutive,
        ];
        if ('' !== $correlation_id) {
            $entry['correlation_id'] = $correlation_id;
        }
        if (null !== $retryable) {
            $entry['retryable'] = $retryable;
        }

        $log = self::get_raw_log();
        array_unshift($log, $entry);
        if (count($log) > self::MAX_ENTRIES) {
            $log = array_slice($log, 0, self::MAX_ENTRIES);
        }
        update_option(self::OPTION_KEY, $log, false);
    }

    /**
     * Record that signing is waiting, not that it failed.
     *
     * The job stays in the queue and runs itself when the wait is over, so
     * nothing is written to the failure ring, no failure streak is counted,
     * and no canonical signing error is stored. What is stored is the one
     * sentence a publisher needs while the wait lasts.
     */
    public static function record_wait(int $post_id, string $code, string $message = ''): void
    {
        if ($post_id <= 0 || ! self::is_wait_code($code)) {
            return;
        }
        update_post_meta($post_id, self::WAIT_META, [
            'code' => sanitize_text_field(trim($code)),
            'reason' => self::wait_reason($code),
            'message' => sanitize_text_field($message),
            'time' => time(),
        ]);
        // The wait replaces whatever the previous attempt reported: this job
        // is owed, not broken.
        delete_post_meta($post_id, '_encypher_last_sign_error');
        delete_post_meta($post_id, self::CONSECUTIVE_META);
    }

    /**
     * The wait this post is in, or null when it is not waiting.
     *
     * @return array{code:string,reason:string,time:int}|null
     */
    public static function signing_wait(int $post_id): ?array
    {
        if ($post_id <= 0) {
            return null;
        }
        $stored = get_post_meta($post_id, self::WAIT_META, true);
        $code = is_array($stored) ? (string) ($stored['code'] ?? '') : '';
        if (! self::is_wait_code($code)) {
            return null;
        }

        return [
            'code' => $code,
            'reason' => self::wait_reason($code),
            'time' => (int) ($stored['time'] ?? 0),
        ];
    }

    /** The one sentence each wait gets, wherever a publisher meets it. */
    public static function wait_reason(string $code): string
    {
        if ('encypher_account_required' === trim($code)) {
            return __('Waiting for your Encypher account link', 'encypher-provenance');
        }
        if ('encypher_capacity_busy' === trim($code)) {
            return __('Encypher is busy, retrying automatically', 'encypher-provenance');
        }
        if ('encypher_signing_in_progress' === trim($code)) {
            return __('Still signing, retrying automatically', 'encypher-provenance');
        }
        if ('encypher_credential_rejected' === trim($code)) {
            return __('Waiting for this site to be reconnected to Encypher', 'encypher-provenance');
        }
        if ('encypher_signing_paused' === trim($code)) {
            return __('Signing is paused by a site administrator', 'encypher-provenance');
        }

        return '';
    }

    /**
     * Clear the failure streak for a post after a successful sign.
     */
    public static function record_success(int $post_id): void
    {
        if ($post_id > 0) {
            delete_post_meta($post_id, self::CONSECUTIVE_META);
            delete_post_meta($post_id, '_encypher_last_sign_error');
            delete_post_meta($post_id, self::WAIT_META);
        }
    }

    /**
     * Retire the public delivery failure a live check recorded, once a later
     * live check verified the same article.
     *
     * Only an error recorded with the `public_delivery` context is cleared,
     * with its failure streak. A signing failure stays: a verified public
     * page says nothing about a signing run that has not succeeded. Each
     * delete names the value read here, so an error or streak a concurrent
     * signing run wrote in the meantime is not removed.
     */
    public static function clear_public_delivery_failure(int $post_id): void
    {
        if ($post_id <= 0) {
            return;
        }
        $stored = get_post_meta($post_id, '_encypher_last_sign_error', true);
        if (! is_array($stored) || 'public_delivery' !== (string) ($stored['context'] ?? '')) {
            return;
        }
        $streak = get_post_meta($post_id, self::CONSECUTIVE_META, true);
        if (! delete_post_meta($post_id, '_encypher_last_sign_error', $stored)) {
            return;
        }
        if ('' !== $streak) {
            delete_post_meta($post_id, self::CONSECUTIVE_META, $streak);
        }
    }

    /**
     * Normalize stored signing errors, including legacy attachment and
     * pre-canonical array shapes, for status consumers.
     *
     * @param mixed $meta
     * @return array{code:string,message:string,time:int,correlation_id?:string}|null
     */
    public static function normalize_last_sign_error($meta): ?array
    {
        if (is_string($meta) && '' !== trim($meta)) {
            return [
                'code' => 'media_signing_failed',
                'message' => $meta,
                'time' => 0,
            ];
        }
        if (! is_array($meta) || empty($meta['message'])) {
            return null;
        }
        $code = ! empty($meta['code'])
            ? (string) $meta['code']
            : (string) ($meta['error_code'] ?? '');
        if ('' === $code) {
            return null;
        }
        $time = isset($meta['time']) && is_numeric($meta['time'])
            ? (int) $meta['time']
            : (! empty($meta['timestamp']) ? (int) strtotime((string) $meta['timestamp']) : 0);
        $normalized = [
            'code' => $code,
            'message' => (string) $meta['message'],
            'time' => $time,
        ];
        $correlation_id = self::correlation_id((string) ($meta['correlation_id'] ?? ''), 96);
        if ('' !== $correlation_id) {
            $normalized['correlation_id'] = $correlation_id;
        }
        return $normalized;
    }

    /**
     * Return the full raw log array (up to MAX_ENTRIES).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function get_raw_log(): array
    {
        $log = get_option(self::OPTION_KEY, []);
        return is_array($log) ? $log : [];
    }

    /**
     * Return entries visible under Encypher's current server capability.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function get_visible_log(): array
    {
        $log = self::get_raw_log();
        return Capabilities::allows(Capabilities::ADVANCED_ANALYTICS)
            ? $log
            : array_slice($log, 0, self::DISPLAY_FREE);
    }

    /**
     * Clear the entire log (admin action).
     */
    public static function clear(): void
    {
        update_option(self::OPTION_KEY, [], false);
    }

    /**
     * Return the consecutive failure count for a post.
     */
    public static function get_consecutive_failures(int $post_id): int
    {
        return $post_id > 0 ? (int) get_post_meta($post_id, self::CONSECUTIVE_META, true) : 0;
    }

    private static function correlation_id(string $value, int $max_length = 64): string
    {
        $value = trim($value);
        $max_length = max(1, min(96, $max_length));
        return 1 === preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,' . ($max_length - 1) . '}\z/D', $value)
            ? $value
            : '';
    }
}

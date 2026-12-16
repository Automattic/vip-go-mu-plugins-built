<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

if (! class_exists(InstallIdentity::class, false)) {
    require_once __DIR__ . '/class-encypher-install-identity.php';
}
if (! class_exists(Config::class, false)) {
    require_once __DIR__ . '/class-encypher-config.php';
}
if (! class_exists(EnvironmentGuard::class, false)) {
    require_once __DIR__ . '/class-encypher-environment-guard.php';
}
if (! class_exists(ErrorLog::class, false)) {
    require_once __DIR__ . '/class-encypher-provenance-error-log.php';
}

/** Builds the optional, closed-world diagnostic payload used by support. */
final class SupportDiagnostics
{
    public const CATEGORIES = [
        'technical',
        'bug_report',
        'licensing_analytics',
        'billing',
        'feature_request',
        'security',
    ];
    public const SUBJECT_MAX = 200;
    public const MESSAGE_MIN = 10;
    public const MESSAGE_MAX = 5000;
    private const MAX_ERROR_GROUPS = 5;
    private const MAX_BYTES = 2048;
    private const PREVIEW_TTL = 48 * 60 * 60;

    /**
     * Build the closed-world payload only after explicit caller consent.
     *
     * @param array<string,mixed> $settings
     * @param array<string,mixed> $selected_error Allowlisted local error selected by preview().
     * @return array<string,mixed>
     */
    public static function collect(array $settings = [], bool $consented = false, array $selected_error = []): array
    {
        if (! $consented) {
            return [];
        }
        if ([] === $settings) {
            $loaded = get_option('encypher_provenance_settings', []);
            $settings = is_array($loaded) ? $loaded : [];
        }
        $queue = class_exists(Admin::class) ? Admin::detect_queue_stall() : [];
        $scan = class_exists(MediaScan::class) ? MediaScan::get_state() : [];

        $diagnostics = [
            'plugin_version' => substr(defined('ENCYPHER_PROVENANCE_VERSION') ? sanitize_text_field((string) ENCYPHER_PROVENANCE_VERSION) : '', 0, 32),
            'wp_version' => substr(function_exists('get_bloginfo') ? sanitize_text_field((string) get_bloginfo('version')) : '', 0, 32),
            'php_version' => substr(sanitize_text_field(PHP_VERSION), 0, 32),
            'install_id' => self::reference(InstallIdentity::ensure($settings)),
            'multisite' => function_exists('is_multisite') && is_multisite(),
            'signing_enabled' => ! EnvironmentGuard::signing_paused(),
            'deployment_mode' => Config::is_managed() ? 'managed' : 'direct',
            'connection_status' => self::key((string) ($settings['connection_last_status'] ?? 'unknown')),
            'connection_checked_at' => self::timestamp((string) ($settings['connection_last_checked_at'] ?? '')),
            'queue_pending' => max(0, (int) ($queue['deferred_pending'] ?? 0)),
            'media_scan_scanned' => max(0, (int) ($scan['scanned'] ?? 0)),
            'media_scan_total' => max(0, (int) ($scan['total'] ?? 0)),
            'media_scan_found' => max(0, (int) ($scan['found'] ?? 0)),
            'recent_errors' => self::recent_errors(),
        ];
        if ([] !== $selected_error) {
            $diagnostics['selected_error'] = $selected_error;
        }
        while ([] !== $diagnostics['recent_errors'] && self::backend_encoded_bytes($diagnostics, $settings) > self::MAX_BYTES) {
            array_pop($diagnostics['recent_errors']);
        }
        if (self::backend_encoded_bytes($diagnostics, $settings) > self::MAX_BYTES) {
            unset($diagnostics['connection_checked_at']);
        }
        return $diagnostics;
    }

    /**
     * An opaque local selector, never a copy of the article or error message.
     *
     * @param array<string,mixed> $entry
     */
    public static function error_reference(array $entry): string
    {
        return hash('sha256', (string) wp_json_encode([
            (int) ($entry['post_id'] ?? 0),
            (string) ($entry['error_code'] ?? ''),
            (string) ($entry['timestamp'] ?? ''),
            (string) ($entry['context'] ?? ''),
            (string) ($entry['correlation_id'] ?? ''),
        ]));
    }

    /** @param array<string,mixed> $settings */
    public static function draft_scope(array $settings): string
    {
        return hash('sha256', (string) wp_json_encode(self::preview_binding($settings)));
    }

    /**
     * Collect locally after opt-in and authenticate exactly the previewed bytes.
     * The token contains only the allowlisted snapshot, never a credential.
     *
     * @param array<string,mixed> $settings
     * @return array<string,mixed>|\WP_Error
     */
    public static function preview(array $settings, string $error_ref = '')
    {
        $selected = [];
        if ('' !== $error_ref) {
            if (1 !== preg_match('/\A[a-f0-9]{64}\z/D', $error_ref)) {
                return new \WP_Error('encypher_support_invalid_error_ref', __('Select an issue from the local error history.', 'encypher-provenance'), ['status' => 400]);
            }
            foreach (ErrorLog::get_raw_log() as $entry) {
                if (is_array($entry) && hash_equals(self::error_reference($entry), $error_ref)) {
                    $selected = self::error_summary($entry);
                    break;
                }
            }
            if ([] === $selected) {
                return new \WP_Error('encypher_support_error_unavailable', __('That issue is no longer in the local error history. Select another issue or report without selected-issue diagnostics.', 'encypher-provenance'), ['status' => 409]);
            }
        }
        $diagnostics = self::collect($settings, true, $selected);
        if (self::backend_encoded_bytes($diagnostics, $settings) > self::MAX_BYTES) {
            return new \WP_Error('encypher_support_preview_too_large', __('The diagnostic preview exceeds its safe size limit. Send the report without diagnostics.', 'encypher-provenance'), ['status' => 413]);
        }
        $expires_at = time() + self::PREVIEW_TTL;
        $encoded = base64_encode((string) wp_json_encode([
            'binding' => self::preview_binding($settings),
            'expires_at' => $expires_at,
            'diagnostics' => $diagnostics,
        ]));
        return [
            'diagnostics' => $diagnostics,
            'preview_token' => $encoded . '.' . hash_hmac('sha256', $encoded, wp_salt('auth')),
            'expires_at' => $expires_at,
        ];
    }

    /**
     * A supplied snapshot must be the same snapshot previewed by this user/site.
     *
     * @param array<string,mixed> $settings
     * @param bool $allow_expired Only for comparison with an existing unexpired frozen draft.
     * @return array<string,mixed>|\WP_Error
     */
    public static function verified_preview(string $token, array $settings, bool $allow_expired = false)
    {
        $invalid = static fn(): \WP_Error => new \WP_Error(
            'encypher_support_preview_invalid',
            __('The diagnostic preview is missing, expired, or belongs to another session or site. Review a fresh preview before sending.', 'encypher-provenance'),
            ['status' => 409]
        );
        if (strlen($token) > 8192 || 1 !== preg_match('/\A([A-Za-z0-9+\/=]+)\.([a-f0-9]{64})\z/D', $token, $parts)) {
            return $invalid();
        }
        if (! hash_equals(hash_hmac('sha256', $parts[1], wp_salt('auth')), $parts[2])) {
            return $invalid();
        }
        $decoded = base64_decode($parts[1], true);
        $snapshot = false === $decoded ? null : json_decode($decoded, true, 8);
        if (
            ! is_array($snapshot)
            || ! is_int($snapshot['expires_at'] ?? null)
            || (! $allow_expired && $snapshot['expires_at'] <= time())
            || $snapshot['expires_at'] > time() + self::PREVIEW_TTL
            || ($snapshot['binding'] ?? null) !== self::preview_binding($settings)
            || ! is_array($snapshot['diagnostics'] ?? null)
            || self::backend_encoded_bytes($snapshot['diagnostics'], $settings) > self::MAX_BYTES
        ) {
            return $invalid();
        }
        return $snapshot['diagnostics'];
    }

    /** @param array<string,mixed> $settings @return array<string,mixed> */
    private static function preview_binding(array $settings): array
    {
        return [
            'actor_id' => (int) get_current_user_id(),
            'blog_id' => function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1,
            'install_id' => InstallIdentity::ensure($settings),
            'organization_id' => (string) ($settings['organization_id'] ?? ''),
        ];
    }

    /** @param array<string,mixed> $entry @return array<string,mixed> */
    private static function error_summary(array $entry): array
    {
        $code = self::key((string) ($entry['error_code'] ?? ''));
        if ('' === $code) {
            return [];
        }
        $result = ['code' => $code, 'count' => 1];
        $correlation = self::reference((string) ($entry['correlation_id'] ?? ''));
        if ('' !== $correlation) {
            $result['correlation_id'] = $correlation;
        }
        $occurred_at = self::timestamp((string) ($entry['timestamp'] ?? ''));
        if ('' !== $occurred_at) {
            $result['occurred_at'] = $occurred_at;
        }
        return $result;
    }

    /**
     * Validate and sanitize the human-authored support fields before relay.
     *
     * @return array{category:string,subject:string,message:string}|\WP_Error
     */
    public static function validate_request(string $category, string $subject, string $message)
    {
        $category = sanitize_key($category);
        if (! in_array($category, self::CATEGORIES, true)) {
            return new \WP_Error('encypher_support_invalid_category', __('Choose one of the listed support categories.', 'encypher-provenance'), ['status' => 400]);
        }
        $subject = trim(sanitize_text_field($subject));
        $message = trim(sanitize_textarea_field($message));
        if ('' === $subject || strlen($subject) > self::SUBJECT_MAX) {
            return new \WP_Error('encypher_support_invalid_subject', __('Add a subject of 200 characters or fewer.', 'encypher-provenance'), ['status' => 400]);
        }
        if (strlen($message) < self::MESSAGE_MIN || strlen($message) > self::MESSAGE_MAX) {
            return new \WP_Error('encypher_support_invalid_message', __('Describe the issue in 10 to 5,000 characters.', 'encypher-provenance'), ['status' => 400]);
        }
        return ['category' => $category, 'subject' => $subject, 'message' => $message];
    }

    /** @return array<int,array<string,mixed>> */
    private static function recent_errors(): array
    {
        if (! class_exists(ErrorLog::class) || ! method_exists(ErrorLog::class, 'get_raw_log')) {
            return [];
        }
        $groups = [];
        foreach (ErrorLog::get_raw_log() as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $summary = self::error_summary($entry);
            if ([] === $summary) {
                continue;
            }
            $index = $summary['code'] . '|' . ($summary['correlation_id'] ?? '');
            if (! isset($groups[$index])) {
                $groups[$index] = $summary;
                $groups[$index]['count'] = 0;
            }
            if (isset($summary['occurred_at']) && $summary['occurred_at'] > ($groups[$index]['occurred_at'] ?? '')) {
                $groups[$index]['occurred_at'] = $summary['occurred_at'];
            }
            $groups[$index]['count']++;
        }
        $groups = array_values($groups);
        usort($groups, static function (array $left, array $right): int {
            $count_order = $right['count'] <=> $left['count'];
            if (0 !== $count_order) {
                return $count_order;
            }
            return strcmp(
                $left['code'] . '|' . ($left['correlation_id'] ?? ''),
                $right['code'] . '|' . ($right['correlation_id'] ?? '')
            );
        });
        return array_slice($groups, 0, self::MAX_ERROR_GROUPS);
    }

    private static function key(string $value): string
    {
        return substr(sanitize_key($value), 0, 64);
    }

    private static function reference(string $value): string
    {
        $value = trim($value);
        return 1 === preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,63}\z/D', $value)
            ? $value
            : '';
    }

    /**
     * Budget the final backend-bound object. The backend adds these trusted
     * fields after request validation, so they must not appear in the request.
     *
     * @param array<string,mixed> $value
     * @param array<string,mixed> $settings
     */
    private static function backend_encoded_bytes(array $value, array $settings): int
    {
        $organization_id = self::reference((string) ($settings['organization_id'] ?? ''));
        $value['organization_id'] = '' !== $organization_id ? $organization_id : str_repeat('x', 64);
        $value['consent'] = 'explicit';
        $value['attribution'] = 'authenticated_install';
        $encoded = wp_json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        return is_string($encoded) ? strlen($encoded) : PHP_INT_MAX;
    }

    private static function timestamp(string $value): string
    {
        $value = trim($value);
        if ('' === $value || false === strtotime($value)) {
            return '';
        }
        return gmdate('c', (int) strtotime($value));
    }
}

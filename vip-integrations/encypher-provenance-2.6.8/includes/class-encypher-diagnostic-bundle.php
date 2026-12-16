<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/class-encypher-access.php';

/** Sanitized, bounded diagnostics for WordPress VIP support. */
final class DiagnosticBundle
{
    public static function register_hooks(): void
    {
        add_action('admin_post_encypher_export_diagnostics', [self::class, 'handle_export']);
    }

    public static function handle_export(): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS)) {
            wp_die(esc_html__('You are not allowed to export Encypher diagnostics.', 'encypher-provenance'));
        }
        check_admin_referer('encypher_export_diagnostics');
        $json = wp_json_encode(self::build(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (! is_string($json)) {
            wp_die(esc_html__('The diagnostic bundle could not be encoded.', 'encypher-provenance'));
        }
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="encypher-wordpress-diagnostics-' . gmdate('Ymd-His') . '.json"');
        echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download, not HTML.
        exit;
    }

    /** @return array<string,mixed> */
    public static function build(): array
    {
        $settings = get_option('encypher_provenance_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $entry = defined('ENCYPHER_PROVENANCE_PLUGIN_FILE') ? ENCYPHER_PROVENANCE_PLUGIN_FILE : dirname(__DIR__) . '/encypher-provenance.php';
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts -- authorized on-demand diagnostic sample of 20 newest attachments must not be hidden by front-end query filters; no public/request-loop query.
        $attachment_ids = get_posts([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'numberposts' => 20,
            'fields' => 'ids',
            'orderby' => 'modified',
            'order' => 'DESC',
            'no_found_rows' => true,
        ]);
        $attachments = [];
        foreach (is_array($attachment_ids) ? $attachment_ids : [] as $index => $attachment_id) {
            $attachment_id = (int) $attachment_id;
            $status = class_exists(AttachmentStatus::class) ? AttachmentStatus::resolve($attachment_id) : [];
            $local_path = get_attached_file($attachment_id);
            $local_hash = is_string($local_path) && is_file($local_path) && is_readable($local_path)
                ? 'sha256:' . hash_file('sha256', $local_path)
                : null;
            $public_hash = $index < 5 ? self::public_hash($attachment_id) : null;
            $attachments[] = [
                'attachment_id' => $attachment_id,
                'mime_type' => (string) get_post_mime_type($attachment_id),
                'status' => $status,
                'stored_signed_hash' => (string) ($status['signed_hash'] ?? ''),
                'local_file_hash' => $local_hash,
                'public_served_hash' => $public_hash,
            ];
        }

        return [
            'schema_version' => 1,
            'generated_at' => gmdate('c'),
            'plugin' => [
                'version' => defined('ENCYPHER_PROVENANCE_VERSION') ? ENCYPHER_PROVENANCE_VERSION : 'unknown',
                'build_sha256' => is_file($entry) ? hash_file('sha256', $entry) : null,
                'package_type' => self::package_type(),
            ],
            'environment' => [
                'wordpress_version' => isset($GLOBALS['wp_version']) ? (string) $GLOBALS['wp_version'] : '',
                'php_version' => PHP_VERSION,
                'vip' => defined('WPCOM_IS_VIP_ENV') || function_exists('wpcom_vip_purge_edge_cache_for_url'),
                'home_host' => (string) (wp_parse_url(home_url('/'), PHP_URL_HOST) ?: ''),
            ],
            'connection' => [
                'method' => sanitize_key((string) ($settings['connected_method'] ?? 'unknown')),
                'status' => sanitize_key((string) ($settings['connection_last_status'] ?? 'unknown')),
                'api_host' => (string) (wp_parse_url((string) ($settings['api_base_url'] ?? ''), PHP_URL_HOST) ?: ''),
                'health' => self::api_health((string) ($settings['api_base_url'] ?? '')),
                'organization_id' => sanitize_text_field((string) ($settings['organization_id'] ?? '')),
            ],
            'queue' => self::queue_projection(),
            'recent_failures' => self::recent_failures(),
            'attachments' => $attachments,
        ];
    }

    private static function package_type(): string
    {
        if (defined('WPCOM_IS_VIP_ENV')) return 'managed';
        if (file_exists(__DIR__ . '/class-encypher-provenance-updater.php')) return 'direct';
        return 'wordpress_org';
    }

    /** @return array<string,mixed> */
    private static function api_health(string $api_base): array
    {
        $root = preg_replace('#/api/v[0-9]+/?$#', '', rtrim($api_base, '/'));
        if (! is_string($root) || '' === $root) return ['status' => 'not_configured'];
        // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- Explicit administrator-triggered support export; bounded health probe is not on a render path.
        $response = wp_safe_remote_get($root . '/health', ['timeout' => 5, 'redirection' => 0, 'limit_response_size' => 4096]);
        if (is_wp_error($response)) return ['status' => 'unavailable', 'error_code' => sanitize_key($response->get_error_code())];
        return ['status' => 200 === (int) wp_remote_retrieve_response_code($response) ? 'healthy' : 'unhealthy', 'http_status' => (int) wp_remote_retrieve_response_code($response)];
    }

    /**
     * Queue depth and the legacy events an upgrading site still carries.
     *
     * Signing work lives in an indexed table, so this reports row counts by
     * state rather than the size of the core cron array.
     *
     * @return array<string,mixed>
     */
    private static function queue_projection(): array
    {
        $cron = function_exists('_get_cron_array') ? _get_cron_array() : [];
        $legacy = 0;
        $worker_events = 0;
        foreach (is_array($cron) ? $cron : [] as $hooks) {
            if (! is_array($hooks)) {
                continue;
            }
            foreach ([SigningQueue::LEGACY_SIGN_HOOK, SigningQueue::LEGACY_WATCHDOG_HOOK] as $retired) {
                $legacy += isset($hooks[$retired]) && is_array($hooks[$retired]) ? count($hooks[$retired]) : 0;
            }
            foreach ([SigningQueue::WORKER_HOOK, SigningQueue::WORKER_KICK_HOOK] as $current) {
                $worker_events += isset($hooks[$current]) && is_array($hooks[$current]) ? count($hooks[$current]) : 0;
            }
        }
        $states = SigningQueue::state_counts();
        return [
            'queued_jobs' => array_sum($states),
            'queued_jobs_by_state' => $states,
            'worker_events' => $worker_events,
            'legacy_events' => $legacy,
            'wp_cron_disabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private static function recent_failures(): array
    {
        $entries = class_exists(ErrorLog::class) ? array_slice(ErrorLog::get_raw_log(), 0, 20) : [];
        return array_map(static fn (array $entry): array => [
            'timestamp' => sanitize_text_field((string) ($entry['timestamp'] ?? '')),
            'object_id' => max(0, (int) ($entry['post_id'] ?? 0)),
            'error_code' => sanitize_key((string) ($entry['error_code'] ?? '')),
            'context' => sanitize_key((string) ($entry['context'] ?? '')),
            'correlation_id' => sanitize_text_field((string) ($entry['correlation_id'] ?? '')),
        ], $entries);
    }

    private static function public_hash(int $attachment_id): ?string
    {
        $url = class_exists(VipMediaDelivery::class) ? VipMediaDelivery::signed_url($attachment_id) : wp_get_attachment_url($attachment_id);
        if (! is_string($url) || '' === $url) return null;
        // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- Explicit administrator-triggered support export; bounded served-byte read is not on a render path.
        $response = wp_safe_remote_get($url, ['timeout' => 10, 'redirection' => 2, 'limit_response_size' => 10 * 1024 * 1024 + 1]);
        if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) return null;
        $body = wp_remote_retrieve_body($response);
        if (! is_string($body) || '' === $body || strlen($body) > 10 * 1024 * 1024) return null;
        return 'sha256:' . hash('sha256', $body);
    }
}

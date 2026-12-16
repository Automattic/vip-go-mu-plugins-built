<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/class-encypher-access.php';
if (! class_exists(ReportUrl::class, false)) {
    require_once __DIR__ . '/class-encypher-report-url.php';
}

/**
 * Signed handoff: a one-time JSON export of an exact committed generation.
 *
 * Archive signing lives in ArchiveSigning. This file owns the export that
 * hands a signed article to somebody outside WordPress, and never writes
 * signing result metadata.
 */
final class NewsroomOperations
{
    public const HANDOFF_ACTION = 'encypher_newsroom_handoff';
    public const HANDOFF_DOWNLOAD_ACTION = 'encypher_newsroom_handoff_download';
    public const HANDOFF_EXPIRE_ACTION = 'encypher_newsroom_handoff_expire';
    private const LOG_OPTION = 'encypher_newsroom_operation_log';
    private const HANDOFF_OPTION_PREFIX = 'encypher_handoff_';
    private const MAX_LOG = 50;
    /** Signed items one handoff search returns. */
    public const SEARCH_LIMIT = 20;

    public function register_hooks(): void
    {
        add_action('admin_post_' . self::HANDOFF_ACTION, [$this, 'handle_create_handoff']);
        add_action('admin_post_' . self::HANDOFF_DOWNLOAD_ACTION, [$this, 'handle_download_handoff']);
        add_action(self::HANDOFF_EXPIRE_ACTION, [self::class, 'expire_handoff']);
    }

    public static function available(): bool
    {
        return Capabilities::allows(Capabilities::ADVANCED_SIGNING);
    }

    /**
     * Signed items whose title matches a search term, newest first.
     *
     * A newsroom with fifty thousand signed articles cannot pick one from a
     * list, so the export asks for a few letters of the headline and reads a
     * small bounded window instead.
     *
     * @return list<\WP_Post>
     */
    public static function search_signed_items(string $term): array
    {
        $term = trim($term);
        if ('' === $term || ! function_exists('get_posts')) {
            return [];
        }
        $settings = get_option('encypher_provenance_settings', []);
        $post_types = is_array($settings) && isset($settings['post_types']) && is_array($settings['post_types'])
            ? array_values(array_filter(array_map('sanitize_key', $settings['post_types'])))
            : [];
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts -- authorized on-demand bounded title search must select committed exports independently of front-end query filters; no anonymous query loop.
        $posts = get_posts([
            'post_type' => [] !== $post_types ? $post_types : ['post', 'page'],
            'post_status' => 'publish',
            'numberposts' => self::SEARCH_LIMIT,
            'orderby' => 'modified',
            'order' => 'DESC',
            's' => $term,
            'search_columns' => ['post_title'],
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded search on an authorized, on-demand screen; both predicates define committed export eligibility.
            'meta_query' => [
                'relation' => 'AND',
                ['key' => '_encypher_provenance_generation', 'compare' => 'EXISTS'],
                ['key' => '_encypher_provenance_generation_pending', 'compare' => 'NOT EXISTS'],
            ],
        ]);
        return is_array($posts) ? array_values($posts) : [];
    }

    /**
     * Create a one-time JSON handoff from the committed generation only.
     *
     * @return array{token:string,filename:string}|\WP_Error
     */
    public static function create_handoff(int $post_id, int $actor_id)
    {
        if (! Capabilities::allows(Capabilities::ADVANCED_SIGNING)) {
            return new \WP_Error('encypher_handoff_not_entitled', __('Signed exports are not enabled for this organization.', 'encypher-provenance'));
        }
        if (
            $post_id <= 0
            || $actor_id <= 0
            || $actor_id !== (int) get_current_user_id()
            || ! current_user_can(Access::MANAGE_SETTINGS)
            || ! current_user_can('edit_post', $post_id)
        ) {
            return new \WP_Error('encypher_handoff_forbidden', __('You cannot export this post.', 'encypher-provenance'));
        }
        $generation = self::token((string) get_post_meta($post_id, '_encypher_provenance_generation', true), 128);
        $document_id = self::token((string) get_post_meta($post_id, '_encypher_provenance_document_id', true), 255);
        $pending = trim((string) get_post_meta($post_id, '_encypher_provenance_generation_pending', true));
        if ('' === $generation || '' === $document_id || '' !== $pending) {
            return new \WP_Error('encypher_handoff_not_committed', __('Sign the current post version before creating an export.', 'encypher-provenance'));
        }
        if (! class_exists(RslExport::class) || ! RslExport::has_current_committed_text_provenance($post_id)) {
            return new \WP_Error('encypher_handoff_content_changed', __('The published content no longer matches the last signed version. Sign the current version first.', 'encypher-provenance'));
        }
        $signed_text = (string) get_post_meta($post_id, '_encypher_signed_text', true);
        if ('' === $signed_text) {
            return new \WP_Error('encypher_handoff_missing_snapshot', __('The saved signed content is unavailable.', 'encypher-provenance'));
        }
        if ([] === EditorialMetadata::reader_payload_for_post($post_id)) {
            return new \WP_Error(
                'encypher_handoff_unconfirmed_editorial',
                __('Article details are not linked to this signed version. Sign the current version again before creating an export.', 'encypher-provenance')
            );
        }

        $payload = [
            'schema' => 'https://encypher.com/schemas/wordpress/newsroom-handoff/1',
            'created_at' => gmdate('c'),
            'source' => [
                'install_id' => InstallIdentity::ensure(),
                'post_id' => $post_id,
            ],
            'committed_result' => [
                'generation' => $generation,
                'document_id' => $document_id,
                'instance_id' => self::token((string) get_post_meta($post_id, '_encypher_provenance_instance_id', true), 255),
                'verification_url' => esc_url_raw(
                    ReportUrl::build(
                        (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true)
                    ),
                    ['https']
                ),
                'signed_at' => substr(sanitize_text_field((string) get_post_meta($post_id, '_encypher_provenance_last_signed', true)), 0, 40),
                'content_sha256' => hash('sha256', $signed_text),
                'signed_content' => $signed_text,
                'editorial_ninjs' => self::decoded_meta($post_id, EditorialMetadata::SIGNED_NINJS_META_KEY),
                'reader_display_policy' => self::decoded_meta($post_id, EditorialMetadata::SIGNED_READER_DISPLAY_META_KEY),
                'editorial_binding' => self::decoded_meta($post_id, EditorialMetadata::SIGNED_BINDING_META_KEY),
                'rights_evidence' => self::decoded_meta($post_id, '_encypher_signed_rights_evidence'),
            ],
        ];
        $canonical = function_exists('wp_json_encode')
            ? wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- standalone test fallback; supported WordPress runtimes always provide wp_json_encode().
        if (! is_string($canonical)) {
            return new \WP_Error('encypher_handoff_encode_failed', __('The signed export could not be encoded.', 'encypher-provenance'));
        }
        $payload['digest'] = ['algorithm' => 'sha256', 'value' => hash('sha256', $canonical)];

        $filename = sanitize_file_name('encypher-signed-export-' . $post_id . '-' . substr($generation, 0, 12) . '.json');
        $expires_at = time() + (15 * MINUTE_IN_SECONDS);
        $token = '';
        $key = '';
        $stored = [
            'actor_id' => $actor_id,
            'post_id' => $post_id,
            'filename' => $filename,
            'payload' => $payload,
            'expires_at' => $expires_at,
        ];
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $candidate = bin2hex(random_bytes(24));
            } catch (\Throwable $error) {
                return new \WP_Error('encypher_handoff_random_failed', __('The signed export could not be secured.', 'encypher-provenance'));
            }
            $candidate_key = self::HANDOFF_OPTION_PREFIX . hash('sha256', $candidate);
            if (add_option($candidate_key, $stored, '', false)) {
                $token = $candidate;
                $key = $candidate_key;
                break;
            }
        }
        if ('' === $token) {
            return new \WP_Error('encypher_handoff_store_failed', __('WordPress could not store the one-time export.', 'encypher-provenance'));
        }
        $scheduled = wp_schedule_single_event($expires_at, self::HANDOFF_EXPIRE_ACTION, [$key], true);
        if (false === $scheduled || (function_exists('is_wp_error') && is_wp_error($scheduled))) {
            self::compare_delete_option($key, $stored);
            return new \WP_Error('encypher_handoff_expiry_failed', __('WordPress could not schedule secure export expiry.', 'encypher-provenance'));
        }
        self::record('handoff_created', ['post_id' => $post_id, 'generation' => $generation], $actor_id);
        return ['token' => $token, 'filename' => $filename];
    }

    public function handle_create_handoff(): void
    {
        self::require_manager(self::HANDOFF_ACTION);
        $post_id = isset($_POST['post_id']) ? (int) $_POST['post_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- require_manager() verifies this handler's HANDOFF_ACTION nonce immediately above.
        $result = self::create_handoff($post_id, (int) get_current_user_id());
        if (is_wp_error($result)) {
            wp_safe_redirect(add_query_arg(['page' => 'encypher-advanced', 'encypher_handoff_error' => $result->get_error_code()], admin_url('admin.php')) . '#encypher-handoff-title');
            exit;
        }
        $url = add_query_arg([
            'action' => self::HANDOFF_DOWNLOAD_ACTION,
            'token' => $result['token'],
            '_wpnonce' => wp_create_nonce(self::HANDOFF_DOWNLOAD_ACTION . ':' . $result['token']),
        ], admin_url('admin-post.php'));
        wp_safe_redirect($url);
        exit;
    }

    public function handle_download_handoff(): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS)) {
            wp_die(esc_html__('You cannot download this signed export.', 'encypher-provenance'));
        }
        $token = isset($_GET['token']) ? strtolower(sanitize_text_field(wp_unslash($_GET['token']))) : '';
        check_admin_referer(self::HANDOFF_DOWNLOAD_ACTION . ':' . $token);
        $stored = self::claim_handoff($token);
        if (is_wp_error($stored)) {
            if ('encypher_handoff_forbidden' === $stored->get_error_code()) {
                wp_die(esc_html($stored->get_error_message()));
            }
            wp_safe_redirect(add_query_arg([
                'page' => 'encypher-advanced',
                'encypher_handoff_error' => $stored->get_error_code(),
            ], admin_url('admin.php')));
            exit;
        }
        $encoded = function_exists('wp_json_encode')
            ? wp_json_encode($stored['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : json_encode($stored['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- standalone test fallback; supported WordPress runtimes always provide wp_json_encode().
        if (! is_string($encoded)) {
            wp_die(esc_html__('The signed export could not be encoded.', 'encypher-provenance'));
        }
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name((string) ($stored['filename'] ?? 'encypher-signed-export.json')) . '"');
        header('X-Content-Type-Options: nosniff');
        echo $encoded; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download, encoded above.
        exit;
    }

    /** @return array{filename:string,payload:array<string,mixed>}|\WP_Error */
    public static function claim_handoff(string $token)
    {
        $token = strtolower(trim($token));
        if (1 !== preg_match('/\A[a-f0-9]{48}\z/D', $token)) {
            return new \WP_Error('encypher_handoff_invalid', __('This export link is invalid.', 'encypher-provenance'));
        }
        $key = self::HANDOFF_OPTION_PREFIX . hash('sha256', $token);
        $stored = get_option($key, null);
        if (! is_array($stored) || ! is_array($stored['payload'] ?? null)) {
            return new \WP_Error('encypher_handoff_consumed', __('This export expired or was already downloaded.', 'encypher-provenance'));
        }
        $actor_id = (int) ($stored['actor_id'] ?? 0);
        $post_id = (int) ($stored['post_id'] ?? 0);
        if ((int) ($stored['expires_at'] ?? 0) <= time()) {
            self::compare_delete_option($key, $stored);
            return new \WP_Error('encypher_handoff_expired', __('This export has expired.', 'encypher-provenance'));
        }
        if (
            $actor_id <= 0
            || $post_id <= 0
            || $actor_id !== (int) get_current_user_id()
            || ! current_user_can(Access::MANAGE_SETTINGS)
            || ! current_user_can('edit_post', $post_id)
        ) {
            return new \WP_Error('encypher_handoff_forbidden', __('You cannot download this signed export.', 'encypher-provenance'));
        }
        if (! self::compare_delete_option($key, $stored)) {
            return new \WP_Error('encypher_handoff_consumed', __('This export expired or was already downloaded.', 'encypher-provenance'));
        }
        return [
            'filename' => sanitize_file_name((string) ($stored['filename'] ?? 'encypher-signed-export.json')),
            'payload' => $stored['payload'],
        ];
    }

    public static function expire_handoff(string $key): void
    {
        if (1 === preg_match('/\A' . self::HANDOFF_OPTION_PREFIX . '[a-f0-9]{64}\z/D', $key)) {
            delete_option($key);
        }
    }

    /** @param mixed $expected */
    private static function compare_delete_option(string $key, $expected): bool
    {
        global $wpdb;
        if (
            isset($wpdb)
            && is_object($wpdb)
            && isset($wpdb->options)
            && method_exists($wpdb, 'delete')
            && function_exists('maybe_serialize')
        ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- exact serialized-value match is the one-time claim CAS.
            $deleted = $wpdb->delete(
                $wpdb->options,
                ['option_name' => $key, 'option_value' => maybe_serialize($expected)],
                ['%s', '%s']
            );
            if (1 !== $deleted) {
                return false;
            }
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete($key, 'options');
                wp_cache_delete('notoptions', 'options');
            }
            return true;
        }
        if (get_option($key, null) !== $expected) {
            return false;
        }
        return false !== delete_option($key);
    }

    /** @return array<int,array<string,mixed>> */
    public static function recent_operations(): array
    {
        $stored = get_option(self::LOG_OPTION, []);
        return is_array($stored) ? array_slice(array_values(array_filter($stored, 'is_array')), 0, self::MAX_LOG) : [];
    }

    /** @return array<string,mixed> */
    public static function policy_snapshot(): array
    {
        $settings = get_option('encypher_provenance_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $snapshot = Capabilities::snapshot();
        return [
            'organization_id' => (string) ($snapshot['organization_id'] ?? ''),
            'rights_profile_version' => substr(sanitize_text_field((string) ($settings['rights_profile_version'] ?? '')), 0, 64),
            'protected_publish' => ! array_key_exists('protected_publish_enabled', $settings)
                || ! empty($settings['protected_publish_enabled']),
            'checked_at' => max(0, (int) ($snapshot['checked_at'] ?? 0)),
        ];
    }

    /** @param array<string,mixed> $details */
    private static function record(string $type, array $details, int $actor_id): void
    {
        $log = self::recent_operations();
        array_unshift($log, [
            'type' => sanitize_key($type),
            'details' => array_intersect_key($details, array_flip(['post_id', 'generation'])),
            'actor_id' => max(0, $actor_id),
            'created_at' => gmdate('c'),
        ]);
        update_option(self::LOG_OPTION, array_slice($log, 0, self::MAX_LOG), false);
    }

    private static function require_manager(string $action): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS) || ! self::available()) {
            wp_die(esc_html__('You cannot create a signed export on this site.', 'encypher-provenance'));
        }
        check_admin_referer($action);
    }

    /** @return array<string,mixed>|array<int,mixed>|null */
    private static function decoded_meta(int $post_id, string $key)
    {
        $value = get_post_meta($post_id, $key, true);
        if (is_array($value)) {
            return $value;
        }
        if (! is_string($value) || '' === trim($value)) {
            return null;
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : null;
    }

    private static function token(string $value, int $max): string
    {
        $value = trim($value);
        if ('' === $value || strlen($value) > $max || 1 !== preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:~-]*\z/D', $value)) {
            return '';
        }
        return $value;
    }
}

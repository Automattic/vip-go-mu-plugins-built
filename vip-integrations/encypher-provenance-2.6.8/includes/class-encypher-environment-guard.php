<?php
/**
 * Installation identity, clone detection, and non-production signing safety.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

use WP_Error;

if (! defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/class-encypher-access.php';
if (! class_exists(SigningQueue::class, false)) {
    require_once __DIR__ . '/class-encypher-signing-queue.php';
}

final class EnvironmentGuard
{
    public const IDENTITY_OPTION = 'encypher_provenance_installation_identity';

    /** Where the recorded consent to upload complete media files lives. */
    public const UPLOAD_CONSENT_OPTION = 'encypher_provenance_full_asset_upload_consent';

    /**
     * Consent is version-scoped: the 2.6.0 upgrade asks again, because the
     * carried-over 2.5.x default was pre-checked and never explicitly agreed.
     */
    public const UPLOAD_CONSENT_VERSION = '2.6.0';

    /** Separate from background-written settings; absent means signing is on. */
    public const SIGNING_ENABLED_OPTION = 'encypher_provenance_signing_enabled';

    /** Error code for a refusal because an administrator paused signing. */
    public const SIGNING_PAUSED_ERROR_CODE = 'encypher_signing_paused';

    /**
     * Whether anonymous readers may make this site send published media data
     * to Encypher for a check. Separate from signing, upload scans and the
     * background-written settings array; absent or malformed means off.
     */
    public const PUBLIC_MEDIA_CHECKS_OPTION = 'encypher_provenance_public_media_checks_enabled';

    /** Error code for a reader media check refused because the choice is off. */
    public const PUBLIC_MEDIA_CHECKS_DISABLED_ERROR_CODE = 'public_media_checks_disabled';

    public function register_hooks(): void
    {
        add_action('init', [self::class, 'ensure_identity'], 5);
        add_action('admin_notices', [$this, 'render_notice']);
        add_action('admin_post_encypher_mark_staging_clone', [$this, 'mark_staging_clone']);
        add_action('admin_post_encypher_rebind_installation', [$this, 'rebind_installation']);
        add_action(
            'update_option_encypher_provenance_settings',
            [self::class, 'capture_upload_consent'],
            10,
            2
        );
        add_action(
            'update_option_' . self::SIGNING_ENABLED_OPTION,
            [self::class, 'observe_signing_switch'],
            10,
            2
        );
    }

    /**
     * Whether a site administrator has paused all new signing.
     *
     * Read the dedicated option past the object cache. Long-running requests
     * must observe a pause committed after they loaded their settings.
     * Background settings writes cannot overwrite this administrator choice.
     */
    public static function signing_paused(): bool
    {
        return self::pauses_signing(self::stored_dedicated_option(self::SIGNING_ENABLED_OPTION));
    }

    /**
     * Whether a site administrator has turned public media checks on.
     *
     * Read on every call from the stored row, past the object cache, so a
     * worker or a long request observes a switch-off committed by another
     * request before its next reader upload. Only an explicit true, 1 or '1'
     * counts. An absent row, any other value or a failed read is off, on
     * every site, managed and WordPress VIP included.
     */
    public static function public_media_checks_allowed(): bool
    {
        return self::enables_public_media_checks(self::stored_dedicated_option(self::PUBLIC_MEDIA_CHECKS_OPTION));
    }

    /**
     * Whether a stored or submitted value turns public media checks on.
     *
     * @param mixed $value
     */
    private static function enables_public_media_checks($value): bool
    {
        return in_array($value, [true, 1, '1'], true);
    }

    /**
     * The value the Settings form stores for the public media checks choice.
     *
     * The control posts an explicit '0' through its hidden field and '1' when
     * ticked. A submission that does not carry the field (null) is not a
     * choice: it keeps the stored choice, re-read past the cache, so neither
     * a partial form nor a stale cached value can turn the choice on or erase
     * it. A failed read keeps it off.
     *
     * update_option() next compares this value with get_option() and skips
     * the write when they match. A stale cached copy would make an explicit
     * change look like no change, so the cached copies are dropped here and
     * that comparison reads the stored row. The fresh read above it also
     * sends later reads to the primary on routed database hosts.
     *
     * @param mixed $value
     */
    public static function sanitize_public_media_checks($value): bool
    {
        $stored = self::public_media_checks_allowed();
        self::forget_cached_option(self::PUBLIC_MEDIA_CHECKS_OPTION);
        if (null === $value) {
            return $stored;
        }

        return self::enables_public_media_checks($value);
    }

    /** Drop every cached copy of an option, so the next read uses the row. */
    private static function forget_cached_option(string $option): void
    {
        if (! function_exists('wp_cache_delete')) {
            return;
        }
        wp_cache_delete($option, 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }

    /** The refusal every public reader media check returns while the choice is off. */
    public static function public_media_checks_disabled_error(): WP_Error
    {
        return new WP_Error(
            self::PUBLIC_MEDIA_CHECKS_DISABLED_ERROR_CODE,
            __('Public media checks are off for this site, so no new media check request is sent to Encypher. A site administrator can turn them on under Encypher > Settings > Images and media > Allow public media checks. Text verification and signing are not affected.', 'encypher-provenance'),
            ['status' => 403]
        );
    }

    /**
     * Whether a stored switch value says signing is paused.
     *
     * @param mixed $enabled Null represents an absent option.
     */
    public static function pauses_signing($enabled): bool
    {
        return null !== $enabled && ! in_array($enabled, [true, 1, '1'], true);
    }

    /** The refusal every signing path returns while signing is paused. */
    public static function paused_error(): WP_Error
    {
        return new WP_Error(
            self::SIGNING_PAUSED_ERROR_CODE,
            __('Signing is paused for this site. A site administrator can turn it back on under Encypher > Settings > Enable signing. Queued work waits and resumes then; existing signatures and verification are unchanged.', 'encypher-provenance'),
            ['status' => 409]
        );
    }

    /**
     * Resume queued work as soon as an administrator turns signing back on.
     *
     * Only the queue's own rows and the current archive run are woken. Posts
     * published while signing was paused were never queued, so turning it on
     * again does not sign them in bulk.
     *
     * @param mixed $old_value
     * @param mixed $new_value
     */
    public static function observe_signing_switch($old_value, $new_value): void
    {
        if (! self::pauses_signing($old_value) || self::pauses_signing($new_value)) {
            return;
        }
        if (
            function_exists('wp_next_scheduled')
            && function_exists('wp_schedule_single_event')
            && ! wp_next_scheduled(SigningQueue::WORKER_KICK_HOOK)
        ) {
            wp_schedule_single_event(time(), SigningQueue::WORKER_KICK_HOOK);
        }
        if (class_exists(ArchiveSigning::class, false)) {
            ArchiveSigning::wake_after_signing_resumed();
        }
    }

    /**
     * A dedicated option row, read past every cache.
     *
     * @return mixed Null when not yet saved; false when the read failed.
     */
    private static function stored_dedicated_option(string $option)
    {
        global $wpdb;
        if (
            is_object($wpdb)
            && isset($wpdb->options)
            && is_string($wpdb->options)
            && '' !== $wpdb->options
            && is_callable([$wpdb, 'prepare'])
            && is_callable([$wpdb, 'get_row'])
        ) {
            // HyperDB can otherwise read a replica that still has the old consent.
            if (self::PUBLIC_MEDIA_CHECKS_OPTION === $option && is_callable([$wpdb, 'send_reads_to_masters'])) {
                $wpdb->send_reads_to_masters();
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a choice saved by another request must stop this one; the options table name comes from wpdb.
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
                $option
            ), ARRAY_A);
            // get_var() collapses the stored false value ('') to null.
            // Read a row so an explicit off stays distinct from no option.
            if (is_array($row) && array_key_exists('option_value', $row)) {
                return $row['option_value'];
            }
            return ! empty($wpdb->last_error) ? false : null;
        }
        return function_exists('get_option') ? get_option($option, null) : null;
    }

    /**
     * The one gate every signing path passes before content leaves WordPress.
     *
     * Text, media, deferred attachment and post-media work, and the
     * WordPress/ai filter all call this. A site whose administrator paused
     * signing signs nothing, whatever settings the caller holds: the pause is
     * read from the stored row. A clone or unapproved non-production install
     * cannot sign at all; a request that would send complete media bytes
     * additionally needs recorded upload consent.
     *
     * @param string                   $scope              'text' or 'media', for the caller's own logging.
     * @param bool                     $uploads_full_asset Whether complete asset bytes would leave this site.
     * @param array<string,mixed>|null $settings
     * @return true|WP_Error
     */
    public static function guard_signing(string $scope, bool $uploads_full_asset = false, ?array $settings = null)
    {
        unset($scope);
        if (self::signing_paused()) {
            return self::paused_error();
        }
        if (null === $settings || ! is_array($settings)) {
            $loaded = get_option('encypher_provenance_settings', []);
            $settings = is_array($loaded) ? $loaded : [];
        }

        if (! self::signing_allowed($settings)) {
            return new WP_Error(
                'encypher_environment_signing_blocked',
                __('Signing is disabled for this site environment or suspected clone.', 'encypher-provenance'),
                ['status' => 403]
            );
        }

        if ($uploads_full_asset && ! self::full_asset_upload_allowed($settings)) {
            return new WP_Error(
                'encypher_upload_consent_required',
                __('Sending complete media files to Encypher needs a site administrator to turn complete-file upload on again.', 'encypher-provenance'),
                ['status' => 403]
            );
        }

        return true;
    }

    /**
     * Whether complete media files may be sent for signing right now.
     *
     * The stored setting is the live answer. The separate consent record is
     * what the 2.6.0 migration consults before it lets a value carried over
     * from 2.5.x stay on, so a site whose administrator never agreed starts
     * from off.
     *
     * @param array<string,mixed>|null $settings
     */
    public static function full_asset_upload_allowed(?array $settings = null): bool
    {
        if (null === $settings || ! is_array($settings)) {
            $loaded = get_option('encypher_provenance_settings', []);
            $settings = is_array($loaded) ? $loaded : [];
        }

        return ! empty($settings['allow_full_asset_upload']);
    }

    /**
     * The recorded consent to upload complete media files.
     *
     * @return array{version:string,user_id:int,at:string}|null
     */
    public static function upload_consent(): ?array
    {
        $stored = get_option(self::UPLOAD_CONSENT_OPTION, []);
        if (! is_array($stored) || '' === (string) ($stored['version'] ?? '')) {
            return null;
        }

        return [
            'version' => (string) $stored['version'],
            'user_id' => (int) ($stored['user_id'] ?? 0),
            'at' => (string) ($stored['at'] ?? ''),
        ];
    }

    /** Whether consent exists for the current consent version. */
    public static function upload_consent_recorded(): bool
    {
        $consent = self::upload_consent();

        return null !== $consent && hash_equals(self::UPLOAD_CONSENT_VERSION, $consent['version']);
    }

    /**
     * Record that an administrator turned complete-file upload on.
     */
    public static function record_upload_consent(int $user_id): void
    {
        update_option(
            self::UPLOAD_CONSENT_OPTION,
            [
                'version' => self::UPLOAD_CONSENT_VERSION,
                'user_id' => max(0, $user_id),
                'at' => gmdate('c'),
            ],
            false
        );
    }

    /**
     * Observe the settings save that turns complete-file upload on or off.
     *
     * Consent belongs to the administrator who ticked the control, on whichever
     * screen saved it, so this watches the option rather than one form handler.
     *
     * @param mixed $old_value
     * @param mixed $new_value
     */
    public static function capture_upload_consent($old_value, $new_value): void
    {
        $was_on = is_array($old_value) && ! empty($old_value['allow_full_asset_upload']);
        $is_on = is_array($new_value) && ! empty($new_value['allow_full_asset_upload']);
        if ($is_on === $was_on) {
            return;
        }
        if (! $is_on) {
            delete_option(self::UPLOAD_CONSENT_OPTION);
            return;
        }
        if (! function_exists('current_user_can') || ! current_user_can(Access::MANAGE_SETTINGS)) {
            return;
        }
        self::record_upload_consent(function_exists('get_current_user_id') ? (int) get_current_user_id() : 0);
    }

    /**
     * This installation's recorded identity, recorded now if there is none.
     *
     * Recording writes, so only an administrator's request, cron, WP-CLI or
     * activation does it. A reader's request before then gets this
     * installation as it is, with no id yet: it matches itself, so it is not
     * read as a clone.
     *
     * @return array<string,mixed>
     */
    public static function ensure_identity(): array
    {
        $stored = get_option(self::IDENTITY_OPTION, []);
        if (! is_array($stored) || empty($stored['installation_id'])) {
            $stored = self::current_identity();
            $stored['mode'] = 'primary';
            if (! SigningQueue::background_context()) {
                $stored['installation_id'] = '';
                return $stored;
            }
            $stored['installation_id'] = function_exists('wp_generate_uuid4')
                ? wp_generate_uuid4()
                : hash('sha256', uniqid('encypher-', true));
            $stored['bound_at'] = gmdate('c');
            update_option(self::IDENTITY_OPTION, $stored, false);
        }
        return $stored;
    }

    /**
     * @return array<string,mixed>
     */
    private static function current_identity(): array
    {
        // Read every fact defensively: activation and CLI contexts can reach
        // this before the multisite helpers are available, and a fatal here
        // would take signing down instead of closing it.
        $multisite = function_exists('is_multisite') && is_multisite();
        $home_url = function_exists('home_url') ? (string) home_url('/') : '';

        return [
            'home_url' => rtrim($home_url, '/'),
            'environment' => function_exists('wp_get_environment_type')
                ? (string) wp_get_environment_type()
                : 'production',
            'multisite' => $multisite,
            'network_id' => $multisite && function_exists('get_current_network_id')
                ? (int) get_current_network_id()
                : 0,
            'blog_id' => $multisite && function_exists('get_current_blog_id')
                ? (int) get_current_blog_id()
                : 0,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public static function status(): array
    {
        $stored = self::ensure_identity();
        $current = self::current_identity();
        $mismatch = false;
        foreach (['home_url', 'multisite', 'network_id', 'blog_id'] as $field) {
            if (($stored[$field] ?? null) !== ($current[$field] ?? null)) {
                $mismatch = true;
                break;
            }
        }

        $environment = (string) $current['environment'];
        $non_production = in_array($environment, ['local', 'development', 'staging'], true);
        $mode = (string) ($stored['mode'] ?? 'primary');

        return [
            'installation_id' => (string) ($stored['installation_id'] ?? ''),
            'bound_home_url' => (string) ($stored['home_url'] ?? ''),
            'current_home_url' => (string) $current['home_url'],
            'environment' => $environment,
            'mode' => $mode,
            'clone_suspected' => $mismatch,
            'non_production' => $non_production,
            'network_id' => (int) $current['network_id'],
            'blog_id' => (int) $current['blog_id'],
        ];
    }

    /**
     * Signing is closed on suspected clones and deliberate staging clones.
     * Local/development/staging installs require one explicit local opt-in.
     *
     * @param array<string,mixed>|null $settings
     */
    public static function signing_allowed(?array $settings = null): bool
    {
        $status = self::status();
        if (! empty($status['clone_suspected']) || 'staging_clone' === $status['mode']) {
            return false;
        }
        if (empty($status['non_production'])) {
            return true;
        }
        if (null === $settings) {
            $settings = get_option('encypher_provenance_settings', []);
        }
        return is_array($settings) && ! empty($settings['allow_non_production_signing']);
    }

    public function mark_staging_clone(): void
    {
        $this->authorize_action('encypher_mark_staging_clone');
        $previous = self::ensure_identity();
        $identity = self::current_identity();
        $identity['installation_id'] = function_exists('wp_generate_uuid4')
            ? wp_generate_uuid4()
            : hash('sha256', uniqid('encypher-', true));
        $identity['parent_installation_id'] = (string) ($previous['installation_id'] ?? '');
        $identity['mode'] = 'staging_clone';
        $identity['bound_at'] = gmdate('c');
        update_option(self::IDENTITY_OPTION, $identity, false);
        $this->redirect_with_state('staging-clone');
    }

    public function rebind_installation(): void
    {
        $this->authorize_action('encypher_rebind_installation');
        $previous = self::ensure_identity();
        $identity = self::current_identity();
        $identity['installation_id'] = (string) ($previous['installation_id'] ?? '');
        $identity['mode'] = 'primary';
        $identity['bound_at'] = gmdate('c');
        update_option(self::IDENTITY_OPTION, $identity, false);
        $this->redirect_with_state('rebound');
    }

    private function authorize_action(string $action): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS)) {
            wp_die(esc_html__('You are not allowed to change the Encypher installation identity.', 'encypher-provenance'), '', ['response' => 403]);
        }
        check_admin_referer($action);
    }

    private function redirect_with_state(string $state): void
    {
        wp_safe_redirect(add_query_arg([
            'page' => 'encypher',
            'encypher_environment' => $state,
        ], admin_url('admin.php')));
        exit;
    }

    public function render_notice(): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS)) {
            return;
        }
        $status = self::status();
        if (empty($status['clone_suspected']) && 'staging_clone' !== $status['mode']) {
            return;
        }
        $rebind_url = wp_nonce_url(admin_url('admin-post.php?action=encypher_rebind_installation'), 'encypher_rebind_installation');

        if ('staging_clone' === $status['mode']) {
            echo '<div class="notice notice-info"><p>';
            echo esc_html__('Encypher signing is disabled because this installation is marked as a staging clone. Existing provenance remains visible and read-only.', 'encypher-provenance');
            echo '</p><p>';
            echo esc_html__('If this is an independent site, connect it separately. New signing requires its own Encypher connection and explicit approval under WordPress behavior > Non-production signing.', 'encypher-provenance');
            echo '</p><p>';
            echo '<a class="button button-primary" href="' . esc_url($rebind_url) . '">' . esc_html__('Connect this as a separate site', 'encypher-provenance') . '</a>';
            echo '</p></div>';
            return;
        }

        $staging_url = wp_nonce_url(admin_url('admin-post.php?action=encypher_mark_staging_clone'), 'encypher_mark_staging_clone');
        echo '<div class="notice notice-warning"><p><strong>';
        echo esc_html__('Encypher detected a site clone or domain change. Signing is paused.', 'encypher-provenance');
        echo '</strong></p><p>';
        echo '<a class="button" href="' . esc_url($staging_url) . '">' . esc_html__('This is a staging clone', 'encypher-provenance') . '</a> ';
        echo '<a class="button button-primary" href="' . esc_url($rebind_url) . '">' . esc_html__('This site moved', 'encypher-provenance') . '</a>';
        echo '</p></div>';
    }
}

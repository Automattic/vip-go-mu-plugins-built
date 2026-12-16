<?php
/**
 * VIP-injected connection configuration. Secrets never enter WordPress options.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

final class Config
{
    public const CONSTANT_NAME = 'VIP_ENCYPHER_PROVENANCE_CONFIG';
    public const REQUIRED_FIELDS = ['api_key', 'organization_id'];
    public const SENSITIVE_FIELDS = ['api_key'];

    /** Fields supplied by deployment configuration, never by saved preferences. */
    private const CONNECTION_FIELDS = [
        'api_key', 'organization_id', 'api_base_url', 'credential_origin',
        'credential_class', 'credential_host', 'credential_expires_at',
        'credential_development_origin', 'credential_bound', 'credential_revoked',
        'credential_binding', 'credential_revoked_binding',
        'credential_expired_at', 'connected_method', 'network_connection_required',
        'connect_session_id', 'connect_redemption_token', 'connect_device_code',
        'connect_url', 'connect_intent', 'connect_expires_at',
    ];

    /** Authenticated account facts must not survive a configuration identity change. */
    private const ACCOUNT_FIELDS = [
        'organization_name', 'account_id', 'account_email', 'tier', 'plan_name',
        'features', 'add_ons', 'usage', 'identity_profiles',
        'identity_profiles_expires_at', 'default_identity_profile_id',
    ];

    public static function is_managed(): bool
    {
        return (defined('ENCYPHER_PROVENANCE_MANAGED') && ENCYPHER_PROVENANCE_MANAGED)
            || (defined('WPCOM_IS_VIP_ENV') && WPCOM_IS_VIP_ENV)
            || defined(self::CONSTANT_NAME);
    }

    /** @return array<string,mixed> */
    private static function values(): array
    {
        $raw = defined(self::CONSTANT_NAME) ? constant(self::CONSTANT_NAME) : null;
        return is_array($raw) ? $raw : [];
    }

    /** Invalid field names only; never include configuration values. @return list<string> */
    public static function errors(): array
    {
        $values = self::values();
        $errors = [];
        foreach (self::REQUIRED_FIELDS as $field) {
            if (! isset($values[$field]) || ! is_string($values[$field]) || '' === trim($values[$field])) {
                $errors[] = $field;
            }
        }
        if (isset($values['api_key']) && is_string($values['api_key'])
            && (strlen($values['api_key']) > 4096 || preg_match('/[\x00-\x20\x7f]/', $values['api_key']))) {
            $errors[] = 'api_key';
        }
        if (isset($values['organization_id']) && is_string($values['organization_id'])
            && 1 !== preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/D', $values['organization_id'])) {
            $errors[] = 'organization_id';
        }
        $base = $values['api_base_url'] ?? ConnectionSecurity::DEFAULT_API_BASE;
        if (! is_string($base) || ! ConnectionSecurity::is_approved_production_url($base)) {
            $errors[] = 'api_base_url';
        }
        if (is_string($base)) {
            $parts = wp_parse_url($base);
            if (! is_array($parts) || isset($parts['query']) || isset($parts['fragment'])
                || ! in_array($parts['path'] ?? '', ['', '/', '/api/v1', '/api/v1/'], true)) {
                $errors[] = 'api_base_url';
            }
        }
        return array_values(array_unique($errors));
    }

    public static function is_ready(): bool
    {
        return defined(self::CONSTANT_NAME) && is_array(constant(self::CONSTANT_NAME)) && [] === self::errors();
    }

    /** @param array<string,mixed> $settings @return array<string,mixed> */
    public static function without_connection(array $settings): array
    {
        foreach (self::CONNECTION_FIELDS as $field) {
            unset($settings[$field]);
        }
        return $settings;
    }

    /** The runtime projection is never persisted. @return array<string,mixed> */
    public static function connection(): array
    {
        if (! self::is_ready()) {
            return ['api_key' => '', 'organization_id' => '', 'api_base_url' => ConnectionSecurity::DEFAULT_API_BASE];
        }
        $values = self::values();
        $base = ConnectionSecurity::normalize_api_base_url($values['api_base_url'] ?? ConnectionSecurity::DEFAULT_API_BASE);
        return [
            'api_key' => $values['api_key'],
            'organization_id' => $values['organization_id'],
            'api_base_url' => $base,
            'credential_origin' => ConnectionSecurity::origin($base),
            'credential_development_origin' => false,
            'credential_class' => 'vip_config',
            'connected_method' => 'vip_config',
        ];
    }

    /** @param array<string,mixed> $settings @return array<string,mixed> */
    public static function apply(array $settings): array
    {
        $connection = self::connection();
        // Pluggable authentication helpers load after active plugin files.
        $scope = '' === $connection['api_key'] || ! function_exists('wp_salt') ? '' : hash_hmac('sha256', implode("\0", [
            $connection['api_key'], $connection['organization_id'], $connection['api_base_url'],
        ]), wp_salt('auth'));
        if ('' === $scope || ! hash_equals($scope, (string) ($settings['managed_account_scope'] ?? ''))) {
            foreach (self::ACCOUNT_FIELDS as $field) {
                unset($settings[$field]);
            }
        }
        $settings['managed_account_scope'] = $scope;
        return array_merge(self::without_connection($settings), $connection);
    }

    public static function admin_notice(): void
    {
        if (! self::is_managed() || self::is_ready() || ! current_user_can('manage_options')) {
            return;
        }
        echo '<div class="notice notice-error"><p>';
        echo esc_html__('Encypher signing is unavailable. Configure a valid VIP_ENCYPHER_PROVENANCE_CONFIG with api_key and organization_id in your VIP deployment settings. Stored WordPress credentials are not used.', 'encypher-provenance');
        echo '</p></div>';
    }
}

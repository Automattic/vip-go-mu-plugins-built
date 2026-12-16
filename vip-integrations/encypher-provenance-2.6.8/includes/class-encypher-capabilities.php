<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-encypher-runtime-config.php';

/**
 * Server-owned WordPress capability projection.
 *
 * Commercial policy never derives from a local tier string or a submitted
 * WordPress setting. The Encypher /account response resolves plans, admin
 * overrides, and add-ons into this versioned capability map. WordPress caches
 * that projection only long enough to keep ordinary requests local; an absent,
 * malformed, mismatched, or stale projection denies every paid capability.
 */
final class Capabilities
{
    public const OPTION_KEY = 'encypher_provenance_server_entitlements';
    public const ORGANIZATION_OPTION_KEY = 'encypher_provenance_server_entitlements_by_organization';
    private const MAX_ORGANIZATION_SNAPSHOTS = 8;
    public const SCHEMA_VERSION = 1;
    public const SOURCE = 'encypher';
    public const MAX_AGE = 86400;

    public const WHITE_LABEL = 'white_label';
    public const MANIFEST_VIEWER = 'manifest_viewer';
    public const MULTISITE = 'multisite';
    public const BULK_OPERATIONS = 'bulk_operations';
    public const LOCAL_HASH_SIGNING = 'local_hash_signing';
    public const SEGMENT_RIGHTS = 'segment_rights';
    public const BYOK = 'byok';
    public const ADVANCED_ANALYTICS = 'advanced_analytics';
    public const ADVANCED_SIGNING = 'advanced_signing';
    public const TRUSTMARK_WATERMARK = 'trustmark_watermark';
    public const AUDIO_WATERMARK = 'audio_watermark';
    public const VIDEO_WATERMARK = 'video_watermark';
    /** Paid add-on: priority archive capacity and a larger archive allowance. */
    public const ACCELERATED_ARCHIVE = 'accelerated_archive';
    /** Signing a media file's own IPTC metadata; follows the CAWG metadata entitlement. */
    public const FILE_METADATA = 'file_metadata';

    /** @var list<string> */
    private const KNOWN = [
        self::WHITE_LABEL,
        self::MANIFEST_VIEWER,
        self::MULTISITE,
        self::BULK_OPERATIONS,
        self::LOCAL_HASH_SIGNING,
        self::SEGMENT_RIGHTS,
        self::BYOK,
        self::ADVANCED_ANALYTICS,
        self::ADVANCED_SIGNING,
        self::TRUSTMARK_WATERMARK,
        self::AUDIO_WATERMARK,
        self::VIDEO_WATERMARK,
        self::ACCELERATED_ARCHIVE,
        self::FILE_METADATA,
    ];

    public static function allows(string $capability): bool
    {
        return self::snapshot_allows(self::snapshot(), $capability);
    }

    public static function allows_for_organization(string $organization_id, string $capability): bool
    {
        return self::snapshot_allows(self::snapshot_for_organization($organization_id), $capability);
    }

    /** @param array<string,mixed> $snapshot */
    public static function snapshot_allows(array $snapshot, string $capability): bool
    {
        return in_array($capability, self::KNOWN, true)
            && self::is_current_shape($snapshot)
            && true === ($snapshot['capabilities'][$capability] ?? false);
    }

    /** @return array<string,mixed> */
    public static function snapshot(): array
    {
        if (! function_exists('get_option')) {
            return [];
        }
        $raw = get_option(self::OPTION_KEY, []);
        if (is_array($raw) && self::is_current($raw)) {
            return $raw;
        }
        $settings = get_option('encypher_provenance_settings', []);
        $organization_id = is_array($settings) ? trim((string) ($settings['organization_id'] ?? '')) : '';
        if ('' === $organization_id) {
            return [];
        }
        $stored = get_option(self::ORGANIZATION_OPTION_KEY, []);
        $key = hash('sha256', $organization_id);
        $candidate = is_array($stored) && isset($stored[$key]) && is_array($stored[$key])
            ? $stored[$key]
            : [];
        return self::is_current_shape($candidate)
            && hash_equals($organization_id, trim((string) ($candidate['organization_id'] ?? '')))
            ? $candidate
            : [];
    }

    /** @return array<string,mixed> */
    public static function snapshot_for_organization(string $organization_id): array
    {
        $organization_id = trim($organization_id);
        if ('' === $organization_id || ! function_exists('get_option')) {
            return [];
        }
        $current = self::snapshot();
        if (
            ! empty($current)
            && hash_equals($organization_id, trim((string) ($current['organization_id'] ?? '')))
        ) {
            return $current;
        }
        $stored = get_option(self::ORGANIZATION_OPTION_KEY, []);
        if (! is_array($stored)) {
            return [];
        }
        $key = hash('sha256', $organization_id);
        $snapshot = isset($stored[$key]) && is_array($stored[$key]) ? $stored[$key] : [];
        if (
            ! self::is_current_shape($snapshot)
            || ! hash_equals($organization_id, trim((string) ($snapshot['organization_id'] ?? '')))
        ) {
            return [];
        }
        return $snapshot;
    }

    /** @param array<string,mixed> $raw */
    public static function store_server_projection(array $raw, string $organization_id): bool
    {
        $organization_id = trim($organization_id);
        $normalized = self::normalize_server_projection($raw, $organization_id);
        if (empty($normalized)) {
            self::clear_for_organization($organization_id);
            return false;
        }
        if (! function_exists('update_option')) {
            return false;
        }

        $stored = get_option(self::ORGANIZATION_OPTION_KEY, []);
        $stored = is_array($stored) ? $stored : [];
        $stored[hash('sha256', $organization_id)] = $normalized;
        uasort($stored, static fn(array $left, array $right): int =>
            (int) ($right['checked_at'] ?? 0) <=> (int) ($left['checked_at'] ?? 0)
        );
        $stored = array_slice($stored, 0, self::MAX_ORGANIZATION_SNAPSHOTS, true);
        $map_saved = false !== update_option(self::ORGANIZATION_OPTION_KEY, $stored, false)
            || get_option(self::ORGANIZATION_OPTION_KEY, []) === $stored;

        $settings = get_option('encypher_provenance_settings', []);
        $current_org = is_array($settings) ? trim((string) ($settings['organization_id'] ?? '')) : '';
        if ('' !== $current_org && hash_equals($current_org, $organization_id)) {
            $current_saved = false !== update_option(self::OPTION_KEY, $normalized, false)
                || get_option(self::OPTION_KEY, []) === $normalized;
            return $current_saved && $map_saved;
        }
        return $map_saved;
    }

    public static function clear(): void
    {
        if (function_exists('delete_option')) {
            delete_option(self::OPTION_KEY);
            delete_option(self::ORGANIZATION_OPTION_KEY);
        }
    }

    public static function clear_for_organization(string $organization_id): void
    {
        $organization_id = trim($organization_id);
        if ('' === $organization_id || ! function_exists('get_option')) {
            return;
        }
        $key = hash('sha256', $organization_id);
        $stored = get_option(self::ORGANIZATION_OPTION_KEY, []);
        if (is_array($stored) && array_key_exists($key, $stored)) {
            unset($stored[$key]);
            update_option(self::ORGANIZATION_OPTION_KEY, $stored, false);
        }
        $current = get_option(self::OPTION_KEY, []);
        if (
            is_array($current)
            && hash_equals($organization_id, trim((string) ($current['organization_id'] ?? '')))
        ) {
            delete_option(self::OPTION_KEY);
        }
    }

    /**
     * Seconds after which a stored projection is refreshed. Encypher tunes
     * it through the status sync (RuntimeConfig); the freshness checks here
     * and the REST refresh scheduler both read it from this one place.
     */
    public static function refresh_after(): int
    {
        return RuntimeConfig::get(RuntimeConfig::CAPABILITY_REFRESH_SECONDS);
    }

    public static function needs_refresh(): bool
    {
        $snapshot = self::snapshot();
        return empty($snapshot)
            || (int) ($snapshot['checked_at'] ?? 0) < time() - self::refresh_after();
    }

    public static function needs_refresh_for_organization(string $organization_id): bool
    {
        $snapshot = self::snapshot_for_organization($organization_id);
        return empty($snapshot)
            || (int) ($snapshot['checked_at'] ?? 0) < time() - self::refresh_after();
    }

    /** @param array<string,mixed> $raw */
    private static function normalize_server_projection(array $raw, string $organization_id): array
    {
        if (
            self::SCHEMA_VERSION !== (int) ($raw['schema_version'] ?? 0)
            || self::SOURCE !== (string) ($raw['source'] ?? '')
            || ! isset($raw['capabilities'])
            || ! is_array($raw['capabilities'])
            || '' === trim($organization_id)
        ) {
            return [];
        }

        $capabilities = array_fill_keys(self::KNOWN, false);
        foreach (self::KNOWN as $capability) {
            $capabilities[$capability] = true === ($raw['capabilities'][$capability] ?? false);
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'source' => self::SOURCE,
            'organization_id' => sanitize_text_field($organization_id),
            'checked_at' => time(),
            'capabilities' => $capabilities,
        ];
    }

    /** @param array<string,mixed> $snapshot */
    private static function is_current(array $snapshot): bool
    {
        return self::matches_current_account($snapshot)
            && self::is_current_shape($snapshot);
    }

    /** @param array<string,mixed> $snapshot */
    private static function is_current_shape(array $snapshot): bool
    {
        $checked_at = (int) ($snapshot['checked_at'] ?? 0);
        return self::SCHEMA_VERSION === (int) ($snapshot['schema_version'] ?? 0)
            && self::SOURCE === (string) ($snapshot['source'] ?? '')
            && $checked_at >= time() - self::MAX_AGE
            && $checked_at <= time() + 300
            && '' !== trim((string) ($snapshot['organization_id'] ?? ''))
            && isset($snapshot['capabilities'])
            && is_array($snapshot['capabilities']);
    }

    /** @param array<string,mixed> $snapshot */
    private static function matches_current_account(array $snapshot): bool
    {
        if (
            self::SCHEMA_VERSION !== (int) ($snapshot['schema_version'] ?? 0)
            || self::SOURCE !== (string) ($snapshot['source'] ?? '')
        ) {
            return false;
        }
        if (! function_exists('get_option')) {
            return false;
        }
        $settings = get_option('encypher_provenance_settings', []);
        $current_org = is_array($settings) ? trim((string) ($settings['organization_id'] ?? '')) : '';
        return '' !== $current_org
            && hash_equals($current_org, trim((string) ($snapshot['organization_id'] ?? '')));
    }
}

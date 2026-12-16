<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

/** Read-only projection of signing identities authorized by Encypher. */
final class IdentityProfiles
{
    private const MAX_PROFILES = 50;

    /**
     * Normalize a server response before it is cached in plugin settings.
     * Unknown, unauthorized, malformed, or cross-account records are dropped.
     *
     * @param mixed $profiles
     * @return array<int,array<string,mixed>>
     */
    public static function normalize($profiles, string $account_id = ''): array
    {
        if (! is_array($profiles)) {
            return [];
        }
        $result = [];
        $seen = [];
        foreach ($profiles as $profile) {
            if (! is_array($profile) || true !== ($profile['authorized'] ?? false)) {
                continue;
            }
            $id = self::token((string) ($profile['id'] ?? ''), 128);
            $label = substr(sanitize_text_field((string) ($profile['label'] ?? '')), 0, 160);
            $organization_id = self::token((string) ($profile['organization_id'] ?? ''), 128);
            $profile_account = self::token((string) ($profile['account_id'] ?? ''), 128);
            if (
                '' === $id
                || '' === $label
                || '' === $organization_id
                || isset($seen[$id])
                || ('' !== $account_id && ('' === $profile_account || ! hash_equals($account_id, $profile_account)))
            ) {
                continue;
            }
            $seen[$id] = true;
            $result[] = [
                'id' => $id,
                'label' => $label,
                'kind' => 'individual' === (string) ($profile['kind'] ?? '') ? 'individual' : 'organization',
                'organization_id' => $organization_id,
                'organization_name' => substr(sanitize_text_field((string) ($profile['organization_name'] ?? '')), 0, 200),
                'account_id' => $profile_account,
                'verified' => true === ($profile['verified'] ?? false),
                'authorized' => true,
            ];
            if (count($result) >= self::MAX_PROFILES) {
                break;
            }
        }
        return $result;
    }

    /**
     * Profiles safe to display for the currently connected account.
     *
     * @param array<string,mixed> $settings
     * @return array<int,array<string,mixed>>
     */
    public static function from_settings(array $settings): array
    {
        $account_id = self::token((string) ($settings['account_id'] ?? ''), 128);
        return self::normalize($settings['identity_profiles'] ?? [], $account_id);
    }


    /**
     * Advanced choices whose own organization has a current server grant.
     *
     * @param array<string,mixed> $settings
     * @return array<int,array<string,mixed>>
     */
    public static function selectable_from_settings(array $settings): array
    {
        return array_values(array_filter(
            self::from_settings($settings),
            static fn(array $profile): bool => Capabilities::allows_for_organization(
                (string) $profile['organization_id'],
                Capabilities::ADVANCED_SIGNING
            )
        ));
    }
    /**
     * Blank means the organization's default identity. A nonblank id must be
     * present in the current authorized catalog; the backend still rechecks it.
     *
     * @param array<string,mixed> $settings
     */
    public static function selection_allowed(string $profile_id, array $settings): bool
    {
        $profile_id = trim($profile_id);
        if ('' === $profile_id) {
            return true;
        }
        foreach (self::selectable_from_settings($settings) as $profile) {
            if (hash_equals((string) $profile['id'], $profile_id)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $settings */
    public static function default_id(array $settings): string
    {
        $default = self::token((string) ($settings['default_identity_profile_id'] ?? ''), 128);
        if ('' === $default) {
            return '';
        }
        foreach (self::from_settings($settings) as $profile) {
            if (hash_equals((string) $profile['id'], $default)) {
                return $default;
            }
        }
        return '';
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

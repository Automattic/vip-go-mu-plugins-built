<?php
/**
 * Consent and entitlement policy for media watermarking.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-encypher-access.php';
require_once __DIR__ . '/class-encypher-capabilities.php';

final class Watermark
{
    public const SETTING = 'watermark_media';

    public const CAPABILITIES = [
        'image' => Capabilities::TRUSTMARK_WATERMARK,
        'audio' => Capabilities::AUDIO_WATERMARK,
        'video' => Capabilities::VIDEO_WATERMARK,
    ];

    public const CONSENT_OPTION = 'encypher_watermark_consent';
    // Versions the disclosed upload consent scope, not plugin releases; bump only when that scope changes.
    public const CONSENT_VERSION = '2.6.3';

    public static function register_hooks(): void
    {
        add_action(
            'add_option_encypher_provenance_settings',
            [self::class, 'capture_added_setting'],
            10,
            2
        );
        add_action(
            'update_option_encypher_provenance_settings',
            [self::class, 'capture_updated_setting'],
            10,
            2
        );
    }

    /** @return list<string> */
    public static function entitled_types(): array
    {
        $types = [];
        foreach (self::CAPABILITIES as $media_type => $capability) {
            if (Capabilities::allows($capability)) {
                $types[] = $media_type;
            }
        }
        return $types;
    }

    /** @param array<string,mixed> $settings */
    public static function selected(array $settings): bool
    {
        return ! empty($settings[self::SETTING]);
    }

    /** @param array<string,mixed> $settings */
    public static function applies(string $media_type, array $settings): bool
    {
        return self::selected($settings)
            && isset(self::CAPABILITIES[$media_type])
            && Capabilities::allows(self::CAPABILITIES[$media_type])
            && self::consent_recorded();
    }

    /**
     * @return array{version:string,user_id:int,at:string}|null
     */
    public static function consent(): ?array
    {
        $stored = get_option(self::CONSENT_OPTION, []);
        if (! is_array($stored) || '' === (string) ($stored['version'] ?? '')) {
            return null;
        }

        return [
            'version' => (string) $stored['version'],
            'user_id' => (int) ($stored['user_id'] ?? 0),
            'at' => (string) ($stored['at'] ?? ''),
        ];
    }

    public static function consent_recorded(): bool
    {
        $consent = self::consent();
        return null !== $consent
            && hash_equals(self::CONSENT_VERSION, $consent['version']);
    }

    public static function record_consent(int $user_id): void
    {
        update_option(
            self::CONSENT_OPTION,
            [
                'version' => self::CONSENT_VERSION,
                'user_id' => max(0, $user_id),
                'at' => gmdate('c'),
            ],
            false
        );
    }

    /**
     * WordPress passes the option name before the newly added value.
     *
     * @param mixed $option
     * @param mixed $value
     */
    public static function capture_added_setting($option, $value): void
    {
        unset($option);
        self::capture_transition([], $value);
    }

    /**
     * @param mixed $old_value
     * @param mixed $new_value
     */
    public static function capture_updated_setting($old_value, $new_value): void
    {
        self::capture_transition($old_value, $new_value);
    }

    /**
     * @param mixed $old_value
     * @param mixed $new_value
     */
    private static function capture_transition($old_value, $new_value): void
    {
        $was_on = is_array($old_value) && self::selected($old_value);
        $is_on = is_array($new_value) && self::selected($new_value);
        if (! $is_on) {
            delete_option(self::CONSENT_OPTION);
            return;
        }
        if ($was_on) {
            return;
        }
        if (! function_exists('current_user_can') || ! current_user_can(Access::MANAGE_SETTINGS)) {
            return;
        }
        self::record_consent(function_exists('get_current_user_id') ? (int) get_current_user_id() : 0);
    }
}

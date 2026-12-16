<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Local WordPress authorization for Encypher operator actions.
 *
 * These meta capabilities keep the secure defaults used before 2.6 while
 * giving large newsrooms one documented place to map Encypher duties onto
 * their own desk roles.
 */
final class Access
{
    public const MANAGE_SETTINGS = 'encypher_manage_settings';
    public const RELEASE_UNSIGNED = 'encypher_release_unsigned';
    public const MANAGE_READER = 'encypher_manage_reader_experience';

    /** Register the meta-capability mapper. */
    public static function register_hooks(): void
    {
        add_filter('map_meta_cap', [self::class, 'map_meta_cap'], 10, 4);
    }

    /**
     * Map Encypher meta capabilities to primitive WordPress capabilities.
     *
     * The full map is filterable so a network can grant a narrowly scoped
     * primitive capability to a newsroom role. A malformed or empty mapping
     * fails closed rather than granting access.
     *
     * @param string[] $caps    Capabilities already mapped by WordPress.
     * @param string   $cap     Capability currently being checked.
     * @param int      $user_id User whose capabilities are being resolved.
     * @param mixed[]  $args    Extra current_user_can() arguments.
     * @return string[] Primitive capabilities WordPress must require.
     */
    public static function map_meta_cap(array $caps, string $cap, int $user_id, array $args): array
    {
        $defaults = self::default_map();
        if (! array_key_exists($cap, $defaults)) {
            return $caps;
        }

        /**
         * Filter the primitive capability requirements for Encypher actions.
         *
         * @param array<string,string[]> $map     Meta capability map.
         * @param string                 $cap     Capability being resolved.
         * @param int                    $user_id User being authorized.
         * @param mixed[]                $args    Extra capability arguments.
         */
        $map = apply_filters('encypher_provenance_capability_map', $defaults, $cap, $user_id, $args);
        if (! is_array($map) || ! array_key_exists($cap, $map)) {
            return ['do_not_allow'];
        }

        $required = is_array($map[$cap]) ? $map[$cap] : [$map[$cap]];
        $required = array_values(array_unique(array_filter(
            array_map(
                static function ($value): string {
                    return is_string($value) ? trim($value) : '';
                },
                $required
            ),
            static fn(string $value): bool => '' !== $value
        )));

        return [] === $required ? ['do_not_allow'] : $required;
    }

    /** @return array<string,string[]> */
    public static function default_map(): array
    {
        return [
            self::MANAGE_SETTINGS => ['manage_options'],
            self::RELEASE_UNSIGNED => ['manage_options', 'publish_posts'],
            self::MANAGE_READER => ['manage_options'],
        ];
    }
}

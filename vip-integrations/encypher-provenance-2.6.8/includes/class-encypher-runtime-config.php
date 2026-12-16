<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Reader and retry limits Encypher can tune without a plugin release.
 *
 * The status sync carries `runtime_config`: the global values with this
 * organization's overrides on top. A valid envelope replaces what is stored,
 * so a value Encypher stops sending returns to its default here too. Every
 * value is held inside the bounds below whatever the server sends, so a
 * mistake on Encypher's side can loosen or tighten a limit only as far as
 * this plugin allows.
 *
 * Reading is a pure local read of one autoloaded option: no fetch, no write
 * and no scheduling, because readers consult these values on every check.
 */
final class RuntimeConfig
{
    public const OPTION_KEY = 'encypher_runtime_config';
    public const SCHEMA_VERSION = 1;

    public const READER_VERDICT_CACHE_SECONDS = 'reader_verdict_cache_seconds';
    public const READER_COLD_CHECKS_PER_MINUTE = 'reader_cold_checks_per_minute';
    public const READER_VERIFY_PER_IP_PER_MINUTE = 'reader_verify_per_ip_per_minute';
    public const LIVE_CHECK_MAX_DEFERRALS = 'live_check_max_deferrals';
    public const CAPABILITY_REFRESH_SECONDS = 'capability_refresh_seconds';

    /**
     * Default, smallest and largest value of each key. The API rejects a
     * value outside these bounds; the plugin clamps one it is sent anyway.
     *
     * @var array<string,array{default:int,min:int,max:int}>
     */
    public const BOUNDS = [
        self::READER_VERDICT_CACHE_SECONDS => ['default' => 3600, 'min' => 300, 'max' => 86400],
        self::READER_COLD_CHECKS_PER_MINUTE => ['default' => 60, 'min' => 10, 'max' => 600],
        self::READER_VERIFY_PER_IP_PER_MINUTE => ['default' => 30, 'min' => 5, 'max' => 120],
        self::LIVE_CHECK_MAX_DEFERRALS => ['default' => 10, 'min' => 1, 'max' => 20],
        // Below Capabilities::MAX_AGE, so a projection is refreshed before
        // it is old enough to deny every paid capability.
        self::CAPABILITY_REFRESH_SECONDS => ['default' => 21600, 'min' => 900, 'max' => 43200],
    ];

    /**
     * The value this site uses for one key: the stored value held inside
     * its bounds, or the default when nothing valid is stored.
     *
     * @throws \InvalidArgumentException For a key this plugin does not define.
     */
    public static function get(string $key): int
    {
        if (! isset(self::BOUNDS[$key])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal programmer diagnostic, not rendered output; callers must escape exceptions at their output boundary.
            throw new \InvalidArgumentException('Unknown runtime configuration key: ' . $key);
        }
        $bounds = self::BOUNDS[$key];
        $stored = function_exists('get_option') ? get_option(self::OPTION_KEY, []) : [];
        $values = is_array($stored) && is_array($stored['values'] ?? null) ? $stored['values'] : [];
        $value = $values[$key] ?? null;

        return is_int($value) ? self::clamp($key, $value) : $bounds['default'];
    }

    /**
     * Apply the `runtime_config` envelope of one status sync response.
     *
     * The caller passes the value only when the response carries the key; a
     * response without it leaves the stored values as they are. The value is
     * the member as JSON decodes it with objects kept as objects
     * (json_decode() without the associative flag): decoded to arrays, `[]`
     * and `{}` look the same, and so do a list and an object whose keys are
     * numbers. An envelope that is not an object, names another schema
     * version or carries values that are not an object is refused and
     * changes nothing. A valid one replaces the stored values completely: an
     * entry with an unknown key or a value that is not an integer (booleans,
     * floats and numeric strings included) is dropped, and every key it does
     * not set reads its default.
     *
     * @param mixed $config
     * @return bool True when the envelope was valid and stored.
     */
    public static function store_from_sync($config): bool
    {
        if (
            ! $config instanceof \stdClass
            || self::SCHEMA_VERSION !== ($config->schema_version ?? null)
            || ! (($config->values ?? null) instanceof \stdClass)
        ) {
            return false;
        }
        $values = [];
        foreach (get_object_vars($config->values) as $key => $value) {
            if (is_string($key) && isset(self::BOUNDS[$key]) && is_int($value)) {
                $values[$key] = self::clamp($key, $value);
            }
        }
        if (! function_exists('update_option')) {
            return false;
        }
        $row = ['values' => $values];
        if (function_exists('get_option') && get_option(self::OPTION_KEY, null) === $row) {
            return true;
        }

        return false !== update_option(self::OPTION_KEY, $row, true);
    }

    /** Forget every stored value. Disconnecting or changing organization does this. */
    public static function clear(): void
    {
        if (function_exists('delete_option')) {
            delete_option(self::OPTION_KEY);
        }
    }

    private static function clamp(string $key, int $value): int
    {
        return max(self::BOUNDS[$key]['min'], min(self::BOUNDS[$key]['max'], $value));
    }
}

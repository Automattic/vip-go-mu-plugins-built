<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * One options-table row used as a cross-process lock.
 *
 * The row's unique option_name is the mutex: INSERT IGNORE creates it for
 * exactly one caller. A holder that died is taken over only after its expiry,
 * by an UPDATE that matches the exact bytes the taker read; a release deletes
 * only the exact bytes its owner holds. Both conditions are BINARY, because
 * the options table compares under a case-insensitive collation and a
 * case-only difference must never pass as the same holder.
 *
 * add_option() cannot be used: it decides whether the row exists from the
 * object cache and then overwrites it, which on a site with a persistent
 * cache lets two processes both believe they hold the lock.
 *
 * The lock fails closed: a database it cannot use, or a statement that
 * errors, refuses the lock rather than granting one nobody else can see.
 */
final class OptionLock
{
    /**
     * Take the lock for $seconds, or refuse.
     *
     * @return string|null The token to release with, or null when the lock is
     *                     held by someone else or the database refused.
     */
    public static function acquire(string $option, int $seconds): ?string
    {
        global $wpdb;
        if (! self::usable()) {
            return null;
        }
        $now = time();
        $token = bin2hex(random_bytes(32));
        $value = self::encode([
            'token' => $token,
            'started_at' => $now,
            'expires_at' => $now + max(1, $seconds),
        ]);
        if ('' === $value) {
            return null;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the options table name passes the strict identifier allowlist in usable(); only an atomic INSERT IGNORE makes this mutex safe, and the option cache is flushed after a successful write.
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $option,
            $value
        ));
        if (false === $inserted || ! is_numeric($inserted)) {
            return null;
        }
        if ((int) $inserted > 0) {
            self::flush($option);
            return $token;
        }

        $existing = self::raw($option);
        if (null === $existing || self::live($existing, $now)) {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the options table name passes the strict identifier allowlist; the WHERE clause on the exact bytes read is the takeover fence, and the option cache is flushed after a successful swap.
        $taken = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s",
            $value,
            $option,
            $existing
        ));
        if (! is_numeric($taken) || 1 !== (int) $taken) {
            return null;
        }
        self::flush($option);

        return $token;
    }

    /** Release the lock, but only while it is still this token's. */
    public static function release(string $option, string $token): void
    {
        global $wpdb;
        if ('' === $token || ! self::usable()) {
            return;
        }
        $existing = self::raw($option);
        if (null === $existing) {
            return;
        }
        $lease = self::decode($existing);
        if (null === $lease || ! hash_equals($token, (string) ($lease['token'] ?? ''))) {
            // A successor owns the row now. Deleting it would put two holders
            // back on the same work.
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the options table name passes the strict identifier allowlist; delete_option() cannot carry the exact-value condition that keeps a late release from freeing its successor.
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = BINARY %s",
            $option,
            $existing
        ));
        self::flush($option);
    }

    /**
     * Whether $wpdb can run prepared statements against an allowlisted
     * options table.
     */
    private static function usable(): bool
    {
        global $wpdb;

        return isset($wpdb)
            && is_object($wpdb)
            && isset($wpdb->options)
            && is_string($wpdb->options)
            && 1 === preg_match('/\A[A-Za-z0-9_]+\z/D', $wpdb->options)
            && is_callable([$wpdb, 'prepare'])
            && is_callable([$wpdb, 'query'])
            && is_callable([$wpdb, 'get_row']);
    }

    /**
     * The row exactly as stored, read past the object cache.
     *
     * get_row() is used rather than get_var(): get_var() returns null for an
     * empty column, which would make an existing empty row look absent and
     * block the lock for ever.
     *
     * @return string|null The stored bytes, or null when there is no row or
     *                     the read failed.
     */
    private static function raw(string $option): ?string
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the options table name passes the strict identifier allowlist; the mutex must be read from the row, never from a cache another process may have filled.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            $option
        ), ARRAY_A);
        if (! is_array($row) || ! array_key_exists('option_value', $row)) {
            return null;
        }

        return (string) $row['option_value'];
    }

    /**
     * Whether a stored value is a lock that has not expired.
     *
     * A JSON lease is live until its expires_at. A bare integer is the
     * connection-expiry lock as earlier versions wrote it: its value is its
     * own expiry, so it blocks until then and is never stolen early.
     * Anything else is unreadable and counts as expired, so a corrupt row
     * never blocks the work for good.
     */
    private static function live(string $raw, int $now): bool
    {
        if (1 === preg_match('/\A[0-9]{1,12}\z/D', $raw)) {
            return (int) $raw > $now;
        }
        $lease = self::decode($raw);

        return null !== $lease && is_int($lease['expires_at'] ?? null) && $lease['expires_at'] > $now;
    }

    /** @return array<string,mixed>|null */
    private static function decode(string $raw): ?array
    {
        if ('' === $raw) {
            return null;
        }
        $lease = json_decode($raw, true);

        return is_array($lease) ? $lease : null;
    }

    /** @param array<string,mixed> $lease */
    private static function encode(array $lease): string
    {
        $encoded = function_exists('wp_json_encode') ? wp_json_encode($lease) : json_encode($lease); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- standalone test fallback; WordPress always provides wp_json_encode().

        return is_string($encoded) ? $encoded : '';
    }

    /** Drop the cached copies of a row written behind the options API's back. */
    private static function flush(string $option): void
    {
        if (! function_exists('wp_cache_delete')) {
            return;
        }
        wp_cache_delete($option, 'options');
        if (function_exists('wp_cache_get') && function_exists('wp_cache_set')) {
            $notoptions = wp_cache_get('notoptions', 'options');
            if (is_array($notoptions) && isset($notoptions[$option])) {
                unset($notoptions[$option]);
                wp_cache_set('notoptions', $notoptions, 'options');
            }
        }
    }
}

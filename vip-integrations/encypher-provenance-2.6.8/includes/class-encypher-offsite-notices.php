<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

/** Optional observations that Encypher found signed content on another origin. */
final class OffsiteNotices
{
    public const OPTION_KEY = 'encypher_provenance_offsite_notices';
    private const MAX_NOTICES = 10;
    private const MAX_DISMISSALS = 50;
    private const DASHBOARD_HOSTS = ['dashboard.encypher.com'];

    /**
     * Store or replace one domain observation. Unknown or malformed inputs fail closed.
     * Replayed actions at or behind a dismissal cursor are successful no-ops so the
     * server can acknowledge them without resurfacing the notice.
     *
     * @param array<string,mixed> $payload
     */
    public static function store(array $payload, string $action_id): bool
    {
        $action_id = self::action_id($action_id);
        $domain = self::domain((string) ($payload['domain'] ?? ''));
        if ('' === $action_id || '' === $domain) {
            return false;
        }
        $observed_at = self::timestamp((string) ($payload['observed_at'] ?? $payload['last_seen_at'] ?? $payload['first_seen_at'] ?? ''));
        if ('' === $observed_at) {
            return false;
        }

        $state = self::state();
        foreach ($state['dismissals'] as $dismissal) {
            if (! hash_equals($dismissal['domain'], $domain)) {
                continue;
            }
            if (
                ('' !== $dismissal['action_id'] && hash_equals($dismissal['action_id'], $action_id))
                || ! self::is_newer($observed_at, $dismissal['observed_at'])
            ) {
                return true;
            }
        }
        foreach ($state['notices'] as $existing) {
            if (! hash_equals($existing['domain'], $domain)) {
                continue;
            }
            if (
                ('' !== $existing['action_id'] && hash_equals($existing['action_id'], $action_id))
                || ! self::is_newer($observed_at, $existing['observed_at'])
            ) {
                return true;
            }
        }

        $notice = [
            'domain' => $domain,
            'observed_at' => $observed_at,
            'count' => max(1, min(999999, (int) ($payload['count'] ?? 1))),
            'analytics_url' => self::dashboard_url((string) ($payload['analytics_url'] ?? '')),
            'action_id' => $action_id,
        ];
        $state['notices'] = array_values(array_filter(
            $state['notices'],
            static fn(array $item): bool => ! hash_equals($item['domain'], $domain)
        ));
        array_unshift($state['notices'], $notice);
        $state['notices'] = array_slice($state['notices'], 0, self::MAX_NOTICES);
        $state['dismissals'] = array_values(array_filter(
            $state['dismissals'],
            static fn(array $item): bool => ! hash_equals($item['domain'], $domain)
        ));
        return self::persist($state);
    }

    /** @return array<int,array{domain:string,observed_at:string,count:int,analytics_url:string}> */
    public static function all(): array
    {
        return array_map(
            static fn(array $item): array => [
                'domain' => $item['domain'],
                'observed_at' => $item['observed_at'],
                'count' => $item['count'],
                'analytics_url' => $item['analytics_url'],
            ],
            self::state()['notices']
        );
    }

    public static function dismiss(string $domain): bool
    {
        $domain = self::domain($domain);
        if ('' === $domain) {
            return false;
        }
        $state = self::state();
        $dismissed = null;
        foreach ($state['notices'] as $notice) {
            if (hash_equals($notice['domain'], $domain)) {
                $dismissed = $notice;
                break;
            }
        }
        if (null === $dismissed) {
            return false;
        }
        $state['notices'] = array_values(array_filter(
            $state['notices'],
            static fn(array $item): bool => ! hash_equals($item['domain'], $domain)
        ));
        $state['dismissals'] = array_values(array_filter(
            $state['dismissals'],
            static fn(array $item): bool => ! hash_equals($item['domain'], $domain)
        ));
        array_unshift($state['dismissals'], [
            'domain' => $domain,
            'observed_at' => $dismissed['observed_at'],
            'action_id' => $dismissed['action_id'],
        ]);
        $state['dismissals'] = array_slice($state['dismissals'], 0, self::MAX_DISMISSALS);
        return self::persist($state);
    }

    /**
     * @return array{
     *   notices:array<int,array{domain:string,observed_at:string,count:int,analytics_url:string,action_id:string}>,
     *   dismissals:array<int,array{domain:string,observed_at:string,action_id:string}>
     * }
     */
    private static function state(): array
    {
        $stored = get_option(self::OPTION_KEY, []);
        if (! is_array($stored)) {
            return ['notices' => [], 'dismissals' => []];
        }
        $raw_notices = isset($stored['notices']) && is_array($stored['notices'])
            ? $stored['notices']
            : $stored;
        $raw_dismissals = isset($stored['dismissals']) && is_array($stored['dismissals'])
            ? $stored['dismissals']
            : [];
        $notices = [];
        foreach ($raw_notices as $item) {
            if (! is_array($item)) {
                continue;
            }
            $domain = self::domain((string) ($item['domain'] ?? ''));
            $observed_at = self::timestamp((string) ($item['observed_at'] ?? ''));
            if ('' === $domain || '' === $observed_at) {
                continue;
            }
            $stored_action_id = (string) ($item['action_id'] ?? '');
            $notices[] = [
                'domain' => $domain,
                'observed_at' => $observed_at,
                'count' => max(1, min(999999, (int) ($item['count'] ?? 1))),
                'analytics_url' => self::dashboard_url((string) ($item['analytics_url'] ?? '')),
                'action_id' => '' === $stored_action_id ? '' : self::action_id($stored_action_id),
            ];
            if (count($notices) >= self::MAX_NOTICES) {
                break;
            }
        }
        $dismissals = [];
        foreach ($raw_dismissals as $item) {
            if (! is_array($item)) {
                continue;
            }
            $domain = self::domain((string) ($item['domain'] ?? ''));
            $observed_at = self::timestamp((string) ($item['observed_at'] ?? ''));
            if ('' === $domain || '' === $observed_at) {
                continue;
            }
            $stored_action_id = (string) ($item['action_id'] ?? '');
            $dismissals[] = [
                'domain' => $domain,
                'observed_at' => $observed_at,
                'action_id' => '' === $stored_action_id ? '' : self::action_id($stored_action_id),
            ];
            if (count($dismissals) >= self::MAX_DISMISSALS) {
                break;
            }
        }
        return ['notices' => $notices, 'dismissals' => $dismissals];
    }

    /**
     * @param array{
     *   notices:array<int,array{domain:string,observed_at:string,count:int,analytics_url:string,action_id:string}>,
     *   dismissals:array<int,array{domain:string,observed_at:string,action_id:string}>
     * } $state
     */
    private static function persist(array $state): bool
    {
        $next = [
            'notices' => array_slice(array_values($state['notices']), 0, self::MAX_NOTICES),
            'dismissals' => array_slice(array_values($state['dismissals']), 0, self::MAX_DISMISSALS),
        ];
        if (update_option(self::OPTION_KEY, $next, false)) {
            return true;
        }
        return self::state() === $next;
    }

    private static function is_newer(string $candidate, string $cursor): bool
    {
        return strtotime($candidate) > strtotime($cursor);
    }

    private static function action_id(string $value): string
    {
        $value = trim($value);
        return 1 === preg_match('/\Awpa_[a-f0-9]{16}\z/D', $value) ? $value : '';
    }

    private static function domain(string $value): string
    {
        $value = strtolower(rtrim(trim($value), '.'));
        if (strlen($value) > 253 || 1 !== preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $value)) {
            return '';
        }
        return $value;
    }

    private static function timestamp(string $value): string
    {
        $value = trim($value);
        return '' !== $value && false !== strtotime($value) ? substr(sanitize_text_field($value), 0, 40) : '';
    }

    private static function dashboard_url(string $value): string
    {
        $value = esc_url_raw(trim($value), ['https']);
        if ('' === $value) {
            return '';
        }
        $parts = wp_parse_url($value);
        if (
            ! is_array($parts)
            || 'https' !== strtolower((string) ($parts['scheme'] ?? ''))
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['port']) && 443 !== (int) $parts['port'])
        ) {
            return '';
        }
        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        return in_array($host, self::DASHBOARD_HOSTS, true) ? $value : '';
    }
}

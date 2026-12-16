<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

/** Stores and renders server-delivered notices for plugin administrators. */
final class PluginAlerts
{
    private const OPTION_KEY = 'encypher_plugin_alerts';
    private const DISMISSALS_KEY = 'encypher_alert_dismissals';
    private const MAX_ALERTS = 10;
    private const LINK_HOSTS = ['encypher.com', 'www.encypher.com', 'dashboard.encypher.com'];
    private const SEVERITY_CLASSES = [
        'info' => 'notice-info',
        'warning' => 'notice-warning',
        'critical' => 'notice-error',
    ];

    /** Register the two display surfaces and the authenticated dismissal action. */
    public static function register_hooks(): void
    {
        add_action('admin_notices', [self::class, 'render']);
        add_action('network_admin_notices', [self::class, 'render']);
        add_action('admin_post_encypher_dismiss_plugin_alert', [self::class, 'handle_dismissal']);
    }

    /**
     * Replace the delivered alert set. Invalid rows are dropped independently.
     *
     * @param array<int,mixed> $alerts
     */
    public static function replace_from_sync(array $alerts): void
    {
        $valid = [];
        foreach ($alerts as $alert) {
            $normalized = self::normalize($alert);
            if (null === $normalized) {
                continue;
            }
            $valid[] = $normalized;
            if (count($valid) >= self::MAX_ALERTS) {
                break;
            }
        }
        update_option(self::OPTION_KEY, $valid, false);
    }

    /**
     * Active alerts not dismissed by the current user on the current blog.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function current(): array
    {
        $active = self::active_alerts();
        if ([] === $active || ! function_exists('get_current_user_id')) {
            return $active;
        }
        $user_id = (int) get_current_user_id();
        if ($user_id <= 0) {
            return $active;
        }
        $all = get_user_meta($user_id, self::DISMISSALS_KEY, true);
        $blog_id = (string) self::blog_id();
        $dismissed = is_array($all) && isset($all[$blog_id]) && is_array($all[$blog_id])
            ? $all[$blog_id]
            : [];

        return array_values(array_filter(
            $active,
            static fn(array $alert): bool => ! isset($dismissed[$alert['id']])
                || ! is_string($dismissed[$alert['id']])
                || ! hash_equals($alert['updated_at'], $dismissed[$alert['id']])
        ));
    }

    /** Render alerts appropriate to the current administration screen. */
    public static function render(): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS)) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (! is_object($screen)) {
            return;
        }
        $screen_id = (string) ($screen->id ?? '');
        $screen_base = (string) ($screen->base ?? '');
        $encypher_screen = false !== strpos($screen_id, 'encypher');
        $shared_screen = in_array($screen_id, ['dashboard', 'plugins'], true)
            || in_array($screen_base, ['dashboard', 'plugins'], true);
        if (! $encypher_screen && ! $shared_screen) {
            return;
        }

        foreach (self::current() as $alert) {
            if (! $encypher_screen && 'critical' !== $alert['severity']) {
                continue;
            }
            $severity_class = self::SEVERITY_CLASSES[$alert['severity']] ?? self::SEVERITY_CLASSES['info'];
            echo '<div class="notice ' . esc_attr($severity_class) . ' encypher-plugin-alert">';
            echo '<p><strong>' . esc_html($alert['title']) . '</strong></p>';
            echo '<p>' . nl2br(esc_html($alert['body']));
            if (null !== $alert['link_url']) {
                echo ' <a href="' . esc_url($alert['link_url']) . '" target="_blank" rel="noopener noreferrer">'
                    . esc_html($alert['link_label']) . '</a>';
            }
            echo '</p>';
            if ($alert['dismissible']) {
                $blog_id = self::blog_id();
                $nonce_action = self::nonce_action($blog_id, $alert['id'], $alert['updated_at']);
                $dismiss_url = wp_nonce_url(
                    add_query_arg(
                        [
                            'action' => 'encypher_dismiss_plugin_alert',
                            'blog_id' => rawurlencode((string) $blog_id),
                            'alert_id' => rawurlencode($alert['id']),
                            'updated_at' => rawurlencode($alert['updated_at']),
                        ],
                        admin_url('admin-post.php')
                    ),
                    $nonce_action
                );
                echo '<p><a href="' . esc_url($dismiss_url) . '">' . esc_html__('Dismiss', 'encypher-provenance') . '</a></p>';
            }
            echo '</div>';
        }
    }

    /** Dismiss one exact delivered alert version for the session user. */
    public static function handle_dismissal(): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS)) {
            wp_die(esc_html__('You cannot dismiss this alert.', 'encypher-provenance'));
        }

        $blog_id = isset($_GET['blog_id']) ? absint(wp_unslash($_GET['blog_id'])) : 0;
        $alert_id = isset($_GET['alert_id']) ? sanitize_text_field(wp_unslash($_GET['alert_id'])) : '';
        $updated_at = isset($_GET['updated_at']) ? sanitize_text_field(wp_unslash($_GET['updated_at'])) : '';
        check_admin_referer(self::nonce_action($blog_id, $alert_id, $updated_at));

        if ($blog_id === self::blog_id() && $blog_id > 0) {
            self::dismiss($alert_id, $updated_at, $blog_id);
        }
        $redirect = function_exists('wp_get_referer') ? wp_get_referer() : '';
        wp_safe_redirect(is_string($redirect) && '' !== $redirect ? $redirect : admin_url());
        exit;
    }

    /**
     * Apply an already nonce-checked dismissal. Kept separate so its storage
     * boundary can be tested without weakening the admin-post handler.
     */
    private static function dismiss(string $alert_id, string $updated_at, int $blog_id): bool
    {
        $target = null;
        foreach (self::active_alerts() as $alert) {
            if ($alert['id'] === $alert_id) {
                $target = $alert;
                break;
            }
        }
        if (
            null === $target
            || ! $target['dismissible']
            || ! hash_equals($target['updated_at'], $updated_at)
        ) {
            return false;
        }

        $user_id = (int) get_current_user_id();
        if ($user_id <= 0) {
            return false;
        }
        $dismissals = get_user_meta($user_id, self::DISMISSALS_KEY, true);
        $dismissals = is_array($dismissals) ? $dismissals : [];
        $blog_key = (string) $blog_id;
        $blog_dismissals = isset($dismissals[$blog_key]) && is_array($dismissals[$blog_key])
            ? $dismissals[$blog_key]
            : [];

        $delivered_ids = [];
        foreach (self::stored() as $alert) {
            $delivered_ids[$alert['id']] = true;
        }
        $blog_dismissals = array_intersect_key($blog_dismissals, $delivered_ids);
        $blog_dismissals[$alert_id] = $updated_at;
        $dismissals[$blog_key] = $blog_dismissals;

        return false !== update_user_meta($user_id, self::DISMISSALS_KEY, $dismissals);
    }

    /** @return array<int,array<string,mixed>> */
    private static function active_alerts(): array
    {
        $now = time();
        return array_values(array_filter(
            self::stored(),
            static function (array $alert) use ($now): bool {
                $starts = strtotime($alert['starts_at']);
                $ends = null === $alert['ends_at'] ? null : strtotime($alert['ends_at']);
                return false !== $starts && $starts <= $now && (null === $ends || (false !== $ends && $ends > $now));
            }
        ));
    }

    /** @return array<int,array<string,mixed>> */
    private static function stored(): array
    {
        $stored = get_option(self::OPTION_KEY, []);
        if (! is_array($stored)) {
            return [];
        }
        $valid = [];
        foreach ($stored as $alert) {
            $normalized = self::normalize($alert);
            if (null !== $normalized) {
                $valid[] = $normalized;
            }
        }
        return array_slice($valid, 0, self::MAX_ALERTS);
    }

    /** @param mixed $raw @return array<string,mixed>|null */
    private static function normalize($raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $id = $raw['id'] ?? null;
        $severity = $raw['severity'] ?? null;
        $title = $raw['title'] ?? null;
        $body = $raw['body'] ?? null;
        $dismissible = $raw['dismissible'] ?? null;
        $starts_at = $raw['starts_at'] ?? null;
        $ends_at = array_key_exists('ends_at', $raw) ? $raw['ends_at'] : null;
        $updated_at = $raw['updated_at'] ?? null;
        $link_url = array_key_exists('link_url', $raw) ? $raw['link_url'] : null;
        $link_label = array_key_exists('link_label', $raw) ? $raw['link_label'] : null;

        if (
            ! is_string($id)
            || 1 !== preg_match('/\Aalr_[a-f0-9]{32}\z/D', $id)
            || ! is_string($severity)
            || ! isset(self::SEVERITY_CLASSES[$severity])
            || ! self::bounded_string($title, 120)
            || ! self::bounded_string($body, 1000)
            || ! is_bool($dismissible)
            || ! is_string($starts_at)
            || ! self::is_utc_iso8601($starts_at)
            || ! is_string($updated_at)
            || ! self::is_utc_iso8601($updated_at)
            || (! is_null($ends_at) && (! is_string($ends_at) || ! self::is_utc_iso8601($ends_at)))
        ) {
            return null;
        }
        if (is_string($ends_at) && strtotime($ends_at) <= strtotime($starts_at)) {
            return null;
        }

        if (null === $link_url) {
            if (null !== $link_label) {
                return null;
            }
        } elseif (! is_string($link_url) || ! self::allowed_link($link_url) || ! self::bounded_string($link_label, 40)) {
            return null;
        }

        return [
            'id' => $id,
            'severity' => $severity,
            'title' => $title,
            'body' => $body,
            'link_url' => $link_url,
            'link_label' => $link_label,
            'dismissible' => $dismissible,
            'starts_at' => $starts_at,
            'ends_at' => $ends_at,
            'updated_at' => $updated_at,
        ];
    }

    /** @param mixed $value */
    private static function bounded_string($value, int $max): bool
    {
        if (! is_string($value)) {
            return false;
        }
        $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
        return $length >= 1 && $length <= $max;
    }

    private static function allowed_link(string $url): bool
    {
        $forbidden_character = preg_match('/[\x00-\x20\x7F]|\s/u', $url);
        if ($url !== trim($url) || 0 !== $forbidden_character) {
            return false;
        }
        $parts = wp_parse_url($url);
        if (
            ! is_array($parts)
            || 'https' !== strtolower((string) ($parts['scheme'] ?? ''))
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])
            || ! isset($parts['host'])
        ) {
            return false;
        }
        $host = strtolower((string) $parts['host']);
        return in_array($host, self::LINK_HOSTS, true) && '' !== esc_url_raw($url, ['https']);
    }

    private static function is_utc_iso8601(string $value): bool
    {
        if (1 !== preg_match(
            '/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(?:Z|\+00:00)\z/D',
            $value,
            $parts
        )) {
            return false;
        }
        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && (int) $parts[4] <= 23
            && (int) $parts[5] <= 59
            && (int) $parts[6] <= 59;
    }

    private static function nonce_action(int $blog_id, string $alert_id, string $updated_at): string
    {
        return 'encypher_dismiss_plugin_alert:' . $blog_id . ':' . $alert_id . ':' . $updated_at;
    }

    private static function blog_id(): int
    {
        return function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
    }
}

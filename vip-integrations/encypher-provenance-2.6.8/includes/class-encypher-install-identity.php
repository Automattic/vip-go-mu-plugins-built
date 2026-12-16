<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-encypher-connection-security.php';

/**
 * Stable, pseudonymous identity for one WordPress install.
 *
 * The value is attribution, not authority. It never replaces a credential and
 * carries no site URL, account name, email address, or content identifier.
 */
final class InstallIdentity
{
    public const OPTION_KEY = 'encypher_provenance_install_id';
    public const SETTINGS_KEY = 'encypher_provenance_settings';
    public const FIELD = 'local_install_id';
    private const PATTERN = '/\Awpi_[a-f0-9]{32}\z/D';

    /**
     * Return the current identifier, creating it once when absent or malformed.
     *
     * @param array<string,mixed> $settings
     */
    public static function ensure(array $settings = []): string
    {
        $winner = trim((string) get_option(self::OPTION_KEY, ''));
        $loaded = get_option(self::SETTINGS_KEY, []);
        $loaded = is_array($loaded) ? $loaded : [];
        $settings = array_replace($settings, $loaded);

        if (1 !== preg_match(self::PATTERN, $winner)) {
            $legacy = trim((string) ($settings[self::FIELD] ?? ''));
            if (1 === preg_match(self::PATTERN, $legacy)) {
                $candidate = $legacy;
            } else {
                try {
                    $candidate = 'wpi_' . bin2hex(random_bytes(16));
                } catch (\Throwable $error) {
                    $candidate = 'wpi_' . str_replace('-', '', strtolower(wp_generate_uuid4()));
                }
            }
            if (1 !== preg_match(self::PATTERN, $candidate)) {
                return '';
            }
            if (! add_option(self::OPTION_KEY, $candidate, '', false)) {
                $existing = trim((string) get_option(self::OPTION_KEY, ''));
                if (1 !== preg_match(self::PATTERN, $existing)) {
                    update_option(self::OPTION_KEY, $candidate, false);
                }
            }
            $winner = trim((string) get_option(self::OPTION_KEY, ''));
        }
        if (1 !== preg_match(self::PATTERN, $winner)) {
            return '';
        }
        if (! isset($settings[self::FIELD]) || ! hash_equals($winner, (string) $settings[self::FIELD])) {
            $settings[self::FIELD] = $winner;
            ConnectionSecurity::save_settings($settings, false);
        }
        return $winner;
    }

    public static function is_valid(string $identifier): bool
    {
        return 1 === preg_match(self::PATTERN, trim($identifier));
    }

    /**
     * Attribution headers shared by operational requests.
     *
     * @param array<string,mixed> $settings
     * @return array<string,string>
     */
    public static function headers(array $settings = []): array
    {
        $install_id = self::ensure($settings);
        if ('' === $install_id) {
            return [];
        }
        return [
            'X-Encypher-Source' => 'wordpress',
            'X-Encypher-Source-Version' => substr(
                defined('ENCYPHER_PROVENANCE_VERSION') ? (string) ENCYPHER_PROVENANCE_VERSION : '',
                0,
                32
            ),
            'X-Encypher-Install-ID' => $install_id,
        ];
    }
}

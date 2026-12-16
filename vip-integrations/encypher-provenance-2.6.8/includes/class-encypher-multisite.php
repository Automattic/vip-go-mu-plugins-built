<?php
/**
 * WordPress Multisite connection reconciliation.
 *
 * A network may prepare sites and carry organization context. It never carries
 * bearer material. Every subsite completes the guided connection and receives
 * its own endpoint-bound, host-bound install credential.
 */
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/class-encypher-capabilities.php';
require_once __DIR__ . '/class-encypher-connection-security.php';
require_once __DIR__ . '/class-encypher-install-identity.php';
require_once __DIR__ . '/class-encypher-option-lock.php';

class Multisite
{
    private const ATTACH_ACTION = 'encypher_attach_network';
    private const SETTINGS_KEY = 'encypher_provenance_settings';
    private const NETWORK_ID_OPTION = 'encypher_provenance_network_id';
    private const OPERATIONS_OPTION = 'encypher_provenance_site_operations_connection';
    /** Serialises the two-option expiry write, through OptionLock. */
    private const EXPIRY_LOCK_OPTION = 'encypher_connection_expiry_lock';
    private const EXPIRY_LOCK_SECONDS = 30;

    /** What extend_connection_expiry() answers when another request holds the expiry lock. */
    public const EXPIRY_BUSY = '';

    private const ATTACH_CRON_HOOK = 'encypher_attach_network_batch';
    private const ATTACH_CURSOR_OPTION = 'encypher_attach_network_cursor';
    private const SITE_PAGE_SIZE = 50;
    private const ATTACH_BATCH_SIZE = 20;
    public function register_hooks(): void
    {
        if (! is_multisite()) {
            return;
        }
        add_action('network_admin_menu', [$this, 'register_network_page']);
        add_action('admin_post_' . self::ATTACH_ACTION, [$this, 'handle_attach']);
        add_action('wp_initialize_site', [$this, 'prepare_new_site'], 20, 1);
        add_action('update_option_' . self::SETTINGS_KEY, [self::class, 'reconcile_operations_connection'], 10, 2);
        add_action(self::ATTACH_CRON_HOOK, [$this, 'run_attach_batch']);
    }

    public static function activate(): void
    {
        if (! function_exists('is_multisite') || ! is_multisite()) {
            return;
        }
        self::active_network_id();
    }

    /** A stable network identifier. It is attribution, never authority. */
    public static function active_network_id(): string
    {
        $stored = trim((string) get_site_option(self::NETWORK_ID_OPTION, ''));
        if (1 === preg_match('/\Awpn_[a-f0-9]{32}\z/D', $stored)) {
            return $stored;
        }
        try {
            $stored = 'wpn_' . bin2hex(random_bytes(16));
        } catch (\Throwable $error) {
            $stored = 'wpn_' . str_replace('-', '', strtolower(wp_generate_uuid4()));
        }
        if (1 !== preg_match('/\Awpn_[a-f0-9]{32}\z/D', $stored)) {
            return '';
        }
        add_site_option(self::NETWORK_ID_OPTION, $stored);
        $winner = trim((string) get_site_option(self::NETWORK_ID_OPTION, ''));
        return 1 === preg_match('/\Awpn_[a-f0-9]{32}\z/D', $winner) ? $winner : '';
    }

    /**
     * Content requests use only this site's endpoint-bound credential.
     *
     * @param array<string,mixed>|null $settings
     * @return array{api_base_url:string,api_key:string,source:string}
     */
    public static function content_connection(?array $settings = null): array
    {
        return self::local_connection($settings, 'content');
    }

    /**
     * Operational requests also require this site's own credential. There is
     * deliberately no fallback to a main-site or network content secret.
     *
     * @param array<string,mixed>|null $settings
     * @return array{api_base_url:string,api_key:string,source:string}
     */
    public static function operations_connection(?array $settings = null): array
    {
        if (class_exists(Config::class) && Config::is_managed()) {
            return self::local_connection($settings, 'operations');
        }
        if (! function_exists('is_multisite') || ! is_multisite()) {
            return self::local_connection($settings, 'operations');
        }
        if (null === $settings) {
            $loaded = get_option(self::SETTINGS_KEY, []);
            $settings = is_array($loaded) ? $loaded : [];
        }
        $record = get_option(self::OPERATIONS_OPTION, []);
        if (! is_array($record) || ! self::operations_record_valid($record, $settings)) {
            // Not usable with these settings, and left exactly where it is. A
            // read never deletes: the settings a reader holds can be older
            // than a record another request has just renewed. Deletion
            // belongs to the steps that end or rebind the connection.
            $base = ConnectionSecurity::normalize_api_base_url((string) ($settings['api_base_url'] ?? ''));
            return [
                'api_base_url' => '' !== $base ? $base : ConnectionSecurity::DEFAULT_API_BASE,
                'api_key' => '',
                'source' => 'none',
            ];
        }
        return [
            'api_base_url' => (string) $record['api_base_url'],
            'api_key' => (string) $record['api_key'],
            'source' => 'operations',
        ];
    }

    /**
     * Persist the separate site-operations credential returned by the guided
     * connection flow. The content credential remains in plugin settings.
     *
     * @param array<string,mixed> $metadata
     */
    public static function bind_operations_connection(
        string $api_base_url,
        string $api_key,
        array $metadata
    ): bool {
        if (class_exists(Config::class) && Config::is_managed()) {
            return false;
        }
        $settings = get_option(self::SETTINGS_KEY, []);
        $settings = is_array($settings) ? $settings : [];
        $api_base_url = ConnectionSecurity::normalize_api_base_url($api_base_url);
        $api_key = trim($api_key);
        $organization_id = self::token((string) ($metadata['organization_id'] ?? ''), 128);
        $current_org = self::token((string) ($settings['organization_id'] ?? ''), 128);
        $host = self::current_host();
        $expires_at = trim((string) ($metadata['credential_expires_at'] ?? ''));
        if (
            '' === $api_key
            || strlen($api_key) > 4096
            || 1 === preg_match('/[\\x00-\\x20\\x7f]/', $api_key)
            || '' === $organization_id
            || '' === $current_org
            || ! hash_equals($current_org, $organization_id)
            || '' === $host
            || ! ConnectionSecurity::configuration_url_allowed($api_base_url)
            || ('' !== $expires_at && (false === strtotime($expires_at) || strtotime($expires_at) <= time()))
        ) {
            return false;
        }
        $record = [
            'api_base_url' => $api_base_url,
            'api_key' => $api_key,
            'credential_origin' => ConnectionSecurity::origin($api_base_url),
            'credential_development_origin' => ! ConnectionSecurity::is_approved_production_url($api_base_url),
            'credential_class' => 'wordpress_site_operations',
            'credential_host' => $host,
            'credential_expires_at' => substr(sanitize_text_field($expires_at), 0, 40),
            'organization_id' => $organization_id,
        ];
        if (! self::operations_record_valid($record, $settings)) {
            return false;
        }
        return false !== update_option(self::OPERATIONS_OPTION, $record, false)
            || get_option(self::OPERATIONS_OPTION, []) === $record;
    }

    /**
     * Bind the OAuth content and site-operations credentials as one local
     * connection. Any failed write restores both prior option values.
     *
     * @param array<string,mixed> $settings
     * @param array<string,mixed> $metadata
     * @return array<string,mixed>|null
     */
    public static function bind_connection_pair(
        array $settings,
        string $api_base_url,
        string $content_key,
        string $operations_key,
        array $metadata
    ): ?array {
        if (class_exists(Config::class) && Config::is_managed()) {
            return null;
        }
        $api_base_url = ConnectionSecurity::normalize_api_base_url($api_base_url);
        $content_key = trim($content_key);
        $operations_key = trim($operations_key);
        $credential_class = (string) ($metadata['credential_class'] ?? '');
        $credential_host = ConnectionSecurity::canonical_host((string) ($metadata['credential_host'] ?? ''));
        $expires_at = trim((string) ($metadata['credential_expires_at'] ?? ''));
        $organization_id = self::token((string) ($settings['organization_id'] ?? ''), 128);
        if (
            'wordpress_install' !== $credential_class
            || '' === $credential_host
            || ! hash_equals(self::current_host(), $credential_host)
            || '' === $expires_at
            || false === strtotime($expires_at)
            || strtotime($expires_at) <= time()
            || '' === $organization_id
            || '' === $content_key
            || '' === $operations_key
            || strlen($content_key) > 4096
            || strlen($operations_key) > 4096
            || 1 === preg_match('/[\\x00-\\x20\\x7f]/', $content_key)
            || 1 === preg_match('/[\\x00-\\x20\\x7f]/', $operations_key)
            || ! ConnectionSecurity::configuration_url_allowed($api_base_url)
        ) {
            return null;
        }

        $candidate = ConnectionSecurity::bind(
            $settings,
            $api_base_url,
            $content_key,
            [
                'credential_class' => $credential_class,
                'credential_host' => $credential_host,
                'credential_expires_at' => $expires_at,
            ]
        );
        if (
            ! hash_equals($content_key, trim((string) ($candidate['api_key'] ?? '')))
            || 'wordpress_install' !== (string) ($candidate['credential_class'] ?? '')
            || ! hash_equals($credential_host, (string) ($candidate['credential_host'] ?? ''))
            || ! hash_equals(
                sanitize_text_field($expires_at),
                (string) ($candidate['credential_expires_at'] ?? '')
            )
        ) {
            return null;
        }

        $old_settings = get_option(self::SETTINGS_KEY, null);
        $old_operations = get_option(self::OPERATIONS_OPTION, null);
        $old_credentials = ConnectionSecurity::credentials_snapshot();
        $had_settings = null !== $old_settings;
        $had_operations = null !== $old_operations;

        // What the option will hold once the write markers are spent and the
        // credential has been lifted out and folded back in.
        $persisted = ConnectionSecurity::comparable_settings($candidate);
        $settings_written = ConnectionSecurity::save_settings($candidate, false)
            || ConnectionSecurity::comparable_settings(get_option(self::SETTINGS_KEY, [])) === $persisted;
        if (
            ! $settings_written
            || ! self::bind_operations_connection(
                $api_base_url,
                $operations_key,
                [
                    'organization_id' => $organization_id,
                    'credential_expires_at' => $expires_at,
                ]
            )
            || ConnectionSecurity::comparable_settings(get_option(self::SETTINGS_KEY, [])) !== $persisted
        ) {
            self::restore_option(self::SETTINGS_KEY, $had_settings, $old_settings);
            self::restore_option(self::OPERATIONS_OPTION, $had_operations, $old_operations);
            // The settings restore cannot carry the credential back: only a
            // bind may introduce one, and this one failed. Put back exactly
            // the credential this attempt displaced, or none if there was
            // none, so a rejected pair leaves the site as it was.
            ConnectionSecurity::restore_credentials($old_credentials);
            return null;
        }
        // Both halves committed: this is a new connection, and the renewal
        // history of the one it replaced no longer describes anything.
        delete_option(ConnectionSecurity::RENEWAL_STATE_OPTION);
        return $persisted;
    }

    /** @param mixed $value */
    private static function restore_option(string $key, bool $existed, $value): void
    {
        if (! $existed) {
            delete_option($key);

            return;
        }
        if (self::SETTINGS_KEY === $key && is_array($value)) {
            // The settings option has the screen sanitizer on its write
            // filter, which rebuilds a partial form over the stored row. A
            // restore is plugin code putting back exactly what it displaced,
            // so it goes back the way it was read.
            ConnectionSecurity::save_settings($value, false);

            return;
        }
        update_option($key, $value, false);
    }

    public static function clear_operations_connection(): void
    {
        delete_option(self::OPERATIONS_OPTION);
    }

    /**
     * Remove the operations record when a settings write ends the connection
     * it belongs to.
     *
     * Only that lifecycle step deletes it: a disconnect or clear, which drops
     * the content credential's origin, or a reconnect that rebinds the site
     * to a different credential class. A write that still describes this
     * site's install connection never deletes the record, whatever its date:
     * the settings it carries may be older than a renewal another request
     * has just written, and the record is then the newer half, not a stray.
     *
     * @param mixed $old_value
     * @param mixed $new_value
     */
    public static function reconcile_operations_connection($old_value, $new_value): void
    {
        $settings = ConnectionSecurity::inject_credentials(is_array($new_value) ? $new_value : []);
        if (
            'wordpress_install' === (string) ($settings['credential_class'] ?? '')
            && '' !== trim((string) ($settings['credential_origin'] ?? ''))
        ) {
            return;
        }
        $record = get_option(self::OPERATIONS_OPTION, []);
        if (is_array($record) && [] !== $record) {
            self::clear_operations_connection();
        }
    }
    /**
     * @param array<string,mixed>|null $settings
     * @return array{api_base_url:string,api_key:string,source:string}
     */
    private static function local_connection(?array $settings, string $purpose): array
    {
        if (null === $settings) {
            $loaded = get_option(self::SETTINGS_KEY, []);
            $settings = is_array($loaded) ? $loaded : [];
        }
        $settings = ConnectionSecurity::secure_settings($settings);
        if (class_exists(Config::class) && Config::is_managed() && ! Config::is_ready()) {
            return ['api_base_url' => ConnectionSecurity::DEFAULT_API_BASE, 'api_key' => '', 'source' => 'none'];
        }
        $base = ConnectionSecurity::normalize_api_base_url((string) ($settings['api_base_url'] ?? ''));
        if ('' === $base) {
            $base = ConnectionSecurity::DEFAULT_API_BASE;
        }
        $key = ConnectionSecurity::credential_for_request($settings, $base . '/');
        if ('' === $key || (! empty($settings['network_connection_required']) && ! (class_exists(Config::class) && Config::is_managed()))) {
            return ['api_base_url' => $base, 'api_key' => '', 'source' => 'none'];
        }
        return ['api_base_url' => $base, 'api_key' => $key, 'source' => $purpose];
    }

    public function register_network_page(): void
    {
        if (! Capabilities::allows(Capabilities::MULTISITE)) {
            return;
        }
        add_submenu_page(
            'settings.php',
            __('Encypher Network Provenance', 'encypher-provenance'),
            __('Encypher Provenance', 'encypher-provenance'),
            'manage_network_options',
            'encypher-network',
            [$this, 'render_network_page']
        );
    }

    /** @return array<string,mixed> */
    private function connection_for_current_site(): array
    {
        $settings = ConnectionSecurity::migrate_current_site();
        $connection = self::content_connection($settings);
        return [
            'api_key' => $connection['api_key'],
            'api_base_url' => $connection['api_base_url'],
            'organization_id' => self::token((string) ($settings['organization_id'] ?? ''), 128),
            'organization_name' => substr(sanitize_text_field((string) ($settings['organization_name'] ?? '')), 0, 200),
            'network_connection_required' => ! empty($settings['network_connection_required']),
            'install_id' => InstallIdentity::ensure($settings),
            'entitlements' => Capabilities::snapshot(),
        ];
    }

    public function render_network_page(): void
    {
        if (! current_user_can('manage_network_options')) {
            wp_die(esc_html__('You do not have permission to manage this network.', 'encypher-provenance'));
        }
        if (! Capabilities::allows(Capabilities::MULTISITE)) {
            wp_die(esc_html__('Encypher has not enabled network management for this account.', 'encypher-provenance'));
        }

        $main_site_id = (int) get_main_site_id();
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- reads/migrates primary-site connection options only; all HTML is rendered after finally restores context.
        switch_to_blog($main_site_id);
        try {
            $source = $this->connection_for_current_site();
        } finally {
            restore_current_blog();
        }

        echo '<div class="wrap"><h1>' . esc_html__('Encypher Network Provenance', 'encypher-provenance') . '</h1>';
        $managed = class_exists(Config::class) && Config::is_managed();
        if ($managed) {
            echo '<p>' . esc_html__('Network connections are managed in VIP_ENCYPHER_PROVENANCE_CONFIG. Ask the site configuration owner to change them; no credentials are copied into site or network settings.', 'encypher-provenance') . '</p>';
        } else {
        $prepared = isset($_GET['encypher_attached']) ? (int) $_GET['encypher_attached'] : -1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only count from the nonce-protected attach redirect, cast to int.
        if ($prepared >= 0) {
            $prepared_message = sprintf(
                /* translators: %d: number of subsites prepared for secure reconnection. */
                _n('Prepared %d subsite for secure reconnect.', 'Prepared %d subsites for secure reconnect.', $prepared, 'encypher-provenance'),
                $prepared
            );
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($prepared_message) . '</p></div>';
        }
        echo '<p>' . esc_html__('Network preparation removes copied legacy secrets and guides each site through its own connection. It never copies the primary site credential or an entitlement snapshot.', 'encypher-provenance') . '</p>';

        if ('' === (string) $source['api_key']) {
            $primary_settings_url = get_admin_url($main_site_id, 'admin.php?page=encypher');
            echo '<div class="notice notice-warning"><p>'
                . esc_html__('Connect the primary site first, then return here to prepare the remaining sites.', 'encypher-provenance')
                . ' <a href="' . esc_url($primary_settings_url) . '">' . esc_html__('Open primary site setup', 'encypher-provenance') . '</a>'
                . '</p></div>';
        }

        if ('' !== (string) $source['api_key']) {
            echo '<form method="post" action="' . esc_url(network_admin_url('admin-post.php')) . '" style="margin:1em 0"><input type="hidden" name="action" value="' . esc_attr(self::ATTACH_ACTION) . '">';
            wp_nonce_field(self::ATTACH_ACTION);
            submit_button(__('Prepare network sites for secure reconnect', 'encypher-provenance'));
            echo '</form>';
        }
        }

        $page = max(1, isset($_GET['encypher_page']) ? absint($_GET['encypher_page']) : 1); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination on a network-admin screen.
        $offset = ($page - 1) * self::SITE_PAGE_SIZE;
        $site_count = (int) get_sites(['count' => true]);
        $sites = get_sites(['number' => self::SITE_PAGE_SIZE, 'offset' => $offset]);
        echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__('Connection status for sites in this network', 'encypher-provenance') . '</caption><thead><tr><th>' . esc_html__('Site', 'encypher-provenance') . '</th><th>' . esc_html__('Organization context', 'encypher-provenance') . '</th><th>' . esc_html__('Site connection', 'encypher-provenance') . '</th></tr></thead><tbody>';
        foreach ($sites as $site) {
            $blog_id = (int) $site->blog_id;
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- reads connection options, site name and URLs only; no target-theme rendering, and finally restores context before output.
            switch_to_blog($blog_id);
            try {
                $connection = $this->connection_for_current_site();
                $name = get_bloginfo('name');
                $url = home_url();
                $connect_url = admin_url('admin.php?page=encypher');
            } finally {
                restore_current_blog();
            }
            $connected = '' !== (string) $connection['api_key'];
            $needs_reconnect = ! empty($connection['network_connection_required']) || ! $connected;
            echo '<tr><td>' . esc_html($name) . '<br><small>' . esc_html($url) . ($blog_id === $main_site_id ? ' - ' . esc_html__('primary', 'encypher-provenance') : '') . '</small></td>';
            echo '<td>' . esc_html((string) ($connection['organization_name'] ?: $connection['organization_id'] ?: '-')) . '</td><td>';
            echo esc_html($managed
                ? ($connected ? __('Managed connection configured', 'encypher-provenance') : __('Managed configuration missing or invalid', 'encypher-provenance'))
                : ($needs_reconnect ? __('Secure per-site connection required', 'encypher-provenance') : __('Connected with this site credential', 'encypher-provenance')));
            if ($needs_reconnect && ! $managed) {
                echo '<br><a href="' . esc_url($connect_url) . '">' . esc_html__('Connect this site', 'encypher-provenance') . '</a>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        $total_pages = max(1, (int) ceil($site_count / self::SITE_PAGE_SIZE));
        if ($total_pages > 1) {
            echo '<div class="tablenav"><div class="tablenav-pages">';
            echo wp_kses_post(paginate_links([
                'base' => add_query_arg('encypher_page', '%#%', network_admin_url('settings.php?page=encypher-network')),
                'format' => '',
                'current' => $page,
                'total' => $total_pages,
            ]));
            echo '</div></div>';
        }

        echo '</div>';
    }

    public function handle_attach(): void
    {
        if (! current_user_can('manage_network_options')) {
            wp_die(esc_html__('You do not have permission to manage this network.', 'encypher-provenance'));
        }
        if (! Capabilities::allows(Capabilities::MULTISITE)) {
            wp_die(esc_html__('Encypher has not enabled network management for this account.', 'encypher-provenance'));
        }
        check_admin_referer(self::ATTACH_ACTION);
        if (class_exists(Config::class) && Config::is_managed()) {
            wp_die(esc_html__('Network connections are managed in VIP_ENCYPHER_PROVENANCE_CONFIG.', 'encypher-provenance'));
        }

        $main_site_id = (int) get_main_site_id();
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- reads/migrates primary-site connection options only for authorized attach; finally restores context before redirect.
        switch_to_blog($main_site_id);
        try {
            $source = $this->connection_for_current_site();
        } finally {
            restore_current_blog();
        }
        $count = $this->attach_all_sites($source);

        wp_safe_redirect(add_query_arg(['page' => 'encypher-network', 'encypher_attached' => $count], network_admin_url('settings.php')));
        exit;
    }
    /**
     * Whether an operations record is bound to the connection these settings
     * describe: same endpoint, origin, host and organization, the right
     * credential classes, and a well-formed expiry. This is identity only:
     * whether the record may be used now is operations_record_valid(), which
     * also requires it to be unexpired and paired. A record that has expired
     * is still the record this connection binds, so it can be repaired.
     *
     * @param array<string,mixed> $record
     * @param array<string,mixed> $settings
     */
    private static function operations_record_bound(array $record, array $settings): bool
    {
        $base = ConnectionSecurity::normalize_api_base_url((string) ($record['api_base_url'] ?? ''));
        $settings_base = ConnectionSecurity::normalize_api_base_url((string) ($settings['api_base_url'] ?? ''));
        $key = trim((string) ($record['api_key'] ?? ''));
        $origin = ConnectionSecurity::origin($base);
        $bound_origin = (string) ($record['credential_origin'] ?? '');
        $bound_host = ConnectionSecurity::canonical_host((string) ($record['credential_host'] ?? ''));
        $organization_id = self::token((string) ($record['organization_id'] ?? ''), 128);
        $settings_org = self::token((string) ($settings['organization_id'] ?? ''), 128);
        $expires_at = trim((string) ($record['credential_expires_at'] ?? ''));
        $record_timestamp = '' === $expires_at ? false : strtotime($expires_at);
        $settings_host = ConnectionSecurity::canonical_host((string) ($settings['credential_host'] ?? ''));

        return '' !== $key
            && strlen($key) <= 4096
            && 1 !== preg_match('/[\\x00-\\x20\\x7f]/', $key)
            && '' !== $base
            && '' !== $settings_base
            && hash_equals($settings_base, $base)
            && '' !== $origin
            && '' !== $bound_origin
            && hash_equals($bound_origin, $origin)
            && ConnectionSecurity::stored_url_allowed($record, $base)
            && 'wordpress_site_operations' === (string) ($record['credential_class'] ?? '')
            && 'wordpress_install' === (string) ($settings['credential_class'] ?? '')
            && '' !== $bound_host
            && '' !== $settings_host
            && hash_equals($bound_host, self::current_host())
            && hash_equals($settings_host, self::current_host())
            && '' !== $organization_id
            && '' !== $settings_org
            && hash_equals($settings_org, $organization_id)
            && empty($settings['network_connection_required'])
            && false !== $record_timestamp;
    }

    /**
     * Whether an operations record may be used with these settings.
     *
     * It must be bound to them, and its expiry must pair with theirs. The two
     * halves were bound together, so they normally carry the same date. A
     * renewal extends both server-side in one statement and then writes two
     * local options, so for a moment the record can lag the settings. The
     * server renews only inside the final fortnight, so a lagging record
     * still inside that window is a renewal in flight, and is accepted. A
     * record that lags with more time left, or that claims to outlive its
     * content credential, does not pair with these settings.
     *
     * Not pairing is a reason not to use the record, never a reason to delete
     * it: the settings a reader holds may be older than the record, which
     * another request has just renewed.
     *
     * @param array<string,mixed> $record
     * @param array<string,mixed> $settings
     */
    private static function operations_record_valid(array $record, array $settings): bool
    {
        if (! self::operations_record_bound($record, $settings)) {
            return false;
        }
        // Bound is identity; usable also means not yet expired. An expired
        // record is never used for a request, however it pairs.
        if ((int) strtotime(trim((string) $record['credential_expires_at'])) <= time()) {
            return false;
        }
        $expires_at = trim((string) $record['credential_expires_at']);
        $settings_expires_at = trim((string) ($settings['credential_expires_at'] ?? ''));
        if (hash_equals($expires_at, $settings_expires_at)) {
            return true;
        }
        $record_timestamp = (int) strtotime($expires_at);
        $settings_timestamp = strtotime($settings_expires_at);

        return false !== $settings_timestamp
            && $record_timestamp < $settings_timestamp
            && $record_timestamp - time() <= ConnectionSecurity::RENEWAL_WINDOW_DAYS * DAY_IN_SECONDS;
    }

    /**
     * Carry the content credential's expiry into an operations record that
     * lags it.
     *
     * A record that lags with more than a fortnight left is not used, and the
     * hourly sync reports with the operations credential, so the sync could
     * never fetch the answer that repairs it. The content credential's date
     * came from Encypher, which moves both halves in one statement, so it is
     * the date the record should carry. Any bound record with an earlier date
     * is carried across, inside the window too. This is the pass every
     * adopter makes, with the date already stored: it rereads both halves
     * under the expiry lock and only ever moves a date later.
     *
     * @param array<string,mixed> $settings The settings as read, credential folded in.
     */
    public static function converge_operations_expiry(array $settings): void
    {
        if (class_exists(Config::class) && Config::is_managed()) {
            return;
        }
        if (! function_exists('is_multisite') || ! is_multisite()) {
            return;
        }
        $record = get_option(self::OPERATIONS_OPTION, []);
        if (! is_array($record) || ! self::operations_record_bound($record, $settings)) {
            return;
        }
        $settings_timestamp = ConnectionSecurity::credential_expiry_timestamp($settings);
        if (null !== $settings_timestamp && (int) strtotime((string) $record['credential_expires_at']) < $settings_timestamp) {
            // The operations key this pass judged travels with the call, so
            // the locked pass refuses a record rebound in the meantime.
            self::extend_connection_expiry(
                $settings,
                (string) $settings['credential_expires_at'],
                trim((string) ($record['api_key'] ?? ''))
            );
        }
    }

    /**
     * Carry one later expiry into both halves of the connection a call was
     * made with, or decline.
     *
     * The credentials themselves are untouched: a renewal extends the lease
     * on the keys this site already holds, so only a date moves. The call
     * that produced the date can take fifteen seconds, and in that time the
     * site can be reconnected, rebound or renewed by another request. So
     * everything the decision rests on is read once: the settings row as
     * stored, the credential stored beside it and, on multisite, the
     * operations record. The same bytes are then the expectation of every
     * conditional write, and the settings write is also fenced on the
     * credential row, because a reconnect replaces the credential before it
     * rewrites the settings. Nothing committed after the read can receive a
     * date that was checked against something else, and a lost swap writes
     * nothing and is retried on the next sync.
     *
     * Two adopters with two different later dates would each make two such
     * writes, and interleaved they could leave the halves on different
     * dates. So the whole pass holds this site's expiry lock. An adopter
     * that finds it held is busy, not refused: it writes nothing and is
     * retried on the next sync.
     *
     * The date only moves later. Both halves are reconciled on every call,
     * including when the settings row already carries this date or a later
     * one: that is how a renewal whose operations write failed converges
     * instead of staying half applied for ever.
     *
     * @param array<string,mixed> $observed            The settings the call was made with, credential folded in.
     * @param string|null         $observed_operations The operations credential the call was made with, on multisite.
     * @return string|null The expiry this connection now holds; EXPIRY_BUSY when another request holds
     *                     the expiry lock; null when the date or the stored connection was refused.
     */
    public static function extend_connection_expiry(array $observed, string $expires_at, ?string $observed_operations = null): ?string
    {
        if (class_exists(Config::class) && Config::is_managed()) {
            return null;
        }
        $expires_at = substr(sanitize_text_field(trim($expires_at)), 0, 40);
        $timestamp = strtotime($expires_at);
        if ('' === $expires_at || false === $timestamp || $timestamp <= time()) {
            return null;
        }
        $lock = OptionLock::acquire(self::EXPIRY_LOCK_OPTION, self::EXPIRY_LOCK_SECONDS);
        if (null === $lock) {
            return self::EXPIRY_BUSY;
        }
        try {
            return self::extend_locked($observed, $expires_at, $timestamp, $observed_operations);
        } finally {
            OptionLock::release(self::EXPIRY_LOCK_OPTION, $lock);
        }
    }

    /**
     * The body of extend_connection_expiry(), run under the expiry lock.
     *
     * @param array<string,mixed> $observed
     */
    private static function extend_locked(array $observed, string $expires_at, int $timestamp, ?string $observed_operations): ?string
    {
        // Everything below is read again under the lock, from the rows
        // themselves. A cached copy that lags the row would only lose the
        // exact-value swaps below, on every pass, and never converge.
        self::forget_cached_option(self::SETTINGS_KEY);
        self::forget_cached_option(ConnectionSecurity::CREDENTIALS_OPTION);
        self::forget_cached_option(self::OPERATIONS_OPTION);
        $stored = ConnectionSecurity::stored_row();
        $credentials = ConnectionSecurity::credentials_snapshot();
        $current = ConnectionSecurity::inject_credentials($stored);
        $multisite = function_exists('is_multisite') && is_multisite();
        $record = $multisite ? get_option(self::OPERATIONS_OPTION, []) : [];
        $record = is_array($record) ? $record : [];

        $observed_key = trim((string) ($observed['api_key'] ?? ''));
        $stored_key = trim((string) ($credentials['api_key'] ?? ''));
        if (
            null === $credentials
            || '' === $observed_key
            || '' === $stored_key
            || ! hash_equals(hash('sha256', $observed_key), hash('sha256', $stored_key))
            || 'wordpress_install' !== (string) ($current['credential_class'] ?? '')
            || ! hash_equals((string) ($observed['credential_origin'] ?? ''), (string) ($current['credential_origin'] ?? ''))
            || ! hash_equals((string) ($observed['credential_host'] ?? ''), (string) ($current['credential_host'] ?? ''))
            || ! hash_equals((string) ($observed['organization_id'] ?? ''), (string) ($current['organization_id'] ?? ''))
        ) {
            // Reconnected, disconnected or rebound since the call was made.
            // The date describes a credential that is no longer stored.
            return null;
        }
        if (null !== $observed_operations) {
            $stored_operations = trim((string) ($record['api_key'] ?? ''));
            if (
                '' === $observed_operations
                || '' === $stored_operations
                || ! hash_equals(hash('sha256', $observed_operations), hash('sha256', $stored_operations))
            ) {
                // The operations half was rebound while this was in flight.
                return null;
            }
        }

        $stored_timestamp = ConnectionSecurity::credential_expiry_timestamp($current);
        if (null !== $stored_timestamp && $stored_timestamp >= $timestamp) {
            // Already at least this long. Still repair a partial projection
            // or operations renewal, without shortening either credential.
            $expires_at = (string) $current['credential_expires_at'];
        }
        if ((string) ($current['credential_expires_at'] ?? '') !== $expires_at) {
            $renewed = ConnectionSecurity::renewed_binding($current, $credentials, $expires_at);
            if (! self::swap_option(ConnectionSecurity::CREDENTIALS_OPTION, $credentials, $renewed['credentials'])) {
                return null;
            }
            $credentials = $renewed['credentials'];
            $replacement = $renewed['settings'];
        } else {
            $replacement = $current;
            foreach (ConnectionSecurity::CREDENTIAL_FIELDS as $field) {
                unset($replacement[$field]);
            }
        }
        // Publish the renewed security tuple first. A failed or stale raw-row
        // projection remains readable from that tuple and is repaired later.
        if ($replacement !== $stored && ! self::swap_option(self::SETTINGS_KEY, $stored, $replacement, $credentials)) {
            return null;
        }
        if ([] === $record || (string) ($record['credential_expires_at'] ?? '') === $expires_at) {
            // Single site, nothing paired, or the pair already agrees.
            return $expires_at;
        }
        $record_expires = trim((string) ($record['credential_expires_at'] ?? ''));
        $record_timestamp = '' === $record_expires ? false : strtotime($record_expires);
        if (false !== $record_timestamp && $record_timestamp >= (int) strtotime($expires_at)) {
            // The operations half already runs at least this long. A date
            // only ever moves later, on either half.
            return $expires_at;
        }
        $renewed_record = $record;
        $renewed_record['credential_expires_at'] = $expires_at;
        $settings_after = $replacement;
        if (
            ! self::operations_record_valid($renewed_record, $settings_after)
            || ! self::swap_option(self::OPERATIONS_OPTION, $record, $renewed_record, $credentials)
        ) {
            return null;
        }

        return $expires_at;
    }

    /** Whether $wpdb can run a prepared statement against an allowlisted options table. */
    private static function options_table_usable(): bool
    {
        global $wpdb;

        return isset($wpdb->options)
            && is_string($wpdb->options)
            && 1 === preg_match('/\A[A-Za-z0-9_]+\z/D', $wpdb->options)
            && is_callable([$wpdb, 'prepare'])
            && is_callable([$wpdb, 'query']);
    }

    /** Drop every cached reading of one option row written behind update_option()'s back. */
    private static function forget_cached_option(string $option_name): void
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($option_name, 'options');
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('notoptions', 'options');
        }
    }

    /**
     * Replace one option, and only while it still holds what was read.
     *
     * update_option() writes whatever it is handed, which is a lost update
     * whenever a reconnect commits between the comparison above and this
     * write. The condition travels with the statement instead, exactly as
     * the plugin's other fenced option writes do, and zero affected rows
     * means somebody else won: nothing is written, and the caller retries
     * on its own schedule. A fence names the credential row as read, and
     * the write lands only while that row is unchanged too.
     *
     * @param array<string,mixed>      $observed
     * @param array<string,mixed>      $replacement
     * @param array<string,mixed>|null $credential_fence
     */
    private static function swap_option(string $option_name, array $observed, array $replacement, ?array $credential_fence = null): bool
    {
        global $wpdb;
        if (self::SETTINGS_KEY === $option_name) {
            // This write bypasses the settings filters, including the one that
            // lifts bearer material out of the autoloaded row. So it refuses
            // any row that carries some, rather than storing it there.
            foreach (ConnectionSecurity::CREDENTIAL_FIELDS as $field) {
                if (array_key_exists($field, $replacement)) {
                    return false;
                }
            }
        }
        if (! self::options_table_usable() || ! function_exists('maybe_serialize')) {
            return false;
        }
        if (null === $credential_fence) {
            $statement = $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s",
                maybe_serialize($replacement),
                $option_name,
                maybe_serialize($observed)
            );
        } else {
            $statement = $wpdb->prepare(
                "UPDATE {$wpdb->options} AS target INNER JOIN {$wpdb->options} AS credential"
                . ' ON credential.option_name = %s AND BINARY credential.option_value = BINARY %s'
                . ' SET target.option_value = %s'
                . ' WHERE target.option_name = %s AND BINARY target.option_value = BINARY %s',
                ConnectionSecurity::CREDENTIALS_OPTION,
                maybe_serialize($credential_fence),
                maybe_serialize($replacement),
                $option_name,
                maybe_serialize($observed)
            );
        }
        $swapped = $wpdb->query($statement); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- exact-value CAS stops a late renewal overwriting a reconnect; the statement is prepared immediately above, the options table name passes the strict identifier allowlist, and the caches this bypasses are cleared below.
        if (! is_numeric($swapped) || (int) $swapped < 1) {
            return false;
        }
        self::forget_cached_option($option_name);

        return true;
    }

    /**
     * This site's host as Encypher binds credentials to it: lowercase, no
     * trailing dot, no leading "www." (the server's canonical host). The
     * exact host, "www." kept, is what domain proof uses instead.
     */
    private static function current_host(): string
    {
        return ConnectionSecurity::current_site_host();
    }

    /**
     * Prepare one bounded batch and persist the resume cursor.
     *
     * @param array<string,mixed> $source
     */
    public function attach_all_sites(array $source): int
    {
        if (class_exists(Config::class) && Config::is_managed()) {
            return 0;
        }
        $source_key = trim((string) ($source['api_key'] ?? ''));
        $source_org = self::token((string) ($source['organization_id'] ?? ''), 128);
        $snapshot = isset($source['entitlements']) && is_array($source['entitlements']) ? $source['entitlements'] : [];
        if ('' === $source_key || '' === $source_org || ! Capabilities::snapshot_allows($snapshot, Capabilities::MULTISITE)) {
            delete_site_option(self::ATTACH_CURSOR_OPTION);
            return 0;
        }

        $offset = max(0, (int) get_site_option(self::ATTACH_CURSOR_OPTION, 0));
        $site_ids = get_sites([
            'number' => self::ATTACH_BATCH_SIZE,
            'offset' => $offset,
            'fields' => 'ids',
        ]);
        if (! is_array($site_ids) || [] === $site_ids) {
            delete_site_option(self::ATTACH_CURSOR_OPTION);
            return 0;
        }

        $main_site_id = (int) get_main_site_id();
        $prepared = 0;
        foreach ($site_ids as $blog_id) {
            $blog_id = (int) $blog_id;
            if ($blog_id === $main_site_id) {
                continue;
            }
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- bounded data-only credential cleanup and install-identity preparation, not theme rendering; finally restores context even on continue.
            switch_to_blog($blog_id);
            try {
                $settings = get_option(self::SETTINGS_KEY, []);
                $settings = is_array($settings) ? $settings : [];
                $local_key = trim((string) ($settings['api_key'] ?? ''));
                $copied = '' !== $local_key && hash_equals($source_key, $local_key);
                $legacy_unbound = '' !== $local_key
                    && empty($settings['credential_origin'])
                    && 'wordpress_install' !== (string) ($settings['credential_class'] ?? '');
                if ($copied || $legacy_unbound) {
                    $settings = ConnectionSecurity::clear($settings);
                    $local_key = '';
                }
                if ('' !== $local_key) {
                    continue;
                }
                self::clear_operations_connection();
                $source_install_id = (string) ($source['install_id'] ?? '');
                $settings_install_id = (string) ($settings[InstallIdentity::FIELD] ?? '');
                $dedicated_install_id = (string) get_option(InstallIdentity::OPTION_KEY, '');
                if (
                    '' !== $source_install_id
                    && (
                        ('' !== $settings_install_id && hash_equals($source_install_id, $settings_install_id))
                        || ('' !== $dedicated_install_id && hash_equals($source_install_id, $dedicated_install_id))
                    )
                ) {
                    unset($settings[InstallIdentity::FIELD]);
                    delete_option(InstallIdentity::OPTION_KEY);
                }
                $settings['api_base_url'] = ConnectionSecurity::DEFAULT_API_BASE;
                $settings['organization_id'] = $source_org;
                $settings['organization_name'] = substr(sanitize_text_field((string) ($source['organization_name'] ?? '')), 0, 200);
                $settings['network_connection_required'] = true;
                $settings['network_parent_organization_id'] = $source_org;
                $settings['network_id'] = self::active_network_id();
                ConnectionSecurity::save_settings($settings, false);
                Capabilities::clear();
                InstallIdentity::ensure($settings);
                $prepared++;
            } finally {
                restore_current_blog();
            }
        }

        $next_offset = $offset + count($site_ids);
        if (count($site_ids) < self::ATTACH_BATCH_SIZE) {
            delete_site_option(self::ATTACH_CURSOR_OPTION);
        } else {
            update_site_option(self::ATTACH_CURSOR_OPTION, $next_offset);
            if (
                function_exists('wp_next_scheduled')
                && function_exists('wp_schedule_single_event')
                && ! wp_next_scheduled(self::ATTACH_CRON_HOOK)
            ) {
                wp_schedule_single_event(time() + 5, self::ATTACH_CRON_HOOK);
            }
        }
        return $prepared;
    }

    public function run_attach_batch(): void
    {
        $main_site_id = (int) get_main_site_id();
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- reads primary-site connection options for the resumable data-only attach worker; finally restores context.
        switch_to_blog($main_site_id);
        try {
            $source = $this->connection_for_current_site();
        } finally {
            restore_current_blog();
        }
        $this->attach_all_sites($source);
    }

    /** New sites get context only. They do not inherit secrets or grants. */
    public function prepare_new_site($new_site): void
    {
        if (class_exists(Config::class) && Config::is_managed()) {
            return;
        }
        if (! is_object($new_site) || empty($new_site->blog_id) || ! Capabilities::allows(Capabilities::MULTISITE)) {
            return;
        }
        $main_site_id = (int) get_main_site_id();
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- reads primary-site connection options only; finally restores context before preparing the new site's options.
        switch_to_blog($main_site_id);
        try {
            $source = $this->connection_for_current_site();
        } finally {
            restore_current_blog();
        }
        if ('' === (string) $source['api_key'] || '' === (string) $source['organization_id']) {
            return;
        }
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- initializes only the new site's connection and install-identity options; no theme rendering, and finally restores context.
        switch_to_blog((int) $new_site->blog_id);
        try {
            $settings = get_option(self::SETTINGS_KEY, []);
            $settings = is_array($settings) ? $settings : [];
            $settings = ConnectionSecurity::clear($settings);
            $settings['api_base_url'] = ConnectionSecurity::DEFAULT_API_BASE;
            $settings['organization_id'] = (string) $source['organization_id'];
            $settings['organization_name'] = (string) $source['organization_name'];
            $settings['network_connection_required'] = true;
            $settings['network_parent_organization_id'] = (string) $source['organization_id'];
            $settings['network_id'] = self::active_network_id();
            ConnectionSecurity::save_settings($settings, false);
            Capabilities::clear();
            InstallIdentity::ensure($settings);
            self::clear_operations_connection();
        } finally {
            restore_current_blog();
        }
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

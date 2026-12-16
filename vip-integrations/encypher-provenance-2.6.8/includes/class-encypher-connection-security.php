<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}
if (! class_exists(SigningQueue::class, false)) {
    require_once __DIR__ . '/class-encypher-signing-queue.php';
}
if (! class_exists(Config::class, false)) {
    require_once __DIR__ . '/class-encypher-config.php';
}

/**
 * Owns the atomic binding between an API endpoint and its bearer credential.
 *
 * Production credentials may be sent only to the canonical Encypher API.
 * A non-production origin requires the explicit wp-config development switch
 * and approval by a network administrator at the time the connection is saved.
 */
class ConnectionSecurity
{
    public const SETTINGS_KEY = 'encypher_provenance_settings';

    /**
     * Bearer material lives here, never in the autoloaded settings row.
     *
     * Readers still see `$settings['api_key']`: the value is folded back in
     * when the settings option is read and lifted out again when it is
     * written, so one storage change did not require touching every caller.
     *
     * A bind also stores here, in the same write that publishes the key, the
     * endpoint and security metadata the key was bound with (BINDING_KEY).
     * The settings row is written afterwards, by a separate statement, so
     * for a moment storage holds the new key beside the previous
     * connection's endpoint, class, host and expiry. A reader that combined
     * the two would judge the new key by the old binding, and an
     * administrator's request would then disconnect the key being
     * connected. So the record here is authoritative for its key until the
     * settings row names the same binding (BINDING_ID_FIELD); from then on
     * the settings row is, which keeps renewal and same-origin endpoint
     * edits working exactly as before.
     */
    public const CREDENTIALS_OPTION = 'encypher_provenance_credentials';

    /**
     * The settings fields that hold bearer material. Public so a writer that
     * bypasses the settings filters can refuse to put one in the row.
     *
     * @var list<string>
     */
    public const CREDENTIAL_FIELDS = ['api_key'];

    /** Where the credential row keeps the metadata its key was bound with. */
    private const BINDING_KEY = 'binding';

    /**
     * Settings field naming the bind the row's metadata belongs to. A random
     * handle, not derived from the key, so the autoloaded row learns nothing
     * about the credential.
     */
    private const BINDING_ID_FIELD = 'credential_binding';

    /**
     * The settings fields a bind sets as one unit with the key. A reader
     * never sees the key with any of these taken from another binding.
     *
     * @var list<string>
     */
    private const BINDING_FIELDS = [
        'api_base_url',
        'credential_origin',
        'credential_development_origin',
        'credential_class',
        'credential_host',
        'credential_expires_at',
    ];

    /**
     * Settings fields a bind removes. A settings row older than the stored
     * binding still carries them, and they describe the connection the bind
     * replaced.
     *
     * @var list<string>
     */
    private const BINDING_CLEARS = ['network_connection_required', 'network_parent_organization_id', self::EXPIRED_MARKER];

    /**
     * Names the credential a settings write is disconnecting.
     *
     * An empty `api_key` is ambiguous: it is what a security clear produces
     * and also what a settings row that simply does not carry the credential
     * looks like, which is every partial save and every upgrade migration.
     * Guessing from the empty string gets one of the two wrong, and both
     * mistakes are serious: forgetting a working credential disconnects a
     * live site, and keeping one through a clear leaves a copied or
     * host-mismatched site signing with a credential that was revoked.
     *
     * So a disconnect says so, and says which credential it means: the value
     * is a fingerprint of the key clear() actually saw. extract_credentials()
     * forgets the stored credential only when it is still that one. A clear
     * that saw no credential sets nothing, so an unconnected site asks for no
     * deletion, and a key stored between a caller's read and its write is not
     * destroyed by a disconnect that never knew about it.
     *
     * Both markers are stripped on read and on write, so neither is ever
     * observable and neither persists.
     */
    public const REVOKED_FLAG = 'credential_revoked';

    /**
     * Names the binding a disconnect saw, beside REVOKED_FLAG. Stripped on
     * read and on write like it.
     */
    private const REVOKED_BINDING_FLAG = 'credential_revoked_binding';

    /**
     * Marks the one kind of write that may introduce a credential.
     *
     * bind() sets it. Everything else that writes the settings option is a
     * read-modify-write: it read the option with the credential folded in,
     * changed something unrelated, and wrote the whole array back, possibly
     * seconds later. Treating the credential it echoes as current would
     * re-store a key that was disconnected while the caller was working.
     */
    public const BOUND_FLAG = 'credential_bound';

    public const DEFAULT_API_BASE = 'https://api.encypher.com/api/v1';
    public const PRODUCTION_API_HOSTS = ['api.encypher.com'];

    /**
     * When a forgotten site credential ran out, as the ISO date it carried.
     *
     * Set only by the expiry branch of secure_settings(), so its presence
     * means one thing: this site had a credential and it expired. Every
     * other clear leaves it absent, and a bind removes it.
     */
    public const EXPIRED_MARKER = 'credential_expired_at';

    /**
     * What the last credential renewal attempt did. Not autoloaded: it is
     * read by the hourly sync and by the Status screen, never on a page view.
     */
    public const RENEWAL_STATE_OPTION = 'encypher_credential_renewal_state';

    /**
     * How long before expiry this site starts renewing its credential, and
     * the Status screen starts naming the date. Two weeks of hourly attempts
     * is enough to ride out a long outage at either end.
     */
    public const RENEWAL_WINDOW_DAYS = 14;

    /**
     * Where the record that Encypher rejected the stored credential lives:
     * beside the credential, in the credential row, so it is written with
     * the same conditional update that guards the credential and read with
     * no extra query. `fingerprint` names the credential it describes and
     * `at` is when it was recorded (ISO 8601).
     */
    public const REJECTION_KEY = 'rejected';

    /**
     * Stable code for signing that waits because Encypher rejected the
     * stored credential. Held, never failed: reconnecting, or the next
     * authenticated success with the same credential, releases the work.
     */
    public const REJECTED_ERROR_CODE = 'encypher_credential_rejected';

    /**
     * Server state delivered to this connection by the status sync. It
     * describes the connection's organization, so it goes when the site
     * disconnects or moves to another organization.
     *
     * @var list<string>
     */
    public const CONNECTION_BOUND_OPTIONS = ['encypher_plugin_alerts', 'encypher_runtime_config'];

    /** The content credential: signing and reader checks. */
    public const SCOPE_CONTENT = 'content';

    /** The network site-operations credential: status sync, actions, account reads. */
    public const SCOPE_OPERATIONS = 'operations';

    /** Where Multisite stores the site-operations credential record. */
    private const OPERATIONS_OPTION = 'encypher_provenance_site_operations_connection';

    /**
     * Response-array key naming the credential scope a 401 rejected, set by
     * the transport that observed it. Readers of one response trust it over
     * the stored record, which a sibling or a later write may have changed.
     */
    public const REJECTED_SCOPE_KEY = 'encypher_rejected_scope';

    /**
     * The API routes whose success proves Encypher accepts the credential:
     * each refuses a request without it (status sync, install registration,
     * credential renewal, action pull and ack, account and quota reads).
     * Matched on the whole path, under the API base path, so a route that
     * answers anonymous callers, or one added later with optional
     * authentication, never clears a recorded rejection.
     */
    private const CREDENTIAL_PROVING_ROUTE = '#\A(?:/[^/]+)*/api/v1(?:'
        . '/integrations/wordpress/(?:status-sync|register-install|credential/renew'
        . '|[^/]+/actions/(?:pull|[^/]+/ack))'
        . '|/account(?:/quota)?'
        . ')\z#D';

    /** @var bool True while plugin code, rather than a settings screen, writes the option. */
    private static bool $internal_write = false;

    /** @var bool True while migrate_current_site() reads the credential it is checking. */
    private static bool $migrating = false;

    public static function register_hooks(): void
    {
        add_filter('option_' . self::SETTINGS_KEY, [self::class, 'inject_credentials']);
        add_filter('default_option_' . self::SETTINGS_KEY, [self::class, 'inject_credentials']);
        add_action('admin_notices', [Config::class, 'admin_notice']);
        // Last word before storage. The Settings API registers its own
        // sanitize callback on this filter later, at the default priority,
        // so at the default priority the lift-out would run first: the
        // settings handler would see no submitted credential, and whatever
        // it returned, including a disconnect, would be written unexamined.
        add_filter('sanitize_option_' . self::SETTINGS_KEY, [self::class, 'extract_credentials'], PHP_INT_MAX);
        add_action('update_option_' . self::SETTINGS_KEY, [self::class, 'forget_connection_bound_state'], 10, 2);
    }

    /**
     * Fold stored credentials back into a settings array on read.
     *
     * A reader's request never writes, so the migration that forgets an
     * expired or misbound credential (migrate_current_site()) waits for an
     * administrator's request, cron or WP-CLI. Until then such a request
     * reads the credential as absent: the same checks, applied in memory.
     *
     * @param mixed $settings
     * @return mixed
     */
    public static function inject_credentials($settings)
    {
        if (Config::is_managed()) {
            return Config::apply(is_array($settings) ? $settings : []);
        }
        if (! is_array($settings)) {
            return $settings;
        }
        // Write-time instructions, never state a reader sees.
        unset($settings[self::REVOKED_FLAG], $settings[self::REVOKED_BINDING_FLAG], $settings[self::BOUND_FLAG]);
        $stored = get_option(self::CREDENTIALS_OPTION, []);
        if (! is_array($stored)) {
            return $settings;
        }
        foreach (self::CREDENTIAL_FIELDS as $field) {
            if (array_key_exists($field, $stored)) {
                $settings[$field] = (string) $stored[$field];
            }
        }
        $settings = self::with_stored_binding($settings, $stored);
        if (
            '' !== trim((string) ($settings['api_key'] ?? ''))
            && ! self::$migrating
            && ! SigningQueue::background_context()
            && '' === trim((string) (self::secure_settings($settings)['api_key'] ?? ''))
        ) {
            // Only the key goes. The binding fields stay, so a request that
            // writes this array back cannot strip what guards the stored key.
            $settings['api_key'] = '';
        }

        return $settings;
    }

    /**
     * Lift credentials out of a settings array before it is persisted.
     *
     * Runs on both the add and update paths, so bearer material never reaches
     * the settings row whichever code wrote it.
     *
     * @param mixed $settings
     * @return mixed
     */
    public static function extract_credentials($settings)
    {
        if (Config::is_managed()) {
            return Config::without_connection(Config::apply(is_array($settings) ? $settings : []));
        }
        if (! is_array($settings)) {
            return $settings;
        }
        $revoked = isset($settings[self::REVOKED_FLAG]) ? (string) $settings[self::REVOKED_FLAG] : '';
        $revoked_binding = isset($settings[self::REVOKED_BINDING_FLAG]) ? (string) $settings[self::REVOKED_BINDING_FLAG] : '';
        $bound = ! empty($settings[self::BOUND_FLAG]);
        unset($settings[self::REVOKED_FLAG], $settings[self::REVOKED_BINDING_FLAG], $settings[self::BOUND_FLAG]);
        $incoming = [];
        foreach (self::CREDENTIAL_FIELDS as $field) {
            if (array_key_exists($field, $settings)) {
                $incoming[$field] = (string) $settings[$field];
            }
            unset($settings[$field]);
        }

        $credentials = get_option(self::CREDENTIALS_OPTION, []);
        $credentials = is_array($credentials) ? $credentials : [];

        if ('' !== $revoked) {
            // A deliberate disconnect: a copied subsite, a credential bound
            // to another host, an expired one, an operator pressing
            // Disconnect. Forget it for real, because the whole point of
            // those checks is that this site must stop using it. Only the
            // credential the clear actually saw is forgotten: a key stored
            // since then belongs to a connection this write knows nothing
            // about, and destroying it would disconnect a site that the
            // administrator just connected. The row read here can be
            // replaced before the deletion reaches storage, so the condition
            // travels with the statement rather than being decided here.
            $forgotten = self::forget_revoked_credential($revoked, $revoked_binding, $credentials);
            if (! $forgotten) {
                // The credential outlived the disconnect, either because a
                // newer one replaced it or because the conditional delete
                // could not run. Recording the disconnect anyway would strip
                // the origin, host and expiry that guard the surviving key,
                // and the next read would fold that key back in and rebind
                // it to wherever this site now runs, which is the fail-open
                // this whole mechanism exists to prevent. So the write is
                // dropped and the stored row stands. The next request puts
                // the same checks to whatever is actually there.
                return self::stored_row();
            }

            return $settings;
        }

        if (! $bound) {
            // A read-modify-write. Whatever credential it carries is an echo
            // of what the fold-in handed it, possibly long enough ago that
            // the site has since been disconnected or reconnected. Storage
            // is left exactly as it is.
            return $settings;
        }

        $changed = false;
        foreach (self::CREDENTIAL_FIELDS as $field) {
            if (! array_key_exists($field, $incoming)) {
                continue;
            }
            $value = (string) $incoming[$field];
            if ('' === trim($value) && '' !== trim((string) ($credentials[$field] ?? ''))) {
                // Nothing to bind. An empty field is a settings row that does
                // not carry the credential, never an instruction to forget
                // one; a write that means forget it says so above.
                continue;
            }
            if (($credentials[$field] ?? null) !== $value) {
                $credentials[$field] = $value;
                $changed = true;
            }
        }
        if ('' !== trim((string) ($incoming['api_key'] ?? ''))) {
            // The metadata travels in the same write as the key, so the
            // moment the key is visible its endpoint, class, host and expiry
            // are too, whatever the settings row says until it is written.
            if ('' === (string) ($settings[self::BINDING_ID_FIELD] ?? '')) {
                $settings[self::BINDING_ID_FIELD] = self::new_binding_id();
            }
            $binding = self::binding_record($settings);
            if (($credentials[self::BINDING_KEY] ?? null) !== $binding) {
                $credentials[self::BINDING_KEY] = $binding;
                $changed = true;
            }
        }
        if (isset($credentials[self::REJECTION_KEY])) {
            // A bind is a reconnect. Whatever Encypher refused before, the
            // administrator has just given this site a credential again.
            unset($credentials[self::REJECTION_KEY]);
            $changed = true;
        }
        if ($changed) {
            update_option(self::CREDENTIALS_OPTION, $credentials, false);
        }

        return $settings;
    }

    /**
     * A settings array with the stored binding applied when the row does not
     * yet, or no longer, describe the stored key.
     *
     * The row names the bind it belongs to. When that is the stored binding,
     * the row is current and authoritative: a renewal or a same-origin
     * endpoint edit written there since the bind stands. Anything else is a
     * row older than the key beside it: the bind that published the key has
     * not written its settings yet, or a read-modify-write that began before
     * the bind wrote back what it read. The key is then shown only with the
     * metadata it was bound with. A credential row without a binding was
     * written by an earlier version, and its key keeps the row's metadata,
     * as it always did.
     *
     * @param array<string,mixed> $settings
     * @param mixed               $credentials The credential row as stored.
     * @return array<string,mixed>
     */
    private static function with_stored_binding(array $settings, $credentials): array
    {
        if (! is_array($credentials) || '' === trim((string) ($credentials['api_key'] ?? ''))) {
            return $settings;
        }
        $binding = $credentials[self::BINDING_KEY] ?? null;
        $id = is_array($binding) ? (string) ($binding['id'] ?? '') : '';
        if ('' === $id || hash_equals($id, (string) ($settings[self::BINDING_ID_FIELD] ?? ''))) {
            return $settings;
        }
        foreach (self::BINDING_FIELDS as $field) {
            unset($settings[$field]);
            if (array_key_exists($field, $binding)) {
                $settings[$field] = $binding[$field];
            }
        }
        foreach (self::BINDING_CLEARS as $field) {
            unset($settings[$field]);
        }
        $settings[self::BINDING_ID_FIELD] = $id;

        return $settings;
    }

    /**
     * The binding a settings array describes, as the credential row keeps it.
     *
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    private static function binding_record(array $settings): array
    {
        $binding = ['id' => (string) ($settings[self::BINDING_ID_FIELD] ?? '')];
        foreach (self::BINDING_FIELDS as $field) {
            if (array_key_exists($field, $settings)) {
                $binding[$field] = $settings[$field];
            }
        }

        return $binding;
    }

    private static function new_binding_id(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Remove legacy stored connection material; keep only rejection identity. */
    private static function migrate_managed_settings(): void
    {
        $raw = self::stored_row();
        $preferences = Config::without_connection(Config::apply($raw));
        if (($raw['managed_account_scope'] ?? '') !== ($preferences['managed_account_scope'] ?? '')) {
            self::forget_connection_state_from_server();
        }
        if ($preferences !== $raw) {
            self::save_settings($preferences, false);
        }
        $connection = Config::connection();
        $identity = [
            'managed_fingerprint' => self::credential_fingerprint((string) $connection['api_key']),
            'managed_origin' => (string) ($connection['credential_origin'] ?? ''),
            'managed_organization_hash' => hash('sha256', (string) $connection['organization_id']),
        ];
        $stored = get_option(self::CREDENTIALS_OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        $current = array_intersect_key($stored, $identity);
        if ($current === $identity && isset($stored[self::REJECTION_KEY])) {
            $identity[self::REJECTION_KEY] = $stored[self::REJECTION_KEY];
        }
        if ($stored !== $identity) {
            update_option(self::CREDENTIALS_OPTION, $identity, false);
        }
    }

    /**
     * Move any credential still stored in the settings row into its own
     * non-autoloaded option, and give a credential an earlier version stored
     * without its binding the one its settings row describes. Idempotent.
     *
     * A key already in the credential row wins over one in the settings row:
     * the settings copy is an echo at best, and at worst older than a bind
     * that has since replaced it. It is dropped, never promoted.
     *
     * The binding is copied as it stands, valid or not: the same checks then
     * reach the same verdict, so an expired, copied or misbound credential
     * stays refused, and a working one keeps working.
     *
     * The credential row is written only while it still holds what was read
     * (an exact-value swap, or an insert when there was none), so a bind or
     * disconnect that commits meanwhile wins. When that write loses, the
     * settings row is left exactly as it was, and the next pass tries again.
     */
    public static function migrate_credentials(): void
    {
        if (Config::is_managed()) {
            self::migrate_managed_settings();
            return;
        }
        $settings = get_option(self::SETTINGS_KEY, []);
        if (! is_array($settings)) {
            return;
        }
        $raw = self::stored_row();
        $moved = false;
        $observed = self::credentials_snapshot();
        $credentials = $observed ?? [];
        foreach (self::CREDENTIAL_FIELDS as $field) {
            if (! array_key_exists($field, $raw)) {
                continue;
            }
            $value = trim((string) $raw[$field]);
            unset($raw[$field]);
            $moved = true;
            if ('' === $value || '' !== trim((string) ($credentials[$field] ?? ''))) {
                // An empty placeholder never displaces a stored credential,
                // and neither does a stale copy of one: getting this wrong
                // disconnects working sites at update time.
                continue;
            }
            $credentials[$field] = $value;
        }
        $adopt = '' !== trim((string) ($credentials['api_key'] ?? ''))
            && ! is_array($credentials[self::BINDING_KEY] ?? null);
        if (! $moved && ! $adopt) {
            return;
        }
        if ($adopt) {
            $raw[self::BINDING_ID_FIELD] = self::new_binding_id();
            $credentials[self::BINDING_KEY] = self::binding_record($raw);
        }
        if ($credentials !== ($observed ?? [])) {
            $admitted = null === $observed
                ? add_option(self::CREDENTIALS_OPTION, $credentials, '', false)
                : self::swap_scope_row(self::SCOPE_CONTENT, $observed, $credentials);
            if (! $admitted) {
                // A bind or a disconnect replaced the row since it was read.
                return;
            }
        }
        self::save_settings($raw, false);
    }

    /**
     * The rows a credential renewal writes: the same key, a later expiry,
     * and a new binding naming both.
     *
     * Pure: it persists nothing and leaves a rejection record as it is. The
     * caller holds the persistence contract. It replaces the credential row
     * first, by exact-value swap against the `$credentials` it passed here,
     * then the settings row, by a swap fenced on the new credential row.
     * Once the first swap lands, every reader sees the renewed expiry from
     * the credential row whatever the settings row says, so a settings write
     * that fails, or a read-modify-write from before the renewal, cannot
     * bring back the earlier expiry; the next renewal pass projects the
     * settings again.
     *
     * @param array<string,mixed> $settings    The settings row as stored (stored_row()).
     * @param array<string,mixed> $credentials The credential row as stored (credentials_snapshot()).
     * @return array{settings:array<string,mixed>,credentials:array<string,mixed>}
     */
    public static function renewed_binding(array $settings, array $credentials, string $expires_at): array
    {
        // A settings row older than the stored binding renews that binding,
        // not the one it remembers.
        $settings = self::with_stored_binding($settings, $credentials);
        foreach (self::CREDENTIAL_FIELDS as $field) {
            unset($settings[$field]);
        }
        unset($settings[self::REVOKED_FLAG], $settings[self::REVOKED_BINDING_FLAG], $settings[self::BOUND_FLAG]);
        $settings['credential_expires_at'] = $expires_at;
        $settings[self::BINDING_ID_FIELD] = self::new_binding_id();
        $credentials[self::BINDING_KEY] = self::binding_record($settings);

        return ['settings' => $settings, 'credentials' => $credentials];
    }

    /**
     * Forget every stored credential and the connection state that depends on
     * it. Used by the Disconnect control and by uninstall.
     */
    public static function clear_credentials(): void
    {
        delete_option(self::CREDENTIALS_OPTION);
        // The renewal history described the connection that just ended.
        delete_option(self::RENEWAL_STATE_OPTION);
        $settings = get_option(self::SETTINGS_KEY, []);
        if (is_array($settings)) {
            self::save_settings(self::clear($settings));
        }
        if (class_exists(Capabilities::class)) {
            Capabilities::clear();
        }
        self::forget_connection_state_from_server();
    }

    /**
     * Forget the alerts and runtime configuration the status sync delivered
     * once a settings write moves the site to another organization or
     * disconnects it. A write that keeps the connection keeps them.
     *
     * @param mixed $old_value
     * @param mixed $new_value
     */
    public static function forget_connection_bound_state($old_value, $new_value): void
    {
        $old = is_array($old_value) ? $old_value : [];
        $new = is_array($new_value) ? $new_value : [];
        if (Config::is_managed()) {
            if (($old['managed_account_scope'] ?? '') !== ($new['managed_account_scope'] ?? '')) {
                self::forget_connection_state_from_server();
            }
            return;
        }
        $organization_changed = trim((string) ($old['organization_id'] ?? '')) !== trim((string) ($new['organization_id'] ?? ''));
        // A row written back by a request that read it before the current
        // bind still describes the connection that bind replaced. The stored
        // key keeps its binding, so that is not a disconnect.
        $new = self::with_stored_binding($new, self::credentials_snapshot());
        $disconnected = '' !== trim((string) ($old['credential_origin'] ?? ''))
            && '' === trim((string) ($new['credential_origin'] ?? ''));
        if ($organization_changed || $disconnected) {
            self::forget_connection_state_from_server();
        }
    }

    private static function forget_connection_state_from_server(): void
    {
        if (! function_exists('delete_option')) {
            return;
        }
        foreach (self::CONNECTION_BOUND_OPTIONS as $option) {
            delete_option($option);
        }
    }

    /**
     * When Encypher rejected a credential this site depends on, as ISO 8601,
     * or '' when it has not: the content credential, or on a network the
     * site-operations credential the status sync and action pull use.
     */
    public static function credential_rejected_at(): string
    {
        $content = self::credential_rejected_at_for(self::SCOPE_CONTENT);

        return '' !== $content ? $content : self::credential_rejected_at_for(self::SCOPE_OPERATIONS);
    }

    /**
     * When Encypher rejected the credential this site holds now for one
     * scope, or ''. A record describes nothing current unless it names this
     * credential, and, when it carries them, this origin and organization.
     * Signing and reader checks use the content credential, so they ask
     * about SCOPE_CONTENT only.
     */
    public static function credential_rejected_at_for(string $scope): string
    {
        if (! function_exists('get_option')) {
            return '';
        }
        $row = self::scope_row($scope);
        $marker = null !== $row && is_array($row[self::REJECTION_KEY] ?? null) ? $row[self::REJECTION_KEY] : null;
        if (null === $marker) {
            return '';
        }
        $settings = get_option(self::SETTINGS_KEY, []);
        $settings = is_array($settings) ? $settings : [];
        if (self::SCOPE_CONTENT === $scope) {
            $identity = [
                'fingerprint' => self::credential_fingerprint((string) ($settings['api_key'] ?? '')),
                'origin' => '' !== (string) ($settings['credential_origin'] ?? '')
                    ? (string) $settings['credential_origin']
                    : self::origin(self::normalize_api_base_url((string) ($settings['api_base_url'] ?? ''))),
                'organization' => trim((string) ($settings['organization_id'] ?? '')),
            ];
        } else {
            $identity = self::scope_identity($scope, $row);
            if (! hash_equals(trim((string) ($settings['organization_id'] ?? '')), $identity['organization'])) {
                return '';
            }
        }
        foreach (['origin', 'organization'] as $field) {
            if (isset($marker[$field]) && ! hash_equals($identity[$field], (string) $marker[$field])) {
                return '';
            }
        }
        if (isset($marker['organization_hash'])
            && ! hash_equals(hash('sha256', $identity['organization']), (string) $marker['organization_hash'])) {
            return '';
        }

        return '' !== $identity['fingerprint'] && hash_equals($identity['fingerprint'], (string) ($marker['fingerprint'] ?? ''))
            ? (string) ($marker['at'] ?? '')
            : '';
    }

    /**
     * The bearer an outbound request carries, or '' when it carries none.
     *
     * @param array<string,mixed> $args wp_remote_* arguments.
     */
    public static function request_bearer(array $args): string
    {
        if (! isset($args['headers'])) {
            return '';
        }
        if (is_array($args['headers'])) {
            foreach ($args['headers'] as $key => $value) {
                if (is_string($key) && 'authorization' === strtolower($key)) {
                    $value = is_array($value) ? reset($value) : $value;
                    return is_string($value) && 0 === stripos($value, 'Bearer ')
                        ? trim(substr($value, 7))
                        : '';
                }
            }
            return '';
        }
        if (is_string($args['headers']) && preg_match('/(?:^|\r?\n)Authorization:\s*Bearer\s+([^\r\n]+)/i', $args['headers'], $matches)) {
            return trim((string) $matches[1]);
        }

        return '';
    }

    /**
     * What a request is bound to when it carries a stored credential of the
     * current connection: which credential (content, or on a network the
     * site-operations credential), its fingerprint, the API origin and the
     * organization it is bound to, and the blog. Null for anything else: no
     * credential, a candidate key, or a key this site does not store.
     *
     * Captured at dispatch, so the answer can be checked against the same
     * facts when the response arrives.
     *
     * @param array<string,mixed> $args
     * @return array{scope:string,fingerprint:string,origin:string,organization:string,blog_id:int}|null
     */
    public static function stored_credential_binding(string $url, array $args): ?array
    {
        $bearer = self::request_bearer($args);
        $origin = self::origin($url);
        if ('' === $bearer || '' === $origin || ! function_exists('get_option')) {
            return null;
        }
        foreach ([self::SCOPE_CONTENT, self::SCOPE_OPERATIONS] as $scope) {
            $row = self::scope_row($scope);
            $stored = null !== $row ? trim((string) ($row['api_key'] ?? '')) : '';
            if ('' === $stored || ! hash_equals($stored, $bearer)) {
                continue;
            }
            $identity = self::scope_identity($scope, $row);
            if ('' === $identity['origin'] || ! hash_equals($identity['origin'], $origin)) {
                return null;
            }

            return ['scope' => $scope] + $identity + ['blog_id' => self::blog_id()];
        }

        return null;
    }

    /**
     * Record or clear the rejection from one remote answer.
     *
     * Only an HTTP response counts: an error this site minted, whatever
     * status it names, is not Encypher's answer. A reader's request never
     * writes, and never decides. A 401 is recorded only for a background,
     * cron or administrator request. A 2xx clears the record only for a
     * route that requires the credential: a public verify succeeds with a
     * rejected credential or none at all, so it proves nothing. Both act on
     * the scope of the credential the request carried, never the other one.
     *
     * The answer is also classified on its own: a 401 to a request that
     * carried a stored credential, in a context that may record it, is that
     * credential's rejection whatever another response or a later write does
     * to the stored record. The caller keeps the classification with the
     * response (REJECTED_SCOPE_KEY).
     *
     * @param array{scope:string,fingerprint:string,origin:string,organization:string,blog_id:int}|null $binding From stored_credential_binding() at dispatch.
     * @param mixed $response A wp_remote_* response or WP_Error.
     * @return string|null The scope this answer rejected, or null when it rejected none.
     */
    public static function observe_credentialed_response(?array $binding, string $url, $response, bool $reader_request): ?string
    {
        if (null === $binding || $reader_request || ! is_array($response)) {
            return null;
        }
        $status = (int) ($response['response']['code'] ?? 0);
        if (401 === $status) {
            if (! self::rejection_context()) {
                return null;
            }
            self::record_credential_rejection($binding);
            return $binding['scope'];
        }
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if ($status >= 200 && $status < 300 && 1 === preg_match(self::CREDENTIAL_PROVING_ROUTE, $path)) {
            self::clear_credential_rejection($binding);
        }

        return null;
    }

    /**
     * Whether this request may record a rejection: a cron run, an admin
     * screen, WP-CLI, or a signed-in editor's own request (REST requests
     * are never is_admin()). A reader's page view never writes.
     */
    private static function rejection_context(): bool
    {
        if (SigningQueue::background_context()) {
            return true;
        }

        return function_exists('is_user_logged_in')
            && is_user_logged_in()
            && function_exists('current_user_can')
            && current_user_can('edit_posts');
    }

    /**
     * Write the record beside the credential, but only while storage still
     * holds the credential, origin, organization and blog the request was
     * made with. A reconnect that landed while the call was in flight wins:
     * the update is conditional on the row as read, so it matches no row.
     *
     * @param array{scope:string,fingerprint:string,origin:string,organization:string,blog_id:int} $binding
     */
    private static function record_credential_rejection(array $binding): bool
    {
        $observed = self::current_row_for($binding);
        if (null === $observed) {
            return false;
        }
        $existing = is_array($observed[self::REJECTION_KEY] ?? null) ? $observed[self::REJECTION_KEY] : [];
        if (hash_equals($binding['fingerprint'], (string) ($existing['fingerprint'] ?? ''))) {
            return true;
        }
        $replacement = $observed;
        $replacement[self::REJECTION_KEY] = [
            'fingerprint' => $binding['fingerprint'],
            'at' => gmdate('c'),
            'origin' => $binding['origin'],
            'organization' => $binding['organization'],
        ];
        if (Config::is_managed()) {
            unset($replacement[self::REJECTION_KEY]['organization']);
            $replacement[self::REJECTION_KEY]['organization_hash'] = hash('sha256', $binding['organization']);
        }

        return self::swap_scope_row($binding['scope'], $observed, $replacement);
    }

    /**
     * Remove the record after an authenticated success with the same
     * credential, and, for the content credential, release the signing work
     * parked behind it.
     *
     * @param array{scope:string,fingerprint:string,origin:string,organization:string,blog_id:int} $binding
     */
    private static function clear_credential_rejection(array $binding): bool
    {
        // The common case reads the row every request already has cached
        // and finds nothing to clear.
        $cached = self::scope_row($binding['scope']);
        if (null === $cached || ! isset($cached[self::REJECTION_KEY])) {
            return false;
        }
        $observed = self::current_row_for($binding);
        if (null === $observed || ! isset($observed[self::REJECTION_KEY])) {
            return false;
        }
        $replacement = $observed;
        unset($replacement[self::REJECTION_KEY]);
        if (! self::swap_scope_row($binding['scope'], $observed, $replacement)) {
            return false;
        }
        if (self::SCOPE_CONTENT === $binding['scope']) {
            self::resume_rejected_signing();
        }

        return true;
    }

    /**
     * One scope's credential row as read: the credential row for content, the
     * site-operations record on a network. Null when there is none.
     *
     * @return array<string,mixed>|null
     */
    private static function scope_row(string $scope): ?array
    {
        if (self::SCOPE_CONTENT === $scope) {
            if (Config::is_managed()) {
                $connection = Config::connection();
                $stored = self::credentials_snapshot() ?? [];
                if (isset($stored['managed_fingerprint'])
                    && ! hash_equals((string) $stored['managed_fingerprint'], self::credential_fingerprint((string) $connection['api_key']))) {
                    return null;
                }
                return array_merge(Config::without_connection($stored), $connection);
            }
            return self::credentials_snapshot();
        }
        if (self::SCOPE_OPERATIONS !== $scope || ! function_exists('is_multisite') || ! is_multisite()) {
            return null;
        }
        $record = get_option(self::OPERATIONS_OPTION, null);

        return is_array($record) && [] !== $record ? $record : null;
    }

    /**
     * The facts that identify one scope's stored credential.
     *
     * @param array<string,mixed> $row
     * @return array{fingerprint:string,origin:string,organization:string}
     */
    private static function scope_identity(string $scope, array $row): array
    {
        $bound = self::SCOPE_CONTENT === $scope
            ? (Config::is_managed() ? Config::connection() : self::with_stored_binding(self::stored_row(), $row))
            : $row;

        return [
            'fingerprint' => self::credential_fingerprint((string) ($row['api_key'] ?? '')),
            'origin' => (string) ($bound['credential_origin'] ?? ''),
            'organization' => trim((string) ($bound['organization_id'] ?? '')),
        ];
    }

    /**
     * The binding's row as stored now, read past any cached copy, when it
     * still holds the binding's credential for the same origin, organization
     * and blog; null otherwise.
     *
     * @param array{scope:string,fingerprint:string,origin:string,organization:string,blog_id:int} $binding
     * @return array<string,mixed>|null
     */
    private static function current_row_for(array $binding): ?array
    {
        if ($binding['blog_id'] !== self::blog_id()) {
            return null;
        }
        self::forget_cached_connection();
        $row = self::scope_row($binding['scope']);
        if (null === $row) {
            return null;
        }
        $identity = self::scope_identity($binding['scope'], $row);
        if (
            '' === $identity['fingerprint']
            || ! hash_equals($binding['fingerprint'], $identity['fingerprint'])
            || ! hash_equals($binding['origin'], $identity['origin'])
            || ! hash_equals($binding['organization'], $identity['organization'])
        ) {
            return null;
        }

        return $row;
    }

    /**
     * Replace one scope's row, only while it still holds what was read: the
     * condition travels with the statement, as in every other fenced
     * credential write, and zero affected rows means a newer write won.
     *
     * @param array<string,mixed> $observed
     * @param array<string,mixed> $replacement
     */
    private static function swap_scope_row(string $scope, array $observed, array $replacement): bool
    {
        if (Config::is_managed() && self::SCOPE_CONTENT === $scope) {
            $observed = Config::without_connection($observed);
            $replacement = Config::without_connection($replacement);
        }
        global $wpdb;
        if (
            ! isset($wpdb->options)
            || ! is_string($wpdb->options)
            || 1 !== preg_match('/\A[A-Za-z0-9_]+\z/D', $wpdb->options)
            || ! is_callable([$wpdb, 'prepare'])
            || ! is_callable([$wpdb, 'query'])
            || ! function_exists('maybe_serialize')
        ) {
            return false;
        }
        $statement = $wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s",
            maybe_serialize($replacement),
            self::SCOPE_CONTENT === $scope ? self::CREDENTIALS_OPTION : self::OPERATIONS_OPTION,
            maybe_serialize($observed)
        );
        $swapped = $wpdb->query($statement); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- exact-value CAS so a rejection record never lands on a credential stored since the call was made; prepared immediately above, the options table name passes the strict identifier allowlist, and the caches this bypasses are cleared below.
        self::flush_option_caches();
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete(self::OPERATIONS_OPTION, 'options');
        }

        return is_numeric($swapped) && (int) $swapped > 0;
    }

    /**
     * Release the signing jobs parked because the credential was rejected.
     * Jobs held for another reason (no account link, no connection) stay
     * held; their own events release them.
     */
    private static function resume_rejected_signing(): void
    {
        if (! class_exists(SigningStatus::class) || ! SigningQueue::available()) {
            return;
        }
        foreach (SigningQueue::post_ids_in_state('account_required') as $post_id) {
            $job = SigningStatus::job($post_id);
            if (self::REJECTED_ERROR_CODE === (string) ($job['error']['code'] ?? '')) {
                SigningStatus::resume_paused_job($post_id);
            }
        }
    }

    /**
     * Drop every cached reading of the settings and credential rows, so the
     * next read sees what another request committed since this one began.
     */
    public static function forget_cached_connection(): void
    {
        if (! function_exists('wp_cache_delete')) {
            return;
        }
        wp_cache_delete(self::SETTINGS_KEY, 'options');
        wp_cache_delete(self::CREDENTIALS_OPTION, 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }

    private static function blog_id(): int
    {
        return function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 0;
    }

    /**
     * Whether the settings option is being written by plugin code.
     *
     * The settings screen sanitizer is registered on the same write filter as
     * the credential lift-out, and it rebuilds its result from the stored row
     * because a screen submission may carry only the fields that screen owns.
     * That is right for a form and wrong for an array the plugin assembled:
     * it would discard the caller's fields and restore the ones the caller
     * deliberately removed, including a disconnect.
     */
    public static function is_internal_write(): bool
    {
        return self::$internal_write;
    }

    /**
     * Whether this site holds a content-signing credential: the one test of
     * "connected" the admin screens, the editors, the signing worker and
     * protected publishing all use. Without one nothing can be signed, so an
     * article publishes unsigned and a signing attempt is an expected skip,
     * not a failure a Retry could fix.
     *
     * This tests only that a key is stored. Multisite::content_connection()
     * answers a stricter question: whether a request from this blog can use
     * the key now, because credential_for_request() binds it to the endpoint
     * the request would go to and a pending network reconnect sets it aside.
     * It stays separate because a stored key that fails that binding is
     * still a connected site whose configuration needs attention, not a
     * site that should publish as if it had never connected.
     */
    public static function site_connected(): bool
    {
        $settings = get_option(self::SETTINGS_KEY, []);
        return is_array($settings) && '' !== trim((string) ($settings['api_key'] ?? ''));
    }

    /**
     * Persist a settings array the plugin built itself, as built.
     *
     * Credential lift-out still applies: this says the array is not a form
     * submission, not that it may carry bearer material into the row.
     *
     * @param array<string,mixed> $settings
     */
    public static function save_settings(array $settings, ?bool $autoload = null): bool
    {
        self::$internal_write = true;
        try {
            return false !== update_option(self::SETTINGS_KEY, $settings, $autoload);
        } finally {
            self::$internal_write = false;
        }
    }

    /**
     * The settings row exactly as stored, without the read-time fold-in.
     *
     * Public because a conditional write has to compare against the bytes
     * the database holds, not against the array a reader was handed.
     *
     * @return array<string,mixed>
     */
    public static function stored_row(): array
    {
        remove_filter('option_' . self::SETTINGS_KEY, [self::class, 'inject_credentials']);
        remove_filter('default_option_' . self::SETTINGS_KEY, [self::class, 'inject_credentials']);
        $raw = get_option(self::SETTINGS_KEY, []);
        add_filter('option_' . self::SETTINGS_KEY, [self::class, 'inject_credentials']);
        add_filter('default_option_' . self::SETTINGS_KEY, [self::class, 'inject_credentials']);

        return is_array($raw) ? $raw : [];
    }

    /**
     * A comparison handle for one credential value.
     *
     * Write-local handles are stripped before storage. Managed identity and
     * rejection rows retain only an installation-keyed handle, never the key.
     * An empty credential has no fingerprint.
     */
    private static function credential_fingerprint(string $credential): string
    {
        $credential = trim($credential);

        if ('' === $credential) {
            return '';
        }
        if (Config::is_managed()) {
            return function_exists('wp_salt') ? hash_hmac('sha256', $credential, wp_salt('auth')) : '';
        }
        return hash('sha256', $credential);
    }

    /**
     * Forget the credential a disconnect named, while it is still stored.
     *
     * The conditional delete loses to any write that changed the row since
     * it was read. A reconnect stores another credential, and must win. A
     * rejection record rewrites the row around the same credential, and must
     * not: the disconnect still applies to that credential. So a lost delete
     * reads the row again and tries again while the row still holds the
     * credential the disconnect named, a bounded number of times.
     *
     * A disconnect that named a binding forgets the credential only while
     * that binding is still the stored one.
     *
     * @param array<string,mixed> $credentials The credential row as first read.
     */
    private static function forget_revoked_credential(string $revoked, string $revoked_binding, array $credentials): bool
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $stored_key = trim((string) ($credentials['api_key'] ?? ''));
            if ('' === $stored_key) {
                return true;
            }
            if (! hash_equals($revoked, self::credential_fingerprint($stored_key))) {
                return false;
            }
            $stored_binding = is_array($credentials[self::BINDING_KEY] ?? null)
                ? (string) ($credentials[self::BINDING_KEY]['id'] ?? '')
                : '';
            if ('' !== $stored_binding && ! hash_equals($stored_binding, $revoked_binding)) {
                // The same key, bound again since the disconnect read it.
                // The disconnect judged metadata that no longer describes it.
                return false;
            }
            if (self::forget_credentials_if_unchanged($credentials)) {
                return true;
            }
            $reread = self::credentials_snapshot();
            if (null === $reread) {
                return true;
            }
            $credentials = $reread;
        }

        return false;
    }

    /**
     * Delete credential storage, but only while it still holds exactly the
     * row this request read.
     *
     * Reading the credential, deciding it should go, and then deleting it
     * are three steps, and a reconnect can commit between the second and the
     * third. Deleting unconditionally at that point destroys a credential
     * the administrator has just stored: the account reads as connected and
     * the next request finds nothing. So the comparison travels with the
     * statement. The database applies both at once, and zero affected rows
     * means the row was superseded by a newer credential, which this
     * disconnect never saw and must leave alone.
     *
     * The comparison is made on bytes. `option_value` carries the table's
     * collation, which on a stock WordPress install is case and accent
     * insensitive, so a plain `=` would treat two different credentials as
     * the same row whenever they differ only in case. Casting both sides to
     * binary makes the condition mean what it says.
     *
     * With no usable database handle there is no way to delete conditionally,
     * so nothing is deleted. That keeps a credential this site may no longer
     * use, which the server can still revoke, in preference to destroying one
     * it may depend on.
     *
     * @param array<string,mixed> $observed The credential row as read.
     */
    private static function forget_credentials_if_unchanged(array $observed): bool
    {
        global $wpdb;
        if (
            ! isset($wpdb->options)
            || ! is_string($wpdb->options)
            || 1 !== preg_match('/\A[A-Za-z0-9_]+\z/D', $wpdb->options)
            || ! is_callable([$wpdb, 'prepare'])
            || ! is_callable([$wpdb, 'query'])
            || ! function_exists('maybe_serialize')
        ) {
            return false;
        }

        $statement = $wpdb->prepare(
            "DELETE FROM {$wpdb->options}"
            . ' WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)',
            self::CREDENTIALS_OPTION,
            maybe_serialize($observed)
        );
        $deleted = $wpdb->query($statement); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- the conditional delete is prepared immediately above and the dynamic options table has passed the strict identifier allowlist; delete_option() cannot carry the condition, and the caches it would have cleared are cleared below.
        self::flush_option_caches();

        return is_numeric($deleted) && (int) $deleted > 0;
    }

    /**
     * Drop the cached copies of an option the plugin deleted behind
     * delete_option's back.
     */
    private static function flush_option_caches(): void
    {
        if (! function_exists('wp_cache_delete')) {
            return;
        }
        wp_cache_delete(self::CREDENTIALS_OPTION, 'options');
        // The credential option is written with autoload off, so it is not
        // normally in the bulk cache. Clearing it costs one miss and covers a
        // row some older version wrote with autoload on.
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }

    /**
     * A settings array in the shape a comparison can trust.
     *
     * Two things make a naive comparison with the stored option wrong. The
     * write markers are instructions that never survive the write, so a
     * candidate always differs from what came back. And the credential is
     * lifted out on write and folded back in on read, so it returns in a
     * different position: identical content, different key order, which
     * PHP's strict array comparison calls a difference. Every caller that
     * asks "did my write land" compares through here.
     *
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    public static function comparable_settings(array $settings): array
    {
        if (Config::is_managed()) {
            $settings = Config::apply($settings);
        }
        unset($settings[self::REVOKED_FLAG], $settings[self::REVOKED_BINDING_FLAG], $settings[self::BOUND_FLAG]);
        ksort($settings);

        return $settings;
    }

    /**
     * The credential row exactly as stored, for a caller that may have to
     * put it back. Null means there was none.
     *
     * @return array<string,mixed>|null
     */
    public static function credentials_snapshot(): ?array
    {
        $stored = get_option(self::CREDENTIALS_OPTION, null);

        return is_array($stored) ? $stored : null;
    }

    /**
     * Put a credential snapshot back after an operation that had to be
     * rolled back.
     *
     * Only a bind may introduce a credential, which is what keeps a stale
     * read-modify-write from resurrecting one. A rollback is the deliberate
     * exception: it restores what this request displaced moments ago, and
     * the connection it belongs to is the one the site is going back to.
     *
     * @param array<string,mixed>|null $snapshot
     */
    public static function restore_credentials(?array $snapshot): void
    {
        if (Config::is_managed()) {
            self::migrate_managed_settings();
            return;
        }
        if (null === $snapshot) {
            delete_option(self::CREDENTIALS_OPTION);

            return;
        }
        update_option(self::CREDENTIALS_OPTION, $snapshot, false);
    }

    /**
     * A settings array reduced to what a change is worth a write for.
     *
     * An empty credential field is dropped on top of the comparison shape,
     * because the row never records one either way. A credential that is
     * present is kept: losing it is a real change.
     *
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    private static function persistable_state(array $settings): array
    {
        $settings = self::comparable_settings($settings);
        foreach (self::CREDENTIAL_FIELDS as $field) {
            if ('' === trim((string) ($settings[$field] ?? ''))) {
                unset($settings[$field]);
            }
        }

        return $settings;
    }

    /**
     * The stored credential expiry as a timestamp, or null when there is none.
     *
     * The expiry lives in this class's settings row, so the readers live
     * here too: the Status screen asks about a credential, not about the
     * REST controller that happens to renew it.
     *
     * @param array<string,mixed> $settings
     */
    public static function credential_expiry_timestamp(array $settings): ?int
    {
        $raw = trim((string) ($settings['credential_expires_at'] ?? ''));
        if ('' === $raw) {
            return null;
        }
        $timestamp = strtotime($raw);

        return false === $timestamp ? null : (int) $timestamp;
    }

    /**
     * Whether the stored credential has entered its final fortnight.
     *
     * An expired credential is not renewable: the server refuses a bearer
     * it no longer honours, and this class has already forgotten it. That
     * case is a reconnect, which the Status screen asks for.
     *
     * @param array<string,mixed> $settings
     */
    public static function credential_renewal_due(array $settings, ?int $now = null): bool
    {
        if (Config::is_managed()) {
            return false;
        }
        $expires_at = self::credential_expiry_timestamp($settings);
        if (null === $expires_at) {
            return false;
        }
        $now = null === $now ? time() : $now;

        return $expires_at > $now && $expires_at - $now <= self::RENEWAL_WINDOW_DAYS * DAY_IN_SECONDS;
    }

    /**
     * What the last renewal attempt did, for the Status screen to report.
     *
     * @return array{failed_at:int,attempts:int,unavailable_at:int,renewed_at:int,expires_at:string}
     */
    public static function credential_renewal_state(): array
    {
        $state = get_option(self::RENEWAL_STATE_OPTION, []);
        $state = is_array($state) ? $state : [];

        return [
            'failed_at' => (int) ($state['failed_at'] ?? 0),
            'attempts' => (int) ($state['attempts'] ?? 0),
            // An API that does not offer renewal yet is not a failure. The
            // site keeps its credential and the expiry notice still shows.
            'unavailable_at' => (int) ($state['unavailable_at'] ?? 0),
            'renewed_at' => (int) ($state['renewed_at'] ?? 0),
            'expires_at' => (string) ($state['expires_at'] ?? ''),
        ];
    }

    /**
     * Forget a recorded renewal failure once the connection holds a later
     * date than it did when the failure was recorded. The other fields stay:
     * they describe the endpoint, not this lease.
     */
    public static function clear_renewal_failure(): void
    {
        $state = self::credential_renewal_state();
        if (0 === $state['failed_at'] && 0 === $state['attempts']) {
            return;
        }
        $state['failed_at'] = 0;
        $state['attempts'] = 0;
        update_option(self::RENEWAL_STATE_OPTION, $state, false);
    }

    public static function normalize_api_base_url(string $url): string
    {
        $url = rtrim(trim($url), '/');
        if ('' === $url) {
            return '';
        }
        if (! str_ends_with($url, '/api/v1')) {
            $url .= '/api/v1';
        }
        return $url;
    }

    public static function origin(string $url): string
    {
        $parts = wp_parse_url($url);
        if (! is_array($parts)) {
            return '';
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        $host = isset($parts['host']) ? strtolower(rtrim((string) $parts['host'], '.')) : '';
        if ('' === $scheme || '' === $host || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ('https' === $scheme ? 443 : 80);
        return $scheme . '://' . $host . ':' . $port;
    }

    public static function is_approved_production_url(string $url): bool
    {
        $parts = wp_parse_url($url);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        $host = isset($parts['host']) ? strtolower(rtrim((string) $parts['host'], '.')) : '';
        $port = isset($parts['port']) ? (int) $parts['port'] : 443;

        return 'https' === $scheme
            && 443 === $port
            && in_array($host, self::PRODUCTION_API_HOSTS, true);
    }

    /**
     * A development origin can be selected only by the administrator who owns
     * the install: the network administrator on multisite, the site
     * administrator on a single site, where no role holds network
     * capabilities and requiring one refused everybody. The wp-config switch
     * is the real gate; this decides who may act on it. Production endpoints
     * do not go through here at all.
     */
    public static function development_configuration_allowed(): bool
    {
        if (
            ! defined('ENCYPHER_ALLOW_INSECURE_API_BASE')
            || ! ENCYPHER_ALLOW_INSECURE_API_BASE
            || ! function_exists('current_user_can')
        ) {
            return false;
        }
        $network = function_exists('is_multisite') && is_multisite();

        return current_user_can($network ? 'manage_network_options' : 'manage_options');
    }

    public static function configuration_url_allowed(string $url): bool
    {
        return self::is_approved_production_url($url)
            || (self::development_configuration_allowed() && self::is_development_url($url));
    }

    /**
     * Whether a persisted endpoint is still authorized for its bound key.
     * Development approval remains valid only while the wp-config switch is on.
     *
     * @param array<string,mixed> $settings
     */
    public static function stored_url_allowed(array $settings, string $url): bool
    {
        if (self::is_approved_production_url($url)) {
            return true;
        }

        return defined('ENCYPHER_ALLOW_INSECURE_API_BASE')
            && ENCYPHER_ALLOW_INSECURE_API_BASE
            && self::is_development_url($url)
            && ! empty($settings['credential_development_origin'])
            && '' !== self::origin($url)
            && hash_equals((string) ($settings['credential_origin'] ?? ''), self::origin($url));
    }

    /**
     * Store endpoint and credential as one security tuple.
     *
     * @param array<string,mixed> $settings
     * @param array<string,mixed> $metadata
     * @return array<string,mixed>
     */
    public static function bind(array $settings, string $api_base_url, string $api_key, array $metadata = []): array
    {
        if (Config::is_managed()) {
            return Config::apply($settings);
        }
        $api_base_url = self::normalize_api_base_url($api_base_url);
        $api_key = trim($api_key);
        $origin = self::origin($api_base_url);

        $development_approved = ! empty($metadata['development_approved'])
            && defined('ENCYPHER_ALLOW_INSECURE_API_BASE')
            && ENCYPHER_ALLOW_INSECURE_API_BASE;
        if (
            '' === $api_key
            || '' === $origin
            || (
                ! self::configuration_url_allowed($api_base_url)
                && ! $development_approved
            )
        ) {
            return self::clear($settings);
        }

        $settings['api_base_url'] = $api_base_url;
        $settings['api_key'] = $api_key;
        $settings['credential_origin'] = $origin;
        $settings['credential_development_origin'] = ! self::is_approved_production_url($api_base_url);
        // bind() is the counterpart of clear(): a settings array that was
        // cleared earlier in the same request, which is what a settings save
        // starts from when the stored connection no longer checks out, is
        // being reconnected here. The disconnect no longer applies, and this
        // is the write that is allowed to introduce the credential.
        $settings[self::BOUND_FLAG] = true;
        unset(
            $settings['network_connection_required'],
            $settings['network_parent_organization_id'],
            $settings[self::REVOKED_FLAG],
            $settings[self::REVOKED_BINDING_FLAG],
            // Whatever ran out before, this site has a credential again.
            $settings[self::EXPIRED_MARKER]
        );

        $credential_class = isset($metadata['credential_class'])
            ? self::sanitize_credential_class((string) $metadata['credential_class'])
            : self::sanitize_credential_class((string) ($settings['credential_class'] ?? 'general'));
        $settings['credential_class'] = '' !== $credential_class ? $credential_class : 'general';

        if ('wordpress_install' === $settings['credential_class']) {
            $host = isset($metadata['credential_host'])
                ? self::canonical_host((string) $metadata['credential_host'])
                : self::current_site_host();
            if ('' === $host) {
                return self::clear($settings);
            }
            $settings['credential_host'] = $host;
            $expires_at = array_key_exists('credential_expires_at', $metadata)
                ? sanitize_text_field((string) $metadata['credential_expires_at'])
                : (string) ($settings['credential_expires_at'] ?? '');
            if (array_key_exists('credential_expires_at', $metadata)) {
                $expires_timestamp = strtotime($expires_at);
                if ('' === $expires_at || false === $expires_timestamp || $expires_timestamp <= time()) {
                    return self::clear($settings);
                }
            }
            $settings['credential_expires_at'] = $expires_at;
        } else {
            unset($settings['credential_host'], $settings['credential_expires_at']);
        }

        // Every bind is a new binding, even of the same key. The credential
        // row records this one with the key, and the settings row is current
        // once it names it. Stamped last, so a bind refused above clears
        // with the binding the caller read, not one that was never stored.
        $settings[self::BINDING_ID_FIELD] = self::new_binding_id();

        return $settings;
    }

    /**
     * Remove bearer material and every field that could make stale state look connected.
     * Organization labels are retained only as reconnect context.
     *
     * Who the site was connected as, when, and by which method describe a
     * connection rather than the site, so they go with the credential. A
     * reconnect derives the email from the server again and records its own
     * method, instead of reporting a manual API key connect as the OAuth one
     * that came before it.
     *
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    public static function clear(array $settings): array
    {
        $revoked = trim((string) ($settings['api_key'] ?? ''));
        $revoked_binding = (string) ($settings[self::BINDING_ID_FIELD] ?? '');
        $settings['api_key'] = '';
        unset($settings[self::BOUND_FLAG], $settings[self::BINDING_ID_FIELD]);
        // Says what an empty key cannot: this is a disconnect, not a write
        // that happens to carry no credential. The marker names the key this
        // clear saw, so persisting it forgets exactly that credential and
        // nothing stored since. A clear that saw none asks for no deletion.
        // The key alone is not the whole of what it saw: a rebind can keep
        // the key and change its endpoint, host or expiry, and a clear
        // decided on the earlier metadata must not forget the newer binding.
        // So it names the binding too, when what it read had one.
        unset($settings[self::REVOKED_FLAG], $settings[self::REVOKED_BINDING_FLAG]);
        if ('' !== $revoked) {
            $settings[self::REVOKED_FLAG] = self::credential_fingerprint($revoked);
            if ('' !== $revoked_binding) {
                $settings[self::REVOKED_BINDING_FLAG] = $revoked_binding;
            }
        }
        $settings['connection_last_status'] = 'disconnected';
        unset(
            $settings['credential_origin'],
            $settings['credential_development_origin'],
            $settings['credential_host'],
            $settings['credential_expires_at'],
            $settings['account_email'],
            $settings['connected_at'],
            $settings['connected_method'],
            // Only the expiry branch of secure_settings() sets this, and it
            // sets it after calling clear(). Every other disconnect drops it.
            $settings[self::EXPIRED_MARKER]
        );
        return $settings;
    }

    /**
     * Migrate safe main-site credentials and fail closed for copied subsite keys.
     *
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    public static function secure_settings(array $settings): array
    {
        if (Config::is_managed()) {
            return Config::apply($settings);
        }
        $api_key = trim((string) ($settings['api_key'] ?? ''));
        if ('' === $api_key) {
            // Nothing to secure, so this is the pass that runs on every
            // request of an unconnected site. It must not erase the reason
            // the site is unconnected: the marker survives until an explicit
            // disconnect or a successful bind removes it. Without this, the
            // second migration after an expiry wiped the only record that it
            // was an expiry, and the Status screen went back to saying
            // nothing.
            $expired_at = trim((string) ($settings[self::EXPIRED_MARKER] ?? ''));
            $settings = self::clear($settings);
            if ('' !== $expired_at) {
                $settings[self::EXPIRED_MARKER] = $expired_at;
            }
            return $settings;
        }

        $api_base_url = self::normalize_api_base_url((string) ($settings['api_base_url'] ?? ''));
        $origin = self::origin($api_base_url);
        if ('' === $origin || ! self::stored_url_allowed($settings, $api_base_url)) {
            return self::clear($settings);
        }

        $bound_origin = (string) ($settings['credential_origin'] ?? '');
        if ('' === $bound_origin) {
            if (
                self::is_delegated_subsite()
                && 'wordpress_install' !== (string) ($settings['credential_class'] ?? '')
            ) {
                return self::clear($settings);
            }
            $settings['credential_origin'] = $origin;
            $settings['credential_development_origin'] = false;
        } elseif (! hash_equals($bound_origin, $origin)) {
            return self::clear($settings);
        }

        if ('wordpress_install' === (string) ($settings['credential_class'] ?? '')) {
            $current_host = self::current_site_host();
            $bound_host = self::canonical_host((string) ($settings['credential_host'] ?? ''));
            if ('' === $bound_host) {
                $bound_host = $current_host;
                $settings['credential_host'] = $bound_host;
            }
            if ('' === $current_host || '' === $bound_host || ! hash_equals($bound_host, $current_host)) {
                return self::clear($settings);
            }

            $expires_at = trim((string) ($settings['credential_expires_at'] ?? ''));
            if ('' !== $expires_at) {
                $expires_timestamp = strtotime($expires_at);
                if (false === $expires_timestamp || $expires_timestamp <= time()) {
                    $settings = self::clear($settings);
                    // Say why this site stopped signing. The clear removes
                    // every trace of the credential, so without this the
                    // Status screen can only report a site that is not
                    // connected, which is neither what happened nor what to
                    // do about it. A successful bind removes the marker.
                    $settings[self::EXPIRED_MARKER] = $expires_at;
                    return $settings;
                }
            }
        }

        $settings['api_base_url'] = $api_base_url;
        return $settings;
    }

    /**
     * Apply the legacy migration to the current site's option without exposing a key.
     *
     * The secured settings are persisted for an administrator's request,
     * cron or WP-CLI. A reader's request gets the same answer in memory and
     * writes nothing, with one exception, the only write a reader's request
     * makes: a site credential bound to a host other than the one this
     * request serves is forgotten at once. That is a database copied to
     * another host. Were the forget left for a later administrative request,
     * a request in between carrying the original Host, which a deployment
     * that derives WP_HOME from the Host header believes, would find the
     * credential valid again. The forget removes the credential, so it
     * happens at most once per copy and never on an ordinary view.
     *
     * @return array<string,mixed>
     */
    public static function migrate_current_site(): array
    {
        if (Config::is_managed()) {
            if (SigningQueue::background_context()) {
                self::migrate_managed_settings();
            }
            $settings = get_option(self::SETTINGS_KEY, []);
            return Config::apply(is_array($settings) ? $settings : []);
        }
        if (SigningQueue::background_context()) {
            // An install that ran its upgrade before credentials carried a
            // binding gets one on the next request allowed to write, without
            // waiting for a reactivation. Idempotent: nothing to do is no write.
            self::migrate_credentials();
        }
        // The credential as stored, not the reader's view of it, which
        // already hides one that fails the checks below.
        self::$migrating = true;
        try {
            $settings = get_option(self::SETTINGS_KEY, []);
        } finally {
            self::$migrating = false;
        }
        if (! is_array($settings)) {
            $settings = [];
        }

        $secured = self::secure_settings($settings);
        // Compare what storage would actually hold. The markers are write
        // instructions rather than stored state, and the settings row never
        // holds `api_key` at all: the fold-in supplies it on read and the
        // lift-out removes it on write. An empty key on both sides is
        // therefore no difference, and treating it as one made an
        // unconnected site rewrite and re-clear its options on every single
        // request. A credential that is really there still differs, because
        // the fold-in put the live key in the array this is compared with.
        if (
            (SigningQueue::background_context() || self::bound_to_another_host($settings))
            && self::persistable_state($secured) !== self::persistable_state($settings)
            && function_exists('update_option')
        ) {
            self::save_settings($secured, false);
            if ('' === (string) ($secured['api_key'] ?? '') && class_exists(Capabilities::class)) {
                Capabilities::clear();
            }
        }
        return $secured;
    }

    /**
     * Whether the settings hold a site credential issued for a host other
     * than the one this request serves.
     *
     * @param array<string,mixed> $settings
     */
    private static function bound_to_another_host(array $settings): bool
    {
        if (
            '' === trim((string) ($settings['api_key'] ?? ''))
            || 'wordpress_install' !== (string) ($settings['credential_class'] ?? '')
        ) {
            return false;
        }
        $bound_host = self::canonical_host((string) ($settings['credential_host'] ?? ''));
        $current_host = self::current_site_host();

        return '' !== $bound_host && '' !== $current_host && ! hash_equals($bound_host, $current_host);
    }

    /**
     * Return the stored key only when it is valid for this exact request origin.
     *
     * @param array<string,mixed> $settings
     */
    public static function credential_for_request(array $settings, string $url): string
    {
        $settings = self::secure_settings($settings);
        $api_key = trim((string) ($settings['api_key'] ?? ''));
        $bound_origin = (string) ($settings['credential_origin'] ?? '');
        $request_origin = self::origin($url);

        if ('' === $api_key || '' === $request_origin || '' === $bound_origin) {
            return '';
        }
        if (! hash_equals($bound_origin, $request_origin) || ! self::stored_url_allowed($settings, $url)) {
            return '';
        }
        return $api_key;
    }

    private static function is_delegated_subsite(): bool
    {
        return function_exists('is_multisite')
            && is_multisite()
            && function_exists('get_current_blog_id')
            && function_exists('get_main_site_id')
            && (int) get_current_blog_id() !== (int) get_main_site_id();
    }

    private static function is_development_url(string $url): bool
    {
        $parts = wp_parse_url($url);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        $host = isset($parts['host']) ? trim((string) $parts['host']) : '';
        return in_array($scheme, ['http', 'https'], true) && '' !== $host;
    }

    private static function sanitize_credential_class(string $value): string
    {
        $sanitized = strtolower((string) preg_replace('/[^a-z0-9_-]/i', '', $value));
        return substr($sanitized, 0, 32);
    }

    /**
     * This site's host as Encypher binds a credential to it: no leading
     * "www.", like the server's canonical host. Domain proof uses the exact
     * host instead.
     */
    public static function current_site_host(): string
    {
        if (! function_exists('home_url')) {
            return '';
        }
        return (string) preg_replace('/\Awww\./', '', self::canonical_host((string) wp_parse_url(home_url('/'), PHP_URL_HOST)));
    }

    public static function canonical_host(string $host): string
    {
        return strtolower(rtrim(trim($host), '.'));
    }
}

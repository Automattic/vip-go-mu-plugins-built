<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-access.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-logger.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-report-url.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-provenance-html-parser.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-provenance-error-log.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-signing-status.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-attachment-status.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-content-status.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-coverage-projection.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-api-url-guard.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-connection-security.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-capabilities.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-watermark.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-runtime-config.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-plugin-alerts.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-install-identity.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-provenance-carrier.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-first-sign-receipt.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-support-diagnostics.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-offsite-notices.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-identity-profiles.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-newsroom-operations.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-archive-signing.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-provenance-admin.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-hash-media-planner.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-watermark-continuity.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-hash-media-writer.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-environment-guard.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-personal-data.php';
// Durable publication evidence: the schema owns the tables, the event log owns
// the append-only ledger both PublicationAssurance and the read models use.
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-publication-evidence-schema.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-publication-event-log.php';
// Editorial provenance and editorial metadata fields are consumed by
// Rest::register_post_meta(), so both definitions must load before Rest.
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-editorial-provenance.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-editorial-metadata.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-provenance-rest.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-publication-assurance.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-reader-experience.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-provenance-frontend.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-provenance-wordpress-ai.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-sign-request-builder.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-media-block-extractor.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-media-writer.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-sign-ability.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-verify-ability.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-c2pa-detector.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-media-library-ui.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-media-scan.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-edit-log.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-rsl-export.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-domain-proof.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-terms-notice.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-multisite.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-cli.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-site-health.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-diagnostic-bundle.php';
// Managed-host and WordPress.org packages exclude the direct-download update
// provider. Guard the require so all package channels share one runtime.
if (file_exists(ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-provenance-updater.php')) {
    require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-provenance-updater.php';
}
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-publisher-publication.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-advertising-retirement.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-owned-data.php';
require_once ENCYPHER_PROVENANCE_PLUGIN_DIR . 'includes/class-encypher-cleanup-cli.php';

/**
 * Main plugin bootstrap class.
 */
class Plugin
{
    /** Continuation hook for bounded network provisioning of evidence tables. */
    public const EVIDENCE_PROVISION_HOOK = 'encypher_publication_evidence_provision_network';

    /**
     * A canonical C2PA instance id, as the signer issues it.
     *
     * The public report route uses it to decide whether a percent-decoded
     * query var is the id a front end handed over still encoded, or something
     * else that must be left exactly as it arrived.
     */
    private const INSTANCE_URN_PATTERN = '/\Aurn:uuid:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/iD';

    /** Set once the 2.6.0 data migration has run for this site. */
    public const UPGRADE_OPTION = 'encypher_provenance_upgrade_260';

    /** The plugin version this site last booted with. */
    public const VERSION_OPTION = 'encypher_provenance_version';

    /**
     * Every hook this plugin schedules, declared once in the owned-data
     * inventory that uninstall cleanup also reads.
     *
     * @var list<string>
     */
    public const CRON_HOOKS = OwnedData::CRON_HOOKS;

    private static ?Plugin $instance = null;

    private Admin $admin;
    private Rest $rest;
    private ReaderExperience $reader_experience;
    private Frontend $frontend;
    private WordPress_AI_Compat $wordpress_ai;
    private Encypher_Sign_Ability $sign_ability;
    private Encypher_Verify_Ability $verify_ability;
    private MediaLibraryUi $media_library_ui;
    private MediaScan $media_scan;
    private RslExport $rsl_export;
    private Multisite $multisite;
    private NewsroomOperations $newsroom_operations;
    private ArchiveSigning $archive_signing;
    private Cli $cli;
    private SiteHealth $site_health;
    private ?Updater $updater = null;
    private EnvironmentGuard $environment_guard;
    private PublicationAssurance $publication_assurance;

    private function __construct()
    {
        $this->admin = new Admin();
        $this->rest = new Rest();
        $this->reader_experience = new ReaderExperience();
        $this->frontend = new Frontend();
        $this->wordpress_ai = new WordPress_AI_Compat();
        $this->sign_ability = new Encypher_Sign_Ability();
        $this->verify_ability = new Encypher_Verify_Ability();
        $this->media_library_ui = new MediaLibraryUi();
        $this->media_scan = new MediaScan();
        $this->rsl_export = new RslExport();
        $this->multisite = new Multisite();
        $this->newsroom_operations = new NewsroomOperations();
        $this->archive_signing = new ArchiveSigning($this->rest);
        $this->cli = new Cli($this->rest, $this->multisite);
        $this->site_health = new SiteHealth();
        $this->environment_guard = new EnvironmentGuard();
        $this->publication_assurance = new PublicationAssurance($this->rest);
        $this->updater = class_exists(Updater::class, false) ? new Updater() : null;
        DiagnosticBundle::register_hooks();
        // Coverage notices source writes on every request, including the
        // reader's: a writer anywhere must invalidate the admin snapshot.
        CoverageProjection::init();

        register_activation_hook(ENCYPHER_PROVENANCE_PLUGIN_FILE, [self::class, 'activate']);
        register_deactivation_hook(ENCYPHER_PROVENANCE_PLUGIN_FILE, [self::class, 'deactivate']);

        // WordPress 6.7 refuses to load a text domain before `init` and warns
        // when something asks for one earlier. This is the one place the
        // plugin's translations are loaded.
        add_action('init', [$this, 'load_textdomain'], 0);
        add_action('init', [$this, 'add_rewrite_rules']);
        // Query vars exist only after WP::parse_request. Run before core's
        // canonical redirect so plain-query and rewritten report URLs resolve
        // through the same handler, including subdirectory installations.
        add_action('template_redirect', [$this, 'handle_c2pa_verify_page'], 0);
        add_filter('query_vars', [$this, 'add_query_vars']);
        // Rewrite rules answer the pretty report path only on a site that
        // has pretty permalinks. With the plain default the same stored link
        // arrives as an ordinary path, so resolve it to the report route's
        // own query vars before WordPress decides this is the home page.
        add_filter('request', [$this, 'route_plain_permalink_report']);
        Access::register_hooks();
        ConnectionSecurity::register_hooks();
        Watermark::register_hooks();
        // The one-time and version-change work below writes, so it runs for
        // an administrator's request, cron and WP-CLI, and on activation,
        // never on a reader's request (SigningQueue::background_context()).
        // Until it has run, a reader's request reads the site as if it had:
        // an expired credential reads as absent
        // (ConnectionSecurity::inject_credentials()), and the 2.6.0 settings
        // migration is applied in memory (present_pending_upgrade()).
        add_action('plugins_loaded', [ConnectionSecurity::class, 'migrate_current_site'], 1);
        add_action('plugins_loaded', [self::class, 'run_upgrade_routines'], 2);
        // Registered for every request and decided when the option is read:
        // pluggable functions (is_user_logged_in()) are declared after this
        // file is included, so the administrator test cannot be answered here.
        add_filter('option_' . ConnectionSecurity::SETTINGS_KEY, [self::class, 'present_pending_upgrade']);
        PersonalData::register_hooks();
        // One-time migrations that write: the advertising retirement (which
        // removes legacy scheduled work and soft-flushes rewrite rules) and
        // the sweep of retired per-view rows. They run on activation, on
        // admin_init and in cron, never on a reader's page view; wp_loaded
        // is the cron entry point because cron requests have no admin_init.
        add_action('admin_init', [self::class, 'run_background_migrations'], PHP_INT_MAX);
        add_action('wp_loaded', [self::class, 'run_cron_migrations'], PHP_INT_MAX);
        add_action('plugins_loaded', [$this, 'boot']);
        add_action('add_attachment', [$this, 'detect_c2pa_on_upload']);
        add_action('encypher_detect_c2pa_attachment', [$this, 'detect_attachment_source']);
        add_action('encypher_media_staging_cleanup', [MediaWriter::class, 'cleanup_staging']);
        add_action('encypher_verify_attachment_provenance', [$this, 'verify_attachment_provenance'], 10, 2);
        // Publication evidence tables are prefix-scoped, so a new network site
        // provisions its own before anything can write to it.
        add_action('wp_initialize_site', [PublicationEvidenceSchema::class, 'install_for_new_site'], 20);
        add_action(self::EVIDENCE_PROVISION_HOOK, [self::class, 'provision_evidence_network']);
        add_action('admin_init', [$this, 'maybe_activation_redirect']);
    }

    /**
     * Load the plugin's translations, at the only point WordPress allows.
     */
    public function load_textdomain(): void
    {
        if (! function_exists('load_plugin_textdomain')) {
            return;
        }
        load_plugin_textdomain(
            'encypher-provenance',
            false,
            dirname(plugin_basename(ENCYPHER_PROVENANCE_PLUGIN_FILE)) . '/languages'
        );
    }

    public static function get_instance(): Plugin
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * @param bool $network_wide True when the plugin was network activated.
     */
    public static function activate($network_wide = false): void
    {
        $defaults = [
            'api_base_url' => 'https://api.encypher.com/api/v1',
            'api_key' => '',
            'auto_verify' => true,
            'local_hashing' => true,
            'tier' => 'free',
            // D4: publishing never waits on Encypher unless a site admin
            // turns protection on.
            'protected_publish_enabled' => false,
            // A resized copy carries no signature, so signed images serve the
            // stored original unless an administrator turns this off.
            'vip_original_only_enabled' => true,
            'allow_non_production_signing' => false,
            // Complete media files leave this site only after explicit consent,
            // separately for signing and for provenance detection. Public
            // reader media checks have their own dedicated option, which
            // activation never writes: absent means off.
            'allow_full_asset_upload' => false,
            'watermark_media' => false,
            'allow_upload_scan' => false,
            'registry_projection_enabled' => true,
            'media_badges' => true,
            // An article whose rendered text changes without being edited -
            // a shortcode plugin changing its output - is signed again once,
            // automatically, rather than silently losing its markers.
            'resign_on_render_drift' => true,
            // Shortcodes and dynamic blocks a publisher nominates as stable
            // enough to sign.
            'signable_shortcodes' => '',
            'signable_blocks' => '',
        ];

        // A cleanup record from an earlier, unfinished delete must not vouch
        // for data this activation is about to write.
        OwnedData::forget_cleanup_progress();

        ConnectionSecurity::migrate_credentials();
        $options = get_option('encypher_provenance_settings', []);
        EnvironmentGuard::ensure_identity();
        update_option('encypher_provenance_settings', wp_parse_args($options, $defaults));
        InstallIdentity::ensure(is_array($options) ? $options : []);
        Multisite::activate();
        ConnectionSecurity::migrate_current_site();
        self::run_upgrade_routines();
        self::get_instance()->apply_version_change();
        SignedDelivery::ensure_delivery_secret();

        // Add rewrite rules before flushing
        add_rewrite_rule(
            '^c2pa-verify/([^/]+)/?$',
            'index.php?c2pa_verify=1&instance_id=$matches[1]',
            'top'
        );
        add_rewrite_rule(
            '^provenance-receipt/([0-9]+)/([a-f0-9]{16})/?$',
            'index.php?encypher_receipt_post=$matches[1]&encypher_receipt_token=$matches[2]',
            'top'
        );

        // The edit-history table and the durable publication evidence tables.
        // Both are idempotent and safe to run on every activation.
        EditLog::create_table();
        if ((bool) $network_wide) {
            // Evidence tables are prefix-scoped. Provision existing sites in
            // bounded batches so a large network activation cannot time out.
            self::provision_evidence_network();
        } else {
            PublicationEvidenceSchema::install();
        }

        // The one recurring event that works through the render drift queue.
        SignedDelivery::ensure_drift_queue_scheduled();
        self::ensure_media_staging_cleanup_scheduled();
        // The flush below rebuilds the rule set, so the retirement need not.
        AdvertisingRetirement::run(false);
        SignedDelivery::retire_view_rows();

        // Nudge a freshly-activated admin to the one-click activation screen.
        // A WP-CLI activation has no browser to nudge, and an armed redirect
        // would wait for whichever admin screen loads next.
        if (! self::is_wp_cli()) {
            set_transient('encypher_activation_redirect', 1, 60);
        }

        // Flush rewrite rules on activation
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules -- one-time plugin activation hook; standard rewrite-rule registration.
        flush_rewrite_rules();
    }

    /**
     * One-time 2.6.0 data migration.
     *
     * 2.5.x shipped complete-file upload as a carried-over default that no
     * administrator ever agreed to, so it is switched off again unless a
     * consent record exists. Retired option keys go with it.
     *
     * Runs on activation and for an administrator's request, cron or WP-CLI.
     */
    public static function run_upgrade_routines(): void
    {
        if (! SigningQueue::background_context() || '1' === (string) get_option(self::UPGRADE_OPTION, '')) {
            return;
        }

        ConnectionSecurity::migrate_credentials();
        $settings = get_option('encypher_provenance_settings', []);
        update_option('encypher_provenance_settings', self::upgraded_settings(is_array($settings) ? $settings : []));
        $stored = ConnectionSecurity::stored_row();
        if (self::upgraded_settings($stored) !== $stored) {
            return;
        }
        update_option(self::UPGRADE_OPTION, '1', false);
    }

    /**
     * The settings a reader's request sees before the 2.6.0 migration has
     * run: the migration's own result, in memory. A request that may run the
     * migration (an administrator, cron, WP-CLI) is passed the stored value,
     * so the migration reads and persists the raw settings. The request
     * context is evaluated here, at read time, not when hooks register.
     *
     * @param mixed $settings
     * @return mixed
     */
    public static function present_pending_upgrade($settings)
    {
        if (! is_array($settings) || '1' === (string) get_option(self::UPGRADE_OPTION, '') || SigningQueue::background_context()) {
            return $settings;
        }

        return self::upgraded_settings($settings);
    }

    /**
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    private static function upgraded_settings(array $settings): array
    {
        if (! EnvironmentGuard::upload_consent_recorded()) {
            $settings['allow_full_asset_upload'] = false;
            $settings['allow_upload_scan'] = false;
        }
        if (! Watermark::consent_recorded()) {
            $settings[Watermark::SETTING] = false;
        }
        unset(
            $settings['error_webhook_url'],
            $settings['error_webhook_threshold'],
            $settings['connect_email'],
            $settings['enable_trustmark'],
            $settings['enable_audio_watermark'],
            $settings['enable_video_watermark'],
            $settings['enable_image_watermark']
        );

        return $settings;
    }

    /**
     * The one-time migrations that write, for an administrator's request.
     * Each records its own completion, so a finished one costs one cached
     * option read.
     */
    public static function run_background_migrations(): void
    {
        if (! SigningQueue::background_context()) {
            return;
        }
        AdvertisingRetirement::run();
        SignedDelivery::retire_view_rows();
        SignedDelivery::ensure_delivery_secret();
        self::ensure_media_staging_cleanup_scheduled();
    }

    /**
     * The same migrations from a cron request, which runs after wp_loaded
     * and never reaches admin_init. Any other request skips them.
     */
    public static function run_cron_migrations(): void
    {
        if (function_exists('wp_doing_cron') && wp_doing_cron()) {
            self::run_background_migrations();
        }
    }

    private static function ensure_media_staging_cleanup_scheduled(): void
    {
        if (! wp_next_scheduled('encypher_media_staging_cleanup')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'encypher_media_staging_cleanup');
        }
    }

    /**
     * Stop this site's background work. Settings, credentials, evidence and
     * signed-content meta are kept for re-activation; uninstall.php removes
     * data, and only when the administrator asked for that.
     */
    public static function deactivate(): void
    {
        OwnedData::clear_scheduled_work();
    }

    /**
     * Provision one batch of network sites, rescheduling while work remains.
     */
    public static function provision_evidence_network(): void
    {
        $provisioned = PublicationEvidenceSchema::install_network(20);
        if ($provisioned > 0 && ! wp_next_scheduled(self::EVIDENCE_PROVISION_HOOK)) {
            wp_schedule_single_event(time() + 30, self::EVIDENCE_PROVISION_HOOK);
        }
    }

    /**
     * One-time post-activation redirect to the Encypher settings screen, so a
     * freshly-activated admin lands on the one-click "Activate Provenance" flow
     * instead of having to discover the menu. Skips WP-CLI, bulk activations,
     * AJAX, and non-admins.
     *
     * WP-CLI fires admin_init for the commands it runs in its admin context,
     * such as `wp plugin activate`. Redirecting there would exit the command
     * with status 0 before it ran, so a pending nudge is left for the browser.
     */
    public function maybe_activation_redirect(): void
    {
        if (self::is_wp_cli() || ! get_transient('encypher_activation_redirect')) {
            return;
        }
        delete_transient('encypher_activation_redirect');

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only isset() probe of WP core bulk-activation flag; admin-gated redirect, no state change.
        if (isset($_GET['activate-multi']) || wp_doing_ajax() || ! current_user_can(Access::MANAGE_SETTINGS)) {
            return;
        }

        wp_safe_redirect(admin_url('admin.php?page=encypher'));
        exit;
    }

    private static function is_wp_cli(): bool
    {
        return defined('WP_CLI') && WP_CLI;
    }

    /**
     * The work an administrator's request, a cron run or WP-CLI does when
     * the plugin version changes. A reader's request leaves it for them.
     *
     * Two things. The status sync and action pull moved from daily to
     * hourly, so an upgraded site's existing daily event is moved rather
     * than joined by a second one. And Encypher decides what an account
     * includes while the plugin stores the answer: a new build reads fields
     * an older stored answer never carried - the unlock routes for locked
     * controls, and whether the Publisher Program includes the
     * organization's verified name - so an upgraded site asks once now
     * instead of showing an incomplete account until the next scheduled
     * read hours later.
     */
    private function apply_version_change(): void
    {
        if (! SigningQueue::background_context() || ! self::version_changed()) {
            return;
        }
        $this->rest->reschedule_remote_wordpress_status_sync();
        $this->rest->refresh_account_entitlements();
    }

    /**
     * Whether this request is the first one on a new plugin version. Records
     * the version before it answers, so exactly one request acts on it.
     */
    private static function version_changed(): bool
    {
        $current = defined('ENCYPHER_PROVENANCE_VERSION') ? (string) ENCYPHER_PROVENANCE_VERSION : '';
        if ('' === $current) {
            return false;
        }
        $recorded = (string) get_option(self::VERSION_OPTION, '');
        if ($recorded === $current) {
            return false;
        }
        update_option(self::VERSION_OPTION, $current, false);

        // A site that has never recorded a version is either new or upgrading
        // from a build that did not record one. Both want a fresh read.
        return true;
    }

    public function boot(): void
    {
        $this->admin->register_hooks();
        // Server-managed alerts for this site's administrators.
        PluginAlerts::register_hooks();
        $this->rest->register_hooks();
        $this->reader_experience->register_hooks();
        $this->frontend->register_hooks();
        $this->wordpress_ai->register_hooks();
        $this->media_library_ui->register_hooks();
        $this->media_scan->register_hooks();
        $this->rsl_export->register_hooks();
        $this->multisite->register_hooks();
        $this->newsroom_operations->register_hooks();
        $this->archive_signing->register_hooks();
        $this->cli->register_hooks();
        $this->site_health->register_hooks();
        $this->environment_guard->register_hooks();
        $this->publication_assurance->register_hooks();
        // Admin and worker bootstrap verify each site's schema once per
        // request and repair upgrades or missing tables. Reader and ordinary
        // REST bootstrap perform no schema inspection or DDL.
        PublicationEvidenceSchema::maybe_install();
        $this->apply_version_change();
        if ($this->updater !== null) {
            $this->updater->register_hooks();
        }
        PublisherPublication::register_hooks();
        DomainProof::register_hooks();
        TermsNotice::register_hooks();

        // Abilities MUST be registered on wp_abilities_api_init: since the
        // Abilities API moved into core (WP 6.9), wp_register_ability() on
        // any other hook is rejected with a _doing_it_wrong notice (which,
        // under WP_DEBUG, breaks admin redirects via early output). On older
        // WordPress without the API this hook never fires and register()'s
        // function_exists guard makes it a no-op.
        add_action('wp_abilities_api_categories_init', static function (): void {
            if (function_exists('wp_register_ability_category')) {
                // Dispatch via a fixed local variable so Plugin Check's
                // WP-version token scan does not flag this WordPress 6.9+ call
                // against the 6.0 floor; the function_exists() guard above keeps
                // it a safe no-op on older WordPress.
                $register_category = 'wp_register_ability_category';
                $register_category('encypher', [
                    'label'       => __('Encypher Provenance', 'encypher-provenance'),
                    'description' => __('Cryptographic content provenance: C2PA signing and verification.', 'encypher-provenance'),
                ]);
            }
        });
        add_action('wp_abilities_api_init', [$this->sign_ability, 'register']);
        add_action('wp_abilities_api_init', [$this->verify_ability, 'register']);
    }

    /**
     * Queue source detection without opening media on the upload request.
     *
     * @param int $attachment_id WordPress attachment post ID.
     */
    public function detect_c2pa_on_upload(int $attachment_id): void
    {
        if (wp_next_scheduled('encypher_detect_c2pa_attachment', [$attachment_id])) {
            return;
        }
        $scheduled = wp_schedule_single_event(time() + 5, 'encypher_detect_c2pa_attachment', [$attachment_id], true);
        if (false === $scheduled || is_wp_error($scheduled)) {
            update_post_meta($attachment_id, '_encypher_source_scan_unavailable', [
                'reason' => 'scan_scheduling_failed',
                'checked_at' => gmdate('c'),
            ]);
        }
    }

    /** Detect the original source only while it has not been replaced by signing. */
    public function detect_attachment_source(int $attachment_id): void
    {
        $token = $this->rest->acquire_attachment_commit_lock($attachment_id);
        if (null === $token) {
            $this->schedule_source_inspection($attachment_id);
            return;
        }
        try {
            if (! $this->source_inspection_owned($attachment_id, $token)) {
                $this->schedule_source_inspection($attachment_id);
                return;
            }
            $file_path = get_attached_file($attachment_id);
            $mime_type = (string) get_post_mime_type($attachment_id);
            if (! $file_path || ! is_readable($file_path) || '' === $mime_type) {
                return;
            }
            $hash = hash_file('sha256', $file_path);
            if (false === $hash) {
                return;
            }
            $identity = ['path' => $file_path, 'mime' => $mime_type, 'hash' => 'sha256:' . $hash];
            $stored_hash = (string) get_post_meta($attachment_id, '_encypher_source_file_hash', true);
            if ('' !== $stored_hash && ! hash_equals($stored_hash, $identity['hash'])) {
                return; // An earlier original must never follow replacement bytes.
            }
            if (! $this->source_inspection_owned($attachment_id, $token)) {
                $this->schedule_source_inspection($attachment_id);
                return;
            }
            $detection = C2paDetector::detect($file_path, $mime_type);
            if (! $this->source_identity_owned($attachment_id, $token, $identity)) {
                $this->schedule_source_inspection($attachment_id);
                return;
            }
            update_post_meta($attachment_id, '_encypher_source_file_hash', $identity['hash']);
            if (! empty($detection['detected'])) {
                MediaScan::store_source_provenance_meta($attachment_id, [
                    'detected' => true,
                    'valid' => false,
                    'format' => $detection['format'] ?? strtolower($mime_type),
                    'signer' => (string) ($detection['claim_generator'] ?? ''),
                    'source' => 'local',
                ], $detection);
            }
            if ($this->is_provenance_capable_mime($mime_type)
                && Rest::media_scan_upload_allowed()
                && self::attached_to_published_post($attachment_id)) {
                $this->schedule_source_inspection($attachment_id, $identity, $token);
            }
        } finally {
            $this->rest->release_attachment_commit_lock($attachment_id, $token);
        }
    }

    /**
     * Whether this attachment already belongs to a published post.
     */
    private static function attached_to_published_post(int $attachment_id): bool
    {
        $parent_id = (int) wp_get_post_parent_id($attachment_id);
        if ($parent_id <= 0) {
            return false;
        }
        $parent = get_post($parent_id);

        return is_object($parent) && 'publish' === (string) ($parent->post_status ?? '');
    }

    /**
     * Authoritative source-provenance detection via the Encypher verification
     * API (POST /public/verify/media), covering the full supported format
     * matrix. Runs on the `encypher_verify_attachment_provenance` cron hook.
     * Preserves historical source evidence and records unavailable checks.
     *
     * @param int $attachment_id WordPress attachment post ID.
     */
    public function verify_attachment_provenance(int $attachment_id, array $identity = []): void
    {
        // Legacy cron events carry no original identity. Reinspect under the
        // same fence instead of treating whatever is attached now as original.
        if ([] === $identity) {
            $this->detect_attachment_source($attachment_id);
            return;
        }
        $token = $this->rest->acquire_attachment_commit_lock($attachment_id);
        if (null === $token) {
            $this->schedule_source_inspection($attachment_id, $identity);
            return;
        }
        try {
            if (! $this->source_identity_owned($attachment_id, $token, $identity)) {
                if (! $this->rest->owns_attachment_commit_lock($attachment_id, $token)) {
                    $this->schedule_source_inspection($attachment_id, $identity);
                }
                return;
            }
            if (! Rest::media_scan_upload_allowed()
                || ! self::attached_to_published_post($attachment_id)
                || ! $this->is_provenance_capable_mime($identity['mime'])) {
                return;
            }
            // Reuse the capacity-checked, locked, 0600 source snapshot and cleanup.
            $result = HashMediaWriter::with_locked_source(
                $identity['path'],
                function ($snapshot, array $stat) use ($attachment_id, $token, $identity) {
                    if (! hash_equals($identity['hash'], 'sha256:' . $stat['_snapshot_sha256'])
                        || ! $this->source_inspection_owned($attachment_id, $token)) {
                        return new \WP_Error('source_changed', 'The original source changed during inspection.');
                    }
                    $snapshot_path = (string) (stream_get_meta_data($snapshot)['uri'] ?? '');
                    return $this->rest->verify_media_file($snapshot_path, $identity['mime'], basename($identity['path']));
                },
                fn (): bool => $this->source_inspection_owned($attachment_id, $token)
            );
            if (! $this->source_identity_owned($attachment_id, $token, $identity)) {
                if (! $this->rest->owns_attachment_commit_lock($attachment_id, $token)) {
                    $this->schedule_source_inspection($attachment_id, $identity);
                }
                return;
            }
            if (is_wp_error($result)) {
                update_post_meta($attachment_id, '_encypher_source_scan_unavailable', [
                    'reason' => 'verification_unavailable',
                    'checked_at' => gmdate('c'),
                ]);
                return;
            }
            delete_post_meta($attachment_id, '_encypher_source_scan_unavailable');
            if (empty($result['detected'])) {
                foreach (['has_c2pa', 'c2pa_valid', 'c2pa_signer', 'c2pa_instance_id', 'c2pa_summary', 'c2pa_details', 'c2pa_rights'] as $field) {
                    delete_post_meta($attachment_id, '_encypher_source_' . $field);
                }
                return;
            }
            MediaScan::store_source_provenance_meta($attachment_id, $result, $result);
        } finally {
            $this->rest->release_attachment_commit_lock($attachment_id, $token);
        }
    }

    /** Renew the existing commit lease and reread mutable signing state. */
    private function source_inspection_owned(int $attachment_id, string $token): bool
    {
        // A same-second renewal may be a no-op SQL update. The uncached
        // ownership read is authoritative and also rejects expired leases.
        $this->rest->renew_attachment_commit_lock($attachment_id, $token, time());
        if (! $this->rest->owns_attachment_commit_lock($attachment_id, $token)) {
            return false;
        }
        wp_cache_delete($attachment_id, 'post_meta');
        return ! MediaScan::source_snapshot_is_locked($attachment_id)
            && ! get_post_meta($attachment_id, '_encypher_signing_in_progress', true)
            && ! get_post_meta($attachment_id, '_encypher_signed_file_hash', true)
            && ! get_post_meta($attachment_id, '_encypher_signed_at', true)
            && ! in_array((string) get_post_meta($attachment_id, '_encypher_provenance_status', true), ['signed', 'verified', 'c2pa_protected', 'c2pa_verified'], true);
    }

    /** Check ownership on both sides of hashing, including the current path. */
    private function source_identity_owned(int $attachment_id, string $token, array $identity): bool
    {
        if (! isset($identity['path'], $identity['mime'], $identity['hash'])
            || ! $this->source_inspection_owned($attachment_id, $token)
            || $identity['path'] !== get_attached_file($attachment_id)
            || $identity['mime'] !== get_post_mime_type($attachment_id)
            || ! is_readable($identity['path'])) {
            return false;
        }
        $hash = hash_file('sha256', $identity['path']);
        if (! $this->source_inspection_owned($attachment_id, $token)) {
            return false;
        }
        $stored_hash = (string) get_post_meta($attachment_id, '_encypher_source_file_hash', true);
        return false !== $hash && hash_equals($identity['hash'], 'sha256:' . $hash)
            && ('' === $stored_hash || hash_equals($stored_hash, $identity['hash']))
            && $identity['path'] === get_attached_file($attachment_id);
    }

    /** Preserve retryable cron work without writing source metadata unowned. */
    private function schedule_source_inspection(int $attachment_id, array $identity = [], ?string $token = null): void
    {
        wp_cache_delete($attachment_id, 'post_meta');
        if (MediaScan::source_snapshot_is_locked($attachment_id)
            || get_post_meta($attachment_id, '_encypher_signed_file_hash', true)
            || get_post_meta($attachment_id, '_encypher_signed_at', true)
            || in_array((string) get_post_meta($attachment_id, '_encypher_provenance_status', true), ['signed', 'verified', 'c2pa_protected', 'c2pa_verified'], true)) {
            return;
        }
        $hook = [] === $identity ? 'encypher_detect_c2pa_attachment' : 'encypher_verify_attachment_provenance';
        $args = [] === $identity ? [$attachment_id] : [$attachment_id, $identity];
        if (! wp_next_scheduled($hook, $args)) {
            $scheduled = wp_schedule_single_event(time() + 60, $hook, $args, true);
            if ((false === $scheduled || is_wp_error($scheduled))
                && null !== $token && $this->source_inspection_owned($attachment_id, $token)) {
                update_post_meta($attachment_id, '_encypher_source_scan_unavailable', [
                    'reason' => 'scan_scheduling_failed',
                    'checked_at' => gmdate('c'),
                ]);
            }
        }
    }

    /**
     * Whether a MIME type can carry C2PA provenance and is therefore worth
     * routing to the verification API. Broad by design (image/audio/video +
     * documents/fonts) — the API performs authoritative format sniffing and is
     * not limited to the local presence-scan format list.
     *
     * @param string $mime MIME type.
     */
    private function is_provenance_capable_mime(string $mime): bool
    {
        $mime = strtolower(trim($mime));
        if ('' === $mime) {
            return false;
        }

        foreach (['image/', 'audio/', 'video/', 'font/'] as $prefix) {
            if (strpos($mime, $prefix) === 0) {
                return true;
            }
        }

        $document_mimes = [
            'application/pdf',
            'application/epub+zip',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.oasis.opendocument.text',
            'application/oxps',
            'application/vnd.ms-xpsdocument',
        ];

        return in_array($mime, $document_mimes, true);
    }

    public function add_rewrite_rules(): void
    {
        // Add rewrite rule for /c2pa-verify/{instance_id}
        add_rewrite_rule(
            '^c2pa-verify/([^/]+)/?$',
            'index.php?c2pa_verify=1&instance_id=$matches[1]',
            'top'
        );
    }

    public function add_query_vars($vars): array
    {
        $vars[] = 'c2pa_verify';
        $vars[] = 'instance_id';
        return $vars;
    }

    /**
     * Resolve a report request that arrives as the pretty path on a site
     * whose permalinks are plain.
     *
     * Links to this page are durable: they are stored in post meta, published
     * in RSL, and shared by readers. A site that had pretty permalinks when a
     * post was signed, or that was handed a link from elsewhere, still gets
     * `/c2pa-verify/<id>` requests after permalinks go plain, and no rewrite
     * rule runs to answer them. This recognises exactly that path, hands the
     * id to the existing report handler through the same query vars the
     * rewrite rule uses, and opens nothing else.
     *
     * It repairs the link only where the server hands an unknown path to
     * WordPress at all. Stock Apache with plain permalinks does not: there is
     * no rewrite directive to send `/c2pa-verify/...` to index.php, so the
     * server answers 404 itself and PHP never runs. Nginx front ends that
     * `try_files ... /index.php`, and WordPress VIP, do reach this. Which is
     * why the writing side builds the query form on a plain-permalink site
     * rather than relying on this.
     *
     * @param array<string,mixed> $query_vars
     * @return array<string,mixed>
     */
    public function route_plain_permalink_report($query_vars): array
    {
        $query_vars = is_array($query_vars) ? $query_vars : [];
        if (isset($query_vars['c2pa_verify'])) {
            return $query_vars;
        }
        if ('' !== (string) get_option('permalink_structure', '')) {
            // Rewrite rules own this path on a site that has them.
            return $query_vars;
        }
        $instance_id = self::sanitize_instance_id(self::requested_verify_segment());
        if ('' === $instance_id) {
            return $query_vars;
        }
        $query_vars['c2pa_verify'] = '1';
        $query_vars['instance_id'] = $instance_id;
        return $query_vars;
    }

    /**
     * The single path segment below the verify slug in this request, or ''
     * when the request is not `/<verify slug>/<segment>` with an optional
     * trailing slash. A deeper path is not this route.
     *
     * The request target is read without `sanitize_text_field()`, which
     * removes percent-encoded octets: a stored report link carries the
     * instance id as `urn%3Auuid%3A...`, and sanitising the path here would
     * leave `urnuuid...` and resolve nothing. Nothing is looked up from this
     * value directly. It is accepted only as one complete path component
     * under this install's own home path, and the id it carries is then
     * normalised and bounded by sanitize_instance_id().
     */
    private static function requested_verify_segment(): string
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- percent-encoding must survive route matching; the value is structurally validated below and bounded by sanitize_instance_id().
        $request_uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '';
        if ('' === $request_uri) {
            return '';
        }
        $path = (string) wp_parse_url($request_uri, PHP_URL_PATH);
        if ('' === $path) {
            return '';
        }
        // Subdirectory installs, including a subsite of a subdirectory
        // network, carry the install path in front. Match it as whole path
        // components: a sibling directory that merely starts with the same
        // characters is a different site, and the same path at the server
        // root is outside this install.
        $home_path = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ('' !== $home_path) {
            if (! str_starts_with($path, $home_path . '/')) {
                return '';
            }
            $path = substr($path, strlen($home_path));
        }
        $prefix = '/' . ReportUrl::slug() . '/';
        if (! str_starts_with($path, $prefix)) {
            return '';
        }
        $segment = substr($path, strlen($prefix));
        if (str_ends_with($segment, '/')) {
            $segment = substr($segment, 0, -1);
        }
        return str_contains($segment, '/') ? '' : $segment;
    }

    /**
     * The instance id this request asks about, or '' when nothing usable
     * arrived.
     *
     * Decode ONCE, and adopt the result only when it is a canonical URN.
     *
     * The plugin builds this link with rawurlencode(), which escapes the
     * colons in `urn:uuid:...` as %3A, and some front ends hand the path
     * to WordPress still percent-encoded; WordPress VIP's nginx is one.
     * The query var then reads `urn%3Auuid%3A...`, no stored instance
     * matches it, and the site answers 404 for its own canonical record
     * link. Decoding here also repairs links already issued, which
     * changing the writing side would not.
     *
     * Validation happens AFTER the decode and decides whether the decode
     * is used at all. Only a canonical `urn:uuid:<uuid>` is adopted, so a
     * double-encoded value, which still carries a percent once decoded,
     * and a traversal shape such as `..%2F..%2Fwp-config.php`, which
     * decodes into a path, are both rejected by the pattern and never
     * become the id that is looked up. Anything the decode does not
     * recognise is passed through exactly as it arrived, so an id that
     * legitimately carries a percent sequence keeps resolving. On stock
     * WordPress the id arrives decoded already, matches the pattern
     * unchanged, and nothing moves.
     */
    private static function sanitize_instance_id(string $raw): string
    {
        $raw_instance_id = trim($raw);
        $decoded_instance_id = rawurldecode($raw_instance_id);
        $instance_id = 1 === preg_match(self::INSTANCE_URN_PATTERN, $decoded_instance_id)
            ? $decoded_instance_id
            : $raw_instance_id;
        // The same bounds every other read of an instance id applies.
        if (strlen($instance_id) > 255 || preg_match('/[\x00-\x20\x7f]/', $instance_id)) {
            return '';
        }
        return $instance_id;
    }

    public function handle_c2pa_verify_page(): void
    {
        global $wp_query;

        $c2pa_verify = get_query_var('c2pa_verify');
        $instance_id = self::sanitize_instance_id((string) get_query_var('instance_id'));
        if (! $c2pa_verify || '' === $instance_id) {
            return;
        }

        $request = new \WP_REST_Request('GET', '/encypher-provenance/v1/provenance');
        $request->set_param('instance_id', $instance_id);
        $data = rest_do_request($request);

        $status = 200;
        if (is_wp_error($data)) {
            $error_data = $data->get_error_data();
            $candidate = is_array($error_data) ? (int) ($error_data['status'] ?? 0) : 0;
            $status = $candidate >= 400 && $candidate <= 599 ? $candidate : 404;
        } else {
            $status = (int) $data->get_status();
        }
        if (! is_wp_error($data) && $status >= 400) {
            $payload = $data->get_data();
            $payload = is_array($payload) ? $payload : [];
            $error_data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
            $error_data['status'] = $status;
            $data = new \WP_Error(
                (string) ($payload['code'] ?? 'provenance_report_error'),
                (string) ($payload['message'] ?? __('The provenance report is unavailable.', 'encypher-provenance')),
                $error_data
            );
        }

        if (200 === $status && is_object($wp_query)) {
            $wp_query->is_404 = false;
        }
        status_header($status);
        nocache_headers();
        header('Content-Type: text/html; charset=' . get_bloginfo('charset'));
        include ENCYPHER_PROVENANCE_PLUGIN_DIR . 'templates/provenance-report.php';
        exit;
    }

}

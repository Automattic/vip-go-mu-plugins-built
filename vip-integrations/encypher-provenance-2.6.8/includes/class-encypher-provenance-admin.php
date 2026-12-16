<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-encypher-logger.php';
if (! class_exists(ReportUrl::class, false)) {
    require_once __DIR__ . '/class-encypher-report-url.php';
}
require_once __DIR__ . '/class-encypher-connection-security.php';
if (! class_exists(Multisite::class, false)) {
    require_once __DIR__ . '/class-encypher-multisite.php';
}
require_once __DIR__ . '/class-encypher-signing-status.php';
require_once __DIR__ . '/class-encypher-environment-guard.php';
require_once __DIR__ . '/class-encypher-capabilities.php';
require_once __DIR__ . '/class-encypher-file-metadata.php';
require_once __DIR__ . '/class-encypher-watermark.php';
require_once __DIR__ . '/class-encypher-access.php';
require_once __DIR__ . '/class-encypher-account-projection.php';
require_once __DIR__ . '/class-encypher-reader-experience.php';
require_once __DIR__ . '/class-encypher-terms-notice.php';
require_once __DIR__ . '/class-encypher-support-diagnostics.php';
if (! class_exists(PublisherPublication::class, false)) {
    require_once __DIR__ . '/class-encypher-publisher-publication.php';
}
if (! class_exists(VipMediaDelivery::class, false)) {
    require_once __DIR__ . '/class-encypher-vip-media-delivery.php';
}
if (! class_exists(SignedDelivery::class, false)) {
    require_once __DIR__ . '/class-encypher-signed-delivery.php';
}
if (! class_exists(ContentStatus::class, false)) {
    require_once __DIR__ . '/class-encypher-content-status.php';
}
require_once __DIR__ . '/class-encypher-coverage-projection.php';

/**
 * Handles admin settings and editor integrations.
 */
class Admin
{

    private const LOCAL_COVERAGE_CACHE_KEY = 'encypher_provenance_local_coverage_v2';
    private const LOCAL_COVERAGE_CACHE_TTL = 120;

    /** Whether a query behind the coverage snapshot being built failed. */
    private bool $coverage_read_failed = false;

    /** One capture time for aggregate and bounded snapshot examples. */
    private ?int $coverage_as_of = null;

    private bool $coverage_force_refresh = false;

    public function register_hooks(): void
    {
        add_action('admin_menu', [$this, 'register_admin_menu']);
        add_action('admin_menu', [$this, 'register_secondary_admin_menu'], 12);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_init', [$this, 'add_privacy_policy_content']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_settings_page_assets']);
        add_action('admin_head', [$this, 'output_admin_menu_icon_css']);
        add_action('enqueue_block_editor_assets', [$this, 'enqueue_block_editor_assets']);
        add_action('add_meta_boxes', [$this, 'register_classic_meta_box'], 10, 2);
        add_action('save_post', [$this, 'save_classic_identity_profile'], 5, 2);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_classic_assets']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_deactivation_survey_assets']);
        add_action('admin_notices', [$this, 'render_offsite_notice']);
        add_action('admin_post_encypher_dismiss_offsite_notice', [$this, 'handle_dismiss_offsite_notice']);
        add_action('admin_post_encypher_cancel_media_scan', [$this, 'handle_cancel_media_scan']);
        add_action('admin_post_encypher_retry_registry', [$this, 'handle_retry_registry']);
        add_action('admin_post_encypher_disconnect', [$this, 'handle_disconnect']);
        add_action('admin_notices', [$this, 'render_registry_retry_notice']);
        add_action('admin_notices', [$this, 'render_signing_paused_notice']);
        // Native content-list provenance integration for the configured
        // content types: a single Provenance column, a status filter,
        // meaningful row actions, and a "Sign with Encypher" bulk action
        // backed by the durable signing queue. Replaces the removed
        // custom Content and Bulk Sign pages. The Media Library provenance UI
        // is owned solely by MediaLibraryUi.
        add_action('restrict_manage_posts', [$this, 'render_provenance_list_filter']);
        add_action('pre_get_posts', [$this, 'filter_list_by_provenance']);
        add_filter('posts_clauses', [$this, 'filter_coverage_clauses'], 10, 2);
        add_action('admin_notices', [$this, 'render_coverage_list_notice']);
        add_action('admin_post_encypher_coverage_refresh', [$this, 'handle_coverage_refresh']);
        add_filter('post_row_actions', [$this, 'add_provenance_row_action'], 10, 2);
        add_filter('page_row_actions', [$this, 'add_provenance_row_action'], 10, 2);
        add_action('admin_post_encypher_sign_single', [$this, 'handle_single_sign_action']);
        add_action('admin_notices', [$this, 'render_bulk_sign_notice']);
        add_action('added_post_meta', [$this, 'invalidate_local_coverage_for_meta'], 10, 4);
        add_action('updated_post_meta', [$this, 'invalidate_local_coverage_for_meta'], 10, 4);
        add_action('deleted_post_meta', [$this, 'invalidate_local_coverage_for_meta'], 10, 4);
        add_action('update_option_encypher_provenance_settings', [$this, 'clear_local_coverage_cache']);
        // Core fires the generic manage_posts_* / manage_pages_* list hooks
        // for every type and then the type's own manage_{type}_posts_* hooks,
        // so the column hooks are registered only under the type's own names,
        // and only for configured types. The hyphenated
        // bulk_actions-edit-{type} / handle_bulk_actions-edit-{type} hooks are
        // per type as well.
        $settings = get_option('encypher_provenance_settings', []);
        $configured_types = isset($settings['post_types']) && is_array($settings['post_types'])
            ? $settings['post_types']
            : ['post', 'page'];
        foreach (array_unique(array_map('sanitize_key', $configured_types)) as $post_type) {
            if ('' === $post_type) {
                continue;
            }
            add_filter("manage_{$post_type}_posts_columns", [$this, 'add_content_provenance_column']);
            add_action("manage_{$post_type}_posts_custom_column", [$this, 'render_content_provenance_column'], 10, 2);
            add_filter("bulk_actions-edit-{$post_type}", [$this, 'add_bulk_sign_action']);
            add_filter("handle_bulk_actions-edit-{$post_type}", [$this, 'handle_bulk_sign_action'], 10, 3);
        }
    }
    /**
     * Disconnect this site: drop the stored credential, the server capability
     * projection and the account projection, and mark the connection state
     * disconnected. Signed content and its local records are untouched; the
     * site can reconnect to the same workspace afterwards.
     */
    public function handle_disconnect(): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS)) {
            wp_die(esc_html__('You are not allowed to disconnect this site.', 'encypher-provenance'));
        }
        check_admin_referer('encypher_disconnect');
        if (self::managed_connection()) {
            wp_die(esc_html__('This connection is managed in VIP_ENCYPHER_PROVENANCE_CONFIG. Ask the site configuration owner to change it.', 'encypher-provenance'));
        }

        // The credential store owns the bearer material, the connection flags
        // and the account identity that came with them; this method only
        // drops the workspace facts that describe an organization this site
        // no longer belongs to.
        ConnectionSecurity::clear_credentials();

        $settings = get_option('encypher_provenance_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $settings['connection_last_checked_at'] = '';
        unset(
            $settings['organization_id'],
            $settings['organization_name'],
            $settings['connect_session_id'],
            $settings['tier'],
            $settings['plan_name'],
            $settings['add_ons'],
            $settings['features'],
            $settings['usage']
        );
        ConnectionSecurity::save_settings($settings);
        AccountProjection::clear();
        // The challenge proves the site for the organization it just left.
        if (class_exists(DomainProof::class)) {
            DomainProof::clear();
        }

        wp_safe_redirect(add_query_arg('encypher_disconnected', '1', admin_url('admin.php?page=encypher')));
        exit;
    }

    /**
     * Drop stored "no credential configured" signing errors once a credential
     * exists. They describe a state that no longer holds, and leaving them on
     * attachment screens reads as a fresh failure. Bounded per run; other
     * failures are untouched.
     *
     * @param int $limit Maximum records examined in one pass.
     * @return int Number of stale records removed.
     */
    public static function clear_no_credential_sign_errors(int $limit = 200): int
    {
        if (! class_exists('WP_Query') || ! self::site_is_connected()) {
            return 0;
        }
        if (! self::no_credential_failures_resolved()) {
            // No request can use the credential yet, so these failures are
            // still current.
            return 0;
        }
        $query = new \WP_Query([
            'post_type' => 'any',
            'post_status' => 'any',
            'posts_per_page' => max(1, min(500, $limit)),
            'fields' => 'ids',
            'no_found_rows' => true,
            'cache_results' => false,
            'update_post_meta_cache' => true,
            'update_post_term_cache' => false,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query, WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_meta_query -- bounded one-off cleanup after a successful connect.
            'meta_query' => [
                ['key' => '_encypher_last_sign_error', 'compare' => 'EXISTS'],
            ],
        ]);
        $cleared = 0;
        foreach ((array) $query->posts as $post_id) {
            $error = get_post_meta((int) $post_id, '_encypher_last_sign_error', true);
            $code = is_array($error) ? (string) ($error['code'] ?? '') : '';
            if (! class_exists(ErrorLog::class) || ! in_array($code, ErrorLog::NO_CREDENTIAL_CODES, true)) {
                continue;
            }
            delete_post_meta((int) $post_id, '_encypher_last_sign_error');
            $cleared++;
        }
        if ($cleared > 0) {
            self::flush_local_coverage_cache();
        }
        return $cleared;
    }


    /**
     * Cancel an active media scan and return to Setup & Health.
     */
    public function handle_cancel_media_scan(): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS)) {
            wp_die(esc_html__('You are not allowed to manage media scans.', 'encypher-provenance'));
        }
        check_admin_referer('encypher_cancel_media_scan');
        if (class_exists(MediaScan::class)) {
            MediaScan::cancel();
        }
        wp_safe_redirect(add_query_arg('encypher_scan_cancelled', '1', admin_url('admin.php?page=encypher')));
        exit;
    }

    /**
     * Retry a publisher-registry delivery through its canonical coordinator.
     */
    public function handle_retry_registry(): void
    {
        $post_id = isset($_GET['post_id']) ? absint(wp_unslash($_GET['post_id'])) : 0;
        if ($post_id < 1 || ! current_user_can('edit_post', $post_id)) {
            wp_die(esc_html__('You are not allowed to retry this registry delivery.', 'encypher-provenance'));
        }
        check_admin_referer('encypher_retry_registry_' . $post_id);

        $result = class_exists(PublisherPublication::class)
            ? PublisherPublication::retry($post_id, (int) get_current_user_id())
            : new \WP_Error('registry_unavailable', __('Registry delivery is unavailable.', 'encypher-provenance'));
        $status = is_wp_error($result) ? 'failed' : 'queued';
        $redirect = wp_get_referer();
        if (! is_string($redirect) || '' === $redirect) {
            $redirect = admin_url('edit.php');
        }
        wp_safe_redirect(add_query_arg('encypher_registry_retry', $status, $redirect));
        exit;
    }

    /**
     * Show bounded operator feedback after a registry retry action.
     */
    public function render_registry_retry_notice(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect outcome written by handle_retry_registry().
        $status = isset($_GET['encypher_registry_retry']) ? sanitize_key(wp_unslash($_GET['encypher_registry_retry'])) : '';
        if (! in_array($status, ['queued', 'failed'], true)) {
            return;
        }
        $class = 'queued' === $status ? 'notice notice-success is-dismissible' : 'notice notice-error is-dismissible';
        $message = 'queued' === $status
            ? __('Registry delivery retry queued.', 'encypher-provenance')
            : __('Registry delivery could not be retried. Review its delivery details and try again.', 'encypher-provenance');
        echo '<div class="' . esc_attr($class) . '"><p>' . esc_html($message) . '</p></div>';
    }

    /**
     * What a paused site still does and does not do, in one place so the
     * plugin-screen notice and the Settings control say the same thing.
     *
     * @return array{lead:string,details:array<int,string>}
     */
    public static function signing_paused_guidance(): array
    {
        return [
            'lead' => __('Signing is paused. This site is not signing new content, manually or automatically.', 'encypher-provenance'),
            'details' => [
                __('Existing signatures stay in place and readers can still verify them. Your connection and settings are unchanged.', 'encypher-provenance'),
                __('Work already waiting to be signed is kept, not discarded or counted as failed. Only eligible items resume when signing is turned back on; nothing published while paused is signed in bulk.', 'encypher-provenance'),
                __('A signing operation already in progress can still finish. Pausing does not cancel work already admitted or recall a request sent to Encypher.', 'encypher-provenance'),
                __('Pausing is not permission to publish held articles unsigned. If protected publishing is on, held articles stay held until you release them with the existing release control or turn signing back on.', 'encypher-provenance'),
            ],
        ];
    }

    /**
     * Tell a site manager, on every Encypher screen, that signing is paused
     * and where to resume it. The Settings screen carries the same guidance
     * beside the control itself.
     */
    public function render_signing_paused_notice(): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS)) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $screen_id = is_object($screen) ? (string) ($screen->id ?? '') : '';
        $notice_screens = [
            'toplevel_page_encypher',
            'encypher_page_encypher-advanced',
            'encypher_page_encypher-archive',
            'encypher_page_encypher-reader-experience',
        ];
        if (! in_array($screen_id, $notice_screens, true) || ! EnvironmentGuard::signing_paused()) {
            return;
        }
        $guidance = self::signing_paused_guidance();
        echo '<div class="notice notice-warning encypher-signing-paused-notice" role="status"><p><strong>' . esc_html($guidance['lead']) . '</strong> ';
        echo '<a href="' . esc_url(admin_url('admin.php?page=encypher-settings')) . '">' . esc_html__('Resume signing in Settings', 'encypher-provenance') . '</a></p><ul>';
        foreach ($guidance['details'] as $detail) {
            echo '<li>' . esc_html($detail) . '</li>';
        }
        echo '</ul></div>';
    }

    public function output_admin_menu_icon_css(): void
    {
        echo '<style>';
        echo '#adminmenu #toplevel_page_encypher .wp-menu-image img{width:20px;height:20px;max-width:20px;max-height:20px;padding:7px 0;box-sizing:content-box;filter:brightness(0) invert(.65);}';
        echo '#adminmenu #toplevel_page_encypher:hover .wp-menu-image img{filter:brightness(0) invert(1);}';
        echo '#adminmenu .wp-has-current-submenu#toplevel_page_encypher .wp-menu-image img{filter:brightness(0) invert(1);}';
        echo '</style>';
    }

    /**
     * Register the first half of the Encypher menu: the top-level entry,
     * Status and Settings.
     *
     * WordPress orders a submenu by registration, and its $position argument
     * is an array index that silently appends whenever it exceeds the current
     * item count, so ordering is done with hook priorities instead. Reader
     * experience registers itself on admin_menu priority 11, between this
     * method and register_secondary_admin_menu() on priority 12, giving one
     * order everywhere: Status, Settings, Reader experience, Advanced,
     * Newsroom.
     */
    public function register_admin_menu(): void
    {
        $icon_svg = ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-mark-navy.svg';

        add_menu_page(
            __('Encypher', 'encypher-provenance'),
            __('Encypher', 'encypher-provenance'),
            Access::MANAGE_SETTINGS,
            'encypher',
            [$this, 'render_settings_page'],
            $icon_svg,
            30
        );
        add_submenu_page(
            'encypher',
            __('Status', 'encypher-provenance'),
            __('Status', 'encypher-provenance'),
            Access::MANAGE_SETTINGS,
            'encypher',
            [$this, 'render_settings_page']
        );
        add_submenu_page(
            'encypher',
            __('Settings', 'encypher-provenance'),
            __('Settings', 'encypher-provenance'),
            Access::MANAGE_SETTINGS,
            'encypher-settings',
            [$this, 'render_everyday_settings_page']
        );
    }

    /**
     * Register the screens that follow Reader experience: Advanced, then
     * Archive signing.
     *
     * Archive signing is always listed for a site manager. An account that
     * does not include it sees the screen explain how to get it, which is
     * more use than a menu entry that silently disappears.
     */
    public function register_secondary_admin_menu(): void
    {
        add_submenu_page(
            'encypher',
            __('Advanced', 'encypher-provenance'),
            __('Advanced', 'encypher-provenance'),
            Access::MANAGE_SETTINGS,
            'encypher-advanced',
            [$this, 'render_advanced_page']
        );
        add_submenu_page(
            'encypher',
            __('Archive signing', 'encypher-provenance'),
            __('Archive signing', 'encypher-provenance'),
            Access::MANAGE_SETTINGS,
            'encypher-archive',
            [$this, 'render_archive_page']
        );
    }


    /**
     * Archive signing: scope, estimate, pace, and one resumable run.
     *
     * Everything shown comes from the server's own figures and the run's own
     * record. The screen invents no price, no allowance, and no pace.
     */
    public function render_archive_page(): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS)) {
            wp_die(esc_html__('You cannot open archive signing on this site.', 'encypher-provenance'));
        }
        $settings = get_option('encypher_provenance_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $connected = '' !== trim((string) ($settings['api_key'] ?? ''));
        $entitlements_known = [] !== Capabilities::snapshot();
        $allowed = ArchiveSigning::available();
        $program = AccountProjection::publisher_program();
        $offers = AccountProjection::offers();
        $access = AccountProjection::control_access(
            Capabilities::BULK_OPERATIONS,
            $allowed,
            $program,
            $entitlements_known,
            $connected,
            $offers
        );
        $accelerated_held = Capabilities::allows(Capabilities::ACCELERATED_ARCHIVE);
        $accelerated_access = AccountProjection::control_access(
            Capabilities::ACCELERATED_ARCHIVE,
            $accelerated_held,
            $program,
            $entitlements_known,
            $connected,
            $offers
        );
        $run = ArchiveSigning::current_run();
        $progress = ArchiveSigning::progress($run);
        $history = ArchiveSigning::history();
        $failures = ArchiveSigning::failures();
        $archive_usage = AccountProjection::archive_usage();
        $post_types = self::archive_post_type_choices();
        $categories = $allowed ? self::archive_category_choices() : [];
        $scope = is_array($run['scope'] ?? null) ? $run['scope'] : [
            'mode' => 'all',
            'from' => '',
            'to' => '',
            'post_types' => ArchiveSigning::default_post_types(),
            'categories' => [],
            'include_images' => false,
        ];
        $estimate = ($allowed && null === $run) ? ArchiveSigning::estimate($scope) : [];
        // The pass card reads the estimate: the size it recommends is the one
        // this publisher's own selection needs.
        $accelerated_pass = ArchiveSigning::pass_card($accelerated_access, $accelerated_held, $estimate);
        include dirname(__DIR__) . '/admin/partials/archive-signing-page.php';
    }

    /**
     * Post types a publisher may put in an archive scope: the ones this site
     * signs, named as WordPress names them.
     *
     * @return array<string,string>
     */
    private static function archive_post_type_choices(): array
    {
        $choices = [];
        foreach (ArchiveSigning::default_post_types() as $post_type) {
            $object = function_exists('get_post_type_object') ? get_post_type_object($post_type) : null;
            $choices[$post_type] = is_object($object) && isset($object->labels->name)
                ? (string) $object->labels->name
                : $post_type;
        }
        return $choices;
    }

    /**
     * The site's categories, bounded. A site with thousands of them gets the
     * busiest hundred rather than a list nobody can read.
     *
     * @return array<int,string>
     */
    private static function archive_category_choices(): array
    {
        if (! function_exists('get_terms')) {
            return [];
        }
        $terms = get_terms([
            'taxonomy' => 'category',
            'hide_empty' => true,
            'orderby' => 'count',
            'order' => 'DESC',
            'number' => 100,
        ]);
        $choices = [];
        foreach (is_array($terms) ? $terms : [] as $term) {
            if (is_object($term) && isset($term->term_id, $term->name)) {
                $choices[(int) $term->term_id] = (string) $term->name;
            }
        }
        asort($choices);
        return $choices;
    }

    public function render_offsite_notice(): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS) || ! class_exists(OffsiteNotices::class)) {
            return;
        }
        $notices = OffsiteNotices::all();
        if ([] === $notices) {
            return;
        }
        $notice = $notices[0];
        $dismiss_url = wp_nonce_url(
            add_query_arg(['action' => 'encypher_dismiss_offsite_notice', 'domain' => $notice['domain']], admin_url('admin-post.php')),
            'encypher_dismiss_offsite_notice:' . $notice['domain']
        );
        echo '<div class="notice notice-info"><p><strong>' . esc_html__('Signed content observed off-site', 'encypher-provenance') . '</strong><br>';
        $observation_count = (int) $notice['count'];
        $observation_label = sprintf(
            /* translators: %s: observation count. */
            _n('%s observation', '%s observations', $observation_count, 'encypher-provenance'),
            number_format_i18n($observation_count)
        );
        printf(
            /* translators: 1: observed domain, 2: localized observation count. */
            esc_html__('Encypher observed content carrying this site\'s signing identity on %1$s (%2$s). This is an attribution signal, not a finding of infringement.', 'encypher-provenance'),
            esc_html((string) $notice['domain']),
            esc_html($observation_label)
        );
        if ('' !== (string) $notice['analytics_url']) {
            echo ' <a href="' . esc_url((string) $notice['analytics_url']) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Review analytics', 'encypher-provenance') . '</a>.';
        }
        echo ' <a href="' . esc_url($dismiss_url) . '">' . esc_html__('Dismiss', 'encypher-provenance') . '</a></p></div>';
    }

    public function handle_dismiss_offsite_notice(): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS)) {
            wp_die(esc_html__('You cannot dismiss this notice.', 'encypher-provenance'));
        }
        $domain = isset($_GET['domain']) ? sanitize_text_field(wp_unslash($_GET['domain'])) : '';
        check_admin_referer('encypher_dismiss_offsite_notice:' . $domain);
        if (class_exists(OffsiteNotices::class)) {
            OffsiteNotices::dismiss($domain);
        }
        wp_safe_redirect(wp_get_referer() ?: admin_url());
        exit;
    }

    public function register_settings(): void
    {
        $settings_args = [
            'type' => 'array',
            'sanitize_callback' => [$this, 'sanitize_settings'],
            'default' => [
                'api_base_url' => 'https://api.encypher.com/api/v1',
                'api_key' => '',
                'connect_session_id' => '',
                'auto_verify' => true,
                'connection_last_status' => 'unknown',
                'connection_last_checked_at' => '',
                'auto_mark_on_publish' => true,
                'auto_mark_on_update' => true,
                'protected_publish_enabled' => false,
                'allow_non_production_signing' => false,
                'protected_publish_roles' => [],
                'protected_publish_terms' => [],
                'signing_mode' => 'managed',
                'signing_profile_id' => '',
                'organization_id' => '',
                'organization_name' => '',
                'post_types' => ['post', 'page'],

                'local_hashing' => true,
                'allow_full_asset_upload' => false,
                'auto_sign_images' => true,
                Watermark::SETTING => false,
                FileMetadata::SETTING => true,
                'media_badges' => true,
                'ai_disclosure_label' => true,
                'registry_projection_enabled' => true,
                'reporting_enabled' => true,
            ],
        ];
        foreach (['encypher_provenance_settings_group', 'encypher_provenance_signing_settings_group'] as $group) {
            register_setting($group, 'encypher_provenance_settings', $settings_args);
        }
        // Only the everyday Settings form owns this option. Background
        // connection/usage writes and other forms cannot overwrite it.
        register_setting('encypher_provenance_signing_settings_group', EnvironmentGuard::SIGNING_ENABLED_OPTION, [
            'type' => 'boolean',
            'sanitize_callback' => static fn($value): bool => in_array($value, [true, 1, '1'], true),
            'default' => true,
        ]);
        // Public reader media checks are off until an administrator ticks
        // them on this form. A submission without the field keeps the stored
        // choice; nothing else in the plugin writes this option.
        register_setting('encypher_provenance_signing_settings_group', EnvironmentGuard::PUBLIC_MEDIA_CHECKS_OPTION, [
            'type' => 'boolean',
            'sanitize_callback' => [EnvironmentGuard::class, 'sanitize_public_media_checks'],
            'default' => false,
        ]);
        // The Encypher screens hand-render the WordPress-local controls.
        // Account identity, plan, Publisher Program state, capability and
        // usage values are server projections, not locally editable settings,
        // and a value the server does not send is not invented here.
        //
        // Retired defaults: connect_email, tier, manifest_mode, ecc,
        // embed_c2pa, legacy_safe, distribution_target, index_for_attribution,
        // expires_at, license_type, license_url, error_webhook_url and
        // error_webhook_threshold. Signing still reads any stored value for
        // the request-builder keys, so existing installations keep their
        // behavior; sanitize_settings() preserves every omitted stored key.
    }

    /**
     * Normalizes an API base URL to always end with /api/v1 (no trailing slash).
     * Accepts both https://api.encypher.com/ and https://api.encypher.com/api/v1.
     */
    private static function normalize_api_base_url(string $url): string
    {
        return ConnectionSecurity::normalize_api_base_url($url);
    }

    public function sanitize_settings($settings): array
    {
        if (! is_array($settings)) {
            $current = get_option('encypher_provenance_settings', []);
            return is_array($current) ? $current : [];
        }
        if (ConnectionSecurity::is_internal_write()) {
            // Not a screen submission. This method exists to merge a partial
            // form over the stored option, which for an array the plugin
            // assembled would drop the fields the caller set and restore the
            // ones it removed. A network attachment would lose the reconnect
            // state it just wrote, and a disconnect would be rebuilt into a
            // live connection. The credential lift-out still runs after this.
            return $settings;
        }
        $current = get_option('encypher_provenance_settings', []);
        if (! is_array($current)) {
            $current = [];
        }
        $current = ConnectionSecurity::secure_settings($current);
        if (self::managed_connection()) {
            unset($settings['api_key'], $settings['api_base_url'], $settings['organization_id']);
        }

        // Start with the stored option so controls moved to the Encypher
        // dashboard, install/claim state, and keys introduced by newer plugin
        // versions survive every reduced cockpit save unchanged.
        $sanitized = $current;
        $api_base_url_changed = false;
        $api_key_changed = false;
        $settings_valid = true;

        // Each Encypher screen posts the same option, so an omitted checkbox
        // on one screen must never clear a checkbox that lives on another.
        // The submitted screen marker names exactly which fields this save
        // owns; every other stored key is preserved untouched. Reader-output
        // keys belong to the Reader experience screen and its own handler.
        $screen = isset($settings['_encypher_screen'])
            ? sanitize_key((string) $settings['_encypher_screen'])
            : '';
        $is_settings_save = 'settings' === $screen;
        $is_advanced_save = 'advanced' === $screen;
        $is_reader_save = 'reader' === $screen;
        $is_behavior_save = $is_settings_save || $is_advanced_save;

        if (array_key_exists('api_base_url', $settings)) {
            $previous_api_base_url = self::normalize_api_base_url(
                (string) ($current['api_base_url'] ?? 'https://api.encypher.com/api/v1')
            );
            $api_base_url = self::normalize_api_base_url(
                esc_url_raw(trim((string) $settings['api_base_url']))
            );
            if ('' === $api_base_url) {
                $api_base_url = 'https://api.encypher.com/api/v1';
            }

            if (ConnectionSecurity::configuration_url_allowed($api_base_url)) {
                $sanitized['api_base_url'] = $api_base_url;
                $api_base_url_changed = ConnectionSecurity::origin($api_base_url)
                    !== ConnectionSecurity::origin($previous_api_base_url);
            } else {
                add_settings_error(
                    'encypher_provenance_settings',
                    'api_base_url_unsafe',
                    __('API Base URL rejected. Production connections use api.encypher.com; a development origin requires the explicit wp-config control and a network administrator.', 'encypher-provenance'),
                    'error'
                );
                $settings_valid = false;
                $sanitized['api_base_url'] = isset($current['api_base_url'])
                    ? (string) $current['api_base_url']
                    : ConnectionSecurity::DEFAULT_API_BASE;
            }
        }

        // The credential input is deliberately blank on every render. A blank
        // value keeps the stored key only while the API origin stays unchanged.
        // If a caller changes api_base_url without re-entering the key, clear
        // the hidden credential so a settings-only user cannot redirect the
        // stored bearer token to a new endpoint.
        $submitted_api_key = array_key_exists('api_key', $settings)
            ? sanitize_text_field((string) $settings['api_key'])
            : null;
        if (is_string($submitted_api_key) && '' !== $submitted_api_key && $settings_valid) {
            $current_api_key = (string) ($current['api_key'] ?? '');
            $api_key_changed = '' === $current_api_key
                || ! hash_equals($current_api_key, $submitted_api_key);
            $sanitized = ConnectionSecurity::bind(
                $sanitized,
                (string) ($sanitized['api_base_url'] ?? ConnectionSecurity::DEFAULT_API_BASE),
                $submitted_api_key,
                ['credential_class' => 'general']
            );
        } elseif (is_string($submitted_api_key) && '' !== $submitted_api_key) {
            // Reject an invalid endpoint/key submission as one tuple. Never
            // attach its credential to the previous endpoint.
            $sanitized = $current;
        } elseif ($api_base_url_changed && ! empty($current['api_key'])) {
            $sanitized = ConnectionSecurity::clear($sanitized);
            add_settings_error(
                'encypher_provenance_settings',
                'api_key_reentry_required',
                __('The prior API credential was cleared because the endpoint origin changed. Enter a credential issued for the new origin to reconnect.', 'encypher-provenance'),
                'warning'
            );
        } elseif (array_key_exists('api_key', $settings) && ! array_key_exists('api_key', $sanitized)) {
            $sanitized = ConnectionSecurity::clear($sanitized);
        }
        if (
            $api_key_changed
            || $api_base_url_changed
            || '' === trim((string) ($sanitized['api_key'] ?? ''))
        ) {
            Capabilities::clear();
        }

        if ($is_settings_save) {
            foreach (['auto_mark_on_publish', 'auto_mark_on_update', 'auto_sign_images', 'allow_full_asset_upload', 'allow_upload_scan'] as $checkbox) {
                $sanitized[$checkbox] = isset($settings[$checkbox]) && (bool) $settings[$checkbox];
            }
            // A hidden control owns no submission. Preserve its saved choice
            // until at least one media type is entitled and the control is
            // shown. Runtime still requires the separate consent record.
            if ([] !== Watermark::entitled_types()) {
                $sanitized[Watermark::SETTING] = isset($settings[Watermark::SETTING])
                    && (bool) $settings[Watermark::SETTING];
            }
            foreach (['enable_trustmark', 'enable_audio_watermark', 'enable_video_watermark', 'enable_image_watermark'] as $legacy_watermark_key) {
                unset($sanitized[$legacy_watermark_key]);
            }
            // The control is disabled while the account lacks the entitlement,
            // and a disabled box is never submitted: keep the saved choice
            // rather than read its absence as "off".
            if (FileMetadata::entitled(is_array($current ?? null) ? $current : [])) {
                $sanitized[FileMetadata::SETTING] = isset($settings[FileMetadata::SETTING]) && (bool) $settings[FileMetadata::SETTING];
            }

            // D4: holding publication until signing succeeds is a local
            // choice a site administrator can always make or unmake. It needs
            // no server grant.
            $sanitized['protected_publish_enabled'] = isset($settings['protected_publish_enabled'])
                && (bool) $settings['protected_publish_enabled'];

            $post_types = isset($settings['post_types']) && is_array($settings['post_types'])
                ? array_values(array_unique(array_filter(array_map('sanitize_key', $settings['post_types']))))
                : [];
            $public_post_types = function_exists('get_post_types')
                ? get_post_types(['public' => true], 'names')
                : [];
            if (is_array($public_post_types) && ! empty($public_post_types)) {
                $post_types = array_values(array_intersect($post_types, array_map('sanitize_key', $public_post_types)));
            }
            $sanitized['post_types'] = $post_types;

            // Who and what protected publishing covers is rendered under it
            // on this screen, so this save owns it.
            $roles = isset($settings['protected_publish_roles']) && is_array($settings['protected_publish_roles'])
                ? array_values(array_unique(array_filter(array_map('sanitize_key', $settings['protected_publish_roles']))))
                : [];
            if (function_exists('wp_roles')) {
                $role_registry = wp_roles();
                $known_roles = is_object($role_registry) && isset($role_registry->roles) && is_array($role_registry->roles)
                    ? array_keys($role_registry->roles)
                    : [];
                $roles = array_values(array_intersect($roles, array_map('sanitize_key', $known_roles)));
            }
            $sanitized['protected_publish_roles'] = $roles;

            $term_policy = [];
            $term_lines = isset($settings['protected_publish_terms_input'])
                ? preg_split('/\R/', sanitize_textarea_field((string) $settings['protected_publish_terms_input']))
                : [];
            foreach (is_array($term_lines) ? $term_lines : [] as $line) {
                [$taxonomy, $slugs] = array_pad(explode(':', (string) $line, 2), 2, '');
                $taxonomy = sanitize_key($taxonomy);
                $values = array_values(array_unique(array_filter(array_map(
                    'sanitize_title',
                    array_map('trim', explode(',', $slugs))
                ))));
                if ('' !== $taxonomy && taxonomy_exists($taxonomy) && ! empty($values)) {
                    $term_policy[$taxonomy] = $values;
                }
            }
            $sanitized['protected_publish_terms'] = $term_policy;
        }
        if ($is_advanced_save) {
            foreach (['reporting_enabled', 'vip_original_only_enabled', 'allow_non_production_signing', 'delete_data_on_uninstall', 'registry_projection_enabled', 'resign_on_render_drift'] as $checkbox) {
                $sanitized[$checkbox] = isset($settings[$checkbox]) && (bool) $settings[$checkbox];
            }

            // Comma lists of shortcode tags and block names the publisher
            // says are stable enough to sign. Anything that is not a tag or a
            // block name is dropped rather than stored and silently ignored.
            foreach (
                [
                    'signable_shortcodes' => '/\A[A-Za-z0-9_\-]+\z/',
                    'signable_blocks' => '/\A[a-z0-9][a-z0-9\-]*\/[a-z0-9][a-z0-9\-]*\z/',
                ] as $list_key => $pattern
            ) {
                if (! array_key_exists($list_key, $settings)) {
                    continue;
                }
                $names = [];
                foreach (explode(',', (string) $settings[$list_key]) as $name) {
                    $name = trim(sanitize_text_field($name));
                    if ('' !== $name && 1 === preg_match($pattern, $name)) {
                        $names[$name] = true;
                    }
                }
                $sanitized[$list_key] = implode(', ', array_keys($names));
            }

            // Local hashing is standard account functionality, but the current
            // organization-bound projection must still authorize its use. Do
            // not erase the operator's saved transport choice during a
            // transient projection outage; runtime keeps it inactive.
            if (Capabilities::allows(Capabilities::LOCAL_HASH_SIGNING)) {
                $sanitized['local_hashing'] = isset($settings['local_hashing']) && (bool) $settings['local_hashing'];
            }

            if (
                array_key_exists('wordpress_ai_enabled', $settings)
                || ! empty($current['wordpress_ai_enabled'])
            ) {
                $sanitized['wordpress_ai_enabled'] = isset($settings['wordpress_ai_enabled'])
                    && (bool) $settings['wordpress_ai_enabled'];
            }
        }

        // The Reader experience screen owns the reader-output keys. Its own
        // handler has already decided each value against the white-label
        // grant; this is the option-write chokepoint, so the values are still
        // coerced to the stored shape here.
        if ($is_reader_save) {
            foreach (['media_badges', 'ai_disclosure_label', 'show_badge', 'powered_by_encypher'] as $checkbox) {
                if (array_key_exists($checkbox, $settings)) {
                    $sanitized[$checkbox] = (bool) $settings[$checkbox];
                }
            }
            if (array_key_exists('badge_position', $settings)) {
                $position = sanitize_key((string) $settings['badge_position']);
                if (in_array($position, ReaderExperience::BADGE_POSITIONS, true)) {
                    $sanitized['badge_position'] = $position;
                }
            }
            if (array_key_exists('ai_label_placement', $settings)) {
                $placement = sanitize_key((string) $settings['ai_label_placement']);
                if (in_array($placement, Frontend::AI_LABEL_PLACEMENTS, true)) {
                    $sanitized['ai_label_placement'] = $placement;
                }
            }
            if (array_key_exists('brand_logo_id', $settings)) {
                $sanitized['brand_logo_id'] = max(0, (int) $settings['brand_logo_id']);
            }
        }

        // This legacy policy control is no longer rendered, but explicitly
        // submitted values are still validated for backwards-compatible
        // imports. When omitted, its stored value is preserved like every
        // other hidden option.
        if (array_key_exists('digital_source_type', $settings)) {
            $digital_source_type = sanitize_text_field(trim((string) $settings['digital_source_type']));
            $sanitized['digital_source_type'] = ('' === $digital_source_type
                || isset(self::DIGITAL_SOURCE_TYPES[$digital_source_type]))
                ? $digital_source_type
                : '';
        } elseif (! array_key_exists('digital_source_type', $sanitized)) {
            $sanitized['digital_source_type'] = '';
        }

        if ($is_behavior_save && $settings_valid) {
            add_settings_error(
                'encypher_provenance_settings',
                'encypher_settings_saved',
                __('Settings saved.', 'encypher-provenance'),
                'success'
            );
        }

        return $sanitized;
    }




    /**
     * Return the five newest local failures in the compact cockpit shape.
     *
     * ErrorLog is already a bounded local ring buffer. This additional limit
     * keeps the settings page diagnostic, not a replacement log viewer. Every
     * string is normalized before the template performs output escaping, and
     * likely credentials are redacted from old records written before current
     * sanitization existed.
     *
     * @param int $limit Requested row count, clamped to the bounded error log.
     * @return array<int,array<string,mixed>>
     */
    public function get_recent_failures(int $limit = 5): array
    {
        if (! class_exists(ErrorLog::class)) {
            return [];
        }

        $limit = max(1, min(ErrorLog::MAX_ENTRIES, $limit));
        $raw = array_slice(ErrorLog::get_raw_log(), 0, ErrorLog::MAX_ENTRIES);
        $records = [];
        $connected = self::site_is_connected();
        $no_credential_resolved = $connected && self::no_credential_failures_resolved();
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $entry_code = sanitize_key((string) ($entry['error_code'] ?? ''));
            if (ErrorLog::CONNECT_EXPIRED_CODE === $entry_code) {
                // An expired connection code is not a failure; an entry an
                // earlier build logged is not shown as one.
                continue;
            }
            if ((int) ($entry['post_id'] ?? 0) > 0
                && (! $connected
                    || ($no_credential_resolved && in_array($entry_code, ErrorLog::NO_CREDENTIAL_CODES, true)))
            ) {
                // Earlier builds logged a signing attempt on a site with no
                // credential. While the site is not connected every such
                // attempt fails, and the editor already said the article
                // publishes unsigned, so none is offered a Retry. Once a
                // request can use the credential, a no-credential entry
                // describes a state that no longer holds; archive signing
                // covers those articles. A stored key that no request can use
                // yet (a pending network reconnect) leaves it current.
                continue;
            }
            if (ErrorLog::is_wait_code($entry_code)) {
                // A wait is not a failure (D14/D15). Entries logged as one by
                // an earlier build stay out of Action-required recovery.
                continue;
            }
            $timestamp = isset($entry['timestamp']) ? (string) $entry['timestamp'] : '';
            $sort_time = strtotime($timestamp);
            $entry['_timestamp_sort'] = false === $sort_time ? 0 : $sort_time;
            $records[] = $entry;
        }
        usort($records, static function (array $left, array $right): int {
            return (int) $right['_timestamp_sort'] <=> (int) $left['_timestamp_sort'];
        });

        $grouped_records = [];
        $group_indexes = [];
        foreach ($records as $entry) {
            $error_code = sanitize_key((string) ($entry['error_code'] ?? ''));
            $root_cause = '' !== $error_code
                ? $error_code
                : self::safe_failure_text((string) ($entry['error_message'] ?? ''), 160);
            $group_key = implode('|', [
                (string) ((int) ($entry['post_id'] ?? 0)),
                sanitize_key((string) ($entry['context'] ?? '')),
                $root_cause,
            ]);
            if (isset($group_indexes[$group_key])) {
                $grouped_records[$group_indexes[$group_key]]['_occurrences']++;
                continue;
            }
            $entry['_occurrences'] = 1;
            $group_indexes[$group_key] = count($grouped_records);
            $grouped_records[] = $entry;
        }

        $recent = [];
        foreach ($grouped_records as $entry) {
            $post_id = max(0, (int) ($entry['post_id'] ?? 0));
            $context = sanitize_key((string) ($entry['context'] ?? ''));
            $operation_labels = [
                'auto_sign' => __('Auto sign', 'encypher-provenance'),
                'manual_sign' => __('Manual sign', 'encypher-provenance'),
                'standalone_media' => __('Media sign', 'encypher-provenance'),
                'rich_media' => __('Post media sign', 'encypher-provenance'),
                // The unchanged-text pass that signs media a published article
                // references but has not signed yet.
                'post_media' => __('Post media sign', 'encypher-provenance'),
                'batch_sign' => __('Batch media sign', 'encypher-provenance'),
                'protected_publish' => __('Protected publish', 'encypher-provenance'),
                'queue' => __('Signing queue', 'encypher-provenance'),
                'queue_expiration' => __('Queue expiration', 'encypher-provenance'),
                'public_delivery_purge' => __('VIP cache purge', 'encypher-provenance'),
                'verify' => __('Verify', 'encypher-provenance'),
                'connection' => __('Connection', 'encypher-provenance'),
                'oauth' => __('Connection approval', 'encypher-provenance'),
            ];
            if (! isset($operation_labels[$context])) {
                $context = 'other';
            }

            $title = self::safe_failure_text((string) ($entry['post_title'] ?? ''), 100);
            if ('' === $title && $post_id > 0 && function_exists('get_the_title')) {
                $title = self::safe_failure_text((string) get_the_title($post_id), 100);
            }
            if ('' === $title && $post_id > 0) {
                /* translators: %d: WordPress content ID. */
                $title = sprintf(__('Content #%d', 'encypher-provenance'), $post_id);
            } elseif ('' === $title) {
                $title = __('Site connection', 'encypher-provenance');
            }

            $post_type = isset($entry['post_type']) ? sanitize_key((string) $entry['post_type']) : '';
            if ('' === $post_type && $post_id > 0 && function_exists('get_post_type')) {
                $post_type = sanitize_key((string) get_post_type($post_id));
            }
            $type_label = $post_id > 0 ? __('Content', 'encypher-provenance') : __('Site', 'encypher-provenance');
            if ('' !== $post_type && function_exists('get_post_type_object')) {
                $type_object = get_post_type_object($post_type);
                if ($type_object && isset($type_object->labels->singular_name)) {
                    $type_label = self::safe_failure_text((string) $type_object->labels->singular_name, 40);
                }
            } elseif ('' !== $post_type) {
                $type_label = self::safe_failure_text(ucwords(str_replace(['-', '_'], ' ', $post_type)), 40);
            }

            $technical_reason = self::safe_failure_text((string) ($entry['error_message'] ?? $entry['error_code'] ?? ''), 160);
            if ('' === $technical_reason) {
                $technical_reason = __('The operation did not complete.', 'encypher-provenance');
            }
            $error_code = sanitize_key((string) ($entry['error_code'] ?? ''));
            // The plugin decided whether another attempt could work when it
            // recorded the failure. A record made before anything carried that
            // decision says nothing, and is read as retryable, which is what
            // every surface did then.
            $classified_retryable = isset($entry['retryable']) ? (bool) $entry['retryable'] : null;
            $resolution = self::failure_resolution(
                null === $classified_retryable
                    ? ['code' => $error_code]
                    : ['code' => $error_code, 'retryable' => $classified_retryable]
            );
            $reason = self::failure_guidance($context, $resolution);

            $timestamp_value = (int) ($entry['_timestamp_sort'] ?? 0);
            $timestamp_iso = $timestamp_value > 0 ? gmdate('Y-m-d\TH:i:s\Z', $timestamp_value) : '';
            $timestamp_display = self::format_timestamp($timestamp_value);

            $post = $post_id > 0 && function_exists('get_post') ? get_post($post_id) : null;
            $target_exists = $post_id > 0
                && (! function_exists('get_post') || ($post && 'trash' !== ($post->post_status ?? '')));
            if ($target_exists && 'attachment' === $post_type && class_exists(AttachmentStatus::class)) {
                $attachment_status = AttachmentStatus::resolve($post_id);
                $details = [
                    'display_state' => (string) ($attachment_status['status'] ?? 'needs_attention'),
                    'assurance_state' => 'unknown',
                ];
            } else {
                $details = $target_exists
                    ? self::canonical_details_for_post($post_id)
                    : ['display_state' => 'needs_attention', 'assurance_state' => 'unknown'];
            }
            $last_signed_raw = $post_id > 0
                ? get_post_meta($post_id, '_encypher_provenance_last_signed', true)
                : '';
            $last_signed_time = is_numeric($last_signed_raw)
                ? (int) $last_signed_raw
                : strtotime((string) $last_signed_raw);
            $raw_provenance = $post_id > 0
                ? (string) get_post_meta($post_id, '_encypher_provenance_status', true)
                : '';
            $signed_after_failure = $target_exists
                && in_array($raw_provenance, ['c2pa_protected', 'signed', 'c2pa_verified', 'verified'], true)
                && 'failed' !== (string) $details['assurance_state']
                && false !== $last_signed_time
                && (int) $last_signed_time > $timestamp_value;
            $terminal_success = $target_exists
                && (
                    (
                        in_array((string) $details['display_state'], ['signed', 'verified'], true)
                        && 'failed' !== (string) $details['assurance_state']
                    )
                    || $signed_after_failure
                );
            // A retry dispatch is still signing. Only a confirmed canonical
            // terminal success, including a later signed timestamp, resolves
            // a historical signing failure.
            $active = $post_id > 0 ? ($target_exists && ! $terminal_success) : true;

            // One resolver decides both the sentence above and whether this
            // row may offer a Retry at all, so recovery never offers an
            // attempt the plugin already knows will be refused.
            $retryable = $active
                && $post_id > 0
                && $resolution['retryable']
                && in_array($context, ['auto_sign', 'manual_sign', 'standalone_media', 'rich_media', 'post_media', 'batch_sign', 'protected_publish', 'queue', 'queue_expiration'], true);
            if ($active && $post_id > 0 && 'public_delivery_purge' === $context) {
                $action_type = 'retry_purge';
                $action_label = __('Retry public delivery', 'encypher-provenance');
                $action_url = function_exists('rest_url')
                    ? rest_url('encypher-provenance/v1/media-purge')
                    : '/wp-json/encypher-provenance/v1/media-purge';
            } elseif ($retryable) {
                $action_type = 'retry';
                $action_label = __('Retry signing', 'encypher-provenance');
                $action_url = function_exists('rest_url')
                    ? rest_url('encypher-provenance/v1/retry')
                    : '/wp-json/encypher-provenance/v1/retry';
            } elseif ($target_exists && ! $terminal_success) {
                $action_type = 'review';
                $action_label = __('Review content', 'encypher-provenance');
                $action_url = function_exists('get_edit_post_link') ? (string) get_edit_post_link($post_id, 'raw') : '';
                if ('' === $action_url) {
                    $action_url = admin_url('post.php?post=' . $post_id . '&action=edit');
                }
            } elseif ($post_id > 0) {
                $action_type = $terminal_success ? 'resolved' : 'unavailable';
                $action_label = '';
                $action_url = '';
            } else {
                $action_type = 'check_connection';
                $action_label = __('Check connection', 'encypher-provenance');
                $action_url = admin_url('admin.php?page=encypher#encypher-health-title');
            }

            // Signing for this item is owed, not broken: its own job is
            // waiting, or the whole site is waiting for its account link.
            // The wait replaces both the retry and the sentence that told a
            // publisher to press it (D14/D15).
            $waiting_label = ($active && $post_id > 0 && in_array($action_type, ['retry', 'retry_purge'], true))
                ? self::signing_wait_sentence($post_id)
                : '';
            if ('' !== $waiting_label) {
                $action_type = 'waiting';
                $action_label = '';
                $action_url = '';
                $reason = $waiting_label;
            }

            // A spent allowance cannot be retried away. Offer the one action
            // that changes the answer for this site's membership.
            $quota_action = $resolution['quota_action'];

            $recent[] = [
                'post_id'          => $post_id,
                'title'            => $title,
                'type'             => $type_label,
                'operation'        => $context,
                'operation_label'  => $operation_labels[$context] ?? __('Other', 'encypher-provenance'),
                'reason'           => $reason,
                'technical_reason' => $technical_reason,
                'support_error_ref' => SupportDiagnostics::error_reference($entry),
                'occurrences'      => max(1, (int) ($entry['_occurrences'] ?? 1)),
                'timestamp'        => $timestamp_iso,
                'active'           => $active,
                'resolved'         => $terminal_success,
                'target_exists'    => $target_exists,
                'display_state'    => (string) $details['display_state'],
                'assurance_state'  => (string) $details['assurance_state'],
                'timestamp_label'  => $timestamp_display,
                'action_type'      => $action_type,
                'action_label'     => $action_label,
                'action_url'       => $action_url,
                'quota_action'     => $quota_action,
                'waiting_label'    => $waiting_label,
            ];
        }

        $active = array_values(array_filter(
            $recent,
            static fn(array $failure): bool => ! empty($failure['active'])
        ));
        $history = array_values(array_filter(
            $recent,
            static fn(array $failure): bool => empty($failure['active'])
        ));

        return array_slice(array_merge($active, $history), 0, $limit);
    }

    /**
     * Both names Encypher uses for a spent signing allowance: the plugin's own
     * pre-flight refusal and the server's 429.
     */
    public static function is_quota_failure(string $error_code): bool
    {
        return in_array($error_code, ['encypher_quota_exhausted', 'usage_limit_reached'], true);
    }

    /**
     * The plain sentence for content whose signing is waiting rather than
     * broken (D14/D15), or '' when nothing is waiting.
     *
     * A held account link and a capacity deferral both leave the job queued,
     * so every surface says what is being waited for and offers no retry.
     */
    public static function signing_wait_reason(int $post_id): string
    {
        if ($post_id <= 0 || ! class_exists(ErrorLog::class) || ! method_exists(ErrorLog::class, 'signing_wait')) {
            return '';
        }
        $wait = ErrorLog::signing_wait($post_id);

        return is_array($wait) ? (string) ($wait['reason'] ?? '') : '';
    }

    /** Whether this site's credential belongs to no Encypher account yet (D14). */
    public static function account_link_required(): bool
    {
        if (! class_exists(Rest::class) || ! method_exists(Rest::class, 'account_link_required')) {
            return false;
        }
        $settings = get_option('encypher_provenance_settings', []);

        return Rest::account_link_required(is_array($settings) ? $settings : []);
    }

    /**
     * What signing is waiting for on this item, or '' when nothing is.
     *
     * A required account link stops every signing attempt on the site, so an
     * older failure is owed the same thing as a job queued a moment ago.
     * Calling that older failure broken would name a problem the publisher
     * cannot act on and hide the one action that changes the answer.
     */
    public static function signing_wait_sentence(int $post_id): string
    {
        $wait = self::signing_wait_reason($post_id);
        if ('' !== $wait) {
            return $wait;
        }
        if (! self::account_link_required() || ! class_exists(ErrorLog::class)) {
            return '';
        }

        return ErrorLog::wait_reason('encypher_account_required');
    }

    /** One plain sentence for a spent signing allowance, in every surface. */
    public static function quota_failure_message(): string
    {
        return __('This site has used its signing allowance for this month. Publishing continues; new articles are signed once the allowance resets.', 'encypher-provenance');
    }

    /**
     * The one answer about a recorded failure: what to tell the publisher,
     * whether another attempt can change it, and the action that can.
     *
     * Every surface that offers a Retry reads this: the Status screen's focus
     * list, Action-required recovery, the classic meta box, the Posts row
     * action and the editor projection.
     *
     * The code alone decides whether a person may retry, and the one list of
     * terminal codes lives in ContentStatus, where the signing route and the
     * automatic schedule read it too. The stored `retryable` flag answers a
     * different question, whether this site should retry by itself, and a
     * failure the schedule gave up on is still a failure a publisher may try
     * once more by hand. The flag is read only to choose the sentence for a
     * code the table does not name.
     *
     * A spent allowance keeps its Retry: the allowance resets, and the
     * membership link sits beside the button rather than replacing it.
     *
     * @param array<string,mixed> $failure Recorded failure, or ['code' => ...].
     * @return array{sentence:string,retryable:bool,quota_action:array{label:string,url:string}}
     */
    public static function failure_resolution(array $failure, string $status = 'needs_attention'): array
    {
        $code = strtolower((string) ($failure['code'] ?? $failure['error_code'] ?? ''));
        // isset() is false for a stored null, which is the shape a record
        // that never classified itself carries. Only a real true or false
        // speaks for the automatic schedule.
        $automatic = isset($failure['retryable']) ? (bool) $failure['retryable'] : null;

        if (self::is_quota_failure($code)) {
            return [
                'sentence' => self::quota_failure_message(),
                'retryable' => true,
                'quota_action' => self::quota_action_link(),
            ];
        }

        $retryable = ! ContentStatus::failure_is_terminal($code);
        $named = self::named_failure_message($code);
        if (null !== $named) {
            $sentence = $named;
        } elseif ('' === $code && 'needs_attention' !== $status) {
            // Nothing failed here and nothing names a code, so say nothing.
            $sentence = '';
        } elseif (false === $automatic) {
            // This site has stopped retrying on its own. Nothing names the
            // code, so say that much and leave the one manual attempt.
            $sentence = self::exhausted_failure_sentence();
        } else {
            $sentence = self::generic_failure_sentence();
        }

        return ['sentence' => $sentence, 'retryable' => $retryable, 'quota_action' => ['label' => '', 'url' => '']];
    }


    /**
     * Translate backend diagnostics into the next action an administrator can
     * take. The redacted diagnostic remains available in a disclosure.
     *
     * Context is all this decides. The per-code sentence arrives already
     * resolved, so a code cannot mean one thing in recovery and another on
     * the article, and nothing resolves it twice.
     *
     * @param array{sentence:string,retryable:bool,quota_action:array{label:string,url:string}} $resolution
     */
    private static function failure_guidance(string $context, array $resolution): string
    {
        if ('connection' === $context) {
            return __('Encypher could not reach the saved connection. Check the connection and try again.', 'encypher-provenance');
        }
        if ('verify' === $context) {
            return __('We could not confirm this content. Retry verification or review the content for recent changes.', 'encypher-provenance');
        }

        return (string) $resolution['sentence'];
    }


    /** What a code the table does not name can still be told. */
    private static function generic_failure_sentence(): string
    {
        return __('Signing could not finish. Retry signing or contact your site administrator.', 'encypher-provenance');
    }

    /** A code nothing names, which this site has stopped retrying by itself. */
    private static function exhausted_failure_sentence(): string
    {
        return __('Signing failed and this site has stopped retrying it automatically. Retry signing to try once more, and contact your site administrator if it fails again.', 'encypher-provenance');
    }

    /**
     * Strip markup, redact likely credentials, collapse whitespace, and bound
     * text copied from the persistent failure ring.
     */
    private static function safe_failure_text(string $value, int $max_length): string
    {
        // phpcs:ignore WordPressVIPMinimum.Functions.StripTags.StripTagsOneParameter -- standalone test fallback; WordPress runtime always provides wp_strip_all_tags().
        $value = function_exists('wp_strip_all_tags') ? wp_strip_all_tags($value, true) : strip_tags($value);
        $value = preg_replace('/(authorization\s*:\s*bearer\s+)[^\s,;]+/iu', '$1[redacted]', $value) ?? '';
        $value = preg_replace('/((?:api[_ -]?key|token|secret|password|credential)\s*[:=]\s*)[^\s,;]+/iu', '$1[redacted]', $value) ?? '';
        $value = preg_replace('/\b(?:sk|pk|enc)_[A-Za-z0-9_-]{8,}\b/u', '[redacted]', $value) ?? '';
        $value = preg_replace('/\s+/u', ' ', trim($value)) ?? '';
        $max_length = max(1, $max_length);
        if (function_exists('mb_strlen') && mb_strlen($value, 'UTF-8') > $max_length) {
            return rtrim(mb_substr($value, 0, $max_length - 3, 'UTF-8')) . '...';
        }
        if (! function_exists('mb_strlen') && strlen($value) > $max_length) {
            return rtrim(substr($value, 0, $max_length - 3)) . '...';
        }
        return $value;
    }

    /**
     * Read the frozen canonical status contract. Missing wiring fails closed.
     *
     * @return array{display_state:string,assurance_state:string}
     */
    private static function canonical_details_for_post(int $post_id): array
    {
        if (class_exists(ContentStatus::class)) {
            $details = ContentStatus::details_for_post($post_id);
            return [
                'display_state' => (string) ($details['display_state'] ?? 'needs_attention'),
                'assurance_state' => (string) ($details['assurance_state'] ?? 'unknown'),
            ];
        }

        return ['display_state' => 'needs_attention', 'assurance_state' => 'unknown'];
    }

    /**
     * Format every cockpit timestamp in the site's configured timezone.
     *
     * @param int|string $value Unix timestamp or parseable stored timestamp.
     */
    private static function format_timestamp($value): string
    {
        if (is_int($value)) {
            $timestamp = $value;
        } elseif (function_exists('wp_timezone') && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $value)) {
            $local = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $value, wp_timezone());
            $timestamp = false === $local ? false : $local->getTimestamp();
        } else {
            $timestamp = strtotime((string) $value);
        }
        if (false === $timestamp || $timestamp <= 0) {
            return __('Not yet available', 'encypher-provenance');
        }
        if (function_exists('wp_date')) {
            return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp);
        }
        return gmdate('Y-m-d H:i', $timestamp) . ' UTC';
    }

    /**
     * Format a reported calendar date. Program membership and allowance
     * resets are dates, so they do not acquire a time of day they never had.
     */
    private static function format_date(string $value): string
    {
        $timestamp = strtotime($value);
        if (false === $timestamp || $timestamp <= 0) {
            return __('Not yet available', 'encypher-provenance');
        }
        if (function_exists('wp_date')) {
            return (string) wp_date((string) (get_option('date_format') ?: 'Y-m-d'), $timestamp);
        }
        return gmdate('Y-m-d', $timestamp);
    }

    /**
     * What the Connection card says about this site's credential expiring.
     *
     * A `wordpress_install` credential lasts 90 days. The site renews it
     * automatically from 14 days out, so most publishers never see any of
     * this. What they must never get is the old behaviour: signing stopping
     * on a Tuesday with nothing on the screen to explain it.
     *
     * So the card says when the connection expires once it is inside that
     * fortnight, says plainly when it has expired, and offers Reconnect in
     * both cases. A renewal that has been failing is named, because that is
     * the case where the automatic path will not save the site.
     *
     * The rejection marker is read first. The remaining inputs keep expiry
     * thresholds deterministic in tests.
     *
     * @param array<string,mixed> $settings       Stored plugin settings.
     * @param array<string,mixed> $renewal_state  ConnectionSecurity::credential_renewal_state().
     * @param int|null            $now            Current timestamp, for tests.
     * @return array{state:string,tone:string,message:string,action_label:string}|null
     */
    public static function connection_expiry_notice(array $settings, array $renewal_state = [], ?int $now = null): ?array
    {
        if (self::managed_connection()) {
            return null;
        }
        $rejected_at = ConnectionSecurity::credential_rejected_at();
        $rejected = self::rejected_connection_notice($rejected_at);
        if (null !== $rejected) {
            return $rejected;
        }
        $now = null === $now ? time() : $now;
        $reconnect = __('Reconnect this site', 'encypher-provenance');
        $expired_message = __('This site\'s connection to Encypher has expired, so nothing is being signed. Reconnect to start signing again.', 'encypher-provenance');
        $expired = [
            'state' => 'expired',
            'tone' => 'action',
            'message' => $expired_message,
            'action_label' => $reconnect,
        ];

        // A credential that ran out has already been forgotten, so there is
        // no expiry left in the settings to read. ConnectionSecurity leaves
        // the date behind precisely so this card can say what happened.
        if ('' !== trim((string) ($settings[ConnectionSecurity::EXPIRED_MARKER] ?? ''))) {
            return $expired;
        }
        if ('wordpress_install' !== (string) ($settings['credential_class'] ?? '')) {
            return null;
        }
        $expires_at = ConnectionSecurity::credential_expiry_timestamp($settings);
        if (null === $expires_at) {
            return null;
        }
        if ($expires_at <= $now) {
            return $expired;
        }

        $window = ConnectionSecurity::RENEWAL_WINDOW_DAYS * DAY_IN_SECONDS;
        $renewal_failed = (int) ($renewal_state['failed_at'] ?? 0) > 0;
        if ($expires_at - $now > $window && ! $renewal_failed) {
            return null;
        }

        $expiry_date = self::format_date(gmdate('c', $expires_at));
        if ($renewal_failed) {
            return [
                'state' => 'renewal_failed',
                'tone' => 'action',
                'message' => sprintf(
                    /* translators: %s: date this site's connection expires. */
                    __('Encypher could not renew this site\'s connection automatically. It expires on %s, and signing stops then. Reconnect to renew it now.', 'encypher-provenance'),
                    $expiry_date
                ),
                'action_label' => $reconnect,
            ];
        }
        if ((int) ($renewal_state['unavailable_at'] ?? 0) > 0) {
            // The API this site talks to has no renewal endpoint, so the
            // automatic path will not run. Only a reconnect moves the date.
            return [
                'state' => 'renewal_unavailable',
                'tone' => 'action',
                'message' => sprintf(
                    /* translators: %s: date this site's connection expires. */
                    __('This site\'s connection to Encypher expires on %s, and the Encypher API it uses cannot renew it automatically. Reconnect before then to keep signing.', 'encypher-provenance'),
                    $expiry_date
                ),
                'action_label' => $reconnect,
            ];
        }

        return [
            'state' => 'expiring',
            'tone' => 'notice',
            'message' => sprintf(
                /* translators: %s: date this site's connection expires. */
                __('This site\'s connection to Encypher expires on %s. Encypher renews it automatically; reconnect if you would rather do it now.', 'encypher-provenance'),
                $expiry_date
            ),
            'action_label' => $reconnect,
        ];
    }

    /**
     * Connection-card copy for a credential Encypher has rejected.
     *
     * @return array{state:string,tone:string,message:string,action_label:string}|null
     */
    private static function rejected_connection_notice(string $rejected_at): ?array
    {
        if ('' === trim($rejected_at)) {
            return null;
        }
        return [
            'state' => 'rejected',
            'tone' => 'action',
            'message' => self::rejected_connection_message(),
            'action_label' => __('Reconnect this site', 'encypher-provenance'),
        ];
    }

    /** The refusal and recovery action shown anywhere a rejected connection leads. */
    private static function rejected_connection_message(): string
    {
        return __('Encypher no longer accepts this site\'s connection. Signing is paused. Reconnect this site to resume signing.', 'encypher-provenance');
    }

    /** Guidance for held signing work while the saved credential is rejected. */
    private static function rejected_recovery_message(): string
    {
        return __('Signing resumes after this site reconnects to Encypher.', 'encypher-provenance');
    }

    public function render_settings_page(): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS)) {
            return;
        }

        $settings = get_option('encypher_provenance_settings', []);
        if (! is_array($settings)) {
            $settings = [];
        }

        $is_connected = ! empty($settings['api_key']);
        $connection_status = isset($settings['connection_last_status'])
            ? (string) $settings['connection_last_status']
            : 'unknown';
        $last_checked_at = isset($settings['connection_last_checked_at'])
            ? (string) $settings['connection_last_checked_at']
            : '';
        $last_checked_label = self::format_timestamp($last_checked_at);
        $site_domain = (string) (wp_parse_url(get_site_url(), PHP_URL_HOST) ?: __('your site', 'encypher-provenance'));
        $org_name = isset($settings['organization_name']) ? trim((string) $settings['organization_name']) : '';
        $plan_name = isset($settings['plan_name']) ? trim((string) $settings['plan_name']) : '';
        $capability_snapshot = Capabilities::snapshot();
        $capabilities_current = [] !== $capability_snapshot;
        $capability_checked_label = $capabilities_current
            ? self::format_timestamp((int) ($capability_snapshot['checked_at'] ?? 0))
            : __('Refresh required', 'encypher-provenance');
        // When this site's credential runs out, and whether the automatic
        // renewal is keeping up. Null for every connection with more than a
        // fortnight left and no failed renewal, which is almost all of them.
        $connection_expiry = self::connection_expiry_notice($settings, ConnectionSecurity::credential_renewal_state());
        $credential_rejected = is_array($connection_expiry)
            && 'rejected' === (string) ($connection_expiry['state'] ?? '');
        $wp_ai_visible = ! empty($settings['wordpress_ai_enabled'])
            || (function_exists('is_plugin_active') && is_plugin_active('wordpress-ai/wordpress-ai.php'));
        $is_connected_health = 'connected' === $connection_status && ! $credential_rejected;
        $connection_health_label = $credential_rejected
            ? __('Refused, reconnect required', 'encypher-provenance')
            : ($is_connected_health ? __('Healthy', 'encypher-provenance') : __('Check required', 'encypher-provenance'));
        // D4: protected publishing is a local opt-in. Its stored value is the
        // whole truth; no server grant is consulted.
        $protection_mode_enabled = ! empty($settings['protected_publish_enabled']);
        // D14: a credential that belongs to no Encypher account can do
        // nothing until one is connected, so the screen offers that and
        // hides every signing action.
        $account_link_required = class_exists(Rest::class) && Rest::account_link_required($settings);
        $coverage = $is_connected ? $this->get_local_coverage_summary($settings) : null;
        $media_scan = ($is_connected && class_exists(MediaScan::class)) ? MediaScan::get_state() : null;
        $media_scan_last_run_label = is_array($media_scan)
            ? self::format_timestamp((string) (
                $media_scan['completed_at']
                ?: ($media_scan['updated_at'] ?: $media_scan['started_at'])
            ))
            : self::format_timestamp('');
        $queue_stall = $is_connected ? self::detect_queue_stall() : ['stalled' => false];
        $queue_last_attempt_label = self::format_timestamp((string) ($queue_stall['last_attempt_at'] ?? ''));
        $queue_next_attempt_label = self::format_timestamp((string) ($queue_stall['next_attempt_at'] ?? ''));
        $queue_heartbeat_label = self::format_timestamp((string) ($queue_stall['heartbeat_at'] ?? ''));
        $recent_failures = class_exists(ErrorLog::class)
            ? $this->get_recent_failures(ErrorLog::MAX_ENTRIES)
            : [];
        if ($credential_rejected) {
            foreach ($recent_failures as &$failure) {
                if (in_array((string) ($failure['action_type'] ?? ''), ['retry', 'retry_purge'], true)) {
                    $failure['action_type'] = 'credential_rejected';
                    $failure['action_label'] = '';
                    $failure['action_url'] = '';
                    $failure['reason'] = self::rejected_recovery_message();
                }
            }
            unset($failure);
        }
        if ($is_connected_health) {
            foreach ($recent_failures as &$failure) {
                if (in_array((string) ($failure['operation'] ?? ''), ['connection', 'oauth'], true)) {
                    $failure['active'] = false;
                    $failure['resolved'] = true;
                    $failure['action_type'] = 'resolved';
                    $failure['action_label'] = '';
                    $failure['action_url'] = '';
                }
            }
            unset($failure);
        }
        // The focus card names published articles whose signing needs
        // attention, with a reason and a retry each. Recovery repeating them
        // under generic copy, with its own bulk button and its own count,
        // asks a publisher to reconcile two accounts of one problem. Only the
        // articles that card actually accounts for are dropped, and only when
        // it is the card on screen.
        $focus_owned_types = $is_connected ? array_keys($this->eligible_public_post_types($settings)) : [];
        $count_active_failures = static function (array $failures) use ($is_connected_health): int {
            return count(array_filter(
                $failures,
                static fn(array $failure): bool => ! empty($failure['active'])
                    && (! in_array((string) ($failure['operation'] ?? ''), ['connection', 'oauth'], true) || ! $is_connected_health)
            ));
        };
        $active_failure_count = $count_active_failures($recent_failures);
        $coverage_protected = (int) ($coverage['signed'] ?? 0) + (int) ($coverage['verified'] ?? 0);
        $verification_stats = $is_connected ? $this->get_public_verification_stats() : ['recent' => 0, 'lifetime' => 0, 'available' => false];
        $reader_path = ($is_connected && class_exists(SiteHealth::class))
            ? SiteHealth::reader_path_summary()
            : ['status' => 'unknown', 'success' => 0, 'failed' => 0, 'unavailable' => 0];

        // Counts are one aggregate snapshot; later bounded queries only name examples.
        $empty_state = ['total' => 0, 'post_ids' => [], 'items' => [], 'links' => []];
        $state_counts = [];
        foreach (self::FOCUS_STATES as $counted_state) {
            $snapshot_state = is_array($coverage['live'][$counted_state] ?? null)
                ? $coverage['live'][$counted_state]
                : $empty_state;
            $state_counts[$counted_state] = $snapshot_state + $empty_state;
        }
        $coverage_age = max(0, time() - (int) ($coverage['generated_at'] ?? time()));
        $coverage_age_label = $coverage_age < 60
            ? sprintf(
                /* translators: %s: seconds since the local snapshot was taken. */
                _n('Snapshot taken %s second ago.', 'Snapshot taken %s seconds ago.', $coverage_age, 'encypher-provenance'),
                number_format_i18n($coverage_age)
            )
            : sprintf(
                /* translators: %s: whole minutes since the local snapshot was taken. */
                _n('Snapshot taken %s minute ago.', 'Snapshot taken %s minutes ago.', (int) floor($coverage_age / 60), 'encypher-provenance'),
                number_format_i18n((int) floor($coverage_age / 60))
            );
        $coverage_unsigned = (int) $state_counts['not_signed']['total'];
        $coverage_signing = (int) $state_counts['signing']['total'];
        $coverage_attention = (int) $state_counts['needs_attention']['total'];
        $coverage_available = ! empty($coverage['available']);
        $coverage_complete = $coverage_available && ! empty($coverage['complete']);
        $coverage_total = max(0, (int) ($coverage['exclusive_total'] ?? 0));
        $coverage_protected = max(0, (int) ($coverage['exclusive_protected'] ?? $coverage_protected));
        $coverage_percent = $coverage_complete && $coverage_total > 0
            ? (int) round(($coverage_protected / $coverage_total) * 100)
            : null;
        $queue_card_visible = ! empty($queue_stall['pending_count'])
            || (int) ($queue_stall['queue_by_state']['failed'] ?? 0) > 0
            || ! empty($queue_stall['stalled']);
        $focus_facts = [
            'connection_healthy'    => $is_connected_health,
            'credential_rejected'   => $credential_rejected,
            'capabilities_current'  => $capabilities_current,
            'account_link_required' => $account_link_required,
            'queue_stalled'         => ! empty($queue_stall['stalled']),
            'queue_failed'          => (int) ($queue_stall['queue_by_state']['failed'] ?? 0),
            'queue_card_visible'    => $queue_card_visible,
            'reader_broken'         => 'broken' === ($reader_path['status'] ?? 'unknown'),
            'coverage_read_failed'  => ! $coverage_available,
            'coverage_incomplete'   => $coverage_available && ! $coverage_complete,
            'coverage_snapshot_changed' => ! empty($coverage['snapshot_changed']),
            'attention'             => $coverage_attention,
            'edited'                => (int) $state_counts['edited']['total'],
            'active_failures'       => $active_failure_count,
            // Counted with the predicate the Posts list runs: a site with
            // nothing in flight is never told signing is in progress.
            'signing'               => $coverage_signing,
            'unsigned'              => $coverage_unsigned,
            'coverage_total'        => $coverage_total,
            'coverage_protected'    => $coverage_protected,
            'coverage_percent'      => $coverage_percent,
            'urls'                  => [
                'archive'   => admin_url('admin.php?page=encypher-archive'),
                'reader'    => '#encypher-health-title',
                'signing'   => 1 === count($state_counts['signing']['links'])
                    ? (string) $state_counts['signing']['links'][0]['url']
                    : '',
            ],
        ];
        // Which state the card leads with decides which items it builds, and
        // the items decide what the bulk control may honestly claim. Both
        // passes are pure; neither touches the database.
        $focus = self::status_focus($focus_facts);
        $focus_item_state = (string) $focus['item_state'];
        $focus_items = '' !== $focus_item_state ? $state_counts[$focus_item_state] : $empty_state;
        if ('' !== $focus_item_state) {
            $focus_items['items'] = $this->status_items($settings, $focus_item_state, $focus_items['post_ids']);
            $focus_facts['named'] = count($focus_items['items']);
            $focus_facts['actionable'] = count(array_filter(
                $focus_items['items'],
                static fn(array $item): bool => ! empty($item['can_retry'])
            ));
            $focus_facts['links'] = $focus_items['links'];
            $focus = self::status_focus($focus_facts);
        }
        if ('needs_attention' === $focus_item_state && [] !== $focus_items['items']) {
            // Exactly the ids this card accounts for: the ones it names, plus
            // the rest of the same query when it offers a link to them.
            $accounted = array_map(
                static fn(array $item): int => (int) $item['post_id'],
                $focus_items['items']
            );
            if ((int) $focus_items['total'] > count($focus_items['items'])) {
                $accounted = array_merge($accounted, $this->content_state_post_ids($settings, 'needs_attention', 200));
            }
            $recent_failures = array_values(array_filter(
                $recent_failures,
                static fn(array $failure): bool => empty($failure['active'])
                    || ! in_array((int) ($failure['post_id'] ?? 0), $accounted, true)
                    || ! self::focus_card_owns_failure($failure, $focus_owned_types)
            ));
            $active_failure_count = $count_active_failures($recent_failures);
        }

        $first_receipt = class_exists(FirstSignReceipt::class) ? FirstSignReceipt::read() : null;
        $plan_card = self::program_summary(
            AccountProjection::publisher_program(),
            AccountProjection::signer_attribution(),
            AccountProjection::usage(),
            $capabilities_current,
            $account_link_required,
            $is_connected_health,
            class_exists(DomainProof::class) ? DomainProof::state() : ''
        );
        $just_disconnected = isset($_GET['encypher_disconnected']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect outcome written by handle_disconnect().

        include dirname(__DIR__) . '/admin/partials/settings-page.php';
    }

    /**
     * Everyday signing settings: the small set a newsroom changes routinely.
     */
    public function render_everyday_settings_page(): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS)) {
            return;
        }
        $settings = get_option('encypher_provenance_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $is_connected = ! empty($settings['api_key']);

        include dirname(__DIR__) . '/admin/partials/settings-everyday-page.php';
    }

    /**
     * Connection, diagnostics and the controls a site sets once.
     */
    public function render_advanced_page(): void
    {
        if (! current_user_can(Access::MANAGE_SETTINGS)) {
            return;
        }
        $settings = get_option('encypher_provenance_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $is_connected = ! empty($settings['api_key']);
        $wp_ai_visible = ! empty($settings['wordpress_ai_enabled'])
            || (function_exists('is_plugin_active') && is_plugin_active('wordpress-ai/wordpress-ai.php'));

        include dirname(__DIR__) . '/admin/partials/settings-advanced-page.php';
    }

    /**
     * Build the "Your plan" card model from server data only.
     *
     * Pure: every input is already-normalized server projection data, so the
     * mapping from Publisher Program status to what a publisher reads can be
     * exercised without WordPress. Fields the server did not send are absent
     * from the model rather than guessed (D9).
     *
     * @param array<string,mixed>|null $program            Publisher Program projection.
     * @param array<string,mixed>|null $attribution        Signer-attribution projection.
     * @param array<string,mixed>|null $usage              Normalized usage snapshot.
     * @param bool                     $entitlements_known Whether a current capability projection exists.
     * @param bool                     $account_link_required Whether this site's credential belongs to no account (D14).
     * @param bool                     $connection_healthy Whether the connection health check passed.
     * @param string                   $domain_proof_state One of DomainProof's states, or '' when unknown.
     * @return array<string,mixed>
     */
    public static function program_summary(
        ?array $program,
        ?array $attribution,
        ?array $usage,
        bool $entitlements_known,
        bool $account_link_required = false,
        bool $connection_healthy = false,
        string $domain_proof_state = ''
    ): array {
        $state = AccountProjection::program_state($program);
        $apply_url = null !== $program ? (string) ($program['apply_url'] ?? '') : '';
        $manage_url = null !== $program ? (string) ($program['manage_url'] ?? '') : '';
        $expires_at = null !== $program ? (string) ($program['expires_at'] ?? '') : '';
        $effective_from = null !== $program ? (string) ($program['effective_from'] ?? '') : '';

        $action = null;
        switch ($state) {
            case 'member':
                $heading = __('Publisher Program member', 'encypher-provenance');
                $detail = '' !== $effective_from
                    ? sprintf(
                        /* translators: %s: date membership started. */
                        __('Member since %s.', 'encypher-provenance'),
                        self::format_date($effective_from)
                    )
                    : __('Your membership is active.', 'encypher-provenance');
                if ('' !== $expires_at) {
                    $detail .= ' ' . sprintf(
                        /* translators: %s: date membership ends. */
                        __('Membership ends %s.', 'encypher-provenance'),
                        self::format_date($expires_at)
                    );
                }
                if ('' !== $manage_url) {
                    $action = self::plan_action(__('Manage your membership', 'encypher-provenance'), $manage_url);
                }
                break;
            case 'acceptance_required':
                $heading = __('Accept the Program Terms', 'encypher-provenance');
                $detail = true === ($program['terms_update_required'] ?? false)
                    ? __('Encypher has updated the Program Terms. Read and accept them to keep your membership.', 'encypher-provenance')
                    : __('Accept the Program Terms to keep your membership.', 'encypher-provenance');
                if ('' !== $manage_url) {
                    $action = self::plan_action(__('Accept the Program Terms', 'encypher-provenance'), $manage_url);
                }
                break;
            case 'lapsed':
                // The server names why the membership stopped. "Not active"
                // without the cause leaves an editor with nothing to do.
                $lapse = AccountProjection::lapse_guidance($program);
                $heading = __('Membership is not active', 'encypher-provenance');
                $detail = $lapse['message'] . ' '
                    . __('Program features stay off until membership is active again.', 'encypher-provenance');
                if ('' !== $lapse['action_url'] && '' !== $lapse['action_label']) {
                    $action = self::plan_action($lapse['action_label'], $lapse['action_url']);
                }
                break;
            case 'not_applied':
                $heading = __('Join the Publisher Program. Free for publishers.', 'encypher-provenance');
                $detail = __('Joining takes one screen in your Encypher dashboard. Members get the features listed below at no cost.', 'encypher-provenance');
                if ('' !== $apply_url) {
                    $action = self::plan_action(__('Join', 'encypher-provenance'), $apply_url);
                }
                break;
            case 'signed_agreement':
                // A signed agreement replaces the Program Terms: no Join.
                $heading = __('Signed agreement in effect', 'encypher-provenance');
                $detail = __('Your signed agreement with Encypher sets what this site includes. Contact Encypher to change it.', 'encypher-provenance');
                break;
            default:
                $heading = __('Plan details not available yet', 'encypher-provenance');
                // Telling a publisher to check a connection the same screen
                // reports as healthy sends them after a problem they do not
                // have.
                $detail = $connection_healthy
                    ? __('We could not read your plan just now. This page will try again, and nothing about your signing changes meanwhile.', 'encypher-provenance')
                    : __('We could not read your Publisher Program status from Encypher. Check the API connection, then reload this page.', 'encypher-provenance');
                break;
        }

        // A credential with no Encypher account behind it cannot join
        // anything. The card points at the one action that changes that,
        // rather than sending an editor to a signup they cannot finish.
        if ($account_link_required) {
            $detail = __('This site signs with a credential that is not linked to an Encypher account. Connect an account to sign again and to join the Publisher Program.', 'encypher-provenance');
            $action = [
                'label' => __('Connect your Encypher account', 'encypher-provenance'),
                'url' => '#encypher-account-link-card',
                'external' => false,
            ];
        }

        $attribution_model = null;
        if (null !== $attribution) {
            $display_name = trim((string) ($attribution['display_name'] ?? ''));
            if ('organization' === ($attribution['mode'] ?? '') && '' !== $display_name) {
                $attribution_model = [
                    'text' => ! empty($attribution['verified'])
                        ? sprintf(
                            /* translators: %s: verified organization name. */
                            __('Signed as %s (verified)', 'encypher-provenance'),
                            $display_name
                        )
                        : sprintf(
                            /* translators: %s: organization name awaiting verification. */
                            __('Signed as %s (not yet verified)', 'encypher-provenance'),
                            $display_name
                        ),
                    'hint' => ! empty($attribution['verified'])
                        ? ''
                        : __('Readers see this name without verified identity evidence until Encypher verifies your organization.', 'encypher-provenance'),
                ];
            } else {
                $attribution_model = [
                    'text' => __('Signed by Encypher on your behalf', 'encypher-provenance'),
                    'hint' => __('To sign as your own newsroom, verify your organization in the Encypher dashboard.', 'encypher-provenance'),
                ];
            }
        }

        $usage_model = null;
        if (null !== $usage) {
            if (! empty($usage['is_unlimited'])) {
                $usage_model = ['text' => __('Signing this month: no set limit.', 'encypher-provenance'), 'reset' => ''];
            } else {
                $usage_model = [
                    'text' => sprintf(
                        /* translators: 1: signatures used this month, 2: monthly allowance. */
                        __('Signing this month: %1$s of %2$s.', 'encypher-provenance'),
                        number_format_i18n((int) $usage['used']),
                        number_format_i18n((int) $usage['limit'])
                    ),
                    'reset' => '' !== (string) ($usage['reset_date'] ?? '')
                        ? sprintf(
                            /* translators: %s: date the monthly signing allowance resets. */
                            __('Resets %s.', 'encypher-provenance'),
                            self::format_date((string) $usage['reset_date'])
                        )
                        : '',
                ];
            }
        }

        // A signed agreement replaces the Program, so nothing is offered
        // "through the Publisher Program" to that site.
        $benefits = 'signed_agreement' !== $state && null !== $program && isset($program['benefits']) && is_array($program['benefits'])
            ? $program['benefits']
            : [];
        $unlocked = [];
        $available = [];
        $watermark_benefit_listed = false;
        foreach ($benefits as $capability) {
            $capability = (string) $capability;
            $is_watermark_benefit = in_array($capability, Watermark::CAPABILITIES, true);
            if ($is_watermark_benefit && $watermark_benefit_listed) {
                continue;
            }
            if ($is_watermark_benefit) {
                $watermark_benefit_listed = true;
                $label = AccountProjection::benefit_label(Capabilities::TRUSTMARK_WATERMARK);
                $is_unlocked = $entitlements_known && [] !== Watermark::entitled_types();
            } else {
                $label = AccountProjection::benefit_label($capability);
                $is_unlocked = $entitlements_known && Capabilities::allows($capability);
            }
            if ('' === $label) {
                continue;
            }
            if ($is_unlocked) {
                $unlocked[] = $label;
            } else {
                $available[] = $label;
            }
        }

        // The Program's CAWG organizational identity certificate is not a
        // WordPress capability, so it has no entitlement to read (D11). A
        // member already has it; anyone else gets it on joining.
        if ('signed_agreement' !== $state && AccountProjection::program_includes_organizational_identity($program)) {
            $identity_label = AccountProjection::organizational_identity_label();
            if (AccountProjection::is_member($program)) {
                $unlocked[] = $identity_label;
            } else {
                $available[] = $identity_label;
            }
        }

        return [
            'state' => $state,
            'heading' => $heading,
            'detail' => $detail,
            'lapse_reason' => 'lapsed' === $state
                ? (string) AccountProjection::lapse_guidance($program)['reason']
                : '',
            'attribution' => $attribution_model,
            'usage' => $usage_model,
            'benefits' => ['unlocked' => $unlocked, 'available' => $available],
            'action' => $action,
            'entitlements_known' => $entitlements_known,
            // Program benefits need proof that this site controls its host.
            'site_proof' => 'owner_required' === $domain_proof_state
                ? __('Ask an owner or admin to verify this site.', 'encypher-provenance')
                : ('pending' === $domain_proof_state
                    ? __('Encypher is confirming that you control this site. This finishes on its own once Encypher can reach the site.', 'encypher-provenance')
                    : ''),
        ];
    }

    /**
     * One primary plan action pointing at an Encypher-hosted page.
     *
     * @return array{label:string,url:string,external:bool}
     */
    private static function plan_action(string $label, string $url): array
    {
        return ['label' => $label, 'url' => $url, 'external' => true];
    }

    /**
     * Render a paid control the account does not currently include: what it
     * does, and the one route to it. Never a bare disabled checkbox, and never
     * a tier name.
     */
    public function render_locked_control(string $capability, string $title, string $purpose): void
    {
        $access = AccountProjection::control_access(
            $capability,
            Capabilities::allows($capability),
            AccountProjection::publisher_program(),
            [] !== Capabilities::snapshot(),
            self::site_is_connected(),
            AccountProjection::offers()
        );
        ?>
        <div class="encypher-locked-control encypher-locked-control--<?php echo esc_attr($access['state']); ?>">
            <p class="encypher-locked-control-title"><strong><?php echo esc_html($title); ?></strong></p>
            <p class="description"><?php echo esc_html($purpose); ?></p>
            <p class="encypher-locked-control-reason"><?php echo esc_html($access['reason']); ?></p>
            <?php if ('' !== $access['action_url'] && '' !== $access['action_label']) : ?>
                <p><a class="button" href="<?php echo esc_url($access['action_url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($access['action_label']); ?></a></p>
            <?php endif; ?>
        </div>
        <?php
    }
    /**
     * Return a time-stamped published-coverage snapshot with explicit unknowns.
     * Failed or unsafe reads withhold counts. Drafts stay outside the denominator.
     *
     * @param array<string,mixed> $settings Plugin settings.
     * @return array<string,mixed>
     */
    public function get_local_coverage_summary(array $settings): array
    {
        $as_of = time();
        $this->coverage_as_of = $as_of;
        $this->coverage_read_failed = false;
        $states = ['not_signed', 'signing', 'signed', 'verified', 'edited', 'needs_attention', 'retracted', 'unknown'];
        $types = $this->eligible_public_post_types($settings);
        $generation = CoverageProjection::generation();
        $cached = null === $generation || $this->coverage_force_refresh ? false : get_transient(self::LOCAL_COVERAGE_CACHE_KEY);
        if (null !== $generation && is_array($cached)
            && ($cached['generation'] ?? null) === $generation
            && ($cached['types'] ?? null) === array_keys($types)
            && (int) ($cached['expires_at'] ?? 0) > $as_of
            && is_array($cached['summary'] ?? null)
            && (int) ($cached['summary']['generated_at'] ?? PHP_INT_MAX) <= $as_of
            && (int) ($cached['summary']['generated_at'] ?? 0) > $as_of - self::LOCAL_COVERAGE_CACHE_TTL
            && (null === ($cached['summary']['next_transition'] ?? null)
                || (int) $cached['summary']['next_transition'] > $as_of)) {
            $this->coverage_as_of = (int) $cached['summary']['generated_at'];
            return $cached['summary'];
        }
        $summary = array_fill_keys($states, 0);
        $summary += ['drafts' => 0, 'by_type' => [], 'live' => [], 'generated_at' => $as_of,
            'available' => false, 'complete' => false, 'read_failed' => false,
            'repairable' => 0, 'terminal' => 0, 'deferred' => 0, 'next_transition' => null];
        foreach ($types as $type => $label) {
            $summary['by_type'][$type] = array_fill_keys($states, 0)
                + ['label' => $label, 'drafts' => 0, 'urls' => [], 'available' => false, 'complete' => false, 'generated_at' => $as_of];
            foreach ($states as $state) {
                $summary['by_type'][$type]['urls'][$state] = self::provenance_filter_url($type, $state);
            }
        }
        $rows = null !== $generation ? $this->aggregate_content_coverage(array_keys($types), $as_of) : null;
        if (is_array($rows)) {
            $summary['available'] = true;
            foreach ($rows as $row) {
                $type = (string) $row['post_type'];
                $state = (string) $row['state'];
                if (! isset($summary['by_type'][$type]) || ! in_array($state, array_merge($states, ['drafts']), true)) {
                    continue;
                }
                $count = max(0, (int) $row['total']);
                $summary[$state] += $count;
                $summary['by_type'][$type][$state] += $count;
                $reason = (string) ($row['unknown_reason'] ?? '');
                if ('unknown' === $state && in_array($reason, ['repairable', 'terminal', 'deferred'], true)) {
                    $summary[$reason] += $count;
                }
                if (isset($row['next_transition'])) {
                    $transition = (int) $row['next_transition'];
                    $summary['next_transition'] = null === $summary['next_transition']
                        ? $transition : min($summary['next_transition'], $transition);
                }
            }
            $summary['complete'] = 0 === $summary['unknown'];
        } else {
            $this->coverage_read_failed = true;
            foreach (array_merge($states, ['drafts']) as $state) {
                $summary[$state] = null;
                foreach (array_keys($types) as $type) {
                    $summary['by_type'][$type][$state] = null;
                }
            }
        }
        $summary['exclusive_total'] = $summary['available'] ? array_sum(array_intersect_key($summary, array_flip($states))) : null;
        $summary['exclusive_protected'] = $summary['available'] ? $summary['signed'] + $summary['verified'] : null;
        foreach (array_keys($types) as $type) {
            $summary['by_type'][$type]['available'] = $summary['available'];
            $summary['by_type'][$type]['complete'] = $summary['available'] && 0 === $summary['by_type'][$type]['unknown'];
        }
        // Totals and links are authoritative aggregate facts. Later queries supply examples only.
        foreach (self::FOCUS_STATES as $state) {
            $live = ['total' => $summary[$state], 'post_ids' => [], 'items' => [], 'links' => [],
                'available' => $summary['available'], 'complete' => $summary['complete'],
                'unknown' => $summary['unknown'], 'generated_at' => $as_of];
            foreach ($types as $type => $label) {
                $count = $summary['by_type'][$type][$state];
                if (null === $count || $count < 1) {
                    continue;
                }
                $live['links'][] = ['post_type' => $type, 'label' => $label, 'count' => $count,
                    'url' => self::provenance_filter_url($type, $state), 'complete' => $summary['by_type'][$type]['complete'],
                    'unknown' => $summary['by_type'][$type]['unknown']];
                $remaining = self::STATUS_ITEM_LIMIT - count($live['post_ids']);
                if ($remaining > 0) {
                    $query = $this->provenance_state_query($type, $state, $remaining);
                    if (! self::database_error()) {
                        foreach ((array) $query->posts as $id) {
                            $live['post_ids'][] = (int) $id;
                        }
                    }
                }
            }
            $summary['live'][$state] = $live;
        }
        $summary['media'] = null !== $generation ? $this->media_coverage_counts() : ['available' => false];
        $summary['read_failed'] = $this->coverage_read_failed;
        if ($summary['repairable'] > 0) {
            $summary['repair_available'] = CoverageProjection::request_repair();
        } else {
            $summary['repair_available'] = true;
        }
        $summary['cron_disabled'] = false;
        if (null !== $generation && ($summary['repairable'] > 0 || $summary['deferred'] > 0)) {
            $progress = CoverageProjection::progress();
            $summary['cron_disabled'] = ! empty($progress['cron_disabled']);
        }
        $after = CoverageProjection::generation();
        if (null === $after || $after !== $generation) {
            // A concurrent source mutation cannot install this snapshot under a newer token.
            $summary['complete'] = false;
            $summary['snapshot_changed'] = true;
            foreach (array_keys($types) as $type) {
                $summary['by_type'][$type]['complete'] = false;
            }
            foreach (self::FOCUS_STATES as $state) {
                $summary['live'][$state]['complete'] = false;
                foreach ($summary['live'][$state]['links'] as &$link) {
                    $link['complete'] = false;
                }
                unset($link);
            }
        }
        $expires = $as_of + self::LOCAL_COVERAGE_CACHE_TTL;
        if (null !== $summary['next_transition']) {
            $expires = min($expires, $summary['next_transition']);
        }
        // Repairable work is deliberately uncached; terminal/deferred snapshots are disclosed and bounded.
        $remaining = $expires - time();
        if ($summary['available'] && ! $summary['read_failed'] && 0 === $summary['repairable']
            && null !== $generation && $generation === $after && $remaining > 0) {
            set_transient(self::LOCAL_COVERAGE_CACHE_KEY, [
                'generation' => $generation, 'types' => array_keys($types),
                'expires_at' => $expires, 'summary' => $summary,
            ], $remaining);
        }
        return $summary;
    }

    /** One writer-consistent aggregate; failures never trigger archive enumeration. */
    private function aggregate_content_coverage(array $post_types, int $as_of): ?array
    {
        global $wpdb;
        if ([] === $post_types) {
            return [];
        }
        if (! is_object($wpdb) || ! isset($wpdb->posts) || ! is_callable([$wpdb, 'get_results'])) {
            return null;
        }
        if (is_callable([$wpdb, 'send_reads_to_masters'])) {
            $wpdb->send_reads_to_masters();
        }
        $context = CoverageProjection::sql_context('p', $as_of, [
            'post_types' => $post_types,
            'post_statuses' => ['publish', 'draft'],
        ]);
        $placeholders = implode(',', array_fill(0, count($post_types), '%s'));
        $state = "CASE WHEN p.post_status = 'draft' THEN 'drafts' ELSE {$context['state']} END";
        $reason = "CASE WHEN p.post_status = 'draft' THEN NULL ELSE {$context['unknown_reason']} END";
        $transition = "CASE WHEN p.post_status = 'draft' THEN NULL ELSE {$context['next_transition']} END";
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the shared projection supplies prepared SQL, wpdb owns the table name, and every type is bound below.
        $sql = $wpdb->prepare("SELECT p.post_type, {$state} AS state, {$reason} AS unknown_reason, COUNT(*) AS total, MIN({$transition}) AS next_transition FROM {$wpdb->posts} p {$context['join']} WHERE p.post_type IN ({$placeholders}) AND p.post_status IN ('publish','draft') GROUP BY p.post_type, state, unknown_reason", ...$post_types);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- one snapshot aggregate, cached only under its captured generation and lease deadline.
        $rows = $wpdb->get_results($sql, ARRAY_A);
        return is_array($rows) && ! self::database_error() ? $rows : null;
    }

    /** Apply the shared display expression without replacing native predicates. */
    public function filter_coverage_clauses(array $clauses, \WP_Query $query): array
    {
        $state = $query->get('encypher_coverage_state');
        if (! is_string($state) || ! in_array($state, ['not_signed', 'signing', 'signed', 'verified', 'edited', 'needs_attention', 'retracted', 'unknown'], true)) {
            return $clauses;
        }
        global $wpdb;
        // Raw fenced producers can change source rows without core's query-cache invalidation.
        $query->set('cache_results', false);
        if (null === CoverageProjection::generation()) {
            $clauses['where'] .= ' AND 1 = 0';
            return $clauses;
        }
        if (is_callable([$wpdb, 'send_reads_to_masters'])) {
            $wpdb->send_reads_to_masters();
        }
        $as_of = $query->get('encypher_coverage_as_of');
        $as_of = is_int($as_of) && $as_of >= 0 ? $as_of : time();
        $scope = [];
        $post_types = $query->get('post_type');
        if (empty($post_types)) {
            $post_types = $query->get('encypher_coverage_post_types');
        }
        if (! empty($post_types) && 'any' !== $post_types) {
            $scope['post_types'] = array_values((array) $post_types);
        }
        $post_statuses = $query->get('post_status');
        if (! empty($post_statuses) && 'any' !== $post_statuses) {
            $post_statuses = array_values(array_map('sanitize_key', is_array($post_statuses) ? $post_statuses : explode(',', $post_statuses)));
            if (! in_array('any', $post_statuses, true)) {
                $scope['post_statuses'] = $post_statuses;
            }
        }
        $post_id = max(absint($query->get('p')), absint($query->get('page_id')));
        $post_ids = array_values(array_filter(array_map('absint', (array) $query->get('post__in'))));
        if ($post_id > 0 || ([] !== $post_ids && count($post_ids) <= 1000)) {
            $scope['post_ids'] = $post_id > 0 ? [$post_id] : $post_ids;
        }
        $context = CoverageProjection::sql_context($wpdb->posts, $as_of, $scope);
        $clauses['join'] .= ' ' . $context['join'];
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the projection supplies a trusted prepared expression; the selected state is bound.
        $clauses['where'] .= $wpdb->prepare(" AND ({$context['state']}) = %s", $state);
        return $clauses;
    }

    /** Disclose what a filtered native list can and cannot classify. */
    public function render_coverage_list_notice(): void
    {
        $screen = get_current_screen();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only native list selection.
        $selected = isset($_GET['encypher_provenance']) ? sanitize_key(wp_unslash($_GET['encypher_provenance'])) : '';
        if (! $screen || 'edit' !== $screen->base || '' === $selected) {
            return;
        }
        $settings = get_option('encypher_provenance_settings', []);
        $types = $this->eligible_public_post_types($settings);
        if (! isset($types[$screen->post_type])) {
            return;
        }
        $summary = $this->get_local_coverage_summary(['post_types' => [$screen->post_type]]);
        echo '<div class="notice notice-info"><p>' . esc_html(sprintf(
            /* translators: %s: local date and time when the administrative coverage snapshot was captured. */
            __('Administrative coverage reading: %s. The native list can reflect later changes.', 'encypher-provenance'),
            wp_date('Y-m-d H:i:s T', (int) $summary['generated_at'])
        )) . '</p></div>';
        if (empty($summary['available'])) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('Coverage is unavailable. This filtered list cannot establish that no matching content exists.', 'encypher-provenance') . '</p></div>';
        } elseif (! empty($summary['snapshot_changed'])) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('Coverage changed during the snapshot reading. Reload before treating these counts as complete.', 'encypher-provenance') . '</p></div>';
        } elseif (empty($summary['complete'])) {
            echo '<div class="notice notice-warning"><p>' . esc_html(sprintf(
                /* translators: %s: published posts whose coverage state is not known. */
                __('Coverage is incomplete: %s published items have an unknown state. Known-state filters omit those items. Use the unknown-state filter to review them.', 'encypher-provenance'),
                number_format_i18n((int) $summary['unknown'])
            )) . '</p></div>';
        }
    }

    public function handle_coverage_refresh(): void
    {
        $result = $this->admit_coverage_refresh();
        wp_safe_redirect(add_query_arg(['page' => 'encypher', 'coverage_refresh' => $result], admin_url('admin.php')));
        exit;
    }

    /** Authenticate before admission; retain the lease to enforce the retry interval. */
    private function admit_coverage_refresh(): string
    {
        if (! current_user_can(Access::MANAGE_SETTINGS)
            || 'POST' !== sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''))) {
            wp_die(esc_html__('You are not allowed to refresh coverage.', 'encypher-provenance'));
        }
        check_admin_referer('encypher_coverage_refresh');
        if (null === CoverageProjection::generation()) {
            return 'unavailable';
        }
        $token = OptionLock::acquire('encypher_coverage_refresh_admission', 30);
        $result = 'busy';
        if (null !== $token) {
            $scheduled = CoverageProjection::request_repair(true);
            $this->coverage_force_refresh = true;
            try {
                $this->get_local_coverage_summary(get_option('encypher_provenance_settings', []));
                $result = $scheduled ? 'requested' : 'unavailable';
            } finally {
                $this->coverage_force_refresh = false;
            }
        }
        return $result;
    }

    /**
     * Whether the query this request just ran through wpdb failed.
     *
     * wpdb clears last_error when it starts each query, so this reads the
     * outcome of the most recent one.
     */
    private static function database_error(): bool
    {
        global $wpdb;
        return is_object($wpdb) && isset($wpdb->last_error) && '' !== (string) $wpdb->last_error;
    }

    /** Items named on the Status screen before the publisher is sent to a list. */
    private const STATUS_ITEM_LIMIT = 5;

    /**
     * The canonical states the Status screen counts, names and links to.
     *
     * Each is selected by the predicate `Posts > filter by` runs, so a count
     * on the panel and the list behind its link are the same query.
     */
    private const FOCUS_STATES = ['needs_attention', 'signing', 'edited', 'not_signed'];

    /** Operations whose failures are signing work the focus card lists. */
    private const FOCUS_SIGN_OPERATIONS = [
        'auto_sign',
        'manual_sign',
        'rich_media',
        'post_media',
        'batch_sign',
        'protected_publish',
        'queue',
        'queue_expiration',
    ];

    /**
     * Whether the focus card already names this failure's article.
     *
     * Published content of an eligible type, whose canonical state is
     * needs_attention, failing a signing operation, is exactly what the focus
     * list selects. Everything else, a connection failure, a reader check, a
     * VIP purge, an attachment, stays in recovery.
     *
     * @param array<string,mixed> $failure        One recent-failure row.
     * @param list<string>        $eligible_types Eligible public post types.
     */
    private static function focus_card_owns_failure(array $failure, array $eligible_types): bool
    {
        $post_id = (int) ($failure['post_id'] ?? 0);
        if ($post_id < 1 || [] === $eligible_types) {
            return false;
        }
        if (! in_array((string) ($failure['operation'] ?? ''), self::FOCUS_SIGN_OPERATIONS, true)) {
            return false;
        }
        $post_type = function_exists('get_post_type') ? (string) get_post_type($post_id) : '';
        if (! in_array($post_type, $eligible_types, true)) {
            return false;
        }
        $post = function_exists('get_post') ? get_post($post_id) : null;
        if (! $post || 'publish' !== (string) ($post->post_status ?? '')) {
            return false;
        }

        return 'needs_attention' === (string) ($failure['display_state'] ?? '');
    }

    /**
     * Published items in one canonical state: how many there are, the first
     * few of them, and one link per content type.
     *
     * Counts and per-type links retain the aggregate snapshot's authority.
     * Bounded native queries supply examples only. Linked native lists can
     * reflect changes made after the snapshot's capture time.
     *
     * @param array<string,mixed> $settings Plugin settings.
     * @param string              $state    Canonical display state to count.
     * @param int                 $limit    Most ids to name.
     * @return array<string,mixed> Counts, bounded IDs, links and snapshot availability.
     */
    public function content_state_items(
        array $settings,
        string $state,
        int $limit = self::STATUS_ITEM_LIMIT
    ): array {
        if (! in_array($state, self::FOCUS_STATES, true)) {
            return ['total' => 0, 'post_ids' => [], 'items' => [], 'links' => []];
        }
        $summary = $this->get_local_coverage_summary($settings);
        $result = $summary['live'][$state];
        $result['post_ids'] = array_slice($result['post_ids'], 0, max(1, min(self::STATUS_ITEM_LIMIT, $limit)));
        return $result;
    }

    /** Link to the same state expression, explicitly scoped to published content. */
    private static function provenance_filter_url(string $post_type, string $state): string
    {
        return (string) add_query_arg(
            [
                'post_type'           => $post_type,
                'post_status'         => 'publish',
                'encypher_provenance' => $state,
            ],
            admin_url('edit.php')
        );
    }

    /**
     * Turn the ids one state named into the rows the card renders.
     *
     * @param array<string,mixed> $settings Plugin settings.
     * @param list<int>           $post_ids Ids the state query returned.
     * @return list<array<string,mixed>>
     */
    public function status_items(array $settings, string $state, array $post_ids): array
    {
        if ([] === $post_ids) {
            return [];
        }
        $retry_url = function_exists('rest_url')
            ? rest_url('encypher-provenance/v1/retry')
            : '/wp-json/encypher-provenance/v1/retry';
        $account_link_required = self::account_link_required();
        $items = [];
        foreach ($post_ids as $post_id) {
            $items[] = $this->status_item((int) $post_id, $state, $settings, $retry_url, $account_link_required);
        }

        return $items;
    }

    /**
     * Every published id in one state, up to a bound: the same query the
     * card's link runs, so recovery hides only what that link accounts for.
     *
     * @param array<string,mixed> $settings Plugin settings.
     * @return list<int>
     */
    public function content_state_post_ids(array $settings, string $state, int $limit = 200): array
    {
        if (! in_array($state, self::FOCUS_STATES, true) || ! class_exists('WP_Query')) {
            return [];
        }
        $ids = [];
        foreach (array_keys($this->eligible_public_post_types($settings)) as $post_type) {
            $remaining = min(200, max(1, $limit)) - count($ids);
            if ($remaining < 1) {
                break;
            }
            $query = $this->provenance_state_query($post_type, $state, $remaining);
            foreach ((array) $query->posts as $found_id) {
                $ids[] = (int) $found_id;
            }
        }

        return $ids;
    }

    /** Bounded examples selected by the same SQL state as the aggregate. */
    private function provenance_state_query(string $post_type, string $state, int $limit): \WP_Query
    {
        return new \WP_Query([
            'post_type'              => $post_type,
            'post_status'            => 'publish',
            'posts_per_page'         => $limit,
            'fields'                 => 'ids',
            'ignore_sticky_posts'    => true,
            'no_found_rows'          => true,
            'cache_results'          => false,
            'update_post_term_cache' => false,
            'encypher_coverage_state' => $state,
            'encypher_coverage_as_of' => $this->coverage_as_of ?? time(),
        ]);
    }

    /**
     * One named item: its title, its editor, why it is listed, and the action
     * it can actually take.
     *
     * The reason and the action come from the same recorded failure the
     * editor's own box reads, and from the one resolver that decides whether
     * a code can be retried at all. An item that cannot be retried is never
     * offered a Retry.
     *
     * @param array<string,mixed> $settings Plugin settings.
     * @return array<string,mixed>
     */
    private function status_item(
        int $post_id,
        string $state,
        array $settings,
        string $retry_url,
        bool $account_link_required
    ): array {
        $title = function_exists('get_the_title') ? self::safe_failure_text((string) get_the_title($post_id), 100) : '';
        if ('' === $title) {
            /* translators: %d: WordPress content ID. */
            $title = sprintf(__('Content #%d', 'encypher-provenance'), $post_id);
        }
        $edit_url = function_exists('get_edit_post_link') ? (string) get_edit_post_link($post_id, 'raw') : '';
        if ('' === $edit_url) {
            $edit_url = admin_url('post.php?post=' . $post_id . '&action=edit');
        }
        $waiting = self::signing_wait_sentence($post_id);
        // A retraction is a deliberate act, not work owed: the publisher
        // withdrew that signature. Offering to sign it again here would undo
        // a decision with one click.
        $retracted = class_exists(ContentStatus::class)
            && ContentStatus::is_revoked((string) get_post_meta($post_id, '_encypher_provenance_status', true));
        $facts = 'needs_attention' === $state
            ? self::recorded_failure($post_id)
            : ['code' => '', 'message' => '', 'retryable' => null, 'delivery_failed' => false];
        // The same resolver the editor and recovery read: it decides the
        // sentence, whether a Retry appears, and the action a spent
        // allowance offers beside it.
        $resolution = self::failure_resolution($facts);
        $can_act = '' === $waiting
            && ! $retracted
            && 'signing' !== $state
            && ! $account_link_required
            && ('needs_attention' !== $state || $resolution['retryable'])
            && ! $facts['delivery_failed']
            && (! function_exists('current_user_can') || current_user_can('edit_post', $post_id));

        return [
            'post_id'  => $post_id,
            'title'    => $title,
            'edit_url' => $edit_url,
            'reason'   => $retracted
                ? __('You withdrew this article\'s signature. Nothing will sign it again until you ask for it.', 'encypher-provenance')
                : ('' !== $waiting
                    ? $waiting
                    : $this->status_item_reason($post_id, $state, $settings, $facts, $resolution)),
            'waiting'  => $waiting,
            'retracted' => $retracted,
            'can_retry' => $can_act,
            'retry_url' => $retry_url,
            'technical_reason' => $retracted ? '' : self::safe_failure_text((string) $facts['message'], 160),
            'quota_action' => $retracted ? ['label' => '', 'url' => ''] : $resolution['quota_action'],
            'action_label' => self::status_item_action_label($state),
        ];
    }

    /** What pressing the button on one named item does. */
    private static function status_item_action_label(string $state): string
    {
        if ('not_signed' === $state) {
            // Nobody has signed this yet, so there is nothing to retry.
            return __('Sign with Encypher', 'encypher-provenance');
        }
        if ('edited' === $state) {
            // The last signature succeeded; the text moved on from it.
            return __('Sign again', 'encypher-provenance');
        }

        return __('Retry signing', 'encypher-provenance');
    }

    /**
     * The failure this article carries, read in one place.
     *
     * The stored publication record keeps its failure at the top level,
     * `error_code` and `error_message`, which is where PublicationAssurance
     * writes it. Only when that record names nothing is the recorded signing
     * error read. Both editors and the Status card read this one helper, so
     * a failure cannot be described one way on the article and another on the
     * panel.
     *
     * @return array{code:string,message:string,at:int,retryable:bool|null,delivery_failed:bool}
     */
    public static function recorded_failure(int $post_id): array
    {
        $assurance = get_post_meta($post_id, '_encypher_publication_assurance', true);
        $assurance = is_array($assurance) ? $assurance : [];
        $delivery_failed = in_array(
            (string) ($assurance['state'] ?? ''),
            ['public_delivery_failed', 'live_verification_failed'],
            true
        ) || 'failed' === (string) ($assurance['publish_facts']['public_delivery_state'] ?? '');

        $failure = [
            'code' => (string) ($assurance['error_code'] ?? ''),
            'message' => (string) ($assurance['error_message'] ?? ''),
            // PublicationAssurance stamps the failure with an ISO time.
            'at' => strtotime((string) ($assurance['failed_at'] ?? '')) ?: 0,
        ];
        if ('' === $failure['code'] && '' === $failure['message']) {
            $recorded = get_post_meta($post_id, '_encypher_last_sign_error', true);
            $failure = is_array($recorded) ? $recorded : $failure;
        }
        $code = strtolower((string) ($failure['code'] ?? $failure['error_code'] ?? ''));
        if ('' === $code) {
            // A stored status that is itself a failure stands in for a code
            // nobody recorded. A healthy status is not a failure and names
            // nothing: reading it as one told a signed article that signing
            // could not finish.
            $status = strtolower((string) get_post_meta($post_id, '_encypher_provenance_status', true));
            $code = in_array($status, ContentStatus::FAILED_STATUSES, true) ? $status : '';
        }

        return [
            'code' => $code,
            'message' => (string) ($failure['message'] ?? ''),
            // When this failure was recorded, in Unix seconds, or 0 when the
            // record does not say. The signing route compares it with the
            // article's own modification time: a refusal describes the bytes
            // it was given, and an edit gives it different ones.
            'at' => max(0, (int) ($failure['at'] ?? ($failure['time'] ?? 0))),
            // A stored null means the record classified nothing, which is not
            // the same as classifying it as not retryable.
            'retryable' => isset($failure['retryable']) ? (bool) $failure['retryable'] : null,
            'delivery_failed' => $delivery_failed,
        ];
    }

    /**
     * Why one item is listed, in the words a publisher can act on.
     *
     * Failures reuse the one resolver the editor screens already read, so a
     * code reads the same everywhere and the sentence always matches whether
     * a Retry is offered beside it.
     *
     * @param array<string,mixed> $settings Plugin settings.
     * @param array{code:string,message:string,retryable:bool|null,delivery_failed:bool} $facts
     * @param array{sentence:string,retryable:bool,quota_action:array{label:string,url:string}} $resolution
     */
    private function status_item_reason(
        int $post_id,
        string $state,
        array $settings,
        array $facts,
        array $resolution
    ): string {
        if ('signing' === $state) {
            return __('Signing is running for this item. Nothing to do until it finishes.', 'encypher-provenance');
        }
        if ('edited' === $state) {
            return __('Edited since it was last signed. The public version still carries the older signed record.', 'encypher-provenance');
        }
        if ('not_signed' === $state) {
            if (array_key_exists('auto_mark_on_publish', $settings) && empty($settings['auto_mark_on_publish'])) {
                return __('Signing on publish is off for this site, so no signature has been requested for this item.', 'encypher-provenance');
            }
            $post = function_exists('get_post') ? get_post($post_id) : null;
            $published_at = strtotime((string) ($post->post_date_gmt ?? '') . ' UTC');
            $connected_at = strtotime((string) ($settings['connected_at'] ?? ''));
            if (false !== $published_at && false !== $connected_at && $published_at < $connected_at) {
                return __('Published before this site was connected to Encypher.', 'encypher-provenance');
            }
            return __('No signing attempt has been recorded for this item yet.', 'encypher-provenance');
        }
        if ($facts['delivery_failed']) {
            return (string) self::named_failure_message('public_delivery_failed');
        }

        return $resolution['sentence'];
    }

    /**
     * Every situation the Status screen can lead with, in the order the work
     * has to happen.
     *
     * Nothing signs while the connection is broken; retries queued behind a
     * stalled worker go nowhere; an article whose signing failed is more
     * urgent than one nobody has asked for yet. A row names the fact that
     * raises it ("!" means the fact is absent or zero), who owns the
     * headline, the tone the card carries, the canonical state whose items it
     * names, and the actions it offers in order. The last row carries no fact
     * and leads only when nothing else is raised.
     *
     * Adding a situation is this row plus its sentences in
     * status_focus_copy(); nothing else decides the order.
     */
    private const SITUATIONS = [
        'account_link'  => ['fact' => 'account_link_required', 'owner' => 'connection', 'tone' => 'action',   'item_state' => '',                'actions' => []],
        'connection'    => ['fact' => '!connection_healthy',   'owner' => 'connection', 'tone' => 'check',    'item_state' => '',                'actions' => []],
        'coverage_unavailable' => ['fact' => 'coverage_read_failed', 'owner' => 'work', 'tone' => 'check', 'item_state' => '', 'actions' => []],
        'coverage_incomplete' => ['fact' => 'coverage_incomplete', 'owner' => 'work', 'tone' => 'check', 'item_state' => '', 'actions' => []],
        'queue_stalled' => ['fact' => 'queue_stalled',         'owner' => 'work',       'tone' => 'action',   'item_state' => '',                'actions' => ['review_queue']],
        'reader'        => ['fact' => 'reader_broken',         'owner' => 'work',       'tone' => 'action',   'item_state' => '',                'actions' => ['review_reader']],
        'attention'     => ['fact' => 'attention',             'owner' => 'work',       'tone' => 'action',   'item_state' => 'needs_attention', 'actions' => ['retry_attention', 'review_attention']],
        'edited'        => ['fact' => 'edited',                'owner' => 'work',       'tone' => 'notice',   'item_state' => 'edited',          'actions' => ['sign_edited', 'review_edited']],
        'queue_failed'  => ['fact' => 'queue_failed',          'owner' => 'work',       'tone' => 'action',   'item_state' => '',                'actions' => ['review_queue']],
        'failures'      => ['fact' => 'active_failures',       'owner' => 'work',       'tone' => 'action',   'item_state' => '',                'actions' => ['review_failures']],
        'entitlements'  => ['fact' => '!capabilities_current', 'owner' => 'connection', 'tone' => 'check',    'item_state' => '',                'actions' => []],
        'progress'      => ['fact' => 'signing',               'owner' => 'work',       'tone' => 'progress', 'item_state' => 'signing',         'actions' => ['review_signing']],
        'unsigned'      => ['fact' => 'unsigned',              'owner' => 'work',       'tone' => 'notice',   'item_state' => 'not_signed',      'actions' => ['sign_unsigned', 'archive_signing']],
        'healthy'       => ['fact' => 'coverage_total',        'owner' => 'work',       'tone' => 'healthy',  'item_state' => '',                'actions' => []],
        'ready'         => ['fact' => '',                      'owner' => 'work',       'tone' => 'healthy',  'item_state' => '',                'actions' => []],
    ];

    /** Actions the Status screen runs itself, rather than navigating to. */
    private const SCREEN_ACTIONS = ['retry_attention', 'sign_edited', 'sign_unsigned'];

    /**
     * Decide what the Status screen leads with, and what the publisher should
     * do first.
     *
     * Pure: every input is an already-counted fact, so the choice can be
     * exercised without WordPress. Connection facts own the tone only when
     * the connection or the account is the problem, so a healthy workspace is
     * never the first thing a publisher suspects.
     *
     * @param array<string,mixed> $facts Counted status facts.
     * @return array{state:string,owner:string,tone:string,item_state:string,title:string,message:string,actions:list<array{key:string,label:string,url:string}>}
     */
    public static function status_focus(array $facts): array
    {
        $urls = is_array($facts['urls'] ?? null) ? $facts['urls'] : [];
        $situations = [];
        foreach (self::SITUATIONS as $slug => $situation) {
            if (self::situation_is_raised((string) $situation['fact'], $facts)) {
                $situations[] = $slug;
            }
        }
        if ([] === $situations) {
            $situations[] = 'ready';
        }
        $leading = self::SITUATIONS[$situations[0]];
        $item_state = (string) $leading['item_state'];
        // Every situation that names items counts them in its own fact.
        $total = '' === $item_state ? 0 : max(0, (int) ($facts[(string) $leading['fact']] ?? 0));
        // How many the card will name, and how many of those a bulk control
        // can actually act on. The caller passes both once it has built the
        // items; before that the card assumes every item it can name is one
        // it can act on.
        $named = isset($facts['named']) ? max(0, (int) $facts['named']) : min($total, self::STATUS_ITEM_LIMIT);
        $actionable = isset($facts['actionable']) ? max(0, (int) $facts['actionable']) : $named;
        $overflow = $total > $named;
        // One link per content type, when the card has more items than it
        // names and they are spread across types. A single "Review all"
        // would send the publisher to one type's list holding fewer than the
        // number beside it.
        $links = is_array($facts['links'] ?? null) ? array_values($facts['links']) : [];
        $review_set = $overflow && count($links) > 1 ? $links : [];

        // Only the leading situation shows its items, so only the leading
        // situation may offer to act on them. A bulk control for a list the
        // screen is not displaying asks a publisher to trust a count.
        $actions = [];
        foreach ($situations as $index => $slug) {
            $keys = (array) self::SITUATIONS[$slug]['actions'];
            if (0 === $index && $overflow) {
                // More items than the card names: the list that holds all of
                // them leads, and the bulk control follows, labelled with
                // what it really touches.
                $keys = array_reverse($keys);
            }
            foreach ($keys as $key) {
                if (in_array($key, self::SCREEN_ACTIONS, true)
                    && (0 !== $index
                        || ! empty($facts['account_link_required'])
                        // Nothing on the card can be acted on, so there is
                        // nothing for a bulk control to do.
                        || $actionable < 1)
                ) {
                    continue;
                }
                if (0 === $index && [] !== $review_set
                    && in_array($key, ['review_attention', 'review_edited'], true)
                ) {
                    foreach ($review_set as $review_link) {
                        $type_key = 'review_type_' . (string) $review_link['post_type'];
                        if (isset($actions[$type_key]) || count($actions) >= 3) {
                            continue;
                        }
                        $actions[$type_key] = [
                            'key' => $type_key,
                            'label' => sprintf(
                                /* translators: 1: post-type label, 2: item count. */
                                __('Review %1$s (%2$s)', 'encypher-provenance'),
                                (string) $review_link['label'],
                                number_format_i18n((int) $review_link['count'])
                            ),
                            'url' => (string) $review_link['url'],
                        ];
                    }
                    continue;
                }
                $action = self::status_focus_action((string) $key, $urls, $named, $actionable, $total, $links, ! empty($facts['queue_card_visible']));
                // Deduplicate on the action an entry resolves to, not the key
                // that asked for it: two situations can send the publisher to
                // the same place (a stalled queue and signing in progress both
                // resolve to the background-work card), and that is one button.
                if (null === $action || isset($actions[$action['key']]) || count($actions) >= 3) {
                    continue;
                }
                $actions[$action['key']] = $action;
            }
        }

        return self::status_focus_copy($situations[0], $facts) + [
            'owner'      => (string) $leading['owner'],
            'tone'       => (string) $leading['tone'],
            'item_state' => $item_state,
            'actions'    => array_values($actions),
        ];
    }

    /**
     * Whether one situation's fact is true of this site.
     *
     * @param array<string,mixed> $facts Counted status facts.
     */
    private static function situation_is_raised(string $fact, array $facts): bool
    {
        if ('' === $fact) {
            return false;
        }
        if (str_starts_with($fact, '!')) {
            return empty($facts[substr($fact, 1)]);
        }

        return ! empty($facts[$fact]);
    }

    /**
     * One action: its label, and where it goes. An empty URL is a control the
     * Status screen renders itself. A navigation action whose destination the
     * caller could not resolve is dropped, because a button that goes nowhere
     * is worse than no button.
     *
     * @param array<string,string> $urls       Destinations resolved by the caller.
     * @param int                  $actionable How many listed items can be acted on.
     * @param int                  $total      How many that state holds.
     * @param list<array{post_type:string,label:string,count:int,url:string}> $links
     * @return array{key:string,label:string,url:string}|null
     */
    private static function status_focus_action(string $key, array $urls, int $named, int $actionable, int $total, array $links = [], bool $queue_card_visible = false): ?array
    {
        switch ($key) {
            case 'review_queue':
                return ['key' => $key, 'label' => __('Review background work', 'encypher-provenance'), 'url' => '#encypher-queue-title'];
            case 'review_signing':
                // The background-work card is where this would go, and it is
                // only on the page when there is queued or failed work. With
                // no card to scroll to, the signing list is the real answer.
                if ($queue_card_visible) {
                    return ['key' => 'review_queue', 'label' => __('Review background work', 'encypher-provenance'), 'url' => '#encypher-queue-title'];
                }
                $signing_url = (string) ($urls['signing'] ?? '');
                return '' === $signing_url ? null : ['key' => $key, 'label' => __('Review what is signing', 'encypher-provenance'), 'url' => $signing_url];
            case 'review_reader':
                return ['key' => $key, 'label' => __('Review reader checks', 'encypher-provenance'), 'url' => (string) ($urls['reader'] ?? '#encypher-health-title')];
            case 'review_failures':
                return ['key' => $key, 'label' => __('Review recovery steps', 'encypher-provenance'), 'url' => '#encypher-recent-failures-title'];
            case 'retry_attention':
                return [
                    'key' => $key,
                    'label' => sprintf(
                        /* translators: %s: number of listed articles the button retries. */
                        _n('Retry this %s article', 'Retry these %s articles', $actionable, 'encypher-provenance'),
                        number_format_i18n($actionable)
                    ),
                    'url' => '',
                ];
            case 'sign_edited':
                return [
                    'key' => $key,
                    'label' => sprintf(
                        /* translators: %s: number of listed articles the button signs again. */
                        _n('Sign this %s article again', 'Sign these %s articles again', $actionable, 'encypher-provenance'),
                        number_format_i18n($actionable)
                    ),
                    'url' => '',
                ];
            case 'sign_unsigned':
                return [
                    'key' => $key,
                    'label' => sprintf(
                        /* translators: %s: number of listed items the button signs. */
                        _n('Sign this %s item now', 'Sign these %s items now', $actionable, 'encypher-provenance'),
                        number_format_i18n($actionable)
                    ),
                    'url' => '',
                ];
            case 'review_attention':
            case 'review_edited':
                // One type holds them all, so one link is the whole list.
                $url = 1 === count($links) ? (string) $links[0]['url'] : '';
                return '' === $url ? null : [
                    'key' => $key,
                    'label' => $total > $named
                        ? sprintf(
                            /* translators: %s: total number of articles in this state. */
                            _n('Review all %s article', 'Review all %s articles', $total, 'encypher-provenance'),
                            number_format_i18n($total)
                        )
                        : __('Review these articles', 'encypher-provenance'),
                    'url' => $url,
                ];
            case 'archive_signing':
                $archive = (string) ($urls['archive'] ?? '');
                return '' === $archive ? null : ['key' => $key, 'label' => __('Open Archive signing', 'encypher-provenance'), 'url' => $archive];
        }

        return null;
    }

    /**
     * Headline and sentence for one situation.
     *
     * @param array<string,mixed> $facts Counted status facts.
     * @return array{state:string,title:string,message:string}
     */
    private static function status_focus_copy(string $situation, array $facts): array
    {
        $attention = max(0, (int) ($facts['attention'] ?? 0));
        $edited = max(0, (int) ($facts['edited'] ?? 0));
        $signing = max(0, (int) ($facts['signing'] ?? 0));
        $unsigned = max(0, (int) ($facts['unsigned'] ?? 0));

        switch ($situation) {
            case 'coverage_unavailable':
                return [
                    'state' => 'coverage_unavailable',
                    'title' => __('Content coverage could not be read', 'encypher-provenance'),
                    'message' => __('The local coverage snapshot is unavailable. Counts and percentages are withheld. Retry after checking database access and outstanding publication transactions.', 'encypher-provenance'),
                ];
            case 'coverage_incomplete':
                return [
                    'state' => 'coverage_incomplete',
                    'title' => __('Content coverage is incomplete', 'encypher-provenance'),
                    'message' => ! empty($facts['coverage_snapshot_changed'])
                        ? __('Coverage changed during this reading. Snapshot values are retained without a protected percentage. Reload to read a new snapshot.', 'encypher-provenance')
                        : __('Some published items have an unknown coverage state. Known counts are shown below; the protected percentage is withheld. Refresh coverage to retry deferred work after restoring memory headroom.', 'encypher-provenance'),
                ];
            case 'account_link':
                return [
                    'state' => 'account_link',
                    'title' => __('Connect your Encypher account', 'encypher-provenance'),
                    'message' => __('This site\'s credential is not linked to an Encypher account. Nothing can be signed until one is connected. Queued work is held, not lost.', 'encypher-provenance'),
                ];
            case 'connection':
                if (! empty($facts['credential_rejected'])) {
                    return [
                        'state' => 'connection',
                        'title' => __('Reconnect this site to Encypher', 'encypher-provenance'),
                        'message' => self::rejected_connection_message(),
                    ];
                }
                return [
                    'state' => 'connection',
                    'title' => __('Check the API connection', 'encypher-provenance'),
                    'message' => __('A credential is stored, but the connection has not passed its latest check.', 'encypher-provenance'),
                ];
            case 'entitlements':
                return [
                    'state' => 'entitlements',
                    'title' => __('Refresh what your account includes', 'encypher-provenance'),
                    'message' => __('Encypher has not told this site what your account includes, or the answer expired. Check the API connection to ask again. Until then, features that need an unlock stay off.', 'encypher-provenance'),
                ];
            case 'queue_stalled':
                return [
                    'state' => 'queue_stalled',
                    'title' => __('Background signing has stopped', 'encypher-provenance'),
                    'message' => __('Queued signing work has no recent worker activity. Process the queue now, then repair the WordPress cron schedule.', 'encypher-provenance'),
                ];
            case 'queue_failed':
                return [
                    'state' => 'queue_failed',
                    'title' => __('Background work needs recovery', 'encypher-provenance'),
                    'message' => __('Signing jobs on this site have failed. Open background work to see what is queued and what failed.', 'encypher-provenance'),
                ];
            case 'reader':
                return [
                    'state' => 'reader',
                    'title' => __('Reader checks are failing', 'encypher-provenance'),
                    'message' => __('Reader checks are failing or cannot complete. Review the reader path before treating this site as protected.', 'encypher-provenance'),
                ];
            case 'attention':
                return [
                    'state' => 'attention',
                    'title' => sprintf(
                        /* translators: %s: number of published articles whose signing needs attention. */
                        _n(
                            '%s published article needs attention',
                            '%s published articles need attention',
                            $attention,
                            'encypher-provenance'
                        ),
                        number_format_i18n($attention)
                    ),
                    'message' => __('Each article below says what went wrong and what to do.', 'encypher-provenance'),
                ];
            case 'edited':
                return [
                    'state' => 'edited',
                    'title' => sprintf(
                        /* translators: %s: number of published articles edited since they were signed. */
                        _n(
                            '%s published article changed since it was signed',
                            '%s published articles changed since they were signed',
                            $edited,
                            'encypher-provenance'
                        ),
                        number_format_i18n($edited)
                    ),
                    'message' => __('The public version still carries the older signed record. Sign them again to cover the current text.', 'encypher-provenance'),
                ];
            case 'failures':
                return [
                    'state' => 'failures',
                    'title' => __('Recent Encypher operations failed', 'encypher-provenance'),
                    'message' => __('The recovery steps are below.', 'encypher-provenance'),
                ];
            case 'progress':
                return [
                    'state' => 'progress',
                    'title' => __('Signing in progress', 'encypher-provenance'),
                    'message' => sprintf(
                        /* translators: 1: signing content count, 2: not-yet-signed content count. */
                        __('Signing now: %1$s. Not yet signed: %2$s.', 'encypher-provenance'),
                        number_format_i18n($signing),
                        number_format_i18n($unsigned)
                    ),
                ];
            case 'unsigned':
                return [
                    'state' => 'unsigned',
                    'title' => sprintf(
                        /* translators: %s: number of published items with no signed record yet. */
                        _n(
                            '%s published item has not been signed yet',
                            '%s published items have not been signed yet',
                            $unsigned,
                            'encypher-provenance'
                        ),
                        number_format_i18n($unsigned)
                    ),
                    'message' => __('Nothing is signing right now. Each item below says why it has no signature.', 'encypher-provenance'),
                ];
            case 'healthy':
                return [
                    'state' => 'healthy',
                    'title' => __('Protection is working', 'encypher-provenance'),
                    'message' => sprintf(
                        /* translators: 1: protected percentage, 2: protected content count, 3: eligible public content count. */
                        __('%1$d%% of eligible public content has a current signed record (%2$s of %3$s items).', 'encypher-provenance'),
                        max(0, (int) ($facts['coverage_percent'] ?? 0)),
                        number_format_i18n(max(0, (int) ($facts['coverage_protected'] ?? 0))),
                        number_format_i18n(max(0, (int) ($facts['coverage_total'] ?? 0)))
                    ),
                ];
        }

        return [
            'state' => 'ready',
            'title' => __('Ready to sign', 'encypher-provenance'),
            'message' => __('The connection is ready. Publish eligible content to start protecting it.', 'encypher-provenance'),
        ];
    }

    /**
     * WP-Cron is considered "not firing" when a due event is overdue by more
     * than this (seconds).
     */
    private const STALL_CRON_LAG = 300; // 5 minutes

    /**
     * Return actionable queue and worker diagnostics from the durable signing
     * queue, the recurring worker schedule, canonical signing leases, and
     * current failure meta.
     *
     * Pending work is stalled as soon as a due job's worker lease goes stale.
     * This catches a dead worker before a much older cron-overdue threshold.
     * A due job with no lease at all, such as a retry after backoff, a
     * backfill row or a migrated legacy row, has simply not been picked up
     * yet. It is stalled only when no worker is due within the cron grace or
     * the scheduled worker is overdue.
     *
     * @return array<string,mixed>
     */
    public static function detect_queue_stall(): array
    {
        $now = time();
        $capacity = class_exists(SigningQueue::class) ? SigningQueue::capacity($now) : [];
        $pending = max(0, (int) ($capacity['pending'] ?? 0));
        $next_due = max(0, (int) ($capacity['next_due_at'] ?? 0));
        $worker_at = max(0, (int) ($capacity['worker_scheduled_at'] ?? 0));
        // The next attempt is whichever comes later: the moment the oldest job
        // is due, and the next time a worker actually runs.
        $next_attempt = $pending > 0 ? max($next_due, $worker_at) : 0;
        $last_heartbeat = 0;
        $has_fresh_heartbeat = false;
        $has_stale_lease = false;
        $due_ids = class_exists(SigningQueue::class)
            ? SigningQueue::due_post_ids($now, 25)
            : [];
        foreach ($due_ids as $post_id) {
            $lease = get_post_meta((int) $post_id, '_encypher_signing_in_progress', true);
            $heartbeat = is_array($lease)
                ? max(0, (int) ($lease['heartbeat_at'] ?? 0))
                : (is_numeric($lease) ? max(0, (int) $lease) : 0);
            $last_heartbeat = max($last_heartbeat, $heartbeat);
            if (! empty($lease)) {
                if (SigningStatus::flag_is_stale($lease, $now)) {
                    $has_stale_lease = true;
                } else {
                    $has_fresh_heartbeat = true;
                }
            }
        }
        // A scheduled worker that has not come due yet is healthy progress,
        // not a stall: backoff and quota holds are supposed to wait.
        $worker_pending = $worker_at > 0 && ($worker_at - $now) <= (self::STALL_CRON_LAG + 60);
        $worker_overdue = $worker_at > 0 && ($now - $worker_at) > self::STALL_CRON_LAG;
        // Due work nobody has leased yet, with a worker on its way.
        $awaiting_worker = ! $has_stale_lease && $worker_pending && ! $worker_overdue;

        $failed_count = 0;
        $last_failure_attempt = 0;
        if (class_exists('WP_Query')) {
            $failed_query = new \WP_Query([
                'post_type'      => 'any',
                'post_status'    => 'any',
                'posts_per_page' => 1,
                'fields'         => 'ids',
                'no_found_rows'  => false,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded on-demand queue diagnostic.
                'meta_query'     => [
                    ['key' => '_encypher_last_sign_error', 'compare' => 'NOT IN', 'value' => ['', '0', 'b:0;', 'a:0:{}']],
                ],
            ]);
            $failed_count = max(0, (int) $failed_query->found_posts);
            $failed_ids = is_array($failed_query->posts) ? $failed_query->posts : [];
            if (! empty($failed_ids)) {
                $failure = get_post_meta((int) $failed_ids[0], '_encypher_last_sign_error', true);
                $raw_failure_time = is_array($failure) ? ($failure['time'] ?? 0) : 0;
                $parsed_failure_time = is_numeric($raw_failure_time)
                    ? (int) $raw_failure_time
                    : strtotime((string) $raw_failure_time);
                $last_failure_attempt = false === $parsed_failure_time ? 0 : max(0, $parsed_failure_time);
            }
        }

        $scan = class_exists(MediaScan::class) ? MediaScan::get_state() : ['status' => 'idle'];
        $scan_running = 'running' === ($scan['status'] ?? '');
        $scan_updated = $scan_running ? strtotime((string) ($scan['updated_at'] ?? '')) : false;
        $scan_fresh = $scan_running
            && false !== $scan_updated
            && ($now - (int) $scan_updated) <= SigningStatus::STALE_AFTER_SECONDS;
        $scan_next = $scan_running && function_exists('wp_next_scheduled')
            ? wp_next_scheduled(MediaScan::CRON_HOOK)
            : false;

        $due_now = max(0, (int) ($capacity['due_now'] ?? 0));
        $result = [
            'stalled'             => false,
            'reason'              => '',
            'pending_count'       => $pending + ($scan_running ? 1 : 0),
            'failed_count'        => $failed_count,
            'deferred_pending'    => $pending,
            'queue_due_now'       => $due_now,
            'queue_by_state'      => is_array($capacity['by_state'] ?? null) ? $capacity['by_state'] : [],
            'jobs_per_minute'     => max(0, (int) ($capacity['jobs_per_minute'] ?? 0)),
            'estimated_drain_minutes' => max(0, (int) ($capacity['estimated_drain_minutes'] ?? 0)),
            'oldest_deferred_age' => $next_due > 0 ? max(0, $now - $next_due) : 0,
            'scan_running'        => $scan_running,
            'cron_lag'            => 0,
            'heartbeat_fresh'     => $has_fresh_heartbeat || $scan_fresh || ($due_now < 1 && $worker_pending) || $awaiting_worker,
            'heartbeat_at'        => $last_heartbeat > 0
                ? gmdate('c', $last_heartbeat)
                : ($scan_updated ? gmdate('c', (int) $scan_updated) : ''),
            'last_attempt_at'     => max($last_heartbeat, $last_failure_attempt) > 0
                ? gmdate('c', max($last_heartbeat, $last_failure_attempt))
                : (string) ($scan['updated_at'] ?? ''),
            'next_attempt_at'     => $next_attempt > 0
                ? gmdate('c', max($next_attempt, $now))
                : ($scan_next ? gmdate('c', (int) $scan_next) : ''),
        ];

        if ($due_now > 0 && ! $has_fresh_heartbeat && ($has_stale_lease || ! $worker_pending)) {
            $result['stalled'] = true;
            $result['reason'] = 'worker_heartbeat';
        } elseif ($scan_running && ! $scan_fresh) {
            $result['stalled'] = true;
            $result['reason'] = 'media_scan_heartbeat';
        } elseif ($scan_running && false === $scan_next) {
            $result['stalled'] = true;
            $result['reason'] = 'media_scan';
        } elseif ($due_now > 0 && $worker_overdue) {
            $result['stalled'] = true;
            $result['reason'] = 'deferred_sign';
            $result['cron_lag'] = $now - $worker_at;
        } elseif ($pending > 0 && 0 === $worker_at) {
            // Work is owed and no worker is scheduled to pick it up.
            $result['stalled'] = true;
            $result['reason'] = 'deferred_sign';
        } elseif ($scan_next && ($now - (int) $scan_next) > self::STALL_CRON_LAG) {
            $result['stalled'] = true;
            $result['reason'] = 'media_scan';
            $result['cron_lag'] = $now - (int) $scan_next;
        }

        return $result;
    }

    /**
     * Successful public checks derived from canonical reader verdicts.
     *
     * New outcome maps count only trusted and valid_untrusted as successful.
     * Legacy hit counters remain a migration fallback until the first outcome
     * map is written.
     *
     * @return array{recent:int,lifetime:int,available:bool}
     */
    public function get_public_verification_stats(): array
    {
        if (function_exists('wp_using_ext_object_cache') && ! wp_using_ext_object_cache()) {
            return ['recent' => 0, 'lifetime' => 0, 'available' => false];
        }

        $available = true;
        $daily = self::verification_daily_map(30, $available);
        $outcomes = get_option('encypher_verify_outcomes', null);
        if (null !== $outcomes) {
            if (! is_array($outcomes)) {
                $available = false;
                $lifetime = 0;
            } else {
                foreach (['trusted', 'valid_untrusted'] as $key) {
                    if (array_key_exists($key, $outcomes) && ! is_numeric($outcomes[$key])) {
                        $available = false;
                    }
                }
                $lifetime = max(0, (int) ($outcomes['trusted'] ?? 0))
                    + max(0, (int) ($outcomes['valid_untrusted'] ?? 0));
            }
        } else {
            $legacy_lifetime = get_option('encypher_verify_hits', null);
            if (null !== $legacy_lifetime && ! is_numeric($legacy_lifetime)) {
                $available = false;
            }
            $lifetime = null === $legacy_lifetime ? 0 : max(0, (int) $legacy_lifetime);
        }

        return [
            'recent' => array_sum($daily),
            'lifetime' => $lifetime,
            'available' => $available,
        ];
    }

    /**
     * Trailing-window canonical reader successes, with legacy fallback.
     *
     * @param int       $days      Number of trailing days to include (>= 1), oldest first.
     * @param bool|null $available Receives whether every present counter had a valid numeric shape.
     * @return array<string,int> Map of 'Y-m-d' => success count, oldest first.
     */
    public static function verification_daily_map(int $days, ?bool &$available = null): array
    {
        $days = max(1, $days);
        $available = true;
        $legacy_raw = get_option('encypher_verify_hits_daily', null);
        if (null !== $legacy_raw && ! is_array($legacy_raw)) {
            $available = false;
        }
        $legacy = is_array($legacy_raw) ? $legacy_raw : [];

        $map = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $ts = time() - ($i * 86400);
            $ymd = gmdate('Y-m-d', $ts);
            $outcomes = get_option('encypher_verify_outcomes_' . $ymd, null);
            if (null !== $outcomes) {
                if (! is_array($outcomes)) {
                    $available = false;
                    $map[$ymd] = 0;
                    continue;
                }
                foreach (['trusted', 'valid_untrusted'] as $key) {
                    if (array_key_exists($key, $outcomes) && ! is_numeric($outcomes[$key])) {
                        $available = false;
                    }
                }
                $map[$ymd] = max(0, (int) ($outcomes['trusted'] ?? 0))
                    + max(0, (int) ($outcomes['valid_untrusted'] ?? 0));
                continue;
            }
            $per_day_raw = get_option('encypher_verify_hits_day_' . gmdate('Ymd', $ts), null);
            if (null !== $per_day_raw && ! is_numeric($per_day_raw)) {
                $available = false;
            }
            $legacy_day_raw = $legacy[$ymd] ?? null;
            if (null !== $legacy_day_raw && ! is_numeric($legacy_day_raw)) {
                $available = false;
            }
            $per_day = is_numeric($per_day_raw) ? (int) $per_day_raw : 0;
            $legacy_day = is_numeric($legacy_day_raw) ? (int) $legacy_day_raw : 0;
            $map[$ymd] = max(0, $per_day) + max(0, $legacy_day);
        }

        return $map;
    }

    /**
     * Aggregate attachment provenance states without loading attachment IDs.
     *
     * @return array<string,int|string>
     */
    private function media_coverage_counts(): array
    {
        $counts = [
            'carries' => 0,
            'none' => 0,
            'unscanned' => 0,
            'unavailable' => 0,
            'in_progress' => 0,
            'needs_attention' => 0,
            'filter_url' => '',
            'review_url' => '',
            'available' => false,
        ];
        global $wpdb;
        if (
            is_object($wpdb)
            && isset($wpdb->posts, $wpdb->postmeta)
            && method_exists($wpdb, 'get_results')
        ) {
            $sql = "SELECT
                CASE
                    WHEN facts.signing_active = 1
                        OR facts.provenance_status IN ('queued','signing','retrying')
                        OR facts.delivery_state = 'signed_local_pending_purge'
                        THEN 'in_progress'
                    WHEN facts.identity_stale = 1
                        OR facts.has_error = 1
                        OR facts.delivery_state = 'purge_failed'
                        THEN 'needs_attention'
                    WHEN facts.provenance_status IN ('signed','verified','c2pa_protected','c2pa_verified')
                        OR facts.source_detected = 1
                        THEN 'carries'
                    WHEN facts.scan_unavailable = 1 THEN 'unavailable'
                    WHEN facts.scan_complete = 1 THEN 'none'
                    ELSE 'unscanned'
                END AS state,
                COUNT(*) AS total
            FROM {$wpdb->posts} p
            LEFT JOIN (
                SELECT post_id,
                    MAX(CASE WHEN meta_key = '_encypher_provenance_status' THEN meta_value ELSE '' END) AS provenance_status,
                    MAX(CASE WHEN meta_key = '_encypher_public_delivery_state' THEN meta_value ELSE '' END) AS delivery_state,
                    MAX(CASE WHEN meta_key = '_encypher_signing_in_progress'
                        AND meta_value NOT IN ('','0','b:0;','a:0:{}') THEN 1 ELSE 0 END) AS signing_active,
                    MAX(CASE WHEN meta_key = '_encypher_last_sign_error'
                        AND meta_value NOT IN ('','0','b:0;','a:0:{}') THEN 1 ELSE 0 END) AS has_error,
                    MAX(CASE WHEN meta_key = '_encypher_media_identity_stale'
                        AND meta_value NOT IN ('','0','b:0;') THEN 1 ELSE 0 END) AS identity_stale,
                    MAX(CASE WHEN meta_key = '_encypher_source_has_c2pa'
                        AND meta_value IN ('1','b:1;') THEN 1 ELSE 0 END) AS source_detected,
                    MAX(CASE WHEN meta_key = '_encypher_source_scan_unavailable'
                        AND meta_value NOT IN ('','0','b:0;','a:0:{}') THEN 1 ELSE 0 END) AS scan_unavailable,
                    MAX(CASE WHEN
                        (meta_key = '_encypher_media_scan_status' AND meta_value = 'scanned')
                        OR (meta_key IN ('_encypher_source_scanned_at','_encypher_source_file_hash') AND meta_value <> '')
                        THEN 1 ELSE 0 END) AS scan_complete
                FROM {$wpdb->postmeta}
                WHERE meta_key IN (
                    '_encypher_provenance_status',
                    '_encypher_public_delivery_state',
                    '_encypher_signing_in_progress',
                    '_encypher_last_sign_error',
                    '_encypher_media_identity_stale',
                    '_encypher_source_has_c2pa',
                    '_encypher_source_scan_unavailable',
                    '_encypher_media_scan_status',
                    '_encypher_source_scanned_at',
                    '_encypher_source_file_hash'
                )
                GROUP BY post_id
            ) facts ON facts.post_id = p.ID
            WHERE p.post_type = 'attachment' AND p.post_status = 'inherit'
            GROUP BY state";
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- static cached admin aggregate over plugin-owned facts.
            $rows = $wpdb->get_results($sql, ARRAY_A);
            $counts['available'] = is_array($rows) && ! self::database_error();
            if (! is_array($rows) || self::database_error()) {
                $this->coverage_read_failed = true;
                $rows = [];
            }
            foreach ($rows as $row) {
                $state = (string) ($row['state'] ?? '');
                if (array_key_exists($state, $counts)) {
                    $counts[$state] = max(0, (int) ($row['total'] ?? 0));
                }
            }
        }
        $counts['filter_url'] = add_query_arg(['encypher_media_provenance' => 'none'], admin_url('upload.php'));
        $counts['review_url'] = admin_url('upload.php');
        return $counts;
    }

    /**
     * Dependency-free inline SVG sparkline of the last N daily public
     * verification buckets (default 30), zero-filled for missing days. Pure
     * (reads the per-day verify options, merging the legacy daily array); no
     * JS library.
     *
     * @param int $days Number of trailing daily slots to plot.
     * @return string SVG markup (all attribute values escaped).
     */
    public function verification_sparkline_svg(int $days = 30): string
    {
        if ($days < 2) {
            $days = 2;
        }
        $series = array_values(self::verification_daily_map($days));

        $width  = 174.0;
        $height = 36.0;
        $pad    = 3.0;
        $draw_w = $width - (2 * $pad);
        $draw_h = $height - (2 * $pad);
        $max    = max($series);
        if ($max < 1) {
            $max = 1;
        }

        $count  = count($series);
        $step   = $draw_w / ($count - 1);
        $points = [];
        foreach ($series as $index => $value) {
            $x        = $pad + ($index * $step);
            $y        = $pad + ($draw_h * (1 - ($value / $max)));
            $points[] = round($x, 1) . ',' . round($y, 1);
        }
        $points_attr = implode(' ', $points);
        $total       = array_sum($series);

        return '<svg class="encypher-sparkline" xmlns="http://www.w3.org/2000/svg"'
            . ' viewBox="0 0 ' . (int) $width . ' ' . (int) $height . '"'
            . ' width="' . (int) $width . '" height="' . (int) $height . '"'
            . ' preserveAspectRatio="none" role="img" focusable="false"'
            . ' aria-label="' . esc_attr(sprintf(
                /* translators: 1: number of days, 2: total successful public reader checks in the window. */
                __('Successful public reader checks on this site over the last %1$d days: %2$s total', 'encypher-provenance'),
                $days,
                number_format_i18n($total)
            )) . '">'
            . '<polyline fill="none" stroke="#1b2f50" stroke-width="1.5"'
            . ' stroke-linejoin="round" stroke-linecap="round" points="'
            . esc_attr($points_attr) . '" />'
            . '</svg>';
    }

    /**
     * Echo the verification sparkline through a tight SVG kses allowlist.
     */
    public function render_verification_sparkline(): void
    {
        echo wp_kses($this->verification_sparkline_svg(), [
            'svg'      => [
                'class'               => true,
                'xmlns'               => true,
                'viewbox'             => true,
                'width'               => true,
                'height'              => true,
                'preserveaspectratio' => true,
                'role'                => true,
                'focusable'           => true,
                'aria-label'          => true,
            ],
            'polyline' => [
                'fill'            => true,
                'stroke'          => true,
                'stroke-width'    => true,
                'stroke-linejoin' => true,
                'stroke-linecap'  => true,
                'points'          => true,
            ],
        ]);
    }

    /**
     * @param array<string,mixed> $settings Plugin settings.
     * @return array<string,string> Eligible post-type slugs keyed to labels.
     */
    private function eligible_public_post_types(array $settings): array
    {
        $configured = isset($settings['post_types']) && is_array($settings['post_types'])
            ? $settings['post_types']
            : ['post', 'page'];
        $public_types = get_post_types(['public' => true], 'objects');
        $eligible = [];
        foreach (array_unique(array_filter(array_map('sanitize_key', $configured))) as $post_type) {
            if (isset($public_types[$post_type])) {
                $eligible[$post_type] = (string) $public_types[$post_type]->label;
            }
        }
        return $eligible;
    }


    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- WordPress meta actions pass four arguments; only the key determines coverage invalidation.
    public function invalidate_local_coverage_for_meta($meta_id, $post_id, $meta_key, $meta_value): void
    {
        if (in_array($meta_key, [
            '_encypher_marked',
            '_encypher_source_has_c2pa',
            '_encypher_source_scanned_at',
            '_encypher_source_scan_unavailable',
            '_encypher_public_delivery_state',
            '_encypher_media_identity_stale',
            '_encypher_media_scan_status',
            '_encypher_source_file_hash',
        ], true)) {
            $this->clear_local_coverage_cache();
        }
    }

    public function clear_local_coverage_cache(): void
    {
        self::flush_local_coverage_cache();
    }

    /**
     * Static coverage-cache invalidator so background workers (e.g. the media
     * scan cron) can drop the cache without an Admin instance.
     */
    public static function flush_local_coverage_cache(): void
    {
        delete_transient(self::LOCAL_COVERAGE_CACHE_KEY);
    }



    public function enqueue_settings_page_assets(string $hook_suffix): void
    {
        $encypher_screens = [
            'toplevel_page_encypher',
            'encypher_page_encypher-settings',
            'encypher_page_encypher-advanced',
            'encypher_page_encypher-archive',
        ];
        if (! in_array($hook_suffix, $encypher_screens, true)) {
            return;
        }

        $settings_option = get_option('encypher_provenance_settings', []);
        if (! is_array($settings_option)) {
            $settings_option = [];
        }

        wp_enqueue_style(
            'encypher-provenance-settings',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/css/settings-page.css',
            [],
            ENCYPHER_PROVENANCE_VERSION
        );

        wp_enqueue_script(
            'encypher-provenance-settings',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/settings-page.js',
            ['jquery', 'wp-i18n'],
            ENCYPHER_PROVENANCE_VERSION . '-queue-1',
            true
        );
        wp_set_script_translations(
            'encypher-provenance-settings',
            'encypher-provenance',
            ENCYPHER_PROVENANCE_PLUGIN_DIR . 'languages'
        );



        wp_localize_script(
            'encypher-provenance-settings',
            'wpApiSettings',
            [
                'root' => esc_url_raw(rest_url()),
                'nonce' => wp_create_nonce('wp_rest'),
            ]
        );

        wp_localize_script(
            'encypher-provenance-settings',
            'EncypherSettingsData',
            [
                'markUrl' => ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-mark-navy.svg',
                'loaderUrl' => ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-loader-navy.svg',
                'stateMarkUrls' => $this->state_mark_urls(),
                'quotaAction' => self::quota_action_link(),
                'pendingConnect' => self::pending_connect_session(),
                'supportDraftScope' => SupportDiagnostics::draft_scope($settings_option),
            ]
        );

        if ('encypher_page_encypher-archive' === $hook_suffix) {
            wp_enqueue_script(
                'encypher-archive-signing',
                ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/archive-signing.js',
                [],
                ENCYPHER_PROVENANCE_VERSION,
                true
            );
            wp_localize_script(
                'encypher-archive-signing',
                'wpApiSettings',
                [
                    'root' => esc_url_raw(rest_url()),
                    'nonce' => wp_create_nonce('wp_rest'),
                ]
            );
        }
    }

    /**
     * A connection approval this site started and has not redeemed.
     *
     * Leaving the Status screen mid-approval used to lose the session, so the
     * publisher approved the site in the dashboard and came back to "Not
     * connected". The screen resumes the poll from this.
     *
     * @return array{active:bool,deviceCode:string,connectUrl:string,intent:string,expiresIn:int}
     */
    public static function pending_connect_session(): array
    {
        $settings = get_option('encypher_provenance_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $session_id = trim((string) ($settings['connect_session_id'] ?? ''));
        $redemption = trim((string) ($settings['connect_redemption_token'] ?? ''));
        $expires_at = (int) ($settings['connect_expires_at'] ?? 0);
        $active = '' !== $session_id
            && '' !== $redemption
            && '' === trim((string) ($settings['api_key'] ?? ''))
            && ($expires_at <= 0 || $expires_at > time());

        return [
            'active' => $active,
            'deviceCode' => $active ? sanitize_text_field((string) ($settings['connect_device_code'] ?? '')) : '',
            // The page the publisher approves on, so the resumed notice can
            // link to it when the first tab was closed or blocked.
            'connectUrl' => $active && class_exists(Rest::class)
                ? Rest::approval_page_url((string) ($settings['connect_url'] ?? ''))
                : '',
            // 'signup' when the publisher chose Create a free account, so the
            // resumed notice keeps that wording and link.
            'intent' => $active && 'signup' === ($settings['connect_intent'] ?? '') ? 'signup' : '',
            // Seconds the session has left, so the resumed wait ends when the
            // session does. 0 when nothing is pending or no expiry is stored.
            'expiresIn' => $active && $expires_at > 0 ? $expires_at - time() : 0,
        ];
    }

    /**
     * Where a publisher goes when this month's signing allowance is gone.
     *
     * A member has already taken everything the free Program offers, so
     * pointing them back at their membership is a dead end: they need to talk
     * to Encypher about volume. Everyone else is offered the Program route the
     * plan card offers, including the account-link step on an unlinked site.
     *
     * @return array{label:string,url:string}
     */
    public static function quota_action_link(): array
    {
        $program = AccountProjection::publisher_program();
        if (AccountProjection::is_member($program)) {
            return [
                'label' => __('Contact us about higher volume', 'encypher-provenance'),
                'url' => 'https://encypher.com/contact',
            ];
        }

        $settings = get_option('encypher_provenance_settings', []);
        $card = self::program_summary(
            $program,
            null,
            null,
            [] !== Capabilities::snapshot(),
            class_exists(Rest::class) && Rest::account_link_required(is_array($settings) ? $settings : [])
        );
        if (! is_array($card['action'])) {
            return ['label' => '', 'url' => ''];
        }
        $url = (string) $card['action']['url'];
        if (str_starts_with($url, '#')) {
            $url = admin_url('admin.php?page=encypher') . $url;
        }
        return ['label' => (string) $card['action']['label'], 'url' => $url];
    }

    /** Packaged state artwork shared by authoring surfaces. */
    private function state_mark_urls(): array
    {
        $base = ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/';
        return [
            'success' => $base . 'encypher-mark-navy.svg',
            'pending' => $base . 'encypher-mark-amber.svg',
            'error' => $base . 'encypher-status-error.svg',
            'unknown' => $base . 'encypher-mark-gray.svg',
        ];
    }

    /**
     * State artwork shared by Classic and article-list indicators.
     *
     * @param bool $no_page_marked A live check that passed with no page
     *                             carrying marks (checked_no_page()): public,
     *                             but nothing confirmed, so the neutral mark,
     *                             as classic-meta-box.js shows it.
     */
    private function content_state_icon_url(string $status, string $assurance_state, bool $no_page_marked = false): string
    {
        $failed = 'needs_attention' === $status || in_array($assurance_state, ['failed', 'bypassed'], true);
        if (! $failed && ('signing' === $status || in_array($assurance_state, ['held', 'live_unverified'], true))) {
            return ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-loader-navy.svg';
        }
        $tone = in_array($status, ['signed', 'verified'], true) || in_array($assurance_state, ['live_verified', 'operator_only'], true) ? 'success'
            : (in_array($status, ['edited', 'not_signed'], true) || in_array($assurance_state, ['cancelled', 'superseded'], true) ? 'pending' : 'unknown');
        if ($no_page_marked && 'live_verified' === $assurance_state) {
            $tone = 'unknown';
        }
        if ($failed) {
            $tone = 'error';
        }
        return $this->state_mark_urls()[$tone];
    }

    /** Whether this post's passed live check found no page carrying marks. */
    private static function live_check_marked_no_page(int $post_id, string $assurance_state): bool
    {
        return 'live_verified' === $assurance_state
            && class_exists(PublicationAssurance::class)
            && PublicationAssurance::checked_no_page_for_post($post_id);
    }

    /**
     * Load the deactivation exit survey only on the plugins list screen, and
     * only for admins who could reach the manage_options REST route. The modal
     * is best-effort: it never blocks the deactivation it wraps.
     */
    public function enqueue_deactivation_survey_assets(string $hook_suffix): void
    {
        if ('plugins.php' !== $hook_suffix) {
            return;
        }
        if (function_exists('current_user_can') && ! current_user_can(Access::MANAGE_SETTINGS)) {
            return;
        }

        wp_enqueue_style(
            'encypher-deactivation-survey',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/css/deactivation-survey.css',
            [],
            ENCYPHER_PROVENANCE_VERSION
        );

        wp_enqueue_script(
            'encypher-deactivation-survey',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/deactivation-survey.js',
            ['wp-i18n'],
            ENCYPHER_PROVENANCE_VERSION,
            true
        );
        wp_set_script_translations(
            'encypher-deactivation-survey',
            'encypher-provenance',
            ENCYPHER_PROVENANCE_PLUGIN_DIR . 'languages'
        );

        wp_localize_script(
            'encypher-deactivation-survey',
            'EncypherDeactivationSurvey',
            [
                'restUrl'    => esc_url_raw(rest_url('encypher-provenance/v1/deactivation-feedback')),
                'nonce'      => wp_create_nonce('wp_rest'),
                'pluginFile' => plugin_basename(ENCYPHER_PROVENANCE_PLUGIN_FILE),
            ]
        );
    }

    /**
     * Register a suggested privacy policy section (admin_init) listing every
     * outbound flow this plugin can start, in the order a site owner meets
     * them, plus what stays on this site. Written plainly so it can be copied
     * straight into a published policy.
     */
    public function add_privacy_policy_content(): void
    {
        if (! function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        $content  = '<p>' . esc_html__('Encypher signs your content and gives readers an About this article action. This section lists everything the plugin sends to the Encypher API, and everything it keeps only on your site.', 'encypher-provenance') . '</p>';

        $content .= '<p><strong>' . esc_html__('Information sent to the Encypher API', 'encypher-provenance') . '</strong></p>';
        $content .= '<ul>';
        $content .= '<li>' . esc_html__('Signing an article: the plugin sends the article title, excerpt and body text, the author display name, the article URL, and the credit, source, rights and AI declarations you chose to include.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('Signing media: when neither complete-file option is on, the plugin sends the structure of the file, a digest of its contents, and any selected metadata, not the file itself. Turning on "Allow complete media files" sends files to Encypher for signing.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('Watermarking media: while watermarking is on, files in the media types included with this account are sent in full to Encypher. Encypher watermarks and signs each file, then returns it to replace the file on this site.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('A media file\'s own caption, credit, copyright notice and keywords: while "Sign each file\'s own caption, credit, copyright and keywords" is on and the account includes it, the plugin sends these fields as WordPress read them from the file, and any caption an editor changed, so they are signed with the file.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('Scanning your media library: the scan itself runs on this server. Sending a file to Encypher as part of that scan needs its own separate consent.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('Checks before publishing: when publication waits for signing, the plugin checks the candidate article using this site\'s own credential rather than as an anonymous visitor.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('Reader checks: when a reader opens the provenance details, the plugin asks Encypher to check the text being shown. Media is checked only while a site administrator has turned on public media checks, which are off by default. Then the plugin sends a freshly computed hash of the published file and the complete signed manifest store embedded in it, which can include thumbnails or previews of the media. When that compact request is not possible or Encypher cannot accept it, including when it is too large, the plugin sends up to 4 MiB of the published file instead. Public media checks are a separate choice from new-upload scans and complete-file signing. When the site is connected, the request carries this site\'s own credential. It does not carry the reader\'s IP address, account or any other reader identifier.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('Registry entries: while publishing to the public registry is turned on, which it is by default, the plugin sends the signed article, its canonical URL and its AI or human declaration. The registry stores a hash of the article, the URL, the declaration and a public signed record, not the article text. Turning the setting off stops these entries.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('Signed text kept by Encypher: the signing service keeps the text it signed only so a repeated request returns the same result. It stops serving that text at most 24 hours after signing and deletes it within a further 24 hours, unless a legal hold applies, which pauses deletion but not the 24-hour cutoff on access. After that Encypher keeps the hashes, the signed record and the signing record, which includes the title and URL.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('Reader check totals: while scheduled reporting is on, once an hour, the number of reader checks per result for the current and previous day, so your workspace can show reader activity. No post, URL or reader detail is included.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('Install and status reports: while scheduled reporting is on, which it is by default, the site reports its install identifier, this site\'s address, the site name, the email address of the Encypher account the site is connected to, the WordPress administrator email address for this site, and the organization the site belongs to, along with its Encypher admin screen URL, the WordPress environment type, the WordPress and plugin versions, the number of signed posts, and connection and setup milestones such as when the site connected and first signed content. Turning scheduled reporting off on the Encypher Advanced screen stops these reports and the reader check totals. These reports also bring Encypher runtime settings and plugin alerts back to this site, adopt a renewed credential expiry date and retry domain verification, so those stop as well. Signing, connection and credential checks, and the collection of queued actions such as retractions continue. Support requests are separate and are sent only when you submit one.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('Deactivation feedback: only if you choose to submit it, the reason you select and any note you write on the deactivation survey are sent.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('Support requests: the category, subject and message you submit are sent to Encypher WordPress support at wp-support@encypher.com. Optional diagnostics are collected locally only after you opt in, shown for review, and sent only with your request. They include version, install, signing and deployment state, connection, queue, scan and bounded machine-error codes, correlation identifiers and times. Diagnostic fields exclude credentials, email addresses, URLs, post titles, content and raw error messages. Do not paste secrets or personal data into your message. The current draft and its preview are retained in this browser tab session for up to 48 hours to restore an interrupted report; you can discard the draft. A saved ticket can exist even if its email notification fails.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('Update checks: copies of the plugin installed directly from Encypher ask the Encypher release host for the current version list. Copies installed from WordPress.org or a managed host do not.', 'encypher-provenance') . '</li>';
        $content .= '</ul>';

        $content .= '<p><strong>' . esc_html__('Information kept only on your site', 'encypher-provenance') . '</strong></p>';
        $content .= '<ul>';
        $content .= '<li>' . esc_html__('Reader check counters: running totals and the daily counts behind the reader check totals described above.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('Coverage data: which of your posts and pages are signed.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('Media scan results: the progress and findings of the media library scan.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('Publication evidence: a tamper-evident record of what was published, when, and which account acted. It is kept as evidence and is not deleted with the post.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('First-result receipt: the first successfully signed document reference, public report link, and time are retained as a write-once historical record.', 'encypher-provenance') . '</li>';
        $content .= '<li>' . esc_html__('Off-site observations: up to ten domains where Encypher observed content carrying this site signing identity, with counts and observation times.', 'encypher-provenance') . '</li>';
        $content .= '</ul>';

        $content .= '<p>' . esc_html__('A personal data export includes the edit-log and publication records held against an account, its terms acceptance, media upload consent, support requests, and the Encypher account email stored for this site\'s connection. An erasure removes the account reference and the free text from the records that can be rewritten. Publication evidence is kept, and the account is shown as erased wherever that history appears.', 'encypher-provenance') . '</p>';

        wp_add_privacy_policy_content('Encypher Provenance', wp_kses_post($content));
    }

    public static function managed_connection(): bool
    {
        return class_exists(Config::class) && Config::is_managed();
    }

    public function render_managed_connection_notice(): void
    {
        if (! self::managed_connection()) {
            return;
        }
        $ready = Config::is_ready();
        echo '<div class="notice ' . ($ready ? 'notice-info' : 'notice-error') . ' inline"><p>'
            . esc_html__('Connection settings are managed in VIP_ENCYPHER_PROVENANCE_CONFIG. Ask the site configuration owner to change the API credential, endpoint or organization. Local feature settings remain editable.', 'encypher-provenance')
            . '</p>';
        if (! $ready) {
            echo '<p>' . esc_html__('Managed connection configuration is missing or invalid. Signing is disabled until the configuration owner corrects it.', 'encypher-provenance') . '</p>';
            foreach (Config::errors() as $error) {
                echo '<p>' . esc_html((string) $error) . '</p>';
            }
        }
        echo '</div>';
    }

    public function render_api_base_url_field(): void
    {
        if (self::managed_connection()) {
            $this->render_managed_connection_notice();
            return;
        }
        $options = get_option('encypher_provenance_settings', []);
        $value = isset($options['api_base_url']) && '' !== $options['api_base_url']
            ? esc_url($options['api_base_url'])
            : 'https://api.encypher.com/api/v1';
        ?>
        <label class="screen-reader-text" for="api_base_url"><?php esc_html_e('Encypher API endpoint', 'encypher-provenance'); ?></label>
        <input type="url" id="api_base_url" class="regular-text" value="<?php echo esc_attr($value); ?>" placeholder="https://api.encypher.com/api/v1" />
        <p class="description">
            <?php esc_html_e('Production credentials use api.encypher.com. Replacing a connection requires an endpoint and credential together; development origins require network-admin approval.', 'encypher-provenance'); ?>
        </p>
        <?php
    }

    public function render_api_key_field(): void
    {
        if (self::managed_connection()) {
            $this->render_managed_connection_notice();
            return;
        }
        $options = get_option('encypher_provenance_settings', []);
        $has_stored_key = isset($options['api_key']) && '' !== $options['api_key'];
        $placeholder = $has_stored_key ? '••••••••••••••••••••' : '';
        ?>
        <label class="screen-reader-text" for="api_key"><?php esc_html_e('Encypher API key', 'encypher-provenance'); ?></label>
        <input type="password" id="api_key" class="regular-text" value="" placeholder="<?php echo esc_attr($placeholder); ?>" autocomplete="new-password" />
        <p class="description">
            <?php if ($has_stored_key) : ?>
                <?php esc_html_e('A credential is bound to the current endpoint. Leave both fields unchanged to keep this connection, or enter a new credential and endpoint together to replace it.', 'encypher-provenance'); ?>
            <?php else : ?>
                <?php esc_html_e('Use an API key only when guided account connection is not appropriate.', 'encypher-provenance'); ?>
            <?php endif; ?>
        </p>
        <?php
    }

    /**
     * Render the connect card: Connect Encypher, and a sign-up route for a
     * newsroom without an account.
     *
     * Dashboard device-code handoff only: no address field and no magic-link
     * action (PRD Surface-1 / T2.8). Both actions run the same consented
     * start; sign-up adds intent=signup to the approval page, which the
     * dashboard turns into its sign-up route with the code preserved. The JS
     * opens Encypher in a new tab, polls the session, offers a fresh code
     * when one expires, and returns cleanly to Not connected on failure or
     * cancel while preserving every stored setting.
     */
    public function render_magic_link_connect_field(): void
    {
        if (self::managed_connection()) {
            $this->render_managed_connection_notice();
            return;
        }
        ?>
        <div class="encypher-oauth-connect">
            <p class="encypher-connect-disclosure">
                <?php esc_html_e('Before you approve: Encypher receives this site\'s install identifier, site address and site name, the email address of the Encypher account you connect with, this site\'s WordPress administrator email address, and your organization. It links the site to your Encypher account.', 'encypher-provenance'); ?>
            </p>
            <?php $this->render_terms_consent_field('encypher-tos-checkbox-connect'); ?>
            <p class="encypher-oauth-actions">
                <button type="button" id="encypher-oauth-start-btn" class="button button-primary button-hero" disabled>
                    <?php esc_html_e('Connect Encypher', 'encypher-provenance'); ?>
                </button>
                <button type="button" id="encypher-oauth-cancel-btn" class="button" hidden>
                    <?php esc_html_e('Cancel', 'encypher-provenance'); ?>
                </button>
            </p>
            <p class="encypher-oauth-signup">
                <?php esc_html_e('New to Encypher?', 'encypher-provenance'); ?>
                <button type="button" id="encypher-oauth-signup-btn" class="button-link" disabled>
                    <?php esc_html_e('Create a free account', 'encypher-provenance'); ?>
                </button>
            </p>
            <p class="description">
                <?php esc_html_e('Encypher opens in a new tab. Sign in, or create your free account, approve this site there, then come back here to publish.', 'encypher-provenance'); ?>
            </p>
            <div id="encypher-oauth-status" role="status" aria-live="polite"></div>
            <button type="button" id="encypher-oauth-restart-btn" class="button button-primary" hidden>
                <?php esc_html_e('Start again with a new code', 'encypher-provenance'); ?>
            </button>
        </div>
        <?php
    }

    /**
     * Terms and privacy consent. Every path that creates or rebinds an
     * Encypher credential renders this, and the request carries consent only
     * when the reader ticked the box.
     */
    public function render_terms_consent_field(string $field_id): void
    {
        ?>
        <p class="encypher-tos-consent">
            <label for="<?php echo esc_attr($field_id); ?>">
                <input type="checkbox" id="<?php echo esc_attr($field_id); ?>" class="encypher-tos-checkbox" />
                <?php
                printf(
                    /* translators: 1: opening Terms link, 2: closing link, 3: opening Privacy link, 4: closing link */
                    esc_html__('I agree to the %1$sTerms of Service%2$s and %3$sPrivacy Policy%4$s', 'encypher-provenance'),
                    '<a href="https://encypher.com/terms" target="_blank" rel="noopener noreferrer">',
                    '</a>',
                    '<a href="https://encypher.com/privacy" target="_blank" rel="noopener noreferrer">',
                    '</a>'
                );
                ?>
            </label>
        </p>
        <?php
    }


    /**
     * Whether this block editor request is a post editor that signs.
     *
     * `enqueue_block_editor_assets` also fires in the site editor, the
     * synced-pattern editor and the block widgets editor, where nothing is
     * signed, and it fires for post types this site does not sign and for
     * users who may not author them. This answers for the signing runtime
     * only; the attribute schema loads in every block editor. Connection is
     * deliberately not part of this answer: a disconnected site still needs
     * the sidebar that offers Connect.
     */
    public static function block_editor_screen_is_signable(): bool
    {
        if (! function_exists('get_current_screen')) {
            return false;
        }
        $screen = get_current_screen();
        if (! is_object($screen) || 'post' !== (string) ($screen->base ?? '')) {
            return false;
        }
        $post_type = sanitize_key((string) ($screen->post_type ?? ''));
        if ('' === $post_type || ! in_array($post_type, ArchiveSigning::default_post_types(), true)) {
            return false;
        }

        return self::user_can_author_post_type($post_type, $screen);
    }

    /**
     * Whether the current user may author what is on this editor screen.
     *
     * `edit_posts` answers for posts and for nothing else: an editor who only
     * handles pages, or a custom post type with its own capabilities, has a
     * different primitive. An existing post is answered by the meta
     * capability against that post; a new one by the post type's own
     * `create_posts`.
     *
     * @param object $screen Current admin screen.
     */
    private static function user_can_author_post_type(string $post_type, object $screen): bool
    {
        $post_id = 0;
        if ('add' !== (string) ($screen->action ?? '')) {
            $post = $GLOBALS['post'] ?? null;
            $post_id = is_object($post) && isset($post->ID) ? (int) $post->ID : 0;
        }
        if ($post_id > 0) {
            return current_user_can('edit_post', $post_id);
        }

        $type_object = function_exists('get_post_type_object') ? get_post_type_object($post_type) : null;
        $create_posts = is_object($type_object) && isset($type_object->cap->create_posts)
            ? (string) $type_object->cap->create_posts
            : 'edit_posts';

        return current_user_can($create_posts);
    }

    public function enqueue_block_editor_assets(): void
    {
        // The attribute schema, in every block editor. Gutenberg keeps only
        // declared attributes, so any editor that saves a block without these
        // filters strips its stored identity, usage rights and editorial
        // deltas: on a block theme, Pages are edited in the site editor, and a
        // synced pattern is saved from its own wp_block editor. The script is
        // inert (it declares attributes, depends only on wp-hooks, and reads
        // nothing), so it carries no screen, capability or connection gate.
        wp_enqueue_script(
            'encypher-block-schema',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/block-schema.js',
            ['wp-hooks'],
            ENCYPHER_PROVENANCE_VERSION,
            true
        );

        if (! $this->block_editor_screen_is_signable()) {
            return;
        }

        // License catalog loader (thin client; fetches builtin + org templates
        // from the REST proxy). Loaded first; editor-sidebar + block-rights depend on it.
        wp_enqueue_script(
            'encypher-license-catalog',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/license-catalog.js',
            ['wp-api-fetch', 'wp-i18n'],
            ENCYPHER_PROVENANCE_VERSION,
            true
        );
        wp_set_script_translations('encypher-license-catalog', 'encypher-provenance', ENCYPHER_PROVENANCE_PLUGIN_DIR . 'languages');
        wp_enqueue_script(
            'encypher-editor-review',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/editor-review.js',
            [],
            ENCYPHER_PROVENANCE_VERSION,
            true
        );


        wp_enqueue_script(
            'encypher-media-signing-status',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/media-signing-status.js',
            ['wp-api-fetch', 'wp-i18n'],
            ENCYPHER_PROVENANCE_VERSION,
            true
        );
        wp_set_script_translations('encypher-media-signing-status', 'encypher-provenance', ENCYPHER_PROVENANCE_PLUGIN_DIR . 'languages');
        wp_localize_script('encypher-media-signing-status', 'EncypherMediaSigningConfig', [
            'markUrl' => ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-mark-navy.svg',
            'loaderUrl' => ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-loader-navy.svg',
            'stateMarkUrls' => $this->state_mark_urls(),
        ]);
        wp_enqueue_script(
            'encypher-editor-media-hints',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/editor-media-hints.js',
            ['wp-blocks', 'wp-hooks', 'wp-compose', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-data', 'wp-api-fetch', 'wp-i18n'],
            ENCYPHER_PROVENANCE_VERSION,
            true
        );
        wp_set_script_translations('encypher-editor-media-hints', 'encypher-provenance', ENCYPHER_PROVENANCE_PLUGIN_DIR . 'languages');

        $asset_path = ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/editor-sidebar.js';
        wp_enqueue_script(
            'encypher-provenance-editor-sidebar',
            $asset_path,
            ['wp-plugins', 'wp-edit-post', 'wp-editor', 'wp-components', 'wp-element', 'wp-data', 'wp-api-fetch', 'wp-i18n', 'encypher-license-catalog', 'encypher-media-signing-status', 'encypher-editor-media-hints', 'encypher-editor-review'],
            ENCYPHER_PROVENANCE_VERSION . '-recheck-2',
            true
        );
        wp_set_script_translations('encypher-provenance-editor-sidebar', 'encypher-provenance', ENCYPHER_PROVENANCE_PLUGIN_DIR . 'languages');

        $settings = get_option('encypher_provenance_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $identity_profiles = class_exists(IdentityProfiles::class)
            ? IdentityProfiles::selectable_from_settings($settings)
            : [];
        $default_identity = null;
        if (class_exists(IdentityProfiles::class)) {
            $default_id = IdentityProfiles::default_id($settings);
            foreach (IdentityProfiles::from_settings($settings) as $profile) {
                if ($profile['id'] === $default_id) {
                    $default_identity = $profile;
                    break;
                }
            }
        }
        wp_localize_script(
            'encypher-provenance-editor-sidebar',
            'EncypherProvenanceConfig',
            [
                'nonce' => wp_create_nonce('wp_rest'),
                'markUrl' => ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-mark-navy.svg',
                'loaderUrl' => ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-loader-navy.svg',
                'stateMarkUrls' => $this->state_mark_urls(),
                'siteLocale' => str_replace('_', '-', (string) get_locale()),
                'segmentRights' => Capabilities::allows(Capabilities::SEGMENT_RIGHTS),
                'alternateIdentityProfiles' => $identity_profiles,
                'defaultIdentityProfile' => $default_identity,
                'dashboardUrl' => 'https://dashboard.encypher.com',
                'settingsUrl' => admin_url('admin.php?page=encypher'),
                // Encypher > Status is gated by this capability. A user who
                // lacks it is told to ask an administrator rather than given
                // a Connect link the screen would refuse.
                'canManageSettings' => current_user_can(Access::MANAGE_SETTINGS),
                'mediaEditUrl' => admin_url('post.php'),
                // Only an administrator can act on a spent allowance. Everyone
                // else is told to ask one, so no dead action is offered.
                'quotaAction' => current_user_can(Access::MANAGE_SETTINGS)
                    ? self::quota_action_link()
                    : ['label' => '', 'url' => ''],
            ]
        );

        wp_enqueue_style(
            'encypher-provenance-editor-css',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/css/editor.css',
            [],
            ENCYPHER_PROVENANCE_VERSION
        );

        // Block identity and the per-block controls need a credential behind
        // them: nothing can be signed without one, and an identity written on
        // a site that cannot sign is churn in the author's markup. The sidebar
        // above stays, because that is where a disconnected site is told it is
        // disconnected and offered Connect.
        if (! self::site_is_connected()) {
            return;
        }

        // Assigns stable IDs for every supported tier. Rights controls appear
        // in the unified sidebar only when entitled.
        wp_enqueue_script(
            'encypher-block-rights',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/block-rights.js',
            ['wp-blocks', 'wp-hooks', 'wp-compose', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-data', 'wp-i18n', 'encypher-block-schema', 'encypher-provenance-editor-sidebar'],
            ENCYPHER_PROVENANCE_VERSION,
            true
        );
        wp_set_script_translations('encypher-block-rights', 'encypher-provenance', ENCYPHER_PROVENANCE_PLUGIN_DIR . 'languages');
        wp_enqueue_style(
            'encypher-block-rights-css',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/css/block-rights.css',
            ['encypher-provenance-editor-css'],
            ENCYPHER_PROVENANCE_VERSION
        );
    }

    public function enqueue_classic_assets(string $hook_suffix): void
    {
        if (! in_array($hook_suffix, ['post.php', 'post-new.php'], true)) {
            return;
        }

        if (function_exists('get_current_screen')) {
            $screen = get_current_screen();
            if ($screen && method_exists($screen, 'is_block_editor') && $screen->is_block_editor()) {
                return;
            }
        }

        wp_enqueue_script(
            'encypher-editor-review',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/editor-review.js',
            [],
            ENCYPHER_PROVENANCE_VERSION,
            true
        );

        wp_enqueue_script(
            'encypher-provenance-classic',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/classic-meta-box.js',
            ['jquery', 'wp-i18n', 'encypher-editor-review'],
            ENCYPHER_PROVENANCE_VERSION,
            true
        );
        wp_set_script_translations('encypher-provenance-classic', 'encypher-provenance', ENCYPHER_PROVENANCE_PLUGIN_DIR . 'languages');

        wp_localize_script(
            'encypher-provenance-classic',
            'EncypherProvenanceClassic',
            [
                'restUrl' => esc_url_raw(rest_url('encypher-provenance/v1/')),
                'nonce' => wp_create_nonce('wp_rest'),
                'markUrl' => ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-mark-navy.svg',
                'loaderUrl' => ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-loader-navy.svg',
                'stateMarkUrls' => $this->state_mark_urls(),
            ]
        );

        wp_enqueue_style(
            'encypher-provenance-editor-css',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/css/editor.css',
            [],
            ENCYPHER_PROVENANCE_VERSION
        );
    }

    public function register_classic_meta_box(string $current_post_type = '', $post = null): void
    {
        $settings = get_option('encypher_provenance_settings', []);
        $post_types = isset($settings['post_types']) && is_array($settings['post_types'])
            ? $settings['post_types'] : ['post', 'page'];
        foreach ($post_types as $post_type) {
            if ($current_post_type && $post_type !== $current_post_type) {
                continue;
            }
            $uses_block_editor = $post && function_exists('use_block_editor_for_post')
                ? use_block_editor_for_post($post)
                : (function_exists('use_block_editor_for_post_type') && use_block_editor_for_post_type($post_type));
            if ($uses_block_editor) {
                continue;
            }
            add_meta_box(
                'encypher_provenance_meta_box',
                __('Encypher Provenance', 'encypher-provenance'),
                [$this, 'render_classic_meta_box'],
                $post_type,
                'side',
                'default'
            );
        }
    }

    public function render_classic_meta_box($post): void
    {
        wp_nonce_field('encypher_provenance_meta_box', 'encypher_provenance_meta_box_nonce');
        $post_id = (int) $post->ID;
        $post_type = (string) ($post->post_type ?? '');
        $post_status = is_object($post) ? (string) ($post->post_status ?? '') : '';
        $details = self::canonical_details_for_post($post_id);
        $status = (string) $details['display_state'];
        $assurance_state = (string) $details['assurance_state'];
        $assurance = 'attachment' !== $post_type && class_exists(PublicationAssurance::class)
            ? PublicationAssurance::projection($post_id)
            : [];
        $assurance = is_array($assurance) ? $assurance : [];
        // One reader for the recorded failure, shared with the Status card:
        // the publication record's own error_code and error_message first,
        // then the recorded signing error.
        $failure = self::recorded_failure($post_id);
        $resolution = self::failure_resolution($failure, $status);
        $failure_message = $resolution['sentence'];
        // The same resolver decides whether this box offers a Retry. A
        // refusal this plugin cannot retry away says what does fix it, and
        // shows no button that would spend another signature reaching the
        // same verdict.
        $can_retry = $resolution['retryable'];
        $quota_action = $resolution['quota_action'];
        if ('public_delivery_failed' === (string) ($assurance['internal_state'] ?? '') || 'failed' === (string) ($assurance['publish_facts']['public_delivery_state'] ?? '')) {
            $failure_message = (string) self::named_failure_message('public_delivery_failed');
        }
        $wait_reason = self::signing_wait_sentence($post_id);
        if ('' !== $wait_reason) {
            // Queued work waiting on Encypher, or a site waiting for its
            // account link. Neither is on the publisher, so neither is
            // reported as a failure and neither offers anything to retry.
            $failure_message = '';
            $can_retry = false;
        }
        // Built, not stored: the stored URL carries whichever form this site's
        // permalinks had when it was signed, and that form may no longer
        // resolve.
        $verification_url = ReportUrl::build(
            (string) get_post_meta($post_id, '_encypher_provenance_instance_id', true)
        );
        if (! $verification_url && 'attachment' === $post_type) {
            $verification_url = get_post_meta($post_id, '_encypher_image_manifest_url', true);
        }

        $settings = get_option('encypher_provenance_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $profiles = class_exists(IdentityProfiles::class) ? IdentityProfiles::selectable_from_settings($settings) : [];
        $selected_profile_id = (string) get_post_meta($post_id, '_encypher_identity_profile_id', true);
        $signed_profile_id = (string) get_post_meta($post_id, '_encypher_provenance_signing_profile_id', true);
        $saved_profile_available = false;
        $signed_profile_label = $signed_profile_id;
        $selected_profile_label = __('Organization default', 'encypher-provenance');
        foreach ($profiles as $profile) {
            $profile_id = (string) ($profile['id'] ?? '');
            if ('' !== $selected_profile_id && hash_equals($profile_id, $selected_profile_id)) {
                $saved_profile_available = true;
                $selected_profile_label = (string) ($profile['label'] ?? $selected_profile_label);
            }
            if ('' !== $signed_profile_id && hash_equals($profile_id, $signed_profile_id)) {
                $signed_profile_label = (string) ($profile['label'] ?? $signed_profile_id);
            }
        }
        $identity_unavailable = '' !== $selected_profile_id && ! $saved_profile_available;
        $identity_open = $identity_unavailable || '' !== $failure_message;
        if ($identity_unavailable) {
            $selected_profile_label = __('Saved identity unavailable', 'encypher-provenance');
        }

        $document_id = trim((string) get_post_meta($post_id, '_encypher_provenance_document_id', true));
        $signed_at = trim((string) get_post_meta($post_id, '_encypher_provenance_last_signed', true));
        $signed_generation = trim((string) get_post_meta($post_id, '_encypher_provenance_generation', true));
        $scope_heading = 'attachment' === $post_type
            ? __('Media status', 'encypher-provenance')
            : __('Whole article', 'encypher-provenance');
        $about_label = 'attachment' === $post_type
            ? __('Open details for this media item', 'encypher-provenance')
            : __('Open signed record for this article', 'encypher-provenance');
        $block_editor_supported = 'attachment' !== $post_type
            && function_exists('use_block_editor_for_post')
            && use_block_editor_for_post($post);
        $block_editor_url = $block_editor_supported && function_exists('get_edit_post_link')
            ? (string) get_edit_post_link($post_id, 'raw')
            : '';
        $media_library_url = admin_url('upload.php');
        $setup_url = admin_url('admin.php?page=encypher');
        $publish_facts = isset($assurance['publish_facts']) && is_array($assurance['publish_facts'])
            ? $assurance['publish_facts']
            : [];
        $known_policy = true;
        foreach (['connected', 'applies', 'protected_publish_enabled', 'fail_open'] as $policy_key) {
            if (! array_key_exists($policy_key, $publish_facts) || ! is_bool($publish_facts[$policy_key])) {
                $known_policy = false;
                break;
            }
        }
        $show_setup = ! $known_policy || false === ($publish_facts['connected'] ?? null);
        // A site that is not connected says so once, in the outcome sentence,
        // with one action. The attention section, the Not yet signed row and
        // Refresh would only repeat it (same rule as the block editor).
        $disconnected = false === ($publish_facts['connected'] ?? null);
        // The projection's pause fact, carried to the script so the box says
        // the same thing before and after its first fetch. Anything but an
        // explicit boolean is unknown.
        $signing_paused_state = true === ($publish_facts['signing_paused'] ?? null)
            ? 'true'
            : (false === ($publish_facts['signing_paused'] ?? null) ? 'false' : 'unknown');
        // Paused with nothing running: whatever is owed waits for the resume.
        // An operation admitted before the pause may still finish, so a
        // running job keeps the in-progress wording.
        $signing_waits_for_resume = 'true' === $signing_paused_state
            && 'attachment' !== $post_type
            && 'signing' !== (string) (SigningStatus::job($post_id)['state'] ?? '');
        $status_label = 'signing' === $status && $signing_waits_for_resume
            ? __('Signing paused; waiting to resume', 'encypher-provenance')
            : $this->classic_status_label($status);
        $disconnected_unsigned = $disconnected && 'not_signed' === $status;
        $state_icon_url = $this->content_state_icon_url($status, $assurance_state, self::live_check_marked_no_page($post_id, $assurance_state));
        $show_publication = 'unknown' !== $assurance_state
            && $this->classic_current_outcome_label($assurance_state, $assurance, $signing_waits_for_resume) !== $status_label;
        $attention = $identity_unavailable
            ? __('The saved signing identity is no longer available. Choose an authorized identity before signing.', 'encypher-provenance')
            : ('' !== $wait_reason
                ? $wait_reason
                : ('' !== $failure_message
                    ? __('A signing or public-check issue is reported above. Use the available action, then check again.', 'encypher-provenance')
                    : ('needs_attention' === $status
                        ? __('A signing issue is reported above. Review it before publishing.', 'encypher-provenance')
                        : __('No signing issues reported for this article.', 'encypher-provenance'))));
        if ($show_setup) {
            $attention = __('Check the site connection and publishing rule above before relying on signing.', 'encypher-provenance');
        }
        ?>
        <div class="encypher-provenance-classic" data-post-id="<?php echo esc_attr($post_id); ?>" data-post-type="<?php echo esc_attr($post_type); ?>" data-post-status="<?php echo esc_attr($post_status); ?>" data-identity-available="<?php echo $identity_unavailable ? '0' : '1'; ?>" data-encypher-display-state="<?php echo esc_attr($status); ?>" data-encypher-assurance-state="<?php echo esc_attr($assurance_state); ?>" data-encypher-signing-paused="<?php echo esc_attr($signing_paused_state); ?>">
            <h3 class="encypher-classic-scope"><?php echo esc_html($scope_heading); ?></h3>
            <?php if ('attachment' !== $post_type) : ?>
                <section class="encypher-classic-outcome" aria-labelledby="encypher-classic-outcome-title">
                    <h4 id="encypher-classic-outcome-title"><?php echo esc_html('publish' === $post_status ? __('When you update', 'encypher-provenance') : __('When you publish', 'encypher-provenance')); ?></h4>
                    <p class="encypher-classic-publish-consequence" role="status"><?php echo esc_html($this->classic_publish_consequence($assurance, $post_status)); ?></p>
                    <p class="encypher-classic-setup-link"<?php echo $show_setup ? '' : ' style="display:none;"'; ?>>
                        <?php if (current_user_can(Access::MANAGE_SETTINGS)) : ?>
                            <a href="<?php echo esc_url($setup_url); ?>"><?php esc_html_e('Connect this site', 'encypher-provenance'); ?></a>
                        <?php else : ?>
                            <?php esc_html_e('Ask a site administrator to connect this site under Encypher > Status.', 'encypher-provenance'); ?>
                        <?php endif; ?>
                    </p>
                    <p class="status-row"<?php echo $disconnected_unsigned ? ' hidden' : ''; ?>>
                        <strong><?php esc_html_e('Current article:', 'encypher-provenance'); ?></strong>
                        <img data-encypher-state-icon="1" class="encypher-status-icon" src="<?php echo esc_url($state_icon_url); ?>" alt="" width="16" height="16" aria-hidden="true" />
                        <span class="status-value" data-status="<?php echo esc_attr($status); ?>"><?php echo esc_html($status_label); ?></span>
                    </p>
                    <p class="publication-status-row"<?php echo $show_publication ? '' : ' style="display:none;"'; ?>>
                        <strong><?php esc_html_e('Latest publication:', 'encypher-provenance'); ?></strong>
                        <span class="publication-status-value"><?php echo esc_html($this->classic_current_outcome_label($assurance_state, $assurance, $signing_waits_for_resume)); ?></span>
                    </p>
                    <p class="status-message error" aria-live="polite"><?php echo esc_html($failure_message); ?></p>
                    <?php if ('' !== $wait_reason) : ?>
                        <p class="encypher-classic-waiting" role="status"><?php echo esc_html($wait_reason); ?></p>
                    <?php endif; ?>
                    <p class="encypher-classic-actions"<?php echo $disconnected ? ' hidden' : ''; ?>>
                        <a href="#" class="button encypher-provenance-verify" data-post-id="<?php echo esc_attr($post_id); ?>"><?php esc_html_e('Refresh Encypher status', 'encypher-provenance'); ?></a>
                        <?php if ($can_retry) : ?>
                            <button type="button" class="button encypher-provenance-retry" data-post-id="<?php echo esc_attr($post_id); ?>"><?php esc_html_e('Retry signing', 'encypher-provenance'); ?></button>
                        <?php endif; ?>
                        <?php if ('' !== (string) $quota_action['url'] && '' !== (string) $quota_action['label']) : ?>
                            <a class="button encypher-classic-quota-action" href="<?php echo esc_url((string) $quota_action['url']); ?>"><?php echo esc_html((string) $quota_action['label']); ?></a>
                        <?php endif; ?>
                    </p>
                </section>
                <section class="encypher-classic-attention" aria-labelledby="encypher-classic-attention-title"<?php echo $disconnected ? ' hidden' : ''; ?>>
                    <h4 id="encypher-classic-attention-title"><?php esc_html_e('Needs your attention', 'encypher-provenance'); ?></h4>
                    <p class="encypher-classic-readiness" role="status"><?php echo esc_html($attention); ?></p>
                </section>
            <?php else : ?>
                <p class="status-row"><strong><?php esc_html_e('Current file:', 'encypher-provenance'); ?></strong> <img data-encypher-state-icon="1" class="encypher-status-icon" src="<?php echo esc_url($state_icon_url); ?>" alt="" width="16" height="16" aria-hidden="true" /> <span class="status-value" data-status="<?php echo esc_attr($status); ?>"><?php echo esc_html($this->classic_status_label($status)); ?></span></p>
                <p class="status-message" aria-live="polite"></p>
                <?php if ('' !== $wait_reason) : ?>
                    <p class="encypher-classic-waiting" role="status"><?php echo esc_html($wait_reason); ?></p>
                <?php endif; ?>
                <p class="encypher-classic-actions">
                    <a href="#" class="button encypher-provenance-verify" data-post-id="<?php echo esc_attr($post_id); ?>"><?php esc_html_e('Refresh Encypher status', 'encypher-provenance'); ?></a>
                    <?php if ($can_retry) : ?>
                        <button type="button" class="button encypher-provenance-retry" data-post-id="<?php echo esc_attr($post_id); ?>"><?php esc_html_e('Retry signing', 'encypher-provenance'); ?></button>
                    <?php endif; ?>
                </p>
            <?php endif; ?>

            <?php if ('attachment' !== $post_type) : ?>
                <section class="encypher-classic-credit-rights" aria-labelledby="encypher-classic-credit-rights-title">
                    <h4 id="encypher-classic-credit-rights-title"><?php esc_html_e('Credit and rights', 'encypher-provenance'); ?></h4>
                    <?php if ('' !== $block_editor_url) : ?>
                        <p><a class="button" href="<?php echo esc_url($block_editor_url); ?>"><?php esc_html_e('Open credit and rights in the block editor', 'encypher-provenance'); ?></a></p>
                    <?php else : ?>
                        <p class="description"><?php esc_html_e('Classic Editor cannot change article or block credit and rights. WordPress does not offer the block editor for this article.', 'encypher-provenance'); ?></p>
                    <?php endif; ?>
                    <p><a href="<?php echo esc_url($media_library_url); ?>"><?php esc_html_e('Open Media Library credit and rights', 'encypher-provenance'); ?></a></p>
                    <p class="description"><?php esc_html_e('Use Media Library for an image or other attachment. Saving there changes only that attachment.', 'encypher-provenance'); ?></p>
                    <details class="encypher-classic-credit-advice">
                        <summary><?php esc_html_e('Review license credit requirements', 'encypher-provenance'); ?></summary>
                        <p><?php esc_html_e("We cannot automatically check this license's credit requirements. Check the license terms or ask your source. This reminder does not stop publication.", 'encypher-provenance'); ?></p>
                    </details>
                </section>
            <?php endif; ?>

            <details class="encypher-classic-advanced"<?php echo $identity_open ? ' open' : ''; ?>>
                <summary><?php esc_html_e('Advanced', 'encypher-provenance'); ?></summary>
            <details class="encypher-classic-current-settings"<?php echo $identity_open ? ' open' : ''; ?>>
                <summary><strong><?php esc_html_e('Signing identity', 'encypher-provenance'); ?></strong>: <?php echo esc_html($selected_profile_label); ?></summary>
                <p>
                    <label class="screen-reader-text" for="encypher_identity_profile_id"><?php esc_html_e('Signing identity', 'encypher-provenance'); ?></label>
                    <select id="encypher_identity_profile_id" name="encypher_identity_profile_id" class="widefat"<?php echo [] === $profiles && '' === $selected_profile_id ? ' disabled' : ''; ?>>
                        <option value="" <?php selected($selected_profile_id, ''); ?>><?php esc_html_e('Organization default', 'encypher-provenance'); ?></option>
                        <?php foreach ($profiles as $profile) : ?>
                            <option value="<?php echo esc_attr((string) $profile['id']); ?>" <?php selected($selected_profile_id, (string) $profile['id']); ?>><?php echo esc_html((string) $profile['label']); ?></option>
                        <?php endforeach; ?>
                        <?php if ($identity_unavailable) : ?>
                            <option value="<?php echo esc_attr($selected_profile_id); ?>" selected disabled><?php esc_html_e('Saved identity (unavailable)', 'encypher-provenance'); ?></option>
                        <?php endif; ?>
                    </select>
                </p>
                <?php if ([] === $profiles && '' === $selected_profile_id) : ?>
                    <p class="description"><?php esc_html_e('No alternate identity is available. The organization default is used when signing.', 'encypher-provenance'); ?></p>
                <?php else : ?>
                    <p class="description"><?php esc_html_e('This choice is used when signing the next version. Existing signed records remain unchanged.', 'encypher-provenance'); ?></p>
                <?php endif; ?>
            </details>

            <?php if ('attachment' !== $post_type) : ?>
                <details class="encypher-classic-details-history">
                    <summary><?php esc_html_e('Publication history', 'encypher-provenance'); ?></summary>
                    <section class="encypher-classic-article-review" aria-labelledby="encypher-classic-article-review-title">
                        <h4 id="encypher-classic-article-review-title"><?php esc_html_e('Changes since last signing', 'encypher-provenance'); ?></h4>
                        <p class="description"><?php esc_html_e('Compared with the local copy saved for the last signing, not the signed file itself.', 'encypher-provenance'); ?></p>
                        <div class="encypher-classic-comparison"><?php esc_html_e('Checking for a saved comparison...', 'encypher-provenance'); ?></div>
                        <p class="description"><?php esc_html_e('Classic comparison covers the article title, excerpt, and body.', 'encypher-provenance'); ?></p>
                    </section>

                    <?php if ('' !== $document_id || '' !== $signed_at || '' !== $signed_profile_id || $verification_url) : ?>
                        <section class="encypher-classic-signed-record" aria-labelledby="encypher-classic-signed-record-title">
                            <h4 id="encypher-classic-signed-record-title"><?php esc_html_e('Last signed record', 'encypher-provenance'); ?></h4>
                            <p class="description"><?php esc_html_e('Evidence from the last signed version. The current article and identity choice may differ.', 'encypher-provenance'); ?></p>
                            <?php if ('' !== $signed_at) : ?>
                                <p><strong><?php esc_html_e('Signed:', 'encypher-provenance'); ?></strong> <?php echo esc_html(self::format_timestamp($signed_at)); ?></p>
                            <?php endif; ?>
                            <?php if ('' !== $signed_profile_id) : ?>
                                <p><strong><?php esc_html_e('Signing identity:', 'encypher-provenance'); ?></strong> <?php echo esc_html($signed_profile_label); ?></p>
                            <?php endif; ?>
                            <p class="verification-link"<?php echo $verification_url ? '' : ' style="display:none;"'; ?>><a href="<?php echo $verification_url ? esc_url($verification_url) : '#'; ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($about_label); ?></a></p>
                        </section>
                    <?php else : ?>
                        <p class="verification-link" style="display:none;"><a href="#" target="_blank" rel="noopener noreferrer"><?php echo esc_html($about_label); ?></a></p>
                    <?php endif; ?>

                    <details class="encypher-classic-technical-details">
                        <summary><?php esc_html_e('Technical details', 'encypher-provenance'); ?></summary>
                        <p class="encypher-classic-comparison-technical"><?php esc_html_e('Comparison status: checking', 'encypher-provenance'); ?></p>
                        <dl>
                            <div><dt><?php esc_html_e('Signing state', 'encypher-provenance'); ?></dt><dd><code><?php echo esc_html($status); ?></code></dd></div>
                            <div><dt><?php esc_html_e('Publication state', 'encypher-provenance'); ?></dt><dd><code><?php echo esc_html($assurance_state); ?></code></dd></div>
                            <?php if ('' !== $signed_generation) : ?>
                                <div><dt><?php esc_html_e('Signed version ID', 'encypher-provenance'); ?></dt><dd><code><?php echo esc_html($signed_generation); ?></code></dd></div>
                            <?php endif; ?>
                            <?php if ('' !== $document_id) : ?>
                                <div><dt><?php esc_html_e('Signed record reference', 'encypher-provenance'); ?></dt><dd><code><?php echo esc_html($document_id); ?></code></dd></div>
                            <?php endif; ?>
                        </dl>
                    </details>
                </details>
            <?php else : ?>
                <p class="verification-link"<?php echo $verification_url ? '' : ' style="display:none;"'; ?>><a href="<?php echo $verification_url ? esc_url($verification_url) : '#'; ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($about_label); ?></a></p>
            <?php endif; ?>
            </details>
        </div>
        <?php
    }

    public function save_classic_identity_profile(int $post_id, $post): void
    {
        if (
            empty($_POST['encypher_provenance_meta_box_nonce'])
            || ! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['encypher_provenance_meta_box_nonce'])), 'encypher_provenance_meta_box')
            || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)
            || ! $post
            || ! current_user_can('edit_post', $post_id)
        ) {
            return;
        }
        if (! array_key_exists('encypher_identity_profile_id', $_POST)) {
            return;
        }
        $profile_id = sanitize_text_field(wp_unslash($_POST['encypher_identity_profile_id']));
        $settings = get_option('encypher_provenance_settings', []);
        $settings = is_array($settings) ? $settings : [];
        if ('' === $profile_id) {
            delete_post_meta($post_id, '_encypher_identity_profile_id');
            return;
        }
        if (class_exists(IdentityProfiles::class) && IdentityProfiles::selection_allowed($profile_id, $settings)) {
            update_post_meta($post_id, '_encypher_identity_profile_id', $profile_id);
        }
    }

    /**
     * Plain article state. This describes the current editable version, not a
     * stale signed or publication result.
     */
    private function classic_status_label(string $status): string
    {
        $labels = [
            'not_signed'      => __('No signed record yet', 'encypher-provenance'),
            'signing'         => __('Signing in progress', 'encypher-provenance'),
            'signed'          => __('Signed record available', 'encypher-provenance'),
            'verified'        => __('Signed record available', 'encypher-provenance'),
            'edited'          => __('Changes not signed yet', 'encypher-provenance'),
            'needs_attention' => __('Signing needs attention', 'encypher-provenance'),
            'retracted'       => __('Retracted', 'encypher-provenance'),
        ];

        return $labels[$status] ?? $labels['not_signed'];
    }

    /** Human-readable publication outcome, kept separate from the editable version. */
    private function classic_assurance_label(string $status): string
    {
        $labels = [
            'unknown'         => __('No publication result yet', 'encypher-provenance'),
            'held'            => __('Waiting for signing (new version not public)', 'encypher-provenance'),
            'live_unverified' => __('Signed, checking public page', 'encypher-provenance'),
            'live_verified'   => __('Signed and public (public check passed)', 'encypher-provenance'),
            'operator_only'   => __('Signed, not publicly readable (editor-only record)', 'encypher-provenance'),
            'bypassed'        => __('Published without a signed record', 'encypher-provenance'),
            'failed'          => __('Signing needs attention', 'encypher-provenance'),
            'cancelled'       => __('Publication cancelled (that version will not be released)', 'encypher-provenance'),
            'superseded'      => __('Replaced by a newer version', 'encypher-provenance'),
        ];

        return $labels[$status] ?? $labels['unknown'];
    }

    /** Current publication outcome with delivery and authorized bypass precedence. */
    private function classic_current_outcome_label(string $assurance_state, array $assurance, bool $signing_waits_for_resume = false): string
    {
        $failure = isset($assurance['failure']) && is_array($assurance['failure']) ? $assurance['failure'] : [];
        $failure_code = (string) ($failure['code'] ?? $failure['error_code'] ?? '');
        $facts = isset($assurance['publish_facts']) && is_array($assurance['publish_facts'])
            ? $assurance['publish_facts']
            : [];
        if (
            'public_delivery_failed' === $failure_code
            || 'public_delivery_failed' === (string) ($assurance['internal_state'] ?? '')
            || 'failed' === (string) ($facts['public_delivery_state'] ?? '')
        ) {
            return __('Article is public; check failed', 'encypher-provenance');
        }
        if (
            'emergency_unsigned' === (string) ($assurance['internal_state'] ?? '')
            || 'bypassed' === (string) ($assurance['severity'] ?? '')
        ) {
            return __('Published without a signed record', 'encypher-provenance');
        }
        $reader_check = isset($assurance['reader_check']) && is_array($assurance['reader_check']) ? $assurance['reader_check'] : [];
        if (
            'live_verified' === $assurance_state
            && class_exists(PublicationAssurance::class)
            && PublicationAssurance::checked_no_page($reader_check)
        ) {
            return __('Public; no page carries marks', 'encypher-provenance');
        }
        // The verifier never answered and the automatic retries are spent:
        // signed and public, and the check could not run. Not a failure.
        if (
            'published_pending_live_verification' === (string) ($assurance['internal_state'] ?? '')
            && 'unavailable' === (string) ($reader_check['state'] ?? '')
        ) {
            return __('The public content check could not run', 'encypher-provenance');
        }
        if ('held' === $assurance_state && true === ($facts['waiting_for_connection'] ?? null)) {
            return __('Waiting for this site to be connected (new version not public)', 'encypher-provenance');
        }
        if ('held' === $assurance_state && $signing_waits_for_resume) {
            return __('Waiting for signing to resume (new version not public)', 'encypher-provenance');
        }

        return $this->classic_assurance_label($assurance_state);
    }

    /**
     * Predict the next publication only when every required policy fact is an
     * explicit boolean. Unknown or incomplete facts never become readiness.
     */
    private function classic_publish_consequence(array $assurance, string $post_status): string
    {
        $facts = isset($assurance['publish_facts']) && is_array($assurance['publish_facts'])
            ? $assurance['publish_facts']
            : [];
        if (array_key_exists('connected', $facts) && false === $facts['connected']) {
            if (true === ($facts['waiting_for_connection'] ?? null)) {
                // A change held before the site was disconnected stays held.
                return 'none' !== (string) ($facts['held_public_version'] ?? 'none')
                    ? __('This site is not connected, so this update is held until it is.', 'encypher-provenance')
                    : __('This site is not connected, so this article is held until it is.', 'encypher-provenance');
            }
            // Without a credential nothing is held, so the outcome is certain.
            return 'publish' === $post_status
                ? __('This site is not connected, so this update will publish unsigned.', 'encypher-provenance')
                : __('This site is not connected, so this article will publish unsigned.', 'encypher-provenance');
        }
        foreach (['connected', 'applies', 'protected_publish_enabled', 'fail_open'] as $key) {
            if (! array_key_exists($key, $facts) || ! is_bool($facts[$key])) {
                return __('We cannot confirm whether this site will wait for Encypher. Open setup to check.', 'encypher-provenance');
            }
        }
        if (true === ($facts['signing_paused'] ?? null) && true === $facts['connected']) {
            // The projection says the master signing switch is paused. A
            // protected publication is still held; nothing else is signed,
            // and nothing signs it later on its own.
            $published = 'publish' === $post_status;
            if (
                true === $facts['protected_publish_enabled']
                && true === $facts['applies']
                && false === $facts['fail_open']
            ) {
                return $published
                    ? __('Signing is paused. The current public version stays live while these changes wait for signing to resume.', 'encypher-provenance')
                    : __('Signing is paused. The first publication stays private until signing resumes and succeeds.', 'encypher-provenance');
            }
            if (false === $facts['applies']) {
                return $published
                    ? __('Signing is paused. This update publishes now without new signing. Resuming signing does not sign it automatically.', 'encypher-provenance')
                    : __('Signing is paused. This publishes now without a signature. Resuming signing does not sign it automatically.', 'encypher-provenance');
            }
            if (true === $facts['fail_open']) {
                return $published
                    ? __('Signing is paused. This update publishes without waiting and without new signing. Resuming signing does not sign it automatically.', 'encypher-provenance')
                    : __('Signing is paused. This publishes without waiting and without a signature. Resuming signing does not sign it automatically.', 'encypher-provenance');
            }
        }
        if (false === $facts['applies']) {
            // Optional automatic signing can be disabled even when signing is not paused.
            return false === ($facts['signing_paused'] ?? null)
                ? __('Publishes now without waiting for signing.', 'encypher-provenance')
                : __('Publishes now. We cannot confirm whether Encypher will sign it.', 'encypher-provenance');
        }
        if (true === $facts['fail_open']) {
            return __('This article can publish without waiting for signing, including when signing fails.', 'encypher-provenance');
        }
        if (
            true === $facts['protected_publish_enabled']
            && true === $facts['applies']
            && true === $facts['connected']
            && false === $facts['fail_open']
        ) {
            return 'publish' === $post_status
                ? __('Your current public version stays live. These changes wait for signing.', 'encypher-provenance')
                : __('This article stays private until signing succeeds.', 'encypher-provenance');
        }

        return __('We cannot confirm whether this site will wait for Encypher. Open setup to check.', 'encypher-provenance');
    }

    /**
     * The sentence this plugin has for one failure code, or null when it has
     * none.
     *
     * Callers that need to know whether a code is named ask for null rather
     * than comparing two translated strings, which stops being an answer the
     * moment the site runs in another language.
     */
    public static function named_failure_message(string $code): ?string
    {
        $messages = [
            'missing_configuration' => __('This site is not connected. Connect this site, then retry signing.', 'encypher-provenance'),
            'missing_api_key' => __('This site is not connected. Connect this site, then retry signing.', 'encypher-provenance'),
            'unsafe_api_base_url' => __('This site connection needs attention. Open Setup, then retry signing.', 'encypher-provenance'),
            'encypher_quota_exhausted' => self::quota_failure_message(),
            'usage_limit_reached' => self::quota_failure_message(),
            'encypher_check_unavailable' => __('Encypher could not check the public article right now. The signing result is unchanged. Run the public check again.', 'encypher-provenance'),
            'feature_not_available' => __('This signing option is not enabled for this site. Ask a site administrator to review the account or choose an available option.', 'encypher-provenance'),
            'encypher_not_entitled' => __('This signing option is not enabled for this site. Ask a site administrator to review the account or choose an available option.', 'encypher-provenance'),
            'cawg_not_authorized' => __('The selected signing identity is not authorized for this site. Choose an available identity, then retry signing.', 'encypher-provenance'),
            'signing_stalled' => __('Signing has stopped making progress. Retry signing. If it stops again, open Technical details and contact support.', 'encypher-provenance'),
            'identity_profile_catalog_stale' => __('Signing identities need to be refreshed. Open Setup, then choose an available identity.', 'encypher-provenance'),
            'identity_profile_unavailable' => __('The selected signing identity is unavailable. Choose an available identity before signing.', 'encypher-provenance'),
            'media_signing_failed' => __('One or more article media items could not be signed. Review them in Media Library, then retry signing.', 'encypher-provenance'),
            'public_delivery_failed' => __('The article is public, but its signed-record check failed. Check the public page again.', 'encypher-provenance'),
            'live_verification_failed' => __('The article is public, but its signed-record check failed. Check the public page again.', 'encypher-provenance'),
            'edit_parent_unavailable' => __('Encypher could not find the signed version this edit builds on. Retry signing to record this article from scratch.', 'encypher-provenance'),
            'embedding_failed' => __('The signed record could not be written into the article. Retry signing.', 'encypher-provenance'),
            'verification_failed' => __('The signed record did not match the published text when it was last checked. Retry signing to record the current text.', 'encypher-provenance'),
            'tampered' => __('The published text no longer matches its signed record. Review the article, then retry signing.', 'encypher-provenance'),
            'signing_retry_exhausted' => __('Signing reached its automatic retry limit. Retry signing once, and contact support if it fails again.', 'encypher-provenance'),
            // Configuration Encypher has to fix. The site does not retry it
            // by itself, and a person's retry works once it is fixed.
            'encypher_signing_certificate_unavailable' => __('Encypher could not find a signing certificate for this organization, so nothing was signed. Contact Encypher support, then retry signing once they confirm it is fixed.', 'encypher-provenance'),
            // Local verdicts and service limits: another identical attempt is
            // refused the same way, so each says what does change the answer.
            // Every code in TERMINAL_FAILURE_CODES is named here.
            'c2pa_compliance_violation' => __('The signed record Encypher returned was incomplete, so this site refused it. Retrying will not change that. Contact Encypher with the technical details below.', 'encypher-provenance'),
            'c2pa_embed_persist_failed' => __('The signed record could not be stored on this site, so retrying will not help. Contact Encypher with the technical details below.', 'encypher-provenance'),
            'fragment_pointers_cap_exceeded' => __('This article is longer than the Encypher service this site is connected to can sign. Retrying will not change that. Contact Encypher: the limit is raised in the service, not in WordPress.', 'encypher-provenance'),
            'publication_update_unrecorded' => __('The saved publication update is incomplete. Cancel the held update, then save and publish your changes again.', 'encypher-provenance'),
            'watermark_continuity_proof_unavailable' => __('Encypher no longer holds the proof needed to re-sign a marked media item without uploading or marking it again. The item was left unchanged. Review the item in Media Library before authorizing any new complete-file upload.', 'encypher-provenance'),
            'watermark_continuity_unsupported_variant' => __('A marked media item uses a layout this Encypher service cannot preserve exactly. The item was left unchanged. Contact Encypher with the technical details below.', 'encypher-provenance'),
            'watermark_continuity_proof_invalid' => __('The retained proof for a marked media item did not match its current bytes or geometry. The item was left unchanged. Contact Encypher with the technical details below.', 'encypher-provenance'),
            'watermark_continuity_upgrade_required' => __('The connected Encypher service does not advertise the exact watermark continuity contract this marked media item requires. Nothing was uploaded. Retry only after Encypher confirms the service was upgraded.', 'encypher-provenance'),
        ];

        return $messages[strtolower($code)] ?? null;
    }

    /**
     * Render the master signing switch: the one control that pauses all new
     * signing on this site, managed or direct, without touching credentials.
     */
    public function render_signing_enabled_field(): void
    {
        $paused = EnvironmentGuard::signing_paused();
        $guidance = self::signing_paused_guidance();
        ?>
        <label class="encypher-signing-master-label">
            <input type="hidden" name="<?php echo esc_attr(EnvironmentGuard::SIGNING_ENABLED_OPTION); ?>" value="0" />
            <input type="checkbox" name="<?php echo esc_attr(EnvironmentGuard::SIGNING_ENABLED_OPTION); ?>" value="1" <?php checked(! $paused); ?> aria-describedby="encypher-signing-enabled-description" />
            <strong><?php esc_html_e('Enable signing', 'encypher-provenance'); ?></strong>
        </label>
        <p id="encypher-signing-enabled-description" class="description">
            <?php esc_html_e('On: this site signs content as the settings below direct. Off: no new signing is started, by anyone or any automatic process. Your connection and credentials are not changed either way.', 'encypher-provenance'); ?>
        </p>
        <p class="encypher-signing-master-current <?php echo $paused ? 'is-paused' : 'is-active'; ?>" role="status">
            <?php echo esc_html($paused
                ? __('Now: signing is paused.', 'encypher-provenance')
                : __('Now: signing is on.', 'encypher-provenance')); ?>
        </p>
        <?php if ($paused) : ?>
            <div class="encypher-signing-paused-guidance">
                <p><strong><?php echo esc_html($guidance['lead']); ?></strong></p>
                <ul>
                    <?php foreach ($guidance['details'] as $detail) : ?>
                        <li><?php echo esc_html($detail); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
        <?php
    }

    /**
     * Render auto-mark on publish field.
     */
    public function render_auto_mark_on_publish_field(): void
    {
        $options = get_option('encypher_provenance_settings', []);
        $checked = isset($options['auto_mark_on_publish']) ? (bool) $options['auto_mark_on_publish'] : true;
        ?>
        <label>
            <input type="checkbox" name="encypher_provenance_settings[auto_mark_on_publish]" value="1" <?php checked($checked); ?> />
            <?php esc_html_e('Request signing when eligible content is published', 'encypher-provenance'); ?>
        </label>
        <p class="description"><?php esc_html_e('The signed record shows when automatic signing completes.', 'encypher-provenance'); ?></p>
        <?php
    }

    /**
     * Render auto-mark on update field.
     */
    public function render_auto_mark_on_update_field(): void
    {
        $options = get_option('encypher_provenance_settings', []);
        $checked = isset($options['auto_mark_on_update']) ? (bool) $options['auto_mark_on_update'] : true;
        ?>
        <label>
            <input type="checkbox" name="encypher_provenance_settings[auto_mark_on_update]" value="1" <?php checked($checked); ?> />
            <?php esc_html_e('Request a new signed record when published content changes', 'encypher-provenance'); ?>
        </label>
        <p class="description"><?php esc_html_e('A changed article needs a new signed record. Earlier records describe earlier content.', 'encypher-provenance'); ?></p>
        <?php
    }

    public function render_protected_publish_field(): void
    {
        $options = get_option('encypher_provenance_settings', []);
        $checked = is_array($options) && ! empty($options['protected_publish_enabled']);
        ?>
        <label>
            <input type="checkbox" name="encypher_provenance_settings[protected_publish_enabled]" value="1" <?php checked($checked); ?> aria-describedby="encypher-protected-publish-description" />
            <?php esc_html_e('Hold publication until signing succeeds', 'encypher-provenance'); ?>
        </label>
        <p id="encypher-protected-publish-description" class="description">
            <?php esc_html_e('Off: WordPress publishes straight away. Signing follows Enable signing and the automatic-signing settings. On: a new article stays private until it is signed, and an update keeps the previously signed version live until the new one is signed.', 'encypher-provenance'); ?>
        </p>
        <p class="encypher-protected-mode-current <?php echo $checked ? 'is-protected' : 'is-unprotected'; ?>" role="status">
            <?php echo esc_html($checked
                ? __('Now: publication waits for signing.', 'encypher-provenance')
                : __('Now: publication never waits for signing.', 'encypher-provenance')); ?>
        </p>
        <?php
    }

    public function render_protected_publish_roles_field(): void
    {
        $options = get_option('encypher_provenance_settings', []);
        $selected = is_array($options) && isset($options['protected_publish_roles'])
            ? (array) $options['protected_publish_roles']
            : [];
        $roles = function_exists('wp_roles') ? wp_roles()->roles : [];
        ?>
        <fieldset>
            <?php foreach ($roles as $slug => $role) : ?>
                <label class="encypher-policy-option">
                    <input type="checkbox" name="encypher_provenance_settings[protected_publish_roles][]" value="<?php echo esc_attr((string) $slug); ?>" <?php checked(in_array((string) $slug, $selected, true)); ?> />
                    <?php echo esc_html((string) ($role['name'] ?? $slug)); ?>
                </label>
            <?php endforeach; ?>
        </fieldset>
        <p class="description">
            <?php echo esc_html(empty($selected)
                ? __('Now: every eligible publisher is covered.', 'encypher-provenance')
                : __('Now: only the selected publishing roles are covered.', 'encypher-provenance')); ?>
        </p>
        <p class="description"><?php esc_html_e('Roles limit who enters protected publishing. Leave every role clear to cover all eligible publishers. This has no effect while protected publishing is off.', 'encypher-provenance'); ?></p>
        <?php
    }

    public function render_protected_publish_terms_field(): void
    {
        $options = get_option('encypher_provenance_settings', []);
        $policy = is_array($options) && isset($options['protected_publish_terms']) && is_array($options['protected_publish_terms'])
            ? $options['protected_publish_terms']
            : [];
        $lines = [];
        foreach ($policy as $taxonomy => $slugs) {
            if (is_array($slugs) && ! empty($slugs)) {
                $lines[] = sanitize_key((string) $taxonomy) . ':' . implode(',', array_map('sanitize_title', $slugs));
            }
        }
        ?>
        <textarea class="large-text code" rows="3" name="encypher_provenance_settings[protected_publish_terms_input]" placeholder="category:news,investigations"><?php echo esc_textarea(implode("\n", $lines)); ?></textarea>
        <p class="description">
            <?php echo esc_html(empty($policy)
                ? __('Now: every desk is covered.', 'encypher-provenance')
                : __('Now: only content matching a listed taxonomy term is covered.', 'encypher-provenance')); ?>
        </p>
        <p class="description"><?php esc_html_e('Optional desk policy, one taxonomy:slug,slug rule per line. Leave blank to cover every desk. This has no effect while protected publishing is off.', 'encypher-provenance'); ?></p>
        <?php
    }

    public function render_non_production_signing_field(): void
    {
        $options = get_option('encypher_provenance_settings', []);
        $checked = is_array($options) && ! empty($options['allow_non_production_signing']);
        $status = EnvironmentGuard::status();
        ?>
        <label>
            <input type="checkbox" name="encypher_provenance_settings[allow_non_production_signing]" value="1" <?php checked($checked); ?> />
            <?php esc_html_e('Allow signing in this non-production environment', 'encypher-provenance'); ?>
        </label>
        <p class="description"><?php echo esc_html(sprintf(
            /* translators: %s: WordPress environment type. */
            __('Current environment: %s. Keep this off on database clones.', 'encypher-provenance'),
            (string) ($status['environment'] ?? 'production')
        )); ?></p>
        <?php
    }


    /**
     * Active IPTC digitalsourcetype terms (cv.iptc.org, release 2024-10-23)
     * offered in the settings picker. Keyed by full URI; values are UI labels.
     * Retired terms (digitalArt, minorHumanEdits, softwareImage) are excluded.
     */
    public const DIGITAL_SOURCE_TYPES = [
        'http://cv.iptc.org/newscodes/digitalsourcetype/digitalCreation' => 'Digital creation (human, non-generative tools)',
        'http://cv.iptc.org/newscodes/digitalsourcetype/humanEdits' => 'Human-edited media',
        'http://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture' => 'Digital capture (camera / recorder)',
        'http://cv.iptc.org/newscodes/digitalsourcetype/computationalCapture' => 'Computational capture (e.g. smartphone HDR)',
        'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia' => 'Created using Generative AI',
        'http://cv.iptc.org/newscodes/digitalsourcetype/compositeWithTrainedAlgorithmicMedia' => 'Edited using Generative AI',
        'http://cv.iptc.org/newscodes/digitalsourcetype/composite' => 'Composite of elements (mixed sources)',
        'http://cv.iptc.org/newscodes/digitalsourcetype/compositeCapture' => 'Composite of captured elements',
        'http://cv.iptc.org/newscodes/digitalsourcetype/compositeSynthetic' => 'Composite including generative AI elements',
        'http://cv.iptc.org/newscodes/digitalsourcetype/algorithmicallyEnhanced' => 'Algorithmically altered (sharpening, noise reduction)',
        'http://cv.iptc.org/newscodes/digitalsourcetype/algorithmicMedia' => 'Pure algorithmic media (no training data)',
        'http://cv.iptc.org/newscodes/digitalsourcetype/dataDrivenMedia' => 'Data-driven media',
        'http://cv.iptc.org/newscodes/digitalsourcetype/screenCapture' => 'Screen capture',
        'http://cv.iptc.org/newscodes/digitalsourcetype/virtualRecording' => 'Virtual event recording',
        'http://cv.iptc.org/newscodes/digitalsourcetype/negativeFilm' => 'Digitised from negative film',
        'http://cv.iptc.org/newscodes/digitalsourcetype/positiveFilm' => 'Digitised from transparency',
        'http://cv.iptc.org/newscodes/digitalsourcetype/print' => 'Digitised from print',
    ];


    /**
     * Images and media: featured-image signing, the choices that let a
     * complete file leave this site, and public reader media checks, under
     * one explanation.
     */
    public function render_images_and_media_field(): void
    {
        $options = get_option('encypher_provenance_settings', []);
        $options = is_array($options) ? $options : [];
        $sign_images = isset($options['auto_sign_images']) ? (bool) $options['auto_sign_images'] : true;
        $full_upload = ! empty($options['allow_full_asset_upload']);
        $upload_scan = ! empty($options['allow_upload_scan']);
        $public_media_checks = EnvironmentGuard::public_media_checks_allowed();
        $file_metadata_selected = FileMetadata::selected($options);
        $file_metadata_entitled = FileMetadata::entitled($options);
        $connected = self::site_is_connected();
        $local_hash_entitled = Capabilities::allows(Capabilities::LOCAL_HASH_SIGNING);
        $watermark_types = Watermark::entitled_types();
        $watermark_label = match (implode(',', $watermark_types)) {
            'image' => __('Watermark images', 'encypher-provenance'),
            'audio' => __('Watermark audio', 'encypher-provenance'),
            'video' => __('Watermark video', 'encypher-provenance'),
            'image,audio' => __('Watermark images and audio', 'encypher-provenance'),
            'image,video' => __('Watermark images and video', 'encypher-provenance'),
            'audio,video' => __('Watermark audio and video', 'encypher-provenance'),
            'image,audio,video' => __('Watermark images, audio and video', 'encypher-provenance'),
            default => '',
        };
        ?>
        <fieldset class="encypher-images-media">
            <legend class="screen-reader-text"><?php esc_html_e('Images and media', 'encypher-provenance'); ?></legend>
            <p id="encypher-images-media-description" class="description encypher-images-media-explanation">
                <?php esc_html_e('Featured images are signed with their article. By default, media signing works on this server and sends Encypher the file structure, a digest of its contents, and any metadata selected for signing, not the complete file. Each option below is a separate choice: sending private files for signing, scanning new uploads, and letting readers check published media. Text signing and text verification work either way.', 'encypher-provenance'); ?>
            </p>
            <?php if (! $connected) : ?>
                <p class="notice notice-info inline"><?php esc_html_e('Media signing starts once this site is connected.', 'encypher-provenance'); ?></p>
            <?php elseif (! $full_upload && ! $local_hash_entitled) : ?>
                <p class="notice notice-warning inline"><?php esc_html_e('The current organization authorization for local hashing is missing or expired. With complete-file uploads off, media without consented watermarking will not be signed until the authorization is refreshed.', 'encypher-provenance'); ?></p>
            <?php endif; ?>
            <label class="encypher-policy-option" for="encypher-auto-sign-images">
                <input type="checkbox" id="encypher-auto-sign-images" name="encypher_provenance_settings[auto_sign_images]" value="1" aria-describedby="encypher-images-media-description" <?php checked($sign_images); ?> />
                <?php esc_html_e('Sign featured images when signing post content', 'encypher-provenance'); ?>
            </label>
            <label class="encypher-policy-option" for="encypher-allow-full-asset-upload">
                <input type="checkbox" id="encypher-allow-full-asset-upload" name="encypher_provenance_settings[allow_full_asset_upload]" value="1" aria-describedby="encypher-images-media-description" <?php checked($full_upload); ?> />
                <?php esc_html_e('Allow complete media files to be sent to Encypher for signing', 'encypher-provenance'); ?>
            </label>
            <label class="encypher-policy-option" for="encypher-allow-upload-scan">
                <input type="checkbox" id="encypher-allow-upload-scan" name="encypher_provenance_settings[allow_upload_scan]" value="1" aria-describedby="encypher-media-check-upload-description" <?php checked($upload_scan); ?> />
                <?php esc_html_e('Scan new uploads for existing provenance (sends complete files to Encypher)', 'encypher-provenance'); ?>
            </label>
            <p id="encypher-media-check-upload-description" class="description"><?php esc_html_e('Upload scans send each new file in full when it is uploaded. Public media checks below and complete-file signing above keep their own separate choices.', 'encypher-provenance'); ?></p>
            <label class="encypher-policy-option" for="encypher-public-media-checks">
                <input type="hidden" name="<?php echo esc_attr(EnvironmentGuard::PUBLIC_MEDIA_CHECKS_OPTION); ?>" value="0" />
                <input type="checkbox" id="encypher-public-media-checks" name="<?php echo esc_attr(EnvironmentGuard::PUBLIC_MEDIA_CHECKS_OPTION); ?>" value="1" aria-describedby="encypher-public-media-checks-description encypher-public-media-checks-independence" <?php checked($public_media_checks); ?> />
                <?php esc_html_e('Allow public media checks', 'encypher-provenance'); ?>
            </label>
            <p id="encypher-public-media-checks-description" class="description">
                <?php esc_html_e('Off unless you turn it on. When on, any visitor, including one who is not signed in, can make this site check a published media file with Encypher. For each check the site sends a freshly computed hash of the file and the complete signed manifest store embedded in it. That store can include thumbnails or previews of the media. When the file type has no such compact form, when the compact request would be no smaller than the file, or when Encypher cannot accept it, including when it answers that the request is too large (HTTP 413), the site sends the published file itself, up to 4 MiB.', 'encypher-provenance'); ?>
            </p>
            <p id="encypher-public-media-checks-independence" class="description">
                <?php esc_html_e('When off, the site sends nothing to Encypher for reader media checks, including checks already queued or with an earlier result stored. A request already sent cannot be recalled. Hiding reader badges is a separate choice under Reader experience. Text verification, signing and upload scans do not depend on this option.', 'encypher-provenance'); ?>
            </p>
            <p class="encypher-public-media-checks-current" role="status">
                <?php echo esc_html($public_media_checks
                    ? __('Now: readers can check published media with Encypher.', 'encypher-provenance')
                    : __('Now: public media checks are off.', 'encypher-provenance')); ?>
            </p>
            <label class="encypher-policy-option" for="encypher-sign-file-metadata">
                <input type="checkbox" id="encypher-sign-file-metadata" name="encypher_provenance_settings[<?php echo esc_attr(FileMetadata::SETTING); ?>]" value="1" aria-describedby="encypher-sign-file-metadata-description" <?php checked($file_metadata_selected); ?> <?php disabled(! $file_metadata_entitled); ?> />
                <?php esc_html_e('Sign each file\'s own caption, credit, copyright and keywords', 'encypher-provenance'); ?>
            </label>
            <p id="encypher-sign-file-metadata-description" class="description"><?php
                if ($file_metadata_entitled) {
                    esc_html_e('When Encypher receives the file, it reads these fields itself. When the file stays on this site, the plugin reports what WordPress read from the file at upload, and the signature says so. An edited caption is signed as your own statement, except on images inside a rich article, where the file\'s caption is signed.', 'encypher-provenance');
                } else {
                    esc_html_e('Not available on this account: requires the CAWG metadata entitlement.', 'encypher-provenance');
                }
            ?></p>
            <?php if ([] !== $watermark_types) : ?>
                <label class="encypher-policy-option" for="encypher-watermark-media">
                    <input type="checkbox" id="encypher-watermark-media" name="encypher_provenance_settings[<?php echo esc_attr(Watermark::SETTING); ?>]" value="1" aria-describedby="encypher-images-media-description encypher-watermark-media-description" <?php checked(Watermark::selected($options)); ?> />
                    <?php echo esc_html($watermark_label); ?>
                </label>
                <p id="encypher-watermark-media-description" class="description">
                    <?php esc_html_e('While watermarking is on, each file you sign in a media type included with your account is sent in full to Encypher. Encypher adds an invisible watermark, signs the file and returns it. The marked file replaces the one here. With watermarking off, media signing keeps the complete file on this site only while the separate "Allow complete media files" option is also off. Local signing still sends Encypher the file structure, a digest of its contents, and any metadata selected for signing.', 'encypher-provenance'); ?>
                </p>
            <?php endif; ?>
        </fieldset>
        <?php
    }

    public function render_local_hashing_field(): void
    {
        $options = get_option('encypher_provenance_settings', []);
        $authorized = Capabilities::allows(Capabilities::LOCAL_HASH_SIGNING);
        $saved_local = ! is_array($options)
            || ! array_key_exists('local_hashing', $options)
            || ! empty($options['local_hashing']);
        ?>
        <label for="encypher-local-hashing" class="screen-reader-text">
            <?php esc_html_e('Media signing method', 'encypher-provenance'); ?>
        </label>
        <select
            id="encypher-local-hashing"
            name="encypher_provenance_settings[local_hashing]"
            aria-describedby="encypher-local-hashing-description"
            <?php disabled(! $authorized); ?>
        >
            <option value="1" <?php selected($saved_local); ?>><?php esc_html_e('Sign on your server', 'encypher-provenance'); ?></option>
            <option value="0" <?php selected(! $saved_local); ?>><?php esc_html_e('Send the file to Encypher', 'encypher-provenance'); ?></option>
        </select>
        <p id="encypher-local-hashing-description" class="description"><?php
            if ($authorized) {
                esc_html_e('Signing on your server calculates each file\'s fingerprint locally and sends Encypher the file structure, content digest and any metadata selected for signing, but not the complete file. Signing at Encypher sends the file itself over an encrypted connection.', 'encypher-provenance');
            } elseif (! self::site_is_connected()) {
                esc_html_e('Media signing starts once this site is connected. Signing on your server is included with every account.', 'encypher-provenance');
            } else {
                esc_html_e('Signing on your server is included with every account, but the current account authorization is missing or expired. Check the API connection to refresh it. Until then, media is signed only when complete files may be sent.', 'encypher-provenance');
            }
        ?></p>
        <?php
    }



    /**
     * Render post types field.
     */
    public function render_post_types_field(): void
    {
        $options = get_option('encypher_provenance_settings', []);
        $selected_types = isset($options['post_types']) ? (array) $options['post_types'] : ['post', 'page'];
        $post_types = function_exists('get_post_types')
            ? get_post_types(['public' => true], 'objects')
            : [];
        if (empty($post_types)) {
            $post_types = [];
            foreach (array_values(array_unique(array_merge(['post', 'page'], $selected_types))) as $slug) {
                $post_types[$slug] = (object) ['name' => $slug, 'label' => ucfirst((string) $slug)];
            }
        }
        ?>
        <fieldset>
            <?php foreach ($post_types as $post_type): ?>
                <label style="display:block; margin-bottom:5px;">
                    <input type="checkbox"
                           name="encypher_provenance_settings[post_types][]"
                           value="<?php echo esc_attr($post_type->name); ?>"
                           <?php checked(in_array($post_type->name, $selected_types, true)); ?> />
                    <?php echo esc_html($post_type->label); ?>
                </label>
            <?php endforeach; ?>
        </fieldset>
        <p class="description"><?php esc_html_e('Choose which content types Encypher signs automatically.', 'encypher-provenance'); ?></p>
        <?php
    }

    public function render_reporting_field(): void
    {
        $settings = get_option('encypher_provenance_settings', []);
        // The checkbox shows the policy the scheduled reports obey, filter
        // included, so a stored "1" or a filter override reads as it acts.
        $enabled = Rest::reporting_enabled(is_array($settings) ? $settings : []);
        ?>
        <label>
            <input type="checkbox" name="encypher_provenance_settings[reporting_enabled]" value="1" <?php checked($enabled); ?> />
            <?php esc_html_e('Send scheduled site status and daily reader check totals to Encypher', 'encypher-provenance'); ?>
        </label>
        <p class="description"><?php esc_html_e('Status reports include this site\'s address and name, the administrator and Encypher account email addresses, the install ID, WordPress and plugin versions, setup milestones and the number of signed posts. Reader check totals are counts per result, with no reader, post or URL detail.', 'encypher-provenance'); ?></p>
        <p class="description"><?php esc_html_e('Turning this off keeps the site connected. Signing, connection and credential checks, and queued actions such as retractions continue. The status reports also bring back Encypher runtime settings and plugin alerts, adopt a renewed credential expiry date and retry domain verification, so those stop while this is off. Support requests are separate and are sent only when you submit one.', 'encypher-provenance'); ?></p>
        <?php
    }


    /**
     * Whether signed articles are listed in the public Encypher registry.
     */
    public function render_registry_projection_field(): void
    {
        $enabled = PublisherPublication::registry_projection_enabled();
        ?>
        <label>
            <input type="checkbox" name="encypher_provenance_settings[registry_projection_enabled]" value="1" <?php checked($enabled); ?> aria-describedby="encypher-registry-projection-description" />
            <?php esc_html_e('List signed articles in the public Encypher registry', 'encypher-provenance'); ?>
        </label>
        <p id="encypher-registry-projection-description" class="description">
            <?php esc_html_e('When an article is signed, Encypher lists it in a public registry that readers, search engines and AI platforms can look up. The registry keeps a hash of the article, its address, its publication time, its AI or human declaration and a signed record, not the article text. Turn this off to keep signing working while leaving your articles out of that list, for example before you sign paywalled articles. Articles already listed stay listed.', 'encypher-provenance'); ?>
        </p>
        <?php
    }

    /**
     * Render the WordPress AI plugin signing field.
     */
    public function render_wordpress_ai_enabled_field(): void
    {
        $options = get_option('encypher_provenance_settings', []);
        $enabled = isset($options['wordpress_ai_enabled']) ? (bool) $options['wordpress_ai_enabled'] : false;
        $wpai_active = class_exists('WP_AI\\Plugin') || class_exists('WordPressAI\\Plugin') || class_exists('WP_AI_Experiments\\Plugin')
            || function_exists('wp_register_ability') || function_exists('wp_do_ability');
        ?>
        <label>
            <input type="checkbox" name="encypher_provenance_settings[wordpress_ai_enabled]" value="1" <?php checked($enabled, true); ?> />
            <?php esc_html_e('Sign content from the WordPress AI plugin', 'encypher-provenance'); ?>
        </label>
        <?php if (!$wpai_active): ?>
        <p class="description" style="color:#856404;">
            <img src="<?php echo esc_url(ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-mark-navy.svg'); ?>" alt="" width="16" height="16" style="vertical-align:middle;" aria-hidden="true" />
            <?php esc_html_e('The WordPress AI plugin does not appear to be active, so this setting does nothing until it is installed and switched on.', 'encypher-provenance'); ?>
        </p>
        <?php else: ?>
        <p class="description">
            <?php esc_html_e('Text the WordPress AI plugin writes is sent for signing. The recorded result shows whether signing completed.', 'encypher-provenance'); ?>
        </p>
        <?php endif; ?>
        <?php
    }



    /**
     * Add a single "Provenance" column to a configured type's native list
     * table (manage_{type}_posts_columns).
     *
     * @param array $columns Existing columns.
     * @return array Columns with the provenance column appended.
     */
    public function add_content_provenance_column(array $columns): array
    {
        $columns['encypher_provenance'] = __('Signing / publication', 'encypher-provenance');
        return $columns;
    }

    /**
     * Render the provenance cell for a configured type's list row
     * (manage_{type}_posts_custom_column).
     *
     * @param string $column  Current column key.
     * @param int    $post_id Row post ID.
     */
    public function render_content_provenance_column(string $column, int $post_id): void
    {
        if ('encypher_provenance' !== $column) {
            return;
        }

        $details = self::canonical_details_for_post($post_id);
        $display_state = (string) $details['display_state'];
        $assurance_state = (string) $details['assurance_state'];
        $registry = class_exists(PublisherPublication::class)
            ? PublisherPublication::projection($post_id)
            : [];
        $registry = is_array($registry) ? $registry : [];
        $registry_state = (string) ($registry['delivery_state'] ?? '');
        $registry_states = ['pending', 'retry', 'failed', 'published'];
        // While signing is waiting, nothing on this row is broken. The one
        // sentence that names the wait replaces the attention wording it
        // explains, rather than sitting underneath it (D14/D15).
        $wait_reason = self::signing_wait_sentence($post_id);
        $waiting_status = '' !== $wait_reason && 'needs_attention' === $display_state;
        $waiting_assurance = '' !== $wait_reason && 'failed' === $assurance_state;
        $status_label = $waiting_status ? $wait_reason : $this->classic_status_label($display_state);
        $no_page_marked = self::live_check_marked_no_page($post_id, $assurance_state);
        $assurance_label = $waiting_assurance
            ? $wait_reason
            : ($no_page_marked ? __('Public; no page carries marks', 'encypher-provenance') : $this->classic_assurance_label($assurance_state));
        echo '<span class="encypher-provenance-state" data-encypher-display-state="'
            . esc_attr($display_state) . '" data-encypher-assurance-state="'
            . esc_attr($assurance_state) . '"';
        if (in_array($registry_state, $registry_states, true)) {
            echo ' data-encypher-registry-state="' . esc_attr($registry_state) . '"'
                . ' data-encypher-registry-attempts="' . esc_attr((string) max(0, (int) ($registry['attempts'] ?? 0))) . '"'
                . ' data-encypher-registry-max-attempts="' . esc_attr((string) max(0, (int) ($registry['max_attempts'] ?? 0))) . '"';
        }
        echo '><img class="encypher-status-icon" src="' . esc_url($this->content_state_icon_url($display_state, $assurance_state, $no_page_marked))
            . '" alt="" width="16" height="16" aria-hidden="true" /> ' . esc_html($status_label) . '</span>';
        echo '<br /><span class="description encypher-publication-state">'
            . esc_html(sprintf(
                /* translators: %s: publication status for this content item. */
                __('Publication: %s', 'encypher-provenance'),
                $assurance_label
            ))
            . '</span>';

        if ('' !== $wait_reason && ! $waiting_status && ! $waiting_assurance) {
            echo '<br /><span class="description encypher-signing-wait">'
                . esc_html($wait_reason) . '</span>';
        }

        $registry_error = self::safe_failure_text((string) ($registry['error'] ?? ''), 160);
        if ('' !== $registry_error && in_array($registry_state, ['retry', 'failed'], true)) {
            echo '<details class="encypher-registry-error"><summary>'
                . esc_html__('Registry delivery details', 'encypher-provenance')
                . '</summary><code>' . esc_html($registry_error) . '</code></details>';
        }

        $registry_actions = isset($registry['actions']) && is_array($registry['actions'])
            ? $registry['actions']
            : [];
        $can_retry_registry = ! empty($registry['retryable'])
            || ! empty($registry_actions['can_retry_registry']);
        if ($can_retry_registry) {
            $retry_url = wp_nonce_url(
                add_query_arg(
                    ['action' => 'encypher_retry_registry', 'post_id' => $post_id],
                    admin_url('admin-post.php')
                ),
                'encypher_retry_registry_' . $post_id
            );
            echo '<br /><a href="' . esc_url($retry_url) . '" class="button button-small encypher-registry-retry" data-post-id="'
                . esc_attr((string) $post_id) . '">' . esc_html__('Retry registry delivery', 'encypher-provenance') . '</a>';
        }
    }

    /**
     * Render the provenance status filter dropdown above native Posts/Pages
     * list tables (restrict_manage_posts).
     *
     * @param string $post_type Current list-table post type.
     */
    public function render_provenance_list_filter(string $post_type): void
    {
        $settings = get_option('encypher_provenance_settings', []);
        $eligible = isset($settings['post_types']) && is_array($settings['post_types'])
            ? $settings['post_types'] : ['post', 'page'];
        if (! in_array($post_type, $eligible, true)) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter; narrows the query only, changes no state.
        $current = isset($_GET['encypher_provenance']) ? sanitize_key(wp_unslash($_GET['encypher_provenance'])) : '';
        $options = [
            ''                => __('All signing states', 'encypher-provenance'),
            'not_signed'      => __('Not yet signed', 'encypher-provenance'),
            'unknown'         => __('Unknown coverage state', 'encypher-provenance'),
            'signing'         => __('Signing queued', 'encypher-provenance'),
            'signed'          => __('Signed, not checked here', 'encypher-provenance'),
            'verified'        => __('Signed, checked', 'encypher-provenance'),
            'edited'          => __('Edited since signing', 'encypher-provenance'),
            'needs_attention' => __('Needs attention', 'encypher-provenance'),
            'retracted'       => __('Retracted', 'encypher-provenance'),
        ];
        echo '<label class="screen-reader-text" for="encypher_provenance_filter">'
            . esc_html__('Filter by signing state', 'encypher-provenance') . '</label>';
        echo '<select name="encypher_provenance" id="encypher_provenance_filter">';
        foreach ($options as $value => $text) {
            echo '<option value="' . esc_attr($value) . '"' . selected($current, $value, false) . '>'
                . esc_html($text) . '</option>';
        }
        echo '</select>';
    }

    /**
     * Constrain the native list query by the selected provenance filter
     * (pre_get_posts). Admin main query only.
     *
     * @param \WP_Query $query Current query.
     */
    public function filter_list_by_provenance($query): void
    {
        if (! is_admin() || ! ($query instanceof \WP_Query) || ! $query->is_main_query()) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter; narrows the query only, changes no state.
        $filter = isset($_GET['encypher_provenance']) ? sanitize_key(wp_unslash($_GET['encypher_provenance'])) : '';
        if ('' === $filter) {
            return;
        }

        $query_post_type = $query->get('post_type');
        if (is_array($query_post_type)) {
            $query_post_types = array_map('sanitize_key', $query_post_type);
        } else {
            $query_post_type = sanitize_key((string) $query_post_type);
            if ('' === $query_post_type || 'any' === $query_post_type) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list scope.
                $query_post_type = isset($_GET['post_type']) ? sanitize_key(wp_unslash($_GET['post_type'])) : 'post';
            }
            $query_post_types = [$query_post_type];
        }
        $settings = get_option('encypher_provenance_settings', []);
        $eligible_types = isset($settings['post_types']) && is_array($settings['post_types'])
            ? array_map('sanitize_key', $settings['post_types'])
            : ['post', 'page'];
        if (! array_intersect($query_post_types, $eligible_types)) {
            return;
        }

        if (! in_array($filter, ['not_signed', 'signing', 'signed', 'verified', 'edited', 'needs_attention', 'retracted', 'unknown'], true)) {
            return;
        }
        $query->set('encypher_coverage_state', $filter);
        $query->set('encypher_coverage_post_types', $query_post_types);
    }

    /**
     * Add the contextual Sign, Verify, or Retry action to native list rows
     * (post_row_actions / page_row_actions).
     *
     * @param array    $actions Existing row actions.
     * @param \WP_Post $post    Row post object.
     * @return array Row actions with the provenance action appended.
     */
    public function add_provenance_row_action(array $actions, $post): array
    {
        if (! ($post instanceof \WP_Post) || ! current_user_can('edit_post', $post->ID)) {
            return $actions;
        }
        if (! self::site_is_connected()) {
            return $actions;
        }
        $settings = get_option('encypher_provenance_settings', []);
        $eligible = isset($settings['post_types']) && is_array($settings['post_types'])
            ? $settings['post_types'] : ['post', 'page'];
        if (! in_array($post->post_type, $eligible, true)) {
            return $actions;
        }

        $details = self::canonical_details_for_post((int) $post->ID);
        $display_state = (string) $details['display_state'];
        $verification_url = ReportUrl::build(
            (string) get_post_meta($post->ID, '_encypher_provenance_instance_id', true)
        );
        $is_signed = in_array($display_state, ['signed', 'verified'], true);
        $needs_attention = in_array($display_state, ['edited', 'needs_attention'], true);
        if ($is_signed && class_exists(PublicationAssurance::class)) {
            $receipt_url = PublicationAssurance::receipt_url((int) $post->ID);
            if ('' !== $receipt_url) {
                $actions['encypher_receipt'] = '<a href="' . esc_url($receipt_url) . '">'
                    . esc_html__('Publication receipt', 'encypher-provenance') . '</a>';
            }
        }
        if ('signing' === $display_state) {
            return $actions;
        }

        if (! $needs_attention && $verification_url && $is_signed) {
            $actions['encypher_verify'] = '<a href="' . esc_url($verification_url) . '">'
                . esc_html__('Check signed content', 'encypher-provenance') . '</a>';
            return $actions;
        }
        if ('' !== self::signing_wait_sentence((int) $post->ID)) {
            // The work is queued and will run itself, or the whole site is
            // waiting for its account link. A Retry link here would ask a
            // publisher to fix something that is not broken, or to repeat an
            // attempt that cannot succeed until an account is connected.
            return $actions;
        }

        if ('needs_attention' === $display_state
            && ! self::failure_resolution(self::recorded_failure((int) $post->ID))['retryable']
        ) {
            // The same resolver the Status card and the editor read: a
            // refusal this plugin cannot retry away is never offered a Retry,
            // here either.
            return $actions;
        }

        $url = wp_nonce_url(
            admin_url('admin-post.php?action=encypher_sign_single&post=' . $post->ID),
            'encypher_sign_single_' . $post->ID
        );
        $key = ($needs_attention || $is_signed) ? 'encypher_retry' : 'encypher_sign';
        // The same label the Status card puts on this article's button. A
        // signed article with no report falls through to the retry wording.
        $label = self::status_item_action_label(
            in_array($display_state, self::FOCUS_STATES, true) ? $display_state : 'needs_attention'
        );
        $actions[$key] = '<a href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
        return $actions;
    }

    /**
     * Register the "Sign with Encypher" native bulk action
     * (bulk_actions-edit-{type}).
     *
     * @param array $actions Existing bulk actions.
     * @return array Bulk actions with the sign action appended.
     */
    public function add_bulk_sign_action(array $actions): array
    {
        // A disconnected site has nothing to sign with, and a site whose
        // credential belongs to no account cannot sign until one is
        // connected. Offering the action would only queue refusals.
        if (! self::site_is_connected() || self::account_link_required()) {
            return $actions;
        }
        $actions['encypher_sign'] = __('Sign with Encypher', 'encypher-provenance');
        return $actions;
    }

    /** Whether a signing credential is stored for this site (ConnectionSecurity owns the test). */
    public static function site_is_connected(): bool
    {
        return ConnectionSecurity::site_connected();
    }

    /**
     * Whether a no-credential failure (ErrorLog::NO_CREDENTIAL_CODES) is now
     * resolved: a request from this site can use its credential. A stored
     * key alone is not enough; with a network reconnect pending the key is
     * set aside for requests, so the same failure is current and stays shown.
     */
    private static function no_credential_failures_resolved(): bool
    {
        $settings = get_option('encypher_provenance_settings', []);
        $connection = Multisite::content_connection(is_array($settings) ? $settings : []);
        return '' !== trim((string) ($connection['api_key'] ?? ''));
    }

    /**
     * Handle the "Sign with Encypher" bulk action
     * (handle_bulk_actions-edit-{type}).
     *
     * Enqueues each capable post onto the durable signing jobs table, shared
     * by publish, update and retry. WP-Cron or a manual queue pass processes it;
     * there is no second signing pipeline.
     *
     * @param string $redirect_to Redirect URL WordPress will send after the action.
     * @param string $doaction    The bulk action key.
     * @param array  $post_ids    Selected post IDs.
     * @return string Redirect URL with exact queue outcomes appended.
     */
    public function handle_bulk_sign_action(string $redirect_to, string $doaction, array $post_ids): string
    {
        if ('encypher_sign' !== $doaction) {
            return $redirect_to;
        }

        $counts = ['queued' => 0, 'already_running' => 0, 'completed' => 0, 'failed' => 0, 'skipped' => 0, 'paused' => 0];
        $user_id = get_current_user_id();
        foreach ($post_ids as $raw_id) {
            $post_id = (int) $raw_id;
            if (! $post_id || ! current_user_can('edit_post', $post_id)) {
                $counts['skipped']++;
                continue;
            }
            $outcome = $this->schedule_deferred_sign($post_id, $user_id);
            if (is_wp_error($outcome)) {
                // An intentional pause is not a failure of the request.
                $counts[EnvironmentGuard::SIGNING_PAUSED_ERROR_CODE === $outcome->get_error_code() ? 'paused' : 'failed']++;
                continue;
            }
            $status = (string) ($outcome['status'] ?? '');
            if (isset($counts[$status])) {
                $counts[$status]++;
            } else {
                $counts['failed']++;
            }
        }

        return add_query_arg([
            'encypher_signed' => $counts['queued'],
            'encypher_already_running' => $counts['already_running'],
            'encypher_completed' => $counts['completed'],
            'encypher_failed' => $counts['failed'],
            'encypher_skipped' => $counts['skipped'],
            'encypher_paused' => $counts['paused'],
        ], $redirect_to);
    }

    /**
     * Handle the single-row "Sign with Encypher" action from a native list row
     * (admin_post_encypher_sign_single). Nonce + capability protected.
     */
    public function handle_single_sign_action(): void
    {
        $post_id = isset($_GET['post']) ? (int) $_GET['post'] : 0;
        if (! $post_id || ! current_user_can('edit_post', $post_id)) {
            wp_die(esc_html__('You are not allowed to sign this content.', 'encypher-provenance'));
        }
        check_admin_referer('encypher_sign_single_' . $post_id);

        $outcome = $this->schedule_deferred_sign($post_id, get_current_user_id());

        $referer = wp_get_referer();
        $redirect = $referer ? $referer : admin_url('edit.php');
        $paused = is_wp_error($outcome) && EnvironmentGuard::SIGNING_PAUSED_ERROR_CODE === $outcome->get_error_code();
        $status = is_wp_error($outcome) ? 'failed' : (string) ($outcome['status'] ?? 'failed');
        wp_safe_redirect(add_query_arg([
            'encypher_signed' => 'queued' === $status ? 1 : 0,
            'encypher_already_running' => 'already_running' === $status ? 1 : 0,
            'encypher_completed' => 'completed' === $status ? 1 : 0,
            'encypher_failed' => ('failed' === $status && ! $paused) ? 1 : 0,
            'encypher_paused' => $paused ? 1 : 0,
        ], $redirect));
        exit;
    }

    /**
     * Queue a post through Rest's canonical coordinator.
     *
     * @param int $post_id Post to sign.
     * @param int $user_id Acting user impersonated by the deferred run.
     * @return array{status:string,post_id:int}|\WP_Error
     */
    private function schedule_deferred_sign(int $post_id, int $user_id)
    {
        $document_id = get_post_meta($post_id, '_encypher_provenance_document_id', true);
        $status = (string) get_post_meta($post_id, '_encypher_provenance_status', true);
        $is_update = ! empty($document_id)
            || in_array($status, ['c2pa_protected', 'c2pa_verified', 'signed', 'verified', 'modified'], true);
        return (new Rest())->request_signing($post_id, $is_update, $user_id);
    }

    /**
     * Show the exact result of a native "Sign with Encypher" action.
     */
    public function render_bulk_sign_notice(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect results from nonce/capability-protected handlers.
        if (! isset($_GET['encypher_signed'])) {
            return;
        }
        $queued = absint(wp_unslash($_GET['encypher_signed'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect count, cast to int.
        $running = isset($_GET['encypher_already_running']) ? absint(wp_unslash($_GET['encypher_already_running'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect count, cast to int.
        $completed = isset($_GET['encypher_completed']) ? absint(wp_unslash($_GET['encypher_completed'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect count, cast to int.
        $failed = isset($_GET['encypher_failed']) ? absint(wp_unslash($_GET['encypher_failed'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect count, cast to int.
        $skipped = isset($_GET['encypher_skipped']) ? absint(wp_unslash($_GET['encypher_skipped'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect count, cast to int.
        $paused = isset($_GET['encypher_paused']) ? absint(wp_unslash($_GET['encypher_paused'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect count, cast to int.
        if ($paused > 0) {
            printf(
                '<div class="notice notice-warning is-dismissible"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
                esc_html__('Signing is paused by a site administrator. Items refused because of the pause were not started; items already queued are kept. Turn on Enable signing in Settings to resume.', 'encypher-provenance'),
                esc_url(admin_url('admin.php?page=encypher-settings')),
                esc_html__('Open Settings', 'encypher-provenance')
            );
            if (0 === $queued + $running + $completed + $failed + $skipped) {
                return;
            }
        }
        $class = ($failed > 0 || $skipped > 0)
            ? 'notice notice-warning is-dismissible'
            : (($queued > 0 || $running > 0) ? 'notice notice-info is-dismissible' : 'notice notice-success is-dismissible');
        printf(
            '<div class="%1$s"><p>%2$s <a href="%3$s">%4$s</a></p></div>',
            esc_attr($class),
            esc_html(sprintf(
                /* translators: 1: queued, 2: already running, 3: completed now, 4: failed, 5: skipped. */
                __('Signing request results: %1$d queued, %2$d already running, %3$d completed now, %4$d failed, %5$d skipped.', 'encypher-provenance'),
                $queued,
                $running,
                $completed,
                $failed,
                $skipped
            )),
            esc_url(admin_url('admin.php?page=encypher#encypher-queue-title')),
            esc_html__('Review signing status', 'encypher-provenance')
        );
    }
}

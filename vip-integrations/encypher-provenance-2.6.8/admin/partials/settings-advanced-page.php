<?php
/**
 * Advanced: connection, delivery options, environment, the Terms-page
 * notice and diagnostics.
 *
 * @var array<string,mixed> $settings
 * @var bool                $is_connected
 * @var bool                $wp_ai_visible
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included inside Admin::render_advanced_page().

if (! defined('ABSPATH')) {
    exit;
}
?>
<div class="wrap encypher-settings-page">
    <?php
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- page-header.php consumes this screen title in the same scope.
    $encypher_page_title = __('Advanced', 'encypher-provenance');
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- page-header.php consumes this description in the same scope.
    $encypher_page_description = __('Settings a site sets once, plus connection and diagnostics.', 'encypher-provenance');
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- page-header.php includes screen-nav.php, which consumes the active tab in the same scope.
    $encypher_current_screen = 'advanced';
    include __DIR__ . '/page-header.php';
    ?>

    <?php settings_errors('encypher_provenance_settings'); ?>

    <?php if (! $is_connected) : ?>
        <?php include __DIR__ . '/not-connected-banner.php'; ?>
    <?php endif; ?>

    <form method="post" action="options.php" class="encypher-card encypher-behavior-settings">
        <?php settings_fields('encypher_provenance_settings_group'); ?>
        <input type="hidden" name="encypher_provenance_settings[_encypher_screen]" value="advanced" />
        <table class="form-table" role="presentation">
            <tbody>
                <tr>
                    <th scope="row"><?php esc_html_e('Media signing method', 'encypher-provenance'); ?></th>
                    <td><?php $this->render_local_hashing_field(); ?></td>
                </tr>
                <tr id="encypher-image-delivery">
                    <th scope="row"><?php esc_html_e('Serve signed images unresized', 'encypher-provenance'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="encypher_provenance_settings[vip_original_only_enabled]" value="1" <?php checked(\EncypherProvenance\VipMediaDelivery::original_only_setting($settings)); ?> aria-describedby="encypher-vip-original-only-description" />
                            <?php esc_html_e('Serve signed images from the exact original file', 'encypher-provenance'); ?>
                        </label>
                        <p id="encypher-vip-original-only-description" class="description">
                            <?php esc_html_e('Readers and machines get the signed original, so an image downloaded from your page still verifies. WordPress resized copies carry no signature, and neither do copies made by an image CDN, so this also keeps Jetpack Site Accelerator, EWWW Easy IO and Optimole from serving a resized copy of a signed image. The cost is bandwidth: signed images are served at full size, with no smaller responsive sizes. This is on by default. Turn it off only if your image pipeline signs resized copies, or if bandwidth matters more than a downloaded image verifying.', 'encypher-provenance'); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Shortcodes to sign', 'encypher-provenance'); ?></th>
                    <td>
                        <input
                            type="text"
                            class="regular-text"
                            id="encypher-signable-shortcodes"
                            name="encypher_provenance_settings[signable_shortcodes]"
                            value="<?php echo esc_attr((string) ($settings['signable_shortcodes'] ?? '')); ?>"
                            aria-describedby="encypher-signable-shortcodes-description"
                        />
                        <p id="encypher-signable-shortcodes-description" class="description">
                            <?php esc_html_e('A comma list of shortcode tags, without brackets. Encypher signs the text that the core caption, gallery, audio, video and playlist shortcodes produce. Add a tag here only when its output is the same for every reader and does not change with the clock: a pull quote, a fact box, a recipe card. Anything left off still appears on the page, and is not covered by the signature.', 'encypher-provenance'); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Blocks to sign', 'encypher-provenance'); ?></th>
                    <td>
                        <input
                            type="text"
                            class="regular-text"
                            id="encypher-signable-blocks"
                            name="encypher_provenance_settings[signable_blocks]"
                            value="<?php echo esc_attr((string) ($settings['signable_blocks'] ?? '')); ?>"
                            aria-describedby="encypher-signable-blocks-description"
                        />
                        <p id="encypher-signable-blocks-description" class="description">
                            <?php esc_html_e('A comma list of block names, such as acme/fact-box. A block that a plugin renders on every page view is not signed: Encypher signs what the author saved in it and never runs its code, and a block that saves nothing stays on the page without being covered. Add a block here only when what it shows is the same for every reader and does not change with the clock.', 'encypher-provenance'); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Re-sign on rendered text changes', 'encypher-provenance'); ?></th>
                    <td>
                        <label for="encypher-resign-on-render-drift">
                            <input
                                type="checkbox"
                                id="encypher-resign-on-render-drift"
                                name="encypher_provenance_settings[resign_on_render_drift]"
                                value="1"
                                <?php checked(\EncypherProvenance\SignedDelivery::resign_on_drift_enabled()); ?>
                                aria-describedby="encypher-resign-on-render-drift-description"
                            />
                            <?php esc_html_e('Re-sign automatically when an article\'s rendered text changes', 'encypher-provenance'); ?>
                        </label>
                        <p id="encypher-resign-on-render-drift-description" class="description">
                            <?php esc_html_e('A plugin update can change what a signed shortcode puts on the page, which no longer matches the signed text. Encypher then marks the article as updated since it was signed and queues one new signature, at most once a day for each article. Turn this off and such an article stays marked as updated until somebody signs it again.', 'encypher-provenance'); ?>
                        </p>
                    </td>
                </tr>
                <tr id="encypher-registry">
                    <th scope="row"><?php esc_html_e('Public Encypher registry', 'encypher-provenance'); ?></th>
                    <td><?php $this->render_registry_projection_field(); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Scheduled reporting', 'encypher-provenance'); ?></th>
                    <td><?php $this->render_reporting_field(); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Signing outside production', 'encypher-provenance'); ?></th>
                    <td><?php $this->render_non_production_signing_field(); ?></td>
                </tr>
                <?php if ($wp_ai_visible) : ?>
                    <tr>
                        <th scope="row"><?php esc_html_e('Sign content from the WordPress AI plugin', 'encypher-provenance'); ?></th>
                        <td><?php $this->render_wordpress_ai_enabled_field(); ?></td>
                    </tr>
                <?php endif; ?>
                <tr>
                    <th scope="row"><?php esc_html_e('When the plugin is deleted', 'encypher-provenance'); ?></th>
                    <td>
                        <label for="encypher-delete-data-on-uninstall">
                            <input type="checkbox" id="encypher-delete-data-on-uninstall" name="encypher_provenance_settings[delete_data_on_uninstall]" value="1" <?php checked(! empty($settings['delete_data_on_uninstall'])); ?> aria-describedby="encypher-delete-data-on-uninstall-description" />
                            <?php esc_html_e('Also delete this site\'s Encypher records', 'encypher-provenance'); ?>
                        </label>
                        <p id="encypher-delete-data-on-uninstall-description" class="description">
                            <?php esc_html_e('Deleting the plugin always removes its settings, stored credential, scheduled work and custom tables. Tick this to also remove the signing records attached to your posts and media. Content already published stays exactly as it is, but the local record of what was signed is gone for good.', 'encypher-provenance'); ?>
                        </p>
                    </td>
                </tr>
            </tbody>
        </table>
        <?php submit_button(__('Save advanced settings', 'encypher-provenance')); ?>
    </form>

    <?php
    $encypher_gated_controls = [
        \EncypherProvenance\Capabilities::MANIFEST_VIEWER => __('Open the full signed record for an article and read every recorded claim.', 'encypher-provenance'),
        \EncypherProvenance\Capabilities::BULK_OPERATIONS => __('Sign or retry many articles at once from the Posts list.', 'encypher-provenance'),
        \EncypherProvenance\Capabilities::SEGMENT_RIGHTS => __('Set usage rights on individual text blocks, not just the whole article.', 'encypher-provenance'),
        \EncypherProvenance\Capabilities::WHITE_LABEL => __('Show your own logo instead of the Encypher mark on reader popups.', 'encypher-provenance'),
        \EncypherProvenance\Capabilities::ADVANCED_ANALYTICS => __('See where your signed content is checked, across every site in the organization.', 'encypher-provenance'),
        \EncypherProvenance\Capabilities::MULTISITE => __('Run signing across a WordPress network from the network admin.', 'encypher-provenance'),
        \EncypherProvenance\Capabilities::ADVANCED_SIGNING => __('Sign longer articles in one batch, and record which part of an article each signature covers.', 'encypher-provenance'),
        \EncypherProvenance\Capabilities::BYOK => __('Sign with a key your organization holds.', 'encypher-provenance'),
    ];
    if ([] === \EncypherProvenance\Watermark::entitled_types()) {
        $encypher_gated_controls[\EncypherProvenance\Capabilities::TRUSTMARK_WATERMARK] = __('Add an invisible watermark to images, audio and video as part of signing.', 'encypher-provenance');
    }
    // A single site cannot use network signing, so naming it as missing would
    // only be noise.
    if (! is_multisite()) {
        unset($encypher_gated_controls[\EncypherProvenance\Capabilities::MULTISITE]);
    }
    $encypher_locked_controls = array_filter(
        $encypher_gated_controls,
        static fn(string $purpose, string $capability): bool => ! \EncypherProvenance\Capabilities::allows($capability),
        ARRAY_FILTER_USE_BOTH
    );
    ?>
    <?php if (! $is_connected) : ?>
        <section class="encypher-card encypher-locked-controls" aria-labelledby="encypher-locked-controls-title">
            <h2 id="encypher-locked-controls-title"><?php esc_html_e('Not switched on for this site', 'encypher-provenance'); ?></h2>
            <p class="description"><?php esc_html_e('Connect this site to see which add-ons your account includes.', 'encypher-provenance'); ?></p>
        </section>
    <?php elseif ([] !== $encypher_locked_controls) : ?>
        <section class="encypher-card encypher-locked-controls" aria-labelledby="encypher-locked-controls-title">
            <h2 id="encypher-locked-controls-title"><?php esc_html_e('Not switched on for this site', 'encypher-provenance'); ?></h2>
            <p class="description"><?php esc_html_e('Encypher decides what this site can use. These are the controls it does not include right now, and how to get each one.', 'encypher-provenance'); ?></p>
            <?php foreach ($encypher_locked_controls as $encypher_capability => $encypher_purpose) : ?>
                <?php
                $this->render_locked_control(
                    (string) $encypher_capability,
                    \EncypherProvenance\AccountProjection::benefit_label((string) $encypher_capability),
                    (string) $encypher_purpose
                );
                ?>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <?php \EncypherProvenance\TermsNotice::render_section(); ?>

    <section class="encypher-card" aria-labelledby="encypher-advanced-connection-title">
        <h2 id="encypher-advanced-connection-title"><?php esc_html_e('Connection', 'encypher-provenance'); ?></h2>
        <?php if ($this->managed_connection()) : ?>
            <?php $this->render_managed_connection_notice(); ?>
        <?php else : ?>
        <?php if ($is_connected) : ?>
            <p class="description">
                <?php
                printf(
                    /* translators: %s: API endpoint host. */
                    esc_html__('Connection endpoint: %s. Its credential is stored for that endpoint only and is never shown on this page. Point the site at a different endpoint and you need a new credential for it.', 'encypher-provenance'),
                    esc_html((string) (wp_parse_url((string) ($settings['api_base_url'] ?? ''), PHP_URL_HOST) ?: __('hosted Encypher API', 'encypher-provenance')))
                );
                ?>
            </p>
        <?php endif; ?>

        <div class="encypher-advanced-fields">
            <div>
                <h3><?php esc_html_e('API key', 'encypher-provenance'); ?></h3>
                <?php $this->render_api_key_field(); ?>
                <span id="encypher-api-key-status" role="status" aria-live="polite"></span>
            </div>
            <div>
                <h3><?php esc_html_e('API endpoint', 'encypher-provenance'); ?></h3>
                <?php $this->render_api_base_url_field(); ?>
            </div>
        </div>
        <p>
            <button type="button" id="encypher-advanced-connect-btn" class="button"><?php esc_html_e('Verify and save connection', 'encypher-provenance'); ?></button>
        </p>

        <?php if ($is_connected) : ?>
            <hr />
            <h3><?php esc_html_e('Reconnect account', 'encypher-provenance'); ?></h3>
            <p class="description"><?php esc_html_e('Reconnect through the Encypher dashboard if this site should belong to a different workspace.', 'encypher-provenance'); ?></p>
            <?php $this->render_terms_consent_field('encypher-tos-checkbox-connect'); ?>
            <button type="button" id="encypher-oauth-start-btn" class="button" disabled><?php esc_html_e('Reconnect Encypher account', 'encypher-provenance'); ?></button>
            <button type="button" id="encypher-oauth-cancel-btn" class="button" hidden><?php esc_html_e('Cancel', 'encypher-provenance'); ?></button>
            <div id="encypher-oauth-status" class="encypher-action-status" role="status" aria-live="polite"></div>
            <button type="button" id="encypher-oauth-restart-btn" class="button" hidden><?php esc_html_e('Start again with a new code', 'encypher-provenance'); ?></button>

            <hr />
            <h3><?php esc_html_e('Disconnect this site', 'encypher-provenance'); ?></h3>
            <p class="description"><?php esc_html_e('Removes the stored Encypher credential and this site\'s account information. Nothing already signed is changed or withdrawn, and reader checks on existing content keep working. Signing stops until you connect again.', 'encypher-provenance'); ?></p>
            <form
                method="post"
                action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                class="encypher-disconnect-form"
                data-encypher-confirm="<?php esc_attr_e('Disconnect this site from Encypher? The stored credential is removed and new content will not be signed until you connect again.', 'encypher-provenance'); ?>"
            >
                <input type="hidden" name="action" value="encypher_disconnect" />
                <?php wp_nonce_field('encypher_disconnect'); ?>
                <button type="submit" id="encypher-disconnect-btn" class="button encypher-button-danger"><?php esc_html_e('Disconnect this site', 'encypher-provenance'); ?></button>
            </form>
        <?php endif; ?>
        <?php endif; ?>
    </section>

    <?php
    $encypher_handoff_error = isset($_GET['encypher_handoff_error']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only outcome of a nonce-protected export action.
        ? sanitize_key(wp_unslash($_GET['encypher_handoff_error'])) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- same read-only outcome, sanitized to a key.
        : '';
    $encypher_handoff_search = isset($_GET['encypher_handoff_search']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only search term on an authorized screen.
        ? sanitize_text_field(wp_unslash($_GET['encypher_handoff_search'])) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- same read-only search term, sanitized as text.
        : '';
    $encypher_handoff_matches = '' === $encypher_handoff_search
        ? []
        : \EncypherProvenance\NewsroomOperations::search_signed_items($encypher_handoff_search);
    $encypher_handoff_messages = [
        'encypher_handoff_not_entitled' => __('Signed export is not switched on for this account.', 'encypher-provenance'),
        'encypher_handoff_not_committed' => __('Sign the current version before creating an export.', 'encypher-provenance'),
        'encypher_handoff_missing_snapshot' => __('The saved signed content is unavailable.', 'encypher-provenance'),
        'encypher_handoff_content_changed' => __('The published content has changed since it was signed. Sign the current version first.', 'encypher-provenance'),
        'encypher_handoff_unconfirmed_editorial' => __('The saved article details are not linked to this signed version. Sign the current version again.', 'encypher-provenance'),
        'encypher_handoff_store_failed' => __('WordPress could not store the one-time export. Try again.', 'encypher-provenance'),
        'encypher_handoff_expiry_failed' => __('WordPress could not schedule the export expiry. Check cron health, then try again.', 'encypher-provenance'),
        'encypher_handoff_invalid' => __('That export link is not valid. Create a new one below.', 'encypher-provenance'),
        'encypher_handoff_consumed' => __('That export was already downloaded. Create a new one below.', 'encypher-provenance'),
        'encypher_handoff_expired' => __('That export has expired. Create a new one below.', 'encypher-provenance'),
    ];
    ?>
    <section class="encypher-card" aria-labelledby="encypher-handoff-title">
        <h2 id="encypher-handoff-title"><?php esc_html_e('Signed export', 'encypher-provenance'); ?></h2>
        <p class="description"><?php esc_html_e('Download a one-time file holding an article exactly as it was signed, to hand to a partner, a platform, or a lawyer. An article you have edited since signing cannot be exported until you sign it again.', 'encypher-provenance'); ?></p>
        <?php if ('' !== $encypher_handoff_error) : ?>
            <div class="notice notice-error inline"><p>
                <?php echo esc_html($encypher_handoff_messages[$encypher_handoff_error] ?? __('The export could not be created.', 'encypher-provenance')); ?>
            </p></div>
        <?php endif; ?>
        <?php if (! \EncypherProvenance\Capabilities::allows(\EncypherProvenance\Capabilities::ADVANCED_SIGNING)) : ?>
            <p><?php esc_html_e('Signed export is not part of this account right now.', 'encypher-provenance'); ?></p>
        <?php else : ?>
            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="encypher-handoff-search">
                <input type="hidden" name="page" value="encypher-advanced" />
                <label for="encypher-handoff-search"><?php esc_html_e('Find a signed article by headline', 'encypher-provenance'); ?></label>
                <input
                    type="search"
                    id="encypher-handoff-search"
                    name="encypher_handoff_search"
                    value="<?php echo esc_attr($encypher_handoff_search); ?>"
                    class="regular-text"
                />
                <button type="submit" class="button"><?php esc_html_e('Search', 'encypher-provenance'); ?></button>
            </form>
            <?php if ('' === $encypher_handoff_search) : ?>
                <p class="description"><?php esc_html_e('Type a few words from the headline to find the article you want to export.', 'encypher-provenance'); ?></p>
            <?php elseif ([] === $encypher_handoff_matches) : ?>
                <p class="description" role="status"><?php esc_html_e('No signed article matches that search. Try fewer words, or sign the article first.', 'encypher-provenance'); ?></p>
            <?php else : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr(\EncypherProvenance\NewsroomOperations::HANDOFF_ACTION); ?>" />
                    <?php wp_nonce_field(\EncypherProvenance\NewsroomOperations::HANDOFF_ACTION); ?>
                    <fieldset class="encypher-handoff-results">
                        <legend><?php esc_html_e('Signed articles that match', 'encypher-provenance'); ?></legend>
                        <?php foreach ($encypher_handoff_matches as $encypher_match) : ?>
                            <p>
                                <label>
                                    <input type="radio" name="post_id" value="<?php echo esc_attr((string) $encypher_match->ID); ?>" required />
                                    <?php echo esc_html(get_the_title($encypher_match) ?: ('#' . $encypher_match->ID)); ?>
                                </label>
                            </p>
                        <?php endforeach; ?>
                    </fieldset>
                    <?php submit_button(__('Create one-time export', 'encypher-provenance'), 'secondary', 'submit', false); ?>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <section class="encypher-card" aria-labelledby="encypher-advanced-diagnostics-title">
        <h2 id="encypher-advanced-diagnostics-title"><?php esc_html_e('Technical diagnostics', 'encypher-provenance'); ?></h2>
        <p class="description"><?php esc_html_e('Download a detailed local troubleshooting bundle. Building it may run connection and public attachment checks. The file can contain site or service hosts, organization and attachment identifiers, hashes, and full local status details, so review it before sharing. It is never attached to a support request automatically.', 'encypher-provenance'); ?></p>
        <p><a href="<?php echo esc_url(function_exists('wp_nonce_url') ? wp_nonce_url(admin_url('admin-post.php?action=encypher_export_diagnostics'), 'encypher_export_diagnostics') : admin_url('admin-post.php?action=encypher_export_diagnostics')); ?>" class="button"><?php esc_html_e('Download detailed diagnostics', 'encypher-provenance'); ?></a></p>
    </section>
</div>

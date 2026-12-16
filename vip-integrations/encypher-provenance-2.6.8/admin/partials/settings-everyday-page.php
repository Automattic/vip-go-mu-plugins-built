<?php
/**
 * Everyday signing settings.
 *
 * Five groups. Anything a site sets once lives on Advanced; anything a
 * reader sees lives on Reader experience.
 *
 * @var array<string,mixed> $settings
 * @var bool                $is_connected
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included inside Admin::render_everyday_settings_page().

if (! defined('ABSPATH')) {
    exit;
}
$encypher_scope_set = ! empty($settings['protected_publish_roles']) || ! empty($settings['protected_publish_terms']);
?>
<div class="wrap encypher-settings-page">
    <?php
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- page-header.php consumes this screen title in the same scope.
    $encypher_page_title = __('Settings', 'encypher-provenance');
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- page-header.php consumes this description in the same scope.
    $encypher_page_description = __('What Encypher signs, and when.', 'encypher-provenance');
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- page-header.php includes screen-nav.php, which consumes the active tab in the same scope.
    $encypher_current_screen = 'settings';
    include __DIR__ . '/page-header.php';
    ?>

    <?php settings_errors('encypher_provenance_settings'); ?>

    <?php if (! $is_connected) : ?>
        <?php include __DIR__ . '/not-connected-banner.php'; ?>
    <?php endif; ?>

    <form method="post" action="options.php" class="encypher-card encypher-behavior-settings">
        <?php settings_fields('encypher_provenance_signing_settings_group'); ?>
        <input type="hidden" name="encypher_provenance_settings[_encypher_screen]" value="settings" />
        <table class="form-table" role="presentation">
            <tbody>
                <tr class="encypher-signing-master">
                    <th scope="row"><?php esc_html_e('Signing', 'encypher-provenance'); ?></th>
                    <td><?php $this->render_signing_enabled_field(); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Sign new articles', 'encypher-provenance'); ?></th>
                    <td><?php $this->render_auto_mark_on_publish_field(); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Sign again after an edit', 'encypher-provenance'); ?></th>
                    <td><?php $this->render_auto_mark_on_update_field(); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Content types to sign', 'encypher-provenance'); ?></th>
                    <td><?php $this->render_post_types_field(); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Images and media', 'encypher-provenance'); ?></th>
                    <td><?php $this->render_images_and_media_field(); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Wait for signing before publishing', 'encypher-provenance'); ?></th>
                    <td>
                        <?php $this->render_protected_publish_field(); ?>
                        <details class="encypher-protected-scope"<?php echo $encypher_scope_set ? ' open' : ''; ?>>
                            <summary><?php esc_html_e('Limit which roles and desks wait (optional)', 'encypher-provenance'); ?></summary>
                            <h4><?php esc_html_e('Roles covered', 'encypher-provenance'); ?></h4>
                            <?php $this->render_protected_publish_roles_field(); ?>
                            <h4><?php esc_html_e('Desks covered', 'encypher-provenance'); ?></h4>
                            <?php $this->render_protected_publish_terms_field(); ?>
                        </details>
                    </td>
                </tr>
            </tbody>
        </table>
        <?php submit_button(__('Save settings', 'encypher-provenance')); ?>
    </form>

    <section class="encypher-card" aria-labelledby="encypher-settings-more-title">
        <h2 id="encypher-settings-more-title"><?php esc_html_e('Other settings', 'encypher-provenance'); ?></h2>
        <p class="encypher-connected-actions">
            <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=encypher-reader-experience')); ?>"><?php esc_html_e('Reader experience', 'encypher-provenance'); ?></a>
            <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=encypher-advanced')); ?>"><?php esc_html_e('Advanced', 'encypher-provenance'); ?></a>
        </p>
        <p class="description"><?php esc_html_e('Reader experience covers everything a reader sees. Advanced covers the connection, delivery options and diagnostics.', 'encypher-provenance'); ?></p>
    </section>
</div>

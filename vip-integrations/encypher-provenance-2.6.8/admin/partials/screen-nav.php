<?php
/**
 * Navigation shared by the Encypher admin screens.
 *
 * One order, used here and by the WordPress submenu: Status, Settings,
 * Reader experience, Advanced, Archive signing.
 *
 * @var string $encypher_current_screen One of status, settings, reader, advanced, archive.
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside an Admin render method.

if (! defined('ABSPATH')) {
    exit;
}

$encypher_screens = [
    'status' => ['page' => 'encypher', 'label' => __('Status', 'encypher-provenance')],
    'settings' => ['page' => 'encypher-settings', 'label' => __('Settings', 'encypher-provenance')],
    'reader' => ['page' => 'encypher-reader-experience', 'label' => __('Reader experience', 'encypher-provenance')],
    'advanced' => ['page' => 'encypher-advanced', 'label' => __('Advanced', 'encypher-provenance')],
    'archive' => ['page' => 'encypher-archive', 'label' => __('Archive signing', 'encypher-provenance')],
];
?>
<nav class="encypher-screen-nav nav-tab-wrapper" aria-label="<?php esc_attr_e('Encypher screens', 'encypher-provenance'); ?>">
    <?php foreach ($encypher_screens as $encypher_screen_key => $encypher_screen) : ?>
        <?php $encypher_is_current = $encypher_screen_key === $encypher_current_screen; ?>
        <a
            class="nav-tab<?php echo $encypher_is_current ? ' nav-tab-active' : ''; ?>"
            href="<?php echo esc_url(admin_url('admin.php?page=' . $encypher_screen['page'])); ?>"
            <?php echo $encypher_is_current ? ' aria-current="page"' : ''; ?>
        ><?php echo esc_html($encypher_screen['label']); ?></a>
    <?php endforeach; ?>
</nav>

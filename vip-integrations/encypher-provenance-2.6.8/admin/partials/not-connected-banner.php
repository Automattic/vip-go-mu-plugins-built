<?php
/**
 * The banner Settings and Advanced show while this site is not connected.
 *
 * Choices made here are saved and take effect on connection; the one action
 * is the Status screen, where Connect lives.
 */

if (! defined('ABSPATH')) {
    exit;
}
if ($this->managed_connection()) {
    $this->render_managed_connection_notice();
    return;
}
?>
<div class="notice notice-warning encypher-not-connected-banner">
    <p><?php esc_html_e('This site is not connected, so nothing is signed yet. These settings are saved and take effect once you connect.', 'encypher-provenance'); ?></p>
    <p><a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=encypher')); ?>"><?php esc_html_e('Connect this site', 'encypher-provenance'); ?></a></p>
</div>

<?php
/**
 * Uninstall cleanup for Encypher Provenance.
 *
 * Deleting the plugin always removes this plugin's own configuration,
 * credentials, scheduled work, caches and evidence tables.
 *
 * Signed-content post meta is a publisher's own record of what was signed and
 * when, so it is kept unless an administrator explicitly asked for it to go by
 * turning on "Delete Encypher data when the plugin is deleted".
 *
 * What counts as "this plugin's own" is declared once, in OwnedData, and is
 * shared with deactivation. The work runs in bounded steps with saved
 * progress. A large network may not finish inside one request; then this
 * request stops before WordPress deletes the plugin files, names the WP-CLI
 * command that finishes the job, and the next Delete resumes or completes.
 *
 * @package EncypherProvenance
 */

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/includes/class-encypher-owned-data.php';
require_once __DIR__ . '/includes/class-encypher-advertising-retirement.php';

$encypher_cleanup = EncypherProvenance\OwnedData::run_cleanup(
    microtime(true) + EncypherProvenance\OwnedData::uninstall_seconds()
);
if ($encypher_cleanup['done']) {
    EncypherProvenance\OwnedData::forget_cleanup_progress();
    return;
}

$encypher_message = sprintf(
    'progress_write_failed' === $encypher_cleanup['error']
        /* translators: %s: the WP-CLI command that finishes the cleanup. */
        ? __('Encypher Provenance could not save its cleanup progress to the database, so it stopped before deleting anything more and the plugin files were kept. Check the database, then run this command on the server and delete the plugin again: %s Run from the WordPress installation directory, or supply --path=<wordpress-root>.', 'encypher-provenance')
        /* translators: %s: the WP-CLI command that finishes the cleanup. */
        : __('Encypher Provenance could not finish removing its data in this request, so the plugin files were kept. Progress is saved. Run this command on the server, then delete the plugin again: %s Run from the WordPress installation directory, or supply --path=<wordpress-root>.', 'encypher-provenance'),
    EncypherProvenance\OwnedData::recovery_command()
);

// Stopping here is what keeps the files: WordPress deletes them only after
// uninstall.php returns. The Plugins screen deletes through AJAX and shows
// an errorMessage in the plugin's row, so it gets the same shape core sends.
if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
    wp_send_json_error([
        'delete' => 'plugin',
        'slug' => dirname(WP_UNINSTALL_PLUGIN),
        'plugin' => WP_UNINSTALL_PLUGIN,
        'pluginName' => 'Encypher Provenance',
        'errorCode' => 'encypher_cleanup_unfinished',
        'errorMessage' => esc_html($encypher_message),
    ]);
}

wp_die(
    esc_html($encypher_message),
    esc_html__('Encypher data cleanup is not finished', 'encypher-provenance'),
    ['response' => 503]
);

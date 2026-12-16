<?php
/**
 * Finish removing Encypher data from WP-CLI, with the plugin active or not.
 *
 *   wp eval-file wp-content/plugins/encypher-provenance/uninstall-cli.php yes
 *   wp eval-file wp-content/plugins/encypher-provenance/uninstall-cli.php yes network
 *   wp eval-file wp-content/plugins/encypher-provenance/uninstall-cli.php yes --url=<site>
 *
 * This is the command the uninstall hook names when a Delete cannot finish in
 * one request. It loads the cleanup engine itself, so the plugin never has to
 * be reactivated. WP-CLI rejects unknown --flags on eval-file, so the
 * confirmation and the network scope are plain words; --url is WP-CLI's own.
 *
 * @package EncypherProvenance
 */

if (! defined('ABSPATH') || ! defined('WP_CLI') || ! WP_CLI) {
    return;
}

require_once __DIR__ . '/includes/class-encypher-owned-data.php';
require_once __DIR__ . '/includes/class-encypher-advertising-retirement.php';
require_once __DIR__ . '/includes/class-encypher-cleanup-cli.php';

$encypher_words = array_map(
    static fn ($word): string => strtolower(trim((string) $word)),
    isset($args) && is_array($args) ? $args : []
);
EncypherProvenance\CleanupCli::run(
    in_array('yes', $encypher_words, true),
    in_array('network', $encypher_words, true),
    'yes'
);

<?php
/**
 * The one builder for links to an article's public provenance report.
 *
 * Dependency-free on purpose: every surface that links to the report loads
 * this file and nothing else, and the standalone test harnesses require it
 * directly instead of standing a `Plugin` in.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

class ReportUrl
{
    /**
     * The URL slug used for the C2PA verification page.
     */
    public static function slug(): string
    {
        return 'c2pa-verify';
    }

    /**
     * The public report URL for one committed instance id, or '' when there
     * is no id to report on.
     *
     * Rewrite rules only run on a site with pretty permalinks. With the plain
     * default, which many installs keep, `/c2pa-verify/<id>` is not a route at
     * all: WordPress redirects it to the trailing slash and renders the blog
     * home page, so a stored record link took readers to the wrong page. The
     * query form is the route in that mode, and it is also correct on
     * subdirectory installs.
     *
     * PATHINFO permalinks ("almost pretty", `/index.php/%postname%/`) carry
     * the front controller in the path, and rewrite rules resolve only below
     * it. WordPress answers that through WP_Rewrite on the global
     * `$wp_rewrite`, which is also where the front controller's own name
     * lives, so the link follows the site rather than inventing a root path
     * the server does not route.
     */
    public static function build(string $instance_id): string
    {
        $instance_id = trim($instance_id);
        if ('' === $instance_id) {
            return '';
        }

        if ('' === (string) get_option('permalink_structure', '')) {
            return (string) add_query_arg(
                [
                    'c2pa_verify' => '1',
                    // add_query_arg() leaves values exactly as supplied.
                    'instance_id' => rawurlencode($instance_id),
                ],
                home_url('/')
            );
        }

        return (string) user_trailingslashit(
            home_url(self::front_controller() . '/' . self::slug() . '/' . rawurlencode($instance_id))
        );
    }

    /**
     * `/index.php` on a PATHINFO site, '' everywhere else. The install's own
     * subdirectory is not included: home_url() already carries it, and this
     * sits below it.
     */
    private static function front_controller(): string
    {
        global $wp_rewrite;
        if (
            ! isset($wp_rewrite)
            || ! is_object($wp_rewrite)
            || ! method_exists($wp_rewrite, 'using_index_permalinks')
            || ! $wp_rewrite->using_index_permalinks()
        ) {
            return '';
        }
        $index = isset($wp_rewrite->index) ? trim((string) $wp_rewrite->index, '/') : 'index.php';
        return '' === $index ? '' : '/' . $index;
    }
}

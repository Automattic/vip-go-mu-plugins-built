<?php
/**
 * The header and tab bar every Encypher screen opens with: the lockup, the
 * screen name, one line on what the screen is for, then the shared tabs.
 *
 * @var string $encypher_page_title       Screen name.
 * @var string $encypher_page_description What the screen is for.
 * @var string $encypher_current_screen   One of status, settings, reader, advanced, archive.
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside an Admin or ReaderExperience render method.

if (! defined('ABSPATH')) {
    exit;
}
?>
<div class="encypher-page-header">
    <h1 class="encypher-page-title">
        <img
            class="encypher-brand-lockup"
            src="<?php echo esc_url(ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-lockup-navy.svg'); ?>"
            alt="<?php echo esc_attr__('Encypher', 'encypher-provenance'); ?>"
        />
        <span class="encypher-title-divider" aria-hidden="true">/</span>
        <span><?php echo esc_html($encypher_page_title); ?></span>
    </h1>
    <p class="description"><?php echo esc_html($encypher_page_description); ?></p>
</div>

<?php include __DIR__ . '/screen-nav.php'; ?>

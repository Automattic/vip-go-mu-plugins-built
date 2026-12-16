<?php
/**
 * Two delivery decisions a newsroom makes before it signs anything: how
 * signed images are served, and whether signed articles are listed in the
 * public Encypher registry. Status shows this before and after connecting,
 * and describes each setting as it is now, not as the default was.
 *
 * @var array<string,mixed> $settings
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside Admin::render_settings_page().

if (! defined('ABSPATH')) {
    exit;
}

// What readers actually get: the stored choice after the
// encypher_vip_original_only_enabled filter, which code on the site may use
// to override the Advanced checkbox in either direction.
$encypher_original_only = \EncypherProvenance\VipMediaDelivery::original_only_enabled();
$encypher_delivery_overridden = $encypher_original_only !== \EncypherProvenance\VipMediaDelivery::original_only_setting($settings);
$encypher_registry_listed = \EncypherProvenance\PublisherPublication::registry_projection_enabled();
?>
<section class="encypher-card encypher-setup-summary" aria-labelledby="encypher-setup-summary-title">
    <h2 id="encypher-setup-summary-title"><?php esc_html_e('Two choices to check before you publish', 'encypher-provenance'); ?></h2>
    <ul class="encypher-setup-summary-list">
        <li>
            <p>
                <?php
                echo esc_html($encypher_original_only
                    ? __('Signed images are served at their original size, so an image downloaded from your page still carries its signature. This adds page weight, because readers do not get the smaller copies WordPress resizes.', 'encypher-provenance')
                    : __('Signed images are served at the sizes WordPress resized them to. Pages stay lighter, but a resized copy downloaded from your page does not carry the signature.', 'encypher-provenance'));
                ?>
            </p>
            <?php if ($encypher_delivery_overridden) : ?>
                <p class="description encypher-delivery-override"><?php esc_html_e('Code on this site sets this through the encypher_vip_original_only_enabled filter, so the Advanced checkbox does not change it.', 'encypher-provenance'); ?></p>
            <?php endif; ?>
            <p><a href="<?php echo esc_url(admin_url('admin.php?page=encypher-advanced#encypher-image-delivery')); ?>"><?php esc_html_e('Review image delivery', 'encypher-provenance'); ?></a></p>
        </li>
        <li>
            <p>
                <?php
                echo esc_html($encypher_registry_listed
                    ? __('Signed articles are also listed in Encypher\'s public registry. The registry keeps a hash of the article, its address, its AI or human declaration and a signed record of the signature, not the article text. If you publish paywalled articles, decide before you sign them.', 'encypher-provenance')
                    : __('Signed articles are not listed in the public Encypher registry. Articles listed earlier stay listed.', 'encypher-provenance'));
                ?>
            </p>
            <p><a href="<?php echo esc_url(admin_url('admin.php?page=encypher-advanced#encypher-registry')); ?>"><?php esc_html_e('Change this on Advanced', 'encypher-provenance'); ?></a></p>
        </li>
    </ul>
</section>

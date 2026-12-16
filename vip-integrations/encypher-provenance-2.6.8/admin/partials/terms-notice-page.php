<?php
/**
 * Terms-page notice, a section of Encypher > Advanced.
 *
 * @var array{version:string,variant:string,sha256:string,text:string}|null $notice
 * @var array<string,mixed>|null $program
 * @var int $page_id
 * @var bool $page_has_block
 * @var bool $page_is_current
 * @var string $footer_location
 * @var string $outcome
 * @var string $menu_outcome
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside TermsNotice::render_section().

if (! defined('ABSPATH')) {
    exit;
}

$encypher_outcome_messages = [
    'written' => __('The notice is on your Terms page. Encypher will see the page address at the next status check.', 'encypher-provenance'),
    'no_page' => __('Choose a page first, or create a Terms page.', 'encypher-provenance'),
    'no_notice' => __('There is no notice to add yet. The notice comes with your Publisher Program membership.', 'encypher-provenance'),
    'failed' => __('WordPress could not save the page. Try again, or add the notice by hand.', 'encypher-provenance'),
];
$encypher_menu_messages = [
    'added' => __('A link to the page is now in your footer menu.', 'encypher-provenance'),
    'exists' => __('Your footer menu already links to this page.', 'encypher-provenance'),
    'no_location' => __('Your theme has no footer menu. Add a link to the page in your site footer yourself, for example in the Site Editor.', 'encypher-provenance'),
    'failed' => __('WordPress could not add the footer link. Add it from Appearance > Menus.', 'encypher-provenance'),
    'forbidden' => __('You cannot change menus on this site. Ask an administrator to link the page from your footer.', 'encypher-provenance'),
];
$encypher_join_url = is_array($program) ? (string) ($program['apply_url'] ?? '') : '';
?>
<section id="encypher-terms-notice" class="encypher-card encypher-terms-notice" aria-labelledby="encypher-terms-notice-title">
    <h2 id="encypher-terms-notice-title"><?php esc_html_e('Terms-page notice', 'encypher-provenance'); ?></h2>

    <?php if (isset($encypher_outcome_messages[$outcome])) : ?>
        <div class="notice inline <?php echo 'written' === $outcome ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html($encypher_outcome_messages[$outcome]); ?></p></div>
    <?php endif; ?>
    <?php if (isset($encypher_menu_messages[$menu_outcome])) : ?>
        <div class="notice inline <?php echo in_array($menu_outcome, ['added', 'exists'], true) ? 'notice-success' : 'notice-warning'; ?>"><p><?php echo esc_html($encypher_menu_messages[$menu_outcome]); ?></p></div>
    <?php endif; ?>
    <?php if (null === $notice) : ?>
        <p><?php esc_html_e('Publisher Program members publish a short notice about AI use on their Terms page. Once this site is a member, the text appears here and you can add it in one step.', 'encypher-provenance'); ?></p>
        <?php if ('' !== $encypher_join_url) : ?>
            <p><a class="button button-primary" href="<?php echo esc_url($encypher_join_url); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Join the Publisher Program', 'encypher-provenance'); ?></a></p>
        <?php endif; ?>
    <?php else : ?>
        <p><?php esc_html_e('As a Publisher Program member, publish this notice on your Terms page within 30 days of joining. Encypher checks the page each week.', 'encypher-provenance'); ?></p>
        <blockquote class="encypher-terms-notice-text"><p><?php echo esc_html(str_replace('**', '', $notice['text'])); ?></p></blockquote>

        <?php if ($page_id > 0 && $page_has_block) : ?>
            <p>
                <?php
                echo esc_html(
                    $page_is_current
                        ? __('The current notice is on this page:', 'encypher-provenance')
                        : __('An earlier notice is on this page. Saving below replaces it:', 'encypher-provenance')
                );
                ?>
                <a href="<?php echo esc_url((string) get_permalink($page_id)); ?>"><?php echo esc_html(get_the_title($page_id)); ?></a>
            </p>
        <?php elseif ($page_id > 0) : ?>
            <p><?php esc_html_e('The notice is no longer on the page you chose. Add it again below.', 'encypher-provenance'); ?></p>
        <?php endif; ?>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr(\EncypherProvenance\TermsNotice::POST_ACTION); ?>" />
            <?php wp_nonce_field(\EncypherProvenance\TermsNotice::NONCE_ACTION); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="encypher-notice-page"><?php esc_html_e('Your Terms page', 'encypher-provenance'); ?></label></th>
                    <td>
                        <?php
                        wp_dropdown_pages([
                            'name' => 'page_id',
                            'id' => 'encypher-notice-page',
                            'selected' => (int) $page_id,
                            'show_option_none' => esc_html__('Choose a page', 'encypher-provenance'),
                            'option_none_value' => '0',
                        ]);
                        ?>
                        <p class="description"><?php esc_html_e('The notice is added at the end of the page. If the page already has it, it is replaced, never added twice.', 'encypher-provenance'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Footer link', 'encypher-provenance'); ?></th>
                    <td>
                        <?php if ('' !== $footer_location) : ?>
                            <label><input type="checkbox" name="footer_link" value="1" /> <?php esc_html_e('Add a link in your footer menu', 'encypher-provenance'); ?></label>
                        <?php else : ?>
                            <p class="description"><?php esc_html_e('Your theme has no footer menu. Link the page from your site footer, for example in the Site Editor, so readers and AI companies can find it.', 'encypher-provenance'); ?></p>
                        <?php endif; ?>
                    </td>
                </tr>
            </table>
            <p class="submit">
                <button type="submit" name="mode" value="existing" class="button button-primary"><?php esc_html_e('Add the notice to this page', 'encypher-provenance'); ?></button>
                <?php if (current_user_can('publish_pages')) : ?>
                    <button type="submit" name="mode" value="create" class="button"><?php esc_html_e('Create a Terms page', 'encypher-provenance'); ?></button>
                <?php endif; ?>
            </p>
        </form>
    <?php endif; ?>
</section>

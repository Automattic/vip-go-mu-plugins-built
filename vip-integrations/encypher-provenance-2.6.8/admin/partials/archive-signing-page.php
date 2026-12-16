<?php
/**
 * Archive signing: sign everything already published.
 *
 * @var array<string,mixed>      $settings
 * @var bool                     $allowed
 * @var array<string,string>     $access
 * @var array<string,string>     $accelerated_access
 * @var array<string,mixed>      $accelerated_pass
 * @var array<string,mixed>|null $run
 * @var array<string,mixed>      $progress
 * @var list<array<string,mixed>> $history
 * @var list<array<string,mixed>> $failures
 * @var array<string,mixed>|null $archive_usage
 * @var array<string,string>     $post_types
 * @var array<int,string>        $categories
 * @var array<string,mixed>      $scope
 * @var array<string,mixed>      $estimate
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included inside Admin::render_archive_page().

use EncypherProvenance\ArchiveSigning;

if (! defined('ABSPATH')) {
    exit;
}

$encypher_state = (string) ($progress['state'] ?? '');
$encypher_running = ArchiveSigning::STATE_RUNNING === $encypher_state;
$encypher_paused = ArchiveSigning::STATE_PAUSED === $encypher_state;
$encypher_waiting = ArchiveSigning::STATE_WAITING_ALLOWANCE === $encypher_state;
$encypher_pending = (string) ($progress['pending_state'] ?? '');
$encypher_pace = 'accelerated' === (string) ($progress['pace'] ?? 'standard') ? 'accelerated' : 'standard';
$encypher_error = isset($_GET['encypher_archive_error']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only outcome of a nonce-protected action.
    ? sanitize_key(wp_unslash($_GET['encypher_archive_error'])) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- same read-only outcome, sanitized to a key.
    : '';
$encypher_done = isset($_GET['encypher_archive_done']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only outcome of a nonce-protected action.
    ? sanitize_key(wp_unslash($_GET['encypher_archive_done'])) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- same read-only outcome, sanitized to a key.
    : '';
$encypher_errors = [
    'encypher_signing_paused' => __('Signing is paused on this site, so an archive run was not started. Turn on Enable signing in Settings, then start the run.', 'encypher-provenance'),
    'encypher_archive_run_active' => __('An archive run is already under way on this site. Cancel it before starting another.', 'encypher-provenance'),
    'encypher_archive_no_run' => __('There is no archive run on this site right now.', 'encypher-provenance'),
    'encypher_archive_not_entitled' => __('Archive signing is not part of this account right now.', 'encypher-provenance'),
    'encypher_archive_unknown_failure' => __('That item is not in this run\'s list of failures.', 'encypher-provenance'),
    'encypher_archive_unknown_control' => __('That archive control is not available.', 'encypher-provenance'),
    'encypher_archive_history_pending' => __('The last archive run is still being filed. Reload this page and start again in a moment.', 'encypher-provenance'),
    ArchiveSigning::MOVED_ERROR_CODE => __('This run changed while that was being sent, so nothing was changed. The figures below are where it stands now.', 'encypher-provenance'),
];
$encypher_finish = static function (int $seconds): string {
    if ($seconds < 60) {
        return __('less than a minute', 'encypher-provenance');
    }
    if ($seconds < HOUR_IN_SECONDS) {
        $minutes = (int) ceil($seconds / MINUTE_IN_SECONDS);
        /* translators: %s: a number of minutes. */
        return sprintf(_n('about %s minute', 'about %s minutes', $minutes, 'encypher-provenance'), number_format_i18n($minutes));
    }
    if ($seconds < DAY_IN_SECONDS) {
        $hours = (int) ceil($seconds / HOUR_IN_SECONDS);
        /* translators: %s: a number of hours. */
        return sprintf(_n('about %s hour', 'about %s hours', $hours, 'encypher-provenance'), number_format_i18n($hours));
    }
    $days = (int) ceil($seconds / DAY_IN_SECONDS);
    /* translators: %s: a number of days. */
    return sprintf(_n('about %s day', 'about %s days', $days, 'encypher-provenance'), number_format_i18n($days));
};
?>
<div class="wrap encypher-settings-page encypher-archive-page">
    <?php
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- page-header.php consumes this screen title in the same scope.
    $encypher_page_title = __('Archive signing', 'encypher-provenance');
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- page-header.php consumes this description in the same scope.
    $encypher_page_description = __('Sign what you have already published, so older articles carry the same proof as new ones. Archive signing never delays a publish.', 'encypher-provenance');
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- page-header.php includes screen-nav.php, which consumes the active tab in the same scope.
    $encypher_current_screen = 'archive';
    include __DIR__ . '/page-header.php';
    ?>

    <?php if ('' !== $encypher_error) : ?>
        <div class="notice notice-error is-dismissible"><p>
            <?php echo esc_html($encypher_errors[$encypher_error] ?? __('That archive action did not go through.', 'encypher-provenance')); ?>
        </p></div>
    <?php elseif ('started' === $encypher_done) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Archive signing has started. You can leave this page; it keeps running.', 'encypher-provenance'); ?></p></div>
    <?php elseif ('cancel' === $encypher_done) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Archive signing stopped. Articles already signed keep their proof.', 'encypher-provenance'); ?></p></div>
    <?php endif; ?>

    <?php if (! $allowed) : ?>
        <section class="encypher-card" aria-labelledby="encypher-archive-locked-title">
            <h2 id="encypher-archive-locked-title"><?php esc_html_e('Archive signing is not switched on yet', 'encypher-provenance'); ?></h2>
            <p><?php echo esc_html((string) ($access['reason'] ?? __('Your account does not currently include this.', 'encypher-provenance'))); ?></p>
            <p><?php esc_html_e('Publisher Program members sign their archive at no extra cost, on an allowance kept separate from everyday publishing.', 'encypher-provenance'); ?></p>
            <?php if ('' !== (string) ($access['action_url'] ?? '') && '' !== (string) ($access['action_label'] ?? '')) : ?>
                <p><a class="button button-primary" href="<?php echo esc_url((string) $access['action_url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html((string) $access['action_label']); ?></a></p>
            <?php endif; ?>
        </section>
    <?php else : ?>

        <section class="encypher-card" aria-labelledby="encypher-archive-allowance-title">
            <h2 id="encypher-archive-allowance-title"><?php esc_html_e('Your archive allowance', 'encypher-provenance'); ?></h2>
            <?php if (null !== $archive_usage) : ?>
                <p>
                    <?php
                    printf(
                        /* translators: 1: signatures used, 2: monthly archive allowance. */
                        esc_html__('%1$s of %2$s used this month.', 'encypher-provenance'),
                        esc_html(number_format_i18n((int) $archive_usage['used'])),
                        esc_html(number_format_i18n((int) $archive_usage['limit']))
                    );
                    ?>
                    <?php if ('' !== (string) $archive_usage['reset_date']) : ?>
                        <?php
                        printf(
                            /* translators: %s: the date the archive allowance resets. */
                            esc_html__('It resets on %s.', 'encypher-provenance'),
                            esc_html(\EncypherProvenance\Rest::archive_allowance_reset_label((string) $archive_usage['reset_date']))
                        );
                        ?>
                    <?php endif; ?>
                </p>
            <?php else : ?>
                <p><?php esc_html_e('Your archive allowance figures have not arrived yet. Check the connection on the Status screen, then reload this page.', 'encypher-provenance'); ?></p>
            <?php endif; ?>
            <p class="description"><?php esc_html_e('Uses your archive allowance, not your monthly signing allowance.', 'encypher-provenance'); ?></p>
        </section>

        <section class="encypher-card" aria-labelledby="encypher-archive-pace-title">
            <h2 id="encypher-archive-pace-title"><?php esc_html_e('Signing pace', 'encypher-provenance'); ?></h2>
            <ul class="encypher-archive-pace">
                <li>
                    <strong><?php esc_html_e('Standard', 'encypher-provenance'); ?></strong>
                    <?php if (! $accelerated_pass['in_use']) : ?>
                        <span class="encypher-archive-pill"><?php esc_html_e('In use', 'encypher-provenance'); ?></span>
                    <?php endif; ?>
                    <p class="description"><?php esc_html_e('Free with the Publisher Program. Your archive is signed in the background at a steady pace.', 'encypher-provenance'); ?></p>
                </li>
                <li>
                    <strong><?php esc_html_e('Accelerated Archive Pass', 'encypher-provenance'); ?></strong>
                    <?php if ($accelerated_pass['in_use']) : ?>
                        <span class="encypher-archive-pill"><?php esc_html_e('In use', 'encypher-provenance'); ?></span>
                    <?php endif; ?>
                    <?php if ('' !== (string) $accelerated_pass['summary']) : ?>
                        <p><?php echo esc_html((string) $accelerated_pass['summary']); ?></p>
                    <?php endif; ?>
                    <p class="description"><?php echo esc_html((string) $accelerated_pass['detail']); ?></p>
                    <?php if (! $accelerated_pass['in_use']) : ?>
                        <?php if ('' !== (string) $accelerated_pass['action_url'] && '' !== (string) $accelerated_pass['action_label']) : ?>
                            <p><a class="button" href="<?php echo esc_url((string) $accelerated_pass['action_url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html((string) $accelerated_pass['action_label']); ?></a></p>
                        <?php else : ?>
                            <p class="description"><?php echo esc_html((string) ($accelerated_access['reason'] ?? '')); ?></p>
                        <?php endif; ?>
                    <?php endif; ?>
                </li>
            </ul>
        </section>

        <?php if (null === $run) : ?>
            <section class="encypher-card" aria-labelledby="encypher-archive-scope-title">
                <h2 id="encypher-archive-scope-title"><?php esc_html_e('What to sign', 'encypher-provenance'); ?></h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="encypher-archive-scope">
                    <input type="hidden" name="action" value="<?php echo esc_attr(ArchiveSigning::START_ACTION); ?>" />
                    <?php wp_nonce_field(ArchiveSigning::START_ACTION); ?>

                    <fieldset>
                        <legend><?php esc_html_e('How much of the archive', 'encypher-provenance'); ?></legend>
                        <p><label><input type="radio" name="scope_mode" value="all" checked /> <?php esc_html_e('Everything already published', 'encypher-provenance'); ?></label></p>
                        <p><label><input type="radio" name="scope_mode" value="range" /> <?php esc_html_e('Published between two dates', 'encypher-provenance'); ?></label></p>
                        <p class="encypher-archive-range">
                            <label for="encypher-archive-from"><?php esc_html_e('From', 'encypher-provenance'); ?></label>
                            <input type="date" id="encypher-archive-from" name="scope_from" value="" />
                            <label for="encypher-archive-to"><?php esc_html_e('To', 'encypher-provenance'); ?></label>
                            <input type="date" id="encypher-archive-to" name="scope_to" value="" />
                        </p>
                    </fieldset>

                    <fieldset>
                        <legend><?php esc_html_e('Content types', 'encypher-provenance'); ?></legend>
                        <?php foreach ($post_types as $encypher_type => $encypher_type_label) : ?>
                            <p><label>
                                <input type="checkbox" name="scope_post_types[]" value="<?php echo esc_attr((string) $encypher_type); ?>" checked />
                                <?php echo esc_html($encypher_type_label); ?>
                            </label></p>
                        <?php endforeach; ?>
                    </fieldset>

                    <?php if ([] !== $categories) : ?>
                        <fieldset>
                            <legend><?php esc_html_e('Categories (leave empty for all)', 'encypher-provenance'); ?></legend>
                            <div class="encypher-archive-categories">
                                <?php foreach ($categories as $encypher_category_id => $encypher_category_name) : ?>
                                    <label>
                                        <input type="checkbox" name="scope_categories[]" value="<?php echo esc_attr((string) $encypher_category_id); ?>" />
                                        <?php echo esc_html($encypher_category_name); ?>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>
                    <?php endif; ?>

                    <p><label>
                        <input type="checkbox" name="scope_include_images" value="1" />
                        <?php esc_html_e('Also sign the images in those articles', 'encypher-provenance'); ?>
                    </label></p>

                    <?php if ([] !== $estimate) : ?>
                        <div class="encypher-archive-estimate" role="status">
                            <h3><?php esc_html_e('Before you start', 'encypher-provenance'); ?></h3>
                            <p>
                                <?php
                                printf(
                                    /* translators: %s: number of articles. */
                                    esc_html(_n('%s published article is in this selection.', '%s published articles are in this selection.', (int) $estimate['items'], 'encypher-provenance')),
                                    esc_html(number_format_i18n((int) $estimate['items']))
                                );
                                ?>
                                <?php if ((int) $estimate['signed_unchanged'] > 0) : ?>
                                    <?php
                                    printf(
                                        /* translators: %s: number of articles already signed. */
                                        esc_html(_n('%s of them is already signed and unchanged, so it is skipped.', '%s of them are already signed and unchanged, so they are skipped.', (int) $estimate['signed_unchanged'], 'encypher-provenance')),
                                        esc_html(number_format_i18n((int) $estimate['signed_unchanged']))
                                    );
                                    ?>
                                <?php endif; ?>
                                <?php if (! empty($estimate['capped'])) : ?>
                                    <?php esc_html_e('That is as far as we counted; there may be more.', 'encypher-provenance'); ?>
                                <?php endif; ?>
                            </p>
                            <p>
                                <?php if (! empty($estimate['capped'])) : ?>
                                    <?php
                                    printf(
                                        /* translators: %s: number of signatures. */
                                        esc_html__('This run needs at least %s signatures from your archive allowance.', 'encypher-provenance'),
                                        esc_html(number_format_i18n((int) $estimate['signatures']))
                                    );
                                    ?>
                                <?php else : ?>
                                    <?php
                                    printf(
                                        /* translators: %s: number of signatures. */
                                        esc_html(_n('This run needs %s signature from your archive allowance.', 'This run needs %s signatures from your archive allowance.', (int) $estimate['signatures'], 'encypher-provenance')),
                                        esc_html(number_format_i18n((int) $estimate['signatures']))
                                    );
                                    ?>
                                <?php endif; ?>
                                <?php if ((int) $estimate['images'] > 0) : ?>
                                    <?php
                                    printf(
                                        /* translators: 1: number of articles, 2: number of images. */
                                        esc_html__('That is %1$s for articles and %2$s for their images.', 'encypher-provenance'),
                                        esc_html(number_format_i18n((int) $estimate['eligible'])),
                                        esc_html(number_format_i18n((int) $estimate['images']))
                                    );
                                    ?>
                                <?php endif; ?>
                            </p>
                            <?php if (! empty($estimate['allowance_known'])) : ?>
                                <p<?php echo ! empty($estimate['exceeds_allowance']) ? ' class="encypher-archive-allowance-short"' : ''; ?>>
                                    <?php
                                    printf(
                                        /* translators: %s: number of signatures left this month. */
                                        esc_html(_n('You have %s archive signature left this month.', 'You have %s archive signatures left this month.', (int) $estimate['allowance_remaining'], 'encypher-provenance')),
                                        esc_html(number_format_i18n((int) $estimate['allowance_remaining']))
                                    );
                                    ?>
                                    <?php if (! empty($estimate['exceeds_allowance'])) : ?>
                                        <?php esc_html_e('This run needs more than that, so it pauses when the allowance runs out and carries on by itself when it resets.', 'encypher-provenance'); ?>
                                    <?php elseif (! empty($estimate['fits_allowance'])) : ?>
                                        <?php esc_html_e('This run fits inside that.', 'encypher-provenance'); ?>
                                    <?php else : ?>
                                        <?php esc_html_e('We stopped counting before the end of your archive, so we cannot promise the whole run fits. It pauses if the allowance runs out and carries on when it resets.', 'encypher-provenance'); ?>
                                    <?php endif; ?>
                                </p>
                            <?php endif; ?>
                            <p>
                                <?php
                                printf(
                                    /* translators: %s: a length of time, such as "about 4 hours". */
                                    esc_html__('At your current pace that takes %s.', 'encypher-provenance'),
                                    esc_html($encypher_finish((int) round(((float) $estimate['hours']) * HOUR_IN_SECONDS)))
                                );
                                ?>
                            </p>
                            <p class="description"><?php esc_html_e('Anything already signed and unchanged is skipped, so it is never signed twice.', 'encypher-provenance'); ?></p>
                            <p class="description"><?php esc_html_e('Uses your archive allowance, not your monthly signing allowance.', 'encypher-provenance'); ?></p>
                        </div>
                    <?php endif; ?>

                    <?php submit_button(__('Start signing the archive', 'encypher-provenance'), 'primary', 'submit', false); ?>
                </form>
            </section>
        <?php else : ?>
            <section
                class="encypher-card"
                id="encypher-archive-progress"
                aria-labelledby="encypher-archive-progress-title"
                data-encypher-archive-state="<?php echo esc_attr($encypher_state); ?>"
            >
                <h2 id="encypher-archive-progress-title"><?php esc_html_e('This run', 'encypher-provenance'); ?></h2>

                <?php if ($encypher_waiting) : ?>
                    <p class="encypher-archive-waiting" role="status">
                        <?php
                        $encypher_reset = (string) ($progress['allowance_reset'] ?? '');
                        if ('' === $encypher_reset) {
                            esc_html_e('Archive allowance used for this month. Archive signing resumes when it resets.', 'encypher-provenance');
                        } else {
                            printf(
                                /* translators: %s: the date the archive allowance resets. */
                                esc_html__('Archive allowance used for this month; resumes on %s.', 'encypher-provenance'),
                                esc_html(\EncypherProvenance\Rest::archive_allowance_reset_label($encypher_reset))
                            );
                        }
                        ?>
                    </p>
                    <p class="description"><?php esc_html_e('Publishing is unaffected. New articles are still signed as you publish them.', 'encypher-provenance'); ?></p>
                <?php elseif ($encypher_paused) : ?>
                    <p role="status"><?php esc_html_e('Paused. It carries on from where it stopped.', 'encypher-provenance'); ?></p>
                <?php else : ?>
                    <p role="status"><?php esc_html_e('Running. You can close this page; it keeps going.', 'encypher-provenance'); ?></p>
                <?php endif; ?>

                <?php if ('' !== $encypher_pending) : ?>
                    <p role="status">
                        <?php if (ArchiveSigning::STATE_PAUSED === $encypher_pending) : ?>
                            <?php esc_html_e('Pausing. The batch already under way finishes first, and its work is counted.', 'encypher-provenance'); ?>
                        <?php elseif (ArchiveSigning::STATE_CANCELED === $encypher_pending) : ?>
                            <?php esc_html_e('Stopping. The batch already under way finishes first, and its work is counted.', 'encypher-provenance'); ?>
                        <?php else : ?>
                            <?php esc_html_e('Starting again. The batch already under way finishes first.', 'encypher-provenance'); ?>
                        <?php endif; ?>
                    </p>
                <?php endif; ?>

                <dl class="encypher-archive-counts">
                    <div><dt><?php esc_html_e('Signed', 'encypher-provenance'); ?></dt><dd data-encypher-archive-field="signed"><?php echo esc_html(number_format_i18n((int) $progress['signed'])); ?></dd></div>
                    <div><dt><?php esc_html_e('Waiting', 'encypher-provenance'); ?></dt><dd data-encypher-archive-field="waiting"><?php echo esc_html(number_format_i18n((int) $progress['waiting'])); ?></dd></div>
                    <div><dt><?php esc_html_e('Remaining', 'encypher-provenance'); ?></dt><dd data-encypher-archive-field="remaining"><?php echo esc_html(number_format_i18n((int) $progress['remaining'])); ?></dd></div>
                    <div><dt><?php esc_html_e('Failed', 'encypher-provenance'); ?></dt><dd data-encypher-archive-field="failed"><?php echo esc_html(number_format_i18n((int) $progress['failed'])); ?></dd></div>
                </dl>
                <p data-encypher-archive-field="finish">
                    <?php
                    printf(
                        /* translators: %s: a length of time, such as "about 4 hours". */
                        esc_html__('Expected to finish in %s.', 'encypher-provenance'),
                        esc_html($encypher_finish((int) $progress['finish_seconds']))
                    );
                    ?>
                </p>
                <p class="description">
                    <?php if ('accelerated' === $encypher_pace) : ?>
                        <?php esc_html_e('Signing at the accelerated pace.', 'encypher-provenance'); ?>
                    <?php else : ?>
                        <?php esc_html_e('Signing at the standard pace.', 'encypher-provenance'); ?>
                    <?php endif; ?>
                    <?php esc_html_e('Uses your archive allowance, not your monthly signing allowance.', 'encypher-provenance'); ?>
                </p>

                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="encypher-archive-controls">
                    <input type="hidden" name="action" value="<?php echo esc_attr(ArchiveSigning::CONTROL_ACTION); ?>" />
                    <?php wp_nonce_field(ArchiveSigning::CONTROL_ACTION); ?>
                    <?php if ($encypher_running) : ?>
                        <button type="submit" class="button" name="control" value="pause"><?php esc_html_e('Pause', 'encypher-provenance'); ?></button>
                    <?php else : ?>
                        <button type="submit" class="button" name="control" value="resume"><?php esc_html_e('Resume', 'encypher-provenance'); ?></button>
                    <?php endif; ?>
                    <button type="submit" class="button" name="control" value="cancel"><?php esc_html_e('Cancel', 'encypher-provenance'); ?></button>
                </form>
            </section>

            <?php if ([] !== $failures) : ?>
                <section class="encypher-card" aria-labelledby="encypher-archive-failures-title">
                    <h2 id="encypher-archive-failures-title"><?php esc_html_e('Items that did not sign', 'encypher-provenance'); ?></h2>
                    <table class="widefat striped">
                        <thead>
                            <tr>
                                <th scope="col"><?php esc_html_e('Article', 'encypher-provenance'); ?></th>
                                <th scope="col"><?php esc_html_e('What happened', 'encypher-provenance'); ?></th>
                                <th scope="col"><?php esc_html_e('Action', 'encypher-provenance'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (array_slice($failures, 0, 25) as $encypher_failure) : ?>
                                <tr>
                                    <td><?php echo esc_html('' !== (string) ($encypher_failure['title'] ?? '') ? (string) $encypher_failure['title'] : '#' . (int) ($encypher_failure['post_id'] ?? 0)); ?></td>
                                    <td><?php echo esc_html((string) ($encypher_failure['message'] ?? '')); ?></td>
                                    <td>
                                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                            <input type="hidden" name="action" value="<?php echo esc_attr(ArchiveSigning::RETRY_ACTION); ?>" />
                                            <input type="hidden" name="post_id" value="<?php echo esc_attr((string) (int) ($encypher_failure['post_id'] ?? 0)); ?>" />
                                            <?php wp_nonce_field(ArchiveSigning::RETRY_ACTION); ?>
                                            <button type="submit" class="button button-small"><?php esc_html_e('Retry', 'encypher-provenance'); ?></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p>
                        <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=' . ArchiveSigning::FAILURES_CSV_ACTION), ArchiveSigning::FAILURES_CSV_ACTION)); ?>">
                            <?php esc_html_e('Download the full list (CSV)', 'encypher-provenance'); ?>
                        </a>
                    </p>
                </section>
            <?php endif; ?>
        <?php endif; ?>

        <section class="encypher-card" aria-labelledby="encypher-archive-history-title">
            <h2 id="encypher-archive-history-title"><?php esc_html_e('Past runs', 'encypher-provenance'); ?></h2>
            <?php if ([] === $history) : ?>
                <p><?php esc_html_e('No archive run has finished on this site yet.', 'encypher-provenance'); ?></p>
            <?php else : ?>
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th scope="col"><?php esc_html_e('Finished', 'encypher-provenance'); ?></th>
                            <th scope="col"><?php esc_html_e('Scope', 'encypher-provenance'); ?></th>
                            <th scope="col"><?php esc_html_e('Started from', 'encypher-provenance'); ?></th>
                            <th scope="col"><?php esc_html_e('Result', 'encypher-provenance'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($history as $encypher_past) : ?>
                            <?php
                            $encypher_past_scope = is_array($encypher_past['scope'] ?? null) ? $encypher_past['scope'] : [];
                            $encypher_past_counts = is_array($encypher_past['counts'] ?? null) ? $encypher_past['counts'] : [];
                            $encypher_scope_label = 'range' === (string) ($encypher_past_scope['mode'] ?? 'all')
                                ? sprintf(
                                    /* translators: 1: start date, 2: end date. */
                                    __('Published %1$s to %2$s', 'encypher-provenance'),
                                    (string) ($encypher_past_scope['from'] ?? '') ?: __('the beginning', 'encypher-provenance'),
                                    (string) ($encypher_past_scope['to'] ?? '') ?: __('today', 'encypher-provenance')
                                )
                                : __('Everything already published', 'encypher-provenance');
                            if (! empty($encypher_past_scope['include_images'])) {
                                $encypher_scope_label .= __(', including images', 'encypher-provenance');
                            }
                            $encypher_result_labels = [
                                ArchiveSigning::STATE_COMPLETED => __('Finished', 'encypher-provenance'),
                                ArchiveSigning::STATE_CANCELED => __('Stopped', 'encypher-provenance'),
                            ];
                            ?>
                            <tr>
                                <td><?php echo esc_html(self::format_timestamp(gmdate('c', (int) ($encypher_past['finished_at'] ?? 0)))); ?></td>
                                <td><?php echo esc_html($encypher_scope_label); ?></td>
                                <td><?php echo esc_html('cli' === (string) ($encypher_past['source'] ?? '') ? __('WP-CLI', 'encypher-provenance') : __('This screen', 'encypher-provenance')); ?></td>
                                <td>
                                    <?php
                                    printf(
                                        /* translators: 1: run outcome, 2: items queued for signing, 3: items that failed. */
                                        esc_html__('%1$s. %2$s queued, %3$s failed.', 'encypher-provenance'),
                                        esc_html($encypher_result_labels[(string) ($encypher_past['state'] ?? '')] ?? __('Ended', 'encypher-provenance')),
                                        esc_html(number_format_i18n((int) ($encypher_past_counts['queued'] ?? 0))),
                                        esc_html(number_format_i18n((int) ($encypher_past_counts['failed'] ?? 0)))
                                    );
                                    ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>

<?php
/**
 * Setup and Health cockpit.
 *
 * @var array<string,mixed> $settings
 * @var bool                $is_connected
 * @var bool                $is_connected_health
 * @var string              $connection_status
 * @var string              $last_checked_at
 * @var string              $site_domain
 * @var string              $org_name
 * @var bool                $wp_ai_visible
 * @var bool                $capabilities_current
 * @var bool                $account_link_required
 * @var string              $capability_checked_label
 * @var array{recent:int,lifetime:int,available:bool} $verification_stats
 * @var array<string,mixed>|null $coverage
 * @var array<int,array<string,mixed>> $recent_failures
 * @var array<string,mixed>|null $first_receipt
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included inside Admin::render_settings_page(); these template variables are local to that method.

if (! defined('ABSPATH')) {
    exit;
}
?>
<div class="wrap encypher-settings-page">
    <?php
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- page-header.php consumes this screen title in the same scope.
    $encypher_page_title = __('Status', 'encypher-provenance');
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- page-header.php consumes this description in the same scope.
    $encypher_page_description = __('How this site is connected, what your plan includes, and what needs attention.', 'encypher-provenance');
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- page-header.php includes screen-nav.php, which consumes the active tab in the same scope.
    $encypher_current_screen = 'status';
    include __DIR__ . '/page-header.php';
    ?>

    <?php settings_errors('encypher_provenance_settings'); ?>
    <?php $this->render_managed_connection_notice(); ?>

    <?php if (! empty($just_disconnected)) : ?>
        <div class="notice notice-success"><p><?php esc_html_e('This site is disconnected. Its stored credential was removed. Content already signed is unchanged.', 'encypher-provenance'); ?></p></div>
    <?php endif; ?>

    <?php if (! $is_connected) : ?>
        <?php if (! $this->managed_connection()) : ?>
        <?php if (is_array($connection_expiry) && 'expired' === ($connection_expiry['state'] ?? '')) : ?>
            <?php
            // A credential that ran out has already been forgotten, so an
            // expired site lands here rather than in the connected branch. It
            // still has to be told why signing stopped, and the way back is
            // the connect card below.
            ?>
            <div class="encypher-connection-expiry encypher-connection-expiry--expired notice notice-warning inline">
                <p><?php echo esc_html((string) $connection_expiry['message']); ?></p>
                <p>
                    <a class="button button-primary encypher-reconnect-site" href="#encypher-existing-account-title"><?php echo esc_html((string) $connection_expiry['action_label']); ?></a>
                </p>
            </div>
        <?php else : ?>
            <p class="encypher-connection-status-line encypher-connection-status-line--warning">
                <span class="dashicons dashicons-warning" aria-hidden="true"></span>
                <?php esc_html_e('Not connected. Connect this site before anything can be signed.', 'encypher-provenance'); ?>
            </p>
        <?php endif; ?>

        <section class="encypher-card encypher-connect-card--recommended" aria-labelledby="encypher-existing-account-title">
            <h2 id="encypher-existing-account-title"><?php esc_html_e('Connect your Encypher account', 'encypher-provenance'); ?></h2>
            <p><?php esc_html_e('Every site signs through an Encypher account. Connecting takes one approval in Encypher, and an account is free to create.', 'encypher-provenance'); ?></p>
            <p class="encypher-activate-domain">
                <?php esc_html_e('Site:', 'encypher-provenance'); ?>
                <strong><?php echo esc_html($site_domain); ?></strong>
            </p>
            <?php $this->render_magic_link_connect_field(); ?>
        </section>
        <?php endif; ?>

        <?php include __DIR__ . '/setup-summary.php'; ?>

        <?php
        // Everything a publisher does not need to connect waits behind one
        // disclosure, so the first screen is Connect and the two choices
        // above. Consent and the disclosure of what Encypher receives stay
        // in the connect card.
        ?>
        <details class="encypher-card encypher-disconnected-more">
            <summary><?php esc_html_e('What an account includes', 'encypher-provenance'); ?></summary>
            <h2 id="encypher-account-includes-title"><?php esc_html_e('What an account includes', 'encypher-provenance'); ?></h2>
            <p><?php esc_html_e('Keep this site in your existing organization, team, billing, rights, and reporting. Signing and reader checks cost nothing to switch on, and the Publisher Program, which is free to join, unlocks the rest.', 'encypher-provenance'); ?></p>
        </details>
    <?php else : ?>
        <?php
        // Tone, owner and the state whose items are listed all come from the
        // one situation table in Admin, so the card cannot disagree with the
        // headline that chose it.
        $focus_tone = (string) ($focus['tone'] ?? 'healthy');
        $focus_owner = (string) ($focus['owner'] ?? 'work');
        $focus_item_state = (string) ($focus['item_state'] ?? '');
        $focus_actions = is_array($focus['actions'] ?? null) ? $focus['actions'] : [];
        $primary_action_key = (string) ($focus_actions[0]['key'] ?? '');
        // Signing that was never attempted is not a failure, so the sentences
        // a publisher reads while it runs are neutral.
        $focus_is_failure = 'needs_attention' === $focus_item_state;
        $focus_queued_message = $focus_is_failure
            ? __('Signing queued. This issue remains open until signing succeeds.', 'encypher-provenance')
            : __('Signing queued.', 'encypher-provenance');
        $focus_empty_message = $focus_is_failure
            ? __('No eligible failures remain to retry.', 'encypher-provenance')
            : __('Nothing left to sign here.', 'encypher-provenance');
        $focus_accepted_message = $focus_is_failure
            /* translators: %s: number of retries accepted. */
            ? __('Accepted %s retries.', 'encypher-provenance')
            /* translators: %s: number of items queued for signing. */
            : __('Queued %s items.', 'encypher-provenance');
        ?>
        <?php if ($account_link_required) : ?>
            <section id="encypher-account-link-card" class="encypher-card encypher-account-link-card" aria-labelledby="encypher-account-link-title">
                <h2 id="encypher-account-link-title"><?php esc_html_e('Account link required', 'encypher-provenance'); ?></h2>
                <p><?php esc_html_e('This site\'s credential is not linked to an Encypher account. Connect an account to start signing again. Queued work is held, not lost, and content already signed keeps verifying.', 'encypher-provenance'); ?></p>
                <?php $this->render_magic_link_connect_field(); ?>
            </section>
        <?php endif; ?>

        <?php include __DIR__ . '/plan-card.php'; ?>

        <?php if ('connection' !== $focus_owner) : ?>
            <section
                id="encypher-status-focus"
                class="encypher-card encypher-status-focus-card encypher-overall-status encypher-overall-status--<?php echo esc_attr($focus_tone); ?>"
                data-encypher-focus-state="<?php echo esc_attr((string) ($focus['state'] ?? '')); ?>"
                data-encypher-primary-action="<?php echo esc_attr($primary_action_key); ?>"
                aria-labelledby="encypher-status-focus-title"
            >
                <h2 id="encypher-status-focus-title"><?php echo esc_html((string) ($focus['title'] ?? '')); ?></h2>
                <p class="encypher-overall-message"><?php echo esc_html((string) ($focus['message'] ?? '')); ?></p>
                <?php if (! empty($focus_items['items'])) : ?>
                    <ol class="encypher-attention-list">
                        <?php foreach ($focus_items['items'] as $focus_item) : ?>
                            <?php if (! is_array($focus_item)) { continue; } ?>
                            <li class="encypher-attention-item" data-post-id="<?php echo esc_attr((string) (int) ($focus_item['post_id'] ?? 0)); ?>" data-encypher-display-state="<?php echo esc_attr($focus_item_state); ?>">
                                <div class="encypher-attention-item-main">
                                    <p class="encypher-attention-title">
                                        <a href="<?php echo esc_url((string) ($focus_item['edit_url'] ?? '')); ?>"><strong><?php echo esc_html((string) ($focus_item['title'] ?? '')); ?></strong></a>
                                    </p>
                                    <p class="encypher-attention-reason"><?php echo esc_html((string) ($focus_item['reason'] ?? '')); ?></p>
                                </div>
                                <div class="encypher-attention-item-action">
                                    <?php if (! empty($focus_item['can_retry'])) : ?>
                                        <button
                                            type="button"
                                            class="button button-small encypher-recent-failure-retry encypher-attention-retry"
                                            data-post-id="<?php echo esc_attr((string) (int) ($focus_item['post_id'] ?? 0)); ?>"
                                            data-action-type="retry"
                                            data-action-url="<?php echo esc_url((string) ($focus_item['retry_url'] ?? '')); ?>"
                                            data-queued-message="<?php echo esc_attr($focus_queued_message); ?>"
                                        ><?php echo esc_html((string) ($focus_item['action_label'] ?? __('Retry signing', 'encypher-provenance'))); ?></button>
                                    <?php endif; ?>
                                    <?php
                                    $focus_item_quota = is_array($focus_item['quota_action'] ?? null)
                                        ? $focus_item['quota_action']
                                        : ['label' => '', 'url' => ''];
                                    ?>
                                    <?php if ('' !== (string) $focus_item_quota['url'] && '' !== (string) $focus_item_quota['label']) : ?>
                                        <a class="button button-small encypher-recent-failure-quota-action" href="<?php echo esc_url((string) $focus_item_quota['url']); ?>"><?php echo esc_html((string) $focus_item_quota['label']); ?></a>
                                    <?php endif; ?>
                                    <span class="encypher-recent-failure-status" role="status" aria-live="polite"></span>
                                    <?php if ('' !== (string) ($focus_item['technical_reason'] ?? '')) : ?>
                                        <details class="encypher-failure-technical">
                                            <summary><?php esc_html_e('Technical details', 'encypher-provenance'); ?></summary>
                                            <code><?php echo esc_html((string) $focus_item['technical_reason']); ?></code>
                                        </details>
                                    <?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                    <?php if ((int) ($focus_items['total'] ?? 0) > count($focus_items['items'])) : ?>
                        <p class="encypher-attention-overflow">
                            <span class="encypher-attention-overflow-label"><?php esc_html_e('See all:', 'encypher-provenance'); ?></span>
                            <?php foreach ((array) ($focus_items['links'] ?? []) as $focus_link) : ?>
                                <?php if (! is_array($focus_link) || empty($focus_link['url'])) { continue; } ?>
                                <a class="encypher-attention-overflow-link" href="<?php echo esc_url((string) $focus_link['url']); ?>">
                                    <?php
                                    printf(
                                        /* translators: 1: primary label, 2: supporting detail. */
                                        esc_html__('%1$s (%2$s)', 'encypher-provenance'),
                                        esc_html((string) $focus_link['label']),
                                        esc_html(number_format_i18n((int) $focus_link['count']))
                                    );
                                    ?>
                                </a>
                            <?php endforeach; ?>
                        </p>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ([] !== $focus_actions) : ?>
                    <p class="encypher-focus-actions">
                        <?php foreach ($focus_actions as $focus_index => $focus_action) : ?>
                            <?php
                            $focus_action_class = 0 === $focus_index ? 'button button-primary' : 'button';
                            $focus_action_url = (string) ($focus_action['url'] ?? '');
                            ?>
                            <?php if ('' === $focus_action_url) : ?>
                                <button
                                    type="button"
                                    class="<?php echo esc_attr($focus_action_class); ?> encypher-focus-bulk-retry"
                                    data-action-key="<?php echo esc_attr((string) $focus_action['key']); ?>"
                                    data-empty-message="<?php echo esc_attr($focus_empty_message); ?>"
                                    data-queued-message="<?php echo esc_attr($focus_queued_message); ?>"
                                    data-accepted-message="<?php echo esc_attr($focus_accepted_message); ?>"
                                ><?php echo esc_html((string) $focus_action['label']); ?></button>
                            <?php else : ?>
                                <a class="<?php echo esc_attr($focus_action_class); ?>" href="<?php echo esc_url($focus_action_url); ?>"><?php echo esc_html((string) $focus_action['label']); ?></a>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <span id="encypher-focus-action-status" class="encypher-action-status" role="status" aria-live="polite"></span>
                    </p>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="encypher-card encypher-connected-identity encypher-connection-health-card<?php echo 'connection' === $focus_owner ? ' encypher-overall-status encypher-overall-status--' . esc_attr($focus_tone) : ''; ?>" aria-labelledby="encypher-health-title">
            <div>
                <h2 id="encypher-health-title"><?php echo esc_html('connection' === $focus_owner
                    ? (string) ($focus['title'] ?? '')
                    : __('Connection', 'encypher-provenance')); ?></h2>
                <?php if ('connection' === $focus_owner) : ?>
                    <p class="encypher-overall-message"><?php echo esc_html((string) ($focus['message'] ?? '')); ?></p>
                <?php endif; ?>
                <dl class="encypher-identity-facts" aria-label="<?php esc_attr_e('Connected identity', 'encypher-provenance'); ?>">
                    <div><dt><?php esc_html_e('Workspace', 'encypher-provenance'); ?></dt> <dd><?php echo esc_html($org_name ?: __('Automatic workspace', 'encypher-provenance')); ?></dd></div>
                    <div><dt><?php esc_html_e('Site', 'encypher-provenance'); ?></dt> <dd><?php echo esc_html($site_domain); ?></dd></div>
                    <?php if ('' !== $plan_name) : ?>
                        <div><dt><?php esc_html_e('Plan', 'encypher-provenance'); ?></dt> <dd><?php echo esc_html($plan_name); ?></dd></div>
                    <?php endif; ?>
                    <div><dt><?php esc_html_e('Account authorization', 'encypher-provenance'); ?></dt> <dd><?php echo esc_html($capabilities_current
                        ? sprintf(
                            /* translators: %s: formatted capability-check date and time. */
                            __('Checked %s', 'encypher-provenance'),
                            $capability_checked_label
                        )
                        : __('Refresh required', 'encypher-provenance')); ?></dd></div>
                </dl>
                <dl class="encypher-path-health" aria-label="<?php esc_attr_e('Protection path health', 'encypher-provenance'); ?>">
                    <div>
                        <dt><?php esc_html_e('API connection', 'encypher-provenance'); ?></dt>
                        <dd><span id="encypher-connection-health-state" role="status" aria-live="polite"><?php echo esc_html($connection_health_label); ?></span></dd>
                    </div>
                    <div>
                        <dt><?php esc_html_e('Protected publishing', 'encypher-provenance'); ?></dt>
                        <dd><?php echo esc_html($protection_mode_enabled
                            ? __('On, publication waits for signing', 'encypher-provenance')
                            : __('Off, publication never waits', 'encypher-provenance')); ?></dd>
                    </div>
                    <div>
                        <dt><?php esc_html_e('Reader checks', 'encypher-provenance'); ?></dt>
                        <dd><?php echo esc_html('broken' === ($reader_path['status'] ?? 'unknown')
                            ? __('Needs attention', 'encypher-provenance')
                            : ('healthy' === ($reader_path['status'] ?? 'unknown')
                                ? __('Healthy', 'encypher-provenance')
                                : __('No checks today', 'encypher-provenance'))); ?></dd>
                    </div>
                </dl>
                <p class="encypher-reader-path-summary description">
                    <?php
                    printf(
                        /* translators: 1: successful reader checks, 2: failed checks, 3: unavailable checks today. */
                        esc_html__('Reader checks today: %1$s successful / %2$s failed / %3$s unavailable.', 'encypher-provenance'),
                        esc_html(number_format_i18n((int) ($reader_path['success'] ?? 0))),
                        esc_html(number_format_i18n((int) ($reader_path['failed'] ?? 0))),
                        esc_html(number_format_i18n((int) ($reader_path['unavailable'] ?? 0)))
                    );
                    ?>
                </p>
                <span id="connection-status" class="encypher-action-status" role="status" aria-live="polite"></span>
                <p id="test-connection-result" class="description" role="status" aria-live="polite">
                    <?php
                    printf(
                        /* translators: %s: formatted date and time or not-yet-available label. */
                        esc_html__('Last API connection check: %s', 'encypher-provenance'),
                        esc_html($last_checked_label)
                    );
                    ?>
                </p>
                <?php if (is_array($connection_expiry)) : ?>
                    <p class="encypher-connection-expiry encypher-connection-expiry--<?php echo esc_attr((string) $connection_expiry['state']); ?> notice notice-<?php echo 'action' === $connection_expiry['tone'] ? 'warning' : 'info'; ?> inline">
                        <?php echo esc_html((string) $connection_expiry['message']); ?>
                    </p>
                <?php endif; ?>
            </div>
            <div class="encypher-connected-actions">
                <button type="button" id="test-connection-btn" class="button"><?php esc_html_e('Check API connection', 'encypher-provenance'); ?></button>
                <?php if (is_array($connection_expiry)) : ?>
                    <a
                        class="button<?php echo 'action' === $connection_expiry['tone'] ? ' button-primary' : ''; ?> encypher-reconnect-site"
                        href="<?php echo esc_url(admin_url('admin.php?page=encypher-advanced#encypher-advanced-connection-title')); ?>"
                    ><?php echo esc_html((string) $connection_expiry['action_label']); ?></a>
                <?php endif; ?>
                <a href="https://dashboard.encypher.com" target="_blank" rel="noopener noreferrer" class="button"><?php esc_html_e('Open Encypher dashboard', 'encypher-provenance'); ?></a>
            </div>
        </section>


        <?php
        // "Failed" here means failed signing jobs, not every article carrying
        // a recorded error. Counting content failures as background work is
        // what sent a publisher to this card looking for four articles.
        $queue_failed_jobs = (int) ($queue_stall['queue_by_state']['failed'] ?? 0);
        ?>
        <?php if (! empty($queue_stall['pending_count']) || $queue_failed_jobs > 0 || ! empty($queue_stall['stalled'])) : ?>
            <section class="encypher-card encypher-queue-diagnostics <?php echo ! empty($queue_stall['stalled']) ? 'is-stalled' : ''; ?>" aria-labelledby="encypher-queue-title">
                <div>
                    <h2 id="encypher-queue-title"><?php esc_html_e('Background work', 'encypher-provenance'); ?></h2>
                    <p><?php echo esc_html(! empty($queue_stall['stalled'])
                        ? __('Pending work has no fresh worker heartbeat.', 'encypher-provenance')
                        : __('Background work is queued or needs recovery.', 'encypher-provenance')); ?></p>
                    <dl class="encypher-queue-facts">
                        <div><dt><?php esc_html_e('Pending', 'encypher-provenance'); ?></dt><dd><?php echo esc_html(number_format_i18n((int) ($queue_stall['pending_count'] ?? 0))); ?></dd></div>
                        <div><dt><?php esc_html_e('Failed', 'encypher-provenance'); ?></dt><dd><?php echo esc_html(number_format_i18n($queue_failed_jobs)); ?></dd></div>
                        <div><dt><?php esc_html_e('Worker heartbeat', 'encypher-provenance'); ?></dt><dd><?php echo esc_html($queue_heartbeat_label); ?></dd></div>
                        <div><dt><?php esc_html_e('Last attempt', 'encypher-provenance'); ?></dt><dd><?php echo esc_html($queue_last_attempt_label); ?></dd></div>
                        <div><dt><?php esc_html_e('Next attempt', 'encypher-provenance'); ?></dt><dd><?php echo esc_html($queue_next_attempt_label); ?></dd></div>
                    </dl>
                    <?php if (! empty($queue_stall['stalled'])) : ?>
                        <p class="encypher-remediation"><?php esc_html_e('Process one bounded queue batch now. Then enable visitor-triggered WP-Cron, or configure a system scheduler to request wp-cron.php at least every five minutes.', 'encypher-provenance'); ?></p>
                    <?php endif; ?>
                </div>
                <div class="encypher-queue-actions">
                    <?php if ($credential_rejected) : ?>
                        <p class="encypher-remediation"><?php esc_html_e('Queued work is held until this site reconnects. Nothing is dropped.', 'encypher-provenance'); ?></p>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=encypher-advanced#encypher-advanced-connection-title')); ?>" class="button button-primary"><?php esc_html_e('Reconnect this site', 'encypher-provenance'); ?></a>
                    <?php elseif ($account_link_required) : ?>
                        <p class="encypher-remediation"><?php esc_html_e('Queued work is held until this site is linked to an Encypher account. Nothing is dropped.', 'encypher-provenance'); ?></p>
                        <a href="#encypher-account-link-card" class="button button-primary"><?php esc_html_e('Connect your Encypher account', 'encypher-provenance'); ?></a>
                    <?php else : ?>
                        <button type="button" id="encypher-process-queue-btn" class="button button-primary"><?php esc_html_e('Process queue now', 'encypher-provenance'); ?></button>
                        <?php if ($queue_failed_jobs > 0 && $active_failure_count > 0) : ?>
                            <a href="#encypher-recent-failures-title" class="button"><?php esc_html_e('Review failed items', 'encypher-provenance'); ?></a>
                        <?php endif; ?>
                        <span id="encypher-process-queue-status" class="encypher-action-status" role="status" aria-live="polite"></span>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>
        <?php endif; ?>

        <?php
        $action_failures = array_values(array_filter(
            $recent_failures,
            static fn(array $failure): bool => ! empty($failure['active'])
        ));
        ?>
        <?php if ([] !== $action_failures) : ?>
            <?php
            $retryable_failure_count = count(array_filter(
                $action_failures,
                static fn(array $failure): bool => in_array((string) ($failure['action_type'] ?? ''), ['retry', 'retry_purge'], true)
            ));
            ?>
            <details class="encypher-card encypher-recent-failures-card" aria-labelledby="encypher-recent-failures-title" open>
                <summary class="encypher-recent-failures-heading">
                    <span class="encypher-disclosure-title" id="encypher-recent-failures-title"><?php esc_html_e('Action-required recovery', 'encypher-provenance'); ?></span>
                    <span class="description">
                        <?php
                        printf(
                            /* translators: %s: number of active grouped failures. */
                            esc_html__('Issues needing attention: %s.', 'encypher-provenance'),
                            esc_html(number_format_i18n($active_failure_count))
                        );
                        ?>
                    </span>
                </summary>
                <?php if ($retryable_failure_count > 1 && ! $account_link_required) : ?>
                    <p class="encypher-recent-failures-bulk">
                        <button type="button" id="encypher-retry-all-failures" class="button button-primary"><?php esc_html_e('Retry all eligible failures', 'encypher-provenance'); ?></button>
                        <span id="encypher-retry-all-status" class="encypher-action-status" role="status" aria-live="polite"></span>
                    </p>
                <?php endif; ?>
                <ol class="encypher-recent-failures-list">
                    <?php foreach (array_slice($action_failures, 0, 5) as $failure) : ?>
                        <?php
                        if (! is_array($failure)) {
                            continue;
                        }
                        $failure_action_type = (string) ($failure['action_type'] ?? 'review');
                        $failure_action_url = (string) ($failure['action_url'] ?? '');
                        ?>
                        <li
                            class="encypher-recent-failure"
                            data-operation="<?php echo esc_attr((string) ($failure['operation'] ?? 'other')); ?>"
                            data-action-type="<?php echo esc_attr($failure_action_type); ?>"
                            data-action-url="<?php echo esc_url($failure_action_url); ?>"
                            data-encypher-display-state="<?php echo esc_attr((string) ($failure['display_state'] ?? 'needs_attention')); ?>"
                            data-encypher-assurance-state="<?php echo esc_attr((string) ($failure['assurance_state'] ?? 'unknown')); ?>"
                            data-occurrences="<?php echo esc_attr((string) max(1, (int) ($failure['occurrences'] ?? 1))); ?>"
                        >
                            <div class="encypher-recent-failure-main">
                                <p class="encypher-recent-failure-title">
                                    <strong><?php echo esc_html((string) ($failure['title'] ?? '')); ?></strong>
                                    <span class="encypher-recent-failure-type"><?php echo esc_html((string) ($failure['type'] ?? '')); ?></span>
                                </p>
                                <p class="encypher-recent-failure-detail">
                                    <span class="encypher-recent-failure-operation"><?php echo esc_html((string) ($failure['operation_label'] ?? '')); ?></span>
                                    <span aria-hidden="true">:</span>
                                    <span class="encypher-recent-failure-reason"><?php echo esc_html((string) ($failure['reason'] ?? '')); ?></span>
                                </p>
                                <?php if ((int) ($failure['occurrences'] ?? 1) > 1) : ?>
                                    <p class="encypher-recent-failure-repeat">
                                        <?php
                                        printf(
                                            /* translators: %s: number of repeated occurrences. */
                                            esc_html__('Repeated %s times', 'encypher-provenance'),
                                            esc_html(number_format_i18n((int) $failure['occurrences']))
                                        );
                                        ?>
                                    </p>
                                <?php endif; ?>
                                <time datetime="<?php echo esc_attr((string) ($failure['timestamp'] ?? '')); ?>"><?php echo esc_html((string) ($failure['timestamp_label'] ?? '')); ?></time>
                            </div>
                            <div class="encypher-recent-failure-action">
                                <?php if (! empty($failure['resolved'])) : ?>
                                    <span class="encypher-recent-failure-resolved"><?php esc_html_e('Resolved', 'encypher-provenance'); ?></span>
                                <?php elseif (empty($failure['target_exists']) && (int) ($failure['post_id'] ?? 0) > 0) : ?>
                                    <span class="encypher-recent-failure-unavailable"><?php esc_html_e('Content no longer available', 'encypher-provenance'); ?></span>
                                <?php elseif ('waiting' === $failure_action_type) : ?>
                                    <span class="encypher-recent-failure-waiting"><?php echo esc_html((string) ($failure['waiting_label'] ?? __('Waiting for your Encypher account link', 'encypher-provenance'))); ?></span>
                                <?php elseif (in_array($failure_action_type, ['retry', 'retry_purge'], true)) : ?>
                                    <button
                                        type="button"
                                        class="button button-small encypher-recent-failure-retry"
                                        data-post-id="<?php echo esc_attr((string) ($failure['post_id'] ?? 0)); ?>"
                                        data-action-type="<?php echo esc_attr($failure_action_type); ?>"
                                        data-action-url="<?php echo esc_url($failure_action_url); ?>"
                                    ><?php echo esc_html((string) ($failure['action_label'] ?? __('Retry signing', 'encypher-provenance'))); ?></button>
                                <?php elseif ('' !== $failure_action_url) : ?>
                                    <a
                                        class="button button-small"
                                        href="<?php echo esc_url($failure_action_url); ?>"
                                        data-action-type="<?php echo esc_attr($failure_action_type); ?>"
                                        data-action-url="<?php echo esc_url($failure_action_url); ?>"
                                    ><?php echo esc_html((string) ($failure['action_label'] ?? __('Review', 'encypher-provenance'))); ?></a>
                                <?php endif; ?>
                                <?php
                                $quota_action = is_array($failure['quota_action'] ?? null)
                                    ? $failure['quota_action']
                                    : ['label' => '', 'url' => ''];
                                ?>
                                <?php if ('' !== (string) $quota_action['url'] && '' !== (string) $quota_action['label']) : ?>
                                    <a
                                        class="button button-small encypher-recent-failure-quota-action"
                                        href="<?php echo esc_url((string) $quota_action['url']); ?>"
                                    ><?php echo esc_html((string) $quota_action['label']); ?></a>
                                <?php endif; ?>
                                <?php $failure_support_ref = strtolower((string) ($failure['support_error_ref'] ?? '')); ?>
                                <?php if (1 === preg_match('/\A[a-f0-9]{64}\z/D', $failure_support_ref)) : ?>
                                    <?php
                                    // The selection carries only an opaque local reference.
                                    // The label stays on this page and is never sent.
                                    $failure_support_label = trim(implode(', ', array_filter([
                                        (string) ($failure['operation_label'] ?? ''),
                                        (string) ($failure['timestamp_label'] ?? ''),
                                    ], static fn(string $part): bool => '' !== $part)));
                                    ?>
                                    <button
                                        type="button"
                                        class="button button-small encypher-report-issue"
                                        data-support-error-ref="<?php echo esc_attr($failure_support_ref); ?>"
                                        data-support-error-label="<?php echo esc_attr($failure_support_label); ?>"
                                        aria-controls="encypher-support-card"
                                    ><?php esc_html_e('Report this issue', 'encypher-provenance'); ?></button>
                                <?php endif; ?>
                                <span class="encypher-recent-failure-status" role="status" aria-live="polite"></span>
                                <details class="encypher-failure-technical">
                                    <summary><?php esc_html_e('Technical details', 'encypher-provenance'); ?></summary>
                                    <code><?php echo esc_html((string) ($failure['technical_reason'] ?? '')); ?></code>
                                </details>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </details>
        <?php endif; ?>

        <?php if ($is_connected) : ?>


        <div class="encypher-health-grid">

            <section class="encypher-card encypher-provenance-coverage-card" aria-labelledby="encypher-coverage-title">
                <h2 id="encypher-coverage-title"><?php esc_html_e('Content coverage', 'encypher-provenance'); ?></h2>
                <p class="description"><?php esc_html_e('Published content in the configured public post types. Counts come from one time-stamped local snapshot. Native Posts filters use the same display-state rules but may reflect later changes. This snapshot describes recorded coverage, not a cryptographic verification of current public bytes.', 'encypher-provenance'); ?></p>
                <p class="description encypher-coverage-age" data-coverage-age="<?php echo esc_attr((string) (int) $coverage_age); ?>"><?php echo esc_html($coverage_age_label); ?></p>
                <p class="encypher-coverage-outcome" data-coverage-available="<?php echo $coverage_available ? '1' : '0'; ?>" data-coverage-complete="<?php echo $coverage_complete ? '1' : '0'; ?>" data-protected-percent="<?php echo null !== $coverage_percent ? esc_attr((string) $coverage_percent) : ''; ?>" data-protected-count="<?php echo $coverage_available ? esc_attr((string) $coverage_protected) : ''; ?>" data-eligible-count="<?php echo $coverage_available ? esc_attr((string) $coverage_total) : ''; ?>">
                    <strong>
                        <?php
                        if (! $coverage_available) {
                            esc_html_e('Coverage unavailable. Counts and percentages are withheld.', 'encypher-provenance');
                        } elseif (! $coverage_complete) {
                            esc_html_e('Coverage incomplete. Known counts are shown; the protected percentage is withheld.', 'encypher-provenance');
                        } elseif ($coverage_total > 0) {
                            printf(
                                /* translators: %d: percentage of eligible published items with a current signed record. */
                                esc_html__('%d%% of eligible published content has a current signed record', 'encypher-provenance'),
                                (int) $coverage_percent
                            );
                        } else {
                            esc_html_e('No eligible published content yet.', 'encypher-provenance');
                        }
                        ?>
                    </strong>
                    <?php if ($coverage_complete && $coverage_total > 0) : ?>
                        <span class="description">
                            <?php
                            printf(
                                /* translators: 1: protected content count, 2: eligible content count. */
                                esc_html__('(%1$s of %2$s)', 'encypher-provenance'),
                                esc_html(number_format_i18n($coverage_protected)),
                                esc_html(number_format_i18n($coverage_total))
                            );
                            ?>
                        </span>
                    <?php endif; ?>
                </p>
                <?php if ($coverage_available && ! $coverage_complete) : ?>
                    <?php if (! empty($coverage['snapshot_changed'])) : ?>
                        <p class="description"><?php esc_html_e('Coverage changed while this snapshot was read. Counts retain their capture time; reload for a new reading.', 'encypher-provenance'); ?></p>
                    <?php endif; ?>
                    <p class="description">
                        <?php
                        printf(
                            /* translators: 1: unknown published item count, 2: all eligible published items including unknowns. */
                            esc_html__('%1$s of %2$s eligible published items have an unknown coverage state.', 'encypher-provenance'),
                            esc_html(number_format_i18n((int) $coverage['unknown'])),
                            esc_html(number_format_i18n($coverage_total))
                        );
                        ?>
                    </p>
                    <?php if (empty($coverage['repair_available'])) : ?>
                        <p class="description"><?php esc_html_e('Coverage repair could not be scheduled. Check WordPress cron and database access, then retry.', 'encypher-provenance'); ?></p>
                    <?php endif; ?>
                    <?php if (! empty($coverage['cron_disabled'])) : ?>
                        <p class="description"><?php esc_html_e('Automatic WordPress cron is disabled. Scheduled coverage repair requires an external cron runner. Until it runs successfully, unknown items remain incomplete.', 'encypher-provenance'); ?></p>
                    <?php endif; ?>
                <?php endif; ?>
                <p class="description"><?php esc_html_e('After restoring memory headroom, refresh coverage to request one retry of deferred items. Repeated requests are limited to one every 30 seconds.', 'encypher-provenance'); ?></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="encypher_coverage_refresh" />
                    <?php wp_nonce_field('encypher_coverage_refresh'); ?>
                    <button type="submit" class="button"><?php esc_html_e('Refresh coverage', 'encypher-provenance'); ?></button>
                </form>
                <?php
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result label; admission and repair require the authenticated POST above.
                $coverage_refresh_result = isset($_GET['coverage_refresh']) ? sanitize_key(wp_unslash($_GET['coverage_refresh'])) : '';
                ?>
                <?php if ('requested' === $coverage_refresh_result) : ?>
                    <p class="description" role="status"><?php esc_html_e('Coverage retry requested. Deferred items will be reconsidered once by the coverage worker. Unknown items remain disclosed until they can be classified.', 'encypher-provenance'); ?></p>
                <?php elseif ('busy' === $coverage_refresh_result) : ?>
                    <p class="description" role="status"><?php esc_html_e('A coverage refresh was recently admitted. Wait at least 30 seconds before requesting another.', 'encypher-provenance'); ?></p>
                <?php elseif ('unavailable' === $coverage_refresh_result) : ?>
                    <p class="description" role="status"><?php esc_html_e('Coverage retry could not be scheduled. Check WordPress cron and database access, then retry.', 'encypher-provenance'); ?></p>
                <?php endif; ?>
                <dl class="encypher-coverage-summary" aria-label="<?php esc_attr_e('Canonical content coverage summary', 'encypher-provenance'); ?>">
                    <?php
                    $coverage_labels = [
                        'verified' => __('Signed, checked', 'encypher-provenance'),
                        'signed' => __('Signed, not checked here', 'encypher-provenance'),
                        'signing' => __('Signing queued', 'encypher-provenance'),
                        'not_signed' => __('Not yet signed', 'encypher-provenance'),
                        'edited' => __('Edited since signing', 'encypher-provenance'),
                        'needs_attention' => __('Needs attention', 'encypher-provenance'),
                        'retracted' => __('Retracted', 'encypher-provenance'),
                        'unknown' => __('Unknown coverage state', 'encypher-provenance'),
                    ];
                    ?>
                    <?php foreach ($coverage_labels as $display_state => $state_label) : ?>
                        <div class="encypher-coverage-metric encypher-coverage-metric--<?php echo esc_attr($display_state); ?>" data-encypher-display-state="<?php echo esc_attr($display_state); ?>">
                            <dt><?php echo esc_html($state_label); ?></dt>
                            <dd><?php echo $coverage_available ? esc_html(number_format_i18n((int) ($coverage[$display_state] ?? 0))) : esc_html__('Unavailable', 'encypher-provenance'); ?></dd>
                        </div>
                    <?php endforeach; ?>
                </dl>
                <?php if ($coverage_available) : ?>
                <p class="encypher-draft-count description" data-draft-count="<?php echo esc_attr((string) (int) ($coverage['drafts'] ?? 0)); ?>">
                    <?php
                    printf(
                        /* translators: %s: draft count excluded from eligible public coverage. */
                        esc_html__('Drafts excluded from eligible public content: %s.', 'encypher-provenance'),
                        esc_html(number_format_i18n((int) ($coverage['drafts'] ?? 0)))
                    );
                    ?>
                </p>
                <?php endif; ?>
                <?php if (! empty($coverage['media']) && is_array($coverage['media'])) : ?>
                    <?php
                    $media_coverage_labels = [
                        'carries' => __('Carries provenance', 'encypher-provenance'),
                        'unscanned' => __('Not yet scanned', 'encypher-provenance'),
                        'none' => __('No provenance found', 'encypher-provenance'),
                        'unavailable' => __('Scan unavailable', 'encypher-provenance'),
                        'in_progress' => __('In progress', 'encypher-provenance'),
                        'needs_attention' => __('Needs attention', 'encypher-provenance'),
                    ];
                    ?>
                    <p class="description"><?php esc_html_e('Media Library on this site. The latest local snapshot uses each attachment\'s canonical status; unavailable and failed work are not counted as zero.', 'encypher-provenance'); ?></p>
                    <dl class="encypher-media-coverage-summary">
                        <?php foreach ($media_coverage_labels as $media_state => $media_label) : ?>
                            <div class="encypher-media-coverage-metric encypher-media-coverage-metric--<?php echo esc_attr($media_state); ?>">
                                <dt><?php echo esc_html($media_label); ?></dt>
                                <dd><?php echo ! empty($coverage['media']['available']) ? esc_html(number_format_i18n((int) ($coverage['media'][$media_state] ?? 0))) : esc_html__('Unavailable', 'encypher-provenance'); ?></dd>
                            </div>
                        <?php endforeach; ?>
                    </dl>
                    <p class="encypher-coverage-media">
                        <?php if ((int) ($coverage['media']['none'] ?? 0) > 0 && ! empty($coverage['media']['filter_url'])) : ?>
                            <a class="encypher-coverage-media-link" href="<?php echo esc_url((string) $coverage['media']['filter_url']); ?>">
                                <?php esc_html_e('Review media without provenance', 'encypher-provenance'); ?>
                            </a>
                        <?php endif; ?>
                        <?php if (
                            ((int) ($coverage['media']['unavailable'] ?? 0) > 0
                                || (int) ($coverage['media']['in_progress'] ?? 0) > 0
                                || (int) ($coverage['media']['needs_attention'] ?? 0) > 0)
                            && ! empty($coverage['media']['review_url'])
                        ) : ?>
                            <a class="encypher-coverage-media-link" href="<?php echo esc_url((string) $coverage['media']['review_url']); ?>">
                                <?php esc_html_e('Open Media Library', 'encypher-provenance'); ?>
                            </a>
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
                <?php if (! empty($verification_stats['available'])) : ?>
                    <p class="encypher-coverage-verifications" data-recent-checks="<?php echo esc_attr((string) (int) $verification_stats['recent']); ?>" data-lifetime-checks="<?php echo esc_attr((string) (int) $verification_stats['lifetime']); ?>">
                        <?php
                        printf(
                            /* translators: %s: successful public reader-check count over the last 30 days. */
                            esc_html__('Successful public reader checks on this site (30 days): %s', 'encypher-provenance'),
                            '<strong>' . esc_html(number_format_i18n((int) $verification_stats['recent'])) . '</strong>'
                        );
                        ?>
                        <span class="description encypher-coverage-verifications-lifetime">
                            <?php
                            printf(
                                /* translators: %s: lifetime successful public reader-check count on this site. */
                                esc_html__('(%s on this site, all time)', 'encypher-provenance'),
                                esc_html(number_format_i18n((int) $verification_stats['lifetime']))
                            );
                            ?>
                        </span>
                    </p>
                    <p class="description"><?php esc_html_e('These are successful reader-check events recorded by this WordPress site, not signing events or unique people.', 'encypher-provenance'); ?></p>
                    <div class="encypher-coverage-sparkline"><?php $this->render_verification_sparkline(); ?></div>
                <?php else : ?>
                    <p class="encypher-coverage-verifications is-unavailable"><?php esc_html_e('Local reader-check counters are unavailable. Run a public check, then review diagnostics if this remains unavailable.', 'encypher-provenance'); ?></p>
                <?php endif; ?>
                <?php if (! empty($coverage['by_type']) && is_array($coverage['by_type'])) : ?>
                    <?php $has_coverage_actions = $coverage_available && ($coverage_signing > 0 || $coverage_unsigned > 0 || $coverage_attention > 0 || (int) $coverage['unknown'] > 0); ?>
                    <?php if ($has_coverage_actions) : ?>
                        <details class="encypher-coverage-actions-menu" open>
                            <summary class="button"><?php esc_html_e('Review content', 'encypher-provenance'); ?></summary>
                            <nav class="encypher-coverage-actions" aria-label="<?php esc_attr_e('Content lists by canonical provenance state', 'encypher-provenance'); ?>">
                                <?php foreach ($coverage['by_type'] as $type_coverage) : ?>
                                    <?php if (! is_array($type_coverage) || ! isset($type_coverage['urls'], $type_coverage['label'])) { continue; } ?>
                                    <?php foreach (['not_signed', 'signing', 'edited', 'needs_attention', 'unknown'] as $review_state) : ?>
                                        <?php if ((int) ($type_coverage[$review_state] ?? 0) <= 0 || empty($type_coverage['urls'][$review_state])) { continue; } ?>
                                        <a class="button" data-coverage-complete="<?php echo ! empty($type_coverage['complete']) ? '1' : '0'; ?>" data-unknown-count="<?php echo esc_attr((string) (int) $type_coverage['unknown']); ?>" data-encypher-display-state="<?php echo esc_attr($review_state); ?>" href="<?php echo esc_url((string) $type_coverage['urls'][$review_state]); ?>">
                                            <?php
                                            printf(
                                                /* translators: 1: leading label, 2: associated detail. */
                                                esc_html__('%1$s: %2$s', 'encypher-provenance'),
                                                esc_html((string) ($coverage_labels[$review_state] ?? $review_state)),
                                                esc_html((string) $type_coverage['label'])
                                            );
                                            ?>
                                            <?php if (empty($type_coverage['complete'])) : ?>
                                                <?php esc_html_e('(incomplete snapshot)', 'encypher-provenance'); ?>
                                            <?php endif; ?>
                                        </a>
                                    <?php endforeach; ?>
                                <?php endforeach; ?>
                            </nav>
                        </details>
                    <?php endif; ?>
                <?php endif; ?>
                <p class="encypher-coverage-footer">
                    <a href="<?php echo esc_url('https://dashboard.encypher.com/analytics'); ?>" target="_blank" rel="noopener noreferrer">
                        <?php esc_html_e('Open organization analytics in Encypher', 'encypher-provenance'); ?>
                    </a>
                    <span class="description"><?php esc_html_e('The dashboard may include other sites in the organization selected there.', 'encypher-provenance'); ?></span>
                </p>
            </section>

            <?php if (null !== $media_scan && is_array($media_scan)) : ?>
                <?php
                $scan_status = (string) ($media_scan['status'] ?? 'idle');
                $scan_total = max(0, (int) ($media_scan['total'] ?? 0));
                $scan_scanned = max(0, (int) ($media_scan['scanned'] ?? 0));
                $scan_found = max(0, (int) ($media_scan['found'] ?? 0));
                $scan_skipped = max(0, (int) ($media_scan['skipped_offloaded'] ?? 0));
                $scan_processed = max(0, (int) ($media_scan['processed'] ?? ($scan_scanned + $scan_skipped)));
                $scan_denominator = max($scan_total, $scan_processed);
                $scan_empty = 'complete' === $scan_status && 0 === $scan_denominator;
                $scan_btn_label = 'complete' === $scan_status
                    ? __('Rescan media library', 'encypher-provenance')
                    : ('cancelled' === $scan_status
                        ? __('Retry media scan', 'encypher-provenance')
                        : ('running' === $scan_status
                            ? __('Scan in progress', 'encypher-provenance')
                            : __('Scan media library for provenance', 'encypher-provenance')));
                ?>
                <section class="encypher-card encypher-media-scan-card" aria-labelledby="encypher-media-scan-title">
                    <h2 id="encypher-media-scan-title"><?php esc_html_e('Media provenance', 'encypher-provenance'); ?></h2>
                    <p class="description"><?php esc_html_e('Check your existing media library for provenance the files already carry. The check runs on your server at no cost.', 'encypher-provenance'); ?></p>
                    <?php if ($scan_empty) : ?>
                        <p class="encypher-media-scan-empty" role="status"><?php esc_html_e('No media to scan.', 'encypher-provenance'); ?></p>
                    <?php elseif ('idle' !== $scan_status) : ?>
                        <dl class="encypher-media-scan-progress" aria-live="polite">
                            <div><dt><?php esc_html_e('Processed', 'encypher-provenance'); ?></dt><dd><?php echo esc_html(number_format_i18n($scan_processed) . ' / ' . number_format_i18n($scan_denominator)); ?></dd></div>
                            <div><dt><?php esc_html_e('Scanned locally', 'encypher-provenance'); ?></dt><dd><?php echo esc_html(number_format_i18n($scan_scanned)); ?></dd></div>
                            <div><dt><?php esc_html_e('With provenance', 'encypher-provenance'); ?></dt><dd><?php echo esc_html(number_format_i18n($scan_found)); ?></dd></div>
                            <div><dt><?php esc_html_e('Skipped (offloaded)', 'encypher-provenance'); ?></dt><dd><?php echo esc_html(number_format_i18n($scan_skipped)); ?></dd></div>
                        </dl>
                    <?php endif; ?>
                    <?php if ('idle' !== $scan_status) : ?>
                        <p class="encypher-media-scan-last-run">
                            <?php echo esc_html('running' === $scan_status ? __('Last activity:', 'encypher-provenance') : __('Last run:', 'encypher-provenance')); ?>
                            <strong><?php echo esc_html($media_scan_last_run_label); ?></strong>
                        </p>
                    <?php endif; ?>
                    <div class="encypher-media-scan-actions">
                        <button type="button" id="encypher-media-scan-btn" class="button" data-scan-status="<?php echo esc_attr($scan_status); ?>"<?php echo 'running' === $scan_status ? ' disabled' : ''; ?>>
                            <?php echo esc_html($scan_btn_label); ?>
                        </button>
                        <?php if ('running' === $scan_status) : ?>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                <input type="hidden" name="action" value="encypher_cancel_media_scan" />
                                <?php wp_nonce_field('encypher_cancel_media_scan'); ?>
                                <button type="submit" class="button encypher-media-scan-cancel"><?php esc_html_e('Cancel scan', 'encypher-provenance'); ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <div id="encypher-media-scan-status" class="encypher-action-status" role="status" aria-live="polite"></div>
                </section>
            <?php endif; ?>
        </div>
        <?php include __DIR__ . '/setup-summary.php'; ?>
        <section class="encypher-card encypher-settings-pointer" aria-labelledby="encypher-settings-pointer-title">
            <h2 id="encypher-settings-pointer-title"><?php esc_html_e('Settings', 'encypher-provenance'); ?></h2>
            <p><?php esc_html_e('Everyday choices: whether Encypher signs on publish and on update, which content types it covers, whether featured images are signed, whether publication waits for signing, and whether complete media files may be sent to Encypher.', 'encypher-provenance'); ?></p>
            <p class="encypher-connected-actions">
                <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=encypher-settings')); ?>"><?php esc_html_e('Open Settings', 'encypher-provenance'); ?></a>
                <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=encypher-reader-experience')); ?>"><?php esc_html_e('Open Reader experience', 'encypher-provenance'); ?></a>
            </p>
            <p class="description"><?php esc_html_e('What readers see - the About this article action, its placement, media actions, the AI disclosure label and your branding - is set on the Reader experience screen, where every reader popup is previewed exactly as it appears.', 'encypher-provenance'); ?></p>
        </section>


        <?php if (is_array($first_receipt)) : ?>
            <section class="encypher-card" aria-labelledby="encypher-first-result-title">
                <h2 id="encypher-first-result-title"><?php esc_html_e('First signed record', 'encypher-provenance'); ?></h2>
                <p><?php esc_html_e('This historical record is written once and does not change when newer content is signed.', 'encypher-provenance'); ?></p>
                <dl class="encypher-identity-facts">
                    <div><dt><?php esc_html_e('Signed record reference', 'encypher-provenance'); ?></dt><dd><code><?php echo esc_html((string) $first_receipt['document_id']); ?></code></dd></div>
                    <div><dt><?php esc_html_e('First signed', 'encypher-provenance'); ?></dt><dd><?php echo esc_html($this->format_timestamp((string) $first_receipt['signed_at'])); ?></dd></div>
                </dl>
                <?php if ('' !== (string) $first_receipt['verification_url']) : ?>
                    <p><a href="<?php echo esc_url((string) $first_receipt['verification_url']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open first signed record', 'encypher-provenance'); ?></a></p>
                <?php endif; ?>
            </section>
        <?php endif; ?>



        <section class="encypher-card" aria-labelledby="encypher-dashboard-tools-title">
            <h2 id="encypher-dashboard-tools-title"><?php esc_html_e('Organization tools', 'encypher-provenance'); ?></h2>
            <p><?php esc_html_e('These pages use the organization currently selected in your authenticated Encypher dashboard.', 'encypher-provenance'); ?></p>
            <p class="encypher-connected-actions">
                <a class="button" href="https://dashboard.encypher.com/rights?tab=policy" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Rights policy', 'encypher-provenance'); ?></a>
                <a class="button" href="https://dashboard.encypher.com/settings/verified-identity" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Verified identity', 'encypher-provenance'); ?></a>
                <a class="button" href="https://dashboard.encypher.com/analytics" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Analytics', 'encypher-provenance'); ?></a>
                <a class="button" href="https://dashboard.encypher.com/integrations" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Integration configuration', 'encypher-provenance'); ?></a>
                <a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=encypher-archive')); ?>"><?php esc_html_e('Archive signing', 'encypher-provenance'); ?></a>
            </p>
        </section>
    <?php endif; ?>

    <?php
    // Support is reachable in every connection state. The in-plugin form
    // needs a connected workspace; the dashboard and the WordPress support
    // address work without one.
    $encypher_diagnostics_url = function_exists('wp_nonce_url')
        ? wp_nonce_url(admin_url('admin-post.php?action=encypher_export_diagnostics'), 'encypher_export_diagnostics')
        : admin_url('admin-post.php?action=encypher_export_diagnostics');
    ?>
    <section id="encypher-support-card" class="encypher-card encypher-support-card" aria-labelledby="encypher-support-title" data-encypher-support-form="<?php echo $is_connected ? 'available' : 'unavailable'; ?>">
        <h2 id="encypher-support-title"><?php esc_html_e('Contact Encypher support', 'encypher-provenance'); ?></h2>
        <p><?php esc_html_e('Open dashboard support or email wp-support@encypher.com at any time, including while this site is not connected.', 'encypher-provenance'); ?></p>
        <p class="encypher-connected-actions encypher-support-fallback">
            <a class="button encypher-support-dashboard" href="https://dashboard.encypher.com/support" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open dashboard support', 'encypher-provenance'); ?></a>
            <a class="button encypher-support-email" href="mailto:wp-support@encypher.com"><?php esc_html_e('Email wp-support@encypher.com', 'encypher-provenance'); ?></a>
            <a class="button" href="<?php echo esc_url($encypher_diagnostics_url); ?>"><?php esc_html_e('Download detailed diagnostics', 'encypher-provenance'); ?></a>
        </p>
        <p class="description"><?php esc_html_e('The diagnostic file is downloaded to your device. It is not sent to Encypher unless you choose to share it. Building it may run connection and public attachment checks, and the file can contain site or service hosts, organization and attachment identifiers, hashes, and full local status details. It is never attached to a support request automatically.', 'encypher-provenance'); ?></p>
        <?php if ($is_connected) : ?>
            <div id="encypher-support-form" class="encypher-support-fields">
                <h3><?php esc_html_e('Send a request from this site', 'encypher-provenance'); ?></h3>
                <p><?php esc_html_e('Create a support ticket through the connected workspace. Nothing is sent until you press Send support request. Diagnostics are omitted unless you include them and review the exact preview. This browser tab keeps your draft for 48 hours, so a reload does not lose it, and a send that was not confirmed keeps its reference, so retrying the unchanged draft does not create a second ticket.', 'encypher-provenance'); ?></p>
                <p>
                    <label for="encypher-support-category"><strong><?php esc_html_e('Category', 'encypher-provenance'); ?></strong></label><br />
                    <select id="encypher-support-category">
                        <option value="technical"><?php esc_html_e('Technical help', 'encypher-provenance'); ?></option>
                        <option value="bug_report"><?php esc_html_e('Bug report', 'encypher-provenance'); ?></option>
                        <option value="licensing_analytics"><?php esc_html_e('Licensing and analytics', 'encypher-provenance'); ?></option>
                        <option value="billing"><?php esc_html_e('Billing and account', 'encypher-provenance'); ?></option>
                        <option value="feature_request"><?php esc_html_e('Feature request', 'encypher-provenance'); ?></option>
                        <option value="security"><?php esc_html_e('Security', 'encypher-provenance'); ?></option>
                    </select>
                </p>
                <p>
                    <label for="encypher-support-subject"><strong><?php esc_html_e('Subject', 'encypher-provenance'); ?></strong></label><br />
                    <input type="text" id="encypher-support-subject" class="regular-text" maxlength="200" />
                </p>
                <p>
                    <label for="encypher-support-message"><strong><?php esc_html_e('What is happening?', 'encypher-provenance'); ?></strong></label><br />
                    <textarea id="encypher-support-message" class="large-text" rows="5" minlength="10" maxlength="5000"></textarea>
                </p>
                <div id="encypher-support-selected-issue" class="encypher-support-selected-issue" hidden>
                    <p>
                        <strong><?php esc_html_e('Selected issue:', 'encypher-provenance'); ?></strong>
                        <span id="encypher-support-selected-issue-label"></span>
                        <button type="button" id="encypher-support-clear-issue" class="button-link"><?php esc_html_e('Remove selected issue', 'encypher-provenance'); ?></button>
                    </p>
                    <p class="description"><?php esc_html_e('Its machine error code, time and reference are sent only if you include diagnostics below. Its title, message and link are never sent.', 'encypher-provenance'); ?></p>
                </div>
                <p>
                    <label for="encypher-support-diagnostics">
                        <input type="checkbox" id="encypher-support-diagnostics" aria-controls="encypher-support-preview" />
                        <?php esc_html_e('Include redacted technical diagnostics', 'encypher-provenance'); ?>
                    </label>
                    <span class="description"><?php esc_html_e('Includes bounded versions, install reference, connection state, signing state, deployment mode, queue counts, scan counts, and grouped machine error codes with times and correlation references when available. It excludes credentials, email addresses, URLs, post titles, content, raw error messages, and backend response details. Ticking the box collects a preview on this site; nothing is sent until you press Send support request.', 'encypher-provenance'); ?></span>
                </p>
                <div id="encypher-support-preview" class="encypher-support-preview" hidden>
                    <p><strong><?php esc_html_e('Diagnostics this request sends', 'encypher-provenance'); ?></strong></p>
                    <pre id="encypher-support-preview-body" class="encypher-support-preview-body" tabindex="0" hidden></pre>
                    <p id="encypher-support-preview-status" class="encypher-action-status" role="status" aria-live="polite"></p>
                    <p><button type="button" id="encypher-support-preview-refresh" class="button" hidden><?php esc_html_e('Load diagnostics preview', 'encypher-provenance'); ?></button></p>
                </div>
                <p class="encypher-support-actions">
                    <button type="button" id="encypher-support-submit" class="button button-secondary"><?php esc_html_e('Send support request', 'encypher-provenance'); ?></button>
                    <button type="button" id="encypher-support-discard" class="button-link" hidden><?php esc_html_e('Discard draft', 'encypher-provenance'); ?></button>
                </p>
                <div id="encypher-support-status" class="encypher-action-status" role="status" aria-live="polite"></div>
                <p id="encypher-support-draft-status" class="description encypher-support-draft-status" aria-live="polite"></p>
            </div>
        <?php else : ?>
            <p class="encypher-support-form-unavailable"><?php esc_html_e('Sending a request from this screen needs a connected Encypher workspace. Until this site is connected, use dashboard support or email wp-support@encypher.com.', 'encypher-provenance'); ?></p>
        <?php endif; ?>
    </section>

    <section class="encypher-card encypher-advanced-pointer" aria-labelledby="encypher-advanced-pointer-title">
        <h2 id="encypher-advanced-pointer-title"><?php esc_html_e('Advanced', 'encypher-provenance'); ?></h2>
        <p><?php esc_html_e('Connection endpoint and credential, reconnect, disconnect, diagnostics, delivery and environment options.', 'encypher-provenance'); ?></p>
        <p><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=encypher-advanced')); ?>"><?php esc_html_e('Open Advanced', 'encypher-provenance'); ?></a></p>
    </section>
</div>

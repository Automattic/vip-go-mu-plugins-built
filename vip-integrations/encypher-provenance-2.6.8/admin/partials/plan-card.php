<?php
/**
 * "Your plan" card: Publisher Program state, who signs this site's content,
 * signing used against the allowance, benefits, and one primary action.
 *
 * Every value comes from the server projection. A field Encypher did not send
 * is absent here rather than guessed.
 *
 * @var array<string,mixed> $plan_card Model from Admin::program_summary().
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside an Admin render method.

if (! defined('ABSPATH')) {
    exit;
}
?>
<section class="encypher-card encypher-plan-card encypher-plan-card--<?php echo esc_attr((string) $plan_card['state']); ?><?php echo '' !== (string) ($plan_card['lapse_reason'] ?? '') ? ' encypher-plan-card--lapse-' . esc_attr((string) $plan_card['lapse_reason']) : ''; ?>" aria-labelledby="encypher-plan-title">
    <h2 id="encypher-plan-title"><?php esc_html_e('Your plan', 'encypher-provenance'); ?></h2>

    <p class="encypher-plan-state"><strong><?php echo esc_html((string) $plan_card['heading']); ?></strong></p>
    <p class="encypher-plan-detail"><?php echo esc_html((string) $plan_card['detail']); ?></p>
    <?php if ('' !== (string) ($plan_card['site_proof'] ?? '')) : ?>
        <p class="encypher-plan-site-proof"><?php echo esc_html((string) $plan_card['site_proof']); ?></p>
    <?php endif; ?>

    <?php if (is_array($plan_card['attribution'])) : ?>
        <div class="encypher-plan-identity">
            <h3><?php esc_html_e('Who signs your content', 'encypher-provenance'); ?></h3>
            <p><?php echo esc_html((string) $plan_card['attribution']['text']); ?></p>
            <?php if ('' !== (string) $plan_card['attribution']['hint']) : ?>
                <p class="description"><?php echo esc_html((string) $plan_card['attribution']['hint']); ?></p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (is_array($plan_card['usage'])) : ?>
        <div class="encypher-plan-usage">
            <h3><?php esc_html_e('Signing allowance', 'encypher-provenance'); ?></h3>
            <p>
                <?php echo esc_html((string) $plan_card['usage']['text']); ?>
                <?php if ('' !== (string) $plan_card['usage']['reset']) : ?>
                    <span class="encypher-plan-usage-reset"><?php echo esc_html((string) $plan_card['usage']['reset']); ?></span>
                <?php endif; ?>
            </p>
        </div>
    <?php endif; ?>

    <?php if ([] !== $plan_card['benefits']['unlocked'] || [] !== $plan_card['benefits']['available']) : ?>
        <div class="encypher-plan-benefits">
            <?php if ([] !== $plan_card['benefits']['unlocked']) : ?>
                <h3><?php esc_html_e('Unlocked for this site', 'encypher-provenance'); ?></h3>
                <ul class="encypher-plan-benefit-list encypher-plan-benefit-list--unlocked">
                    <?php foreach ($plan_card['benefits']['unlocked'] as $benefit_label) : ?>
                        <li><?php echo esc_html((string) $benefit_label); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if ([] !== $plan_card['benefits']['available']) : ?>
                <h3><?php esc_html_e('Available through the Publisher Program', 'encypher-provenance'); ?></h3>
                <ul class="encypher-plan-benefit-list encypher-plan-benefit-list--available">
                    <?php foreach ($plan_card['benefits']['available'] as $benefit_label) : ?>
                        <li><?php echo esc_html((string) $benefit_label); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (is_array($plan_card['action'])) : ?>
        <p class="encypher-plan-action">
            <?php if (! empty($plan_card['action']['external'])) : ?>
                <a class="button button-primary" href="<?php echo esc_url((string) $plan_card['action']['url']); ?>" target="_blank" rel="noopener noreferrer">
                    <?php echo esc_html((string) $plan_card['action']['label']); ?>
                </a>
            <?php else : ?>
                <a class="button button-primary" href="<?php echo esc_url((string) $plan_card['action']['url']); ?>">
                    <?php echo esc_html((string) $plan_card['action']['label']); ?>
                </a>
            <?php endif; ?>
        </p>
    <?php endif; ?>
</section>

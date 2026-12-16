<?php
/**
 * C2PA Provenance Report Template
 *
 * Renders a structured, human-readable verification report replacing the
 * former raw-JSON display. Consumes $data (WP_REST_Response or WP_Error)
 * from handle_provenance_request().
 *
 * Sections: exact verification result, separate identity facts, signed article
 * details, rights, edit history, optional check explanation, and one technical
 * disclosure.
 */

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/../includes/class-encypher-verification-normalizer.php';
require_once __DIR__ . '/../includes/class-encypher-provenance-frontend.php';

$encypher_is_error = is_wp_error($data);
$encypher_report = $encypher_is_error ? [] : ($data->get_data() ?: []);
if (! $encypher_is_error) {
    if (
        isset($encypher_report['editorial'])
        && (
            ! is_array($encypher_report['editorial'])
            || true !== ($encypher_report['editorial']['binding_confirmed'] ?? false)
        )
    ) {
        unset($encypher_report['editorial']);
    }
    if (
        isset($encypher_report['verification']['editorial'])
        && (
            ! is_array($encypher_report['verification']['editorial'])
            || true !== ($encypher_report['verification']['editorial']['binding_confirmed'] ?? false)
        )
    ) {
        unset($encypher_report['verification']['editorial']);
    }
}
$encypher_sections = Encypher_Verification_Normalizer::normalize(
    $encypher_is_error ? ['c2pa' => ['status' => 'unavailable']] : $encypher_report
);

$encypher_verdict = $encypher_sections['trust_verdict'];
$encypher_signer = $encypher_sections['signer_info'];
$encypher_summary = $encypher_sections['content_summary'];
$encypher_rights = $encypher_sections['rights_permissions'];
$encypher_chain = $encypher_sections['provenance_chain'];
$encypher_details = $encypher_sections['manifest_details'];
$encypher_technical_json = $encypher_sections['technical_json'];
$encypher_checks = $encypher_sections['checks'];
$encypher_package = $encypher_sections['signed_package'];
$encypher_is_section = 'block' === $encypher_sections['scope']['type'];
$encypher_scope_name = $encypher_sections['scope']['name'];
$encypher_package_rows = [];
$encypher_package_labels = [
    'headlines' => __('Headline', 'encypher-provenance'),
    'by' => __('By', 'encypher-provenance'),
    'descriptions' => __('Description', 'encypher-provenance'),
    'credit_line' => __('Credit', 'encypher-provenance'),
    'source' => __('Source', 'encypher-provenance'),
    'digital_source_type' => __('Digital source type', 'encypher-provenance'),
    'subjects' => __('Subjects', 'encypher-provenance'),
    'genres' => __('Genres', 'encypher-provenance'),
    'located' => __('Location', 'encypher-provenance'),
    'language' => __('Language', 'encypher-provenance'),
];
$encypher_package_summary = is_array($encypher_package['summary'] ?? null) ? $encypher_package['summary'] : [];
foreach ($encypher_package_labels as $encypher_key => $encypher_label) {
    $encypher_value = $encypher_package_summary[$encypher_key] ?? null;
    if (is_array($encypher_value)) {
        $encypher_value = array_map(
            static function ($encypher_item): string {
                if (is_array($encypher_item)) {
                    return trim((string) ($encypher_item['name'] ?? ($encypher_item['value'] ?? '')));
                }
                return is_scalar($encypher_item) ? trim((string) $encypher_item) : '';
            },
            $encypher_value
        );
        $encypher_value = implode(', ', array_filter($encypher_value, static fn (string $item): bool => '' !== $item));
    }
    if (is_scalar($encypher_value) && '' !== trim((string) $encypher_value)) {
        $encypher_value = trim((string) $encypher_value);
        if (
            'headlines' === $encypher_key
            && ! $encypher_is_section
            && $encypher_value === (string) $encypher_summary['title']
        ) {
            continue;
        }
        $encypher_package_rows[$encypher_label] = $encypher_value;
    }
}
$encypher_details_heading = $encypher_is_section
    ? __('Section details', 'encypher-provenance')
    : __('Article details', 'encypher-provenance');
if ($encypher_is_section && '' !== $encypher_scope_name) {
    $encypher_report_heading = sprintf(
        /* translators: %s: title of the article section. */
        __('About section "%s"', 'encypher-provenance'),
        $encypher_scope_name
    );
} elseif ($encypher_is_section) {
    $encypher_report_heading = __('About this section', 'encypher-provenance');
} else {
    $encypher_report_heading = __('About this article', 'encypher-provenance');
}
$encypher_is_success = in_array($encypher_verdict['state'], ['trusted', 'valid_untrusted', 'excerpt_verified'], true);
$encypher_verdict_accessible_label = (string) $encypher_verdict['label'];
if ('valid_untrusted' === $encypher_verdict['state']) {
    $encypher_verdict_accessible_label = sprintf(
        /* translators: %s: verification result label. */
        __('%s. Caution: the signing credential was not accepted under the verifier policy.', 'encypher-provenance'),
        $encypher_verdict_accessible_label
    );
} elseif ('excerpt_verified' === $encypher_verdict['state']) {
    $encypher_verdict_accessible_label = sprintf(
        /* translators: %s: verification result label. */
        __('%s. The check covered the text submitted, not the whole article.', 'encypher-provenance'),
        $encypher_verdict_accessible_label
    );
} elseif ('excerpt_unconfirmed' === $encypher_verdict['state']) {
    $encypher_verdict_accessible_label = sprintf(
        /* translators: %s: verification result label. */
        __('%s. A marker from a signed article was found; its words could not be checked against it.', 'encypher-provenance'),
        $encypher_verdict_accessible_label
    );
}

// Discoverability metadata: only a trusted verdict is indexable and gets
// positive structured data. Every other state, and every error page, stays
// noindex and emits no structured-data claims.
$encypher_seo = Encypher_Verification_Normalizer::seo_metadata($encypher_sections, $encypher_is_error);
$encypher_canonical_url = '';
if (!empty($encypher_signer['instance_id']) && class_exists('\\EncypherProvenance\\ReportUrl')) {
    // The one builder: the path form on a rewritten site, the query form on
    // a plain-permalink one, so the canonical link is a URL that resolves.
    $encypher_canonical_url = \EncypherProvenance\ReportUrl::build((string) $encypher_signer['instance_id']);
}

// The full decoded manifest is not part of this page: it is what the public
// verify route already returns to the reader dialog. The section below ships
// the route, the post and the instance it needs, and the enqueued script
// fetches nothing until a reader opens the section.
$encypher_manifest_verify_url = is_array($encypher_report['c2pa'] ?? null)
    ? (string) ($encypher_report['c2pa']['check_url'] ?? '')
    : '';
$encypher_manifest_post_id = is_array($encypher_report['post'] ?? null)
    ? (int) ($encypher_report['post']['id'] ?? 0)
    : 0;
$encypher_manifest_available = ! $encypher_is_error
    && '' !== $encypher_manifest_verify_url
    && $encypher_manifest_post_id > 0;
// Anonymous readers reach this page from caches and link shares, and the
// public check route takes no nonce. Only a signed-in visitor carries one,
// exactly as the reader dialog does.
$encypher_manifest_nonce = $encypher_manifest_available
    && function_exists('is_user_logged_in')
    && function_exists('wp_create_nonce')
    && is_user_logged_in()
        ? (string) wp_create_nonce('wp_rest')
        : '';

$encypher_state_mark_urls = [
    'success' => ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-mark-navy.svg',
    'pending' => ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-mark-amber.svg',
    'error' => ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-status-error.svg',
    'unknown' => ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/encypher-mark-gray.svg',
];
$encypher_state_mark_keys = [
    'trusted' => 'success',
    'valid_untrusted' => 'pending',
    'excerpt_verified' => 'unknown',
    'excerpt_unconfirmed' => 'pending',
    'changed' => 'error',
    'updated_unsigned' => 'unknown',
    'retracted' => 'pending',
    'unavailable' => 'error',
    'not_present' => 'unknown',
];
$encypher_state_visuals = [
    'trusted' => ['bg' => '#f2f7fc', 'color' => '#1b2f50'],
    'valid_untrusted' => ['bg' => '#fef3c7', 'color' => '#92400e'],
    'excerpt_verified' => ['bg' => '#f4f7fa', 'color' => '#33475b'],
    'excerpt_unconfirmed' => ['bg' => '#fff7ed', 'color' => '#9a3412'],
    'changed' => ['bg' => '#fef3f2', 'color' => '#b42318'],
    'updated_unsigned' => ['bg' => '#f8fafc', 'color' => '#475569'],
    'retracted' => ['bg' => '#fdf6ec', 'color' => '#7a4b0a'],
    'unavailable' => ['bg' => '#fef3f2', 'color' => '#b42318'],
    'not_present' => ['bg' => '#f3f4f6', 'color' => '#6b7280'],
];
$encypher_mark_key = $encypher_state_mark_keys[$encypher_verdict['state']] ?? 'unknown';
$encypher_mark_url = $encypher_state_mark_urls[$encypher_mark_key];
$encypher_verdict_visual = $encypher_state_visuals[$encypher_verdict['state']] ?? $encypher_state_visuals['unavailable'];
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo esc_html($encypher_seo['title']); ?></title>
    <meta name="description" content="<?php echo esc_attr($encypher_seo['description']); ?>">
    <?php if ($encypher_seo['indexable']) : ?>
    <meta name="robots" content="index,follow">
    <?php if ('' !== $encypher_canonical_url) : ?><link rel="canonical" href="<?php echo esc_url($encypher_canonical_url); ?>"><?php endif; ?>
    <meta property="og:type" content="article">
    <meta property="og:title" content="<?php echo esc_attr($encypher_seo['title']); ?>">
    <meta property="og:description" content="<?php echo esc_attr($encypher_seo['description']); ?>">
    <?php if ('' !== $encypher_canonical_url) : ?><meta property="og:url" content="<?php echo esc_url($encypher_canonical_url); ?>"><?php endif; ?>
    <meta name="twitter:card" content="summary">
    <?php if (is_array($encypher_seo['jsonld'])) : ?>
    <?php // Names and titles here come from the manifest. JSON_HEX_TAG keeps
          // every `<` and `>` out of the block, so a value such as
          // `<!--<script>` cannot put the parser in the script-data
          // double-escaped state and swallow the rest of the page. ?>
    <script type="application/ld+json"><?php echo wp_json_encode($encypher_seo['jsonld'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?></script>
    <?php endif; ?>
    <?php else : ?>
    <meta name="robots" content="noindex,follow">
    <?php endif; ?>
    <style>
        /* The report is a branded trust artifact and always renders its
         * light design: color-scheme + explicit colors prevent UA dark mode
         * from repainting text over the light verdict/json backgrounds
         * (the old partial dark theme produced unreadable light-on-light). */
        :root { color-scheme: light; }
        *, *::before, *::after { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, sans-serif;
            background: #f8f9fa;
            color: #1a1a1a;
            line-height: 1.6;
        }
        .container { max-width: 800px; margin: 0 auto; padding: 32px 16px; }
        .report-header {
            background: #1B2F50;
            color: white;
            padding: 24px 32px;
            border-radius: 12px 12px 0 0;
            text-align: center;
        }
        .report-header h1 { font-size: 22px; font-weight: 600; margin-bottom: 4px; }
        .report-header p { font-size: 13px; opacity: 0.85; }
        .report-scope {
            padding: 16px 32px;
            color: #374151;
            background: #f9fafb;
            border-bottom: 1px solid rgba(0,0,0,0.06);
            font-size: 14px;
        }
        .report-card {
            background: white;
            border-radius: 0 0 12px 12px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.08);
            overflow: hidden;
        }
        .verdict-banner {
            padding: 20px 32px;
            display: flex;
            align-items: center;
            gap: 16px;
            border-bottom: 1px solid rgba(0,0,0,0.06);
        }
        .verdict-icon {
            width: 48px; height: 48px; border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            flex-shrink: 0;
        }
        .verdict-icon .verdict-mark { width: 30px; height: 30px; display: block; }
        .verdict-text h2 { font-size: 20px; font-weight: 650; margin-bottom: 2px; }
        .verdict-text p { font-size: 14px; color: #374151; }
        .report-body { padding: 32px; }
        .section { margin-bottom: 28px; }
        .section:last-child { margin-bottom: 0; }
        .section-title {
            font-size: 15px; font-weight: 600; color: #1B2F50;
            padding-bottom: 8px; margin-bottom: 16px;
            border-bottom: 2px solid #B7D5ED;
            text-transform: uppercase; letter-spacing: 0.5px;
        }
        .detail-grid { display: grid; grid-template-columns: 160px 1fr; gap: 10px 16px; }
        @media (max-width: 600px) { .detail-grid { grid-template-columns: 1fr; gap: 4px; } }
        .detail-label { font-size: 13px; font-weight: 600; color: #6b7280; }
        .detail-value { font-size: 14px; color: #1a1a1a; word-break: break-word; }
        .detail-domain { font-size: 12px; color: #6b7280; white-space: nowrap; }
        .code-value {
            background: #f3f4f6; padding: 2px 6px; border-radius: 3px;
            font-family: 'SF Mono', 'Fira Code', Consolas, monospace;
            font-size: 12px; word-break: break-all;
        }
        .permission-row {
            display: flex; align-items: center; gap: 8px;
            padding: 8px 0; border-bottom: 1px solid rgba(0,0,0,0.04);
        }
        .permission-row:last-child { border-bottom: none; }
        .permission-label { font-size: 14px; flex: 1; }
        .permission-value {
            font-size: 13px; font-weight: 600; padding: 3px 10px;
            border-radius: 12px;
        }
        .perm-prohibited { background: #fee2e2; color: #991b1b; }
        .perm-allowed { background: #dcfce7; color: #166534; }
        /* #6b7280 on this chip reads at 4.4:1, under the 4.5:1 minimum. */
        .perm-unknown { background: #f3f4f6; color: #4b5563; }
        .rights-subtitle {
            margin: 18px 0 4px;
            color: #1B2F50;
            font-size: 15px;
        }
        .rights-subtitle:first-of-type { margin-top: 0; }
        .rights-note { margin: 0 0 10px; color: #4b5563; font-size: 13px; }
        .rights-note--unavailable {
            padding: 10px 12px; background: #f9fafb;
            border: 1px solid #e5e7eb; border-radius: 6px;
        }
        .licensing-action {
            display: inline-block; max-width: 100%; margin-top: 4px; padding: 9px 13px;
            color: white; background: #1B2F50; border-radius: 6px;
            font-size: 14px; font-weight: 600; overflow-wrap: anywhere;
        }
        .licensing-action:hover, .licensing-action:focus-visible { color: white; background: #24416f; }
        .chain-list { list-style: none; position: relative; padding-left: 24px; }
        .chain-item { position: relative; padding: 8px 0 8px 20px; }
        .chain-connector {
            position: absolute; left: 7px; top: 0; bottom: 0; width: 2px;
            background: #d1d5db;
        }
        .chain-item:last-child .chain-connector { display: none; }
        .chain-node {
            position: absolute; left: 0; top: 14px; width: 16px; height: 16px;
            border-radius: 50%; border: 2px solid #d1d5db; background: white;
            z-index: 1;
        }
        .chain-item.current .chain-node { border-color: #22c55e; background: #dcfce7; }
        .chain-item.ingredient .chain-node { border-color: #3b82f6; background: #dbeafe; }
        .chain-title { font-size: 14px; font-weight: 500; }
        .chain-meta { font-size: 12px; color: #6b7280; }
        details.disclosure {
            margin-top: 20px;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
        }
        details.disclosure > summary {
            padding: 12px 16px;
            color: #1B2F50;
            background: #f9fafb;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
        }
        .disclosure-body { padding: 16px; }
        .disclosure-body h3 {
            margin: 18px 0 8px;
            color: #1B2F50;
            font-size: 14px;
        }
        .disclosure-body h3:first-child { margin-top: 0; }
        .check-limit { margin-top: 12px; color: #4b5563; font-size: 13px; }
        .raw-json-block {
            max-height: 400px; margin-top: 8px; padding: 16px;
            overflow: auto; color: #1a1a1a; background: #f8f9fa;
            border: 1px solid #e5e7eb; border-radius: 6px;
            font-family: 'SF Mono', 'Fira Code', Consolas, monospace;
            font-size: 11px; white-space: pre-wrap; word-break: break-word;
        }
        .manifest-disclosure { margin-top: 16px; }
        .manifest-note { color: #4b5563; font-size: 13px; }
        .manifest-retry {
            margin-left: 6px; padding: 3px 10px; color: #1B2F50;
            background: #f3f4f6; border: 1px solid #d1d5db; border-radius: 6px;
            font: inherit; font-size: 13px; cursor: pointer;
        }
        .manifest-actions { margin-top: 10px; font-size: 13px; }
        .manifest-download { color: #2563eb; text-decoration: underline; }
        [hidden] { display: none !important; }
        .footer {
            text-align: center; margin-top: 32px; padding: 16px;
            color: #6b7280; font-size: 13px;
        }
        /* Underlined at rest: colour alone does not mark a link inside a line of text. */
        .footer a { color: #2563eb; text-decoration: underline; }
        @media (max-width: 600px) {
            .container { padding: 12px 0; }
            .report-header, .report-card { border-radius: 0; }
            .report-body, .verdict-banner, .report-scope { padding: 20px 16px; }
            .detail-grid { grid-template-columns: 1fr; gap: 4px; }
            .permission-row { align-items: flex-start; flex-direction: column; gap: 4px; }
            .permission-value, .detail-value { max-width: 100%; overflow-wrap: anywhere; }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="report-header">
            <h1><?php echo esc_html($encypher_report_heading); ?></h1>
        </div>

        <div class="report-card">
            <?php if ($encypher_is_error): ?>
                <!-- Error state: no check completed, so no verdict is claimed. -->
                <div class="verdict-banner" data-encypher-verdict="unavailable" style="background: <?php echo esc_attr($encypher_verdict_visual['bg']); ?>;">
                    <div class="verdict-icon" style="background: rgba(180,35,24,0.08);"><img class="verdict-mark" src="<?php echo esc_url($encypher_mark_url); ?>" alt="" aria-hidden="true" /></div>
                    <div class="verdict-text">
                        <h2 style="color: <?php echo esc_attr($encypher_verdict_visual['color']); ?>;"><?php echo esc_html($encypher_verdict['label']); ?></h2>
                        <p><?php echo esc_html($encypher_verdict['description']); ?></p>
                    </div>
                </div>
            <?php else: ?>
                <!-- Trust verdict banner: one canonical reader verdict. -->
                <div class="verdict-banner"
                     data-encypher-verdict="<?php echo esc_attr($encypher_verdict['state']); ?>"
                     data-encypher-tone="<?php echo esc_attr($encypher_verdict['tone']); ?>"
                     data-encypher-signer-trust="<?php echo esc_attr($encypher_signer['signer_trust']); ?>"
                     <?php if ($encypher_verdict['trusted']): ?>data-encypher-trusted="1"<?php endif; ?>
                     style="background: <?php echo esc_attr($encypher_verdict_visual['bg']); ?>;">
                    <div class="verdict-icon" style="background: rgba(255,255,255,0.5);">
                        <img class="verdict-mark" src="<?php echo esc_url($encypher_mark_url); ?>" alt="" aria-hidden="true" />
                    </div>
                    <div class="verdict-text">
                        <h2 aria-label="<?php echo esc_attr($encypher_verdict_accessible_label); ?>" style="color: <?php echo esc_attr($encypher_verdict_visual['color']); ?>;">
                            <?php echo esc_html($encypher_verdict['label']); ?>
                        </h2>
                        <?php if (! $encypher_is_success): ?>
                        <p><?php echo esc_html($encypher_verdict['description']); ?></p>
                        <?php endif; ?>
                        <?php if ('valid_untrusted' === $encypher_verdict['state']): ?>
                        <p><?php echo esc_html($encypher_signer['trust_label'] . ': ' . $encypher_signer['trust_value']); ?></p>
                        <?php endif; ?>
                    </div>
                </div>
                <p class="report-scope" role="note" data-encypher-report-scope="<?php echo $encypher_is_section ? 'section' : 'article'; ?>">
                    <?php esc_html_e('This report concerns the named version, not later changes.', 'encypher-provenance'); ?>
                </p>

                <div class="report-body">
                    <?php if ($encypher_summary['title'] !== null || !empty($encypher_package_rows)): ?>
                    <div class="section" data-encypher-section="<?php echo $encypher_is_section ? 'section-details' : 'article-details'; ?>">
                        <h2 class="section-title"><?php echo esc_html($encypher_details_heading); ?></h2>
                        <div class="detail-grid">
                            <?php if ($encypher_summary['title'] !== null): ?>
                            <div class="detail-label"><?php echo esc_html($encypher_summary['title_is_signed'] ? __('Recorded headline', 'encypher-provenance') : __('Current article title', 'encypher-provenance')); ?></div>
                            <div class="detail-value" data-encypher-title-source="<?php echo $encypher_summary['title_is_signed'] ? 'signed' : 'current'; ?>"><?php echo esc_html($encypher_summary['title']); ?></div>
                            <?php endif; ?>

                            <?php if ($encypher_summary['published']): ?>
                            <div class="detail-label"><?php esc_html_e('Current publication date', 'encypher-provenance'); ?></div>
                            <div class="detail-value"><?php echo esc_html($encypher_summary['published']); ?></div>
                            <?php endif; ?>

                            <?php if ($encypher_summary['modified']): ?>
                            <div class="detail-label"><?php esc_html_e('Current modification date', 'encypher-provenance'); ?></div>
                            <div class="detail-value"><?php echo esc_html($encypher_summary['modified']); ?></div>
                            <?php endif; ?>

                            <?php if ($encypher_summary['url']): ?>
                            <div class="detail-label"><?php esc_html_e('URL', 'encypher-provenance'); ?></div>
                            <div class="detail-value"><a href="<?php echo esc_url($encypher_summary['url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($encypher_summary['url']); ?></a></div>
                            <?php endif; ?>

                            <?php if ($encypher_summary['total_sentences'] > 0): ?>
                            <div class="detail-label"><?php esc_html_e('Sentences', 'encypher-provenance'); ?></div>
                            <div class="detail-value"><?php echo (int) $encypher_summary['total_sentences']; ?></div>
                            <?php endif; ?>

                            <?php if ($encypher_summary['carrier'] !== null): ?>
                            <div class="detail-label"><?php esc_html_e('Signature covers', 'encypher-provenance'); ?></div>
                            <div class="detail-value" data-encypher-carrier="<?php echo esc_attr($encypher_summary['carrier']); ?>">
                                <?php
                                $encypher_carrier = (string) $encypher_summary['carrier'];
                                switch (\EncypherProvenance\ProvenanceCarrier::coverage_class($encypher_carrier)) {
                                    case 'sentence':
                                        $encypher_carrier_label = __('Each sentence separately', 'encypher-provenance');
                                        break;
                                    case 'whole':
                                        $encypher_carrier_label = __('The whole article', 'encypher-provenance');
                                        break;
                                    case 'partial':
                                        $encypher_carrier_label = __('Parts of the article, not individual sentences', 'encypher-provenance');
                                        break;
                                    default:
                                        // A carrier this version does not know. Saying nothing is the
                                        // only honest answer: it could cover a part of the article,
                                        // and "the whole article" would claim text nobody checked.
                                        $encypher_carrier_label = __('Not recorded', 'encypher-provenance');
                                }
                                echo esc_html($encypher_carrier_label);
                                ?>
                            </div>
                            <?php endif; ?>

                            <?php foreach ($encypher_package_rows as $encypher_label => $encypher_value): ?>
                            <div class="detail-label"><?php echo esc_html($encypher_label); ?></div>
                            <div class="detail-value"><?php echo esc_html($encypher_value); ?></div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Rights are shown only after the manifest validated. -->
                    <?php if ($encypher_rights['has_permissions']): ?>
                    <div class="section" data-encypher-section="rights">
                        <h2 class="section-title"><?php esc_html_e('Usage rights', 'encypher-provenance'); ?></h2>
                        <h3 class="rights-subtitle"><?php esc_html_e('Terms recorded with this version', 'encypher-provenance'); ?></h3>
                        <p class="rights-note rights-note--recorded">
                            <?php esc_html_e('These terms were recorded with this signed version. They do not state what permission or license is available today.', 'encypher-provenance'); ?>
                        </p>

                        <?php if ($encypher_rights['license_type']): ?>
                        <div class="permission-row">
                            <span class="permission-label"><?php esc_html_e('License', 'encypher-provenance'); ?></span>
                            <span class="permission-value perm-unknown"><?php echo esc_html($encypher_rights['license_type']); ?></span>
                        </div>
                        <?php endif; ?>

                        <?php if ($encypher_rights['usage_terms']): ?>
                        <div class="permission-row">
                            <span class="permission-label"><?php esc_html_e('Usage terms', 'encypher-provenance'); ?></span>
                            <span class="detail-value"><?php echo esc_html($encypher_rights['usage_terms']); ?></span>
                        </div>
                        <?php endif; ?>

                        <?php if ($encypher_rights['copyright_holder']): ?>
                        <div class="permission-row">
                            <span class="permission-label"><?php esc_html_e('Listed rights holder', 'encypher-provenance'); ?></span>
                            <span class="detail-value"><?php echo esc_html($encypher_rights['copyright_holder']); ?></span>
                        </div>
                        <?php endif; ?>

                        <?php if ($encypher_rights['recorded_terms_url']): ?>
                        <?php // The signer wrote this URL. It is shown as text
                              // with its domain named, never as a link. ?>
                        <?php $encypher_terms_url = Encypher_Verification_Normalizer::display_url((string) $encypher_rights['recorded_terms_url']); ?>
                        <div class="permission-row">
                            <span class="permission-label"><?php esc_html_e('Recorded terms link', 'encypher-provenance'); ?></span>
                            <span class="detail-value" data-encypher-rights-url="text"><?php echo esc_html($encypher_terms_url['text']); ?><?php if ('' !== $encypher_terms_url['host']): ?> <span class="detail-domain"><?php
                            /* translators: %s: domain of the recorded reference URL. */
                            echo esc_html(sprintf(__('domain: %s', 'encypher-provenance'), $encypher_terms_url['host']));
                            ?></span><?php else: ?> <span class="detail-domain"><?php
                            esc_html_e('not a web address', 'encypher-provenance');
                            ?></span><?php endif; ?></span>
                        </div>
                        <?php endif; ?>

                        <?php if ($encypher_rights['recorded_rights_url'] && $encypher_rights['recorded_rights_url'] !== $encypher_rights['recorded_terms_url']): ?>
                        <?php $encypher_reference_url = Encypher_Verification_Normalizer::display_url((string) $encypher_rights['recorded_rights_url']); ?>
                        <div class="permission-row">
                            <span class="permission-label"><?php esc_html_e('Recorded rights reference', 'encypher-provenance'); ?></span>
                            <span class="detail-value" data-encypher-rights-url="text"><?php echo esc_html($encypher_reference_url['text']); ?><?php if ('' !== $encypher_reference_url['host']): ?> <span class="detail-domain"><?php
                            /* translators: %s: domain of the recorded reference URL. */
                            echo esc_html(sprintf(__('domain: %s', 'encypher-provenance'), $encypher_reference_url['host']));
                            ?></span><?php else: ?> <span class="detail-domain"><?php
                            esc_html_e('not a web address', 'encypher-provenance');
                            ?></span><?php endif; ?></span>
                        </div>
                        <?php endif; ?>

                        <?php
                        $encypher_perm_items = [
                            __('AI training', 'encypher-provenance') => $encypher_rights['ai_training'],
                            __('AI inference', 'encypher-provenance') => $encypher_rights['ai_inference'],
                            __('Data mining', 'encypher-provenance') => $encypher_rights['data_mining'],
                        ];
                        foreach ($encypher_perm_items as $encypher_label => $encypher_value):
                            if ($encypher_value === null) continue;
                            if ('license_required' === $encypher_value) {
                                $encypher_css_class = 'perm-unknown';
                                $encypher_permission_label = __('License required', 'encypher-provenance');
                            } elseif (true === $encypher_value || 'permitted' === $encypher_value) {
                                $encypher_css_class = 'perm-allowed';
                                $encypher_permission_label = __('Allowed', 'encypher-provenance');
                            } elseif (false === $encypher_value || 'prohibited' === $encypher_value) {
                                $encypher_css_class = 'perm-prohibited';
                                $encypher_permission_label = __('Not allowed', 'encypher-provenance');
                            } else {
                                $encypher_css_class = 'perm-unknown';
                                $encypher_permission_label = __('Not specified', 'encypher-provenance');
                            }
                        ?>
                        <div class="permission-row">
                            <span class="permission-label"><?php echo esc_html($encypher_label); ?></span>
                            <span class="permission-value <?php echo esc_attr($encypher_css_class); ?>"><?php echo esc_html($encypher_permission_label); ?></span>
                        </div>
                        <?php endforeach; ?>

                        <?php if ($encypher_rights['license_required']): ?>
                        <h3 class="rights-subtitle"><?php esc_html_e('Licensing inquiry', 'encypher-provenance'); ?></h3>
                        <p class="rights-note rights-note--inquiry">
                            <?php esc_html_e('A license is required for at least one use. Ask the publisher whether permission is available today; sending an inquiry does not grant permission.', 'encypher-provenance'); ?>
                        </p>
                        <?php if ($encypher_rights['inquiry_email']): ?>
                        <div class="permission-row">
                            <span class="permission-label"><?php esc_html_e('Licensing contact', 'encypher-provenance'); ?></span>
                            <span class="detail-value"><?php echo esc_html($encypher_rights['inquiry_email']); ?></span>
                        </div>
                        <?php if ($encypher_rights['inquiry_contact_is_recorded']): ?>
                        <p class="rights-note rights-note--contact-source">
                            <?php esc_html_e('This contact address was recorded with this version and may have changed.', 'encypher-provenance'); ?>
                        </p>
                        <?php endif; ?>
                        <a class="licensing-action" href="<?php echo esc_url('mailto:' . str_replace('%40', '@', rawurlencode($encypher_rights['inquiry_email']))); ?>"><?php esc_html_e('Ask about current licensing', 'encypher-provenance'); ?></a>
                        <?php else: ?>
                        <p class="rights-note rights-note--unavailable">
                            <?php esc_html_e('No public licensing contact is provided in this record. Contact the publisher through its published contact details.', 'encypher-provenance'); ?>
                        </p>
                        <?php endif; ?>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($encypher_details) || !empty($encypher_checks) || !empty($encypher_chain)): ?>
                    <details class="disclosure verification-checks"
                             data-encypher-section="verification-details"
                             data-encypher-signer-trust="<?php echo esc_attr($encypher_signer['signer_trust']); ?>"
                             <?php if (null !== $encypher_signer['actor_trust_status']): ?>data-encypher-actor-trust="<?php echo esc_attr($encypher_signer['actor_trust_status']); ?>"<?php endif; ?>>
                        <summary><?php esc_html_e('Verification details', 'encypher-provenance'); ?></summary>
                        <div class="disclosure-body">
                            <?php if (!empty($encypher_details)): ?>
                            <div class="detail-grid">
                                <?php foreach ($encypher_details as $encypher_label => $encypher_value): ?>
                                <div class="detail-label"><?php echo esc_html($encypher_label); ?></div>
                                <div class="detail-value"><?php echo esc_html($encypher_value); ?></div>
                                <?php endforeach; ?>
                            </div>
                            <?php endif; ?>

                            <?php if (!empty($encypher_checks)): ?>
                            <h3><?php esc_html_e('Checks', 'encypher-provenance'); ?></h3>
                            <div class="detail-grid">
                                <?php foreach ($encypher_checks as $encypher_label => $encypher_value): ?>
                                <?php if ('limitation' === $encypher_label) continue; ?>
                                <div class="detail-label"><?php echo esc_html($encypher_label); ?></div>
                                <div class="detail-value"><?php echo esc_html($encypher_value); ?></div>
                                <?php endforeach; ?>
                            </div>
                            <?php if (!empty($encypher_checks['limitation'])): ?>
                            <p class="check-limit"><?php echo esc_html($encypher_checks['limitation']); ?></p>
                            <?php endif; ?>
                            <?php endif; ?>

                            <?php if (!empty($encypher_chain)): ?>
                            <h3><?php esc_html_e('History', 'encypher-provenance'); ?></h3>
                            <ul class="chain-list">
                                <?php foreach ($encypher_chain as $encypher_entry): ?>
                                <li class="chain-item <?php echo esc_attr($encypher_entry['type']); ?>">
                                    <div class="chain-connector"></div>
                                    <div class="chain-node"></div>
                                    <div>
                                        <div class="chain-title"><?php echo esc_html($encypher_entry['title']); ?></div>
                                        <div class="chain-meta">
                                            <?php if ($encypher_entry['signer']): ?>
                                                <?php echo esc_html($encypher_entry['signer']); ?> -
                                            <?php endif; ?>
                                            <?php echo esc_html($encypher_entry['action']); ?>
                                        </div>
                                    </div>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                            <?php endif; ?>
                        </div>
                    </details>
                    <?php endif; ?>

                    <?php if (!empty($encypher_package['technical_json']) || $encypher_technical_json || $encypher_manifest_available): ?>
                    <details class="disclosure technical-details" data-encypher-section="technical-details">
                        <summary><?php esc_html_e('Technical details', 'encypher-provenance'); ?></summary>
                        <div class="disclosure-body">
                            <?php if (!empty($encypher_package['technical_json'])): ?>
                            <h3><?php esc_html_e('Signed editorial data', 'encypher-provenance'); ?></h3>
                            <pre class="raw-json-block"><?php echo esc_html($encypher_package['technical_json']); ?></pre>
                            <?php endif; ?>
                            <?php if ($encypher_technical_json): ?>
                            <h3><?php esc_html_e('Verification evidence', 'encypher-provenance'); ?></h3>
                            <pre class="raw-json-block"><?php echo esc_html($encypher_technical_json); ?></pre>
                            <?php endif; ?>
                            <?php if ($encypher_manifest_available): ?>
                            <details class="disclosure manifest-disclosure"
                                     data-encypher-section="full-c2pa-manifest"
                                     data-encypher-verify-url="<?php echo esc_url($encypher_manifest_verify_url); ?>"
                                     data-encypher-post-id="<?php echo esc_attr((string) $encypher_manifest_post_id); ?>"
                                     data-encypher-instance-id="<?php echo esc_attr((string) ($encypher_signer['instance_id'] ?? '')); ?>"
                                     <?php if ('' !== $encypher_manifest_nonce): ?>data-encypher-nonce="<?php echo esc_attr($encypher_manifest_nonce); ?>"<?php endif; ?>>
                                <summary><?php esc_html_e('Full C2PA manifest', 'encypher-provenance'); ?></summary>
                                <div class="disclosure-body">
                                    <p class="manifest-note manifest-loading" hidden><?php esc_html_e('Loading the manifest.', 'encypher-provenance'); ?></p>
                                    <p class="manifest-note manifest-error" hidden>
                                        <?php esc_html_e('The manifest could not be loaded right now.', 'encypher-provenance'); ?>
                                        <button type="button" class="manifest-retry"><?php esc_html_e('Try again', 'encypher-provenance'); ?></button>
                                    </p>
                                    <p class="manifest-note manifest-truncated" hidden><?php esc_html_e('This manifest is long, so only its first part is shown here. Download the file for all of it.', 'encypher-provenance'); ?></p>
                                    <pre class="raw-json-block manifest-json" hidden></pre>
                                    <p class="manifest-actions" hidden>
                                        <a class="manifest-download" href="#"><?php esc_html_e('Download manifest (JSON)', 'encypher-provenance'); ?></a>
                                    </p>
                                </div>
                            </details>
                            <?php endif; ?>
                        </div>
                    </details>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <?php
        // The report is a reader surface, so it follows the same attribution
        // choice as the dialog. Without the current white-label grant the
        // choice does not apply and the line stays.
        $encypher_reader_view = \EncypherProvenance\Frontend::reader_view(
            \EncypherProvenance\Frontend::settings()
        );
        ?>
        <?php if (! empty($encypher_reader_view['show_powered_by'])) : ?>
        <div class="footer">
            <p><?php esc_html_e('Powered by', 'encypher-provenance'); ?> <a href="https://encypher.com" target="_blank" rel="noopener noreferrer">Encypher</a></p>
        </div>
        <?php endif; ?>
    </div>
    <?php if ($encypher_manifest_available): ?>
    <?php
    // This standalone report has no theme footer. An isolated core queue
    // prints only its disclosure script, even for repeated gallery reports.
    $encypher_report_scripts = new \WP_Scripts();
    $encypher_report_scripts->add(
        'encypher-report-manifest',
        ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/report-manifest.js',
        [],
        ENCYPHER_PROVENANCE_VERSION
    );
    $encypher_report_scripts->add_data('encypher-report-manifest', 'strategy', 'defer');
    $encypher_report_scripts->enqueue('encypher-report-manifest');
    $encypher_report_scripts->do_items(['encypher-report-manifest']);
    ?>
    <?php endif; ?>
</body>
</html>

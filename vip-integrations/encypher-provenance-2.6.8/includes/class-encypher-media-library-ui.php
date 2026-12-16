<?php
/**
 * Canonical Media Library provenance and signing experience.
 *
 * One AttachmentStatus projection drives list, attachment-detail, and modal
 * state. The UI keeps source provenance separate from this site's signing,
 * exposes immutable applied-rights evidence, and provides explicit sign or
 * delivery-retry actions. Merely viewing media never starts a scan or signing
 * job.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/class-encypher-api-url-guard.php';
require_once __DIR__ . '/class-encypher-signing-status.php';
require_once __DIR__ . '/class-encypher-attachment-status.php';
require_once __DIR__ . '/class-encypher-reader-verdict.php';
require_once __DIR__ . '/class-encypher-verification-normalizer.php';
require_once __DIR__ . '/class-encypher-capabilities.php';
require_once __DIR__ . '/class-encypher-provenance-error-log.php';
require_once __DIR__ . '/class-encypher-environment-guard.php';
require_once __DIR__ . '/class-encypher-media-block-extractor.php';

class MediaLibraryUi
{
    private const BATCH_OPTION_PREFIX = 'encypher_media_batch_';
    private const BATCH_META = '_encypher_media_batch_state';
    public const BATCH_RETENTION_SECONDS = 7 * 86400;
    private const USAGE_RESULT_LIMIT = 20;
    private const USAGE_POST_ID_WINDOW = 500;
    /**
     * Register media-library display hooks.
     */
    public function register_hooks(): void
    {
        // Attachment details panel: provenance indicator + per-asset license.
        add_filter('attachment_fields_to_edit', [$this, 'add_attachment_field'], 10, 2);
        add_filter('attachment_fields_to_save', [$this, 'save_attachment_rights'], 10, 2);
        add_filter('wp_prepare_attachment_for_js', [$this, 'add_attachment_status_to_js'], 10, 3);

        // Media list table column.
        add_filter('manage_media_columns', [$this, 'add_media_column']);
        add_action('manage_media_custom_column', [$this, 'render_media_column'], 10, 2);

        // Media list provenance filter (upload.php list mode).
        add_action('restrict_manage_posts', [$this, 'render_media_provenance_filter'], 10, 2);
        add_action('pre_get_posts', [$this, 'filter_media_by_provenance']);

        // Standalone media signing: row action + native bulk action.
        add_filter('media_row_actions', [$this, 'add_media_row_action'], 10, 2);
        add_filter('bulk_actions-upload', [$this, 'add_media_bulk_action']);
        add_filter('handle_bulk_actions-upload', [$this, 'handle_media_bulk_action'], 10, 3);
        add_action('admin_post_encypher_sign_attachment', [$this, 'handle_single_attachment_sign']);
        add_action('admin_notices', [$this, 'render_media_sign_notice']);

        // Per-asset license selector assets on media screens.
        add_action('admin_enqueue_scripts', [$this, 'enqueue_media_rights_assets']);
        add_action('wp_ajax_encypher_media_usage', [$this, 'handle_media_usage']);
        add_action('encypher_cleanup_media_batch', [self::class, 'cleanup_batch']);
    }

    /**
     * Add an "Encypher status" column to the media list table.
     *
     * @param array $columns Existing columns.
     *
     * @return array Columns with the indicator column appended.
     */
    public function add_media_column(array $columns): array
    {
        $columns['encypher_c2pa'] = __('Encypher status', 'encypher-provenance');

        return $columns;
    }
    /**
     * Render the "Encypher status" column cell for an attachment.
     *
     * @param string $column_name   Current column key.
     * @param int    $attachment_id Attachment post ID.
     */
    public function render_media_column(string $column_name, int $attachment_id): void
    {
        if ('encypher_c2pa' !== $column_name) {
            return;
        }

        $projection = AttachmentStatus::resolve($attachment_id);
        $html = $this->column_badge_html($attachment_id, $projection);
        if (in_array((string) ($projection['display_state'] ?? ''), ['source_c2pa', 'signed_by_you'], true)) {
            $edit_url = get_edit_post_link($attachment_id);
            if (is_string($edit_url) && '' !== $edit_url) {
                $html .= '<br /><a class="encypher-c2pa-source__details-link" href="' . esc_url($edit_url) . '">'
                    . esc_html__('Open attachment details', 'encypher-provenance') . '</a>';
            }
        }
        echo wp_kses($html, self::indicator_allowed_html());
    }

    /**
     * Add the canonical status plus editable local credit and source fields.
     *
     * @param array    $form_fields Existing attachment fields.
     * @param \WP_Post $post        Attachment post object.
     *
     * @return array Fields with status, local declarations, and policy controls.
     */
    public function add_attachment_field(array $form_fields, \WP_Post $post): array
    {
        // Every attachment gets one plain state for the current file. Original
        // file evidence remains separately scoped below when it exists.
        $form_fields['encypher_source_c2pa'] = [
            'label' => __('This file', 'encypher-provenance'),
            'input' => 'html',
            'html'  => $this->get_indicator_html($post->ID),
        ];
        if (current_user_can('edit_post', $post->ID)) {
            $form_fields['encypher_credit_line'] = [
                'label' => __('Credit line', 'encypher-provenance'),
                'input' => 'text',
                'value' => (string) get_post_meta($post->ID, '_encypher_credit_line', true),
                'helps' => __('Credit declared by this site for this attachment. Saving changes only this attachment and does not alter the original-file record.', 'encypher-provenance'),
            ];
            $form_fields['encypher_source'] = [
                'label' => __('Source', 'encypher-provenance'),
                'input' => 'text',
                'value' => (string) get_post_meta($post->ID, '_encypher_source', true),
                'helps' => __('Source declared by this site for this attachment. Saving changes only this attachment and does not alter the original-file record.', 'encypher-provenance'),
            ];
        }
        $source_review = $this->source_review_field_html($post->ID);
        if ('' !== $source_review) {
            $form_fields['encypher_source_review'] = [
                'label' => __('Original file credit and source', 'encypher-provenance'),
                'input' => 'html',
                'html'  => $source_review,
            ];
        }

        // Attachment policy is available for every signable asset. It is an
        // additional veto only; the site-wide policy remains authoritative.
        if (class_exists(Rest::class)) {
            $mime = (string) get_post_mime_type($post->ID);
            if (Rest::is_signable_media_mime($mime)) {
                // Usage rights on this exact asset are a separate scope from
                // text segmentation. They are standard connected-account
                // functionality and are not gated by segment_rights.
                $form_fields['encypher_rights'] = [
                    'label' => __('Usage rights', 'encypher-provenance'),
                    'input' => 'html',
                    'html'  => $this->license_field_html($post->ID),
                ];

                $form_fields['encypher_auto_sign'] = [
                    'label' => __('Automatic signing', 'encypher-provenance'),
                    'input' => 'html',
                    'html'  => $this->auto_sign_field_html($post->ID),
                ];
            }
        }

        if (
            current_user_can('read_post', $post->ID)
            || current_user_can('edit_post', $post->ID)
        ) {
            $form_fields['encypher_usage'] = [
                'label' => __('Placement scope', 'encypher-provenance'),
                'input' => 'html',
                'html'  => $this->usage_field_html($post->ID),
            ];
        }

        return $form_fields;
    }

    /**
     * Add the read-only canonical projection to authorized media-modal records.
     *
     * @param array<string,mixed> $response   Prepared attachment record.
     * @param \WP_Post            $attachment Attachment post.
     * @param mixed                 $meta       Prepared attachment meta.
     * @return array<string,mixed>
     */
    // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- wp_prepare_attachment_for_js supplies the third argument; this authorized projection reads canonical attachment status instead of prepared image metadata.
    public function add_attachment_status_to_js(array $response, \WP_Post $attachment, $meta = null): array
    {
        $attachment_id = (int) $attachment->ID;
        if ($attachment_id > 0 && current_user_can('edit_post', $attachment_id)) {
            $response['encypher_status'] = AttachmentStatus::resolve($attachment_id, false);
        }

        return $response;
    }

    /**
     * Build the indicator markup for an attachment.
     *
     * Ordering matters when an asset carries both this site's signed record
     * and the signed record found in the original file. Each fact is scoped to
     * its record so an original-file check result cannot read as a verdict on
     * this site's separate signature.
     *
     * @param int $attachment_id Attachment post ID.
     *
     * @return string Indicator HTML.
     */
    private function get_indicator_html(int $attachment_id): string
    {
        $projection = AttachmentStatus::resolve($attachment_id);
        $state = (string) ($projection['display_state'] ?? 'unscanned');
        $badge = $this->column_badge_html($attachment_id, $projection);
        $timeline = $this->timeline_html(is_array($projection['timeline'] ?? null) ? $projection['timeline'] : []);

        if ('signed_by_you' === $state) {
            $signed_at_raw = (string) get_post_meta($attachment_id, '_encypher_signed_at', true);
            $signed_at = '' !== $signed_at_raw
                ? \Encypher_Verification_Normalizer::format_date($signed_at_raw)
                : null;
            $detail = '<br /><strong>' . esc_html__('Signed by this site', 'encypher-provenance') . '</strong>';
            $detail .= '<br />' . esc_html__('A signed record captures this file and the information declared for it. This screen has not checked the signature.', 'encypher-provenance');
            if (null !== $signed_at) {
                /* translators: %s: formatted date when this site signed the file. */
                $detail .= '<br />' . sprintf(esc_html__('Signed: %s', 'encypher-provenance'), esc_html($signed_at));
            }
            $detail .= '<br />' . $this->inspect_link();
            $detail .= $this->source_manifest_detail($attachment_id, $timeline);
            return $badge . '<span class="encypher-c2pa-source__detail">' . $detail . '</span>';
        }

        $has_source_manifest = ! empty($projection['source']['detected']);
        if ('source_c2pa' === $state) {
            $detail = $this->source_manifest_detail($attachment_id, $timeline);
            if ('' === $detail) {
                $detail = '<br />' . $this->inspect_link() . $timeline;
            }
            return $badge . '<span class="encypher-c2pa-source__detail">' . $detail . '</span>';
        }

        if (in_array($state, ['changed', 'delivery_pending', 'delivery_failed', 'needs_attention', 'source_unavailable'], true)) {
            $error = is_array($projection['error'] ?? null) ? (string) ($projection['error']['message'] ?? '') : '';
            $action = is_array($projection['next_action'] ?? null) ? (string) ($projection['next_action']['label'] ?? '') : '';
            $retry = ! empty($projection['actions']['can_retry_delivery'])
                ? '<br /><button type="button" class="button-link" data-encypher-purge-retry="1" data-attachment-id="' . esc_attr((string) $attachment_id) . '">'
                    . esc_html__('Retry public delivery', 'encypher-provenance') . '</button>'
                : '';
            $source = $has_source_manifest ? $this->source_manifest_detail($attachment_id, $timeline) : '';
            return $badge . '<span class="encypher-c2pa-source__detail">'
                . ('' !== $error ? '<br />' . esc_html($error) : '')
                . ('' !== $action ? '<br /><span class="encypher-media-next-action">' . esc_html($action) . '</span>' : '')
                . $retry . $source . ('' === $source ? $timeline : '') . '</span>';
        }

        return $badge . $timeline;
    }

    /**
     * Facts about the signed record the original file arrived with.
     *
     * Every check sentence here is scoped to the original file. It is not a
     * verdict on a separate signature added by this site.
     *
     * @param string $history Secondary history markup, placed before diagnostics.
     */
    private function source_manifest_detail(int $attachment_id, string $history = ''): string
    {
        if ('' === (string) get_post_meta($attachment_id, '_encypher_source_has_c2pa', true)) {
            return '';
        }

        $format = trim((string) get_post_meta($attachment_id, '_encypher_source_c2pa_format', true));
        $valid = self::source_valid_value(get_post_meta($attachment_id, '_encypher_source_c2pa_valid', true));
        $source_current = self::source_evidence_is_current(
            AttachmentStatus::resolve($attachment_id, false)
        );
        $signer = trim((string) get_post_meta($attachment_id, '_encypher_source_c2pa_signer', true));
        $instance_id = trim((string) get_post_meta($attachment_id, '_encypher_source_c2pa_instance_id', true));
        $source_hash = trim((string) get_post_meta($attachment_id, '_encypher_source_file_hash', true));
        $check_method = trim((string) get_post_meta($attachment_id, '_encypher_source_c2pa_method', true));
        $summary = $this->decode_meta_array($attachment_id, '_encypher_source_c2pa_summary');
        $rights = $valid ? $this->decode_meta_array($attachment_id, '_encypher_source_c2pa_rights') : [];
        $details = $this->decode_meta_array($attachment_id, '_encypher_source_c2pa_details');

        $lines = [];
        foreach (self::source_fact_values($summary, 'credit_lines', 'credit_line') as $credit) {
            $lines[] = sprintf(
                $valid
                    /* translators: %s: credit line recorded in the original file. */
                    ? esc_html__('Credit line: %s', 'encypher-provenance')
                    /* translators: %s: credit line claimed by the unverified original-file record. */
                    : esc_html__('Claimed credit line: %s', 'encypher-provenance'),
                esc_html($credit)
            );
        }
        foreach (self::source_fact_values($summary, 'sources', 'source') as $source) {
            $lines[] = sprintf(
                $valid
                    /* translators: %s: source recorded in the original file. */
                    ? esc_html__('Source: %s', 'encypher-provenance')
                    /* translators: %s: source claimed by the unverified original-file record. */
                    : esc_html__('Claimed source: %s', 'encypher-provenance'),
                esc_html($source)
            );
        }
        if ([] === $lines) {
            $lines[] = esc_html__('No credit or source value was found in the original-file record.', 'encypher-provenance');
        }
        foreach ($this->source_rights_lines($rights, ! $source_current) as $rights_line) {
            $lines[] = esc_html($rights_line);
        }
        if (! empty($rights)) {
            $lines[] = '<strong>' . (
                $source_current
                    ? esc_html__('These rights came from the current original-file record and are preserved when this site signs the file.', 'encypher-provenance')
                    : esc_html__('These are last-known rights from the recorded original-file identity. They are history only and do not describe the current file.', 'encypher-provenance')
            ) . '</strong>';
        }

        $technical_lines = [];
        if (! empty($summary['statement'])) {
            $technical_lines[] = '<strong>' . esc_html((string) $summary['statement']) . '</strong>';
        }
        if (! empty($summary['software_agent'])) {
            $technical_lines[] = sprintf(
                /* translators: %s: software used to create the original file. */
                esc_html__('Created with: %s', 'encypher-provenance'),
                esc_html((string) $summary['software_agent'])
            );
        }
        if ('' !== $signer) {
            $technical_lines[] = sprintf(
                $valid
                    /* translators: %s: signer identified by the original-file record. */
                    ? esc_html__('Original-file signer: %s', 'encypher-provenance')
                    /* translators: %s: signer claimed by the unverified original-file record. */
                    : esc_html__('Claimed signer: %s', 'encypher-provenance'),
                esc_html($signer)
            );
        }
        if (! empty($summary['source_type'])) {
            $technical_lines[] = sprintf(
                /* translators: %s: source type recorded in the original file. */
                esc_html__('Source type: %s', 'encypher-provenance'),
                esc_html((string) $summary['source_type'])
            );
        }
        if (! empty($summary['signed_at'])) {
            $signed_at = \Encypher_Verification_Normalizer::format_date((string) $summary['signed_at']);
            if (null !== $signed_at) {
                $technical_lines[] = sprintf(
                    /* translators: %s: formatted date when the original file was signed. */
                    esc_html__('Original file signed: %s', 'encypher-provenance'),
                    esc_html($signed_at)
                );
            }
        }
        if ('' !== $format) {
            /* translators: %s: original-file format. */
            $technical_lines[] = sprintf(esc_html__('Format: %s', 'encypher-provenance'), esc_html($format));
        }
        if ('' !== $instance_id) {
            $technical_lines[] = sprintf(
                /* translators: %s: original-file instance identifier wrapped in code tags. */
                esc_html__('Original instance: %s', 'encypher-provenance'),
                '<code>' . esc_html($instance_id) . '</code>'
            );
        }
        if ('' !== $source_hash) {
            $technical_lines[] = sprintf(
                /* translators: %s: original-file hash wrapped in code tags. */
                esc_html__('Original file digest: %s', 'encypher-provenance'),
                '<code>' . esc_html($source_hash) . '</code>'
            );
        }
        if ('' !== $check_method) {
            $technical_lines[] = sprintf(
                /* translators: %s: verification method identifier wrapped in code tags. */
                esc_html__('Check method: %s', 'encypher-provenance'),
                '<code>' . esc_html($check_method) . '</code>'
            );
        }

        $full_json = '';
        if (Capabilities::allows(Capabilities::MANIFEST_VIEWER)) {
            $full = array_filter([
                'summary' => $summary,
                'details' => $details,
                'rights' => $rights,
            ], static fn(array $value): bool => [] !== $value);
            $encoded = wp_json_encode($full, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if (! empty($full) && is_string($encoded) && '' !== $encoded) {
                $full_json = '<pre>' . esc_html($encoded) . '</pre>';
            }
        }
        $technical = '';
        if ([] !== $technical_lines || '' !== $full_json) {
            $technical = '<details class="encypher-c2pa-source__technical"><summary>'
                . esc_html__('Technical details', 'encypher-provenance')
                . '</summary>'
                . ([] !== $technical_lines ? '<p>' . implode('<br />', $technical_lines) . '</p>' : '')
                . $full_json
                . '</details>';
        }

        if ($valid && $source_current) {
            $state = esc_html__("The original file's signature and link to this file were verified. The signer was not checked against a trust list.", 'encypher-provenance');
            $summary_label = esc_html__('Original signed record', 'encypher-provenance');
        } elseif ($valid) {
            $state = esc_html__('Last-known original-file evidence: the signature and asset binding were verified for the recorded file identity. The current file identity is changed or unknown, so the values below are history only. The signer was not checked against a trust list.', 'encypher-provenance');
            $summary_label = esc_html__('Last-known original signed record', 'encypher-provenance');
        } else {
            $state = esc_html__("The original file's signed record could not be verified. Treat the values below as claims, not verified facts.", 'encypher-provenance');
            $summary_label = esc_html__('Original signed record', 'encypher-provenance');
        }
        return '<p>' . $state . '</p><details class="encypher-original-record"><summary>'
            . $summary_label
            . '</summary><p>' . implode('<br />', $lines) . '</p>' . $technical . '</details>' . $history;
    }

    /**
     * Render a compact history that keeps imported provenance separate from the
     * site's later signature and public delivery.
     *
     * @param list<array{event:string,at:string,state:string}> $events
     */
    private function timeline_html(array $events): string
    {
        if (empty($events)) {
            return '';
        }
        $labels = [
            'source_scanned' => __('Original file scanned', 'encypher-provenance'),
            'source_provenance_recorded' => __('Original-file signed record stored', 'encypher-provenance'),
            'signing_queued' => __('Site signing queued', 'encypher-provenance'),
            'signed_by_site' => __('Signed by this site', 'encypher-provenance'),
            'public_delivery' => __('Public delivery checked', 'encypher-provenance'),
        ];
        $state_labels = [
            'detected' => __('Record found', 'encypher-provenance'),
            'absent' => __('No record found', 'encypher-provenance'),
            'recorded' => __('Record stored', 'encypher-provenance'),
            'queued' => __('Queued', 'encypher-provenance'),
            'signing' => __('Signing', 'encypher-provenance'),
            'retrying' => __('Retry scheduled', 'encypher-provenance'),
            'signed' => __('Signed', 'encypher-provenance'),
            'purge_accepted' => __('Public delivery ready', 'encypher-provenance'),
            'purge_failed' => __('Public delivery failed', 'encypher-provenance'),
            'signed_local_pending_purge' => __('Waiting for public delivery', 'encypher-provenance'),
        ];
        $items = '';
        foreach ($events as $event) {
            if (! is_array($event) || ! isset($labels[(string) ($event['event'] ?? '')])) {
                continue;
            }
            $label = $labels[(string) $event['event']];
            $at = trim((string) ($event['at'] ?? ''));
            $state = trim((string) ($event['state'] ?? ''));
            $state_label = $state_labels[$state] ?? '';
            $items .= '<li><strong>' . esc_html($label) . '</strong>'
                . ('' !== $at ? ': ' . esc_html($at) : '')
                . ('' !== $state_label ? ' (' . esc_html($state_label) . ')' : '')
                . '</li>';
        }
        if ('' === $items) {
            return '';
        }
        return '<details class="encypher-media-timeline"><summary>'
            . esc_html__('Media history', 'encypher-provenance')
            . '</summary><ol>' . $items . '</ol></details>';
    }

    /**
     * Compact single-badge state for the media list column.
     *
     * A site signature and a check result answer different questions. Nothing
     * on this screen performs a fresh signature check, so the badge qualifies
     * this site's signature as not checked here.
     *
     * A valid original-file record carries a stored signature and asset-binding
     * result from the authoritative source check. The badge reports that result
     * without claiming that a trust list accepted the signer.
     */
    private function column_badge_html(int $attachment_id, ?array $projection = null): string
    {
        $projection = $projection ?? AttachmentStatus::resolve($attachment_id);
        $display_state = (string) ($projection['display_state'] ?? 'unscanned');
        $state = (string) ($projection['state'] ?? 'unscanned');
        $verdict = 'unavailable';
        $trust = 'unknown';
        $chip = '';
        $loading = false;
        $class = 'none';
        $label = __('File not checked yet', 'encypher-provenance');
        $tooltip = '';

        switch ($state) {
            case 'queued':
            case 'signing':
            case 'retrying':
                $class = $state;
                $label = __('Waiting for signing', 'encypher-provenance');
                $loading = true;
                $verdict = 'checking';
                break;
            case 'changed':
                $class = 'changed';
                $label = __('File changed since its last check', 'encypher-provenance');
                $tooltip = __('The current file no longer matches the recorded file identity.', 'encypher-provenance');
                $verdict = 'changed';
                $trust = 'untrusted';
                break;
            case 'delivery_pending':
                $class = 'delivery-pending';
                $label = __('Signed file still being delivered', 'encypher-provenance');
                $tooltip = __('This site has a signed file, but public delivery has not finished.', 'encypher-provenance');
                break;
            case 'delivery_failed':
                $class = 'delivery-failed';
                $label = __('Signed file could not be delivered', 'encypher-provenance');
                $tooltip = self::last_sign_error_message($attachment_id, $projection);
                break;
            case 'failed':
                $class = 'attention';
                $label = __('File signing failed', 'encypher-provenance');
                $tooltip = self::last_sign_error_message($attachment_id, $projection);
                break;
            case 'expired':
            case 'abandoned':
                $class = 'attention';
                $label = __('Signing did not finish', 'encypher-provenance');
                $tooltip = self::last_sign_error_message($attachment_id, $projection);
                break;
            case 'signed':
                $class = 'signed';
                $label = __('Signed record available', 'encypher-provenance');
                $tooltip = __('This site signed the file. This screen has not checked that signature.', 'encypher-provenance');
                $verdict = 'signed_unchecked';
                $chip = __('not checked here', 'encypher-provenance');
                break;
            case 'source_verified':
                $class = 'verified';
                $label = __('Original file signed record verified', 'encypher-provenance');
                $tooltip = __('The original file signature and asset binding verified. Its signer was not checked against a trust list.', 'encypher-provenance');
                $verdict = 'valid_untrusted';
                $chip = __('signer not checked', 'encypher-provenance');
                break;
            case 'source_untrusted':
                $class = 'detected';
                $label = __('Original file could not be verified', 'encypher-provenance');
                $tooltip = __('The original file carried a signed record, but its signature or asset binding could not be verified.', 'encypher-provenance');
                $verdict = 'changed';
                $trust = 'untrusted';
                $chip = __('not verified', 'encypher-provenance');
                break;
            case 'source_unavailable':
            case 'unavailable':
                $class = 'unavailable';
                $label = __('File check unavailable', 'encypher-provenance');
                $tooltip = __('WordPress could not check the original file.', 'encypher-provenance');
                break;
            case 'scanned_clean':
                $class = 'clean';
                $label = __('No existing signed record found', 'encypher-provenance');
                $verdict = 'not_present';
                break;
        }

        $badge = '<span class="encypher-c2pa-source encypher-c2pa-source--' . esc_attr($class) . '"'
            . ('' !== $tooltip ? ' title="' . esc_attr($tooltip) . '"' : '') . '>'
            . self::status_icon($loading, $state) . ' '
            . '<span data-encypher-media-status-label="1">' . esc_html($label) . '</span></span>';
        $badge .= ' <span class="encypher-c2pa-source__trust encypher-c2pa-source__trust--' . esc_attr($trust) . '"'
            . ' data-encypher-media-trust-label="1" data-encypher-media-trust="' . esc_attr($trust) . '"'
            . ('' === $chip ? ' hidden="hidden"' : '') . '>'
            . ('' !== $chip ? '(' . esc_html($chip) . ')' : '') . '</span>';
        $refresh = ' <button type="button" class="button-link" data-encypher-status-refresh="1"'
            . ' data-attachment-id="' . esc_attr((string) $attachment_id) . '" hidden="hidden">'
            . esc_html__('Refresh status', 'encypher-provenance') . '</button>';
        $history_notice = ' <span class="description" data-encypher-status-history-notice="1" hidden="hidden">'
            . esc_html__('Any earlier status or evidence shown here is last-known history only.', 'encypher-provenance')
            . '</span>';

        return '<span data-encypher-media-status="1" data-attachment-id="' . esc_attr((string) $attachment_id)
            . '" data-state="' . esc_attr((string) ($projection['state'] ?? 'unscanned')) . '"'
            . ' data-status="' . esc_attr($display_state) . '" data-active="' . (! empty($projection['pollable']) ? '1' : '0') . '"'
            . ' data-encypher-verdict="' . esc_attr(ReaderVerdict::is_known_state($verdict) ? $verdict : 'unavailable') . '"'
            . ' data-encypher-media-trust="' . esc_attr($trust) . '">' . $badge . $refresh . $history_notice . '</span>';
    }
    private static function last_sign_error_message(int $attachment_id, ?array $projection = null): string
    {
        $error = ($projection ?? AttachmentStatus::resolve($attachment_id))['error'] ?? null;
        return is_array($error) ? (string) ($error['message'] ?? '') : '';
    }



    /**
     * "Inspect in Encypher dashboard" link (new tab, no referrer leak).
     */
    private function inspect_link(): string
    {
        return '<a class="encypher-c2pa-inspect" href="' . esc_url('https://dashboard.encypher.com/inspect')
            . '" target="_blank" rel="noopener noreferrer">'
            . esc_html__('Inspect in Encypher dashboard', 'encypher-provenance') . '</a>';
    }

    /** Whether a source-validation value is the exact stored true value. */
    private static function source_valid_value($value): bool
    {
        return true === $value || 1 === $value || '1' === $value;
    }

    /**
     * Whether the canonical projection binds the verified source record to the
     * current attachment bytes and allows it to govern current presentation.
     *
     * @param array<string,mixed> $status
     */
    private static function source_evidence_is_current(array $status): bool
    {
        $source = isset($status['source']) && is_array($status['source']) ? $status['source'] : [];
        return true === ($source['detected'] ?? false)
            && true === ($source['valid'] ?? false)
            && true === ($status['eligible'] ?? false)
            && 'matches_recorded_identity' === (string) ($status['current_file_identity'] ?? '')
            && (! isset($source['unavailable']) || ! is_array($source['unavailable']) || [] === $source['unavailable']);
    }

    /**
     * Read one canonical source fact from a verifier summary.
     *
     * @param array<string,mixed> $summary
     * @return list<string>
     */
    private static function source_fact_values(array $summary, string $plural_key, string $single_key): array
    {
        $raw = isset($summary[$plural_key]) && is_array($summary[$plural_key])
            ? $summary[$plural_key]
            : (isset($summary[$single_key]) ? [$summary[$single_key]] : []);
        $values = [];
        foreach ($raw as $value) {
            if (! is_string($value)) {
                continue;
            }
            $value = trim($value);
            if ('' !== $value && ! in_array($value, $values, true)) {
                $values[] = $value;
            }
        }
        return $values;
    }

    /**
     * Attribution facts safe to copy into local attachment declarations.
     *
     * A valid flag alone is insufficient. The status must retain a source
     * digest and instance, and must not report changed or failed identity.
     *
     * @return array{credit_line?:string,source?:string}
     */
    private function source_suggestions(int $attachment_id): array
    {
        if (! self::source_valid_value(get_post_meta($attachment_id, '_encypher_source_c2pa_valid', true))) {
            return [];
        }
        $status = AttachmentStatus::resolve($attachment_id, false);
        $source = isset($status['source']) && is_array($status['source']) ? $status['source'] : [];
        $source_hash = strtolower(trim((string) ($status['source_hash'] ?? '')));
        $instance_id = trim((string) ($source['instance_id'] ?? ''));
        if (
            ! self::source_evidence_is_current($status)
            || 1 !== preg_match('/\Asha256:[0-9a-f]{64}\z/D', $source_hash)
            || '' === $instance_id
        ) {
            return [];
        }

        $summary = isset($source['summary']) && is_array($source['summary']) ? $source['summary'] : [];
        $suggestions = [];
        $credits = self::source_fact_values($summary, 'credit_lines', 'credit_line');
        $sources = self::source_fact_values($summary, 'sources', 'source');
        if (1 === count($credits)) {
            $suggestions['credit_line'] = $credits[0];
        }
        if (1 === count($sources)) {
            $suggestions['source'] = $sources[0];
        }
        return $suggestions;
    }

    /**
     * Media Library review and explicit attribution assistance.
     *
     * The controls copy verified facts into empty local declarations. They do
     * not edit the upstream source record or WordPress author ownership.
     */
    private function source_review_field_html(int $attachment_id): string
    {
        if ('' === (string) get_post_meta($attachment_id, '_encypher_source_has_c2pa', true)) {
            return '';
        }
        $summary = $this->decode_meta_array($attachment_id, '_encypher_source_c2pa_summary');
        $credits = self::source_fact_values($summary, 'credit_lines', 'credit_line');
        $sources = self::source_fact_values($summary, 'sources', 'source');
        if ([] === $credits && [] === $sources) {
            return '';
        }

        $valid = self::source_valid_value(get_post_meta($attachment_id, '_encypher_source_c2pa_valid', true));
        $source_current = self::source_evidence_is_current(
            AttachmentStatus::resolve($attachment_id, false)
        );
        $suggestions = $this->source_suggestions($attachment_id);
        $html = '<div class="encypher-source-review">';
        if (! $valid) {
            $html .= '<p><strong>' . esc_html__('Not verified', 'encypher-provenance') . '</strong><br />'
                . esc_html__('The original file reported these values, but its signed record could not be verified. They cannot be applied as attachment declarations.', 'encypher-provenance')
                . '</p>';
        } elseif (! $source_current) {
            $html .= '<p><strong>' . esc_html__('Last-known original-file values', 'encypher-provenance') . '</strong><br />'
                . esc_html__('These values belong to a recorded file identity. The current file identity is changed or unknown, so they remain history only and cannot be copied automatically.', 'encypher-provenance')
                . '</p>';
        } elseif ([] !== $suggestions) {
            $html .= '<p><strong>' . esc_html__('Verified for this unchanged original file', 'encypher-provenance') . '</strong><br />'
                . esc_html__('The values below came from its verified signed record. Applying one copies it only to this attachment.', 'encypher-provenance')
                . '</p>';
        } else {
            $html .= '<p><strong>' . esc_html__('Copy not available', 'encypher-provenance') . '</strong><br />'
                . esc_html__('The signed record reported these values, but the current file check does not support copying them automatically.', 'encypher-provenance')
                . '</p>';
        }
        $html .= '<dl>';
        foreach ($credits as $credit) {
            $html .= '<div><dt>' . esc_html__('Credit line', 'encypher-provenance') . '</dt><dd>' . esc_html($credit) . '</dd></div>';
        }
        foreach ($sources as $source) {
            $html .= '<div><dt>' . esc_html__('Source', 'encypher-provenance') . '</dt><dd>' . esc_html($source) . '</dd></div>';
        }
        $html .= '</dl>';

        if ([] !== $suggestions && current_user_can('edit_post', $attachment_id)) {
            $targets = [
                'credit_line' => [
                    'field' => 'encypher_apply_credit_line',
                    'meta' => '_encypher_credit_line',
                    'label' => __('Apply credit to this attachment when saved', 'encypher-provenance'),
                ],
                'source' => [
                    'field' => 'encypher_apply_source',
                    'meta' => '_encypher_source',
                    'label' => __('Apply source to this attachment when saved', 'encypher-provenance'),
                ],
            ];
            foreach ($targets as $key => $target) {
                if (! isset($suggestions[$key])) {
                    continue;
                }
                $current = trim((string) get_post_meta($attachment_id, $target['meta'], true));
                if ('' !== $current) {
                    $html .= '<p class="description">' . sprintf(
                        /* translators: 1: attachment field name (Credit line or Source), 2: its existing value. */
                        esc_html__('%1$s is already filled and will not be changed: %2$s', 'encypher-provenance'),
                        esc_html('credit_line' === $key ? __('Credit line', 'encypher-provenance') : __('Source', 'encypher-provenance')),
                        esc_html($current)
                    ) . '</p>';
                    continue;
                }
                $name = 'attachments[' . $attachment_id . '][' . $target['field'] . ']';
                $html .= '<label><input type="checkbox" name="' . esc_attr($name) . '" value="' . esc_attr($suggestions[$key]) . '" /> '
                    . esc_html($target['label']) . '</label><br />';
            }
            $html .= '<p class="description">' . esc_html__('A checked value is copied through the normal attachment save. It never overwrites a filled declaration and does not change the original-file record or WordPress author.', 'encypher-provenance') . '</p>';
        }
        return $html . '</div>';
    }
    /**
     * Save local attachment declarations and optional verified-source copies.
     *
     * A submitted nonempty local value always wins. A blank local value clears
     * an existing declaration. When the declaration was already empty, a
     * checked, exact source suggestion may fill it. Absent local inputs leave
     * the declaration untouched unless that explicit copy control was sent.
     *
     * @param array<string,mixed> $attachment
     */
    private function save_source_declarations(int $attachment_id, array $attachment): void
    {
        if (! current_user_can('edit_post', $attachment_id)) {
            return;
        }
        $has_copy_request = array_key_exists('encypher_apply_credit_line', $attachment)
            || array_key_exists('encypher_apply_source', $attachment);
        $suggestions = $has_copy_request ? $this->source_suggestions($attachment_id) : [];
        $targets = [
            'credit_line' => [
                'field' => 'encypher_credit_line',
                'apply_field' => 'encypher_apply_credit_line',
                'meta' => '_encypher_credit_line',
            ],
            'source' => [
                'field' => 'encypher_source',
                'apply_field' => 'encypher_apply_source',
                'meta' => '_encypher_source',
            ],
        ];
        foreach ($targets as $key => $target) {
            $existing = trim((string) get_post_meta($attachment_id, $target['meta'], true));
            $has_manual = array_key_exists($target['field'], $attachment)
                && is_string($attachment[$target['field']]);
            if ($has_manual) {
                $manual = sanitize_text_field($attachment[$target['field']]);
                if ('' !== $manual) {
                    if ($manual !== $existing) {
                        update_post_meta($attachment_id, $target['meta'], $manual);
                    }
                    continue;
                }
                if ('' !== $existing) {
                    delete_post_meta($attachment_id, $target['meta']);
                    continue;
                }
            }

            if (
                '' !== $existing
                || ! isset($suggestions[$key])
                || ! array_key_exists($target['apply_field'], $attachment)
                || ! is_string($attachment[$target['apply_field']])
            ) {
                continue;
            }
            $submitted = sanitize_text_field($attachment[$target['apply_field']]);
            $expected = sanitize_text_field((string) $suggestions[$key]);
            if ('' !== $expected && hash_equals($expected, $submitted)) {
                update_post_meta($attachment_id, $target['meta'], $expected);
            }
        }
    }


    /**
     * Decode one JSON-backed attachment meta value.
     *
     * @return array<string,mixed>
     */
    private function decode_meta_array(int $attachment_id, string $meta_key): array
    {
        $raw = get_post_meta($attachment_id, $meta_key, true);
        if (is_array($raw)) {
            return $raw;
        }
        if (! is_string($raw) || '' === $raw) {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /** Return the first non-empty string rights value. */
    private static function first_rights_string(...$values): string
    {
        foreach ($values as $value) {
            if (is_string($value) && '' !== trim($value)) {
                return trim($value);
            }
        }
        return '';
    }

    /** Preserve boolean and CAWG string decisions without truthiness coercion. */
    private static function source_decision_label($decision): string
    {
        $constraint = '';
        if (is_array($decision)) {
            $constraint_info = $decision['constraint_info'] ?? null;
            $decision = $decision['use'] ?? null;
            if (is_string($constraint_info)) {
                $constraint = trim($constraint_info);
            } elseif (is_array($constraint_info)) {
                $constraint = self::first_rights_string(
                    $constraint_info['license'] ?? null,
                    $constraint_info['license_url'] ?? null,
                    $constraint_info['rights_resolution_url'] ?? null
                );
            }
        }
        if (true === $decision) {
            $label = __('allowed', 'encypher-provenance');
        } elseif (false === $decision) {
            $label = __('not allowed', 'encypher-provenance');
        } elseif (null === $decision || '' === $decision) {
            $label = __('unknown', 'encypher-provenance');
        } else {
            $raw = trim((string) $decision);
            $key = strtolower((string) preg_replace('/[\s_-]/', '', $raw));
            $labels = [
                'allowed' => __('allowed', 'encypher-provenance'),
                'permitted' => __('allowed', 'encypher-provenance'),
                'notallowed' => __('not allowed', 'encypher-provenance'),
                'prohibited' => __('not allowed', 'encypher-provenance'),
                'denied' => __('not allowed', 'encypher-provenance'),
                'constrained' => __('constrained', 'encypher-provenance'),
                'licenserequired' => __('license required', 'encypher-provenance'),
                'unknown' => __('unknown', 'encypher-provenance'),
            ];
            $label = $labels[$key] ?? $raw;
        }
        return '' !== $constraint
            ? sprintf(
                /* translators: 1: primary label, 2: supporting detail. */
                __('%1$s (%2$s)', 'encypher-provenance'),
                $label,
                $constraint
            )
            : $label;
    }

    /**
     * Build compact, plain-language source-rights facts.
     *
     * @param array<string,mixed> $rights Normalized public verify rights block.
     * @param bool                $historical Whether the record is last-known evidence only.
     * @return list<string>
     */
    private function source_rights_lines(array $rights, bool $historical = false): array
    {
        if (empty($rights)) {
            return [];
        }
        $embedded = isset($rights['embedded']) && is_array($rights['embedded']) ? $rights['embedded'] : [];
        $embedded_rights = isset($embedded['rights']) && is_array($embedded['rights']) ? $embedded['rights'] : [];
        $display = isset($embedded_rights['display']) && is_array($embedded_rights['display']) ? $embedded_rights['display'] : [];
        $training_block = isset($embedded['training_mining']) && is_array($embedded['training_mining'])
            ? $embedded['training_mining']
            : (isset($rights['training_mining']) && is_array($rights['training_mining']) ? $rights['training_mining'] : []);
        $training = isset($training_block['use']) && is_array($training_block['use']) ? $training_block['use'] : [];
        $constraint = isset($training_block['constraint_info']) && is_array($training_block['constraint_info'])
            ? $training_block['constraint_info']
            : [];

        $license = self::first_rights_string(
            $rights['license_type'] ?? null,
            $embedded_rights['license_type'] ?? null,
            $constraint['license'] ?? null
        );
        $usage = self::first_rights_string(
            $rights['usage_terms'] ?? null,
            $display['usage_terms'] ?? null,
            $embedded_rights['usage_terms'] ?? null
        );
        $license_url = self::first_rights_string(
            $rights['license_url'] ?? null,
            $rights['constraint_url'] ?? null,
            $display['license_url'] ?? null,
            $embedded_rights['license_url'] ?? null,
            $constraint['license_url'] ?? null,
            $constraint['rights_resolution_url'] ?? null
        );
        $lines = [
            $historical
                ? __('Usage rights: last known from the recorded original file', 'encypher-provenance')
                : __('Usage rights: preserved from the original file', 'encypher-provenance'),
        ];
        if ('' !== $license) {
            $lines[] = sprintf(
                /* translators: %s: source asset license name. */
                __('License: %s', 'encypher-provenance'),
                $license
            );
        }
        if ('' !== $usage) {
            $lines[] = sprintf(
                /* translators: %s: source asset usage terms. */
                __('Usage: %s', 'encypher-provenance'),
                $usage
            );
        }
        if ('' !== $license_url) {
            $lines[] = sprintf(
                /* translators: %s: source asset license URL. */
                __('License terms: %s', 'encypher-provenance'),
                $license_url
            );
        }
        if (true === ($constraint['attribution_required'] ?? false)) {
            $lines[] = __('Attribution: required', 'encypher-provenance');
        }

        $labels = [
            ['ai_training', 'c2pa.ai_training', __('AI training', 'encypher-provenance')],
            ['ai_generative_training', 'c2pa.ai_generative_training', __('Generative AI training', 'encypher-provenance')],
            ['ai_inference', 'c2pa.ai_inference', __('AI inference', 'encypher-provenance')],
            ['data_mining', 'c2pa.data_mining', __('Data mining', 'encypher-provenance')],
        ];
        foreach ($labels as [$key, $c2pa_key, $label]) {
            if (array_key_exists($key, $training)) {
                $decision = $training[$key];
            } elseif (array_key_exists($c2pa_key, $training_block)) {
                $decision = $training_block[$c2pa_key];
            } elseif (array_key_exists($key, $rights)) {
                $decision = $rights[$key];
            } else {
                continue;
            }
            $lines[] = sprintf(
                /* translators: 1: leading label, 2: associated detail. */
                __('%1$s: %2$s', 'encypher-provenance'),
                $label,
                self::source_decision_label($decision)
            );
        }
        return $lines;
    }

    private static function canonical_evidence_url(array $evidence): string
    {
        $evidence_id = trim((string) ($evidence['rights_evidence_id'] ?? ''));
        $url = trim((string) ($evidence['rights_resolution_url'] ?? ''));
        if (
            ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9._~-]{15,254}\z/D', $evidence_id)
            || '' === $url
            || preg_match('/[\x00-\x20\x7f]/', $url)
            || ! ApiUrlGuard::is_safe($url)
        ) {
            return '';
        }
        $parts = wp_parse_url($url);
        if (
            ! is_array($parts)
            || ! isset($parts['scheme'], $parts['host'], $parts['path'])
            || ! in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            return '';
        }
        $suffix = '/api/v1/public/rights/evidence/' . $evidence_id;
        $path = (string) $parts['path'];
        return strlen($path) >= strlen($suffix) && substr($path, -strlen($suffix)) === $suffix ? $url : '';
    }

    /**
     * Explain attachment-default scope and expose a user-triggered local
     * reference inspection. Nothing is queried while the field renders.
     */
    private function usage_field_html(int $attachment_id): string
    {
        return '<div class="encypher-media-usage" data-encypher-media-usage="1" data-attachment-id="'
            . esc_attr((string) $attachment_id) . '">'
            . '<p class="description">'
            . esc_html__('The attachment license is the shared default for future signing when a placement has no block license override. It does not change an existing signed record. For one placement, open the article and set the license on that media block.', 'encypher-provenance')
            . '</p>'
            . '<button type="button" class="button button-secondary" data-encypher-media-usage-button="1">'
            . esc_html__('Inspect local usage', 'encypher-provenance')
            . '</button>'
            . '<div class="encypher-media-usage__result" data-encypher-media-usage-result="1" aria-live="polite" hidden></div>'
            . '<p class="description">'
            . esc_html__("This bounded check inspects supported references in recent accessible local posts, plus this attachment's known parent, and their featured images. Older posts, dynamic output, reusable content, and off-site use remain unknown.", 'encypher-provenance')
            . '</p></div>';
    }

    /**
     * Return a bounded, permission-filtered projection of local references.
     * The nonce authorizes the request, while attachment and post capabilities
     * independently protect every object represented in the response.
     */
    public function handle_media_usage(): void
    {
        check_ajax_referer('encypher_media_usage', 'nonce');

        $attachment_id = isset($_POST['attachment_id'])
            ? absint(wp_unslash($_POST['attachment_id']))
            : 0;
        if (
            $attachment_id <= 0
            || 'attachment' !== get_post_type($attachment_id)
            || (
                ! current_user_can('read_post', $attachment_id)
                && ! current_user_can('edit_post', $attachment_id)
            )
        ) {
            wp_send_json_error(['reason' => 'forbidden'], 403);
            return;
        }

        $result = $this->find_media_usage($attachment_id);
        if (empty($result['available'])) {
            wp_send_json_error($result, 503);
            return;
        }

        wp_send_json_success($result);
    }

    /**
     * Search a fixed recent-ID window plus the attachment's known parent, then
     * confirm each candidate with the extractor used for article signing.
     *
     * @return array<string,mixed>
     */
    private function find_media_usage(int $attachment_id): array
    {
        global $wpdb;

        if (! is_object($wpdb) || ! class_exists('\\WP_Query')) {
            return [
                'available' => false,
                'reason' => 'query_unavailable',
                'coverage' => 'unknown',
                'items' => [],
            ];
        }

        $all_post_types = array_values(get_post_types([], 'names'));
        $all_post_statuses = array_values(get_post_stati([], 'names'));
        if (empty($all_post_types) || empty($all_post_statuses)) {
            return [
                'available' => false,
                'reason' => 'query_unavailable',
                'coverage' => 'unknown',
                'items' => [],
            ];
        }

        $wpdb->last_error = '';
        $latest_query = new \WP_Query([
            'post_type' => $all_post_types,
            'post_status' => $all_post_statuses,
            'posts_per_page' => 1,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'DESC',
            'no_found_rows' => true,
            'ignore_sticky_posts' => true,
            'cache_results' => false,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ]);
        if ('' !== trim((string) ($wpdb->last_error ?? ''))) {
            return [
                'available' => false,
                'reason' => 'query_failed',
                'coverage' => 'unknown',
                'items' => [],
            ];
        }
        $latest_ids = is_array($latest_query->posts) ? $latest_query->posts : [];
        $latest_id = isset($latest_ids[0]) ? (int) $latest_ids[0] : 0;
        if ($latest_id <= 0) {
            return [
                'available' => true,
                'coverage' => 'partial',
                'items' => [],
                'limit_reached' => false,
                'covered' => ['recent_supported_local_post_content', 'recent_featured_images'],
                'not_covered' => ['older_local_posts', 'dynamic_output', 'reusable_content', 'off_site_usage'],
            ];
        }

        $lower_id = max(1, $latest_id - self::USAGE_POST_ID_WINDOW + 1);
        $scope_ids = range($lower_id, $latest_id);
        $parent_id = (int) wp_get_post_parent_id($attachment_id);
        if ($parent_id > 0 && ! in_array($parent_id, $scope_ids, true)) {
            $scope_ids[] = $parent_id;
        }

        $candidate_post_types = array_values(array_diff(
            $all_post_types,
            ['attachment', 'revision', 'wp_block', 'nav_menu_item']
        ));
        $candidate_post_statuses = array_values(array_diff(
            $all_post_statuses,
            ['trash', 'auto-draft', 'inherit']
        ));

        $wpdb->last_error = '';
        $candidate_query = new \WP_Query([
            'post_type' => $candidate_post_types,
            'post_status' => $candidate_post_statuses,
            'post__in' => $scope_ids,
            'posts_per_page' => count($scope_ids),
            'orderby' => 'ID',
            'order' => 'DESC',
            'no_found_rows' => true,
            'ignore_sticky_posts' => true,
            'cache_results' => false,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            'lazy_load_term_meta' => false,
        ]);
        $candidate_posts = is_array($candidate_query->posts) ? $candidate_query->posts : [];
        if ('' !== trim((string) ($wpdb->last_error ?? ''))) {
            return [
                'available' => false,
                'reason' => 'query_failed',
                'coverage' => 'unknown',
                'items' => [],
            ];
        }
        $candidate_post_ids = [];
        foreach ($candidate_posts as $candidate_post) {
            if ($candidate_post instanceof \WP_Post) {
                $candidate_post_ids[] = (int) $candidate_post->ID;
            }
        }
        if (! empty($candidate_post_ids)) {
            $wpdb->last_error = '';
            update_meta_cache('post', $candidate_post_ids);
            if ('' !== trim((string) ($wpdb->last_error ?? ''))) {
                return [
                    'available' => false,
                    'reason' => 'query_failed',
                    'coverage' => 'unknown',
                    'items' => [],
                ];
            }
        }
        $items = [];
        $result_limit_reached = false;

        foreach ($candidate_posts as $post) {
            if (! ($post instanceof \WP_Post)) {
                continue;
            }
            $post_id = (int) $post->ID;

            $can_edit = current_user_can('edit_post', $post_id);
            if (! $can_edit && ! current_user_can('read_post', $post_id)) {
                continue;
            }
            if (! $can_edit && ! is_post_type_viewable((string) $post->post_type)) {
                continue;
            }

            $contexts = [];
            if ((int) get_post_thumbnail_id($post_id) === $attachment_id) {
                $contexts[] = 'featured_image';
            }
            $extractor = new MediaBlockExtractor();
            $descriptors = $extractor->extract_media_from_content(
                (string) $post->post_content,
                $post_id,
                false,
                false
            );
            foreach ($descriptors as $descriptor) {
                if ((int) ($descriptor['attachment_id'] ?? 0) === $attachment_id) {
                    $contexts[] = 'post_content';
                    break;
                }
            }
            $contexts = array_values(array_unique($contexts));
            if (empty($contexts)) {
                continue;
            }

            $link_kind = $can_edit ? 'edit' : 'view';
            $url = $can_edit ? get_edit_post_link($post_id, '') : get_permalink($post_id);
            if (! is_string($url) || ! self::is_local_usage_url($url, $link_kind)) {
                continue;
            }

            $post_type_object = get_post_type_object((string) $post->post_type);
            $type_label = (
                is_object($post_type_object)
                && isset($post_type_object->labels)
                && isset($post_type_object->labels->singular_name)
            )
                ? (string) $post_type_object->labels->singular_name
                : (string) $post->post_type;
            $title = trim((string) get_the_title($post_id));
            if ('' === $title) {
                $title = __('Untitled content', 'encypher-provenance');
            }

            $items[] = [
                'post_id' => $post_id,
                'title' => $title,
                'type_label' => $type_label,
                'link_kind' => $link_kind,
                'url' => esc_url_raw($url),
                'contexts' => $contexts,
            ];
            if (count($items) >= self::USAGE_RESULT_LIMIT) {
                $result_limit_reached = true;
                break;
            }
        }

        return [
            'available' => true,
            'coverage' => 'partial',
            'items' => $items,
            'limit_reached' => $result_limit_reached,
            'covered' => ['recent_supported_local_post_content', 'recent_featured_images'],
            'not_covered' => ['older_local_posts', 'dynamic_output', 'reusable_content', 'off_site_usage'],
        ];
    }

    /**
     * Accept only same-site edit and view destinations. Core URL generators
     * can be filtered, so their output still needs an origin boundary.
     */
    private static function is_local_usage_url(string $url, string $link_kind): bool
    {
        $parts = wp_parse_url($url);
        if (
            ! is_array($parts)
            || ! isset($parts['scheme'], $parts['host'])
            || ! in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return false;
        }

        $base = 'edit' === $link_kind ? admin_url() : home_url();
        $base_parts = wp_parse_url($base);
        if (! is_array($base_parts) || ! isset($base_parts['host'])) {
            return false;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : 0;
        $base_port = isset($base_parts['port']) ? (int) $base_parts['port'] : 0;
        return strtolower((string) $parts['host']) === strtolower((string) $base_parts['host'])
            && $port === $base_port;
    }

    /**
     * Per-attachment automatic-signing override. The absent/default value
     * follows the site policy; the only stored override is an explicit veto.
     */
    private function auto_sign_field_html(int $attachment_id): string
    {
        $name = 'attachments[' . $attachment_id . '][encypher_auto_sign_policy]';
        $excluded = ! AttachmentStatus::automatic_signing_allowed($attachment_id);

        return '<div class="encypher-attachment-auto-sign">'
            . '<select name="' . esc_attr($name) . '">'
            . '<option value="follow_site_policy"' . ($excluded ? '' : ' selected="selected"') . '>'
            . esc_html__('Follow site policy', 'encypher-provenance') . '</option>'
            . '<option value="excluded"' . ($excluded ? ' selected="selected"' : '') . '>'
            . esc_html__('Exclude from automatic signing', 'encypher-provenance') . '</option>'
            . '</select>'
            . '<p class="description">'
            . esc_html__('The exclusion is an additional veto. It does not enable site automation, change the site policy, or prevent manual signing.', 'encypher-provenance')
            . '</p></div>';
    }

    /**
     * Per-asset license selector markup. New choices are populated from the
     * dashboard catalog by media-rights.js. A legacy custom selection remains
     * identifiable but disabled and read-only; no local freeform fields render.
     */
    private function license_field_html(int $attachment_id): string
    {
        $source_rights = $this->decode_meta_array($attachment_id, '_encypher_source_c2pa_rights');
        $source_valid = self::source_valid_value(get_post_meta($attachment_id, '_encypher_source_c2pa_valid', true));
        $source_current = $source_valid && self::source_evidence_is_current(
            AttachmentStatus::resolve($attachment_id, false)
        );
        $source_history = '';
        if ($source_current && ! empty($source_rights)) {
            $lines = $this->source_rights_lines($source_rights);
            return '<div class="encypher-attachment-rights encypher-attachment-rights--source">'
                . '<strong>' . esc_html__('Original-file signed rights', 'encypher-provenance') . '</strong><br />'
                . implode('<br />', array_map('esc_html', $lines))
                . '<p class="description">'
                . esc_html__('These terms come from the verified current original-file record. Current article, section, attachment, and site settings cannot replace them.', 'encypher-provenance')
                . '</p></div>';
        }
        if ($source_valid && ! empty($source_rights)) {
            $source_history = '<div class="encypher-attachment-rights encypher-attachment-rights--source-history">'
                . '<strong>' . esc_html__('Last-known original-file rights (history only)', 'encypher-provenance') . '</strong><br />'
                . implode('<br />', array_map('esc_html', $this->source_rights_lines($source_rights, true)))
                . '<p class="description">'
                . esc_html__('The current file identity is changed or unknown. These recorded terms remain visible as history and do not replace current attachment settings.', 'encypher-provenance')
                . '</p></div>';
        }

        // A signed asset exposes only immutable server evidence as applied
        // rights. The saved editor selection is context, never proof of terms.
        $status = (string) get_post_meta($attachment_id, '_encypher_provenance_status', true);
        if (in_array($status, ['signed', 'verified', 'c2pa_protected', 'c2pa_verified'], true)) {
            $selection = $this->decode_meta_array($attachment_id, '_encypher_rights');
            $template = isset($selection['template']) ? (string) $selection['template'] : '';
            $label = '' !== $template ? $template : __('Organization default', 'encypher-provenance');
            $trusted_evidence = $this->decode_meta_array($attachment_id, '_encypher_signed_rights_evidence');
            $rights_url = self::canonical_evidence_url($trusted_evidence);
            $applied = $this->decode_meta_array($attachment_id, '_encypher_applied_rights');
            $profile_version = max(0, (int) ($applied['profile_version'] ?? 0));

            if ('' !== $rights_url) {
                $details = '<br /><a href="' . esc_url($rights_url) . '" target="_blank" rel="noopener noreferrer">'
                    . esc_html__('View applied rights evidence', 'encypher-provenance') . '</a>';
                if ($profile_version > 0) {
                    $details .= '<br />' . sprintf(
                        /* translators: %d: version number of the rights profile applied when signing. */
                        esc_html__('Applied profile version: %d', 'encypher-provenance'),
                        $profile_version
                    );
                }
                return $source_history . '<div class="encypher-attachment-rights encypher-attachment-rights--signed" data-encypher-attachment-rights="1" data-encypher-signed-template="' . esc_attr($template) . '">'
                    . '<strong>' . esc_html__("Rights in this site's signed record", 'encypher-provenance') . '</strong>'
                    . $details
                    . '<p class="description">'
                    . esc_html__('Encypher resolved these authorized terms when this asset was signed. The evidence link is authoritative.', 'encypher-provenance')
                    . '</p><p><strong>' . esc_html__('Current settings (context only)', 'encypher-provenance') . '</strong><br />'
                    . '<span data-encypher-signed-rights-summary="1">' . esc_html($label) . '</span></p></div>';
            }

            return $source_history . '<div class="encypher-attachment-rights encypher-attachment-rights--signed" data-encypher-attachment-rights="1" data-encypher-signed-template="' . esc_attr($template) . '">'
                . '<strong>' . esc_html__('Current settings', 'encypher-provenance') . '</strong><br />'
                . '<span data-encypher-signed-rights-summary="1">' . esc_html($label) . '</span>'
                . '<p class="description">'
                . esc_html__("This older signature has no applied-rights evidence. Current settings apply when the asset is signed again.", 'encypher-provenance')
                . '</p></div>';
        }

        $rights = get_post_meta($attachment_id, '_encypher_rights', true);
        $rights = is_string($rights) ? json_decode($rights, true) : $rights;
        if (! is_array($rights)) {
            $rights = [];
        }
        $template  = isset($rights['template']) ? (string) $rights['template'] : '';
        $is_custom = 'custom' === $template;
        $name      = 'attachments[' . $attachment_id . ']';

        $html  = '<div class="encypher-attachment-rights" data-encypher-attachment-rights="1">';
        $html .= '<strong>' . esc_html__('Current settings', 'encypher-provenance') . '</strong><br />';
        $html .= '<select class="encypher-attachment-rights__template" name="' . esc_attr($name . '[encypher_rights_template]') . '">';
        $html .= '<option value="">' . esc_html__('Use organization default', 'encypher-provenance') . '</option>';
        if ('' !== $template && ! $is_custom) {
            // A saved id absent from the active catalog remains visible without
            // becoming a writable choice before the catalog enhancer loads.
            $html .= '<option value="' . esc_attr($template) . '" selected="selected" disabled="disabled">'
                . esc_html(sprintf(
                    /* translators: %s: saved license template identifier. */
                    __('%s (saved, read-only)', 'encypher-provenance'),
                    $template
                )) . '</option>';
        } elseif ($is_custom) {
            $html .= '<option value="custom" selected="selected" disabled="disabled">'
                . esc_html__('Saved custom terms (read-only)', 'encypher-provenance') . '</option>';
        }
        $html .= '</select>';

        $html .= '<p class="description">' . esc_html__('Applied when Encypher signs this asset. Manage license templates in your Encypher dashboard.', 'encypher-provenance') . '</p>';
        $html .= '</div>';

        return $source_history . $html;
    }


    /**
     * Persist explicit source-fact copies, the attachment-level automatic-
     * signing veto, and the per-asset license selection.
     *
     * @param array<string,mixed> $post       Attachment post data (has ID).
     * @param array<string,mixed> $attachment Submitted attachment fields.
     * @return array<string,mixed> The unchanged post data.
     */
    public function save_attachment_rights(array $post, array $attachment): array
    {
        $attachment_id = (int) ($post['ID'] ?? 0);
        if ($attachment_id <= 0) {
            return $post;
        }

        if (
            array_key_exists('encypher_auto_sign_policy', $attachment)
            && current_user_can('edit_post', $attachment_id)
        ) {
            if ('excluded' === (string) $attachment['encypher_auto_sign_policy']) {
                update_post_meta($attachment_id, AttachmentStatus::AUTO_SIGN_DISABLED_META, '1');
            } else {
                delete_post_meta($attachment_id, AttachmentStatus::AUTO_SIGN_DISABLED_META);
            }
        }
        $this->save_source_declarations($attachment_id, $attachment);


        // Per-asset usage rights are not text segmentation, so segment_rights
        // does not gate them.
        if (! array_key_exists('encypher_rights_template', $attachment)) {
            return $post;
        }
        // Per-asset rights are an org-policy control: only editors and up
        // (edit_others_posts) may set or clear a license. Lower roles keep the
        // stored value untouched. Display of the field stays available to all
        // who can open the attachment (add_attachment_field is unchanged).
        if (! current_user_can('edit_others_posts')) {
            return $post;
        }

        // Never overwrite rights on a signed asset or a current verified
        // source manifest. Historical source rights remain immutable evidence,
        // but do not replace the current attachment's editable policy.
        $provenance_status = (string) get_post_meta($attachment_id, '_encypher_provenance_status', true);
        if (in_array($provenance_status, ['signed', 'verified', 'c2pa_protected', 'c2pa_verified'], true)) {
            return $post;
        }
        $source_rights = get_post_meta($attachment_id, '_encypher_source_c2pa_rights', true);
        if (
            ! empty($source_rights)
            && self::source_evidence_is_current(AttachmentStatus::resolve($attachment_id, false))
        ) {
            return $post;
        }

        $template = sanitize_text_field((string) $attachment['encypher_rights_template']);
        if ('' === $template) {
            delete_post_meta($attachment_id, '_encypher_rights');
            return $post;
        }

        // `custom` was a legacy local-authoring sentinel. It is now rendered as
        // a disabled read-only selection, so a crafted submission must not
        // create or replace custom rights. Existing saved custom data remains
        // untouched when attachment details are opened or saved.
        if ('custom' === $template) {
            return $post;
        }

        $rights = ['template' => $template];
        update_post_meta($attachment_id, '_encypher_rights', wp_json_encode($rights));
        return $post;
    }

    /**
     * Render the provenance filter dropdown above the media list table
     * (restrict_manage_posts, $which === 'bar' in list mode).
     *
     * @param string $post_type Current list-table post type (unused for media).
     * @param string $which     Table nav location: 'bar' for the media list.
     */
    public function render_media_provenance_filter($post_type = '', $which = ''): void
    {
        if ('bar' !== $which) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (! $screen || 'upload' !== $screen->id) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter; narrows the query only, changes no state.
        $current = isset($_REQUEST['encypher_media_provenance']) ? sanitize_key(wp_unslash($_REQUEST['encypher_media_provenance'])) : '';
        $options = [
            ''          => __('All signed record states', 'encypher-provenance'),
            'carries'   => __('Has a signed record', 'encypher-provenance'),
            'none'      => __('No existing signed record found', 'encypher-provenance'),
            'unscanned' => __('File not checked yet', 'encypher-provenance'),
            'unavailable' => __('File check unavailable', 'encypher-provenance'),
        ];
        echo '<label class="screen-reader-text" for="encypher_media_provenance_filter">'
            . esc_html__('Filter by provenance', 'encypher-provenance') . '</label>';
        echo '<select name="encypher_media_provenance" id="encypher_media_provenance_filter">';
        foreach ($options as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected($current, $value, false) . '>'
                . esc_html($label) . '</option>';
        }
        echo '</select>';
    }

    /**
     * Constrain the media list query by the selected provenance filter, using
     * the same MediaScan predicates as the coverage card (pre_get_posts).
     *
     * @param \WP_Query $query Current query.
     */
    public function filter_media_by_provenance($query): void
    {
        if (! is_admin() || ! ($query instanceof \WP_Query) || ! $query->is_main_query()) {
            return;
        }
        if ('attachment' !== $query->get('post_type')) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter; narrows the query only, changes no state.
        $filter = isset($_REQUEST['encypher_media_provenance']) ? sanitize_key(wp_unslash($_REQUEST['encypher_media_provenance'])) : '';
        if (! in_array($filter, ['carries', 'none', 'unavailable', 'unscanned'], true) || ! class_exists(MediaScan::class)) {
            return;
        }

        $meta_query = MediaScan::media_meta_query($filter);
        $existing   = $query->get('meta_query');
        if (! empty($existing)) {
            $meta_query = ['relation' => 'AND', $existing, $meta_query];
        }
        $query->set('meta_query', $meta_query);
    }

    /**
     * Add the contextual "Sign with Encypher" row action to media list rows
     * (media_row_actions).
     *
     * @param array    $actions Existing row actions.
     * @param \WP_Post $post    Attachment post object.
     * @return array Row actions with the sign action appended.
     */
    public function add_media_row_action($actions, $post): array
    {
        if (! ($post instanceof \WP_Post) || 'attachment' !== $post->post_type) {
            return $actions;
        }
        if (! current_user_can('edit_post', $post->ID)) {
            return $actions;
        }

        $projection = AttachmentStatus::resolve($post->ID);
        $state = (string) ($projection['state'] ?? 'unscanned');
        if (! empty($projection['active']) || 'delivery_pending' === $state) {
            return $actions;
        }
        if (! empty($projection['actions']['can_retry_delivery'])) {
            $actions['encypher_retry_public_delivery'] = '<a href="#" data-encypher-purge-retry="1" data-attachment-id="'
                . esc_attr((string) $post->ID) . '">' . esc_html__('Retry public delivery', 'encypher-provenance') . '</a>';
            return $actions;
        }
        if (! $this->attachment_is_signable($post->ID)) {
            return $actions;
        }
        $label = in_array($state, ['failed', 'expired', 'abandoned'], true)
            ? __('Retry Encypher signing', 'encypher-provenance')
            : (in_array($state, ['signed', 'changed', 'delivery_failed'], true)
                ? __('Re-sign with Encypher', 'encypher-provenance')
                : __('Sign with Encypher', 'encypher-provenance'));

        $url = wp_nonce_url(
            admin_url('admin-post.php?action=encypher_sign_attachment&attachment=' . $post->ID),
            'encypher_sign_attachment_' . $post->ID
        );
        $actions['encypher_sign_media'] = '<a href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
        return $actions;
    }

    /**
     * Register the "Sign with Encypher" native bulk action on the media list
     * (bulk_actions-upload).
     *
     * @param array $actions Existing bulk actions.
     * @return array
     */
    public function add_media_bulk_action(array $actions): array
    {
        $actions['encypher_sign_media'] = __('Sign with Encypher', 'encypher-provenance');
        return $actions;
    }

    public static function batch_owner_id(string $batch_id): int
    {
        $batch = get_option(self::BATCH_OPTION_PREFIX . sanitize_key($batch_id), []);
        return is_array($batch) ? max(0, (int) ($batch['owner_user_id'] ?? 0)) : 0;
    }

    public static function cleanup_batch(string $batch_id): void
    {
        $batch_id = sanitize_key($batch_id);
        $batch = get_option(self::BATCH_OPTION_PREFIX . $batch_id, []);
        if (! is_array($batch)) {
            return;
        }
        $expires_at = max(0, (int) ($batch['expires_at'] ?? 0));
        if ($expires_at > time()) {
            return;
        }
        foreach (array_keys(is_array($batch['assets'] ?? null) ? $batch['assets'] : []) as $attachment_id) {
            $attachment_id = (int) $attachment_id;
            $state = get_post_meta($attachment_id, self::BATCH_META, true);
            if (is_array($state) && $batch_id === (string) ($state['batch_id'] ?? '')) {
                delete_post_meta($attachment_id, self::BATCH_META, $state);
            }
        }
        delete_option(self::BATCH_OPTION_PREFIX . $batch_id);
    }

    /** @return array<string,mixed> */
    public static function batch_projection(string $batch_id, ?int $changed_attachment_id = null): array
    {
        $batch_id = sanitize_key($batch_id);
        $batch = get_option(self::BATCH_OPTION_PREFIX . $batch_id, []);
        if (! is_array($batch) || ! isset($batch['assets']) || ! is_array($batch['assets'])) {
            return [];
        }
        $previous_batch = $batch;
        $expires_at = max(0, (int) ($batch['expires_at'] ?? 0));
        if ($expires_at <= 0) {
            $expires_at = max(0, (int) ($batch['created_at'] ?? 0)) + self::BATCH_RETENTION_SECONDS;
            $batch['expires_at'] = $expires_at;
        }
        if ($expires_at <= time()) {
            self::cleanup_batch($batch_id);
            return [];
        }
        $counts = array_fill_keys(
            ['queued', 'signing', 'signed', 'failed', 'retryable', 'permanently_rejected'],
            0
        );
        foreach ($batch['assets'] as $attachment_id => &$asset) {
            $attachment_id = (int) $attachment_id;
            if (! is_array($asset)) {
                $asset = ['state' => 'failed', 'error' => ['code' => 'invalid_batch_state', 'message' => __('Invalid batch state.', 'encypher-provenance')]];
            }
            if ((null === $changed_attachment_id || $attachment_id === $changed_attachment_id) && ! in_array((string) ($asset['state'] ?? ''), ['permanently_rejected'], true)) {
                $job = SigningStatus::job($attachment_id);
                $job_state = (string) ($job['state'] ?? '');
                if ('queued' === $job_state) {
                    $asset['state'] = 'queued';
                } elseif ('signing' === $job_state) {
                    $asset['state'] = 'signing';
                } elseif ('signed' === $job_state) {
                    $asset['state'] = 'signed';
                } elseif ('retrying' === $job_state) {
                    $asset['state'] = 'retryable';
                } elseif (in_array($job_state, ['failed', 'expired', 'abandoned'], true)) {
                    $asset['state'] = 'failed';
                }
                if (is_array($job['error'] ?? null)) {
                    $asset['error'] = $job['error'];
                }
                $asset['attempts'] = max(0, (int) ($job['attempts'] ?? 0));
                $asset['next_retry_at'] = max(0, (int) ($job['next_retry_at'] ?? 0));
            }
            $state = (string) ($asset['state'] ?? 'failed');
            if (array_key_exists($state, $counts)) {
                $counts[$state]++;
            } else {
                $counts['failed']++;
            }
            if (null === $changed_attachment_id || $attachment_id === $changed_attachment_id) {
                $projection = [
                    'batch_id' => $batch_id,
                    'state' => $state,
                    'error' => $asset['error'] ?? null,
                ];
                $stored = get_post_meta($attachment_id, self::BATCH_META, true);
                $stored = is_array($stored) ? $stored : [];
                unset($stored['updated_at']);
                if ($stored !== $projection) {
                    $projection['updated_at'] = time();
                    update_post_meta($attachment_id, self::BATCH_META, $projection);
                }
            }
        }
        unset($asset);
        $batch['counts'] = $counts;
        $batch['total'] = count($batch['assets']);
        if ($previous_batch !== $batch) {
            $batch['updated_at'] = time();
            update_option(self::BATCH_OPTION_PREFIX . $batch_id, $batch, false);
        }
        return $batch;
    }

    public static function sync_batch_asset_from_job(int $attachment_id): void
    {
        $state = get_post_meta($attachment_id, self::BATCH_META, true);
        if (is_array($state) && ! empty($state['batch_id'])) {
            self::batch_projection((string) $state['batch_id'], $attachment_id);
        }
    }

    /**
     * Queue selected attachments onto the deferred attachment-sign path
     * (handle_bulk_actions-upload). Skips offloaded/missing and unsupported
     * files up front.
     *
     * @param string $redirect_to Redirect URL WordPress will send after the action.
     * @param string $doaction    Bulk action key.
     * @param array  $ids         Selected attachment IDs.
     * @return string Redirect URL with queued/skipped counts appended.
     */
    public function handle_media_bulk_action(string $redirect_to, string $doaction, array $ids): string
    {
        if ('encypher_sign_media' !== $doaction) {
            return $redirect_to;
        }
        if (EnvironmentGuard::signing_paused()) {
            // Nothing is queued, so turning signing back on does not sign
            // this selection unasked. The notice says how to resume.
            return add_query_arg(['encypher_media_paused' => 1], $redirect_to);
        }
        $count = 0;
        $skipped = 0;
        $user_id = get_current_user_id();
        $batch_id = 'batch_' . str_replace('-', '', wp_generate_uuid4());
        $created_at = time();
        $batch = [
            'batch_id' => $batch_id,
            'owner_user_id' => $user_id,
            'created_at' => $created_at,
            'updated_at' => $created_at,
            'expires_at' => $created_at + self::BATCH_RETENTION_SECONDS,
            'total' => 0,
            'assets' => [],
        ];
        foreach (array_values(array_unique(array_map('intval', $ids))) as $attachment_id) {
            if ($attachment_id <= 0) {
                continue;
            }
            $asset = ['state' => 'queued', 'error' => null, 'attempts' => 0, 'next_retry_at' => 0];
            if (! current_user_can('edit_post', $attachment_id)) {
                $asset['state'] = 'permanently_rejected';
                $asset['error'] = ['code' => 'forbidden', 'message' => __('You cannot edit this attachment.', 'encypher-provenance')];
                $skipped++;
            } elseif (! $this->attachment_is_signable($attachment_id)) {
                $asset['state'] = 'permanently_rejected';
                $asset['error'] = ['code' => 'unsupported_or_unavailable', 'message' => __('The attachment type is unsupported or its original is unavailable.', 'encypher-provenance')];
                $skipped++;
            } elseif ($this->schedule_attachment_sign($attachment_id, $user_id)) {
                $count++;
            } else {
                $asset['state'] = 'failed';
                $asset['error'] = ['code' => 'signing_queue_schedule_failed', 'message' => __('WordPress could not schedule this attachment.', 'encypher-provenance')];
            }
            $batch['assets'][$attachment_id] = $asset;
            update_post_meta($attachment_id, self::BATCH_META, [
                'batch_id' => $batch_id,
                'state' => $asset['state'],
                'error' => $asset['error'],
                'updated_at' => time(),
            ]);
        }
        $batch['total'] = count($batch['assets']);
        update_option(self::BATCH_OPTION_PREFIX . $batch_id, $batch, false);
        self::batch_projection($batch_id);
        if (
            function_exists('wp_schedule_single_event')
            && (! function_exists('wp_next_scheduled') || ! wp_next_scheduled('encypher_cleanup_media_batch', [$batch_id]))
        ) {
            wp_schedule_single_event($batch['expires_at'], 'encypher_cleanup_media_batch', [$batch_id]);
        }
        return add_query_arg([
            'encypher_media_signed' => $count,
            'encypher_media_skipped' => $skipped,
            'encypher_media_batch' => $batch_id,
        ], $redirect_to);
    }

    /**
     * Handle the single-row "Sign with Encypher" action (admin_post). Nonce +
     * capability protected.
     */
    public function handle_single_attachment_sign(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified below via check_admin_referer.
        $attachment_id = isset($_GET['attachment']) ? (int) $_GET['attachment'] : 0;
        if (! $attachment_id || ! current_user_can('edit_post', $attachment_id)) {
            wp_die(esc_html__('You are not allowed to sign this attachment.', 'encypher-provenance'));
        }
        check_admin_referer('encypher_sign_attachment_' . $attachment_id);

        $signed  = 0;
        $skipped = 0;
        $failed = 0;
        $paused = 0;
        if (EnvironmentGuard::signing_paused()) {
            $paused = 1;
        } elseif ($this->attachment_is_signable($attachment_id)) {
            if ($this->schedule_attachment_sign($attachment_id, get_current_user_id())) {
                $signed = 1;
            } else {
                $failed = 1;
            }
        } else {
            $skipped = 1;
        }

        $referer  = wp_get_referer();
        $redirect = $referer ? $referer : admin_url('upload.php');
        $flags = ['encypher_media_signed' => $signed, 'encypher_media_skipped' => $skipped, 'encypher_media_failed' => $failed];
        if ($paused > 0) {
            $flags['encypher_media_paused'] = 1;
        }
        wp_safe_redirect(add_query_arg($flags, $redirect));
        exit;
    }

    /**
     * Notice after a media sign action queued (or skipped) attachments.
     */
    public function render_media_sign_notice(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect flags written by the queue handlers; display a count only.
        if (! isset($_GET['encypher_media_signed']) && ! isset($_GET['encypher_media_skipped']) && ! isset($_GET['encypher_media_failed']) && ! isset($_GET['encypher_media_paused'])) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect flag.
        if (! empty($_GET['encypher_media_paused'])) {
            $settings_url = function_exists('admin_url') ? admin_url('admin.php?page=encypher-settings') : '';
            echo '<div class="notice notice-warning is-dismissible"><p>'
                . esc_html__('Signing is paused for this site, so nothing was queued. Turn on Enable signing in Encypher settings, then sign again.', 'encypher-provenance');
            if ('' !== $settings_url && current_user_can(Access::MANAGE_SETTINGS)) {
                echo ' <a href="' . esc_url($settings_url) . '">' . esc_html__('Open Encypher settings', 'encypher-provenance') . '</a>';
            }
            echo '</p></div>';
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect flags.
        $count = isset($_GET['encypher_media_signed']) ? (int) $_GET['encypher_media_signed'] : 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect flags.
        $skipped = isset($_GET['encypher_media_skipped']) ? (int) $_GET['encypher_media_skipped'] : 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect outcome.
        $failed = isset($_GET['encypher_media_failed']) ? (int) $_GET['encypher_media_failed'] : 0;
        if ($failed > 0) {
            echo '<div class="notice notice-error is-dismissible"><p>'
                . esc_html__('WordPress could not queue this attachment for signing. Try again.', 'encypher-provenance')
                . '</p></div>';
        }
        if ($count > 0) {
            printf(
                '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                esc_html(sprintf(
                    /* translators: %d: number of attachments queued for signing. */
                    _n('%d attachment queued for signing with Encypher.', '%d attachments queued for signing with Encypher.', $count, 'encypher-provenance'),
                    $count
                ))
            );
        }
        if ($skipped > 0) {
            printf(
                '<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
                esc_html(sprintf(
                    /* translators: %d: number of attachments skipped. */
                    _n('%d attachment was skipped (unsupported type or not available on this server).', '%d attachments were skipped (unsupported type or not available on this server).', $skipped, 'encypher-provenance'),
                    $skipped
                ))
            );
        }
    }

    /**
     * Whether an attachment can be signed: an attachment, of a supported MIME
     * type, whose original file exists locally (not offloaded).
     */
    private function attachment_is_signable(int $attachment_id): bool
    {
        if ('attachment' !== get_post_type($attachment_id)) {
            return false;
        }
        $mime = (string) get_post_mime_type($attachment_id);
        if (class_exists(Rest::class) && ! Rest::is_signable_media_mime($mime)) {
            return false;
        }
        $file = get_attached_file($attachment_id);
        return (bool) $file && file_exists($file);
    }

    /**
     * Queue an attachment onto the shared signing queue with the attachment
     * routing marker. Returns true when the row is recorded (or already owed).
     */
    private function schedule_attachment_sign(int $attachment_id, int $user_id): bool
    {
        $existing = AttachmentStatus::resolve($attachment_id, false);
        if (! empty($existing['active'])) {
            return true;
        }

        $args = [$attachment_id, false, $user_id, 'attachment'];
        delete_post_meta($attachment_id, '_encypher_last_sign_error');
        $job = SigningStatus::queue_job($attachment_id, 'attachment', $args);
        if ('signing_queue_write_failed' === (string) ($job['error']['code'] ?? '')) {
            $message = __('WordPress could not record this attachment in the signing queue.', 'encypher-provenance');
            update_post_meta($attachment_id, '_encypher_last_sign_error', [
                'code' => 'signing_queue_schedule_failed',
                'message' => $message,
                'time' => time(),
            ]);
            ErrorLog::record_failure($attachment_id, 'signing_queue_schedule_failed', $message, 'batch_sign');
            return false;
        }

        SigningStatus::acquire($attachment_id, 'media-queue');
        if (
            class_exists(Rest::class)
            && function_exists('wp_next_scheduled')
            && function_exists('wp_schedule_single_event')
            && ! wp_next_scheduled(SigningQueue::WORKER_KICK_HOOK)
        ) {
            wp_schedule_single_event(time(), SigningQueue::WORKER_KICK_HOOK);
        }
        // Core spawns cron for that event when this request ends.
        return true;
    }

    /**
     * Enqueue Media Library rights controls, signing-status behavior, and
     * publisher status styles.
     *
     * The Media Library always gets them. In the post editor they load only
     * where they can be used: the attachment edit screen, and the editor of a
     * post type this site signs, for a user who may author it. The synced
     * pattern editor, an unsigned post type, or a user who cannot author the
     * post would otherwise load the rights runtime and fetch the licence
     * catalog for nothing. The block attribute schema is not one of these
     * assets and still loads in every block editor.
     *
     * @param string $hook Current admin page hook.
     */
    public function enqueue_media_rights_assets(string $hook): void
    {
        if (! in_array($hook, ['upload.php', 'post.php', 'post-new.php'], true)) {
            return;
        }
        if ('upload.php' !== $hook && ! self::editor_uses_media_rights()) {
            return;
        }
        wp_enqueue_style(
            'encypher-provenance-editor-css',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/css/editor.css',
            [],
            ENCYPHER_PROVENANCE_VERSION
        );
        // The per-asset licence picker is available to every connected
        // account, so its catalog client loads with it.
        $media_rights_dependencies = ['jquery', 'wp-i18n'];
        wp_enqueue_script(
            'encypher-license-catalog',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/license-catalog.js',
            ['wp-api-fetch', 'wp-i18n'],
            ENCYPHER_PROVENANCE_VERSION,
            true
        );
        wp_set_script_translations(
            'encypher-license-catalog',
            'encypher-provenance',
            ENCYPHER_PROVENANCE_PLUGIN_DIR . 'languages'
        );
        $media_rights_dependencies[] = 'encypher-license-catalog';
        wp_enqueue_script(
            'encypher-media-rights',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/media-rights.js',
            $media_rights_dependencies,
            ENCYPHER_PROVENANCE_VERSION,
            true
        );
        wp_localize_script('encypher-media-rights', 'EncypherMediaUsageConfig', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('encypher_media_usage'),
        ]);
        wp_set_script_translations(
            'encypher-media-rights',
            'encypher-provenance',
            ENCYPHER_PROVENANCE_PLUGIN_DIR . 'languages'
        );
        wp_enqueue_script(
            'encypher-media-signing-status',
            ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/js/media-signing-status.js',
            ['wp-api-fetch', 'wp-i18n'],
            ENCYPHER_PROVENANCE_VERSION,
            true
        );
        $brand_base = ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/';
        wp_localize_script('encypher-media-signing-status', 'EncypherMediaSigningConfig', [
            'markUrl' => $brand_base . 'encypher-mark-navy.svg',
            'loaderUrl' => $brand_base . 'encypher-loader-navy.svg',
            'stateMarkUrls' => [
                'success' => $brand_base . 'encypher-mark-navy.svg',
                'pending' => $brand_base . 'encypher-mark-amber.svg',
                'error' => $brand_base . 'encypher-status-error.svg',
                'unknown' => $brand_base . 'encypher-mark-gray.svg',
            ],
        ]);
        wp_set_script_translations(
            'encypher-media-signing-status',
            'encypher-provenance',
            ENCYPHER_PROVENANCE_PLUGIN_DIR . 'languages'
        );
    }

    /**
     * Whether the post editor on screen can use the media-rights runtime.
     *
     * The attachment edit screen can: core lets only users who may edit the
     * attachment open it. Any other editor can only when it is the signing
     * editor, by the same predicate the editor's signing runtime uses.
     */
    private static function editor_uses_media_rights(): bool
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (
            is_object($screen)
            && 'post' === (string) ($screen->base ?? '')
            && 'attachment' === (string) ($screen->post_type ?? '')
        ) {
            return true;
        }

        return Admin::block_editor_screen_is_signable();
    }

    /**
     * Canonical packaged status artwork for Media Library provenance states.
     *
     * @param bool $loading Whether the status represents active signing.
     * @param string $state Canonical attachment state.
     * @return string Image markup.
     */
    private static function status_icon(bool $loading, string $state): string
    {
        $asset = 'encypher-mark-gray.svg';
        if ($loading) {
            $asset = 'encypher-loader-navy.svg';
        } elseif (in_array($state, ['signed', 'source_verified'], true)) {
            $asset = 'encypher-mark-navy.svg';
        } elseif (in_array($state, ['changed', 'failed', 'delivery_failed', 'expired', 'abandoned', 'source_untrusted'], true)) {
            $asset = 'encypher-status-error.svg';
        } elseif ('delivery_pending' === $state) {
            $asset = 'encypher-mark-amber.svg';
        }

        return '<img class="encypher-status-icon" data-encypher-state-icon="1" src="' . esc_url(ENCYPHER_PROVENANCE_PLUGIN_URL . 'assets/images/brand/' . $asset) . '"'
            . ' alt="" width="16" height="16" style="vertical-align:text-bottom;" aria-hidden="true" />';
    }

    /**
     * Allowed HTML for the provenance indicator.
     *
     * `wp_kses_allowed_html('post')` permits no `data-*` attribute on any
     * element, so the column's own state hooks were being stripped on the way
     * out: the polling script's data-encypher-media-status/data-status pair
     * never reached the list table, and the verdict and trust attributes would
     * have gone the same way. They are declared explicitly here. `details`,
     * `summary`, and `pre` are declared too rather than assumed, so the source
     * manifest disclosure does not depend on which WordPress version's post
     * allowlist happens to include them.
     *
     * @return array Kses allowlist.
     */
    private static function indicator_allowed_html(): array
    {
        return array_merge(
            wp_kses_allowed_html('post'),
            [
                'a'   => [
                    'href'   => true,
                    'title'  => true,
                    'class'  => true,
                    'target' => true,
                    'rel'    => true,
                ],
                'button' => [
                    'type' => true,
                    'class' => true,
                    'hidden' => true,
                    'data-encypher-purge-retry' => true,
                    'data-encypher-status-refresh' => true,
                    'data-attachment-id' => true,
                ],
                'img' => [
                    'src'         => true,
                    'alt'         => true,
                    'class'       => true,
                    'width'       => true,
                    'height'      => true,
                    'style'       => true,
                    'aria-hidden' => true,
                    'data-encypher-state-icon' => true,
                ],
                'span' => [
                    'class' => true,
                    'title' => true,
                    'style' => true,
                    'data-encypher-media-status' => true,
                    'data-attachment-id'         => true,
                    'data-status'                => true,
                    'data-state'                 => true,
                    'data-active'                => true,
                    'data-encypher-media-status-label' => true,
                    'data-encypher-verdict'      => true,
                    'data-encypher-media-trust'  => true,
                    'data-encypher-media-trust-label' => true,
                    'data-encypher-status-history-notice' => true,
                    'hidden' => true,
                ],
                'details' => ['class' => true],
                'summary' => ['class' => true],
                'pre'     => ['class' => true],
                'strong'  => ['class' => true],
                'br'      => [],
            ]
        );
    }
}

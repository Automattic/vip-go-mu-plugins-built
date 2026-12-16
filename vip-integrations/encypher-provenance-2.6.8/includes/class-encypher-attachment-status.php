<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}
if (! class_exists(SigningStatus::class, false)) {
    require_once __DIR__ . '/class-encypher-signing-status.php';
}

/**
 * One server-side attachment status projection for every WordPress surface.
 */
final class AttachmentStatus
{
    public const AUTO_SIGN_DISABLED_META = '_encypher_auto_sign_disabled';

    /** @return array<string,mixed> */
    public static function resolve(int $attachment_id, bool $reconcile_stale = true): array
    {
        $lease = get_post_meta($attachment_id, '_encypher_signing_in_progress', true);
        $job = SigningStatus::job($attachment_id);
        if ($reconcile_stale && ! empty($lease) && SigningStatus::flag_is_stale($lease, time())) {
            $job = SigningStatus::expire_stale_job($attachment_id, $lease, false);
            $lease = get_post_meta($attachment_id, '_encypher_signing_in_progress', true);
        }

        $last_error = self::error(get_post_meta($attachment_id, '_encypher_last_sign_error', true));
        if (empty($last_error) && is_array($job['error'] ?? null)) {
            $last_error = self::error($job['error']);
        }

        $provenance_status = (string) get_post_meta($attachment_id, '_encypher_provenance_status', true);
        $signed_hash = strtolower(trim((string) get_post_meta($attachment_id, '_encypher_signed_file_hash', true)));
        $source_hash = strtolower(trim((string) get_post_meta($attachment_id, '_encypher_source_file_hash', true)));
        $source_detected = in_array(get_post_meta($attachment_id, '_encypher_source_has_c2pa', true), [true, 1, '1'], true);
        $source_valid = $source_detected
            && in_array(get_post_meta($attachment_id, '_encypher_source_c2pa_valid', true), [true, 1, '1'], true);
        $identity_stale = ! empty(get_post_meta($attachment_id, '_encypher_media_identity_stale', true));
        $delivery_state = (string) get_post_meta($attachment_id, '_encypher_public_delivery_state', true);
        $delivery_failed = 'purge_failed' === $delivery_state;
        $delivery_ready = '' === $delivery_state || 'purge_accepted' === $delivery_state;
        $delivery_pending = 'signed_local_pending_purge' === $delivery_state
            || (! $delivery_ready && ! $delivery_failed);
        $signed_hash_valid = 1 === preg_match('/\Asha256:[0-9a-f]{64}\z/D', $signed_hash);
        $source_hash_valid = 1 === preg_match('/\Asha256:[0-9a-f]{64}\z/D', $source_hash);
        $signed = in_array($provenance_status, ['signed', 'verified', 'c2pa_protected', 'c2pa_verified'], true);
        $scan_unavailable = self::array_meta($attachment_id, '_encypher_source_scan_unavailable');
        $scan_complete = 'scanned' === (string) get_post_meta($attachment_id, '_encypher_media_scan_status', true)
            || '' !== (string) get_post_meta($attachment_id, '_encypher_source_scanned_at', true)
            || '' !== $source_hash;

        $verification = self::array_meta($attachment_id, '_encypher_provenance_verification');
        $signing_identity = self::array_meta($attachment_id, '_encypher_signing_identity');
        $source_summary = self::array_meta($attachment_id, '_encypher_source_c2pa_summary');
        $source_rights = self::array_meta($attachment_id, '_encypher_source_c2pa_rights');
        $source_details = self::array_meta($attachment_id, '_encypher_source_c2pa_details');
        $automatic_signing_allowed = self::automatic_signing_allowed($attachment_id);
        $trust = self::trust_projection($verification, $signing_identity, $source_details, $source_valid);
        $job_state = (string) ($job['state'] ?? '');

        if ('queued' === $job_state) {
            $state = 'queued';
        } elseif ('retrying' === $job_state) {
            $state = 'retrying';
        } elseif ('signing' === $job_state || ! empty($lease)) {
            $state = 'signing';
        } elseif ($identity_stale) {
            $state = 'changed';
        } elseif ($delivery_failed) {
            $state = 'delivery_failed';
        } elseif ($delivery_pending) {
            $state = 'delivery_pending';
        } elseif (! empty($last_error)) {
            $state = in_array($job_state, ['expired', 'abandoned'], true) ? $job_state : 'failed';
        } elseif ($signed) {
            $state = 'signed';
        } elseif ($source_detected && $source_valid) {
            $state = 'source_verified';
        } elseif ($source_detected) {
            $state = 'source_untrusted';
        } elseif (! empty($scan_unavailable)) {
            $state = 'source_unavailable';
        } elseif ($scan_complete) {
            $state = 'scanned_clean';
        } else {
            $state = 'unscanned';
        }

        $active = in_array($state, ['queued', 'signing', 'retrying'], true);
        $eligible = ! $identity_stale
            && empty($last_error)
            && $delivery_ready
            && (
                ('signed' === $state && $signed_hash_valid)
                || ('source_verified' === $state && $source_hash_valid)
            );
        $display_state = match ($state) {
            'signed' => 'signed_by_you',
            'source_verified', 'source_untrusted' => 'source_c2pa',
            'queued' => 'queued',
            'signing' => 'signing',
            'retrying' => 'retrying',
            'changed' => 'changed',
            'delivery_pending' => 'delivery_pending',
            'delivery_failed' => 'delivery_failed',
            'failed', 'expired', 'abandoned' => 'needs_attention',
            default => $state,
        };
        $next_action = self::next_action($state);

        return [
            'attachment_id' => $attachment_id,
            'state' => $state,
            'display_state' => $display_state,
            'status' => match ($state) {
                'signed' => 'signed',
                'queued', 'signing', 'retrying' => 'signing',
                'changed', 'delivery_pending', 'delivery_failed', 'failed', 'expired', 'abandoned' => 'needs_attention',
                default => 'not_signed',
            },
            'active' => $active,
            'pollable' => $active,
            'eligible' => $eligible,
            'current_file_identity' => $identity_stale
                ? 'stale'
                : (($signed && $signed_hash_valid) || ($source_valid && $source_hash_valid)
                    ? 'matches_recorded_identity'
                    : 'unknown'),
            'instance_id' => trim((string) get_post_meta($attachment_id, '_encypher_c2pa_instance_id', true)),
            'signed_hash' => $signed_hash,
            'source_hash' => $source_hash,
            'provenance_status' => $provenance_status,
            'record_id' => (string) get_post_meta($attachment_id, '_encypher_image_record_id', true),
            'manifest_url' => (string) get_post_meta($attachment_id, '_encypher_image_manifest_url', true),
            'manifest_verification' => [
                'valid' => in_array($verification['valid'] ?? null, [true, 1, '1'], true) || $source_valid,
                'reason_code' => (string) ($verification['reason_code'] ?? ''),
            ],
            'trust' => $trust,
            'source' => [
                'detected' => $source_detected,
                'valid' => $source_valid,
                'signer' => (string) get_post_meta($attachment_id, '_encypher_source_c2pa_signer', true),
                'format' => (string) get_post_meta($attachment_id, '_encypher_source_c2pa_format', true),
                'instance_id' => (string) get_post_meta($attachment_id, '_encypher_source_c2pa_instance_id', true),
                'method' => (string) get_post_meta($attachment_id, '_encypher_source_c2pa_method', true),
                'detected_at' => (string) get_post_meta($attachment_id, '_encypher_source_c2pa_detected_at', true),
                'summary' => $source_summary,
                'rights' => $source_valid ? $source_rights : [],
                'unavailable' => $scan_unavailable,
            ],
            'automatic_signing' => [
                'allowed' => $automatic_signing_allowed,
                'override' => $automatic_signing_allowed
                    ? 'follow_site_policy'
                    : 'excluded',
            ],
            'public_delivery' => [
                'state' => $delivery_state,
                'ready' => $delivery_ready,
                'canonical_purge' => get_post_meta($attachment_id, '_encypher_public_delivery_canonical_purge', true),
                'original_purge' => get_post_meta($attachment_id, '_encypher_public_delivery_original_purge', true),
            ],
            'error' => empty($last_error) ? null : $last_error,
            'queue' => $job,
            'next_action' => $next_action,
            'actions' => [
                'can_retry_signing' => in_array($state, ['changed', 'failed', 'expired', 'abandoned'], true),
                'can_retry_delivery' => 'delivery_failed' === $state
                    && 'vip_cache_purge_failed' === (string) ($last_error['code'] ?? ''),
            ],
            'timeline' => self::timeline($attachment_id, $job, $source_detected, $delivery_state),
        ];
    }

    /**
     * Per-attachment veto for automatic signing. This does not govern explicit
     * manual media signing.
     */
    public static function automatic_signing_allowed(int $attachment_id): bool
    {
        return '1' !== (string) get_post_meta($attachment_id, self::AUTO_SIGN_DISABLED_META, true);
    }

    /**
     * Whether this attachment already carries a complete signature of the
     * exact bytes on disk now.
     *
     * This is the one answer to "would signing this file again produce
     * anything new": a recorded signed-byte hash that still matches the
     * file, a committed instance, and a recorded signing generation. Every
     * path that could ask for another media signature - the media library,
     * an article's own assets, an archive run's images - asks this first,
     * so identical bytes are never signed twice.
     *
     * The file is hashed rather than trusting post_modified or a stale
     * flag, because the file is the thing that was signed. Size and
     * modification time are not a substitute: VIP's file service reports
     * only those two, and a replacement can match both. The signed metadata
     * is checked first, so an unsigned or stale record costs no file lookup,
     * which on VIP can be a remote stat.
     *
     * @param string $generation When given, the commit must also belong to
     *                           this exact signing generation.
     */
    public static function has_current_signed_commit(int $attachment_id, string $generation = ''): bool
    {
        if ($attachment_id <= 0) {
            return false;
        }
        $stored_hash = strtolower(trim((string) get_post_meta($attachment_id, '_encypher_signed_file_hash', true)));
        if (
            1 !== preg_match('/\Asha256:[0-9a-f]{64}\z/', $stored_hash)
            || 'signed' !== (string) get_post_meta($attachment_id, '_encypher_provenance_status', true)
            || '' === (string) get_post_meta($attachment_id, '_encypher_c2pa_instance_id', true)
            || '' === (string) get_post_meta($attachment_id, '_encypher_signed_hash', true)
            || '' === (string) get_post_meta($attachment_id, '_encypher_signed_at', true)
            || (
                '' !== $generation
                && ! hash_equals(
                    $generation,
                    (string) get_post_meta($attachment_id, '_encypher_signed_generation', true)
                )
            )
        ) {
            return false;
        }
        $file_path = get_attached_file($attachment_id);
        if (! is_string($file_path) || '' === $file_path || ! is_file($file_path)) {
            return false;
        }

        // Stream the digest; VIP may fetch the object into its local request cache.
        // phpcs:ignore Generic.PHP.NoSilencedErrors.Forbidden -- is_file() above excludes absent paths. A residual read or remote-fetch failure returns false and reports no current commit; @ keeps the warning's absolute upload path or vip:// key out of the rendered status.
        $current_hash = @hash_file('sha256', $file_path);
        return false !== $current_hash
            && hash_equals($stored_hash, 'sha256:' . $current_hash);
    }

    /** @return array{code:string,label:string} */
    private static function next_action(string $state): array
    {
        return match ($state) {
            'queued', 'signing', 'retrying' => ['code' => 'wait', 'label' => __('Wait for signing to finish.', 'encypher-provenance')],
            'changed' => ['code' => 'retry_signing', 'label' => __('Sign the changed file again.', 'encypher-provenance')],
            'delivery_failed' => ['code' => 'retry_public_delivery', 'label' => __('Retry public delivery.', 'encypher-provenance')],
            'delivery_pending' => ['code' => 'check_public_delivery', 'label' => __('Check public delivery before using this provenance.', 'encypher-provenance')],
            'failed', 'expired', 'abandoned' => ['code' => 'retry_signing', 'label' => __('Retry signing.', 'encypher-provenance')],
            'source_untrusted' => ['code' => 'inspect_source', 'label' => __('Review the original-file signed record before use.', 'encypher-provenance')],
            'source_unavailable' => ['code' => 'make_file_available', 'label' => __('Make the original file available locally, then scan again.', 'encypher-provenance')],
            default => ['code' => 'none', 'label' => ''],
        };
    }

    /**
     * @param array<string,mixed> $job
     * @return list<array{event:string,at:string,state:string}>
     */
    private static function timeline(
        int $attachment_id,
        array $job,
        bool $source_detected,
        string $delivery_state
    ): array {
        $events = [];
        $scanned_at = (string) get_post_meta($attachment_id, '_encypher_source_scanned_at', true);
        $detected_at = (string) get_post_meta($attachment_id, '_encypher_source_c2pa_detected_at', true);
        $signed_at = (string) get_post_meta($attachment_id, '_encypher_signed_at', true);
        if ('' !== $scanned_at) {
            $events[] = ['event' => 'source_scanned', 'at' => $scanned_at, 'state' => $source_detected ? 'detected' : 'absent'];
        }
        if ($source_detected) {
            $events[] = ['event' => 'source_provenance_recorded', 'at' => $detected_at, 'state' => 'recorded'];
        }
        if (! empty($job['queued_at'])) {
            $events[] = ['event' => 'signing_queued', 'at' => gmdate('c', (int) $job['queued_at']), 'state' => (string) ($job['state'] ?? '')];
        }
        if ('' !== $signed_at) {
            $events[] = ['event' => 'signed_by_site', 'at' => $signed_at, 'state' => 'signed'];
        }
        if ('' !== $delivery_state) {
            $purge = get_post_meta($attachment_id, '_encypher_public_delivery_canonical_purge', true);
            $checked_at = is_array($purge) ? max(0, (int) ($purge['checked_at'] ?? 0)) : 0;
            $events[] = [
                'event' => 'public_delivery',
                'at' => $checked_at > 0 ? gmdate('c', $checked_at) : '',
                'state' => $delivery_state,
            ];
        }
        return $events;
    }

    public static function reader_eligible(int $attachment_id): bool
    {
        return ! empty(self::resolve($attachment_id, false)['eligible']);
    }

    /** @param mixed $raw @return array<string,mixed> */
    private static function error($raw): array
    {
        if (is_string($raw) && '' !== trim($raw)) {
            $raw = ['code' => 'legacy_signing_error', 'message' => $raw, 'time' => 0];
        }
        if (! is_array($raw)) {
            return [];
        }
        $raw_code = (string) ($raw['code'] ?? $raw['error_code'] ?? '');
        $raw_message = (string) ($raw['message'] ?? $raw['error_message'] ?? '');
        $code = function_exists('sanitize_key')
            ? sanitize_key($raw_code)
            : strtolower((string) preg_replace('/[^a-z0-9_\-]/i', '', $raw_code));
        $message = function_exists('sanitize_text_field')
            ? sanitize_text_field($raw_message)
            : trim((string) preg_replace('/<[^>]*>/', '', $raw_message));
        $message = self::redact_message($message);
        if ('' === $code && '' === $message) {
            return [];
        }
        return ['code' => $code, 'message' => $message, 'time' => max(0, (int) ($raw['time'] ?? $raw['timestamp'] ?? 0))];
    }

    private static function redact_message(string $message): string
    {
        $message = preg_replace('/(authorization\s*:\s*bearer\s+)[^\s,;]+/iu', '$1[redacted]', $message) ?? '';
        $message = preg_replace('/((?:api[_ -]?key|token|secret|password|credential)\s*[:=]\s*)[^\s,;]+/iu', '$1[redacted]', $message) ?? '';
        $message = preg_replace('/\b(?:sk|pk|enc)_[A-Za-z0-9_-]{8,}\b/u', '[redacted]', $message) ?? '';
        return trim($message);
    }

    /** @return array<string,mixed> */
    private static function array_meta(int $attachment_id, string $key): array
    {
        $raw = get_post_meta($attachment_id, $key, true);
        if (is_array($raw)) return $raw;
        if (! is_string($raw) || '' === $raw) return [];
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string,mixed> $verification
     * @param array<string,mixed> $signing_identity
     * @param array<string,mixed> $source
     */
    private static function trust_projection(
        array $verification,
        array $signing_identity,
        array $source,
        bool $source_valid
    ): array {
        $reader = is_array($verification['reader_verdict'] ?? null) ? $verification['reader_verdict'] : [];
        $claim_signer = is_array($signing_identity['claim_signer'] ?? null) ? $signing_identity['claim_signer'] : [];
        $workspace = is_array($signing_identity['workspace'] ?? null) ? $signing_identity['workspace'] : [];
        $consistent = ! empty($signing_identity['identity_consistent']);
        return [
            'level' => (string) ($reader['signer_trust'] ?? $verification['trust_level'] ?? ($source_valid ? 'valid_untrusted' : 'unknown')),
            'anchor' => (string) ($reader['trust_anchor'] ?? $verification['trust_anchor'] ?? ''),
            'signer' => $consistent ? (string) ($claim_signer['display_signer_name'] ?? '') : '',
            'organization_id' => $consistent ? (string) ($workspace['organization_id'] ?? '') : '',
            'organization_name' => $consistent ? (string) ($workspace['publisher_name'] ?? '') : '',
            'identity_consistent' => $consistent,
            'certificate_fingerprint_sha256' => (string) ($claim_signer['certificate_fingerprint_sha256'] ?? ''),
            'claim_generator' => (string) ($signing_identity['claim_generator'] ?? ''),
        ];
    }
}

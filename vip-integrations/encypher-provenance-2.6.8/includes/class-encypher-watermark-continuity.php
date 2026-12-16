<?php
/**
 * Negotiated watermark continuity (wm-continuity/1) and the framed media
 * result transport (encypher-media-result/1).
 *
 * One home for the wire constants, the exact capability shapes, the RIFF
 * binding commitment the plugin computes independently of the service, the
 * appended ID3 tag geometry, the framed result receipt, and the owned
 * temporary files a framed result is streamed into.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

if (! class_exists(HashMediaPlanner::class, false)) {
    require_once __DIR__ . '/class-encypher-hash-media-planner.php';
}

final class WatermarkContinuity
{
    public const PROFILE = 'wm-continuity/1';
    public const PREPARED_PROTOCOL = 'encypher-prepared-signing/1';
    public const TRANSPORT = 'encypher-media-result/1';
    public const CONTENT_TYPE = 'application/vnd.encypher.media-result.v1';

    public const MAX_MANIFEST_BYTES = 8_388_608;
    public const MAX_CARRIER_BYTES = 8_388_608;
    public const MAX_BINDING_CANONICAL_BYTES = 1_048_576;
    public const MAX_BINDING_JSON_BYTES = 2_097_152;
    public const MAX_RESPONSE_BYTES = 25_165_824;
    public const MAX_PROOF_BYTES = 524_288;
    public const BMFF_REGION_BYTES = 8_388_608;
    public const MAX_RIFF_CHUNKS = 8192;

    public const MAX_METADATA_BYTES = 65_536;
    public const MAX_NORMALIZED_MEDIA_BYTES = 524_288_000;
    public const MAX_SIGNED_MEDIA_BYTES = 532_676_608;
    public const MAX_FRAME_BYTES = 532_742_148;

    /** Appended ID3v2.4 tag: 10-byte header plus the canonical 7-byte extended header. */
    public const ID3_TAG_HEADER_BYTES = 17;
    /** Appended ID3v2.4 tag footer. */
    public const ID3_TAG_FOOTER_BYTES = 10;

    /** Plugin error codes for the stable terminal continuity answers. */
    public const ERROR_PROOF_UNAVAILABLE = 'watermark_continuity_proof_unavailable';
    public const ERROR_UNSUPPORTED_VARIANT = 'watermark_continuity_unsupported_variant';
    public const ERROR_PROOF_INVALID = 'watermark_continuity_proof_invalid';
    public const ERROR_UPGRADE_REQUIRED = 'watermark_continuity_upgrade_required';

    /** Service detail code => [plugin code, HTTP status]. */
    private const TERMINAL_DETAIL_CODES = [
        'WATERMARK_CONTINUITY_PROOF_UNAVAILABLE' => [self::ERROR_PROOF_UNAVAILABLE, 410],
        'WATERMARK_CONTINUITY_UNSUPPORTED_VARIANT' => [self::ERROR_UNSUPPORTED_VARIANT, 422],
        'WATERMARK_CONTINUITY_PROOF_INVALID' => [self::ERROR_PROOF_INVALID, 409],
        'WATERMARK_CONTINUITY_UPGRADE_REQUIRED' => [self::ERROR_UPGRADE_REQUIRED, 409],
        'MEDIA_RESULT_UPGRADE_REQUIRED' => [self::ERROR_UPGRADE_REQUIRED, 409],
        'BINDING_INVALID' => [self::ERROR_UNSUPPORTED_VARIANT, 422],
        'BINDING_DIGEST_MISMATCH' => [self::ERROR_PROOF_INVALID, 409],
        'PLAN_GEOMETRY_MISMATCH' => [self::ERROR_PROOF_INVALID, 409],
    ];

    private const JSON_SAFE_MAX = 9_007_199_254_740_991;
    private const SHA256_PATTERN = '/\A[0-9a-f]{64}\z/';
    private const RIFF_FORMS = ['WAVE', 'WEBP', 'AVI '];
    private const COPY_CHUNK = 1_048_576;

    /** @var array<string,true> Temporary files this request owns. */
    private static array $owned_files = [];
    private static bool $shutdown_registered = false;

    /** The prepared-signing request selector for this profile. */
    public static function prepare_selector(): array
    {
        return ['type' => 'watermark_continuity', 'profile' => self::PROFILE];
    }

    /**
     * Whether the capability document advertises exactly this profile.
     * A missing member, enabled=false, another profile or protocol, or any
     * other maximum is unsupported. The server version is never consulted.
     *
     * @param mixed $capabilities
     */
    public static function capability_enabled($capabilities): bool
    {
        $member = is_array($capabilities) ? ($capabilities['watermark_continuity'] ?? null) : null;
        if (
            ! is_array($member)
            || self::sorted_keys($member) !== ['bmff_reserved_region_bytes', 'enabled', 'maximums', 'profile', 'protocols']
            || true !== $member['enabled']
            || self::PROFILE !== $member['profile']
            || [self::PREPARED_PROTOCOL] !== $member['protocols']
            || self::BMFF_REGION_BYTES !== $member['bmff_reserved_region_bytes']
            || ! is_array($member['maximums'])
        ) {
            return false;
        }
        return self::same_assoc($member['maximums'], [
            'manifest_bytes' => self::MAX_MANIFEST_BYTES,
            'carrier_bytes' => self::MAX_CARRIER_BYTES,
            'binding_canonical_bytes' => self::MAX_BINDING_CANONICAL_BYTES,
            'binding_json_bytes' => self::MAX_BINDING_JSON_BYTES,
            'response_bytes' => self::MAX_RESPONSE_BYTES,
            'proof_bytes' => self::MAX_PROOF_BYTES,
        ]);
    }

    /**
     * Whether the capability document advertises exactly the framed result
     * transport with its output limits.
     *
     * @param mixed $capabilities
     */
    public static function media_result_enabled($capabilities): bool
    {
        $member = is_array($capabilities) ? ($capabilities['media_result'] ?? null) : null;
        return is_array($member)
            && self::same_assoc($member, [
                'enabled' => true,
                'transport' => self::TRANSPORT,
                'metadata_bytes' => self::MAX_METADATA_BYTES,
                'normalized_media_bytes' => self::MAX_NORMALIZED_MEDIA_BYTES,
                'signed_media_bytes' => self::MAX_SIGNED_MEDIA_BYTES,
                'frame_bytes' => self::MAX_FRAME_BYTES,
            ]);
    }

    /**
     * Convert a stable terminal continuity refusal into the plugin's parked
     * error, or return null when the error is not one of them.
     */
    public static function terminal_error(\WP_Error $error): ?\WP_Error
    {
        if (self::is_terminal_code($error->get_error_code())) {
            return $error;
        }
        $data = $error->get_error_data();
        $detail = is_array($data) && is_array($data['detail'] ?? null) ? $data['detail'] : [];
        $code = is_string($detail['code'] ?? null) ? strtoupper(trim($detail['code'])) : '';
        if (! isset(self::TERMINAL_DETAIL_CODES[$code])) {
            return null;
        }
        [$plugin_code, $status] = self::TERMINAL_DETAIL_CODES[$code];
        return new \WP_Error(
            $plugin_code,
            self::terminal_message($plugin_code),
            [
                'status' => $status,
                'detail' => $detail,
                'terminal' => true,
            ]
        );
    }

    /** Whether a plugin error code is a parked terminal continuity answer. */
    public static function is_terminal_code(string $code): bool
    {
        return in_array($code, [self::ERROR_PROOF_UNAVAILABLE, self::ERROR_UNSUPPORTED_VARIANT, self::ERROR_PROOF_INVALID, self::ERROR_UPGRADE_REQUIRED], true);
    }

    public static function upgrade_required_error(string $reason): \WP_Error
    {
        return new \WP_Error(
            self::ERROR_UPGRADE_REQUIRED,
            __('This media carries an Encypher watermark, or a watermark was requested, and the connected Encypher service does not yet support re-signing it without a second watermark. Nothing was uploaded; signing resumes once the service is upgraded.', 'encypher-provenance'),
            ['status' => 426, 'reason' => $reason]
        );
    }

    private static function terminal_message(string $code): string
    {
        switch ($code) {
            case self::ERROR_PROOF_UNAVAILABLE:
                return __('Encypher no longer holds the evidence needed to re-sign this watermarked file without another watermark. Nothing was uploaded. Sign it again with an explicit complete-file upload to continue.', 'encypher-provenance');
            case self::ERROR_UNSUPPORTED_VARIANT:
                return __('This file uses a layout that watermark continuity cannot keep exactly, so it was left unchanged.', 'encypher-provenance');
            case self::ERROR_UPGRADE_REQUIRED:
                return __('The connected service does not support this verified media operation yet. The local file was left unchanged; retry after the service is upgraded.', 'encypher-provenance');
            default:
                return __('The stored watermark evidence for this file does not match it, so the file was left unchanged. Contact Encypher support.', 'encypher-provenance');
        }
    }

    // ---------------------------------------------------------------------
    // RIFF grouped-body binding
    // ---------------------------------------------------------------------

    /**
     * Decode a four-byte RIFF identifier the way the native signer does:
     * standard UTF-8, each maximal invalid subsequence replaced by U+FFFD.
     * Spaces and every valid byte are preserved.
     */
    public static function riff_name(string $fourcc): string
    {
        $out = '';
        $length = strlen($fourcc);
        $index = 0;
        while ($index < $length) {
            $byte = ord($fourcc[$index]);
            if ($byte < 0x80) {
                $out .= $fourcc[$index];
                ++$index;
                continue;
            }
            if ($byte >= 0xC2 && $byte <= 0xDF) {
                $need = 1;
                $low = 0x80;
                $high = 0xBF;
            } elseif (0xE0 === $byte) {
                $need = 2;
                $low = 0xA0;
                $high = 0xBF;
            } elseif (($byte >= 0xE1 && $byte <= 0xEC) || 0xEE === $byte || 0xEF === $byte) {
                $need = 2;
                $low = 0x80;
                $high = 0xBF;
            } elseif (0xED === $byte) {
                $need = 2;
                $low = 0x80;
                $high = 0x9F;
            } elseif (0xF0 === $byte) {
                $need = 3;
                $low = 0x90;
                $high = 0xBF;
            } elseif ($byte >= 0xF1 && $byte <= 0xF3) {
                $need = 3;
                $low = 0x80;
                $high = 0xBF;
            } elseif (0xF4 === $byte) {
                $need = 3;
                $low = 0x80;
                $high = 0x8F;
            } else {
                $out .= "\u{FFFD}";
                ++$index;
                continue;
            }
            $cursor = $index + 1;
            $valid = true;
            for ($step = 0; $step < $need; ++$step) {
                if ($cursor >= $length) {
                    $valid = false;
                    break;
                }
                $next = ord($fourcc[$cursor]);
                $min = 0 === $step ? $low : 0x80;
                $max = 0 === $step ? $high : 0xBF;
                if ($next < $min || $next > $max) {
                    $valid = false;
                    break;
                }
                ++$cursor;
            }
            if ($valid) {
                $out .= substr($fourcc, $index, $need + 1);
                $index += $need + 1;
            } else {
                $out .= "\u{FFFD}";
                $index = $cursor;
            }
        }
        return $out;
    }

    /** The exact 12-byte root header of a RIFF output of $output_size bytes. */
    public static function riff_header(string $form, int $output_size): string
    {
        return 'RIFF' . pack('V', $output_size - 8) . $form;
    }

    /**
     * Validate a RIFF geometry object strictly: the wire recipe when
     * $with_digests is false, the finalized binding when it is true.
     *
     * @param mixed $value
     * @return true|\WP_Error
     */
    public static function validate_riff_geometry($value, bool $with_digests)
    {
        $invalid = new \WP_Error('riff_binding_invalid', 'The RIFF continuity binding is malformed.');
        if (! is_array($value)) {
            return $invalid;
        }
        $expected = ['body_length', 'carrier_length', 'carrier_offset', 'chunks', 'form', 'output_size', 'type'];
        $expected = array_merge($expected, $with_digests ? ['body_digest', 'header_digest'] : ['algorithm']);
        sort($expected);
        if (self::sorted_keys($value) !== $expected || 'riff_boxes' !== $value['type']) {
            return $invalid;
        }
        if (! $with_digests && 'sha256' !== $value['algorithm']) {
            return $invalid;
        }
        if (
            $with_digests
            && (
                ! is_string($value['header_digest'])
                || ! is_string($value['body_digest'])
                || 1 !== preg_match(self::SHA256_PATTERN, $value['header_digest'])
                || 1 !== preg_match(self::SHA256_PATTERN, $value['body_digest'])
            )
        ) {
            return $invalid;
        }
        foreach (['output_size', 'carrier_offset', 'carrier_length', 'body_length'] as $field) {
            if (! self::json_safe_int($value[$field])) {
                return $invalid;
            }
        }
        if (! is_string($value['form']) || ! in_array($value['form'], self::RIFF_FORMS, true)) {
            return $invalid;
        }
        $chunks = $value['chunks'];
        if (! is_array($chunks) || ! self::is_list($chunks) || [] === $chunks || count($chunks) > self::MAX_RIFF_CHUNKS) {
            return $invalid;
        }
        $end = 12;
        foreach ($chunks as $chunk) {
            if (
                ! is_array($chunk)
                || self::sorted_keys($chunk) !== ['length', 'name', 'offset']
                || ! is_string($chunk['name'])
                || '' === $chunk['name']
                || strlen($chunk['name']) > 12
                || 1 !== preg_match('//u', $chunk['name'])
                || ! self::json_safe_int($chunk['offset'])
                || ! self::json_safe_int($chunk['length'])
                || $chunk['offset'] !== $end
                || $chunk['length'] < 8
                || 0 !== ($chunk['length'] & 1)
                || $chunk['length'] > self::JSON_SAFE_MAX - $end
            ) {
                return $invalid;
            }
            $end += $chunk['length'];
        }
        $carrier = $value['carrier_length'];
        if (
            $end !== 12 + $value['body_length']
            || $value['carrier_offset'] !== $end
            || $carrier < 8
            || 0 !== ($carrier & 1)
            || $carrier > self::MAX_CARRIER_BYTES
            || $value['output_size'] !== $end + $carrier
            || $value['output_size'] - 8 > 0xffffffff
        ) {
            return $invalid;
        }
        // A LIST uses its list type as the displayed box name. Therefore a
        // multi-chunk body may legitimately contain the name C2PA. The sole
        // LIST/C2PA body remains ambiguous with the carrier entry and matches
        // the native grammar's refusal.
        if (1 === count($chunks) && 'C2PA' === $chunks[0]['name']) {
            return $invalid;
        }
        return true;
    }

    /**
     * The canonical commitment preimage of a finalized RIFF binding.
     *
     * @return string|\WP_Error
     */
    public static function riff_commitment_preimage(array $binding)
    {
        $valid = self::validate_riff_geometry($binding, true);
        if (is_wp_error($valid)) {
            return $valid;
        }
        $preimage = "ENCY-WM-BIND\0" . chr(1) . chr(1)
            . pack('J', $binding['output_size'])
            . pack('J', $binding['carrier_offset'])
            . pack('J', $binding['carrier_length'])
            . pack('J', $binding['body_length'])
            . hex2bin($binding['header_digest'])
            . hex2bin($binding['body_digest'])
            . pack('N', strlen($binding['form'])) . $binding['form']
            . pack('N', count($binding['chunks']));
        foreach ($binding['chunks'] as $chunk) {
            $preimage .= pack('N', strlen($chunk['name'])) . $chunk['name']
                . pack('J', $chunk['offset'])
                . pack('J', $chunk['length']);
            if (strlen($preimage) > self::MAX_BINDING_CANONICAL_BYTES) {
                return new \WP_Error('riff_binding_invalid', 'The RIFF continuity binding exceeds its canonical size limit.');
            }
        }
        return $preimage;
    }

    /** @return string|\WP_Error Lowercase hex SHA-256 commitment. */
    public static function riff_commitment(array $binding)
    {
        $preimage = self::riff_commitment_preimage($binding);
        return is_wp_error($preimage) ? $preimage : hash('sha256', $preimage);
    }

    // ---------------------------------------------------------------------
    // Appended ID3v2.4 carrier (ID3-appended-GEOB/1)
    // ---------------------------------------------------------------------

    /** @return string|\WP_Error The 17 bound bytes before the GEOB frame. */
    public static function id3_appended_header(int $tag_length)
    {
        $size = self::id3_appended_body_size($tag_length);
        return is_wp_error($size)
            ? $size
            : 'ID3' . "\x04\x00\x50" . $size . "\x00\x00\x00\x07\x01\x40\x00";
    }

    /** @return string|\WP_Error The 10 bound footer bytes after the GEOB frame. */
    public static function id3_appended_footer(int $tag_length)
    {
        $size = self::id3_appended_body_size($tag_length);
        return is_wp_error($size) ? $size : '3DI' . "\x04\x00\x50" . $size;
    }

    /** @return string|\WP_Error */
    private static function id3_appended_body_size(int $tag_length)
    {
        $geob = $tag_length - self::ID3_TAG_HEADER_BYTES - self::ID3_TAG_FOOTER_BYTES;
        $body = $tag_length - 20;
        if ($geob <= 10 || $tag_length > self::MAX_CARRIER_BYTES || $body > 0x0fffffff) {
            return new \WP_Error('structure_invalid', 'The appended ID3 tag geometry is invalid.');
        }
        return self::synchsafe($body);
    }

    public static function synchsafe(int $value): string
    {
        return chr(($value >> 21) & 0x7f) . chr(($value >> 14) & 0x7f) . chr(($value >> 7) & 0x7f) . chr($value & 0x7f);
    }

    /** @return int|null */
    public static function synchsafe_decode(string $bytes): ?int
    {
        if (4 !== strlen($bytes)) {
            return null;
        }
        $value = 0;
        for ($index = 0; $index < 4; ++$index) {
            $byte = ord($bytes[$index]);
            if (0 !== ($byte & 0x80)) {
                return null;
            }
            $value = ($value << 7) | $byte;
        }
        return $value;
    }

    // ---------------------------------------------------------------------
    // Framed media result
    // ---------------------------------------------------------------------

    /**
     * Read and authenticate one framed result file before any media byte is
     * used: the metadata length and receipt are checked first, then the
     * media portion is hashed incrementally against the receipt.
     *
     * @param array{organization_id:string,operation_key:string,source_sha256:string,source_size:int,asset_id:string,media_type:string,mime_type:string,watermark_requested:bool,continuity:bool} $expected
     * @return array{receipt:array<string,mixed>,media_offset:int,media_size:int}|\WP_Error
     */
    public static function read_frame(string $path, array $expected, ?callable $heartbeat = null)
    {
        clearstatcache(true, $path);
        $size = @filesize($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Forbidden -- Size probe of this request's owned private temporary file. A false result returns media_result_read_failed below; @ keeps the warning's temp path out of rendered output.
        if (false === $size) {
            return new \WP_Error('media_result_read_failed', 'The framed media result could not be inspected.', ['status' => 503]);
        }
        if (! is_int($size) || $size < 4 || $size > self::MAX_FRAME_BYTES) {
            return self::frame_error('The framed media result has an invalid length.');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Forbidden -- Owned private temporary file streamed by the WordPress HTTP API. Failure returns media_result_read_failed below; @ keeps the warning's temp path out of rendered output.
        $handle = @fopen($path, 'rb');
        if (false === $handle) {
            return new \WP_Error('media_result_read_failed', 'The framed media result could not be opened.', ['status' => 503]);
        }
        try {
            $prefix = self::read_exact($handle, 4);
            if (null === $prefix) {
                return new \WP_Error('media_result_read_failed', 'The framed media result prefix could not be read.', ['status' => 503]);
            }
            $metadata_length = unpack('N', $prefix)[1];
            if ($metadata_length < 2 || $metadata_length > self::MAX_METADATA_BYTES || $metadata_length > $size - 4) {
                return self::frame_error('The framed media result metadata length is invalid.');
            }
            $metadata = self::read_exact($handle, $metadata_length);
            if (null === $metadata) {
                return new \WP_Error('media_result_read_failed', 'The framed media receipt could not be read.', ['status' => 503]);
            }
            if (! self::valid_utf8($metadata)) {
                return self::frame_error('The framed media result metadata is not UTF-8.');
            }
            $receipt = json_decode($metadata, true, 32);
            if (! is_array($receipt) || self::is_list($receipt)) {
                return self::frame_error('The framed media result metadata is not a JSON object.');
            }
            $valid = self::validate_receipt($receipt, $expected);
            if (is_wp_error($valid)) {
                return $valid;
            }
            $media_offset = 4 + $metadata_length;
            $media_size = $size - $media_offset;
            if ($media_size !== $receipt['size_bytes']) {
                return self::frame_error('The framed media result length does not match its receipt.');
            }
            $context = hash_init('sha256');
            $head = '';
            $remaining = $media_size;
            while ($remaining > 0) {
                if (null !== $heartbeat && ! $heartbeat()) {
                    return new \WP_Error('signing_lease_lost', 'The media signing lease is no longer active.');
                }
                $chunk = fread($handle, min(self::COPY_CHUNK, $remaining)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- bounded incremental hash of the owned result file.
                if (false === $chunk || '' === $chunk) {
                    return new \WP_Error('media_result_read_failed', 'The framed media result could not be read.', ['status' => 503]);
                }
                if (strlen($head) < 4096) {
                    $head .= substr($chunk, 0, 4096 - strlen($head));
                }
                hash_update($context, $chunk);
                $remaining -= strlen($chunk);
            }
            if (! hash_equals($receipt['signed_sha256'], hash_final($context))) {
                return self::frame_error('The framed media result does not match its receipt digest.');
            }
            if (! self::media_head_matches($head, $expected['media_type'])) {
                return self::frame_error('The framed media result is not the requested media type.');
            }
            return [
                'receipt' => $receipt,
                'media_offset' => $media_offset,
                'media_size' => $media_size,
            ];
        } finally {
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the read-only frame handle opened above on every validation outcome; the owned file itself is removed by release(). WP_Filesystem exposes no stream handle.
        }
    }

    /**
     * Validate a receipt against the immutable schema and this request.
     *
     * @param array<string,mixed> $receipt
     * @param array<string,mixed> $expected
     * @return true|\WP_Error
     */
    public static function validate_receipt(array $receipt, array $expected)
    {
        $allowed = [
            'transport', 'success', 'organization_id', 'identity_disclosure', 'operation_key', 'source_sha256',
            'source_size_bytes', 'generation_id', 'evidence_id', 'document_id', 'asset_id', 'media_type',
            'mime_type', 'c2pa_signed', 'c2pa_instance_id', 'manifest_sha256', 'signed_sha256', 'size_bytes',
            'watermark_applied', 'watermark_continuity_profile', 'verification', 'retention_expires_at',
            'manifest_disposition', 'manifest_url', 'provenance_reference', 'provenance_action',
            'verification_url', 'rights_snapshot_id', 'rights_evidence_id', 'rights_resolution_url',
            'signing_identity', 'bound_policy', 'file_metadata', 'metadata_sources', 'cawg_assertions_emitted',
            'cawg_identity_applied', 'cawg_identity_legal_name', 'ingredient_count', 'reused',
        ];
        $required = [
            'transport', 'success', 'organization_id', 'identity_disclosure', 'operation_key',
            'source_sha256', 'source_size_bytes', 'generation_id', 'evidence_id', 'document_id',
            'asset_id', 'media_type', 'mime_type', 'c2pa_signed', 'c2pa_instance_id',
            'manifest_sha256', 'signed_sha256', 'size_bytes', 'watermark_applied',
            'watermark_continuity_profile', 'verification', 'retention_expires_at',
            'manifest_disposition', 'manifest_url', 'provenance_reference', 'provenance_action',
            'verification_url', 'rights_snapshot_id', 'rights_evidence_id', 'rights_resolution_url',
            'signing_identity', 'bound_policy', 'file_metadata', 'metadata_sources',
            'cawg_assertions_emitted', 'cawg_identity_applied', 'cawg_identity_legal_name',
            'ingredient_count', 'reused',
        ];
        if ([] !== array_diff(array_keys($receipt), $allowed) || [] !== array_diff($required, array_keys($receipt))) {
            return self::frame_error('The framed media receipt has unexpected or missing fields.');
        }
        $string = static fn($value, int $max, int $min = 1): bool => is_string($value)
            && strlen($value) >= $min
            && strlen($value) <= $max;
        $optional_string = static fn(string $key, int $max): bool => ! array_key_exists($key, $receipt)
            || null === $receipt[$key]
            || $string($receipt[$key], $max, 0);
        $optional_object = static fn(string $key): bool => ! array_key_exists($key, $receipt)
            || null === $receipt[$key]
            || (is_array($receipt[$key]) && ([] === $receipt[$key] || ! self::is_list($receipt[$key])));
        $optional_bool = static fn(string $key): bool => array_key_exists($key, $receipt) && is_bool($receipt[$key]);

        $identity = $receipt['identity_disclosure'];
        $verification = $receipt['verification'];
        if (
            self::TRANSPORT !== $receipt['transport']
            || true !== $receipt['success']
            || true !== $receipt['c2pa_signed']
            || ! $string($receipt['organization_id'], 64)
            || ! $string($receipt['operation_key'], 128)
            || ! is_string($receipt['source_sha256']) || 1 !== preg_match(self::SHA256_PATTERN, $receipt['source_sha256'])
            || ! is_int($receipt['source_size_bytes']) || $receipt['source_size_bytes'] <= 0 || $receipt['source_size_bytes'] > 100_000_000
            || ! $string($receipt['generation_id'], 255)
            || ! $string($receipt['evidence_id'], 269)
            || $receipt['evidence_id'] !== 'content_media:' . $receipt['generation_id']
            || ! $string($receipt['document_id'], 255)
            || ! $string($receipt['asset_id'], 255)
            || ! in_array($receipt['media_type'], ['image', 'audio', 'video', 'document'], true)
            || ! $string($receipt['mime_type'], 255)
            || ! $string($receipt['c2pa_instance_id'], 255)
            || ! is_string($receipt['manifest_sha256']) || 1 !== preg_match(self::SHA256_PATTERN, $receipt['manifest_sha256'])
            || ! is_string($receipt['signed_sha256']) || 1 !== preg_match(self::SHA256_PATTERN, $receipt['signed_sha256'])
            || ! is_int($receipt['size_bytes']) || $receipt['size_bytes'] <= 0 || $receipt['size_bytes'] > self::MAX_SIGNED_MEDIA_BYTES
            || ! is_bool($receipt['watermark_applied'])
            || ! (null === ($receipt['watermark_continuity_profile'] ?? null) || self::PROFILE === $receipt['watermark_continuity_profile'])
            || self::sorted_keys($identity) !== ['kind', 'policy_version', 'public_identifier', 'public_name', 'status']
            || ! $string($identity['kind'] ?? null, 255)
            || ! $string($identity['policy_version'] ?? null, 255)
            || ! (null === $identity['public_name'] || $string($identity['public_name'], 1024))
            || ! (null === $identity['public_identifier'] || $string($identity['public_identifier'], 2048))
            || ! (null === $identity['status'] || $string($identity['status'], 255))
            || ! is_array($verification)
            || self::sorted_keys($verification) !== ['detected', 'engine', 'instance_id', 'pinned_revision', 'policy', 'policy_sha256', 'route', 'valid', 'version']
            || true !== $verification['detected']
            || true !== $verification['valid']
            || ! $string($verification['instance_id'], 255)
            || $verification['instance_id'] !== $receipt['c2pa_instance_id']
            || ! in_array($verification['route'], ['public_ordinary', 'private_retained', 'public_detached', 'private_detached'], true)
            || ! in_array($verification['engine'], ['encypher-c2pa', 'c2pa-validate'], true)
            || ! $string($verification['version'], 64)
            || ! is_string($verification['pinned_revision'])
            || 1 !== preg_match('/\A(?:[0-9a-f]{40}|[0-9a-f]{64})\z/', $verification['pinned_revision'])
            || ! $string($verification['policy'], 128)
            || ! is_string($verification['policy_sha256'])
            || 1 !== preg_match(self::SHA256_PATTERN, $verification['policy_sha256'])
            || ! is_string($receipt['retention_expires_at'])
            || ! self::zoned_timestamp($receipt['retention_expires_at'])
            || ! in_array($receipt['manifest_disposition'], ['embedded', 'external'], true)
            || ! $optional_string('manifest_url', 2048)
            || ! $optional_string('provenance_action', 256)
            || ! $optional_string('verification_url', 2048)
            || ! $optional_string('rights_snapshot_id', 255)
            || ! $optional_string('rights_evidence_id', 255)
            || ! $optional_string('rights_resolution_url', 2048)
            || ! $optional_string('cawg_identity_legal_name', 1024)
            || ! (null === ($receipt['provenance_reference'] ?? null) || in_array($receipt['provenance_reference'], ['xmp', 'font'], true))
            || ! $optional_object('signing_identity')
            || ! $optional_object('bound_policy')
            || ! $optional_object('file_metadata')
            || ! $optional_object('metadata_sources')
            || ! $optional_bool('cawg_identity_applied')
            || ! $optional_bool('reused')
            || ! is_int($receipt['ingredient_count']) || $receipt['ingredient_count'] < 0 || $receipt['ingredient_count'] > 100
            || ! is_array($receipt['cawg_assertions_emitted'])
            || ! self::is_list($receipt['cawg_assertions_emitted'])
            || count($receipt['cawg_assertions_emitted']) > 100
            || [] !== array_filter($receipt['cawg_assertions_emitted'], static fn($item): bool => ! is_string($item))
        ) {
            return self::frame_error('The framed media receipt is invalid.');
        }
        $identity_checks = [
            'organization_id' => '' !== (string) ($expected['organization_id'] ?? '')
                && hash_equals((string) $expected['organization_id'], $receipt['organization_id']),
            'operation_key' => hash_equals((string) ($expected['operation_key'] ?? ''), $receipt['operation_key']),
            'source_sha256' => hash_equals((string) ($expected['source_sha256'] ?? ''), $receipt['source_sha256']),
            'source_size' => (int) ($expected['source_size'] ?? -1) === $receipt['source_size_bytes'],
            'asset_id' => '' !== (string) ($expected['asset_id'] ?? '')
                && hash_equals((string) $expected['asset_id'], $receipt['asset_id']),
            'media_type' => hash_equals((string) ($expected['media_type'] ?? ''), $receipt['media_type']),
            'mime_type' => hash_equals((string) ($expected['mime_type'] ?? ''), $receipt['mime_type']),
        ];
        $identity_mismatches = array_keys(array_filter(
            $identity_checks,
            static fn(bool $matches): bool => ! $matches
        ));
        if ([] !== $identity_mismatches) {
            return new \WP_Error(
                'media_result_identity_mismatch',
                __('The signed media result does not belong to this request, so it was not saved.', 'encypher-provenance'),
                ['status' => 502, 'mismatched_fields' => $identity_mismatches]
            );
        }
        $profile = $receipt['watermark_continuity_profile'] ?? null;
        if (! empty($expected['watermark_requested']) && (true !== $receipt['watermark_applied'] || self::PROFILE !== $profile)) {
            return new \WP_Error(
                'encypher_watermark_not_applied',
                __('Encypher did not apply the requested watermark with continuity evidence, so the returned media was not saved.', 'encypher-provenance'),
                ['status' => 502]
            );
        }
        if (empty($expected['watermark_requested']) && true === $receipt['watermark_applied']) {
            return new \WP_Error(
                'watermark_result_invalid',
                __('Encypher returned an unrequested watermark, so the returned media was not saved.', 'encypher-provenance'),
                ['status' => 502]
            );
        }
        if (true === $receipt['watermark_applied'] && ! empty($expected['continuity']) && self::PROFILE !== $profile) {
            return new \WP_Error(
                'watermark_continuity_ack_missing',
                __('Encypher returned watermarked media without continuity evidence, so it was not saved.', 'encypher-provenance'),
                ['status' => 502]
            );
        }
        if (null !== $profile && true !== $receipt['watermark_applied']) {
            return self::frame_error('An unmarked media receipt cannot claim continuity evidence.');
        }
        $route = $receipt['verification']['route'];
        $disposition = $receipt['manifest_disposition'];
        if (
            ('external' === $disposition && ! in_array($route, ['public_detached', 'private_detached'], true))
            || ('embedded' === $disposition && in_array($route, ['public_detached', 'private_detached'], true))
        ) {
            return self::frame_error('The verifier route does not match the media manifest disposition.');
        }
        // A marked continuity output is accepted only on the public ordinary
        // verifier's verdict over the embedded file; retained or detached
        // routes serve existing unmarked formats only.
        if (null !== $profile && ('embedded' !== $disposition || 'public_ordinary' !== $route)) {
            return self::frame_error('A watermarked continuity result must be verified by the public ordinary verifier.');
        }
        return true;
    }

    /** Whether the first media bytes are the requested media family. */
    private static function media_head_matches(string $head, string $media_type): bool
    {
        if (1 === preg_match('/\A\s*(?:<!doctype\s+html|<html\b|<script\b|<\?php)/i', $head)) {
            return false;
        }
        if (str_starts_with($head, "\xFF\xD8\xFF") || str_starts_with($head, "\x89PNG\x0D\x0A\x1A\x0A")
            || str_starts_with($head, 'GIF8') || str_starts_with($head, "II\x2A\x00") || str_starts_with($head, "MM\x00\x2A")
            || (str_starts_with($head, 'RIFF') && 'WEBP' === substr($head, 8, 4))
            || str_starts_with($head, "\x00\x00\x00\x0CJXL \x0D\x0A\x87\x0A") || str_starts_with($head, "\xFF\x0A")
        ) {
            return 'image' === $media_type;
        }
        if (str_starts_with($head, 'ID3') || str_starts_with($head, 'fLaC') || str_starts_with($head, 'OggS')
            || (str_starts_with($head, 'RIFF') && 'WAVE' === substr($head, 8, 4))
            || (str_starts_with($head, 'FORM') && in_array(substr($head, 8, 4), ['AIFF', 'AIFC'], true))
            || (isset($head[1]) && "\xFF" === $head[0] && 0xE0 === (ord($head[1]) & 0xE0))
        ) {
            return 'audio' === $media_type;
        }
        if (str_starts_with($head, 'RIFF') && 'AVI ' === substr($head, 8, 4)) {
            return 'video' === $media_type;
        }
        if (strlen($head) >= 12 && 'ftyp' === substr($head, 4, 4)) {
            $brand = substr($head, 8, 4);
            if (in_array($brand, ['avif', 'avis', 'heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'mif1', 'msf1'], true)) {
                return 'image' === $media_type;
            }
            if (in_array($brand, ['M4A ', 'M4B ', 'F4A '], true)) {
                return 'audio' === $media_type;
            }
            return 'video' === $media_type || 'audio' === $media_type;
        }
        if (str_starts_with($head, '%PDF-')) {
            return 'document' === $media_type;
        }
        return false;
    }

    // ---------------------------------------------------------------------
    // Owned temporary files
    // ---------------------------------------------------------------------

    /**
     * Create one private temporary file owned by this request. A fatal stop
     * or timeout still removes it through the shutdown handler.
     *
     * @return string|\WP_Error
     */
    public static function owned_temp_file(string $prefix)
    {
        $directory = rtrim((string) (function_exists('get_temp_dir') ? get_temp_dir() : sys_get_temp_dir()), '/\\');
        $path = tempnam($directory, $prefix); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_tempnam -- private local temporary file owned by this signing operation.
        if (false === $path) {
            return new \WP_Error('media_temp_failed', 'Could not create a private temporary file for the signed media result.', ['status' => 507]);
        }
        self::$owned_files[$path] = true;
        if (! self::$shutdown_registered) {
            self::$shutdown_registered = true;
            register_shutdown_function([self::class, 'release_all']);
        }
        if (! @chmod($path, 0600)) { // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.chmod_chmod,Generic.PHP.NoSilencedErrors.Forbidden -- The result file must remain private. Failure releases the file and returns media_temp_failed; @ keeps the warning's temp path out of rendered output.
            self::release($path);
            return new \WP_Error('media_temp_failed', 'Could not make the signed media result file private.', ['status' => 507]);
        }
        return $path;
    }

    /** Remove one owned temporary file. Paths this request does not own are ignored. */
    public static function release(string $path): void
    {
        if ('' === $path || ! isset(self::$owned_files[$path])) {
            return;
        }
        unset(self::$owned_files[$path]);
        if (file_exists($path)) {
            @unlink($path); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink,Generic.PHP.NoSilencedErrors.Forbidden -- Removes only this request's own 0600 temporary file. file_exists excludes the missing-file case; a residual failure has no in-request recovery, and @ keeps its temp path out of rendered output and shutdown logs.
        }
    }

    /** Shutdown handler: remove every owned temporary file still present. */
    public static function release_all(): void
    {
        foreach (array_keys(self::$owned_files) as $path) {
            self::release($path);
        }
    }

    /** @return list<string> */
    public static function owned_paths(): array
    {
        return array_keys(self::$owned_files);
    }

    /**
     * PHP memory left for the multipart upload: the source, its body copy and
     * one transport copy must all fit before any byte is read.
     */
    public static function upload_memory_error(int $source_size): ?\WP_Error
    {
        $limit = self::memory_limit_bytes();
        if (null === $limit) {
            return null;
        }
        $required = 3 * $source_size + 16 * 1_048_576;
        if ($limit - memory_get_usage(true) < $required) {
            return new \WP_Error(
                'media_result_capacity',
                __('This server does not have enough PHP memory to upload this media item for signing. Nothing was changed.', 'encypher-provenance'),
                ['status' => 507, 'required_bytes' => $required]
            );
        }
        return null;
    }

    private static function memory_limit_bytes(): ?int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ('' === $raw || '-1' === $raw) {
            return null;
        }
        $unit = strtolower(substr($raw, -1));
        $value = (int) $raw;
        $multiplier = match ($unit) {
            'g' => 1_073_741_824,
            'm' => 1_048_576,
            'k' => 1024,
            default => 1,
        };
        return $value * $multiplier;
    }

    // ---------------------------------------------------------------------
    // Small helpers
    // ---------------------------------------------------------------------

    private static function frame_error(string $message): \WP_Error
    {
        return new \WP_Error('media_result_invalid', $message, ['status' => 502]);
    }

    /** PHP 8.0 has no array_is_list(). */
    private static function is_list(array $value): bool
    {
        $expected = 0;
        foreach ($value as $key => $unused) {
            if ($key !== $expected) {
                return false;
            }
            ++$expected;
        }
        return true;
    }

    /** @return list<string> */
    private static function sorted_keys(array $value): array
    {
        $keys = array_map('strval', array_keys($value));
        sort($keys);
        return $keys;
    }

    private static function same_assoc(array $actual, array $expected): bool
    {
        if (self::sorted_keys($actual) !== self::sorted_keys($expected)) {
            return false;
        }
        foreach ($expected as $key => $value) {
            if ($actual[$key] !== $value) {
                return false;
            }
        }
        return true;
    }

    /** @param mixed $value */
    private static function json_safe_int($value): bool
    {
        return is_int($value) && $value >= 0 && $value <= self::JSON_SAFE_MAX;
    }

    private static function valid_utf8(string $value): bool
    {
        return 1 === preg_match('//u', $value);
    }

    private static function zoned_timestamp(string $value): bool
    {
        if (1 !== preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})\z/', $value)) {
            return false;
        }
        try {
            $expires_at = new \DateTimeImmutable($value);
        } catch (\Exception $error) {
            return false;
        }
        // A replay receipt that has already crossed its delivery-retention
        // fence cannot authorize a local byte replacement, even if an
        // intermediary or stale cache still serves the old frame.
        return $expires_at->getTimestamp() > time();
    }

    /** @param resource $handle */
    private static function read_exact($handle, int $length): ?string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            $part = fread($handle, $length - strlen($bytes)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- bounded read of the owned result file.
            if (false === $part || '' === $part) {
                return null;
            }
            $bytes .= $part;
        }
        return $bytes;
    }
}

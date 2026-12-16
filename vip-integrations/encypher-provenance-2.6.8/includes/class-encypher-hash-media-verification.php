<?php
/**
 * Extract compact public verification evidence from already bounded bytes.
 *
 * This helper computes hashes, not signature, integrity or trust verdicts.
 * Unsupported or ambiguous carriers stay on the published full-file path.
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

class HashMediaVerification
{
    private const MAX_EXCLUSIONS = 64;
    private const MAX_PNG_CHUNKS = 8192;

    /** Return a complete /public/verify/local request, never a local verdict. */
    public static function evidence(string $data, string $mime_type, string $filename): ?array
    {
        if ('' === $filename || strlen($filename) > 255 || strlen($mime_type) > 255) {
            return null;
        }
        if ("\x89PNG\r\n\x1a\n" === substr($data, 0, 8)) {
            $carrier = self::png_carrier($data);
            $mime = 'image/png';
            $format = 'png';
        } elseif ("\xff\xd8" === substr($data, 0, 2)) {
            $carrier = self::jpeg_carrier($data);
            $mime = 'image/jpeg';
            $format = 'jpeg';
        } else {
            return null;
        }
        if (null === $carrier) {
            return null;
        }
        $digest = self::digest_excluding($data, $carrier['exclusions']);
        if (null === $digest) {
            return null;
        }
        return [
            'protocol' => 'encypher-public-local-verification/1',
            'file' => [
                'name' => $filename,
                'declared_mime' => $mime_type,
                'sniffed_mime' => $mime,
                'sniffed_format' => $format,
                'size_bytes' => strlen($data),
                'sha256' => hash('sha256', $data),
            ],
            'c2pa' => [
                // Preserve the complete signed store, including any embedded thumbnails or previews.
                // Compact evidence omits the original asset, not all image content.
                'manifest_store_b64' => base64_encode($carrier['store']),
                'manifest_store_sha256' => hash('sha256', $carrier['store']),
            ],
            'binding' => [
                'algorithm' => 'c2pa.hash.data',
                'digest' => $digest,
                'exclusions' => $carrier['exclusions'],
            ],
        ];
    }

    /** Rehash the same snapshot with the service's data-hash recipe. */
    public static function rehash(array $request, string $data, array $recipe): ?array
    {
        if ('c2pa.hash.data' !== ($recipe['algorithm'] ?? null) || ! isset($recipe['exclusions']) || ! is_array($recipe['exclusions'])) {
            return null;
        }
        $digest = self::digest_excluding($data, $recipe['exclusions']);
        if (null === $digest) {
            return null;
        }
        $request['binding'] = [
            'algorithm' => 'c2pa.hash.data',
            'digest' => $digest,
            // Preserve the signed recipe's order; sorting is only for hashing.
            'exclusions' => $recipe['exclusions'],
        ];
        return $request;
    }

    /** Validate before arithmetic; hash only the included snapshot slices. */
    private static function digest_excluding(string $data, array $exclusions): ?string
    {
        if (count($exclusions) > self::MAX_EXCLUSIONS || ! array_is_list($exclusions)) {
            return null;
        }
        $size = strlen($data);
        foreach ($exclusions as $range) {
            if (! is_array($range) || ! isset($range['start'], $range['length'])
                || ! is_int($range['start']) || ! is_int($range['length'])
                || $range['start'] < 0 || $range['length'] < 0
                || $range['start'] > $size || $range['length'] > $size - $range['start']) {
                return null;
            }
        }
        usort($exclusions, static function (array $left, array $right): int {
            return $left['start'] <=> $right['start'];
        });
        $cursor = 0;
        $hash = hash_init('sha256');
        foreach ($exclusions as $range) {
            if ($range['start'] < $cursor) {
                return null;
            }
            if ($range['start'] > $cursor) {
                hash_update($hash, substr($data, $cursor, $range['start'] - $cursor));
            }
            $cursor = $range['start'] + $range['length'];
        }
        if ($cursor < $size) {
            hash_update($hash, substr($data, $cursor));
        }
        return hash_final($hash);
    }

    /** @return array{store:string,exclusions:array}|null */
    private static function png_carrier(string $data): ?array
    {
        $size = strlen($data);
        $position = 8;
        $chunks = 0;
        $carrier = null;
        $seen_idat = false;
        while ($size - $position >= 12) {
            if (++$chunks > self::MAX_PNG_CHUNKS) {
                return null;
            }
            $length = unpack('Nlength', substr($data, $position, 4))['length'];
            if ($length > $size - $position - 12) {
                return null;
            }
            $kind = substr($data, $position + 4, 4);
            if (1 !== preg_match('/^[A-Za-z]{2}[A-Z][A-Za-z]$/D', $kind)) {
                return null;
            }
            $end = $position + 12 + $length;
            if (hash('crc32b', substr($data, $position + 4, $length + 4), true) !== substr($data, $end - 4, 4)) {
                return null;
            }
            if (1 === $chunks && ('IHDR' !== $kind || 13 !== $length)) {
                return null;
            }
            if ('IHDR' === $kind && 1 !== $chunks) {
                return null;
            }
            if ('caBX' === $kind) {
                if (null !== $carrier) {
                    return null;
                }
                $store = substr($data, $position + 8, $length);
                if (! HashMediaPlanner::is_complete_manifest_store($store)) {
                    return null;
                }
                $carrier = [
                    'store' => $store,
                    // Length, type, payload and CRC all belong to the carrier.
                    'exclusions' => [['start' => $position, 'length' => $length + 12]],
                ];
            } elseif ('IDAT' === $kind) {
                $seen_idat = true;
            } elseif ('IEND' === $kind) {
                return 0 === $length && $end === $size && $seen_idat ? $carrier : null;
            }
            $position = $end;
        }
        return null;
    }

    /** @return array{store:string,exclusions:array}|null */
    private static function jpeg_carrier(string $data): ?array
    {
        $size = strlen($data);
        if ("\xff\xd9" !== substr($data, -2)) {
            return null;
        }
        // Reuse the planner's bounded marker/family parser over these exact
        // bytes. No paths, fetches, stored digests or second JUMBF parser.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The planner needs a seekable in-memory stream over the already bounded snapshot; no filesystem path or network access is involved.
        $handle = fopen('php://memory', 'w+b');
        if (false === $handle) {
            return null;
        }
        try {
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Populate only the in-memory planner stream with the already bounded snapshot; no filesystem writes or egress.
            if (fwrite($handle, $data) !== $size) {
                return null;
            }
            $geometry = HashMediaPlanner::jpeg_geometry($handle, $size);
        } finally {
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the in-memory planner stream on every outcome; WP_Filesystem has no equivalent stream handle.
        }
        if (is_wp_error($geometry) || 1 !== count($geometry['deletes'])) {
            return null;
        }
        [$start, $length] = $geometry['deletes'][0];
        $end = $start + $length;

        // The planner deliberately ignores incomplete APP11 families when
        // preparing a replacement. Verification must instead fall back when
        // a second JP candidate is incomplete or otherwise ambiguous.
        $structure = $geometry['structure'];
        for ($index = 1, $count = count($structure); $index < $count; ++$index) {
            $offset = $structure[$index][0];
            $code = ord($data[$offset + 1]);
            if (0xeb === $code) {
                $segment_length = unpack('nlength', substr($data, $offset + 2, 2))['length'];
                if ($segment_length >= 4 && 'JP' === substr($data, $offset + 4, 2)
                    && ($offset < $start || $offset >= $end)) {
                    return null;
                }
            }
            if (0xda === $code) {
                if ($size - $offset < 6) {
                    return null;
                }
                $scan_length = unpack('nlength', substr($data, $offset + 2, 2))['length'];
                if ($scan_length < 2 || $scan_length > $size - $offset - 4) {
                    return null;
                }
                break;
            }
            if (0xd9 === $code) {
                if ($offset !== $size - 2) {
                    return null;
                }
                break;
            }
            if (0x01 !== $code && ($code < 0xd0 || $code > 0xd7)) {
                ++$index; // Skip the planner's segment-length structure entry.
            }
        }

        // Geometry supplies one complete family. Each packet repeats the
        // outer JUMBF header; retain that header only on its first fragment.
        $header_length = 1 === unpack('Nlength', substr($data, $start + 12, 4))['length'] ? 16 : 8;
        $store = substr($data, $start + 12, $header_length);
        $position = $start;
        while ($position < $end) {
            $packet_length = unpack('nlength', substr($data, $position + 2, 2))['length'] + 2;
            $store .= substr($data, $position + 12 + $header_length, $packet_length - 12 - $header_length);
            $position += $packet_length;
        }
        if (! HashMediaPlanner::is_complete_manifest_store($store)) {
            return null;
        }
        return ['store' => $store, 'exclusions' => [['start' => $start, 'length' => $length]]];
    }
}

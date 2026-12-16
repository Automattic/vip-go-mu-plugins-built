<?php
/**
 * Lightweight C2PA JUMBF detection for uploaded media files.
 *
 * Detects whether a file contains an embedded C2PA manifest by scanning
 * for JUMBF box signatures. Does not parse the manifest contents.
 *
 * JPEG: Scans for APP11 markers (0xFF 0xEB) containing JUMBF superbox
 *       with the "JP" signature (ISO 19566-5) and "c2pa" box type.
 * ISO BMFF (MP4, MOV, M4A, HEIC, HEIF, AVIF): Walks top-level boxes for the
 *       C2PA "uuid" box (user type d8fec3d6-1b0e-483c-9297-5828877ec481)
 *       carrying a JUMBF manifest store, or a bare top-level "jumb" box.
 * Other formats: Byte-level scan for JUMBF magic in first 256KB.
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

class C2paDetector
{
    /**
     * JUMBF superbox type code (ASCII "jumb").
     */
    private const JUMBF_BOX_TYPE = 'jumb';

    /**
     * C2PA manifest box type label (ASCII "c2pa").
     */
    private const C2PA_BOX_LABEL = 'c2pa';

    /**
     * JUMBF description-box UUID of a C2PA manifest store ("c2pa" plus the
     * ISO 19566-5 suffix).
     */
    private const JUMBF_STORE_UUID_HEX = '6332706100110010800000aa00389b71';

    /**
     * C2PA box FullBox version/flags (both zero) and the "manifest" purpose.
     * The 64-bit merkle offset and then the manifest store follow.
     */
    private const BMFF_C2PA_MANIFEST_PREFIX = "\x00\x00\x00\x00manifest\x00";

    /**
     * Top-level boxes walked before giving up. Walking reads only box
     * headers, so a carrier placed after a large mdat is still reached.
     */
    private const MAX_BMFF_TOP_LEVEL_BOXES = 4096;

    /**
     * JPEG APP11 marker (0xFF 0xEB) - used for JUMBF embedding per ISO 19566-5.
     */
    private const JPEG_APP11_MARKER = "\xFF\xEB";

    /**
     * JPEG SOI marker (0xFF 0xD8) - Start of Image.
     */
    private const JPEG_SOI = "\xFF\xD8";

    /**
     * Maximum bytes to scan for JUMBF detection in non-JPEG files.
     */
    private const MAX_SCAN_BYTES = 262144; // 256 KB

    /**
     * MIME types supported for C2PA detection.
     */
    private const SUPPORTED_MIMES = [
        'image/jpeg',
        'image/jpg',
        'image/png',
        'image/webp',
        'image/avif',
        'image/heic',
        'image/heif',
        'image/heic-sequence',
        'image/heif-sequence',
        'image/tiff',
        'image/gif',
        'video/mp4',
        'video/quicktime',
        'video/x-m4v',
        'video/3gpp',
        'video/3gpp2',
        'audio/mp4',
        'audio/x-m4a',
        'audio/m4a',
        'audio/mpeg',
        'audio/aac',
        'audio/x-aac',
        'audio/wav',
        'audio/x-wav',
        'audio/wave',
        'audio/flac',
        'audio/x-flac',
    ];

    /**
     * JPEG-specific MIME types.
     */
    private const JPEG_MIMES = ['image/jpeg', 'image/jpg'];

    /**
     * ISO BMFF container MIME types (use box-level scanning).
     */
    private const ISO_BMFF_MIMES = [
        'image/avif',
        'image/heic',
        'image/heif',
        'image/heic-sequence',
        'image/heif-sequence',
        'video/mp4',
        'video/quicktime',
        'video/x-m4v',
        'video/3gpp',
        'video/3gpp2',
        'audio/mp4',
        'audio/x-m4a',
        'audio/m4a',
    ];

    /**
     * MIME types that name either an ISO BMFF file or something else.
     * WordPress labels .m4a and .m4b uploads audio/mpeg, the MP3 type; only
     * a file that opens with an ftyp box is walked as ISO BMFF.
     */
    private const BMFF_SNIFF_MIMES = [
        'audio/mpeg',
    ];

    /**
     * PNG MIME types (C2PA stored in a "caBX" chunk).
     */
    private const PNG_MIMES = ['image/png'];

    /**
     * RIFF container MIME types (WebP/WAV; C2PA stored in a "C2PA" chunk).
     */
    private const RIFF_MIMES = [
        'image/webp',
        'audio/wav',
        'audio/x-wav',
        'audio/wave',
    ];

    /**
     * PNG chunk type carrying a C2PA JUMBF box (ASCII "caBX").
     */
    private const PNG_C2PA_CHUNK = 'caBX';

    /**
     * RIFF chunk FourCC carrying a C2PA JUMBF box (ASCII "C2PA").
     */
    private const RIFF_C2PA_CHUNK = 'C2PA';

    /**
     * Detect whether a file contains C2PA JUMBF data.
     *
     * @param string      $file_path Absolute path to the file.
     * @param string|null $mime_type Optional MIME type hint. If null, detection
     *                               uses format-agnostic byte scanning.
     *
     * @return bool True if C2PA JUMBF markers are found.
     */
    public static function detect_jumbf(string $file_path, ?string $mime_type = null): bool
    {
        if (! file_exists($file_path) || ! is_readable($file_path)) {
            return false;
        }

        $file_size = filesize($file_path);
        if ($file_size === false || $file_size < 16) {
            return false;
        }

        // Route to format-specific scanner when MIME is known.
        if ($mime_type !== null) {
            $mime_lower = strtolower($mime_type);

            if (! in_array($mime_lower, self::SUPPORTED_MIMES, true)) {
                return false;
            }

            if (in_array($mime_lower, self::JPEG_MIMES, true)) {
                return self::detect_jumbf_in_jpeg($file_path);
            }

            if (in_array($mime_lower, self::ISO_BMFF_MIMES, true)) {
                return self::detect_jumbf_in_iso_bmff($file_path, $file_size);
            }

            if (in_array($mime_lower, self::BMFF_SNIFF_MIMES, true)) {
                return self::starts_with_ftyp($file_path)
                    && self::detect_jumbf_in_iso_bmff($file_path, $file_size);
            }

            if (in_array($mime_lower, self::PNG_MIMES, true)) {
                return self::detect_jumbf_in_png($file_path, $file_size);
            }

            if (in_array($mime_lower, self::RIFF_MIMES, true)) {
                return self::detect_jumbf_in_riff($file_path, $file_size);
            }
        }

        // Fallback: generic byte scan for JUMBF box type.
        return self::detect_jumbf_generic($file_path, $file_size);
    }

    /**
     * Detect C2PA provenance and return a richer result.
     *
     * Performs the same lightweight presence scan as {@see detect_jumbf()}
     * and, when a manifest is present, makes a best-effort, dependency-free
     * attempt to surface the active manifest label and claim_generator from
     * the scanned JUMBF bytes (no full CBOR/COSE parse).
     *
     * @param string      $file_path Absolute path to the file.
     * @param string|null $mime_type Optional MIME type hint.
     *
     * @return array{
     *     detected: bool,
     *     format: ?string,
     *     manifest_present: bool,
     *     active_manifest_label: ?string,
     *     claim_generator: ?string
     * }
     */
    public static function detect(string $file_path, ?string $mime_type = null): array
    {
        $result = [
            'detected' => false,
            'format' => $mime_type !== null ? strtolower($mime_type) : null,
            'manifest_present' => false,
            'active_manifest_label' => null,
            'claim_generator' => null,
        ];

        if (! file_exists($file_path) || ! is_readable($file_path)) {
            return $result;
        }

        $file_size = filesize($file_path);
        if ($file_size === false || $file_size < 16) {
            return $result;
        }

        $carrier = null;
        $bmff_route = false;
        if (null !== $mime_type) {
            $mime_lower = strtolower($mime_type);
            if (in_array($mime_lower, self::ISO_BMFF_MIMES, true)) {
                $bmff_route = true;
            } elseif (in_array($mime_lower, self::BMFF_SNIFF_MIMES, true) && self::starts_with_ftyp($file_path)) {
                $bmff_route = true;
            }
            if ($bmff_route) {
                $carrier = self::locate_c2pa_carrier_in_iso_bmff($file_path, $file_size);
            }
        }

        if (($bmff_route && null === $carrier)
            || (! $bmff_route && ! self::detect_jumbf($file_path, $mime_type))) {
            return $result;
        }

        $result['detected'] = true;
        $result['manifest_present'] = true;

        $hints = self::extract_manifest_hints($file_path, $file_size, $carrier);
        $result['active_manifest_label'] = $hints['label'];
        $result['claim_generator'] = $hints['claim_generator'];

        return $result;
    }

    /**
     * Detect JUMBF in a JPEG file by scanning APP11 markers.
     *
     * JPEG structure: SOI (FF D8) followed by marker segments.
     * Each marker: FF xx (2 bytes) + length (2 bytes big-endian, includes length bytes).
     * APP11 = FF EB. C2PA JUMBF lives inside APP11 segments.
     */
    private static function detect_jumbf_in_jpeg(string $file_path): bool
    {
        $data = file_get_contents($file_path, false, null, 0, self::MAX_SCAN_BYTES); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Bounded parser input; VIP may fetch the underlying object remotely.
        if ($data === false || strlen($data) < 4) {
            return false;
        }

        // Verify JPEG SOI.
        if (substr($data, 0, 2) !== self::JPEG_SOI) {
            return false;
        }

        $pos = 2;
        $len = strlen($data);

        while ($pos < $len - 1) {
            // Each marker starts with 0xFF.
            if ($data[$pos] !== "\xFF") {
                $pos++;
                continue;
            }

            $marker_type = ord($data[$pos + 1]);

            // SOS (0xDA) marks start of scan data - no more markers after this.
            if ($marker_type === 0xDA) {
                break;
            }

            // Skip standalone markers (RST0-RST7, SOI, EOI, TEM).
            if (($marker_type >= 0xD0 && $marker_type <= 0xD9) || $marker_type === 0x01) {
                $pos += 2;
                continue;
            }

            // Read segment length (2 bytes big-endian, includes the length field).
            if ($pos + 3 >= $len) {
                break;
            }
            $seg_length = (ord($data[$pos + 2]) << 8) | ord($data[$pos + 3]);
            if ($seg_length < 2) {
                break;
            }

            // APP11 (0xEB) - check for JUMBF content.
            if ($marker_type === 0xEB) {
                $seg_start = $pos + 4; // after marker + length
                $seg_data_len = $seg_length - 2;
                if ($seg_data_len > 0 && $seg_start + $seg_data_len <= $len) {
                    $segment = substr($data, $seg_start, min($seg_data_len, 128));
                    // Look for "jumb" or "c2pa" in the segment.
                    if (strpos($segment, self::JUMBF_BOX_TYPE) !== false
                        || strpos($segment, self::C2PA_BOX_LABEL) !== false) {
                        return true;
                    }
                }
            }

            // Advance past this marker segment.
            $pos += 2 + $seg_length;
        }

        return false;
    }

    /**
     * Detect a C2PA manifest store in an ISO BMFF file (MP4, MOV, M4A,
     * HEIC, HEIF, AVIF).
     *
     * Walks top-level boxes, reading only headers, up to
     * MAX_BMFF_TOP_LEVEL_BOXES. Box structure: [4-byte size][4-byte type],
     * where size 1 means a 64-bit size follows and size 0 means the box runs
     * to the end of the file. A box that claims more bytes than the file
     * holds ends the walk. The C2PA carrier is a "uuid" box with the C2PA
     * user type; a bare top-level "jumb" box is accepted as a secondary form.
     */
    private static function detect_jumbf_in_iso_bmff(string $file_path, int $file_size): bool
    {
        return null !== self::locate_c2pa_carrier_in_iso_bmff($file_path, $file_size);
    }

    /**
     * Locate the first structurally valid top-level C2PA carrier.
     *
     * The returned range names only the box already accepted by detection, so
     * hint extraction cannot use text in an unrelated UUID box as an oracle.
     *
     * @return array{offset:int,length:int}|null
     */
    private static function locate_c2pa_carrier_in_iso_bmff(string $file_path, int $file_size): ?array
    {
        $fp = fopen($file_path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read-only 'rb' handle for a bounded binary C2PA/JUMBF box scan of a local media file; WP_Filesystem has no seek/partial read.
        if ($fp === false) {
            return null;
        }

        $pos = 0;
        $bare_offset = -1;
        $bare_length = 0;

        try {
            for ($boxes = 0; $boxes < self::MAX_BMFF_TOP_LEVEL_BOXES && $pos + 8 <= $file_size; ++$boxes) {
                if (0 !== fseek($fp, $pos, SEEK_SET)) {
                    break;
                }
                $header = fread($fp, 16); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- bounded box-header read of a local media file for C2PA/JUMBF box detection.
                if ($header === false || strlen($header) < 8) {
                    break;
                }

                $box_size = unpack('N', substr($header, 0, 4))[1];
                $box_type = substr($header, 4, 4);
                $header_size = 8;

                if ($box_size === 1) {
                    if (strlen($header) < 16) {
                        break;
                    }
                    $hi = unpack('N', substr($header, 8, 4))[1];
                    $lo = unpack('N', substr($header, 12, 4))[1];
                    if ($hi > 0x7FFFFFFF) {
                        break;
                    }
                    $box_size = ($hi << 32) | $lo;
                    $header_size = 16;
                } elseif ($box_size === 0) {
                    $box_size = $file_size - $pos;
                }

                if ($box_size < $header_size || $box_size > $file_size - $pos) {
                    break;
                }

                if ($box_type === 'uuid'
                    && self::is_c2pa_uuid_box($fp, $pos + $header_size, $pos + $box_size)) {
                    return ['offset' => $pos, 'length' => $box_size];
                }
                if ($bare_offset < 0 && $box_type === self::JUMBF_BOX_TYPE
                    && self::is_c2pa_store_box($fp, $pos, $pos + $box_size)) {
                    $bare_offset = $pos;
                    $bare_length = $box_size;
                }

                $pos += $box_size;
            }
        } finally {
            fclose($fp); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the read-only 'rb' handle from the guarded binary C2PA/JUMBF box scan above; WP_Filesystem exposes no stream handle to close.
        }

        return $bare_offset < 0 ? null : ['offset' => $bare_offset, 'length' => $bare_length];
    }

    /**
     * Whether a top-level "uuid" box is the C2PA carrier holding a manifest
     * store.
     *
     * Reads at most 77 bytes from $payload: the 16-byte user type, FullBox
     * version/flags, the "manifest" purpose, the 64-bit merkle offset, then
     * the store's JUMBF superbox header and its description box. The store
     * must be a JUMBF superbox whose description carries the C2PA manifest
     * store UUID and whose declared size fits inside the uuid box. A
     * zero-filled reservation, a "merkle" segment box and any other user
     * type are not a manifest store.
     *
     * @param resource $fp
     */
    private static function is_c2pa_uuid_box($fp, int $payload, int $end): bool
    {
        $available = $end - $payload;
        if ($available < 16 || 0 !== fseek($fp, $payload, SEEK_SET)) {
            return false;
        }
        $bytes = fread($fp, min($available, 77)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- bounded read of one uuid box prefix for C2PA carrier detection.
        if ($bytes === false || strlen($bytes) < 16
            || bin2hex(substr($bytes, 0, 16)) !== HashMediaPlanner::C2PA_UUID_HEX) {
            return false;
        }

        $prefix_length = strlen(self::BMFF_C2PA_MANIFEST_PREFIX);
        if (substr($bytes, 16, $prefix_length) !== self::BMFF_C2PA_MANIFEST_PREFIX) {
            return false;
        }

        return self::is_c2pa_store_prefix($bytes, 16 + $prefix_length + 8, $available);
    }

    /** @param resource $fp */
    private static function is_c2pa_store_box($fp, int $start, int $end): bool
    {
        if (0 !== fseek($fp, $start, SEEK_SET)) {
            return false;
        }
        $bytes = fread($fp, min(40, $end - $start)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- A bounded JUMBF store-header and description-UUID read, never a whole asset.
        return is_string($bytes) && self::is_c2pa_store_prefix($bytes, 0, $end - $start);
    }

    /** Match a store's bounded prefix, for both bare JUMBF and uuid carriers. */
    private static function is_c2pa_store_prefix(string $bytes, int $store, int $available): bool
    {
        if (strlen($bytes) < $store + 8 || substr($bytes, $store + 4, 4) !== self::JUMBF_BOX_TYPE) {
            return false;
        }
        $store_size = unpack('N', substr($bytes, $store, 4))[1];
        $store_header = 8;
        if ($store_size === 1) {
            if (strlen($bytes) < $store + 16) {
                return false;
            }
            $hi = unpack('N', substr($bytes, $store + 8, 4))[1];
            if ($hi > 0x7FFFFFFF) {
                return false;
            }
            $store_size = ($hi << 32) | unpack('N', substr($bytes, $store + 12, 4))[1];
            $store_header = 16;
        } elseif ($store_size === 0) {
            $store_size = $available - $store;
        }
        if ($store_size < $store_header + 24 || $store_size > $available - $store) {
            return false;
        }

        $description = $store + $store_header;
        if (strlen($bytes) < $description + 24) {
            return false;
        }
        $description_size = unpack('N', substr($bytes, $description, 4))[1];
        return $description_size >= 25 && $description_size <= $store_size - $store_header
            && substr($bytes, $description + 4, 4) === 'jumd'
            && bin2hex(substr($bytes, $description + 8, 16)) === self::JUMBF_STORE_UUID_HEX;
    }

    /** Whether a file opens with an ISO BMFF ftyp box. */
    private static function starts_with_ftyp(string $file_path): bool
    {
        $head = file_get_contents($file_path, false, null, 0, 8); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- 8-byte local media read to tell an ISO BMFF file from an MP3 sharing the audio/mpeg label, not a remote fetch.
        return is_string($head) && strlen($head) === 8 && substr($head, 4, 4) === 'ftyp';
    }

    /**
     * Generic byte-level scan for JUMBF box type in any file format.
     *
     * Scans the first MAX_SCAN_BYTES for the ASCII string "jumb" followed
     * by structural context clues ("c2pa" within 64 bytes).
     */
    private static function detect_jumbf_generic(string $file_path, int $file_size): bool
    {
        $scan_size = min($file_size, self::MAX_SCAN_BYTES);
        $data = file_get_contents($file_path, false, null, 0, $scan_size); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- bounded local media read (<= MAX_SCAN_BYTES) for C2PA/JUMBF detection, not a remote fetch.
        if ($data === false) {
            return false;
        }

        // Look for "jumb" followed by "c2pa" within 64 bytes.
        $jumb_pos = strpos($data, self::JUMBF_BOX_TYPE);
        if ($jumb_pos === false) {
            return false;
        }

        // Verify "c2pa" appears nearby (within the same JUMBF superbox).
        $search_end = min($jumb_pos + 64, strlen($data));
        $nearby = substr($data, $jumb_pos, $search_end - $jumb_pos);
        return strpos($nearby, self::C2PA_BOX_LABEL) !== false;
    }

    /**
     * Detect a C2PA JUMBF box in a PNG file.
     *
     * PNG structure: 8-byte signature followed by chunks of
     * [4-byte length BE][4-byte type][data][4-byte CRC]. C2PA is carried in
     * a chunk whose type is "caBX".
     */
    private static function detect_jumbf_in_png(string $file_path, int $file_size): bool
    {
        $fp = fopen($file_path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read-only 'rb' handle for a bounded binary C2PA/JUMBF box scan of a local media file; WP_Filesystem has no seek/partial read.
        if ($fp === false) {
            return false;
        }

        try {
            $sig = fread($fp, 8); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- sequential binary read of a local media file for C2PA/JUMBF box detection.
            if ($sig === false || $sig !== "\x89PNG\r\n\x1a\n") {
                return false;
            }

            $read = 8;
            $scan_limit = min($file_size, self::MAX_SCAN_BYTES);

            while ($read + 8 <= $scan_limit) {
                $header = fread($fp, 8); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- sequential binary read of a local media file for C2PA/JUMBF box detection.
                if ($header === false || strlen($header) < 8) {
                    break;
                }

                $chunk_len = unpack('N', substr($header, 0, 4))[1];
                $chunk_type = substr($header, 4, 4);

                if ($chunk_type === self::PNG_C2PA_CHUNK) {
                    return true;
                }

                if ($chunk_type === 'IEND') {
                    break;
                }

                // Skip chunk data plus the 4-byte CRC.
                $skip = $chunk_len + 4;
                if (fseek($fp, $skip, SEEK_CUR) !== 0) {
                    break;
                }
                $read += 8 + $skip;
            }
        } finally {
            fclose($fp); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the read-only 'rb' handle from the guarded binary C2PA/JUMBF box scan above; WP_Filesystem exposes no stream handle to close.
        }

        return false;
    }

    /**
     * Detect a C2PA JUMBF box in a RIFF container (WebP, WAV).
     *
     * RIFF structure: "RIFF" + 4-byte size (LE) + form type + chunks of
     * [4-byte FourCC][4-byte size LE][data], padded to even length. C2PA is
     * carried in a chunk whose FourCC is "C2PA".
     */
    private static function detect_jumbf_in_riff(string $file_path, int $file_size): bool
    {
        $fp = fopen($file_path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read-only 'rb' handle for a bounded binary C2PA/JUMBF box scan of a local media file; WP_Filesystem has no seek/partial read.
        if ($fp === false) {
            return false;
        }

        try {
            $header = fread($fp, 12); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- sequential binary read of a local media file for C2PA/JUMBF box detection.
            if ($header === false || strlen($header) < 12 || substr($header, 0, 4) !== 'RIFF') {
                return false;
            }

            $read = 12;
            $scan_limit = min($file_size, self::MAX_SCAN_BYTES);

            while ($read + 8 <= $scan_limit) {
                $chunk_header = fread($fp, 8); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- sequential binary read of a local media file for C2PA/JUMBF box detection.
                if ($chunk_header === false || strlen($chunk_header) < 8) {
                    break;
                }

                $fourcc = substr($chunk_header, 0, 4);
                $size = unpack('V', substr($chunk_header, 4, 4))[1];

                if ($fourcc === self::RIFF_C2PA_CHUNK) {
                    return true;
                }

                // RIFF chunks are padded to an even number of bytes.
                $skip = $size + ($size % 2);
                if (fseek($fp, $skip, SEEK_CUR) !== 0) {
                    break;
                }
                $read += 8 + $skip;
            }
        } finally {
            fclose($fp); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the read-only 'rb' handle from the guarded binary C2PA/JUMBF box scan above; WP_Filesystem exposes no stream handle to close.
        }

        return false;
    }

    /**
     * Best-effort, dependency-free extraction of manifest hints.
     *
     * For ISO BMFF, $carrier is the exact top-level box already accepted by
     * the bounded box walker. Other formats retain the bounded leading-byte
     * scan. Returns null for either hint when it cannot be cheaply recovered.
     *
     * @param array{offset:int,length:int}|null $carrier
     * @return array{label: ?string, claim_generator: ?string}
     */
    private static function extract_manifest_hints(string $file_path, int $file_size, ?array $carrier = null): array
    {
        $hints = ['label' => null, 'claim_generator' => null];
        $offset = 0;
        $available = $file_size;
        if (null !== $carrier) {
            $offset = $carrier['offset'];
            $available = $carrier['length'];
            if ($offset < 0 || $available <= 0 || $offset > $file_size || $available > $file_size - $offset) {
                return $hints;
            }
        }

        $scan_size = min($available, self::MAX_SCAN_BYTES);
        $data = file_get_contents($file_path, false, null, $offset, $scan_size); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- bounded local read (<= MAX_SCAN_BYTES) from the already-validated carrier, or from the leading bytes for non-BMFF formats.
        if ($data === false) {
            return $hints;
        }

        // Active manifest label: C2PA manifest URN stored as a JUMBF box label.
        if (preg_match('/urn:(?:c2pa|uuid):[A-Za-z0-9:_.\-]+/', $data, $m)) {
            $hints['label'] = $m[0];
        }

        $hints['claim_generator'] = self::read_cbor_text_after_key($data, 'claim_generator');

        return $hints;
    }

    /**
     * Read the CBOR text string that immediately follows a map key.
     *
     * In a CBOR-encoded claim the map key (e.g. "claim_generator") is stored
     * as a length-prefixed UTF-8 string, immediately followed by its value.
     * This reads the value when it is a definite-length CBOR text string
     * (major type 3). Longer keys such as "claim_generator_info" are skipped.
     */
    private static function read_cbor_text_after_key(string $data, string $key): ?string
    {
        $data_len = strlen($data);
        $key_len = strlen($key);
        $offset = 0;

        while (true) {
            $pos = strpos($data, $key, $offset);
            if (false === $pos) {
                break;
            }
            $after = $pos + $key_len;

            // Skip when this is a prefix of a longer key (e.g. claim_generator_info).
            if ($after < $data_len && $data[$after] === '_') {
                $offset = $after;
                continue;
            }

            if ($after >= $data_len) {
                return null;
            }

            $ib = ord($data[$after]);
            if (($ib >> 5) !== 3) { // not a CBOR text string value
                $offset = $after;
                continue;
            }

            $minor = $ib & 0x1f;
            $p = $after + 1;

            if ($minor < 24) {
                $len = $minor;
            } elseif ($minor === 24) {
                if ($p >= $data_len) {
                    return null;
                }
                $len = ord($data[$p]);
                $p += 1;
            } elseif ($minor === 25) {
                if ($p + 1 >= $data_len) {
                    return null;
                }
                $len = (ord($data[$p]) << 8) | ord($data[$p + 1]);
                $p += 2;
            } else {
                $offset = $after;
                continue;
            }

            if ($len < 1 || $len > 256 || $p + $len > $data_len) {
                $offset = $after;
                continue;
            }

            $str = substr($data, $p, $len);
            // Accept only valid UTF-8 without control characters.
            if (preg_match('//u', $str) && ! preg_match('/[\x00-\x08\x0E-\x1F\x7F]/', $str)) {
                return $str;
            }

            $offset = $after;
        }

        return null;
    }
}

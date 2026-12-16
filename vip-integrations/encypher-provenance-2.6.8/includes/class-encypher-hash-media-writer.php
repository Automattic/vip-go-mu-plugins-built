<?php
/**
 * Streaming local writer for prepared hash-mode media signing.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

if (! class_exists(WatermarkContinuity::class, false)) {
    require_once __DIR__ . '/class-encypher-watermark-continuity.php';
}
if (! class_exists(MediaWriter::class, false)) {
    require_once __DIR__ . '/class-encypher-media-writer.php';
}
if (! class_exists(HashMediaPlanner::class, false)) {
    require_once __DIR__ . '/class-encypher-hash-media-planner.php';
}

class HashMediaWriter
{
    private const COPY_CHUNK = 1_048_576;
    private const BMFF_EXCLUSIONS = ['/uuid', '/ftyp', '/mfra', '/free', '/skip'];
    private const BMFF_EXCLUDED_TYPES = ['ftyp', 'mfra', 'free', 'skip'];
    private const MAX_BMFF_PATCH_ITEMS = 65_536;
    private const MAX_BMFF_PATCH_RUNS = 8_192;
    private const MAX_PLAN_ITEMS = 16_384;
    private const MAX_DECODED_PLAN_BYTES = 50_331_648;
    // The negotiated prepared ceilings: one 8 MiB logical manifest store and
    // one 8 MiB physical carrier, matching the service's own bounds.
    private const MAX_MANIFEST_BYTES = WatermarkContinuity::MAX_MANIFEST_BYTES;
    private const MAX_CARRIER_BYTES = WatermarkContinuity::MAX_CARRIER_BYTES;
    private const MAX_INSERT_BYTES = 65_536;

    /**
     * Why hash mode will not sign an MP3 or FLAC that carries no ID3v2 tag.
     *
     * The manifest travels in a GEOB frame inside that tag. With no tag to
     * grow, the carrier would have to bring its own 10-byte tag header, which
     * then sits inside the signed data-hash exclusion. C2PA 2.4 VAL-ASSE-0043
     * reserves that exclusion for the manifest store and zero padding, so the
     * result does not verify. The service refuses to plan it; this plugin
     * refuses too, so a service that has not been upgraded cannot talk it
     * into writing those bytes.
     */
    private const ID3_TAG_REQUIRED = 'This file carries no ID3v2 tag, and hash-mode signing cannot add one without putting the tag header inside the signed manifest exclusion. Fix: sign it with an external manifest, or with a byte-mode upload.';

    /**
     * Whether a path has native local rename and inode semantics.
     */
    public static function is_local_path(string $file_path): bool
    {
        return 1 !== preg_match('#^[a-z][a-z0-9+.-]*://#i', $file_path);
    }

    public static function supports_path(string $file_path): bool
    {
        return self::is_local_path($file_path) || self::is_stream_path($file_path);
    }

    private static function is_stream_path(string $file_path): bool
    {
        if (! function_exists('wp_is_stream') || ! wp_is_stream($file_path)) {
            return false;
        }
        if (function_exists('wp_parse_url')) {
            $parsed = wp_parse_url($file_path);
            $scheme = is_array($parsed) ? (string) ($parsed['scheme'] ?? '') : '';
        } else {
            $scheme = (string) parse_url($file_path, PHP_URL_SCHEME); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- standalone test fallback when WordPress is not loaded.
        }
        $scheme = strtolower($scheme);
        return '' !== $scheme
            && ! in_array($scheme, ['data', 'file', 'ftp', 'ftps', 'http', 'https', 'php'], true);
    }

    /**
     * Hold a local inode locked, or snapshot a readable VIP stream, while all
     * signing work reads a private seekable copy.
     *
     * @param callable $operation fn(resource,array<string,mixed>): array|WP_Error
     * @return array|\WP_Error
     */
    public static function with_locked_source(string $file_path, callable $operation, ?callable $heartbeat = null)
    {
        $stream_source = self::is_stream_path($file_path);
        if (! $stream_source && ! self::is_local_path($file_path)) {
            return new \WP_Error('media_path_unsupported', 'The media storage path is not supported for hash signing.');
        }

        $fresh = MediaWriter::fresh_storage_read($file_path);
        if (is_wp_error($fresh)) {
            return $fresh;
        }
        $original = @fopen($file_path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Forbidden -- Hash signing consumes the attachment through its native local or VIP stream path. A false open returns media_read_failed below; @ keeps the warning's absolute upload path or vip:// key out of rendered output.
        if (false === $original) {
            return new \WP_Error('media_read_failed', 'Could not open the media file for hash signing.');
        }
        $locked = false;
        if (! $stream_source) {
            $locked = flock($original, LOCK_EX); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock -- Native files retain the stronger inode lock and atomic replacement path.
            if (! $locked) {
                fclose($original); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the attachment read handle opened above after its inode lock was refused; WP_Filesystem exposes no stream handle.
                return new \WP_Error('media_lock_failed', 'Could not lock the local media file for hash signing.');
            }
        }

        $snapshot = null;
        $snapshot_path = '';
        try {
            $original_stat = fstat($original);
            if (! is_array($original_stat)) {
                return new \WP_Error('media_read_failed', 'Could not inspect the media file for hash signing.');
            }
            if (! $stream_source) {
                clearstatcache(true, $file_path);
                $path_stat = @stat($file_path); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_stat,Generic.PHP.NoSilencedErrors.Forbidden -- Establish native pathname authority. A vanished path yields false and returns source_changed below; @ keeps the warning's absolute upload path out of rendered output.
                if (! is_array($path_stat) || ! self::same_identity($original_stat, $path_stat)) {
                    return new \WP_Error('source_changed', 'The media file path changed before hash signing started.');
                }
            }

            // The snapshot is only read, never renamed, so it always lives in
            // private staging, never beside the attachment in uploads.
            $temp_dir = MediaWriter::private_staging_directory();
            if (is_wp_error($temp_dir)) {
                return $temp_dir;
            }
            $capacity = MediaWriter::check_capacity([['path' => $temp_dir, 'bytes' => (int) $original_stat['size']]]);
            if (is_wp_error($capacity)) {
                return $capacity;
            }
            $snapshot_path = tempnam($temp_dir, '.encypher-source-'); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_tempnam -- Private, local, seekable snapshot for bounded streaming and planning.
            if (false === $snapshot_path) {
                $snapshot_path = '';
                return new \WP_Error('media_temp_failed', 'Could not create a private source snapshot.');
            }
            if (! @chmod($snapshot_path, 0600)) { // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.chmod_chmod,Generic.PHP.NoSilencedErrors.Forbidden -- Snapshot must remain private. Failure returns media_temp_failed and finally removes the snapshot; @ keeps the warning's local path out of rendered output.
                return new \WP_Error('media_temp_failed', 'Could not make the source snapshot private.');
            }
            $snapshot = @fopen($snapshot_path, 'w+b'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Forbidden -- Planner requires a seekable native stream on this call's tempnam snapshot. Failure returns media_temp_failed and finally removes the file; @ keeps the warning's local path out of rendered output.
            if (false === $snapshot) {
                $snapshot = null;
                return new \WP_Error('media_temp_failed', 'Could not open the private source snapshot.');
            }
            if (! flock($snapshot, LOCK_EX)) { // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock -- Lock the 0600 local snapshot in private temp staging against orphan cleanup.
                return new \WP_Error('media_temp_failed', 'Could not lock the private source snapshot.');
            }
            if (! $stream_source && 0 !== fseek($original, 0, SEEK_SET)) {
                return new \WP_Error('media_read_failed', 'Could not read the local media file for hash signing.');
            }

            $snapshot_hash = hash_init('sha256');
            while (! feof($original)) {
                $lease = self::check_heartbeat($heartbeat);
                if (is_wp_error($lease)) {
                    return $lease;
                }
                $chunk = fread($original, self::COPY_CHUNK); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded copy from attachment storage to private local snapshot.
                if (false === $chunk || ('' === $chunk && ! feof($original))) {
                    return new \WP_Error('media_read_failed', 'Could not copy the media file for hash signing.');
                }
                if ('' === $chunk) {
                    break;
                }
                hash_update($snapshot_hash, $chunk);
                $written = self::write_all($snapshot, $chunk, $heartbeat);
                if (is_wp_error($written)) {
                    return $written;
                }
            }
            fflush($snapshot);
            if (function_exists('fsync')) {
                fsync($snapshot);
            }
            $pinned_hash = hash_final($snapshot_hash);
            if ($stream_source) {
                $fresh = MediaWriter::fresh_storage_read($file_path);
                if (is_wp_error($fresh)) {
                    return $fresh;
                }
                $check = @fopen($file_path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Forbidden -- Reopen the VIP stream to fence changes during snapshot. Failure returns media_read_failed below; @ keeps the warning's vip:// object key out of rendered output.
                if (false === $check) {
                    return new \WP_Error('media_read_failed', 'Could not re-open the media stream after snapshotting.');
                }
                try {
                    $original_hash = self::hash_stream($check, $heartbeat);
                } finally {
                    fclose($check); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the read-only fence handle opened above on every hashing outcome; WP_Filesystem exposes no stream handle.
                }
            } else {
                $original_hash = self::hash_stream($original, $heartbeat);
            }
            if (is_wp_error($original_hash) || ! hash_equals($pinned_hash, $original_hash)) {
                return new \WP_Error('source_changed', 'The media file changed while its private snapshot was created.');
            }

            $snapshot_stat = fstat($snapshot);
            if (
                ! is_array($snapshot_stat)
                || (int) ($snapshot_stat['size'] ?? -1) !== (int) ($original_stat['size'] ?? -2)
            ) {
                return new \WP_Error('source_changed', 'The media file changed before hash signing started.');
            }
            if (! $stream_source) {
                clearstatcache(true, $file_path);
                $path_stat = @stat($file_path); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_stat,Generic.PHP.NoSilencedErrors.Forbidden -- Reject native pathname replacement before planning. A vanished path yields false and returns source_changed below; @ keeps the warning's absolute upload path out of rendered output.
                if (! is_array($path_stat) || ! self::same_identity($original_stat, $path_stat)) {
                    return new \WP_Error('source_changed', 'The media file path changed before hash signing started.');
                }
            }
            $snapshot_stat['_original_handle'] = $original;
            $snapshot_stat['_original_stat'] = $original_stat;
            $snapshot_stat['_snapshot_sha256'] = $pinned_hash;
            $snapshot_stat['_stream_source'] = $stream_source;
            return $operation($snapshot, $snapshot_stat);
        } finally {
            if (is_resource($snapshot)) {
                fclose($snapshot); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Releases the private snapshot handle and its lock before the snapshot file is removed below; WP_Filesystem exposes no stream handle.
            }
            if ('' !== $snapshot_path && file_exists($snapshot_path)) {
                @unlink($snapshot_path); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink,Generic.PHP.NoSilencedErrors.Forbidden -- Always remove this call's private snapshot. file_exists above excludes the missing-file case; a residual race or permission failure leaves only a 0600 local file, and @ keeps its path out of rendered output.
            }
            if ($locked) {
                flock($original, LOCK_UN); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock -- Release native inode lock after commit or failure.
            }
            fclose($original); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the attachment handle opened at the top of this method on every return path, after its inode lock is released; WP_Filesystem exposes no lockable handle.
        }
    }

    /**
     * Authorize a prepared edit against locally parsed geometry, hash the
     * local digest program, obtain and verify the carrier, then atomically
     * replace the source.
     *
     * @param resource $source
     * @param array<string,mixed> $source_stat
     * @param array<string,mixed> $plan
     * @param callable $finalize fn(string): array|WP_Error
     * @param callable|null $heartbeat fn(): bool
     * @return array|\WP_Error Finalize response plus signed_file_sha256.
     */
    public static function apply_and_commit(
        $source,
        array $source_stat,
        string $file_path,
        array $plan,
        callable $finalize,
        ?callable $heartbeat = null
    ) {
        $stream_source = self::is_stream_path($file_path);
        if (! $stream_source && ! self::is_local_path($file_path)) {
            return new \WP_Error('media_path_unsupported', 'The media storage path is not supported for hash signing.');
        }

        $original = $source_stat['_original_handle'] ?? null;
        $original_stat = $source_stat['_original_stat'] ?? null;
        $snapshot_sha256 = $source_stat['_snapshot_sha256'] ?? null;
        if (
            ! is_resource($source)
            || ! is_resource($original)
            || ! is_array($original_stat)
            || ! is_string($snapshot_sha256)
            || 1 !== preg_match('/\A[0-9a-f]{64}\z/', $snapshot_sha256)
            || $stream_source !== ! empty($source_stat['_stream_source'])
        ) {
            return new \WP_Error('source_authority_invalid', 'Hash signing requires a pinned private source snapshot.');
        }

        $bounds = self::validate_plan_bounds($source_stat, $plan);
        if (is_wp_error($bounds)) {
            return $bounds;
        }

        // Streams assemble in private staging. Native files assemble in a
        // same-directory sibling, recorded by a private claim that cleanup
        // uses after an abort, so the commit is one same-directory rename.
        $temp_dir = $stream_source ? MediaWriter::private_staging_directory() : dirname($file_path);
        if (is_wp_error($temp_dir)) {
            return $temp_dir;
        }
        $capacity = MediaWriter::check_capacity([['path' => $temp_dir, 'bytes' => (int) $plan['expected_final_size']]]);
        if (is_wp_error($capacity)) {
            return $capacity;
        }
        $assembly = null;
        if ($stream_source) {
            $temp_path = tempnam($temp_dir, '.encypher-hash-'); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_tempnam -- Streams use a private local assembly file in verified 0700 staging.
            if (false === $temp_path) {
                return new \WP_Error('media_temp_failed', 'Could not create a local signing file.');
            }
        } else {
            $assembly = MediaWriter::create_native_assembly($file_path, '.encypher-hash-');
            if (is_wp_error($assembly)) {
                return $assembly;
            }
            $temp_path = $assembly['path'];
        }
        $temp = @fopen($temp_path, 'w+b'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Forbidden -- Local splice output requires a seekable stream; WP_Filesystem cannot seek or preserve atomic replacement. Failure returns media_temp_failed below; @ keeps the warning's local path out of rendered output.
        if (false === $temp) {
            if (null !== $assembly) {
                MediaWriter::release_native_assembly($assembly, $temp_path);
            } else {
                @unlink($temp_path); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink,Generic.PHP.NoSilencedErrors.Forbidden -- Remove the tempnam file created above when opening it fails. The media_temp_failed refusal is returned either way; @ keeps the cleanup warning's local path out of rendered output.
            }
            return new \WP_Error('media_temp_failed', 'Could not open the local signing file.');
        }

        try {
            if (! flock($temp, LOCK_EX)) { // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock -- Lock only the local tempnam assembly in private staging or its claimed sibling in the native attachment directory, never a remote object.
                return new \WP_Error('media_temp_failed', 'Could not lock the private signing file.');
            }
            $program = self::derive_hash_program($source, $source_stat, $plan);
            if (is_wp_error($program)) {
                return $program;
            }
            $geometry = self::apply_edits($source, $temp, $plan, $heartbeat);
            if (is_wp_error($geometry)) {
                return $geometry;
            }
            if (in_array($plan['mime'] ?? null, ['image/tiff', 'image/x-adobe-dng'], true)) {
                $layout = self::validate_staged_tiff_layout($temp, $plan, $geometry);
                if (is_wp_error($layout)) {
                    return $layout;
                }
            }
            $digest = self::hash_program($source, $program, $heartbeat);
            if (is_wp_error($digest)) {
                return $digest;
            }
            $result = $finalize($digest);
            if (is_wp_error($result)) {
                return $result;
            }

            $material = self::decode_finalize_material($result, $plan);
            if (is_wp_error($material)) {
                return $material;
            }
            [$carrier, $manifest] = $material;
            $carrier_start = (int) ($geometry['carrier_start'] ?? -1);
            $carrier_length = (int) ($geometry['carrier_length'] ?? -1);
            $carrier_span = $plan['carrier_span'] ?? null;
            $output_span = $plan['carrier_output_span'] ?? null;
            if (
                $carrier_start < 0
                || strlen($carrier) !== $carrier_length
                || ! self::same_geometry($carrier_span, ['offset' => 0, 'length' => $carrier_length])
                || ! self::same_geometry($output_span, ['offset' => $carrier_start, 'length' => $carrier_length])
            ) {
                return new \WP_Error('carrier_geometry_mismatch', 'The signed carrier does not match the prepared file geometry.');
            }
            $verified = self::validate_finalize_result($result, $plan, $digest, $carrier, $manifest, $source);
            if (is_wp_error($verified)) {
                return $verified;
            }
            if (0 !== fseek($temp, $carrier_start, SEEK_SET)) {
                return new \WP_Error('media_write_failed', 'Could not place the signed manifest carrier.');
            }
            $carrier_write = self::write_all($temp, $carrier, $heartbeat);
            // The carrier now lives in the assembly file. Keep no second copy
            // of either 8 MiB field, decoded or base64, past this point.
            unset($carrier, $manifest, $material, $result['carrier_b64'], $result['manifest_store_b64']);
            if (is_wp_error($carrier_write)) {
                return $carrier_write;
            }
            fflush($temp);
            if (function_exists('fsync')) {
                fsync($temp);
            }
            $temp_stat = fstat($temp);
            if (! is_array($temp_stat) || (int) ($temp_stat['size'] ?? -1) !== (int) ($plan['expected_final_size'] ?? -2)) {
                return new \WP_Error('final_size_mismatch', 'The locally assembled signed file has the wrong size.');
            }

            $assembled_digest = self::hash_assembled_output($temp, $plan, $carrier_start, $carrier_length, $heartbeat);
            if (is_wp_error($assembled_digest)) {
                return $assembled_digest;
            }
            if (! hash_equals($digest, $assembled_digest)) {
                return new \WP_Error('hard_binding_mismatch', 'The assembled signed file does not match the locally derived hard binding.');
            }
            $signed_sha256 = self::hash_stream($temp, $heartbeat);
            if (is_wp_error($signed_sha256)) {
                return $signed_sha256;
            }
            if (! $stream_source) {
                // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.chmod_chmod,Generic.PHP.NoSilencedErrors.Forbidden -- Copy the native attachment's mode onto the 0600 tempnam assembly before the atomic rename. Failure refuses the commit with media_replace_failed and finally removes the assembly; @ keeps the warning's absolute upload path out of rendered output.
                if (! @chmod($temp_path, ((int) ($original_stat['mode'] ?? 0644)) & 0777)) {
                    return new \WP_Error('media_replace_failed', 'Could not preserve the local media file permissions.');
                }
            }
            fclose($temp); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the flushed, hashed assembly before commit; the handle is nulled so finally never closes it twice. WP_Filesystem exposes no stream handle.
            $temp = null;
            $lease = self::check_heartbeat($heartbeat);
            if (is_wp_error($lease)) {
                return $lease;
            }
            if ($stream_source) {
                $fresh = MediaWriter::fresh_storage_read($file_path);
                if (is_wp_error($fresh)) {
                    return $fresh;
                }
                $current = @fopen($file_path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Forbidden -- Reopen the object-backed attachment immediately before commit. Failure returns media_stream_unavailable below; @ keeps the warning's vip:// object key out of rendered output.
                if (false === $current) {
                    return new \WP_Error('media_stream_unavailable', 'Could not re-open the media stream before committing.');
                }
                try {
                    $current_source_hash = self::hash_stream($current, $heartbeat);
                } finally {
                    fclose($current); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the pre-commit read handle opened above on every hashing outcome; WP_Filesystem exposes no stream handle.
                }
                if (is_wp_error($current_source_hash) || ! hash_equals($snapshot_sha256, $current_source_hash)) {
                    return new \WP_Error('source_changed', 'The media file changed while it was being signed.');
                }
                $replaced = self::replace_stream_path(
                    $temp_path,
                    $file_path,
                    $source,
                    $signed_sha256,
                    $heartbeat
                );
                if (is_wp_error($replaced)) {
                    // An unconfirmed swap may already hold the signed bytes,
                    // and the record for them exists on the server. Carry the
                    // identity of both, and the digest of the source this run
                    // started from, so a later request can tell a landed swap
                    // from one that never left.
                    return 'media_stream_commit_unknown' === $replaced->get_error_code()
                        ? new \WP_Error(
                            'media_stream_commit_unknown',
                            $replaced->get_error_message(),
                            [
                                'pending_commit' => self::pending_commit_identity($result) + [
                                    'signed_file_sha256' => $signed_sha256,
                                    'binding_digest' => $digest,
                                    'source_sha256' => $snapshot_sha256,
                                ],
                            ]
                        )
                        : $replaced;
                }
                @unlink($temp_path); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink,Generic.PHP.NoSilencedErrors.Forbidden -- The verified stream commit consumed this private staging file. A failed removal leaves a 0600 file that MediaWriter::cleanup_staging() expires; @ keeps its local path out of rendered output.
                $temp_path = '';
            } else {
                $current_source_hash = self::hash_stream($original, $heartbeat);
                if (is_wp_error($current_source_hash) || ! hash_equals($snapshot_sha256, $current_source_hash)) {
                    return new \WP_Error('source_changed', 'The media file changed while it was being signed.');
                }
                $after = fstat($original);
                clearstatcache(true, $file_path);
                $path_stat = @stat($file_path); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_stat,Generic.PHP.NoSilencedErrors.Forbidden -- Native pathname must still resolve to the held inode. A vanished path yields false and returns source_changed below; @ keeps the warning's absolute upload path out of rendered output.
                if (
                    ! is_array($after)
                    || ! self::same_identity($original_stat, $after)
                    || ! is_array($path_stat)
                    || ! self::same_identity($original_stat, $path_stat)
                ) {
                    return new \WP_Error('source_changed', 'The media file path changed while it was being signed.');
                }
                if (! @rename($temp_path, $file_path)) { // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_rename,Generic.PHP.NoSilencedErrors.Forbidden -- Same-directory atomic native replacement of the claimed sibling. Failure returns media_replace_failed with the source untouched and finally removes the assembly; @ keeps both absolute paths out of rendered output.
                    return new \WP_Error('media_replace_failed', 'Could not atomically replace the local media file.');
                }
                $temp_path = '';
            }
            $result['signed_file_sha256'] = $signed_sha256;
            $result['source_sha256'] = $snapshot_sha256;
            $result['binding_digest'] = $digest;
            return $result;
        } finally {
            if (is_resource($temp)) {
                fclose($temp); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Error-path release of the assembly handle and its lock before the file is removed below; WP_Filesystem exposes no stream handle.
            }
            if (null !== $assembly) {
                MediaWriter::release_native_assembly($assembly, $temp_path);
            } elseif ('' !== $temp_path && file_exists($temp_path)) {
                @unlink($temp_path); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink,Generic.PHP.NoSilencedErrors.Forbidden -- Failure cleanup removes only the private tempnam file created above. file_exists excludes the missing-file case; the original refusal is returned either way, and @ keeps the cleanup warning's path out of rendered output.
            }
        }
    }


    /**
     * Commit the verified private assembly without public temporary objects.
     * VIP exposes an unconditional PUT, not CAS. Plugin leases fence plugin
     * writers; fresh pre/post checks detect, but cannot prevent, external races.
     * Ambiguous writes retain pending evidence and never restore over new bytes.
     *
     * @return true|\WP_Error
     */
    private static function replace_stream_path(
        string $candidate_path,
        string $file_path,
        $source_snapshot,
        string $signed_sha256,
        ?callable $heartbeat
    ) {
        $candidate = @fopen($candidate_path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Forbidden -- Reopen this call's private local assembly. Failure returns media_temp_failed below; @ keeps the warning's local staging path out of rendered output.
        if (false === $candidate) {
            return new \WP_Error('media_temp_failed', 'Could not read the completed local signing file.');
        }
        if (! flock($candidate, LOCK_EX)) { // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock -- Reopen the private local assembly with a cleanup lock; remote commit still uses fresh pre/post checks, not storage CAS.
            fclose($candidate); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the assembly handle opened above after its cleanup lock was refused; WP_Filesystem exposes no stream handle.
            return new \WP_Error('media_temp_failed', 'Could not lock the signed media stage.');
        }
        try {
            $source_sha256 = self::hash_stream($source_snapshot, null);
            if (is_wp_error($source_sha256)) {
                return $source_sha256;
            }
            $capacity = MediaWriter::check_capacity([[
                'path' => dirname($candidate_path),
                'bytes' => (int) filesize($candidate_path) + (int) fstat($source_snapshot)['size'],
            ]]);
            if (is_wp_error($capacity)) {
                return $capacity;
            }
            return MediaWriter::commit_stream_file($candidate_path, $file_path, $source_sha256, $signed_sha256, $heartbeat);
        } finally {
            fclose($candidate); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Releases the assembly handle and its cleanup lock after the commit attempt returns; WP_Filesystem exposes no lockable handle.
        }
    }


    /**
     * Reject plans that can exhaust local storage or memory before creating an
     * output file. The typed edit list is the sole wire authority for output size.
     *
     * @return true|\WP_Error
     */
    private static function validate_plan_bounds(array $source_stat, array $plan)
    {
        $source_size = self::strict_nonnegative_int($source_stat['size'] ?? null);
        $expected_size = self::strict_nonnegative_int($plan['expected_final_size'] ?? null);
        $edits = $plan['edits'] ?? null;
        if (null === $source_size || null === $expected_size || ! is_array($edits) || [] === $edits) {
            return new \WP_Error('plan_invalid', 'The signing plan geometry is missing.');
        }
        if (count($edits) > self::MAX_PLAN_ITEMS) {
            return new \WP_Error('plan_too_large', 'The signing plan contains too many edit operations.');
        }

        $inserted = 0;
        $deleted = 0;
        $decoded_bytes = 0;
        $carrier_offset = null;
        $insert_bytes_offset = null;
        $insert_bytes_count = 0;
        $prior_key = [-1, -1];
        foreach ($edits as $edit) {
            $offset = is_array($edit) ? self::strict_nonnegative_int($edit['offset'] ?? null) : null;
            if (
                ! is_array($edit)
                || 3 !== count($edit)
                || ! is_string($edit['op'] ?? null)
                || null === $offset
            ) {
                return new \WP_Error('plan_invalid', 'The signing edit list is malformed.');
            }
            $priority = self::edit_priority($edit['op']);
            if (null === $priority || [$offset, $priority] < $prior_key) {
                return new \WP_Error('plan_invalid', 'The signing edit list is malformed or out of canonical order.');
            }
            $prior_key = [$offset, $priority];
            if ('insert_carrier' === $edit['op']) {
                $length = self::strict_nonnegative_int($edit['length'] ?? null);
                if (null === $length || $length <= 0 || null !== $carrier_offset) {
                    return new \WP_Error('plan_invalid', 'The signing carrier geometry is invalid.');
                }
                if ($length > self::MAX_DECODED_PLAN_BYTES - $decoded_bytes) {
                    return new \WP_Error('plan_too_large', 'The signing plan exceeds the local material limit.');
                }
                $carrier_offset = $offset;
                $decoded_bytes += $length;
                $inserted += $length;
            } elseif ('insert_bytes' === $edit['op']) {
                ++$insert_bytes_count;
                $before = $decoded_bytes;
                $consumed = self::consume_plan_literal($decoded_bytes, $edit['b64'] ?? null);
                if (is_wp_error($consumed)) {
                    return $consumed;
                }
                $length = $decoded_bytes - $before;
                if ($length > self::MAX_INSERT_BYTES) {
                    return new \WP_Error('plan_too_large', 'The signing byte insertion exceeds the 64 KiB local limit.');
                }
                $insert_bytes_offset = $offset;
                $inserted += $length;
            } elseif ('delete' === $edit['op']) {
                $length = self::strict_nonnegative_int($edit['length'] ?? null);
                if (null === $length || $length <= 0 || $length > $source_size - $deleted) {
                    return new \WP_Error('plan_invalid', 'The signing delete length is invalid.');
                }
                $deleted += $length;
            } elseif ('patch' === $edit['op']) {
                $consumed = self::consume_plan_literal($decoded_bytes, $edit['b64'] ?? null);
                if (is_wp_error($consumed)) {
                    return $consumed;
                }
            }
        }
        if (
            $insert_bytes_count > 1
            || (1 === $insert_bytes_count && (
                ! in_array($plan['mime'] ?? null, ['image/tiff', 'image/x-adobe-dng'], true)
                || null === $carrier_offset
                || $insert_bytes_offset !== $carrier_offset
            ))
        ) {
            return new \WP_Error('plan_invalid', 'The signing byte insertion is not valid for this carrier.');
        }

        if ($source_size - $deleted + $inserted !== $expected_size) {
            return new \WP_Error('plan_geometry_mismatch', 'The signing edits do not match the expected file size.');
        }
        return true;
    }

    /** @return true|\WP_Error */
    private static function consume_plan_literal(int &$decoded_bytes, $encoded)
    {
        $remaining = self::MAX_DECODED_PLAN_BYTES - $decoded_bytes;
        if (
            ! is_string($encoded)
            || '' === $encoded
            || strlen($encoded) > 4 * intdiv($remaining + 2, 3)
        ) {
            return new \WP_Error('plan_too_large', 'The signing plan contains an invalid or oversized literal.');
        }
        $literal = base64_decode($encoded, true);
        if (false === $literal || '' === $literal || base64_encode($literal) !== $encoded) {
            return new \WP_Error('plan_invalid', 'The signing plan contains an invalid literal.');
        }
        $length = strlen($literal);
        if ($length > $remaining) {
            return new \WP_Error('plan_too_large', 'The signing plan exceeds the local material limit.');
        }
        $decoded_bytes += $length;
        return true;
    }

    private static function edit_priority(string $operation): ?int
    {
        return match ($operation) {
            'insert_carrier' => 0,
            'insert_bytes' => 1,
            'delete' => 2,
            'patch' => 3,
            default => null,
        };
    }

    /** @return array{carrier_start:int,carrier_length:int}|\WP_Error */
    private static function apply_edits($source, $output, array $plan, ?callable $heartbeat)
    {
        $edits = $plan['edits'] ?? null;
        $source_size = (int) (fstat($source)['size'] ?? -1);
        if (! is_array($edits) || $source_size < 0) {
            return new \WP_Error('plan_invalid', 'The signing edit list is missing.');
        }
        $cursor = 0;
        $carrier_start = -1;
        $carrier_length = -1;
        foreach ($edits as $edit) {
            if (! is_array($edit) || ! is_string($edit['op'] ?? null)) {
                return new \WP_Error('plan_invalid', 'The signing edit list is malformed.');
            }
            $offset = self::strict_nonnegative_int($edit['offset'] ?? null);
            if ('insert_carrier' === $edit['op']) {
                if ($carrier_start >= 0) {
                    return new \WP_Error('plan_invalid', 'The signing edit list contains more than one manifest carrier.');
                }
                $length = self::strict_nonnegative_int($edit['length'] ?? null);
                $kind = 'carrier';
            } elseif ('insert_bytes' === $edit['op']) {
                $bytes = base64_decode((string) ($edit['b64'] ?? ''), true);
                if (false === $bytes || '' === $bytes || base64_encode($bytes) !== ($edit['b64'] ?? null)) {
                    return new \WP_Error('plan_invalid', 'A signing byte insertion is not valid canonical base64.');
                }
                $length = strlen($bytes);
                $kind = 'literal_insert';
            } elseif ('delete' === $edit['op']) {
                $length = self::strict_nonnegative_int($edit['length'] ?? null);
                $kind = 'delete';
            } elseif ('patch' === $edit['op']) {
                $bytes = base64_decode((string) ($edit['b64'] ?? ''), true);
                if (false === $bytes || '' === $bytes || base64_encode($bytes) !== ($edit['b64'] ?? null)) {
                    return new \WP_Error('plan_invalid', 'A signing patch is not valid canonical base64.');
                }
                $length = strlen($bytes);
                $kind = 'patch';
            } else {
                return new \WP_Error('plan_invalid', 'The signing edit list contains an unknown operation.');
            }
            if (null === $offset || null === $length || $length <= 0 || $offset < $cursor || $offset > $source_size) {
                return new \WP_Error('plan_invalid', 'A signing edit operation is out of order or out of bounds.');
            }
            $copied = self::copy_range($source, $output, $cursor, $offset - $cursor, $heartbeat);
            if (is_wp_error($copied)) {
                return $copied;
            }
            $cursor = $offset;
            if ('carrier' === $kind) {
                $carrier_start = (int) ftell($output);
                $carrier_length = $length;
                $reserved = self::write_zeros($output, $length, $heartbeat);
                if (is_wp_error($reserved)) {
                    return $reserved;
                }
            } elseif ('literal_insert' === $kind) {
                $inserted = self::write_all($output, $bytes, $heartbeat);
                if (is_wp_error($inserted)) {
                    return $inserted;
                }
            } elseif ('delete' === $kind) {
                if ($cursor + $length > $source_size) {
                    return new \WP_Error('plan_invalid', 'A signing delete is out of bounds.');
                }
                $cursor += $length;
            } else {
                if ($cursor + $length > $source_size) {
                    return new \WP_Error('media_write_failed', 'Could not apply a signing patch.');
                }
                $patched = self::write_all($output, $bytes, $heartbeat);
                if (is_wp_error($patched)) {
                    return $patched;
                }
                $cursor += $length;
            }
        }
        $copied = self::copy_range($source, $output, $cursor, $source_size - $cursor, $heartbeat);
        if (is_wp_error($copied)) {
            return $copied;
        }
        fflush($output);
        $stat = fstat($output);
        if (! is_array($stat) || (int) $stat['size'] !== (int) ($plan['expected_final_size'] ?? -1)) {
            return new \WP_Error('plan_geometry_mismatch', 'The signing edits produced the wrong file size.');
        }
        return ['carrier_start' => $carrier_start, 'carrier_length' => $carrier_length];
    }

    /**
     * Derive the only hash program allowed by the locally validated edit
     * geometry.
     *
     * @return array<int,array<string,mixed>>|\WP_Error
     */
    private static function derive_hash_program($source, array $source_stat, array $plan)
    {
        $source_size = (int) ($source_stat['size'] ?? -1);
        $expected_size = $plan['expected_final_size'] ?? null;
        $edits = $plan['edits'] ?? null;
        if ($source_size < 0 || ! is_int($expected_size) || ! is_array($edits) || [] === $edits) {
            return new \WP_Error('plan_invalid', 'The signing plan geometry is missing.');
        }
        $binding = $plan['binding_algorithm'] ?? 'c2pa.hash.data';
        $layout = self::carrier_layout($plan);
        if ('riff_boxes' === $layout) {
            return self::derive_riff_boxes_program($source, $source_size, $expected_size, $edits, $plan);
        }
        if ('bmff_reserved_region' === $layout) {
            return self::derive_bmff_region_program($source, $source_size, $expected_size, $edits, $plan);
        }
        if ('id3_appended' === $layout) {
            return self::derive_id3_appended_program($source, $source_size, $expected_size, $edits, $plan);
        }
        if ('' !== $layout) {
            return new \WP_Error('plan_invalid', 'The signing plan names an unknown continuity layout.');
        }
        if ('c2pa.hash.bmff.v3' === $binding) {
            return self::derive_bmff_hash_program($source, $source_size, $expected_size, $edits, $plan);
        }
        if ('c2pa.hash.data' !== $binding) {
            return new \WP_Error('plan_invalid', 'The signing plan uses an unsupported hard-binding algorithm.');
        }

        $authorized = self::authorize_data_edits($source, $source_size, $expected_size, $edits, $plan);
        if (is_wp_error($authorized)) {
            return $authorized;
        }

        $cursor = 0;
        $output_size = 0;
        $material_size = 0;
        $carrier_count = 0;
        $carrier_output_start = -1;
        $program = [];
        foreach ($edits as $edit) {
            if (! is_array($edit) || ! is_string($edit['op'] ?? null)) {
                return new \WP_Error('plan_invalid', 'The signing edit list is malformed.');
            }
            $offset = self::strict_nonnegative_int($edit['offset'] ?? null);
            if ('insert_carrier' === $edit['op']) {
                $length = self::strict_nonnegative_int($edit['length'] ?? null);
                $kind = 'carrier';
                ++$carrier_count;
            } elseif ('insert_bytes' === $edit['op']) {
                $bytes = base64_decode((string) ($edit['b64'] ?? ''), true);
                $length = false === $bytes ? null : strlen($bytes);
                $kind = 'literal_insert';
            } elseif ('delete' === $edit['op']) {
                $length = self::strict_nonnegative_int($edit['length'] ?? null);
                $kind = 'delete';
            } elseif ('patch' === $edit['op']) {
                $bytes = base64_decode((string) ($edit['b64'] ?? ''), true);
                $length = false === $bytes ? null : strlen($bytes);
                $kind = 'patch';
            } else {
                return new \WP_Error('plan_invalid', 'The signing edit list contains an unknown operation.');
            }
            if (null === $offset || null === $length || $length <= 0 || $offset < $cursor || $offset > $source_size) {
                return new \WP_Error('plan_invalid', 'A signing edit operation is out of order or out of bounds.');
            }
            $copy_length = $offset - $cursor;
            if ($copy_length > 0) {
                self::append_range_item($program, $cursor, $copy_length);
                $output_size += $copy_length;
                $material_size += $copy_length;
            }
            $cursor = $offset;
            if ('carrier' === $kind) {
                $carrier_output_start = $output_size;
                $output_size += $length;
            } elseif ('literal_insert' === $kind) {
                $program[] = ['lit' => base64_encode($bytes)];
                $output_size += $length;
                $material_size += $length;
            } elseif ('delete' === $kind) {
                if ($cursor + $length > $source_size) {
                    return new \WP_Error('plan_invalid', 'A signing delete is out of bounds.');
                }
                $cursor += $length;
            } else {
                if ($cursor + $length > $source_size) {
                    return new \WP_Error('plan_invalid', 'A signing patch is out of bounds.');
                }
                $program[] = ['lit' => base64_encode($bytes)];
                $cursor += $length;
                $output_size += $length;
                $material_size += $length;
            }
        }
        $tail = $source_size - $cursor;
        if ($tail > 0) {
            self::append_range_item($program, $cursor, $tail);
            $output_size += $tail;
            $material_size += $tail;
        }
        $carrier_length = $output_size - $material_size;
        if (
            1 !== $carrier_count
            || $output_size !== $expected_size
            || $material_size <= 0
            || ! self::same_geometry($plan['carrier_span'] ?? null, ['offset' => 0, 'length' => $carrier_length])
            || ! self::same_geometry($plan['carrier_output_span'] ?? null, ['offset' => $carrier_output_start, 'length' => $carrier_length])
        ) {
            return new \WP_Error('plan_geometry_mismatch', 'The signing edits do not describe the complete output geometry.');
        }
        return $program;
    }
    /**
     * Require data-family edits to match geometry parsed from the locked source.
     *
     * Every advertised data-hash family is fail-closed. The MIME selected for
     * sparse planning is retained in the plan and selects one bounded parser.
     *
     * @return true|\WP_Error
     */
    private static function authorize_data_edits(
        $source,
        int $source_size,
        int $expected_size,
        array $edits,
        array $plan
    ) {
        $mime = $plan['mime'] ?? null;
        if (! is_string($mime) || '' === $mime) {
            return new \WP_Error('plan_invalid', 'The signing plan has no media type.');
        }
        $prefix_length = min(16, $source_size);
        if ($prefix_length <= 0) {
            return new \WP_Error('structure_invalid', 'The source media file is empty.');
        }
        $prefix = self::read_exact_at($source, 0, $prefix_length);
        if (is_wp_error($prefix)) {
            return $prefix;
        }
        $carrier_span = $plan['carrier_span'] ?? null;
        $carrier_length = is_array($carrier_span)
            ? self::strict_nonnegative_int($carrier_span['length'] ?? null)
            : null;
        if (
            null === $carrier_length
            || $carrier_length <= 0
            || ! self::same_geometry($carrier_span, ['offset' => 0, 'length' => $carrier_length])
        ) {
            return new \WP_Error('plan_geometry_mismatch', 'The signing plan has invalid carrier geometry.');
        }

        $candidate_geometries = false;
        if (in_array($mime, ['image/jpeg', 'image/pjpeg'], true) && str_starts_with($prefix, "\xff\xd8")) {
            $geometry = self::derive_jpeg_edit_geometry($source, $source_size, $carrier_length);
        } elseif ('image/png' === $mime && str_starts_with($prefix, "\x89PNG\r\n\x1a\n")) {
            $geometry = self::derive_png_edit_geometry($source, $source_size, $carrier_length);
        } elseif (in_array($mime, ['audio/wav', 'image/webp', 'video/x-msvideo'], true) && str_starts_with($prefix, 'RIFF')) {
            $geometry = self::derive_riff_edit_geometry($source, $source_size, $carrier_length);
        } elseif (in_array($mime, ['image/tiff', 'image/x-adobe-dng'], true)) {
            $manifest_length = self::strict_nonnegative_int($plan['expected_manifest_size'] ?? null);
            $geometry = null === $manifest_length || $manifest_length <= 0
                ? new \WP_Error('plan_invalid', 'The TIFF signing plan has no manifest reservation.')
                : self::derive_tiff_edit_geometry($source, $source_size, $carrier_length, $manifest_length);
            $candidate_geometries = true;
        } elseif ('image/gif' === $mime) {
            $geometry = self::derive_gif_edit_geometry($source, $source_size, $carrier_length);
        } elseif ('image/svg+xml' === $mime) {
            $geometry = self::derive_svg_edit_geometry($source, $source_size, $carrier_length);
        } elseif ('audio/mpeg' === $mime) {
            $geometry = self::derive_id3_edit_geometry($source, $source_size, $carrier_length);
        } elseif ('audio/flac' === $mime) {
            $geometry = self::derive_flac_edit_geometry($source, $source_size, $carrier_length);
        } elseif ('audio/ogg' === $mime) {
            $geometry = self::derive_ogg_edit_geometry($source, $source_size, $carrier_length);
        } elseif ('image/jxl' === $mime) {
            $geometry = self::derive_jxl_edit_geometry($source, $source_size, $carrier_length);
        } else {
            return new \WP_Error('hash_mode_unsupported', 'The data-hash media format has no local edit authority.');
        }
        if (is_wp_error($geometry)) {
            return $geometry;
        }
        $geometries = $candidate_geometries ? $geometry : [$geometry];
        foreach ($geometries as $candidate) {
            if (
                self::same_geometry($edits, $candidate['edits'])
                && $expected_size === $candidate['final_size']
                && self::same_geometry($plan['carrier_output_span'] ?? null, [
                    'offset' => $candidate['output_start'],
                    'length' => $carrier_length,
                ])
            ) {
                return true;
            }
        }
        return new \WP_Error('plan_geometry_mismatch', 'The signing edits do not match the locally parsed container geometry.');
    }

    /** Strict equality modulo associative object key order, never list order. */
    private static function same_geometry($left, $right): bool
    {
        if (! is_array($left) || ! is_array($right)) {
            return $left === $right;
        }
        if (array_is_list($left) !== array_is_list($right) || count($left) !== count($right)) {
            return false;
        }
        if (! array_is_list($left)) {
            ksort($left);
            ksort($right);
        }
        if (array_keys($left) !== array_keys($right)) {
            return false;
        }
        foreach ($left as $key => $value) {
            if (! self::same_geometry($value, $right[$key])) {
                return false;
            }
        }
        return true;
    }

    /** @return array{edits:array<int,array<string,mixed>>,final_size:int,output_start:int}|\WP_Error */
    private static function derive_jpeg_edit_geometry($source, int $source_size, int $carrier_length)
    {
        $geometry = HashMediaPlanner::jpeg_geometry($source, $source_size);
        if (is_wp_error($geometry)) {
            return $geometry;
        }
        if (count($geometry['deletes']) > 1) {
            return new \WP_Error('structure_invalid', 'Multiple JPEG C2PA carriers are ambiguous.');
        }
        return self::canonical_data_geometry(
            $source_size,
            $geometry['insert_at'],
            $carrier_length,
            $geometry['deletes'],
            []
        );
    }

    /** @return array{edits:array<int,array<string,mixed>>,final_size:int,output_start:int}|\WP_Error */
    private static function derive_png_edit_geometry($source, int $source_size, int $carrier_length)
    {
        $position = 8;
        $deletes = [];
        $first = true;
        while ($position + 12 <= $source_size) {
            $header = self::read_exact_at($source, $position, 8);
            if (is_wp_error($header)) {
                return $header;
            }
            $length = unpack('Nlength', substr($header, 0, 4))['length'];
            $type = substr($header, 4, 4);
            $end = $position + 12 + $length;
            if ($end <= $position || $end > $source_size) {
                return new \WP_Error('structure_invalid', 'A PNG chunk is out of bounds.');
            }
            if ($first) {
                if ('IHDR' !== $type || 13 !== $length) {
                    return new \WP_Error('structure_invalid', 'The PNG does not begin with a canonical IHDR chunk.');
                }
                $first = false;
            }
            if ('caBX' === $type) {
                $valid = HashMediaPlanner::validate_store_payload(
                    $source,
                    $position + 8,
                    $length,
                    'PNG'
                );
                if (is_wp_error($valid)) {
                    return $valid;
                }
                $deletes[] = [$position, $end - $position];
            }
            if ('IEND' === $type) {
                if (0 !== $length || $end !== $source_size) {
                    return new \WP_Error('structure_invalid', 'The PNG IEND geometry is invalid.');
                }
                if (count($deletes) > 1) {
                    return new \WP_Error('structure_invalid', 'Multiple PNG C2PA carriers are ambiguous.');
                }
                return self::canonical_data_geometry($source_size, $position, $carrier_length, $deletes, []);
            }
            $position = $end;
        }
        return new \WP_Error('structure_invalid', 'The PNG chunk table has no complete IEND chunk.');
    }

    /** @return array{edits:array<int,array<string,mixed>>,final_size:int,output_start:int}|\WP_Error */
    private static function derive_riff_edit_geometry($source, int $source_size, int $carrier_length)
    {
        if ($source_size < 12 || 0 !== ($source_size & 1) || $carrier_length < 8 || 0 !== ($carrier_length & 1)) {
            return new \WP_Error('structure_invalid', 'The RIFF carrier alignment is invalid.');
        }
        $header = self::read_exact_at($source, 0, 12);
        if (is_wp_error($header)) {
            return $header;
        }
        $declared_size = unpack('Vsize', substr($header, 4, 4))['size'];
        if ($declared_size !== $source_size - 8) {
            return new \WP_Error('structure_invalid', 'The RIFF size field does not match the local file.');
        }
        $position = 12;
        $deletes = [];
        while ($position + 8 <= $source_size) {
            $chunk = self::read_exact_at($source, $position, 8);
            if (is_wp_error($chunk)) {
                return $chunk;
            }
            $length = unpack('Vlength', substr($chunk, 4, 4))['length'];
            $padded = $length + ($length & 1);
            $end = $position + 8 + $padded;
            if ($end <= $position || $end > $source_size) {
                return new \WP_Error('structure_invalid', 'A RIFF chunk is out of bounds.');
            }
            if ('C2PA' === substr($chunk, 0, 4)) {
                $valid = HashMediaPlanner::validate_store_payload(
                    $source,
                    $position + 8,
                    $length,
                    'RIFF'
                );
                if (is_wp_error($valid)) {
                    return $valid;
                }
                $deletes[] = [$position, $end - $position];
            }
            $position = $end;
        }
        if ($position !== $source_size) {
            return new \WP_Error('structure_invalid', 'The RIFF chunk table has a coverage gap.');
        }
        if (count($deletes) > 1) {
            return new \WP_Error('structure_invalid', 'Multiple RIFF C2PA carriers are ambiguous.');
        }
        $removed = array_sum(array_column($deletes, 1));
        $final_size = $source_size - $removed + $carrier_length;
        if ($final_size < 8 || $final_size - 8 > 0xffffffff) {
            return new \WP_Error('structure_invalid', 'The signed RIFF size is out of range.');
        }
        return self::canonical_data_geometry(
            $source_size,
            $source_size,
            $carrier_length,
            $deletes,
            [[4, pack('V', $final_size - 8)]]
        );
    }

    /** @return array<int,array<string,mixed>>|\WP_Error */
    private static function derive_tiff_edit_geometry(
        $source,
        int $source_size,
        int $carrier_length,
        int $manifest_length
    ) {
        $tiff = self::parse_tiff_source($source, $source_size);
        if (is_wp_error($tiff)) {
            return $tiff;
        }
        $leading_pad = $source_size & 1;
        $trailing_pad = $manifest_length & 1;
        if (
            $manifest_length <= 0
            || $carrier_length !== $leading_pad + $manifest_length
            || $source_size > PHP_INT_MAX - $carrier_length - $trailing_pad
        ) {
            return new \WP_Error('structure_invalid', 'The TIFF carrier geometry is invalid.');
        }

        $insert_at = $source_size;
        $ifd_output_at = $source_size + $carrier_length + $trailing_pad;
        $manifest_offset = $source_size + $leading_pad;
        $chain = $tiff['chain'];
        $last = [] === $chain ? null : $chain[count($chain) - 1];
        $dropped_tail = is_array($last) && $last['dedicated'];
        $kept_chain = $dropped_tail ? array_slice($chain, 0, -1) : $chain;
        $patches = [];
        $anchor = $tiff['first_ifd_field'];
        foreach ($kept_chain as $position => $ifd) {
            $kept_entries = array_values(array_filter(
                $ifd['entries'],
                static fn(array $entry): bool => 0xcd41 !== $entry['tag']
            ));
            if (count($kept_entries) !== $ifd['count']) {
                $bytes = self::tiff_pack_unsigned(count($kept_entries), $tiff['count_length'], $tiff['little']);
                if (is_wp_error($bytes)) {
                    return $bytes;
                }
                $bytes .= implode('', array_column($kept_entries, 'bytes'));
                if ($position + 1 !== count($kept_chain)) {
                    $next = self::tiff_pack_unsigned($ifd['next'], $tiff['offset_length'], $tiff['little']);
                    if (is_wp_error($next)) {
                        return $next;
                    }
                    $bytes .= $next;
                }
                $patches[] = [$ifd['offset'], $bytes];
            }
            $anchor = $ifd['offset']
                + $tiff['count_length']
                + count($kept_entries) * $tiff['entry_length'];
        }

        $dedicated_ifd = self::build_tiff_manifest_ifd(
            $tiff,
            [],
            $manifest_offset,
            $manifest_length
        );
        if (is_wp_error($dedicated_ifd)) {
            return $dedicated_ifd;
        }
        $anchor_bytes = self::tiff_pack_unsigned(
            $ifd_output_at,
            $tiff['offset_length'],
            $tiff['little']
        );
        if (is_wp_error($anchor_bytes)) {
            return $anchor_bytes;
        }
        $dedicated_patches = $patches;
        $dedicated_patches[] = [$anchor, $anchor_bytes];
        $dedicated = self::canonical_data_geometry(
            $source_size,
            $insert_at,
            $carrier_length,
            [],
            $dedicated_patches,
            str_repeat("\0", $trailing_pad) . $dedicated_ifd
        );
        $dedicated['layout'] = 'dedicated';
        $candidates = [$dedicated];

        if (1 === count($kept_chain)) {
            $main_entries = array_values(array_filter(
                $kept_chain[0]['entries'],
                static fn(array $entry): bool => 0xcd41 !== $entry['tag']
            ));
            usort($main_entries, static fn(array $left, array $right): int => $left['tag'] <=> $right['tag']);
            $unique = true;
            for ($index = 1; $index < count($main_entries); ++$index) {
                if ($main_entries[$index - 1]['tag'] === $main_entries[$index]['tag']) {
                    $unique = false;
                    break;
                }
            }
            if ($unique) {
                $main_ifd = self::build_tiff_manifest_ifd(
                    $tiff,
                    array_column($main_entries, 'bytes'),
                    $manifest_offset,
                    $manifest_length
                );
                $first_ifd_bytes = self::tiff_pack_unsigned(
                    $ifd_output_at,
                    $tiff['offset_length'],
                    $tiff['little']
                );
                if (! is_wp_error($main_ifd) && ! is_wp_error($first_ifd_bytes)) {
                    $main_patches = $patches;
                    $main_patches[] = [$tiff['first_ifd_field'], $first_ifd_bytes];
                    $main = self::canonical_data_geometry(
                        $source_size,
                        $insert_at,
                        $carrier_length,
                        [],
                        $main_patches,
                        str_repeat("\0", $trailing_pad) . $main_ifd
                    );
                    $main['layout'] = 'main_ifd_when_single';
                    array_unshift($candidates, $main);
                }
            }
        }
        return $candidates;
    }

    /**
     * @param array<int,string> $entries
     * @return string|\WP_Error
     */
    private static function build_tiff_manifest_ifd(
        array $tiff,
        array $entries,
        int $manifest_offset,
        int $manifest_length
    ) {
        $tag = self::tiff_pack_unsigned(0xcd41, 2, $tiff['little']);
        $type = self::tiff_pack_unsigned(7, 2, $tiff['little']);
        $count = self::tiff_pack_unsigned($manifest_length, $tiff['offset_length'], $tiff['little']);
        $offset = self::tiff_pack_unsigned($manifest_offset, $tiff['offset_length'], $tiff['little']);
        foreach ([$tag, $type, $count, $offset] as $field) {
            if (is_wp_error($field)) {
                return $field;
            }
        }
        $entries[] = $tag . $type . $count . $offset;
        usort(
            $entries,
            static function (string $left, string $right) use ($tiff): int {
                $left_tag = self::tiff_unsigned(substr($left, 0, 2), $tiff['little']);
                $right_tag = self::tiff_unsigned(substr($right, 0, 2), $tiff['little']);
                return $left_tag <=> $right_tag;
            }
        );
        $prior = null;
        foreach ($entries as $entry) {
            $entry_tag = self::tiff_unsigned(substr($entry, 0, 2), $tiff['little']);
            if (
                strlen($entry) !== $tiff['entry_length']
                || is_wp_error($entry_tag)
                || $entry_tag === $prior
            ) {
                return new \WP_Error('structure_invalid', 'The TIFF insertion contains invalid entries.');
            }
            $prior = $entry_tag;
        }
        $entry_count = self::tiff_pack_unsigned(count($entries), $tiff['count_length'], $tiff['little']);
        $next = self::tiff_pack_unsigned(0, $tiff['offset_length'], $tiff['little']);
        if (is_wp_error($entry_count) || is_wp_error($next)) {
            return is_wp_error($entry_count) ? $entry_count : $next;
        }
        return $entry_count . implode('', $entries) . $next;
    }

    /** @return array<string,mixed>|\WP_Error */
    private static function parse_tiff_source(
        $source,
        int $source_size,
        ?array $staged_carrier = null
    ) {
        if ($source_size < 8) {
            return new \WP_Error('structure_invalid', 'The TIFF header is truncated.');
        }
        $header = self::read_exact_at($source, 0, min(16, $source_size));
        if (is_wp_error($header)) {
            return $header;
        }
        $little = 'II' === substr($header, 0, 2);
        if (! $little && 'MM' !== substr($header, 0, 2)) {
            return new \WP_Error('structure_invalid', 'The TIFF byte order is invalid.');
        }
        $magic = self::tiff_unsigned(substr($header, 2, 2), $little);
        if (42 === $magic) {
            $big = false;
            $header_length = 8;
            $count_length = 2;
            $entry_length = 12;
            $offset_length = 4;
            $first_ifd_field = 4;
        } elseif (43 === $magic) {
            if (
                strlen($header) < 16
                || 8 !== self::tiff_unsigned(substr($header, 4, 2), $little)
                || 0 !== self::tiff_unsigned(substr($header, 6, 2), $little)
            ) {
                return new \WP_Error('structure_invalid', 'The BigTIFF header is invalid.');
            }
            $big = true;
            $header_length = 16;
            $count_length = 8;
            $entry_length = 20;
            $offset_length = 8;
            $first_ifd_field = 8;
        } else {
            return new \WP_Error('structure_invalid', 'The TIFF magic is invalid.');
        }
        $ifd = self::tiff_unsigned(substr($header, $first_ifd_field, $offset_length), $little);
        if (is_wp_error($ifd)) {
            return $ifd;
        }

        $visited = [];
        $spans = [];
        $chain = [];
        $manifest_count = 0;
        $manifest_ifd_offset = null;
        while (0 !== $ifd) {
            if (
                isset($visited[$ifd])
                || count($visited) >= 64
                || $ifd < $header_length
                || $ifd > $source_size - $count_length
            ) {
                return new \WP_Error('structure_invalid', 'The TIFF IFD chain is invalid.');
            }
            $visited[$ifd] = true;
            $count_bytes = self::read_exact_at($source, $ifd, $count_length);
            if (is_wp_error($count_bytes)) {
                return $count_bytes;
            }
            $count = self::tiff_unsigned($count_bytes, $little);
            if (is_wp_error($count)) {
                return $count;
            }
            $fixed = $count_length + $offset_length;
            if (
                $count > self::MAX_PLAN_ITEMS
                || $source_size - $ifd < $fixed
                || $count > intdiv($source_size - $ifd - $fixed, $entry_length)
            ) {
                return new \WP_Error('structure_invalid', 'A TIFF IFD is out of bounds.');
            }
            $length = $fixed + $count * $entry_length;
            $end = $ifd + $length;
            foreach ($spans as [$prior_start, $prior_end]) {
                if ($prior_start < $end && $ifd < $prior_end) {
                    return new \WP_Error('structure_invalid', 'The TIFF IFD tables overlap.');
                }
            }
            $spans[] = [$ifd, $end];
            $table = self::read_exact_at($source, $ifd, $length);
            if (is_wp_error($table)) {
                return $table;
            }

            $entries = [];
            for ($index = 0; $index < $count; ++$index) {
                $entry_at = $count_length + $index * $entry_length;
                $entry = substr($table, $entry_at, $entry_length);
                $tag = self::tiff_unsigned(substr($entry, 0, 2), $little);
                if (is_wp_error($tag)) {
                    return $tag;
                }
                if ($big) {
                    $value_count = self::tiff_unsigned(substr($entry, 4, 8), $little);
                    $value_or_offset = self::tiff_unsigned(substr($entry, 12, 8), $little);
                    if (is_wp_error($value_count) || is_wp_error($value_or_offset)) {
                        return is_wp_error($value_count) ? $value_count : $value_or_offset;
                    }
                }
                $entries[] = ['tag' => $tag, 'bytes' => $entry];
                if (0xcd41 !== $tag) {
                    continue;
                }
                ++$manifest_count;
                $manifest_ifd_offset = $ifd;
                if ($manifest_count > 1) {
                    return new \WP_Error('structure_invalid', 'Multiple TIFF C2PA carriers are ambiguous.');
                }
                if (7 !== self::tiff_unsigned(substr($entry, 2, 2), $little)) {
                    return new \WP_Error('structure_invalid', 'A TIFF C2PA entry has an invalid type.');
                }
                $store_length = self::tiff_unsigned(substr($entry, 4, $offset_length), $little);
                if (is_wp_error($store_length)) {
                    return $store_length;
                }
                $store_offset = $store_length <= $offset_length
                    ? $ifd + $entry_at + 4 + $offset_length
                    : self::tiff_unsigned(substr($entry, 4 + $offset_length, $offset_length), $little);
                if (is_wp_error($store_offset)) {
                    return $store_offset;
                }
                if ($store_offset > $source_size || $store_length > $source_size - $store_offset) {
                    return new \WP_Error('structure_invalid', 'A TIFF C2PA manifest is out of bounds.');
                }
                if (null !== $staged_carrier) {
                    $expected_offset = self::strict_nonnegative_int($staged_carrier['offset'] ?? null);
                    $carrier_length = self::strict_nonnegative_int($staged_carrier['length'] ?? null);
                    $manifest_length = self::strict_nonnegative_int($staged_carrier['manifest_length'] ?? null);
                    if (
                        null === $expected_offset
                        || null === $carrier_length
                        || null === $manifest_length
                        || $manifest_length <= 0
                        || $store_offset !== $expected_offset
                        || $store_length !== $manifest_length
                        || $store_length > $carrier_length
                    ) {
                        return new \WP_Error('plan_geometry_mismatch', 'The staged TIFF manifest tag does not match the carrier span.');
                    }
                    $reserved = self::read_exact_at($source, $store_offset, $store_length);
                    if (is_wp_error($reserved) || strspn($reserved, "\0") !== strlen($reserved)) {
                        return new \WP_Error('plan_geometry_mismatch', 'The staged TIFF carrier reservation is not zero-filled.');
                    }
                } else {
                    $valid = HashMediaPlanner::validate_store_payload(
                        $source,
                        $store_offset,
                        $store_length,
                        'TIFF'
                    );
                    if (is_wp_error($valid)) {
                        return $valid;
                    }
                }
            }
            $next_at = $count_length + $count * $entry_length;
            $next = self::tiff_unsigned(substr($table, $next_at, $offset_length), $little);
            if (is_wp_error($next)) {
                return $next;
            }
            $chain[] = [
                'offset' => $ifd,
                'count' => $count,
                'entries' => $entries,
                'next' => $next,
                'dedicated' => $count > 0 && count(array_filter(
                    $entries,
                    static fn(array $entry): bool => 0xcd41 === $entry['tag']
                )) === $count,
            ];
            $ifd = $next;
        }
        return [
            'big' => $big,
            'little' => $little,
            'header_length' => $header_length,
            'count_length' => $count_length,
            'entry_length' => $entry_length,
            'offset_length' => $offset_length,
            'first_ifd_field' => $first_ifd_field,
            'chain' => $chain,
            'manifest_ifd_offset' => $manifest_ifd_offset,
            'manifest_count' => $manifest_count,
        ];
    }

    /** @return true|\WP_Error */
    private static function validate_staged_tiff_layout($staged, array $plan, array $geometry)
    {
        $stat = fstat($staged);
        $staged_size = is_array($stat) ? self::strict_nonnegative_int($stat['size'] ?? null) : null;
        $carrier_start = self::strict_nonnegative_int($geometry['carrier_start'] ?? null);
        $carrier_length = self::strict_nonnegative_int($geometry['carrier_length'] ?? null);
        $manifest_length = self::strict_nonnegative_int($plan['expected_manifest_size'] ?? null);
        $leading_pad = null === $carrier_start ? null : ($carrier_start & 1);
        $trailing_pad = null === $manifest_length ? null : ($manifest_length & 1);
        if (
            null === $staged_size
            || null === $carrier_start
            || null === $carrier_length
            || null === $manifest_length
            || $carrier_length <= 0
            || $manifest_length <= 0
            || $carrier_length !== $leading_pad + $manifest_length
            || ! self::same_geometry($plan['carrier_output_span'] ?? null, [
                'offset' => $carrier_start,
                'length' => $carrier_length,
            ])
        ) {
            return new \WP_Error('plan_geometry_mismatch', 'The staged TIFF carrier geometry is invalid.');
        }
        if (1 === $trailing_pad) {
            $pad = self::read_exact_at($staged, $carrier_start + $carrier_length, 1);
            if (is_wp_error($pad) || "\0" !== $pad) {
                return new \WP_Error('plan_geometry_mismatch', 'The staged TIFF IFD alignment byte is invalid.');
            }
        }
        $tiff = self::parse_tiff_source(
            $staged,
            $staged_size,
            [
                'offset' => $carrier_start + $leading_pad,
                'length' => $carrier_length,
                'manifest_length' => $manifest_length,
            ]
        );
        if (is_wp_error($tiff)) {
            return $tiff;
        }
        if (
            1 !== ($tiff['manifest_count'] ?? null)
            || $carrier_start + $carrier_length + $trailing_pad !== ($tiff['manifest_ifd_offset'] ?? null)
        ) {
            return new \WP_Error('plan_geometry_mismatch', 'The staged TIFF IFD chain does not reach the inserted manifest IFD.');
        }
        return true;
    }

    /** @return int|\WP_Error */
    private static function tiff_unsigned(string $bytes, bool $little)
    {
        $length = strlen($bytes);
        if (! in_array($length, [2, 4, 8], true)) {
            return new \WP_Error('structure_invalid', 'A TIFF integer field is truncated.');
        }
        $ordered = $little ? strrev($bytes) : $bytes;
        $value = 0;
        for ($index = 0; $index < $length; ++$index) {
            $byte = ord($ordered[$index]);
            if ($value > intdiv(PHP_INT_MAX - $byte, 256)) {
                return new \WP_Error('structure_invalid', 'A TIFF integer exceeds PHP_INT_MAX.');
            }
            $value = $value * 256 + $byte;
        }
        return $value;
    }

    /** @return string|\WP_Error */
    private static function tiff_pack_unsigned(int $value, int $width, bool $little)
    {
        if ($value < 0 || ! in_array($width, [2, 4, 8], true)) {
            return new \WP_Error('structure_invalid', 'A TIFF integer cannot be encoded.');
        }
        $remaining = $value;
        $bytes = '';
        for ($index = 0; $index < $width; ++$index) {
            $bytes = chr($remaining % 256) . $bytes;
            $remaining = intdiv($remaining, 256);
        }
        if (0 !== $remaining) {
            return new \WP_Error('structure_invalid', 'A TIFF integer exceeds its field width.');
        }
        return $little ? strrev($bytes) : $bytes;
    }

    /** @return int|\WP_Error */
    private static function gif_subblocks_end($source, int $position, int $source_size)
    {
        for ($items = 0; $items < self::MAX_PLAN_ITEMS; ++$items) {
            if ($position >= $source_size) {
                return new \WP_Error('structure_invalid', 'A GIF sub-block is truncated.');
            }
            $byte = self::read_exact_at($source, $position, 1);
            if (is_wp_error($byte)) {
                return $byte;
            }
            $length = ord($byte);
            ++$position;
            if (0 === $length) {
                return $position;
            }
            if ($position + $length > $source_size) {
                return new \WP_Error('structure_invalid', 'A GIF sub-block is out of bounds.');
            }
            $position += $length;
        }
        return new \WP_Error('structure_invalid', 'The GIF contains too many sub-blocks.');
    }

    /** @return array{edits:array<int,array<string,mixed>>,final_size:int,output_start:int}|\WP_Error */
    private static function derive_gif_edit_geometry($source, int $source_size, int $carrier_length)
    {
        $header = self::read_exact_at($source, 0, min(13, $source_size));
        if (is_wp_error($header) || 13 !== strlen($header) || ! in_array(substr($header, 0, 6), ['GIF87a', 'GIF89a'], true)) {
            return new \WP_Error('structure_invalid', 'The GIF signature is invalid.');
        }
        $patches = 'GIF87a' === substr($header, 0, 6) ? [[0, 'GIF89a']] : [];
        $position = 13 + (0 !== (ord($header[10]) & 0x80) ? 3 * (1 << ((ord($header[10]) & 7) + 1)) : 0);
        if ($position > $source_size) {
            return new \WP_Error('structure_invalid', 'The GIF global color table is out of bounds.');
        }
        $insert_at = $position;
        $deletes = [];
        for ($items = 0; $position < $source_size && $items < self::MAX_PLAN_ITEMS; ++$items) {
            $kind = self::read_exact_at($source, $position, 1);
            if (is_wp_error($kind)) {
                return $kind;
            }
            if ("\x3b" === $kind) {
                if (count($deletes) > 1) {
                    return new \WP_Error('structure_invalid', 'Multiple GIF C2PA carriers are ambiguous.');
                }
                return $position + 1 === $source_size
                    ? self::canonical_data_geometry($source_size, $insert_at, $carrier_length, $deletes, $patches)
                    : new \WP_Error('structure_invalid', 'Bytes follow the GIF trailer.');
            }
            $start = $position;
            if ("\x21" === $kind) {
                $prefix = self::read_exact_at($source, $position, 3);
                if (is_wp_error($prefix)) {
                    return $prefix;
                }
                $label = ord($prefix[1]);
                if (in_array($label, [0xff, 0x01], true)) {
                    $expected = 0xff === $label ? 11 : 12;
                    if (ord($prefix[2]) !== $expected) {
                        return new \WP_Error('structure_invalid', 'A GIF extension header length is invalid.');
                    }
                    $app = self::read_exact_at($source, $position, 3 + $expected);
                    if (is_wp_error($app)) {
                        return $app;
                    }
                    $position += 3 + $expected;
                    $end = self::gif_subblocks_end($source, $position, $source_size);
                    if (is_wp_error($end)) {
                        return $end;
                    }
                    if (0xff === $label && 'C2PA_GIF' . "\x01\x00\x00" === substr($app, 3, 11)) {
                        $payload = self::collect_gif_subblocks($source, $position, $end);
                        if (is_wp_error($payload)) {
                            return $payload;
                        }
                        $valid = self::validate_store_bytes($payload, 'GIF');
                        if (is_wp_error($valid)) {
                            return $valid;
                        }
                        $deletes[] = [$start, $end - $start];
                    }
                    $position = $end;
                } elseif (0xfe === $label) {
                    $position = self::gif_subblocks_end($source, $position + 2, $source_size);
                } elseif (0xf9 === $label) {
                    $control = self::read_exact_at($source, $position, 8);
                    if (is_wp_error($control) || 4 !== ord($control[2]) || "\0" !== $control[7]) {
                        return new \WP_Error('structure_invalid', 'A GIF graphics control extension is invalid.');
                    }
                    $position += 8;
                } else {
                    return new \WP_Error('structure_invalid', 'The GIF contains an unknown extension.');
                }
            } elseif ("\x2c" === $kind) {
                $descriptor = self::read_exact_at($source, $position, 10);
                if (is_wp_error($descriptor)) {
                    return $descriptor;
                }
                $position += 10;
                if (0 !== (ord($descriptor[9]) & 0x80)) {
                    $position += 3 * (1 << ((ord($descriptor[9]) & 7) + 1));
                }
                if ($position >= $source_size) {
                    return new \WP_Error('structure_invalid', 'The GIF image data is truncated.');
                }
                $position = self::gif_subblocks_end($source, $position + 1, $source_size);
            } else {
                return new \WP_Error('structure_invalid', 'The GIF block table is invalid.');
            }
            if (is_wp_error($position)) {
                return $position;
            }
        }
        return new \WP_Error('structure_invalid', 'The GIF trailer is missing.');
    }

    /** @return string|\WP_Error */
    private static function collect_gif_subblocks($source, int $position, int $end)
    {
        $payload = '';
        while ($position < $end) {
            $length_byte = self::read_exact_at($source, $position, 1);
            if (is_wp_error($length_byte)) {
                return $length_byte;
            }
            $length = ord($length_byte);
            ++$position;
            if (0 === $length) {
                return $position === $end ? $payload : new \WP_Error('structure_invalid', 'The GIF carrier terminator is misplaced.');
            }
            $part = self::read_exact_at($source, $position, $length);
            if (is_wp_error($part)) {
                return $part;
            }
            $payload .= $part;
            $position += $length;
        }
        return new \WP_Error('structure_invalid', 'The GIF carrier has no terminator.');
    }

    /** @return array{edits:array<int,array<string,mixed>>,final_size:int,output_start:int}|\WP_Error */
    private static function derive_svg_edit_geometry($source, int $source_size, int $carrier_length)
    {
        if ($source_size > 33_554_432) {
            return new \WP_Error('structure_too_large', 'The SVG structure exceeds the local parser limit.');
        }
        $text = self::read_exact_at($source, 0, $source_size);
        if (is_wp_error($text) || 1 !== preg_match('//u', $text)) {
            return new \WP_Error('structure_invalid', 'The SVG is not valid UTF-8.');
        }
        $root = strpos($text, '<svg');
        $root_end = false === $root ? false : strpos($text, '>', $root);
        if (false === $root || false === $root_end) {
            return new \WP_Error('structure_invalid', 'The SVG root element is missing or unterminated.');
        }
        $spans = [];
        $element_open = '<metadata><c2pa:manifest xmlns:c2pa="http://c2pa.org/manifest">';
        $element_close = '</c2pa:manifest></metadata>';
        $start = strpos($text, $element_open);
        while (false !== $start) {
            $content = $start + strlen($element_open);
            $close = strpos($text, $element_close, $content);
            if (false === $close) {
                return new \WP_Error('structure_invalid', 'The SVG manifest element is unterminated.');
            }
            $encoded = substr($text, $content, $close - $content);
            $store = base64_decode($encoded, true);
            if (false === $store || base64_encode($store) !== $encoded || is_wp_error(self::validate_store_bytes($store, 'SVG'))) {
                return new \WP_Error('structure_invalid', 'The SVG manifest element is malformed.');
            }
            $end = $close + strlen($element_close);
            $spans[] = [$start, $end - $start];
            $start = strpos($text, $element_open, $end);
        }
        if (count($spans) > 1) {
            return new \WP_Error('structure_invalid', 'The SVG contains multiple manifest carriers.');
        }
        return self::canonical_data_geometry($source_size, $root_end + 1, $carrier_length, $spans, []);
    }

    /** @return int|\WP_Error */
    private static function id3_prefix_length($source, int $source_size)
    {
        if ($source_size < 3) {
            return 0;
        }
        $prefix = self::read_exact_at($source, 0, min(10, $source_size));
        if (is_wp_error($prefix)) {
            return $prefix;
        }
        if ('ID3' !== substr($prefix, 0, 3)) {
            return 0;
        }
        if (10 !== strlen($prefix) || ! in_array(ord($prefix[3]), [3, 4], true)) {
            return new \WP_Error('structure_invalid', 'The ID3 header is invalid.');
        }
        $size = 0;
        for ($index = 6; $index < 10; ++$index) {
            $byte = ord($prefix[$index]);
            if (0 !== ($byte & 0x80)) {
                return new \WP_Error('structure_invalid', 'The ID3 size is not synchsafe.');
            }
            $size = ($size << 7) | $byte;
        }
        $length = 10 + $size + (4 === ord($prefix[3]) && 0 !== (ord($prefix[5]) & 0x10) ? 10 : 0);
        return $length <= $source_size ? $length : new \WP_Error('structure_invalid', 'The ID3 tag is out of bounds.');
    }

    /**
     * @return array{tag_length:int,insert_at:int,deletes:array<int,array{0:int,1:int}>,patches:array<int,array{0:int,1:string}>}|\WP_Error
     */
    private static function derive_id3_edit_parts($source, int $source_size, int $carrier_length)
    {
        $tag_length = self::id3_prefix_length($source, $source_size);
        if (is_wp_error($tag_length)) {
            return $tag_length;
        }
        if (0 === $tag_length) {
            return new \WP_Error('structure_invalid', self::ID3_TAG_REQUIRED);
        }
        $header = self::read_exact_at($source, 0, 10);
        if (is_wp_error($header)) {
            return $header;
        }
        $major = ord($header[3]);
        $flags = ord($header[5]);
        if (0 !== ($flags & 0xc0)) {
            return new \WP_Error('structure_invalid', 'ID3 unsynchronization and extended headers are not supported.');
        }
        $body_length = 0;
        for ($index = 6; $index < 10; ++$index) {
            $body_length = ($body_length << 7) | ord($header[$index]);
        }
        $body_end = 10 + $body_length;
        $position = 10;
        $deletes = [];
        $removed_body = 0;
        $found = false;
        $items = 0;
        while ($position < $body_end) {
            if (++$items > self::MAX_PLAN_ITEMS) {
                return new \WP_Error('structure_too_large', 'The ID3 tag contains too many frames.');
            }
            $first = self::read_exact_at($source, $position, 1);
            if (is_wp_error($first)) {
                return $first;
            }
            if ("\0" === $first) {
                $cursor = $position;
                while ($cursor < $body_end) {
                    $take = min(65_536, $body_end - $cursor);
                    $padding = self::read_exact_at($source, $cursor, $take);
                    if (is_wp_error($padding) || '' !== trim($padding, "\0")) {
                        return new \WP_Error('structure_invalid', 'The ID3 padding contains nonzero bytes.');
                    }
                    $cursor += $take;
                }
                $deletes[] = [$position, $body_end - $position];
                $removed_body += $body_end - $position;
                $position = $body_end;
                break;
            }
            if ($position + 10 > $body_end) {
                return new \WP_Error('structure_invalid', 'An ID3 frame header is truncated.');
            }
            $frame = self::read_exact_at($source, $position, 10);
            if (is_wp_error($frame)) {
                return $frame;
            }
            if (4 === $major) {
                $frame_length = 0;
                for ($index = 4; $index < 8; ++$index) {
                    $byte = ord($frame[$index]);
                    if (0 !== ($byte & 0x80)) {
                        return new \WP_Error('structure_invalid', 'An ID3v2.4 frame size is not synchsafe.');
                    }
                    $frame_length = ($frame_length << 7) | $byte;
                }
            } else {
                $frame_length = unpack('N', substr($frame, 4, 4))[1];
            }
            $frame_end = $position + 10 + $frame_length;
            if ($frame_end > $body_end) {
                return new \WP_Error('structure_invalid', 'An ID3 frame is out of bounds.');
            }
            if ('GEOB' === substr($frame, 0, 4) && $frame_length >= 18) {
                $prefix = self::read_exact_at($source, $position + 10, 18);
                if (! is_wp_error($prefix) && "\0application/c2pa\0" === $prefix) {
                    if ($found) {
                        return new \WP_Error('structure_invalid', 'The ID3 tag has multiple C2PA frames.');
                    }
                    if ($frame_length > self::MAX_CARRIER_BYTES) {
                        return new \WP_Error('structure_too_large', 'The ID3 C2PA frame exceeds the carrier limit.');
                    }
                    $payload = self::read_exact_at($source, $position + 10, $frame_length);
                    $store = is_wp_error($payload) ? $payload : self::extract_id3_geob_store($payload);
                    if (is_wp_error($store) || is_wp_error(self::validate_store_bytes($store, 'ID3'))) {
                        return new \WP_Error('structure_invalid', 'The ID3 C2PA frame is malformed.');
                    }
                    $deletes[] = [$position, $frame_end - $position];
                    $removed_body += $frame_end - $position;
                    $found = true;
                }
            }
            $position = $frame_end;
        }
        $patches = [];
        if (4 === $major && 0 !== ($flags & 0x10)) {
            $footer = self::read_exact_at($source, $body_end, 10);
            if (is_wp_error($footer) || '3DI' !== substr($footer, 0, 3)) {
                return new \WP_Error('structure_invalid', 'The ID3 footer is malformed.');
            }
            $deletes[] = [$body_end, 10];
            $patches[] = [5, chr($flags & ~0x10)];
        }
        $new_body_length = $body_length - $removed_body + $carrier_length;
        if ($new_body_length > 0x0fffffff) {
            return new \WP_Error('structure_invalid', 'The ID3 tag exceeds the synchsafe size limit.');
        }
        $patches[] = [6, self::synchsafe_id3_bytes($new_body_length)];
        return [
            'tag_length' => $tag_length,
            'insert_at' => $body_end,
            'deletes' => $deletes,
            'patches' => $patches,
        ];
    }

    private static function synchsafe_id3_bytes(int $size): string
    {
        return chr(($size >> 21) & 0x7f)
            . chr(($size >> 14) & 0x7f)
            . chr(($size >> 7) & 0x7f)
            . chr($size & 0x7f);
    }

    /** @return string|\WP_Error */
    private static function extract_id3_geob_store(string $payload)
    {
        if ('' === $payload || "\0" !== $payload[0]) {
            return new \WP_Error('structure_invalid', 'The ID3 GEOB encoding is unsupported.');
        }
        $position = 1;
        for ($field = 0; $field < 3; ++$field) {
            $end = strpos($payload, "\0", $position);
            if (false === $end) {
                return new \WP_Error('structure_invalid', 'The ID3 GEOB fields are unterminated.');
            }
            if (0 === $field && 'application/c2pa' !== substr($payload, $position, $end - $position)) {
                return new \WP_Error('structure_invalid', 'The ID3 GEOB MIME type is invalid.');
            }
            $position = $end + 1;
        }
        if (strlen($payload) - $position > self::MAX_MANIFEST_BYTES) {
            return new \WP_Error('structure_too_large', 'The ID3 C2PA store exceeds the manifest limit.');
        }
        return substr($payload, $position);
    }

    /** @return array{edits:array<int,array<string,mixed>>,final_size:int,output_start:int}|\WP_Error */
    private static function derive_id3_edit_geometry($source, int $source_size, int $carrier_length)
    {
        $parts = self::derive_id3_edit_parts($source, $source_size, $carrier_length);
        if (is_wp_error($parts)) {
            return $parts;
        }
        return self::canonical_data_geometry(
            $source_size,
            $parts['insert_at'],
            $carrier_length,
            $parts['deletes'],
            $parts['patches']
        );
    }

    /** @return array{edits:array<int,array<string,mixed>>,final_size:int,output_start:int}|\WP_Error */
    private static function derive_flac_edit_geometry($source, int $source_size, int $carrier_length)
    {
        $id3_parts = self::derive_id3_edit_parts($source, $source_size, $carrier_length);
        if (is_wp_error($id3_parts)) {
            return $id3_parts;
        }
        $id3 = $id3_parts['tag_length'];
        $magic = self::read_exact_at($source, $id3, 4);
        if (is_wp_error($magic) || 'fLaC' !== $magic) {
            return new \WP_Error('structure_invalid', 'The FLAC signature is invalid.');
        }
        $position = $id3 + 4;
        $deletes = $id3_parts['deletes'];
        $patches = $id3_parts['patches'];
        $manifest_blocks = 0;
        $kept = [];
        for ($items = 0; $items < self::MAX_PLAN_ITEMS; ++$items) {
            $header = self::read_exact_at($source, $position, 4);
            if (is_wp_error($header)) {
                return $header;
            }
            $length = (ord($header[1]) << 16) | (ord($header[2]) << 8) | ord($header[3]);
            $end = $position + 4 + $length;
            if ($end > $source_size) {
                return new \WP_Error('structure_invalid', 'A FLAC metadata block is out of bounds.');
            }
            $kind = ord($header[0]) & 0x7f;
            $is_c2pa = 2 === $kind && $length >= 4 && 'c2pa' === self::read_exact_at($source, $position + 4, 4);
            if ($is_c2pa) {
                if ($length - 4 > self::MAX_MANIFEST_BYTES) {
                    return new \WP_Error('structure_too_large', 'The FLAC C2PA store exceeds the manifest limit.');
                }
                $valid = HashMediaPlanner::validate_store_payload($source, $position + 8, $length - 4, 'FLAC');
                if (is_wp_error($valid)) {
                    return $valid;
                }
                $deletes[] = [$position, 4 + $length];
                ++$manifest_blocks;
                if ($manifest_blocks > 1) {
                    return new \WP_Error('structure_invalid', 'Multiple FLAC C2PA carriers are ambiguous.');
                }
            } else {
                $kept[] = [$position, ord($header[0])];
            }
            $position = $end;
            if (0 !== (ord($header[0]) & 0x80)) {
                break;
            }
        }
        if ([] === $kept) {
            return new \WP_Error('structure_invalid', 'The FLAC has no retained metadata block.');
        }
        $flac_patches = [];
        foreach ($kept as $index => [$offset, $old]) {
            $new = $index + 1 === count($kept) ? $old | 0x80 : $old & 0x7f;
            if ($new !== $old) {
                $flac_patches[] = [$offset, chr($new)];
            }
        }
        return self::canonical_data_geometry(
            $source_size,
            $id3_parts['insert_at'],
            $carrier_length,
            $deletes,
            array_merge($patches, $flac_patches)
        );
    }

    /** @return string|\WP_Error */
    private static function ogg_first_packet($source, array $pages, int $serial)
    {
        $packet = '';
        foreach ($pages as $page) {
            if ($page['serial'] !== $serial) {
                continue;
            }
            $position = $page['body'];
            for ($index = 0, $count = strlen($page['laces']); $index < $count; ++$index) {
                $length = ord($page['laces'][$index]);
                if ($length > 0) {
                    if (strlen($packet) > self::MAX_MANIFEST_BYTES + 5 - $length) {
                        return new \WP_Error('structure_too_large', 'The Ogg C2PA packet exceeds the manifest limit.');
                    }
                    $part = self::read_exact_at($source, $position, $length);
                    if (is_wp_error($part)) {
                        return $part;
                    }
                    $packet .= $part;
                }
                $position += $length;
                if ($length < 255) {
                    return $packet;
                }
            }
        }
        return new \WP_Error('structure_invalid', 'An Ogg first packet is unterminated.');
    }
    /** @return string|\WP_Error */
    private static function extract_strict_ogg_carrier($source, array $pages)
    {
        // The shared parser already validated CRC, flags and packet framing.
        if ([] === $pages || 1 !== count(array_unique(array_column($pages, 'serial')))) {
            return new \WP_Error('carrier_structure_mismatch', 'The returned Ogg carrier must contain one logical stream.');
        }
        $packet = self::ogg_first_packet($source, $pages, $pages[0]['serial']);
        return is_string($packet) && str_starts_with($packet, "\0c2pa")
            ? substr($packet, 5)
            : new \WP_Error('carrier_structure_mismatch', 'The returned Ogg carrier packet is invalid.');
    }

    /** @return array{edits:array<int,array<string,mixed>>,final_size:int,output_start:int}|\WP_Error */
    private static function derive_ogg_edit_geometry($source, int $source_size, int $carrier_length)
    {
        $parsed = HashMediaPlanner::parse_ogg_pages($source, $source_size);
        if (is_wp_error($parsed)) {
            return $parsed;
        }
        $pages = $parsed['pages'];
        $manifest_serial = $parsed['manifest_serial'];
        if (null !== $manifest_serial) {
            $packet = self::ogg_first_packet($source, $pages, $manifest_serial);
            if (is_wp_error($packet)) {
                return $packet;
            }
            $valid = self::validate_store_bytes(substr($packet, 5), 'Ogg');
            if (is_wp_error($valid)) {
                return $valid;
            }
        }
        $insert_at = $source_size;
        foreach ($pages as $page) {
            if (0 === ($page['type'] & 2)) {
                $insert_at = $page['start'];
                break;
            }
        }
        $deletes = [];
        foreach ($pages as $page) {
            if ($manifest_serial === $page['serial']) {
                $deletes[] = [$page['start'], $page['end'] - $page['start']];
            }
        }
        return self::canonical_data_geometry($source_size, $insert_at, $carrier_length, $deletes, []);
    }

    /** @return array{edits:array<int,array<string,mixed>>,final_size:int,output_start:int}|\WP_Error */
    private static function derive_jxl_edit_geometry($source, int $source_size, int $carrier_length)
    {
        $boxes = self::parse_bmff_top_boxes($source, $source_size, false);
        if (is_wp_error($boxes) || [] === $boxes || 'JXL ' !== $boxes[0]['type']) {
            return new \WP_Error('structure_invalid', 'The JXL signature box is missing.');
        }
        $insert_at = $boxes[0]['end'];
        $deletes = [];
        foreach ($boxes as $box) {
            if ('ftyp' === $box['type']) {
                $insert_at = $box['end'];
                break;
            }
        }
        foreach ($boxes as $box) {
            if ('jumb' !== $box['type']) {
                continue;
            }
            $is_store = HashMediaPlanner::store_payload_is_complete(
                $source,
                $box['start'],
                $box['end'] - $box['start']
            );
            if (is_wp_error($is_store)) {
                return $is_store;
            }
            if ($is_store) {
                $deletes[] = [$box['start'], $box['end'] - $box['start']];
            }
        }
        if (count($deletes) > 1) {
            return new \WP_Error('structure_invalid', 'Multiple JXL C2PA carriers are ambiguous.');
        }
        return self::canonical_data_geometry($source_size, $insert_at, $carrier_length, $deletes, []);
    }

    /** @return array{0:string,1:string}|\WP_Error */
    private static function decode_finalize_material(array $result, array $plan)
    {
        $carrier_encoded = $result['carrier_b64'] ?? null;
        $manifest_encoded = $result['manifest_store_b64'] ?? null;
        $expected_manifest_size = self::strict_nonnegative_int($plan['expected_manifest_size'] ?? null);
        if (
            ! is_string($carrier_encoded)
            || ! is_string($manifest_encoded)
            || '' === $carrier_encoded
            || '' === $manifest_encoded
            || strlen($carrier_encoded) > 4 * intdiv(self::MAX_CARRIER_BYTES + 2, 3)
            || strlen($manifest_encoded) > 4 * intdiv(self::MAX_MANIFEST_BYTES + 2, 3)
            || null === $expected_manifest_size
            || $expected_manifest_size <= 0
            || $expected_manifest_size > self::MAX_MANIFEST_BYTES
        ) {
            return new \WP_Error('finalize_too_large', 'The signing service returned oversized manifest material.');
        }
        $carrier = base64_decode($carrier_encoded, true);
        $manifest = base64_decode($manifest_encoded, true);
        if (
            false === $carrier
            || false === $manifest
            || '' === $carrier
            || '' === $manifest
            || strlen($carrier) > self::MAX_CARRIER_BYTES
            || strlen($manifest) > self::MAX_MANIFEST_BYTES
            || strlen($manifest) !== $expected_manifest_size
        ) {
            return new \WP_Error('finalize_invalid', 'The signing service returned invalid manifest material.');
        }
        return [$carrier, $manifest];
    }

    /** @return true|\WP_Error */
    private static function validate_finalize_result(
        array $result,
        array $plan,
        string $digest,
        string $carrier,
        string $manifest,
        $source
    ) {
        if (
            ! is_string($result['carrier_b64'] ?? null)
            || ! is_string($result['manifest_store_b64'] ?? null)
            || base64_encode($carrier) !== $result['carrier_b64']
            || base64_encode($manifest) !== $result['manifest_store_b64']
        ) {
            return new \WP_Error('finalize_invalid', 'The signing service returned noncanonical base64 material.');
        }
        $manifest_hash = hash('sha256', $manifest);
        $carrier_hash = hash('sha256', $carrier);
        $binding = $result['binding'] ?? null;
        $layout = self::carrier_layout($plan);
        if ('riff_boxes' === $layout) {
            $expected_binding = self::riff_binding_from_plan($plan, $digest);
            $expected_commitment = is_wp_error($expected_binding)
                ? $expected_binding
                : WatermarkContinuity::riff_commitment($expected_binding);
            $actual_commitment = is_array($binding) ? WatermarkContinuity::riff_commitment($binding) : null;
            $binding_matches = is_string($expected_commitment)
                && is_string($actual_commitment)
                && hash_equals($expected_commitment, $actual_commitment)
                && ($result['binding_commitment'] ?? null) === $expected_commitment;
        } else {
            $binding_matches = ($result['binding_commitment'] ?? null) === $digest
                && is_array($binding)
                && ($binding['digest'] ?? null) === $digest;
        }
        if (
            ($result['binding_algorithm'] ?? null) !== ($plan['binding_algorithm'] ?? 'c2pa.hash.data')
            || ! $binding_matches
            || ($result['manifest_sha256'] ?? null) !== $manifest_hash
            || ($result['carrier_sha256'] ?? null) !== $carrier_hash
            || ($result['expected_final_size'] ?? null) !== ($plan['expected_final_size'] ?? null)
        ) {
            return new \WP_Error('finalize_mismatch', 'The signing service finalize response does not match the prepared commitment.');
        }
        $expected_type = 'riff_boxes' === $layout
            ? 'riff_boxes'
            : ('c2pa.hash.bmff.v3' === ($plan['binding_algorithm'] ?? null) ? 'bmff_hash' : 'data_hash');
        if (($binding['type'] ?? null) !== $expected_type) {
            return new \WP_Error('finalize_mismatch', 'The signing service returned the wrong hard-binding type.');
        }
        if ('bmff_reserved_region' === $layout && ! self::same_bmff_layout($result['continuity_layout'] ?? null, $plan['continuity_layout'] ?? null)) {
            return new \WP_Error('finalize_mismatch', 'The finalized BMFF region differs from the prepared region.');
        }
        $store_valid = self::validate_store_bytes($manifest, 'returned');
        if (is_wp_error($store_valid)) {
            return new \WP_Error('finalize_invalid', 'The signing service returned an invalid manifest store.');
        }
        return self::validate_carrier_manifest((string) ($plan['mime'] ?? ''), $carrier, $manifest, $plan, $source);
    }

    private static function validate_carrier_manifest(string $mime, string $carrier, string $manifest, array $plan, $source = null)
    {
        $layout = self::carrier_layout($plan);
        if ('bmff_reserved_region' === $layout) {
            $extracted = self::extract_bmff_region_carrier(
                $carrier,
                (int) (is_array($plan['continuity_layout'] ?? null) ? ($plan['continuity_layout']['carrier_length'] ?? -1) : -1)
            );
        } elseif ('id3_appended' === $layout) {
            $extracted = self::extract_id3_appended_carrier($carrier);
        } elseif (in_array($mime, ['image/jpeg', 'image/pjpeg'], true)) {
            $extracted = self::extract_jpeg_carrier($carrier);
        } elseif ('image/png' === $mime) {
            $length = strlen($carrier) >= 12 ? unpack('N', substr($carrier, 0, 4))[1] : -1;
            $crc = strlen($carrier) >= 12 ? pack('H*', hash('crc32b', substr($carrier, 4, 4 + $length))) : '';
            $extracted = $length >= 0
                && strlen($carrier) === $length + 12
                && 'caBX' === substr($carrier, 4, 4)
                && hash_equals(substr($carrier, -4), $crc)
                ? substr($carrier, 8, $length)
                : new \WP_Error('carrier_structure_mismatch', 'The returned PNG carrier is malformed.');
        } elseif (in_array($mime, ['audio/wav', 'image/webp', 'video/x-msvideo'], true)) {
            $length = strlen($carrier) >= 8 ? unpack('V', substr($carrier, 4, 4))[1] : -1;
            $extracted = $length >= 0
                && 'C2PA' === substr($carrier, 0, 4)
                && strlen($carrier) === 8 + $length + ($length & 1)
                && (0 === ($length & 1) || "\0" === $carrier[strlen($carrier) - 1])
                ? substr($carrier, 8, $length)
                : new \WP_Error('carrier_structure_mismatch', 'The returned RIFF carrier is malformed.');
        } elseif ('image/gif' === $mime) {
            $extracted = self::extract_gif_carrier($carrier);
        } elseif ('image/svg+xml' === $mime) {
            $open = '<metadata><c2pa:manifest xmlns:c2pa="http://c2pa.org/manifest">';
            $close = '</c2pa:manifest></metadata>';
            if (! str_starts_with($carrier, $open) || ! str_ends_with($carrier, $close)) {
                $extracted = new \WP_Error('carrier_structure_mismatch', 'The returned SVG carrier is malformed.');
            } else {
                $encoded = substr($carrier, strlen($open), -strlen($close));
                $decoded = base64_decode($encoded, true);
                $extracted = false !== $decoded && base64_encode($decoded) === $encoded
                    ? $decoded
                    : new \WP_Error('carrier_structure_mismatch', 'The returned SVG manifest encoding is invalid.');
            }
        } elseif (in_array($mime, ['audio/mpeg', 'audio/flac'], true)) {
            // The carrier is a GEOB frame inside the source's own ID3v2 tag.
            // A source with no tag is refused: creating one puts its 10-byte
            // header inside the signed data-hash exclusion, which C2PA 2.4
            // VAL-ASSE-0043 reserves for the manifest store and zero padding.
            $id3_prefix = is_resource($source) ? self::read_exact_at($source, 0, 4) : '';
            $extracted = is_string($id3_prefix) && str_starts_with($id3_prefix, 'ID3')
                ? self::extract_id3_carrier($carrier, ord($id3_prefix[3]))
                : new \WP_Error('carrier_structure_mismatch', self::ID3_TAG_REQUIRED);
        } elseif ('audio/ogg' === $mime) {
            $handle = self::inspection_stream($carrier);
            if (is_wp_error($handle)) {
                return $handle;
            }
            $parsed = HashMediaPlanner::parse_ogg_pages($handle, strlen($carrier));
            $extracted = is_wp_error($parsed) || null === $parsed['manifest_serial']
                ? new \WP_Error('carrier_structure_mismatch', 'The returned Ogg carrier is malformed.')
                : self::extract_strict_ogg_carrier($handle, $parsed['pages']);
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the in-memory php://temp inspection stream from inspection_stream(); it holds no file and has no WP_Filesystem equivalent.
        } elseif ('image/jxl' === $mime) {
            $length = strlen($carrier) >= 8 ? unpack('N', substr($carrier, 0, 4))[1] : -1;
            $extracted = 'jumb' === substr($carrier, 4, 4) && $length === strlen($carrier)
                ? $carrier
                : new \WP_Error('carrier_structure_mismatch', 'The returned JXL carrier is malformed.');
        } elseif (in_array($mime, ['image/tiff', 'image/x-adobe-dng'], true)) {
            $extracted = self::extract_tiff_carrier($carrier, $manifest, $plan, $source);
        } else {
            $extracted = self::extract_bmff_carrier($carrier);
        }
        if (is_wp_error($extracted) || ! hash_equals($manifest, $extracted)) {
            return is_wp_error($extracted)
                ? $extracted
                : new \WP_Error('carrier_manifest_mismatch', 'The returned carrier does not contain the returned manifest store.');
        }
        return true;
    }

    /** @return string|\WP_Error */
    private static function extract_jpeg_carrier(string $carrier)
    {
        $position = 0;
        $sequence = 1;
        $instance = null;
        $header = null;
        $payload = '';
        while ($position < strlen($carrier) && $sequence <= self::MAX_PLAN_ITEMS) {
            if ($position + 20 > strlen($carrier) || "\xff\xeb" !== substr($carrier, $position, 2)) {
                return new \WP_Error('carrier_structure_mismatch', 'The returned JPEG APP11 family is malformed.');
            }
            $length = unpack('n', substr($carrier, $position + 2, 2))[1];
            $end = $position + 2 + $length;
            if ($length < 18 || $end > strlen($carrier) || 'JP' !== substr($carrier, $position + 4, 2)) {
                return new \WP_Error('carrier_structure_mismatch', 'A returned JPEG APP11 segment is invalid.');
            }
            $en = unpack('n', substr($carrier, $position + 6, 2))[1];
            $z = unpack('N', substr($carrier, $position + 8, 4))[1];
            $lbox = unpack('N', substr($carrier, $position + 12, 4))[1];
            $header_length = 1 === $lbox ? 16 : 8;
            if ($length < 10 + $header_length) {
                return new \WP_Error('carrier_structure_mismatch', 'The returned JPEG extended header is truncated.');
            }
            $packet_header = substr($carrier, $position + 12, $header_length);
            if (
                1 !== $en
                || $z !== $sequence
                || 'jumb' !== substr($packet_header, 4, 4)
                || (null !== $instance && $instance !== $en)
                || (null !== $header && $header !== $packet_header)
            ) {
                return new \WP_Error('carrier_structure_mismatch', 'The returned JPEG APP11 sequence is inconsistent.');
            }
            $instance = $en;
            $header = $packet_header;
            $payload .= substr($carrier, $position + 12 + $header_length, $end - ($position + 12 + $header_length));
            $position = $end;
            ++$sequence;
        }
        if (null === $header || $position !== strlen($carrier)) {
            return new \WP_Error('carrier_structure_mismatch', 'The returned JPEG APP11 carrier is incomplete.');
        }
        $store = $header . $payload;
        $declared = 1 === unpack('N', substr($header, 0, 4))[1]
            ? ((unpack('N', substr($header, 8, 4))[1] << 32) | unpack('N', substr($header, 12, 4))[1])
            : unpack('N', substr($header, 0, 4))[1];
        return $declared === strlen($store)
            ? $store
            : new \WP_Error('carrier_structure_mismatch', 'The returned JPEG manifest length is inconsistent.');
    }

    /** @return string|\WP_Error */
    private static function extract_gif_carrier(string $carrier)
    {
        if (! str_starts_with($carrier, "\x21\xff\x0b" . 'C2PA_GIF' . "\x01\x00\x00")) {
            return new \WP_Error('carrier_structure_mismatch', 'The returned GIF carrier header is invalid.');
        }
        $handle = self::inspection_stream($carrier);
        if (is_wp_error($handle)) {
            return $handle;
        }
        $end = self::gif_subblocks_end($handle, 14, strlen($carrier));
        $payload = is_wp_error($end) ? $end : self::collect_gif_subblocks($handle, 14, $end);
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the in-memory php://temp inspection stream from inspection_stream(); it holds no file and has no WP_Filesystem equivalent.
        return ! is_wp_error($payload) && $end === strlen($carrier)
            ? $payload
            : new \WP_Error('carrier_structure_mismatch', 'The returned GIF sub-block carrier is malformed.');
    }

    /**
     * The carrier for the ID3 lane is the GEOB frame alone.
     *
     * A whole ID3 tag would put its 10-byte header in front of the carrier
     * and inside the signed data-hash exclusion, which C2PA 2.4 VAL-ASSE-0043
     * reserves for the manifest store and zero padding. The service refuses
     * to plan that layout, and a source with no tag to grow never reaches
     * here, so there is no whole-tag shape left to accept.
     *
     * @return string|\WP_Error
     */
    private static function extract_id3_carrier(string $carrier, int $major)
    {
        if (
            ! in_array($major, [3, 4], true)
            || strlen($carrier) < 10
            || 'GEOB' !== substr($carrier, 0, 4)
            || "\0\0" !== substr($carrier, 8, 2)
        ) {
            return new \WP_Error('carrier_structure_mismatch', 'The returned ID3 carrier is malformed.');
        }
        if (4 === $major) {
            $frame_size = 0;
            for ($index = 4; $index < 8; ++$index) {
                $byte = ord($carrier[$index]);
                if (0 !== ($byte & 0x80)) {
                    return new \WP_Error('carrier_structure_mismatch', 'The returned ID3 frame size is not synchsafe.');
                }
                $frame_size = ($frame_size << 7) | $byte;
            }
        } else {
            $frame_size = unpack('N', substr($carrier, 4, 4))[1];
        }
        if (strlen($carrier) !== 10 + $frame_size) {
            return new \WP_Error('carrier_structure_mismatch', 'The returned ID3 frame geometry is inconsistent.');
        }
        return self::extract_id3_geob_store(substr($carrier, 10, $frame_size));
    }

    /**
     * Reserved-region carrier: one qualified C2PA uuid box with an 8-byte
     * header and exactly the authorized physical length, holding the exact
     * logical store followed only by zero padding. Nonzero padding is refused.
     *
     * @return string|\WP_Error The logical store.
     */
    private static function extract_bmff_region_carrier(string $carrier, int $physical_length)
    {
        $prefix = hex2bin(HashMediaPlanner::C2PA_UUID_HEX) . "\0\0\0\0manifest\0" . str_repeat("\0", 8);
        if (
            $physical_length < 32
            || strlen($carrier) !== $physical_length
            || pack('N', $physical_length) . 'uuid' !== substr($carrier, 0, 8)
            || $prefix !== substr($carrier, 8, strlen($prefix))
        ) {
            return new \WP_Error('carrier_structure_mismatch', 'The returned BMFF region carrier is malformed.');
        }
        $store = HashMediaPlanner::zero_padded_store(substr($carrier, 8 + strlen($prefix)));
        return null === $store
            ? new \WP_Error('carrier_structure_mismatch', 'The returned BMFF region carrier has nonzero padding.')
            : $store;
    }

    /**
     * Appended ID3 carrier: the canonical 17-byte header, exactly one GEOB
     * frame holding the store and only zero reserve, and the matching footer.
     *
     * @return string|\WP_Error The logical store.
     */
    private static function extract_id3_appended_carrier(string $carrier)
    {
        $length = strlen($carrier);
        $header = WatermarkContinuity::id3_appended_header($length);
        $footer = WatermarkContinuity::id3_appended_footer($length);
        $geob_length = $length - WatermarkContinuity::ID3_TAG_HEADER_BYTES - WatermarkContinuity::ID3_TAG_FOOTER_BYTES;
        if (
            is_wp_error($header)
            || is_wp_error($footer)
            || $header !== substr($carrier, 0, WatermarkContinuity::ID3_TAG_HEADER_BYTES)
            || $footer !== substr($carrier, -WatermarkContinuity::ID3_TAG_FOOTER_BYTES)
        ) {
            return new \WP_Error('carrier_structure_mismatch', 'The returned appended ID3 carrier header or footer is not canonical.');
        }
        $geob = substr($carrier, WatermarkContinuity::ID3_TAG_HEADER_BYTES, $geob_length);
        $declared = WatermarkContinuity::synchsafe_decode(substr($geob, 4, 4));
        if ('GEOB' !== substr($geob, 0, 4) || $declared !== $geob_length - 10 || "\0\0" !== substr($geob, 8, 2)) {
            return new \WP_Error('carrier_structure_mismatch', 'The returned appended ID3 carrier does not hold exactly one GEOB frame.');
        }
        $store = HashMediaPlanner::geob_c2pa_store(substr($geob, 10));
        return null === $store
            ? new \WP_Error('carrier_structure_mismatch', 'The returned appended GEOB frame is not one C2PA store.')
            : $store;
    }

    /** Strict, key-order-independent equality of two BMFF region facts. */
    private static function same_bmff_layout($left, $right): bool
    {
        if (! is_array($left) || ! is_array($right)) {
            return false;
        }
        ksort($left);
        ksort($right);
        return $left === $right;
    }

    /**
     * The complete finalized RIFF binding: the recipe geometry, the digest of
     * the 12-byte header derived locally from form and final size, and the
     * locally streamed body digest.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public static function riff_binding_from_plan(array $plan, string $body_digest)
    {
        $recipe = $plan['binding_recipe'] ?? null;
        if (is_wp_error(WatermarkContinuity::validate_riff_geometry($recipe, false)) || 1 !== preg_match('/\A[0-9a-f]{64}\z/', $body_digest)) {
            return new \WP_Error('plan_invalid', 'The RIFF continuity recipe is malformed.');
        }
        return [
            'type' => 'riff_boxes',
            'output_size' => $recipe['output_size'],
            'carrier_offset' => $recipe['carrier_offset'],
            'carrier_length' => $recipe['carrier_length'],
            'form' => $recipe['form'],
            'body_length' => $recipe['body_length'],
            'header_digest' => hash('sha256', WatermarkContinuity::riff_header($recipe['form'], $recipe['output_size'])),
            'body_digest' => $body_digest,
            'chunks' => $recipe['chunks'],
        ];
    }

    /** @return string|\WP_Error */
    private static function extract_bmff_carrier(string $carrier)
    {
        if (strlen($carrier) < 53) {
            return new \WP_Error('carrier_structure_mismatch', 'The returned BMFF carrier is truncated.');
        }
        $size32 = unpack('N', substr($carrier, 0, 4))[1];
        $header = 1 === $size32 ? 16 : 8;
        $declared = 1 === $size32
            ? ((unpack('N', substr($carrier, 8, 4))[1] << 32) | unpack('N', substr($carrier, 12, 4))[1])
            : $size32;
        $prefix = hex2bin(HashMediaPlanner::C2PA_UUID_HEX) . "\0\0\0\0manifest\0" . str_repeat("\0", 8);
        return $declared === strlen($carrier)
            && 'uuid' === substr($carrier, 4, 4)
            && $prefix === substr($carrier, $header, strlen($prefix))
            ? substr($carrier, $header + strlen($prefix))
            : new \WP_Error('carrier_structure_mismatch', 'The returned BMFF UUID carrier is malformed.');
    }

    /** @return string|\WP_Error */
    private static function extract_tiff_carrier(string $carrier, string $manifest, array $plan, $source = null)
    {
        unset($plan);
        $stat = is_resource($source) ? fstat($source) : false;
        $source_size = is_array($stat) ? self::strict_nonnegative_int($stat['size'] ?? null) : null;
        if (null === $source_size) {
            return new \WP_Error('carrier_structure_mismatch', 'The local TIFF source is unavailable.');
        }
        $leading_pad = $source_size & 1;
        if (strlen($carrier) !== $leading_pad + strlen($manifest)) {
            return new \WP_Error(
                'carrier_structure_mismatch',
                'The returned TIFF carrier has invalid alignment padding.'
            );
        }
        if (! hash_equals($manifest, substr($carrier, $leading_pad, strlen($manifest)))) {
            return new \WP_Error(
                'carrier_manifest_mismatch',
                'The returned TIFF carrier does not contain the returned manifest store.'
            );
        }
        $leading = substr($carrier, 0, $leading_pad);
        if (strspn($leading, "\0") !== strlen($leading)) {
            return new \WP_Error(
                'carrier_structure_mismatch',
                'The returned TIFF carrier contains non-padding bytes outside the manifest store.'
            );
        }
        return $manifest;
    }

    /** @return true|\WP_Error */
    private static function validate_store_bytes(string $store, string $format)
    {
        if (strlen($store) > self::MAX_MANIFEST_BYTES) {
            return new \WP_Error('structure_too_large', 'The manifest store exceeds the local limit.');
        }
        $handle = self::inspection_stream($store);
        if (is_wp_error($handle)) {
            return $handle;
        }
        $result = HashMediaPlanner::validate_store_payload($handle, 0, strlen($store), $format);
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the in-memory php://temp inspection stream from inspection_stream(); it holds no file and has no WP_Filesystem equivalent.
        return $result;
    }
    /** @return resource|\WP_Error */
    private static function inspection_stream(string $bytes)
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local temporary inspection stream.
        $handle = fopen('php://temp', 'w+b');
        if (false === $handle) {
            return new \WP_Error('media_read_failed', 'Could not open a media inspection stream.');
        }
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite -- Local temporary inspection stream.
        if (strlen($bytes) !== fwrite($handle, $bytes)) {
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the php://temp stream opened above after a short write, before the typed refusal; it holds no file and has no WP_Filesystem equivalent.
            return new \WP_Error('media_read_failed', 'Could not populate a media inspection stream.');
        }
        return $handle;
    }


    /**
     * @param array<int,array{0:int,1:int}> $deletes
     * @param array<int,array{0:int,1:string}> $patches
     * @return array{edits:array<int,array<string,mixed>>,final_size:int,output_start:int}
     */
    private static function canonical_data_geometry(
        int $source_size,
        int $insert_at,
        int $carrier_length,
        array $deletes,
        array $patches,
        ?string $insert_bytes = null
    ): array {
        $operations = [];
        foreach ($deletes as [$offset, $length]) {
            $operations[] = [
                'offset' => $offset,
                'priority' => 2,
                'edit' => ['op' => 'delete', 'offset' => $offset, 'length' => $length],
            ];
        }
        foreach ($patches as [$offset, $bytes]) {
            $operations[] = [
                'offset' => $offset,
                'priority' => 3,
                'edit' => ['op' => 'patch', 'offset' => $offset, 'b64' => base64_encode($bytes)],
            ];
        }
        $operations[] = [
            'offset' => $insert_at,
            'priority' => 0,
            'edit' => ['op' => 'insert_carrier', 'offset' => $insert_at, 'length' => $carrier_length],
        ];
        if (null !== $insert_bytes) {
            $operations[] = [
                'offset' => $insert_at,
                'priority' => 1,
                'edit' => ['op' => 'insert_bytes', 'offset' => $insert_at, 'b64' => base64_encode($insert_bytes)],
            ];
        }
        usort(
            $operations,
            static fn(array $left, array $right): int => [$left['offset'], $left['priority']] <=> [$right['offset'], $right['priority']]
        );
        $removed = array_sum(array_column($deletes, 1));
        $removed_before = 0;
        foreach ($deletes as [$offset, $length]) {
            if ($offset < $insert_at && $offset + $length <= $insert_at) {
                $removed_before += $length;
            }
        }
        return [
            'edits' => array_column($operations, 'edit'),
            'final_size' => $source_size - $removed + $carrier_length + strlen($insert_bytes ?? ''),
            'output_start' => $insert_at - $removed_before,
        ];
    }

    /**
     * The wm-continuity/1 carrier layout a normalized plan names, or ''.
     */
    public static function carrier_layout(array $plan): string
    {
        $layout = $plan['carrier_layout'] ?? '';
        return is_string($layout) ? $layout : '';
    }

    /**
     * Only the identity a pending commit needs. The finalize material is
     * already in the assembled file; it is never carried twice.
     *
     * @return array<string,mixed>
     */
    private static function pending_commit_identity(array $result): array
    {
        return array_intersect_key($result, array_flip([
            'document_id',
            'record_id',
            'evidence_id',
            'instance_id',
            'plan_id',
            'verification_url',
            'watermark_applied',
            'watermark_continuity_profile',
        ]));
    }

    /**
     * Parse a RIFF whose single top-level C2PA chunk is last, naming every
     * body chunk as the native signer does (a LIST by its list type).
     *
     * @return array{form:string,chunks:array<int,array{name:string,offset:int,length:int}>,carrier_offset:int,carrier_length:int}|\WP_Error
     */
    public static function riff_body_chunks($source, int $source_size)
    {
        $invalid = new \WP_Error('structure_invalid', 'The RIFF file is not in the continuity layout.');
        if ($source_size < 20 || 0 !== ($source_size & 1)) {
            return $invalid;
        }
        $header = self::read_exact_at($source, 0, 12);
        if (is_wp_error($header)) {
            return $header;
        }
        if ('RIFF' !== substr($header, 0, 4) || unpack('V', substr($header, 4, 4))[1] !== $source_size - 8) {
            return $invalid;
        }
        $chunks = [];
        $carrier_offset = null;
        $position = 12;
        for ($items = 0; $position < $source_size; ++$items) {
            if ($items >= WatermarkContinuity::MAX_RIFF_CHUNKS + 1 || $position + 8 > $source_size) {
                return $invalid;
            }
            $head = self::read_exact_at($source, $position, 8);
            if (is_wp_error($head)) {
                return $head;
            }
            $length = unpack('V', substr($head, 4, 4))[1];
            $span = 8 + $length + ($length & 1);
            if ($position + $span > $source_size) {
                return $invalid;
            }
            $fourcc = substr($head, 0, 4);
            if ('C2PA' === $fourcc) {
                if (null !== $carrier_offset || $position + $span !== $source_size) {
                    return new \WP_Error('structure_invalid', 'The RIFF C2PA chunk is not the single final chunk.');
                }
                $valid = HashMediaPlanner::validate_store_payload($source, $position + 8, $length, 'RIFF');
                if (is_wp_error($valid)) {
                    return $valid;
                }
                $carrier_offset = $position;
            } else {
                if ('LIST' === $fourcc) {
                    if ($length < 4) {
                        return $invalid;
                    }
                    $list_type = self::read_exact_at($source, $position + 8, 4);
                    if (is_wp_error($list_type)) {
                        return $list_type;
                    }
                    $fourcc = $list_type;
                }
                $chunks[] = [
                    'name' => WatermarkContinuity::riff_name($fourcc),
                    'offset' => $position,
                    'length' => $span,
                ];
            }
            $position += $span;
        }
        if (null === $carrier_offset || [] === $chunks || count($chunks) > WatermarkContinuity::MAX_RIFF_CHUNKS) {
            return $invalid;
        }
        // An actual top-level C2PA body chunk was rejected from its raw chunk
        // id above. At this point C2PA can only be a LIST type, whose sole
        // entry is still ambiguous with the carrier's box-hash entry.
        if (1 === count($chunks) && 'C2PA' === $chunks[0]['name']) {
            return new \WP_Error('structure_invalid', 'A sole RIFF LIST/C2PA body chunk is ambiguous with the carrier.');
        }
        return [
            'form' => substr($header, 8, 4),
            'chunks' => $chunks,
            'carrier_offset' => $carrier_offset,
            'carrier_length' => $source_size - $carrier_offset,
        ];
    }

    /**
     * RIFF grouped body: the recipe's geometry must be exactly the locally
     * parsed body, the only edits are the carrier swap and the size word, and
     * the digest program is the contiguous body itself.
     *
     * @return array<int,array<string,mixed>>|\WP_Error
     */
    private static function derive_riff_boxes_program($source, int $source_size, int $expected_size, array $edits, array $plan)
    {
        $recipe = $plan['binding_recipe'] ?? null;
        $valid = WatermarkContinuity::validate_riff_geometry($recipe, false);
        if (is_wp_error($valid) || ! in_array($plan['mime'] ?? null, ['audio/wav', 'image/webp', 'video/x-msvideo'], true)) {
            return new \WP_Error('plan_invalid', 'The RIFF continuity recipe is malformed.');
        }
        $local = self::riff_body_chunks($source, $source_size);
        if (is_wp_error($local)) {
            return $local;
        }
        $carrier_length = $recipe['carrier_length'];
        if (
            $local['form'] !== $recipe['form']
            || ! self::same_geometry($local['chunks'], $recipe['chunks'])
            || $local['carrier_offset'] !== $recipe['carrier_offset']
            || $local['carrier_offset'] - 12 !== $recipe['body_length']
            || $recipe['output_size'] !== $expected_size
            || ! self::same_geometry($plan['carrier_span'] ?? null, ['offset' => 0, 'length' => $carrier_length])
            || ! self::same_geometry($plan['carrier_output_span'] ?? null, ['offset' => $local['carrier_offset'], 'length' => $carrier_length])
        ) {
            return new \WP_Error('plan_geometry_mismatch', 'The RIFF continuity recipe does not match the locally parsed body.');
        }
        $geometry = self::canonical_data_geometry(
            $source_size,
            $local['carrier_offset'],
            $carrier_length,
            [[$local['carrier_offset'], $local['carrier_length']]],
            [[4, pack('V', $expected_size - 8)]]
        );
        if (! self::same_geometry($edits, $geometry['edits']) || $expected_size !== $geometry['final_size']) {
            return new \WP_Error('plan_geometry_mismatch', 'The RIFF continuity edits are not the carrier swap and size word.');
        }
        return [['range' => [12, $recipe['body_length']]]];
    }

    /**
     * BMFF reserved region: the plan may only delete the owned carrier span,
     * insert the nonshrinking carrier and rewrite the residual free header.
     * Every other byte and offset is unchanged, so the program hashes the
     * same boxes at the same offsets as the source.
     *
     * @return array<int,array<string,mixed>>|\WP_Error
     */
    private static function derive_bmff_region_program($source, int $source_size, int $expected_size, array $edits, array $plan)
    {
        $region_bytes = WatermarkContinuity::BMFF_REGION_BYTES;
        if (($plan['exclusions'] ?? null) !== self::BMFF_EXCLUSIONS) {
            return new \WP_Error('plan_invalid', 'The BMFF signing plan does not use the canonical exclusions.');
        }
        $layout = self::validate_bmff_layout($plan['continuity_layout'] ?? null);
        if (is_wp_error($layout)) {
            return $layout;
        }
        $local = HashMediaPlanner::bmff_reserved_region($source, $source_size);
        if (is_wp_error($local)) {
            return $local;
        }
        if (
            null === $local
            || 0 === $local['carrier_length']
            || $local['offset'] !== $layout['offset']
            || $local['carrier_length'] !== $layout['source_carrier_length']
        ) {
            return new \WP_Error('plan_geometry_mismatch', 'The BMFF reserved region is not where the plan places it.');
        }
        $boxes = self::parse_bmff_top_boxes($source, $source_size);
        if (is_wp_error($boxes)) {
            return $boxes;
        }
        $carriers = array_values(array_filter($boxes, static fn(array $box): bool => $box['c2pa']));
        if (1 !== count($carriers) || $carriers[0]['start'] !== $local['offset']) {
            return new \WP_Error('structure_invalid', 'A C2PA carrier exists outside the BMFF reserved region.');
        }
        $physical = $layout['carrier_length'];
        $offset = $layout['offset'];
        $expected_edits = [
            ['op' => 'insert_carrier', 'offset' => $offset, 'length' => $physical],
            ['op' => 'delete', 'offset' => $offset, 'length' => $physical],
        ];
        if ($physical < $region_bytes) {
            $expected_edits[] = [
                'op' => 'patch',
                'offset' => $offset + $physical,
                'b64' => base64_encode(pack('N', $region_bytes - $physical) . 'free'),
            ];
        }
        if (
            ! self::same_geometry($edits, $expected_edits)
            || $expected_size !== $source_size
            || ! self::same_geometry($plan['carrier_span'] ?? null, ['offset' => 0, 'length' => $physical])
            || ! self::same_geometry($plan['carrier_output_span'] ?? null, ['offset' => $offset, 'length' => $physical])
        ) {
            return new \WP_Error('plan_geometry_mismatch', 'The BMFF continuity edits are not the owned region replacement.');
        }
        $program = [];
        foreach ($boxes as $box) {
            if ($box['c2pa'] || in_array($box['type'], self::BMFF_EXCLUDED_TYPES, true)) {
                continue;
            }
            if ($box['start'] < $offset + $region_bytes && $box['end'] > $offset) {
                return new \WP_Error('structure_invalid', 'An included BMFF box overlaps the reserved region.');
            }
            $program[] = ['lit' => base64_encode(self::uint64_be($box['start']))];
            $program[] = ['range' => [$box['start'], $box['end'] - $box['start']]];
        }
        if ([] === $program) {
            return new \WP_Error('structure_invalid', 'The BMFF file has no boxes covered by the hard binding.');
        }
        return $program;
    }

    /**
     * Strictly validate a server-owned BMFF region fact.
     *
     * @param mixed $layout
     * @return array{type:string,offset:int,capacity:int,source_carrier_length:int,carrier_length:int,free_length:int}|\WP_Error
     */
    public static function validate_bmff_layout($layout)
    {
        $region_bytes = WatermarkContinuity::BMFF_REGION_BYTES;
        $keys = is_array($layout) ? array_keys($layout) : [];
        sort($keys);
        if (
            ! is_array($layout)
            || ['capacity', 'carrier_length', 'free_length', 'offset', 'source_carrier_length', 'type'] !== $keys
            || 'bmff_reserved_region' !== $layout['type']
            || $region_bytes !== $layout['capacity']
            || ! is_int($layout['offset'])
            || ! is_int($layout['source_carrier_length'])
            || ! is_int($layout['carrier_length'])
            || ! is_int($layout['free_length'])
            || $layout['offset'] < 8
            || $layout['source_carrier_length'] < 0
            || $layout['carrier_length'] < 32
            || $layout['carrier_length'] < $layout['source_carrier_length']
            || $layout['carrier_length'] > $region_bytes
            || $layout['carrier_length'] + $layout['free_length'] !== $region_bytes
            || ($layout['free_length'] > 0 && $layout['free_length'] < 8)
        ) {
            return new \WP_Error('plan_invalid', 'The BMFF continuity region is malformed.');
        }
        return $layout;
    }

    /**
     * Appended ID3: the immutable prefix and optional ID3v1 suffix are
     * hashed from the source, and the new tag's header and footer are derived
     * locally from its length. Only the GEOB frame is excluded.
     *
     * @return array<int,array<string,mixed>>|\WP_Error
     */
    private static function derive_id3_appended_program($source, int $source_size, int $expected_size, array $edits, array $plan)
    {
        $mime = (string) ($plan['mime'] ?? '');
        $local = HashMediaPlanner::id3_appended_geometry($source, $source_size, $mime);
        if (is_wp_error($local)) {
            return $local;
        }
        if (null === $local) {
            return new \WP_Error('plan_geometry_mismatch', 'The audio file is not in the appended ID3 continuity layout.');
        }
        $span = $plan['carrier_span'] ?? null;
        $tag_length = is_array($span) ? self::strict_nonnegative_int($span['length'] ?? null) : null;
        $header = null === $tag_length ? null : WatermarkContinuity::id3_appended_header($tag_length);
        $footer = null === $tag_length ? null : WatermarkContinuity::id3_appended_footer($tag_length);
        if (null === $tag_length || is_wp_error($header) || is_wp_error($footer) || ! self::same_geometry($span, ['offset' => 0, 'length' => $tag_length])) {
            return new \WP_Error('plan_invalid', 'The appended ID3 carrier length is invalid.');
        }
        $prefix = $local['prefix_length'];
        $expected_edits = [
            ['op' => 'insert_carrier', 'offset' => $prefix, 'length' => $tag_length],
            ['op' => 'delete', 'offset' => $prefix, 'length' => $local['tag_length']],
        ];
        $exclusion = [[$prefix + WatermarkContinuity::ID3_TAG_HEADER_BYTES, $tag_length - WatermarkContinuity::ID3_TAG_HEADER_BYTES - WatermarkContinuity::ID3_TAG_FOOTER_BYTES]];
        if (
            ! self::same_geometry($edits, $expected_edits)
            || $expected_size !== $source_size - $local['tag_length'] + $tag_length
            || ! self::same_geometry($plan['carrier_output_span'] ?? null, ['offset' => $prefix, 'length' => $tag_length])
            || ($plan['exclusions'] ?? null) !== $exclusion
        ) {
            return new \WP_Error('plan_geometry_mismatch', 'The appended ID3 edits are not the trailing tag replacement.');
        }
        $program = [
            ['range' => [0, $prefix]],
            ['lit' => base64_encode($header . $footer)],
        ];
        if ($local['suffix_length'] > 0) {
            $program[] = ['range' => [$prefix + $local['tag_length'], $local['suffix_length']]];
        }
        return $program;
    }

    /** @return array<int,array<string,mixed>>|\WP_Error */
    private static function derive_bmff_hash_program(
        $source,
        int $source_size,
        int $expected_size,
        array $edits,
        array $plan
    ) {
        if (($plan['exclusions'] ?? null) !== self::BMFF_EXCLUSIONS) {
            return new \WP_Error('plan_invalid', 'The BMFF signing plan does not use the canonical exclusions.');
        }
        $boxes = self::parse_bmff_top_boxes($source, $source_size);
        if (is_wp_error($boxes)) {
            return $boxes;
        }

        $local_carriers = array_values(array_filter(
            $boxes,
            static fn(array $box): bool => $box['c2pa']
        ));
        if (count($local_carriers) > 1) {
            return new \WP_Error('structure_invalid', 'Multiple C2PA BMFF carriers are ambiguous.');
        }

        $deletes = [];
        $patches = [];
        $insert = null;
        $prior_key = [-1, -1];
        foreach ($edits as $edit) {
            if (! is_array($edit) || ! is_string($edit['op'] ?? null)) {
                return new \WP_Error('plan_invalid', 'The BMFF signing edit list is malformed.');
            }
            $offset = self::strict_nonnegative_int($edit['offset'] ?? null);
            if ('insert_carrier' === $edit['op']) {
                $length = self::strict_nonnegative_int($edit['length'] ?? null);
                $priority = 0;
                if (null !== $insert) {
                    return new \WP_Error('plan_invalid', 'The BMFF signing plan contains multiple carrier insertions.');
                }
                $insert = [$offset, $length];
            } elseif ('delete' === $edit['op']) {
                $length = self::strict_nonnegative_int($edit['length'] ?? null);
                $priority = 1;
                $deletes[] = [$offset, $length];
            } elseif ('patch' === $edit['op']) {
                $bytes = base64_decode((string) ($edit['b64'] ?? ''), true);
                $length = false === $bytes ? null : strlen($bytes);
                $priority = 2;
                if (false === $bytes || '' === $bytes || base64_encode($bytes) !== ($edit['b64'] ?? null)) {
                    return new \WP_Error('plan_invalid', 'A BMFF signing patch is invalid.');
                }
                $patches[] = [$offset, $bytes];
            } else {
                return new \WP_Error('plan_invalid', 'The BMFF signing edit list contains an unknown operation.');
            }
            if (
                null === $offset
                || null === $length
                || $length <= 0
                || $offset > $source_size
                || $offset + $length < $offset
                || $offset + (0 === $priority ? 0 : $length) > $source_size
                || $offset < $prior_key[0]
                || ($offset === $prior_key[0] && $priority < $prior_key[1])
            ) {
                return new \WP_Error('plan_invalid', 'A BMFF signing edit operation is out of order or out of bounds.');
            }
            $prior_key = [$offset, $priority];
        }
        if (null === $insert || null === $insert[0] || null === $insert[1]) {
            return new \WP_Error('plan_invalid', 'The BMFF manifest carrier insertion is missing.');
        }

        $canonical_insert = (isset($boxes[0]) && 0 === $boxes[0]['start'] && 'ftyp' === $boxes[0]['type'])
            ? $boxes[0]['end']
            : 0;
        if (isset($local_carriers[0]) && $local_carriers[0]['start'] !== $canonical_insert) {
            return new \WP_Error('structure_invalid', 'The existing BMFF C2PA carrier is not at the canonical insertion point.');
        }
        $canonical_deletes = array_map(
            static fn(array $box): array => [$box['start'], $box['end'] - $box['start']],
            $local_carriers
        );
        if ($insert[0] !== $canonical_insert || $deletes !== $canonical_deletes) {
            return new \WP_Error('plan_geometry_mismatch', 'The BMFF carrier edit does not match the locally parsed box geometry.');
        }

        $last_delete_end = 0;
        foreach ($deletes as [$offset, $length]) {
            if ($offset < $last_delete_end) {
                return new \WP_Error('plan_invalid', 'BMFF delete ranges overlap.');
            }
            $last_delete_end = $offset + $length;
        }
        $removed = array_sum(array_column($deletes, 1));
        $canonical_patches = self::derive_bmff_offset_patches(
            $source,
            $source_size,
            $insert[1] - $removed
        );
        if (is_wp_error($canonical_patches)) {
            return $canonical_patches;
        }
        if ($patches !== $canonical_patches) {
            return new \WP_Error('plan_invalid', 'The BMFF signing patches do not match the locally derived offset-table edits.');
        }

        $final_size = $source_size - $removed + $insert[1];
        $carrier_output_start = self::bmff_output_offset($insert[0], $deletes, $insert[0], 0);
        if (
            $final_size !== $expected_size
            || ! self::same_geometry($plan['carrier_span'] ?? null, ['offset' => 0, 'length' => $insert[1]])
            || ! self::same_geometry($plan['carrier_output_span'] ?? null, ['offset' => $carrier_output_start, 'length' => $insert[1]])
        ) {
            return new \WP_Error('plan_geometry_mismatch', 'The BMFF signing edits do not describe the complete output geometry.');
        }

        $program = [];
        foreach ($boxes as $box) {
            if ($box['c2pa'] || in_array($box['type'], self::BMFF_EXCLUDED_TYPES, true)) {
                continue;
            }
            $output_start = self::bmff_output_offset($box['start'], $deletes, $insert[0], $insert[1]);
            $program[] = ['lit' => base64_encode(self::uint64_be($output_start))];
            self::append_bmff_transformed_span($program, $box['start'], $box['end'], $patches);
        }
        if ([] === $program) {
            return new \WP_Error('structure_invalid', 'The BMFF file has no boxes covered by the hard binding.');
        }
        return $program;
    }

    /** @return array<int,array{start:int,end:int,type:string,c2pa:bool}>|\WP_Error */
    private static function parse_bmff_top_boxes($handle, int $size, bool $validate_existing = true)
    {
        $boxes = [];
        $position = 0;
        while ($position + 8 <= $size) {
            $header = self::read_exact_at($handle, $position, 8);
            if (is_wp_error($header)) {
                return $header;
            }
            $size32 = unpack('Nsize', substr($header, 0, 4))['size'];
            $type = substr($header, 4, 4);
            $header_length = 8;
            if (1 === $size32) {
                $large = self::read_exact_at($handle, $position + 8, 8);
                if (is_wp_error($large)) {
                    return $large;
                }
                $parts = unpack('Nhigh/Nlow', $large);
                if ($parts['high'] > 0x7fffffff) {
                    return new \WP_Error('structure_invalid', 'A BMFF box is too large for this platform.');
                }
                $box_size = ($parts['high'] * 4294967296) + $parts['low'];
                $header_length = 16;
            } elseif (0 === $size32) {
                $box_size = $size - $position;
            } else {
                $box_size = $size32;
            }
            $end = $position + $box_size;
            if ($box_size < $header_length || $end <= $position || $end > $size) {
                return new \WP_Error('structure_invalid', 'A BMFF top-level box is out of bounds.');
            }
            $is_c2pa = false;
            if ('uuid' === $type && $position + $header_length + 16 <= $end) {
                $uuid = self::read_exact_at($handle, $position + $header_length, 16);
                if (is_wp_error($uuid)) {
                    return $uuid;
                }
                $is_c2pa = HashMediaPlanner::C2PA_UUID_HEX === bin2hex($uuid);
                if ($is_c2pa && $validate_existing) {
                    $valid = HashMediaPlanner::validate_bmff_uuid_box(
                        $handle,
                        $position + $header_length,
                        $end
                    );
                    if (is_wp_error($valid)) {
                        return $valid;
                    }
                }
            }
            $boxes[] = ['start' => $position, 'end' => $end, 'type' => $type, 'c2pa' => $is_c2pa];
            $position = $end;
        }
        if ([] === $boxes || $position !== $size) {
            return new \WP_Error('structure_invalid', 'The BMFF top-level box table has a coverage gap.');
        }
        return $boxes;
    }


    /** @return array<int,array{0:int,1:string}>|\WP_Error */
    private static function derive_bmff_offset_patches($source, int $source_size, int $delta)
    {
        if (0 === $delta) {
            return [];
        }
        $offset_boxes = HashMediaPlanner::bmff_offset_boxes($source, $source_size);
        if (is_wp_error($offset_boxes)) {
            return $offset_boxes;
        }
        $patches = [];
        $items = 0;
        foreach ($offset_boxes as $box) {
            $offset = self::strict_nonnegative_int($box['offset'] ?? null);
            $original = $box['bytes'] ?? null;
            if (null === $offset || ! is_string($original)) {
                return new \WP_Error('structure_invalid', 'A local BMFF offset table is malformed.');
            }
            $patched = self::patch_bmff_offset_box($original, $delta, $items);
            if (is_wp_error($patched)) {
                return $patched;
            }
            $position = 0;
            $length = strlen($original);
            while ($position < $length) {
                if ($patched[$position] === $original[$position]) {
                    ++$position;
                    continue;
                }
                $start = $position;
                while ($position < $length && $patched[$position] !== $original[$position]) {
                    ++$position;
                }
                $patches[] = [$offset + $start, substr($patched, $start, $position - $start)];
                if (count($patches) > self::MAX_BMFF_PATCH_RUNS) {
                    return new \WP_Error('structure_too_large', 'The local BMFF offset tables require too many signing patches.');
                }
            }
        }
        return $patches;
    }

    /** @return string|\WP_Error */
    private static function patch_bmff_offset_box(string $bytes, int $delta, int &$items)
    {
        $length = strlen($bytes);
        if ($length < 8) {
            return new \WP_Error('structure_invalid', 'A local BMFF offset table is truncated.');
        }
        $size32 = self::read_bmff_uint($bytes, 0, 4);
        $type = substr($bytes, 4, 4);
        $header_length = 8;
        if (1 === $size32) {
            $box_size = self::read_bmff_uint($bytes, 8, 8);
            $header_length = 16;
        } elseif (0 === $size32) {
            $box_size = $length;
        } else {
            $box_size = $size32;
        }
        if ($box_size !== $length || $header_length > $length) {
            return new \WP_Error('structure_invalid', 'A local BMFF offset table has invalid box geometry.');
        }

        $valid = match ($type) {
            'stco' => self::patch_bmff_chunk_offsets($bytes, $header_length, false, $delta, $items),
            'co64' => self::patch_bmff_chunk_offsets($bytes, $header_length, true, $delta, $items),
            'iloc' => self::patch_bmff_iloc($bytes, $header_length, $delta, $items),
            'tfhd' => self::patch_bmff_tfhd($bytes, $header_length, $delta, $items),
            default => false,
        };
        return true === $valid
            ? $bytes
            : new \WP_Error('structure_invalid', 'A local BMFF offset table is malformed.');
    }

    private static function patch_bmff_chunk_offsets(
        string &$bytes,
        int $payload_start,
        bool $wide,
        int $delta,
        int &$items
    ): bool {
        $count = self::read_bmff_uint($bytes, $payload_start + 4, 4);
        $entry_size = $wide ? 8 : 4;
        $position = $payload_start + 8;
        if (
            null === $count
            || $count > self::MAX_BMFF_PATCH_ITEMS - $items
            || $count > intdiv(max(0, strlen($bytes) - $position), $entry_size)
        ) {
            return false;
        }
        for ($index = 0; $index < $count; ++$index) {
            if (! self::adjust_bmff_integer($bytes, $position, $entry_size, $delta)) {
                return false;
            }
            $position += $entry_size;
            ++$items;
        }
        return true;
    }

    private static function patch_bmff_tfhd(
        string &$bytes,
        int $payload_start,
        int $delta,
        int &$items
    ): bool {
        if ($payload_start + 4 > strlen($bytes)) {
            return false;
        }
        $flags = (ord($bytes[$payload_start + 1]) << 16)
            | (ord($bytes[$payload_start + 2]) << 8)
            | ord($bytes[$payload_start + 3]);
        if (0 === ($flags & 1)) {
            return true;
        }
        if ($items >= self::MAX_BMFF_PATCH_ITEMS) {
            return false;
        }
        ++$items;
        return self::adjust_bmff_integer($bytes, $payload_start + 8, 8, $delta);
    }

    private static function patch_bmff_iloc(
        string &$bytes,
        int $payload_start,
        int $delta,
        int &$items
    ): bool {
        $limit = strlen($bytes);
        if ($payload_start + 6 > $limit) {
            return false;
        }
        $version = ord($bytes[$payload_start]);
        if ($version > 2) {
            return false;
        }
        $offset_size = ord($bytes[$payload_start + 4]) >> 4;
        $length_size = ord($bytes[$payload_start + 4]) & 0x0f;
        $base_offset_size = ord($bytes[$payload_start + 5]) >> 4;
        $index_size = ord($bytes[$payload_start + 5]) & 0x0f;
        foreach ([$offset_size, $length_size, $base_offset_size, $index_size] as $size) {
            if (! in_array($size, [0, 4, 8], true)) {
                return false;
            }
        }

        $position = $payload_start + 6;
        $count_size = $version < 2 ? 2 : 4;
        $item_count = self::read_bmff_uint($bytes, $position, $count_size);
        if (null === $item_count || ! self::advance_bmff_position($position, $count_size, $limit)) {
            return false;
        }
        for ($item = 0; $item < $item_count; ++$item) {
            if ($items >= self::MAX_BMFF_PATCH_ITEMS) {
                return false;
            }
            ++$items;
            if (! self::advance_bmff_position($position, $version < 2 ? 2 : 4, $limit)) {
                return false;
            }
            if ($version >= 1) {
                if ($position + 2 > $limit) {
                    return false;
                }
                $construction_method = ord($bytes[$position + 1]) & 0x0f;
                $position += 2;
            } else {
                $construction_method = 0;
            }
            if (! self::advance_bmff_position($position, 2, $limit)) {
                return false;
            }
            $base_offset_position = $position;
            $base_offset = self::read_bmff_uint($bytes, $position, $base_offset_size);
            if (null === $base_offset || ! self::advance_bmff_position($position, $base_offset_size, $limit)) {
                return false;
            }
            if (
                0 === $construction_method
                && 0 !== $base_offset
                && ! self::adjust_bmff_integer($bytes, $base_offset_position, $base_offset_size, $delta)
            ) {
                return false;
            }
            $extent_count = self::read_bmff_uint($bytes, $position, 2);
            if (null === $extent_count || ! self::advance_bmff_position($position, 2, $limit)) {
                return false;
            }
            for ($extent = 0; $extent < $extent_count; ++$extent) {
                if ($items >= self::MAX_BMFF_PATCH_ITEMS) {
                    return false;
                }
                ++$items;
                if (
                    (($version === 1 || $version === 2) && ! self::advance_bmff_position($position, $index_size, $limit))
                ) {
                    return false;
                }
                $extent_offset_position = $position;
                $extent_offset = self::read_bmff_uint($bytes, $position, $offset_size);
                if (null === $extent_offset || ! self::advance_bmff_position($position, $offset_size, $limit)) {
                    return false;
                }
                if (
                    0 === $construction_method
                    && 0 === $base_offset
                    && 0 !== $extent_offset
                    && ! self::adjust_bmff_integer($bytes, $extent_offset_position, $offset_size, $delta)
                ) {
                    return false;
                }
                if (! self::advance_bmff_position($position, $length_size, $limit)) {
                    return false;
                }
            }
        }
        return $position <= $limit;
    }

    private static function advance_bmff_position(int &$position, int $length, int $limit): bool
    {
        if ($length < 0 || $position < 0 || $position > $limit - $length) {
            return false;
        }
        $position += $length;
        return true;
    }

    private static function adjust_bmff_integer(string &$bytes, int $offset, int $width, int $delta): bool
    {
        if (! in_array($width, [4, 8], true)) {
            return false;
        }
        $current = self::read_bmff_uint($bytes, $offset, $width);
        if (
            null === $current
            || ($delta < 0 && $current < -$delta)
            || ($delta > 0 && $current > PHP_INT_MAX - $delta)
        ) {
            return false;
        }
        $adjusted = $current + $delta;
        if (4 === $width && $adjusted > 0xffffffff) {
            return false;
        }
        $replacement = 4 === $width ? pack('N', $adjusted) : self::uint64_be($adjusted);
        $bytes = substr_replace($bytes, $replacement, $offset, $width);
        return true;
    }

    private static function read_bmff_uint(string $bytes, int $offset, int $width): ?int
    {
        if ($offset < 0 || $width < 0 || $offset > strlen($bytes) - $width) {
            return null;
        }
        if (0 === $width) {
            return 0;
        }
        if (2 === $width) {
            return unpack('nvalue', substr($bytes, $offset, 2))['value'];
        }
        if (4 === $width) {
            return unpack('Nvalue', substr($bytes, $offset, 4))['value'];
        }
        if (8 !== $width) {
            return null;
        }
        $parts = unpack('Nhigh/Nlow', substr($bytes, $offset, 8));
        if ($parts['high'] > intdiv(PHP_INT_MAX - $parts['low'], 4294967296)) {
            return null;
        }
        return ($parts['high'] * 4294967296) + $parts['low'];
    }

    private static function bmff_output_offset(int $original, array $deletes, int $insert_at, int $inserted_length): int
    {
        $removed_before = 0;
        foreach ($deletes as [$start, $length]) {
            if ($start + $length <= $original && $start < $original) {
                $removed_before += $length;
            }
        }
        return $original - $removed_before + ($original >= $insert_at ? $inserted_length : 0);
    }

    private static function uint64_be(int $value): string
    {
        return pack('N2', intdiv($value, 4294967296), $value % 4294967296);
    }

    private static function append_bmff_transformed_span(
        array &$program,
        int $start,
        int $end,
        array $patches
    ): void {
        $cursor = $start;
        foreach ($patches as [$offset, $bytes]) {
            if ($offset < $start || $offset >= $end) {
                continue;
            }
            if ($cursor < $offset) {
                $program[] = ['range' => [$cursor, $offset - $cursor]];
            }
            $program[] = ['lit' => base64_encode($bytes)];
            $cursor = $offset + strlen($bytes);
        }
        if ($cursor < $end) {
            $program[] = ['range' => [$cursor, $end - $cursor]];
        }
    }

    /** @return string|\WP_Error */
    private static function read_exact_at($handle, int $offset, int $length)
    {
        if ($offset < 0 || $length <= 0 || 0 !== fseek($handle, $offset, SEEK_SET)) {
            return new \WP_Error('media_read_failed', 'Could not read the local BMFF structure.');
        }
        $bytes = '';
        while (strlen($bytes) < $length) {
            $part = fread($handle, $length - strlen($bytes)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded exact reads from the locked seekable media stream have no WP_Filesystem equivalent.
            if (false === $part || '' === $part) {
                return new \WP_Error('media_read_failed', 'Could not read the local BMFF structure.');
            }
            $bytes .= $part;
        }
        return $bytes;
    }

    private static function strict_nonnegative_int($value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    private static function append_range_item(array &$program, int $offset, int $length): void
    {
        $last = count($program) - 1;
        if ($last >= 0 && isset($program[$last]['range'])) {
            [$prior_offset, $prior_length] = $program[$last]['range'];
            if ($prior_offset + $prior_length === $offset) {
                $program[$last]['range'][1] += $length;
                return;
            }
        }
        $program[] = ['range' => [$offset, $length]];
    }


    /** @return string|\WP_Error */
    private static function hash_program($handle, array $recipe, ?callable $heartbeat = null)
    {
        $context = hash_init('sha256');
        $size = (int) (fstat($handle)['size'] ?? -1);
        if ($size < 0 || [] === $recipe) {
            return new \WP_Error('plan_invalid', 'The signing hash recipe is missing.');
        }
        foreach ($recipe as $item) {
            if (isset($item['lit'])) {
                $literal = base64_decode((string) $item['lit'], true);
                if (false === $literal) {
                    return new \WP_Error('plan_invalid', 'A signing hash literal is not valid base64.');
                }
                hash_update($context, $literal);
                continue;
            }
            $range = $item['range'] ?? null;
            if (! is_array($range) || 2 !== count($range)) {
                return new \WP_Error('plan_invalid', 'The signing hash recipe is malformed.');
            }
            $offset = (int) $range[0];
            $length = (int) $range[1];
            if ($offset < 0 || $length < 0 || $offset + $length > $size || 0 !== fseek($handle, $offset, SEEK_SET)) {
                return new \WP_Error('plan_invalid', 'A signing hash range is out of bounds.');
            }
            while ($length > 0) {
                $lease = self::check_heartbeat($heartbeat);
                if (is_wp_error($lease)) {
                    return $lease;
                }
                $bytes = fread($handle, min(self::COPY_CHUNK, $length)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Execute bounded sparse ranges against the already locked local stream.
                if (false === $bytes || '' === $bytes) {
                    return new \WP_Error('media_read_failed', 'Could not execute the signing hash recipe.');
                }
                hash_update($context, $bytes);
                $length -= strlen($bytes);
            }
        }
        return hash_final($context);
    }

    /** @return true|\WP_Error */
    private static function copy_range($source, $output, int $offset, int $length, ?callable $heartbeat)
    {
        if (0 !== fseek($source, $offset, SEEK_SET)) {
            return new \WP_Error('media_read_failed', 'Could not seek within the source media file.');
        }
        while ($length > 0) {
            $lease = self::check_heartbeat($heartbeat);
            if (is_wp_error($lease)) {
                return $lease;
            }
            $bytes = fread($source, min(self::COPY_CHUNK, $length)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Stream a bounded range from the locked local source into the private splice output.
            if (false === $bytes || '' === $bytes) {
                return new \WP_Error('media_read_failed', 'Could not stream the source media file.');
            }
            $written = self::write_all($output, $bytes, $heartbeat);
            if (is_wp_error($written)) {
                return $written;
            }
            $length -= strlen($bytes);
        }
        return true;
    }

    /** @return true|\WP_Error */
    private static function write_all($handle, string $bytes, ?callable $heartbeat)
    {
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            $lease = self::check_heartbeat($heartbeat);
            if (is_wp_error($lease)) {
                return $lease;
            }
            $written = fwrite($handle, substr($bytes, $offset, self::COPY_CHUNK)); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Exact signed bytes must be written to the seekable private splice stream.
            if (false === $written || 0 === $written) {
                return new \WP_Error('media_write_failed', 'Could not write the local signed media file.');
            }
            $offset += $written;
        }
        return true;
    }

    /** @return true|\WP_Error */
    private static function write_zeros($handle, int $length, ?callable $heartbeat)
    {
        $block = str_repeat("\0", min(self::COPY_CHUNK, max(1, $length)));
        while ($length > 0) {
            $part = min(strlen($block), $length);
            $written = self::write_all($handle, substr($block, 0, $part), $heartbeat);
            if (is_wp_error($written)) {
                return $written;
            }
            $length -= $part;
        }
        return true;
    }

    /** @return string|\WP_Error */
    private static function hash_assembled_output(
        $handle,
        array $plan,
        int $carrier_start,
        int $carrier_length,
        ?callable $heartbeat
    ) {
        $layout = self::carrier_layout($plan);
        if ('riff_boxes' === $layout) {
            // The bound header is derived from form and final size; the body
            // is rehashed from the assembled file itself.
            $recipe = is_array($plan['binding_recipe'] ?? null) ? $plan['binding_recipe'] : [];
            $header = self::read_exact_at($handle, 0, 12);
            if (
                is_wp_error($header)
                || $header !== WatermarkContinuity::riff_header((string) ($recipe['form'] ?? ''), (int) ($recipe['output_size'] ?? -1))
                || 12 + (int) ($recipe['body_length'] ?? -1) !== $carrier_start
            ) {
                return new \WP_Error('hard_binding_mismatch', 'The assembled RIFF header or carrier position is not the bound geometry.');
            }
            return self::hash_program($handle, [['range' => [12, $carrier_start - 12]]], $heartbeat);
        }
        if ('id3_appended' === $layout) {
            // Only the GEOB frame is excluded: the tag header, footer and any
            // ID3v1 suffix are rehashed from the assembled file.
            return self::hash_output_without_carrier(
                $handle,
                $carrier_start + WatermarkContinuity::ID3_TAG_HEADER_BYTES,
                $carrier_length - WatermarkContinuity::ID3_TAG_HEADER_BYTES - WatermarkContinuity::ID3_TAG_FOOTER_BYTES,
                $heartbeat
            );
        }
        if ('c2pa.hash.bmff.v3' !== ($plan['binding_algorithm'] ?? 'c2pa.hash.data')) {
            return self::hash_output_without_carrier($handle, $carrier_start, $carrier_length, $heartbeat);
        }
        $stat = fstat($handle);
        $size = is_array($stat) ? (int) ($stat['size'] ?? -1) : -1;
        $boxes = self::parse_bmff_top_boxes($handle, $size, false);
        if (is_wp_error($boxes)) {
            return $boxes;
        }
        $carriers = array_values(array_filter(
            $boxes,
            static fn(array $box): bool => $box['c2pa']
        ));
        if (
            1 !== count($carriers)
            || $carriers[0]['start'] !== $carrier_start
            || $carriers[0]['end'] - $carriers[0]['start'] !== $carrier_length
        ) {
            return new \WP_Error('carrier_geometry_mismatch', 'The assembled BMFF carrier is missing or ambiguous.');
        }
        $program = [];
        foreach ($boxes as $box) {
            if ($box['c2pa'] || in_array($box['type'], self::BMFF_EXCLUDED_TYPES, true)) {
                continue;
            }
            $program[] = ['lit' => base64_encode(self::uint64_be($box['start']))];
            $program[] = ['range' => [$box['start'], $box['end'] - $box['start']]];
        }
        return self::hash_program($handle, $program, $heartbeat);
    }

    /** @return string|\WP_Error */
    private static function hash_output_without_carrier($handle, int $carrier_start, int $carrier_length, ?callable $heartbeat)
    {
        $stat = fstat($handle);
        $size = is_array($stat) ? (int) ($stat['size'] ?? -1) : -1;
        if ($carrier_start < 0 || $carrier_length <= 0 || $carrier_start + $carrier_length > $size) {
            return new \WP_Error('carrier_geometry_mismatch', 'The signed carrier is outside the assembled file.');
        }
        $context = hash_init('sha256');
        foreach ([[0, $carrier_start], [$carrier_start + $carrier_length, $size - $carrier_start - $carrier_length]] as [$offset, $length]) {
            if (0 !== fseek($handle, $offset, SEEK_SET)) {
                return new \WP_Error('media_read_failed', 'Could not recheck the assembled hard binding.');
            }
            while ($length > 0) {
                $lease = self::check_heartbeat($heartbeat);
                if (is_wp_error($lease)) {
                    return $lease;
                }
                $bytes = fread($handle, min(self::COPY_CHUNK, $length)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Rehash bounded host spans on the seekable assembled-output stream.
                if (false === $bytes || '' === $bytes) {
                    return new \WP_Error('media_read_failed', 'Could not recheck the assembled hard binding.');
                }
                hash_update($context, $bytes);
                $length -= strlen($bytes);
            }
        }
        return hash_final($context);
    }

    /** @return string|\WP_Error */
    private static function hash_stream($handle, ?callable $heartbeat)
    {
        if (0 !== fseek($handle, 0, SEEK_SET)) {
            return new \WP_Error('media_read_failed', 'Could not hash the signed media file.');
        }
        $context = hash_init('sha256');
        while (! feof($handle)) {
            $lease = self::check_heartbeat($heartbeat);
            if (is_wp_error($lease)) {
                return $lease;
            }
            $bytes = fread($handle, self::COPY_CHUNK); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Compute the final digest from the seekable private output stream before atomic replacement.
            if (false === $bytes) {
                return new \WP_Error('media_read_failed', 'Could not hash the signed media file.');
            }
            if ('' !== $bytes) {
                hash_update($context, $bytes);
            }
        }
        return hash_final($context);
    }

    /** @return true|\WP_Error */
    private static function check_heartbeat(?callable $heartbeat)
    {
        if (null !== $heartbeat && ! $heartbeat()) {
            return new \WP_Error('signing_lease_lost', 'The media signing lease could not be renewed.');
        }
        return true;
    }

    private static function same_identity(array $before, array $after): bool
    {
        foreach (['dev', 'ino'] as $field) {
            if (! array_key_exists($field, $before) || ! array_key_exists($field, $after) || $before[$field] !== $after[$field]) {
                return false;
            }
        }
        return true;
    }
}

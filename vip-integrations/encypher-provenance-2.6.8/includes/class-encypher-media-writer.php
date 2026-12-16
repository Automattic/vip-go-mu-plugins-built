<?php
namespace EncypherProvenance;

use WP_Error;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Attachment-bound writer for signed media.
 *
 * The target always comes from get_attached_file(), never from request data.
 * Local paths use realpath containment. WordPress VIP object-store paths use
 * the uploads stream wrapper and lexical containment because realpath is not
 * available there. Every successful write is checked against the complete
 * signed bytes. Remote failures remain ambiguous until reconciled; they never
 * restore old bytes over a potentially newer external write.
 */
class MediaWriter
{
    private const COPY_CHUNK = 1_048_576;

    /** Private-staging record of a native sibling assembly created in uploads. */
    private const CLAIM_PREFIX = '.encypher-claim-';

    /** Name prefixes of the native assemblies a claim may record. */
    private const NATIVE_ASSEMBLY_PREFIXES = ['.encypher-hash-', '.encypher-media-'];

    /**
     * Check additional local allocations, combined when paths share a device.
     * This is a preflight, not a reservation. Call again with actual sizes.
     *
     * @param array<int,array{path:string,bytes:int}> $requirements
     * @return true|WP_Error
     */
    public static function check_capacity(array $requirements)
    {
        $devices = [];
        foreach ($requirements as $requirement) {
            $path = $requirement['path'] ?? null;
            $bytes = $requirement['bytes'] ?? null;
            if (! is_string($path) || '' === $path || ! is_int($bytes) || $bytes < 0) {
                return new WP_Error('media_capacity_unknown', 'Media staging capacity requirements are invalid.');
            }
            if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $path)) {
                continue; // Object-store quota is enforced by the storage service.
            }
            $directory = is_dir($path) ? $path : dirname($path);
            clearstatcache(true, $directory);
            $stat = @stat($directory); // phpcs:ignore Generic.PHP.NoSilencedErrors.Forbidden -- Device probe of a local staging or attachment directory; stream paths are skipped above. A false result returns media_capacity_unknown below; @ keeps the warning's absolute path out of rendered output.
            $free = @disk_free_space($directory); // phpcs:ignore Generic.PHP.NoSilencedErrors.Forbidden -- Free-space probe of the same local directory. A false result returns media_capacity_unknown below; @ keeps the warning's absolute path out of rendered output.
            if (! is_array($stat) || ! isset($stat['dev']) || false === $free) {
                return new WP_Error('media_capacity_unknown', 'Could not measure the media staging filesystem.');
            }
            $device = (string) $stat['dev'];
            $used = $devices[$device]['required'] ?? 0;
            if ($bytes > PHP_INT_MAX - $used) {
                return new WP_Error('media_capacity_insufficient', 'Media staging requirements exceed filesystem capacity.');
            }
            $devices[$device] = [
                'required' => $used + $bytes,
                'free' => min($free, $devices[$device]['free'] ?? $free),
            ];
        }
        foreach ($devices as $device) {
            if ($device['required'] > $device['free']) {
                return new WP_Error('media_capacity_insufficient', 'There is not enough free space to stage and recover the media file.');
            }
        }
        return true;
    }

    /** Refuse keys VIP's wrapper resolves to a different object. @return string|WP_Error */
    public static function vip_object_key(string $path)
    {
        $key = ltrim(substr($path, 6), '/');
        // VIP_Filesystem_Local_Stream_Wrapper::trim_path() uses a character mask.
        if (! str_starts_with($path, 'vip://') || '' === $key || $key !== ltrim($path, 'vip:/\\')) {
            return new WP_Error('media_stream_path_ambiguous', 'VIP cannot address this attachment path without changing its object key.', ['status' => 409]);
        }
        return $key;
    }

    /** Evict VIP's request-local object and stat caches. @return true|WP_Error */
    public static function fresh_storage_read(string $path)
    {
        if (str_starts_with($path, 'vip://')) {
            $key = self::vip_object_key($path);
            if (is_wp_error($key)) {
                return $key;
            }
            if (! is_callable(['\Automattic\VIP\Files\API_Cache', 'get_instance'])
                || ! function_exists('\Automattic\VIP\Files\new_api_client')) {
                return new WP_Error('media_stream_unavailable', 'VIP origin-read and upload APIs are unavailable.');
            }
            $cache = \Automattic\VIP\Files\API_Cache::get_instance();
            if (! is_callable([$cache, 'remove_file'])) {
                return new WP_Error('media_stream_unavailable', 'VIP object cache eviction is unavailable.');
            }
            $cache->remove_file($key);
        }
        clearstatcache(true, $path);
        return true;
    }

    /** @return string|WP_Error */
    public static function private_staging_directory()
    {
        $uid = self::effective_uid();
        if (null === $uid || $uid < 0) {
            return new WP_Error('media_temp_failed', 'Could not resolve the media staging owner.');
        }
        $base = function_exists('get_temp_dir') ? get_temp_dir() : sys_get_temp_dir();
        $directory = rtrim($base, '/\\') . '/encypher-media-'
            . substr(hash('sha256', ABSPATH), 0, 16) . '-uid-' . $uid;
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.directory_mkdir,Generic.PHP.NoSilencedErrors.Forbidden -- Create only this effective uid's plugin staging under get_temp_dir() with 0700 at creation; wp_mkdir_p inherits parent permissions. lstat below rejects symlinks, foreign ownership and public access. A failed mkdir is rechecked with is_dir (a concurrent creator with this uid wins) and otherwise returns media_temp_failed; @ keeps the warning's temp path out of rendered output.
        if (! is_dir($directory) && ! @mkdir($directory, 0700) && ! is_dir($directory)) {
            return new WP_Error('media_temp_failed', 'Could not create private media staging.');
        }
        clearstatcache(true, $directory);
        $stat = @lstat($directory); // phpcs:ignore Generic.PHP.NoSilencedErrors.Forbidden -- Ownership and mode check of this uid-specific staging directory. A false result returns media_temp_failed below; @ keeps the warning's temp path out of rendered output.
        if (! is_array($stat) || 0040000 !== ($stat['mode'] & 0170000) || 0 !== ($stat['mode'] & 0077)
            || $stat['uid'] !== $uid) {
            return new WP_Error('media_temp_failed', 'Media staging is not a private directory.');
        }
        return $directory;
    }

    /**
     * This process's effective user id, which every staging ownership check
     * compares against. posix_geteuid() when the posix extension is loaded;
     * otherwise the owner of a file this process has just created with
     * tmpfile(), which opens a new, uniquely named file exclusively and
     * unlinks it, so its owner is this process's file-creation identity and
     * cannot be supplied by another user. Null, which every caller treats
     * as "not owned", when neither is available. A resolved id is cached
     * for the request; a failed probe is retried on the next call.
     */
    private static function effective_uid(): ?int
    {
        static $uid = null;
        if (null !== $uid) {
            return $uid;
        }
        if (function_exists('posix_geteuid')) {
            $uid = posix_geteuid();
            return $uid;
        }
        $probe = tmpfile();
        if (false === $probe) {
            return null;
        }
        $stat = fstat($probe);
        fclose($probe); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes and thereby deletes the ownership probe created by tmpfile() above; WP_Filesystem exposes no stream handle.
        if (is_array($stat) && isset($stat['uid']) && is_int($stat['uid'])) {
            $uid = $stat['uid'];
        }
        return $uid;
    }

    /**
     * Remove only expired, unlocked files in the plugin's private directory.
     * An expired claim first collects the native sibling it records.
     */
    public static function cleanup_staging(): void
    {
        $directory = self::private_staging_directory();
        if (is_wp_error($directory)) {
            return;
        }
        $items = 0;
        foreach (new \DirectoryIterator($directory) as $entry) {
            if (++$items > 100) {
                break;
            }
            if ($entry->isDot() || $entry->isLink() || ! $entry->isFile()
                || ! str_starts_with($entry->getFilename(), '.encypher-')
                || $entry->getMTime() > time() - 86400 || $entry->getOwner() !== self::effective_uid()) {
                continue;
            }
            $is_claim = str_starts_with($entry->getFilename(), self::CLAIM_PREFIX);
            $path = $entry->getPathname();
            $handle = @fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Forbidden -- Only expired plugin-prefixed regular files owned by this user in the verified private temp directory. A file removed since listing yields false and is skipped; @ keeps the warning's temp path out of rendered output.
            if (false === $handle) {
                continue;
            }
            if (flock($handle, LOCK_EX | LOCK_NB)) { // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock -- Local staging lock prevents cleanup from removing an active file; never locks a VIP object.
                $opened = fstat($handle);
                $current = @lstat($path); // phpcs:ignore Generic.PHP.NoSilencedErrors.Forbidden -- Re-identify the locked candidate. A vanished path yields false and the file is left alone; @ keeps the warning's temp path out of rendered output.
                if (is_array($current) && 0100000 === ($current['mode'] & 0170000)
                    && $current['uid'] === self::effective_uid() && $current['mtime'] <= time() - 86400
                    && self::same_file_stat($opened, $current)
                    && (! $is_claim || self::collect_claimed_sibling($handle))) {
                    @unlink($path); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink,Generic.PHP.NoSilencedErrors.Forbidden -- Delete only the expired owned local stage whose inode still matches the locked handle. A failed removal is retried by the next cleanup pass; @ keeps the warning's temp path out of rendered output.
                }
            }
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Releases the cleanup candidate's read handle and non-blocking lock opened above; WP_Filesystem exposes no lockable handle.
        }
    }

    /**
     * Create the assembly file for an atomic native replacement of $file_path.
     *
     * The assembly is a same-directory sibling, so the commit is one rename
     * that never crosses a mount and the new file gets the directory's setgid
     * group and default ACLs, as before. A locked claim in private staging
     * records the sibling's path, device and inode before any signed bytes
     * are written, so cleanup_staging() can collect it after a fatal error or
     * timeout skips the caller's finally block. No other file in uploads is
     * ever removed.
     *
     * @return array{path:string,claim:resource,claim_path:string}|WP_Error
     */
    public static function create_native_assembly(string $file_path, string $prefix)
    {
        if (! in_array($prefix, self::NATIVE_ASSEMBLY_PREFIXES, true)) {
            return new WP_Error('media_temp_failed', 'Unknown native media assembly type.');
        }
        // A web signer and WP-CLI can run as different UIDs. Each writer
        // collects only its own expired, unlocked staging files.
        self::cleanup_staging();
        $private = self::private_staging_directory();
        if (is_wp_error($private)) {
            return $private;
        }

        $claim_path = tempnam($private, self::CLAIM_PREFIX); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_tempnam -- Creates a 0600 claim in verified 0700 private staging that records this operation's sibling for later collection.
        if (false === $claim_path) {
            return new WP_Error('media_temp_failed', 'Could not record the media assembly file.');
        }
        $claim = realpath(dirname($claim_path)) === realpath($private)
            ? @fopen($claim_path, 'r+b') // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Forbidden -- Opens only the private claim created above so its lock marks the sibling as in use. Failure returns media_temp_failed below; @ keeps the warning's temp path out of rendered output.
            : false;
        if (false === $claim || ! flock($claim, LOCK_EX)) { // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock -- The claim lock keeps cleanup_staging() away from a live operation's sibling.
            if (is_resource($claim)) {
                fclose($claim); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the claim handle opened above after its lock was refused; WP_Filesystem exposes no lockable handle.
            }
            @unlink($claim_path); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink,Generic.PHP.NoSilencedErrors.Forbidden -- Remove only the claim created above. media_temp_failed is returned either way; @ keeps the warning's temp path out of rendered output.
            return new WP_Error('media_temp_failed', 'Could not record the media assembly file.');
        }
        $assembly = ['path' => '', 'claim' => $claim, 'claim_path' => $claim_path];
        $directory = dirname($file_path);
        $path = tempnam($directory, $prefix); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_tempnam -- Same-directory 0600 sibling for atomic replacement when private staging is on another mount; the claim above records it for collection.
        if (false === $path) {
            self::release_native_assembly($assembly, '');
            return new WP_Error('media_temp_failed', 'Could not create a local media assembly file.');
        }
        if (realpath(dirname($path)) !== realpath($directory)) {
            @unlink($path); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink,Generic.PHP.NoSilencedErrors.Forbidden -- Refuse a tempnam fallback outside the attachment directory and remove only that file. media_temp_failed is returned either way; @ keeps the warning's path out of rendered output.
            self::release_native_assembly($assembly, '');
            return new WP_Error('media_temp_failed', 'Could not create a local media assembly file.');
        }
        $assembly['path'] = $path;
        $stat = @lstat($path); // phpcs:ignore Generic.PHP.NoSilencedErrors.Forbidden -- Identify the sibling created above for the claim. A false result returns media_temp_failed below; @ keeps the warning's absolute upload path out of rendered output.
        $record = is_array($stat) ? $stat['dev'] . "\n" . $stat['ino'] . "\n" . $path : '';
        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Records the sibling's identity in this operation's locked private claim; WP_Filesystem exposes no lockable handle.
        if ('' === $record || strlen($record) !== fwrite($claim, $record) || ! fflush($claim)) {
            self::release_native_assembly($assembly, $path);
            return new WP_Error('media_temp_failed', 'Could not record the media assembly file.');
        }
        return $assembly;
    }

    /**
     * Remove an unconsumed native assembly, then release its claim. Pass ''
     * once the assembly was renamed onto the attachment. A claim whose
     * sibling could not be removed is kept for cleanup_staging().
     *
     * @param array{path:string,claim:resource,claim_path:string} $assembly
     */
    public static function release_native_assembly(array $assembly, string $remaining): void
    {
        if ('' !== $remaining && file_exists($remaining)) {
            @unlink($remaining); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink,Generic.PHP.NoSilencedErrors.Forbidden -- Removes only this operation's unconsumed assembly. A failed removal keeps the claim below so cleanup_staging() retries; @ keeps the warning's path out of rendered output.
        }
        $claim = $assembly['claim'] ?? null;
        if (! is_resource($claim)) {
            return;
        }
        clearstatcache(true, $remaining);
        if ('' === $remaining || ! file_exists($remaining)) {
            @unlink($assembly['claim_path']); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink,Generic.PHP.NoSilencedErrors.Forbidden -- Drop this operation's private claim while its lock is held, once its sibling is consumed or removed. A failed removal leaves a claim cleanup_staging() expires; @ keeps the warning's temp path out of rendered output.
        }
        fclose($claim); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Releases the claim handle and its lock after the claim is resolved above; WP_Filesystem exposes no lockable handle.
    }

    /**
     * Collect the native sibling an expired, locked claim records.
     *
     * The sibling is removed only while it is still the regular file this
     * user created under that name (same device and inode), has not been
     * written for a day, and no live operation holds its lock. Returns true
     * when the claim can go: the sibling is gone, was renamed onto its
     * attachment, was replaced by a file this claim does not own, or the
     * claim names nothing a native assembly could be.
     *
     * @param resource $claim
     */
    private static function collect_claimed_sibling($claim): bool
    {
        if (! rewind($claim)) {
            return false;
        }
        $record = stream_get_contents($claim, 8192);
        $parts = is_string($record) ? explode("\n", $record, 3) : [];
        if (3 !== count($parts) || 1 !== preg_match('/\A\d+\z/', $parts[0]) || 1 !== preg_match('/\A\d+\z/', $parts[1])) {
            return true;
        }
        $path = $parts[2];
        $name = basename($path);
        $named = false;
        foreach (self::NATIVE_ASSEMBLY_PREFIXES as $prefix) {
            $named = $named || str_starts_with($name, $prefix);
        }
        if (! $named || str_contains($path, "\0") || preg_match('#^[a-z][a-z0-9+.-]*://#i', $path)) {
            return true;
        }
        clearstatcache(true, $path);
        $stat = @lstat($path); // phpcs:ignore Generic.PHP.NoSilencedErrors.Forbidden -- Identify the recorded sibling. A missing path means it was consumed or removed; @ keeps the warning's absolute upload path out of rendered output.
        if (! is_array($stat)) {
            return true;
        }
        if (0100000 !== ($stat['mode'] & 0170000) || $stat['uid'] !== self::effective_uid()
            || (string) $stat['dev'] !== $parts[0] || (string) $stat['ino'] !== $parts[1]) {
            return true;
        }
        if ($stat['mtime'] > time() - 86400) {
            return false;
        }
        $sibling = @fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Forbidden -- Opens only the claimed, identity-checked sibling to lock it before removal. Failure keeps the claim for the next pass; @ keeps the warning's absolute upload path out of rendered output.
        if (false === $sibling) {
            return false;
        }
        try {
            if (! flock($sibling, LOCK_EX | LOCK_NB)) { // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock -- Skip a sibling a live writer still holds.
                return false;
            }
            clearstatcache(true, $path);
            $current = @lstat($path); // phpcs:ignore Generic.PHP.NoSilencedErrors.Forbidden -- Re-identify the locked sibling. A vanished path yields false and the claim is dropped; @ keeps the warning's absolute upload path out of rendered output.
            if (! self::same_file_stat($stat, $current) || ! self::same_file_stat($current, fstat($sibling))) {
                return true;
            }
            return @unlink($path); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink,Generic.PHP.NoSilencedErrors.Forbidden -- Delete only the expired, unlocked sibling whose device and inode match its claim. A failed removal keeps the claim for the next pass; @ keeps the warning's absolute upload path out of rendered output.
        } finally {
            fclose($sibling); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Releases the sibling handle and its non-blocking lock opened above; WP_Filesystem exposes no lockable handle.
        }
    }

    /** Upload a verified private file, then read the actual remote object.
     * No storage CAS is exposed by VIP; a failed postcheck must never roll back
     * over a newer writer. The caller must retain the pending commit identity.
     * @return true|WP_Error
     */
    public static function commit_stream_file(string $stage, string $target, string $source_hash, string $signed_hash, ?callable $heartbeat = null)
    {
        $vip_key = str_starts_with($target, 'vip://') ? self::vip_object_key($target) : null;
        if (is_wp_error($vip_key)) {
            return $vip_key;
        }
        $staged_hash = self::hash_path($stage, $heartbeat);
        if (is_wp_error($staged_hash)) {
            return $staged_hash;
        }
        if (! hash_equals($signed_hash, $staged_hash)) {
            return new WP_Error('media_stream_write_failed', 'The private signed media stage failed verification.');
        }
        $fresh = self::fresh_storage_read($target);
        if (is_wp_error($fresh)) {
            return $fresh;
        }
        $current_hash = self::hash_path($target, $heartbeat);
        if (is_wp_error($current_hash)) {
            return $current_hash;
        }
        if (! hash_equals($source_hash, $current_hash)) {
            return self::source_changed_error($target);
        }
        $stage_size = filesize($stage);
        $source_size = filesize($target);
        if (false === $stage_size || false === $source_size) {
            return new WP_Error('media_capacity_unknown', 'Could not measure media storage before commit.');
        }
        $capacity = self::check_capacity([['path' => dirname($stage), 'bytes' => $stage_size + $source_size]]);
        if (is_wp_error($capacity)) {
            return $capacity;
        }
        $lease = self::check_heartbeat($heartbeat);
        if (is_wp_error($lease)) {
            return $lease;
        }
        if (null !== $vip_key && function_exists('\Automattic\VIP\Files\new_api_client')) {
            $client = \Automattic\VIP\Files\new_api_client();
            $lease = self::check_heartbeat($heartbeat);
            if (is_wp_error($lease)) {
                return $lease;
            }
            $uploaded = $client->upload_file($stage, $vip_key);
            $written = ! is_wp_error($uploaded) && is_string($uploaded);
        } else {
            $written = self::copy_range_to_path([
                'path' => $stage, 'offset' => 0, 'length' => filesize($stage), 'sha256' => $signed_hash,
            ], $target, $heartbeat);
        }
        $fresh = self::fresh_storage_read($target);
        $stored_hash = is_wp_error($fresh) ? $fresh : self::hash_path($target, $heartbeat);
        if (true !== $written || is_wp_error($stored_hash) || ! hash_equals($signed_hash, $stored_hash)) {
            return new WP_Error('media_stream_commit_unknown', 'Media storage did not confirm the signed bytes. Reconcile the stored file before retrying.', [
                'source_sha256' => $source_hash, 'signed_file_sha256' => $signed_hash,
            ]);
        }
        return true;
    }
    /**
     * Replace an attachment's original with signed bytes.
     *
     * @param int    $attachment_id Attachment post ID.
     * @param string $bytes         Exact signed bytes to write.
     * @param string $original      Original bytes retained for recovery.
     * @param callable|null $guard fn(): bool; exact commit ownership, checked before mutation.
     * @return true|WP_Error
     */
    public static function write(int $attachment_id, string $bytes, string $original, ?callable $guard = null)
    {
        $resolved = self::resolve_target($attachment_id);
        if (is_wp_error($resolved)) {
            return $resolved;
        }
        $ownership = self::check_heartbeat($guard);
        if (is_wp_error($ownership)) {
            return $ownership;
        }

        $file_path = $resolved['path'];
        $stream_backed = $resolved['stream_backed'];
        if (! $stream_backed) {
            return self::write_local_locked($file_path, $bytes, $original, $guard);
        }
        $directory = self::private_staging_directory();
        if (is_wp_error($directory)) {
            return $directory;
        }
        $capacity = self::check_capacity([['path' => $directory, 'bytes' => strlen($bytes) + strlen($original)]]);
        if (is_wp_error($capacity)) {
            return $capacity;
        }
        $stage = tempnam($directory, '.encypher-upload-'); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_tempnam -- Creates a 0600 local file in verified 0700 get_temp_dir() staging; never a remote uploads object.
        if (false === $stage) {
            return self::write_error('write_failed', $file_path);
        }
        $handle = @fopen($stage, 'w+b'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Forbidden -- Open only the private local tempnam stage created above for locked streaming. Failure returns write_failed below; @ keeps the warning's temp path out of rendered output.
        if (false === $handle) {
            @unlink($stage); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink,Generic.PHP.NoSilencedErrors.Forbidden -- Failure cleanup of this call's private local temporary file. write_failed is returned either way and cleanup_staging() expires a leftover; @ keeps the warning's temp path out of rendered output.
            return self::write_error('write_failed', $file_path);
        }
        try {
            if (! flock($handle, LOCK_EX) || ! self::write_locked_handle($handle, $bytes)) { // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock -- Pins the local stage against orphan cleanup during upload; does not provide remote storage CAS.
                return self::write_error('write_failed', $file_path);
            }
            return self::commit_stream_file($stage, $file_path, hash('sha256', $original), hash('sha256', $bytes), $guard);
        } finally {
            @unlink($stage); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink,Generic.PHP.NoSilencedErrors.Forbidden -- Release only this call's private local stage while its handle remains locked. A failed removal leaves a 0600 file that cleanup_staging() expires; @ keeps its temp path out of rendered output.
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Releases the stage handle and its lock on every return path, after the stage is unlinked; WP_Filesystem exposes no lockable handle.
        }
    }

    /**
     * Replace an attachment's bytes from one byte range of a private local
     * file, without materializing either version as a PHP string.
     *
     * Both ranges name already-owned local files. Native files use a verified
     * sibling and atomic rename. Remote files use private local staging and a
     * fresh origin read before and after upload, never a destructive rollback
     * after an ambiguous commit.
     *
     * @param array{path:string,offset:int,length:int,sha256:string} $next
     * @param array{path:string,offset:int,length:int,sha256:string} $current
     * @param callable|null $heartbeat fn(): bool
     * @return true|WP_Error
     */
    public static function write_range(
        int $attachment_id,
        array $next,
        array $current,
        ?callable $heartbeat = null
    ) {
        if (! self::valid_range($next) || ! self::valid_range($current)) {
            return new WP_Error('write_failed', __('Signed media replacement was given an invalid file range.', 'encypher-provenance'));
        }
        $resolved = self::resolve_target($attachment_id);
        if (is_wp_error($resolved)) {
            return $resolved;
        }
        $file_path = $resolved['path'];
        if (! $resolved['stream_backed']) {
            return self::write_local_range_atomic($file_path, $next, $current, $heartbeat);
        }

        $directory = self::private_staging_directory();
        if (is_wp_error($directory)) {
            return $directory;
        }
        $capacity = self::check_capacity([['path' => $directory, 'bytes' => $next['length'] + $current['length']]]);
        if (is_wp_error($capacity)) {
            return $capacity;
        }
        $stage = tempnam($directory, '.encypher-upload-'); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_tempnam -- Creates a 0600 local file in verified 0700 get_temp_dir() staging for bounded range copying.
        if (false === $stage) {
            return self::write_error('write_failed', $file_path);
        }
        $lock = @fopen($stage, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Forbidden -- Opens only this call's private local stage to pin its lifetime during streaming. Failure returns write_failed below; @ keeps the warning's temp path out of rendered output.
        if (false === $lock || ! flock($lock, LOCK_EX)) { // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock -- Local staging lock excludes orphan cleanup, not remote object-store writers.
            if (is_resource($lock)) {
                fclose($lock); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the stage handle opened above after its lock was refused; WP_Filesystem exposes no lockable handle.
            }
            @unlink($stage); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink,Generic.PHP.NoSilencedErrors.Forbidden -- Failure cleanup of this call's private local temporary file. write_failed is returned either way and cleanup_staging() expires a leftover; @ keeps the warning's temp path out of rendered output.
            return self::write_error('write_failed', $file_path);
        }
        try {
            $copied = self::copy_range_to_path($next, $stage, $heartbeat);
            if (is_wp_error($copied)) {
                return $copied;
            }
            $capacity = self::check_capacity([['path' => $directory, 'bytes' => $next['length'] + $current['length']]]);
            if (is_wp_error($capacity)) {
                return $capacity;
            }
            return self::commit_stream_file($stage, $file_path, $current['sha256'], $next['sha256'], $heartbeat);
        } finally {
            @unlink($stage); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink,Generic.PHP.NoSilencedErrors.Forbidden -- Release only this call's private local stage while its handle remains locked. A failed removal leaves a 0600 file that cleanup_staging() expires; @ keeps its temp path out of rendered output.
            fclose($lock); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Releases the stage handle and its lifetime lock on every return path, after the stage is unlinked; WP_Filesystem exposes no lockable handle.
        }
    }

    /**
     * Stage a complete verified sibling, then replace the pathname in one
     * same-directory rename while the source inode remains locked. A private
     * claim records the sibling (see create_native_assembly()).
     *
     * @param array{path:string,offset:int,length:int,sha256:string} $next
     * @param array{path:string,offset:int,length:int,sha256:string} $current
     * @return true|WP_Error
     */
    private static function write_local_range_atomic(
        string $file_path,
        array $next,
        array $current,
        ?callable $heartbeat
    ) {
        $capacity = self::check_capacity([['path' => $file_path, 'bytes' => $next['length'] + $current['length']]]);
        if (is_wp_error($capacity)) {
            return $capacity;
        }
        $assembly = self::create_native_assembly($file_path, '.encypher-media-');
        if (is_wp_error($assembly)) {
            return self::write_error('write_failed', $file_path);
        }
        $temporary_path = $assembly['path'];
        $temporary = @fopen($temporary_path, 'w+b'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Forbidden,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Claimed same-directory assembly file created by tempnam. Failure returns write_failed below; @ keeps the warning's absolute upload path out of rendered output.
        if (false === $temporary) {
            self::release_native_assembly($assembly, $temporary_path);
            return self::write_error('write_failed', $file_path);
        }

        $source_handle = null;
        $target_handle = null;
        $locked = false;
        try {
            $source_handle = @fopen($next['path'], 'rb'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Forbidden,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Private framed-result file owned by this request. Failure returns write_failed below; @ keeps the warning's temp path out of rendered output.
            if (false === $source_handle) {
                $source_handle = null;
                return self::write_error('write_failed', $file_path);
            }
            $copied = self::stream_range(
                $source_handle,
                $next['offset'],
                $next['length'],
                $temporary,
                $heartbeat
            );
            if (is_wp_error($copied)) {
                return $copied;
            }
            if (! fflush($temporary)) {
                return self::write_error('write_failed', $file_path);
            }
            if (function_exists('fsync') && ! fsync($temporary)) {
                return self::write_error('write_failed', $file_path);
            }
            $staged_hash = self::hash_handle($temporary, $heartbeat);
            if (is_wp_error($staged_hash)) {
                return $staged_hash;
            }
            if (! hash_equals($next['sha256'], $staged_hash)) {
                return self::write_error('write_verification_failed', $file_path);
            }

            clearstatcache(true, $file_path);
            $path_stat = lstat($file_path);
            if (false === $path_stat || (($path_stat['mode'] ?? 0) & 0170000) === 0120000) {
                return self::write_error('write_failed', $file_path);
            }
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Forbidden,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exact source inode remains locked through the atomic rename. Failure returns write_failed below; @ keeps the warning's absolute upload path out of rendered output.
            $target_handle = @fopen($file_path, 'rb');
            if (false === $target_handle) {
                $target_handle = null;
                return self::write_error('write_failed', $file_path);
            }
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock -- Cooperative local attachment writers serialize on the source inode.
            if (! flock($target_handle, LOCK_EX)) {
                return self::write_error('write_failed', $file_path);
            }
            $locked = true;
            $target_stat = fstat($target_handle);
            if (! self::same_file_stat($path_stat, $target_stat)) {
                return self::source_changed_error($file_path);
            }
            $current_hash = self::hash_handle($target_handle, $heartbeat);
            if (is_wp_error($current_hash)) {
                return $current_hash;
            }
            if (! hash_equals($current['sha256'], $current_hash)) {
                return self::source_changed_error($file_path);
            }
            $lease = self::check_heartbeat($heartbeat);
            if (is_wp_error($lease)) {
                return $lease;
            }
            $capacity = self::check_capacity([['path' => $file_path, 'bytes' => $current['length']]]);
            if (is_wp_error($capacity)) {
                return $capacity;
            }
            clearstatcache(true, $file_path);
            if (! self::same_file_stat(lstat($file_path), fstat($target_handle))) {
                return self::source_changed_error($file_path);
            }
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.chmod_chmod,Generic.PHP.NoSilencedErrors.Forbidden -- Copy the attachment's native mode onto the 0600 tempnam assembly before the rename. Failure refuses the commit with write_failed and finally removes the assembly; @ keeps the warning's absolute path out of rendered output.
            if (! @chmod($temporary_path, ((int) ($target_stat['mode'] ?? 0644)) & 0777)) {
                return self::write_error('write_failed', $file_path);
            }
            fclose($temporary); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the flushed, verified assembly before the rename; the handle is nulled so finally never closes it twice. WP_Filesystem exposes no stream handle.
            $temporary = null;
            if (! @rename($temporary_path, $file_path)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Forbidden,WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_rename -- Same-directory rename is the atomic local commit. Failure returns write_failed with the source untouched and finally removes the sibling; @ keeps both absolute paths out of rendered output.
                return self::write_error('write_failed', $file_path);
            }
            $temporary_path = '';
            return true;
        } finally {
            if ($locked && is_resource($target_handle)) {
                flock($target_handle, LOCK_UN); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock -- Release the source inode after commit or refusal.
            }
            if (is_resource($target_handle)) {
                fclose($target_handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the source inode handle after its lock is released above; WP_Filesystem exposes no lockable handle.
            }
            if (is_resource($source_handle)) {
                fclose($source_handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the private framed-result read handle opened in this method; WP_Filesystem exposes no stream handle.
            }
            if (is_resource($temporary)) {
                fclose($temporary); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Error-path close of the assembly handle before the assembly is removed below; WP_Filesystem exposes no stream handle.
            }
            self::release_native_assembly($assembly, $temporary_path);
        }
    }

    /** @param mixed $range */
    private static function valid_range($range): bool
    {
        return is_array($range)
            && is_string($range['path'] ?? null)
            && '' !== $range['path']
            && is_int($range['offset'] ?? null)
            && is_int($range['length'] ?? null)
            && $range['offset'] >= 0
            && $range['length'] > 0
            && is_string($range['sha256'] ?? null)
            && 1 === preg_match('/\A[0-9a-f]{64}\z/', $range['sha256']);
    }

    /** Write a file range to a stream-wrapper path through its uploads wrapper.
     *
     * @return true|WP_Error
     */
    private static function copy_range_to_path(
        array $range,
        string $file_path,
        ?callable $heartbeat = null
    ) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Forbidden -- Private local result or staging file. Failure returns write_failed below; @ keeps the warning's temp path out of rendered output.
        $source = @fopen($range['path'], 'rb');
        if (false === $source) {
            return self::write_error('write_failed', $file_path);
        }
        $ownership = self::check_heartbeat($heartbeat);
        if (is_wp_error($ownership)) {
            fclose($source); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the private source handle opened above when the lease is lost before writing; WP_Filesystem exposes no stream handle.
            return $ownership;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Forbidden -- WordPress VIP documents standard PHP writes through its uploads stream wrapper. Failure returns write_failed below; @ keeps the warning's absolute path or vip:// key out of rendered output.
        $destination = @fopen($file_path, 'wb');
        if (false === $destination) {
            fclose($source); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the private source handle opened above when the destination cannot be opened; WP_Filesystem exposes no stream handle.
            return self::write_error('write_failed', $file_path);
        }
        $copied = self::stream_range(
            $source,
            $range['offset'],
            $range['length'],
            $destination,
            $heartbeat
        );
        $flushed = ! is_wp_error($copied) && fflush($destination);
        fclose($source); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the read-only private source after the copy; only the destination close below decides the commit.
        // Generic stream wrappers may complete uploads on close. A failed
        // close is ambiguous and never authorizes a blind remote rollback.
        $closed = fclose($destination); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- close completes the VIP upload.
        if (is_wp_error($copied)) {
            return $copied;
        }
        return $flushed && $closed
            ? true
            : self::write_error('write_failed', $file_path);
    }

    /**
     * @param resource $source
     * @param resource $destination
     * @return true|WP_Error
     */
    private static function stream_range(
        $source,
        int $offset,
        int $length,
        $destination,
        ?callable $heartbeat = null
    ) {
        if (0 !== fseek($source, $offset, SEEK_SET)) {
            return new WP_Error('write_failed', 'Could not seek the private media range.');
        }
        while ($length > 0) {
            $lease = self::check_heartbeat($heartbeat);
            if (is_wp_error($lease)) {
                return $lease;
            }
            $chunk = fread($source, min(self::COPY_CHUNK, $length)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- bounded copy from a private local file.
            if (false === $chunk || '' === $chunk) {
                return new WP_Error('write_failed', 'Could not read the complete private media range.');
            }
            $written = 0;
            $size = strlen($chunk);
            while ($written < $size) {
                $lease = self::check_heartbeat($heartbeat);
                if (is_wp_error($lease)) {
                    return $lease;
                }
                // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- exact signed bytes must be written to the attachment or private sibling.
                $result = fwrite($destination, substr($chunk, $written));
                if (false === $result || 0 === $result) {
                    return new WP_Error('write_failed', 'Could not write the complete media range.');
                }
                $written += $result;
            }
            $length -= $size;
        }
        return true;
    }

    /**
     * @param resource $handle
     * @return string|WP_Error
     */
    private static function hash_handle($handle, ?callable $heartbeat = null, bool $rewind = true)
    {
        if ($rewind && ! rewind($handle)) {
            return new WP_Error('write_verification_failed', 'Could not rewind media for verification.');
        }
        $context = hash_init('sha256');
        while (! feof($handle)) {
            $lease = self::check_heartbeat($heartbeat);
            if (is_wp_error($lease)) {
                return $lease;
            }
            $chunk = fread($handle, self::COPY_CHUNK); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- complete bounded read-back of the attachment or private sibling.
            if (false === $chunk || ('' === $chunk && ! feof($handle))) {
                return new WP_Error('write_verification_failed', 'Could not read media for verification.');
            }
            if ('' !== $chunk) {
                hash_update($context, $chunk);
            }
        }
        return hash_final($context);
    }

    /** @return string|WP_Error */
    private static function hash_path(string $file_path, ?callable $heartbeat = null)
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,Generic.PHP.NoSilencedErrors.Forbidden -- Complete read-back of the attachment through its native or VIP stream path. Failure returns write_verification_failed below; @ keeps the warning's absolute path or vip:// key out of rendered output.
        $handle = @fopen($file_path, 'rb');
        if (false === $handle) {
            return new WP_Error('write_verification_failed', 'Could not open media for verification.');
        }
        try {
            return self::hash_handle($handle, $heartbeat, false);
        } finally {
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the read-back handle opened above on every hashing outcome; WP_Filesystem exposes no stream handle.
        }
    }


    /** @return true|WP_Error */
    private static function check_heartbeat(?callable $heartbeat)
    {
        if (null !== $heartbeat && ! $heartbeat()) {
            return new WP_Error(
                'signing_lease_lost',
                __('The media signing lease could not be renewed.', 'encypher-provenance')
            );
        }
        return true;
    }

    /**
     * Resolve and contain the attachment-owned target.
     *
     * @return array{path:string,stream_backed:bool}|WP_Error
     */
    private static function resolve_target(int $attachment_id)
    {
        $file_path = get_attached_file($attachment_id);
        $uploads = wp_get_upload_dir();
        $basedir = isset($uploads['basedir']) ? (string) $uploads['basedir'] : '';
        if (! is_string($file_path) || '' === $file_path || '' === $basedir) {
            return self::outside_uploads_error(is_string($file_path) ? $file_path : '');
        }
        if (str_contains($file_path, "\0") || str_contains($basedir, "\0")) {
            return self::outside_uploads_error($file_path);
        }

        $normalized_base = self::normalize_path($basedir);
        $normalized_target = self::normalize_path($file_path);
        if (
            null === $normalized_base
            || null === $normalized_target
            || ! str_starts_with($normalized_target, rtrim($normalized_base, '/') . '/')
        ) {
            return self::outside_uploads_error($file_path);
        }

        $real_base = realpath($basedir);
        $real_target = realpath($file_path);
        if (false === $real_target) {
            $real_dir = realpath(dirname($file_path));
            if (false !== $real_dir) {
                $real_target = rtrim($real_dir, '/\\') . DIRECTORY_SEPARATOR . basename($file_path);
            }
        }

        if (false !== $real_base) {
            if (
                false === $real_target
                || ! str_starts_with($real_target, rtrim($real_base, '/\\') . DIRECTORY_SEPARATOR)
            ) {
                return self::outside_uploads_error($file_path);
            }
            return ['path' => $file_path, 'stream_backed' => false];
        }

        $has_stream_scheme = (bool) preg_match('#^[a-z][a-z0-9+.-]*://#i', $basedir);
        $is_vip = defined('WPCOM_IS_VIP_ENV') || function_exists('wpcom_vip_purge_edge_cache_for_url');
        if (! $has_stream_scheme && ! $is_vip) {
            return self::outside_uploads_error($file_path);
        }

        return ['path' => $file_path, 'stream_backed' => true];
    }

    /**
     * Normalize a path without resolving a stream wrapper.
     */
    private static function normalize_path(string $path): ?string
    {
        $path = function_exists('wp_normalize_path')
            ? wp_normalize_path($path)
            : str_replace('\\', '/', $path);
        $scheme = '';
        if (preg_match('#^([a-z][a-z0-9+.-]*://)(.*)$#i', $path, $matches)) {
            $scheme = strtolower($matches[1]);
            $path = $matches[2];
        }
        $absolute = str_starts_with($path, '/');
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ('' === $part || '.' === $part) {
                continue;
            }
            if ('..' === $part) {
                return null;
            }
            $parts[] = $part;
        }
        return $scheme . ($absolute ? '/' : '') . implode('/', $parts);
    }

    /**
     * Replace a local attachment while holding an exclusive lock on the exact
     * inode whose source bytes were validated.
     *
     * @return true|WP_Error
     */
    private static function write_local_locked(string $file_path, string $bytes, string $original, ?callable $guard = null)
    {
        clearstatcache(true, $file_path);
        $path_stat = lstat($file_path);
        if (
            false === $path_stat
            || (($path_stat['mode'] ?? 0) & 0170000) === 0120000
        ) {
            return self::write_error('write_failed', $file_path);
        }

        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Forbidden,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Attachment target was resolved inside uploads; same-handle locking requires fopen. Failure returns write_failed below; @ keeps the warning's absolute upload path out of rendered output.
        $handle = @fopen($file_path, 'r+b');
        if (false === $handle) {
            return self::write_error('write_failed', $file_path);
        }

        try {
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock -- local uploads write must revalidate under an exclusive inode lock.
            if (! flock($handle, LOCK_EX)) {
                return self::write_error('write_failed', $file_path);
            }
            $handle_stat = fstat($handle);
            if (! self::same_file_stat($path_stat, $handle_stat)) {
                return self::source_changed_error($file_path);
            }

            rewind($handle);
            $current = stream_get_contents($handle);
            if (false === $current || ! hash_equals($original, $current)) {
                return self::source_changed_error($file_path);
            }

            $ownership = self::check_heartbeat($guard);
            if (is_wp_error($ownership)) {
                return $ownership;
            }
            if (! self::write_locked_handle($handle, $bytes)) {
                return self::restore_locked_handle($handle, $original, $file_path, 'write_failed', $guard);
            }

            rewind($handle);
            $actual = stream_get_contents($handle);
            if (false === $actual || ! hash_equals($bytes, $actual)) {
                return self::restore_locked_handle($handle, $original, $file_path, 'write_verification_failed', $guard);
            }

            clearstatcache(true, $file_path);
            $current_path_stat = lstat($file_path);
            if (! self::same_file_stat($current_path_stat, fstat($handle))) {
                return self::source_changed_error($file_path);
            }

            return true;
        } finally {
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_flock -- release the local uploads inode lock.
            flock($handle, LOCK_UN);
            fclose($handle); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the exclusive local uploads inode lock; WP_Filesystem exposes no lockable handle.
        }
    }

    /**
     * @param array<string|int,mixed>|false $left
     * @param array<string|int,mixed>|false $right
     */
    private static function same_file_stat($left, $right): bool
    {
        return is_array($left)
            && is_array($right)
            && isset($left['dev'], $left['ino'], $right['dev'], $right['ino'])
            && (int) $left['dev'] === (int) $right['dev']
            && (int) $left['ino'] === (int) $right['ino'];
    }

    /**
     * Write and truncate while the caller holds an exclusive file lock.
     *
     * @param resource $handle
     */
    private static function write_locked_handle($handle, string $bytes): bool
    {
        if (! rewind($handle)) {
            return false;
        }
        $length = strlen($bytes);
        $offset = 0;
        while ($offset < $length) {
            // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- exact signed bytes must be written through the locked attachment handle.
            $written = fwrite($handle, substr($bytes, $offset));
            if (false === $written || 0 === $written) {
                return false;
            }
            $offset += $written;
        }

        // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_ftruncate -- remove any tail from the prior attachment while its inode remains locked.
        return ftruncate($handle, $length) && fflush($handle);
    }

    /**
     * @param resource $handle
     */
    private static function restore_locked_handle($handle, string $original, string $file_path, string $failure_code, ?callable $guard = null): WP_Error
    {
        $ownership = self::check_heartbeat($guard);
        if (is_wp_error($ownership)) {
            return $ownership;
        }
        if (! self::write_locked_handle($handle, $original)) {
            return self::write_error('restore_failed', $file_path);
        }
        rewind($handle);
        $restored = stream_get_contents($handle);
        if (false === $restored || ! hash_equals($original, $restored)) {
            return self::write_error('restore_failed', $file_path);
        }

        return self::write_error($failure_code, $file_path);
    }

    private static function source_changed_error(string $file_path): WP_Error
    {
        return new WP_Error(
            'source_changed',
            sprintf(
                /* translators: %s: file name */
                __('Media changed while signing and was not overwritten. File: %s', 'encypher-provenance'),
                basename($file_path)
            )
        );
    }

    private static function outside_uploads_error(string $file_path): WP_Error
    {
        return new WP_Error(
            'outside_uploads',
            sprintf(
                /* translators: %s: file name */
                __('Refusing to write signed media outside the attachment uploads path: %s', 'encypher-provenance'),
                basename($file_path)
            )
        );
    }


    private static function write_error(string $code, string $file_path): WP_Error
    {
        $message = 'restore_failed' === $code
            ? __('Signed media replacement failed and the prior original could not be restored.', 'encypher-provenance')
            : __('Signed media replacement failed; the prior original was preserved.', 'encypher-provenance');
        return new WP_Error(
            $code,
            sprintf(
                /* translators: 1: error detail, 2: file name */
                __('%1$s File: %2$s', 'encypher-provenance'),
                $message,
                basename($file_path)
            )
        );
    }

}

<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}
if (! class_exists(AttachmentStatus::class, false)) {
    require_once __DIR__ . '/class-encypher-attachment-status.php';
}

/**
 * Private, generation-bound authoring references for editor comparison.
 *
 * This record is local WordPress state. It is not a signed assertion and is
 * never reconstructed from mutable posts, revisions, or current policy.
 */
final class EditorReviewReference
{
    public const META_KEY = '_encypher_editor_review_reference';
    public const SCHEMA_VERSION = 1;
    public const META_KEYS = [
        '_encypher_rights',
        '_encypher_editorial_metadata',
        '_encypher_credit_line',
        '_encypher_source',
        '_encypher_digital_source_type',
        '_encypher_identity_profile_id',
    ];

    public static function register_post_meta(): void
    {
        register_post_meta('', self::META_KEY, [
            'show_in_rest' => false,
            'single' => true,
            'type' => 'string',
            'auth_callback' => static function (): bool {
                return false;
            },
        ]);
    }

    /**
     * Capture immutable author-controlled input before the signing call.
     *
     * @param array<int,array<string,mixed>> $media_items
     * @return array<string,mixed>
     */
    public static function capture(object $post, string $content, array $media_items): array
    {
        $post_id = (int) ($post->ID ?? 0);
        $meta = [];
        foreach (self::META_KEYS as $meta_key) {
            $value = get_post_meta($post_id, $meta_key, true);
            $meta[$meta_key] = is_array($value)
                ? (string) wp_json_encode($value)
                : (is_scalar($value) ? (string) $value : '');
        }

        $media = [];
        $seen = [];
        foreach ($media_items as $item) {
            $attachment_id = (int) ($item['attachment_id'] ?? 0);
            if ($attachment_id <= 0 || isset($seen[$attachment_id])) {
                continue;
            }
            $seen[$attachment_id] = true;
            $status = AttachmentStatus::resolve($attachment_id, false);
            $source = is_array($status['source'] ?? null) ? $status['source'] : [];
            $source_hash = self::safe_source_hash($status['source_hash'] ?? '');
            $media[] = [
                'attachment_id' => $attachment_id,
                'instance_id' => self::safe_identifier(
                    get_post_meta($attachment_id, '_encypher_c2pa_instance_id', true)
                ),
                'source_instance_id' => self::safe_identifier($source['instance_id'] ?? ''),
                'source_hash' => is_string($source_hash) ? $source_hash : '',
                'state' => self::safe_state($status['state'] ?? ''),
                'rights' => self::parse_object(get_post_meta($attachment_id, '_encypher_rights', true)),
            ];
        }

        $author_id = (int) ($post->post_author ?? 0);
        $author_name = $author_id > 0 && function_exists('get_the_author_meta')
            ? (string) get_the_author_meta('display_name', $author_id)
            : '';

        return [
            'content' => $content,
            'title' => (string) ($post->post_title ?? ''),
            'excerpt' => (string) ($post->post_excerpt ?? ''),
            'author_name' => $author_name,
            'meta' => $meta,
            'media' => $media,
        ];
    }

    /**
     * Bind a captured authoring input to the exact validated signing result.
     *
     * @param array<string,mixed> $capture
     * @param array<string,mixed>|null $applied_rights
     * @return array<string,mixed>|null
     */
    public static function bind(
        array $capture,
        string $generation,
        string $instance_id,
        string $signed_at,
        ?array $applied_rights
    ): ?array {
        $generation = self::safe_identifier($generation);
        $instance_id = self::safe_identifier($instance_id);
        if ('' === $generation || '' === $instance_id || '' === trim($signed_at)) {
            return null;
        }
        $candidate = array_merge([
            'generation' => $generation,
            'instance_id' => $instance_id,
            'signed_at' => $signed_at,
        ], $capture, [
            'applied_rights' => self::normalize_applied_rights($applied_rights),
        ]);
        return self::normalize_reference($candidate);
    }

    /** @param array<string,mixed> $reference */
    public static function encode(array $reference): string
    {
        $reference = self::normalize_reference($reference);
        if (null === $reference) {
            return '';
        }
        $record = [
            'schema_version' => self::SCHEMA_VERSION,
            'reference' => $reference,
        ];
        $encoded = wp_json_encode($record);
        return is_string($encoded) ? $encoded : '';
    }

    /**
     * Project the private reference only when every committed-generation bind
     * remains intact. Current post content is deliberately not compared.
     *
     * @return array{schema_version:int,available:bool,reason:string,reference:array<string,mixed>|null}
     */
    public static function projection(int $post_id): array
    {
        $raw = get_post_meta($post_id, self::META_KEY, true);
        if (! is_string($raw) || '' === trim($raw)) {
            return self::unavailable('no_committed_reference');
        }
        $decoded = json_decode($raw, true);
        if (
            ! is_array($decoded)
            || self::SCHEMA_VERSION !== ($decoded['schema_version'] ?? null)
            || ! is_array($decoded['reference'] ?? null)
        ) {
            return self::unavailable('invalid_reference');
        }
        $reference = self::normalize_reference($decoded['reference']);
        if (null === $reference) {
            return self::unavailable('invalid_reference');
        }

        $generation = trim((string) get_post_meta($post_id, '_encypher_provenance_generation', true));
        $snapshot_generation = trim((string) get_post_meta(
            $post_id,
            '_encypher_signed_package_generation',
            true
        ));
        if ('' === $generation || '' === $snapshot_generation) {
            return self::unavailable('generation_unavailable');
        }
        if (! hash_equals($generation, $reference['generation'])) {
            return self::unavailable('generation_mismatch');
        }
        if (! hash_equals($snapshot_generation, $reference['generation'])) {
            return self::unavailable('snapshot_generation_mismatch');
        }

        $instance_id = self::safe_identifier(
            get_post_meta($post_id, '_encypher_provenance_instance_id', true)
        );
        if ('' === $instance_id) {
            return self::unavailable('instance_unavailable');
        }
        if (! hash_equals($instance_id, $reference['instance_id'])) {
            return self::unavailable('instance_mismatch');
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'available' => true,
            'reason' => '',
            'reference' => $reference,
        ];
    }

    /** @param mixed $raw @return array<string,mixed>|null */
    public static function normalize_applied_rights($raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $profile_version_id = isset($raw['profile_version_id'])
            ? trim((string) $raw['profile_version_id'])
            : '';
        $schema_version_id = isset($raw['schema_version_id'])
            ? trim((string) $raw['schema_version_id'])
            : '';
        $profile_version = $raw['profile_version'] ?? null;
        $schema_source = $raw['schema_source'] ?? null;
        $signed_rights_hash = strtolower(trim((string) ($raw['signed_rights_hash'] ?? '')));
        $uuid_pattern = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/Di';
        if (
            ('' !== $profile_version_id && 1 !== preg_match($uuid_pattern, $profile_version_id))
            || ('' !== $schema_version_id && 1 !== preg_match($uuid_pattern, $schema_version_id))
            || (null !== $profile_version && (! is_int($profile_version) || $profile_version < 1 || '' === $profile_version_id))
            || ! in_array($schema_source, [null, 'builtin', 'organization'], true)
            || ('' !== $schema_version_id && 'organization' !== $schema_source)
            || ('organization' === $schema_source && '' === $schema_version_id)
            || 1 !== preg_match('/\A[0-9a-f]{64}\z/D', $signed_rights_hash)
        ) {
            return null;
        }
        return [
            'profile_version_id' => '' !== $profile_version_id ? $profile_version_id : null,
            'profile_version' => $profile_version,
            'schema_version_id' => '' !== $schema_version_id ? $schema_version_id : null,
            'schema_source' => $schema_source,
            'signed_rights_hash' => $signed_rights_hash,
        ];
    }

    /** @param array<string,mixed> $record @return array<string,mixed>|null */
    private static function normalize_reference(array $record): ?array
    {
        foreach (['generation', 'instance_id', 'signed_at', 'content', 'title', 'excerpt', 'author_name'] as $key) {
            if (! array_key_exists($key, $record) || ! is_string($record[$key]) || ! self::valid_utf8($record[$key])) {
                return null;
            }
        }
        $generation = self::safe_identifier($record['generation']);
        $instance_id = self::safe_identifier($record['instance_id']);
        if ('' === $generation || '' === $instance_id || '' === trim($record['signed_at'])) {
            return null;
        }

        $raw_meta = $record['meta'] ?? null;
        if (! is_array($raw_meta)) {
            return null;
        }
        $meta = [];
        foreach (self::META_KEYS as $meta_key) {
            if (! array_key_exists($meta_key, $raw_meta) || ! is_string($raw_meta[$meta_key])) {
                return null;
            }
            $meta[$meta_key] = $raw_meta[$meta_key];
        }

        $raw_media = $record['media'] ?? null;
        if (! is_array($raw_media)) {
            return null;
        }
        $media = [];
        $seen = [];
        foreach ($raw_media as $item) {
            if (! is_array($item) || ! is_int($item['attachment_id'] ?? null) || $item['attachment_id'] <= 0) {
                return null;
            }
            $attachment_id = $item['attachment_id'];
            if (isset($seen[$attachment_id])) {
                return null;
            }
            $seen[$attachment_id] = true;
            foreach (['instance_id', 'source_instance_id', 'source_hash', 'state'] as $key) {
                if (! array_key_exists($key, $item) || ! is_string($item[$key])) {
                    return null;
                }
            }
            $rights = $item['rights'] ?? null;
            if (null !== $rights && (! is_array($rights) || self::is_list($rights))) {
                return null;
            }
            $normalized_instance = self::safe_optional_identifier($item['instance_id']);
            $normalized_source_instance = self::safe_optional_identifier($item['source_instance_id']);
            $normalized_source_hash = self::safe_source_hash($item['source_hash']);
            $state = self::safe_state($item['state']);
            if (
                null === $normalized_instance
                || null === $normalized_source_instance
                || null === $normalized_source_hash
                || '' === $state
            ) {
                return null;
            }
            $media[] = [
                'attachment_id' => $attachment_id,
                'instance_id' => $normalized_instance,
                'source_instance_id' => $normalized_source_instance,
                'source_hash' => $normalized_source_hash,
                'state' => $state,
                'rights' => $rights,
            ];
        }

        if (! array_key_exists('applied_rights', $record)) {
            return null;
        }
        $raw_applied_rights = $record['applied_rights'];
        $applied_rights = self::normalize_applied_rights($raw_applied_rights);
        if (null !== $raw_applied_rights && null === $applied_rights) {
            return null;
        }

        return [
            'generation' => $generation,
            'instance_id' => $instance_id,
            'signed_at' => $record['signed_at'],
            'content' => $record['content'],
            'title' => $record['title'],
            'excerpt' => $record['excerpt'],
            'author_name' => $record['author_name'],
            'meta' => $meta,
            'media' => $media,
            'applied_rights' => $applied_rights,
        ];
    }

    /** @param mixed $raw @return array<string,mixed>|null */
    private static function parse_object($raw): ?array
    {
        if (is_array($raw)) {
            return self::is_list($raw) ? null : $raw;
        }
        if (! is_string($raw) || '' === trim($raw) || '{' !== substr(ltrim($raw), 0, 1)) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) && ! self::is_list($decoded) ? $decoded : null;
    }

    /** @param mixed $value */
    private static function safe_identifier($value): string
    {
        $identifier = is_scalar($value) ? trim((string) $value) : '';
        return '' !== $identifier
            && strlen($identifier) <= 255
            && 1 !== preg_match('/[\x00-\x20\x7f]/', $identifier)
                ? $identifier
                : '';
    }

    private static function safe_optional_identifier(string $value): ?string
    {
        if ('' === $value) {
            return '';
        }
        $normalized = self::safe_identifier($value);
        return '' !== $normalized ? $normalized : null;
    }

    /** @param mixed $value */
    private static function safe_source_hash($value): ?string
    {
        $hash = is_scalar($value) ? strtolower(trim((string) $value)) : '';
        return '' === $hash || 1 === preg_match('/\Asha256:[0-9a-f]{64}\z/D', $hash) ? $hash : null;
    }

    /** @param mixed $value */
    private static function safe_state($value): string
    {
        $state = is_scalar($value) ? trim((string) $value) : '';
        return '' !== $state && strlen($state) <= 64 && 1 === preg_match('/\A[a-z0-9_\-]+\z/D', $state)
            ? $state
            : '';
    }

    private static function valid_utf8(string $value): bool
    {
        return 1 === preg_match('//u', $value);
    }

    /** @param array<mixed> $value */
    private static function is_list(array $value): bool
    {
        return [] === $value || array_keys($value) === range(0, count($value) - 1);
    }

    /** @return array{schema_version:int,available:bool,reason:string,reference:null} */
    private static function unavailable(string $reason): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'available' => false,
            'reason' => $reason,
            'reference' => null,
        ];
    }
}

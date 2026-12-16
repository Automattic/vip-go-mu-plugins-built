<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-encypher-editorial-provenance.php';

/**
 * Bounded IPTC ninjs 3.2 article metadata, block deltas, and reader policy.
 */
final class EditorialMetadata
{
    public const META_KEY = '_encypher_editorial_metadata';
    public const READER_DISPLAY_META_KEY = '_encypher_reader_display_policy';
    public const SIGNED_NINJS_META_KEY = '_encypher_signed_editorial_ninjs';
    public const SIGNED_READER_DISPLAY_META_KEY = '_encypher_signed_reader_display_policy';
    public const SIGNED_BINDING_META_KEY = '_encypher_signed_editorial_binding';
    public const RECORD_SCHEMA_VERSION = 1;
    public const BLOCK_SCHEMA_VERSION = 1;
    public const READER_DISPLAY_SCHEMA_VERSION = 1;
    public const NINJS_TYPE = 'text';
    public const NINJS_COMPONENT_TYPE = 'component';
    public const NINJS_REPRESENTATIONTYPE = 'partial';
    public const NINJS_STANDARD_NAME = 'ninjs';
    public const NINJS_STANDARD_VERSION = '3.2';
    public const NINJS_STANDARD_SCHEMA = 'https://iptc.org/std/ninjs/ninjs-schema_3.2.json';

    private const DIGITAL_SOURCE_TYPE_URIS = [
        'human_created' => 'http://cv.iptc.org/newscodes/digitalsourcetype/digitalCreation',
        'generative_ai_edited' => 'http://cv.iptc.org/newscodes/digitalsourcetype/compositeWithTrainedAlgorithmicMedia',
        'generative_ai_created' => 'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia',
    ];

    public const ARTICLE_FIELDS = [
        'headlines',
        'by',
        'descriptions',
        'language',
        'slugline',
        'located',
        'subjects',
        'genres',
    ];

    public const READER_DISPLAY_FIELDS = [
        'by',
        'descriptions',
        'credit_line',
        'source',
        'digital_source_type',
        'subjects',
        'genres',
        'located',
        'language',
    ];

    public const DEFAULT_READER_DISPLAY_FIELDS = [
        'by',
        'descriptions',
        'credit_line',
        'source',
        'digital_source_type',
    ];

    public const SUPPORTED_BLOCK_TYPES = [
        'core/paragraph',
        'core/heading',
        'core/list',
        'core/quote',
        'core/image',
        'core/audio',
        'core/video',
        'core/gallery',
        'core/cover',
        'core/media-text',
    ];

    private const BLOCK_LABELS = [
        'core/paragraph' => 'Paragraph',
        'core/heading' => 'Heading',
        'core/list' => 'List',
        'core/quote' => 'Quote',
        'core/image' => 'Image',
        'core/audio' => 'Audio',
        'core/video' => 'Video',
        'core/gallery' => 'Gallery',
        'core/cover' => 'Cover',
        'core/media-text' => 'Media and text',
    ];

    private const MAX_HEADLINES = 3;
    private const MAX_DESCRIPTIONS = 3;
    private const MAX_SUBJECTS = 12;
    private const MAX_GENRES = 6;
    private const MAX_HEADLINE_LENGTH = 300;
    private const MAX_DESCRIPTION_LENGTH = 1000;
    private const MAX_BY_LENGTH = 200;
    private const MAX_SLUGLINE_LENGTH = 200;
    private const MAX_LOCATED_LENGTH = 200;
    private const MAX_CONCEPT_NAME_LENGTH = 160;
    private const MAX_URI_LENGTH = 500;
    private const MAX_LANGUAGE_LENGTH = 35;
    private const MAX_BLOCK_ID_LENGTH = 100;

    private const MAX_ASSOCIATION_NAME_LENGTH = 200;

    public static function register_post_meta(): void
    {
        register_post_meta('', self::META_KEY, [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => [self::class, 'sanitize_meta_value'],
            'auth_callback' => [self::class, 'can_edit_meta'],
        ]);
        register_post_meta('', self::READER_DISPLAY_META_KEY, [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            'sanitize_callback' => [self::class, 'sanitize_reader_display_meta_value'],
            'auth_callback' => [self::class, 'can_edit_meta'],
        ]);
        foreach (
            [
                self::SIGNED_NINJS_META_KEY,
                self::SIGNED_READER_DISPLAY_META_KEY,
                self::SIGNED_BINDING_META_KEY,
            ] as $meta_key
        ) {
            register_post_meta('', $meta_key, [
                'show_in_rest' => false,
                'single' => true,
                'type' => 'string',
                'auth_callback' => static function (): bool {
                    return false;
                },
            ]);
        }
    }

    public static function can_edit_meta(
        $allowed = false,
        $meta_key = '',
        $object_id = 0,
        $user_id = 0, // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- core auth_post_meta callback position; authorization uses current_user_can for this request.
        $cap = '' // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- core auth_post_meta callback position; the required capability is edit_post.
    ): bool {
        $post_id = (int) $object_id;
        return $post_id > 0 && current_user_can('edit_post', $post_id);
    }

    /** @param mixed $value */
    public static function sanitize_meta_value($value): string
    {
        if (! is_string($value) || '' === trim($value)) {
            return '';
        }
        $decoded = json_decode($value, true);
        if (! is_array($decoded)) {
            return '';
        }
        $normalized = self::normalize_record($decoded);
        return null === $normalized ? '' : self::encode_json($normalized);
    }

    /** @param mixed $value */
    public static function sanitize_reader_display_meta_value($value): string
    {
        if (! is_string($value) || '' === trim($value)) {
            return '';
        }
        $decoded = json_decode($value, true);
        if (! is_array($decoded)) {
            return '';
        }
        $normalized = self::normalize_reader_display_policy($decoded);
        return null === $normalized ? '' : self::encode_json($normalized);
    }

    /**
     * @param array<string,mixed> $record
     * @return array<string,mixed>|null
     */
    public static function normalize_record(array $record): ?array
    {
        if (! self::has_schema_version($record, self::RECORD_SCHEMA_VERSION)) {
            return null;
        }
        $normalized = [
            'schema_version' => self::RECORD_SCHEMA_VERSION,
            'include_in_provenance' => ! empty($record['include_in_provenance']),
        ];
        foreach (self::ARTICLE_FIELDS as $field) {
            $value = self::normalize_article_field($field, $record[$field] ?? null);
            if (self::has_value($value)) {
                $normalized[$field] = $value;
            }
        }
        return $normalized;
    }

    /**
     * @param array<string,mixed> $delta
     * @return array<string,mixed>|null
     */
    public static function normalize_block_delta(array $delta): ?array
    {
        if (
            ! array_key_exists('schema_version', $delta)
            || ! self::has_schema_version($delta, self::BLOCK_SCHEMA_VERSION)
        ) {
            return null;
        }
        $overrides = [];
        $raw_overrides = is_array($delta['overrides'] ?? null) ? $delta['overrides'] : [];
        foreach (self::ARTICLE_FIELDS as $field) {
            if (! array_key_exists($field, $raw_overrides)) {
                continue;
            }
            $value = self::normalize_article_field($field, $raw_overrides[$field]);
            if (self::has_value($value)) {
                $overrides[$field] = $value;
            }
        }
        $suppress = self::normalize_field_list($delta['suppress'] ?? null, self::ARTICLE_FIELDS);
        foreach ($suppress as $field) {
            unset($overrides[$field]);
        }
        $normalized = [
            'schema_version' => self::BLOCK_SCHEMA_VERSION,
            'overrides' => $overrides,
            'suppress' => $suppress,
        ];
        if ('inherit' === ($delta['reader_display'] ?? null)) {
            $normalized['reader_display'] = 'inherit';
        } elseif (is_array($delta['reader_display'] ?? null)) {
            $display = $delta['reader_display'];
            if ('override' === ($display['mode'] ?? null)) {
                $normalized['reader_display'] = [
                    'mode' => 'override',
                    'fields' => self::normalize_field_list(
                        $display['fields'] ?? null,
                        self::READER_DISPLAY_FIELDS
                    ),
                ];
            }
        }
        return $normalized;
    }

    /**
     * @param array<string,mixed> $policy
     * @return array{schema_version:int,fields:array<int,string>}|null
     */
    public static function normalize_reader_display_policy(array $policy): ?array
    {
        if (
            ! array_key_exists('schema_version', $policy)
            || ! self::has_schema_version($policy, self::READER_DISPLAY_SCHEMA_VERSION)
        ) {
            return null;
        }
        return [
            'schema_version' => self::READER_DISPLAY_SCHEMA_VERSION,
            'fields' => self::normalize_field_list(
                $policy['fields'] ?? null,
                self::READER_DISPLAY_FIELDS
            ),
        ];
    }

    /**
     * @param array<string,mixed> $draft_meta
     * @return array<string,mixed>
     */
    public static function record_for_post(int $post_id, array $draft_meta = []): array
    {
        $raw = array_key_exists(self::META_KEY, $draft_meta)
            ? $draft_meta[self::META_KEY]
            : get_post_meta($post_id, self::META_KEY, true);
        if (is_array($raw)) {
            $decoded = $raw;
        } elseif (is_string($raw) && '' !== trim($raw)) {
            $decoded = json_decode($raw, true);
        } else {
            return [];
        }
        if (! is_array($decoded)) {
            return [];
        }
        $normalized = self::normalize_record($decoded);
        return null === $normalized ? [] : $normalized;
    }

    /**
     * @param array<string,mixed> $draft_meta
     * @return array{schema_version:int,fields:array<int,string>}
     */
    public static function reader_display_policy_for_post(int $post_id, array $draft_meta = []): array
    {
        $raw = array_key_exists(self::READER_DISPLAY_META_KEY, $draft_meta)
            ? $draft_meta[self::READER_DISPLAY_META_KEY]
            : get_post_meta($post_id, self::READER_DISPLAY_META_KEY, true);
        if (is_array($raw)) {
            $decoded = $raw;
        } elseif (is_string($raw) && '' !== trim($raw)) {
            $decoded = json_decode($raw, true);
        } else {
            return [
                'schema_version' => self::READER_DISPLAY_SCHEMA_VERSION,
                'fields' => self::DEFAULT_READER_DISPLAY_FIELDS,
            ];
        }
        $normalized = is_array($decoded) ? self::normalize_reader_display_policy($decoded) : null;
        return $normalized ?? [
            'schema_version' => self::READER_DISPLAY_SCHEMA_VERSION,
            'fields' => [],
        ];
    }

    /** @return array<string,mixed> */
    public static function article_defaults_for_post(int $post_id, ?object $post = null): array
    {
        $post = $post ?? (function_exists('get_post') ? get_post($post_id) : null);
        if (! is_object($post)) {
            return [];
        }
        $defaults = [];
        $headline = self::normalize_text($post->post_title ?? null, self::MAX_HEADLINE_LENGTH);
        if ('' !== $headline) {
            $defaults['headlines'] = [['value' => $headline]];
        }
        $author_id = (int) ($post->post_author ?? 0);
        $author = $author_id > 0 && function_exists('get_the_author_meta')
            ? self::normalize_text(get_the_author_meta('display_name', $author_id), self::MAX_BY_LENGTH)
            : '';
        if ('' !== $author) {
            $defaults['by'] = $author;
        }
        $description = self::normalize_text($post->post_excerpt ?? null, self::MAX_DESCRIPTION_LENGTH);
        if ('' !== $description) {
            $defaults['descriptions'] = [['value' => $description]];
        }
        $locale = (string) get_post_meta($post_id, '_locale', true);
        if ('' === $locale && function_exists('get_locale')) {
            $locale = (string) get_locale();
        }
        $language = self::normalize_language(str_replace('_', '-', $locale));
        if ('' !== $language) {
            $defaults['language'] = $language;
        }
        return $defaults;
    }

    /**
     * @param array<string,mixed> $draft_meta
     * @return array<string,mixed>
     */
    public static function effective_article_metadata(
        int $post_id,
        ?object $post = null,
        array $draft_meta = []
    ): array {
        $record = self::record_for_post($post_id, $draft_meta);
        $effective = self::article_defaults_for_post($post_id, $post);
        foreach (self::ARTICLE_FIELDS as $field) {
            if (array_key_exists($field, $record)) {
                $effective[$field] = $record[$field];
            }
        }
        return $effective;
    }

    /**
     * @param array<string,mixed> $article
     * @param array<string,mixed> $delta
     * @return array<string,mixed>
     */
    public static function resolve_effective_block_metadata(array $article, array $delta): array
    {
        $normalized = self::normalize_block_delta($delta);
        if (null === $normalized) {
            return $article;
        }
        $effective = $article;
        foreach ($normalized['suppress'] as $field) {
            unset($effective[$field]);
        }
        foreach ($normalized['overrides'] as $field => $value) {
            $effective[$field] = $value;
        }
        return $effective;
    }

    /**
     * Build the server-owned ninjs 3.2 assertion payload for signing or
     * read-only draft preview.
     *
     * @param array<string,mixed> $draft_meta
     */
    public static function build_assertion_data(
        int $post_id,
        ?string $content = null,
        ?object $post = null,
        array $draft_meta = []
    ): ?array {
        $record = self::record_for_post($post_id, $draft_meta);
        if (empty($record['include_in_provenance'])) {
            return null;
        }
        $uri = self::normalize_http_url((string) get_permalink($post_id));
        if ('' === $uri) {
            return null;
        }
        $post = $post ?? (function_exists('get_post') ? get_post($post_id) : null);
        $effective = self::effective_article_metadata($post_id, $post, $draft_meta);
        $data = [
            'uri' => $uri,
            'type' => self::NINJS_TYPE,
            'representationType' => self::NINJS_REPRESENTATIONTYPE,
            'standard' => [
                'name' => self::NINJS_STANDARD_NAME,
                'version' => self::NINJS_STANDARD_VERSION,
                'schema' => self::NINJS_STANDARD_SCHEMA,
            ],
        ];
        foreach (self::ARTICLE_FIELDS as $field) {
            if (self::has_value($effective[$field] ?? null)) {
                $data[$field] = $effective[$field];
            }
        }
        $editorial = EditorialProvenance::for_post($post_id, $draft_meta);
        if (is_string($editorial['source'] ?? null) && '' !== $editorial['source']) {
            $data['infoSources'] = [['name' => $editorial['source']]];
        }
        $digital_source_type = $editorial['digital_source_type'] ?? '';
        if (
            is_string($digital_source_type)
            && isset(self::DIGITAL_SOURCE_TYPE_URIS[$digital_source_type])
        ) {
            $data['digitalSourceType'] = [
                'uri' => self::DIGITAL_SOURCE_TYPE_URIS[$digital_source_type],
            ];
        }
        $content = null !== $content
            ? $content
            : (is_object($post) ? (string) ($post->post_content ?? '') : '');
        $associations = self::build_associations($content, $uri, $effective);
        if ([] !== $associations) {
            $data['associations'] = $associations;
        }
        return $data;
    }

    /**
     * Snapshot the exact presentation policy beside the signed generation or
     * project it from an unsaved draft without persistence.
     *
     * @param array<string,mixed> $draft_meta
     * @return array<string,mixed>
     */
    public static function build_signed_reader_display_policy(
        int $post_id,
        ?string $content = null,
        array $draft_meta = []
    ): array {
        $policy = self::reader_display_policy_for_post($post_id, $draft_meta);
        if (null === $content) {
            $post = function_exists('get_post') ? get_post($post_id) : null;
            $content = is_object($post) ? (string) ($post->post_content ?? '') : '';
        }
        $flat_blocks = self::flatten_blocks($content);
        $block_id_counts = self::block_id_counts($flat_blocks);
        $blocks = [];
        foreach ($flat_blocks as $entry) {
            $block = $entry['block'];
            $block_name = (string) ($block['blockName'] ?? '');
            $attrs = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
            $block_id = self::normalize_block_id($attrs['encypherBlockId'] ?? null);
            $delta = is_array($attrs['encypherEditorial'] ?? null)
                ? self::normalize_block_delta($attrs['encypherEditorial'])
                : null;
            if (
                ! in_array($block_name, self::SUPPORTED_BLOCK_TYPES, true)
                || '' === $block_id
                || 1 !== ($block_id_counts[$block_id] ?? 0)
                || ! is_array($delta)
                || ! is_array($delta['reader_display'] ?? null)
                || 'override' !== ($delta['reader_display']['mode'] ?? null)
            ) {
                continue;
            }
            $blocks[$block_id] = $delta['reader_display'];
        }
        if ([] !== $blocks) {
            $policy['blocks'] = $blocks;
        }
        if (class_exists(EditorialProvenance::class)) {
            $editorial = EditorialProvenance::for_post($post_id, $draft_meta);
            if ([] !== $editorial) {
                $policy['editorial_provenance'] = $editorial;
            }
        }
        return $policy;
    }

    /**
     * Confirm that the signing result contains the exact editorial assertions
     * requested for the exact emitted result instance.
     *
     * Object key order is immaterial. Array order remains part of the signed
     * meaning. No candidate or response value is rewritten during comparison.
     *
     * @param array<string,mixed> $response
     * @param array<string,mixed>|null $expected_ninjs
     * @param array<string,mixed> $expected_editorial
     * @return array<string,mixed>|\WP_Error
     */
    public static function confirmed_binding(
        array $response,
        ?array $expected_ninjs,
        array $expected_editorial
    ) {
        $expected_editorial_value = [] === $expected_editorial ? null : $expected_editorial;
        $metadata_requested = null !== $expected_ninjs || null !== $expected_editorial_value;
        // The signer always emits the `editorial_binding` field and sets it to
        // null when the request carried no editorial metadata to bind. A null
        // binding and an absent one say the same thing -- nothing editorial was
        // signed -- so they must be judged on the same terms. Reading a present
        // null as a foreign proof failed every ordinary article, because an
        // article with no newsroom metadata is exactly the request that gets one.
        $binding = $response['editorial_binding'] ?? null;
        if (null === $binding) {
            return $metadata_requested
                ? self::binding_error(
                    'editorial_binding_missing',
                    'The signing service did not confirm that the requested editorial metadata was signed. Try signing again.'
                )
                : [];
        }
        if (! is_array($binding)) {
            return self::binding_error(
                $metadata_requested ? 'editorial_binding_missing' : 'editorial_binding_mismatch',
                $metadata_requested
                    ? 'The signing service did not confirm that the requested editorial metadata was signed. Try signing again.'
                    : 'The signing service returned editorial proof for a different publication. Try signing again.'
            );
        }

        $binding_keys = array_keys($binding);
        sort($binding_keys, SORT_STRING);
        $expected_keys = ['article_metadata', 'editorial_provenance', 'instance_id', 'schema_version'];
        sort($expected_keys, SORT_STRING);
        if ($binding_keys !== $expected_keys || 1 !== ($binding['schema_version'] ?? null)) {
            return self::binding_error(
                'editorial_binding_mismatch',
                'The signed editorial metadata did not match this publication. Try signing again.'
            );
        }

        $result_instances = [];
        foreach (['instance_id', 'c2pa_instance_id'] as $key) {
            if (! array_key_exists($key, $response)) {
                continue;
            }
            $instance = $response[$key];
            if (! is_string($instance) || '' === $instance || trim($instance) !== $instance) {
                return self::binding_error(
                    'editorial_binding_mismatch',
                    'The signed editorial metadata did not match this publication. Try signing again.'
                );
            }
            $result_instances[] = $instance;
        }
        if ([] === $result_instances) {
            return self::binding_error(
                'editorial_binding_mismatch',
                'The signed editorial metadata did not match this publication. Try signing again.'
            );
        }
        $result_instance = $result_instances[0];
        foreach ($result_instances as $instance) {
            if (! hash_equals($result_instance, $instance)) {
                return self::binding_error(
                    'editorial_binding_mismatch',
                    'The signed editorial metadata did not match this publication. Try signing again.'
                );
            }
        }

        $binding_instance = $binding['instance_id'] ?? null;
        $actual_ninjs = $binding['article_metadata'] ?? null;
        $actual_editorial = $binding['editorial_provenance'] ?? null;
        if (
            ! is_string($binding_instance)
            || '' === $binding_instance
            || trim($binding_instance) !== $binding_instance
            || ! hash_equals($result_instance, $binding_instance)
            || (! is_array($actual_ninjs) && null !== $actual_ninjs)
            || (! is_array($actual_editorial) && null !== $actual_editorial)
            || ! self::semantically_equal($expected_ninjs, $actual_ninjs)
            || ! self::semantically_equal($expected_editorial_value, $actual_editorial)
        ) {
            return self::binding_error(
                'editorial_binding_mismatch',
                'The signed editorial metadata did not match this publication. Try signing again.'
            );
        }

        return $binding;
    }

    /**
     * Build a reader payload from committed generation meta only.
     *
     * @return array<string,mixed>
     */
    public static function reader_payload_for_post(int $post_id, string $block_id = ''): array
    {
        $raw_ninjs = get_post_meta($post_id, self::SIGNED_NINJS_META_KEY, true);
        $raw_policy = get_post_meta($post_id, self::SIGNED_READER_DISPLAY_META_KEY, true);
        $raw_binding = get_post_meta($post_id, self::SIGNED_BINDING_META_KEY, true);
        $committed_instance = get_post_meta($post_id, '_encypher_provenance_instance_id', true);
        if (
            ! is_string($raw_ninjs)
            || ! is_string($raw_policy)
            || ! is_string($raw_binding)
            || ! is_string($committed_instance)
            || '' === $committed_instance
        ) {
            return [];
        }
        $ninjs = null;
        $encoded_ninjs = trim($raw_ninjs);
        if ('' !== $encoded_ninjs && 'null' !== $encoded_ninjs) {
            $decoded_ninjs = json_decode($raw_ninjs, true);
            if (
                ! is_array($decoded_ninjs)
                || [] === $decoded_ninjs
                || '' === self::normalize_http_url($decoded_ninjs['uri'] ?? null)
            ) {
                return [];
            }
            $ninjs = $decoded_ninjs;
        }
        $policy = json_decode($raw_policy, true);
        $binding = json_decode($raw_binding, true);
        if (
            ! is_array($policy)
            || ! is_array($binding)
            || ! array_key_exists('schema_version', $policy)
            || ! self::has_schema_version($policy, self::READER_DISPLAY_SCHEMA_VERSION)
        ) {
            return [];
        }
        $editorial = is_array($policy['editorial_provenance'] ?? null)
            ? $policy['editorial_provenance']
            : [];
        $confirmed = self::confirmed_binding(
            [
                'instance_id' => $committed_instance,
                'editorial_binding' => $binding,
            ],
            $ninjs,
            $editorial
        );
        if ($confirmed instanceof \WP_Error) {
            return [];
        }

        $scope_data = is_array($ninjs) ? $ninjs : [];
        $scope = ['type' => 'article'];
        $fields = self::normalize_field_list($policy['fields'] ?? null, self::READER_DISPLAY_FIELDS);
        if ('' !== $block_id) {
            $block_id = self::normalize_block_id($block_id);
            if ('' === $block_id) {
                return [];
            }
            if (! is_array($ninjs)) {
                return [];
            }
            $association = self::association_for_block($ninjs, $block_id);
            if (null === $association) {
                return [];
            }
            $scope_data = $association;
            $scope = [
                'type' => 'block',
                'block_id' => $block_id,
                'name' => (string) ($association['name'] ?? ''),
            ];
            $block_policy = is_array($policy['blocks'][$block_id] ?? null)
                ? $policy['blocks'][$block_id]
                : null;
            if ('override' === ($block_policy['mode'] ?? null)) {
                $fields = self::normalize_field_list(
                    $block_policy['fields'] ?? null,
                    self::READER_DISPLAY_FIELDS
                );
            }
        }
        $summary = [];
        foreach ($fields as $field) {
            $value = array_key_exists($field, $scope_data)
                ? $scope_data[$field]
                : ($editorial[$field] ?? null);
            if (self::has_value($value)) {
                $summary[$field] = $value;
            }
        }
        return [
            'schema_version' => self::READER_DISPLAY_SCHEMA_VERSION,
            'binding_confirmed' => true,
            'scope' => $scope,
            'summary' => $summary,
            'technical' => [
                'ninjs' => $ninjs,
                'editorial_provenance' => $editorial,
            ],
        ];
    }

    public static function is_opted_in(int $post_id): bool
    {
        return ! empty(self::record_for_post($post_id)['include_in_provenance']);
    }

    /**
     * @param array<string,mixed> $effective
     * @return array<int,array<string,mixed>>
     */
    private static function build_associations(string $content, string $uri, array $effective): array
    {
        $associations = [];
        $flat_blocks = self::flatten_blocks($content);
        $block_id_counts = self::block_id_counts($flat_blocks);
        foreach ($flat_blocks as $entry) {
            $block = $entry['block'];
            $name = (string) ($block['blockName'] ?? '');
            if (! in_array($name, self::SUPPORTED_BLOCK_TYPES, true)) {
                continue;
            }
            $attrs = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
            $block_id = self::normalize_block_id($attrs['encypherBlockId'] ?? null);
            $delta = is_array($attrs['encypherEditorial'] ?? null)
                ? self::normalize_block_delta($attrs['encypherEditorial'])
                : null;
            if (
                '' === $block_id
                || 1 !== ($block_id_counts[$block_id] ?? 0)
                || ! is_array($delta)
                || ! self::is_deliberate_delta($delta)
            ) {
                continue;
            }
            $association = [
                'name' => (self::BLOCK_LABELS[$name] ?? 'Block') . ' ' . $entry['position'],
                'uri' => $uri . '#' . rawurlencode($block_id),
                'type' => self::NINJS_COMPONENT_TYPE,
                'representationType' => self::NINJS_REPRESENTATIONTYPE,
            ];
            $resolved = self::resolve_effective_block_metadata($effective, $delta);
            foreach (self::ARTICLE_FIELDS as $field) {
                if (self::has_value($resolved[$field] ?? null)) {
                    $association[$field] = $resolved[$field];
                }
            }
            $associations[] = $association;
        }
        return $associations;
    }

    /**
     * @param array<int,array{block:array<string,mixed>,position:string}> $flat
     * @return array<string,int>
     */
    private static function block_id_counts(array $flat): array
    {
        $counts = [];
        foreach ($flat as $entry) {
            $attrs = is_array($entry['block']['attrs'] ?? null) ? $entry['block']['attrs'] : [];
            $block_id = self::normalize_block_id($attrs['encypherBlockId'] ?? null);
            if ('' !== $block_id) {
                $counts[$block_id] = ($counts[$block_id] ?? 0) + 1;
            }
        }
        return $counts;
    }

    /**
     * @return array<int,array{block:array<string,mixed>,position:string}>
     */
    private static function flatten_blocks(string $content): array
    {
        if (! function_exists('parse_blocks')) {
            return [];
        }
        $blocks = parse_blocks($content);
        if (! is_array($blocks)) {
            return [];
        }
        $flat = [];
        self::walk_blocks($blocks, [], $flat);
        return $flat;
    }

    /**
     * @param array<int,mixed> $blocks
     * @param array<int,int> $parent
     * @param array<int,array{block:array<string,mixed>,position:string}> $flat
     */
    private static function walk_blocks(array $blocks, array $parent, array &$flat): void
    {
        foreach (array_values($blocks) as $index => $block) {
            if (! is_array($block)) {
                continue;
            }
            $path = array_merge($parent, [$index + 1]);
            $flat[] = [
                'block' => $block,
                'position' => implode('.', $path),
            ];
            if (is_array($block['innerBlocks'] ?? null) && [] !== $block['innerBlocks']) {
                self::walk_blocks($block['innerBlocks'], $path, $flat);
            }
        }
    }

    /** @param array<string,mixed> $delta */
    private static function is_deliberate_delta(array $delta): bool
    {
        return [] !== ($delta['overrides'] ?? [])
            || [] !== ($delta['suppress'] ?? [])
            || (
                is_array($delta['reader_display'] ?? null)
                && 'override' === ($delta['reader_display']['mode'] ?? null)
            );
    }

    /** @param array<string,mixed> $ninjs */
    private static function association_for_block(array $ninjs, string $block_id): ?array
    {
        $root_uri = self::normalize_http_url($ninjs['uri'] ?? null);
        if ('' === $root_uri) {
            return null;
        }
        $root_base = explode('#', $root_uri, 2)[0];
        $match = null;
        foreach (($ninjs['associations'] ?? []) as $association) {
            if (
                ! is_array($association)
                || self::NINJS_COMPONENT_TYPE !== ($association['type'] ?? null)
                || ! is_string($association['uri'] ?? null)
                || ! is_string($association['name'] ?? null)
                || self::normalize_text(
                    $association['name'],
                    self::MAX_ASSOCIATION_NAME_LENGTH
                ) !== $association['name']
            ) {
                continue;
            }
            $association_uri = self::normalize_http_url($association['uri']);
            if ('' === $association_uri || ! str_contains($association_uri, '#')) {
                continue;
            }
            [$association_base, $fragment] = explode('#', $association_uri, 2);
            if (
                ! hash_equals($root_base, $association_base)
                || ! hash_equals($block_id, rawurldecode($fragment))
            ) {
                continue;
            }
            if (null !== $match) {
                return null;
            }
            $match = $association;
        }
        return $match;
    }

    /** @param mixed $value */
    private static function normalize_article_field(string $field, $value)
    {
        switch ($field) {
            case 'headlines':
                return self::normalize_value_list($value, self::MAX_HEADLINES, self::MAX_HEADLINE_LENGTH);
            case 'descriptions':
                return self::normalize_value_list($value, self::MAX_DESCRIPTIONS, self::MAX_DESCRIPTION_LENGTH);
            case 'by':
                return self::normalize_text($value, self::MAX_BY_LENGTH);
            case 'language':
                return self::normalize_language($value);
            case 'slugline':
                return self::normalize_text($value, self::MAX_SLUGLINE_LENGTH);
            case 'located':
                return self::normalize_text($value, self::MAX_LOCATED_LENGTH);
            case 'subjects':
                return self::normalize_concept_list($value, self::MAX_SUBJECTS);
            case 'genres':
                return self::normalize_concept_list($value, self::MAX_GENRES);
            default:
                return null;
        }
    }

    /** @param mixed $value */
    private static function normalize_text($value, int $max_length): string
    {
        if (! is_string($value) || 1 !== preg_match('//u', $value)) {
            return '';
        }
        $text = function_exists('wp_strip_all_tags')
            ? wp_strip_all_tags($value, true)
            : (string) preg_replace('/<[^>]*>/u', '', $value);
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        return '' === $text ? '' : self::truncate($text, $max_length);
    }

    private static function truncate(string $text, int $max_length): string
    {
        return function_exists('mb_substr')
            ? mb_substr($text, 0, $max_length)
            : substr($text, 0, $max_length);
    }

    /** @return array<int,array{value:string}> */
    private static function normalize_value_list($value, int $max_items, int $max_length): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $entry) {
            if (count($out) >= $max_items) {
                break;
            }
            $raw = is_array($entry) ? ($entry['value'] ?? null) : $entry;
            $text = self::normalize_text($raw, $max_length);
            if ('' !== $text) {
                $out[] = ['value' => $text];
            }
        }
        return $out;
    }

    /** @return array<int,array<string,string>> */
    private static function normalize_concept_list($value, int $max_items): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $entry) {
            if (count($out) >= $max_items) {
                break;
            }
            $raw_name = is_array($entry) ? ($entry['name'] ?? null) : $entry;
            $name = self::normalize_text($raw_name, self::MAX_CONCEPT_NAME_LENGTH);
            if ('' === $name) {
                continue;
            }
            $concept = ['name' => $name];
            $uri = is_array($entry) ? self::normalize_http_url($entry['uri'] ?? null) : '';
            if ('' !== $uri) {
                $concept['uri'] = $uri;
            }
            $out[] = $concept;
        }
        return $out;
    }

    /** @param mixed $value */
    public static function normalize_http_url($value): string
    {
        if (! is_string($value)) {
            return '';
        }
        $url = trim($value);
        if ('' === $url || strlen($url) > self::MAX_URI_LENGTH) {
            return '';
        }
        $parse = function_exists('wp_parse_url') ? 'wp_parse_url' : 'parse_url';
        $parsed = $parse($url);
        $scheme = is_array($parsed) && is_string($parsed['scheme'] ?? null)
            ? strtolower($parsed['scheme'])
            : '';
        $host = is_array($parsed) && is_string($parsed['host'] ?? null)
            ? $parsed['host']
            : '';
        if (! in_array($scheme, ['http', 'https'], true) || '' === $host) {
            return '';
        }
        return 1 === preg_match('/[\x00-\x20\x7F<>"\']/', $url) ? '' : $url;
    }

    /** @param mixed $value */
    public static function normalize_language($value): string
    {
        if (! is_string($value)) {
            return '';
        }
        $tag = trim($value);
        if ('' === $tag || strlen($tag) > self::MAX_LANGUAGE_LENGTH) {
            return '';
        }
        $pattern = '/^[A-Za-z]{2,3}(-[A-Za-z]{3}){0,3}'
            . '(-[A-Za-z]{4})?'
            . '(-([A-Za-z]{2}|[0-9]{3}))?'
            . '(-([0-9A-Za-z]{5,8}|[0-9][0-9A-Za-z]{3}))*'
            . '(-[0-9A-WY-Za-wy-z](-[0-9A-Za-z]{2,8})+)*$/';
        return 1 === preg_match($pattern, $tag) ? $tag : '';
    }

    /** @param mixed $value */
    private static function normalize_block_id($value): string
    {
        if (! is_string($value)) {
            return '';
        }
        $id = trim($value);
        if (
            '' === $id
            || strlen($id) > self::MAX_BLOCK_ID_LENGTH
            || 1 !== preg_match('/^[A-Za-z0-9._:-]+$/', $id)
        ) {
            return '';
        }
        return $id;
    }

    /**
     * @param mixed $value
     * @param array<int,string> $allowlist
     * @return array<int,string>
     */
    private static function normalize_field_list($value, array $allowlist): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $field) {
            if (is_string($field) && in_array($field, $allowlist, true) && ! in_array($field, $out, true)) {
                $out[] = $field;
            }
        }
        return $out;
    }

    /**
     * Compare JSON-shaped values without treating object key order as meaning.
     *
     * @param mixed $left
     * @param mixed $right
     */
    private static function semantically_equal($left, $right): bool
    {
        if (! is_array($left) || ! is_array($right)) {
            return $left === $right;
        }
        $left_is_list = self::is_list($left);
        if ($left_is_list !== self::is_list($right) || count($left) !== count($right)) {
            return false;
        }
        if ($left_is_list) {
            foreach ($left as $index => $value) {
                if (! self::semantically_equal($value, $right[$index])) {
                    return false;
                }
            }
            return true;
        }
        $left_keys = array_keys($left);
        $right_keys = array_keys($right);
        sort($left_keys, SORT_STRING);
        sort($right_keys, SORT_STRING);
        if ($left_keys !== $right_keys) {
            return false;
        }
        foreach ($left_keys as $key) {
            if (! self::semantically_equal($left[$key], $right[$key])) {
                return false;
            }
        }
        return true;
    }

    /** @param array<mixed> $value */
    private static function is_list(array $value): bool
    {
        $expected = 0;
        foreach ($value as $key => $_item) {
            if ($key !== $expected) {
                return false;
            }
            ++$expected;
        }
        return true;
    }

    private static function binding_error(string $code, string $message): \WP_Error
    {
        $localized = $message;
        if (function_exists('__')) {
            $localized = 'editorial_binding_missing' === $code
                ? __('The signing service did not confirm that the requested editorial metadata was signed. Try signing again.', 'encypher-provenance')
                : __('The signed editorial metadata did not match this publication. Try signing again.', 'encypher-provenance');
        }
        return new \WP_Error($code, $localized, ['status' => 502]);
    }

    /** @param array<string,mixed> $record */
    private static function has_schema_version(array $record, int $expected): bool
    {
        $version = $record['schema_version'] ?? $expected;
        return (is_int($version) || (is_string($version) && ctype_digit($version)))
            && (int) $version === $expected;
    }

    /** @param mixed $value */
    private static function has_value($value): bool
    {
        return is_array($value) ? [] !== $value : is_string($value) && '' !== $value;
    }

    private static function encode_json($value): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $encoded = function_exists('wp_json_encode')
            ? wp_json_encode($value, $flags)
            // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- standalone test fallback.
            : json_encode($value, $flags);
        return is_string($encoded) ? $encoded : '';
    }
}

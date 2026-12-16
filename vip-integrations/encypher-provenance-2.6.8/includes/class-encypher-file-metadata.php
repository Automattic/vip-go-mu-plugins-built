<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-encypher-capabilities.php';

/**
 * A media file's own IPTC metadata on each signing path (PRD_IPTC_Media_Metadata W).
 *
 * Two paths, two honest origins:
 *
 * - Byte upload (/sign/media with the file, or an inline /sign/rich child):
 *   the plugin sends include_file_metadata and the server reads the XMP from
 *   the exact bytes it signs. Those fields are signed as file_extracted.
 * - Prepared/hash signing: the file never leaves the site, so the server
 *   cannot read it. The plugin reports what WordPress read from the file when
 *   it was uploaded (the attachment's image_meta, which WordPress takes from
 *   the file's IPTC and EXIF), and the server signs those fields as
 *   client_reported_file_metadata, never as file_extracted.
 *
 * An editor's own caption, when it differs from the file's, is the one
 * override: it is sent as the publisher's own statement (caller_asserted) and
 * replaces the file's caption whole. An inline image inside a rich article has
 * no such channel on the server, so there the file's caption is signed and the
 * edited one is not.
 *
 * Nothing is sent unless the site keeps the choice on (default) AND the
 * server projects the file_metadata capability, which follows the CAWG
 * metadata entitlement. Without it the signing API would refuse the request.
 */
final class FileMetadata
{
    /** Version of the image_meta-to-IPTC mapping below. Part of the reuse identity. */
    public const MAPPING_VERSION = 'wordpress-image-meta/1';
    /** Site setting: sign each file's own caption, credit, copyright and keywords. Default on. */
    public const SETTING = 'sign_file_metadata';

    private const DC = 'http://purl.org/dc/elements/1.1/';
    private const PHOTOSHOP = 'http://ns.adobe.com/photoshop/1.0/';
    private const MAX_VALUE_CHARS = 2000;
    private const MAX_KEYWORDS = 100;

    /** Whether the site chose to sign media files' own metadata. An unsaved choice is on. */
    public static function selected(array $settings): bool
    {
        return ! array_key_exists(self::SETTING, $settings) || ! empty($settings[self::SETTING]);
    }

    /** Whether the organization that signs is entitled, per the server projection. */
    public static function entitled(array $settings): bool
    {
        $selected = is_array($settings['_selected_identity_profile'] ?? null) ? $settings['_selected_identity_profile'] : [];
        $organization_id = trim((string) ($selected['organization_id'] ?? ''));
        $principal_id = trim((string) ($settings['organization_id'] ?? ''));
        if ('' !== $organization_id && $organization_id !== $principal_id) {
            return Capabilities::allows_for_organization($organization_id, Capabilities::FILE_METADATA);
        }
        return Capabilities::allows(Capabilities::FILE_METADATA);
    }

    public static function enabled(array $settings): bool
    {
        return self::selected($settings) && self::entitled($settings);
    }

    /**
     * The file-metadata part of one attachment's media context.
     *
     * @return array{include:bool,mapping_version?:string,client_reported?:array<string,mixed>|null,overrides?:array<string,mixed>|null}
     */
    public static function context(int $attachment_id, array $settings): array
    {
        if ($attachment_id <= 0 || ! self::enabled($settings)) {
            return ['include' => false];
        }
        $image_meta = self::image_meta($attachment_id);
        $edited_caption = function_exists('get_post_field')
            ? (string) get_post_field('post_excerpt', $attachment_id, 'raw')
            : '';
        return [
            'include' => true,
            'mapping_version' => self::MAPPING_VERSION,
            'client_reported' => self::from_image_meta($image_meta),
            'overrides' => self::caption_override($edited_caption, $image_meta),
        ];
    }

    /**
     * What a reuse decision must compare: nothing when the site sends no file
     * metadata, so every signature made before this feature keeps its identity.
     *
     * @param array<string,mixed> $context
     * @return array<string,string>
     */
    public static function identity(array $context): array
    {
        if (empty($context['include'])) {
            return [];
        }
        return [
            'mapping_version' => (string) ($context['mapping_version'] ?? self::MAPPING_VERSION),
            'client_reported_sha256' => self::document_digest($context['client_reported'] ?? null),
            'overrides_sha256' => self::document_digest($context['overrides'] ?? null),
        ];
    }

    /**
     * WordPress image_meta as an IPTC JSON-LD document, or null when it says nothing.
     *
     * WordPress fills image_meta from the file at upload: caption from IPTC
     * Caption/Abstract (or EXIF ImageDescription), credit from IPTC Credit
     * (or By-line, or EXIF Artist), copyright from IPTC Copyright Notice (or
     * EXIF Copyright), keywords from IPTC Keywords. Its title merges IPTC
     * Headline and Object Name, which IPTC maps to two different properties,
     * so it is not reported.
     *
     * @param array<string,mixed> $image_meta
     * @return array<string,mixed>|null
     */
    public static function from_image_meta(array $image_meta): ?array
    {
        $document = [];
        $caption = self::clean($image_meta['caption'] ?? '');
        if ('' !== $caption) {
            $document['dc:description'] = [['@value' => $caption, '@language' => 'x-default']];
        }
        $copyright = self::clean($image_meta['copyright'] ?? '');
        if ('' !== $copyright) {
            $document['dc:rights'] = [['@value' => $copyright, '@language' => 'x-default']];
        }
        $credit = self::clean($image_meta['credit'] ?? '');
        if ('' !== $credit) {
            $document['photoshop:Credit'] = $credit;
        }
        $keywords = [];
        foreach ((array) ($image_meta['keywords'] ?? []) as $keyword) {
            $keyword = self::clean($keyword);
            if ('' !== $keyword && ! in_array($keyword, $keywords, true)) {
                $keywords[] = $keyword;
            }
        }
        if ([] !== $keywords) {
            $document['dc:subject'] = array_slice($keywords, 0, self::MAX_KEYWORDS);
        }
        if ([] === $document) {
            return null;
        }
        $context = ['dc' => self::DC];
        if (isset($document['photoshop:Credit'])) {
            $context['photoshop'] = self::PHOTOSHOP;
        }
        ksort($document);
        return ['@context' => $context] + $document;
    }

    /**
     * The editor's caption as the publisher's own dc:description, when it is
     * not simply the caption WordPress copied from the file.
     *
     * @param array<string,mixed> $image_meta
     * @return array<string,mixed>|null
     */
    public static function caption_override(string $edited_caption, array $image_meta): ?array
    {
        $edited = self::clean($edited_caption);
        if ('' === $edited || $edited === self::clean($image_meta['caption'] ?? '')) {
            return null;
        }
        return [
            '@context' => ['dc' => self::DC],
            'dc:description' => [['@value' => $edited, '@language' => 'x-default']],
        ];
    }

    /** @return array<string,mixed> */
    private static function image_meta(int $attachment_id): array
    {
        $metadata = function_exists('wp_get_attachment_metadata') ? wp_get_attachment_metadata($attachment_id) : false;
        return is_array($metadata) && is_array($metadata['image_meta'] ?? null) ? $metadata['image_meta'] : [];
    }

    private static function clean($value): string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return '';
        }
        // phpcs:ignore WordPressVIPMinimum.Functions.StripTags.StripTagsOneParameter -- standalone test fallback; WordPress runtime always provides wp_strip_all_tags().
        $text = function_exists('wp_strip_all_tags') ? wp_strip_all_tags((string) $value) : strip_tags((string) $value);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        return function_exists('mb_substr') ? mb_substr($text, 0, self::MAX_VALUE_CHARS) : substr($text, 0, self::MAX_VALUE_CHARS);
    }

    private static function document_digest($document): string
    {
        if (! is_array($document)) {
            return '';
        }
        $encoded = function_exists('wp_json_encode') ? wp_json_encode($document) : json_encode($document); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- standalone test fallback; WordPress always provides wp_json_encode().
        return hash('sha256', (string) $encoded);
    }
}

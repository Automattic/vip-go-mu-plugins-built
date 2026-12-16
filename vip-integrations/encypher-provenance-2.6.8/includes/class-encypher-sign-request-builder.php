<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-encypher-editorial-provenance.php';
require_once __DIR__ . '/class-encypher-capabilities.php';
require_once __DIR__ . '/class-encypher-watermark.php';
require_once __DIR__ . '/class-encypher-account-projection.php';
require_once __DIR__ . '/class-encypher-file-metadata.php';

class SignRequestBuilder
{
    private const OPTION_KEY = 'encypher_provenance_settings';

    private const VALID_DOCUMENT_TYPES = ['article', 'legal_brief', 'contract', 'ai_output'];
    private const VALID_SEGMENTATION_LEVELS = ['document', 'sentence', 'paragraph', 'section', 'word'];
    private const VALID_EMBEDDING_STRATEGIES = ['single_point', 'distributed', 'distributed_redundant'];
    private const VALID_MANIFEST_MODES = ['full', 'micro'];
    private const VALID_MERKLE_SEGMENTATION_LEVELS = ['sentence', 'paragraph', 'section'];
    private const VALID_EMBEDDING_FORMATS = ['plain', 'html', 'markdown', 'json'];
    private const VALID_EMBEDDING_METHODS = ['invisible', 'data-attribute', 'span', 'comment'];
    private const VALID_DISTRIBUTION_TARGETS = ['whitespace', 'punctuation', 'all_chars'];

    private const IPTC_AI_SOURCE = 'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia';
    private const IPTC_HUMAN_DIGITAL_SOURCE = 'http://cv.iptc.org/newscodes/digitalsourcetype/digitalCreation';
    private const EDITORIAL_DIGITAL_SOURCE_TYPES = [
        'human_created' => 'http://cv.iptc.org/newscodes/digitalsourcetype/digitalCreation',
        'generative_ai_edited' => 'http://cv.iptc.org/newscodes/digitalsourcetype/compositeWithTrainedAlgorithmicMedia',
        'generative_ai_created' => 'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia',
    ];

    public static function get_settings(): array
    {
        $settings = get_option(self::OPTION_KEY, []);
        return is_array($settings) ? $settings : [];
    }

    /**
     * Build the server-owned WordPress identity carried by every sign request.
     *
     * The authenticated organization scopes the logical asset on the backend;
     * the persistent installation id and native post id distinguish assets
     * within that organization. Each durable generation receives an immutable
     * document id, while the operation key remains the generation token itself.
     *
     * @return array{logical_asset_id:string,document_id:string,operation_key:string,metadata:array<string,mixed>}
     */
    public static function build_wordpress_inventory_contract(
        array $settings,
        int $post_id,
        string $generation,
        array $metadata = []
    ): array {
        $install_id = trim((string) ($settings['install_id'] ?? ''));
        $generation = trim($generation);
        if ('' === $install_id || $post_id <= 0 || '' === $generation || strlen($generation) > 128) {
            throw new \InvalidArgumentException('WordPress signing requires a persistent install id, post id, and bounded generation token.');
        }

        $logical_asset_id = sprintf('wordpress:%s:post:%d', $install_id, $post_id);
        $document_id = 'wpg_' . substr(hash('sha256', $logical_asset_id . "\0" . $generation), 0, 60);

        // Reserved provenance keys always win over editor/caller metadata.
        $metadata['source'] = 'wordpress';
        $metadata['wordpress_install_id'] = substr($install_id, 0, 128);
        $metadata['wordpress_post_id'] = $post_id;

        return [
            'logical_asset_id' => $logical_asset_id,
            'document_id' => $document_id,
            'operation_key' => $generation,
            'metadata' => $metadata,
        ];
    }

    public static function build_text_sign_payload(
        string $text,
        array $context = [],
        ?array $settings = null
    ): array {
        if ($settings === null) {
            $settings = self::get_settings();
        }

        $options = self::build_options($settings, $context);
        // An article longer than the pointer limit is signed per sentence with
        // micro manifests rather than with one manifest at the end of the
        // article, so a quotation from a long article still carries something
        // a reader can verify. The server decides whether it can honour this
        // and discloses what it applied; over its own supported bound it uses
        // the whole-document carrier and says so.
        //
        // Only the single-text route resolves it. The rich and batch routes do
        // not, and sending it there would advertise a substitution that never
        // happens, or be refused outright.
        $options['long_form_carrier'] = 'micro';

        $payload = [
            'text' => $text,
            'options' => $options,
        ];

        if (!empty($context['document_id'])) {
            $payload['document_id'] = $context['document_id'];
        }
        if (!empty($context['document_title'])) {
            $payload['document_title'] = $context['document_title'];
        }
        if (!empty($context['work_id'])) {
            $payload['work_id'] = $context['work_id'];
        }
        if (!empty($context['document_url'])) {
            $payload['document_url'] = $context['document_url'];
        }
        if (!empty($context['metadata'])) {
            $payload['metadata'] = $context['metadata'];
        }

        // publisher_org_id (strategic_partner proxy signing)
        if (!empty($context['publisher_org_id'])) {
            $payload['publisher_org_id'] = $context['publisher_org_id'];
        } elseif (!empty($settings['publisher_org_id'])) {
            $payload['publisher_org_id'] = $settings['publisher_org_id'];
        }

        return $payload;
    }

    public static function build_batch_sign_payload(
        array $documents,
        ?array $settings = null
    ): array {
        if ($settings === null) {
            $settings = self::get_settings();
        }

        $batch_limit = Capabilities::allows(Capabilities::BULK_OPERATIONS) ? 100 : 10;

        $docs = array_slice($documents, 0, $batch_limit);
        $formatted = [];
        foreach ($docs as $doc) {
            $entry = ['text' => $doc['text']];
            if (!empty($doc['document_id'])) {
                $entry['document_id'] = $doc['document_id'];
            }
            if (!empty($doc['document_title'])) {
                $entry['document_title'] = $doc['document_title'];
            }
            if (!empty($doc['document_url'])) {
                $entry['document_url'] = $doc['document_url'];
            }
            if (!empty($doc['metadata'])) {
                $entry['metadata'] = $doc['metadata'];
            }
            $formatted[] = $entry;
        }

        $options = self::build_options($settings, []);

        return [
            'documents' => $formatted,
            'options' => $options,
        ];
    }

    public static function build_media_sign_payload(
        string $file_path,
        array $context = [],
        ?array $settings = null
    ): array {
        if ($settings === null) {
            $settings = self::get_settings();
        }

        $media_type = self::standalone_media_type($file_path, $context);

        $payload = [
            'file_path' => $file_path,
            'action' => 'c2pa.opened',
        ];
        if (! empty($context['digital_source_type'])) {
            $payload['digital_source_type'] = (string) $context['digital_source_type'];
        } elseif (! empty($settings['digital_source_type'])) {
            $payload['digital_source_type'] = (string) $settings['digital_source_type'];
        } else {
            $payload['digital_source_type'] = self::IPTC_HUMAN_DIGITAL_SOURCE;
        }

        if (!empty($context['title'])) {
            $payload['title'] = $context['title'];
        }
        if (!empty($context['original_url'])) {
            $payload['original_url'] = $context['original_url'];
        }

        if (!empty($context['asset_id'])) {
            $payload['asset_id'] = (string) $context['asset_id'];
        }
        if (!empty($context['source'])) {
            $payload['source'] = (string) $context['source'];
        }
        if (!empty($context['source_metadata']) && is_array($context['source_metadata'])) {
            $payload['source_metadata'] = $context['source_metadata'];
        }
        if (! empty($context['publisher_org_id'])) {
            $payload['publisher_org_id'] = (string) $context['publisher_org_id'];
        }

        $watermark_fields = [
            'image' => 'enable_image_watermark',
            'audio' => 'enable_audio_watermark',
            'video' => 'enable_video_watermark',
        ];
        if (
            isset($watermark_fields[$media_type], Watermark::CAPABILITIES[$media_type])
            && Capabilities::allows(Watermark::CAPABILITIES[$media_type])
        ) {
            $payload[$watermark_fields[$media_type]] = Watermark::applies($media_type, $settings);
        }

        // Standalone media has no JSON options object. Asset-level rights are
        // standard signing inputs in the backend contract; they are distinct
        // from paid text segment_rights. Keep the three inputs separate: a
        // selected dashboard schema, deliberate custom fields, or, when
        // neither is present, the organization default from the dashboard.
        // A custom selection that yields no field is no selection: the
        // override flag alone never turns the organization default off.
        $preserve_source_rights = ! empty($context['preserve_source_rights']);
        $has_schema = ! $preserve_source_rights
            && ! empty($context['rights_template_id']);
        $has_custom_rights = ! $preserve_source_rights && self::has_meaningful_custom_rights($context);
        $payload['use_rights_profile'] = ! $preserve_source_rights
            && ! $has_schema
            && ! $has_custom_rights;
        if ($has_schema) {
            $payload['rights_template_id'] = (string) $context['rights_template_id'];
        } elseif ($has_custom_rights) {
            if (! empty($context['rights']) && is_array($context['rights'])) {
                $payload['rights'] = $context['rights'];
            }
            if (! empty($context['license_type'])) {
                $payload['license_type'] = (string) $context['license_type'];
            }
            if (! empty($context['license_url'])) {
                $payload['license_url'] = (string) $context['license_url'];
            }
        }
        if (!empty($context['preserve_source_rights'])) {
            $payload['preserve_source_rights'] = true;
        }
        if (! empty($context['ingredients']) && is_array($context['ingredients'])) {
            $payload['ingredients'] = $context['ingredients'];
        }

        // PRD_IPTC_Media_Metadata W. The context carries the attachment's
        // file-metadata choice (FileMetadata::context). The byte upload sends
        // include_file_metadata, so the server reads the file itself; the
        // prepared path instead forwards client_reported_file_metadata (see
        // Rest::prepared_request_payload) and never the flag. An editor's
        // caption override travels as the publisher's own metadata document.
        $file_metadata = is_array($context['file_metadata'] ?? null) ? $context['file_metadata'] : [];
        if (! empty($file_metadata['include'])) {
            $payload['include_file_metadata'] = true;
            if (is_array($file_metadata['client_reported'] ?? null)) {
                $payload['client_reported_file_metadata'] = $file_metadata['client_reported'];
            }
            if (is_array($file_metadata['overrides'] ?? null)) {
                $payload['cawg_assertions'] = [
                    ['kind' => 'metadata', 'payload' => ['data' => $file_metadata['overrides']]],
                ];
            }
        }
        return $payload;
    }

    /**
     * Maximum total raw media size (before base64 encoding) for a /sign/rich request.
     */
    private const MAX_RICH_PAYLOAD_BYTES = 52_428_800; // 50 MB

    /**
     * Build a payload for POST /sign/rich (composite document signing).
     *
     * @param string $text        Post content (text/HTML).
     * @param array  $media_items Array of media descriptors from MediaBlockExtractor.
     * @param array  $context     Document context (document_id, document_title, etc.).
     * @param ?array $settings    Plugin settings (null = read from DB).
     *
     * @return array|\WP_Error JSON payload, or a local build failure before
     *                         any signing request is sent.
     */
    public static function build_rich_sign_payload(
        string $text,
        array $media_items,
        array $context = [],
        ?array $settings = null
    ): array|\WP_Error {
        if ($settings === null) {
            $settings = self::get_settings();
        }

        $base_options = self::build_options($settings, $context);
        $rich_options = self::build_rich_options($base_options, $settings);
        $watermark_continuity = ! empty($settings['_watermark_continuity_parent']);
        if (($rich_options['action'] ?? '') === 'c2pa.created') {
            $rich_options['action'] = 'c2pa.opened';
        }

        $content_format = 'html';
        if (isset($context['content_format']) && in_array($context['content_format'], ['html', 'markdown', 'plain'], true)) {
            $content_format = $context['content_format'];
        }

        $payload = [
            'content'        => $text,
            'content_format' => $content_format,
            'options'        => $rich_options,
        ];
        if (!empty($context['document_id'])) {
            $payload['document_id'] = $context['document_id'];
        }
        if (!empty($context['work_id'])) {
            $payload['work_id'] = $context['work_id'];
        }
        if (!empty($context['document_title'])) {
            $payload['document_title'] = $context['document_title'];
        }
        if (!empty($context['document_url'])) {
            $payload['document_url'] = $context['document_url'];
        }
        if (!empty($context['metadata'])) {
            $payload['metadata'] = $context['metadata'];
        }
        if (!empty($context['publisher_org_id'])) {
            $payload['publisher_org_id'] = $context['publisher_org_id'];
        } elseif (!empty($settings['publisher_org_id'])) {
            $payload['publisher_org_id'] = $settings['publisher_org_id'];
        }

        $images = [];
        $audios = [];
        $videos = [];
        $total_bytes = 0;
        foreach ($media_items as $item) {
            $prepared_evidence_id = isset($item['prepared_evidence_id'])
                && is_string($item['prepared_evidence_id'])
                ? trim($item['prepared_evidence_id'])
                : '';
            $prepared = '' !== $prepared_evidence_id;
            if ($watermark_continuity && ! $prepared) {
                return new \WP_Error(
                    'rich_media_standalone_evidence_required',
                    __('Every rich media child must complete standalone signing before the parent can be signed.', 'encypher-provenance'),
                    ['status' => 422]
                );
            }
            $entry = [
                'filename'  => $item['filename'],
                'mime_type' => $item['mime_type'],
                'position'  => $item['position'],
            ];

            if ($prepared) {
                if (! array_key_exists('digital_source_type', $item)) {
                    return new \WP_Error(
                        'prepared_media_digital_source_type_required',
                        __('Prepared rich media requires its exact canonical digital source type, including explicit null.', 'encypher-provenance'),
                        ['status' => 422]
                    );
                }
                $digital_source_type = $item['digital_source_type'];
                if (
                    null !== $digital_source_type
                    && (
                        ! is_string($digital_source_type)
                        || '' === $digital_source_type
                        || trim($digital_source_type) !== $digital_source_type
                        || 1 !== preg_match(
                            '/\Ahttp:\/\/cv\.iptc\.org\/newscodes\/digitalsourcetype\/[A-Za-z][A-Za-z0-9]*\z/D',
                            $digital_source_type
                        )
                    )
                ) {
                    return new \WP_Error(
                        'prepared_media_digital_source_type_required',
                        __('Prepared rich media requires its exact canonical digital source type, including explicit null.', 'encypher-provenance'),
                        ['status' => 422]
                    );
                }
                $entry['prepared_evidence_id'] = $prepared_evidence_id;
                $entry['digital_source_type'] = $digital_source_type;
            } else {
                $file_size = (int) ($item['file_size'] ?? 0);
                if ($file_size < 0 || $total_bytes + $file_size > self::MAX_RICH_PAYLOAD_BYTES) {
                    return new \WP_Error(
                        'rich_media_payload_too_large',
                        __('Rich media exceeds the 50 MB signing payload limit.', 'encypher-provenance'),
                        ['status' => 413]
                    );
                }
                $file_data = array_key_exists('_encypher_original_bytes', $item)
                    ? $item['_encypher_original_bytes']
                    // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown, WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Forbidden -- file_path is the extractor's get_attached_file() path (local disk, or the VIP Files stream wrapper, which reads over the network), never request input or a URL; the read is capped at the remaining payload budget plus one byte. A failed read returns the fixed rich_media_read_failed error below; @ keeps the stream warning, which names the storage path, out of the response.
                    : @file_get_contents(
                        (string) ($item['file_path'] ?? ''),
                        false,
                        null,
                        0,
                        self::MAX_RICH_PAYLOAD_BYTES - $total_bytes + 1
                    );
                if (! is_string($file_data)) {
                    return new \WP_Error(
                        'rich_media_read_failed',
                        __('A rich media attachment could not be read before signing.', 'encypher-provenance'),
                        ['status' => 422]
                    );
                }
                if (strlen($file_data) !== $file_size) {
                    $file_size = strlen($file_data);
                    if ($total_bytes + $file_size > self::MAX_RICH_PAYLOAD_BYTES) {
                        return new \WP_Error(
                            'rich_media_payload_too_large',
                            __('Rich media exceeds the 50 MB signing payload limit.', 'encypher-provenance'),
                            ['status' => 413]
                        );
                    }
                }
                $entry['data'] = base64_encode($file_data);
                $total_bytes += $file_size;
                // An inline child's own XMP is read by the server from these
                // bytes. Rich children carry no caller metadata into their
                // manifest, so an edited caption is not signed here.
                if (FileMetadata::enabled($settings)) {
                    $entry['include_file_metadata'] = true;
                }
            }

            if (!empty($item['source_block'])) {
                $entry['source_block'] = $item['source_block'];
            }
            if (!empty($item['role'])) {
                $entry['role'] = (string) $item['role'];
            }
            if (isset($item['metadata']) && is_array($item['metadata']) && ! empty($item['metadata'])) {
                $entry['metadata'] = $item['metadata'];
            }
            if (! $prepared) {
                if (!empty($item['preserve_source_rights'])) {
                    $entry['preserve_source_rights'] = true;
                } else {
                    // Per-asset declarations are accepted for every account.
                    // Only text segment_rights use the paid capability below.
                    if (!empty($item['rights'])) {
                        $entry['rights'] = $item['rights'];
                    }
                    if (!empty($item['rights_template_id'])) {
                        $entry['rights_template_id'] = (string) $item['rights_template_id'];
                    }
                }
                if (!empty($item['has_existing_c2pa'])) {
                    $entry['has_existing_c2pa'] = true;
                }
            }

            switch ($item['media_type']) {
                case 'image':
                    if (!empty($item['alt_text'])) {
                        $entry['alt_text'] = $item['alt_text'];
                    }
                    $images[] = $entry;
                    break;
                case 'audio':
                    $audios[] = $entry;
                    break;
                case 'video':
                    $videos[] = $entry;
                    break;
            }
        }

        if (!empty($images)) {
            $payload['images'] = $images;
        }
        if (!empty($audios)) {
            $payload['audios'] = $audios;
        }
        if (!empty($videos)) {
            $payload['videos'] = $videos;
        }

        return $payload;
    }

    /**
     * Build the RichSignOptions sub-object from base text options + rich-specific settings.
     */
    private static function build_rich_options(array $base_options, array $settings): array
    {
        $rich = [
            'segmentation_level'    => $base_options['segmentation_level'] ?? 'sentence',
            // Keep the immutable C2PA manifest server-side and return only
            // sentence leaf pointers in the rendered text. Interleaving the
            // document wrapper with those pointers prevents a copied sentence
            // from carrying one resolvable pointer window.
            'manifest_mode'         => $base_options['manifest_mode'] ?? 'micro',
            'embed_c2pa'            => !empty($base_options['embed_c2pa']),
            'fragment_pointers_only'=> !empty($base_options['fragment_pointers_only']),
            'legacy_safe'           => !empty($base_options['legacy_safe']),
            'action'                => $base_options['action'] ?? 'c2pa.created',
            'document_type'         => $base_options['document_type'] ?? 'article',
            'use_rights_profile'    => (bool) ($base_options['use_rights_profile'] ?? false),
            'index_for_attribution' => $base_options['index_for_attribution'] ?? true,
            // WordPress signs the final visible text after the_content filters.
            // Dual leaf pointers make each rendered sentence independently
            // verifiable when readers select or copy a fragment.
            'fragment_pointers'      => !empty($base_options['fragment_pointers']),
            'generation_pointer'     => !array_key_exists('generation_pointer', $settings)
                || (bool) $settings['generation_pointer'],
        ];

        // Provenance chain: forward the prior instance id so a c2pa.edited
        // rich re-sign produces the same created -> edited ingredient chain
        // as the text-only /sign path.
        if (!empty($base_options['previous_instance_id'])) {
            $rich['previous_instance_id'] = $base_options['previous_instance_id'];
        }
        if (!empty($base_options['previous_signed_content'])) {
            $rich['previous_signed_content'] = $base_options['previous_signed_content'];
        }
        if (!empty($base_options['editorial_provenance'])) {
            $rich['editorial_provenance'] = $base_options['editorial_provenance'];
        }
        if (!empty($base_options['article_metadata'])) {
            $rich['article_metadata'] = $base_options['article_metadata'];
        }

        // AI-content labeling: the IPTC digital source type survives the
        // rich path when the base options carry one.
        if (!empty($base_options['digital_source_type'])) {
            $rich['digital_source_type'] = $base_options['digital_source_type'];
        }

        if (! empty($settings['_watermark_continuity_parent'])) {
            $rich['watermark_continuity'] = true;
            $rich['enable_trustmark'] = false;
            $rich['enable_audio_watermark'] = false;
            $rich['enable_video_watermark'] = false;
        } else {
            if (Capabilities::allows(Capabilities::TRUSTMARK_WATERMARK)) {
                $rich['enable_trustmark'] = Watermark::applies('image', $settings);
            }
            if (Capabilities::allows(Capabilities::AUDIO_WATERMARK)) {
                $rich['enable_audio_watermark'] = Watermark::applies('audio', $settings);
            }
            if (Capabilities::allows(Capabilities::VIDEO_WATERMARK)) {
                $rich['enable_video_watermark'] = Watermark::applies('video', $settings);
            }
        }
        $quality = isset($settings['image_quality']) ? (int) $settings['image_quality'] : 95;
        $rich['image_quality'] = ($quality >= 1 && $quality <= 100) ? $quality : 95;
        if (!empty($base_options['rights_template_id'])) {
            $rich['rights_template_id'] = $base_options['rights_template_id'];
        }
        if (!empty($base_options['rights'])) {
            $rich['rights'] = $base_options['rights'];
        }
        if (!empty($base_options['license'])) {
            $rich['license'] = $base_options['license'];
        }
        if (
            !empty($base_options['segment_rights'])
            && Capabilities::allows(Capabilities::SEGMENT_RIGHTS)
        ) {
            $rich['segment_rights'] = $base_options['segment_rights'];
        }

        return $rich;
    }

    /**
     * Standalone media has no options object. Runtime callers pass the
     * canonical type; the extension fallback keeps the public builder useful
     * to integrations that construct a request directly.
     *
     * @param array<string,mixed> $context
     */
    private static function standalone_media_type(string $file_path, array $context): string
    {
        $declared = strtolower((string) ($context['media_type'] ?? ''));
        if (isset(Watermark::CAPABILITIES[$declared])) {
            return $declared;
        }

        $extension = strtolower((string) pathinfo($file_path, PATHINFO_EXTENSION));
        if (in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'tif', 'tiff', 'avif', 'heic', 'heif'], true)) {
            return 'image';
        }
        if (in_array($extension, ['mp3', 'wav', 'm4a'], true)) {
            return 'audio';
        }
        if (in_array($extension, ['mp4', 'mov'], true)) {
            return 'video';
        }
        return '';
    }

    private static function build_options(array $settings, array $context): array
    {
        $advanced_signing = Capabilities::allows(Capabilities::ADVANCED_SIGNING);
        $is_ai_content = !empty($context['is_ai_content']);

        $options = [];

        // document_type
        if ($is_ai_content) {
            $options['document_type'] = 'ai_output';
        } else {
            $doc_type = $context['document_type'] ?? $settings['document_type'] ?? 'article';
            if (in_array($doc_type, self::VALID_DOCUMENT_TYPES, true)) {
                $options['document_type'] = $doc_type;
            } else {
                $options['document_type'] = 'article';
            }
        }

        // claim_generator
        $options['claim_generator'] = $context['claim_generator']
            ?? 'WordPress/Encypher Plugin v' . (defined('ENCYPHER_PROVENANCE_VERSION') ? ENCYPHER_PROVENANCE_VERSION : '0.0.0');

        // action (c2pa.created or c2pa.edited)
        $options['action'] = $context['action'] ?? 'c2pa.created';

        // previous_instance_id for edit provenance chain
        if (!empty($context['previous_instance_id'])) {
            $options['previous_instance_id'] = $context['previous_instance_id'];
        }
        if (!empty($context['previous_signed_content'])) {
            $options['previous_signed_content'] = $context['previous_signed_content'];
        }
        $editorial = [];
        if (!empty($context['editorial_provenance']) && is_array($context['editorial_provenance'])) {
            $editorial = EditorialProvenance::sanitize_api_object($context['editorial_provenance']);
            if (!empty($editorial)) {
                $options['editorial_provenance'] = $editorial;
            }
        }
        if (!empty($context['article_metadata']) && is_array($context['article_metadata'])) {
            $options['article_metadata'] = $context['article_metadata'];
        }

        // The established AI integration remains authoritative. Otherwise an
        // included post declaration precedes the site and human defaults so
        // ninjs and c2pa.actions describe the same content origin.
        $editorial_source_type = is_string($editorial['digital_source_type'] ?? null)
            ? $editorial['digital_source_type']
            : '';
        if ($is_ai_content) {
            $options['digital_source_type'] = self::IPTC_AI_SOURCE;
        } elseif (isset(self::EDITORIAL_DIGITAL_SOURCE_TYPES[$editorial_source_type])) {
            $options['digital_source_type'] = self::EDITORIAL_DIGITAL_SOURCE_TYPES[$editorial_source_type];
        } elseif (!empty($settings['digital_source_type'])) {
            $options['digital_source_type'] = $settings['digital_source_type'];
        } elseif ('c2pa.created' === $options['action']) {
            $options['digital_source_type'] = self::IPTC_HUMAN_DIGITAL_SOURCE;
        }

        // Edited content uses the non-fragment path so the exact prior signed
        // content can become its parentOf ingredient. Fresh publications keep
        // the independently verifiable leaf pointers.
        //
        // D12: a site that signs under its own verified organization name
        // carries a CAWG identity assertion, which the signing API refuses
        // alongside fragment pointers. Defaulting pointers on would silently
        // drop the verified name, so the default flips off for those sites. A
        // publisher who sets the control explicitly still gets what they set.
        $has_edit_parent = 'c2pa.edited' === $options['action']
            && !empty($options['previous_instance_id']);
        $fragment_pointers_default = ! self::signs_with_verified_organization();
        $fragment_pointers_enabled = $advanced_signing
            && ! $has_edit_parent
            && (array_key_exists('fragment_pointers', $settings)
                ? (bool) $settings['fragment_pointers']
                : $fragment_pointers_default);

        // Pointer-only output preserves one independently verifiable pointer
        // window per sentence. Its signed C2PA manifest remains server-side.
        if ($fragment_pointers_enabled) {
            $options['segmentation_level'] = 'document';
        } else {
            $seg_level = $settings['segmentation_level'] ?? 'sentence';
            if (!in_array($seg_level, self::VALID_SEGMENTATION_LEVELS, true)) {
                $seg_level = 'sentence';
            }
            if ($seg_level === 'word' && !$advanced_signing) {
                $seg_level = 'sentence';
            }
            $options['segmentation_level'] = $seg_level;
        }

        // segmentation_levels (multi-level Merkle: build multiple trees in one pass)
        if (!empty($context['segmentation_levels']) && is_array($context['segmentation_levels'])) {
            $valid_levels = array_filter($context['segmentation_levels'], function ($l) {
                return in_array($l, self::VALID_MERKLE_SEGMENTATION_LEVELS, true);
            });
            if (!empty($valid_levels)) {
                $options['segmentation_levels'] = array_values($valid_levels);
            }
        } elseif (!empty($settings['segmentation_levels']) && is_array($settings['segmentation_levels'])) {
            $valid_levels = array_filter($settings['segmentation_levels'], function ($l) {
                return in_array($l, self::VALID_MERKLE_SEGMENTATION_LEVELS, true);
            });
            if (!empty($valid_levels)) {
                $options['segmentation_levels'] = array_values($valid_levels);
            }
        }

        // manifest_mode
        $manifest_mode = $settings['manifest_mode'] ?? 'micro';
        if (in_array($manifest_mode, self::VALID_MANIFEST_MODES, true)) {
            $options['manifest_mode'] = $manifest_mode;
        } else {
            $options['manifest_mode'] = 'micro';
        }
        if ($fragment_pointers_enabled) {
            $options['manifest_mode'] = 'full';
        }

        // A C2PA wrapper interleaved into the text obscures sentence pointer
        // windows. Pointer-only output retains that manifest server-side.
        $options['embed_c2pa'] = $fragment_pointers_enabled
            ? false
            : (bool) ($settings['embed_c2pa'] ?? true);

        // legacy_safe
        if (!empty($settings['legacy_safe'])) {
            $options['legacy_safe'] = true;
        }

        // embedding_strategy
        $embed_strategy = $settings['embedding_strategy'] ?? 'single_point';
        if (in_array($embed_strategy, self::VALID_EMBEDDING_STRATEGIES, true)) {
            $options['embedding_strategy'] = $embed_strategy;
        }
        if ($embed_strategy !== 'single_point') {
            $dist_target = $settings['distribution_target'] ?? '';
            if (in_array($dist_target, self::VALID_DISTRIBUTION_TARGETS, true)) {
                $options['distribution_target'] = $dist_target;
            }
        }

        // index_for_attribution
        $options['index_for_attribution'] = (bool) ($settings['index_for_attribution'] ?? true);

        // return_embedding_plan (always true for WordPress - needed for HTML reconstruction)
        $options['return_embedding_plan'] = true;

        // Rights inputs are mutually exclusive. A selected opaque dashboard
        // schema is authoritative. Deliberate document custom fields are next.
        // With neither, the organization default set in the dashboard applies
        // ("Use organization default" in the editor). No site setting stands
        // in for it: the rights terms earlier builds stored on the site have
        // no screen and are never sent. An empty custom selection is no
        // selection and keeps the organization default.
        $has_schema = ! empty($context['rights_template_id']);
        $has_custom_rights = self::has_meaningful_custom_rights($context);
        if ($has_schema) {
            $options['rights_template_id'] = (string) $context['rights_template_id'];
        } elseif ($has_custom_rights) {
            if (! empty($context['rights']) && is_array($context['rights'])) {
                $options['rights'] = $context['rights'];
            }
            $license = self::build_license($context);
            if (! empty($license)) {
                $options['license'] = $license;
            }
        }
        $options['use_rights_profile'] = ! $has_schema && ! $has_custom_rights;

        // Typed CAWG identity intent comes only from a profile already
        // authorized by the server-backed WordPress profile catalog.
        if (! empty($context['cawg_assertions']) && is_array($context['cawg_assertions'])) {
            $options['cawg_assertions'] = $context['cawg_assertions'];
        }

        // cawg_assertions (passed through from context or managed-host settings).
        // Preserve an explicit empty list: the Enterprise API uses it to opt out
        // of tier-default CAWG assertions when the claim signer is KMS-backed.
        if (array_key_exists('cawg_assertions', $context) && is_array($context['cawg_assertions'])) {
            $options['cawg_assertions'] = $context['cawg_assertions'];
        } elseif (array_key_exists('cawg_assertions', $settings) && is_array($settings['cawg_assertions'])) {
            $options['cawg_assertions'] = $settings['cawg_assertions'];
        }

        // validate_assertions (defaults to true on API side; only send when explicitly false)
        if (isset($context['validate_assertions']) && $context['validate_assertions'] === false) {
            $options['validate_assertions'] = false;
        } elseif (isset($settings['validate_assertions']) && $settings['validate_assertions'] === false) {
            $options['validate_assertions'] = false;
        }

        // actions (C2PA action assertions list, context-driven)
        if (!empty($context['actions']) && is_array($context['actions'])) {
            $options['actions'] = $context['actions'];
        }

        // embedding_options (output format control)
        $embedding_opts = [];
        $embed_format = $context['embedding_format'] ?? $settings['embedding_format'] ?? '';
        if ($embed_format && in_array($embed_format, self::VALID_EMBEDDING_FORMATS, true)) {
            $embedding_opts['format'] = $embed_format;
        }
        $embed_method = $context['embedding_method'] ?? $settings['embedding_method'] ?? '';
        if ($embed_method && in_array($embed_method, self::VALID_EMBEDDING_METHODS, true)) {
            $embedding_opts['method'] = $embed_method;
        }
        if (isset($context['embedding_include_text'])) {
            $embedding_opts['include_text'] = (bool) $context['embedding_include_text'];
        } elseif (isset($settings['embedding_include_text'])) {
            $embedding_opts['include_text'] = (bool) $settings['embedding_include_text'];
        }
        if (!empty($embedding_opts)) {
            $options['embedding_options'] = $embedding_opts;
        }

        // expires_at
        if (!empty($settings['expires_at'])) {
            $options['expires_at'] = $settings['expires_at'];
        }

        // Advanced signing is one server capability; independently sellable
        // segment rights remains a separate grant.
        if ($advanced_signing) {
            if (!empty($settings['add_dual_binding'])) {
                $options['add_dual_binding'] = true;
            }
            if (!empty($settings['include_fingerprint'])) {
                $options['include_fingerprint'] = true;
            }
            if (!empty($settings['enable_print_fingerprint'])) {
                $options['enable_print_fingerprint'] = true;
            }
            if (!empty($settings['enable_print_micro_ecc'])) {
                $options['enable_print_micro_ecc'] = true;
            }
            if (isset($settings['store_c2pa_manifest']) && $settings['store_c2pa_manifest'] === false) {
                $options['store_c2pa_manifest'] = false;
            }
            $options['fragment_pointers'] = $fragment_pointers_enabled;
            $options['fragment_pointers_only'] = $fragment_pointers_enabled;
            $options['generation_pointer'] = !array_key_exists('generation_pointer', $settings)
                || (bool) $settings['generation_pointer'];
        }
        if (
            Capabilities::allows(Capabilities::SEGMENT_RIGHTS)
            && !empty($context['segment_rights'])
            && is_array($context['segment_rights'])
        ) {
            $options['segment_rights'] = $context['segment_rights'];
        }

        return $options;
    }

    /**
     * Whether Encypher last reported that this site's signatures carry its own
     * verified organization name (D12). Fails closed: an unknown or missing
     * projection reads as "not verified".
     */
    private static function signs_with_verified_organization(): bool
    {
        if (! class_exists(AccountProjection::class)) {
            return false;
        }
        $attribution = AccountProjection::signer_attribution();

        return is_array($attribution)
            && 'organization' === ($attribution['mode'] ?? '')
            && true === ($attribution['verified'] ?? false);
    }

    /**
     * Whether the context carries a custom rights selection the signer can
     * act on: at least one rights field (an explicit false counts) or a
     * license. The rights_custom_override flag alone does not.
     */
    private static function has_meaningful_custom_rights(array $context): bool
    {
        return (! empty($context['rights']) && is_array($context['rights']))
            || ! empty($context['license_type']);
    }

    private static function build_license(array $context): array
    {
        if (empty($context['license_type'])) {
            return [];
        }
        $license = ['type' => $context['license_type']];
        if (! empty($context['license_url'])) {
            $license['url'] = $context['license_url'];
        }

        return $license;
    }
}

<?php
/**
 * The signature on the article a headless site reads from the REST API.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

if (! class_exists(SignedDelivery::class, false)) {
    require_once __DIR__ . '/class-encypher-signed-delivery.php';
}
if (! class_exists(ArchiveSigning::class, false)) {
    require_once __DIR__ . '/class-encypher-archive-signing.php';
}
if (! class_exists(RslExport::class, false)) {
    require_once __DIR__ . '/class-encypher-rsl-export.php';
}

/**
 * A headless front end builds its page from a REST post response's
 * `content.rendered`, so the_content on a theme template, where the plugin
 * marks a page, never runs for its reader. Each post response of a post type
 * this site signs carries `encypher` instead:
 *
 *   - marked_content: that response's own `content.rendered` with the
 *     signer's whole text placed on it (SignedDelivery::mark_article());
 *   - delivery_token: the article token a marked page carries, the same for
 *     every reader of the signing generation, so it adds no authority;
 *   - scope: 'article';
 *   - reason: '' when marked, or why the field is empty.
 *
 * The field is worked out at the end of `rest_prepare_{type}`, at
 * PHP_INT_MAX, from `content.rendered` exactly as every earlier response
 * filter left it: a paywall on rest_prepare_post at the default priority has
 * already truncated it. Nothing else is read, no stored or stable text, and
 * the content is never rendered to make one. A filter at the same priority
 * that runs later can still change the content, as on the_content.
 *
 * REST has the article scope only. Core renders every page of a paginated
 * article into one `content.rendered`, so the whole signer text is placed
 * and the token is the article's; no page scope applies.
 *
 * The field is empty, with its reason, for a collection request
 * (`collection_not_supported`: a page of 100 posts runs no placement), a
 * request whose _fields leaves out content.rendered
 * (`content_not_requested`), a password-protected post
 * (`password_protected`), a post that is not public, such as a private post
 * only this caller may read (`not_public`), a post with no current signature
 * (`not_signed`), and content the signed text is not all present in
 * (`incomplete`). The embed context carries no field.
 */
final class RestDelivery
{
    /** The response field. */
    public const FIELD = 'encypher';

    /** Every reason the field can give for being empty. */
    private const REASONS = [
        'collection_not_supported',
        'content_not_requested',
        'password_protected',
        'not_public',
        'not_signed',
        'incomplete',
    ];

    /**
     * Declare the field and hook its work, once the REST server starts.
     *
     * Registered as a schema with no get_callback: core would run a
     * get_callback before the response filters, on content the paywall has
     * not yet seen.
     */
    public static function register_field(): void
    {
        $post_types = ArchiveSigning::default_post_types();
        register_rest_field($post_types, self::FIELD, [
            'get_callback' => null,
            'schema' => self::schema(),
        ]);
        foreach ($post_types as $post_type) {
            add_filter('rest_prepare_' . $post_type, [self::class, 'add_to_response'], PHP_INT_MAX, 3);
        }
    }

    /**
     * Add the field to one post response.
     *
     * @param mixed $response The response every earlier filter returned.
     * @param mixed $post     The post the response is for.
     * @param mixed $request  The request.
     * @return mixed The response, with the field when the request asked for it.
     */
    public static function add_to_response($response, $post, $request)
    {
        if (
            ! $response instanceof \WP_REST_Response
            || ! $request instanceof \WP_REST_Request
            || ! is_object($post)
            || ! isset($post->ID)
        ) {
            return $response;
        }
        $context = $request->get_param('context');
        if (null !== $context && ! in_array($context, ['view', 'edit'], true)) {
            return $response;
        }
        $selected = $request->get_param('_fields');
        $fields = null === $selected ? [] : wp_parse_list($selected);
        if ([] !== $fields && ! rest_is_field_included(self::FIELD, $fields)) {
            return $response;
        }
        $data = $response->get_data();
        if (! is_array($data)) {
            return $response;
        }

        $data[self::FIELD] = self::field($post, $data, $request, $fields);
        $response->set_data($data);

        return $response;
    }

    /**
     * The field for one single-item response.
     *
     * @param array<string,mixed> $data   The response data.
     * @param list<string>        $fields The request's _fields, or [] for all.
     * @return array{marked_content:string,delivery_token:string,scope:string,reason:string}
     */
    private static function field(object $post, array $data, \WP_REST_Request $request, array $fields): array
    {
        $post_id = (int) $post->ID;
        $url_params = $request->get_url_params();
        if ($post_id < 1 || (int) ($url_params['id'] ?? 0) !== $post_id) {
            return self::unmarked('collection_not_supported');
        }
        if ('' !== (string) ($post->post_password ?? '')) {
            return self::unmarked('password_protected');
        }
        if ('publish' !== (string) ($post->post_status ?? '') || ! is_post_publicly_viewable($post)) {
            return self::unmarked('not_public');
        }
        $rendered = $data['content']['rendered'] ?? null;
        if (! is_string($rendered) || ([] !== $fields && ! rest_is_field_included('content.rendered', $fields))) {
            return self::unmarked('content_not_requested');
        }
        if (! RslExport::has_checkable_signed_text($post_id)) {
            return self::unmarked('not_signed');
        }
        $marked = SignedDelivery::mark_article($post_id, $rendered);
        if ('' === $marked) {
            return self::unmarked('incomplete');
        }

        return [
            'marked_content' => $marked,
            'delivery_token' => SignedDelivery::delivery_token($post_id),
            'scope' => 'article',
            'reason' => '',
        ];
    }

    /** @return array{marked_content:string,delivery_token:string,scope:string,reason:string} */
    private static function unmarked(string $reason): array
    {
        return ['marked_content' => '', 'delivery_token' => '', 'scope' => '', 'reason' => $reason];
    }

    /** @return array<string,mixed> */
    private static function schema(): array
    {
        return [
            'description' => 'The signature placed on this response\'s content.rendered, for a headless front end.',
            'type' => 'object',
            'context' => ['view', 'edit'],
            'readonly' => true,
            'properties' => [
                'marked_content' => [
                    'description' => 'content.rendered with the signed text placed on it, or empty.',
                    'type' => 'string',
                    'context' => ['view', 'edit'],
                    'readonly' => true,
                ],
                'delivery_token' => [
                    'description' => 'The article token a marked page carries, or empty.',
                    'type' => 'string',
                    'context' => ['view', 'edit'],
                    'readonly' => true,
                ],
                'scope' => [
                    'description' => 'What the marks cover: the whole article, or empty.',
                    'type' => 'string',
                    'enum' => ['article', ''],
                    'context' => ['view', 'edit'],
                    'readonly' => true,
                ],
                'reason' => [
                    'description' => 'Why the field is empty, or empty when it is marked.',
                    'type' => 'string',
                    'enum' => array_merge([''], self::REASONS),
                    'context' => ['view', 'edit'],
                    'readonly' => true,
                ],
            ],
        ];
    }
}

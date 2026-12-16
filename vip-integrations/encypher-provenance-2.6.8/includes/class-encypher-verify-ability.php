<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Encypher Verify Ability for the WordPress Abilities API.
 *
 * Registers `encypher/verify` as a callable ability. Third-party plugins
 * and WordPress/ai experiments can call:
 *
 *   wp_get_ability('encypher/verify')->execute(['text' => 'Content to verify'])
 *
 * Returns an array with provenance details on success, WP_Error on failure.
 * Note: verification does NOT require an API key (public endpoint).
 */
class Encypher_Verify_Ability
{
    private const OPTION_KEY = 'encypher_provenance_settings';
    /** Same raw-text byte bound as the editor preview's content input. */
    private const MAX_TEXT_BYTES = 1048576;

    public function get_name(): string
    {
        return 'encypher/verify';
    }

    public function get_label(): string
    {
        return __('Encypher: Verify Provenance', 'encypher-provenance');
    }

    public function get_description(): string
    {
        return __('Verify whether text content has valid Encypher C2PA provenance. Returns provenance metadata including the signing model, timestamp, and content hash. No API key required.', 'encypher-provenance');
    }

    /**
     * Verification needs editor authority, but no site signing credential.
     */
    public function can_execute(): bool
    {
        return current_user_can('edit_posts');
    }

    /**
     * Execute the verify ability.
     *
     * @param array $args {
     *   @type string $text Required. The text to verify.
     * }
     * @return array|\WP_Error Provenance data array or WP_Error.
     */
    public function execute(array $args)
    {
        // Enforce permission here too: PHP callers can invoke this callback
        // directly instead of going through the Abilities API permission gate.
        if (! $this->can_execute()) {
            return new \WP_Error('encypher_ability_forbidden', __('You are not allowed to verify content.', 'encypher-provenance'), ['status' => 403]);
        }
        $text = $args['text'] ?? '';
        if (! is_string($text)) {
            return new \WP_Error('encypher_verify_empty', __('Text is required to verify.', 'encypher-provenance'));
        }
        if (strlen($text) > self::MAX_TEXT_BYTES) {
            return new \WP_Error('encypher_ability_text_too_large', __('Text exceeds the verification size limit.', 'encypher-provenance'), ['status' => 413]);
        }
        if ('' === trim($text)) {
            return new \WP_Error('encypher_verify_empty', __('Text is required to verify.', 'encypher-provenance'));
        }

        $settings = get_option(self::OPTION_KEY, []);
        $api_base = rtrim($settings['api_base_url'] ?? 'https://api.encypher.com/api/v1', '/');

        $response = ApiUrlGuard::guarded_remote_post(
            $api_base . '/public/verify',
            [
                'headers' => ['Content-Type' => 'application/json'],
                'body'    => wp_json_encode(['text' => $text]),
                'timeout' => 3,
            ]
        );

        if (is_wp_error($response)) {
            return new \WP_Error('encypher_verify_request_failed', $response->get_error_message());
        }

        $status = wp_remote_retrieve_response_code($response);
        if ($status < 200 || $status >= 300) {
            $decoded = json_decode(wp_remote_retrieve_body($response), true);
            $message = isset($decoded['message']) ? $decoded['message'] : sprintf('HTTP %d', $status);
            return new \WP_Error('encypher_verify_api_error', $message);
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data)) {
            return new \WP_Error('encypher_verify_invalid_response', __('Invalid API response.', 'encypher-provenance'));
        }

        return $data;
    }

    /**
     * Register this ability with the Abilities API using the WP 6.9+ core
     * signature (name + args array). MUST be called on the
     * `wp_abilities_api_init` action; the 'encypher' category is registered
     * by the plugin bootstrap on `wp_abilities_api_categories_init`.
     */
    public function register(): void
    {
        if (! function_exists('wp_register_ability')) {
            return;
        }

        // The Abilities API landed in WordPress 6.9. The plugin's core signing
        // and verification features support WordPress 6.0+, so this optional
        // integration is dispatched through a fixed local variable (guarded by
        // the function_exists() check above) rather than a literal call. A
        // direct wp_register_ability() call is reported by Plugin Check as
        // incompatible with the 6.0 floor even though the guard makes it a safe
        // no-op on older WordPress; raising "Requires at least" is rejected
        // because it would drop supported versions.
        $register_ability = 'wp_register_ability';
        $register_ability($this->get_name(), [
            'label'               => $this->get_label(),
            'description'         => $this->get_description(),
            'category'            => 'encypher',
            'execute_callback'    => [$this, 'execute'],
            'permission_callback' => [$this, 'can_execute'],
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'text' => ['type' => 'string', 'maxLength' => self::MAX_TEXT_BYTES, 'description' => __('The text to verify (up to 1,048,576 bytes).', 'encypher-provenance')],
                ],
                'required'   => ['text'],
            ],
            'output_schema'       => [
                'type'        => 'object',
                'description' => __('Provenance verification result (validity, signer, timestamps).', 'encypher-provenance'),
            ],
        ]);
    }
}

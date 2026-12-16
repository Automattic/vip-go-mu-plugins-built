<?php
namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

/** Immutable witness of the first successfully committed signing result. */
final class FirstSignReceipt
{
    public const OPTION_KEY = 'encypher_first_sign_receipt';

    /**
     * Record the first result. add_option() is the write-once primitive.
     *
     * @return bool True only when this call created the receipt.
     */
    public static function record(
        int $post_id,
        string $document_id,
        string $verification_url = '',
        string $generation = '',
        string $organization_id = ''
    ): bool {
        $document_id = trim($document_id);
        if ($post_id <= 0 || 1 !== preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:~-]{2,254}\z/D', $document_id)) {
            return false;
        }

        $receipt = [
            'post_id' => $post_id,
            'document_id' => sanitize_text_field($document_id),
            'verification_url' => self::public_verification_url($verification_url),
            'generation' => self::token($generation, 128),
            'organization_id' => self::token($organization_id, 128),
            'signed_at' => gmdate('c'),
        ];

        return (bool) add_option(self::OPTION_KEY, $receipt, '', false);
    }

    /**
     * @return array{post_id:int,document_id:string,verification_url:string,generation:string,organization_id:string,signed_at:string}|null
     */
    public static function read(): ?array
    {
        $stored = get_option(self::OPTION_KEY, null);
        if (! is_array($stored)) {
            return null;
        }
        $document_id = trim((string) ($stored['document_id'] ?? ''));
        if (1 !== preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:~-]{2,254}\z/D', $document_id)) {
            return null;
        }

        return [
            'post_id' => max(0, (int) ($stored['post_id'] ?? 0)),
            'document_id' => sanitize_text_field($document_id),
            'verification_url' => self::public_verification_url((string) ($stored['verification_url'] ?? '')),
            'generation' => self::token((string) ($stored['generation'] ?? ''), 128),
            'organization_id' => self::token((string) ($stored['organization_id'] ?? ''), 128),
            'signed_at' => self::timestamp((string) ($stored['signed_at'] ?? '')),
        ];
    }

    private static function public_verification_url(string $url): string
    {
        $url = esc_url_raw(trim($url), ['https']);
        if ('' === $url) {
            return '';
        }
        $parts = wp_parse_url($url);
        if (
            ! is_array($parts)
            || 'https' !== strtolower((string) ($parts['scheme'] ?? ''))
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['port']) && 443 !== (int) $parts['port'])
        ) {
            return '';
        }
        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        return in_array($host, ['verify.encypher.com', 'dashboard.encypher.com'], true) ? $url : '';
    }

    private static function token(string $value, int $max): string
    {
        $value = trim($value);
        if ('' === $value || strlen($value) > $max || 1 !== preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:~-]*\z/D', $value)) {
            return '';
        }
        return $value;
    }

    private static function timestamp(string $value): string
    {
        $value = trim($value);
        if ('' === $value || false === strtotime($value)) {
            return '';
        }
        return sanitize_text_field(substr($value, 0, 40));
    }
}

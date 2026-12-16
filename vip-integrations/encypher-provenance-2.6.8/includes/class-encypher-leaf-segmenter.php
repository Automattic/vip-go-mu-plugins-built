<?php
/**
 * Where the signing engine cuts a text into the sentences it signs.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The signing engine's own sentence splitter, revision 1.
 *
 * The sentence-pointer carrier signs one leaf per sentence, and the engine
 * decides where each leaf ends with one pragmatic rule
 * (`c2pa_formats::leaf_pointer::segment_sentences`, mirrored in the
 * Enterprise API as `rust_text_signer.segment_sentences`): a run of `.`, `!`
 * or `?`, optionally followed by variation selectors, closes a sentence when
 * the next character is whitespace or the end of the text. Whitespace
 * between sentences belongs to no sentence. A quotation mark after the stop
 * keeps the sentence open, an ideographic full stop does not close one, and
 * "Dr. Smith" is two sentences.
 *
 * The signed manifest commits to this revision, so this copy must cut every
 * text exactly where the engine does. tests/test-leaf-segmenter.php compares
 * it case by case with vectors generated from the engine's mirror by
 * scripts/generate-leaf-segmenter-vectors.py.
 */
final class LeafSegmenter
{
    /** The engine's segmenter revision this copy matches. */
    public const REVISION = 1;

    /**
     * Unicode White_Space, as Rust's char::is_whitespace() reads it.
     *
     * @var array<int,true>
     */
    private const WHITESPACE = [
        0x09 => true, 0x0A => true, 0x0B => true, 0x0C => true, 0x0D => true, 0x20 => true,
        0x85 => true, 0xA0 => true, 0x1680 => true,
        0x2000 => true, 0x2001 => true, 0x2002 => true, 0x2003 => true, 0x2004 => true, 0x2005 => true,
        0x2006 => true, 0x2007 => true, 0x2008 => true, 0x2009 => true, 0x200A => true,
        0x2028 => true, 0x2029 => true, 0x202F => true, 0x205F => true, 0x3000 => true,
    ];

    /**
     * Each sentence as a half-open span of code point offsets.
     *
     * @param array<int,string> $chars The text, one code point per element.
     * @return array<int,array{0:int,1:int}>
     */
    public static function spans(array $chars): array
    {
        $codes = [];
        foreach ($chars as $char) {
            $code = mb_ord($char, 'UTF-8');
            $codes[] = false === $code ? -1 : $code;
        }
        $count = count($codes);
        $spans = [];
        $at = 0;
        while ($at < $count) {
            while ($at < $count && isset(self::WHITESPACE[$codes[$at]])) {
                $at++;
            }
            if ($at >= $count) {
                break;
            }
            $start = $at;
            while ($at < $count) {
                if (! self::is_terminator($codes[$at])) {
                    $at++;
                    continue;
                }
                $after = $at + 1;
                while ($after < $count && self::is_terminator($codes[$after])) {
                    $after++;
                }
                $next = $after;
                while ($next < $count && self::is_selector($codes[$next])) {
                    $next++;
                }
                if ($next >= $count || isset(self::WHITESPACE[$codes[$next]])) {
                    $at = $next;
                    break;
                }
                $at = $after;
            }
            $spans[] = [$start, $at];
        }

        return $spans;
    }

    private static function is_terminator(int $code): bool
    {
        return 0x2E === $code || 0x21 === $code || 0x3F === $code;
    }

    /** A variation selector, or a Mongolian free variation selector. */
    private static function is_selector(int $code): bool
    {
        return ($code >= 0xFE00 && $code <= 0xFE0F)
            || ($code >= 0xE0100 && $code <= 0xE01EF)
            || ($code >= 0x180B && $code <= 0x180D)
            || 0x180F === $code;
    }
}

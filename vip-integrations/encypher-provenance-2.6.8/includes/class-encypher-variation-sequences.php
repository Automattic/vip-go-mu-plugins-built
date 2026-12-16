<?php
/**
 * Which variation selectors are an author's, by Unicode's own list.
 *
 * @package EncypherProvenance
 */

namespace EncypherProvenance;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The signing engine's rule for telling an author's variation selector from
 * a sentence-pointer byte.
 *
 * The sentence-pointer carrier writes its payload as variation selectors
 * after the characters of each sentence, and it never writes one where the
 * base and the selector form a Unicode-defined variation sequence. The
 * verifier reads a text the same way: a codec-range selector directly after a
 * non-selector base is the author's when (base, selector) is defined in
 * StandardizedVariants.txt, emoji-variation-sequences.txt or the IVD, and is
 * payload otherwise. A digit with U+FE00, a mathematical operator with its
 * variant, a red heart and a registered Japanese glyph variant all keep their
 * selector; a selector after a Latin letter, or an unregistered one after an
 * ideograph, is the signer's.
 *
 * The table is generated from the engine's own table; see
 * assets/data/defined-variation-sequences.php.
 */
final class VariationSequences
{
    /** Characters per table entry: eight hex digits and a comma. */
    private const ENTRY_WIDTH = 9;

    /** Hex digits per table entry. */
    private const ENTRY_DIGITS = 8;

    private static ?string $table = null;

    /** The codec byte a selector encodes, or null for any other character. */
    public static function codec_byte(int $code): ?int
    {
        if ($code >= 0xFE00 && $code <= 0xFE0F) {
            return $code - 0xFE00;
        }
        if ($code >= 0xE0100 && $code <= 0xE01EF) {
            return $code - 0xE0100 + 16;
        }

        return null;
    }

    /**
     * Whether a character is any variation selector the engine treats as one:
     * the two codec ranges and the Mongolian free variation selectors.
     */
    public static function is_any_selector(int $code): bool
    {
        return null !== self::codec_byte($code)
            || ($code >= 0x180B && $code <= 0x180D)
            || 0x180F === $code;
    }

    /** Whether (base, selector byte) is a Unicode-defined variation sequence. */
    public static function is_defined(int $base, int $byte): bool
    {
        $table = self::table();
        $needle = ($base << 8) | $byte;
        $low = 0;
        $high = intdiv(strlen($table), self::ENTRY_WIDTH) - 1;
        while ($low <= $high) {
            $middle = ($low + $high) >> 1;
            $entry = (int) hexdec(substr($table, $middle * self::ENTRY_WIDTH, self::ENTRY_DIGITS));
            if ($entry === $needle) {
                return true;
            }
            if ($entry < $needle) {
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }

        return false;
    }

    /** How many sequences the shipped table holds. */
    public static function count(): int
    {
        return intdiv(strlen(self::table()), self::ENTRY_WIDTH);
    }

    private static function table(): string
    {
        if (null === self::$table) {
            $loaded = require dirname(__DIR__) . '/assets/data/defined-variation-sequences.php';
            self::$table = is_string($loaded) ? $loaded : '';
        }

        return self::$table;
    }
}

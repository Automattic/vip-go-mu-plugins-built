<?php
/**
 * Utf16 class.
 *
 * @package Automattic\Delta
 */

namespace Automattic\Delta;

/**
 * String helpers that count the way JavaScript counts.
 *
 * JavaScript measures a string in UTF-16 units. PHP strings are UTF-8 bytes.
 * A character outside the basic range, such as an emoji, is 2 units in
 * JavaScript and 4 bytes in PHP.
 *
 *     "a😀b".length          // JavaScript: 4
 *     strlen( 'a😀b' )       // PHP: 6
 *     Utf16::length( 'a😀b' ) // 4
 *
 * These helpers need no optional PHP extension. They expect valid UTF-8.
 * Delta checks all text with assertValid() when the text enters the library.
 *
 * @internal Not part of the JavaScript API.
 */
final class Utf16 {

	/**
	 * How many bytes to count in one step when looking for an offset.
	 */
	const CHUNK = 4096;

	/**
	 * Returns the length of a string in UTF-16 units. Same as `text.length`.
	 *
	 * Each character starts with one byte that is not a "continuation" byte.
	 * So the length is the number of start bytes, where the start byte of a
	 * 4-byte character counts twice.
	 *
	 * @param string $text Valid UTF-8 text.
	 * @return int Length in UTF-16 units.
	 */
	public static function length( string $text ): int {
		$length = strlen( $text );

		foreach ( count_chars( $text, 1 ) as $byte => $count ) {
			if ( $byte >= 0xF0 ) {
				$length += $count;
			} elseif ( $byte >= 0x80 && $byte < 0xC0 ) {
				$length -= $count;
			}
		}

		return $length;
	}

	/**
	 * Returns part of a string. Same as `text.substr( start, length )` for a
	 * start that is zero or more.
	 *
	 * @throws EncodingException When the start or the end is inside one character.
	 *
	 * @param string $text   Valid UTF-8 text.
	 * @param int    $start  Start offset in UTF-16 units.
	 * @param int    $length Maximum length in UTF-16 units.
	 * @return string The part of the text.
	 */
	public static function substr( string $text, int $start, int $length ): string {
		$bytes = strlen( $text );
		$units = self::length( $text );

		if ( $start >= $units || $length <= 0 ) {
			return '';
		}

		if ( $units === $bytes ) {
			// Plain ASCII. One byte is one unit.
			return substr( $text, $start, $length );
		}

		$from = self::byteOffset( $text, $start );

		if ( $length >= $units - $start ) {
			return substr( $text, $from );
		}

		$to = self::byteOffset( $text, $start + $length );

		return substr( $text, $from, $to - $from );
	}

	/**
	 * Finds a string inside another. Same as `text.indexOf( search, start )`.
	 *
	 * @throws EncodingException When the start is inside one character.
	 *
	 * @param string $text   Valid UTF-8 text.
	 * @param string $search Valid UTF-8 text to look for.
	 * @param int    $start  Offset in UTF-16 units to start looking from.
	 * @return int Offset of the match in UTF-16 units, or -1.
	 */
	public static function indexOf( string $text, string $search, int $start = 0 ): int {
		$units = self::length( $text );

		if ( $start < 0 ) {
			$start = 0;
		}

		if ( '' === $search ) {
			return min( $start, $units );
		}

		if ( $start >= $units ) {
			return -1;
		}

		$position = strpos( $text, $search, self::byteOffset( $text, $start ) );

		if ( false === $position ) {
			return -1;
		}

		return self::length( substr( $text, 0, $position ) );
	}

	/**
	 * Converts an offset in UTF-16 units to an offset in bytes.
	 *
	 * @throws EncodingException When the offset is inside one character.
	 *
	 * @param string $text   Valid UTF-8 text.
	 * @param int    $offset Offset in UTF-16 units.
	 * @return int Offset in bytes. The byte length when the offset is past the end.
	 */
	public static function byteOffset( string $text, int $offset ): int {
		if ( $offset <= 0 ) {
			return 0;
		}

		$bytes    = strlen( $text );
		$position = 0;
		$units    = 0;

		// Skip whole chunks while the offset is clearly further on. A chunk
		// may end in the middle of a character. That is fine: a character is
		// counted where its first byte is, and the loop below skips the rest.
		while ( $position + self::CHUNK <= $bytes ) {
			// length() counts each character where its first byte is.
			$chunk_units = self::length( substr( $text, $position, self::CHUNK ) );

			if ( $units + $chunk_units >= $offset ) {
				break;
			}

			$units    += $chunk_units;
			$position += self::CHUNK;
		}

		while ( $units < $offset && $position < $bytes ) {
			$byte = ord( $text[ $position ] );

			if ( $byte < 0x80 ) {
				++$position;
				++$units;
			} elseif ( $byte < 0xC0 ) {
				// Rest of a character that was already counted.
				++$position;
			} elseif ( $byte < 0xE0 ) {
				$position += 2;
				++$units;
			} elseif ( $byte < 0xF0 ) {
				$position += 3;
				++$units;
			} else {
				$position += 4;
				$units    += 2;
			}
		}

		if ( $units > $offset ) {
			throw new EncodingException(
				'Cannot cut text between the two halves of one character (UTF-16 offset ' . $offset . '). JavaScript allows this, PHP strings cannot hold the result.'
			);
		}

		if ( $position > $bytes ) {
			return $bytes;
		}

		return $position;
	}

	/**
	 * Checks that a string is valid UTF-8.
	 *
	 * Rejects what JavaScript text cannot come from: bad byte sequences,
	 * overlong forms, encoded surrogate halves, and code points above
	 * U+10FFFF.
	 *
	 * @param string $text Any string.
	 * @return bool True when the string is valid UTF-8.
	 */
	public static function isValid( string $text ): bool {
		if ( self::hasFastCheck() ) {
			// With the `u` flag the regex engine checks the whole string
			// first. It applies the same rules as isValidSlow().
			return 1 === preg_match( '//u', $text );
		}

		return self::isValidSlow( $text );
	}

	/**
	 * Checks that a string is valid UTF-8, in plain PHP.
	 *
	 * Used when the regex engine of this PHP has no Unicode support. Public
	 * so the tests can compare it with the fast check.
	 *
	 * @param string $text Any string.
	 * @return bool True when the string is valid UTF-8.
	 */
	public static function isValidSlow( string $text ): bool {
		$bytes    = strlen( $text );
		$position = 0;

		while ( true ) {
			// Jump over a run of ASCII in one step.
			$position += strspn( $text, self::asciiMask(), $position );

			if ( $position >= $bytes ) {
				return true;
			}

			$byte = ord( $text[ $position ] );

			if ( $byte >= 0xC2 && $byte <= 0xDF ) {
				$size = 2;
				$low  = 0x80;
				$high = 0xBF;
			} elseif ( 0xE0 === $byte ) {
				$size = 3;
				$low  = 0xA0;
				$high = 0xBF;
			} elseif ( 0xED === $byte ) {
				$size = 3;
				$low  = 0x80;
				$high = 0x9F;
			} elseif ( $byte >= 0xE1 && $byte <= 0xEF ) {
				$size = 3;
				$low  = 0x80;
				$high = 0xBF;
			} elseif ( 0xF0 === $byte ) {
				$size = 4;
				$low  = 0x90;
				$high = 0xBF;
			} elseif ( $byte >= 0xF1 && $byte <= 0xF3 ) {
				$size = 4;
				$low  = 0x80;
				$high = 0xBF;
			} elseif ( 0xF4 === $byte ) {
				$size = 4;
				$low  = 0x80;
				$high = 0x8F;
			} else {
				return false;
			}

			if ( $position + $size > $bytes ) {
				return false;
			}

			// The second byte has a narrower range for some first bytes.
			$second = ord( $text[ $position + 1 ] );

			if ( $second < $low || $second > $high ) {
				return false;
			}

			for ( $i = 2; $i < $size; $i++ ) {
				$next = ord( $text[ $position + $i ] );

				if ( $next < 0x80 || $next > 0xBF ) {
					return false;
				}
			}

			$position += $size;
		}
	}

	/**
	 * Throws when a string is not valid UTF-8.
	 *
	 * @throws EncodingException When the string is not valid UTF-8.
	 *
	 * @param string $text Any string.
	 * @return void
	 */
	public static function assertValid( string $text ): void {
		if ( ! self::isValid( $text ) ) {
			throw new EncodingException( 'Text is not valid UTF-8.' );
		}
	}

	/**
	 * Tells if the regex engine can check UTF-8. It almost always can. This
	 * is the same test WordPress uses in _wp_can_use_pcre_u().
	 *
	 * @return bool True when preg_match() supports the `u` flag.
	 */
	private static function hasFastCheck(): bool {
		static $supported = null;

		if ( null === $supported ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A build without Unicode support warns here, and that is the answer we need.
			$supported = 1 === @preg_match( '/^./u', 'a' );
		}

		return $supported;
	}

	/**
	 * Returns a string that holds every ASCII byte, for strspn().
	 *
	 * @return string All bytes from 0x00 to 0x7F.
	 */
	private static function asciiMask(): string {
		static $mask = null;

		if ( null === $mask ) {
			$mask = '';

			for ( $byte = 0; $byte < 0x80; $byte++ ) {
				$mask .= chr( $byte );
			}
		}

		return $mask;
	}
}

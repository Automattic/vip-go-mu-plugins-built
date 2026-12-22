<?php
/**
 * WP_Intent_Log_Text_Ops class
 *
 * @package gutenberg
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\Delta\Delta;
use Automattic\Delta\EncodingException;
use Automattic\Delta\Utf16;

if ( ! class_exists( 'WP_Intent_Log_Text_Ops' ) ) {

	/**
	 * Text edits as Delta steps: the PHP twin of
	 * `src/engines/intent-log/text-ops.js`.
	 *
	 * This is the only class that uses the Delta library
	 * (`includes/lib/delta-php/`). A text edit is a list of steps over one
	 * field's text: keep N units, insert a string, delete N units. Positions
	 * count UTF-16 units, the way JavaScript counts a string.
	 *
	 *     // "The quick fox": add "brown " before "fox".
	 *     array( array( 'retain' => 10 ), array( 'insert' => 'brown ' ) )
	 *
	 *     // Select "quick" and type "fast" (a rewrite).
	 *     array( array( 'retain' => 4 ), array( 'insert' => 'fast' ), array( 'delete' => 5 ) )
	 *
	 * A keep or an insert can carry `attributes`: the formats of that text,
	 * the way the Delta library itself writes them. A name is a format id
	 * (see WP_Intent_Log_Rich_Text). `true` turns the format on, and `null`
	 * on a keep turns it off. An insert has exactly the formats it names.
	 *
	 *     // Make "quick" bold.
	 *     array( array( 'retain' => 4 ), array( 'retain' => 5, 'attributes' => array( 'strong' => true ) ) )
	 *
	 *     // Type a bold "X" inside "quick".
	 *     array( array( 'retain' => 6 ), array( 'insert' => 'X', 'attributes' => array( 'strong' => true ) ) )
	 *
	 * Steps travel as PHP arrays, the shape `json_decode( $json, true )`
	 * gives. The library works with objects, so this class converts on the
	 * way in and on the way out.
	 *
	 * Both languages must give the same result for the same input. The
	 * shared vectors in `tests/phpunit/test-vectors/text-ops.json` are the
	 * contract.
	 *
	 * @since 0.0.3
	 * @access private
	 */
	class WP_Intent_Log_Text_Ops {
		/**
		 * The largest whole number JavaScript holds exactly
		 * (`Number.MAX_SAFE_INTEGER`).
		 *
		 * @since 0.0.3
		 * @var int
		 */
		const MAX_SAFE_INTEGER = 9007199254740991;

		/**
		 * Length of a text in UTF-16 units. Same as `text.length` in
		 * JavaScript: an emoji counts as 2.
		 *
		 * @since 0.0.3
		 *
		 * @param string $text UTF-8 text.
		 * @return int Length in UTF-16 units.
		 */
		public static function text_length( string $text ): int {
			if ( '' === $text ) {
				return 0;
			}
			if ( self::is_one_byte_text( $text ) ) {
				return strlen( $text );
			}
			return Utf16::length( $text );
		}

		/**
		 * Whether every character of a text takes one byte. Then a position
		 * in UTF-16 units is the same as a position in bytes, and PHP's own
		 * string functions give the answer at once. Most text is like this.
		 *
		 * @since 0.0.3
		 *
		 * @param string $text UTF-8 text.
		 * @return bool Whether the text is plain ASCII.
		 */
		private static function is_one_byte_text( string $text ): bool {
			return 1 !== preg_match( '/[\x80-\xFF]/', $text );
		}

		/**
		 * Part of a text, by UTF-16 positions. Same as `text.slice( start,
		 * end )` in JavaScript for positions that are zero or more.
		 *
		 * A PHP string cannot hold half of an emoji. When a cut falls inside
		 * one, the half is replaced with "?", so the part keeps the length
		 * JavaScript gives it.
		 *
		 * @since 0.0.3
		 *
		 * @param string   $text  UTF-8 text.
		 * @param int      $start Start position.
		 * @param int|null $end   End position (exclusive), or null for the end.
		 * @return string The part of the text.
		 */
		public static function text_slice( string $text, int $start, ?int $end = null ): string {
			if ( '' === $text ) {
				return '';
			}
			$one_byte = self::is_one_byte_text( $text );
			if ( $one_byte ) {
				$length = strlen( $text );
			} else {
				$length = Utf16::length( $text );
			}
			if ( null === $end || $end > $length ) {
				$end = $length;
			}
			$start = max( 0, $start );
			if ( $end <= $start ) {
				return '';
			}
			if ( $one_byte ) {
				return substr( $text, $start, $end - $start );
			}
			if ( ! self::has_pairs( $text ) ) {
				return Utf16::substr( $text, $start, $end - $start );
			}
			$prefix = '';
			$suffix = '';
			if ( self::cuts_character( $text, $start ) ) {
				$prefix = '?';
				++$start;
			}
			if ( self::cuts_character( $text, $end ) ) {
				$suffix = '?';
				--$end;
			}
			return $prefix . Utf16::substr( $text, $start, $end - $start ) . $suffix;
		}

		/**
		 * Whether a text holds only whole characters. A PHP string cannot
		 * hold half of a surrogate pair, so this checks that the text is
		 * valid UTF-8.
		 *
		 * @since 0.0.3
		 *
		 * @param string $text Text.
		 * @return bool Whether the text is well formed.
		 */
		public static function is_well_formed( string $text ): bool {
			return Utf16::isValid( $text );
		}

		/**
		 * Whether a text has a character that is two UTF-16 units long (a
		 * surrogate pair in JavaScript, four bytes in UTF-8). Only such a
		 * character can be cut in two.
		 *
		 * @since 0.0.3
		 *
		 * @param string $text UTF-8 text.
		 * @return bool Whether the text has such a character.
		 */
		private static function has_pairs( string $text ): bool {
			return strlen( $text ) !== strcspn( $text, "\xF0\xF1\xF2\xF3\xF4" );
		}

		/**
		 * Whether a position cuts one character (a surrogate pair) in two.
		 *
		 * @since 0.0.3
		 *
		 * @param string $text  UTF-8 text.
		 * @param int    $index Position in UTF-16 units.
		 * @return bool Whether the position is inside a pair.
		 */
		private static function cuts_character( string $text, int $index ): bool {
			if ( $index <= 0 ) {
				return false;
			}
			try {
				// The library refuses a position between the two halves.
				Utf16::byteOffset( $text, $index );
			} catch ( EncodingException $e ) {
				return true;
			}
			return false;
		}

		/**
		 * Whether a value is a whole number above zero.
		 *
		 * @since 0.0.3
		 *
		 * @param mixed $value Candidate length.
		 * @return bool Whether it is a length.
		 */
		private static function is_length( $value ): bool {
			return is_int( $value ) && $value > 0 && $value <= self::MAX_SAFE_INTEGER;
		}

		/**
		 * The formats of a step, or null when it has none.
		 *
		 * @since 0.2.0
		 *
		 * @param array $op A step.
		 * @return array|null The formats: format id => true or null.
		 */
		private static function step_formats( array $op ): ?array {
			if ( array_key_exists( 'attributes', $op ) && is_array( $op['attributes'] ) ) {
				return $op['attributes'];
			}
			return null;
		}

		/**
		 * Whether a value is a well-formed set of formats for one step: at
		 * least one name, no empty name, and only the values a step may
		 * hold.
		 *
		 * A JSON list is refused. PHP reads `[ true ]` and `{ "0": true }`
		 * as the same array, so both are refused.
		 *
		 * @since 0.2.0
		 *
		 * @param mixed $attributes Candidate formats.
		 * @param bool  $allow_off  Whether `null` (turn the format off) is
		 *                          allowed. It is on a keep, not on an insert.
		 * @return bool Whether the formats are well formed.
		 */
		private static function is_valid_attributes( $attributes, bool $allow_off ): bool {
			if ( ! is_array( $attributes ) || 0 === count( $attributes ) ) {
				return false;
			}
			if ( array_keys( $attributes ) === range( 0, count( $attributes ) - 1 ) ) {
				return false;
			}
			foreach ( $attributes as $name => $value ) {
				$name = (string) $name;
				if ( '' === $name || ! self::is_well_formed( $name ) ) {
					return false;
				}
				if ( true !== $value && ! ( $allow_off && null === $value ) ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * Compares two format ids the way the rest of the engine orders
		 * them.
		 *
		 * @since 0.2.0
		 *
		 * @param int|string $a A format id.
		 * @param int|string $b Another format id.
		 * @return int Below zero, zero, or above zero.
		 */
		private static function compare_names( $a, $b ): int {
			return strcmp( (string) $a, (string) $b );
		}

		/**
		 * The formats of a step as one string, the same for the same
		 * formats in any order. Empty for a step without formats.
		 *
		 * @since 0.2.0
		 *
		 * @param array $op A step.
		 * @return string The formats, as text.
		 */
		private static function attributes_key( array $op ): string {
			$attributes = self::step_formats( $op );
			if ( null === $attributes ) {
				return '';
			}
			uksort( $attributes, array( self::class, 'compare_names' ) );
			$key = '';
			foreach ( $attributes as $name => $value ) {
				$name = (string) $name;
				$key .= strlen( $name ) . ':' . $name;
				if ( true === $value ) {
					$key .= '+';
				} else {
					$key .= '-';
				}
			}
			return $key;
		}

		/**
		 * Whether a value is a well-formed list of steps, in the one form
		 * the library itself writes: no empty step, no two steps of the same
		 * kind and the same formats in a row, an insert before the delete it
		 * replaces, and no keep at the end unless it changes formats. Says
		 * nothing about a text: see misfit().
		 *
		 * @since 0.0.3
		 *
		 * @param mixed $ops Candidate steps.
		 * @return bool Whether the steps are well formed.
		 */
		public static function is_valid( $ops ): bool {
			if ( ! is_array( $ops ) || 0 === count( $ops ) ) {
				return false;
			}
			// A JSON list decodes to keys 0, 1, 2 and so on. Anything else
			// was a JSON object.
			if ( array_keys( $ops ) !== range( 0, count( $ops ) - 1 ) ) {
				return false;
			}
			$previous         = '';
			$previous_formats = '';
			foreach ( $ops as $op ) {
				if ( ! is_array( $op ) ) {
					return false;
				}
				$has_attributes = array_key_exists( 'attributes', $op );
				$kinds          = array();
				foreach ( array_keys( $op ) as $key ) {
					if ( 'attributes' !== $key ) {
						$kinds[] = $key;
					}
				}
				if ( 1 !== count( $kinds ) ) {
					return false;
				}
				$kind = $kinds[0];
				if ( 'insert' === $kind ) {
					if ( ! is_string( $op['insert'] ) || '' === $op['insert'] || ! self::is_well_formed( $op['insert'] ) ) {
						return false;
					}
				} elseif ( 'retain' === $kind || 'delete' === $kind ) {
					if ( ! self::is_length( $op[ $kind ] ) ) {
						return false;
					}
				} else {
					return false;
				}
				if ( $has_attributes ) {
					if ( 'delete' === $kind || ! self::is_valid_attributes( $op['attributes'], 'retain' === $kind ) ) {
						return false;
					}
				}
				$formats = self::attributes_key( $op );
				if (
					( $kind === $previous && $formats === $previous_formats ) ||
					( 'delete' === $previous && 'insert' === $kind )
				) {
					return false;
				}
				$previous         = $kind;
				$previous_formats = $formats;
			}
			return 'retain' !== $previous || '' !== $previous_formats;
		}

		/**
		 * Why the steps cannot be applied to a text, or null when they can.
		 *
		 * @since 0.0.3
		 *
		 * @param array  $ops  Steps.
		 * @param string $text The text they would be applied to.
		 * @return string|null 'out-of-range', 'splits-character', or null.
		 */
		public static function misfit( array $ops, string $text ): ?string {
			$text_length = self::text_length( $text );
			$has_pairs   = self::has_pairs( $text );
			$at          = 0;
			foreach ( $ops as $op ) {
				if ( array_key_exists( 'insert', $op ) ) {
					if ( $has_pairs && self::cuts_character( $text, $at ) ) {
						return 'splits-character';
					}
					continue;
				}
				$is_delete = array_key_exists( 'delete', $op );
				if ( $is_delete ) {
					$length = $op['delete'];
				} else {
					$length = $op['retain'];
				}
				if ( $at + $length > $text_length ) {
					return 'out-of-range';
				}
				if (
					( $is_delete || null !== self::step_formats( $op ) ) &&
					$has_pairs &&
					( self::cuts_character( $text, $at ) || self::cuts_character( $text, $at + $length ) )
				) {
					return 'splits-character';
				}
				$at += $length;
			}
			return null;
		}

		/**
		 * The steps with the kind first and the format names of every step
		 * in one order, so that JavaScript and PHP write the same steps the
		 * same way.
		 *
		 * @since 0.2.0
		 *
		 * @param array $ops Steps.
		 * @return array The steps.
		 */
		private static function in_one_order( array $ops ): array {
			$result = array();
			foreach ( $ops as $op ) {
				$attributes = self::step_formats( $op );
				if ( null === $attributes ) {
					$result[] = $op;
					continue;
				}
				uksort( $attributes, array( self::class, 'compare_names' ) );
				if ( array_key_exists( 'insert', $op ) ) {
					$result[] = array(
						'insert'     => $op['insert'],
						'attributes' => $attributes,
					);
				} else {
					$result[] = array(
						'retain'     => $op['retain'],
						'attributes' => $attributes,
					);
				}
			}
			return $result;
		}

		/**
		 * The positions where the formats of a text can change: its two
		 * ends and both ends of every range, in order.
		 *
		 * @since 0.2.0
		 *
		 * @param int   $length Length of the text.
		 * @param array $spans  Format ranges.
		 * @return int[] Positions, low to high.
		 */
		private static function format_cuts( int $length, array $spans ): array {
			$cuts = array(
				0       => true,
				$length => true,
			);
			foreach ( $spans as $span ) {
				$cuts[ max( 0, min( $length, $span['start'] ) ) ] = true;
				$cuts[ max( 0, min( $length, $span['end'] ) ) ]   = true;
			}
			ksort( $cuts, SORT_NUMERIC );
			return array_keys( $cuts );
		}

		/**
		 * The formats that cover all of one stretch of a text.
		 *
		 * @since 0.2.0
		 *
		 * @param array $spans Format ranges.
		 * @param int   $start Stretch start.
		 * @param int   $end   Stretch end.
		 * @return array Format id => true, sorted by format id.
		 */
		private static function formats_covering( array $spans, int $start, int $end ): array {
			$names = array();
			foreach ( $spans as $span ) {
				if ( $span['start'] <= $start && $span['end'] >= $end ) {
					$names[ $span['format'] ] = true;
				}
			}
			uksort( $names, array( self::class, 'compare_names' ) );
			return $names;
		}

		/**
		 * The formats of a text as the library's document: pieces of text,
		 * each with the formats that cover all of it.
		 *
		 * Only the lengths and the formats matter here, so every unit of
		 * the text is written as "x". A range that ends inside an emoji
		 * would otherwise cut it in two, and a PHP string cannot hold half
		 * of one.
		 *
		 * @since 0.2.0
		 *
		 * @param int   $length Length of the text in UTF-16 units.
		 * @param array $spans  Format ranges.
		 * @return Delta The document.
		 */
		private static function formats_to_delta( int $length, array $spans ): Delta {
			$points = self::format_cuts( $length, $spans );
			$count  = count( $points );
			$doc    = new Delta();
			for ( $i = 0; $i + 1 < $count; $i++ ) {
				$start = $points[ $i ];
				$end   = $points[ $i + 1 ];
				$doc->insert( str_repeat( 'x', $end - $start ), self::formats_covering( $spans, $start, $end ) );
			}
			return $doc;
		}

		/**
		 * The format ranges of the library's document, as formats_to_delta()
		 * writes it. Neighbouring pieces with the same format become one
		 * range. An object (a format id that starts with `obj|`) is always
		 * one range per unit, because each one is a thing of its own. The
		 * ranges come out by start, then by format id.
		 *
		 * @since 0.2.0
		 *
		 * @param Delta $doc The document.
		 * @return array Format ranges.
		 */
		private static function delta_to_formats( Delta $doc ): array {
			$at      = 0;
			$formats = array();
			$open    = array();
			foreach ( $doc->ops as $op ) {
				if ( ! is_string( $op->insert ?? null ) ) {
					continue;
				}
				$start      = $at;
				$at        += strlen( $op->insert );
				$attributes = array();
				if ( isset( $op->attributes ) ) {
					$attributes = get_object_vars( $op->attributes );
				}
				foreach ( $open as $name => $span ) {
					if ( ! array_key_exists( $name, $attributes ) || true !== $attributes[ $name ] ) {
						$formats[] = $span;
						unset( $open[ $name ] );
					}
				}
				foreach ( $attributes as $name => $value ) {
					if ( true !== $value ) {
						continue;
					}
					$format = (string) $name;
					if ( 0 === strpos( $format, 'obj|' ) ) {
						for ( $unit = $start; $unit < $at; $unit++ ) {
							$formats[] = array(
								'start'  => $unit,
								'end'    => $unit + 1,
								'format' => $format,
							);
						}
						continue;
					}
					if ( array_key_exists( $name, $open ) ) {
						$open[ $name ]['end'] = $at;
					} else {
						$open[ $name ] = array(
							'start'  => $start,
							'end'    => $at,
							'format' => $format,
						);
					}
				}
			}
			foreach ( $open as $span ) {
				$formats[] = $span;
			}
			usort(
				$formats,
				static function ( array $a, array $b ): int {
					if ( $a['start'] !== $b['start'] ) {
						return $a['start'] - $b['start'];
					}
					return strcmp( $a['format'], $b['format'] );
				}
			);
			return $formats;
		}

		/**
		 * Applies steps to a field: its text and its format ranges.
		 *
		 * Inserted text has exactly the formats its step names. It does not
		 * take the formats of the text around it.
		 *
		 * @since 0.0.3
		 *
		 * @param array $field Field (by reference). Changed only when the
		 *                     steps fit.
		 * @param array $ops   Steps.
		 * @return string|null Why nothing was applied ('out-of-range' or
		 *                     'splits-character'), or null.
		 */
		public static function apply( array &$field, array $ops ): ?string {
			$problem = self::misfit( $ops, $field['text'] );
			if ( null !== $problem ) {
				return $problem;
			}
			$text      = $field['text'];
			$spans     = $field['formats'] ?? array();
			$next_text = '';
			$at        = 0;
			// The same steps over a text of "x" units, for the formats.
			$stand_in    = array();
			$has_formats = count( $spans ) > 0;
			foreach ( $ops as $op ) {
				if ( array_key_exists( 'insert', $op ) ) {
					$next_text   .= $op['insert'];
					$op['insert'] = str_repeat( 'x', self::text_length( $op['insert'] ) );
				} elseif ( array_key_exists( 'retain', $op ) ) {
					$next_text .= self::text_slice( $text, $at, $at + $op['retain'] );
					$at        += $op['retain'];
				} else {
					$at += $op['delete'];
				}
				if ( null !== self::step_formats( $op ) ) {
					$has_formats = true;
				}
				$stand_in[] = $op;
			}
			$next_text .= self::text_slice( $text, $at );

			$next_formats = array();
			if ( $has_formats ) {
				$doc          = self::formats_to_delta( self::text_length( $text ), $spans );
				$next_formats = self::delta_to_formats( $doc->compose( new Delta( $stand_in ) ) );
			}
			$field['text']    = $next_text;
			$field['formats'] = $next_formats;
			return null;
		}

		/**
		 * The library's steps as PHP arrays. The library hands back objects.
		 *
		 * @since 0.0.3
		 *
		 * @param Delta $delta A Delta.
		 * @return array Steps.
		 */
		private static function to_steps( Delta $delta ): array {
			$steps = array();
			foreach ( $delta->ops as $op ) {
				$step = get_object_vars( $op );
				if ( array_key_exists( 'attributes', $step ) && is_object( $step['attributes'] ) ) {
					$step['attributes'] = get_object_vars( $step['attributes'] );
				}
				$steps[] = $step;
			}
			return $steps;
		}

		/**
		 * The formats an edit sets on one unit of the text it was made on,
		 * or null when it sets none there (the unit is removed, or kept as
		 * it is).
		 *
		 * @since 0.2.0
		 *
		 * @param array $ops   The edit.
		 * @param int   $index The unit, in the text before the edit.
		 * @return array|null The formats.
		 */
		private static function formats_at( array $ops, int $index ): ?array {
			$at = 0;
			foreach ( $ops as $op ) {
				if ( array_key_exists( 'insert', $op ) ) {
					continue;
				}
				$is_retain = array_key_exists( 'retain', $op );
				if ( $is_retain ) {
					$length = $op['retain'];
				} else {
					$length = $op['delete'];
				}
				if ( $index < $at + $length ) {
					if ( $is_retain ) {
						return self::step_formats( $op );
					}
					return null;
				}
				$at += $length;
			}
			return null;
		}

		/**
		 * The format changes an edit makes on both sides of a position: the
		 * ones it makes to the unit before the position and to the unit
		 * after it alike. Text typed at that position at the same time is
		 * inside the formatted text, so it gets the same changes.
		 *
		 * @since 0.2.0
		 *
		 * @param array $ops   The edit.
		 * @param int   $index The position, in the text before the edit.
		 * @return array|null The changes, or null when there are none.
		 */
		private static function formats_around( array $ops, int $index ): ?array {
			if ( $index <= 0 ) {
				return null;
			}
			$before = self::formats_at( $ops, $index - 1 );
			if ( null === $before ) {
				return null;
			}
			$after = self::formats_at( $ops, $index );
			if ( null === $after ) {
				return null;
			}
			$shared = array();
			foreach ( $before as $name => $value ) {
				if ( array_key_exists( $name, $after ) && $after[ $name ] === $value ) {
					$shared[ $name ] = $value;
				}
			}
			if ( 0 === count( $shared ) ) {
				return null;
			}
			uksort( $shared, array( self::class, 'compare_names' ) );
			return $shared;
		}

		/**
		 * Whether any step of an edit changes formats on text it keeps.
		 *
		 * @since 0.2.0
		 *
		 * @param array $ops The edit.
		 * @return bool Whether it does.
		 */
		private static function formats_kept_text( array $ops ): bool {
			foreach ( $ops as $op ) {
				if ( array_key_exists( 'retain', $op ) && null !== self::step_formats( $op ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * My inserts, with the format changes their edit makes around each
		 * one.
		 *
		 * @since 0.2.0
		 *
		 * @param array $mine   My edit.
		 * @param array $theirs Their edit, made on the same text.
		 * @return array My edit.
		 */
		private static function inserts_take_formats( array $mine, array $theirs ): array {
			if ( ! self::formats_kept_text( $theirs ) ) {
				return $mine;
			}
			$at     = 0;
			$result = new Delta();
			foreach ( $mine as $op ) {
				if ( ! array_key_exists( 'insert', $op ) ) {
					$result->push( $op );
					if ( array_key_exists( 'retain', $op ) ) {
						$at += $op['retain'];
					} else {
						$at += $op['delete'];
					}
					continue;
				}
				$around = self::formats_around( $theirs, $at );
				if ( null === $around ) {
					$result->push( $op );
					continue;
				}
				$attributes = self::step_formats( $op );
				if ( null === $attributes ) {
					$attributes = array();
				}
				foreach ( $around as $name => $value ) {
					if ( true === $value ) {
						$attributes[ $name ] = true;
					} else {
						unset( $attributes[ $name ] );
					}
				}
				if ( count( $attributes ) > 0 ) {
					$result->push(
						array(
							'insert'     => $op['insert'],
							'attributes' => $attributes,
						)
					);
				} else {
					$result->push( array( 'insert' => $op['insert'] ) );
				}
			}
			return self::to_steps( $result );
		}

		/**
		 * My edit, already moved around theirs, with my format changes also
		 * made to the text their edit inserted inside the text I formatted.
		 *
		 * @since 0.2.0
		 *
		 * @param array $moved  My edit after theirs.
		 * @param array $mine   My edit as it was made.
		 * @param array $theirs Their edit, made on the same text.
		 * @return array My edit after theirs.
		 */
		private static function formats_cover_inserts( array $moved, array $mine, array $theirs ): array {
			if ( ! self::formats_kept_text( $mine ) ) {
				return $moved;
			}
			// Where each of their inserts is in the text after their edit,
			// and the format changes I make around it.
			$cover   = new Delta();
			$covered = 0;
			$any     = false;
			$at      = 0;
			$after   = 0;
			foreach ( $theirs as $op ) {
				if ( array_key_exists( 'insert', $op ) ) {
					$length     = self::text_length( $op['insert'] );
					$attributes = self::formats_around( $mine, $at );
					if ( null !== $attributes ) {
						$cover->retain( $after - $covered );
						$cover->retain( $length, $attributes );
						$covered = $after + $length;
						$any     = true;
					}
					$after += $length;
				} elseif ( array_key_exists( 'retain', $op ) ) {
					$at    += $op['retain'];
					$after += $op['retain'];
				} else {
					$at += $op['delete'];
				}
			}
			if ( ! $any ) {
				return $moved;
			}

			/*
			 * `$cover` keeps every unit of the text after their edit and
			 * sets formats on their inserts. My moved edit keeps those
			 * inserts too, so the two change different things and can be
			 * put together: my edit first, then the cover moved past what
			 * my edit inserts and removes.
			 */
			$mine_moved = new Delta( $moved );
			return self::to_steps( $mine_moved->compose( $mine_moved->transform( $cover, true ) ) );
		}

		/**
		 * Moves one edit around another edit made on the same text at the
		 * same time: returns `$mine` as it applies after `$theirs`.
		 *
		 * Text typed inside text that the other edit formats gets that
		 * format, whichever of the two the server accepted first. The
		 * library alone would leave the typed text as its author sent it.
		 *
		 * @since 0.0.3
		 *
		 * @param array $mine         The edit to move.
		 * @param array $theirs       The edit it moves around.
		 * @param bool  $theirs_first Who wins when both insert at one place:
		 *                            true puts their text first.
		 * @return array The moved edit. Empty when nothing is left of it.
		 */
		public static function adjust( array $mine, array $theirs, bool $theirs_first ): array {
			$mine         = array_values( $mine );
			$theirs       = array_values( $theirs );
			$theirs_delta = new Delta( $theirs );
			$moved        = self::to_steps(
				$theirs_delta->transform( new Delta( self::inserts_take_formats( $mine, $theirs ) ), $theirs_first )
			);
			return self::in_one_order( self::formats_cover_inserts( $moved, $mine, $theirs ) );
		}

		/**
		 * Moves a position through an edit: a caret, a split point, or one
		 * end of a format range. A position inside removed text lands where
		 * the removed text began.
		 *
		 * @since 0.0.3
		 *
		 * @param array $ops         The edit.
		 * @param int   $index       The position, in the text before the edit.
		 * @param bool  $stay_before When the edit inserts exactly at the
		 *                           position: true keeps the position in front
		 *                           of the new text.
		 * @return int The position in the text after the edit.
		 */
		public static function move_position( array $ops, int $index, bool $stay_before ): int {
			$delta = new Delta( array_values( $ops ) );
			return $delta->transformPosition( $index, $stay_before );
		}

		/**
		 * The changes of an edit, in positions of the text before it. An
		 * insert has `start === end`. A delete has no text. A rewrite has
		 * both.
		 *
		 * @since 0.0.3
		 *
		 * @param array $ops Steps.
		 * @return array Changes, left to right. Each is array( 'start' =>
		 *               int, 'end' => int, 'text' => string ).
		 */
		public static function changes( array $ops ): array {
			$ops   = array_values( $ops );
			$count = count( $ops );
			$list  = array();
			$at    = 0;
			for ( $i = 0; $i < $count; $i++ ) {
				$op = $ops[ $i ];
				if ( array_key_exists( 'retain', $op ) ) {
					$at += $op['retain'];
				} elseif ( array_key_exists( 'insert', $op ) ) {
					$next = $ops[ $i + 1 ] ?? null;
					if ( null !== $next && array_key_exists( 'delete', $next ) ) {
						$list[] = array(
							'start' => $at,
							'end'   => $at + $next['delete'],
							'text'  => $op['insert'],
						);
						$at    += $next['delete'];
						++$i;
					} else {
						$list[] = array(
							'start' => $at,
							'end'   => $at,
							'text'  => $op['insert'],
						);
					}
				} else {
					$list[] = array(
						'start' => $at,
						'end'   => $at + $op['delete'],
						'text'  => '',
					);
					$at    += $op['delete'];
				}
			}
			return $list;
		}

		/**
		 * The steps of one change: keep `$start` units, insert, remove.
		 *
		 *     // "The quick fox": select "quick" and type "fast".
		 *     WP_Intent_Log_Text_Ops::change_ops( 4, 5, 'fast' );
		 *     // array( array( 'retain' => 4 ), array( 'insert' => 'fast' ), array( 'delete' => 5 ) )
		 *
		 * @since 0.0.3
		 *
		 * @param int    $start    Position of the change.
		 * @param int    $removed  Units removed there.
		 * @param string $inserted Text inserted there.
		 * @return array Steps. Empty when the change does nothing.
		 */
		public static function change_ops( int $start, int $removed, string $inserted ): array {
			$ops = array();
			if ( $removed <= 0 && '' === $inserted ) {
				return $ops;
			}
			if ( $start > 0 ) {
				$ops[] = array( 'retain' => $start );
			}
			if ( '' !== $inserted ) {
				$ops[] = array( 'insert' => $inserted );
			}
			if ( $removed > 0 ) {
				$ops[] = array( 'delete' => $removed );
			}
			return $ops;
		}

		/**
		 * The steps that bring the formats of one field to those of another
		 * with the same text: a keep with formats over every stretch whose
		 * formats differ.
		 *
		 *     // "The quick fox": make "quick" bold.
		 *     WP_Intent_Log_Text_Ops::format_change( $plain, $with_bold );
		 *     // array( array( 'retain' => 4 ), array( 'retain' => 5, 'attributes' => array( 'strong' => true ) ) )
		 *
		 * @since 0.2.0
		 *
		 * @param array $before The field as it is.
		 * @param array $after  The field as it should be.
		 * @return array Steps. Empty when the formats are the same already,
		 *               or when the texts differ.
		 */
		public static function format_change( array $before, array $after ): array {
			if ( $before['text'] !== $after['text'] ) {
				return array();
			}
			$points = self::format_cuts(
				self::text_length( $before['text'] ),
				array_merge( $before['formats'], $after['formats'] )
			);
			$count  = count( $points );
			$ops    = new Delta();
			for ( $i = 0; $i + 1 < $count; $i++ ) {
				$start      = $points[ $i ];
				$end        = $points[ $i + 1 ];
				$had        = self::formats_covering( $before['formats'], $start, $end );
				$has        = self::formats_covering( $after['formats'], $start, $end );
				$attributes = array();
				foreach ( $has as $name => $on ) {
					if ( ! array_key_exists( $name, $had ) ) {
						$attributes[ $name ] = true;
					}
				}
				foreach ( $had as $name => $on ) {
					if ( ! array_key_exists( $name, $has ) ) {
						$attributes[ $name ] = null;
					}
				}
				uksort( $attributes, array( self::class, 'compare_names' ) );
				$ops->retain( $end - $start, $attributes );
			}
			return self::to_steps( $ops->chop() );
		}

		/**
		 * How many units of the text an edit reads: everything up to the
		 * end of its last change.
		 *
		 * @since 0.0.3
		 *
		 * @param array $ops Steps.
		 * @return int Length.
		 */
		public static function base_length( array $ops ): int {
			$length = 0;
			foreach ( $ops as $op ) {
				if ( array_key_exists( 'retain', $op ) ) {
					$length += $op['retain'];
				} elseif ( array_key_exists( 'delete', $op ) ) {
					$length += $op['delete'];
				}
			}
			return $length;
		}

		/**
		 * How much longer (or shorter, when negative) an edit makes the
		 * text.
		 *
		 * @since 0.0.3
		 *
		 * @param array $ops Steps.
		 * @return int Inserted units minus removed units.
		 */
		public static function change_length( array $ops ): int {
			$change = 0;
			foreach ( $ops as $op ) {
				if ( array_key_exists( 'insert', $op ) ) {
					$change += self::text_length( $op['insert'] );
				} elseif ( array_key_exists( 'delete', $op ) ) {
					$change -= $op['delete'];
				}
			}
			return $change;
		}

		/**
		 * Whether a position lies strictly inside text an edit removes.
		 *
		 * @since 0.0.3
		 *
		 * @param array $ops   The edit.
		 * @param int   $index The position, in the text before the edit.
		 * @return bool Whether the position is inside a removed range.
		 */
		public static function is_inside_removed( array $ops, int $index ): bool {
			foreach ( self::changes( $ops ) as $change ) {
				if ( $change['start'] < $index && $index < $change['end'] ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Whether two edits made on the same text at the same time must go
		 * to review, and why. Overlap is measured on the text both started
		 * from.
		 *
		 * - My insert strictly inside a range they removed.
		 * - Their insert strictly inside a range I remove.
		 * - Two ranges that share text, when either side also inserts (a
		 *   rewrite).
		 *
		 * Touching at an edge is not overlap, and two inserts at one place
		 * are not. Two plain deletes that share text merge: both people
		 * wanted that text gone.
		 *
		 * @since 0.0.3
		 *
		 * @param array $mine   The edit being decided.
		 * @param array $theirs The edit the server accepted first.
		 * @return string|null 'position-in-deleted-range',
		 *                     'concurrent-insert-in-range',
		 *                     'concurrent-replace-overlap', or null when the
		 *                     edits combine.
		 */
		public static function overlaps( array $mine, array $theirs ): ?string {
			$their_changes = self::changes( $theirs );
			foreach ( self::changes( $mine ) as $a ) {
				$a_is_insert = $a['start'] === $a['end'];
				foreach ( $their_changes as $b ) {
					$b_is_insert = $b['start'] === $b['end'];
					if ( $a_is_insert && $b_is_insert ) {
						continue;
					}
					if ( $a_is_insert ) {
						if ( $b['start'] < $a['start'] && $a['start'] < $b['end'] ) {
							return 'position-in-deleted-range';
						}
						continue;
					}
					if ( $b_is_insert ) {
						if ( $a['start'] < $b['start'] && $b['start'] < $a['end'] ) {
							return 'concurrent-insert-in-range';
						}
						continue;
					}
					if (
						$a['start'] < $b['end'] &&
						$b['start'] < $a['end'] &&
						( '' !== $a['text'] || '' !== $b['text'] )
					) {
						return 'concurrent-replace-overlap';
					}
				}
			}
			return null;
		}

		/**
		 * Cuts an edit at a position where the text is split into two
		 * blocks.
		 *
		 * @since 0.0.3
		 *
		 * @param array $ops                     The edit.
		 * @param int   $index                   The cut, in the text before
		 *                                       the edit.
		 * @param bool  $insert_at_cut_goes_last Where an insert exactly at
		 *                                       the cut goes: true puts it in
		 *                                       the second part.
		 * @return array array( 'before' => steps for the first block,
		 *               'after' => steps for the second (positions count from
		 *               the cut), 'crosses' => whether a rewrite spans the
		 *               cut ).
		 */
		public static function split_at( array $ops, int $index, bool $insert_at_cut_goes_last ): array {
			$ops     = array_values( $ops );
			$count   = count( $ops );
			$before  = new Delta();
			$after   = new Delta();
			$at      = 0;
			$crosses = false;
			for ( $i = 0; $i < $count; $i++ ) {
				$op = $ops[ $i ];
				if ( array_key_exists( 'insert', $op ) ) {
					if ( $at < $index || ( $at === $index && ! $insert_at_cut_goes_last ) ) {
						$before->insert( $op['insert'], self::step_formats( $op ) );
					} else {
						$after->insert( $op['insert'], self::step_formats( $op ) );
					}
					$next = $ops[ $i + 1 ] ?? null;
					if (
						null !== $next &&
						array_key_exists( 'delete', $next ) &&
						$at < $index &&
						$at + $next['delete'] > $index
					) {
						$crosses = true;
					}
					continue;
				}
				$is_retain = array_key_exists( 'retain', $op );
				if ( $is_retain ) {
					$length = $op['retain'];
				} else {
					$length = $op['delete'];
				}
				$head = max( 0, min( $length, $index - $at ) );
				$tail = $length - $head;
				if ( $is_retain ) {
					if ( $head > 0 ) {
						$before->retain( $head, self::step_formats( $op ) );
					}
					if ( $tail > 0 ) {
						$after->retain( $tail, self::step_formats( $op ) );
					}
				} else {
					if ( $head > 0 ) {
						$before->delete( $head );
					}
					if ( $tail > 0 ) {
						$after->delete( $tail );
					}
				}
				$at += $length;
			}
			return array(
				'before'  => self::in_one_order( self::to_steps( $before->chop() ) ),
				'after'   => self::in_one_order( self::to_steps( $after->chop() ) ),
				'crosses' => $crosses,
			);
		}

		/**
		 * Moves an edit to the right by `$offset` units: the same edit on a
		 * text that has `$offset` more units in front.
		 *
		 * @since 0.0.3
		 *
		 * @param array $ops    The edit.
		 * @param int   $offset Units in front.
		 * @return array The moved edit.
		 */
		public static function shift( array $ops, int $offset ): array {
			if ( $offset <= 0 ) {
				return $ops;
			}
			$front = new Delta();
			$front->retain( $offset );
			return self::to_steps( $front->concat( new Delta( array_values( $ops ) ) ) );
		}

		/**
		 * Joins two edits of one text into one: `$first` touches only the
		 * first `$join` units, and `$second` only what follows them.
		 *
		 * @since 0.0.3
		 *
		 * @param array $first  The edit of the front part.
		 * @param array $second The edit of the rest, already moved by `$join`.
		 * @param int   $join   Where the rest begins.
		 * @return array One edit.
		 */
		public static function join_edits( array $first, array $second, int $join ): array {
			$front = new Delta( array_values( $first ) );
			$pad   = $join - self::base_length( $first );
			if ( $pad > 0 ) {
				$front->retain( $pad );
			}
			$rest = self::split_at( $second, $join, true )['after'];
			return self::to_steps( $front->concat( new Delta( $rest ) )->chop() );
		}
	}
}

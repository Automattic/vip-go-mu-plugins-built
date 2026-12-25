<?php
/**
 * Util class.
 *
 * @package Automattic\Delta
 */

namespace Automattic\Delta;

use InvalidArgumentException;
use stdClass;

/**
 * Helpers that give PHP values the behavior the JavaScript code relies on.
 *
 * Inside the library, data has one shape, the same shape `json_decode( $json )`
 * gives:
 *
 * - A JSON object (`{}`) is a stdClass. Attributes, embeds and ops are objects.
 * - A JSON array (`[]`) is a PHP list.
 * - A whole number is an int, also when it arrived as `1.0`.
 *
 * This keeps `{}` and `[]` apart, keeps `null` apart from "key missing"
 * (`property_exists`), and makes `json_encode` print what JavaScript prints.
 *
 * @internal Not part of the JavaScript API.
 */
final class Util {

	/**
	 * 2 to the power 53. Whole numbers up to here are exact in JavaScript.
	 *
	 * Written as a whole number on purpose. PHP compares two ints exactly,
	 * but rounds an int when it compares it with a float.
	 */
	const MAX_SAFE_NUMBER = 9007199254740992;

	/**
	 * Copies an op into the internal shape.
	 *
	 * This is also the port of lodash `cloneDeep` for ops: the result shares
	 * nothing with the input.
	 *
	 * A PHP array is read as an object at the places where JavaScript expects
	 * an object: the op itself, `attributes`, and an embed in `insert` or
	 * `retain`.
	 *
	 * @throws InvalidArgumentException When the op is not an array or stdClass.
	 *
	 * @param mixed $op The op as a stdClass or a PHP array.
	 * @return stdClass The op in the internal shape.
	 */
	public static function normalizeOp( $op ): stdClass {
		if ( ! self::isObject( $op ) ) {
			throw new InvalidArgumentException( 'An op must be an array or a stdClass, got ' . gettype( $op ) . '.' );
		}

		$copy = new stdClass();

		foreach ( $op as $key => $value ) {
			$name = self::normalizeKey( $key );

			if ( is_array( $value ) && ( 'insert' === $name || 'retain' === $name || 'attributes' === $name ) ) {
				$copy->{$name} = self::normalizeMap( $value );
			} else {
				$copy->{$name} = self::normalizeValue( $value );
			}
		}

		return self::sortKeys( $copy );
	}

	/**
	 * Copies an object (map) into the internal shape. A PHP array is always
	 * read as an object here, also when it is empty.
	 *
	 * @param array|stdClass $map The map.
	 * @return stdClass The map in the internal shape.
	 */
	public static function normalizeMap( $map ): stdClass {
		$copy = new stdClass();

		foreach ( $map as $key => $value ) {
			$copy->{self::normalizeKey( $key )} = self::normalizeValue( $value );
		}

		return self::sortKeys( $copy );
	}

	/**
	 * Copies any JSON value into the internal shape.
	 *
	 * A nested PHP array is read as a list when its keys are 0, 1, 2 and so
	 * on. An empty PHP array is a list too. Any other array is an object.
	 * A string that is not valid UTF-8 makes Utf16::assertValid() throw.
	 *
	 * @throws InvalidArgumentException When the value has no JSON form.
	 *
	 * @param mixed $value The value.
	 * @return mixed The value in the internal shape.
	 */
	public static function normalizeValue( $value ) {
		if ( is_string( $value ) ) {
			Utf16::assertValid( $value );

			return $value;
		}

		if ( null === $value || is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) ) {
			if ( $value > self::MAX_SAFE_NUMBER || $value < -self::MAX_SAFE_NUMBER ) {
				// JavaScript cannot hold this whole number exactly. Round it the same way.
				return floatval( $value );
			}

			return $value;
		}

		if ( is_float( $value ) ) {
			return self::normalizeNumber( $value );
		}

		if ( is_array( $value ) ) {
			if ( ! self::isList( $value ) ) {
				return self::normalizeMap( $value );
			}

			$list = array();

			foreach ( $value as $item ) {
				$list[] = self::normalizeValue( $item );
			}

			return $list;
		}

		if ( $value instanceof stdClass ) {
			return self::normalizeMap( $value );
		}

		throw new InvalidArgumentException( 'Value has no JSON form: ' . gettype( $value ) . '.' );
	}

	/**
	 * Port of lodash `isEqual` for JSON values.
	 *
	 * Key order does not matter. Types are strict, except that JavaScript has
	 * one number type, so `1` equals `1.0`.
	 *
	 *     Util::isEqual( 1, 1.0 );   // true
	 *     Util::isEqual( 1, '1' );   // false
	 *     Util::isEqual( [], new stdClass() ); // false
	 *
	 * @param mixed $a First value, in the internal shape.
	 * @param mixed $b Second value, in the internal shape.
	 * @return bool True when the values are deeply equal.
	 */
	public static function isEqual( $a, $b ): bool {
		if ( self::isNumber( $a ) && self::isNumber( $b ) ) {
			// phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- An int must equal the same float.
			return $a == $b || ( is_nan( $a ) && is_nan( $b ) );
		}

		if ( is_array( $a ) && is_array( $b ) ) {
			if ( count( $a ) !== count( $b ) ) {
				return false;
			}

			foreach ( $a as $key => $value ) {
				if ( ! array_key_exists( $key, $b ) || ! self::isEqual( $value, $b[ $key ] ) ) {
					return false;
				}
			}

			return true;
		}

		if ( $a instanceof stdClass && $b instanceof stdClass ) {
			if ( count( get_object_vars( $a ) ) !== count( get_object_vars( $b ) ) ) {
				return false;
			}

			foreach ( $a as $key => $value ) {
				if ( ! property_exists( $b, $key ) || ! self::isEqual( $value, $b->{$key} ) ) {
					return false;
				}
			}

			return true;
		}

		return $a === $b;
	}

	/**
	 * Port of `isEqual( a[key], b[key] )`, where either key may be missing.
	 *
	 * In JavaScript a missing key reads as `undefined`. That equals another
	 * missing key, and nothing else. It does not equal `null`.
	 *
	 * @param stdClass $a   First object.
	 * @param stdClass $b   Second object.
	 * @param string   $key The key to compare.
	 * @return bool True when both keys are missing, or both hold equal values.
	 */
	public static function isEqualAt( stdClass $a, stdClass $b, string $key ): bool {
		$in_a = property_exists( $a, $key );
		$in_b = property_exists( $b, $key );

		if ( ! $in_a || ! $in_b ) {
			return $in_a === $in_b;
		}

		return self::isEqual( $a->{$key}, $b->{$key} );
	}

	/**
	 * Port of the JavaScript `===` operator for two values that both exist.
	 *
	 * Two objects or two arrays are never the same here. In JavaScript they
	 * are the same only when they are one object in memory, and the library
	 * never compares a value with itself.
	 *
	 * @param mixed $a First value.
	 * @param mixed $b Second value.
	 * @return bool True when JavaScript `a === b` is true.
	 */
	public static function isIdentical( $a, $b ): bool {
		if ( self::isNumber( $a ) && self::isNumber( $b ) ) {
			// phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- An int must equal the same float.
			return $a == $b;
		}

		if ( self::isObject( $a ) || self::isObject( $b ) ) {
			return false;
		}

		return $a === $b;
	}

	/**
	 * Port of JavaScript truthiness, as in `if ( value )`.
	 *
	 * PHP differs for `'0'` (true in JavaScript) and for an empty array (true
	 * in JavaScript).
	 *
	 * @param mixed $value The value. Null also stands for `undefined`.
	 * @return bool True when JavaScript treats the value as true.
	 */
	public static function isTruthy( $value ): bool {
		if ( null === $value ) {
			return false;
		}

		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) ) {
			return 0 !== $value;
		}

		if ( is_float( $value ) ) {
			return 0.0 !== $value && ! is_nan( $value );
		}

		if ( is_string( $value ) ) {
			return '' !== $value;
		}

		return true;
	}

	/**
	 * Port of `typeof value === 'number'`.
	 *
	 * @param mixed $value The value.
	 * @return bool True for an int or a float.
	 */
	public static function isNumber( $value ): bool {
		return is_int( $value ) || is_float( $value );
	}

	/**
	 * Port of `typeof value === 'object' && value !== null`.
	 *
	 * @param mixed $value The value.
	 * @return bool True for a stdClass or a PHP array.
	 */
	public static function isObject( $value ): bool {
		return $value instanceof stdClass || is_array( $value );
	}

	/**
	 * Port of the JavaScript `typeof` operator, for error messages.
	 *
	 * @param mixed $value The value.
	 * @return string The JavaScript type name.
	 */
	public static function typeOf( $value ): string {
		if ( is_string( $value ) ) {
			return 'string';
		}

		if ( self::isNumber( $value ) ) {
			return 'number';
		}

		if ( is_bool( $value ) ) {
			return 'boolean';
		}

		return 'object';
	}

	/**
	 * Port of `Object.keys( map )`.
	 *
	 * @param stdClass $map The map.
	 * @return string[] The keys, in order.
	 */
	public static function keys( stdClass $map ): array {
		$keys = array();

		foreach ( $map as $key => $value ) {
			$keys[] = self::normalizeKey( $key );
		}

		return $keys;
	}

	/**
	 * Port of `Object.keys( map )[0]`.
	 *
	 * @param stdClass $map The map.
	 * @return string|null The first key, or null when the map is empty.
	 */
	public static function firstKey( stdClass $map ): ?string {
		foreach ( $map as $key => $value ) {
			return self::normalizeKey( $key );
		}

		return null;
	}

	/**
	 * Port of `Object.keys( map ).length === 0`.
	 *
	 * @param stdClass $map The map.
	 * @return bool True when the map has no keys.
	 */
	public static function isEmpty( stdClass $map ): bool {
		return null === self::firstKey( $map );
	}

	/**
	 * Puts the keys of a map in the order JavaScript keeps them.
	 *
	 * JavaScript lists keys that look like array indexes first, from low to
	 * high. The other keys follow in the order they were added. PHP keeps
	 * every key in the order it was added.
	 *
	 *     JSON.stringify( { b: 1, 10: 2, 2: 3 } ) // {"2":3,"10":2,"b":1}
	 *
	 * @param stdClass $map The map.
	 * @return stdClass The same map when the order was right, or else a copy.
	 */
	public static function sortKeys( stdClass $map ): stdClass {
		$indexes = array();
		$names   = array();
		$sorted  = true;
		$seen    = false;

		foreach ( $map as $key => $value ) {
			$name = self::normalizeKey( $key );

			if ( self::isArrayIndex( $name ) ) {
				if ( $seen || ( count( $indexes ) > 0 && self::compareIndexes( $indexes[ count( $indexes ) - 1 ], $name ) > 0 ) ) {
					$sorted = false;
				}

				$indexes[] = $name;
			} else {
				$seen    = true;
				$names[] = $name;
			}
		}

		if ( $sorted ) {
			return $map;
		}

		usort( $indexes, array( self::class, 'compareIndexes' ) );

		$copy = new stdClass();

		foreach ( $indexes as $name ) {
			$copy->{$name} = $map->{$name};
		}

		foreach ( $names as $name ) {
			$copy->{$name} = $map->{$name};
		}

		return $copy;
	}

	/**
	 * Tells if a key is what JavaScript calls an array index: a whole number
	 * from 0 to 4294967294, written without extra zeros.
	 *
	 * @param string $key The key.
	 * @return bool True when JavaScript sorts this key as a number.
	 */
	private static function isArrayIndex( string $key ): bool {
		$length = strlen( $key );

		if ( 0 === $length || $length > 10 || strspn( $key, '0123456789' ) !== $length ) {
			return false;
		}

		if ( '0' === $key[0] ) {
			return 1 === $length;
		}

		return $length < 10 || strcmp( $key, '4294967294' ) <= 0;
	}

	/**
	 * Compares two array index keys as numbers, without turning them into
	 * ints. That keeps it correct on 32-bit PHP.
	 *
	 * @param string $a First key.
	 * @param string $b Second key.
	 * @return int Less than, equal to, or greater than zero.
	 */
	private static function compareIndexes( string $a, string $b ): int {
		if ( strlen( $a ) !== strlen( $b ) ) {
			return strlen( $a ) - strlen( $b );
		}

		return strcmp( $a, $b );
	}

	/**
	 * Returns a key as a checked string.
	 *
	 * PHP turns an array key such as '10' into the int 10. JavaScript keys
	 * are always strings.
	 *
	 * @param int|string $key The key.
	 * @return string The key as a string.
	 */
	private static function normalizeKey( $key ): string {
		if ( is_int( $key ) ) {
			return strval( $key );
		}

		Utf16::assertValid( $key );

		return $key;
	}

	/**
	 * Turns a float that holds a whole number into an int, so `1.0` and `1`
	 * are one value and print the same.
	 *
	 * @param float $value The number.
	 * @return int|float The int when the float is a whole number that is safe to convert.
	 */
	private static function normalizeNumber( float $value ) {
		if ( is_finite( $value ) && floor( $value ) === $value && abs( $value ) <= self::MAX_SAFE_NUMBER && abs( $value ) < PHP_INT_MAX ) {
			return intval( $value );
		}

		return $value;
	}

	/**
	 * Tells if a PHP array is a list: keys 0, 1, 2 and so on. An empty array
	 * is a list.
	 *
	 * @param array $value The array.
	 * @return bool True for a list.
	 */
	private static function isList( array $value ): bool {
		$expected = 0;

		foreach ( $value as $key => $item ) {
			if ( $key !== $expected ) {
				return false;
			}

			++$expected;
		}

		return true;
	}
}

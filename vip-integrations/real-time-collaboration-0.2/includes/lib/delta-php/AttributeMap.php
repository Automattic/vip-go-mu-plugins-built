<?php
/**
 * AttributeMap class.
 *
 * @package Automattic\Delta
 */

namespace Automattic\Delta;

use stdClass;

/**
 * Port of AttributeMap.ts.
 *
 * An attribute map is a JSON object such as `{ "bold": true, "color": null }`.
 * A `null` value is real data. It means "remove this format". A missing key
 * means "say nothing about this format". The code below keeps the two apart
 * with `property_exists`, where the JavaScript code compares with `undefined`.
 *
 * Every method accepts a stdClass or a PHP array for a map, and `null` where
 * JavaScript accepts `undefined`. Maps are returned as stdClass, so an empty
 * map prints as `{}`.
 */
class AttributeMap {

	/**
	 * Applies the attributes in $b on top of the attributes in $a.
	 *
	 * @param stdClass|array|null $a        The first attributes.
	 * @param stdClass|array|null $b        The attributes applied on top.
	 * @param bool                $keepNull Keep `null` values of $b in the result.
	 * @return stdClass|null The composed attributes, or null when none are left.
	 */
	public static function compose( $a = null, $b = null, bool $keepNull = false ): ?stdClass {
		$a = self::toMap( $a );
		$b = self::toMap( $b );

		// toMap() returned a deep copy, as cloneDeep( b ) does.
		$attributes = $b;

		if ( ! $keepNull ) {
			$copy = new stdClass();

			foreach ( Util::keys( $attributes ) as $key ) {
				if ( null !== $attributes->{$key} ) {
					$copy->{$key} = $attributes->{$key};
				}
			}

			$attributes = $copy;
		}

		foreach ( Util::keys( $a ) as $key ) {
			if ( ! property_exists( $b, $key ) ) {
				$attributes->{$key} = $a->{$key};
			}
		}

		$attributes = Util::sortKeys( $attributes );

		if ( Util::isEmpty( $attributes ) ) {
			return null;
		}

		return $attributes;
	}

	/**
	 * Returns the attributes that turn $a into $b.
	 *
	 * @param stdClass|array|null $a The attributes before.
	 * @param stdClass|array|null $b The attributes after.
	 * @return stdClass|null The difference, or null when there is none.
	 */
	public static function diff( $a = null, $b = null ): ?stdClass {
		$a = self::toMap( $a );
		$b = self::toMap( $b );

		$attributes = new stdClass();

		foreach ( array_merge( Util::keys( $a ), Util::keys( $b ) ) as $key ) {
			if ( ! Util::isEqualAt( $a, $b, $key ) ) {
				if ( property_exists( $b, $key ) ) {
					$attributes->{$key} = $b->{$key};
				} else {
					$attributes->{$key} = null;
				}
			}
		}

		$attributes = Util::sortKeys( $attributes );

		if ( Util::isEmpty( $attributes ) ) {
			return null;
		}

		return $attributes;
	}

	/**
	 * Returns the attributes that undo $attr on text that had $base.
	 *
	 * @param stdClass|array|null $attr The attributes that were applied.
	 * @param stdClass|array|null $base The attributes the text had before.
	 * @return stdClass The attributes that undo the change. May be empty.
	 */
	public static function invert( $attr = null, $base = null ): stdClass {
		$attr = self::toMap( $attr );
		$base = self::toMap( $base );

		$memo = new stdClass();

		foreach ( Util::keys( $base ) as $key ) {
			if ( property_exists( $attr, $key ) && ! Util::isIdentical( $base->{$key}, $attr->{$key} ) ) {
				$memo->{$key} = $base->{$key};
			}
		}

		foreach ( Util::keys( $attr ) as $key ) {
			if ( ! property_exists( $base, $key ) ) {
				$memo->{$key} = null;
			}
		}

		return Util::sortKeys( $memo );
	}

	/**
	 * Transforms the attributes in $b against the attributes in $a.
	 *
	 * @param stdClass|array|null $a        The attributes that were applied first.
	 * @param stdClass|array|null $b        The attributes to transform.
	 * @param bool                $priority True when $a wins for a key both set.
	 * @return stdClass|null The transformed $b, or null when nothing is left.
	 */
	public static function transform( $a, $b, bool $priority = false ): ?stdClass {
		if ( ! Util::isObject( $a ) ) {
			if ( ! Util::isObject( $b ) ) {
				return null;
			}

			return Util::normalizeMap( $b );
		}

		if ( ! Util::isObject( $b ) ) {
			return null;
		}

		$a = Util::normalizeMap( $a );
		$b = Util::normalizeMap( $b );

		if ( ! $priority ) {
			return $b; // b simply overwrites us without priority.
		}

		$attributes = new stdClass();

		foreach ( Util::keys( $b ) as $key ) {
			if ( ! property_exists( $a, $key ) ) {
				$attributes->{$key} = $b->{$key}; // null is a valid value.
			}
		}

		if ( Util::isEmpty( $attributes ) ) {
			return null;
		}

		return $attributes;
	}

	/**
	 * Port of the `a = {}` defaults and the `typeof a !== 'object'` guards.
	 *
	 * @param mixed $value A map, or anything else.
	 * @return stdClass A deep copy of the map, or an empty map.
	 */
	private static function toMap( $value ): stdClass {
		if ( ! Util::isObject( $value ) ) {
			return new stdClass();
		}

		return Util::normalizeMap( $value );
	}
}

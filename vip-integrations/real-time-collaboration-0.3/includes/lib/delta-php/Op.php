<?php
/**
 * Op class.
 *
 * @package Automattic\Delta
 */

namespace Automattic\Delta;

use stdClass;

/**
 * Port of Op.ts.
 *
 * In JavaScript an op is a plain object. Only one of `insert`, `delete` and
 * `retain` is present:
 *
 *     { insert: 'Hello', attributes: { bold: true } }
 *     { retain: 5 }
 *     { delete: 2 }
 *
 * In PHP an op is a stdClass with the same keys.
 */
class Op {

	/**
	 * Returns the length of an op.
	 *
	 * Text is measured in UTF-16 units, as in JavaScript. An embed has
	 * length 1.
	 *
	 * @param stdClass|array $op The op.
	 * @return int|float The length. INF only for the "rest" op of OpIterator.
	 */
	public static function length( $op ) {
		if ( is_array( $op ) ) {
			$op = Util::normalizeOp( $op );
		}

		$delete = $op->delete ?? null;
		$retain = $op->retain ?? null;
		$insert = $op->insert ?? null;

		if ( Util::isNumber( $delete ) ) {
			return $delete;
		} elseif ( Util::isNumber( $retain ) ) {
			return $retain;
		} elseif ( Util::isObject( $retain ) ) {
			return 1;
		} elseif ( is_string( $insert ) ) {
			return Utf16::length( $insert );
		}

		return 1;
	}
}

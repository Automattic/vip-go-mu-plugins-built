<?php
/**
 * OpIterator class.
 *
 * @package Automattic\Delta
 */

namespace Automattic\Delta;

use stdClass;

/**
 * Port of OpIterator.ts.
 *
 * Walks over a list of ops and can hand out a part of an op.
 *
 * JavaScript uses `Infinity` for "the rest". This port uses the PHP float
 * `INF`, which behaves the same in comparisons and in `min()`. A finite
 * length is always an int. `INF` is only ever returned by peekLength() and
 * by the `{ retain: Infinity }` op that next() returns when nothing is left.
 */
class OpIterator {

	/**
	 * The ops to walk over.
	 *
	 * @var stdClass[]
	 */
	public $ops;

	/**
	 * Position of the current op in the list.
	 *
	 * @var int
	 */
	public $index;

	/**
	 * How far into the current op we are, in UTF-16 units.
	 *
	 * @var int
	 */
	public $offset;

	/**
	 * The op whose length is in $cachedLength.
	 *
	 * JavaScript reads the length of a string for free. PHP has to count, so
	 * the count for the current op is kept. Ops are never changed in place,
	 * so the same op object always has the same length.
	 *
	 * @var stdClass|null
	 */
	private $cachedOp = null;

	/**
	 * The length of $cachedOp.
	 *
	 * @var int|float
	 */
	private $cachedLength = 0;

	/**
	 * Constructor.
	 *
	 * @param array $ops The ops, as stdClass objects or PHP arrays.
	 */
	public function __construct( array $ops ) {
		$this->ops    = array();
		$this->index  = 0;
		$this->offset = 0;

		foreach ( $ops as $op ) {
			if ( ! $op instanceof stdClass ) {
				$op = Util::normalizeOp( $op );
			}

			$this->ops[] = $op;
		}
	}

	/**
	 * Tells if any op is left.
	 *
	 * @return bool True when there is more to read.
	 */
	public function hasNext(): bool {
		return $this->peekLength() < INF;
	}

	/**
	 * Returns the next op, or the next part of it.
	 *
	 * @throws EncodingException When the cut is inside one character.
	 *
	 * @param int|float|null $length Maximum length to take. The whole rest of the op when left out.
	 * @return stdClass The op, or `{ retain: INF }` when nothing is left.
	 */
	public function next( $length = null ): stdClass {
		if ( ! Util::isTruthy( $length ) ) {
			$length = INF;
		}

		$nextOp = $this->ops[ $this->index ] ?? null;

		if ( null !== $nextOp ) {
			$offset   = $this->offset;
			$opLength = $this->opLength( $nextOp );

			if ( $length >= $opLength - $offset ) {
				$length       = $opLength - $offset;
				$this->index += 1;
				$this->offset = 0;
			} else {
				$this->offset += $length;
			}

			$retOp = new stdClass();

			if ( Util::isNumber( $nextOp->delete ?? null ) ) {
				$retOp->delete = $length;

				return $retOp;
			}

			if ( Util::isTruthy( $nextOp->attributes ?? null ) ) {
				$retOp->attributes = $nextOp->attributes;
			}

			$retain = $nextOp->retain ?? null;
			$insert = $nextOp->insert ?? null;

			if ( Util::isNumber( $retain ) ) {
				$retOp->retain = $length;
			} elseif ( Util::isObject( $retain ) ) {
				// offset should === 0, length should === 1.
				$retOp->retain = $retain;
			} elseif ( is_string( $insert ) ) {
				$retOp->insert = Utf16::substr( $insert, $offset, $length );
			} elseif ( property_exists( $nextOp, 'insert' ) ) {
				// offset should === 0, length should === 1.
				$retOp->insert = $insert;
			}

			return $retOp;
		}

		$retOp         = new stdClass();
		$retOp->retain = INF;

		return $retOp;
	}

	/**
	 * Returns the current op without moving on.
	 *
	 * @return stdClass|null The op, or null when nothing is left.
	 */
	public function peek(): ?stdClass {
		return $this->ops[ $this->index ] ?? null;
	}

	/**
	 * Returns the length left in the current op.
	 *
	 * @return int|float The length, or INF when nothing is left.
	 */
	public function peekLength() {
		$op = $this->ops[ $this->index ] ?? null;

		if ( null !== $op ) {
			// Should never return 0 if our index is being managed correctly.
			return $this->opLength( $op ) - $this->offset;
		}

		return INF;
	}

	/**
	 * Returns Op::length() for an op, counting only once per op.
	 *
	 * @param stdClass $op The op.
	 * @return int|float The length.
	 */
	private function opLength( stdClass $op ) {
		if ( $this->cachedOp !== $op ) {
			$this->cachedOp     = $op;
			$this->cachedLength = Op::length( $op );
		}

		return $this->cachedLength;
	}

	/**
	 * Returns the type of the current op.
	 *
	 * @return string One of 'insert', 'delete' or 'retain'. 'retain' when nothing is left.
	 */
	public function peekType(): string {
		$op = $this->ops[ $this->index ] ?? null;

		if ( null !== $op ) {
			$retain = $op->retain ?? null;

			if ( Util::isNumber( $op->delete ?? null ) ) {
				return 'delete';
			} elseif ( Util::isNumber( $retain ) || Util::isObject( $retain ) ) {
				return 'retain';
			}

			return 'insert';
		}

		return 'retain';
	}

	/**
	 * Returns everything that is left, without moving on.
	 *
	 * @return stdClass[] The ops that are left.
	 */
	public function rest(): array {
		if ( ! $this->hasNext() ) {
			return array();
		} elseif ( 0 === $this->offset ) {
			return array_slice( $this->ops, $this->index );
		}

		$offset       = $this->offset;
		$index        = $this->index;
		$next         = $this->next();
		$rest         = array_slice( $this->ops, $this->index );
		$this->offset = $offset;
		$this->index  = $index;

		return array_merge( array( $next ), $rest );
	}
}

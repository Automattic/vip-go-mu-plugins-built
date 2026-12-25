<?php
/**
 * Delta class.
 *
 * @package Automattic\Delta
 */

namespace Automattic\Delta;

use RuntimeException;
use stdClass;

/**
 * Port of Delta.ts from quill-delta 5.1.0.
 *
 * The method names, the order of the code, and the "change this object" or
 * "return a new object" behavior of each method follow the JavaScript source,
 * so the two files can be read side by side.
 *
 * `diff()` is not ported. See the README.
 */
class Delta {

	/**
	 * Registered embed handlers, by embed type.
	 *
	 * @var EmbedHandler[]
	 */
	private static $handlers = array();

	/**
	 * The ops of this Delta. Each op is a stdClass.
	 *
	 * @var stdClass[]
	 */
	public $ops = array();

	/**
	 * Registers a handler for one type of embed.
	 *
	 * @param string       $embedType The embed type, the first key of the embed.
	 * @param EmbedHandler $handler   The handler.
	 * @return void
	 */
	public static function registerEmbed( string $embedType, EmbedHandler $handler ): void {
		self::$handlers[ $embedType ] = $handler;
	}

	/**
	 * Removes the handler for one type of embed.
	 *
	 * @param string $embedType The embed type.
	 * @return void
	 */
	public static function unregisterEmbed( string $embedType ): void {
		unset( self::$handlers[ $embedType ] );
	}

	/**
	 * Returns the handler for one type of embed.
	 *
	 * @throws RuntimeException When no handler is registered for the type.
	 *
	 * @param string $embedType The embed type.
	 * @return EmbedHandler The handler.
	 */
	private static function getHandler( string $embedType ): EmbedHandler {
		$handler = self::$handlers[ $embedType ] ?? null;

		if ( null === $handler ) {
			throw new RuntimeException( 'no handlers for embed type "' . $embedType . '"' );
		}

		return $handler;
	}

	/**
	 * Port of the `getEmbedTypeAndData` function in Delta.ts.
	 *
	 * The JavaScript function takes two values, and either may be
	 * `undefined`. PHP has no `undefined`, so this takes the two ops and the
	 * key to read from each.
	 *
	 * @throws RuntimeException When a value is not an embed, or the embed types differ.
	 *
	 * @param stdClass $aOp  The op that holds the first value.
	 * @param string   $aKey 'insert' or 'retain'.
	 * @param stdClass $bOp  The op that holds the second value.
	 * @param string   $bKey 'insert' or 'retain'.
	 * @return array The embed type, the first embed data, the second embed data.
	 */
	private static function getEmbedTypeAndData( stdClass $aOp, string $aKey, stdClass $bOp, string $bKey ): array {
		$a = $aOp->{$aKey} ?? null;
		$b = $bOp->{$bKey} ?? null;

		if ( ! $a instanceof stdClass ) {
			throw new RuntimeException( 'cannot retain a ' . self::typeOfKey( $aOp, $aKey ) );
		}

		if ( ! $b instanceof stdClass ) {
			throw new RuntimeException( 'cannot retain a ' . self::typeOfKey( $bOp, $bKey ) );
		}

		$embedType = Util::firstKey( $a );
		$otherType = Util::firstKey( $b );

		if ( null === $embedType || '' === $embedType || $embedType !== $otherType ) {
			throw new RuntimeException(
				'embed types not matched: ' . ( $embedType ?? 'undefined' ) . ' != ' . ( $otherType ?? 'undefined' )
			);
		}

		return array( $embedType, $a->{$embedType}, $b->{$embedType} );
	}

	/**
	 * Port of `typeof op[key]`, for error messages.
	 *
	 * @param stdClass $op  The op.
	 * @param string   $key The key to read.
	 * @return string The JavaScript type name.
	 */
	private static function typeOfKey( stdClass $op, string $key ): string {
		if ( ! property_exists( $op, $key ) ) {
			return 'undefined';
		}

		return Util::typeOf( $op->{$key} );
	}

	/**
	 * Builds a Delta around ops that are already in the internal shape.
	 *
	 * The JavaScript code calls `new Delta( ops )` for this. The public
	 * constructor in PHP checks and copies its input, which is not needed for
	 * ops the library made itself.
	 *
	 * @param stdClass[] $ops The ops.
	 * @return Delta The new Delta.
	 */
	private static function fromOps( array $ops ): Delta {
		$delta      = new self();
		$delta->ops = $ops;

		return $delta;
	}

	/**
	 * Tells if a value is a map with at least one key. Port of:
	 * `attributes != null && typeof attributes === 'object' && Object.keys( attributes ).length > 0`
	 *
	 * @param mixed $attributes The value.
	 * @return bool True for a map that is not empty.
	 */
	private static function hasKeys( $attributes ): bool {
		if ( is_array( $attributes ) ) {
			return count( $attributes ) > 0;
		}

		return $attributes instanceof stdClass && ! Util::isEmpty( $attributes );
	}

	/**
	 * Constructor.
	 *
	 * Accepts a list of ops, an object or array with an `ops` list, or
	 * another Delta. Anything else gives an empty Delta, as in JavaScript.
	 *
	 * Unlike JavaScript, the ops are copied. Later changes to the input do
	 * not reach this Delta.
	 *
	 * @param Delta|stdClass|array|null $ops The ops.
	 */
	public function __construct( $ops = null ) {
		$list = array();

		if ( $ops instanceof self ) {
			$list = $ops->ops;
		} elseif ( $ops instanceof stdClass ) {
			if ( is_array( $ops->ops ?? null ) ) {
				$list = $ops->ops;
			}
		} elseif ( is_array( $ops ) ) {
			if ( array_key_exists( 'ops', $ops ) ) {
				if ( is_array( $ops['ops'] ) ) {
					$list = $ops['ops'];
				}
			} elseif ( count( array_filter( array_keys( $ops ), 'is_string' ) ) === 0 ) {
				$list = $ops;
			}
		}

		foreach ( $list as $op ) {
			$this->ops[] = Util::normalizeOp( $op );
		}
	}

	/**
	 * Adds an insert op. Changes this Delta.
	 *
	 * @param string|stdClass|array $arg        The text, or an embed as a map.
	 * @param stdClass|array|null   $attributes The attributes.
	 * @return $this
	 */
	public function insert( $arg, $attributes = null ): self {
		$newOp = new stdClass();

		if ( is_string( $arg ) && '' === $arg ) {
			return $this;
		}

		$newOp->insert = $arg;

		if ( self::hasKeys( $attributes ) ) {
			$newOp->attributes = $attributes;
		}

		return $this->push( $newOp );
	}

	/**
	 * Adds a delete op. Changes this Delta.
	 *
	 * @param int $length How much to delete, in UTF-16 units.
	 * @return $this
	 */
	public function delete( int $length ): self {
		if ( $length <= 0 ) {
			return $this;
		}

		$newOp         = new stdClass();
		$newOp->delete = $length;

		return $this->push( $newOp );
	}

	/**
	 * Adds a retain op. Changes this Delta.
	 *
	 * @param int|stdClass|array  $length     How much to keep, in UTF-16 units, or an embed change as a map.
	 * @param stdClass|array|null $attributes The attributes.
	 * @return $this
	 */
	public function retain( $length, $attributes = null ): self {
		if ( Util::isNumber( $length ) && $length <= 0 ) {
			return $this;
		}

		$newOp         = new stdClass();
		$newOp->retain = $length;

		if ( self::hasKeys( $attributes ) ) {
			$newOp->attributes = $attributes;
		}

		return $this->push( $newOp );
	}

	/**
	 * Adds an op and merges it with the last op when possible. Changes this
	 * Delta.
	 *
	 * The op is copied first, so the caller cannot change this Delta later
	 * through the value passed in.
	 *
	 * @param stdClass|array $newOp The op.
	 * @return $this
	 */
	public function push( $newOp ): self {
		$index  = count( $this->ops );
		$lastOp = $this->ops[ $index - 1 ] ?? null;
		$newOp  = Util::normalizeOp( $newOp ); // Port of cloneDeep( newOp ).

		if ( null !== $lastOp ) {
			if ( Util::isNumber( $newOp->delete ?? null ) && Util::isNumber( $lastOp->delete ?? null ) ) {
				$merged                  = new stdClass();
				$merged->delete          = $lastOp->delete + $newOp->delete;
				$this->ops[ $index - 1 ] = $merged;

				return $this;
			}

			// Since it does not matter if we insert before or after deleting at the same index,
			// always prefer to insert first.
			if ( Util::isNumber( $lastOp->delete ?? null ) && isset( $newOp->insert ) ) {
				--$index;
				$lastOp = $this->ops[ $index - 1 ] ?? null;

				if ( null === $lastOp ) {
					array_unshift( $this->ops, $newOp );

					return $this;
				}
			}

			if ( Util::isEqualAt( $newOp, $lastOp, 'attributes' ) ) {
				if ( is_string( $newOp->insert ?? null ) && is_string( $lastOp->insert ?? null ) ) {
					$merged         = new stdClass();
					$merged->insert = $lastOp->insert . $newOp->insert;

					if ( property_exists( $newOp, 'attributes' ) ) {
						$merged->attributes = $newOp->attributes;
					}

					$this->ops[ $index - 1 ] = $merged;

					return $this;
				} elseif ( Util::isNumber( $newOp->retain ?? null ) && Util::isNumber( $lastOp->retain ?? null ) ) {
					$merged         = new stdClass();
					$merged->retain = $lastOp->retain + $newOp->retain;

					if ( property_exists( $newOp, 'attributes' ) ) {
						$merged->attributes = $newOp->attributes;
					}

					$this->ops[ $index - 1 ] = $merged;

					return $this;
				}
			}
		}

		if ( count( $this->ops ) === $index ) {
			$this->ops[] = $newOp;
		} else {
			array_splice( $this->ops, $index, 0, array( $newOp ) );
		}

		return $this;
	}

	/**
	 * Removes a last retain op that has no attributes. Changes this Delta.
	 *
	 * @return $this
	 */
	public function chop(): self {
		$lastOp = $this->ops[ count( $this->ops ) - 1 ] ?? null;

		if ( null !== $lastOp && Util::isNumber( $lastOp->retain ?? null ) && ! Util::isTruthy( $lastOp->attributes ?? null ) ) {
			array_pop( $this->ops );
		}

		return $this;
	}

	/**
	 * Returns the ops for which the callback returns true.
	 *
	 * @param callable $predicate Called with the op and its index.
	 * @return stdClass[] The ops that passed.
	 */
	public function filter( callable $predicate ): array {
		$passed = array();

		foreach ( $this->ops as $index => $op ) {
			if ( $predicate( $op, $index ) ) {
				$passed[] = $op;
			}
		}

		return $passed;
	}

	/**
	 * Calls the callback for each op.
	 *
	 * @param callable $predicate Called with the op and its index.
	 * @return void
	 */
	public function forEach( callable $predicate ): void {
		foreach ( $this->ops as $index => $op ) {
			$predicate( $op, $index );
		}
	}

	/**
	 * Returns what the callback returns for each op.
	 *
	 * @param callable $predicate Called with the op and its index.
	 * @return array The returned values.
	 */
	public function map( callable $predicate ): array {
		$mapped = array();

		foreach ( $this->ops as $index => $op ) {
			$mapped[] = $predicate( $op, $index );
		}

		return $mapped;
	}

	/**
	 * Splits the ops in two lists: those that pass and those that fail.
	 *
	 * @param callable $predicate Called with the op.
	 * @return array A list with two lists of ops: passed, then failed.
	 */
	public function partition( callable $predicate ): array {
		$passed = array();
		$failed = array();

		foreach ( $this->ops as $op ) {
			if ( $predicate( $op ) ) {
				$passed[] = $op;
			} else {
				$failed[] = $op;
			}
		}

		return array( $passed, $failed );
	}

	/**
	 * Reduces the ops to one value.
	 *
	 * @param callable $predicate    Called with the value so far, the op, and its index.
	 * @param mixed    $initialValue The value to start with.
	 * @return mixed The final value.
	 */
	public function reduce( callable $predicate, $initialValue ) {
		$accum = $initialValue;

		foreach ( $this->ops as $index => $op ) {
			$accum = $predicate( $accum, $op, $index );
		}

		return $accum;
	}

	/**
	 * Returns how much this Delta changes the length of a document.
	 *
	 * @return int The change in length, in UTF-16 units.
	 */
	public function changeLength() {
		return $this->reduce(
			function ( $length, $elem ) {
				if ( Util::isTruthy( $elem->insert ?? null ) ) {
					return $length + Op::length( $elem );
				} elseif ( Util::isTruthy( $elem->delete ?? null ) ) {
					return $length - $elem->delete;
				}

				return $length;
			},
			0
		);
	}

	/**
	 * Returns the total length of all ops.
	 *
	 * @return int The length, in UTF-16 units.
	 */
	public function length() {
		return $this->reduce(
			function ( $length, $elem ) {
				return $length + Op::length( $elem );
			},
			0
		);
	}

	/**
	 * Returns a part of this Delta as a new Delta.
	 *
	 * @throws EncodingException When a cut is inside one character.
	 *
	 * @param int       $start Start offset, in UTF-16 units.
	 * @param int|float $end   End offset, in UTF-16 units. To the end when left out.
	 * @return Delta The part.
	 */
	public function slice( int $start = 0, $end = INF ): Delta {
		$ops   = array();
		$iter  = new OpIterator( $this->ops );
		$index = 0;

		while ( $index < $end && $iter->hasNext() ) {
			if ( $index < $start ) {
				$nextOp = $iter->next( $start - $index );
			} else {
				$nextOp = $iter->next( $end - $index );
				$ops[]  = $nextOp;
			}

			$index += Op::length( $nextOp );
		}

		return self::fromOps( $ops );
	}

	/**
	 * Returns a new Delta that does what this Delta does, followed by what
	 * the other Delta does.
	 *
	 * @throws EncodingException When a cut is inside one character.
	 * @throws RuntimeException  When an embed is retained with an embed and they do not match.
	 *
	 * @param Delta $other The Delta to apply after this one.
	 * @return Delta The composed Delta.
	 */
	public function compose( Delta $other ): Delta {
		$thisIter   = new OpIterator( $this->ops );
		$otherIter  = new OpIterator( $other->ops );
		$ops        = array();
		$firstOther = $otherIter->peek();

		if ( null !== $firstOther && Util::isNumber( $firstOther->retain ?? null ) && ! isset( $firstOther->attributes ) ) {
			$firstLeft = $firstOther->retain;

			while ( 'insert' === $thisIter->peekType() && $thisIter->peekLength() <= $firstLeft ) {
				$firstLeft -= $thisIter->peekLength();
				$ops[]      = $thisIter->next();
			}

			if ( $firstOther->retain - $firstLeft > 0 ) {
				$otherIter->next( $firstOther->retain - $firstLeft );
			}
		}

		$delta = self::fromOps( $ops );

		while ( $thisIter->hasNext() || $otherIter->hasNext() ) {
			if ( 'insert' === $otherIter->peekType() ) {
				$delta->push( $otherIter->next() );
			} elseif ( 'delete' === $thisIter->peekType() ) {
				$delta->push( $thisIter->next() );
			} else {
				$length      = min( $thisIter->peekLength(), $otherIter->peekLength() );
				$thisOp      = $thisIter->next( $length );
				$otherOp     = $otherIter->next( $length );
				$thisRetain  = $thisOp->retain ?? null;
				$otherRetain = $otherOp->retain ?? null;

				if ( Util::isTruthy( $otherRetain ) ) {
					$newOp = new stdClass();

					if ( Util::isNumber( $thisRetain ) ) {
						if ( Util::isNumber( $otherRetain ) ) {
							$newOp->retain = $length;
						} else {
							$newOp->retain = $otherRetain;
						}
					} elseif ( Util::isNumber( $otherRetain ) ) {
						if ( null === $thisRetain ) {
							if ( property_exists( $thisOp, 'insert' ) ) {
								$newOp->insert = $thisOp->insert;
							}
						} else {
							$newOp->retain = $thisRetain;
						}
					} else {
						$action = 'retain';

						if ( null === $thisRetain ) {
							$action = 'insert';
						}

						list( $embedType, $thisData, $otherData ) = self::getEmbedTypeAndData( $thisOp, $action, $otherOp, 'retain' );

						$handler             = self::getHandler( $embedType );
						$embed               = new stdClass();
						$embed->{$embedType} = Util::normalizeValue(
							$handler->compose( $thisData, $otherData, 'retain' === $action )
						);
						$newOp->{$action}    = $embed;
					}

					// Preserve null when composing with a retain, otherwise remove it for inserts.
					$attributes = AttributeMap::compose(
						$thisOp->attributes ?? null,
						$otherOp->attributes ?? null,
						Util::isNumber( $thisRetain )
					);

					if ( null !== $attributes ) {
						$newOp->attributes = $attributes;
					}

					$delta->push( $newOp );

					// Optimization if rest of other is just retain.
					if ( ! $otherIter->hasNext() && Util::isEqual( $delta->ops[ count( $delta->ops ) - 1 ], $newOp ) ) {
						$rest = self::fromOps( $thisIter->rest() );

						return $delta->concat( $rest )->chop();
					}

					// Other op should be delete, we could be an insert or retain.
					// Insert + delete cancels out.
				} elseif ( Util::isNumber( $otherOp->delete ?? null ) && ( Util::isNumber( $thisRetain ) || Util::isObject( $thisRetain ) ) ) {
					$delta->push( $otherOp );
				}
			}
		}

		return $delta->chop();
	}

	/**
	 * Returns a new Delta with the ops of the other Delta added at the end.
	 *
	 * @param Delta $other The Delta to add.
	 * @return Delta The joined Delta.
	 */
	public function concat( Delta $other ): Delta {
		$delta = self::fromOps( $this->ops );

		if ( count( $other->ops ) > 0 ) {
			$delta->push( $other->ops[0] );
			$delta->ops = array_merge( $delta->ops, array_slice( $other->ops, 1 ) );
		}

		return $delta;
	}

	/**
	 * Calls the callback for each line of a document.
	 *
	 * The callback gets the line as a Delta, the attributes of the newline
	 * as a stdClass, and the line number. Return false to stop.
	 *
	 * @throws EncodingException When a cut is inside one character.
	 *
	 * @param callable $predicate Called for each line.
	 * @param string   $newline   The newline text.
	 * @return void
	 */
	public function eachLine( callable $predicate, string $newline = "\n" ): void {
		$iter = new OpIterator( $this->ops );
		$line = new self();
		$i    = 0;

		while ( $iter->hasNext() ) {
			if ( 'insert' !== $iter->peekType() ) {
				return;
			}

			$thisOp = $iter->peek();
			$start  = Op::length( $thisOp ) - $iter->peekLength();
			$index  = -1;

			if ( is_string( $thisOp->insert ?? null ) ) {
				$index = Utf16::indexOf( $thisOp->insert, $newline, $start ) - $start;
			}

			if ( $index < 0 ) {
				$line->push( $iter->next() );
			} elseif ( $index > 0 ) {
				$line->push( $iter->next( $index ) );
			} else {
				$attributes = $iter->next( 1 )->attributes ?? null;

				if ( ! Util::isTruthy( $attributes ) ) {
					$attributes = new stdClass();
				}

				if ( false === $predicate( $line, $attributes, $i ) ) {
					return;
				}

				++$i;
				$line = new self();
			}
		}

		if ( $line->length() > 0 ) {
			$predicate( $line, new stdClass(), $i );
		}
	}

	/**
	 * Returns a new Delta that undoes this Delta on the given base document.
	 *
	 * @throws EncodingException When a cut is inside one character.
	 * @throws RuntimeException  When an embed change has no matching embed in the base.
	 *
	 * @param Delta $base The document before this Delta was applied.
	 * @return Delta The inverted Delta.
	 */
	public function invert( Delta $base ): Delta {
		$inverted = new self();

		$this->reduce(
			function ( $baseIndex, $op ) use ( $base, $inverted ) {
				$retain = $op->retain ?? null;
				$delete = $op->delete ?? null;

				if ( Util::isTruthy( $op->insert ?? null ) ) {
					$inverted->delete( Op::length( $op ) );
				} elseif ( Util::isNumber( $retain ) && ! isset( $op->attributes ) ) {
					$inverted->retain( $retain );

					return $baseIndex + $retain;
				} elseif ( Util::isTruthy( $delete ) || Util::isNumber( $retain ) ) {
					$length = $retain;

					if ( Util::isTruthy( $delete ) ) {
						$length = $delete;
					}

					$slice = $base->slice( $baseIndex, $baseIndex + $length );

					$slice->forEach(
						function ( $baseOp ) use ( $op, $inverted ) {
							if ( Util::isTruthy( $op->delete ?? null ) ) {
								$inverted->push( $baseOp );
							} elseif ( Util::isTruthy( $op->retain ?? null ) && Util::isTruthy( $op->attributes ?? null ) ) {
								$inverted->retain(
									Op::length( $baseOp ),
									AttributeMap::invert( $op->attributes, $baseOp->attributes ?? null )
								);
							}
						}
					);

					return $baseIndex + $length;
				} elseif ( Util::isObject( $retain ) ) {
					$slice  = $base->slice( $baseIndex, $baseIndex + 1 );
					$baseOp = ( new OpIterator( $slice->ops ) )->next();

					list( $embedType, $opData, $baseOpData ) = self::getEmbedTypeAndData( $op, 'retain', $baseOp, 'insert' );

					$handler             = self::getHandler( $embedType );
					$embed               = new stdClass();
					$embed->{$embedType} = Util::normalizeValue( $handler->invert( $opData, $baseOpData ) );

					$inverted->retain(
						$embed,
						AttributeMap::invert( $op->attributes ?? null, $baseOp->attributes ?? null )
					);

					return $baseIndex + 1;
				}

				return $baseIndex;
			},
			0
		);

		return $inverted->chop();
	}

	/**
	 * Transforms a Delta or a position against this Delta.
	 *
	 * Given a Delta that was made at the same time as this one, returns the
	 * new Delta to apply after this one. Given a number, works as
	 * transformPosition().
	 *
	 * @throws RuntimeException When two embed changes of one type meet and no handler is registered.
	 *
	 * @param Delta|int $arg      The other Delta, or a position.
	 * @param bool      $priority True when this Delta wins a tie.
	 * @return Delta|int The transformed Delta, or the transformed position.
	 */
	public function transform( $arg, bool $priority = false ) {
		if ( Util::isNumber( $arg ) ) {
			return $this->transformPosition( $arg, $priority );
		}

		$other     = $arg;
		$thisIter  = new OpIterator( $this->ops );
		$otherIter = new OpIterator( $other->ops );
		$delta     = new self();

		while ( $thisIter->hasNext() || $otherIter->hasNext() ) {
			if ( 'insert' === $thisIter->peekType() && ( $priority || 'insert' !== $otherIter->peekType() ) ) {
				$delta->retain( Op::length( $thisIter->next() ) );
			} elseif ( 'insert' === $otherIter->peekType() ) {
				$delta->push( $otherIter->next() );
			} else {
				$length  = min( $thisIter->peekLength(), $otherIter->peekLength() );
				$thisOp  = $thisIter->next( $length );
				$otherOp = $otherIter->next( $length );

				if ( Util::isTruthy( $thisOp->delete ?? null ) ) {
					// Our delete either makes their delete redundant or removes their retain.
					continue;
				} elseif ( Util::isTruthy( $otherOp->delete ?? null ) ) {
					$delta->push( $otherOp );
				} else {
					$thisData        = $thisOp->retain ?? null;
					$otherData       = $otherOp->retain ?? null;
					$transformedData = $length;

					if ( Util::isObject( $otherData ) ) {
						$transformedData = $otherData;
					}

					if ( $thisData instanceof stdClass && $otherData instanceof stdClass ) {
						$embedType = Util::firstKey( $thisData );

						if ( Util::firstKey( $otherData ) === $embedType ) {
							// Two empty embeds have the type `undefined` in JavaScript.
							$embedType = $embedType ?? 'undefined';
							$handler   = self::getHandler( $embedType );

							$transformedData               = new stdClass();
							$transformedData->{$embedType} = Util::normalizeValue(
								$handler->transform( $thisData->{$embedType}, $otherData->{$embedType}, $priority )
							);
						}
					}

					// We retain either their retain or insert.
					$delta->retain(
						$transformedData,
						AttributeMap::transform(
							$thisOp->attributes ?? null,
							$otherOp->attributes ?? null,
							$priority
						)
					);
				}
			}
		}

		return $delta->chop();
	}

	/**
	 * Transforms a position against this Delta.
	 *
	 * @param int  $index    The position, in UTF-16 units.
	 * @param bool $priority True when an insert at the position does not move it.
	 * @return int The new position.
	 */
	public function transformPosition( int $index, bool $priority = false ): int {
		$thisIter = new OpIterator( $this->ops );
		$offset   = 0;

		while ( $thisIter->hasNext() && $offset <= $index ) {
			$length   = $thisIter->peekLength();
			$nextType = $thisIter->peekType();
			$thisIter->next();

			if ( 'delete' === $nextType ) {
				$index -= min( $length, $index - $offset );
				continue;
			} elseif ( 'insert' === $nextType && ( $offset < $index || ! $priority ) ) {
				$index += $length;
			}

			$offset += $length;
		}

		return $index;
	}
}

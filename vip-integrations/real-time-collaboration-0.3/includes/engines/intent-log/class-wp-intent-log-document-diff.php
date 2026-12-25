<?php
/**
 * Intent-log: the edits that turn one document into another.
 *
 * @package WPRealTimeCollaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Intent_Log_Document_Diff' ) ) {
	/**
	 * Compares the document a writer started from with the document it
	 * sends back, and gives the difference as ordinary edits.
	 *
	 * Blocks are matched by their `syncId`. A changed text becomes one
	 * `edit_text` that keeps the words the writer left alone, so a person
	 * who typed in the same paragraph meanwhile keeps their words too.
	 * Each edit applies on top of the ones before it, as the edits of one
	 * request must.
	 *
	 * @since 0.0.3
	 */
	class WP_Intent_Log_Document_Diff {

		/**
		 * The edits that turn the base document into the new block list.
		 *
		 * @since 0.0.3
		 *
		 * @param array $base_doc Engine document the writer started from.
		 * @param array $specs    The writer's blocks, from
		 *                        WP_Intent_Log_Engine::blocks_to_specs().
		 * @return array<int, array{type: string, payload: array}> Edits, in order.
		 */
		public static function to_intents( array $base_doc, array $specs ): array {
			$base_map = array();
			$new_map  = array();
			self::flatten( $base_map, is_array( $base_doc['root'] ?? null ) ? $base_doc['root'] : array(), null );
			self::flatten( $new_map, $specs, null );

			$intents = array();

			/*
			 * The order of the blocks under each parent, as it is after the
			 * edits made so far. Blocks the writer removed are left out, so
			 * a block is not moved only because its neighbour went away.
			 */
			$order     = array();
			$parent_of = array();
			foreach ( $base_map as $id => $info ) {
				if ( isset( $new_map[ $id ] ) ) {
					$order[ (string) $info['parent'] ][] = (string) $id;
					$parent_of[ (string) $id ]           = $info['parent'];
				}
			}
			$place = static function ( string $id, ?string $parent_id, ?string $after ) use ( &$order, &$parent_of ): void {
				$key  = (string) $parent_id;
				$list = $order[ $key ] ?? array();
				$at   = null === $after ? false : array_search( $after, $list, true );
				array_splice( $list, false === $at ? 0 : $at + 1, 0, array( $id ) );
				$order[ $key ]    = $list;
				$parent_of[ $id ] = $parent_id;
			};

			foreach ( $new_map as $id => $info ) {
				$id = (string) $id;
				if ( ! isset( $base_map[ $id ] ) ) {
					// A new block carries its inner blocks. The blocks come
					// in document order, so the block it follows is there.
					if ( null === $info['parent'] || isset( $base_map[ $info['parent'] ] ) ) {
						$intents[] = array(
							'type'    => 'insert_block',
							'payload' => array(
								'block'          => $info['node'],
								'parentId'       => $info['parent'],
								'afterSiblingId' => $info['after'],
							),
						);
					}
					$place( $id, $info['parent'], $info['after'] );
					continue;
				}

				$base_node = $base_map[ $id ]['node'];
				$new_node  = $info['node'];
				$versions  = is_array( $base_node['attrVersions'] ?? null ) ? $base_node['attrVersions'] : array();

				$intents = array_merge(
					$intents,
					self::field_intents(
						$id,
						'content',
						self::field_of( $base_node, 'content' ),
						self::field_of( $new_node, 'content' ),
						(int) ( $versions['content'] ?? 0 )
					)
				);

				// Settings, and the block's wrapper element (`_wrapper`): the
				// writer sent the whole markup, so its element is the one
				// that fits its settings. The block's id is not the
				// writer's to change.
				$base_attrs = is_array( $base_node['attrs'] ?? null ) ? $base_node['attrs'] : array();
				$new_attrs  = is_array( $new_node['attrs'] ?? null ) ? $new_node['attrs'] : array();
				unset( $base_attrs['metadata'], $new_attrs['metadata'] );
				foreach ( $new_attrs as $key => $value ) {
					if ( array_key_exists( $key, $base_attrs ) && wp_json_encode( $base_attrs[ $key ] ) === wp_json_encode( $value ) ) {
						continue;
					}
					$intents[] = array(
						'type'    => 'set_attr',
						'payload' => array(
							'syncId'      => $id,
							'key'         => (string) $key,
							'value'       => $value,
							'seenVersion' => (int) ( $versions[ $key ] ?? 0 ),
						),
					);
				}
				foreach ( array_keys( $base_attrs ) as $key ) {
					if ( array_key_exists( $key, $new_attrs ) ) {
						continue;
					}
					$intents[] = array(
						'type'    => 'remove_attr',
						'payload' => array(
							'syncId'      => $id,
							'key'         => (string) $key,
							'seenVersion' => (int) ( $versions[ $key ] ?? 0 ),
						),
					);
				}

				// A block that changed its place.
				$siblings = $order[ (string) $parent_of[ $id ] ] ?? array();
				$at       = array_search( $id, $siblings, true );
				$before   = false !== $at && $at > 0 ? $siblings[ $at - 1 ] : null;
				if ( $info['parent'] !== $parent_of[ $id ] || $info['after'] !== $before ) {
					$intents[] = array(
						'type'    => 'move_block',
						'payload' => array(
							'syncId'         => $id,
							'newParentId'    => $info['parent'],
							'afterSiblingId' => $info['after'],
						),
					);
					if ( false !== $at ) {
						array_splice( $siblings, $at, 1 );
						$order[ (string) $parent_of[ $id ] ] = $siblings;
					}
					$place( $id, $info['parent'], $info['after'] );
				}
			}

			// Removed blocks, last, so a block the writer moved out of a
			// removed block is out before its old parent goes. A removed
			// block takes the inner blocks it still has along.
			foreach ( $base_map as $id => $info ) {
				if ( isset( $new_map[ $id ] ) ) {
					continue;
				}
				if ( null !== $info['parent'] && ! isset( $new_map[ $info['parent'] ] ) ) {
					continue;
				}
				$intents[] = array(
					'type'    => 'remove_block',
					'payload' => array( 'syncId' => (string) $id ),
				);
			}

			return $intents;
		}

		/**
		 * Gives every block that has no `metadata.syncId` a new one. Such
		 * a block is new: the writer added it.
		 *
		 * Without this the engine would name the block after its place in
		 * the document, and a block that was at that place when the room
		 * began can have the same name.
		 *
		 * @since 0.0.3
		 *
		 * @param array $blocks Output of parse_blocks().
		 * @return array The blocks, each named.
		 */
		public static function name_new_blocks( array $blocks ): array {
			foreach ( $blocks as $index => $block ) {
				if ( empty( $block['blockName'] ) ) {
					continue;
				}
				$attrs   = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				$sync_id = $attrs['metadata']['syncId'] ?? null;
				if ( ! WP_Intent_Log_Document::is_block_id( $sync_id ) ) {
					$attrs['metadata']           = is_array( $attrs['metadata'] ?? null ) ? $attrs['metadata'] : array();
					$attrs['metadata']['syncId'] = wp_generate_uuid4();
				}
				$block['attrs']       = $attrs;
				$block['innerBlocks'] = self::name_new_blocks( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() );
				$blocks[ $index ]     = $block;
			}

			return $blocks;
		}

		/**
		 * The steps that turn one text into another, word by word: keep N
		 * units, insert a string, delete N units (see `edit_text`).
		 *
		 * @since 0.0.3
		 *
		 * @param string $from The text before.
		 * @param string $to   The text after.
		 * @return array Steps, in the one form the Delta library writes.
		 *               Empty when the texts are equal or cannot be read.
		 */
		public static function text_ops( string $from, string $to ): array {
			if ( $from === $to ) {
				return array();
			}
			$from_tokens = self::tokens( $from );
			$to_tokens   = self::tokens( $to );
			if ( null === $from_tokens || null === $to_tokens ) {
				return array();
			}

			/*
			 * WordPress's comparison works on lines and strips line breaks
			 * from them. It gets a number for each distinct word instead,
			 * and the words are read back from the two lists by position.
			 */
			$numbers  = array();
			$numbered = static function ( array $tokens ) use ( &$numbers ): array {
				$out = array();
				foreach ( $tokens as $token ) {
					if ( ! isset( $numbers[ $token ] ) ) {
						$numbers[ $token ] = 't' . count( $numbers );
					}
					$out[] = $numbers[ $token ];
				}
				return $out;
			};

			if ( ! class_exists( 'Text_Diff', false ) ) {
				require_once ABSPATH . WPINC . '/wp-diff.php';
			}
			$diff = new Text_Diff( 'native', array( $numbered( $from_tokens ), $numbered( $to_tokens ) ) );

			$ops      = array();
			$from_at  = 0;
			$to_at    = 0;
			$retain   = 0;
			$inserted = '';
			$deleted  = 0;
			$flush    = static function () use ( &$ops, &$retain, &$inserted, &$deleted ): void {
				if ( '' === $inserted && 0 === $deleted ) {
					return;
				}
				if ( $retain > 0 ) {
					$ops[] = array( 'retain' => $retain );
				}
				if ( '' !== $inserted ) {
					$ops[] = array( 'insert' => $inserted );
				}
				if ( $deleted > 0 ) {
					$ops[] = array( 'delete' => $deleted );
				}
				$retain   = 0;
				$inserted = '';
				$deleted  = 0;
			};

			foreach ( $diff->getDiff() as $op ) {
				$orig_count  = is_array( $op->orig ) ? count( $op->orig ) : 0;
				$final_count = is_array( $op->final ) ? count( $op->final ) : 0;
				$orig_text   = implode( '', array_slice( $from_tokens, $from_at, $orig_count ) );
				$final_text  = implode( '', array_slice( $to_tokens, $to_at, $final_count ) );
				$from_at    += $orig_count;
				$to_at      += $final_count;

				if ( $op instanceof Text_Diff_Op_copy ) {
					$flush();
					$retain += WP_Intent_Log_Text_Ops::text_length( $orig_text );
					continue;
				}
				if ( ! ( $op instanceof Text_Diff_Op_add ) ) {
					$deleted += WP_Intent_Log_Text_Ops::text_length( $orig_text );
				}
				if ( ! ( $op instanceof Text_Diff_Op_delete ) ) {
					$inserted .= $final_text;
				}
			}
			$flush();

			return $ops;
		}

		/**
		 * Cuts a text into words, runs of spaces, and single other
		 * characters. Every piece holds whole characters.
		 *
		 * @param string $text The text.
		 * @return string[]|null The pieces, or null when the text is not
		 *                       valid UTF-8.
		 */
		private static function tokens( string $text ): ?array {
			if ( '' === $text ) {
				return array();
			}
			$tokens = preg_split( '/(\s+|[^\p{L}\p{N}\s])/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
			return is_array( $tokens ) ? $tokens : null;
		}

		/**
		 * The edits for one rich-text field of one block.
		 *
		 * @param string $id           The block's syncId.
		 * @param string $name         The field's name.
		 * @param array  $base_field   The field before.
		 * @param array  $new_field    The field after.
		 * @param int    $seen_version The field's version in the base
		 *                             document, for the fallback.
		 * @return array<int, array{type: string, payload: array}> Edits.
		 */
		private static function field_intents( string $id, string $name, array $base_field, array $new_field, int $seen_version ): array {
			$intents = array();
			$after   = $base_field;
			$wanted  = array(
				'text'    => $new_field['text'],
				'formats' => self::spans( $new_field ),
			);

			if ( $base_field['text'] !== $new_field['text'] ) {
				$ops     = self::text_ops( $base_field['text'], $new_field['text'] );
				$applied = array() !== $ops
					&& WP_Intent_Log_Text_Ops::is_valid( $ops )
					&& null === WP_Intent_Log_Text_Ops::apply( $after, $ops )
					&& $after['text'] === $new_field['text'];

				if ( ! $applied ) {
					// The steps could not be worked out. Replace the whole
					// text, which leaves it without formats, and set every
					// format again.
					$intents[] = array(
						'type'    => 'set_text',
						'payload' => array(
							'syncId'      => $id,
							'field'       => $name,
							'newText'     => $new_field['text'],
							'seenVersion' => $seen_version,
						),
					);
					$after     = array(
						'text'    => $new_field['text'],
						'formats' => array(),
					);
				} else {
					$intents[] = array(
						'type'    => 'edit_text',
						'payload' => array(
							'syncId' => $id,
							'field'  => $name,
							'ops'    => $ops,
						),
					);
				}
			}

			/*
			 * Formats. `$after` holds the format ranges as the edit above
			 * leaves them. One more text edit turns off the formats the
			 * writer no longer has and turns on the ones still missing.
			 */
			$format_ops = WP_Intent_Log_Text_Ops::format_change(
				array(
					'text'    => $after['text'],
					'formats' => self::spans( $after ),
				),
				$wanted
			);
			if ( array() !== $format_ops ) {
				$intents[] = array(
					'type'    => 'edit_text',
					'payload' => array(
						'syncId' => $id,
						'field'  => $name,
						'ops'    => $format_ops,
					),
				);
			}

			return $intents;
		}

		/**
		 * One rich-text field of a block, or an empty one.
		 *
		 * @param array  $node A block.
		 * @param string $name The field's name.
		 * @return array{text: string, formats: array} The field.
		 */
		private static function field_of( array $node, string $name ): array {
			$field = is_array( $node['fields'][ $name ] ?? null ) ? $node['fields'][ $name ] : array();
			return array(
				'text'    => (string) ( $field['text'] ?? '' ),
				'formats' => is_array( $field['formats'] ?? null ) ? $field['formats'] : array(),
			);
		}

		/**
		 * A field's format ranges that cover at least one character.
		 *
		 * @param array $field A field.
		 * @return array<int, array{start: int, end: int, format: string}> Ranges.
		 */
		private static function spans( array $field ): array {
			$spans = array();
			foreach ( $field['formats'] as $span ) {
				if ( ! is_array( $span ) || (int) ( $span['end'] ?? 0 ) <= (int) ( $span['start'] ?? 0 ) ) {
					continue;
				}
				$spans[] = array(
					'start'  => (int) $span['start'],
					'end'    => (int) $span['end'],
					'format' => (string) ( $span['format'] ?? '' ),
				);
			}
			return $spans;
		}

		/**
		 * Lists every block of a tree with its parent and the block before
		 * it, in document order.
		 *
		 * @param array       $map       The list, filled by reference.
		 * @param array       $nodes     Blocks that share a parent.
		 * @param string|null $parent_id The parent's syncId.
		 * @return void
		 */
		private static function flatten( array &$map, array $nodes, ?string $parent_id ): void {
			$prev = null;
			foreach ( $nodes as $node ) {
				if ( ! is_array( $node ) || ! is_string( $node['syncId'] ?? null ) ) {
					continue;
				}
				$map[ $node['syncId'] ] = array(
					'node'   => $node,
					'parent' => $parent_id,
					'after'  => $prev,
				);
				self::flatten( $map, is_array( $node['children'] ?? null ) ? $node['children'] : array(), $node['syncId'] );
				$prev = $node['syncId'];
			}
		}
	}
}

<?php
/**
 * Reading state for one document or table cell.
 *
 * @package Content_For_Agents
 */

namespace Content_For_Agents;

/** Tracks the open containers, so new nodes are added to the innermost one. */
final class Markdown_Conversion_Context {
	public ?string $pre_code                      = null;
	public ?string $pre_language                  = null;
	public ?Markdown_Inline_Buffer $inline_buffer = null;

	/** @var array<int, array<string, mixed>> */
	public array $media_stack = array();

	/** @var array<array-key, int> IDs, as keys, of elements that describe the open PRE, such as a code language label. */
	public array $pre_description_ids = array();

	/** Whether the open PRE has collected text other than whitespace. */
	public bool $pre_has_code = false;

	/** @var Markdown_Node[] From the root to the innermost container. */
	private array $open;

	public function __construct( public readonly Markdown_Node $root = new Markdown_Node( 'root' ) ) {
		$this->open = array( $root );
	}

	/** The innermost open container. */
	public function current(): Markdown_Node {
		return $this->open[ array_key_last( $this->open ) ];
	}

	/** Add a leaf, or a container that is filled through another context. */
	public function add( string $kind, string|array $value = '' ): Markdown_Node {
		$node                        = new Markdown_Node( $kind, $value );
		$this->current()->children[] = $node;
		return $node;
	}

	public function open( Markdown_Node $node ): void {
		$this->current()->children[] = $node;
		$this->open[]                = $node;
	}

	/** Close the innermost container if it is of this kind. */
	public function close( string $kind ): void {
		if ( $kind === $this->current()->kind ) {
			array_pop( $this->open );
		} elseif ( 'item' === $kind ) {
			// A stray </li> still separates the text around it.
			$this->add( 'list' === $this->current()->kind ? 'split' : 'blank_line' );
		}
	}

	/** Close a table or caption along with anything left open inside it. */
	public function close_through( string $kind ): void {
		while ( $this->inside( $kind ) ) {
			array_pop( $this->open );
		}
	}

	public function inside( string $kind ): bool {
		return in_array( $kind, array_column( $this->open, 'kind' ), true );
	}

	/** Whether the innermost list has an open item. */
	public function in_list_item(): bool {
		foreach ( array_reverse( $this->open ) as $node ) {
			if ( 'item' === $node->kind || 'list' === $node->kind ) {
				return 'item' === $node->kind;
			}
		}
		return false;
	}
}

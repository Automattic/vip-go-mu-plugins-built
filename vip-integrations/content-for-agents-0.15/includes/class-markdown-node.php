<?php

/**
 * One node of the document read from the HTML.
 *
 * @package Content_For_Agents
 */

declare( strict_types=1 );

namespace Content_For_Agents;

/**
 * A container (root, block, quote, list, item, table, caption or cell) or a leaf
 * such as a run of text or a line boundary. Markdown_Output_Writer renders it.
 */
final class Markdown_Node {
	/** @var Markdown_Node[] */
	public array $children = array();

	/**
	 * @param string                        $kind    What the node is.
	 * @param string|string[]               $value   A leaf's content. A run has its mid-line, line-start and plain text forms.
	 * @param bool                          $ordered Whether a list is numbered.
	 * @param int                           $start   Number of a list's first item.
	 */
	public function __construct(
		public readonly string $kind,
		public readonly string|array $value = '',
		public readonly bool $ordered = false,
		public readonly int $start = 1
	) {}

	/** The text a reader sees, a line per run and per block callback. */
	public function text(): string {
		$lines = array_map(
			static fn( self $child ): string => match ( $child->kind ) {
				'run'      => $child->value[2],
				'callback' => $child->value,
				default    => $child->text(),
			},
			$this->children
		);
		return implode( "\n", array_filter( $lines, static fn( string $line ): bool => '' !== $line ) );
	}
}

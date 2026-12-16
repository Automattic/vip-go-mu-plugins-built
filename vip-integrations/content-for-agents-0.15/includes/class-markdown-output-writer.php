<?php

/**
 * Markdown formatting and output.
 *
 * @package Content_For_Agents
 */

declare( strict_types=1 );

namespace Content_For_Agents;

/**
 * Escapes destinations and titles, delimits code, and writes a Markdown_Node tree.
 */
final class Markdown_Output_Writer {
	/**
	 * Format one run of inline code with a safe delimiter.
	 *
	 * @param string $content Code text.
	 * @return string Markdown code span.
	 */
	public function inline_code_span( string $content ): string {
		$content       = str_replace( array( "\r\n", "\r", "\n" ), ' ', $content );
		$fence         = $this->code_delimiter( $content, 1 );
		$needs_padding = str_starts_with( $content, '`' ) || str_ends_with( $content, '`' )
			|| ( str_starts_with( $content, ' ' ) && str_ends_with( $content, ' ' ) && '' !== trim( $content ) );
		$space         = $needs_padding ? ' ' : '';
		return $fence . $space . $content . $space . $fence;
	}

	/**
	 * Escape plain HTML attribute text used as a Markdown link label.
	 *
	 * @param string $text Visible label text.
	 * @return string Markdown-safe label.
	 */
	public function escape_markdown_link_text( string $text ): string {
		$text = (string) preg_replace( '/\s+/u', ' ', $text );
		return str_replace(
			array( '\\', '[', ']', '*', '_', '~', '`' ),
			array( '\\\\', '\\[', '\\]', '\\*', '\\_', '\\~', '\\`' ),
			$text
		);
	}

	/**
	 * Choose a code delimiter longer than any backtick run in decoded content.
	 *
	 * @param string $content Decoded code content.
	 * @param int    $minimum Minimum delimiter length.
	 * @return string Backtick delimiter.
	 */
	public function code_delimiter( string $content, int $minimum ): string {
		$longest_run = 0;
		if ( str_contains( $content, '`' ) ) {
			preg_match_all( '/`+/', $content, $runs );
			foreach ( $runs[0] as $run ) {
				$longest_run = max( $longest_run, strlen( $run ) );
			}
		}
		return str_repeat( '`', max( $minimum, $longest_run + 1 ) );
	}

	/** Format an optional HTML title attribute for a Markdown image. */
	public function format_markdown_title( string $title ): string {
		$title = trim( (string) preg_replace( '/\s+/u', ' ', $title ) );
		if ( '' === $title ) {
			return '';
		}
		return ' "' . str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), $title ) . '"';
	}

	/**
	 * Escape characters that would terminate a Markdown link destination.
	 *
	 * @param string $url URL from an HTML attribute.
	 * @return string Markdown-safe destination.
	 */
	public function escape_markdown_destination( string $url ): string {
		$url = (string) preg_replace_callback(
			'/[\s<>]/u',
			static function ( array $matches ): string {
				return rawurlencode( $matches[0] );
			},
			$url
		);
		return str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $url );
	}

	/** Write a document tree as Markdown. */
	public function render( Markdown_Node $document ): string {
		return $this->render_node( $document, false )->body();
	}

	/**
	 * Write a container's children.
	 *
	 * @param Markdown_Node $node    Container.
	 * @param bool          $in_item Whether the innermost list around it has an open item.
	 */
	private function render_node( Markdown_Node $node, bool $in_item ): Markdown_Block {
		$block  = new Markdown_Block();
		$number = $node->start - 1;
		$row    = array();
		$rows   = 0;

		foreach ( $node->children as $child ) {
			$before = $block->markdown;
			switch ( $child->kind ) {
				case 'run':
					$block->write( $child->value[ (int) $block->at_line_start() ] );
					break;
				case 'text':
					$block->write( $child->value );
					break;
				case 'newline':
					$block->newline();
					break;
				case 'ensure_newline':
					$block->ensure_newline();
					break;
				case 'blank_line':
					$block->blank_line();
					break;
				case 'split':
					$block->save_text();
					break;
				case 'code':
					$block->separate = true;
					$block->add_block( $child->value );
					break;
				case 'standalone':
					$block->add_block( $child->value );
					break;
				case 'callback':
					if ( 'list' === $node->kind ) {
						++$number;
						$block->add_item( $child->value );
					} else {
						$block->add_block( $child->value );
					}
					break;
				case 'cell':
					$row[] = $this->format_table_cell( $this->render( $child ) );
					break;
				case 'row_end':
					$this->add_table_row( $block, $row, $rows );
					break;
				case 'item':
					$item = $this->render_node( $child, true );
					if ( 'list' !== $node->kind ) {
						$block->add_block( $item->body() );
						break;
					}
					$block->add_item( $this->format_list_item( $node->ordered ? ( ++$number ) . '.' : '-', $item->body() ) );
					$block->loose = $block->loose || $item->separate;
					break;
				default:
					$this->add_container( $block, $child, $in_item );
			}
			if ( $block->markdown !== $before ) {
				$block->after_callback = 'callback' === $child->kind;
			}
		}

		$this->add_table_row( $block, $row, $rows );
		if ( 'list' === $node->kind ) {
			$block->save_text();
		}
		return $block;
	}

	/** Write a block, quote, list, table or caption into its parent. */
	private function add_container( Markdown_Block $into, Markdown_Node $node, bool $in_item ): void {
		$block          = $this->render_node( $node, 'list' !== $node->kind && $in_item );
		$body           = $block->body();
		$into->separate = $into->separate || $block->separate;

		if ( 'table' === $node->kind || 'caption' === $node->kind ) {
			$into->add_block( $body );
			return;
		}
		if ( '' === ( 'block' === $node->kind ? trim( $body ) : $body ) ) {
			// An empty block still ends the paragraph it interrupts.
			if ( ! $into->at_line_start() ) {
				$into->blank_line();
			}
			return;
		}
		$into->separate = $into->separate || '' !== trim( $into->markdown );

		if ( 'quote' === $node->kind ) {
			// A quote ending in a blank line keeps it, except after a block callback.
			$trailing = ! $in_item && ! $block->after_callback && str_ends_with( $block->markdown, "\n\n" );
			$body     = implode( "\n", array_map( static fn( string $line ): string => '' === $line ? '>' : '> ' . $line, explode( "\n", $body ) ) );
			$body    .= $trailing ? "\n>" : '';
		}
		$into->add_block( $body );
	}

	/** Prefix an item's lines with its list marker. */
	private function format_list_item( string $marker, string $body ): string {
		$indent = str_repeat( ' ', strlen( $marker ) + 1 );
		$lines  = explode( "\n", $body );
		$item   = $marker . ' ' . array_shift( $lines );
		foreach ( $lines as $line ) {
			$item .= "\n" . ( '' === $line ? '' : $indent . $line );
		}
		return $item;
	}

	/** Keep a cell on one line of its row. */
	private function format_table_cell( string $cell ): string {
		$cell = (string) preg_replace( '/[ \t]*\n+[ \t]*/', '<br>', trim( $cell ) );
		return str_replace( '|', '\\|', $cell );
	}

	/**
	 * Write the collected cells as a row. The first row is followed by the header separator.
	 *
	 * @param Markdown_Block $block Table being written.
	 * @param string[]       $row   Collected cells, emptied here.
	 * @param int            $rows  Number of rows written.
	 */
	private function add_table_row( Markdown_Block $block, array &$row, int &$rows ): void {
		if ( ! $row ) {
			return;
		}
		$block->add_line( '| ' . implode( ' | ', $row ) . ' |' );
		if ( 0 === $rows++ ) {
			$block->add_line( '|' . str_repeat( ' --- |', count( $row ) ) );
		}
		$row = array();
	}
}

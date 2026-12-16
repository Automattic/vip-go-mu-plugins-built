<?php

/**
 * The Markdown of one container while it is written.
 *
 * @package Content_For_Agents
 */

declare( strict_types=1 );

namespace Content_For_Agents;

/** Collects text and keeps the line breaks around it consistent. */
final class Markdown_Block {
	public string $markdown = '';

	/** Whether a list needs blank lines between its items. */
	public bool $loose = false;

	/** Whether this holds separate blocks, which makes an enclosing list loose. */
	public bool $separate = false;

	/** Whether a block callback wrote the last text. */
	public bool $after_callback = false;

	/** @var array<int, array{item: bool, markdown: string}> A list's items and the text between them. */
	private array $parts = array();

	public function at_line_start(): bool {
		return '' === $this->markdown || str_ends_with( $this->markdown, "\n" );
	}

	public function write( string $text ): void {
		$this->markdown .= str_replace( array( "\r\n", "\r" ), "\n", $text );
	}

	/** End the current line, allowing at most one blank line. */
	public function newline(): void {
		$this->markdown = rtrim( $this->markdown, " \t" );
		if ( ! str_ends_with( $this->markdown, "\n\n" ) ) {
			$this->markdown .= "\n";
		}
	}

	/** Start a new line unless already at one. */
	public function ensure_newline(): void {
		if ( ! $this->at_line_start() ) {
			$this->newline();
		}
	}

	public function blank_line(): void {
		$this->markdown = rtrim( rtrim( $this->markdown, " \t" ), "\n" ) . "\n\n";
	}

	public function add_line( string $line ): void {
		$this->ensure_newline();
		$this->write( $line );
		$this->newline();
	}

	/** Write Markdown with a blank line on each side. */
	public function add_block( string $markdown ): void {
		$this->blank_line();
		$this->write( $markdown );
		$this->blank_line();
	}

	/** Add a list item, after any text written since the previous one. */
	public function add_item( string $markdown ): void {
		$this->save_text();
		$this->parts[] = array(
			'item'     => true,
			'markdown' => $markdown,
		);
	}

	/** End a list's current run of loose text, keeping it in source order. */
	public function save_text(): void {
		$text = trim( $this->markdown, "\n" );
		if ( '' !== trim( $text ) ) {
			$this->parts[] = array(
				'item'     => false,
				'markdown' => $text,
			);
		}
		$this->markdown = '';
	}

	/** Get the finished Markdown, without surrounding line breaks. */
	public function body(): string {
		if ( ! $this->parts ) {
			return trim( $this->markdown, "\n" );
		}
		$this->save_text();
		$body     = '';
		$previous = null;
		foreach ( $this->parts as $part ) {
			if ( null !== $previous ) {
				$body .= $previous && $part['item'] && ! $this->loose ? "\n" : "\n\n";
			}
			$body    .= $part['markdown'];
			$previous = $part['item'];
		}
		return $body;
	}
}

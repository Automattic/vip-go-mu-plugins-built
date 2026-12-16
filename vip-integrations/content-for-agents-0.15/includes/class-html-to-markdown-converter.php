<?php

/**
 * HTML-to-Markdown converter.
 *
 * Derived from WordPress/ai's Markdown Feeds experiment, PR #194, at commit
 * 3504700a6cec86dce5280683a58baf405cef3099. Uses the WordPress HTML API
 * for parsing into a Markdown_Node tree, which Markdown_Output_Writer renders.
 *
 * @see https://github.com/WordPress/ai/pull/194
 *
 * @package Content_For_Agents
 */

declare( strict_types=1 );

namespace Content_For_Agents;

use WP_HTML_Processor;
use WP_HTML_Tag_Processor;

/**
 * Converts HTML fragments into Markdown.
 *
 * @package Content_For_Agents
 */
final class HTML_To_Markdown_Converter {
	/**
	 * Escaping and rendering.
	 *
	 * @var Markdown_Output_Writer
	 */
	private Markdown_Output_Writer $writer;

	/** Prefix of the comments that mark callback blocks. */
	private string $marker;

	/** @var callable|null Gets a marked block's Markdown. A null result keeps the block's HTML. */
	private $resolve;

	/** @var array<int, bool> Whether each mark has both an opening and a closing comment. */
	private array $paired = array();

	/** The last document read. */
	private ?Markdown_Node $document = null;

	/** @var array<int, string|null> Callback results, reused if the document is parsed twice. */
	private array $resolved = array();

	/**
	 * Set up rendering and the optional block marks.
	 *
	 * @param string        $marker  Optional. Prefix of the block marks.
	 * @param callable|null $resolve Optional. Receives a mark number and returns ?string.
	 */
	public function __construct( string $marker = '', ?callable $resolve = null ) {
		$this->writer  = new Markdown_Output_Writer();
		$this->marker  = $marker;
		$this->resolve = $resolve;
	}

	/**
	 * Converts HTML to Markdown.
	 *
	 * @param string $html HTML to convert.
	 * @return string Markdown output.
	 */
	public function convert( string $html ): string {
		$this->paired   = array();
		$this->resolved = array();
		if ( '' !== $this->marker && preg_match_all( '~<!--/' . preg_quote( $this->marker, '~' ) . ':(\d+)-->~', $html, $ends ) ) {
			preg_match_all( '~<!--' . preg_quote( $this->marker, '~' ) . ':(\d+)-->~', $html, $starts );
			$opened = array_flip( $starts[1] );
			foreach ( $ends[1] as $id ) {
				$this->paired[ (int) $id ] = isset( $opened[ $id ] );
			}
		}
		$processor = WP_HTML_Processor::create_fragment( $html );
		$document  = $this->read_document( $processor );

		if ( WP_HTML_Processor::ERROR_UNSUPPORTED === $processor->get_last_error() ) {
			// The tree-aware processor can stop at markup it cannot repair. Replay
			// from the start with source tokens so later post content is retained.
			$document = $this->read_document( new WP_HTML_Tag_Processor( $html ) );
		}

		$this->document = $document;
		return trim( $this->writer->render( $document ) );
	}

	/** Get the visible text of the last document, a line per block. */
	public function text(): string {
		return $this->document?->text() ?? '';
	}

	/**
	 * Reads HTML into a document tree using a provided HTML API processor.
	 *
	 * @param WP_HTML_Tag_Processor $processor Processor instance.
	 * @return Markdown_Node Document tree.
	 */
	private function read_document( WP_HTML_Tag_Processor $processor ): Markdown_Node {
		$document      = new Markdown_Conversion_Context();
		$cell          = null;
		$table_depth   = 0;
		$hidden_stack  = array();
		$heading_depth = 0;
		$video_stack   = array();

		// Mark number of the block being replaced, or kept as HTML after a callback failure.
		$replaced = null;
		$failed   = null;

		while ( $processor->next_token() ) {
			$token_type = $processor->get_token_type();
			// Marks inside a hidden element are skipped with the rest of it.
			if ( '#comment' === $token_type && '' !== $this->marker && empty( $hidden_stack ) ) {
				$comment = $processor->get_modifiable_text();
				if ( null !== $replaced ) {
					$replaced = "/{$this->marker}:$replaced" === $comment ? null : $replaced;
				} elseif ( null !== $failed ) {
					$failed = "/{$this->marker}:$failed" === $comment ? null : $failed;
				} elseif ( "{$this->marker}:break" === $comment ) {
					$context = $cell ?? $document;
					$this->flush_inline( $context );
					if ( 'list' !== $context->current()->kind ) {
						$context->add( 'blank_line' );
					}
				} elseif ( str_starts_with( $comment, "{$this->marker}:" ) ) {
					$id = (int) substr( $comment, strlen( $this->marker ) + 1 );
					if ( ! empty( $this->paired[ $id ] ) ) {
						if ( ! array_key_exists( $id, $this->resolved ) ) {
							$this->resolved[ $id ] = ( $this->resolve )( $id );
						}
						if ( null === $this->resolved[ $id ] ) {
							$failed = $id;
						} else {
							$replaced = $id;
							$this->add_callback_markdown( $cell ?? $document, $this->resolved[ $id ] );
						}
					}
				}
				continue;
			}
			if ( null !== $replaced || ( '#tag' !== $token_type && '#text' !== $token_type ) ) {
				continue;
			}
			$token_name = $processor->get_token_name();
			$is_tag     = '#tag' === $token_type;
			$is_closer  = $is_tag && $processor->is_tag_closer();

			if ( ! empty( $hidden_stack ) ) {
				// The Tag Processor exposes source tokens rather than repaired HTML
				// structure, so balance its tags until the hidden element closes.
				if ( $is_tag && $token_name ) {
					if ( $is_closer ) {
						$matching_index = array_search( $token_name, array_reverse( $hidden_stack, true ), true );
						if ( false !== $matching_index ) {
							$hidden_stack = array_slice( $hidden_stack, 0, $matching_index );
						}
					} elseif ( $this->element_expects_closer( $processor, $token_name ) ) {
						$hidden_stack[] = $token_name;
					}
				}
				continue;
			}
			$hidden = $is_tag && ! $is_closer ? $processor->get_attribute( 'hidden' ) : null;
			// Interactivity bindings can reveal content after the initial render.
			$static_hidden      = null !== $hidden && null === $processor->get_attribute( 'data-wp-bind--hidden' );
			$static_aria_hidden = $is_tag && ! $is_closer
				&& 'true' === strtolower( trim( $this->string_attribute( $processor, 'aria-hidden' ) ) )
				&& null === $processor->get_attribute( 'data-wp-bind--aria-hidden' );
			$decorative_video   = $is_tag && ! $is_closer && 'VIDEO' === $token_name
				&& null !== $processor->get_attribute( 'autoplay' )
				&& null !== $processor->get_attribute( 'muted' )
				&& null !== $processor->get_attribute( 'loop' )
				&& null === $processor->get_attribute( 'controls' );

			if (
				$is_tag
				&& $token_name
				&& ! $is_closer
				&& (
					in_array( $token_name, array( 'SCRIPT', 'STYLE', 'DATALIST', 'OPTION', 'SELECT', 'SVG', 'TEMPLATE', 'TEXTAREA', 'TITLE' ), true )
					|| $static_hidden
					|| $static_aria_hidden
					|| $decorative_video
					// Buttons are controls unless they carry a heading's text.
					|| ( 'BUTTON' === $token_name && 0 === $heading_depth )
					|| $this->is_code_description( $processor, $cell ?? $document )
				)
			) {
				if ( $processor instanceof WP_HTML_Processor ) {
					$this->skip_processor_element( $processor );
				} elseif ( $this->element_expects_closer( $processor, $token_name ) ) {
					$hidden_stack[] = $token_name;
				}
				continue;
			}

			if ( $is_tag && $token_name && preg_match( '/^H[1-6]$/', $token_name ) ) {
				$heading_depth = max( 0, $heading_depth + ( $is_closer ? -1 : 1 ) );
			}

			if ( $is_tag && 'LITE-YOUTUBE' === $token_name ) {
				$this->flush_inline( $cell ?? $document );
				if ( $is_closer ) {
					$link = array_pop( $video_stack );
				} else {
					$video_id      = $this->string_attribute( $processor, 'videoid' );
					$title         = trim( $this->string_attribute( $processor, 'title' ) );
					$video_stack[] = preg_match( '/^[A-Za-z0-9_-]{11}$/', $video_id )
						? '[Video: ' . $this->writer->escape_markdown_link_text( '' !== $title ? $title : 'YouTube' ) . '](https://www.youtube.com/watch?v=' . $video_id . ')'
						: null;
					continue;
				}
				if ( $link ) {
					( $cell ?? $document )->add( 'standalone', $link );
				}
				continue;
			}

			if ( $is_tag && in_array( $token_name, array( 'TABLE', 'TR', 'TH', 'TD' ), true ) ) {
				$this->flush_inline( $cell ?? $document );
			}
			if ( $this->handle_table_token( $token_name, $is_closer, $document, $cell, $table_depth ) ) {
				continue;
			}

			$this->convert_token( $processor, $token_name, $is_closer, $cell ?? $document, null !== $cell || 0 < $heading_depth );
		}

		// A source that ends inside a table keeps the open cell's text.
		if ( $cell ) {
			$this->flush_inline( $cell );
			$this->close_table_cell( $cell );
		}
		$this->flush_inline( $document );
		$this->flush_code( $document );
		return $document->root;
	}

	/**
	 * Add a block callback's Markdown as its own block, or as an item of an open list.
	 *
	 * @param Markdown_Conversion_Context $context  Reading context.
	 * @param string                      $markdown Block Markdown.
	 */
	private function add_callback_markdown( Markdown_Conversion_Context $context, string $markdown ): void {
		if ( '' === trim( $markdown ) ) {
			return;
		}
		$this->flush_inline( $context );
		if ( $context->inside( 'quote' ) ) {
			$markdown = (string) preg_replace( '/^[ \t]+$/m', '', $markdown );
		}
		$context->add( 'callback', $markdown );
	}

	/**
	 * Handle table boundaries and cells before ordinary token conversion.
	 *
	 * @param string|null                      $token_name Current token name.
	 * @param bool                             $is_closer  Whether the token closes a tag.
	 * @param Markdown_Conversion_Context      $document   Document context.
	 * @param Markdown_Conversion_Context|null $cell       Open cell (by reference).
	 * @param int                              $depth      Number of open tables (by reference).
	 * @return bool Whether the token was consumed as table structure.
	 */
	private function handle_table_token( ?string $token_name, bool $is_closer, Markdown_Conversion_Context $document, ?Markdown_Conversion_Context &$cell, int &$depth ): bool {
		if ( 'TABLE' === $token_name ) {
			if ( ! $is_closer ) {
				if ( 0 === $depth ) {
					$document->open( new Markdown_Node( 'table' ) );
				} else {
					$cell?->add( 'newline' );
				}
				++$depth;
			} elseif ( 1 < $depth ) {
				--$depth;
				$cell?->add( 'newline' );
			} elseif ( 1 === $depth ) {
				if ( $document->inside( 'caption' ) ) {
					$this->flush_inline( $document );
				}
				$this->close_table_cell( $cell );
				$document->close_through( 'table' );
				$depth = 0;
			}
			return true;
		}

		if ( 1 === $depth && 'CAPTION' === $token_name ) {
			if ( $is_closer ) {
				$this->flush_inline( $document );
				$document->close_through( 'caption' );
			} else {
				$document->open( new Markdown_Node( 'caption' ) );
			}
			return true;
		}

		if ( in_array( $token_name, array( 'THEAD', 'TBODY', 'TFOOT', 'TR', 'TH', 'TD' ), true ) && 0 < $depth ) {
			if ( 1 < $depth ) {
				// Flatten nested tables into the outer cell. Nested cell and row
				// boundaries become line boundaries in that cell.
				if ( $is_closer && in_array( $token_name, array( 'TH', 'TD', 'TR' ), true ) ) {
					$cell?->add( 'newline' );
				}
			} elseif ( 'TR' === $token_name && $is_closer ) {
				$this->close_table_cell( $cell );
				$document->add( 'row_end' );
			} elseif ( 'TH' === $token_name || 'TD' === $token_name ) {
				// Colspan and rowspan are intentionally unsupported. Each TH or
				// TD produces exactly one Markdown cell.
				$this->close_table_cell( $cell );
				if ( ! $is_closer ) {
					$cell = new Markdown_Conversion_Context( $document->add( 'cell' ) );
				}
			}
			return true;
		}

		// Ignore whitespace and unsupported content outside cells and captions.
		return 0 < $depth && null === $cell && ! $document->inside( 'caption' );
	}

	/**
	 * Converts a non-table-structural token into a context.
	 *
	 * @param WP_HTML_Tag_Processor       $processor  Processor instance.
	 * @param string|null                 $token_name Current token name.
	 * @param bool                        $is_closer  Whether the token closes a tag.
	 * @param Markdown_Conversion_Context $context Conversion context.
	 * @param bool                        $literal_break Whether a break must stay on the current Markdown line.
	 */
	private function convert_token( WP_HTML_Tag_Processor $processor, ?string $token_name, bool $is_closer, Markdown_Conversion_Context $context, bool $literal_break ): void {
		if ( '#text' === $token_name ) {
			if ( ! empty( $context->media_stack ) ) {
				return;
			}
			$text = $processor->get_modifiable_text();
			if ( null !== $context->pre_code ) {
				$context->pre_code    .= $text;
				$context->pre_has_code = $context->pre_has_code || '' !== trim( $text );
				return;
			}
			$this->inline_buffer( $context )->append_text( $text );
			return;
		}

		if ( ! empty( $context->media_stack ) && ! in_array( $token_name, array( 'AUDIO', 'VIDEO', 'SOURCE' ), true ) ) {
			return;
		}
		if ( null !== $context->pre_code && 'PRE' !== $token_name ) {
			if ( 'BR' === $token_name ) {
				$context->pre_code .= "\n";
			} elseif ( 'CODE' === $token_name && ! $is_closer && null === $context->pre_language ) {
				$context->pre_language = $this->code_language( $processor );
			}
			return;
		}
		if ( null !== $token_name && in_array( $token_name, array( 'B', 'STRONG', 'I', 'EM', 'S', 'DEL', 'STRIKE', 'A', 'CODE', 'BR', 'IMG', 'Q', 'SUB', 'SUP' ), true ) ) {
			$this->inline_buffer( $context )->append_tag( $processor, $token_name, $is_closer, $literal_break );
			return;
		}
		if ( null !== $token_name && ( in_array( $token_name, array( 'P', 'DIV', 'SECTION', 'ARTICLE', 'ASIDE', 'HEADER', 'FOOTER', 'MAIN', 'NAV', 'DETAILS', 'SUMMARY', 'DIALOG', 'BLOCKQUOTE', 'PRE', 'FIGURE', 'UL', 'OL', 'LI', 'HR', 'CITE', 'IFRAME', 'AUDIO', 'VIDEO', 'SOURCE' ), true ) || preg_match( '/^H[1-6]$/', $token_name ) ) ) {
			$this->flush_inline( $context );
		}
		if ( 'HR' === $token_name && ! $is_closer ) {
			$context->add( 'standalone', '---' );
			return;
		}

		if ( in_array( $token_name, array( 'P', 'DIV', 'SECTION', 'ARTICLE', 'ASIDE', 'HEADER', 'FOOTER', 'MAIN', 'NAV', 'DETAILS', 'SUMMARY', 'DIALOG' ), true ) ) {
			if ( $is_closer ) {
				$context->close( 'block' );
			} else {
				$context->open( new Markdown_Node( 'block' ) );
			}
			return;
		}

		if ( 'BLOCKQUOTE' === $token_name ) {
			$is_closer ? $context->close( 'quote' ) : $context->open( new Markdown_Node( 'quote' ) );
			return;
		}

		if ( 'PRE' === $token_name ) {
			if ( $is_closer ) {
				$this->flush_code( $context );
			} else {
				// Split on HTML whitespace. Real code blocks name one or two IDs; the cap bounds crafted lists.
				$ids = preg_split( '/[ \t\n\f\r]+/', $this->string_attribute( $processor, 'aria-describedby' ), -1, PREG_SPLIT_NO_EMPTY );

				$context->pre_code            = '';
				$context->pre_has_code        = false;
				$context->pre_language        = $this->code_language( $processor );
				$context->pre_description_ids = array_flip( array_slice( $ids, 0, 16 ) );
			}
			return;
		}

		if ( 'IFRAME' === $token_name && ! $is_closer ) {
			$src = $this->string_attribute( $processor, 'src' );
			if ( '' !== $src ) {
				$context->add( 'standalone', '[Embedded media](' . $this->writer->escape_markdown_destination( $src ) . ')' );
			}
			return;
		}

		if ( 'AUDIO' === $token_name || 'VIDEO' === $token_name ) {
			if ( $is_closer ) {
				array_pop( $context->media_stack );
			} else {
				$src = $this->string_attribute( $processor, 'src' );

				$context->media_stack[] = array(
					'type'    => $token_name,
					'has_src' => '' !== $src,
				);
				if ( '' !== $src ) {
					$context->add( 'text', '[' . ucfirst( strtolower( $token_name ) ) . '](' . $this->writer->escape_markdown_destination( $src ) . ')' );
				}
			}
			return;
		}

		if ( 'SOURCE' === $token_name && ! $is_closer && ! empty( $context->media_stack ) ) {
			$index = count( $context->media_stack ) - 1;
			$src   = $this->string_attribute( $processor, 'src' );
			if ( ! $context->media_stack[ $index ]['has_src'] && '' !== $src ) {
				$context->add( 'text', '[' . ucfirst( strtolower( $context->media_stack[ $index ]['type'] ) ) . '](' . $this->writer->escape_markdown_destination( $src ) . ')' );
				$context->media_stack[ $index ]['has_src'] = true;
			}
			return;
		}

		if ( 'FIGURE' === $token_name ) {
			if ( ! $context->in_list_item() ) {
				$context->add( 'blank_line' );
			} elseif ( $is_closer ) {
				$context->add( 'ensure_newline' );
			}
			return;
		}

		if ( 'FIGCAPTION' === $token_name ) {
			if ( ! $is_closer ) {
				$this->flush_inline( $context );
				$context->add( 'ensure_newline' );
				$this->inline_buffer( $context )->append_caption_boundary( true );
			} else {
				$this->inline_buffer( $context )->append_caption_boundary( false );
				$this->flush_inline( $context );
			}
			return;
		}

		if ( 'CITE' === $token_name ) {
			if ( ! $is_closer ) {
				if ( $context->inside( 'quote' ) ) {
					$context->add( 'ensure_newline' );
				}
				$context->add( 'text', '— ' );
			}
			return;
		}

		if ( 'UL' === $token_name || 'OL' === $token_name ) {
			if ( $is_closer ) {
				$context->close( 'list' );
			} else {
				$start = 'OL' === $token_name ? $processor->get_attribute( 'start' ) : null;
				$context->open( new Markdown_Node( 'list', ordered: 'OL' === $token_name, start: null !== $start ? max( -999999999, min( (int) $start, 999999999 ) ) : 1 ) );
			}
			return;
		}

		if ( 'LI' === $token_name ) {
			$is_closer ? $context->close( 'item' ) : $context->open( new Markdown_Node( 'item' ) );
			return;
		}

		if ( ! $token_name || ! preg_match( '/^H([1-6])$/', $token_name, $matches ) ) {
			return;
		}

		$context->add( 'blank_line' );
		if ( ! $is_closer ) {
			$context->add( 'text', str_repeat( '#', (int) $matches[1] ) . ' ' );
		}
	}

	/**
	 * Finish reading the open table cell, if any.
	 *
	 * @param Markdown_Conversion_Context|null $cell Open cell (by reference).
	 */
	private function close_table_cell( ?Markdown_Conversion_Context &$cell ): void {
		if ( null === $cell ) {
			return;
		}
		$this->flush_code( $cell );
		$cell = null;
	}

	/**
	 * Advances the HTML Processor past the current element and its descendants.
	 *
	 * @param WP_HTML_Processor $processor Processor positioned on an opening tag.
	 */
	private function skip_processor_element( WP_HTML_Processor $processor ): void {
		if ( ! $processor->expects_closer() ) {
			return;
		}

		$depth = $processor->get_current_depth();
		while ( $processor->next_token() && $depth <= $processor->get_current_depth() ) {
			continue;
		}
	}

	/**
	 * Whether the current element expects a closing token.
	 *
	 * @param WP_HTML_Tag_Processor $processor Processor instance.
	 * @param string                                  $token_name Current token name.
	 * @return bool Whether the element expects a closing token.
	 */
	private function element_expects_closer( WP_HTML_Tag_Processor $processor, string $token_name ): bool {
		if ( $processor->has_self_closing_flag() ) {
			return false;
		}
		return ! WP_HTML_Processor::is_void( $token_name );
	}

	/** Read a text attribute without treating a boolean attribute as text. */
	private function string_attribute( WP_HTML_Tag_Processor $processor, string $name ): string {
		$value = $processor->get_attribute( $name );
		return is_string( $value ) ? $value : '';
	}

	/** Share one inline buffer across the current document or table cell. */
	private function inline_buffer( Markdown_Conversion_Context $context ): Markdown_Inline_Buffer {
		return $context->inline_buffer ??= new Markdown_Inline_Buffer();
	}

	/** Render inline content before a block or generated output takes over. */
	private function flush_inline( Markdown_Conversion_Context $context ): void {
		if ( $context->inline_buffer ) {
			$context->add( 'run', $context->inline_buffer->drain() );
		}
	}

	/**
	 * Whether an element inside the open PRE describes it, such as a language label after the code.
	 *
	 * Only content after some code is skipped, so a description that points at the code itself keeps it.
	 *
	 * @param WP_HTML_Tag_Processor       $processor Processor at an opening tag.
	 * @param Markdown_Conversion_Context $context   Conversion context for the current document or table cell.
	 */
	private function is_code_description( WP_HTML_Tag_Processor $processor, Markdown_Conversion_Context $context ): bool {
		return null !== $context->pre_code
			&& $context->pre_has_code
			&& isset( $context->pre_description_ids[ $this->string_attribute( $processor, 'id' ) ] );
	}

	/** Read an explicit syntax language from a code element's class list. */
	private function code_language( WP_HTML_Tag_Processor $processor ): ?string {
		$classes = $processor->class_list();
		if ( null === $classes ) {
			return null;
		}
		foreach ( $classes as $class ) {
			$language = str_starts_with( $class, 'language-' ) ? substr( $class, 9 ) : '';
			if ( '' !== $language && preg_match( '/^[A-Za-z0-9_+-]+$/', $language ) ) {
				return $language;
			}
		}
		return null;
	}

	/**
	 * Add complete or unclosed code content as a fenced block.
	 *
	 * @param Markdown_Conversion_Context $context Conversion context.
	 */
	private function flush_code( Markdown_Conversion_Context $context ): void {
		if ( null === $context->pre_code ) {
			return;
		}
		$content = str_replace( array( "\r\n", "\r" ), "\n", $context->pre_code );
		$fence   = $this->writer->code_delimiter( $content, 3 );
		if ( '' !== $content && ! str_ends_with( $content, "\n" ) ) {
			$content .= "\n";
		}
		$context->add( 'code', $fence . ( $context->pre_language ?? '' ) . "\n" . $content . $fence );
		$context->pre_code     = null;
		$context->pre_language = null;
	}
}

<?php

/**
 * Markdown converter for block content.
 *
 * @package Content_For_Agents
 */

namespace Content_For_Agents;

use WP_Error;

/**
 * Converts WordPress post content to Markdown.
 *
 * Renders a post through `the_content` and converts the HTML. A registered block
 * callback supplies the Markdown for its block.
 *
 * @package Content_For_Agents
 */
class Markdown_Converter {
	/** Whether this converter invoked a registered block callback. */
	private bool $used_block_callback = false;

	/** Filtered post HTML from the last conversion, or null if it was not rendered. */
	private ?string $rendered_html = null;

	/** Visible text from the last conversion, or null if the post was not rendered. */
	private ?string $visible_text = null;

	/** Whether a block filter failed during the last conversion. */
	private bool $skipped_filter = false;

	/** Get the filtered post HTML, or null if the post was not rendered. */
	public function rendered_html(): ?string {
		return $this->rendered_html;
	}

	/** Get the visible text of the post, or null if it was not rendered. */
	public function visible_text(): ?string {
		return $this->visible_text;
	}

	/** Whether a block filter failed and its block was omitted. */
	public function skipped_filter(): bool {
		return $this->skipped_filter;
	}

	/** Whether a block callback ran during this conversion. */
	public function used_block_callback(): bool {
		return $this->used_block_callback;
	}

	/**
	 * Convert post content to Markdown.
	 *
	 * @param int|\WP_Post $post Post ID or post object.
	 * @return string|WP_Error Markdown content or a post-level conversion failure.
	 */
	public function post_to_markdown( $post ) {
		$this->used_block_callback = false;
		$this->rendered_html       = null;
		$this->visible_text        = null;
		$this->skipped_filter      = false;
		$post_object               = get_post( $post );
		if ( ! $post_object || ! post_type_supports( $post_object->post_type, 'content-for-agents' ) ) {
			return '';
		}

		// Direct converter calls need post globals for block rendering and callbacks.
		$context = null;
		try {
			$context = new Post_Context( $post_object );
			/**
			 * Allow plugins to supply pre-built Markdown, bypassing block conversion.
			 *
			 * Return a non-null string to short-circuit conversion. Return null to fall
			 * through to the standard pipeline. Useful for post types that store Markdown
			 * directly in meta (e.g. OCR-extracted content).
			 *
			 * @param string|WP_Error|null $pre Pre-built Markdown, a failure, or null to use default conversion.
			 * @param \WP_Post    $post_object The post being converted.
			 */
			try {
				$pre = Post_Context::preserve( static fn() => apply_filters( 'content_for_agents_pre_markdown', null, $post_object ) );
			} catch ( \Throwable $error ) {
				$pre = new WP_Error( 'content_for_agents_pre_markdown_exception', 'Pre-Markdown filter failed.', $error );
			}
			if ( is_string( $pre ) ) {
				return $pre;
			}
			if ( null !== $pre ) {
				$error = is_wp_error( $pre ) ? $pre : new WP_Error( 'content_for_agents_invalid_pre_markdown_value', 'Pre-Markdown filter returned a non-string value.' );
				Markdown_Conversion_Logger::log( $error, $post_object->ID );
			}

			list( $this->rendered_html, $converter ) = $this->render_content( $post_object );

			$markdown           = $converter->convert( $this->rendered_html );
			$this->visible_text = $converter->text();
			// Callback Markdown skips the_content, so replace legacy same-site HTTP URLs here too.
			return wp_replace_insecure_home_url( $markdown );
		} catch ( \Throwable $error ) {
			$failure = new WP_Error( 'content_for_agents_conversion_exception', 'Post conversion failed.', $error );
			Markdown_Conversion_Logger::log( $failure, $post_object->ID );
			return $failure;
		} finally {
			$context?->restore();
		}
	}

	/**
	 * Convert parsed blocks to Markdown, without running `the_content`.
	 *
	 * @param array    $blocks   Array of parsed block arrays from parse_blocks().
	 * @param \WP_Post $post     The post being converted.
	 * @return string Markdown content; failed blocks and shortcodes are omitted.
	 */
	public function blocks_to_markdown( array $blocks, \WP_Post $post ): string {
		$context = null;
		try {
			$context = new Post_Context( $post );
			$render  = static fn() => convert_smilies( do_shortcode( capital_P_dangit( wptexturize( do_blocks( serialize_blocks( $blocks ) ) ) ) ) );

			list( $html, $converter ) = $this->render_content( $post, $render );
			return $converter->convert( $html );
		} catch ( \Throwable $error ) {
			Markdown_Conversion_Logger::log( new WP_Error( 'content_for_agents_block_exception', 'Block conversion threw an exception.', $error ), $post->ID );
			return '';
		} finally {
			$context?->restore();
		}
	}

	/**
	 * Render the post and mark blocks that have a callback.
	 *
	 * The marks are HTML comments around a block's output. A filter that removes
	 * the output also removes the marks, and the callback does not run.
	 *
	 * @param \WP_Post $post   Post being converted.
	 * @param callable $render Optional. Renders something other than the post's `the_content`.
	 * @return array{string, HTML_To_Markdown_Converter} Rendered HTML and the converter that reads its marks.
	 */
	private function render_content( \WP_Post $post, ?callable $render = null ): array {
		global $wp_query, $wp_the_query;

		$marker     = 'cfa-' . bin2hex( random_bytes( 8 ) );
		$blocks     = array();
		$has_blocks = has_blocks( $post->post_content );
		$mark       = function ( $html, $block ) use ( $post, $marker, $has_blocks, &$blocks ) {
			$name = $block['blockName'] ?? null;
			if ( null === $name ) {
				// WordPress does not run wpautop() on block content, so add paragraphs to loose text.
				return $has_blocks ? wpautop( $html ) : $html;
			}
			$owner = $GLOBALS['post'] ?? null;
			if ( ! $owner instanceof \WP_Post || $owner->ID !== $post->ID ) {
				return $html;
			}
			if ( ! Block_Markdown_Registry::has( $name ) ) {
				if ( 'core/list-item' === $name || ! $this->has_special_descendants( $block['innerBlocks'] ?? array() ) ) {
					return $html;
				}
				// Keep a block that wraps callback blocks apart from the surrounding text.
				if ( 'core/quote' === $name ) {
					$html = (string) preg_replace( '~</?cite\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~i', '', $html );
				}
				return "<!--$marker:break-->$html<!--$marker:break-->";
			}
			$id            = count( $blocks );
			$blocks[ $id ] = $block;
			return "<!--$marker:$id-->$html<!--/$marker:$id-->";
		};
		$restore    = array(
			$this->guard_blocks( $post ),
			$this->guard_shortcodes( $post ),
			$this->guard_filters( $post ),
		);
		add_filter( 'render_block', $mark, PHP_INT_MAX, 2 );

		// Paywalls often check in_the_loop(), so set it when rendering the queried post.
		$in_the_loop = null;
		if ( $wp_query instanceof \WP_Query && $wp_query === $wp_the_query && $wp_query->is_singular() && $wp_query->get_queried_object_id() === $post->ID ) {
			$in_the_loop           = $wp_query->in_the_loop;
			$wp_query->in_the_loop = true;
		}

		try {
			if ( $render ) {
				$html = (string) $render();
			} else {
				// Run setup_postdata() again so content_pagination filters see the loop.
				if ( null !== $in_the_loop ) {
					setup_postdata( $post );
				}
				// Use $pages rather than post_content: a filter may have shortened it.
				global $pages;
				$content = is_array( $pages ) ? implode( "\n\n", $pages ) : $post->post_content;
				$html    = (string) apply_filters( 'the_content', $content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Render as the page does.
			}

			$converter = new HTML_To_Markdown_Converter(
				$marker,
				function ( int $id ) use ( &$blocks, $post ): ?string {
					return isset( $blocks[ $id ] ) ? $this->run_block_callback( Block_Markdown_Registry::get( $blocks[ $id ]['blockName'] ), $blocks[ $id ], $post ) : null;
				}
			);
			return array( $html, $converter );
		} finally {
			if ( null !== $in_the_loop ) {
				$wp_query->in_the_loop = $in_the_loop;
			}
			remove_filter( 'render_block', $mark, PHP_INT_MAX );
			foreach ( array_reverse( $restore ) as $undo ) {
				$undo();
			}
		}
	}

	/**
	 * Run a registered block callback and its output filter.
	 *
	 * @param callable $callback Registered callback.
	 * @param array    $block    Parsed block.
	 * @param \WP_Post $post     Post being converted.
	 * @return string|null Markdown (empty suppresses the block), or null if the callback failed.
	 */
	private function run_block_callback( callable $callback, array $block, \WP_Post $post ): ?string {
		$block_name                = $block['blockName'];
		$this->used_block_callback = true;
		try {
			$block_md = Post_Context::preserve( static fn() => call_user_func( $callback, $block, $post ) );
		} catch ( \Throwable $error ) {
			$block_md = new WP_Error( 'content_for_agents_callback_exception', 'Block callback threw an exception.', $error );
		}

		if ( null !== $block_md && ! is_string( $block_md ) ) {
			$cause = is_wp_error( $block_md ) ? $block_md : new WP_Error( 'content_for_agents_invalid_callback_value', 'Block callback returned a non-string value.' );
			Markdown_Conversion_Logger::log( $cause, $post->ID, $block_name );
			return null;
		}

		/**
		 * Filter markdown output for a specific block type.
		 *
		 * The dynamic portion of the hook name, `$block_name`, is the
		 * fully-qualified block name (e.g. 'my-plugin/chart').
		 *
		 * @param string|null $block_md Markdown produced by the block's callback.
		 * @param array    $block    Parsed block array.
		 * @param \WP_Post $post     The post being converted.
		 */
		$default_md = $block_md;
		try {
			$block_md = Post_Context::preserve(
				static fn() => apply_filters(
					'content_for_agents_block_' . $block_name,
					$block_md,
					$block,
					$post
				)
			);
		} catch ( \Throwable $error ) {
			$block_md = new WP_Error( 'content_for_agents_filter_exception', 'Block Markdown filter threw an exception.', $error );
		}

		if ( null !== $block_md && ! is_string( $block_md ) ) {
			$cause = is_wp_error( $block_md ) ? $block_md : new WP_Error( 'content_for_agents_invalid_filter_value', 'Block Markdown filter returned a non-string value.' );
			Markdown_Conversion_Logger::log( $cause, $post->ID, $block_name );
			$block_md = $default_md;
		}

		return (string) $block_md;
	}

	/**
	 * Wrap extension code so a failure is logged and replaced with a fallback.
	 *
	 * @param callable $original Extension code.
	 * @param callable $fallback Receives the failure and arguments; returns the replacement.
	 */
	private function guard( callable $original, callable $fallback ): \Closure {
		return static function ( ...$args ) use ( $original, $fallback ) {
			try {
				return Post_Context::preserve( static fn() => call_user_func_array( $original, $args ) );
			} catch ( \Throwable $error ) {
				return $fallback( $error, $args );
			}
		};
	}

	/**
	 * Return empty output for a dynamic block that throws.
	 *
	 * @param \WP_Post $post Post being converted.
	 * @return \Closure Restores the original render callbacks.
	 */
	private function guard_blocks( \WP_Post $post ): \Closure {
		$originals = array();
		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $type ) {
			if ( ! $type->is_dynamic() ) {
				continue;
			}
			$originals[]           = array( $type, $type->render_callback );
			$type->render_callback = $this->guard(
				$type->render_callback,
				static function ( \Throwable $error ) use ( $type, $post ): string {
					Markdown_Conversion_Logger::log( new WP_Error( 'content_for_agents_render_exception', 'Dynamic block rendering failed.', $error ), $post->ID, $type->name );
					return '';
				}
			);
		}
		return static function () use ( $originals ): void {
			foreach ( $originals as list( $type, $callback ) ) {
				$type->render_callback = $callback;
			}
		};
	}

	/**
	 * Return empty output for a shortcode that throws.
	 *
	 * @param \WP_Post $post Post being converted.
	 * @return \Closure Restores the original shortcodes.
	 */
	private function guard_shortcodes( \WP_Post $post ): \Closure {
		global $shortcode_tags;
		$originals = $shortcode_tags;
		$wrappers  = array();
		foreach ( $originals as $tag => $callback ) {
			// Skip registrations that point to a missing function.
			if ( ! is_callable( $callback ) ) {
				continue;
			}
			$wrappers[ $tag ]       = $this->guard(
				$callback,
				static function ( \Throwable $error ) use ( $post ): string {
					Markdown_Conversion_Logger::log( new WP_Error( 'content_for_agents_shortcode_exception', 'Shortcode failed.', $error ), $post->ID );
					return '';
				}
			);
			$shortcode_tags[ $tag ] = $wrappers[ $tag ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored after rendering.
		}
		return static function () use ( $originals, $wrappers ): void {
			global $shortcode_tags;
			foreach ( $wrappers as $tag => $wrapper ) {
				if ( ( $shortcode_tags[ $tag ] ?? null ) === $wrapper ) {
					$shortcode_tags[ $tag ] = $originals[ $tag ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring.
				}
			}
		};
	}

	/**
	 * Catch exceptions from block filters, keep content filters from changing
	 * the post globals, and disable autoembed.
	 *
	 * A block filter that throws removes its block. A content filter that throws
	 * fails the conversion, as it fails the HTML page, so a failed paywall never
	 * shows the whole post. do_blocks() and do_shortcode() are not wrapped,
	 * because skipping them would expose the raw content.
	 *
	 * @param \WP_Post $post Post being converted.
	 * @return \Closure Restores the original filters.
	 */
	private function guard_filters( \WP_Post $post ): \Closure {
		global $wp_filter;
		$originals = array();
		foreach ( array_keys( $wp_filter ) as $name ) {
			$is_content = 'the_content' === $name;
			$is_block   = 'pre_render_block' === $name
				|| ( str_starts_with( $name, 'render_block' ) && ! in_array( $name, array( 'render_block_data', 'render_block_context' ), true ) );
			if ( ! $is_content && ! $is_block ) {
				continue;
			}
			$hook = $wp_filter[ $name ];
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $key => $entry ) {
					if ( ! is_callable( $entry['function'] ) || in_array( $entry['function'], array( 'do_blocks', 'do_shortcode' ), true ) ) {
						continue;
					}
					$wrapper = $this->guard(
						$entry['function'],
						function ( \Throwable $error ) use ( $post, $is_content ) {
							// As on the HTML page, a content filter that throws fails the request.
							if ( $is_content ) {
								throw $error;
							}
							$this->skipped_filter = true;
							Markdown_Conversion_Logger::log( new WP_Error( 'content_for_agents_block_filter_exception', 'Block filter failed.', $error ), $post->ID );
							return '';
						}
					);

					// Leave embed URLs as links instead of fetching players.
					if ( is_array( $entry['function'] ) && $entry['function'][0] instanceof \WP_Embed && 'autoembed' === $entry['function'][1] ) {
						$wrapper = static fn( $content ) => $content;
					}

					$originals[] = array( $hook, $priority, $key, $entry['function'], $wrapper );

					$hook->callbacks[ $priority ][ $key ]['function'] = $wrapper;
				}
			}
		}
		return static function () use ( $originals ): void {
			foreach ( $originals as list( $hook, $priority, $key, $callback, $wrapper ) ) {
				if ( ( $hook->callbacks[ $priority ][ $key ]['function'] ?? null ) === $wrapper ) {
					$hook->callbacks[ $priority ][ $key ]['function'] = $callback;
				}
			}
		};
	}

	/**
	 * Whether any descendant block has a Markdown callback.
	 *
	 * @param array $blocks Descendant blocks.
	 */
	private function has_special_descendants( array $blocks ): bool {
		foreach ( $blocks as $block ) {
			$name = $block['blockName'] ?? '';
			if ( Block_Markdown_Registry::has( $name ) || $this->has_special_descendants( $block['innerBlocks'] ?? array() ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Estimate token count for a string (rough: ~4 chars per token for English).
	 *
	 * @param string $text The text to estimate.
	 * @return int Estimated token count.
	 */
	public static function estimate_tokens( $text ) {
		return (int) ceil( strlen( $text ) / 4 );
	}
}

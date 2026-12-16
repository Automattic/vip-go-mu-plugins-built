# Adapt Content for Agents to your site

Content for Agents works with standard WordPress posts and pages without a
custom integration. An integration is site-specific work that makes the
Markdown version match your site's content, permissions, and publishing rules.
For example, a site integration might account for custom article blocks or
metadata that the base plugin cannot know about.

The base plugin stays provider neutral. Your site team owns the integration and
any dependencies it needs.

## Decide what needs to change

Start with a small set of real articles. Open each HTML page and its Markdown
version, then record the differences that matter to readers or tools.

| If your site has...                   | Ask your site team to...                                                                          |
| ------------------------------------- | ------------------------------------------------------------------------------------------------- |
| Custom article types                  | Enable Markdown for each intended type and confirm that WordPress treats it as viewable.          |
| Custom blocks                         | Make the Markdown reflect the text, links, and child content actually visible on the HTML page.   |
| Site-specific summaries or bylines    | Use the same source of truth for the Markdown metadata, then check the result on real articles.   |
| A paywall or login rule               | Compare each Markdown route with the page, with and without access.                               |
| Redirected or removed articles        | Stop serving or advertising Markdown when the original HTML URL no longer represents the article. |
| Data that changes outside a post save | Purge affected Markdown URLs when that data changes.                                              |

A WordPress post or page that already converts correctly needs no custom rule.
Keep the integration limited to the cases your site actually uses.

### Match descriptions and redirects

If your HTML page uses an SEO description instead of the WordPress excerpt,
compare that description with the Markdown metadata. Your site team can supply
the same resolved description through `content_for_agents_frontmatter`. If the
SEO system returns no description, leave the plugin's excerpt or content
fallback in place. Check articles whose descriptions come from a template as
well as articles with a manually written description.

Redirect and removal rules that run on `template_redirect` or earlier already
apply to Markdown requests. A rule that sets a 404, 410 or 451 status gives the
Markdown requests it covers the page's error response. Other statuses,
such as a teaser's 403, still get Markdown with that status. A redirect from a
`/markdown` path to the post's own permalink keeps Markdown, at the cost of one
extra hop. To send that request to the HTML page instead, include
`markdown=false` in the redirect target, or veto the post with
`content_for_agents_can_serve_markdown`. A rule that matches only the page URL
does not apply to `/markdown`. For that case, see
[Redirected or removed articles](#redirected-or-removed-articles). Test an
active redirect, a removed article, and an inactive rule. If redirect rules are
cached by the integration, refresh that cache when the rules change.

## Check access before launch

WordPress's own post status, preview, and password rules apply to Markdown.
Markdown requests also run the site's `template_redirect` redirects and
`the_content` filters, so most paywalls apply without an integration. Add one
when a rule:

- hides content only in the theme template;
- hides content only in the browser, with CSS or scripts. Markdown includes it,
  as the page source does;
- redirects only the exact page address, so `/markdown` is not matched;
- adds its redirect only late in `wp` or during `template_redirect`, so it can
  run after the Markdown response;
- depends on something other than login or cookies, such as user agent, IP
  address, referrer, or a metered count. Also keep those responses out of
  shared caches.

Code that you add through `content_for_agents_pre_markdown` or a block callback
returns its result without going through the paywall's content filter. It must
check access itself.

For a gated article, check all three Markdown routes with an entitled visitor
and an unentitled visitor. Repeat after the site's edge cache has been warmed.
Without access, Markdown should include no more than the page does, and one
visitor's response must not be served to another. Block callbacks depend on HTML
comments, so a plugin that strips comments from content also disables them.

## Check the finished content

Use real examples from your site. At minimum, review:

1. A standard post that needs no integration.
2. An article with each custom block type the integration handles.
3. An article with a custom summary, byline, or other metadata.
4. A gated article, if the site has one.
5. A redirected or removed article, if the site has those rules.
6. An article after its content or integration-owned data changes.

Compare the Markdown with the visible HTML. Check that links lead to the right
place, hidden content stays hidden, and updated content appears after the cache
refreshes. If a custom block changes which child blocks are visible, its
Markdown should follow the same rule.

The [plugin guide](PLUGIN-GUIDE.md) describes the behavior customers can expect.

## Implementation reference for your site team

The sections below record the plugin contracts for the people implementing
your site integration. They are not needed to use standard posts and pages.

### Enable a post type

The plugin adds `content-for-agents` support to `post` and `page` at `init`
priority 5. Other types need that support flag and must pass WordPress's
`is_post_type_viewable()` check. Add support after registering the type:

```php
add_action( 'init', static function (): void {
	add_post_type_support( 'book', 'content-for-agents' );
}, 20 );
```

An integration can instead include `content-for-agents` in its
`register_post_type()` `supports` array.

### Block callbacks

`content_for_agents_register_block_callbacks` runs at `init` priority 5.
Register callbacks from a site plugin or MU plugin that loads before that
point:

```php
add_action( 'content_for_agents_register_block_callbacks', static function (): void {
	\Content_For_Agents\Block_Markdown_Registry::register(
		'example/summary',
		static function ( array $block, \WP_Post $post ): string {
			$text = $block['attrs']['summary'] ?? '';
			return is_string( $text ) ? sanitize_text_field( $text ) : '';
		}
	);
} );
```

The callback receives a parsed block array and the post. Return a Markdown
string, `''` or `null` to suppress the block, or `WP_Error` to request
rendered-HTML fallback.
A callback's result is authoritative, including list markers and children.
Shortcodes inside the block still run, and the callback's result replaces their
output. A callback does not run if a content filter removes its block. If a
plugin hides only that block, the result depends on the filter it uses:
[`render_block`](https://developer.wordpress.org/reference/hooks/render_block/)
leaves the callback running, while
[`render_block_{name}`](https://developer.wordpress.org/reference/hooks/render_block_this-name/)
prevents it. A callback that returns restricted data must check access itself:

```php
\Content_For_Agents\Block_Markdown_Registry::register(
	'example/members-figures',
	static function ( array $block, \WP_Post $post ): string {
		// Use the same check as the block's HTML, such as your membership plugin's.
		if ( ! is_user_logged_in() ) {
			return '';
		}
		$figures = $block['attrs']['figures'] ?? '';
		return is_string( $figures ) ? sanitize_text_field( $figures ) : '';
	}
);
```

To delegate selected children, call
`( new \Content_For_Agents\Markdown_Converter() )->blocks_to_markdown( $blocks, $post )`
which returns a string with any recovered child content. Without a parent
callback, child callbacks still apply inside the parent's rendered HTML. Keep a
parent's Markdown visibility consistent with its HTML renderer.

`Block_Markdown_Registry::register()`, `get()`, and `has()` are public. A later
registration for the same block name replaces the earlier one. A registered
callback's result passes through `content_for_agents_block_{block-name}` with
the parsed block and post. A missing callback uses the plugin's built-in
handling or rendered-HTML conversion.

Invalid return types, exceptions, and `WP_Error` results from a block callback
are logged. The fallback renders that entire block as HTML and converts it to
Markdown. Child Markdown callbacks are skipped in this fallback so the parent
HTML renderer keeps control of visibility. A failed block output filter keeps
the callback's original Markdown. A throwing dynamic render callback is omitted
without discarding its working siblings, and so is a throwing shortcode. A
throwing block render filter omits that block, and that response does not enter
a shared cache. A throwing `the_content` filter fails the request with a 500
response, as it fails the HTML page.

The pre-Markdown filter falls back to normal conversion on failure. A failed body
filter keeps the unfiltered body. Failed
frontmatter overrides, including unserializable values, keep the default
metadata. If the default metadata cannot be generated, frontmatter is omitted
while the heading and body remain available.

`blocks_to_markdown()` returns a string. `post_to_markdown()` returns the body
or a `WP_Error` for critical WordPress processing failures, such as post setup,
block parsing, or URL normalization. The endpoint logs these failures and
returns a generic HTTP 500; it does not substitute a different block parser.

Every encountered failure is logged, including repeats. Logs identify the site,
post, and failing block when available, with the first underlying `WP_Error`
message and the exception class and message when applicable. Additional error
data and stack traces are not logged or included in the Markdown response. PHP
warnings retain normal WordPress behavior.

### Redirected or removed articles

A redirect or 410 rule that matches only a post's exact path does not cover the
URLs under it: WordPress's own `/embed/` and `/feed/` endpoints, and `/markdown`.
The simplest fix is a prefix or wildcard rule for the post's path, such as
`/old-post/*`, so all of them follow the page.

When rules must stay exact, veto the Markdown response and discovery link when
the page URL no longer serves the post. This example uses Rank Math's
active-rule matcher, including redirects and 410 Gone rules. For another redirect system, replace the class
checks and matcher with its read-only check.

```php
add_filter(
	'content_for_agents_can_serve_markdown',
	static function ( bool $allowed, WP_Post $post ): bool {
		if ( ! $allowed
			|| ! class_exists( '\RankMath\Helper' )
			|| ! class_exists( '\RankMath\Redirections\DB' )
			|| ! \RankMath\Helper::is_module_active( 'redirections' ) ) {
			return $allowed;
		}

		$permalink = get_permalink( $post );
		$path      = is_string( $permalink ) ? wp_parse_url( $permalink, PHP_URL_PATH ) : null;
		$home_path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		if ( ! is_string( $path ) || ! is_string( $home_path ) || ! str_starts_with( $path, $home_path ) ) {
			return $allowed;
		}

		$uri = trim( urldecode( substr( $path, strlen( $home_path ) ) ), '/' );
		if ( '' === $uri ) {
			return $allowed;
		}

		return false === \RankMath\Redirections\DB::match_redirections( $uri );
	},
	10,
	2
);
```

### Filters and actions

| Hook                                       | Contract                                                                                                                                                                                                                                             |
| ------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `content_for_agents_pre_markdown`          | Receives `null` and the post. Return `null` for normal conversion, or a string for the body. Failures are logged and use normal conversion.                                                                                                          |
| `content_for_agents_after_markdown`        | Receives the converted body and post during response assembly. Return a string; failures keep the unfiltered body. Direct `post_to_markdown()` calls do not run it.                                                                                  |
| `content_for_agents_frontmatter`           | Receives the metadata array and post. Return an array. Replace `authors` to change bylines. Failures keep default metadata.                                                                                                                          |
| `content_for_agents_can_serve_markdown`    | Receives `true`, post, and `response` or `discovery`. Return `false` to veto access. It cannot override WordPress access checks. Exceptions and `WP_Error` deny access and are logged.                                                               |
| `content_for_agents_can_cache_markdown`    | Receives `true` and post when core rules permit shared caching. Return `false` for private, no-store response headers. Exceptions and `WP_Error` disable shared caching and are logged.                                                              |
| `content_for_agents_block_{block-name}`    | Receives a registered callback result, parsed block, and post. Return a string (including `''`) or `null`; empty output suppresses the block. Failures keep the original callback result. This filter runs only when a block callback is registered. |
| `content_for_agents_content_signal_values` | Receives the default values. Return an array of site-wide values for `ai-train`, `search`, and `ai-input`, or an empty array to omit the signal. Failures keep the default values.                                                                   |

`content_for_agents_register_block_callbacks` is the registration action used
above. `content_for_agents_set_context` and `content_for_agents_clear_context`
are optional actions for integrations that need a conversion context. The base
plugin does not set one. Block callbacks can read it with
`Block_Markdown_Registry::get_context()`. Clear a context in `try/finally`.

The frontmatter defaults to `title`, `description`, `date`, `authors`, `url`,
`categories`, and `tags`. Empty values are removed. Values may be nested
arrays, strings, finite numbers, booleans, or null, up to 32 levels deep.
Objects and resources are unsupported. The description uses the post's excerpt.
Without one, it uses the first 55 words of the filtered content, following the
`excerpt_length` and `excerpt_more` filters. `get_the_excerpt` filters apply
only to posts with an excerpt. With `content_for_agents_pre_markdown`, the
description is trimmed from the supplied Markdown.

Content-Signal defaults to `search=yes, ai-input=yes`. It omits `ai-train`, so
the plugin neither grants nor restricts training on the site's behalf. To send
`ai-train`, add it to the values the filter receives. The filtered array
replaces the default, and keys missing from it are not sent. The filter accepts
booleans, `yes`/`no`, `true`/`false`, and `1`/`0`. Unknown keys and values are
omitted. The header and public site's `robots.txt` use the same site-wide
values.

Earlier versions also read the `content_for_agents_content_signal` option.
The plugin now ignores it. If your site saved values there, return them from
the filter instead, or the default is sent.

### Access and cache rules

The plugin applies WordPress post type, status, password, and preview checks
before calling the access filter. Discovery is limited to published,
unprotected posts. Use `content_for_agents_can_serve_markdown` to deny access
that the site's content filters and redirects do not restrict.

A request with any cookie, or a query parameter other than the plugin's routing
parameters, receives private, no-store headers. For access that depends on
something else, return `false` from `content_for_agents_can_cache_markdown` for
that post. After changing a site-wide access rule, purge cached Markdown.

Recovered responses follow the normal cache policy, except that omitting a
block because its render filter failed makes the response private and no-store. Otherwise-eligible public
responses may enter VIP's edge cache with omitted blocks or fallback content
and remain there until normal expiry or a purge. Authenticated, preview,
password-authorized, and site-designated visitor-specific responses remain
private and no-store. A failing cache-policy hook also disables shared caching.
The plugin does not cache generated documents in the WordPress object cache
or set a public cache lifetime. Edge-cache hits do not run conversion or log
new conversion failures.

All Markdown routes answer at the end of `template_redirect`. The Accept route
uses a case-sensitive substring match for lowercase `text/markdown`, including
values with `q=0`, and only handles GET and HEAD. Eligible HTML responses vary
by `Accept` in the page cache.

The plugin purges supported URLs when posts change and queues related purges
for category, tag, and author display-name changes. For integration-owned data
changed outside these hooks, call:

```php
\Content_For_Agents\Markdown_Cache_Invalidator::invalidate_post( $post_id );
```

This queues the post and its parent's Markdown and base URLs for VIP edge-cache
purging. Call before permanent deletion if the former permalink must be
purged. VIP sends queued purges asynchronously, so the edge may not refresh
immediately.

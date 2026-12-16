# How the Markdown response is built

This document explains the conversion decisions that matter when a site adds
custom blocks or filters. For the hooks and their return values, see
[Adapt Content for Agents to your site](SITE-SETUP.md).

```mermaid
flowchart TD
    A[Markdown request] --> R{Did WordPress or a plugin redirect or end it?}
    R -- Yes --> X[Stop]
    R -- No --> B{May this visitor read the post?}
    B -- No --> X
    B -- Yes --> C{Site supplies a Markdown body?}
    C -- Yes --> G[Use that body]
    C -- No --> D[Apply the_content to the stored content]
    D --> E[Convert the HTML, using block callbacks where registered]
    E --> G
    G --> I[Build metadata from post and visible content]
    I --> J[Apply the body filter]
    J --> K[Send Markdown and response headers]
```

## When the request is served

All three routes respond at the end of `template_redirect`, after the site's
redirects and access rules. For a `/markdown` path, the plugin sets the main
query during `parse_request`, so conditional tags such as `is_singular()` work
as they do on the post's page. A site redirect from a `/markdown` path to the
post's own permalink, such as a theme's canonical redirect, goes to the post's
`?markdown=true` URL instead, which runs the access rules again. When a rule has
already set a 404, 410 or 451 status, such as a redirect manager's 410, the
plugin leaves the response to WordPress.

## Which content becomes Markdown

`Markdown_Converter` applies `the_content` to the post's stored `post_content`
and converts the result, so paywalls and other content filters apply. Theme
template output, such as headers, sidebars, and comments, is not included.

The `content_for_agents_pre_markdown` filter can supply a complete body instead,
for example when a post type stores its own Markdown. `the_content` does not run
then, so the filter must check access itself.

Block callbacks run during HTML conversion. While a post renders, the converter
puts HTML comments around the output of each block that has a callback. A
callback runs only if its comments are still present after all content filters.
For a marked block:

1. A registered callback receives the parsed block and post. Its Markdown
   replaces the block's HTML, then passes to
   `content_for_agents_block_{block-name}`. Empty output omits the block.
2. A parent callback owns the whole block subtree. It must include any children
   it wants, and can call `blocks_to_markdown()` for selected child blocks.
3. Callbacks run only for blocks of the requested post, not for posts that a
   Query Loop or similar block displays.

A callback still runs when a `render_block` filter empties or replaces its
block, so a callback that returns restricted data must check access itself.
`blocks_to_markdown()` does not run `the_content`.

## What the HTML path does

Conversion has two steps. `HTML_To_Markdown_Converter` reads the HTML into a
tree of `Markdown_Node` objects, then `Markdown_Output_Writer` writes the tree
out. The second step applies all spacing.

An unregistered shortcode remains as text, as it does on the page. Core embeds
keep their URL. Automatic embedding of bare URLs is turned off during
conversion.

The converter targets CommonMark, with GFM tables and strikethrough. It keeps
headings, lists, links, images, quotes, captions, and code readable. Audio,
video, and iframe sources generally become links instead of interactive
players. It uses inline HTML only when Markdown cannot express the original
formatting, such as subscript, superscript, or emphasis whose markers CommonMark
would not read as emphasis. Inline quotations become the quotation marks a
browser draws. The implementation draws on the deferred block model in
[html-to-md](https://github.com/dmsnell/html-to-md).

## How the document is assembled

The endpoint first checks WordPress and plugin access rules. It then gets the
filtered post title and converts the body. Frontmatter is built from the post
and the filtered content. Only after frontmatter is built does
`content_for_agents_after_markdown` change the body. The endpoint joins
frontmatter, the post-title heading, and the body. A description derived from
the content therefore reflects it **before** the after-Markdown filter. An
integration that needs a different description should use
`content_for_agents_frontmatter`.

Callback failures use rendered-HTML fallback for the entire failed subtree;
child Markdown callbacks are skipped so the parent renderer retains its
visibility decisions. A failed block output filter keeps the callback result.
Dynamic render callbacks are temporarily guarded during HTML rendering so a
throwing child does not discard its working siblings. The original callbacks
are restored in `finally`. A throwing shortcode loses only its own output.
Other conversion failures are logged.

A throwing `the_content` filter fails the request with a 500 response, as it
fails the HTML page, so a failed paywall never shows the whole post. A throwing
block render filter omits that block, and that response is not stored in a
shared cache.

Pre-Markdown, body, and frontmatter filter failures are logged and use
their defaults. If default metadata generation fails, the body remains
available without frontmatter. Access-policy failures deny Markdown, while
cache-policy failures disable shared caching.

Critical WordPress post setup, parsing, or URL-normalization failures still
produce a generic HTTP 500. No alternate block parser or hand-built post globals
are substituted. Direct `post_to_markdown()` callers receive the body or a
`WP_Error`; they do not get frontmatter or the after-Markdown filter.
`blocks_to_markdown()` returns recovered strings. Every encountered failure is
logged, including repeats; edge-cache hits do not run conversion or logging.

The endpoint sends the canonical HTML link, token estimate, Content-Signal,
and `noindex` response headers with the document. Eligible public responses
may be served from VIP's edge cache, including recovered responses with omitted
blocks or fallback content. These remain cached until normal expiry or a purge.
Responses that omitted a block because its render filter failed are not cached.
Private and visitor-specific responses
need private, no-store headers; see the [access and cache rules](SITE-SETUP.md#access-and-cache-rules).

## Why the post context is reset

WordPress and site callbacks may read global `$post` even when they receive a
post argument. `Post_Context` temporarily sets the requested post and restores
the caller's globals afterward. The title, body conversion, and response
assembly each use a separate context. Within those phases, extension hooks also
preserve the surrounding globals. Restoration happens
before recovery continues, so a callback that changes `$post` and then fails
cannot make fallback rendering read another post. These inner scopes capture
existing globals without repeating WordPress post setup. This prevents a title filter that
changes global `$post` from making later metadata or excerpts use another
post. Direct converter calls also get the correct context.

For the sampled usage counters, see [Analytics on WordPress VIP](../README.md#analytics-on-wordpress-vip).

For the trade-offs behind this behavior, see [Decisions](DECISIONS.md).

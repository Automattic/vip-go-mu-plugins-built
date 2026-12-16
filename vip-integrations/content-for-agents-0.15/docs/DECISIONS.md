# Decisions

This file records choices between defensible alternatives where the project
accepts a known cost. Revisit one only with new evidence. To add or change a
record, follow the
[pull-request skill](../.agents/skills/pull-request/SKILL.md).

## 2026-10-15: Accept matching ignores q-values (monitored)

VIP's edge cache keeps one Markdown variant of each URL. Every Accept value that
contains `text/markdown` gets that variant, whatever its q-value. If the plugin
returned HTML to `Accept: text/html, text/markdown;q=0.5`, the cache could serve
that HTML to later Markdown requests.

The Accept route serves Markdown whenever the header contains `text/markdown`,
whatever its q-value. See `Markdown_Endpoint::request_wants_markdown_accept()`.

The alternative was q-value negotiation with `no-store` on the HTML response.
That keeps HTML out of the Markdown variant, but later Markdown requests for the
URL can bypass the cache. The cost: a client that ranks Markdown low, or sends
`q=0`, gets Markdown. It must leave `text/markdown` out of Accept to get HTML.
Revisit if the edge cache can vary on q-values, or if a host shim can honor them
without caching HTML as Markdown.

## 2026-12-09: Markdown follows the page

Paywall, membership, SEO, and redirect plugins decide what a post's page
shows. Markdown that bypasses them exposes content the page hides.

If the regular page would be served, Markdown is served, with the same
redirects, content filters, and access rules. Code a site installs owns its own
behavior.

The alternative was code for specific membership, SEO, and redirect products.
It would cover only the products we know and tie the base plugin to them. The
cost: a site whose paywall hides content outside WordPress filters exposes that
content in Markdown until the site follows the extension contracts.

## 2026-12-09: Players become links

Audio, video, and embeds play in the browser. Markdown cannot play them.

Each player becomes its link or URL.

The alternative was keeping the player's HTML or writing a preview of the
embedded page. Raw HTML is noise for most Markdown readers, and a preview can
show text that a paywall hid from the page. The cost: a reader sees a URL
where the page shows a player.

## 2026-12-10: Gone posts get the page's response

A redirect manager can answer a removed post with a 410 and still let the
request reach the plugin. A paywall teaser can also set a status, such as 403,
and show a shortened post.

When a 404, 410, or 451 status is set before the plugin serves, Markdown
requests leave the response to WordPress. They get the same error page as the
browser. Other statuses still get Markdown with that
status. See `Markdown_Endpoint::maybe_serve_query()`.

The alternative was stepping aside for any status of 400 or higher. That would
send a paywall teaser's HTML to Markdown clients. The cost: a plugin that sets
401 or 403 without changing the content still exposes the post, as before.

## 2026-12-10: `/markdown` is an endpoint under the post

Redirect and 410 rules are often keyed on a post's exact path, so they do not
match `{permalink}/markdown`. WordPress's own `/embed/` and `/feed/` URLs for a
post have the same gap.

`/markdown` stays an endpoint under the post. Sites use a prefix or wildcard
rule, such as `/old-post/*`, or veto the request through the extension
contracts. A site redirect from `/markdown` to the post's own permalink goes to
its `?markdown=true` URL.

The alternatives were redirecting `/markdown` to `?markdown=true`, which makes
the path URL pointless, or rewriting the request path, which hides the Markdown
request from other code. The cost: sites with exact-path rules must widen them.

## 2026-12-10: Layout matches the browser

Trunk's converter wrote some structures differently from the rendered page,
such as a details summary, a paragraph inside a list item, or text around an
empty block.

Where they differ, the browser view wins. Button and tab labels are dropped,
and a quote keeps its trailing empty `>` line.

The alternative was keeping trunk's layout and its tests. Readers would see
Markdown that does not match the page they compare it with. The cost: sites
that parse trunk's exact output see different spacing.

## 2026-12-10: Markdown before HTML

CommonMark reads `*` and `**` as emphasis only when the characters around the
markers allow it. Emphasis that starts or ends with punctuation, such as a
quoted question, often fails that rule.

The converter writes Markdown syntax wherever a CommonMark parser reads it.
It uses inline HTML only when Markdown cannot express the formatting, such as
emphasis pressed against a letter, subscript, and superscript. A line break at
the edge of emphasis moves outside its markers.

The alternatives were inline HTML for all punctuated emphasis, which is noise
for Markdown readers, or dropping the formatting, which loses content. The
cost: more cases in the inline buffer.

## 2026-12-10: Inline quotations become quotation marks

Markdown has no inline quote syntax.

`<q>` becomes the marks a browser draws: double quotes outside, single quotes
nested.

The alternative was keeping `<q>` as inline HTML. A Markdown reader would see
the tag instead of the quotation marks. The cost: the quotation's markup is
lost, and the marks are always curly English quotes, whatever the page's
language.

## 2026-12-10: No-wrap row groups stay separate paragraphs (monitored)

A row with "Allow to wrap to multiple lines" turned off keeps its items on one
line in the browser, such as a stat built from a `99.99` paragraph and a
`<sub>%</sub>` paragraph.

Markdown writes each item as its own paragraph.

The `is-nowrap` class only controls wrapping on narrow screens, so it cannot
tell a split phrase from separate items. Joining every no-wrap row would merge
items that are meant to be separate. The cost: a phrase split across row items
reads as separate lines. Revisit if sites report split phrases.

## 2026-12-11: The default Content-Signal leaves out `ai-train`

Sites that never configured Content-Signal sent `ai-train=yes` in Markdown
headers and `robots.txt`. That grants AI training permission that nobody at
the site chose. A model cannot unlearn content after training on it.

The default is `search=yes, ai-input=yes`. The Content Signals Policy says an
absent signal neither grants nor restricts permission. Serving content to
agents is the plugin's purpose, so `search` and `ai-input` stay `yes`.

A default of `ai-train=no` is more cautious, but it still states a preference
for the site. Keeping `ai-train=yes` changes no output, but it speaks for
sites on a commercially sensitive choice. The cost: sites that want
`ai-train=yes` must now add it with the
`content_for_agents_content_signal_values` filter.

## 2026-12-11: Content-Signal comes only from the filter

Sites could set Content-Signal in two ways: the
`content_for_agents_content_signal` option, written by site code or WP-CLI, or
the `content_for_agents_content_signal_values` filter. No screen shows the
option, so a forgotten saved value could override the default unnoticed,
including an old `ai-train=yes`.

The plugin no longer reads the option. The filter is the only way to change
the signal, and the plugin stores no settings of its own.

Keeping the read would honor every saved value, but it keeps a second,
invisible configuration path. The cost: a site that saved values in the
option gets the default until it moves them into the filter. If it saved
`ai-train=no` or `search=no`, those restrictions stop being sent until then.

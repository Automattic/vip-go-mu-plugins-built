/**
 * The "Full C2PA manifest" section of the public provenance report.
 *
 * The report page already shows what this site recorded. The decoded manifest
 * is a different thing: it is what the public verify route returns, the same
 * route and the same request shape the reader dialog uses. This file asks for
 * it once, the first time a reader opens the section, and never on a page
 * where nobody does.
 *
 * The manifest is signed data written by a signer this page does not control,
 * so it is rendered with textContent. Nothing here builds markup from it.
 */
(function () {
    'use strict';

    var SECTION_SELECTOR = 'details[data-encypher-section="full-c2pa-manifest"]';

    // The server refuses to embed a manifest above this size, so a larger
    // body is not one this route produced. The page refuses it before
    // parsing rather than spending a reader's memory proving that.
    var MAX_RESPONSE_CHARS = 2097152;

    // What goes on screen. The whole manifest stays available as a download:
    // a 30 MB <pre> is unreadable and costs the browser far more than the
    // reader gains from scrolling it.
    var MAX_PREVIEW_CHARS = 204800;

    // The most characters two-space formatting may add. The body is capped
    // at 2 MB, but nesting multiplies indentation: a wide array deep in the
    // tree gains two characters per level on every line, which can reach
    // hundreds of megabytes from a body that passed the cap. Past this the
    // manifest is shown and downloaded compact instead.
    var MAX_FORMAT_EXTRA_CHARS = 2097152;

    /** Per-section load state, keyed by the section element. */
    var states = new WeakMap();

    function parts(section) {
        return {
            loading: section.querySelector('.manifest-loading'),
            error: section.querySelector('.manifest-error'),
            retry: section.querySelector('.manifest-retry'),
            truncated: section.querySelector('.manifest-truncated'),
            json: section.querySelector('.manifest-json'),
            actions: section.querySelector('.manifest-actions'),
            download: section.querySelector('.manifest-download')
        };
    }

    function show(nodes, visible) {
        for (var index = 0; index < nodes.length; index += 1) {
            if (nodes[index]) {
                nodes[index].hidden = !visible;
            }
        }
    }

    /**
     * A file name a reader can trace back to this record.
     *
     * An instance id is a URN, which carries characters a file name should
     * not, so every run of them collapses to a single hyphen.
     */
    function fileName(section) {
        var instanceId = String(section.getAttribute('data-encypher-instance-id') || '');
        var safe = instanceId.replace(/[^A-Za-z0-9._-]+/g, '-').replace(/^-+|-+$/g, '');
        return (safe || 'c2pa') + '.c2pa-manifest.json';
    }

    function manifestFrom(payload) {
        var details = payload && typeof payload === 'object' ? payload.details : null;
        var manifest = details && typeof details === 'object' ? details.c2pa_manifest : null;
        return manifest && typeof manifest === 'object' ? manifest : null;
    }

    function request(section) {
        var url = String(section.getAttribute('data-encypher-verify-url') || '');
        var postId = Number(section.getAttribute('data-encypher-post-id'));
        var nonce = section.getAttribute('data-encypher-nonce');
        if (!url || !postId) {
            return Promise.resolve(null);
        }

        // The public check route is anonymous by design. A report page shared
        // as a link reaches readers who have no nonce at all, so the header
        // goes out only when this page really carries one.
        var headers = { 'Content-Type': 'application/json' };
        if (nonce) {
            headers['X-WP-Nonce'] = String(nonce);
        }

        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: headers,
            // The reduced verdict every other reader surface consumes carries
            // no manifest. This is the one caller that asks for it.
            body: JSON.stringify({ post_id: postId, include: 'manifest' })
        }).then(function (response) {
            if (!response.ok) {
                return null;
            }
            return response.text().then(function (body) {
                if (typeof body !== 'string' || body.length > MAX_RESPONSE_CHARS) {
                    return null;
                }
                try {
                    return manifestFrom(JSON.parse(body));
                } catch (error) {
                    // Unparseable, or nested deeply enough to exhaust the
                    // parser. Either way this page has no manifest to show.
                    return null;
                }
            }, function () { return null; });
        }).catch(function () {
            // The request never completed, so nothing is known. A retry is
            // the one action that can plausibly differ.
            return null;
        });
    }

    /**
     * Whether two-space formatting of `value` adds at most `budget`
     * characters.
     *
     * Counts exactly what JSON.stringify(value, null, 2) inserts: for a
     * non-empty container at depth d with n members, a newline and
     * 2*(d+1) spaces before each member and a newline and 2*d spaces before
     * the closing bracket, plus one space after each object key's colon.
     * The walk is iterative, so nesting cannot exhaust the call stack, and
     * stops as soon as the budget is spent.
     */
    function formattingFits(value, budget) {
        var extra = 0;
        var stack = [{ value: value, depth: 0 }];
        while (stack.length > 0) {
            var item = stack.pop();
            var node = item.value;
            if (node === null || typeof node !== 'object') {
                continue;
            }
            if (typeof node.toJSON === 'function') {
                node = node.toJSON();
                if (node === null || typeof node !== 'object') {
                    continue;
                }
            }
            var isArray = Array.isArray(node);
            var members = isArray ? node : Object.keys(node).filter(function (key) {
                var member = node[key];
                return member !== undefined && typeof member !== 'function' && typeof member !== 'symbol';
            });
            var count = members.length;
            if (count === 0) {
                continue;
            }
            extra += count * (1 + 2 * (item.depth + 1)) + (1 + 2 * item.depth) + (isArray ? 0 : count);
            if (extra > budget) {
                return false;
            }
            for (var index = 0; index < count; index += 1) {
                stack.push({
                    value: isArray ? node[index] : node[members[index]],
                    depth: item.depth + 1
                });
            }
        }
        return true;
    }

    /** Render, or throw. The caller decides what a throw means. */
    function renderManifest(section, manifest) {
        var node = parts(section);
        var text = formattingFits(manifest, MAX_FORMAT_EXTRA_CHARS)
            ? JSON.stringify(manifest, null, 2)
            : JSON.stringify(manifest);
        var truncated = text.length > MAX_PREVIEW_CHARS;
        if (node.json) {
            node.json.textContent = truncated ? text.slice(0, MAX_PREVIEW_CHARS) : text;
        }
        if (node.download && typeof Blob === 'function' && typeof URL !== 'undefined' && URL.createObjectURL) {
            var previous = node.download.getAttribute('href');
            if (previous && previous.indexOf('blob:') === 0 && URL.revokeObjectURL) {
                URL.revokeObjectURL(previous);
            }
            // The download is the whole manifest, whatever the preview shows.
            node.download.setAttribute('href', URL.createObjectURL(
                new Blob([text], { type: 'application/json' })
            ));
            node.download.setAttribute('download', fileName(section));
        }
        show([node.loading, node.error, node.retry], false);
        show([node.truncated], truncated);
        show([node.json, node.actions, node.download], true);
    }

    function renderFailure(section) {
        var node = parts(section);
        show([node.loading, node.truncated, node.json, node.actions, node.download], false);
        show([node.error, node.retry], true);
    }

    function load(section) {
        var state = states.get(section);
        if (!state || state.loaded || state.pending) {
            return;
        }
        state.pending = true;

        var node = parts(section);
        show([node.error, node.retry, node.truncated, node.json, node.actions, node.download], false);
        show([node.loading], true);

        request(section).then(function (manifest) {
            state.pending = false;
            if (!manifest) {
                renderFailure(section);
                return;
            }
            try {
                renderManifest(section, manifest);
            } catch (error) {
                // Serialising or painting it gave way. The section is only
                // settled once a reader can actually see the manifest, so
                // the retry stays live.
                renderFailure(section);
                return;
            }
            state.loaded = true;
        });
    }

    function attach(section) {
        if (states.has(section)) {
            return;
        }
        states.set(section, { loaded: false, pending: false });

        section.addEventListener('toggle', function () {
            if (section.open) {
                load(section);
            }
        });

        var retry = parts(section).retry;
        if (retry) {
            retry.addEventListener('click', function (event) {
                if (event && typeof event.preventDefault === 'function') {
                    event.preventDefault();
                }
                load(section);
            });
        }

        if (section.open) {
            load(section);
        }
    }

    function boot() {
        var sections = document.querySelectorAll(SECTION_SELECTOR);
        for (var index = 0; index < sections.length; index += 1) {
            attach(sections[index]);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }

    window.EncypherReportManifest = { boot: boot, fileName: fileName };
}());

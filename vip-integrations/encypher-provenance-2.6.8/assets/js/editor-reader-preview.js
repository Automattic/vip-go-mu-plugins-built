/**
 * "Preview what readers see" for the block editor.
 *
 * It answers one question an editor cannot otherwise answer without
 * publishing: what will a reader read in the provenance dialog for this draft?
 *
 * Nothing is saved, signed or published. The facts come from the existing
 * editor-preview projection, which is the same bounded draft projection the
 * disclosure table uses, so this preview cannot claim more than that route
 * already discloses. The result is clearly labelled as what readers would see
 * after the article is signed and checked, and the signing time is left out
 * rather than invented.
 */
(function (wp) {
    'use strict';

    if (!wp || !wp.plugins || !wp.element || !wp.components || !wp.data) {
        return;
    }

    var config = window.EncypherReaderPreview || {};
    var strings = config.strings || {};
    var el = wp.element.createElement;
    var useState = wp.element.useState;
    var Button = wp.components.Button;
    var Modal = wp.components.Modal;
    var SelectControl = wp.components.SelectControl;
    var Spinner = wp.components.Spinner;
    var PluginMoreMenuItem = (wp.editPost && wp.editPost.PluginMoreMenuItem)
        || (wp.editor && wp.editor.PluginMoreMenuItem);
    var PluginPrePublishPanel = (wp.editPost && wp.editPost.PluginPrePublishPanel)
        || (wp.editor && wp.editor.PluginPrePublishPanel);
    var PluginPostPublishPanel = (wp.editPost && wp.editPost.PluginPostPublishPanel)
        || (wp.editor && wp.editor.PluginPostPublishPanel);

    if (!PluginMoreMenuItem) {
        return;
    }

    /**
     * Meta this plugin owns and the preview projection accepts.
     *
     * WordPress core and other plugins keep their own post meta in the same
     * object, including array-valued entries such as core's footnotes. Sending
     * the editor's whole meta object made every preview fail on a normal post,
     * because the projection route deliberately refuses fields it does not
     * own. Only these keys are ours to preview.
     */
    var PLUGIN_META_KEYS = [
        '_encypher_editorial_metadata',
        '_encypher_reader_display_policy',
        '_encypher_rights',
        '_encypher_identity_profile_id',
        '_encypher_public_provenance_note',
        '_encypher_credit_line',
        '_encypher_source',
        '_encypher_transmission_reference',
        '_encypher_digital_source_type'
    ];

    function pluginMeta(meta) {
        var own = {};
        PLUGIN_META_KEYS.forEach(function (key) {
            if (Object.prototype.hasOwnProperty.call(meta, key)) {
                own[key] = meta[key];
            }
        });
        return own;
    }

    /** The draft the editor currently holds, in the editor-preview shape. */
    function currentDraft() {
        var editor = wp.data.select('core/editor');
        if (!editor) {
            return null;
        }
        var meta = editor.getEditedPostAttribute('meta') || {};
        var content = editor.getEditedPostContent() || '';
        var title = editor.getEditedPostAttribute('title') || '';
        var excerpt = editor.getEditedPostAttribute('excerpt') || '';
        var author = Number(editor.getEditedPostAttribute('author') || 0);
        var draft = {
            content: content,
            title: title,
            excerpt: excerpt,
            meta: pluginMeta(meta)
        };
        var byline = '';
        var core = wp.data.select('core');
        if (author > 0) {
            draft.author = author;
            if (core && typeof core.getEntityRecord === 'function') {
                var user = core.getEntityRecord('root', 'user', author);
                byline = user && user.name ? String(user.name) : '';
            }
        }
        return {
            postId: editor.getCurrentPostId(),
            draft: draft,
            preview: {
                title: String(title).slice(0, 1024),
                byline: byline.slice(0, 1024),
                opening: String(excerpt || content).slice(0, 8192)
            },
            digitalSourceType: String(meta._encypher_digital_source_type || '')
        };
    }

    /**
     * Article-scoped rows the projection says are both included in the signed
     * record and visible to readers. A row that is excluded or hidden is not a
     * reader fact, so it never reaches the preview.
     */
    function readerFacts(projection) {
        var disclosure = (projection && projection.disclosure) || {};
        var rows = Array.isArray(disclosure.rows) ? disclosure.rows : [];
        return rows.filter(function (row) {
            return row
                && String(row.scope || '').toLowerCase().indexOf('article') === 0
                && row.included === true
                && row.shown === true
                && row.value;
        }).map(function (row) {
            return { label: String(row.field), value: String(row.value) };
        });
    }

    function buildPreview(outcome) {
        var current = currentDraft();
        if (!current || !current.postId) {
            return Promise.reject(new Error('no_post'));
        }
        return wp.apiFetch({
            path: 'encypher-provenance/v1/editor-preview',
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.restNonce || '' },
            data: { post_id: current.postId, draft: current.draft, include_rights: false }
        }).then(function (projection) {
            var body = new URLSearchParams();
            body.set('action', config.action);
            body.set('nonce', config.nonce);
            // The render endpoint authorizes against this post, not against a
            // settings capability, so every editor who may edit it may preview
            // what its readers would see.
            body.set('post_id', String(current.postId));
            body.set('draft[outcome]', outcome);
            body.set('draft[title]', current.preview.title);
            body.set('draft[byline]', current.preview.byline);
            body.set('draft[opening]', current.preview.opening);
            body.set('draft[digital_source_type]', current.digitalSourceType);
            readerFacts(projection).forEach(function (fact, index) {
                body.set('draft[facts][' + index + '][label]', fact.label);
                body.set('draft[facts][' + index + '][value]', fact.value);
            });
            return fetch(config.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            });
        }).then(function (response) {
            return response.json();
        }).then(function (result) {
            if (!result || !result.success || !result.data || !result.data.documents) {
                throw new Error('no_document');
            }
            var documents = result.data.documents;
            var key = Object.keys(documents)[0];
            return documents[key];
        });
    }

    function ReaderPreview() {
        var openState = useState(false);
        var isOpen = openState[0];
        var setOpen = openState[1];
        var outcomeState = useState('trusted');
        var outcome = outcomeState[0];
        var setOutcome = outcomeState[1];
        var documentState = useState({ status: 'idle', html: '' });
        var doc = documentState[0];
        var setDocument = documentState[1];

        function load(nextOutcome) {
            setDocument({ status: 'loading', html: '' });
            buildPreview(nextOutcome).then(function (html) {
                setDocument({ status: 'ready', html: html });
            }).catch(function () {
                setDocument({ status: 'error', html: '' });
            });
        }

        function open() {
            setOpen(true);
            load(outcome);
        }

        /**
         * The same action offered where an editor is deciding to publish and
         * where they have just published. Both are moments when "what will a
         * reader see" is the live question, and both are rendered from this
         * script's own slots so the sidebar stays one owner's file.
         */
        function panelLink(Panel, key) {
            if (!Panel) {
                return null;
            }
            return el(
                Panel,
                { key: key, title: strings.title || 'Preview what readers see', initialOpen: false },
                el('p', null, strings.note || ''),
                el(
                    Button,
                    { variant: 'secondary', onClick: open },
                    strings.publishLink || strings.open || 'Preview what readers see'
                )
            );
        }

        return el(
            wp.element.Fragment,
            null,
            el(
                PluginMoreMenuItem,
                { icon: 'visibility', onClick: open },
                strings.open || 'Preview what readers see'
            ),
            panelLink(PluginPrePublishPanel, 'pre'),
            panelLink(PluginPostPublishPanel, 'post'),
            isOpen && el(
                Modal,
                {
                    title: strings.title || 'Preview what readers see',
                    onRequestClose: function () { setOpen(false); },
                    className: 'encypher-reader-preview-modal'
                },
                el('p', { className: 'encypher-reader-preview-note' }, strings.note || ''),
                el(SelectControl, {
                    label: strings.outcomeLabel || '',
                    value: outcome,
                    options: (config.outcomes || []).map(function (entry) {
                        return { value: entry.value, label: entry.label };
                    }),
                    onChange: function (next) {
                        setOutcome(next);
                        load(next);
                    }
                }),
                doc.status === 'loading' && el('p', null, el(Spinner, null), ' ', strings.loading || ''),
                doc.status === 'error' && el('p', { role: 'alert' }, strings.failed || ''),
                doc.status === 'ready' && el('iframe', {
                    className: 'encypher-reader-preview-frame',
                    title: strings.frame || 'Reader preview of this draft',
                    sandbox: 'allow-scripts allow-popups allow-popups-to-escape-sandbox',
                    srcDoc: doc.html
                }),
                el(
                    Button,
                    { variant: 'secondary', onClick: function () { setOpen(false); } },
                    strings.close || 'Close'
                )
            )
        );
    }

    wp.plugins.registerPlugin('encypher-reader-preview', { render: ReaderPreview });
}(window.wp));

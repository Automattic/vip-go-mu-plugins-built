/**
 * Encypher block identity and editor affordances.
 *
 * The unified Encypher sidebar owns all controls. This file keeps the stable
 * block identity, the toolbar action and the canvas signal. It loads only in
 * a post editor that can sign, and it assigns identities only to supported
 * block types. The attribute schema it relies on is declared by
 * block-schema.js, which loads in every block editor whether or not the site
 * is connected, so no editor ever drops stored block metadata.
 */
(function () {
    'use strict';

    var el = wp.element.createElement;
    var Fragment = wp.element.Fragment;
    var useEffect = wp.element.useEffect;
    var addFilter = wp.hooks.addFilter;
    var createHigherOrderComponent = wp.compose.createHigherOrderComponent;
    var BlockControls = wp.blockEditor.BlockControls;
    var ToolbarGroup = wp.components.ToolbarGroup;
    var ToolbarButton = wp.components.ToolbarButton;
    var useRegistry = wp.data.useRegistry;
    var dispatch = wp.data.dispatch;
    var brandConfig = window.EncypherProvenanceConfig || {};
    var __ = wp.i18n.__;

    var schema = window.EncypherBlockSchema;
    if (!schema || typeof schema.supported !== 'function') {
        throw new Error(__('Encypher block attributes must be registered before block identity loads.', 'encypher-provenance'));
    }
    var supported = schema.supported;

    var EDITORIAL_FIELDS = [
        'headlines',
        'by',
        'descriptions',
        'language',
        'slugline',
        'located',
        'subjects',
        'genres',
    ];


    function generateBlockId() {
        if (
            window.crypto
            && typeof window.crypto.randomUUID === 'function'
        ) {
            return 'enb_' + window.crypto.randomUUID();
        }
        return 'enb_' + 'xxxxxxxxxxxx4xxxyxxxxxxxxxxxxxxx'.replace(/[xy]/g, function (character) {
            var random = (Math.random() * 16) | 0;
            var value = character === 'x' ? random : (random & 0x3) | 0x8;
            return value.toString(16);
        });
    }

    var blockIdOwners = Object.create(null);

    /**
     * A synced pattern is a separate `wp_block` entity that many posts share.
     * Its inner blocks appear in the host post's block tree as controlled
     * inner blocks, so without this boundary the host editor would write
     * identities into the shared entity: every post using the pattern would
     * show the same identity, the duplicate repair below would rewrite it, and
     * the rewrite would travel back to every other copy. Pattern content is
     * identified in the pattern's own editor, never from a post that uses it.
     */
    var SYNCED_PATTERN_BLOCK = 'core/block';

    function ownerClientIds(blocks, blockId, owners) {
        return (blocks || []).reduce(function (result, block) {
            if (block.name === SYNCED_PATTERN_BLOCK) {
                return result;
            }
            if (block.attributes && block.attributes.encypherBlockId === blockId) {
                result.push(block.clientId);
            }
            return ownerClientIds(block.innerBlocks || [], blockId, result);
        }, owners || []);
    }

    /**
     * Where a block sits in the host post's tree.
     *
     * `found` is false for a block the host editor does not own, which is how
     * a nested editor (a synced pattern or a template part opened in its own
     * block list) reads from here.
     */
    function placementOf(blocks, clientId, insidePattern) {
        var list = blocks || [];
        for (var index = 0; index < list.length; index++) {
            var block = list[index];
            if (block.clientId === clientId) {
                return { found: true, synced: insidePattern === true };
            }
            var inner = placementOf(
                block.innerBlocks || [],
                clientId,
                insidePattern === true || block.name === SYNCED_PATTERN_BLOCK
            );
            if (inner.found) {
                return inner;
            }
        }
        return { found: false, synced: false };
    }

    function originalOwner(blocks, blockId) {
        var owners = ownerClientIds(blocks, blockId);
        var remembered = blockIdOwners[blockId];
        if (remembered && owners.indexOf(remembered) !== -1) {
            return remembered;
        }
        var owner = owners.length > 0 ? owners[0] : '';
        if (owner) {
            blockIdOwners[blockId] = owner;
        }
        return owner;
    }

    function updateBlockIdWithoutHistory(registry, props, blockId) {
        var editor = registry.dispatch('core/block-editor');
        if (
            !editor
            || typeof editor.__unstableMarkNextChangeAsNotPersistent !== 'function'
        ) {
            throw new Error(__('WordPress block history cannot mark Encypher identity repair as nonpersistent.', 'encypher-provenance'));
        }
        editor.__unstableMarkNextChangeAsNotPersistent();
        props.setAttributes({ encypherBlockId: blockId });
    }

    /**
     * A block editor that only draws a picture of a post.
     *
     * Query Loop and pattern previews mount the same blocks, with the same
     * client ids, in a provider of their own. Writing an identity there would
     * repair a block nobody is editing, against a copy of the post, and the
     * duplicate check would see one block twice.
     */
    function isPreviewEditor(store) {
        if (!store || typeof store.getSettings !== 'function') {
            return true;
        }
        var settings = store.getSettings() || {};
        return Boolean(settings.isPreviewMode || settings.__unstableIsPreviewMode);
    }

    var withBlockId = createHigherOrderComponent(function (BlockEdit) {
        return function (props) {
            // The registry this block is rendered in, not the global one: a
            // preview, a synced pattern and the post itself each have their
            // own block-editor store, and only the post's may be written to.
            var registry = typeof useRegistry === 'function' ? useRegistry() : null;
            var attributes = props.attributes || {};
            var blockId = attributes.encypherBlockId;
            var isSupported = supported(props.name);
            useEffect(function () {
                // The identity attribute has no default, so a block that has
                // never been identified reads undefined, not an empty string.
                if (!isSupported || !registry) {
                    return;
                }
                var store = registry.select('core/block-editor');
                if (!store || typeof store.getBlocks !== 'function' || isPreviewEditor(store)) {
                    return;
                }
                var blocks = store.getBlocks();
                var placement = placementOf(blocks, props.clientId);
                if (!placement.found || placement.synced) {
                    return;
                }
                if (!blockId) {
                    updateBlockIdWithoutHistory(registry, props, generateBlockId());
                    return;
                }
                var owners = ownerClientIds(blocks, blockId);
                if (owners.length <= 1) {
                    blockIdOwners[blockId] = props.clientId;
                    return;
                }
                if (originalOwner(blocks, blockId) !== props.clientId) {
                    updateBlockIdWithoutHistory(registry, props, generateBlockId());
                }
            }, [registry, props.clientId, props.setAttributes, props.name, blockId, isSupported]);
            return el(BlockEdit, props);
        };
    }, 'withEncypherBlockId');

    addFilter('editor.BlockEdit', 'encypher-provenance/with-block-id', withBlockId);

    function hasOverrideValue(field, value) {
        if (field === 'headlines' || field === 'descriptions') {
            return Array.isArray(value)
                && value.some(function (entry) {
                    return entry
                        && typeof entry === 'object'
                        && typeof entry.value === 'string'
                        && entry.value.trim().length > 0;
                });
        }
        if (field === 'subjects' || field === 'genres') {
            return Array.isArray(value)
                && value.some(function (entry) {
                    return entry
                        && typeof entry === 'object'
                        && typeof entry.name === 'string'
                        && entry.name.trim().length > 0;
                });
        }
        return typeof value === 'string' && value.trim().length > 0;
    }

    function hasEditorialDelta(editorial) {
        if (
            !editorial
            || Number(editorial.schema_version) !== 1
            || !editorial.overrides
            || typeof editorial.overrides !== 'object'
            || Array.isArray(editorial.overrides)
            || !Array.isArray(editorial.suppress)
        ) {
            return false;
        }
        var hasOverride = Object.keys(editorial.overrides).some(function (field) {
            return EDITORIAL_FIELDS.indexOf(field) !== -1
                && hasOverrideValue(field, editorial.overrides[field]);
        });
        var hasSuppression = editorial.suppress.some(function (field) {
            return EDITORIAL_FIELDS.indexOf(field) !== -1;
        });
        var hasReaderOverride = !!(
            editorial.reader_display
            && typeof editorial.reader_display === 'object'
            && !Array.isArray(editorial.reader_display)
            && editorial.reader_display.mode === 'override'
            && Array.isArray(editorial.reader_display.fields)
        );
        return hasOverride || hasSuppression || hasReaderOverride;
    }

    function toolbarLabel(attributes) {
        var metadata = hasEditorialDelta(attributes.encypherEditorial);
        var rights = !!(
            attributes.encypherRights
            && attributes.encypherRights.template
        );
        if (metadata && rights) {
            return __('Encypher: custom metadata and usage rights', 'encypher-provenance');
        }
        if (metadata) {
            return __('Encypher: custom metadata', 'encypher-provenance');
        }
        if (rights) {
            return __('Encypher: custom usage rights', 'encypher-provenance');
        }
        return __('Encypher: using article defaults', 'encypher-provenance');
    }

    function openUnifiedSidebar() {
        if (
            window.EncypherEditorSidebar
            && typeof window.EncypherEditorSidebar.open === 'function'
        ) {
            window.EncypherEditorSidebar.open('scope');
            return;
        }
        var editor = dispatch('core/edit-post');
        if (editor && editor.openGeneralSidebar) {
            editor.openGeneralSidebar('encypher-provenance-sidebar/encypher-sidebar');
        }
    }

    var withToolbar = createHigherOrderComponent(function (BlockEdit) {
        return function (props) {
            if (!supported(props.name)) {
                return el(BlockEdit, props);
            }
            var label = toolbarLabel(props.attributes || {});
            var active = hasEditorialDelta((props.attributes || {}).encypherEditorial) || !!(
                props.attributes
                && props.attributes.encypherRights
                && props.attributes.encypherRights.template
            );
            return el(
                Fragment,
                null,
                el(BlockEdit, props),
                el(
                    BlockControls,
                    { group: 'other' },
                    el(
                        ToolbarGroup,
                        null,
                        el(ToolbarButton, {
                            icon: el('img', {
                                src: brandConfig.markUrl || '',
                                alt: '',
                                'aria-hidden': 'true',
                                width: 20,
                                height: 20,
                            }),
                            label: label,
                            className: active
                                ? 'encypher-toolbar-badge encypher-toolbar-badge--active'
                                : 'encypher-toolbar-badge',
                            onClick: openUnifiedSidebar,
                        })
                    )
                )
            );
        };
    }, 'withEncypherToolbar');

    addFilter(
        'editor.BlockEdit',
        'encypher-provenance/block-toolbar',
        withToolbar
    );

    var withEditorialIndicator = createHigherOrderComponent(function (BlockListBlock) {
        return function (props) {
            if (!supported(props.name)) {
                return el(BlockListBlock, props);
            }
            var attributes = props.attributes || {};
            var classes = [props.className || ''];
            if (hasEditorialDelta(attributes.encypherEditorial)) {
                classes.push('has-encypher-editorial-override');
            }
            if (attributes.encypherRights && attributes.encypherRights.template) {
                classes.push('has-encypher-rights-override');
            }
            return el(BlockListBlock, Object.assign({}, props, {
                className: classes.join(' ').trim(),
            }));
        };
    }, 'withEncypherEditorialIndicator');

    addFilter(
        'editor.BlockListBlock',
        'encypher-provenance/block-editorial-indicator',
        withEditorialIndicator
    );
})();

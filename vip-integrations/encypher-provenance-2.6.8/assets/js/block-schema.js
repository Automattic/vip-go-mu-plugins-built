/**
 * Encypher block attribute schema.
 *
 * Gutenberg keeps only the attributes a block type declares: anything else in
 * a block's comment delimiter is dropped the next time the post is parsed and
 * serialized. These attributes therefore have to be declared in every block
 * editor (the post editor, the site editor, the synced-pattern editor and the
 * widgets editor), whether or not the site holds a signing credential, or a
 * publisher who saves there silently loses the block identities, usage rights
 * and editorial deltas already stored in the article.
 *
 * This file declares the schema and nothing else: no identity assignment, no
 * controls, no data-store reads, no network. The identity and control code
 * lives in block-rights.js, which loads only in a post editor that can sign
 * and assigns identities only to supported block types.
 */
(function () {
    'use strict';

    var addFilter = wp.hooks.addFilter;

    /** The block types Encypher signs. Nothing else carries signed content. */
    var SUPPORTED_BLOCKS = [
        'core/paragraph',
        'core/heading',
        'core/list',
        'core/quote',
        'core/image',
        'core/audio',
        'core/video',
        'core/gallery',
        'core/cover',
        'core/media-text',
    ];

    function supported(name) {
        return SUPPORTED_BLOCKS.indexOf(name) !== -1;
    }

    function addEditorialAttribute(settings, name) {
        if (!supported(name)) {
            return settings;
        }
        settings.attributes = settings.attributes || {};
        settings.attributes.encypherEditorial = {
            type: 'object',
            default: undefined,
        };
        return settings;
    }

    function addRightsAttribute(settings, name) {
        if (!supported(name)) {
            return settings;
        }
        settings.attributes = settings.attributes || {};
        settings.attributes.encypherRights = {
            type: 'object',
            default: undefined,
        };
        return settings;
    }

    /**
     * Declared on every block type, with no default. Earlier releases stamped
     * an identity on every block, so an article saved by one carries IDs on
     * groups, columns and tables; declaring the attribute keeps those through
     * the next save instead of rewriting the article. With no default, a
     * block that never had an identity serializes none.
     */
    function addBlockIdAttribute(settings) {
        settings.attributes = settings.attributes || {};
        if (!settings.attributes.encypherBlockId) {
            settings.attributes.encypherBlockId = {
                type: 'string',
            };
        }
        return settings;
    }

    addFilter(
        'blocks.registerBlockType',
        'encypher-provenance/block-editorial-attribute',
        addEditorialAttribute
    );

    addFilter(
        'blocks.registerBlockType',
        'encypher-provenance/block-rights-attribute',
        addRightsAttribute
    );

    addFilter(
        'blocks.registerBlockType',
        'encypher-provenance/block-id-attribute',
        addBlockIdAttribute
    );

    window.EncypherBlockSchema = {
        supportedBlocks: SUPPORTED_BLOCKS.slice(),
        supported: supported,
    };
})();

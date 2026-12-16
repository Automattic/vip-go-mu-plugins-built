(function () {
    'use strict';

    var META_KEYS = [
        '_encypher_rights',
        '_encypher_editorial_metadata',
        '_encypher_credit_line',
        '_encypher_source',
        '_encypher_digital_source_type',
        '_encypher_identity_profile_id'
    ];

    var PREVIEW_META_KEYS = META_KEYS.concat([
        '_encypher_reader_display_policy',
        '_encypher_public_provenance_note',
        '_encypher_transmission_reference'
    ]);

    function object(value) {
        return value && typeof value === 'object' && !Array.isArray(value) ? value : null;
    }

    function stable(value) {
        if (Array.isArray(value)) return '[' + value.map(stable).join(',') + ']';
        if (object(value)) {
            return '{' + Object.keys(value).sort().map(function (key) {
                return JSON.stringify(key) + ':' + stable(value[key]);
            }).join(',') + '}';
        }
        return JSON.stringify(value);
    }

    function normalizeMedia(item) {
        var source = object(item);
        if (!source
            || !Number.isInteger(source.attachment_id)
            || source.attachment_id < 1
            || ['instance_id', 'source_instance_id', 'source_hash', 'state'].some(function (key) {
                return typeof source[key] !== 'string';
            })
            || !(source.rights === null || object(source.rights))) {
            return null;
        }
        return {
            attachment_id: source.attachment_id,
            instance_id: source.instance_id,
            source_instance_id: source.source_instance_id,
            source_hash: source.source_hash,
            state: source.state,
            rights: source.rights
        };
    }

    function normalizeReference(reference) {
        var source = object(reference);
        if (!source
            || ['generation', 'instance_id', 'signed_at', 'content', 'title', 'excerpt', 'author_name'].some(function (key) {
                return typeof source[key] !== 'string';
            })
            || !object(source.meta)
            || !Array.isArray(source.media)
            || !(source.applied_rights === null || object(source.applied_rights))) {
            return null;
        }
        var meta = {};
        for (var index = 0; index < META_KEYS.length; index++) {
            var key = META_KEYS[index];
            if (typeof source.meta[key] !== 'string') return null;
            meta[key] = source.meta[key];
        }
        var media = source.media.map(normalizeMedia);
        if (media.some(function (item) { return item === null; })) return null;
        return {
            generation: source.generation,
            instance_id: source.instance_id,
            signed_at: source.signed_at,
            content: source.content,
            title: source.title,
            excerpt: source.excerpt,
            author_name: source.author_name,
            meta: meta,
            media: media,
            applied_rights: source.applied_rights
        };
    }

    function normalizeEditorReview(review) {
        var source = object(review);
        if (!source || source.schema_version !== 1 || typeof source.available !== 'boolean' || typeof source.reason !== 'string') {
            return { schema_version: 1, available: false, reason: 'invalid_editor_review', reference: null };
        }
        if (!source.available) {
            return { schema_version: 1, available: false, reason: source.reason, reference: null };
        }
        var reference = normalizeReference(source.reference);
        return reference
            ? { schema_version: 1, available: true, reason: source.reason, reference: reference }
            : { schema_version: 1, available: false, reason: 'invalid_reference', reference: null };
    }

    function blockRows(blocks, serializeBlock) {
        var rows = [];
        function visit(list, parentPath) {
            (list || []).forEach(function (block, index) {
                var path = parentPath.concat(index);
                var id = block && block.attributes && typeof block.attributes.encypherBlockId === 'string'
                    ? block.attributes.encypherBlockId.trim()
                    : '';
                rows.push({
                    id: id,
                    clientId: String(block && block.clientId || ''),
                    name: String(block && block.name || ''),
                    path: path,
                    serialized: serializeBlock(block)
                });
                visit(block && block.innerBlocks, path);
            });
        }
        visit(blocks, []);
        return rows;
    }

    function grouped(rows, keyFor) {
        return rows.reduce(function (result, row) {
            var key = keyFor(row);
            if (!result[key]) result[key] = [];
            result[key].push(row);
            return result;
        }, Object.create(null));
    }

    function compareBlockRows(current, reference) {
        var currentById = grouped(current.filter(function (row) { return row.id; }), function (row) { return row.id; });
        var referenceById = grouped(reference.filter(function (row) { return row.id; }), function (row) { return row.id; });
        var ids = Object.keys(currentById).concat(Object.keys(referenceById)).filter(function (id, index, all) {
            return all.indexOf(id) === index;
        }).sort();
        var changes = [];
        ids.forEach(function (id) {
            var now = currentById[id] || [];
            var before = referenceById[id] || [];
            if (now.length > 1 || before.length > 1) {
                changes.push({ kind: 'ambiguous', id: id, currentCount: now.length, referenceCount: before.length });
            } else if (!before.length) {
                changes.push({ kind: 'added', id: id, current: now[0] });
            } else if (!now.length) {
                changes.push({ kind: 'removed', id: id, reference: before[0] });
            } else if (now[0].serialized === null || before[0].serialized === null) {
                changes.push({ kind: 'ambiguous', id: id, currentCount: 1, referenceCount: 1 });
            } else if (now[0].serialized !== before[0].serialized) {
                changes.push({ kind: 'modified', id: id, current: now[0], reference: before[0] });
            }
        });
        var currentMissing = current.filter(function (row) { return !row.id; }).length;
        var referenceMissing = reference.filter(function (row) { return !row.id; }).length;
        if (currentMissing || referenceMissing) {
            changes.push({ kind: 'missing_ids', id: '', currentCount: currentMissing, referenceCount: referenceMissing });
        }
        return changes;
    }

    function compareBlocks(currentBlocks, referenceBlocks, serializeBlock) {
        return compareBlockRows(blockRows(currentBlocks, serializeBlock), blockRows(referenceBlocks, serializeBlock));
    }

    /**
     * Parse a signed reference once so repeated comparisons reuse it. The
     * reference rows are serialized on the first comparison that needs them.
     * A caller keeps the result for as long as the reference content is
     * unchanged; compareAuthoring ignores it for any other content.
     */
    function prepareReference(input) {
        input = input || {};
        var content = typeof input.content === 'string' ? input.content : '';
        var parseBlocks = typeof input.parseBlocks === 'function' ? input.parseBlocks : function () { return []; };
        var serializeBlock = typeof input.serializeBlock === 'function' ? input.serializeBlock : function () { return null; };
        var parsed = content ? parseBlocks(content) : [];
        var blocks = Array.isArray(parsed) ? parsed : [];
        var rows = null;
        return {
            content: content,
            blocks: blocks,
            rows: function () {
                if (rows === null) rows = blockRows(blocks, serializeBlock);
                return rows;
            }
        };
    }

    function preparedFor(reference, input) {
        var prepared = object(input.preparedReference);
        if (prepared
            && prepared.content === reference.content
            && Array.isArray(prepared.blocks)
            && typeof prepared.rows === 'function') {
            return prepared;
        }
        return prepareReference({
            content: reference.content,
            parseBlocks: input.parseBlocks,
            serializeBlock: input.serializeBlock
        });
    }

    function compareMedia(currentMedia, referenceMedia) {
        var current = (Array.isArray(currentMedia) ? currentMedia : []).map(normalizeMedia).filter(Boolean);
        var reference = (Array.isArray(referenceMedia) ? referenceMedia : []).map(normalizeMedia).filter(Boolean);
        var currentById = grouped(current, function (item) { return String(item.attachment_id); });
        var referenceById = grouped(reference, function (item) { return String(item.attachment_id); });
        var ids = Object.keys(currentById).concat(Object.keys(referenceById)).filter(function (id, index, all) {
            return all.indexOf(id) === index;
        }).sort(function (left, right) { return Number(left) - Number(right); });
        return ids.reduce(function (changes, id) {
            var now = currentById[id] || [];
            var before = referenceById[id] || [];
            if (now.length > 1 || before.length > 1) {
                changes.push({ kind: 'ambiguous', attachment_id: Number(id), currentCount: now.length, referenceCount: before.length });
            } else if (!before.length) {
                changes.push({ kind: 'added', attachment_id: Number(id) });
            } else if (!now.length) {
                changes.push({ kind: 'removed', attachment_id: Number(id) });
            } else if (stable(now[0]) !== stable(before[0])) {
                changes.push({ kind: 'modified', attachment_id: Number(id), current: now[0], reference: before[0] });
            }
            return changes;
        }, []);
    }

    function profileComparison(current, applied) {
        var now = object(current) || {};
        var before = object(applied) || {};
        var currentVersionId = String(now.profile_version_id || '');
        var appliedVersionId = String(before.profile_version_id || '');
        var currentVersion = Number.isInteger(now.profile_version) ? now.profile_version : null;
        var appliedVersion = Number.isInteger(before.profile_version) ? before.profile_version : null;
        var known = Boolean(currentVersionId || currentVersion || appliedVersionId || appliedVersion);
        var comparable = Boolean(currentVersionId && appliedVersionId);
        var unchanged = comparable && currentVersionId === appliedVersionId;
        return {
            known: known,
            comparable: comparable,
            unchanged: unchanged,
            changed: comparable && !unchanged,
            current: {
                profile_id: String(now.profile_id || ''),
                profile_version_id: currentVersionId,
                profile_version: currentVersion,
                organization_name: String(now.organization_name || ''),
                source: String(now.source || '')
            },
            applied: {
                profile_version_id: appliedVersionId,
                profile_version: appliedVersion,
                schema_source: String(before.schema_source || '')
            }
        };
    }

    function compareAuthoring(input) {
        input = input || {};
        var review = normalizeEditorReview(input.editorReview);
        if (!review.available) {
            return {
                available: false,
                reason: review.reason,
                reference: null,
                blockChanges: [],
                declarationChanges: [],
                assetChanges: [],
                documentChanges: [],
                profile: profileComparison(input.currentProfile, null)
            };
        }
        var reference = review.reference;
        var current = object(input.current) || {};
        var currentMeta = object(current.meta) || {};
        var declarationChanges = META_KEYS.reduce(function (changes, key) {
            var value = typeof currentMeta[key] === 'string' ? currentMeta[key] : '';
            if (value !== reference.meta[key]) changes.push({ key: key, current: value, reference: reference.meta[key] });
            return changes;
        }, []);
        var documentChanges = ['title', 'excerpt', 'author_name'].reduce(function (changes, key) {
            var value = typeof current[key] === 'string' ? current[key] : '';
            if (value !== reference[key]) changes.push({ key: key, current: value, reference: reference[key] });
            return changes;
        }, []);
        var currentContent = typeof current.content === 'string' ? current.content : '';
        if (currentContent !== reference.content) documentChanges.push({ key: 'content', current: currentContent, reference: reference.content });
        var serializeBlock = typeof input.serializeBlock === 'function' ? input.serializeBlock : function () { return null; };
        var prepared = preparedFor(reference, input);
        var currentRows = blockRows(
            Array.isArray(input.currentBlocks) ? input.currentBlocks : prepareReference({
                content: currentContent,
                parseBlocks: input.parseBlocks
            }).blocks,
            serializeBlock
        );
        return {
            available: true,
            reason: review.reason,
            reference: reference,
            blockChanges: compareBlockRows(currentRows, prepared.rows()),
            declarationChanges: declarationChanges,
            assetChanges: compareMedia(current.media, reference.media),
            documentChanges: documentChanges,
            profile: profileComparison(input.currentProfile, reference.applied_rights)
        };
    }

    function citationFromExcerpt(excerpt) {
        var source = String(excerpt || '');
        var url = source.match(/https?:\/\/[^\s<>"']+/i);
        if (url) return url[0].replace(/[),.;:!?]+$/, '');
        var labelled = source.match(/(?:^|[\n\r])\s*(?:source|credit|citation)\s*:\s*([^\n\r]+)/i);
        return labelled ? labelled[1].trim() : '';
    }

    /**
     * `loading` is an editor-only state: the attachment entity has not resolved
     * yet, so no observation exists. It never means the file failed a check.
     */
    function canonicalMediaState(record, status) {
        var current = object(status) || object(record && record.encypher_status);
        if (current && typeof current.state === 'string' && current.state) return current.state;
        return record ? 'unavailable' : 'loading';
    }

    function emptyIntake(state) {
        return { state: state, rows: [], suggestions: {}, warnings: [], instanceId: '', licenseTerms: '' };
    }

    function sourceIntake(record, status, helper) {
        if (!record && !object(status)) {
            return emptyIntake('loading');
        }
        if (!helper || typeof helper.sourceIntakeFor !== 'function') {
            return emptyIntake('unavailable');
        }
        var intake = object(helper.sourceIntakeFor(record, status)) || {};
        var allowed = ['verified', 'unverified', 'unavailable', 'absent', 'loading'];
        var suggestions = object(intake.suggestions) || {};
        var state = allowed.indexOf(intake.state) === -1 ? 'unavailable' : intake.state;
        var maySuggest = state === 'verified';
        return {
            state: state,
            rows: Array.isArray(intake.rows) ? intake.rows.filter(function (row) {
                return object(row) && typeof row.label === 'string' && typeof row.value === 'string';
            }).map(function (row) { return { id: row.id || '', label: row.label, value: row.value }; }) : [],
            suggestions: {
                credit_line: maySuggest && typeof suggestions.credit_line === 'string' ? suggestions.credit_line : '',
                source: maySuggest && typeof suggestions.source === 'string' ? suggestions.source : ''
            },
            warnings: Array.isArray(intake.warnings) ? intake.warnings.filter(function (warning) {
                return typeof warning === 'string' && warning;
            }) : [],
            instanceId: typeof intake.instanceId === 'string' ? intake.instanceId : '',
            licenseTerms: maySuggest && typeof intake.licenseTerms === 'string' ? intake.licenseTerms : ''
        };
    }

    function nullableBoolean(value) {
        return value === true || value === false ? value : null;
    }

    function permissionValueLabel(value) {
        // Named `__` so string extraction finds these calls.
        var __ = window.wp && window.wp.i18n && typeof window.wp.i18n.__ === 'function'
            ? window.wp.i18n.__
            : function (text) { return text; };
        if (value === 'permitted') return __('Allowed', 'encypher-provenance');
        if (value === 'prohibited') return __('Not allowed', 'encypher-provenance');
        if (value === 'license_required') return __('License required', 'encypher-provenance');
        return __('Not specified', 'encypher-provenance');
    }

    function normalizeRightsReview(review) {
        var source = object(review);
        if (!source
            || typeof source.available !== 'boolean'
            || typeof source.source !== 'string'
            || !(source.reviewed_at === null || typeof source.reviewed_at === 'string')
            || !(source.reviewed_permissions === null || object(source.reviewed_permissions))
            || !(source.current_permissions === null || object(source.current_permissions))
            || !Array.isArray(source.changes)) {
            return {
                available: false,
                source: '',
                reviewed_at: null,
                reviewed_permissions: null,
                current_permissions: null,
                changes: [],
                reason: 'invalid_rights_review'
            };
        }
        var changes = source.changes.map(function (change) {
            var row = object(change);
            return row
                && typeof row.key === 'string'
                && typeof row.before === 'string'
                && typeof row.after === 'string'
                ? { key: row.key, before: row.before, after: row.after }
                : null;
        });
        if (changes.some(function (change) { return change === null; })) {
            return {
                available: false,
                source: '',
                reviewed_at: null,
                reviewed_permissions: null,
                current_permissions: null,
                changes: [],
                reason: 'invalid_rights_review'
            };
        }
        return {
            available: source.available,
            source: source.source,
            reviewed_at: source.reviewed_at || null,
            reviewed_permissions: source.reviewed_permissions,
            current_permissions: source.current_permissions,
            changes: changes,
            reason: typeof source.reason === 'string' ? source.reason : ''
        };
    }

    function normalizeEditorPreview(preview) {
        var source = object(preview);
        var disclosure = source && object(source.disclosure);
        var handoff = source && object(source.handoff);
        var rows = disclosure && Array.isArray(disclosure.rows) ? disclosure.rows.map(function (item) {
            var row = object(item);
            return row
                && typeof row.scope === 'string'
                && typeof row.field === 'string'
                && typeof row.value === 'string'
                ? {
                    scope: row.scope,
                    field: row.field,
                    value: row.value,
                    included: nullableBoolean(row.included),
                    shown: nullableBoolean(row.shown)
                }
                : null;
        }) : null;
        var warnings = disclosure && Array.isArray(disclosure.warnings)
            ? disclosure.warnings.filter(function (warning) { return typeof warning === 'string' && warning; })
            : null;
        if (!source
            || Number(source.schema_version) !== 1
            || typeof source.available !== 'boolean'
            || !rows
            || rows.some(function (row) { return row === null; })
            || !warnings
            || !handoff
            || typeof handoff.can_manage_site !== 'boolean'
            || typeof handoff.can_edit_article !== 'boolean'
            || ['article_url', 'setup_url', 'support_url'].some(function (key) {
                return typeof handoff[key] !== 'string';
            })) {
            return {
                schema_version: 1,
                available: false,
                reason: 'invalid_editor_preview',
                disclosure: { rows: [], warnings: [] },
                rights_review: normalizeRightsReview(null),
                handoff: {
                    can_manage_site: false,
                    can_edit_article: false,
                    article_url: '',
                    setup_url: '',
                    support_url: ''
                }
            };
        }
        return {
            schema_version: 1,
            available: source.available,
            reason: typeof source.reason === 'string' ? source.reason : '',
            disclosure: { rows: rows, warnings: warnings },
            rights_review: normalizeRightsReview(source.rights_review),
            handoff: {
                can_manage_site: handoff.can_manage_site,
                can_edit_article: handoff.can_edit_article,
                article_url: handoff.article_url,
                setup_url: handoff.setup_url,
                support_url: handoff.support_url
            }
        };
    }

    function previewMeta(meta) {
        var source = object(meta) || {};
        return PREVIEW_META_KEYS.reduce(function (result, key) {
            if (Object.prototype.hasOwnProperty.call(source, key)) result[key] = source[key];
            return result;
        }, {});
    }

    function previewResponseIsCurrent(requestedKey, requestId, currentKey, currentRequestId) {
        return requestedKey === currentKey && requestId === currentRequestId;
    }

    window.EncypherEditorReview = {
        META_KEYS: META_KEYS.slice(),
        PREVIEW_META_KEYS: PREVIEW_META_KEYS.slice(),
        normalizeEditorReview: normalizeEditorReview,
        normalizeEditorPreview: normalizeEditorPreview,
        normalizeRightsReview: normalizeRightsReview,
        permissionValueLabel: permissionValueLabel,
        previewMeta: previewMeta,
        previewResponseIsCurrent: previewResponseIsCurrent,
        compareAuthoring: compareAuthoring,
        prepareReference: prepareReference,
        compareBlocks: compareBlocks,
        compareMedia: compareMedia,
        profileComparison: profileComparison,
        citationFromExcerpt: citationFromExcerpt,
        canonicalMediaState: canonicalMediaState,
        sourceIntake: sourceIntake,
        stable: stable
    };
}());

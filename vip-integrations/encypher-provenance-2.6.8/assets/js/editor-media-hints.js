/**
 * Canonical media provenance helpers for the block editor.
 *
 * This module keeps signed attachment URLs canonical and exposes one pure
 * AttachmentStatus-to-sidebar projection. The unified editor sidebar owns the
 * visible summary; this module adds no second toolbar, modal, or sign control.
 */
(function () {
    'use strict';

    if (!window.wp || !wp.hooks || !wp.element || !wp.compose || !wp.blockEditor || !wp.components || !wp.data || !wp.i18n) {
        return;
    }

    var el = wp.element.createElement;
    var useState = wp.element.useState;
    var useEffect = wp.element.useEffect;
    var createHigherOrderComponent = wp.compose.createHigherOrderComponent;
    var addFilter = wp.hooks.addFilter;
    var Notice = wp.components.Notice;
    var Spinner = wp.components.Spinner;
    var useSelect = wp.data.useSelect;
    var __ = wp.i18n.__;
    var sprintf = wp.i18n.sprintf;

    var MEDIA_BLOCKS = ['core/image', 'core/audio', 'core/video', 'core/cover', 'core/media-text', 'core/gallery'];
    var SIGNED_STATUSES = ['signed', 'verified', 'c2pa_protected', 'c2pa_verified'];
    /**
     * States in which no observation describes the current file. `unavailable`
     * is the shared runtime's client-side result for a failed observation and
     * `loading` is the editor-only pending state; both carry last-known facts
     * at most, never a current positive verdict.
     */
    var UNOBSERVED_STATES = [
        'changed', 'failed', 'expired', 'abandoned',
        'source_unavailable', 'unavailable', 'loading'
    ];

    function parseMeta(value) {
        if (value && typeof value === 'object') {
            return value;
        }
        if (typeof value !== 'string' || !value) {
            return null;
        }
        try {
            var parsed = JSON.parse(value);
            return parsed && typeof parsed === 'object' ? parsed : null;
        } catch (e) {
            return null;
        }
    }

    function attachmentIdFor(props) {
        var attrs = props.attributes || {};
        if (props.name === 'core/media-text') {
            return attrs.mediaId || 0;
        }
        return attrs.id || 0;
    }

    function attachmentIdsFor(props, select) {
        if (props.name !== 'core/gallery') {
            var single = attachmentIdFor(props);
            return single ? [single] : [];
        }

        var attrs = props.attributes || {};
        var ids = Array.isArray(attrs.ids) ? attrs.ids.slice() : [];
        var blockEditor = select && select('core/block-editor');
        var gallery = blockEditor && blockEditor.getBlock && props.clientId
            ? blockEditor.getBlock(props.clientId)
            : null;
        function collect(blocks) {
            (blocks || []).forEach(function (block) {
                if (block && block.name === 'core/image' && block.attributes && block.attributes.id) {
                    ids.push(block.attributes.id);
                }
                if (block && block.innerBlocks) {
                    collect(block.innerBlocks);
                }
            });
        }
        if (gallery && gallery.innerBlocks) {
            collect(gallery.innerBlocks);
        }
        return ids.map(Number).filter(function (id, index, all) {
            return id > 0 && all.indexOf(id) === index;
        });
    }

    function summaryFor(meta) {
        return meta ? parseMeta(meta._encypher_source_c2pa_summary) : null;
    }

    function rightsFor(meta) {
        return meta ? parseMeta(meta._encypher_source_c2pa_rights) : null;
    }

    function hasOwn(value, key) {
        return !!value && Object.prototype.hasOwnProperty.call(value, key);
    }

    function exactTrue(value) {
        return value === true || value === 1 || value === '1';
    }

    function cleanString(value) {
        return typeof value === 'string' ? value.trim() : '';
    }

    function uniqueStrings(values) {
        var seen = Object.create(null);
        return values.map(cleanString).filter(function (value) {
            if (!value || seen[value]) return false;
            seen[value] = true;
            return true;
        });
    }

    function namesFrom(value) {
        var values = Array.isArray(value) ? value : [value];
        return uniqueStrings(values.map(function (item) {
            return typeof item === 'string' ? item : '';
        }));
    }

    function metadataValues(summary, pluralKey, keys) {
        if (Array.isArray(summary[pluralKey])) {
            return uniqueStrings(summary[pluralKey]);
        }
        for (var index = 0; index < keys.length; index += 1) {
            var key = keys[index];
            if (!hasOwn(summary, key)) continue;
            var values = namesFrom(summary[key]);
            if (values.length) return values;
        }
        return [];
    }

    function sourceMetadata(summary) {
        summary = summary && typeof summary === 'object' ? summary : {};
        return {
            credits: metadataValues(summary, 'credit_lines', ['credit_line']),
            sources: metadataValues(summary, 'sources', ['source']),
            creators: metadataValues(summary, 'creators', []),
        };
    }


    function decisionText(value) {
        var use = value;
        var constraint = '';
        if (value && typeof value === 'object' && !Array.isArray(value)) {
            use = value.use;
            var info = value.constraint_info;
            if (typeof info === 'string') {
                constraint = cleanString(info);
            } else if (info && typeof info === 'object') {
                constraint = cleanString(info.license)
                    || cleanString(info.license_url)
                    || cleanString(info.rights_resolution_url);
            }
        }
        var label;
        if (use === true) {
            label = __('allowed', 'encypher-provenance');
        } else if (use === false) {
            label = __('not allowed', 'encypher-provenance');
        } else if (use === null || use === undefined || use === '') {
            label = __('unknown', 'encypher-provenance');
        } else {
            var raw = cleanString(String(use));
            var key = raw.toLowerCase().replace(/[\s_-]/g, '');
            label = {
                allowed: __('allowed', 'encypher-provenance'),
                permitted: __('allowed', 'encypher-provenance'),
                notallowed: __('not allowed', 'encypher-provenance'),
                prohibited: __('not allowed', 'encypher-provenance'),
                denied: __('not allowed', 'encypher-provenance'),
                constrained: __('constrained', 'encypher-provenance'),
                licenserequired: __('license required', 'encypher-provenance'),
                unknown: __('unknown', 'encypher-provenance'),
            }[key] || raw;
        }
        return constraint
            ? sprintf(__('%1$s (%2$s)', 'encypher-provenance'), label, constraint)
            : label;
    }

    function firstString() {
        for (var index = 0; index < arguments.length; index += 1) {
            var value = cleanString(arguments[index]);
            if (value) return value;
        }
        return '';
    }

    /**
     * One normalized view of an embedded rights record. Both the fact rows and
     * the preserved-terms label read the same fields, so the sidebar can never
     * name a license the file does not actually carry.
     */
    function rightsView(rights) {
        var source = rights && typeof rights === 'object' ? rights : {};
        var embedded = source.embedded && typeof source.embedded === 'object' ? source.embedded : {};
        var embeddedRights = embedded.rights && typeof embedded.rights === 'object' ? embedded.rights : {};
        var display = embeddedRights.display && typeof embeddedRights.display === 'object'
            ? embeddedRights.display
            : {};
        var trainingBlock = embedded.training_mining && typeof embedded.training_mining === 'object'
            ? embedded.training_mining
            : (source.training_mining && typeof source.training_mining === 'object' ? source.training_mining : {});
        var constraintInfo = trainingBlock.constraint_info && typeof trainingBlock.constraint_info === 'object'
            ? trainingBlock.constraint_info
            : {};
        return {
            rights: source,
            license: firstString(
                source.license_type,
                embeddedRights.license_type,
                constraintInfo.license
            ),
            usage: firstString(
                source.usage_terms,
                display.usage_terms,
                embeddedRights.usage_terms
            ),
            licenseUrl: firstString(
                source.license_url,
                source.constraint_url,
                display.license_url,
                embeddedRights.license_url,
                constraintInfo.license_url,
                constraintInfo.rights_resolution_url
            ),
            attributionRequired: constraintInfo.attribution_required === true,
            training: trainingBlock.use && typeof trainingBlock.use === 'object' ? trainingBlock.use : {},
            trainingBlock: trainingBlock
        };
    }

    function rightsFactRows(rights) {
        if (!rights || typeof rights !== 'object') return [];
        var view = rightsView(rights);
        var rows = [];
        if (view.license) rows.push({ label: __('License', 'encypher-provenance'), value: view.license });
        if (view.usage) rows.push({ label: __('Usage', 'encypher-provenance'), value: view.usage });
        if (view.licenseUrl) rows.push({ label: __('License terms', 'encypher-provenance'), value: view.licenseUrl });
        if (view.attributionRequired) {
            rows.push({ label: __('Attribution', 'encypher-provenance'), value: __('required', 'encypher-provenance') });
        }

        [
            ['ai_training', 'c2pa.ai_training', __('AI training', 'encypher-provenance')],
            ['ai_generative_training', 'c2pa.ai_generative_training', __('Generative AI training', 'encypher-provenance')],
            ['ai_inference', 'c2pa.ai_inference', __('AI inference', 'encypher-provenance')],
            ['data_mining', 'c2pa.data_mining', __('Data mining', 'encypher-provenance')],
        ].forEach(function (item) {
            var present = false;
            var decision;
            if (hasOwn(view.training, item[0])) {
                present = true;
                decision = view.training[item[0]];
            } else if (hasOwn(view.trainingBlock, item[1])) {
                present = true;
                decision = view.trainingBlock[item[1]];
            } else if (hasOwn(view.rights, item[0])) {
                present = true;
                decision = view.rights[item[0]];
            }
            if (present) {
                rows.push({ label: item[2], value: decisionText(decision) });
            }
        });
        return rows;
    }

    /**
     * The most specific license term the file actually records. Empty when the
     * record carries only machine decisions, so callers must say "no details"
     * instead of naming a license.
     */
    function sourceLicenseTerms(rights) {
        if (!rights || typeof rights !== 'object') return '';
        var view = rightsView(rights);
        return view.license || view.usage || view.licenseUrl;
    }

    function noteFor(meta) {
        if (!meta) {
            return null;
        }
        if (exactTrue(meta._encypher_source_has_c2pa)) {
            var summary = summaryFor(meta);
            if (summary && summary.statement) {
                return summary.statement;
            }
            var signer = meta._encypher_source_c2pa_signer || '';
            return signer
                ? sprintf(/* translators: %s is the source signer or organization name. */ __('Original file includes a signed source record from %s', 'encypher-provenance'), signer)
                : __('Original file includes a signed source record', 'encypher-provenance');
        }
        if (SIGNED_STATUSES.indexOf(meta._encypher_provenance_status) !== -1) {
            return __('Signed record available for this file; public page not checked here', 'encypher-provenance');
        }
        return null;
    }

    function sourceFactRows(meta) {
        var summary = summaryFor(meta) || {};
        var rows = [];
        if (summary.software_agent) {
            rows.push(sprintf(__('Created with: %s', 'encypher-provenance'), summary.software_agent));
        }
        var format = String(summary.format || meta._encypher_source_c2pa_format || '').trim();
        if (format) {
            rows.push(sprintf(__('Format: %s', 'encypher-provenance'), format));
        }
        if (summary.signer || meta._encypher_source_c2pa_signer) {
            rows.push(sprintf(/* translators: %s is the original file signer name. */ __('Original file signer: %s', 'encypher-provenance'), summary.signer || meta._encypher_source_c2pa_signer));
        }
        if (summary.source_type) {
            rows.push(sprintf(__('Source: %s', 'encypher-provenance'), summary.source_type));
        }
        if (typeof summary.valid === 'boolean') {
            rows.push(summary.valid
                ? __('Original file check: signature and file match', 'encypher-provenance')
                : __('Original file check: signature or file did not match', 'encypher-provenance'));
        }
        if (summary.signed_at) {
            rows.push(sprintf(__('Original file signed: %s', 'encypher-provenance'), summary.signed_at));
        }
        return rows;
    }

    function sourceRightsRows(meta) {
        var summary = summaryFor(meta) || {};
        var metaValid = exactTrue(meta && meta._encypher_source_c2pa_valid);
        var valid = typeof summary.valid === 'boolean' ? summary.valid : metaValid;
        if (!valid) {
            return [];
        }
        var rights = rightsFor(meta);
        if (!rights) {
            return [];
        }
        var rows = [__('Rights from original file', 'encypher-provenance')];
        rightsFactRows(rights).forEach(function (row) {
            rows.push(sprintf(__('%1$s: %2$s', 'encypher-provenance'), row.label, row.value));
        });
        rows.push(__('These rights stay attached to the original-file evidence when Encypher signs the article.', 'encypher-provenance'));
        return rows;
    }

    /**
     * Source evidence for one imported attachment. Canonical server status
     * wins over entity meta, including explicit negative results.
     */
    function sourceIntakeFor(record, status) {
        record = record || {};
        status = status || record.encypher_status || {};
        var meta = record.meta || record;
        var canonical = status.source && typeof status.source === 'object' ? status.source : null;
        var detected = canonical && hasOwn(canonical, 'detected')
            ? canonical.detected === true
            : exactTrue(meta._encypher_source_has_c2pa);
        var summary = canonical && hasOwn(canonical, 'summary')
            ? (canonical.summary && typeof canonical.summary === 'object' ? canonical.summary : {})
            : (summaryFor(meta) || {});
        var valid = canonical && hasOwn(canonical, 'valid')
            ? canonical.valid === true
            : (typeof summary.valid === 'boolean'
                ? summary.valid
                : exactTrue(meta._encypher_source_c2pa_valid));
        var statusState = String(status.state || '');
        var sourceHash = cleanString(status.source_hash);
        var sourceHashBound = /^sha256:[0-9a-f]{64}$/.test(sourceHash);
        var instanceId = canonical && hasOwn(canonical, 'instance_id')
            ? cleanString(canonical.instance_id)
            : cleanString(meta._encypher_source_c2pa_instance_id);
        var mismatch = detected && status.current_file_identity !== 'matches_recorded_identity';
        // Any observation that cannot describe the current file defeats stored
        // positive metadata, including the client-side `unavailable` result the
        // shared status runtime emits when an observation fails, and the
        // editor-only `loading` state before any observation exists.
        var failedState = UNOBSERVED_STATES.indexOf(statusState) !== -1;
        var unavailable = failedState
            || mismatch
            || !!(canonical && canonical.unavailable && typeof canonical.unavailable === 'object'
                && Object.keys(canonical.unavailable).length);
        var scanComplete = statusState === 'scanned_clean'
            || !!meta._encypher_source_scanned_at
            || !!meta._encypher_source_file_hash;
        var currentVerified = detected && valid && sourceHashBound && !!instanceId && !unavailable;
        var historical = detected && valid && !currentVerified;
        var state = detected
            ? (currentVerified ? 'verified' : (valid ? 'unavailable' : 'unverified'))
            : (unavailable || !scanComplete ? 'unavailable' : 'absent');
        var result = {
            state: state,
            rows: [],
            suggestions: {},
            warnings: [],
            instanceId: '',
            licenseTerms: '',
        };
        if (!detected) {
            if (state === 'unavailable') {
                result.warnings.push(__('The original-file check is unavailable. No credit or source value was inferred.', 'encypher-provenance'));
            }
            return result;
        }

        var prefix = valid
            ? (historical ? __('Recorded ', 'encypher-provenance') : '')
            : __('Claimed ', 'encypher-provenance');
        var add = function (label, value, id) {
            value = cleanString(value);
            if (value) result.rows.push({ id: id || '', label: prefix + label, value: value });
        };
        add(__('Source type', 'encypher-provenance'), summary.source_type);
        add(__('Created with', 'encypher-provenance'), summary.software_agent || summary.claim_generator);
        var signer = canonical && hasOwn(canonical, 'signer')
            ? canonical.signer
            : (summary.signer || meta._encypher_source_c2pa_signer);
        add(__('Signer', 'encypher-provenance'), signer, 'signer');

        var metadata = sourceMetadata(summary);
        metadata.creators.forEach(function (value) { add(__('Creator', 'encypher-provenance'), value); });
        metadata.credits.forEach(function (value) { add(__('Credit line', 'encypher-provenance'), value); });
        metadata.sources.forEach(function (value) { add(__('Source', 'encypher-provenance'), value); });

        if (currentVerified) {
            var rights = canonical && hasOwn(canonical, 'rights')
                ? canonical.rights
                : rightsFor(meta);
            rightsFactRows(rights).forEach(function (row) { add(row.label, row.value); });
            result.licenseTerms = sourceLicenseTerms(rights);
            if (metadata.credits.length === 1) result.suggestions.credit_line = metadata.credits[0];
            if (metadata.sources.length === 1) result.suggestions.source = metadata.sources[0];
            if (metadata.credits.length > 1) {
                result.warnings.push(__('The file contains more than one verified credit line, so Encypher cannot suggest one value.', 'encypher-provenance'));
            }
            if (metadata.sources.length > 1) {
                result.warnings.push(__('The file contains more than one verified source, so Encypher cannot suggest one value.', 'encypher-provenance'));
            }
        } else if (historical) {
            result.warnings.push(__('Earlier verified facts are shown only as history. They do not match a usable check of the current file, so they cannot be copied.', 'encypher-provenance'));
        } else {
            result.warnings.push(__('These are unverified claims from the original file. They cannot be copied as verified credit or source.', 'encypher-provenance'));
        }

        instanceId = cleanString(instanceId);
        if (instanceId) {
            result.instanceId = instanceId;
            add(__('Original instance', 'encypher-provenance'), instanceId, 'instance');
        }
        return result;
    }

    /**
     * Pure bridge consumed by the unified editor sidebar. `record` is a normal
     * wp/v2 media entity; `status` is AttachmentStatus::resolve from
     * /media-status or /media-provenance.
     */
    function projectionFor(record, status) {
        record = record || {};
        status = status || record.encypher_status || {};
        var meta = record.meta || record;
        var state = String(status.state || '');
        if (!state) {
            var deliveryState = String(meta._encypher_public_delivery_state || '');
            if (meta._encypher_signing_in_progress) state = 'signing';
            else if (meta._encypher_media_identity_stale) state = 'changed';
            else if (deliveryState === 'purge_failed') state = 'delivery_failed';
            else if (deliveryState === 'signed_local_pending_purge') state = 'delivery_pending';
            else if (meta._encypher_last_sign_error) state = 'failed';
            else if (SIGNED_STATUSES.indexOf(meta._encypher_provenance_status) !== -1) state = 'signed';
            else if (exactTrue(meta._encypher_source_has_c2pa)) {
                var summary = summaryFor(meta) || {};
                var metaSourceValid = exactTrue(meta._encypher_source_c2pa_valid);
                state = (typeof summary.valid === 'boolean' ? summary.valid : metaSourceValid)
                    ? 'source_verified'
                    : 'source_untrusted';
            }
            else if (meta._encypher_source_scan_unavailable) state = 'source_unavailable';
            else if (meta._encypher_source_scanned_at || meta._encypher_source_file_hash) state = 'scanned_clean';
            else state = 'unscanned';
        }
        var labels = {
            queued: __('Waiting for signing', 'encypher-provenance'),
            signing: __('Waiting for signing', 'encypher-provenance'),
            retrying: __('Waiting for signing', 'encypher-provenance'),
            signed: __('Signed record available for this file', 'encypher-provenance'),
            changed: __('File changed since its last check', 'encypher-provenance'),
            delivery_pending: __('Signed file still being delivered', 'encypher-provenance'),
            delivery_failed: __('Signed file could not be delivered', 'encypher-provenance'),
            failed: __('File signing failed', 'encypher-provenance'),
            expired: __('Signing did not finish', 'encypher-provenance'),
            abandoned: __('Signing did not finish', 'encypher-provenance'),
            source_verified: __('Original file check passed', 'encypher-provenance'),
            source_untrusted: __('Original file could not be verified', 'encypher-provenance'),
            source_unavailable: __('File check unavailable', 'encypher-provenance'),
            unavailable: __('File check unavailable', 'encypher-provenance'),
            scanned_clean: __('No existing signed record found', 'encypher-provenance'),
            unscanned: __('File not checked yet', 'encypher-provenance'),
            loading: __('Checking this file', 'encypher-provenance'),
        };
        var source = status.source || {};
        var hasSource = source.detected === true || (!hasOwn(source, 'detected') && exactTrue(meta._encypher_source_has_c2pa));
        var intake = sourceIntakeFor(record, status);
        var sourceLabel = '';
        if (hasSource && intake.state === 'verified') {
            sourceLabel = __('The signature and link to this file were verified. Signer trust was not checked.', 'encypher-provenance');
        } else if (hasSource && intake.state === 'unverified') {
            sourceLabel = __('Not verified. Treat the values in this file as unverified claims.', 'encypher-provenance');
        } else if (hasSource) {
            sourceLabel = __('Unavailable for the current file. Earlier facts are history only.', 'encypher-provenance');
        }
        var action = ({
            queued: __('Wait for signing to finish.', 'encypher-provenance'),
            signing: __('Wait for signing to finish.', 'encypher-provenance'),
            retrying: __('Wait for signing to finish.', 'encypher-provenance'),
            changed: __('Sign the changed file again.', 'encypher-provenance'),
            delivery_failed: __('Retry delivery from the file record.', 'encypher-provenance'),
            delivery_pending: __('Wait for delivery to finish.', 'encypher-provenance'),
            failed: __('Retry file signing.', 'encypher-provenance'),
            expired: __('Retry file signing.', 'encypher-provenance'),
            abandoned: __('Retry file signing.', 'encypher-provenance'),
            source_untrusted: __('Review the original-file claims before using them.', 'encypher-provenance'),
            source_unavailable: __('Restore the original file, then check it again.', 'encypher-provenance'),
            unavailable: __('Check the file again when it is available.', 'encypher-provenance'),
        }[state] || '');
        var details = intake.rows.map(function (row) {
            return row.label + ': ' + row.value;
        }).concat(intake.warnings);
        var timelineLabels = {
            source_scanned: __('Original file scanned', 'encypher-provenance'),
            source_provenance_recorded: __('Original-file signed record stored', 'encypher-provenance'),
            signing_queued: __('Site signing queued', 'encypher-provenance'),
            signed_by_site: __('Signed by this site', 'encypher-provenance'),
            public_delivery: __('Public delivery checked', 'encypher-provenance'),
        };
        (Array.isArray(status.timeline) ? status.timeline : []).forEach(function (event) {
            var eventLabel = event && timelineLabels[event.event];
            if (!eventLabel) return;
            details.push(event.at
                ? sprintf(/* translators: %1$s describes the recorded event; %2$s is its date and time. */ __('History: %1$s at %2$s', 'encypher-provenance'), eventLabel, event.at)
                : sprintf(/* translators: %s describes the recorded event. */ __('History: %s', 'encypher-provenance'), eventLabel));
        });
        return {
            stateLabel: labels[state] || __('Status unavailable', 'encypher-provenance'),
            nextAction: action,
            sourceLabel: sourceLabel,
            details: details,
        };
    }

    function ProvenanceDetails(props) {
        var state = useState(null);
        var details = state[0];
        var setDetails = state[1];
        var loadingState = useState(false);
        var loading = loadingState[0];
        var setLoading = loadingState[1];
        var errorState = useState('');
        var error = errorState[0];
        var setError = errorState[1];
        var meta = props.meta || {};

        function loadDetails() {
            if (details || loading) {
                return;
            }
            setLoading(true);
            setError('');
            wp.apiFetch({
                path: '/encypher-provenance/v1/media-provenance?attachment_id=' + props.id,
            }).then(function (response) {
                setDetails(response || null);
            }).catch(function () {
                setError(__('Technical details could not be loaded.', 'encypher-provenance'));
            }).finally(function () {
                setLoading(false);
            });
        }

        var intake = sourceIntakeFor({ meta: meta }, props.status);
        var sourceRows = intake.rows.filter(function (row) {
            return ['instance', 'signer'].indexOf(row.id) === -1;
        }).map(function (row) {
            return row.label + ': ' + row.value;
        });
        var projection = projectionFor({ meta: meta }, props.status);
        var sourceState = intake.state === 'verified'
            ? __('The signature and link to this file were verified. Signer trust was not checked.', 'encypher-provenance')
            : (intake.state === 'unverified'
                ? __('Not verified. Treat these values as claims from the file.', 'encypher-provenance')
                : (intake.state === 'absent'
                    ? __('No signed source record was found in the original file.', 'encypher-provenance')
                    : __('The original-file check is unavailable for the current file.', 'encypher-provenance')));
        return el(
            'div',
            {
                className: 'encypher-media-hint-panel',
            },
            el('p', { className: 'encypher-media-hint-panel__state' }, projection.stateLabel),
            projection.nextAction
                ? el('p', { className: 'encypher-media-hint-panel__next-action' }, projection.nextAction)
                : null,
            props.note ? el(Notice, { status: 'info', isDismissible: false }, props.note) : null,
            el('section', { className: 'encypher-source-intake', 'data-encypher-source-intake-state': intake.state },
                el('h4', null, __('Original file credit and source', 'encypher-provenance')),
                el('p', { className: 'description encypher-source-intake__qualifier' }, sourceState),
                sourceRows.map(function (row, index) {
                    return el('p', { key: 'fact-' + index }, row);
                }),
                intake.warnings.map(function (warning, index) {
                    return el(Notice, { key: 'warning-' + index, status: 'warning', isDismissible: false }, warning);
                }),
                projection.sourceLabel
                    ? el(
                        'details',
                        {
                            className: 'encypher-media-hint-panel__technical',
                            onToggle: function (event) {
                                if (event.currentTarget.open) loadDetails();
                            },
                        },
                        el('summary', null, __('Technical details', 'encypher-provenance')),
                        loading ? el(Spinner) : null,
                        error ? el(Notice, { status: 'error', isDismissible: false }, error) : null,
                        details ? el('pre', {
                            className: 'encypher-media-hint-panel__details',
                            style: { whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' },
                        }, JSON.stringify(details.details || details, null, 2)) : null
                    )
                    : null)
        );
    }

    function displayPropsFor(props, sourceUrl) {
        var urlAttribute = {
            'core/image': 'url',
            'core/audio': 'src',
            'core/video': 'src',
            'core/cover': 'url',
            'core/media-text': 'mediaUrl',
        }[props.name];
        if (!urlAttribute || !sourceUrl || !props.attributes || props.attributes[urlAttribute] === sourceUrl) {
            return props;
        }
        var attributes = Object.assign({}, props.attributes);
        attributes[urlAttribute] = sourceUrl;
        return Object.assign({}, props, { attributes: attributes });
    }

    var withProvenanceHint = createHigherOrderComponent(function (BlockEdit) {
        return function (props) {
            if (MEDIA_BLOCKS.indexOf(props.name) === -1) {
                return el(BlockEdit, props);
            }
            var id = attachmentIdFor(props);
            var mediaRecord = useSelect(function (select) {
                if (!id) {
                    return null;
                }
                var core = select('core');
                return core && core.getEntityRecord
                    ? core.getEntityRecord('postType', 'attachment', id)
                    : null;
            }, [id]);

            var fallbackState = useState(null);
            var fallbackRecord = fallbackState[0];
            var setFallbackRecord = fallbackState[1];
            useEffect(function () {
                var meta = mediaRecord && mediaRecord.meta ? mediaRecord.meta : null;
                if (!props.isSelected || !id || noteFor(meta)) {
                    return undefined;
                }
                var active = true;
                wp.apiFetch({
                    path: '/wp/v2/media/' + encodeURIComponent(id) + '?context=edit',
                }).then(function (record) {
                    if (active) {
                        setFallbackRecord(record || null);
                    }
                }).catch(function () {
                    // The editor keeps working without the optional provenance hint.
                });
                return function () {
                    active = false;
                };
            }, [id, props.isSelected]);

            var mediaMeta = mediaRecord && mediaRecord.meta ? mediaRecord.meta : null;
            var effectiveRecord = noteFor(mediaMeta) ? mediaRecord : fallbackRecord;
            var effectiveMeta = effectiveRecord && effectiveRecord.meta ? effectiveRecord.meta : null;
            var note = noteFor(effectiveMeta);
            var displayProps = note
                ? displayPropsFor(props, effectiveRecord && effectiveRecord.source_url)
                : props;

            return el(BlockEdit, displayProps);
        };
    }, 'withEncypherProvenanceHint');

    addFilter('editor.BlockEdit', 'encypher-provenance/media-provenance-hint', withProvenanceHint, 9);

    // Exposed for contract testing; these are pure mappings.
    window.EncypherMediaHints = {
        noteFor: noteFor,
        attachmentIdFor: attachmentIdFor,
        attachmentIdsFor: attachmentIdsFor,
        summaryFor: summaryFor,
        rightsFor: rightsFor,
        sourceFactRows: sourceFactRows,
        displayPropsFor: displayPropsFor,
        projectionFor: projectionFor,
        ProvenanceDetails: ProvenanceDetails,
        sourceIntakeFor: sourceIntakeFor,
        sourceRightsRows: sourceRightsRows,
        sourceLicenseTerms: sourceLicenseTerms,
    };
})();

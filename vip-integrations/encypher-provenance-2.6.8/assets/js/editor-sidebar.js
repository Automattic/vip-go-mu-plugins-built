(function () {
    'use strict';

    const { registerPlugin } = wp.plugins;
    const PluginDocumentSettingPanel =
        (wp.editor && wp.editor.PluginDocumentSettingPanel) ||
        (wp.editPost && wp.editPost.PluginDocumentSettingPanel);
    const PluginSidebar =
        (wp.editor && wp.editor.PluginSidebar) ||
        (wp.editPost && wp.editPost.PluginSidebar);
    const PluginPrePublishPanel =
        (wp.editor && wp.editor.PluginPrePublishPanel) ||
        (wp.editPost && wp.editPost.PluginPrePublishPanel);
    const { Button, Notice, SelectControl, TextControl, TextareaControl, ToggleControl } = wp.components;
    const { useState, useEffect, useRef, useMemo, createPortal } = wp.element;
    const { useSelect, useDispatch } = wp.data;
    const apiFetch = wp.apiFetch;
    const { __, sprintf, _n } = wp.i18n;

    const PROVENANCE_STATES = ['not_signed', 'signing', 'signed', 'verified', 'edited', 'needs_attention', 'retracted'];
    const SIGNING_STATES = ['not_signed', 'signing', 'signed', 'verified', 'edited', 'failed', 'retracted'];
    const ASSURANCE_STATES = ['unknown', 'held', 'live_unverified', 'live_verified', 'operator_only', 'bypassed', 'failed', 'cancelled', 'superseded'];
    const PUBLICATION_STATES = ['unknown', 'held', 'public', 'private', 'operator_only', 'cancelled', 'superseded'];
    const READER_CHECK_STATES = ['not_run', 'checking', 'passed', 'failed', 'unavailable', 'not_applicable'];
    const RECONCILABLE_ASSURANCE_STATES = ['live_unverified', 'live_verified', 'operator_only', 'bypassed', 'failed', 'cancelled', 'superseded'];
    const RECONCILABLE_POST_STATUSES = ['publish', 'future', 'draft', 'pending', 'private'];
    const SIGNING_NOTICE_ID = 'encypher-signing-progress';
    const OUTCOME_NOTICE_ID = 'encypher-publication-outcome';
    const POLL_INTERVAL = 3000;
    const STATUS_REQUEST_TIMEOUT = 12000;
    const MIN_VERIFY_VISIBLE_MS = 900;
    const SIDEBAR_NAME = 'encypher';
    const SIDEBAR_SELECTOR = 'encypher-provenance-sidebar/' + SIDEBAR_NAME;
    const BLOCK_TYPES = [
        'core/paragraph', 'core/heading', 'core/list', 'core/quote', 'core/image',
        'core/audio', 'core/video', 'core/gallery', 'core/cover', 'core/media-text'
    ];
    const BLOCK_COPY = {
        covered: [
            __('Covered by the latest signed article', 'encypher-provenance'),
            __('This block is unchanged from the article version that was signed.', 'encypher-provenance')
        ],
        edited: [
            __('Not covered by the latest signed article', 'encypher-provenance'),
            __('This block changed after the article was signed. Sign the article again to include this version.', 'encypher-provenance')
        ],
        unsigned: [
            __('The article is not signed', 'encypher-provenance'),
            __('Publish or sign the article to create a signed record for this block.', 'encypher-provenance')
        ],
        unknown: [
            __('Selected-block coverage is unknown', 'encypher-provenance'),
            __('Encypher cannot compare this block with the latest signed article.', 'encypher-provenance')
        ]
    };
    const EDITORIAL_FIELDS = [
        {
            key: '_encypher_public_provenance_note',
            label: __('Public provenance note', 'encypher-provenance'),
            help: __('A public statement about production steps.', 'encypher-provenance'),
            limit: 500,
            textarea: true
        },
        {
            key: '_encypher_credit_line',
            label: __('Credit line', 'encypher-provenance'),
            help: __('Credit for the person or organization that supplied the item.', 'encypher-provenance'),
            limit: 255
        },
        {
            key: '_encypher_source',
            label: __('Source or supplier', 'encypher-provenance'),
            help: __('Name the person or party in the content supply chain.', 'encypher-provenance'),
            limit: 255
        },
        {
            key: '_encypher_transmission_reference',
            label: __('Receiver reference', 'encypher-provenance'),
            help: __('The job reference assigned by the receiving organization.', 'encypher-provenance'),
            limit: 120
        }
    ];
    const SOURCE_OPTIONS = [
        { value: '', label: __('Not declared', 'encypher-provenance') },
        { value: 'human_created', label: __('Human created', 'encypher-provenance') },
        { value: 'generative_ai_edited', label: __('Edited with generative AI', 'encypher-provenance') },
        { value: 'generative_ai_created', label: __('Created with generative AI', 'encypher-provenance') }
    ];
    const QUOTA_CODES = ['encypher_quota_exhausted', 'usage_limit_reached'];
    const RIGHTS_TEMPLATES_URL = 'https://dashboard.encypher.com/rights?tab=terms';

    function quotaAction() {
        const action = (window.EncypherProvenanceConfig || {}).quotaAction || {};
        const url = safeHttpUrl(action.url);
        const label = String(action.label || '');
        return url && label ? { url: url, label: label } : null;
    }

    /**
     * One plain sentence for a spent allowance, plus the only next step the
     * reader of this sidebar actually has. An administrator gets the action
     * their membership allows; everyone else is told who to ask.
     */
    function quotaCopy() {
        const base = __('This site has used its signing allowance for this month. Publishing continues; new articles are signed once the allowance resets.', 'encypher-provenance');
        return quotaAction()
            ? base
            : base + ' ' + __('Ask a site administrator to review the account.', 'encypher-provenance');
    }

    const FAILURE_COPY = {
        media_signing_failed: __('One or more media items could not be signed. Review those items, then retry signing.', 'encypher-provenance'),
        publication_update_unrecorded: __('The saved update is incomplete. Cancel the held publication, then save your changes again. The earlier public version stays live.', 'encypher-provenance'),
        missing_configuration: __('This site is not connected. Connect this site, then retry signing.', 'encypher-provenance'),
        missing_api_key: __('This site is not connected. Connect this site, then retry signing.', 'encypher-provenance'),
        unsafe_api_base_url: __('This site connection needs attention. Open Setup, then retry signing.', 'encypher-provenance'),
        encypher_check_unavailable: __('Encypher could not check the public article right now. The signing result is unchanged. Run the public check again.', 'encypher-provenance'),
        feature_not_available: __('This signing option is not enabled for this site. Ask a site administrator to review the account or choose an available option.', 'encypher-provenance'),
        encypher_not_entitled: __('This signing option is not enabled for this site. Ask a site administrator to review the account or choose an available option.', 'encypher-provenance'),
        cawg_not_authorized: __('The selected signing identity is not authorized for this site. Choose an available identity, then retry signing.', 'encypher-provenance'),
        signing_stalled: __('Signing has stopped making progress. Retry signing. If it stops again, open Technical details and contact support.', 'encypher-provenance'),
        signing_queue_schedule_failed: __('Signing could not be queued. Check the connection, then try again.', 'encypher-provenance'),
        signing_retry_exhausted: __('Signing did not complete before the retry window closed. Retry it. If it fails again, open Technical details and contact support.', 'encypher-provenance'),
        signing_failed: __('Encypher could not create a signed record for this version. Retry it. If it fails again, open Technical details and contact support.', 'encypher-provenance')
    };
    const OPERATION_FAILURE_COPY = {
        run_pending: __('Signing could not start immediately. WordPress will keep the queued job; check cron health if it does not move.', 'encypher-provenance'),
        retry: __('Retry could not be queued. Check the Encypher connection, then try again.', 'encypher-provenance'),
        retry_paused: __('Signing is paused, so the retry was not queued. Resume signing in Encypher settings, then try again.', 'encypher-provenance'),
        cancel: __('The held publication could not be cancelled. Try again. If it remains held, open Technical details and contact support.', 'encypher-provenance'),
        bypass: __('WordPress could not publish without protection. Confirm that your organization allows this action, then try again.', 'encypher-provenance'),
        bypass_stale: __('This request did not publish the held version, because the publication changed since the panel loaded. Review its current status below.', 'encypher-provenance')
    };

    function failureCode(failure) {
        return failure && typeof failure.code === 'string' ? failure.code.toLowerCase() : '';
    }

    function isQuotaFailure(failure) {
        return QUOTA_CODES.indexOf(failureCode(failure)) !== -1;
    }

    function safeFailureCopy(failure, fallback) {
        const code = failureCode(failure);
        if (QUOTA_CODES.indexOf(code) !== -1) return quotaCopy();
        return FAILURE_COPY[code] || fallback;
    }

    function safeHttpUrl(value) {
        if (!value) return '';
        try {
            const base = typeof document !== 'undefined' && document.baseURI ? document.baseURI : '';
            const parsed = base ? new URL(String(value), base) : new URL(String(value));
            return ['http:', 'https:'].indexOf(parsed.protocol) !== -1 && !parsed.username && !parsed.password
                ? parsed.href
                : '';
        } catch (error) {
            return '';
        }
    }

    /**
     * A boolean from EncypherProvenanceConfig. wp_localize_script turns a
     * top-level PHP true into the string '1' and false into '', so a strict
     * `=== true` never matches on a real site. Anything else is false, so a
     * missing flag fails closed. Twin of localizedFlag() in frontend.js,
     * which is a separate bundle; change both together.
     */
    function localizedFlag(value) {
        return value === true || value === '1' || value === 1;
    }

    /**
     * Encypher > Status, for a user who may open it. Authors and
     * Contributors cannot, so they get '' and are told who can instead of
     * being sent to a screen that refuses them.
     */
    function siteSetupUrl() {
        const config = window.EncypherProvenanceConfig || {};
        return localizedFlag(config.canManageSettings) ? safeHttpUrl(config.settingsUrl) : '';
    }

    function diagnosticFromError(error) {
        const data = error && error.data && typeof error.data === 'object' ? error.data : {};
        return {
            code: String((error && error.code) || data.code || 'operation_failed'),
            message: String((error && error.message) || data.message || __('No diagnostic message was returned.', 'encypher-provenance')),
            correlation_id: String(
                (error && (error.correlation_id || error.request_id))
                || data.correlation_id
                || data.request_id
                || ''
            )
        };
    }

    function technicalFailureRows(failure) {
        if (!failure || typeof failure !== 'object') return [];
        const data = failure.data && typeof failure.data === 'object' ? failure.data : {};
        const rows = [];
        const code = String(failure.code || data.code || '');
        const message = String(failure.message || data.message || '');
        const correlation = String(failure.correlation_id || failure.request_id || data.correlation_id || data.request_id || '');
        if (code) rows.push({ label: __('Code', 'encypher-provenance'), value: code });
        if (message) rows.push({ label: __('Diagnostic', 'encypher-provenance'), value: message });
        if (correlation) rows.push({ label: __('Correlation', 'encypher-provenance'), value: correlation });
        return rows;
    }
    const ARTICLE_FIELDS = ['headlines', 'by', 'descriptions', 'language', 'slugline', 'located', 'subjects', 'genres'];
    const READER_FIELDS = ['by', 'descriptions', 'credit_line', 'source', 'digital_source_type', 'subjects', 'genres', 'located', 'language'];
    const DEFAULT_READER_FIELDS = ['by', 'descriptions', 'credit_line', 'source', 'digital_source_type'];
    const ARTICLE_FIELD_CONTROLS = [
        { key: 'headlines', label: __('Primary headline', 'encypher-provenance'), blockLabel: __('Headline override', 'encypher-provenance'), type: 'record' },
        { key: 'by', label: __('Byline', 'encypher-provenance'), blockLabel: __('Byline override', 'encypher-provenance'), type: 'text' },
        { key: 'descriptions', label: __('Primary description', 'encypher-provenance'), blockLabel: __('Description override', 'encypher-provenance'), type: 'record', textarea: true },
        { key: 'language', label: __('Language', 'encypher-provenance'), blockLabel: __('Language override', 'encypher-provenance'), type: 'text' },
        { key: 'located', label: __('Location', 'encypher-provenance'), blockLabel: __('Location override', 'encypher-provenance'), type: 'text' },
        { key: 'subjects', label: __('Subjects', 'encypher-provenance'), blockLabel: __('Subjects override', 'encypher-provenance'), type: 'list' },
        { key: 'genres', label: __('Genres', 'encypher-provenance'), blockLabel: __('Genres override', 'encypher-provenance'), type: 'list' }
    ];
    const READER_FIELD_LABELS = {
        by: __('Byline', 'encypher-provenance'),
        descriptions: __('Primary description', 'encypher-provenance'),
        credit_line: __('Credit line', 'encypher-provenance'),
        source: __('Source or supplier', 'encypher-provenance'),
        digital_source_type: __('Source / AI declaration', 'encypher-provenance'),
        subjects: __('Subjects', 'encypher-provenance'),
        genres: __('Genres', 'encypher-provenance'),
        located: __('Location', 'encypher-provenance'),
        language: __('Language', 'encypher-provenance')
    };
    const BLOCK_TYPE_LABELS = {
        'core/paragraph': __('Paragraph', 'encypher-provenance'),
        'core/heading': __('Heading', 'encypher-provenance'),
        'core/list': __('List', 'encypher-provenance'),
        'core/quote': __('Quote', 'encypher-provenance'),
        'core/image': __('Image', 'encypher-provenance'),
        'core/audio': __('Audio', 'encypher-provenance'),
        'core/video': __('Video', 'encypher-provenance'),
        'core/gallery': __('Gallery', 'encypher-provenance'),
        'core/cover': __('Cover', 'encypher-provenance'),
        'core/media-text': __('Media and text', 'encypher-provenance')
    };

    function exactState(value, values, fallback) {
        return values.indexOf(value) !== -1 ? value : fallback;
    }

    function statusResponseIsCanonical(response) {
        return !!response
            && typeof response === 'object'
            && !Array.isArray(response)
            && PROVENANCE_STATES.indexOf(response.provenance_state) !== -1
            && ASSURANCE_STATES.indexOf(response.assurance_state) !== -1
            && PROVENANCE_STATES.indexOf(response.display_state) !== -1;
    }
    function normalizeStatus(response) {
        const source = response && typeof response === 'object' ? response : {};
        const assurance = source.publication_assurance && typeof source.publication_assurance === 'object'
            ? source.publication_assurance
            : {};
        const chainProjection = assurance.chain && typeof assurance.chain === 'object' && !Array.isArray(assurance.chain)
            ? assurance.chain
            : {};
        const lastSignError = source.last_sign_error && typeof source.last_sign_error === 'object'
            ? source.last_sign_error
            : null;
        const projectionFailure = assurance.failure && typeof assurance.failure === 'object'
            && (assurance.failure.code || assurance.failure.message)
            ? assurance.failure
            : null;
        const failure = projectionFailure
            ? Object.assign({}, projectionFailure, (
                !projectionFailure.correlation_id
                && !projectionFailure.request_id
                && lastSignError
                && (lastSignError.correlation_id || lastSignError.request_id)
                    ? { correlation_id: lastSignError.correlation_id || lastSignError.request_id }
                    : {}
            ))
            : lastSignError;
        const editorialSource = source.editorial && typeof source.editorial === 'object' && !Array.isArray(source.editorial)
            ? source.editorial
            : null;
        const editorialScope = editorialSource && editorialSource.scope
            && typeof editorialSource.scope === 'object' && !Array.isArray(editorialSource.scope)
            ? editorialSource.scope
            : null;
        const editorialSummary = editorialSource && editorialSource.summary
            && typeof editorialSource.summary === 'object' && !Array.isArray(editorialSource.summary)
            ? editorialSource.summary
            : null;
        const editorial = editorialSource
            && editorialSource.binding_confirmed === true
            && Number(editorialSource.schema_version) === 1
            && editorialScope
            && editorialScope.type === 'article'
            && editorialSummary
            ? {
                schema_version: 1,
                scope: editorialScope,
                summary: editorialSummary,
                technical: editorialSource.technical && typeof editorialSource.technical === 'object'
                    && !Array.isArray(editorialSource.technical)
                    ? editorialSource.technical
                    : {}
            }
            : null;
        const signingSource = source.signing && typeof source.signing === 'object' && !Array.isArray(source.signing)
            ? source.signing
            : {};
        const signingFallback = source.display_state === 'needs_attention'
            && assurance.internal_state === 'signing_failed'
            ? 'failed'
            : source.provenance_state;
        const publicationSource = assurance.publication
            && typeof assurance.publication === 'object'
            && !Array.isArray(assurance.publication)
            ? assurance.publication
            : {};
        const candidate = assurance.candidate && typeof assurance.candidate === 'object' && !Array.isArray(assurance.candidate)
            ? assurance.candidate
            : {};
        const currentLive = assurance.current_live && typeof assurance.current_live === 'object' && !Array.isArray(assurance.current_live)
            ? assurance.current_live
            : {};
        const readerCheckSource = assurance.reader_check
            && typeof assurance.reader_check === 'object'
            && !Array.isArray(assurance.reader_check)
            ? assurance.reader_check
            : {};
        let readerCheckFallback = 'not_run';
        if (assurance.internal_state === 'live_verified') readerCheckFallback = 'passed';
        else if (assurance.internal_state === 'published_pending_live_verification') readerCheckFallback = 'checking';
        else if (assurance.internal_state === 'public_delivery_failed') readerCheckFallback = 'unavailable';
        else if (assurance.internal_state === 'signed_operator_only') readerCheckFallback = 'not_applicable';
        const heldPublication = assurance.held === true
            || Boolean(assurance.publish_facts && assurance.publish_facts.held === true);
        return {
            provenance_state: exactState(source.provenance_state, PROVENANCE_STATES, 'not_signed'),
            signing_state: exactState(
                source.signing_state || signingSource.state || signingFallback,
                SIGNING_STATES,
                'not_signed'
            ),
            signing: {
                state: exactState(
                    source.signing_state || signingSource.state || signingFallback,
                    SIGNING_STATES,
                    'not_signed'
                ),
                signed_at: typeof signingSource.signed_at === 'string'
                    ? signingSource.signed_at
                    : (typeof source.last_signed === 'string' ? source.last_signed : ''),
                failure: signingSource.failure && typeof signingSource.failure === 'object'
                    ? signingSource.failure
                    : null
            },
            assurance_state: exactState(source.assurance_state, ASSURANCE_STATES, 'unknown'),
            display_state: exactState(source.display_state, PROVENANCE_STATES, 'not_signed'),
            raw_status: typeof source.status === 'string' ? source.status : '',
            observed_status: typeof assurance.observed_status === 'string' ? assurance.observed_status : '',
            internal_state: String(assurance.internal_state || ''),
            severity: String(assurance.severity || 'none'),
            last_signed: typeof source.last_signed === 'string' ? source.last_signed : '',
            failure: failure,
            sign_errors: Array.isArray(source.sign_errors) ? source.sign_errors : [],
            receipt: assurance.receipt && typeof assurance.receipt === 'object' ? assurance.receipt : {},
            registry: assurance.registry && typeof assurance.registry === 'object' ? assurance.registry : {},
            chain: Array.isArray(chainProjection.entries) ? chainProjection.entries : [],
            applied_rights: source.applied_rights && typeof source.applied_rights === 'object'
                ? source.applied_rights
                : {},
            editorial: editorial,
            editor_review: window.EncypherEditorReview && typeof window.EncypherEditorReview.normalizeEditorReview === 'function'
                ? window.EncypherEditorReview.normalizeEditorReview(source.editor_review)
                : { schema_version: 1, available: false, reason: 'review_helper_unavailable', reference: null },
            rights_evidence: {
                rights_evidence_id: typeof source.rights_evidence_id === 'string' ? source.rights_evidence_id : '',
                rights_resolution_url: typeof source.rights_resolution_url === 'string' ? source.rights_resolution_url : ''
            },
            actions: assurance.actions && typeof assurance.actions === 'object' ? assurance.actions : {},
            publication_generation: String(assurance.publication_generation || ''),
            publish_facts: assurance.publish_facts && typeof assurance.publish_facts === 'object'
                ? assurance.publish_facts
                : {},
            held: heldPublication,
            was_public: assurance.was_public === true || publicationSource.was_public === true,
            requested_status: String(assurance.requested_status || ''),
            publication: {
                state: exactState(publicationSource.state, PUBLICATION_STATES, heldPublication ? 'held' : 'unknown'),
                is_public: publicationSource.is_public === true,
                status: String(publicationSource.status || assurance.observed_status || ''),
                was_public: publicationSource.was_public === true || assurance.was_public === true
            },
            candidate: {
                title: String(candidate.title || ''),
                excerpt: String(candidate.excerpt || ''),
                content: String(candidate.content || '')
            },
            current_live: {
                title: String(currentLive.title || ''),
                excerpt: String(currentLive.excerpt || ''),
                content: String(currentLive.content || '')
            },
            reader_check: {
                state: exactState(readerCheckSource.state, READER_CHECK_STATES, readerCheckFallback),
                checked_at: String(readerCheckSource.checked_at || ''),
                last_successful_at: String(readerCheckSource.last_successful_at || ''),
                attempt: Number(readerCheckSource.attempt || 0),
                max_attempts: Number(readerCheckSource.max_attempts || 0),
                error: String(readerCheckSource.error || ''),
                kind: String(readerCheckSource.kind || ''),
                reason: String(readerCheckSource.reason || ''),
                pages_checked: Number(readerCheckSource.pages_checked || 0),
                pages_total: Number(readerCheckSource.pages_total || 0)
            },
            signing_job: source.signing_job && typeof source.signing_job === 'object' && !Array.isArray(source.signing_job)
                ? source.signing_job
                : {},
            bypass: assurance.bypass && typeof assurance.bypass === 'object' && !Array.isArray(assurance.bypass)
                ? assurance.bypass
                : {}
        };
    }
    function statusResponseIsCurrent(requestedPost, requestId, currentPost, currentRequestId) {
        return String(requestedPost || '') === String(currentPost || '') && requestId === currentRequestId;
    }
    function reconcileObservedPostStatus(facts, expectedPostId, expectedCanonicalStatus) {
        if (!facts
            || RECONCILABLE_ASSURANCE_STATES.indexOf(facts.assurance_state) === -1
            || RECONCILABLE_POST_STATUSES.indexOf(facts.observed_status) === -1
            || !wp.data
            || typeof wp.data.select !== 'function'
            || typeof wp.data.dispatch !== 'function') {
            return;
        }
        const editorStore = wp.data.select('core/editor');
        if (!editorStore
            || typeof editorStore.getCurrentPostId !== 'function'
            || String(editorStore.getCurrentPostId() || '') !== String(expectedPostId || '')
            || typeof editorStore.getCurrentPost !== 'function') {
            return;
        }
        const currentPost = editorStore.getCurrentPost();
        if (!currentPost
            || String(currentPost.id || '') !== String(expectedPostId || '')
            || String(currentPost.status || '') !== String(expectedCanonicalStatus || '')
            || String(currentPost.status || '') === facts.observed_status) {
            return;
        }
        const postType = typeof editorStore.getCurrentPostType === 'function'
            ? String(editorStore.getCurrentPostType() || '')
            : String(currentPost.type || '');
        const coreData = wp.data.dispatch('core');
        if (!postType || !coreData || typeof coreData.receiveEntityRecords !== 'function') return;
        coreData.receiveEntityRecords('postType', postType, {
            id: currentPost.id,
            status: facts.observed_status
        });
    }


    function needsConnectionSetup(facts) {
        return !!(facts
            && facts.publish_facts
            && facts.publish_facts.connected === false
            && facts.provenance_state === 'not_signed'
            && facts.assurance_state === 'unknown'
            && facts.display_state === 'not_signed');
    }

    function isLiveDeliveryFailure(facts) {
        return !!(facts && facts.internal_state === 'public_delivery_failed');
    }

    function liveDeliveryFailureCopy(facts) {
        const unavailable = facts.reader_check && facts.reader_check.state === 'unavailable';
        let copy = unavailable
            ? __('The signed article remains public. The current public-page check could not complete.', 'encypher-provenance')
            : __('The signed article remains public, but the current public-page check did not confirm this signed version.', 'encypher-provenance');
        if (facts.actions && facts.actions.can_recheck === true) {
            copy += ' ' + __('Run the public check again.', 'encypher-provenance');
        }
        return copy;
    }

    function publishConsequence(facts, isPublished, loading) {
        const policy = facts && facts.publish_facts && typeof facts.publish_facts === 'object'
            ? facts.publish_facts
            : {};
        if (loading === true) {
            return {
                kind: 'unknown',
                message: __('We cannot confirm whether this site will wait for Encypher.', 'encypher-provenance')
            };
        }
        if (policy.connected === false) {
            if (policy.waiting_for_connection === true) {
                // A change held for signing before the site was disconnected
                // stays held: it is signed and published on reconnect.
                return {
                    kind: 'disconnected',
                    message: facts.was_public === true
                        ? __('This site is not connected, so this update is held until it is.', 'encypher-provenance')
                        : __('This site is not connected, so this article is held until it is.', 'encypher-provenance')
                };
            }
            // Without a credential nothing is held: publication assurance
            // applies to no post, so the outcome is certain.
            return {
                kind: 'disconnected',
                message: isPublished
                    ? __('This site is not connected, so this update will publish unsigned.', 'encypher-provenance')
                    : __('This site is not connected, so this article will publish unsigned.', 'encypher-provenance')
            };
        }
        if (typeof policy.connected !== 'boolean'
            || typeof policy.applies !== 'boolean'
            || typeof policy.protected_publish_enabled !== 'boolean'
            || typeof policy.fail_open !== 'boolean') {
            return {
                kind: 'unknown',
                message: __('We cannot confirm whether this site will wait for Encypher.', 'encypher-provenance')
            };
        }
        if (policy.applies === false) {
            if (policy.signing_paused === true) {
                return {
                    kind: 'not_applicable',
                    signing_paused: true,
                    message: isPublished
                        ? __('Signing is paused. This update publishes now without new signing. Resuming signing does not sign it automatically.', 'encypher-provenance')
                        : __('Signing is paused. This publishes now without a signature. Resuming signing does not sign it automatically.', 'encypher-provenance')
                };
            }
            return {
                kind: 'not_applicable',
                message: policy.signing_paused === false
                    ? __('Publishes now without waiting for signing.', 'encypher-provenance')
                    : __('Publishes now. We cannot confirm whether Encypher will sign it.', 'encypher-provenance')
            };
        }
        if (policy.fail_open === true) {
            if (policy.signing_paused === true) {
                return {
                    kind: 'without_waiting',
                    signing_paused: true,
                    message: isPublished
                        ? __('Signing is paused. This update publishes without waiting and without new signing. Resuming signing does not sign it automatically.', 'encypher-provenance')
                        : __('Signing is paused. This publishes without waiting and without a signature. Resuming signing does not sign it automatically.', 'encypher-provenance')
                };
            }
            return {
                kind: 'without_waiting',
                message: __('This site can publish without waiting for Encypher, including if signing fails.', 'encypher-provenance')
            };
        }
        if (policy.protected_publish_enabled === true
            && policy.applies === true
            && policy.connected === true
            && policy.fail_open === false) {
            if (policy.signing_paused === true) {
                // A protected publication is still held while signing is
                // paused. Pausing is not permission to publish it unsigned.
                return {
                    kind: 'wait_for_signing',
                    signing_paused: true,
                    message: isPublished
                        ? __('Signing is paused. The current public version stays live while these changes wait for signing to resume.', 'encypher-provenance')
                        : __('Signing is paused. The first publication stays private until signing resumes and succeeds.', 'encypher-provenance')
                };
            }
            return {
                kind: 'wait_for_signing',
                message: isPublished
                    ? __('The current public version stays live while these changes wait for signing.', 'encypher-provenance')
                    : __('The first publication stays private until signing succeeds.', 'encypher-provenance')
            };
        }
        return {
            kind: 'unknown',
            message: __('We cannot confirm whether this site will wait for Encypher.', 'encypher-provenance')
        };
    }

    /**
     * Whether this version already has a signed record. A record that exists
     * outranks how the article reached the public page.
     */
    function isSignedNow(facts) {
        return ['signed', 'verified'].indexOf(facts.display_state) !== -1
            || ['signed', 'verified'].indexOf(facts.signing_state) !== -1
            || ['live_verified', 'live_unverified', 'operator_only'].indexOf(facts.assurance_state) !== -1;
    }

    /** Whether an automatic retry is already scheduled for this article. */
    function isRetryingSigning(facts) {
        const job = facts && facts.signing_job && typeof facts.signing_job === 'object' ? facts.signing_job : {};
        return job.state === 'retrying' || job.state === 'queued';
    }

    /** Whether the authoritative projection says the master signing switch is paused. */
    function signingPaused(facts) {
        return !!(facts && facts.publish_facts && typeof facts.publish_facts === 'object'
            && facts.publish_facts.signing_paused === true);
    }

    /** Whether a signing operation was already admitted and is running. A pause does not recall it. */
    function signingRunning(facts) {
        const job = facts && facts.signing_job && typeof facts.signing_job === 'object' ? facts.signing_job : {};
        return job.state === 'signing';
    }

    /** Paused, with nothing running: whatever is owed waits for the resume. */
    function signingPausedIdle(facts) {
        return signingPaused(facts) && !signingRunning(facts);
    }

    function publishPhase(facts) {
        const publishFacts = facts.publish_facts || {};
        if ((facts.severity === 'bypassed' || facts.internal_state === 'emergency_unsigned') && !isSignedNow(facts)) {
            return 'blocked';
        }
        if (isLiveDeliveryFailure(facts)) {
            return 'live_failed';
        }
        if (needsConnectionSetup(facts)) {
            return 'needs_setup';
        }
        if (publishFacts.fail_open === true) {
            return 'fail_open';
        }
        if (facts.assurance_state === 'operator_only') {
            return 'signed_operator_only';
        }
        if (facts.assurance_state === 'held') {
            return 'held';
        }
        if (facts.assurance_state === 'live_verified') {
            return 'signed_live';
        }
        if (facts.assurance_state === 'failed' || facts.display_state === 'needs_attention') {
            return 'blocked';
        }
        return publishConsequence(facts, false, false).kind === 'wait_for_signing' ? 'will_sign' : 'unknown';
    }

    function signingPresentation(facts) {
        if (failureCode(facts.failure) === 'publication_update_unrecorded') {
            return [__('Signing', 'encypher-provenance'), __('Needs attention', 'encypher-provenance')];
        }
        const state = facts.signing_state || facts.provenance_state;
        const signedAt = String(facts.signing && facts.signing.signed_at || facts.last_signed || '');
        if (state === 'signing') {
            return [
                __('Signing', 'encypher-provenance'),
                signingPausedIdle(facts)
                    ? __('Waiting for signing to resume', 'encypher-provenance')
                    : __('In progress', 'encypher-provenance')
            ];
        }
        if (state === 'failed') {
            return [__('Signing', 'encypher-provenance'), __('Needs attention', 'encypher-provenance')];
        }
        if (state === 'verified' || state === 'signed') {
            return [
                __('Signing', 'encypher-provenance'),
                signedAt
                    ? sprintf(/* translators: %s is the signing date and time. */ __('Signed on %s', 'encypher-provenance'), signedAt)
                    : __('Signed record available', 'encypher-provenance')
            ];
        }
        if (state === 'edited') {
            return [__('Signing', 'encypher-provenance'), __('Current changes are not signed', 'encypher-provenance')];
        }
        return [__('Signing', 'encypher-provenance'), __('No signed record for this version', 'encypher-provenance')];
    }

    function publicationPresentation(facts) {
        if (failureCode(facts.failure) === 'publication_update_unrecorded') {
            return [__('Publication', 'encypher-provenance'), __('Incomplete update held; earlier public version remains live', 'encypher-provenance')];
        }
        const state = facts.publication && facts.publication.state || 'unknown';
        if (state === 'held') {
            return [
                __('Publication', 'encypher-provenance'),
                facts.publication.was_public
                    ? __('New version waiting for signing; earlier public version remains live', 'encypher-provenance')
                    : __('New version waiting for signing; not public', 'encypher-provenance')
            ];
        }
        if (state === 'public') return [__('Publication', 'encypher-provenance'), __('Public', 'encypher-provenance')];
        if (state === 'operator_only') return [__('Publication', 'encypher-provenance'), __('Signed record is editor-only', 'encypher-provenance')];
        if (state === 'cancelled') return [__('Publication', 'encypher-provenance'), __('Waiting version cancelled', 'encypher-provenance')];
        if (state === 'superseded') return [__('Publication', 'encypher-provenance'), __('Waiting version replaced by a newer version', 'encypher-provenance')];
        if (state === 'private') return [__('Publication', 'encypher-provenance'), __('Not public', 'encypher-provenance')];
        return [__('Publication', 'encypher-provenance'), __('Could not confirm', 'encypher-provenance')];
    }

    /**
     * A passed public check of a paginated article on which no page carries
     * marks of its own: public, but no text was confirmed. The same rule as
     * PublicationAssurance::checked_no_page().
     */
    function checkedNoPage(facts) {
        const check = facts.reader_check || {};
        return check.state === 'passed' && Number(check.pages_total) >= 2 && Number(check.pages_checked) === 0;
    }

    function readerCheckPresentation(facts) {
        const check = facts.reader_check || {};
        const checkedAt = String(check.checked_at || '');
        if (checkedNoPage(facts)) {
            return [
                __('Current reader check', 'encypher-provenance'),
                checkedAt
                    ? sprintf(/* translators: %s is the live-page check date and time. */ __('No page carries marks; checked on %s', 'encypher-provenance'), checkedAt)
                    : __('No page carries marks', 'encypher-provenance')
            ];
        }
        if (check.state === 'passed') {
            return [
                __('Current reader check', 'encypher-provenance'),
                checkedAt
                    ? sprintf(/* translators: %s is the successful check date and time. */ __('Passed on %s', 'encypher-provenance'), checkedAt)
                    : __('Passed', 'encypher-provenance')
            ];
        }
        if (check.state === 'checking') return [__('Current reader check', 'encypher-provenance'), __('In progress', 'encypher-provenance')];
        if (check.state === 'failed') {
            return [
                __('Current reader check', 'encypher-provenance'),
                checkedAt
                    ? sprintf(/* translators: %s is the unsuccessful check date and time. */ __('Did not pass on %s', 'encypher-provenance'), checkedAt)
                    : __('Did not pass', 'encypher-provenance')
            ];
        }
        if (check.state === 'unavailable') {
            return [
                __('Current reader check', 'encypher-provenance'),
                checkedAt
                    ? sprintf(/* translators: %s is the date and time of the unavailable check. */ __('Unavailable on %s', 'encypher-provenance'), checkedAt)
                    : __('Unavailable', 'encypher-provenance')
            ];
        }
        if (check.state === 'not_applicable') return [__('Current reader check', 'encypher-provenance'), __('Not available for this publication', 'encypher-provenance')];
        return [__('Current reader check', 'encypher-provenance'), __('Not run', 'encypher-provenance')];
    }

    /** Whether a signing job is still owed for this article. */
    function signingOwed(facts) {
        const job = facts && facts.signing_job && typeof facts.signing_job === 'object' ? facts.signing_job : {};
        return ['queued', 'signing', 'retrying', 'paused_quota', 'account_required'].indexOf(job.state) !== -1;
    }

    /**
     * What happens next to an article released unsigned with no signing
     * queued. Nothing signs it on its own, so the sentence names the step.
     */
    function unsignedReleaseFollowUp(facts) {
        const disconnected = !!(facts && facts.publish_facts && facts.publish_facts.connected === false);
        if (!disconnected && signingPaused(facts)) {
            return __('Signing is paused, so signing was not queued. Resuming signing does not sign it automatically.', 'encypher-provenance');
        }
        return disconnected
            ? __('It stays unsigned until this site is connected and it is signed from Encypher > Archive signing.', 'encypher-provenance')
            : __('Signing was not queued. Sign it from Encypher > Archive signing.', 'encypher-provenance');
    }

    /**
     * What publishing a held version without signing does next, said before
     * the author confirms it. The release route queues signing afterwards
     * only when the site can queue it, so a pause or a missing connection
     * never reads as later signing.
     */
    function releaseFormCopy(facts, isPublished) {
        if (facts.publish_facts && facts.publish_facts.connected === false) {
            return __('This site is not connected. Publish now without signing? It stays unsigned until this site is connected and it is signed from Encypher > Archive signing.', 'encypher-provenance');
        }
        if (signingPaused(facts)) {
            return isPublished
                ? __('Signing is paused. Publish these changes now without signing? Signing is not queued for them, and resuming signing does not sign them automatically.', 'encypher-provenance')
                : __('Signing is paused. Publish now without signing? Signing is not queued for it, and resuming signing does not sign it automatically.', 'encypher-provenance');
        }
        return isPublished
            ? __('Publish these changes now without signing? WordPress asks for signing again afterwards, and they stay unsigned until signing succeeds.', 'encypher-provenance')
            : __('Publish now without signing? WordPress asks for signing again afterwards, and it stays unsigned until signing succeeds.', 'encypher-provenance');
    }

    /**
     * Who released an article without signing, in the words a colleague would
     * use. The publication record keeps the machine identity either way.
     */
    function bypassActorCopy(facts) {
        const bypass = facts && facts.bypass && typeof facts.bypass === 'object' ? facts.bypass : {};
        const name = String(bypass.actor_name || '').trim();
        const next = signingOwed(facts)
            ? __('Encypher signs it when it is back.', 'encypher-provenance')
            : unsignedReleaseFollowUp(facts);
        return name
            ? sprintf(
                /* translators: 1: display name of the person who published without signing, 2: what happens to the article next. */
                __('%1$s published this without signing. %2$s The reason is kept in the publication record.', 'encypher-provenance'),
                name,
                next
            )
            : sprintf(
                /* translators: %s: what happens to the article next. */
                __('Someone on your team published this without signing. %s The reason is kept in the publication record.', 'encypher-provenance'),
                next
            );
    }

    function statusPresentation(facts, isPublished) {
        const emergencyBypass = facts.severity === 'bypassed' || facts.internal_state === 'emergency_unsigned';
        // A signed record settles the question. Only an article still without
        // one reads as published without signing.
        if (emergencyBypass && !isSignedNow(facts)) {
            return [
                'error',
                __('Published without a signed record', 'encypher-provenance'),
                bypassActorCopy(facts)
            ];
        }
        if (facts.assurance_state === 'cancelled') {
            return [
                'pending',
                __('Publication cancelled', 'encypher-provenance'),
                __('That version will not be released.', 'encypher-provenance')
            ];
        }
        if (facts.assurance_state === 'superseded') {
            return [
                'pending',
                __('Replaced by a newer version', 'encypher-provenance'),
                __('A newer publication replaced that signing attempt.', 'encypher-provenance')
            ];
        }
        if (isLiveDeliveryFailure(facts)) {
            return [
                'error',
                facts.reader_check.state === 'failed'
                    ? __('Signed and public; current check did not pass', 'encypher-provenance')
                    : __('Signed and public; current check unavailable', 'encypher-provenance'),
                liveDeliveryFailureCopy(facts)
            ];
        }
        if (facts.assurance_state === 'failed' && failureCode(facts.failure) === 'publication_update_unrecorded') {
            return ['error', __('Saved update needs attention', 'encypher-provenance'),
                safeFailureCopy(facts.failure, '')];
        }
        // Signing is paused. Work already admitted and running may still
        // finish. Everything else that is owed is queued and not moving: it
        // is named as waiting for the resume, never as in progress or as an
        // outage being retried.
        if (signingPausedIdle(facts)
            && !(facts.publish_facts && facts.publish_facts.waiting_for_connection === true)
            && (facts.assurance_state === 'held'
                || isRetryingSigning(facts)
                || facts.display_state === 'signing'
                || facts.provenance_state === 'signing')) {
            if (facts.assurance_state === 'held') {
                return [
                    'pending',
                    __('Waiting for signing to resume', 'encypher-provenance'),
                    facts.was_public
                        ? __('Signing is paused. The earlier version stays public. The new version is not public until signing resumes and succeeds.', 'encypher-provenance')
                        : __('Signing is paused. The new version is not public until signing resumes and succeeds.', 'encypher-provenance')
                ];
            }
            return [
                'pending',
                __('Signing is paused', 'encypher-provenance'),
                __('Queued signing waits until signing is turned back on. Nothing is signed meanwhile.', 'encypher-provenance')
            ];
        }
        // An attempt that failed and is already on the retry schedule is an
        // outage, not a failure the author has to act on. A retryable
        // failure is recorded only on the job. Its code picks the plain
        // sentence; raw transport text never reaches the editor.
        const retryJob = facts.signing_job && typeof facts.signing_job === 'object' ? facts.signing_job : {};
        const retryError = retryJob.error && typeof retryJob.error === 'object' ? retryJob.error : null;
        if (isRetryingSigning(facts) && retryError && !isQuotaFailure(retryError)) {
            return [
                'signing',
                facts.assurance_state === 'held'
                    ? __('Waiting for Encypher', 'encypher-provenance')
                    : __('Published; waiting for Encypher', 'encypher-provenance'),
                safeFailureCopy(retryError, __('Encypher is unavailable. Retrying automatically.', 'encypher-provenance'))
            ];
        }
        if (facts.assurance_state === 'held') {
            if (facts.publish_facts && facts.publish_facts.waiting_for_connection === true) {
                return [
                    'signing',
                    __('Waiting for this site to be connected', 'encypher-provenance'),
                    __('The new version is not public. It is signed and published when the site is connected again.', 'encypher-provenance')
                ];
            }
            return [
                'signing',
                __('Waiting for signing', 'encypher-provenance'),
                __('The new version is not public.', 'encypher-provenance')
            ];
        }
        if (facts.signing_state === 'failed' || facts.assurance_state === 'failed' || facts.display_state === 'needs_attention') {
            const failure = facts.signing.failure || facts.failure;
            const held = facts.assurance_state === 'failed'
                && facts.publish_facts
                && facts.publish_facts.protected_publish_enabled === true
                && facts.publish_facts.applies === true
                && facts.publish_facts.fail_open === false;
            const mayRelease = facts.actions && facts.actions.can_publish_without_protection === true;
            return ['error', __('Signing needs attention', 'encypher-provenance'), safeFailureCopy(
                failure,
                held
                    ? (mayRelease
                        ? __('Signing failed. This version stays private until it is signed or you publish it without signing.', 'encypher-provenance')
                        : __('Signing failed. This version stays private. A site administrator can publish it without signing.', 'encypher-provenance'))
                    : __('Signing failed. Review the recovery action below.', 'encypher-provenance')
            )];
        }
        if (facts.display_state === 'signing') {
            return [
                'signing',
                __('Signing in progress', 'encypher-provenance'),
                signingPaused(facts)
                    ? __('This signing was already running when signing was paused, so it can still finish.', 'encypher-provenance')
                    : __('Encypher is creating a signed record for this article version.', 'encypher-provenance')
            ];
        }
        if (facts.display_state === 'edited') {
            return [
                'pending',
                __('Changes not signed yet', 'encypher-provenance'),
                __('The latest signed record does not include the current changes.', 'encypher-provenance')
            ];
        }
        if (facts.assurance_state === 'operator_only') {
            return [
                'signed',
                __('Signed, not publicly readable', 'encypher-provenance'),
                __('Editors can open this signed record, but readers cannot.', 'encypher-provenance')
            ];
        }
        if (facts.assurance_state === 'live_verified' && checkedNoPage(facts)) {
            return [
                'signed',
                __('Public; no page carries marks', 'encypher-provenance'),
                __('Each page of this article is served without marks of its own, so the public check confirmed no text.', 'encypher-provenance')
            ];
        }
        if (facts.assurance_state === 'live_verified') {
            return [
                'verified',
                __('Signed and public', 'encypher-provenance'),
                __('The public page check passed.', 'encypher-provenance')
            ];
        }
        if (liveCheckStoppedUnanswered(facts)) {
            return [
                'signed',
                __('The public content check could not run', 'encypher-provenance'),
                __('The signed article remains public. The current public-page check could not complete.', 'encypher-provenance')
            ];
        }
        if (facts.assurance_state === 'live_unverified') {
            return [
                'signed',
                __('Signed, checking public page', 'encypher-provenance'),
                __('The signed record is available while Encypher checks the public page.', 'encypher-provenance')
            ];
        }
        if (facts.display_state === 'signed' || facts.display_state === 'verified') {
            return [
                facts.display_state === 'verified' ? 'verified' : 'signed',
                __('Signed record available', 'encypher-provenance'),
                __('This article version has a signed record.', 'encypher-provenance')
            ];
        }
        return [
            'pending',
            __('No signed record yet', 'encypher-provenance'),
            isPublished
                ? __('This public article version does not have a signed record.', 'encypher-provenance')
                : __('This draft does not have a signed record.', 'encypher-provenance')
        ];
    }

    /**
     * The public-page check is no longer running: the verifier never answered
     * and its automatic retries are spent. The article is still signed and
     * public; nothing failed, and nothing is in progress.
     */
    function liveCheckStoppedUnanswered(facts) {
        return facts.assurance_state === 'live_unverified'
            && facts.internal_state === 'published_pending_live_verification'
            && !!facts.reader_check
            && facts.reader_check.state === 'unavailable';
    }

    function shouldPoll(facts) {
        // The public-page check does not depend on signing, so it keeps its
        // own schedule. Signing work that is only waiting for a pause to end
        // cannot move on its own: polling it would be a runaway loop. The
        // visibility refresh and the next save read the pause lifting.
        return (facts.assurance_state === 'live_unverified' && !liveCheckStoppedUnanswered(facts))
            || (!signingPausedIdle(facts)
                && (facts.provenance_state === 'signing'
                    || facts.display_state === 'signing'
                    || facts.assurance_state === 'held'
                    // An outage still on the retry schedule resolves itself, so
                    // the sidebar keeps watching instead of parking on a failure.
                    || isRetryingSigning(facts)));
    }

    function sourceLabel(value) {
        const match = SOURCE_OPTIONS.find(function (option) { return option.value === value; });
        return match ? match.label : SOURCE_OPTIONS[0].label;
    }
    function parseJsonRecord(raw, fallback) {
        if (raw && typeof raw === 'object') return raw;
        if (typeof raw !== 'string' || !raw) return fallback;
        try {
            const parsed = JSON.parse(raw);
            return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : fallback;
        } catch (error) {
            return fallback;
        }
    }

    function uniqueAllowed(values, allowed) {
        return (Array.isArray(values) ? values : []).reduce(function (result, value) {
            if (allowed.indexOf(value) !== -1 && result.indexOf(value) === -1) result.push(value);
            return result;
        }, []);
    }

    function cleanFieldValue(field, value, preserveWhitespace) {
        if (field === 'headlines' || field === 'descriptions') {
            const record = Array.isArray(value) ? value[0] : null;
            const raw = String(record && typeof record === 'object' ? (record.value || '') : (value || ''));
            if (!raw.trim()) return null;
            return [{ value: preserveWhitespace ? raw : raw.trim() }];
        }
        if (field === 'subjects' || field === 'genres') {
            const source = Array.isArray(value) ? value : String(value || '').split(',');
            const values = source.map(function (item) {
                const raw = String(item && typeof item === 'object' ? (item.name || '') : (item || ''));
                return raw.trim() ? (preserveWhitespace ? raw : raw.trim()) : '';
            }).filter(Boolean);
            return values.length ? values.filter(function (item, index) {
                return values.indexOf(item) === index;
            }).map(function (item) { return { name: item }; }) : null;
        }
        const raw = String(value || '');
        if (!raw.trim()) return null;
        return preserveWhitespace ? raw : raw.trim();
    }

    function normalizeBlockDelta(input, preserveWhitespace) {
        if (!input || typeof input !== 'object' || Number(input.schema_version) !== 1) return null;
        const suppress = uniqueAllowed(input.suppress, ARTICLE_FIELDS);
        const overrides = {};
        const sourceOverrides = input.overrides && typeof input.overrides === 'object' ? input.overrides : {};
        ARTICLE_FIELDS.forEach(function (field) {
            if (suppress.indexOf(field) !== -1) return;
            const value = cleanFieldValue(field, sourceOverrides[field], preserveWhitespace === true);
            if (value !== null) overrides[field] = value;
        });
        const normalized = { schema_version: 1, overrides: overrides, suppress: suppress };
        const display = input.reader_display;
        if (display === 'inherit') {
            normalized.reader_display = 'inherit';
        } else if (display && display.mode === 'override') {
            normalized.reader_display = {
                mode: 'override',
                fields: uniqueAllowed(display.fields, READER_FIELDS)
            };
        }
        return normalized;
    }

    function normalizeReaderPolicy(input) {
        if (!input || typeof input !== 'object' || Number(input.schema_version) !== 1) {
            return { schema_version: 1, fields: DEFAULT_READER_FIELDS.slice() };
        }
        return { schema_version: 1, fields: uniqueAllowed(input.fields, READER_FIELDS) };
    }

    function resolveEffective(article, delta) {
        const effective = Object.assign({}, article || {});
        const normalized = normalizeBlockDelta(delta);
        if (!normalized) return effective;
        normalized.suppress.forEach(function (field) { delete effective[field]; });
        Object.keys(normalized.overrides).forEach(function (field) {
            effective[field] = normalized.overrides[field];
        });
        return effective;
    }

    function fieldText(field, value) {
        if (field === 'headlines' || field === 'descriptions') {
            return String(Array.isArray(value) && value[0] && value[0].value || '');
        }
        if (Array.isArray(value)) {
            return value.map(function (item) {
                return String(item && typeof item === 'object' ? (item.name || item.value || '') : (item || ''));
            }).join(', ');
        }
        return String(value || '');
    }

    function blockTypeLabel(name) {
        const registered = wp.blocks && typeof wp.blocks.getBlockType === 'function'
            ? wp.blocks.getBlockType(name)
            : null;
        const title = registered && typeof registered.title === 'string' ? registered.title.trim() : '';
        return title || BLOCK_TYPE_LABELS[name] || __('Other block', 'encypher-provenance');
    }

    window.EncypherEditorialMetadata = {
        normalizeBlockDelta: normalizeBlockDelta,
        normalizeReaderDisplayPolicy: normalizeReaderPolicy,
        resolveEffective: resolveEffective,
        supportedTypes: BLOCK_TYPES.slice()
    };

    function prePublishRows(facts, license, source, media, isPublished, loading) {
        const policy = facts.publish_facts || {};
        const consequence = publishConsequence(facts, isPublished, loading);
        return [
            {
                key: 'release',
                label: isPublished ? __('When you update', 'encypher-provenance') : __('When you publish', 'encypher-provenance'),
                value: consequence.message
            },
            {
                key: 'connection',
                label: __('Site connection', 'encypher-provenance'),
                value: policy.connected === true
                    ? __('Connected', 'encypher-provenance')
                    : (policy.connected === false ? __('Not connected', 'encypher-provenance') : __('Could not confirm', 'encypher-provenance'))
            },
            {
                key: 'candidate',
                label: __('Current article status', 'encypher-provenance'),
                value: statusPresentation(facts, isPublished)[1]
            },
            {
                key: 'license',
                label: __('Article license', 'encypher-provenance'),
                value: license || __('Organization default', 'encypher-provenance')
            },
            {
                key: 'source',
                label: __('Source / AI declaration', 'encypher-provenance'),
                value: source || __('Not declared', 'encypher-provenance')
            },
            {
                key: 'media',
                label: __('Media in this article', 'encypher-provenance'),
                value: media || __('Could not confirm', 'encypher-provenance')
            }
        ];
    }

    function appliedRightsRows(applied) {
        const source = applied && typeof applied === 'object' ? applied : {};
        const rows = [];
        if (Number.isInteger(source.profile_version) && source.profile_version > 0) {
            rows.push({
                label: __('Applied rights profile', 'encypher-provenance'),
                value: sprintf(/* translators: %d is the signed version number. */ __('Version %d', 'encypher-provenance'), source.profile_version)
            });
        }
        if (source.schema_source === 'organization' || source.schema_source === 'builtin') {
            rows.push({
                label: __('Applied rights source', 'encypher-provenance'),
                value: source.schema_source === 'organization'
                    ? __('Organization', 'encypher-provenance')
                    : __('Built in', 'encypher-provenance')
            });
        }
        return rows;
    }

    function appliedRightsTechnicalRows(applied, evidence) {
        const source = applied && typeof applied === 'object' ? applied : {};
        const signedEvidence = evidence && typeof evidence === 'object' ? evidence : {};
        const rows = [
            [__('Profile version ID', 'encypher-provenance'), source.profile_version_id],
            [__('Schema version ID', 'encypher-provenance'), source.schema_version_id],
            [__('Signed rights hash', 'encypher-provenance'), source.signed_rights_hash],
            [__('Rights evidence ID', 'encypher-provenance'), signedEvidence.rights_evidence_id]
        ].filter(function (row) { return typeof row[1] === 'string' && row[1]; })
            .map(function (row) { return { label: row[0], value: row[1] }; });
        const evidenceUrl = safeHttpUrl(signedEvidence.rights_resolution_url);
        if (evidenceUrl) {
            rows.push({
                label: __('Signed rights evidence', 'encypher-provenance'),
                value: __('Open evidence', 'encypher-provenance'),
                url: evidenceUrl
            });
        }
        return rows;
    }
    function historyEventLabel(value) {
        const labels = {
            publication_held: __('Publication waiting for signing', 'encypher-provenance'),
            publication_released: __('Signed publication released', 'encypher-provenance'),
            publication_cancelled: __('Waiting publication cancelled', 'encypher-provenance'),
            publication_cancel_rejected: __('Cancellation rejected', 'encypher-provenance'),
            publication_commit_superseded: __('Older signing attempt replaced', 'encypher-provenance'),
            signing_completed: __('Signing completed', 'encypher-provenance'),
            signing_failed: __('Signing failed', 'encypher-provenance'),
            signing_retry_requested: __('Signing retry requested', 'encypher-provenance'),
            emergency_unsigned_publish: __('Published without protection', 'encypher-provenance'),
            live_check_verified: __('Live copy checked', 'encypher-provenance'),
            live_check_failed: __('Live check failed', 'encypher-provenance'),
            live_recheck_requested: __('Live recheck requested', 'encypher-provenance'),
            receipt_recorded: __('Publication receipt recorded', 'encypher-provenance'),
            receipt_state_updated: __('Publication receipt updated', 'encypher-provenance'),
            receipt_superseded: __('Publication receipt replaced', 'encypher-provenance'),
            revision_restored: __('Revision restored', 'encypher-provenance'),
            legacy_audit_imported: __('Earlier publication history imported', 'encypher-provenance'),
            committed: __('Signed version', 'encypher-provenance'),
            cancelled: __('Publication cancelled', 'encypher-provenance'),
            bypassed: __('Published without protection', 'encypher-provenance')
        };
        return labels[value] || __('Other recorded event', 'encypher-provenance');
    }

    function receiptStateLabel(value) {
        // A paginated article's check names the pages it covered: pages
        // with no marks of their own by design are not counted.
        const pages = /^live_verified_pages_(\d+)_of_(\d+)$/.exec(String(value || ''));
        if (pages) {
            return sprintf(/* translators: %1$d is the number of pages checked; %2$d is the total number of pages. */ __('Live copy checked on %1$d of %2$d pages', 'encypher-provenance'), Number(pages[1]), Number(pages[2]));
        }
        const labels = {
            valid: __('Integrity valid', 'encypher-provenance'),
            live_verified: __('Live copy checked', 'encypher-provenance'),
            signed_pending_live_verification: __('Live check pending', 'encypher-provenance'),
            live_verification_failed: __('Live check failed', 'encypher-provenance'),
            public: __('Public', 'encypher-provenance'),
            operator_only: __('Editors only', 'encypher-provenance'),
            unavailable: __('Unavailable', 'encypher-provenance'),
            recorded: __('Recorded', 'encypher-provenance')
        };
        return labels[value] || __('Other receipt status', 'encypher-provenance');
    }

    function registryStateLabel(value) {
        const labels = {
            not_queued: __('Not queued', 'encypher-provenance'),
            pending: __('Delivery pending', 'encypher-provenance'),
            retry: __('Delivery retry scheduled', 'encypher-provenance'),
            published: __('Published', 'encypher-provenance'),
            failed: __('Delivery failed', 'encypher-provenance'),
            cancelled: __('Delivery cancelled', 'encypher-provenance')
        };
        return labels[value] || __('Other delivery status', 'encypher-provenance');
    }

    function chainRows(chain) {
        return (Array.isArray(chain) ? chain : []).map(function (entry, index) {
            const item = entry && typeof entry === 'object' ? entry : {};
            const event = String(item.type || 'signed_generation');
            return {
                key: item.sequence || item.generation || String(index),
                generation: String(item.generation || ''),
                event: event,
                action: historyEventLabel(event),
                detail: item.reason || item.at || '',
                dashboard_url: item.dashboard_url || ''
            };
        });
    }

    function heldPublicationSummary(facts, overview) {
        const source = facts && typeof facts === 'object' ? facts : {};
        const candidate = source.candidate && typeof source.candidate === 'object' ? source.candidate : {};
        const currentLive = source.current_live && typeof source.current_live === 'object' ? source.current_live : {};
        const changes = [];
        if (candidate.title !== currentLive.title) changes.push(__('Title changed', 'encypher-provenance'));
        if (candidate.excerpt !== currentLive.excerpt) changes.push(__('Excerpt changed', 'encypher-provenance'));
        if (candidate.content !== currentLive.content) changes.push(__('Article body changed', 'encypher-provenance'));
        if (!changes.length) changes.push(__('No title, excerpt, or body changes were found.', 'encypher-provenance'));
        const unlicensedBlocks = (Array.isArray(overview) ? overview : []).filter(function (row) {
            return row
                && row.key !== 'article'
                && row.supported === true
                && ['unknown', 'mixed', 'unavailable'].indexOf(row.catalog) !== -1;
        }).map(function (row) {
            return row.path
                ? sprintf(/* translators: %1$s is the item label; %2$s is its position in the article. */ __('%1$s %2$s', 'encypher-provenance'), row.label, row.path)
                : row.label;
        });
        return { changes: changes, unlicensedBlocks: unlicensedBlocks };
    }

    window.EncypherEditorUX = {
        normalizeStatus: normalizeStatus,
        publishPhase: publishPhase,
        publishConsequence: publishConsequence,
        statusPresentation: statusPresentation,
        signingPresentation: signingPresentation,
        publicationPresentation: publicationPresentation,
        readerCheckPresentation: readerCheckPresentation,
        shouldPoll: shouldPoll,
        prePublishRows: prePublishRows,
        chainRows: chainRows,
        heldPublicationSummary: heldPublicationSummary,
        safeFailureCopy: safeFailureCopy,
        isQuotaFailure: isQuotaFailure,
        quotaAction: quotaAction,
        isRetryingSigning: isRetryingSigning,
        isSignedNow: isSignedNow,
        diagnosticFromError: diagnosticFromError,
        technicalFailureRows: technicalFailureRows,
        appliedRightsRows: appliedRightsRows,
        appliedRightsTechnicalRows: appliedRightsTechnicalRows,
        metadataFields: EDITORIAL_FIELDS.slice(),
        digitalSourceOptions: SOURCE_OPTIONS.slice()
    };

    function findBlockPath(blocks, clientId, parentPath) {
        const path = parentPath || [];
        for (let index = 0; index < (blocks || []).length; index++) {
            const block = blocks[index];
            const next = path.concat(index);
            if (block && block.clientId === clientId) return next;
            const nested = block && block.innerBlocks && block.innerBlocks.length ? findBlockPath(block.innerBlocks, clientId, next) : null;
            if (nested) return nested;
        }
        return null;
    }

    function blockLineage(blocks, path) {
        const lineage = [];
        let list = blocks || [];
        for (let index = 0; path && index < path.length; index++) {
            const block = list[path[index]] || null;
            if (!block) return [];
            lineage.push(block);
            list = block.innerBlocks || [];
        }
        return lineage;
    }

    const RIGHTS_INHERITING_CONTAINERS = [
        'core/group',
        'core/columns',
        'core/column',
        'core/gallery',
        'core/media-text',
        'core/cover'
    ];
    /**
     * Layout and spacing blocks that hold no editorial claim of their own. They
     * cannot store Encypher settings and never need to, so they stay out of the
     * attention list unless an earlier saved declaration is stranded on them.
     */
    const HARMLESS_UNSUPPORTED_BLOCKS = [
        'core/group',
        'core/columns',
        'core/column',
        'core/spacer',
        'core/separator'
    ];
    function emptyRightsOverride(raw) {
        if (raw === undefined || raw === null || raw === '') return true;
        let value = raw;
        if (typeof value === 'string') {
            try { value = JSON.parse(value); } catch (error) { return false; }
        }
        return Boolean(value && typeof value === 'object' && Object.keys(value).length === 0);
    }

    function rightsRecord(raw) {
        let value = raw;
        if (typeof value === 'string') {
            try { value = JSON.parse(value); } catch (error) { return null; }
        }
        if (!value || typeof value !== 'object') return null;
        const template = typeof value.template === 'string' ? value.template : '';
        return template ? { template: template, raw: value } : null;
    }

    function rightsPolicyKey(record) {
        if (!record) return '';
        if (record.template !== 'custom') return 'template:' + record.template;
        try {
            return 'custom:' + JSON.stringify(record.raw);
        } catch (error) {
            return '';
        }
    }

    /**
     * True when a block that cannot honor Encypher settings still carries a
     * saved declaration, which is the only case an operator must act on.
     */
    function strandedBlockDeclaration(attributes) {
        const attrs = attributes || {};
        if (rightsRecord(attrs.encypherRights)) return true;
        const delta = normalizeBlockDelta(attrs.encypherEditorial);
        if (!delta) return false;
        return Object.keys(delta.overrides).length > 0
            || delta.suppress.length > 0
            || delta.reader_display !== undefined;
    }

    /**
     * One media rights slot, shared by the selected scope and the article-wide
     * overview so both read the same observation. `sourcePreserved` mirrors the
     * producer's eligible `source_verified` check: those files keep the rights
     * recorded in the original file instead of any site policy.
     */
    function attachmentRightsSlot(item) {
        const record = item && item.record ? item.record : null;
        const status = item && item.status && typeof item.status === 'object' ? item.status : null;
        const intake = item && item.intake && typeof item.intake === 'object' ? item.intake : null;
        return {
            loaded: Boolean(record),
            rights: record && record.meta ? record.meta._encypher_rights : null,
            sourcePreserved: Boolean(status && status.eligible === true && item.state === 'source_verified'),
            sourceTerms: intake && typeof intake.licenseTerms === 'string' ? intake.licenseTerms : ''
        };
    }

    function preservedSourceLabel(terms) {
        return terms
            ? sprintf(/* translators: %s describes the preserved original-file rights. */ __('Original file rights preserved: %s', 'encypher-provenance'), terms)
            : __('Original-file record preserved; license details unavailable here', 'encypher-provenance');
    }

    /**
     * Mirror signing precedence with current unsaved editor state. Parent
     * rights cross only the same core layout containers the server flattener
     * supports; an opaque or non-inheriting block ends that chain. Without a
     * block or parent choice, a verified original file keeps its own rights
     * ahead of the media-library, article, and organization fallbacks, exactly
     * as the producer resolves them.
     */
    function resolveEffectiveRights(input) {
        const selected = input.selectedBlock;
        const path = !Array.isArray(input.lineage) && selected
            ? findBlockPath(input.blocks || [], selected.clientId, [])
            : null;
        const lineage = Array.isArray(input.lineage) ? input.lineage : (path ? blockLineage(input.blocks || [], path) : []);
        const scopeRightsAllowed = input.segmentRightsAuthorized !== false || input.selectedContainsMedia === true;
        const selectedRecord = scopeRightsAllowed && lineage.length
            ? rightsRecord(lineage[lineage.length - 1].attributes && lineage[lineage.length - 1].attributes.encypherRights)
            : null;
        if (selectedRecord) {
            return {
                template: selectedRecord.template,
                source: 'block',
                sourceLabel: __('Selected block', 'encypher-provenance')
            };
        }
        for (let index = scopeRightsAllowed ? lineage.length - 2 : -1; index >= 0; index--) {
            const ancestor = lineage[index];
            if (RIGHTS_INHERITING_CONTAINERS.indexOf(ancestor.name) === -1) break;
            const record = rightsRecord(ancestor.attributes && ancestor.attributes.encypherRights);
            if (record) {
                return {
                    template: record.template,
                    source: 'ancestor',
                    sourceLabel: sprintf(/* translators: %s is the parent identifier. */ __('Parent %s', 'encypher-provenance'), blockTypeLabel(ancestor.name))
                };
            }
        }

        const article = rightsRecord(input.articleRights);
        const attachmentInputs = Array.isArray(input.attachmentRights) ? input.attachmentRights : [];
        const attachmentPolicies = attachmentInputs.map(function (value) {
            const slot = value && typeof value === 'object'
                && Object.prototype.hasOwnProperty.call(value, 'loaded')
                && Object.prototype.hasOwnProperty.call(value, 'rights')
                ? value
                : { loaded: true, rights: value };
            if (slot.loaded !== true) return { key: 'unknown', template: '', source: 'unknown', terms: '' };
            if (slot.sourcePreserved === true) {
                const terms = typeof slot.sourceTerms === 'string' ? slot.sourceTerms.trim() : '';
                return {
                    key: 'preserved_source:' + terms,
                    template: '',
                    source: 'preserved_source',
                    terms: terms
                };
            }
            const own = rightsRecord(slot.rights);
            if (own) {
                const key = rightsPolicyKey(own);
                return { key: key || 'unknown', template: own.template, source: key ? 'attachment' : 'unknown', terms: '' };
            }
            if (article) {
                const key = rightsPolicyKey(article);
                return { key: key || 'unknown', template: article.template, source: key ? 'article' : 'unknown', terms: '' };
            }
            if (input.organizationAvailable === true) return { key: 'organization', template: '', source: 'organization', terms: '' };
            return { key: 'unknown', template: '', source: 'unknown', terms: '' };
        });
        if (attachmentPolicies.length) {
            if (attachmentPolicies.some(function (policy) { return policy.source === 'unknown'; })) {
                return { template: '', source: 'attachments_unknown', sourceLabel: __('Checking media rights', 'encypher-provenance') };
            }
            const keys = attachmentPolicies.map(function (policy) { return policy.key; })
                .filter(function (value, index, values) { return values.indexOf(value) === index; });
            if (keys.length !== 1) {
                return { template: '', source: 'attachments_mixed', sourceLabel: __('Media items use different current rights', 'encypher-provenance') };
            }
            const effective = attachmentPolicies[0];
            const sources = attachmentPolicies.map(function (policy) { return policy.source; })
                .filter(function (value, index, values) { return values.indexOf(value) === index; });
            if (sources.length === 1 && effective.source === 'preserved_source') {
                return {
                    template: '',
                    source: 'preserved_source',
                    sourceLabel: preservedSourceLabel(effective.terms),
                    preservedTerms: effective.terms
                };
            }
            if (sources.length === 1 && effective.source === 'article') {
                return { template: effective.template, source: 'article', sourceLabel: __('Article', 'encypher-provenance') };
            }
            if (sources.length === 1 && effective.source === 'organization') {
                return { template: '', source: 'organization', sourceLabel: __('Organization default', 'encypher-provenance') };
            }
            return {
                template: effective.template,
                source: attachmentPolicies.length === 1 ? 'attachment' : 'attachments_effective',
                sourceLabel: attachmentPolicies.length === 1
                    ? __('Media library item', 'encypher-provenance')
                    : __('Media items share the same current rights', 'encypher-provenance')
            };
        }
        if (article) return { template: article.template, source: 'article', sourceLabel: __('Article', 'encypher-provenance') };
        if (input.organizationAvailable === true) {
            return { template: '', source: 'organization', sourceLabel: __('Organization default', 'encypher-provenance') };
        }
        return { template: '', source: 'unknown', sourceLabel: __('Rights information unavailable', 'encypher-provenance') };
    }
    window.EncypherEditorUX.resolveEffectiveRights = resolveEffectiveRights;

    function blocksById(blocks, id, result) {
        const matches = result || [];
        (blocks || []).forEach(function (block) {
            if (block && block.attributes && block.attributes.encypherBlockId === id) matches.push(block);
            blocksById(block && block.innerBlocks, id, matches);
        });
        return matches;
    }

    function comparableBlock(block) {
        if (!block) return null;
        const attributes = Object.assign({}, block.attributes || {});
        delete attributes.encypherBlockId;
        return Object.assign({}, block, { attributes: attributes, innerBlocks: (block.innerBlocks || []).map(comparableBlock) });
    }

    function serializedBlock(block) {
        if (!block || !wp.blocks || typeof wp.blocks.serialize !== 'function') return null;
        try { return wp.blocks.serialize([comparableBlock(block)]); } catch (error) { return null; }
    }

    function savedBlock(selected, current, saved) {
        if (!selected) return null;
        const id = selected.attributes && selected.attributes.encypherBlockId;
        if (!id || blocksById(current, id).length !== 1) return null;
        const matches = blocksById(saved, id);
        return matches.length === 1 ? matches[0] : null;
    }

    const MEDIA_ID_BLOCKS = ['core/image', 'core/audio', 'core/video', 'core/cover'];

    /** A positive whole attachment ID, or 0. Decimal strings are legacy gallery input. */
    function attachmentId(value) {
        const id = typeof value === 'string' && /^[1-9][0-9]*$/.test(value) ? Number(value) : value;
        return Number.isSafeInteger(id) && id > 0 ? id : 0;
    }
    /**
     * Attachments a block names itself. Only core media blocks hold
     * attachment IDs; any other block's `id` (a navigation link's post, a
     * third-party record) is not an attachment.
     */
    function directAttachmentIds(block) {
        if (!block) return [];
        const attrs = block.attributes || {};
        let ids = [];
        if (block.name === 'core/gallery' && Array.isArray(attrs.ids)) {
            ids = attrs.ids;
        } else if (block.name === 'core/media-text') {
            ids = [attrs.mediaId];
        } else if (MEDIA_ID_BLOCKS.indexOf(block.name) !== -1) {
            ids = [attrs.id];
        }
        return ids.map(attachmentId).filter(function (id, index, all) {
            return id > 0 && all.indexOf(id) === index;
        });
    }
    /** Attachments named by a block and the media blocks nested in it, such as a group's images. */
    function attachmentIds(block) {
        if (!block) return [];
        let ids = directAttachmentIds(block);
        (block.innerBlocks || []).forEach(function (inner) { ids = ids.concat(attachmentIds(inner)); });
        return ids.filter(function (id, index) { return ids.indexOf(id) === index; });
    }

    /**
     * States that describe a real problem with a file. `loading` is excluded on
     * purpose: an unresolved attachment entity is a pending observation, not a
     * failure, and must never be counted as attention or as not ready.
     */
    const MEDIA_ATTENTION_STATES = [
        'changed', 'delivery_failed', 'failed', 'expired', 'abandoned',
        'source_untrusted', 'source_unavailable', 'unavailable'
    ];
    const MEDIA_REFRESHABLE_STATES = ['source_unavailable', 'unavailable'];

    function mediaStateSummary(items) {
        const media = Array.isArray(items) ? items : [];
        if (!media.length) return __('No media in this article', 'encypher-provenance');
        const checking = media.filter(function (item) { return item.state === 'loading'; }).length;
        const attention = media.filter(function (item) {
            return MEDIA_ATTENTION_STATES.indexOf(item.state) !== -1;
        }).length;
        if (attention) {
            return sprintf(/* translators: %d is the number of media items requiring attention. */ _n('%d media item needs attention', '%d media items need attention', attention, 'encypher-provenance'), attention);
        }
        const notReady = media.filter(function (item) {
            return item.ready !== true && item.state !== 'loading';
        }).length;
        if (notReady) {
            return sprintf(/* translators: %d is the number of media items not ready for signing. */ _n('%d media item is not ready', '%d media items are not ready', notReady, 'encypher-provenance'), notReady);
        }
        if (checking) {
            return sprintf(/* translators: %d is the number of media items still being checked. */ _n('%d media item is still being checked', '%d media items are still being checked', checking, 'encypher-provenance'), checking);
        }
        return sprintf(/* translators: %d is the number of media items ready for signing. */ _n('%d media item ready', '%d media items ready', media.length, 'encypher-provenance'), media.length);
    }
    function catalogResolution(effective, catalogState, catalogApi) {
        if (effective.source === 'attachments_mixed') return 'mixed';
        if (effective.source === 'attachments_unknown') return 'checking';
        if (effective.source === 'preserved_source') return 'preserved_source';
        if (effective.source === 'unknown') return 'unknown';
        if (!effective.template) return effective.source === 'organization' ? 'organization' : 'unknown';
        if (!catalogState || catalogState.available !== true) return 'unavailable';
        if (!catalogApi || typeof catalogApi.getEntry !== 'function' || !catalogApi.getEntry(effective.template)) return 'unknown';
        return catalogState.stale === true ? 'stale' : 'available';
    }

    function articleRightsOverview(input) {
        const rows = [{
            key: 'article',
            clientId: '',
            label: __('Whole article', 'encypher-provenance'),
            path: '',
            supported: true,
            mediaIds: [],
            rights: input.articleRights,
            catalog: catalogResolution(input.articleRights, input.catalogState, input.catalogApi),
            dormant: false,
            sourceFacts: [],
            sourceEvidence: []
        }];
        const lineage = [];
        function visit(blocks, parentPath) {
            (blocks || []).forEach(function (block, index) {
                const path = parentPath.concat(index);
                lineage.push(block);
                const mediaIds = directAttachmentIds(block);
                const attachmentRights = mediaIds.map(function (id) {
                    return attachmentRightsSlot(input.mediaById[id]);
                });
                const supported = BLOCK_TYPES.indexOf(block.name) !== -1;
                const dormant = supported
                    && input.segmentRightsAuthorized !== true
                    && mediaIds.length === 0
                    && Boolean(rightsRecord(block.attributes && block.attributes.encypherRights));
                const effective = supported
                    ? resolveEffectiveRights({
                        selectedBlock: block,
                        blocks: input.blocks,
                        lineage: lineage,
                        attachmentRights: attachmentRights,
                        articleRights: input.articleRightsRaw,
                        organizationAvailable: input.organizationAvailable,
                        segmentRightsAuthorized: input.segmentRightsAuthorized,
                        selectedContainsMedia: mediaIds.length > 0
                    })
                    : { template: '', source: 'unsupported', sourceLabel: __('Unsupported block scope', 'encypher-provenance') };
                const sourceFacts = mediaIds.reduce(function (facts, id) {
                    const item = input.mediaById[id] || {};
                    if (!item.intake || item.intake.state !== 'verified') return facts;
                    return facts.concat(item.intake.rows.map(function (row) {
                        return row.label + ': ' + row.value;
                    }));
                }, []);
                const evidence = mediaIds.map(function (id) {
                    const item = input.mediaById[id] || {};
                    return item.intake ? item.intake.state : 'loading';
                });
                const stranded = !supported && strandedBlockDeclaration(block.attributes);
                rows.push({
                    key: String(block.clientId || path.join('.')),
                    clientId: String(block.clientId || ''),
                    blockId: String(block.attributes && block.attributes.encypherBlockId || ''),
                    label: blockTypeLabel(block.name),
                    path: path.map(function (part) { return part + 1; }).join('.'),
                    supported: supported,
                    mediaIds: mediaIds,
                    rights: effective,
                    catalog: supported ? catalogResolution(effective, input.catalogState, input.catalogApi) : 'unsupported',
                    dormant: dormant,
                    sourceEvidence: evidence,
                    sourceFacts: sourceFacts,
                    harmlessLayout: !supported && HARMLESS_UNSUPPORTED_BLOCKS.indexOf(block.name) !== -1,
                    strandedDeclaration: stranded
                });
                visit(block.innerBlocks || [], path);
                lineage.pop();
            });
        }
        visit(input.blocks, []);
        return rows;
    }

    function mediaStateLabel(state) {
        return {
            queued: __('Waiting for signing', 'encypher-provenance'),
            signing: __('Waiting for signing', 'encypher-provenance'),
            retrying: __('Waiting for signing', 'encypher-provenance'),
            delivery_pending: __('Signed file still being delivered', 'encypher-provenance'),
            unscanned: __('File not checked yet', 'encypher-provenance'),
            scanned_clean: __('No existing signed record found', 'encypher-provenance'),
            changed: __('File changed since its last check', 'encypher-provenance'),
            delivery_failed: __('Signed file could not be delivered', 'encypher-provenance'),
            failed: __('File signing failed', 'encypher-provenance'),
            expired: __('Signing did not finish', 'encypher-provenance'),
            abandoned: __('Signing did not finish', 'encypher-provenance'),
            source_untrusted: __('Original file could not be verified', 'encypher-provenance'),
            source_unavailable: __('File check unavailable', 'encypher-provenance'),
            unavailable: __('File check unavailable', 'encypher-provenance'),
            loading: __('Checking this file', 'encypher-provenance')
        }[state] || __('Status could not be confirmed', 'encypher-provenance');
    }

    function readinessFindings(input) {
        const findings = [];
        const push = function (key, severity, message, action, clientId, affected) {
            findings.push({
                key: key,
                severity: severity,
                message: message,
                action: action || '',
                clientId: clientId || '',
                affected: Array.isArray(affected) ? affected : []
            });
        };
        const affectedRow = function (row) {
            return {
                label: row.path
                    ? sprintf(/* translators: %1$s is the item label; %2$s is its position in the article. */ __('%1$s %2$s', 'encypher-provenance'), row.label, row.path)
                    : row.label,
                clientId: row.clientId || ''
            };
        };
        const connected = input.facts && input.facts.publish_facts
            ? input.facts.publish_facts.connected
            : null;
        // A site that is not connected says so once, in the outcome above.
        // Repeating it here, or warning about a license catalog that cannot
        // load until the site connects, reads as two more faults.
        if (connected !== true && connected !== false) {
            push('connection-unknown', 'warning', __('The site connection could not be confirmed, so signing readiness is unknown.', 'encypher-provenance'), 'setup');
        }
        if (input.includeEditorialMetadata !== true
            && ['generative_ai_edited', 'generative_ai_created'].indexOf(String(input.digitalSourceType || '')) !== -1) {
            push(
                'editorial-source-confirmation-required',
                'warning',
                __('An AI source declaration is saved but excluded from the signed record. Include the article fields or change the Source / AI declaration before Encypher can sign this version.', 'encypher-provenance'),
                'metadata'
            );
        }
        if (Array.isArray(input.facts.sign_errors) && input.facts.sign_errors.length) {
            push('server-media-errors', 'error', sprintf(/* translators: %d is the number of media items with a server-reported signing problem. */ _n('The server reported a signing problem for %d media item. Review the affected media and retry signing.', 'The server reported signing problems for %d media items. Review the affected media and retry signing.', input.facts.sign_errors.length, 'encypher-provenance'), input.facts.sign_errors.length), 'status');
        }
        if (!input.identityAvailable) {
            push('identity', 'error', __('The selected signing identity is no longer available. Choose an authorized identity.', 'encypher-provenance'), 'identity');
        }
        const catalogUnavailable = !input.catalogState || input.catalogState.available !== true;
        if (catalogUnavailable && connected !== false) {
            push('catalog', 'warning', __('License details could not be loaded. Saved choices remain in place, but their terms cannot be checked here.', 'encypher-provenance'), 'rights');
        } else if (!catalogUnavailable && input.catalogState.stale === true) {
            push('catalog-stale', 'warning', __('License details may be out of date. Refresh them before relying on the terms shown here.', 'encypher-provenance'), 'rights');
        }

        const overview = input.overview || [];
        const unsupported = overview.filter(function (row) {
            return !row.supported && (row.harmlessLayout !== true || row.strandedDeclaration === true);
        });
        const dormant = overview.filter(function (row) { return row.supported && row.dormant; });
        const unresolved = catalogUnavailable ? [] : overview.filter(function (row) {
            return row.supported && ['unknown', 'mixed', 'unavailable'].indexOf(row.catalog) !== -1;
        });
        if (unsupported.length) {
            const strandedCount = unsupported.filter(function (row) { return row.strandedDeclaration === true; }).length;
            push('unsupported-scopes', 'warning', strandedCount
                ? sprintf(/* translators: %d is the number of blocks with saved settings they can no longer apply. */ _n('%d block keeps a saved Encypher setting it can no longer apply. Move that choice to the article or a supported block.', '%d blocks keep saved Encypher settings they can no longer apply. Move those choices to the article or supported blocks.', strandedCount, 'encypher-provenance'), strandedCount)
                : sprintf(/* translators: %d is the number of blocks without their own Encypher settings. */ _n('%d block does not support its own Encypher settings. Article settings still apply.', '%d blocks do not support their own Encypher settings. Article settings still apply.', unsupported.length, 'encypher-provenance'), unsupported.length), 'select', unsupported[0].clientId, unsupported.map(affectedRow));
        }
        if (dormant.length) {
            push('dormant-scopes', 'warning', sprintf(/* translators: %d is the number of saved text-block licenses excluded by the current policy. */ _n('%d saved text-block license is not active under the current policy. Article rights apply instead.', '%d saved text-block licenses are not active under the current policy. Article rights apply instead.', dormant.length, 'encypher-provenance'), dormant.length), 'select', dormant[0].clientId, dormant.map(affectedRow));
        }
        if (unresolved.length) {
            push('unresolved-rights', 'warning', sprintf(/* translators: %d is the number of items without a resolved license. */ _n('No license could be resolved for %d item. Choose a license for it or set the article license.', 'No license could be resolved for %d items. Choose a license for them or set the article license.', unresolved.length, 'encypher-provenance'), unresolved.length), unresolved[0].clientId ? 'select' : 'rights', unresolved[0].clientId, unresolved.map(affectedRow));
        }

        const mediaGroups = {
            pending: [],
            failed: [],
            source: [],
            unavailable: [],
            other: []
        };
        (input.mediaItems || []).forEach(function (item, index) {
            const affected = {
                label: item.label || sprintf(/* translators: %d is the WordPress media attachment ID. */ __('Media %d', 'encypher-provenance'), index + 1),
                clientId: item.clientId || '',
                stateLabel: mediaStateLabel(item.state)
            };
            if (item.state === 'loading') {
                return;
            }
            if (['queued', 'signing', 'retrying', 'delivery_pending'].indexOf(item.state) !== -1) {
                mediaGroups.pending.push(affected);
            } else if (['changed', 'delivery_failed', 'failed', 'expired', 'abandoned'].indexOf(item.state) !== -1) {
                mediaGroups.failed.push(affected);
            } else if (MEDIA_REFRESHABLE_STATES.indexOf(item.state) !== -1) {
                mediaGroups.unavailable.push(affected);
            } else if (item.state === 'source_untrusted') {
                mediaGroups.source.push(affected);
            } else if (item.ready !== true && ['unscanned', 'scanned_clean'].indexOf(item.state) === -1) {
                mediaGroups.other.push(affected);
            }
        });
        if (mediaGroups.failed.length) {
            const first = mediaGroups.failed[0];
            push('media-failed', 'error', sprintf(/* translators: %1$d is the number of media items needing recovery; %2$s names the first item; %3$s describes its issue. */ _n('%1$d media item needs recovery. First: %2$s, %3$s.', '%1$d media items need recovery. First: %2$s, %3$s.', mediaGroups.failed.length, 'encypher-provenance'), mediaGroups.failed.length, first.label, first.stateLabel), 'select', first.clientId, mediaGroups.failed);
        }
        if (mediaGroups.pending.length) {
            const first = mediaGroups.pending[0];
            push('media-pending', 'warning', sprintf(/* translators: %1$d is the number of media items in progress; %2$s names the first item; %3$s describes its status. */ _n('%1$d media item is still in progress. First: %2$s, %3$s.', '%1$d media items are still in progress. First: %2$s, %3$s.', mediaGroups.pending.length, 'encypher-provenance'), mediaGroups.pending.length, first.label, first.stateLabel), 'select', first.clientId, mediaGroups.pending);
        }
        if (mediaGroups.source.length) {
            const first = mediaGroups.source[0];
            push('media-source', 'warning', sprintf(/* translators: %1$d is the number of unsuccessful original-file checks; %2$s names the first item; %3$s describes its result. */ _n('The original-file check did not pass for %1$d media item. First: %2$s, %3$s. Treat its recorded values as claims.', 'The original-file check did not pass for %1$d media items. First: %2$s, %3$s. Treat their recorded values as claims.', mediaGroups.source.length, 'encypher-provenance'), mediaGroups.source.length, first.label, first.stateLabel), 'select', first.clientId, mediaGroups.source);
        }
        if (mediaGroups.unavailable.length) {
            const first = mediaGroups.unavailable[0];
            push('media-unavailable', 'warning', sprintf(/* translators: %1$d is the number of unchecked media items; %2$s names the first item. */ _n('Encypher could not check %1$d media item. First: %2$s. Select it and check the file again.', 'Encypher could not check %1$d media items. First: %2$s. Select them and check the files again.', mediaGroups.unavailable.length, 'encypher-provenance'), mediaGroups.unavailable.length, first.label), 'select', first.clientId, mediaGroups.unavailable);
        }
        if (mediaGroups.other.length) {
            const first = mediaGroups.other[0];
            push('media-unknown', 'warning', sprintf(/* translators: %1$d is the number of media items with unconfirmed readiness; %2$s names the first item. */ _n('Signing readiness could not be confirmed for %1$d media item. First: %2$s.', 'Signing readiness could not be confirmed for %1$d media items. First: %2$s.', mediaGroups.other.length, 'encypher-provenance'), mediaGroups.other.length, first.label), 'select', first.clientId, mediaGroups.other);
        }

        // The credit reminder points at the license catalog, which a site
        // that is not connected cannot load.
        if (connected !== false) {
            push('credit-reminder', 'info', __("We cannot automatically check this license's credit requirements. Check the license terms or ask your source. This reminder does not stop publication.", 'encypher-provenance'), 'rights');
        }
        return findings;
    }

    window.EncypherEditorUX.articleRightsOverview = articleRightsOverview;
    window.EncypherEditorUX.readinessFindings = readinessFindings;
    window.EncypherEditorUX.mediaStateSummary = mediaStateSummary;
    window.EncypherEditorUX.statusResponseIsCurrent = statusResponseIsCurrent;

    function parseBlocks(content) {
        if (typeof content !== 'string' || !wp.blocks || typeof wp.blocks.parse !== 'function') return [];
        try { return wp.blocks.parse(content) || []; } catch (error) { return []; }
    }

    /**
     * Coverage of the selected block by the latest signed article. A signed
     * record inside the original media file is separate evidence reported by
     * the media source hint; it never replaces this coverage answer.
     */
    function blockState(input) {
        const selected = input.selectedBlock;
        if (!selected) return null;
        if (BLOCK_TYPES.indexOf(selected.name) === -1) return 'unknown';
        const documentStatus = {
            c2pa_protected: 'signed',
            c2pa_verified: 'verified',
            modified: 'edited'
        }[input.documentStatus] || input.documentStatus;
        if (documentStatus === 'not_signed') return 'unsigned';
        if (['signed', 'verified', 'edited'].indexOf(documentStatus) === -1) return 'unknown';
        const oldBlock = savedBlock(selected, input.currentBlocks || [], input.savedBlocks || []);
        const currentText = serializedBlock(selected);
        const oldText = serializedBlock(oldBlock);
        if (!oldBlock || !currentText || !oldText) return 'unknown';
        return currentText === oldText ? 'covered' : 'edited';
    }

    window.EncypherBlockProvenance = { resolve: blockState, supportedTypes: BLOCK_TYPES.slice() };

    function stateMarkKey(presentation) {
        const state = presentation && presentation[0];
        if (state === 'signed' || state === 'verified') return 'success';
        if (state === 'pending') return 'pending';
        if (state === 'error') return 'error';
        return 'unknown';
    }

    function logo(variant, loading, presentation) {
        const config = window.EncypherProvenanceConfig || {};
        const stateMarks = config.stateMarkUrls || {};
        const src = loading
            ? config.loaderUrl
            : (presentation ? stateMarks[stateMarkKey(presentation)] : config.markUrl);
        if (!src) return null;
        return wp.element.createElement('img', { className: 'encypher-logo encypher-logo--' + variant, src: src, alt: '', 'aria-hidden': 'true' });
    }

    function openSidebar(section) {
        const requested = section || 'outcome';
        if (['article', 'metadata', 'identity', 'rights'].indexOf(requested) !== -1 && wp.data.dispatch) {
            const blockDispatcher = wp.data.dispatch('core/block-editor');
            if (blockDispatcher && typeof blockDispatcher.clearSelectedBlock === 'function') {
                blockDispatcher.clearSelectedBlock();
            }
        }
        const dispatcher = wp.data.dispatch ? wp.data.dispatch('core/edit-post') : null;
        if (dispatcher && typeof dispatcher.openGeneralSidebar === 'function') dispatcher.openGeneralSidebar(SIDEBAR_SELECTOR);
        window.setTimeout(function () {
            const targetSection = requested === 'article' ? 'scope' : requested;
            const target = document.getElementById('encypher-sidebar-' + targetSection);
            if (!target) return;
            let ancestor = target;
            while (ancestor) {
                if (ancestor.tagName && ancestor.tagName.toLowerCase() === 'details') ancestor.open = true;
                ancestor = ancestor.parentElement;
            }
            if (target.tagName && target.tagName.toLowerCase() === 'details') target.open = true;
            if (typeof target.scrollIntoView === 'function') {
                target.scrollIntoView({ block: 'start', behavior: 'smooth' });
            }
            const focusTarget = target.querySelector
                ? target.querySelector('select, input, textarea, button, summary, a[href], [tabindex]:not([tabindex="-1"])')
                : null;
            if (focusTarget && typeof focusTarget.focus === 'function') {
                focusTarget.focus({ preventScroll: true });
            } else if (typeof target.focus === 'function') {
                target.focus({ preventScroll: true });
            }
        }, 0);
    }

    window.EncypherEditorSidebar = { open: openSidebar, selector: SIDEBAR_SELECTOR };

    const HeaderChip = function (props) {
        const [mount, setMount] = useState(null);
        useEffect(function () {
            const mobileMedia = typeof window.matchMedia === 'function'
                ? window.matchMedia('(max-width: 600px)')
                : null;
            const findMount = function () {
                const target = document.querySelector('.editor-header__settings') || document.querySelector('.edit-post-header__settings') || document.querySelector('.edit-post-header__toolbar');
                if (!target) return;
                const header = document.querySelector('.editor-header') || document.querySelector('.edit-post-header');
                const mobileHost = mobileMedia && mobileMedia.matches && header && header.parentNode
                    && typeof header.parentNode.insertBefore === 'function'
                    ? header.parentNode
                    : null;
                let root = document.getElementById('encypher-header-chip-root');
                if (!root) {
                    root = document.createElement('div');
                    root.id = 'encypher-header-chip-root';
                }
                root.className = 'encypher-header-chip-root' + (mobileHost ? ' encypher-header-chip-root--mobile' : '');
                if (mobileHost) {
                    if (root.parentNode !== mobileHost || header.nextSibling !== root) {
                        mobileHost.insertBefore(root, header.nextSibling);
                    }
                } else if (root.parentNode !== target || target.firstChild !== root) {
                    target.insertBefore(root, target.firstChild);
                }
                setMount(root);
            };
            findMount();
            const observer = typeof MutationObserver === 'function' ? new MutationObserver(findMount) : null;
            if (observer) observer.observe(document.body, { childList: true, subtree: true });
            if (mobileMedia) {
                if (typeof mobileMedia.addEventListener === 'function') mobileMedia.addEventListener('change', findMount);
                else if (typeof mobileMedia.addListener === 'function') mobileMedia.addListener(findMount);
            }
            return function () {
                if (observer) observer.disconnect();
                if (mobileMedia) {
                    if (typeof mobileMedia.removeEventListener === 'function') mobileMedia.removeEventListener('change', findMount);
                    else if (typeof mobileMedia.removeListener === 'function') mobileMedia.removeListener(findMount);
                }
                const root = document.getElementById('encypher-header-chip-root');
                if (root && root.parentNode && typeof root.parentNode.removeChild === 'function') root.parentNode.removeChild(root);
            };
        }, []);
        if (!mount) return null;
        const copy = props.failed
            ? ['unknown', __('Encypher status unavailable', 'encypher-provenance'), '']
            : (props.loading
                ? ['signing', __('Checking Encypher...', 'encypher-provenance'), '']
                : statusPresentation(props.facts, props.isPublished));
        const modifier = {
            verified: 'signed',
            signed: 'signed',
            error: 'error',
            signing: 'progress',
            unknown: 'unknown'
        }[copy[0]] || 'pending';
        const iconLoading = !props.failed && (
            props.loading
            || props.checking
            || copy[0] === 'signing'
            || (props.facts.assurance_state === 'live_unverified' && !liveCheckStoppedUnanswered(props.facts))
        );
        return createPortal(wp.element.createElement('button', {
            type: 'button',
            className: 'encypher-header-chip encypher-header-chip--' + modifier,
            onClick: props.onOpen,
            title: __('Open Encypher article status', 'encypher-provenance'),
            'aria-label': sprintf(/* translators: %s describes the article signing status. */ __('Open Encypher article status: %s', 'encypher-provenance'), copy[1]),
            'data-encypher-provenance-state': props.facts.provenance_state,
            'data-encypher-assurance-state': props.facts.assurance_state,
            'data-encypher-display-state': props.facts.display_state,
            'data-encypher-publish-phase': publishPhase(props.facts)
        }, logo('header', iconLoading, copy), wp.element.createElement('span', { className: 'encypher-header-chip__label', role: 'status', 'aria-live': 'polite' }, copy[1])), mount);
    };

    function useMediaSnapshot(currentBlocks) {
        // Base media facts from the attachment entities. This mapping is keyed
        // by attachment ID and never depends on the current block selection.
        const mediaSnapshotCache = useRef(null);
        const mediaSnapshot = useSelect(function (select) {
            const core = select('core');
            const owners = {};
            const ids = [];
            const walk = function (blocks, parentPath) {
                (blocks || []).forEach(function (block, index) {
                    const path = (parentPath || []).concat(index);
                    directAttachmentIds(block).forEach(function (id) {
                        if (ids.indexOf(id) === -1) {
                            ids.push(id);
                            owners[id] = {
                                clientId: String(block.clientId || ''),
                                name: String(block.name || ''),
                                path: path.map(function (part) { return part + 1; }).join('.')
                            };
                        }
                    });
                    walk(block.innerBlocks || [], path);
                });
            };
            walk(currentBlocks, []);
            const entities = ids.map(function (id) {
                return core && typeof core.getEntityRecord === 'function'
                    ? core.getEntityRecord('postType', 'attachment', id)
                    : null;
            });
            const cached = mediaSnapshotCache.current;
            if (cached && cached.blocks === currentBlocks
                && entities.length === cached.entities.length
                && entities.every(function (record, index) { return record === cached.entities[index]; })) {
                return cached.snapshot;
            }
            const mediaHints = window.EncypherMediaHints;
            const records = {};
            const items = ids.map(function (id, index) {
                const record = entities[index];
                const status = record && record.encypher_status && typeof record.encypher_status === 'object'
                    ? record.encypher_status
                    : null;
                const owner = owners[id] || {};
                const titleRecord = record && record.title && typeof record.title === 'object' ? record.title : {};
                const rawTitle = String(titleRecord.raw || '').trim();
                const renderedTitle = String(titleRecord.rendered || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
                const fallbackLabel = owner.name
                    ? sprintf(/* translators: %1$s is the item label; %2$s is its position in the article. */ __('%1$s %2$s', 'encypher-provenance'), blockTypeLabel(owner.name), owner.path || index + 1)
                    : sprintf(/* translators: %d is the WordPress media attachment ID. */ __('Media %d', 'encypher-provenance'), index + 1);
                const item = {
                    attachmentId: id,
                    clientId: owner.clientId || '',
                    label: rawTitle || renderedTitle || fallbackLabel,
                    record: record,
                    ready: Boolean(status && status.eligible === true),
                    status: status,
                    state: window.EncypherEditorReview
                        ? window.EncypherEditorReview.canonicalMediaState(record, status)
                        : 'loading',
                    intake: window.EncypherEditorReview
                        ? window.EncypherEditorReview.sourceIntake(record, status, mediaHints)
                        : { state: 'loading', rows: [], suggestions: {}, warnings: [], instanceId: '', licenseTerms: '' }
                };
                records[id] = item;
                return item;
            });
            const snapshot = { items: items, byId: records };
            mediaSnapshotCache.current = { blocks: currentBlocks, entities: entities, snapshot: snapshot };
            return snapshot;
        }, [currentBlocks]);
        return mediaSnapshot;
    }

    const ComparisonReview = function (props) {
            const { authoringComparison, mediaById, selectOverviewBlock } = props;
            const toggle = function (event) {
                props.onToggle(!!(event && event.currentTarget && event.currentTarget.open));
            };
            // A collapsed review computes nothing; opening it runs the comparison.
            if (authoringComparison.deferred) {
                return wp.element.createElement('details', { className: 'encypher-generation-comparison', onToggle: toggle },
                    wp.element.createElement('summary', null, __('Changes since last signing', 'encypher-provenance')),
                    wp.element.createElement('div', { className: 'encypher-generation-comparison__body' },
                        wp.element.createElement('p', { className: 'description' },
                            __('Open to compare the current article with the local copy saved for the last signing.', 'encypher-provenance'))));
            }
            if (!authoringComparison.available) {
                const noReference = authoringComparison.reason === 'no_committed_reference';
                return wp.element.createElement('details', { className: 'encypher-generation-comparison' },
                    wp.element.createElement('summary', null, noReference
                        ? __('Changes: available after first signing', 'encypher-provenance')
                        : __('Changes since last signing: check unavailable', 'encypher-provenance')),
                    wp.element.createElement('div', { className: 'encypher-generation-comparison__body' },
                        wp.element.createElement('p', { className: 'description' }, noReference
                            ? __('Comparison available after the next successful signing.', 'encypher-provenance')
                            : __('The saved comparison could not be loaded, so changes cannot be counted.', 'encypher-provenance')),
                        !noReference ? wp.element.createElement('details', { className: 'encypher-technical-details' },
                            wp.element.createElement('summary', null, __('Technical details', 'encypher-provenance')),
                            wp.element.createElement('p', null, sprintf(/* translators: %s is the status of the comparison with the signed version. */ __('Comparison status: %s', 'encypher-provenance'), authoringComparison.reason || 'unknown'))) : null));
            }
            const reference = authoringComparison.reference;
            const blockLabels = {
                added: __('Added', 'encypher-provenance'),
                removed: __('Removed', 'encypher-provenance'),
                modified: __('Changed', 'encypher-provenance'),
                ambiguous: __('Could not compare', 'encypher-provenance'),
                missing_ids: __('Some blocks could not be matched', 'encypher-provenance')
            };
            const documentLabels = {
                title: __('Article title changed', 'encypher-provenance'),
                excerpt: __('Excerpt changed', 'encypher-provenance'),
                author_name: __('WordPress author changed', 'encypher-provenance'),
                content: __('Article body changed', 'encypher-provenance')
            };
            const metaLabels = {
                _encypher_rights: __('Article license changed', 'encypher-provenance'),
                _encypher_editorial_metadata: __('Article details changed', 'encypher-provenance'),
                _encypher_credit_line: __('Article credit changed', 'encypher-provenance'),
                _encypher_source: __('Article source changed', 'encypher-provenance'),
                _encypher_digital_source_type: __('Source / AI declaration changed', 'encypher-provenance'),
                _encypher_identity_profile_id: __('Signing identity changed', 'encypher-provenance')
            };
            const changes = [];
            const technicalChanges = [];
            authoringComparison.documentChanges.forEach(function (change) {
                if (change.key === 'content' && authoringComparison.blockChanges.length) return;
                changes.push({ key: 'document-' + change.key, label: documentLabels[change.key] || __('Article information changed', 'encypher-provenance') });
            });
            authoringComparison.declarationChanges.forEach(function (change) {
                changes.push({ key: 'meta-' + change.key, label: metaLabels[change.key] || __('Encypher article information changed', 'encypher-provenance') });
            });
            authoringComparison.blockChanges.forEach(function (change, index) {
                const block = change.current || change.reference || {};
                const path = Array.isArray(block.path) ? block.path.map(function (part) { return part + 1; }).join('.') : '';
                const readableBlock = block.name
                    ? (path ? sprintf(/* translators: %1$s is the item label; %2$s is its position in the article. */ __('%1$s %2$s', 'encypher-provenance'), blockTypeLabel(block.name), path) : blockTypeLabel(block.name))
                    : __('blocks with missing identifiers', 'encypher-provenance');
                changes.push({
                    key: 'block-' + index,
                    label: sprintf(__('%1$s: %2$s', 'encypher-provenance'), blockLabels[change.kind] || __('Changed', 'encypher-provenance'), readableBlock),
                    clientId: change.current && change.current.clientId || ''
                });
                if (change.id) technicalChanges.push(sprintf(/* translators: %s is the block identifier. */ __('Block ID: %s', 'encypher-provenance'), change.id));
            });
            authoringComparison.assetChanges.forEach(function (change, index) {
                const mediaItem = mediaById[change.attachment_id];
                const readableMedia = mediaItem && mediaItem.label
                    ? mediaItem.label
                    : sprintf(/* translators: %d is the WordPress media attachment ID. */ __('Media %d', 'encypher-provenance'), index + 1);
                const action = {
                    added: __('Added', 'encypher-provenance'),
                    removed: __('Removed', 'encypher-provenance'),
                    modified: __('Changed', 'encypher-provenance'),
                    ambiguous: __('Could not compare', 'encypher-provenance')
                }[change.kind] || __('Changed', 'encypher-provenance');
                changes.push({ key: 'asset-' + index, label: sprintf(__('%1$s: %2$s', 'encypher-provenance'), action, readableMedia) });
                technicalChanges.push(sprintf(/* translators: %s is the media attachment identifier. */ __('Media ID: %s', 'encypher-provenance'), change.attachment_id));
            });
            const profile = authoringComparison.profile || {};
            let profileRelationship = __('The license-version comparison is unavailable.', 'encypher-provenance');
            if (profile.comparable && profile.unchanged) profileRelationship = __('The current and last-applied license versions match.', 'encypher-provenance');
            if (profile.comparable && profile.changed) profileRelationship = __('The license version has changed since the last signing.', 'encypher-provenance');
            const technicalReference = [
                sprintf(/* translators: %s is the signed version identifier. */ __('Signed version ID: %s', 'encypher-provenance'), reference.generation),
                sprintf(/* translators: %s is the signed record instance identifier. */ __('Record instance ID: %s', 'encypher-provenance'), reference.instance_id),
                sprintf(/* translators: %s is the date and time the version was saved. */ __('Saved at: %s', 'encypher-provenance'), reference.signed_at)
            ];
            if (profile.current && profile.current.profile_version_id) {
                technicalReference.push(sprintf(/* translators: %s is the currently selected profile version identifier. */ __('Current profile version ID: %s', 'encypher-provenance'), profile.current.profile_version_id));
            }
            if (profile.applied && profile.applied.profile_version_id) {
                technicalReference.push(sprintf(/* translators: %s is the profile version identifier applied to the signed record. */ __('Applied profile version ID: %s', 'encypher-provenance'), profile.applied.profile_version_id));
            }
            Array.prototype.push.apply(technicalReference, technicalChanges);
            return wp.element.createElement('details', { className: 'encypher-generation-comparison', onToggle: toggle },
                wp.element.createElement('summary', null, changes.length
                    ? sprintf(/* translators: %d is the number of changes since the last signing. */ _n('Changes since last signing: %d change', 'Changes since last signing: %d changes', changes.length, 'encypher-provenance'), changes.length)
                    : __('Changes since last signing: no changes found', 'encypher-provenance')),
                wp.element.createElement('div', { className: 'encypher-generation-comparison__body' },
                    wp.element.createElement('p', { className: 'description' },
                        __('Compared with the local copy saved for the last signing, not the signed file itself.', 'encypher-provenance')),
                    changes.length
                        ? wp.element.createElement('ul', { className: 'encypher-generation-comparison__changes' }, changes.map(function (change) {
                            return wp.element.createElement('li', { key: change.key },
                                wp.element.createElement('span', null, change.label),
                                change.clientId ? wp.element.createElement(Button, {
                                    variant: 'secondary',
                                    isSmall: true,
                                    onClick: function () { selectOverviewBlock(change.clientId); }
                                }, __('Edit this block', 'encypher-provenance')) : null);
                        }))
                        : wp.element.createElement('p', null, __('The current article matches that saved local copy.', 'encypher-provenance')),
                    wp.element.createElement('p', { className: 'description' }, profileRelationship),
                    wp.element.createElement('details', { className: 'encypher-technical-details' },
                        wp.element.createElement('summary', null, __('Technical details', 'encypher-provenance')),
                        wp.element.createElement('ul', { className: 'encypher-technical-list' }, technicalReference.map(function (row, index) {
                            return wp.element.createElement('li', { key: index }, row);
                        })))));
        };
    const RegistryAndChain = function (props) {
            const facts = props.facts;
            const receipt = facts.receipt || {};
            const registry = facts.registry || {};
            const rows = chainRows(facts.chain);
            const receiptVersion = Number(receipt.version || 0);
            const hasReceipt = Number.isFinite(receiptVersion) && receiptVersion > 0;
            const receiptUrl = hasReceipt ? safeHttpUrl(receipt.url) : '';
            const registryUrl = safeHttpUrl(registry.dashboard_url);
            const receiptStatus = hasReceipt
                ? (receipt.integrity || receipt.availability || (receiptUrl ? 'recorded' : ''))
                : '';
            const deliveryState = String(registry.delivery_state || '');
            const emptyUnsignedState = facts.provenance_state === 'not_signed'
                && ['not_queued', 'not queued', 'pending'].indexOf(deliveryState) !== -1;
            const hasRegistryState = Boolean(deliveryState && !emptyUnsignedState);
            const hasEvidence = Boolean(hasReceipt || hasRegistryState || rows.length);
            const registryLink = hasEvidence ? registryUrl : '';
            if (!hasEvidence) return null;
            return wp.element.createElement('section', { className: 'encypher-registry-chain' },
                wp.element.createElement('h4', null, __('Publication receipt and edit history', 'encypher-provenance')),
                receiptStatus || hasRegistryState
                    ? wp.element.createElement('dl', { className: 'encypher-fact-list' },
                        receiptStatus
                            ? wp.element.createElement('div', { className: 'encypher-fact-list__row' },
                                wp.element.createElement('dt', null, __('Publication receipt', 'encypher-provenance')),
                                wp.element.createElement('dd', { 'data-encypher-receipt-state': receiptStatus }, receiptStateLabel(receiptStatus)))
                            : null,
                        hasRegistryState
                            ? wp.element.createElement('div', { className: 'encypher-fact-list__row' },
                                wp.element.createElement('dt', null, __('Registry delivery', 'encypher-provenance')),
                                wp.element.createElement('dd', { 'data-encypher-registry-state': deliveryState }, registryStateLabel(deliveryState)))
                            : null)
                    : null,
                receiptUrl ? wp.element.createElement('a', { className: 'encypher-receipt-link', href: receiptUrl, target: '_blank', rel: 'noopener noreferrer' }, __('View publication receipt', 'encypher-provenance')) : null,
                registryLink ? wp.element.createElement('a', { className: 'encypher-registry-dashboard-link', href: registryLink, target: '_blank', rel: 'noopener noreferrer' }, __('Open registry record', 'encypher-provenance')) : null,
                rows.length ? wp.element.createElement('ol', { className: 'encypher-publication-chain', 'data-encypher-chain-length': rows.length }, rows.map(function (row) {
                    return wp.element.createElement('li', { key: row.key, 'data-encypher-generation': row.generation, 'data-encypher-chain-event': row.event }, wp.element.createElement('strong', null, row.action), row.detail ? wp.element.createElement('span', null, row.detail) : null);
                })) : null);
        };
        const metadataSummary = function (metadata) {
            const rows = ARTICLE_FIELD_CONTROLS.map(function (field) {
                const value = fieldText(field.key, metadata[field.key]);
                return value ? wp.element.createElement('div', { key: field.key },
                    wp.element.createElement('dt', null, field.label),
                    wp.element.createElement('dd', null, value)) : null;
            });
            return wp.element.createElement('dl', { className: 'encypher-effective-metadata' }, rows);
        };
        const readerDisplayControls = function (policy, save, scope) {
            const articleScope = scope === 'article';
            return wp.element.createElement('details', { className: 'encypher-reader-display' },
                wp.element.createElement('summary', null, articleScope
                    ? __('Article reader summary', 'encypher-provenance')
                    : __('Section reader summary', 'encypher-provenance')),
                wp.element.createElement('p', { className: 'description' }, articleScope
                    ? __('Choose which signed article fields appear first for readers. This controls summary emphasis, not privacy. Fields omitted from the summary remain publicly inspectable in Technical details.', 'encypher-provenance')
                    : __('Choose which signed section fields appear first for readers. This controls summary emphasis, not privacy. Fields omitted from the summary remain publicly inspectable in Technical details.', 'encypher-provenance')),
                READER_FIELDS.map(function (field) {
                    return wp.element.createElement(ToggleControl, {
                        key: field,
                        label: READER_FIELD_LABELS[field] || field,
                        checked: policy.fields.indexOf(field) !== -1,
                        onChange: function (checked) {
                            const fields = checked
                                ? uniqueAllowed(policy.fields.concat(field), READER_FIELDS)
                                : policy.fields.filter(function (item) { return item !== field; });
                            save({ schema_version: 1, fields: fields });
                        }
                    });
                }));
        };

        const renderRows = function (rows, className) {
            if (!rows || !rows.length) return null;
            return wp.element.createElement('dl', { className: className || 'encypher-rights-preview' },
                rows.map(function (row) {
                    return wp.element.createElement('div', { key: row.label },
                        wp.element.createElement('dt', null, row.label),
                        wp.element.createElement('dd', null, row.url
                            ? wp.element.createElement('a', { href: row.url, target: '_blank', rel: 'noopener noreferrer' }, row.value)
                            : row.value));
                }));
        };

    /** The edited post, the selected block and the block tree, from the editor stores. */
    function useEditorDocument() {
        const editor = useSelect(function (select) {
            const store = select('core/editor');
            const core = select('core');
            const authorId = Number(store.getEditedPostAttribute('author') || 0);
            const author = core && typeof core.getEntityRecord === 'function'
                ? core.getEntityRecord('root', 'user', authorId)
                : null;
            const title = store.getEditedPostAttribute('title');
            const excerpt = store.getEditedPostAttribute('excerpt');
            return {
                postId: store.getCurrentPostId(),
                status: store.getEditedPostAttribute('status'),
                meta: store.getEditedPostAttribute('meta') || {},
                savedMeta: typeof store.getCurrentPostAttribute === 'function'
                    ? (store.getCurrentPostAttribute('meta') || {})
                    : null,
                title: String(title && title.raw !== undefined ? title.raw : (title || '')),
                excerpt: String(excerpt && excerpt.raw !== undefined ? excerpt.raw : (excerpt || '')),
                authorId: authorId,
                authorName: String(author && author.name || ''),
                isSaving: store.isSavingPost(),
                isAutosaving: typeof store.isAutosavingPost === 'function' ? store.isAutosavingPost() : false,
                saveSucceeded: typeof store.didPostSaveRequestSucceed === 'function' ? store.didPostSaveRequestSucceed() : true,
                saveFailed: typeof store.didPostSaveRequestFail === 'function' ? store.didPostSaveRequestFail() : false
            };
        }, []);
        const selectedBlock = useSelect(function (select) {
            const store = select('core/block-editor');
            return store && typeof store.getSelectedBlock === 'function' ? store.getSelectedBlock() : null;
        }, []);
        const currentBlocks = useSelect(function (select) {
            const store = select('core/block-editor');
            return store && typeof store.getBlocks === 'function' ? store.getBlocks() : [];
        }, []);
        return { editor: editor, selectedBlock: selectedBlock, currentBlocks: currentBlocks };
    }

    /** Notice actions, with no-op fallbacks when the notices store is absent. */
    function editorNotices(dispatcher) {
        const notices = dispatcher || {};
        return {
            info: notices.createInfoNotice || function () {},
            success: notices.createSuccessNotice || function () {},
            errorNotice: notices.createErrorNotice || function () {},
            removeNotice: notices.removeNotice || function () {}
        };
    }

    /**
     * Media facts for the article. The attachment entities are the base; a
     * status observed for the selected media through the shared status
     * runtime replaces its entity status until that entity is refreshed.
     */
    function useMediaObservations(mediaSnapshot, selectedMediaId) {
        const [mediaObservations, setMediaObservations] = useState({});
        // Retain live observations across selection changes, but not over a
        // subsequently refreshed attachment entity.
        const mediaEntitiesRef = useRef(mediaSnapshot.byId);
        mediaEntitiesRef.current = mediaSnapshot.byId;
        const recordObservation = function (id, status) {
            if (!id || !status || typeof status !== 'object') return;
            const entity = mediaEntitiesRef.current[id];
            const entityStatus = entity ? entity.status : null;
            setMediaObservations(function (previous) {
                const existing = previous[id];
                if (existing && existing.status === status && existing.entityStatus === entityStatus) return previous;
                const next = Object.assign({}, previous);
                next[id] = { status: status, entityStatus: entityStatus };
                return next;
            });
        };
        const observedStatus = function (id) {
            const observation = id ? mediaObservations[id] : null;
            const entity = id ? mediaSnapshot.byId[id] : null;
            if (observation && entity && observation.entityStatus !== entity.status) return null;
            return observation && observation.status && typeof observation.status === 'object'
                ? observation.status
                : null;
        };
        const mediaItems = useMemo(function () {
            return (mediaSnapshot.items || []).map(function (item) {
                const status = observedStatus(item.attachmentId);
                if (!status || status === item.status) return item;
                return Object.assign({}, item, {
                    status: status,
                    ready: status.eligible === true,
                    state: window.EncypherEditorReview
                        ? window.EncypherEditorReview.canonicalMediaState(item.record, status)
                        : item.state,
                    intake: window.EncypherEditorReview
                        ? window.EncypherEditorReview.sourceIntake(item.record, status, window.EncypherMediaHints)
                        : item.intake
                });
            });
        }, [mediaSnapshot, mediaObservations]);
        const mediaById = useMemo(function () {
            const byId = {};
            mediaItems.forEach(function (item) { byId[item.attachmentId] = item; });
            return byId;
        }, [mediaItems]);
        // The media identities compared with the last signed version.
        const mediaReference = useMemo(function () {
            return mediaItems.map(function (item) {
                const status = item.status || {};
                const source = status.source && typeof status.source === 'object' ? status.source : {};
                const meta = item.record && item.record.meta ? item.record.meta : {};
                const parsedRights = rightsRecord(meta._encypher_rights);
                return {
                    attachment_id: item.attachmentId,
                    instance_id: String(status.instance_id || ''),
                    source_instance_id: String(source.instance_id || ''),
                    source_hash: String(status.source_hash || ''),
                    state: String(item.state || ''),
                    rights: parsedRights ? parsedRights.raw : null
                };
            });
        }, [mediaItems]);
        const selectedMediaItem = selectedMediaId ? mediaById[selectedMediaId] || null : null;
        const selectedMediaRecord = selectedMediaItem ? selectedMediaItem.record : null;
        useEffect(function () {
            const signingStatus = window.EncypherMediaSigningStatus;
            if (!selectedMediaId || !signingStatus || typeof signingStatus.subscribe !== 'function') {
                return undefined;
            }
            // Seed the shared runtime with the freshest status this editor has
            // already observed, falling back to the attachment entity.
            const initialStatus = observedStatus(selectedMediaId)
                || (selectedMediaRecord && selectedMediaRecord.encypher_status
                    ? selectedMediaRecord.encypher_status
                    : null);
            let subscribing = true;
            const unsubscribe = signingStatus.subscribe(selectedMediaId, initialStatus, function (nextStatus) {
                // A synchronous replay may predate the current entity. The
                // subscription also fetches current status; only that fresh
                // notification may replace the editor's existing observation.
                if (!subscribing) recordObservation(selectedMediaId, nextStatus);
            });
            subscribing = false;
            return typeof unsubscribe === 'function' ? unsubscribe : undefined;
        }, [selectedMediaId]);
        return {
            mediaItems: mediaItems,
            mediaById: mediaById,
            mediaReference: mediaReference,
            selectedMediaItem: selectedMediaItem
        };
    }

    /** The license catalog and the organization default rights, loaded for each post. */
    function useCatalog(postId) {
        const catalogApi = window.EncypherLicenseCatalog;
        const [catalogState, setCatalogState] = useState(catalogApi && catalogApi.state ? catalogApi.state() : null);
        const [organizationDefaults, setOrganizationDefaults] = useState(catalogApi && catalogApi.organizationDefaultsState ? catalogApi.organizationDefaultsState() : null);
        const [catalogRefreshing, setCatalogRefreshing] = useState(false);
        useEffect(function () {
            if (catalogApi && typeof catalogApi.load === 'function') {
                catalogApi.load().then(setCatalogState).catch(function () {});
            }
            if (catalogApi && typeof catalogApi.loadOrganizationDefaults === 'function') {
                catalogApi.loadOrganizationDefaults().then(setOrganizationDefaults).catch(function () {});
            }
        }, [postId]);
        const refreshCatalog = function () {
            if (!catalogApi || typeof catalogApi.load !== 'function' || catalogRefreshing) return;
            setCatalogRefreshing(true);
            const requests = [catalogApi.load(true).then(setCatalogState)];
            if (typeof catalogApi.loadOrganizationDefaults === 'function') {
                requests.push(catalogApi.loadOrganizationDefaults(true).then(setOrganizationDefaults));
            }
            Promise.all(requests).then(function () {
                setCatalogRefreshing(false);
            }).catch(function () {
                setCatalogState(typeof catalogApi.state === 'function' ? catalogApi.state() : null);
                setOrganizationDefaults(typeof catalogApi.organizationDefaultsState === 'function'
                    ? catalogApi.organizationDefaultsState()
                    : null);
                setCatalogRefreshing(false);
            });
        };
        return {
            catalogApi: catalogApi,
            catalogState: catalogState,
            organizationDefaults: organizationDefaults,
            catalogRefreshing: catalogRefreshing,
            refreshCatalog: refreshCatalog
        };
    }

    /** The article license choice, kept in step with the edited rights meta. */
    function useArticleRightsChoice(rawRights, editPost) {
        const [rightsTemplate, setRightsTemplate] = useState('');
        const [rightsCustom, setRightsCustom] = useState({});
        useEffect(function () {
            const value = rawRights || '';
            if (!value) { setRightsTemplate(''); setRightsCustom({}); return; }
            try {
                const parsed = typeof value === 'string' ? JSON.parse(value) : value;
                setRightsTemplate(parsed.template || '');
                setRightsCustom(parsed.custom || {});
            } catch (error) { setRightsTemplate(''); setRightsCustom({}); }
        }, [rawRights]);
        const selectArticleLicense = function (value) {
            const nextCustom = value === 'custom' ? rightsCustom : {};
            setRightsTemplate(value || '');
            setRightsCustom(nextCustom);
            editPost({ meta: { _encypher_rights: JSON.stringify(value ? {
                template: value,
                custom: value === 'custom' ? nextCustom : undefined
            } : {}) } });
        };
        return { rightsTemplate: rightsTemplate, selectArticleLicense: selectArticleLicense };
    }

    /**
     * The authoritative status projection for the open post: one bounded
     * read at a time, polling while work is moving, announcements of settled
     * outcomes, and the status read after each save.
     */
    function useStatusSync(input) {
        const editor = input.editor;
        const selectedMediaId = input.selectedMediaId;
        const editorUi = input.editorUi;
        const { info, success, errorNotice, removeNotice } = input.notices;
        const postId = editor.postId;
        const [facts, setFacts] = useState(normalizeStatus({}));
        const [loading, setLoading] = useState(true);
        const [statusLoadFailed, setStatusLoadFailed] = useState(false);
        const [operationFailure, setOperationFailure] = useState(null);
        const pollRef = useRef(null);
        const pollingRef = useRef(false);
        const statusInFlightRef = useRef(null);
        const wasSavingRef = useRef(false);
        const saveAutosaveRef = useRef(false);
        const savePublishRef = useRef(false);
        const announcedRef = useRef('');
        const statusRequestRef = useRef(0);
        const currentPostRef = useRef('');
        const factsRevisionRef = useRef(0);

        currentPostRef.current = String(postId || '');
        let fetchStatus;
        const clearPollTimer = function () {
            clearTimeout(pollRef.current);
            pollRef.current = null;
        };
        const stopPolling = function () {
            pollingRef.current = false;
            clearPollTimer();
        };
        const invalidateStatusRequest = function () {
            statusRequestRef.current += 1;
            const active = statusInFlightRef.current;
            statusInFlightRef.current = null;
            if (!active) return;
            clearTimeout(active.timeoutId);
            if (typeof active.cancel === 'function') active.cancel();
        };
        // One key per announced situation. A hold that is only waiting for
        // signing to be turned back on reads differently from one in progress.
        const announcementKey = function (next) {
            const nextPhase = publishPhase(next);
            return nextPhase === 'held' && signingPausedIdle(next) ? 'held:paused' : nextPhase;
        };
        const announceHeldUpdate = function (next) {
            if (!next.held || !next.was_public) return;
            if (failureCode(next.failure) === 'publication_update_unrecorded') {
                info(safeFailureCopy(next.failure, ''), { id: OUTCOME_NOTICE_ID, isDismissible: false });
                return;
            }
            const waitingForConnection = next.publish_facts && next.publish_facts.waiting_for_connection === true;
            let copy = __('Update waiting for signing. The earlier signed version remains public.', 'encypher-provenance');
            if (waitingForConnection) {
                copy = __('Update waiting for this site to be connected. The earlier signed version remains public.', 'encypher-provenance');
            } else if (signingPausedIdle(next)) {
                copy = __('Update waiting for signing to resume. The earlier signed version remains public.', 'encypher-provenance');
            }
            info(copy, { id: OUTCOME_NOTICE_ID, isDismissible: false });
        };
        const announce = function (next) {
            if (shouldPoll(next)) return;
            // The snackbar speaks only of work that is still moving.
            removeNotice(SIGNING_NOTICE_ID);
            const key = announcementKey(next);
            if (announcedRef.current === key) return;
            announcedRef.current = key;
            removeNotice(OUTCOME_NOTICE_ID);
            const options = { id: OUTCOME_NOTICE_ID, isDismissible: false };
            if (key === 'signed_live') {
                success(__('Signed and public. Encypher checked the public article.', 'encypher-provenance'), options);
            }
            if (next.assurance_state === 'cancelled') {
                info(__('Publication cancelled. That version will not be released.', 'encypher-provenance'), options);
            }
            announceHeldUpdate(next);
        };
        const scheduleNextPoll = function () {
            if (!pollingRef.current || pollRef.current !== null || statusInFlightRef.current) return;
            const scheduledPost = currentPostRef.current;
            pollRef.current = setTimeout(function () {
                pollRef.current = null;
                if (pollingRef.current && scheduledPost === currentPostRef.current) fetchStatus(true);
            }, POLL_INTERVAL);
        };
        const startPolling = function (next) {
            // A job waiting for the site to be connected is not queued
            // signing, so it is not announced as such.
            const waitingForConnection = !!(next.publish_facts && next.publish_facts.waiting_for_connection === true);
            // A signing notice needs an authoritative job. A save or a Retry
            // click proves nothing: the pause may refuse the job, or the post
            // may never have had one. Under a pause only an already-admitted
            // running job is moving; a queued one waits for the resume.
            const nextJob = next.signing_job && typeof next.signing_job === 'object' ? next.signing_job : {};
            const paused = signingPaused(next);
            const running = nextJob.state === 'signing';
            const signingMoving = failureCode(next.failure) !== 'publication_update_unrecorded'
                && (running || (!paused && ['queued', 'retrying'].indexOf(nextJob.state) !== -1));
            const key = announcementKey(next);
            if (announcedRef.current !== key) {
                announcedRef.current = key;
                removeNotice(OUTCOME_NOTICE_ID);
                announceHeldUpdate(next);
            }
            if (!pollingRef.current) {
                pollingRef.current = true;
                removeNotice(SIGNING_NOTICE_ID);
                if (signingMoving && !waitingForConnection) {
                    info(
                        paused
                            ? __('Signing was already running and can finish while signing is paused.', 'encypher-provenance')
                            : __('Signing queued...', 'encypher-provenance'),
                        { id: SIGNING_NOTICE_ID, type: 'snackbar', isDismissible: false }
                    );
                }
            }
            scheduleNextPoll();
        };
        // A fresh read abandons any read already outstanding for this post.
        // The return to the tab needs one: an outstanding read may have been
        // answered before a pause or resume set elsewhere, so sharing it
        // would draw the old projection. Every other refresh shares it.
        fetchStatus = function (silent, fresh) {
            if (!postId) return Promise.resolve(null);
            const requestedPost = String(postId);
            if (requestedPost !== currentPostRef.current) return Promise.resolve(null);
            const active = statusInFlightRef.current;
            if (active) {
                if (active.postId === requestedPost && !fresh) {
                    if (!silent) setLoading(true);
                    return active.promise;
                }
                invalidateStatusRequest();
            }

            clearPollTimer();
            const requestId = ++statusRequestRef.current;
            if (!silent) setLoading(true);
            const controller = typeof AbortController === 'function' ? new AbortController() : null;
            const options = {
                path: 'encypher-provenance/v1/status?post_id=' + postId,
                method: 'GET',
                headers: { 'X-WP-Nonce': (window.EncypherProvenanceConfig || {}).nonce || '' }
            };
            if (controller) options.signal = controller.signal;
            const editorStoreAtRequest = wp.data && typeof wp.data.select === 'function'
                ? wp.data.select('core/editor')
                : null;
            const postAtRequest = editorStoreAtRequest && typeof editorStoreAtRequest.getCurrentPost === 'function'
                ? editorStoreAtRequest.getCurrentPost()
                : null;
            const canonicalStatusAtRequest = String(postAtRequest && postAtRequest.status || '');
            const record = {
                postId: requestedPost,
                requestId: requestId,
                canonicalStatus: canonicalStatusAtRequest,
                controller: controller,
                timeoutId: null,
                cancel: null,
                promise: null
            };
            const request = Promise.resolve().then(function () { return apiFetch(options); });
            const timeout = new Promise(function (_resolve, reject) {
                record.cancel = function () {
                    clearTimeout(record.timeoutId);
                    if (controller) controller.abort();
                    const error = new Error('Editor status request did not settle.');
                    error.code = 'encypher_status_timeout';
                    reject(error);
                };
                record.timeoutId = setTimeout(record.cancel, STATUS_REQUEST_TIMEOUT);
            });
            const bounded = Promise.race([request, timeout]).then(function (response) {
                if (!statusResponseIsCurrent(requestedPost, requestId, currentPostRef.current, statusRequestRef.current)) return null;
                if (!statusResponseIsCanonical(response)) {
                    const invalid = new Error('Editor status response was not canonical.');
                    invalid.code = 'status_response_invalid';
                    throw invalid;
                }
                const next = normalizeStatus(response);
                reconcileObservedPostStatus(next, requestedPost, record.canonicalStatus);
                factsRevisionRef.current += 1;
                setFacts(next);
                setLoading(false);
                setStatusLoadFailed(false);
                if (shouldPoll(next)) startPolling(next); else { stopPolling(); announce(next); }
                return next;
            }).catch(function () {
                if (statusResponseIsCurrent(requestedPost, requestId, currentPostRef.current, statusRequestRef.current)) {
                    setStatusLoadFailed(true);
                    setLoading(false);
                }
                return null;
            });
            record.promise = bounded.then(function (result) {
                clearTimeout(record.timeoutId);
                record.timeoutId = null;
                if (statusInFlightRef.current === record) statusInFlightRef.current = null;
                if (statusResponseIsCurrent(requestedPost, requestId, currentPostRef.current, statusRequestRef.current)) {
                    scheduleNextPoll();
                }
                return result;
            });
            statusInFlightRef.current = record;
            return record.promise;
        };
        useEffect(function () {
            const effectPost = String(postId || '');
            currentPostRef.current = effectPost;
            stopPolling();
            invalidateStatusRequest();
            factsRevisionRef.current += 1;
            setFacts(normalizeStatus({}));
            setLoading(true);
            setStatusLoadFailed(false);
            setOperationFailure(null);
            fetchStatus();
            return function () {
                if (currentPostRef.current === effectPost) currentPostRef.current = '';
                stopPolling();
                invalidateStatusRequest();
            };
        }, [postId]);
        useEffect(function () {
            const visible = function () { if (document.visibilityState === 'visible') fetchStatus(true, true); };
            document.addEventListener('visibilitychange', visible);
            return function () { document.removeEventListener('visibilitychange', visible); };
        }, [postId]);
        useEffect(function () {
            if (!wasSavingRef.current && editor.isSaving) {
                if (!editor.isAutosaving) {
                    stopPolling();
                    invalidateStatusRequest();
                    setLoading(false);
                }
                saveAutosaveRef.current = editor.isAutosaving;
                savePublishRef.current = editor.status === 'publish';
                // Nothing is invented at the click. Whether a signing job
                // exists is answered by the status read after the save.
                if (savePublishRef.current && !editor.isAutosaving) {
                    announcedRef.current = '';
                    // Core's post-publish panel carries View Post, the link to
                    // copy, and the reader preview entry. Only a held
                    // publication has nothing there yet to show.
                    if (publishConsequence(facts, true, false).kind === 'wait_for_signing'
                        && typeof editorUi.closePublishSidebar === 'function') {
                        editorUi.closePublishSidebar();
                    }
                }
            }
            if (wasSavingRef.current && !editor.isSaving) {
                const nonAutosaveCompleted = !saveAutosaveRef.current && !editor.isAutosaving;
                if (nonAutosaveCompleted) {
                    stopPolling();
                    invalidateStatusRequest();
                }
                const mediaSigningStatus = window.EncypherMediaSigningStatus;
                if (nonAutosaveCompleted
                    && selectedMediaId
                    && mediaSigningStatus
                    && typeof mediaSigningStatus.refresh === 'function') {
                    const refresh = mediaSigningStatus.refresh(selectedMediaId);
                    if (refresh && typeof refresh.catch === 'function') refresh.catch(function () {});
                }
                const run = savePublishRef.current && postId && !saveAutosaveRef.current && !editor.isAutosaving && editor.saveSucceeded && !editor.saveFailed;
                saveAutosaveRef.current = false;
                savePublishRef.current = false;
                if (run) {
                    setOperationFailure(null);
                    apiFetch({ path: 'encypher-provenance/v1/run-pending', method: 'POST', headers: jsonHeaders(), data: { post_id: postId } }).then(function () {
                        window.setTimeout(function () { fetchStatus(true); }, 500);
                    }).catch(function (error) {
                        stopPolling();
                        removeNotice(SIGNING_NOTICE_ID);
                        setOperationFailure(diagnosticFromError(error));
                        errorNotice(OPERATION_FAILURE_COPY.run_pending, { id: OUTCOME_NOTICE_ID, isDismissible: false });
                        fetchStatus(true);
                    });
                } else if (nonAutosaveCompleted && postId) {
                    // Draft, scheduled, pending, private and failed saves queue
                    // nothing to run, but the saved state may differ from what
                    // this panel last saw, including a pause set elsewhere.
                    fetchStatus(true);
                }
            }
            wasSavingRef.current = editor.isSaving;
        }, [editor.isSaving, editor.isAutosaving, editor.saveSucceeded, editor.saveFailed, editor.status, postId, selectedMediaId]);
        return {
            facts: facts,
            setFacts: setFacts,
            loading: loading,
            statusLoadFailed: statusLoadFailed,
            operationFailure: operationFailure,
            setOperationFailure: setOperationFailure,
            fetchStatus: fetchStatus,
            stopPolling: stopPolling,
            clearPollTimer: clearPollTimer,
            invalidateStatusRequest: invalidateStatusRequest,
            currentPostRef: currentPostRef,
            factsRevisionRef: factsRevisionRef,
            resetAnnouncement: function () { announcedRef.current = ''; },
            markAnnounced: function (key) { announcedRef.current = key; }
        };
    }

    const IDLE_ACTIONS = { verify: false, retry: false, cancel: false, bypass: false };
    const CLOSED_RELEASE_FORM = { generation: '', reason: '' };

    function jsonHeaders() {
        return { 'Content-Type': 'application/json', 'X-WP-Nonce': (window.EncypherProvenanceConfig || {}).nonce || '' };
    }

    /**
     * Busy state owned per sidebar action. Each start takes a new claim on
     * its own action, and only that claim, for the post it was made on, may
     * settle it. Another action starting, or an older request settling late,
     * can neither strand nor clear it. A post switch abandons every claim.
     */
    function useActionOwnership(currentPostRef) {
        const [busy, setBusy] = useState(IDLE_ACTIONS);
        const claimsRef = useRef({ verify: 0, retry: 0, cancel: 0, bypass: 0 });
        const mark = function (action, value) {
            setBusy(function (previous) {
                if (previous[action] === value) return previous;
                const next = Object.assign({}, previous);
                next[action] = value;
                return next;
            });
        };
        const owns = function (claim) {
            return claim.post === currentPostRef.current && claimsRef.current[claim.action] === claim.id;
        };
        return {
            busy: busy,
            claim: function (action) {
                claimsRef.current[action] += 1;
                mark(action, true);
                return { action: action, post: currentPostRef.current, id: claimsRef.current[action] };
            },
            owns: owns,
            /** Ends a current claim and clears its busy state; false for a superseded claim. */
            release: function (claim) {
                if (!owns(claim)) return false;
                claimsRef.current[claim.action] += 1;
                mark(claim.action, false);
                return true;
            },
            reset: function () {
                Object.keys(claimsRef.current).forEach(function (action) { claimsRef.current[action] += 1; });
                setBusy(IDLE_ACTIONS);
            }
        };
    }

    /**
     * Check, retry, cancel and publish-without-signing for the open post.
     * Every outcome, including notices, diagnostics, the release form and
     * announcements, belongs to the claim that started it.
     */
    function useEditorActions(input) {
        const postId = input.postId;
        const status = input.status;
        const facts = status.facts;
        const { success, errorNotice } = input.notices;
        const ownership = useActionOwnership(status.currentPostRef);
        const busy = ownership.busy;
        // The reason the last check could not run, as the server said it,
        // or '' when it ran. Shown in place of a generic failure.
        const [verifyUnavailable, setVerifyUnavailable] = useState('');
        // The generation the author opened the release form for. Consent is
        // given for that version only; a newer held version closes the form.
        const [releaseForm, setReleaseForm] = useState(CLOSED_RELEASE_FORM);
        useEffect(function () {
            ownership.reset();
            setVerifyUnavailable('');
            setReleaseForm(CLOSED_RELEASE_FORM);
            return ownership.reset;
        }, [postId]);

        const verify = function () {
            if (!postId || busy.verify || ['signed', 'verified'].indexOf(facts.provenance_state) === -1) return;
            const claim = ownership.claim('verify');
            const observedRevision = status.factsRevisionRef.current;
            setVerifyUnavailable('');
            status.setOperationFailure(null);
            const started = Date.now();
            const afterMinimumVisible = function (settle) {
                window.setTimeout(settle, Math.max(0, MIN_VERIFY_VISIBLE_MS - (Date.now() - started)));
            };
            const withReaderCheck = function (result) {
                status.setFacts(function (current) {
                    if (status.factsRevisionRef.current !== observedRevision) return current;
                    return Object.assign({}, current, {
                        reader_check: Object.assign({}, current.reader_check, result)
                    });
                });
            };
            // The editor route runs the article's live public-page check now.
            // The public reader route needs the proof a served page carries,
            // which the editor does not have.
            const stopped = function () {
                if (!ownership.owns(claim)) return true;
                if (status.factsRevisionRef.current !== observedRevision) {
                    ownership.release(claim);
                    setVerifyUnavailable(__('The public check was interrupted by an editor refresh. Check again.', 'encypher-provenance'));
                    return true;
                }
                return false;
            };
            let scannedPages = 0;
            const runRecheck = function () {
                if (stopped()) return;
                apiFetch({ path: 'encypher-provenance/v1/editor-recheck', method: 'POST', headers: jsonHeaders(), data: { post_id: postId } }).then(function (response) {
                    if (stopped()) return;
                    const checked = Number(response && response.pages_checked || 0);
                    const scanned = Number(response && response.pages_scanned || 0);
                    const total = Number(response && response.pages_total || 0);
                    if (response && response.recorded === false && response.state === 'checking') {
                        if (!Number.isInteger(scanned) || !Number.isInteger(total)
                            || scanned <= scannedPages || scanned >= total) {
                            throw new Error(__('The public check could not run. Try again.', 'encypher-provenance'));
                        }
                        scannedPages = scanned;
                        withReaderCheck({ state: 'checking', checked_at: '', pages_checked: checked, pages_scanned: scanned, pages_total: total });
                        window.setTimeout(runRecheck, 1000);
                        return;
                    }
                    afterMinimumVisible(function () {
                        if (stopped() || !ownership.release(claim)) return;
                        const state = response && READER_CHECK_STATES.indexOf(response.state) !== -1
                            ? response.state
                            : (response && response.valid === true ? 'passed' : 'unavailable');
                        withReaderCheck({
                            state: state,
                            checked_at: response && typeof response.checked_at === 'string' ? response.checked_at : '',
                            reason: String(response && response.reason || ''),
                            error: String(response && response.message || ''),
                            pages_checked: Number(response && response.pages_checked || 0),
                            pages_scanned: Number(response && response.pages_scanned || 0),
                            pages_total: Number(response && response.pages_total || 0)
                        });
                        if (state === 'unavailable' && response && typeof response.message === 'string') {
                            setVerifyUnavailable(response.message);
                        }
                        // A tracked publication recorded the answer, so the next
                        // status read carries it. An untracked article's answer
                        // exists only in this response; a refresh would erase it.
                        if (response && response.recorded === true) status.fetchStatus(true);
                    });
                }).catch(function (error) {
                    afterMinimumVisible(function () {
                        if (stopped() || !ownership.release(claim)) return;
                        status.setOperationFailure(diagnosticFromError(error));
                        withReaderCheck({ state: 'unavailable', checked_at: '' });
                        setVerifyUnavailable(error && typeof error.message === 'string' && error.message
                            ? error.message
                            : __('The public check could not run. Try again.', 'encypher-provenance'));
                    });
                });
            };
            runRecheck();
        };
        const retry = function () {
            if (!postId || busy.retry || facts.actions.can_retry === false) return;
            const requestedPost = String(postId);
            const claim = ownership.claim('retry');
            status.clearPollTimer();
            status.invalidateStatusRequest();
            status.setOperationFailure(null);
            status.resetAnnouncement();
            apiFetch({ path: 'encypher-provenance/v1/retry', method: 'POST', headers: jsonHeaders(), data: { post_id: postId } }).then(function (response) {
                if (!ownership.owns(claim)) return;
                const retryStatus = String(response && response.status || '');
                if (!response
                    || response.ok !== true
                    || ['queued', 'already_running', 'completed'].indexOf(retryStatus) === -1
                    || !Number.isInteger(response.post_id)
                    || String(response.post_id) !== requestedPost) {
                    const invalid = new Error(__('WordPress returned an unrecognized signing retry result.', 'encypher-provenance'));
                    invalid.code = 'retry_response_invalid';
                    invalid.correlation_id = String(response && response.correlation_id || '');
                    throw invalid;
                }
                if (retryStatus === 'completed') {
                    ownership.release(claim);
                    status.stopPolling();
                    status.fetchStatus(false);
                    return;
                }
                // The receipt acknowledges the request, not a signing job. The
                // projection says whether a job exists, so no signing state is
                // invented here. The control stays busy until the run settles.
                status.fetchStatus(true);
                apiFetch({ path: 'encypher-provenance/v1/run-pending', method: 'POST', headers: jsonHeaders(), data: { post_id: postId } }).then(function () {
                    if (!ownership.release(claim)) return;
                    status.fetchStatus(true);
                }).catch(function (error) {
                    if (!ownership.release(claim)) return;
                    status.setOperationFailure(diagnosticFromError(error));
                    errorNotice(OPERATION_FAILURE_COPY.run_pending, { id: OUTCOME_NOTICE_ID, isDismissible: false });
                    status.fetchStatus(true);
                });
            }).catch(function (error) {
                if (!ownership.release(claim)) return;
                const failure = diagnosticFromError(error);
                const refusedByPause = failure.code === 'encypher_signing_paused';
                status.setOperationFailure(failure);
                status.stopPolling();
                errorNotice(
                    refusedByPause ? OPERATION_FAILURE_COPY.retry_paused : OPERATION_FAILURE_COPY.retry,
                    { id: OUTCOME_NOTICE_ID, isDismissible: false }
                );
                // A pause the open panel did not know about is now a fact the
                // server just stated. Read the projection instead of guessing.
                if (refusedByPause) status.fetchStatus(true);
            });
        };
        const cancel = function () {
            const protectedCandidate = facts.publish_facts.protected_publish_enabled !== false && facts.publish_facts.fail_open !== true;
            if (!postId || busy.cancel || !protectedCandidate || facts.actions.can_cancel !== true || !facts.publication_generation) return;
            if (typeof window.confirm === 'function' && !window.confirm(
                __('Cancel this waiting publication? That version will not be published.', 'encypher-provenance')
            )) return;
            const claim = ownership.claim('cancel');
            status.setOperationFailure(null);
            apiFetch({ path: 'encypher-provenance/v1/publication/cancel', method: 'POST', headers: jsonHeaders(), data: { post_id: postId, generation: facts.publication_generation } }).then(function () {
                if (!ownership.release(claim)) return;
                status.stopPolling();
                status.fetchStatus(true);
            }).catch(function (error) {
                if (!ownership.release(claim)) return;
                const failure = diagnosticFromError(error);
                status.setOperationFailure(failure);
                if (failure.code === 'publication_cancel_restore_failed') {
                    status.stopPolling();
                    status.fetchStatus(true, true);
                } else {
                    errorNotice(OPERATION_FAILURE_COPY.cancel, { id: OUTCOME_NOTICE_ID, isDismissible: false });
                }
            });
        };
        const publishWithoutSigning = function () {
            const reason = releaseForm.reason.trim();
            const generation = releaseForm.generation;
            if (!postId || busy.bypass || facts.actions.can_publish_without_protection !== true || !generation) return;
            if (!reason) return;
            const claim = ownership.claim('bypass');
            const releasedFacts = facts;
            status.setOperationFailure(null);
            apiFetch({
                path: 'encypher-provenance/v1/publication/publish-without-protection',
                method: 'POST',
                headers: jsonHeaders(),
                // The generation consented to, not whatever the panel reads now.
                data: { post_id: postId, generation: generation, reason: reason },
            }).then(function (response) {
                if (!ownership.release(claim)) return;
                // Only the form this release was sent from closes.
                setReleaseForm(function (current) {
                    return current.generation === generation ? CLOSED_RELEASE_FORM : current;
                });
                status.stopPolling();
                // Only a release that queued signing may promise it.
                const queued = !!(response && response.sign_when_available === true);
                success(
                    queued
                        ? __('Published without signing. Encypher will sign it when it is back.', 'encypher-provenance')
                        : __('Published without signing.', 'encypher-provenance') + ' ' + unsignedReleaseFollowUp(releasedFacts),
                    { id: OUTCOME_NOTICE_ID, isDismissible: false }
                );
                // This notice announces the state the release produced. The
                // route answers with that projection, so the status refresh
                // below finds the phase already announced and leaves the
                // notice on screen instead of clearing it.
                status.markAnnounced(publishPhase(normalizeStatus({
                    provenance_state: 'not_signed',
                    display_state: 'not_signed',
                    assurance_state: String(response && response.assurance_state || 'unknown'),
                    publication_assurance: response && typeof response === 'object' ? response : {}
                })));
                status.fetchStatus(true);
            }).catch(function (error) {
                if (!ownership.release(claim)) return;
                const failure = diagnosticFromError(error);
                // A refusal because the hold moved on (another tab released,
                // cancelled or re-held it) published nothing. Say so and read
                // the projection; the typed reason stays in the form.
                const stale = [
                    'publication_generation_mismatch',
                    'publication_not_held',
                    'publication_already_terminal',
                    'publication_bypass_superseded'
                ].indexOf(failure.code) !== -1;
                status.setOperationFailure(failure);
                errorNotice(stale ? OPERATION_FAILURE_COPY.bypass_stale : OPERATION_FAILURE_COPY.bypass, { id: OUTCOME_NOTICE_ID, isDismissible: false });
                if (stale) status.fetchStatus(true);
            });
        };
        return {
            busy: busy,
            verifyUnavailable: verifyUnavailable,
            releaseForm: releaseForm,
            openReleaseForm: function (generation) {
                setReleaseForm(function (current) { return { generation: String(generation), reason: current.reason }; });
            },
            setReleaseReason: function (reason) {
                setReleaseForm(function (current) { return { generation: current.generation, reason: reason }; });
            },
            verify: verify,
            retry: retry,
            cancel: cancel,
            publishWithoutSigning: publishWithoutSigning
        };
    }

    /**
     * What the sidebar edits and shows for credit and rights: the article's
     * editorial record and effective details, the selected scope, and the
     * article, block and media licenses that apply.
     */
    function creditAndRightsModel(input) {
        const { editor, selectedBlock, currentBlocks, selectedMediaIds, selectedMediaItem, mediaById, rightsTemplate } = input;
        const { catalogApi, catalogState, organizationDefaults } = input.catalog;
        const selectedAttachmentRights = selectedMediaIds.map(function (id) {
            return attachmentRightsSlot(mediaById[id]);
        });
        const licenseOptions = catalogApi && catalogApi.comboboxOptions
            ? catalogApi.comboboxOptions(false, rightsTemplate)
            : [{ value: '', label: __('Use organization default', 'encypher-provenance') }];
        const selectedLicense = licenseOptions.find(function (option) { return option.value === rightsTemplate; });
        const selectedCatalogLicense = rightsTemplate && catalogApi && typeof catalogApi.getEntry === 'function'
            ? catalogApi.getEntry(rightsTemplate)
            : null;
        const licenseLabel = rightsTemplate
            ? (selectedCatalogLicense && selectedCatalogLicense.label
                ? selectedCatalogLicense.label
                : (selectedLicense && selectedLicense.label
                    ? selectedLicense.label
                    : __('Selected license (details unavailable)', 'encypher-provenance')))
            : __('Organization default', 'encypher-provenance');
        const storedEditorialRecord = parseJsonRecord(editor.meta._encypher_editorial_metadata, {});
        const editorialRecord = Number(storedEditorialRecord.schema_version || 1) === 1
            ? Object.assign({}, storedEditorialRecord, {
                schema_version: 1,
                include_in_provenance: storedEditorialRecord.include_in_provenance === true
            })
            : { schema_version: 1, include_in_provenance: false };
        const includeEditorialMetadata = editorialRecord.include_in_provenance === true;
        const articleDefaults = {};
        if (editor.title.trim()) articleDefaults.headlines = [{ value: editor.title.trim() }];
        if (editor.authorName.trim()) articleDefaults.by = editor.authorName.trim();
        if (editor.excerpt.trim()) articleDefaults.descriptions = [{ value: editor.excerpt.trim() }];
        const configuredLocale = String((window.EncypherProvenanceConfig || {}).siteLocale || '').replace(/_/g, '-').trim();
        if (configuredLocale) articleDefaults.language = configuredLocale;
        const articleEffective = Object.assign({}, articleDefaults);
        ARTICLE_FIELDS.forEach(function (field) {
            if (Object.prototype.hasOwnProperty.call(editorialRecord, field)) {
                articleEffective[field] = editorialRecord[field];
            }
        });
        const readerPolicy = normalizeReaderPolicy(parseJsonRecord(editor.meta._encypher_reader_display_policy, null));
        const selectedPath = selectedBlock ? findBlockPath(currentBlocks, selectedBlock.clientId, []) : null;
        const selectedSupported = !!(selectedBlock && BLOCK_TYPES.indexOf(selectedBlock.name) !== -1);
        const selectedDelta = selectedSupported
            ? normalizeBlockDelta(selectedBlock.attributes && selectedBlock.attributes.encypherEditorial)
            : null;
        const effectiveMetadata = selectedSupported
            ? resolveEffective(articleEffective, selectedDelta)
            : articleEffective;
        const scopeKind = !selectedBlock ? 'article' : (selectedSupported ? 'block' : 'unsupported');
        const selectedPathLabel = selectedPath
            ? selectedPath.map(function (index) { return index + 1; }).join('.')
            : '';
        const scopeName = !selectedBlock
            ? __('Editing: whole article', 'encypher-provenance')
            : sprintf(
                /* translators: %1$s names the selected media item or block type; %2$s gives the block position when applicable. */ __('Editing: %1$s %2$s', 'encypher-provenance'),
                selectedMediaItem && selectedMediaItem.label
                    ? selectedMediaItem.label
                    : blockTypeLabel(selectedBlock.name),
                selectedMediaItem && selectedMediaItem.label
                    ? ''
                    : selectedPathLabel
            ).trim();
        const blockRightsTemplate = selectedSupported
            ? String(selectedBlock.attributes && selectedBlock.attributes.encypherRights && selectedBlock.attributes.encypherRights.template || '')
            : '';
        const blockLicenseOptions = catalogApi && catalogApi.comboboxOptions
            ? catalogApi.comboboxOptions(true, blockRightsTemplate)
            : [{ value: '', label: __('Inherit effective parent rights', 'encypher-provenance') }];
        const segmentRightsAuthorized = localizedFlag((window.EncypherProvenanceConfig || {}).segmentRights);
        const selectedContainsMedia = selectedMediaIds.length > 0;
        const effectiveRights = resolveEffectiveRights({
            selectedBlock: selectedBlock,
            blocks: currentBlocks,
            attachmentRights: selectedAttachmentRights,
            articleRights: editor.meta._encypher_rights,
            organizationAvailable: organizationDefaults && organizationDefaults.available === true,
            segmentRightsAuthorized: segmentRightsAuthorized,
            selectedContainsMedia: selectedContainsMedia
        });
        const articleRights = resolveEffectiveRights({
            selectedBlock: null,
            blocks: [],
            attachmentRights: [],
            articleRights: editor.meta._encypher_rights,
            organizationAvailable: organizationDefaults && organizationDefaults.available === true
        });
        const effectiveRightsOption = blockLicenseOptions.concat(licenseOptions).find(function (option) {
            return effectiveRights.template && option.value === effectiveRights.template;
        });
        const effectiveCatalogEntry = effectiveRights.template && catalogApi && typeof catalogApi.getEntry === 'function'
            ? catalogApi.getEntry(effectiveRights.template)
            : null;
        const effectiveRightsLabel = effectiveRights.source === 'attachments_mixed'
            ? __('Different licenses apply to the selected media', 'encypher-provenance')
            : (effectiveCatalogEntry && effectiveCatalogEntry.label
                ? effectiveCatalogEntry.label
                : (effectiveRightsOption && effectiveRightsOption.label
                    ? effectiveRightsOption.label
                    : (effectiveRights.template
                        ? __('Selected license (details unavailable)', 'encypher-provenance')
                        : effectiveRights.sourceLabel)));
        const selectedSourceDeclaration = sourceLabel(String(editor.meta._encypher_digital_source_type || ''));
        const sourceDeclaration = includeEditorialMetadata
            ? selectedSourceDeclaration
            : sprintf(/* translators: %s is the excluded item display text. */ __('%s (not included in the signed record)', 'encypher-provenance'), selectedSourceDeclaration);
        const rightsOverview = articleRightsOverview({
            blocks: currentBlocks,
            mediaById: mediaById,
            articleRights: articleRights,
            articleRightsRaw: editor.meta._encypher_rights,
            catalogState: catalogState,
            catalogApi: catalogApi,
            organizationAvailable: organizationDefaults && organizationDefaults.available === true,
            segmentRightsAuthorized: segmentRightsAuthorized
        });
        return {
            licenseOptions: licenseOptions,
            licenseLabel: licenseLabel,
            editorialRecord: editorialRecord,
            includeEditorialMetadata: includeEditorialMetadata,
            articleDefaults: articleDefaults,
            articleEffective: articleEffective,
            readerPolicy: readerPolicy,
            scopeKind: scopeKind,
            scopeName: scopeName,
            effectiveMetadata: effectiveMetadata,
            blockRightsTemplate: blockRightsTemplate,
            blockLicenseOptions: blockLicenseOptions,
            segmentRightsAuthorized: segmentRightsAuthorized,
            selectedContainsMedia: selectedContainsMedia,
            effectiveRights: effectiveRights,
            effectiveRightsLabel: effectiveRightsLabel,
            articleRights: articleRights,
            sourceDeclaration: sourceDeclaration,
            rightsOverview: rightsOverview
        };
    }

    /**
     * The server preview of public information, the permission review and the
     * support handoff, for the current unsaved draft and selected scope. An
     * edit or scope change abandons requests in flight and marks a loaded
     * preview stale.
     */
    function useEditorPreview(input) {
        const { postId, editor, currentBlocks, currentContent, scopeKind, selectedBlock, selectedMediaIds, currentPostRef } = input;
        const [previewState, setPreviewState] = useState({ status: 'idle', key: '', data: null, error: '' });
        const [rightsCapturing, setRightsCapturing] = useState(false);
        const [handoffStatus, setHandoffStatus] = useState('');
        const previewRequestRef = useRef({ id: 0, controller: null });
        const previewKeyRef = useRef('');
        const rightsCaptureRef = useRef(0);
        useEffect(function () {
            const abandon = function () {
                previewRequestRef.current.id += 1;
                if (previewRequestRef.current.controller) previewRequestRef.current.controller.abort();
                previewRequestRef.current.controller = null;
                rightsCaptureRef.current += 1;
            };
            abandon();
            setPreviewState({ status: 'idle', key: '', data: null, error: '' });
            setRightsCapturing(false);
            setHandoffStatus('');
            return abandon;
        }, [postId]);
        const disclosureBlockLabels = useMemo(function () {
            const labels = Object.create(null);
            const visit = function (blocks, parentPath) {
                (blocks || []).forEach(function (block, index) {
                    const path = (parentPath || []).concat(index + 1);
                    const identifier = String(block.attributes && block.attributes.encypherBlockId || '');
                    if (identifier) {
                        labels[identifier] = sprintf(
                            /* translators: %1$s is the item label; %2$s is its position in the article. */ __('%1$s %2$s', 'encypher-provenance'),
                            blockTypeLabel(block.name),
                            path.join('.')
                        );
                    }
                    visit(block.innerBlocks || [], path);
                });
            };
            visit(currentBlocks, []);
            return labels;
        }, [currentBlocks]);
        const previewApi = window.EncypherEditorReview;
        const previewMeta = useMemo(function () {
            return previewApi && typeof previewApi.previewMeta === 'function'
                ? previewApi.previewMeta(editor.meta)
                : {};
        }, [previewApi, editor.meta]);
        const previewDraft = useMemo(function () {
            return {
                content: currentContent,
                title: editor.title,
                excerpt: editor.excerpt,
                author: editor.authorId,
                meta: previewMeta
            };
        }, [currentContent, editor.title, editor.excerpt, editor.authorId, previewMeta]);
        const previewRightsChoice = rightsRecord(previewMeta._encypher_rights);
        const savedRightsChoice = editor.savedMeta === null
            ? null
            : rightsRecord(editor.savedMeta._encypher_rights);
        const bothRightsChoicesEmpty = emptyRightsOverride(editor.meta._encypher_rights)
            && editor.savedMeta !== null
            && emptyRightsOverride(editor.savedMeta._encypher_rights);
        const rightsChoiceMatchesSaved = editor.savedMeta !== null
            && (bothRightsChoicesEmpty
                || (previewRightsChoice
                    && savedRightsChoice
                    && previewApi
                    && typeof previewApi.stable === 'function'
                    && previewApi.stable(previewRightsChoice.raw) === previewApi.stable(savedRightsChoice.raw)));
        const previewScopeKey = [
            scopeKind,
            selectedBlock && selectedBlock.clientId || '',
            selectedMediaIds.join(',')
        ].join(':');
        const previewKey = useMemo(function () {
            return previewApi && typeof previewApi.stable === 'function'
                ? previewApi.stable({ post_id: postId, draft: previewDraft, scope: previewScopeKey })
                : JSON.stringify([postId, previewDraft, previewScopeKey]);
        }, [previewApi, postId, previewDraft, previewScopeKey]);
        previewKeyRef.current = previewKey;
        useEffect(function () {
            previewRequestRef.current.id += 1;
            if (previewRequestRef.current.controller) previewRequestRef.current.controller.abort();
            previewRequestRef.current.controller = null;
            rightsCaptureRef.current += 1;
            setRightsCapturing(false);
            setPreviewState(function (previous) {
                if (!previous.data || previous.key === previewKey) return previous;
                return Object.assign({}, previous, { status: 'stale', error: '' });
            });
            setHandoffStatus('');
        }, [previewKey]);

        const loadEditorPreview = function (includeRights) {
            if (!postId || !previewApi || typeof previewApi.normalizeEditorPreview !== 'function') {
                setPreviewState({ status: 'error', key: previewKey, data: null, error: 'preview_helper_unavailable' });
                return Promise.resolve(null);
            }
            const requestRights = includeRights === true;
            const requestedKey = previewKey;
            const requestId = previewRequestRef.current.id + 1;
            previewRequestRef.current.id = requestId;
            if (previewRequestRef.current.controller) previewRequestRef.current.controller.abort();
            const controller = typeof AbortController === 'function' ? new AbortController() : null;
            previewRequestRef.current.controller = controller;
            setPreviewState(function (previous) {
                return { status: 'loading', key: requestedKey, data: previous.data, error: '' };
            });
            const options = {
                path: 'encypher-provenance/v1/editor-preview',
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': (window.EncypherProvenanceConfig || {}).nonce || ''
                },
                data: { post_id: postId, draft: previewDraft, include_rights: requestRights }
            };
            if (controller) options.signal = controller.signal;
            return apiFetch(options).then(function (response) {
                if (!previewApi.previewResponseIsCurrent(
                    requestedKey,
                    requestId,
                    previewKeyRef.current,
                    previewRequestRef.current.id
                )) return null;
                const normalized = previewApi.normalizeEditorPreview(response);
                previewRequestRef.current.controller = null;
                setPreviewState(function (previous) {
                    const previousReview = previous.data && previous.key === requestedKey
                        ? previous.data.rights_review
                        : null;
                    const preserveKnownReview = !requestRights
                        && normalized.rights_review.reason === 'not_requested'
                        && previousReview
                        && previousReview.reason !== 'not_requested';
                    return {
                        status: 'ready',
                        key: requestedKey,
                        data: preserveKnownReview
                            ? Object.assign({}, normalized, { rights_review: previousReview })
                            : normalized,
                        error: ''
                    };
                });
                return normalized;
            }).catch(function (error) {
                if (!previewApi.previewResponseIsCurrent(
                    requestedKey,
                    requestId,
                    previewKeyRef.current,
                    previewRequestRef.current.id
                )) return null;
                previewRequestRef.current.controller = null;
                setPreviewState(function (previous) {
                    if (requestRights && previous.data && previous.key === requestedKey) {
                        return Object.assign({}, previous, {
                            status: 'ready',
                            error: String(error && error.code || 'editor_preview_rights_failed')
                        });
                    }
                    return {
                        status: 'error',
                        key: requestedKey,
                        data: null,
                        error: requestRights
                            ? 'editor_preview_rights_failed'
                            : String(error && error.code || 'editor_preview_failed')
                    };
                });
                return null;
            });
        };

        const captureRightsReview = function () {
            if (!postId
                || rightsCapturing
                || !rightsChoiceMatchesSaved
                || !previewApi
                || typeof previewApi.normalizeRightsReview !== 'function') return;
            const requestedPost = String(postId);
            const requestedKey = previewKey;
            const requestId = rightsCaptureRef.current + 1;
            rightsCaptureRef.current = requestId;
            setRightsCapturing(true);
            apiFetch({
                path: 'encypher-provenance/v1/editor-rights-review',
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': (window.EncypherProvenanceConfig || {}).nonce || ''
                },
                data: { post_id: postId }
            }).then(function (response) {
                if (requestId !== rightsCaptureRef.current || requestedPost !== currentPostRef.current) return;
                setRightsCapturing(false);
                if (requestedKey !== previewKeyRef.current) return;
                const review = previewApi.normalizeRightsReview(response);
                setPreviewState(function (previous) {
                    if (!previous.data || previous.key !== requestedKey || requestedKey !== previewKeyRef.current) return previous;
                    return Object.assign({}, previous, {
                        status: 'ready',
                        data: Object.assign({}, previous.data, { rights_review: review })
                    });
                });
            }).catch(function () {
                if (requestId !== rightsCaptureRef.current || requestedPost !== currentPostRef.current) return;
                setRightsCapturing(false);
                if (requestedKey !== previewKeyRef.current) return;
                setPreviewState(function (previous) {
                    if (previous.key !== requestedKey) return previous;
                    return Object.assign({}, previous, { error: 'rights_review_capture_failed' });
                });
            });
        };
        const previewIsFresh = previewState.status === 'ready'
            && previewState.key === previewKey
            && previewState.data;
        const requestPreviewOnOpen = function (event) {
            if (!event.currentTarget.open || previewIsFresh || previewState.status === 'loading') return;
            loadEditorPreview(false);
        };
        const requestPermissionPreviewOnOpen = function (event) {
            const review = previewIsFresh ? previewState.data.rights_review : null;
            if (!event.currentTarget.open
                || previewState.status === 'loading'
                || (previewIsFresh && review && review.reason !== 'not_requested')) return;
            loadEditorPreview(true);
        };
        return {
            previewState: previewState,
            previewIsFresh: previewIsFresh,
            disclosureBlockLabels: disclosureBlockLabels,
            loadEditorPreview: loadEditorPreview,
            requestPreviewOnOpen: requestPreviewOnOpen,
            requestPermissionPreviewOnOpen: requestPermissionPreviewOnOpen,
            rightsCapturing: rightsCapturing,
            rightsChoiceMatchesSaved: rightsChoiceMatchesSaved,
            captureRightsReview: captureRightsReview,
            handoffStatus: handoffStatus,
            setHandoffStatus: setHandoffStatus
        };
    }

    /** The current article license's profile identity, compared with the one applied at signing. */
    function currentRightsProfile(rawRights, catalogApi, organizationDefaults) {
        const currentArticleRights = rightsRecord(rawRights);
        const currentRightsTemplate = currentArticleRights ? currentArticleRights.template : '';
        const selectedCatalogEntry = currentRightsTemplate && catalogApi && typeof catalogApi.getEntry === 'function'
            ? catalogApi.getEntry(currentRightsTemplate)
            : null;
        return currentRightsTemplate
            ? {
                profile_version_id: selectedCatalogEntry && typeof selectedCatalogEntry.profile_version_id === 'string'
                    ? selectedCatalogEntry.profile_version_id
                    : '',
                profile_version: null,
                organization_name: organizationDefaults && organizationDefaults.organization_name || '',
                source: selectedCatalogEntry && selectedCatalogEntry.source || ''
            }
            : {
                profile_id: organizationDefaults && organizationDefaults.profile_id || '',
                profile_version_id: organizationDefaults && organizationDefaults.profile_version_id || '',
                profile_version: organizationDefaults && Number.isInteger(organizationDefaults.profile_version)
                    ? organizationDefaults.profile_version
                    : null,
                organization_name: organizationDefaults && organizationDefaults.organization_name || '',
                source: 'organization_default'
            };
    }

    /**
     * The signed reference for the open post and the change comparison
     * against it. The reference is parsed once per signed content and reused
     * for selected-block coverage and every comparison. The comparison runs
     * only while its review is open, and then only when an input it reads
     * changes: the blocks, title, excerpt, author, declarations, media or
     * license profile.
     */
    function useAuthoringReview(input) {
        const reviewApi = window.EncypherEditorReview;
        const editor = input.editor;
        const [comparisonOpen, setComparisonOpen] = useState(false);
        // Each status read rebuilds an identical review. Keep the earlier
        // object so nothing keyed on the review recomputes.
        const reviewCache = useRef({ source: null, key: null, review: null });
        if (reviewCache.current.source !== input.editorReview) {
            const key = reviewApi && typeof reviewApi.stable === 'function' ? reviewApi.stable(input.editorReview) : null;
            if (key === null || key !== reviewCache.current.key) {
                reviewCache.current.review = input.editorReview;
                reviewCache.current.key = key;
            }
            reviewCache.current.source = input.editorReview;
        }
        const review = reviewCache.current.review;
        const referenceContent = review && review.available && review.reference ? review.reference.content : '';
        const reference = useMemo(function () {
            return reviewApi && typeof reviewApi.prepareReference === 'function'
                ? reviewApi.prepareReference({ content: referenceContent, parseBlocks: parseBlocks, serializeBlock: serializedBlock })
                : { content: referenceContent, blocks: referenceContent ? parseBlocks(referenceContent) : [] };
        }, [reviewApi, referenceContent]);
        const comparison = useMemo(function () {
            if (!reviewApi || !review || !review.available) {
                return {
                    available: false,
                    reason: reviewApi && review ? review.reason : 'review_helper_unavailable',
                    blockChanges: [],
                    declarationChanges: [],
                    assetChanges: [],
                    documentChanges: [],
                    profile: {}
                };
            }
            if (!comparisonOpen) return { available: true, deferred: true, reason: review.reason };
            return reviewApi.compareAuthoring({
                editorReview: review,
                preparedReference: reference,
                current: {
                    content: input.currentContent,
                    title: editor.title,
                    excerpt: editor.excerpt,
                    author_name: editor.authorName,
                    meta: editor.meta,
                    media: input.mediaReference
                },
                currentBlocks: input.currentBlocks,
                currentProfile: input.currentProfile,
                parseBlocks: parseBlocks,
                serializeBlock: serializedBlock
            });
        }, [
            reviewApi, review, reference, comparisonOpen, input.currentBlocks, input.currentContent,
            editor.title, editor.excerpt, editor.authorName, editor.meta, input.mediaReference, input.currentProfile
        ]);
        return { referenceBlocks: reference.blocks, comparison: comparison, setComparisonOpen: setComparisonOpen };
    }

    /** The selected media's Encypher status and its original-file credit and source. */
    function renderSelectedMediaHint(props) {
            const { editor, selectedMediaItem, selectedMediaId, declarationEmpty, editPost } = props;
            const selectedMediaRecord = selectedMediaItem ? selectedMediaItem.record : null;
            const mediaHints = window.EncypherMediaHints;
            const record = selectedMediaRecord;
            if (!mediaHints || typeof mediaHints.projectionFor !== 'function' || !record) {
                return null;
            }
            const item = selectedMediaItem || {};
            const intake = item.intake || { state: 'loading', rows: [], suggestions: {}, warnings: [], instanceId: '', licenseTerms: '' };
            const hint = mediaHints.projectionFor(record, item.status);
            if (!hint || !hint.stateLabel) return null;
            const detailRows = Array.isArray(hint.details) ? hint.details.filter(Boolean) : [];
            const suggestionButtons = [
                ['credit_line', '_encypher_credit_line', __('Apply credit to article', 'encypher-provenance')],
                ['source', '_encypher_source', __('Apply source to article', 'encypher-provenance')]
            ].map(function (setting) {
                const value = String(intake.suggestions && intake.suggestions[setting[0]] || '');
                if (!value) return null;
                const existing = String(editor.meta[setting[1]] || '');
                return wp.element.createElement(Button, {
                    key: setting[0],
                    variant: 'secondary',
                    isSmall: true,
                    disabled: Boolean(existing.trim()),
                    onClick: function () {
                        if (!declarationEmpty(setting[1])) return;
                        const patch = {};
                        patch[setting[1]] = value;
                        editPost({ meta: patch });
                    }
                }, existing.trim() ? __('Article field already has a value', 'encypher-provenance') : setting[2]);
            }).filter(Boolean);
            const visibleSourceRows = intake.rows.filter(function (row) {
                return ['instance', 'signer'].indexOf(row.id) === -1;
            });
            const stateCopy = intake.state === 'verified'
                ? __('The signature and link to this file were verified. Signer trust was not checked. You may copy a credit or source value to the whole article.', 'encypher-provenance')
                : (intake.state === 'unverified'
                    ? __('Not verified. These values are claims from the file and cannot be copied automatically.', 'encypher-provenance')
                    : (intake.state === 'absent'
                        ? __('No signed source record was found in the original file.', 'encypher-provenance')
                        : (intake.state === 'loading'
                            ? __('Encypher is still checking this file.', 'encypher-provenance')
                            : __('The check is unavailable for the current file. Any values shown are the last recorded ones, not a current result.', 'encypher-provenance'))));
            const signingStatus = window.EncypherMediaSigningStatus;
            const refreshable = MEDIA_REFRESHABLE_STATES.indexOf(String(item.state || '')) !== -1
                && signingStatus
                && typeof signingStatus.refresh === 'function';
            const refreshAction = refreshable
                ? wp.element.createElement('div', { className: 'encypher-media-hint-panel__actions' },
                    wp.element.createElement(Button, {
                        className: 'encypher-refresh-media-status',
                        variant: 'secondary',
                        isSmall: true,
                        onClick: function () {
                            const request = signingStatus.refresh(selectedMediaId);
                            if (request && typeof request.catch === 'function') request.catch(function () {});
                        }
                    }, __('Check this file again', 'encypher-provenance')))
                : null;
            return wp.element.createElement('aside', {
                className: 'encypher-media-hint-panel',
                'aria-label': __('Selected media Encypher status', 'encypher-provenance')
            },
            wp.element.createElement('p', { className: 'encypher-media-hint-panel__state' }, hint.stateLabel),
            hint.nextAction ? wp.element.createElement('p', { className: 'encypher-media-hint-panel__next-action' }, hint.nextAction) : null,
            refreshAction,
            wp.element.createElement('section', {
                className: 'encypher-source-intake',
                'data-encypher-source-intake-state': intake.state
            },
                wp.element.createElement('h4', null, __('Original file credit and source', 'encypher-provenance')),
                wp.element.createElement('p', { className: 'description encypher-source-intake__qualifier' }, stateCopy),
                renderRows(visibleSourceRows, 'encypher-rights-preview encypher-source-intake__rows'),
                intake.warnings.map(function (warning, index) {
                    return wp.element.createElement(Notice, { key: index, status: 'warning', isDismissible: false }, warning);
                }),
                suggestionButtons.length ? wp.element.createElement('div', { className: 'encypher-source-intake__actions' }, suggestionButtons) : null,
                suggestionButtons.length ? wp.element.createElement('p', { className: 'description' },
                    __('These actions copy a verified value to an empty whole-article field. They do not change the original-file evidence.', 'encypher-provenance')) : null,
                detailRows.length ? wp.element.createElement('details', { className: 'encypher-media-hint-panel__details' },
                    wp.element.createElement('summary', null, __('Technical details', 'encypher-provenance')),
                    wp.element.createElement('ul', null, detailRows.map(function (detail, index) {
                        return wp.element.createElement('li', { key: index }, String(detail));
                    }))) : null));
    }

    function renderPrePublish(props) {
            const { postId, isPublished, facts, phase, loading, statusLoadFailed, licenseLabel, sourceDeclaration, mediaSummary, readinessReview } = props;
            if (!PluginPrePublishPanel || !postId) return null;
            return wp.element.createElement(PluginPrePublishPanel, {
                name: 'encypher-protection-preview',
                title: isPublished ? __('What happens when you update', 'encypher-provenance') : __('What happens when you publish', 'encypher-provenance'),
                className: 'encypher-prepublish-panel',
                initialOpen: true
            },
                wp.element.createElement('section', {
                    className: 'encypher-prepublish',
                    'data-encypher-provenance-state': facts.provenance_state,
                    'data-encypher-assurance-state': facts.assurance_state,
                    'data-encypher-display-state': facts.display_state,
                    'data-encypher-publish-phase': phase,
                    'aria-busy': loading ? 'true' : 'false'
                },
                wp.element.createElement('dl', { className: 'encypher-fact-list' }, prePublishRows(
                    facts,
                    licenseLabel,
                    sourceDeclaration,
                    mediaSummary,
                    isPublished,
                    loading || statusLoadFailed
                ).map(function (row) {
                    return wp.element.createElement('div', { key: row.key, className: 'encypher-fact-list__row', 'data-encypher-prepublish-fact': row.key }, wp.element.createElement('dt', null, row.label), wp.element.createElement('dd', null, row.value));
                })),
                readinessReview(true)));
    }

    function truthLabel(value, positive, negative) {
        if (value === true) return positive;
        if (value === false) return negative;
        return __('Unknown', 'encypher-provenance');
    }

    function describeDisclosureScope(rawScope, disclosureBlockLabels, mediaById) {
            const scope = String(rawScope || '');
            if (scope.toLowerCase() === 'article') return __('Article', 'encypher-provenance');
            const block = scope.match(/^block:([^:]+)(?::.*)?$/);
            if (block) {
                return disclosureBlockLabels[block[1]]
                    ? sprintf(/* translators: %s is the section name. */ __('Section: %s', 'encypher-provenance'), disclosureBlockLabels[block[1]])
                    : __('Article section', 'encypher-provenance');
            }
            const asset = scope.match(/^asset:(\d+)(?::(.*))?$/);
            if (asset) {
                const item = mediaById[Number(asset[1])] || null;
                if (asset[2] === 'source-record') {
                    return item && item.label
                        ? sprintf(/* translators: %s is the original file label. */ __('Original file: %s', 'encypher-provenance'), item.label)
                        : __('Original file metadata', 'encypher-provenance');
                }
                return item && item.label
                    ? sprintf(/* translators: %s is the media item label. */ __('Media: %s', 'encypher-provenance'), item.label)
                    : __('Article media', 'encypher-provenance');
            }
            return __('Article provenance data', 'encypher-provenance');
    }

    function renderPublicInformationReview(previewReview, mediaById) {
            const { previewState, previewIsFresh, requestPreviewOnOpen, loadEditorPreview } = previewReview;
            const disclosureScopeLabel = function (rawScope) {
                return describeDisclosureScope(rawScope, previewReview.disclosureBlockLabels, mediaById);
            };
            const preview = previewIsFresh ? previewState.data : null;
            const rows = preview && preview.available ? preview.disclosure.rows : [];
            return wp.element.createElement('details', {
                className: 'encypher-public-information',
                onToggle: requestPreviewOnOpen
            },
            wp.element.createElement('summary', null, __('Review public information', 'encypher-provenance')),
            wp.element.createElement('div', { className: 'encypher-public-information__body' },
                previewState.status === 'loading'
                    ? wp.element.createElement('p', { className: 'description', role: 'status' }, __('Preparing a preview from the current unsaved article...', 'encypher-provenance'))
                    : null,
                previewState.status === 'stale' || (previewState.data && !previewIsFresh)
                    ? wp.element.createElement('p', { className: 'description encypher-preview-stale', role: 'status' },
                        __('The article or selected scope changed. Refresh before relying on this preview.', 'encypher-provenance'))
                    : null,
                previewState.status === 'error'
                    ? wp.element.createElement('p', { className: 'description encypher-preview-unavailable', role: 'status' },
                        __('The public-information preview is unavailable. No article data was saved or signed.', 'encypher-provenance'))
                    : null,
                preview && !preview.available
                    ? wp.element.createElement('p', { className: 'description encypher-preview-unavailable', role: 'status' },
                        __('Public information cannot be previewed from the current server record.', 'encypher-provenance'))
                    : null,
                preview && preview.available
                    ? wp.element.createElement('p', { className: 'description encypher-disclosure-boundary' },
                        __('This table covers supported provenance metadata for the article, blocks, and media. It is not a full privacy audit of article text, media bytes, signer certificates, or other WordPress data.', 'encypher-provenance'))
                    : null,
                preview && preview.available && !rows.length
                    ? wp.element.createElement('p', { className: 'description' },
                        __('No supported public fields are included for the current article and scope.', 'encypher-provenance'))
                    : null,
                rows.length ? wp.element.createElement('ul', { className: 'encypher-disclosure-rows' }, rows.map(function (row, index) {
                    return wp.element.createElement('li', {
                        key: row.scope + ':' + row.field + ':' + index,
                        'data-encypher-disclosure-scope': row.scope,
                        'data-encypher-included': row.included === null ? 'unknown' : String(row.included),
                        'data-encypher-shown': row.shown === null ? 'unknown' : String(row.shown)
                    },
                    wp.element.createElement('strong', null, sprintf(__('%1$s: %2$s', 'encypher-provenance'), disclosureScopeLabel(row.scope), row.field)),
                    wp.element.createElement('span', { className: 'encypher-disclosure-value' }, row.value || __('No value', 'encypher-provenance')),
                    wp.element.createElement('span', { className: 'encypher-disclosure-state' },
                        sprintf(
                            /* translators: %1$s and %2$s are Yes, No or Unknown for signed-record inclusion and reader-summary visibility. */ __('Included in signed record: %1$s. Shown in reader summary: %2$s.', 'encypher-provenance'),
                            truthLabel(row.included, __('Yes', 'encypher-provenance'), __('No', 'encypher-provenance')),
                            truthLabel(row.shown, __('Yes', 'encypher-provenance'), __('No', 'encypher-provenance'))
                        )));
                })) : null,
                preview && preview.available && preview.disclosure.warnings.length
                    ? wp.element.createElement('ul', { className: 'encypher-disclosure-warnings' }, preview.disclosure.warnings.map(function (warning, index) {
                        return wp.element.createElement('li', { key: index }, warning);
                    }))
                    : null,
                preview && preview.available
                    ? wp.element.createElement('p', { className: 'description' },
                        __('Original files may already contain their own disclosed source records. Those source records stay separate from this site\'s declarations. Hiding a reader-summary field does not remove records that were already distributed.', 'encypher-provenance'))
                    : null,
                preview && preview.available
                    ? wp.element.createElement('p', { className: 'description encypher-editorial-warning' },
                        __('Changing these settings affects a future signed version only. Records already distributed cannot be taken back by editing this article.', 'encypher-provenance'))
                    : null,
                wp.element.createElement('p', { className: 'description' },
                    __('Previewing does not save, publish, or sign the article.', 'encypher-provenance')),
                wp.element.createElement(Button, {
                    className: 'encypher-refresh-public-information',
                    variant: 'secondary',
                    isSmall: true,
                    disabled: previewState.status === 'loading',
                    onClick: function () { loadEditorPreview(false); }
                }, previewState.status === 'loading'
                    ? __('Preparing preview...', 'encypher-provenance')
                    : (previewIsFresh ? __('Refresh public information', 'encypher-provenance') : __('Load public information', 'encypher-provenance')))));
    }

    function renderRightsControls(props) {
            const { rightsTemplate, licenseOptions, selectArticleLicense } = props;
            const { catalogApi, catalogState, organizationDefaults, catalogRefreshing, refreshCatalog } = props.catalog;
            const detailChildren = [];
            if (catalogState && catalogState.available === false) {
                detailChildren.push(wp.element.createElement('p', {
                    key: 'catalog-unavailable',
                    className: 'description'
                }, rightsTemplate
                    ? __('License details are unavailable. Your saved choice is unchanged, but its permission decisions cannot be verified here.', 'encypher-provenance')
                    : __('License templates are unavailable. The organization default is checked separately below.', 'encypher-provenance')));
            } else if (catalogState && catalogState.stale === true) {
                detailChildren.push(wp.element.createElement('p', {
                    key: 'catalog-stale',
                    className: 'description'
                }, __('These may be older license details. Refresh to check for changes.', 'encypher-provenance')));
            }
            if (!rightsTemplate) {
                detailChildren.push(wp.element.createElement('h4', { key: 'default-title' }, __('Organization default', 'encypher-provenance')));
                if (!organizationDefaults) {
                    detailChildren.push(wp.element.createElement('p', { key: 'default-loading', className: 'description' }, __('Checking the organization default...', 'encypher-provenance')));
                } else if (organizationDefaults.available !== true) {
                    detailChildren.push(wp.element.createElement('p', { key: 'default-unavailable', className: 'description' },
                        __('The organization default could not be loaded. Your saved selection is unchanged, but its permission decisions are unknown. Retry to check again.', 'encypher-provenance')));
                } else {
                    detailChildren.push(renderRows(catalogApi.organizationDefaultRows(organizationDefaults), 'encypher-rights-preview encypher-organization-default-preview'));
                }
            } else if (!catalogState || catalogState.available !== false) {
                detailChildren.push(renderRows(catalogApi && catalogApi.previewRows
                    ? catalogApi.previewRows(rightsTemplate)
                    : [], 'encypher-rights-preview'));
            }
            detailChildren.push(wp.element.createElement('p', {
                key: 'latest-at-sign',
                className: 'description encypher-rights-version-disclosure'
            }, __('These are the current terms. Encypher records the exact terms used when it signs.', 'encypher-provenance')));
            detailChildren.push(wp.element.createElement(Button, {
                key: 'refresh',
                className: 'encypher-refresh-license-catalog',
                variant: 'secondary',
                isSmall: true,
                disabled: catalogRefreshing,
                onClick: refreshCatalog
            }, catalogRefreshing
                ? __('Refreshing...', 'encypher-provenance')
                : ((catalogState && catalogState.available === false)
                    || (!rightsTemplate && organizationDefaults && organizationDefaults.available !== true)
                    ? __('Retry rights information', 'encypher-provenance')
                    : __('Refresh license details', 'encypher-provenance'))));
            detailChildren.push(wp.element.createElement('p', {
                key: 'dashboard',
                className: 'encypher-rights-dashboard-link'
            }, wp.element.createElement('a', {
                href: RIGHTS_TEMPLATES_URL,
                target: '_blank',
                rel: 'noopener noreferrer'
            }, __('Manage licenses in Encypher', 'encypher-provenance'))));
            return wp.element.createElement('div', {
                id: 'encypher-sidebar-rights',
                className: 'encypher-document-rights'
            },
            wp.element.createElement(SelectControl, {
                label: __('Article license', 'encypher-provenance'),
                help: __('Used throughout the article unless a block or file has its own license.', 'encypher-provenance'),
                value: rightsTemplate,
                options: licenseOptions,
                onChange: selectArticleLicense
            }),
            wp.element.createElement('details', { className: 'encypher-license-details' },
                wp.element.createElement('summary', null, __('License details and management', 'encypher-provenance')),
                wp.element.createElement('div', { className: 'encypher-document-rights__body' }, detailChildren)));
    }

    /** The signing identities this author may choose, and whether the saved one is still available. */
    function identityModel(editor) {
        const identityProfiles = Array.isArray((window.EncypherProvenanceConfig || {}).alternateIdentityProfiles)
            ? (window.EncypherProvenanceConfig || {}).alternateIdentityProfiles
            : [];
        const savedIdentityProfile = String(editor.meta._encypher_identity_profile_id || '');
        const defaultIdentity = (window.EncypherProvenanceConfig || {}).defaultIdentityProfile;
        const identityOptions = [{
            value: '',
            label: defaultIdentity && defaultIdentity.label
                ? sprintf(/* translators: %s describes the organization default rights. */ __('Organization default: %s', 'encypher-provenance'), defaultIdentity.label)
                : __('Organization default', 'encypher-provenance')
        }];
        identityProfiles.forEach(function (profile) {
            if (!profile || profile.authorized !== true || !profile.id) return;
            identityOptions.push({
                value: String(profile.id),
                label: String(profile.label || profile.organizationName || __('Authorized identity', 'encypher-provenance'))
            });
        });
        if (savedIdentityProfile && !identityOptions.some(function (option) { return option.value === savedIdentityProfile; })) {
            identityOptions.push({
                value: savedIdentityProfile,
                label: __('Saved identity (unavailable)', 'encypher-provenance'),
                disabled: true
            });
        }
        const identityAvailable = savedIdentityProfile
            ? identityOptions.some(function (option) { return option.value === savedIdentityProfile && option.disabled !== true; })
            : true; // Blank delegates to the server default; connection readiness is checked separately.
        return {
            savedIdentityProfile: savedIdentityProfile,
            identityOptions: identityOptions,
            identityAvailable: identityAvailable
        };
    }

    function findingAction(finding, selectOverviewBlock) {
            if (finding.action === 'setup') {
                const setupUrl = siteSetupUrl();
                return setupUrl
                    ? wp.element.createElement('a', {
                        className: 'components-button is-secondary encypher-setup-link',
                        href: setupUrl
                    }, __('Connect this site', 'encypher-provenance'))
                    : null;
            }
            if (finding.action === 'select' && finding.clientId) {
                return wp.element.createElement(Button, {
                    variant: 'secondary',
                    isSmall: true,
                    onClick: function () { selectOverviewBlock(finding.clientId); }
                }, __('Select block', 'encypher-provenance'));
            }
            if (finding.action === 'identity') {
                return wp.element.createElement(Button, {
                    className: 'encypher-review-identity',
                    variant: 'secondary',
                    isSmall: true,
                    onClick: function () { openSidebar('identity'); }
                }, __('Choose signing identity', 'encypher-provenance'));
            }
            if (finding.action === 'metadata' || finding.action === 'rights') {
                return wp.element.createElement(Button, {
                    variant: 'secondary',
                    isSmall: true,
                    onClick: function () { openSidebar(finding.action); }
                }, finding.action === 'metadata'
                    ? __('Review article details', 'encypher-provenance')
                    : __('Choose article license', 'encypher-provenance'));
            }
            if (finding.action === 'status') {
                return wp.element.createElement(Button, {
                    variant: 'secondary',
                    isSmall: true,
                    onClick: function () { openSidebar('outcome'); }
                }, __('Open recovery controls', 'encypher-provenance'));
            }
            return null;
    }

    function permissionLabel(key) {
        return {
            ai_training: __('AI training', 'encypher-provenance'),
            ai_inference: __('AI inference / RAG', 'encypher-provenance'),
            data_mining: __('Data mining / indexing', 'encypher-provenance')
        }[key] || String(key || __('Permission', 'encypher-provenance')).replace(/[_-]+/g, ' ');
    }

    function permissionDecisionLabel(value) {
        const reviewApi = window.EncypherEditorReview;
        return reviewApi && typeof reviewApi.permissionValueLabel === 'function'
            ? reviewApi.permissionValueLabel(value)
            : __('Not specified', 'encypher-provenance');
    }

    function renderPermissionReview(previewReview) {
            const { previewState, previewIsFresh, requestPermissionPreviewOnOpen, rightsCapturing, rightsChoiceMatchesSaved, captureRightsReview, loadEditorPreview } = previewReview;
            const preview = previewIsFresh ? previewState.data : null;
            const review = preview ? preview.rights_review : null;
            const currentKnown = review && review.current_permissions
                && Object.keys(review.current_permissions).length > 0;
            const baselineKnown = review && review.reviewed_permissions
                && Object.keys(review.reviewed_permissions).length > 0;
            const rightsRequested = review && review.reason !== 'not_requested';
            return wp.element.createElement('details', {
                className: 'encypher-permission-review',
                'data-encypher-rights-source': review ? review.source : '',
                onToggle: requestPermissionPreviewOnOpen
            },
            wp.element.createElement('summary', null, review && review.available
                ? sprintf(/* translators: %d is the number of article permission changes. */ _n('Article permission review: %d change', 'Article permission review: %d changes', review.changes.length, 'encypher-provenance'), review.changes.length)
                : __('Article permission review', 'encypher-provenance')),
            wp.element.createElement('div', { className: 'encypher-permission-review__body' },
                wp.element.createElement('p', { className: 'description' },
                    __('Scope: current article permission decisions.', 'encypher-provenance')),
                previewState.status === 'loading'
                    ? wp.element.createElement('p', { className: 'description', role: 'status' }, __('Checking current permission decisions...', 'encypher-provenance'))
                    : null,
                previewState.status === 'stale' || (previewState.data && !previewIsFresh)
                    ? wp.element.createElement('p', { className: 'description encypher-preview-stale', role: 'status' },
                        __('The article or selected scope changed. Refresh the review before relying on it.', 'encypher-provenance'))
                    : null,
                previewState.status === 'error' && !review
                    ? wp.element.createElement('p', { className: 'description', role: 'status' },
                        __('Permission review is unavailable.', 'encypher-provenance'))
                    : null,
                review && !rightsRequested
                    ? wp.element.createElement('p', { className: 'description' },
                        __('Open this review to check current permission decisions and review history.', 'encypher-provenance'))
                    : null,
                review && rightsRequested && !review.available && !currentKnown
                    ? wp.element.createElement('p', { className: 'description' },
                        __('Current permission decisions are unavailable.', 'encypher-provenance'))
                    : null,
                review && rightsRequested && !review.available && currentKnown && !baselineKnown
                    ? wp.element.createElement('p', { className: 'description' },
                        __('No earlier permission review is available, so changes cannot be compared.', 'encypher-provenance'))
                    : null,
                review && rightsRequested && !review.available && currentKnown && baselineKnown
                    ? wp.element.createElement('p', { className: 'description' },
                        __('The permission comparison is unavailable.', 'encypher-provenance'))
                    : null,
                review && review.available && review.reviewed_at
                    ? wp.element.createElement('p', { className: 'description' },
                        sprintf(/* translators: %s is the date and time of the earlier permission review. */ __('Compared with decisions reviewed on %s.', 'encypher-provenance'), review.reviewed_at))
                    : null,
                review && review.available && review.changes.length
                    ? wp.element.createElement('ul', { className: 'encypher-permission-changes' }, review.changes.map(function (change) {
                        return wp.element.createElement('li', { key: change.key, 'data-encypher-permission': change.key },
                            wp.element.createElement('strong', null, permissionLabel(change.key)),
                            wp.element.createElement('span', null, sprintf(/* translators: %s is the previous permission decision. */ __('Before: %s', 'encypher-provenance'), permissionDecisionLabel(change.before))),
                            wp.element.createElement('span', null, sprintf(/* translators: %s is the current permission decision. */ __('Now: %s', 'encypher-provenance'), permissionDecisionLabel(change.after))));
                    }))
                    : null,
                review && review.available && !review.changes.length
                    ? wp.element.createElement('p', null, __('No permission changes were found since that review.', 'encypher-provenance'))
                    : null,
                wp.element.createElement('p', { className: 'description' },
                    __('If this article is scheduled, Encypher uses the terms available when it signs.', 'encypher-provenance')),
                wp.element.createElement('p', { className: 'description' },
                    __('Changes in the current article remain separate from the last-signed-version comparison below.', 'encypher-provenance')),
                preview && rightsRequested && preview.handoff.can_edit_article
                    ? wp.element.createElement(wp.element.Fragment, null,
                        wp.element.createElement(Button, {
                            className: 'encypher-capture-rights-review',
                            variant: 'secondary',
                            isSmall: true,
                            disabled: rightsCapturing || !rightsChoiceMatchesSaved,
                            onClick: captureRightsReview
                        }, rightsCapturing
                            ? __('Recording review...', 'encypher-provenance')
                            : __('Save current decisions for comparison', 'encypher-provenance')),
                        !rightsChoiceMatchesSaved
                            ? wp.element.createElement('p', { className: 'description encypher-rights-review-save-required' },
                                __('Save the article license choice before saving this permission review.', 'encypher-provenance'))
                            : null)
                    : null,
                previewState.error === 'rights_review_capture_failed'
                    ? wp.element.createElement('p', { className: 'description', role: 'status' },
                        __('The permission review was not saved. Your article and rights choices were not changed.', 'encypher-provenance'))
                    : null,
                previewState.error === 'editor_preview_rights_failed'
                    ? wp.element.createElement('p', { className: 'description', role: 'status' },
                        __('Current permission decisions could not be refreshed. The last known comparison, if any, remains shown.', 'encypher-provenance'))
                    : null,
                wp.element.createElement(Button, {
                    className: 'encypher-refresh-permission-review',
                    variant: 'secondary',
                    isSmall: true,
                    disabled: previewState.status === 'loading',
                    onClick: function () { loadEditorPreview(true); }
                }, review ? __('Refresh permission review', 'encypher-provenance') : __('Load permission review', 'encypher-provenance'))));
    }

    /** A support summary for the first blocker, to copy or download for the responsible role. */
    function renderBlockerHandoff(props) {
        const { previewState, previewIsFresh, requestPreviewOnOpen, loadEditorPreview, handoffStatus, setHandoffStatus } = props.preview;
        const { facts, statusLoadFailed, isPublished, scopeName, nextConsequence } = props;
        const safeHandoffText = function (blocker, responsibleRole, affectedScope) {
            const preview = previewIsFresh ? previewState.data : null;
            const articleUrl = safeHttpUrl(preview && preview.handoff.article_url);
            const lines = [
                __('Encypher publishing support summary', 'encypher-provenance'),
                sprintf(/* translators: %s describes the scope of the signing issue. */ __('Scope: %s', 'encypher-provenance'), affectedScope || scopeName),
                sprintf(__('Known blocker: %s', 'encypher-provenance'), blocker),
                sprintf(/* translators: %s names the person or role responsible for resolving the issue. */ __('Responsible role: %s', 'encypher-provenance'), responsibleRole),
                sprintf(/* translators: %s describes what will happen when the article is published. */ __('Publish consequence: %s', 'encypher-provenance'), nextConsequence.message)
            ];
            if (articleUrl) lines.push(sprintf(/* translators: %s is the article URL. */ __('Article link: %s', 'encypher-provenance'), articleUrl));
            lines.push(__('This summary contains no article content, credentials, or diagnostic secrets.', 'encypher-provenance'));
            return Array.from(lines.join('\n')).slice(0, 2048).join('');
        };
        const copyHandoff = function (text) {
            let copied = Promise.reject(new Error('clipboard_unavailable'));
            try {
                if (typeof navigator !== 'undefined'
                    && navigator.clipboard
                    && typeof navigator.clipboard.writeText === 'function') {
                    copied = navigator.clipboard.writeText(text);
                }
            } catch (error) {
                copied = Promise.reject(error);
            }
            copied.then(function () {
                setHandoffStatus('copied');
            }).catch(function () {
                let field = null;
                const previousFocus = document.activeElement;
                let ok = false;
                try {
                    field = document.createElement('textarea');
                    field.value = text;
                    field.setAttribute('readonly', 'readonly');
                    field.style.position = 'fixed';
                    field.style.opacity = '0';
                    document.body.appendChild(field);
                    field.select();
                    ok = document.execCommand('copy');
                } catch (error) {
                    ok = false;
                } finally {
                    if (field && field.parentNode) field.parentNode.removeChild(field);
                    if (previousFocus && typeof previousFocus.focus === 'function') previousFocus.focus();
                }
                setHandoffStatus(ok ? 'copied' : 'copy_failed');
            });
        };
        const downloadHandoff = function (text) {
            let url = '';
            let link = null;
            try {
                const blob = new Blob([text], { type: 'text/plain;charset=utf-8' });
                url = window.URL.createObjectURL(blob);
                link = document.createElement('a');
                link.href = url;
                link.download = 'encypher-publishing-support-summary.txt';
                document.body.appendChild(link);
                link.click();
                setHandoffStatus('downloaded');
            } catch (error) {
                setHandoffStatus('download_failed');
            } finally {
                if (link && link.parentNode) link.parentNode.removeChild(link);
                if (url) window.setTimeout(function () { window.URL.revokeObjectURL(url); }, 0);
            }
        };
        const blockerHandoff = function (issues, outcomeOwnsStatusFailure) {
            if (!issues.length && !outcomeOwnsStatusFailure) return null;
            const preview = previewIsFresh ? previewState.data : null;
            const handoff = preview ? preview.handoff : null;
            const firstIssue = outcomeOwnsStatusFailure ? null : (issues[0] || null);
            const blocker = outcomeOwnsStatusFailure
                ? (statusLoadFailed
                    ? __('Current Encypher status could not be loaded.', 'encypher-provenance')
                    : statusPresentation(facts, isPublished).slice(1).join(': '))
                : firstIssue.message;
            const organizationRole = firstIssue && ['rights', 'identity'].indexOf(firstIssue.action) !== -1;
            const siteAdministrationRole = !firstIssue
                || ['setup', 'status'].indexOf(firstIssue.action) !== -1;
            const responsibleRole = organizationRole
                ? __('an authorized organization rights manager, with a WordPress administrator if site changes are needed', 'encypher-provenance')
                : (siteAdministrationRole
                    ? __('a WordPress site administrator', 'encypher-provenance')
                    : __('a WordPress editor who can update the affected article or asset', 'encypher-provenance'));
            const affected = firstIssue && firstIssue.affected && firstIssue.affected[0];
            const affectedScope = affected && affected.label
                ? sprintf(/* translators: %1$s describes the editing scope; %2$s names the affected item. */ __('%1$s; affected item: %2$s', 'encypher-provenance'), scopeName, affected.label)
                : scopeName;
            const text = handoff && handoff.can_manage_site === false
                ? safeHandoffText(blocker, responsibleRole, affectedScope)
                : '';
            return wp.element.createElement('details', {
                className: 'encypher-blocker-handoff',
                onToggle: requestPreviewOnOpen
            },
            wp.element.createElement('summary', null, __('Prepare a support summary', 'encypher-provenance')),
            wp.element.createElement('div', { className: 'encypher-blocker-handoff__body' },
                !handoff ? wp.element.createElement('p', { className: 'description' },
                    __('Load the available recovery options for your role.', 'encypher-provenance')) : null,
                handoff && handoff.can_manage_site
                    ? wp.element.createElement('p', { className: 'description' },
                        __('You can manage this WordPress site. Organization terms and rights policy still belong to an authorized organization rights manager.', 'encypher-provenance'))
                    : null,
                handoff && handoff.can_manage_site
                    ? [
                        ['setup_url', __('Open site setup', 'encypher-provenance')],
                        ['support_url', __('Open support', 'encypher-provenance')]
                    ].map(function (item) {
                        const url = safeHttpUrl(handoff[item[0]]);
                        return url ? wp.element.createElement('a', {
                            key: item[0],
                            className: 'components-button is-secondary ' + (item[0] === 'setup_url' ? 'encypher-handoff-setup' : 'encypher-handoff-support'),
                            href: url
                        }, item[1]) : null;
                    })
                    : null,
                handoff && !handoff.can_manage_site
                    ? wp.element.createElement('p', { className: 'description' },
                        __('You cannot change site setup from this screen. Copy or download this short support summary and send it to the responsible person.', 'encypher-provenance'))
                    : null,
                text ? wp.element.createElement('div', { className: 'encypher-handoff-actions' },
                    wp.element.createElement(Button, {
                        className: 'encypher-copy-handoff',
                        variant: 'secondary',
                        isSmall: true,
                        onClick: function () { copyHandoff(text); }
                    }, __('Copy support summary', 'encypher-provenance')),
                    wp.element.createElement(Button, {
                        className: 'encypher-download-handoff',
                        variant: 'secondary',
                        isSmall: true,
                        onClick: function () { downloadHandoff(text); }
                    }, __('Download support summary', 'encypher-provenance'))) : null,
                handoffStatus === 'copied' ? wp.element.createElement('p', { className: 'description', role: 'status' }, __('Support summary copied. Nothing was sent automatically.', 'encypher-provenance')) : null,
                handoffStatus === 'downloaded' ? wp.element.createElement('p', { className: 'description', role: 'status' }, __('Support summary downloaded to this device. Nothing was sent automatically.', 'encypher-provenance')) : null,
                handoffStatus === 'copy_failed' ? wp.element.createElement('p', { className: 'description', role: 'status' }, __('Copy failed. Download the support summary instead.', 'encypher-provenance')) : null,
                handoffStatus === 'download_failed' ? wp.element.createElement('p', { className: 'description', role: 'status' }, __('Download failed. Copy the support summary instead.', 'encypher-provenance')) : null,
                wp.element.createElement(Button, {
                    className: 'encypher-load-handoff',
                    variant: 'secondary',
                    isSmall: true,
                    disabled: previewState.status === 'loading',
                    onClick: function () { loadEditorPreview(false); }
                }, handoff ? __('Refresh recovery options', 'encypher-provenance') : __('Load recovery options', 'encypher-provenance'))));
        };
        return blockerHandoff(props.issues, props.outcomeOwnsStatusFailure);
    }

    function renderReadinessReview(props, compact) {
            const { readiness, statusLoadFailed, nextConsequence, facts, selectOverviewBlock } = props;
            const issues = readiness.filter(function (finding) {
                return finding.severity !== 'info' && !(statusLoadFailed && finding.key === 'connection-unknown');
            });
            const reminders = readiness.filter(function (finding) { return finding.severity === 'info'; });
            // On a site that is not connected the outcome already said the
            // one thing that matters. An empty "No signing issues reported"
            // under it would contradict that, so nothing is rendered.
            if (nextConsequence.kind === 'disconnected' && !issues.length && !reminders.length) {
                return null;
            }
            const outcomeOwnsStatusFailure = statusLoadFailed
                || isLiveDeliveryFailure(facts)
                || facts.assurance_state === 'failed'
                || facts.display_state === 'needs_attention';
            const renderAffected = function (finding) {
                if (!finding.affected || finding.affected.length < 2) return null;
                const remaining = finding.affected.slice(1);
                return wp.element.createElement('details', { className: 'encypher-attention-affected' },
                    wp.element.createElement('summary', null, sprintf(/* translators: %d is the number of additional affected items. */ _n('Show %d more affected item', 'Show %d more affected items', remaining.length, 'encypher-provenance'), remaining.length)),
                    wp.element.createElement('ul', null, remaining.map(function (item, index) {
                        return wp.element.createElement('li', { key: item.clientId || index },
                            wp.element.createElement('span', null, item.stateLabel
                                ? sprintf(__('%1$s: %2$s', 'encypher-provenance'), item.label, item.stateLabel)
                                : item.label),
                            item.clientId ? wp.element.createElement(Button, {
                                variant: 'secondary',
                                isSmall: true,
                                onClick: function () { selectOverviewBlock(item.clientId); }
                            }, __('Select item', 'encypher-provenance')) : null);
                    })));
            };
            const renderFinding = function (finding) {
                return wp.element.createElement('li', {
                    key: finding.key,
                    className: 'encypher-readiness-list__item encypher-readiness-list__item--' + finding.severity
                },
                wp.element.createElement('span', null, finding.message),
                findingAction(finding, selectOverviewBlock),
                renderAffected(finding));
            };
            return wp.element.createElement('section', { className: 'encypher-readiness-review' + (compact ? ' encypher-readiness-review--compact' : '') },
                compact ? null : wp.element.createElement('h2', null, issues.length || outcomeOwnsStatusFailure ? __('Needs your attention', 'encypher-provenance') : __('Signing checks', 'encypher-provenance')),
                !issues.length && (!compact || !outcomeOwnsStatusFailure) ? wp.element.createElement('p', { className: 'description encypher-attention-summary' },
                    outcomeOwnsStatusFailure
                        ? __('No additional signing issues were reported. Use the recovery controls above.', 'encypher-provenance')
                        : __('No signing issues reported.', 'encypher-provenance')) : null,
                issues.length ? wp.element.createElement('ul', { className: 'encypher-readiness-list' }, issues.map(renderFinding)) : null,
                compact && outcomeOwnsStatusFailure ? wp.element.createElement(Button, {
                    className: 'encypher-attention-open-recovery',
                    variant: 'secondary',
                    isSmall: true,
                    onClick: function () { openSidebar('outcome'); }
                }, __('Open recovery controls', 'encypher-provenance')) : null,
                reminders.length ? wp.element.createElement('details', { className: 'encypher-credit-reminders' },
                    wp.element.createElement('summary', null, __('Review license credit requirements', 'encypher-provenance')),
                    wp.element.createElement('ul', { className: 'encypher-readiness-list' }, reminders.map(renderFinding))) : null);
    }

    function renderRightsOverviewReview(props) {
            const { rightsOverview, catalogApi, selectOverviewBlock } = props;
            const catalogLabels = {
                available: __('License details loaded', 'encypher-provenance'),
                stale: __('License details may be out of date', 'encypher-provenance'),
                unavailable: __('License details unavailable', 'encypher-provenance'),
                unknown: __('License could not be resolved', 'encypher-provenance'),
                mixed: __('Different licenses apply', 'encypher-provenance'),
                checking: __('Checking media rights', 'encypher-provenance'),
                preserved_source: __('Original file rights preserved', 'encypher-provenance'),
                organization: __('Organization default', 'encypher-provenance'),
                unsupported: __('Article settings apply', 'encypher-provenance')
            };
            const evidenceLabels = {
                verified: __('Original file check passed', 'encypher-provenance'),
                unverified: __('Original file check did not pass', 'encypher-provenance'),
                unavailable: __('Original file check unavailable', 'encypher-provenance'),
                absent: __('No original-file signed record found', 'encypher-provenance'),
                loading: __('Checking the original file', 'encypher-provenance')
            };
            const rightsName = function (row) {
                const template = row.rights && row.rights.template;
                const entry = template && catalogApi && typeof catalogApi.getEntry === 'function'
                    ? catalogApi.getEntry(template)
                    : null;
                if (entry && entry.label) return entry.label;
                if (template) return __('Selected license (details unavailable)', 'encypher-provenance');
                return row.rights && row.rights.sourceLabel || catalogLabels[row.catalog] || __('License could not be confirmed', 'encypher-provenance');
            };
            const articleRow = rightsOverview[0] || null;
            const blockRows = rightsOverview.slice(1);
            const exceptions = blockRows.filter(function (row) {
                return !row.supported
                    || row.dormant
                    || ['unknown', 'mixed', 'unavailable'].indexOf(row.catalog) !== -1
                    || (row.rights && ['block', 'ancestor', 'attachment', 'attachments_effective', 'preserved_source'].indexOf(row.rights.source) !== -1);
            });
            const inherited = blockRows.filter(function (row) { return exceptions.indexOf(row) === -1; });
            const renderRightRow = function (row) {
                const name = rightsName(row);
                const evidence = row.sourceEvidence.filter(function (state, index, states) {
                    return states.indexOf(state) === index;
                }).map(function (state) {
                    return evidenceLabels[state] || __('Original file check could not be confirmed', 'encypher-provenance');
                }).join('; ');
                const content = [
                    wp.element.createElement('strong', { key: 'name' }, row.path ? sprintf(/* translators: %1$s is the item label; %2$s is its position in the article. */ __('%1$s %2$s', 'encypher-provenance'), row.label, row.path) : row.label),
                    wp.element.createElement('span', { key: 'rights' }, name),
                    wp.element.createElement('span', { key: 'source' }, row.dormant
                        ? __('Saved block license is inactive; article rights apply', 'encypher-provenance')
                        : (row.catalog === 'unsupported'
                            ? catalogLabels.unsupported
                            : (row.rights && row.rights.sourceLabel || catalogLabels[row.catalog]))),
                    evidence ? wp.element.createElement('span', { key: 'evidence' }, evidence) : null
                ];
                return wp.element.createElement('li', {
                    key: row.key,
                    className: 'encypher-rights-overview__row',
                    'data-encypher-catalog-state': row.catalog
                }, row.clientId
                    ? wp.element.createElement('button', {
                        type: 'button',
                        className: 'encypher-rights-overview__select',
                        onClick: function () { selectOverviewBlock(row.clientId); },
                        'aria-label': sprintf(/* translators: %1$s is the item label; %2$s is its article position; %3$s is its current license name. */ __('Edit %1$s %2$s. Current license: %3$s.', 'encypher-provenance'), row.label, row.path, name)
                    }, content)
                    : wp.element.createElement('div', { className: 'encypher-rights-overview__article' }, content));
            };
            const technicalRows = rightsOverview.reduce(function (rows, row) {
                const facts = [];
                if (row.blockId) facts.push(sprintf(/* translators: %s is the block identifier. */ __('block ID %s', 'encypher-provenance'), row.blockId));
                if (row.rights && row.rights.template) facts.push(sprintf(/* translators: %s is the license identifier. */ __('license ID %s', 'encypher-provenance'), row.rights.template));
                if (row.mediaIds && row.mediaIds.length) facts.push(sprintf(/* translators: %s lists the media attachment identifiers. */ __('media IDs %s', 'encypher-provenance'), row.mediaIds.join(', ')));
                if (row.sourceFacts && row.sourceFacts.length) facts.push(row.sourceFacts.join('; '));
                if (facts.length) {
                    rows.push((row.path ? row.label + ' ' + row.path : row.label) + ': ' + facts.join('; '));
                }
                return rows;
            }, []);
            return wp.element.createElement('details', { className: 'encypher-rights-overview' },
                wp.element.createElement('summary', null, exceptions.length
                    ? sprintf(/* translators: %d is the number of article rights exceptions. */ _n('Rights across this article: %d exception', 'Rights across this article: %d exceptions', exceptions.length, 'encypher-provenance'), exceptions.length)
                    : __('Rights across this article: no block exceptions', 'encypher-provenance')),
                wp.element.createElement('div', { className: 'encypher-rights-overview__body' },
                    wp.element.createElement('p', { className: 'description' },
                        __('Read-only report. Choose an item to edit it; opening this report never changes rights.', 'encypher-provenance')),
                    articleRow ? wp.element.createElement('div', { className: 'encypher-rights-overview__default' },
                        wp.element.createElement('strong', null, __('Article default', 'encypher-provenance')),
                        wp.element.createElement('span', null, rightsName(articleRow))) : null,
                    exceptions.length ? wp.element.createElement('h4', null, __('Exceptions and unresolved items', 'encypher-provenance')) : null,
                    exceptions.length ? wp.element.createElement('ul', { className: 'encypher-rights-overview__list' }, exceptions.map(renderRightRow)) : null,
                    inherited.length ? wp.element.createElement('h4', null, __('Items using inherited rights', 'encypher-provenance')) : null,
                    inherited.length ? wp.element.createElement('ul', { className: 'encypher-rights-overview__list' }, inherited.map(renderRightRow)) : null,
                    technicalRows.length ? wp.element.createElement('details', { className: 'encypher-technical-details' },
                        wp.element.createElement('summary', null, __('Technical details', 'encypher-provenance')),
                        wp.element.createElement('ul', { className: 'encypher-technical-list' }, technicalRows.map(function (row, index) {
                            return wp.element.createElement('li', { key: index }, row);
                        }))) : null));
    }

    function renderArticleControls(props) {
            const {
                editor, editPost, editorialRecord, articleDefaults, articleEffective, includeEditorialMetadata, readerPolicy,
                excerptCitation, declarationEmpty, savedIdentityProfile, identityOptions, rightsControls, publicInformationReview
            } = props;
            const saveArticleRecord = function (next) {
                editPost({ meta: { _encypher_editorial_metadata: JSON.stringify(next) } });
            };
            const updateArticleField = function (field, rawValue) {
                const next = Object.assign({}, editorialRecord, { schema_version: 1 });
                const value = cleanFieldValue(field, rawValue, true);
                if (value === null) delete next[field]; else next[field] = value;
                saveArticleRecord(next);
            };
            const metadataFields = ARTICLE_FIELD_CONTROLS.map(function (field) {
                const storedValue = fieldText(field.key, editorialRecord[field.key]);
                const inheritedValue = fieldText(field.key, articleDefaults[field.key]);
                const Control = field.textarea ? TextareaControl : TextControl;
                return wp.element.createElement(Control, {
                    key: field.key,
                    label: field.label,
                    value: storedValue,
                    placeholder: inheritedValue ? sprintf(/* translators: %s is the inherited value or rights description. */ __('Inherited: %s', 'encypher-provenance'), inheritedValue) : '',
                    help: storedValue
                        ? __('This value replaces the WordPress default.', 'encypher-provenance')
                        : (inheritedValue
                            ? sprintf(/* translators: %s is the value or rights description inherited from WordPress. */ __('Inherited from WordPress: %s', 'encypher-provenance'), inheritedValue)
                            : __('No inherited value.', 'encypher-provenance')),
                    rows: field.textarea ? 3 : undefined,
                    onChange: function (value) { updateArticleField(field.key, value); }
                });
            });
            const publicField = function (field) {
                const value = String(editor.meta[field.key] || '');
                const Control = field.textarea ? TextareaControl : TextControl;
                return wp.element.createElement(Control, {
                    key: field.key,
                    label: field.label,
                    help: field.help,
                    value: value,
                    rows: field.textarea ? 3 : undefined,
                    onChange: function (nextValue) {
                        const patch = {};
                        patch[field.key] = Array.from(String(nextValue || '')).slice(0, field.limit).join('');
                        editPost({ meta: patch });
                    }
                });
            };
            const creditField = EDITORIAL_FIELDS.find(function (field) { return field.key === '_encypher_credit_line'; });
            const sourceField = EDITORIAL_FIELDS.find(function (field) { return field.key === '_encypher_source'; });
            const otherPublicFields = EDITORIAL_FIELDS.filter(function (field) {
                return ['_encypher_credit_line', '_encypher_source'].indexOf(field.key) === -1;
            }).map(publicField);
            return wp.element.createElement('div', { className: 'encypher-article-controls' },
                rightsControls(),
                wp.element.createElement('section', { id: 'encypher-sidebar-metadata', className: 'encypher-editorial-provenance' },
                    wp.element.createElement('h4', null, __('Article credit and source', 'encypher-provenance')),
                    wp.element.createElement(ToggleControl, {
                        label: __('Include credit, source, and article details in the signed record', 'encypher-provenance'),
                        checked: includeEditorialMetadata,
                        onChange: function (checked) {
                            saveArticleRecord(Object.assign({}, editorialRecord, {
                                schema_version: 1,
                                include_in_provenance: checked === true
                            }));
                        }
                    }),
                    publicInformationReview(),
                    wp.element.createElement('p', { className: 'description' }, includeEditorialMetadata
                        ? __('Credit, source, the Source / AI declaration, and article details are included in the signed record.', 'encypher-provenance')
                        : __('Credit, source, the Source / AI declaration, and article details stay in WordPress and are not included in the signed record.', 'encypher-provenance')),
                    creditField ? publicField(creditField) : null,
                    sourceField ? publicField(sourceField) : null,
                    wp.element.createElement(SelectControl, {
                        label: __('Source / AI declaration', 'encypher-provenance'),
                        value: String(editor.meta._encypher_digital_source_type || ''),
                        options: SOURCE_OPTIONS,
                        onChange: function (value) { editPost({ meta: { _encypher_digital_source_type: value || '' } }); }
                    }),
                    wp.element.createElement('p', { className: 'description encypher-editorial-warning' },
                        __('Credit, source, and any article details you include in the signed record may be public. Do not enter confidential contact details.', 'encypher-provenance')),
                    wp.element.createElement('details', { className: 'encypher-editorial-advanced' },
                        wp.element.createElement('summary', null, __('Advanced', 'encypher-provenance')),
                        wp.element.createElement('div', { className: 'encypher-editorial-provenance__body' },
                            metadataSummary(articleEffective),
                            excerptCitation ? wp.element.createElement('section', { className: 'encypher-excerpt-intake' },
                                wp.element.createElement('h4', null, __('Citation found in the excerpt', 'encypher-provenance')),
                                wp.element.createElement('p', null, wp.element.createElement('code', null, excerptCitation)),
                                wp.element.createElement('p', { className: 'description' },
                                    __('This text came from the article excerpt. It is not verified source evidence.', 'encypher-provenance')),
                                wp.element.createElement(Button, {
                                    variant: 'secondary',
                                    isSmall: true,
                                    disabled: Boolean(String(editor.meta._encypher_source || '').trim()),
                                    onClick: function () {
                                        if (!declarationEmpty('_encypher_source')) return;
                                        editPost({ meta: { _encypher_source: excerptCitation } });
                                    }
                                }, String(editor.meta._encypher_source || '').trim()
                                    ? __('Article source already has a value', 'encypher-provenance')
                                    : __('Copy citation to article source', 'encypher-provenance'))) : null,
                            wp.element.createElement('div', {
                                id: 'encypher-sidebar-identity',
                                className: 'encypher-signing-identity'
                            }, wp.element.createElement(SelectControl, {
                                label: __('Signing identity', 'encypher-provenance'),
                                value: savedIdentityProfile,
                                options: identityOptions,
                                help: __('Encypher may sign with this authorized identity. This does not claim that the identity wrote the article.', 'encypher-provenance'),
                                onChange: function (value) {
                                    if (value && !identityOptions.some(function (option) {
                                        return option.value === value && option.disabled !== true;
                                    })) return;
                                    editPost({ meta: { _encypher_identity_profile_id: value || '' } });
                                }
                            })),
                            metadataFields,
                            wp.element.createElement('h4', null, __('Other public record fields', 'encypher-provenance')),
                            otherPublicFields,
                            readerDisplayControls(readerPolicy, function (next) {
                                editPost({ meta: { _encypher_reader_display_policy: JSON.stringify(next) } });
                            }, 'article')))));
    }

    function renderBlockControls(props) {
            const {
                selectedBlock, blockEditor, effectiveRights, catalogApi, segmentRightsAuthorized, selectedContainsMedia,
                blockRightsTemplate, blockLicenseOptions, effectiveRightsLabel, selectedMediaId, articleEffective,
                effectiveMetadata, readerPolicy
            } = props;
            const attributes = selectedBlock.attributes || {};
            const usesDefaults = typeof attributes.encypherEditorial === 'undefined';
            const currentDelta = function () {
                return normalizeBlockDelta((selectedBlock.attributes || {}).encypherEditorial, true)
                    || { schema_version: 1, overrides: {}, suppress: [] };
            };
            const saveDelta = function (next) {
                if (blockEditor.updateBlockAttributes) {
                    blockEditor.updateBlockAttributes(selectedBlock.clientId, {
                        encypherEditorial: normalizeBlockDelta(next, true)
                    });
                }
            };
            const rightsPreview = effectiveRights.template && catalogApi && catalogApi.previewRows
                ? catalogApi.previewRows(effectiveRights.template)
                : [];
            const rightsControl = segmentRightsAuthorized || selectedContainsMedia
                ? wp.element.createElement('div', { className: 'encypher-scope-rights' },
                    wp.element.createElement(SelectControl, {
                        label: segmentRightsAuthorized ? __('Selected block license', 'encypher-provenance') : __('Selected media block license', 'encypher-provenance'),
                        value: blockRightsTemplate,
                        options: blockLicenseOptions,
                        help: !segmentRightsAuthorized
                            ? __('This choice applies to supported media in this block. It is saved with the article.', 'encypher-provenance')
                            : __('Saved with this article. Choose a license here only if this item needs different terms.', 'encypher-provenance'),
                        onChange: function (value) {
                            if (blockEditor.updateBlockAttributes) {
                                blockEditor.updateBlockAttributes(selectedBlock.clientId, {
                                    encypherRights: value ? { template: value } : undefined
                                });
                            }
                        }
                    }),
                    blockRightsTemplate === 'custom'
                        ? wp.element.createElement('p', { className: 'description encypher-saved-custom-rights' },
                            __('Saved custom terms are read-only here. Choose a license above to replace them. ', 'encypher-provenance'),
                            wp.element.createElement('a', {
                                href: RIGHTS_TEMPLATES_URL,
                                target: '_blank',
                                rel: 'noopener noreferrer'
                            }, __('Manage licenses in Encypher', 'encypher-provenance')))
                        : null,
                    wp.element.createElement('p', { className: 'encypher-effective-rights' },
                        wp.element.createElement('strong', null, __('Currently applies: ', 'encypher-provenance')),
                        effectiveRightsLabel),
                    wp.element.createElement('details', { className: 'encypher-license-details' },
                        wp.element.createElement('summary', null, __('License details', 'encypher-provenance')),
                        wp.element.createElement('p', { className: 'description encypher-rights-source' },
                            sprintf(/* translators: %s describes the source of the current field value. */ __('Current source: %s.', 'encypher-provenance'), effectiveRights.sourceLabel)),
                        effectiveRights.source === 'preserved_source'
                            ? wp.element.createElement('p', { className: 'description encypher-rights-preserved-source' },
                                effectiveRights.preservedTerms
                                    ? __('These terms come from the original file and remain in its signed record. Choosing a license above makes a separate declaration for this block.', 'encypher-provenance')
                                    : __('The article license is not applied to this file. License details are not available here. Choosing a license above makes a separate declaration for this block; it does not change the original-file record.', 'encypher-provenance'))
                            : null,
                        renderRows(rightsPreview, 'encypher-rights-preview'),
                        wp.element.createElement('p', { className: 'description encypher-rights-version-disclosure' },
                            __('Encypher records the exact terms used when the article is signed.', 'encypher-provenance'))))
                : wp.element.createElement('div', { className: 'encypher-scope-rights encypher-scope-rights--article' },
                    wp.element.createElement('p', null, blockRightsTemplate === 'custom'
                        ? __('Saved custom terms remain on this text block, but they are not active under the current policy. The article license applies.', 'encypher-provenance')
                        : __('This text block cannot use its own license under the current policy. The article license applies.', 'encypher-provenance')),
                    wp.element.createElement(Button, {
                        variant: 'secondary',
                        isSmall: true,
                        onClick: function () { openSidebar('rights'); }
                    }, __('Switch to article license', 'encypher-provenance')));

            let mediaEditUrl = '';
            const mediaEditBase = String((window.EncypherProvenanceConfig || {}).mediaEditUrl || '');
            if (selectedMediaId && mediaEditBase) {
                try {
                    const candidate = new URL(mediaEditBase, document.baseURI);
                    const current = new URL(document.baseURI);
                    if (candidate.origin === current.origin && ['http:', 'https:'].indexOf(candidate.protocol) !== -1) {
                        candidate.searchParams.set('post', String(selectedMediaId));
                        candidate.searchParams.set('action', 'edit');
                        mediaEditUrl = candidate.href;
                    }
                } catch (error) {
                    mediaEditUrl = '';
                }
            }

            const bylineDelta = currentDelta();
            const bylineOverride = fieldText('by', bylineDelta.overrides.by);
            const inheritedByline = fieldText('by', articleEffective.by);
            const advancedControls = [
                wp.element.createElement(TextControl, {
                    key: 'byline',
                    label: __('Selected block byline', 'encypher-provenance'),
                    value: bylineOverride,
                    placeholder: inheritedByline ? sprintf(/* translators: %s is the article byline. */ __('Article byline: %s', 'encypher-provenance'), inheritedByline) : '',
                    help: __('Leave blank to use the article byline. This does not change file credit.', 'encypher-provenance'),
                    onChange: function (rawValue) {
                        const next = currentDelta();
                        const value = cleanFieldValue('by', rawValue, true);
                        if (value === null) delete next.overrides.by; else next.overrides.by = value;
                        if (value !== null) next.suppress = next.suppress.filter(function (item) { return item !== 'by'; });
                        saveDelta(next);
                    }
                }),
                wp.element.createElement(ToggleControl, {
                    key: 'defaults',
                    label: __('Use all article details', 'encypher-provenance'),
                    checked: usesDefaults,
                    help: usesDefaults
                        ? __('This block uses the article details.', 'encypher-provenance')
                        : __('This block may override or hide individual article details.', 'encypher-provenance'),
                    onChange: function (checked) {
                        if (!blockEditor.updateBlockAttributes) return;
                        blockEditor.updateBlockAttributes(selectedBlock.clientId, {
                            encypherEditorial: checked ? undefined : {
                                schema_version: 1,
                                overrides: {},
                                suppress: []
                            }
                        });
                    }
                }),
                metadataSummary(effectiveMetadata)
            ];
            if (!usesDefaults) {
                ARTICLE_FIELD_CONTROLS.filter(function (field) { return field.key !== 'by'; }).forEach(function (field) {
                    const delta = currentDelta();
                    const override = fieldText(field.key, delta.overrides[field.key]);
                    const inherited = fieldText(field.key, articleEffective[field.key]);
                    const Control = field.textarea ? TextareaControl : TextControl;
                    advancedControls.push(wp.element.createElement(Control, {
                        key: 'override-' + field.key,
                        label: field.blockLabel,
                        value: override,
                        placeholder: inherited ? sprintf(/* translators: %s is the inherited value or rights description. */ __('Inherited: %s', 'encypher-provenance'), inherited) : '',
                        rows: field.textarea ? 3 : undefined,
                        onChange: function (rawValue) {
                            const next = currentDelta();
                            const value = cleanFieldValue(field.key, rawValue, true);
                            if (value === null) delete next.overrides[field.key]; else next.overrides[field.key] = value;
                            if (value !== null) next.suppress = next.suppress.filter(function (item) { return item !== field.key; });
                            saveDelta(next);
                        }
                    }));
                });
                ARTICLE_FIELD_CONTROLS.forEach(function (field) {
                    const delta = currentDelta();
                    advancedControls.push(wp.element.createElement(ToggleControl, {
                        key: 'suppress-' + field.key,
                        label: sprintf(/* translators: %s is the name of the inherited article field. */ __('Hide inherited %s', 'encypher-provenance'), field.label),
                        checked: delta.suppress.indexOf(field.key) !== -1,
                        onChange: function (checked) {
                            const next = currentDelta();
                            next.suppress = checked
                                ? uniqueAllowed(next.suppress.concat(field.key), ARTICLE_FIELDS)
                                : next.suppress.filter(function (item) { return item !== field.key; });
                            if (checked) delete next.overrides[field.key];
                            saveDelta(next);
                        }
                    }));
                });
                const blockDisplay = bylineDelta.reader_display && bylineDelta.reader_display.mode === 'override'
                    ? { schema_version: 1, fields: bylineDelta.reader_display.fields }
                    : readerPolicy;
                advancedControls.push(wp.element.createElement(ToggleControl, {
                    key: 'reader-inherit',
                    label: __('Use article reader display', 'encypher-provenance'),
                    checked: !(bylineDelta.reader_display && bylineDelta.reader_display.mode === 'override'),
                    onChange: function (checked) {
                        const next = currentDelta();
                        next.reader_display = checked
                            ? 'inherit'
                            : { mode: 'override', fields: readerPolicy.fields.slice() };
                        saveDelta(next);
                    }
                }));
                if (bylineDelta.reader_display && bylineDelta.reader_display.mode === 'override') {
                    advancedControls.push(readerDisplayControls(blockDisplay, function (nextPolicy) {
                        const next = currentDelta();
                        next.reader_display = { mode: 'override', fields: nextPolicy.fields };
                        saveDelta(next);
                    }, 'section'));
                }
                advancedControls.push(wp.element.createElement(Button, {
                    key: 'reset',
                    className: 'encypher-reset-block-editorial',
                    variant: 'secondary',
                    onClick: function () {
                        if (blockEditor.updateBlockAttributes) {
                            blockEditor.updateBlockAttributes(selectedBlock.clientId, { encypherEditorial: undefined });
                        }
                    }
                }, __('Reset block details', 'encypher-provenance')));
            }
            return wp.element.createElement('div', { className: 'encypher-block-controls' },
                rightsControl,
                mediaEditUrl ? wp.element.createElement('div', { className: 'encypher-media-library-route' },
                    wp.element.createElement('a', {
                        className: 'components-button is-secondary',
                        href: mediaEditUrl
                    }, __('Edit this file in Media Library', 'encypher-provenance')),
                    wp.element.createElement('p', { className: 'description' },
                        __('File credit and source are edited in Media Library. Article-only copy actions appear below and never change the file.', 'encypher-provenance'))) : null,
                wp.element.createElement('details', { className: 'encypher-block-advanced' },
                    wp.element.createElement('summary', null, __('Advanced', 'encypher-provenance')),
                    wp.element.createElement('div', { className: 'encypher-editorial-provenance__body' }, advancedControls)));
    }

    function renderUnsupportedScope() {
        return wp.element.createElement('div', { className: 'encypher-unsupported-scope' },
            wp.element.createElement('p', { className: 'description' },
                __('This block cannot store its own Encypher credit or rights. Nothing here will silently write to the article.', 'encypher-provenance')),
            wp.element.createElement(Button, {
                variant: 'primary',
                onClick: function () { openSidebar('article'); }
            }, __('Switch to article settings', 'encypher-provenance')));
    }

    /** The setup, recovery and release controls the projection allows for the open post. */
    function renderOutcomeActions(props) {
        const { facts, isPublished, phase, nextConsequence, statusLoadFailed, postId, actions } = props;
        const { verify, retry, cancel, publishWithoutSigning, openReleaseForm, setReleaseReason } = actions;
        const verifying = actions.busy.verify;
        const retrying = actions.busy.retry;
        const canceling = actions.busy.cancel;
        const bypassing = actions.busy.bypass;
        const releaseFormGeneration = actions.releaseForm.generation;
        const releaseReason = actions.releaseForm.reason;
        const actionButtons = [];
        const liveDeliveryFailed = isLiveDeliveryFailure(facts);
        let askAdministrator = null;
        if (!liveDeliveryFailed && (nextConsequence.kind === 'unknown' || nextConsequence.kind === 'disconnected')) {
            const setupUrl = siteSetupUrl();
            if (setupUrl) {
                actionButtons.push(wp.element.createElement('a', {
                    key: 'setup',
                    className: 'components-button is-primary encypher-setup-link',
                    href: setupUrl
                }, nextConsequence.kind === 'disconnected' ? __('Connect this site', 'encypher-provenance') : __('Open Setup', 'encypher-provenance')));
            } else if (nextConsequence.kind === 'disconnected') {
                askAdministrator = wp.element.createElement('p', { className: 'description encypher-ask-administrator' },
                    __('Ask a site administrator to connect this site under Encypher > Status.', 'encypher-provenance'));
            }
        }

        // A spent allowance is an account question. Only an administrator is
        // offered the action their membership allows; an editor is told who
        // to ask in the status copy instead.
        const quotaFailure = isQuotaFailure(facts.signing.failure || facts.failure);
        const quotaLink = quotaFailure ? quotaAction() : null;
        if (quotaLink) {
            actionButtons.push(wp.element.createElement('a', {
                key: 'quota',
                className: 'components-button is-primary encypher-quota-action',
                href: quotaLink.url,
                target: '_blank',
                rel: 'noopener noreferrer'
            }, quotaLink.label));
        }

        if (['signed', 'verified'].indexOf(facts.provenance_state) !== -1
            && (!liveDeliveryFailed || facts.actions.can_recheck === true)) {
            actionButtons.push(wp.element.createElement(Button, {
                key: 'verify',
                variant: liveDeliveryFailed ? 'primary' : 'secondary',
                onClick: verify,
                disabled: verifying
            }, verifying
                ? __('Checking...', 'encypher-provenance')
                : (liveDeliveryFailed
                    ? __('Run public check again', 'encypher-provenance')
                    : __('Check signed content', 'encypher-provenance'))));
        }
        if (phase !== 'needs_setup' && facts.display_state === 'not_signed' && isPublished && facts.actions.can_retry === true) {
            actionButtons.push(wp.element.createElement(Button, { key: 'sign', className: 'encypher-retry-signing', 'data-post-id': postId, variant: 'primary', onClick: retry, disabled: retrying }, retrying ? __('Requesting signing...', 'encypher-provenance') : __('Sign article now', 'encypher-provenance')));
        }
        if (!liveDeliveryFailed && facts.actions.can_retry === true
            && (facts.display_state === 'needs_attention' || facts.display_state === 'edited')) {
            actionButtons.push(wp.element.createElement(Button, { key: 'retry', className: 'encypher-retry-signing', 'data-post-id': postId, variant: 'primary', onClick: retry, disabled: retrying }, retrying ? __('Requesting retry...', 'encypher-provenance') : __('Retry signing', 'encypher-provenance')));
        }
        const protectedCandidate = !liveDeliveryFailed && facts.publish_facts.protected_publish_enabled !== false && facts.publish_facts.fail_open !== true;
        if (protectedCandidate && (facts.assurance_state === 'held' || facts.assurance_state === 'failed') && facts.actions.can_cancel === true) actionButtons.push(wp.element.createElement(Button, { key: 'cancel', className: 'encypher-cancel-held-publication', 'data-post-id': postId, variant: 'secondary', isDestructive: true, onClick: cancel, disabled: canceling }, canceling ? __('Cancelling...', 'encypher-provenance') : __('Cancel held publication', 'encypher-provenance')));
        // The server's eligibility decides; the panel adds no policy of its
        // own beyond needing the generation the consent is bound to. An
        // unreadable status is unknown eligibility, so nothing is offered.
        const mayRelease = !statusLoadFailed && facts.actions.can_publish_without_protection === true && !!facts.publication_generation;
        const releaseFormOpen = mayRelease && releaseFormGeneration !== '' && releaseFormGeneration === facts.publication_generation;
        if (mayRelease && !releaseFormOpen) {
            actionButtons.push(wp.element.createElement(Button, {
                key: 'publish-without-signing',
                className: 'encypher-publish-without-protection',
                'data-post-id': postId,
                variant: 'secondary',
                isDestructive: true,
                onClick: function () { openReleaseForm(facts.publication_generation); },
                disabled: bypassing
            }, __('Publish without signing', 'encypher-provenance')));
        }
        const releaseForm = releaseFormOpen
            ? wp.element.createElement('section', { className: 'encypher-release-unsigned', 'data-post-id': postId, 'data-generation': releaseFormGeneration },
                wp.element.createElement('h3', null, __('Publish without signing', 'encypher-provenance')),
                wp.element.createElement('p', { className: 'description encypher-release-unsigned__consequence' },
                    releaseFormCopy(facts, isPublished)),
                wp.element.createElement(TextControl, {
                    className: 'encypher-release-reason',
                    label: __('Reason for publishing now', 'encypher-provenance'),
                    help: __('Your name and reason are kept in the publication record.', 'encypher-provenance'),
                    value: releaseReason,
                    disabled: bypassing,
                    onChange: function (value) { setReleaseReason(value); }
                }),
                wp.element.createElement(Button, {
                    className: 'encypher-confirm-release-unsigned',
                    variant: 'primary',
                    isDestructive: true,
                    disabled: bypassing || releaseReason.trim() === '',
                    onClick: publishWithoutSigning
                }, bypassing ? __('Publishing...', 'encypher-provenance') : __('Publish without signing', 'encypher-provenance')))
            : null;
        return { actionButtons: actionButtons, askAdministrator: askAdministrator, releaseForm: releaseForm };
    }

    /** The signed record with its publication history, and the technical diagnostics. */
    function renderSignedRecord(props) {
        const { facts, operationFailure, articleRights, catalogApi, organizationDefaults } = props;
        const appliedRows = appliedRightsRows(facts.applied_rights);
        const appliedRights = appliedRows.length
            ? renderRows(appliedRows, 'encypher-applied-rights')
            : null;
        const signedEditorialRows = facts.editorial
            ? READER_FIELDS.map(function (field) {
                const value = fieldText(field, facts.editorial.summary[field]);
                return value ? { label: READER_FIELD_LABELS[field], value: value } : null;
            }).filter(Boolean)
            : [];
        const signedEditorial = signedEditorialRows.length
            ? wp.element.createElement('section', { className: 'encypher-signed-editorial-summary' },
                wp.element.createElement('h4', null, __('Article details in this signed record', 'encypher-provenance')),
                renderRows(signedEditorialRows, 'encypher-signed-editorial-rows'))
            : null;
        const failureRows = technicalFailureRows(
            operationFailure
            || (facts.signing_state === 'failed' && facts.signing.failure)
            || facts.failure
        );
        const rightsTechnicalRows = appliedRightsTechnicalRows(facts.applied_rights, facts.rights_evidence);
        if (!articleRights.template && articleRights.source === 'organization'
            && catalogApi && catalogApi.organizationDefaultTechnicalRows) {
            Array.prototype.push.apply(rightsTechnicalRows, catalogApi.organizationDefaultTechnicalRows(organizationDefaults));
        } else if (articleRights.template && catalogApi && catalogApi.previewTechnicalRows) {
            Array.prototype.push.apply(rightsTechnicalRows, catalogApi.previewTechnicalRows(articleRights.template));
        }
        const registryDetails = RegistryAndChain({ facts: facts });
        const technicalDetails = failureRows.length || rightsTechnicalRows.length
            ? wp.element.createElement('details', { className: 'encypher-technical-details' },
                wp.element.createElement('summary', null, __('Technical details', 'encypher-provenance')),
                failureRows.length
                    ? wp.element.createElement('section', null,
                        wp.element.createElement('h4', null, __('Failure diagnostics', 'encypher-provenance')),
                        renderRows(failureRows, 'encypher-technical-rows'))
                    : null,
                rightsTechnicalRows.length
                    ? wp.element.createElement('section', null,
                        wp.element.createElement('h4', null, __('Rights evidence', 'encypher-provenance')),
                        renderRows(rightsTechnicalRows, 'encypher-technical-rows'))
                    : null)
            : null;
        const signedRecord = appliedRights || signedEditorial || facts.last_signed || registryDetails
            ? wp.element.createElement('details', { className: 'encypher-signed-record' },
                wp.element.createElement('summary', null, __('Signed record and publication history', 'encypher-provenance')),
                facts.last_signed
                    ? wp.element.createElement('p', { className: 'encypher-signed-time' },
                        sprintf(/* translators: %s identifies the signed article version. */ __('Article version signed: %s', 'encypher-provenance'), facts.last_signed))
                    : null,
                signedEditorial,
                appliedRights,
                registryDetails)
            : null;
        return { signedRecord: signedRecord, technicalDetails: technicalDetails };
    }

    /** The held version waiting for signing, and what changed in it. */
    function renderHeldCandidate(facts, rightsOverview) {
        const candidateTitle = facts.candidate.title || __('Untitled', 'encypher-provenance');
        const heldSummary = heldPublicationSummary(facts, rightsOverview);
        const heldChanges = heldSummary.changes;
        const unlicensedBlocks = heldSummary.unlicensedBlocks;
        const heldCandidate = facts.held && facts.publication_generation
            ? wp.element.createElement('section', {
                className: 'encypher-held-candidate',
                'data-encypher-held-generation': facts.publication_generation
            },
                wp.element.createElement('h3', null, failureCode(facts.failure) === 'publication_update_unrecorded'
                    ? __('Incomplete saved update', 'encypher-provenance')
                    : __('Version waiting for signing', 'encypher-provenance')),
                wp.element.createElement('p', { className: 'description' },
                    failureCode(facts.failure) === 'publication_update_unrecorded'
                        ? safeFailureCopy(facts.failure, '')
                        : (facts.was_public
                            ? __('This saved version is waiting for signing while the earlier version stays public.', 'encypher-provenance')
                            : __('This saved version is waiting for signing and is not public.', 'encypher-provenance'))),
                wp.element.createElement('p', { className: 'encypher-held-candidate__title' },
                    wp.element.createElement('strong', null, candidateTitle)))
            : null;
        const heldCandidateDetails = facts.held && facts.publication_generation
            ? wp.element.createElement('details', { className: 'encypher-held-candidate-details' },
                wp.element.createElement('summary', null,
                    facts.was_public
                        ? __('Review changes waiting for signing', 'encypher-provenance')
                        : __('Review the version waiting for signing', 'encypher-provenance')),
                wp.element.createElement('section', { className: 'encypher-held-candidate-details__candidate' },
                    wp.element.createElement('h4', null, __('What changed', 'encypher-provenance')),
                    wp.element.createElement('ul', { className: 'encypher-held-change-summary' }, heldChanges.map(function (change, index) {
                        return wp.element.createElement('li', { key: index }, change);
                    })),
                    unlicensedBlocks.length
                        ? wp.element.createElement('div', { className: 'encypher-held-unlicensed-blocks' },
                            wp.element.createElement('h4', null, __('Blocks missing a license', 'encypher-provenance')),
                            wp.element.createElement('ul', null, unlicensedBlocks.map(function (label, index) {
                                return wp.element.createElement('li', { key: index }, label);
                            })))
                        : null))
            : null;
        return { heldCandidate: heldCandidate, heldCandidateDetails: heldCandidateDetails };
    }

    /**
     * The Encypher editor panel. Hooks own the status projection, the
     * actions, media, catalog, preview and signed-reference review; the
     * models derive what is edited; the render functions draw the sections
     * composed here.
     */
    const StatusPanel = function () {
        const documentState = useEditorDocument();
        const editor = documentState.editor;
        const selectedBlock = documentState.selectedBlock;
        const currentBlocks = documentState.currentBlocks;
        const postId = editor.postId;
        const mediaSnapshot = useMediaSnapshot(currentBlocks);
        const selectedMediaIds = attachmentIds(selectedBlock);
        const selectedMediaId = selectedMediaIds.length === 1 ? selectedMediaIds[0] : 0;
        const { editPost } = useDispatch('core/editor');
        const blockEditor = useDispatch('core/block-editor') || {};
        const editorUi = useDispatch('core/edit-post') || {};
        const notices = editorNotices(useDispatch('core/notices'));

        const status = useStatusSync({ editor: editor, selectedMediaId: selectedMediaId, editorUi: editorUi, notices: notices });
        const facts = status.facts;
        const loading = status.loading;
        const statusLoadFailed = status.statusLoadFailed;
        const operationFailure = status.operationFailure;
        const fetchStatus = status.fetchStatus;
        const actions = useEditorActions({ postId: postId, status: status, notices: notices });
        const verifying = actions.busy.verify;
        const verifyUnavailable = actions.verifyUnavailable;
        const media = useMediaObservations(mediaSnapshot, selectedMediaId);
        const mediaItems = media.mediaItems;
        const mediaById = media.mediaById;
        const selectedMediaItem = media.selectedMediaItem;
        const catalog = useCatalog(postId);
        const rightsChoice = useArticleRightsChoice(editor.meta._encypher_rights, editPost);

        const isPublished = editor.status === 'publish';
        const copy = statusPresentation(facts, isPublished);
        const phase = publishPhase(facts);
        const nextConsequence = publishConsequence(facts, isPublished, loading || statusLoadFailed);
        const liveDeliveryFailed = isLiveDeliveryFailure(facts);
        const model = creditAndRightsModel({
            editor: editor,
            selectedBlock: selectedBlock,
            currentBlocks: currentBlocks,
            selectedMediaIds: selectedMediaIds,
            selectedMediaItem: selectedMediaItem,
            mediaById: mediaById,
            rightsTemplate: rightsChoice.rightsTemplate,
            catalog: catalog
        });
        const scopeKind = model.scopeKind;
        const scopeName = model.scopeName;
        const identity = identityModel(editor);

        const currentContent = useMemo(function () {
            try {
                return wp.blocks && typeof wp.blocks.serialize === 'function'
                    ? wp.blocks.serialize(currentBlocks)
                    : '';
            } catch (contentError) {
                return '';
            }
        }, [currentBlocks]);
        const preview = useEditorPreview({
            postId: postId,
            editor: editor,
            currentBlocks: currentBlocks,
            currentContent: currentContent,
            scopeKind: scopeKind,
            selectedBlock: selectedBlock,
            selectedMediaIds: selectedMediaIds,
            currentPostRef: status.currentPostRef
        });
        const currentProfile = useMemo(function () {
            return currentRightsProfile(editor.meta._encypher_rights, catalog.catalogApi, catalog.organizationDefaults);
        }, [editor.meta._encypher_rights, catalog.catalogApi, catalog.catalogState, catalog.organizationDefaults]);
        const authoring = useAuthoringReview({
            editorReview: facts.editor_review,
            editor: editor,
            currentBlocks: currentBlocks,
            currentContent: currentContent,
            mediaReference: media.mediaReference,
            currentProfile: currentProfile
        });
        const selectedState = blockState({
            selectedBlock: selectedBlock,
            currentBlocks: currentBlocks,
            savedBlocks: authoring.referenceBlocks,
            documentStatus: loading || statusLoadFailed ? '' : (facts.raw_status || facts.provenance_state)
        });
        const selectedCopy = selectedState ? BLOCK_COPY[selectedState] : null;
        const excerptCitation = window.EncypherEditorReview
            ? window.EncypherEditorReview.citationFromExcerpt(editor.excerpt)
            : '';
        const readiness = readinessFindings({
            facts: facts,
            identityAvailable: identity.identityAvailable,
            catalogState: catalog.catalogState,
            overview: model.rightsOverview,
            mediaItems: mediaItems,
            includeEditorialMetadata: model.includeEditorialMetadata,
            digitalSourceType: String(editor.meta._encypher_digital_source_type || '')
        });

        const declarationEmpty = function (key) {
            let meta = editor.meta;
            if (wp.data && typeof wp.data.select === 'function') {
                const store = wp.data.select('core/editor');
                if (store && typeof store.getEditedPostAttribute === 'function') {
                    meta = store.getEditedPostAttribute('meta') || {};
                }
            }
            return !String(meta && meta[key] || '').trim();
        };
        const selectOverviewBlock = function (clientId) {
            if (!clientId || typeof blockEditor.selectBlock !== 'function') return;
            blockEditor.selectBlock(clientId);
            openSidebar('scope');
        };
        const readinessReview = function (compact) {
            return renderReadinessReview({
                readiness: readiness,
                statusLoadFailed: statusLoadFailed,
                nextConsequence: nextConsequence,
                facts: facts,
                selectOverviewBlock: selectOverviewBlock
            }, compact);
        };
        const publicInformationReview = function () {
            return renderPublicInformationReview(preview, mediaById);
        };
        const permissionReview = function () {
            return renderPermissionReview(preview);
        };
        const blockerHandoff = function (issues, outcomeOwnsStatusFailure) {
            return renderBlockerHandoff({
                preview: preview,
                facts: facts,
                statusLoadFailed: statusLoadFailed,
                isPublished: isPublished,
                scopeName: scopeName,
                nextConsequence: nextConsequence,
                issues: issues,
                outcomeOwnsStatusFailure: outcomeOwnsStatusFailure
            });
        };
        const rightsOverviewReview = function () {
            return renderRightsOverviewReview({
                rightsOverview: model.rightsOverview,
                catalogApi: catalog.catalogApi,
                selectOverviewBlock: selectOverviewBlock
            });
        };
        const selectedMediaHint = function () {
            return renderSelectedMediaHint({
                editor: editor,
                selectedMediaItem: selectedMediaItem,
                selectedMediaId: selectedMediaId,
                declarationEmpty: declarationEmpty,
                editPost: editPost
            });
        };
        const scopeControls = function () {
            if (scopeKind === 'unsupported') return renderUnsupportedScope();
            if (scopeKind === 'block') {
                return renderBlockControls({
                    selectedBlock: selectedBlock,
                    blockEditor: blockEditor,
                    effectiveRights: model.effectiveRights,
                    catalogApi: catalog.catalogApi,
                    segmentRightsAuthorized: model.segmentRightsAuthorized,
                    selectedContainsMedia: model.selectedContainsMedia,
                    blockRightsTemplate: model.blockRightsTemplate,
                    blockLicenseOptions: model.blockLicenseOptions,
                    effectiveRightsLabel: model.effectiveRightsLabel,
                    selectedMediaId: selectedMediaId,
                    articleEffective: model.articleEffective,
                    effectiveMetadata: model.effectiveMetadata,
                    readerPolicy: model.readerPolicy
                });
            }
            return renderArticleControls({
                editor: editor,
                editPost: editPost,
                editorialRecord: model.editorialRecord,
                articleDefaults: model.articleDefaults,
                articleEffective: model.articleEffective,
                includeEditorialMetadata: model.includeEditorialMetadata,
                readerPolicy: model.readerPolicy,
                excerptCitation: excerptCitation,
                declarationEmpty: declarationEmpty,
                savedIdentityProfile: identity.savedIdentityProfile,
                identityOptions: identity.identityOptions,
                rightsControls: function () {
                    return renderRightsControls({
                        catalog: catalog,
                        rightsTemplate: rightsChoice.rightsTemplate,
                        licenseOptions: model.licenseOptions,
                        selectArticleLicense: rightsChoice.selectArticleLicense
                    });
                },
                publicInformationReview: publicInformationReview
            });
        };
        const prePublish = function () {
            return renderPrePublish({
                postId: postId,
                isPublished: isPublished,
                facts: facts,
                phase: phase,
                loading: loading,
                statusLoadFailed: statusLoadFailed,
                licenseLabel: model.licenseLabel,
                sourceDeclaration: model.sourceDeclaration,
                mediaSummary: mediaStateSummary(mediaItems),
                readinessReview: readinessReview
            });
        };
        const outcomeActions = renderOutcomeActions({
            facts: facts,
            isPublished: isPublished,
            phase: phase,
            nextConsequence: nextConsequence,
            statusLoadFailed: statusLoadFailed,
            postId: postId,
            actions: actions
        });
        const actionButtons = outcomeActions.actionButtons;
        const askAdministrator = outcomeActions.askAdministrator;
        const releaseForm = outcomeActions.releaseForm;
        const records = renderSignedRecord({
            facts: facts,
            operationFailure: operationFailure,
            articleRights: model.articleRights,
            catalogApi: catalog.catalogApi,
            organizationDefaults: catalog.organizationDefaults
        });
        const signedRecord = records.signedRecord;
        const technicalDetails = records.technicalDetails;
        const held = renderHeldCandidate(facts, model.rightsOverview);
        const heldCandidate = held.heldCandidate;
        const heldCandidateDetails = held.heldCandidateDetails;
        const dimensionRows = [
            signingPresentation(facts),
            publicationPresentation(facts),
            readerCheckPresentation(facts)
        ].map(function (row) {
            return { label: row[0], value: row[1] };
        });
        // Nothing signed yet on a site that is not connected: the outcome
        // sentence is the whole story, so no card or fact rows repeat it.
        const disconnectedUnsigned = nextConsequence.kind === 'disconnected'
            && facts.display_state === 'not_signed'
            && facts.assurance_state === 'unknown';
        const currentDimensions = !loading && !statusLoadFailed && !disconnectedUnsigned
            ? renderRows(dimensionRows, 'encypher-current-status-dimensions')
            : null;
        const priorCheckQualification = liveDeliveryFailed && facts.reader_check.last_successful_at
            ? wp.element.createElement('p', { className: 'description encypher-prior-check' },
                sprintf(
                    /* translators: %s is the date and time of the earlier successful public-page check. */ __('An earlier public-page check passed on %s. That historical result does not describe the current check.', 'encypher-provenance'),
                    facts.reader_check.last_successful_at
                ))
            : null;
        const pristineUnsigned = !isPublished
            && facts.display_state === 'not_signed'
            && facts.assurance_state === 'unknown';
        const observedCopy = loading
            ? ['signing', __('Checking current article status', 'encypher-provenance'), __('Loading the latest Encypher record.', 'encypher-provenance')]
            : (statusLoadFailed
                ? ['unknown', __('Current article status unavailable', 'encypher-provenance'), __('Encypher could not load the current status.', 'encypher-provenance')]
                : (pristineUnsigned
                    ? ['pending', __('Not signed yet', 'encypher-provenance'), copy[2]]
                    : copy));
        const iconLoading = loading || verifying || (
            !statusLoadFailed
            && (observedCopy[0] === 'signing'
                || (facts.assurance_state === 'live_unverified' && !liveCheckStoppedUnanswered(facts)))
        );
        const sidebarBody = wp.element.createElement('div', { className: 'encypher-provenance-status encypher-sidebar-shell' },
            wp.element.createElement('section', { id: 'encypher-sidebar-outcome', className: 'encypher-publication-outcome', tabIndex: '-1', 'data-encypher-provenance-state': facts.provenance_state, 'data-encypher-assurance-state': facts.assurance_state, 'data-encypher-display-state': facts.display_state, 'data-encypher-publish-phase': phase },
                wp.element.createElement('h2', null, isPublished ? __('When you update', 'encypher-provenance') : __('When you publish', 'encypher-provenance')),
                wp.element.createElement('p', { className: 'encypher-publish-consequence encypher-publish-consequence--' + nextConsequence.kind },
                    nextConsequence.message),
                askAdministrator,
                disconnectedUnsigned ? null : wp.element.createElement('div', { className: 'encypher-status-hero encypher-status-hero--' + observedCopy[0], role: 'status', 'aria-live': 'polite' },
                    wp.element.createElement('div', { className: 'encypher-hero-icon', 'aria-hidden': 'true' }, logo('hero', iconLoading, observedCopy)),
                    wp.element.createElement('div', { className: 'encypher-hero-body' },
                        wp.element.createElement('div', { className: 'encypher-hero-headline' }, observedCopy[1]),
                        wp.element.createElement('div', { className: 'encypher-hero-sub' }, observedCopy[2]))),
                operationFailure && operationFailure.code === 'publication_cancel_restore_failed'
                    ? wp.element.createElement(Notice, { status: 'error', isDismissible: false },
                        __('The publication was cancelled and will not be released, but the earlier version could not be restored. Reload and review the post.', 'encypher-provenance'))
                    : null,
                currentDimensions,
                priorCheckQualification,
                heldCandidate,
                verifyUnavailable ? wp.element.createElement('p', { className: 'encypher-verify-unavailable', role: 'status' }, verifyUnavailable) : null,
                statusLoadFailed ? wp.element.createElement(Button, { className: 'encypher-refresh-status', variant: 'primary', disabled: loading, onClick: function () { fetchStatus(false); } }, __('Refresh status', 'encypher-provenance')) : null,
                actionButtons.length ? wp.element.createElement('div', { className: 'encypher-editor-actions' }, actionButtons) : null,
                releaseForm,
                heldCandidateDetails),
            readinessReview(false),
            wp.element.createElement('section', {
                id: 'encypher-sidebar-scope',
                className: 'encypher-current-scope',
                tabIndex: '-1',
                'data-encypher-scope': scopeKind
            },
                wp.element.createElement('h2', null, __('Credit and rights', 'encypher-provenance')),
                wp.element.createElement('h3', { className: 'encypher-editing-target', 'aria-live': 'polite' }, scopeName),
                selectedBlock ? wp.element.createElement(Button, {
                    className: 'encypher-switch-article',
                    variant: 'secondary',
                    isSmall: true,
                    onClick: function () { openSidebar('article'); }
                }, __('Switch to whole article', 'encypher-provenance')) : null,
                scopeControls(),
                selectedCopy ? wp.element.createElement('div', { className: 'encypher-block-provenance-status encypher-block-provenance-status--' + selectedState, 'data-state': selectedState, role: 'status' },
                    wp.element.createElement('strong', null, selectedCopy[0]),
                    wp.element.createElement('span', null, selectedCopy[1])) : null),
            wp.element.createElement('details', { className: 'encypher-editor-advanced encypher-details-history' },
                wp.element.createElement('summary', null, __('Advanced', 'encypher-provenance')),
                wp.element.createElement('div', { className: 'encypher-editor-advanced__body' },
                    selectedMediaHint(),
                    publicInformationReview(),
                    permissionReview(),
                    blockerHandoff(readiness.filter(function (finding) { return finding.severity !== 'info'; }), statusLoadFailed
                        || isLiveDeliveryFailure(facts)
                        || facts.assurance_state === 'failed'
                        || facts.display_state === 'needs_attention'),
                    rightsOverviewReview(),
                    ComparisonReview({
                        authoringComparison: authoring.comparison,
                        mediaById: mediaById,
                        selectOverviewBlock: selectOverviewBlock,
                        onToggle: authoring.setComparisonOpen
                    }),
                    signedRecord,
                    technicalDetails)));

        const sidebar = PluginSidebar
            ? wp.element.createElement(PluginSidebar, { name: SIDEBAR_NAME, title: __('Encypher', 'encypher-provenance'), icon: logo('sidebar', false), isPinnable: false }, sidebarBody)
            : wp.element.createElement(PluginDocumentSettingPanel, { name: 'encypher-provenance-panel', title: __('Encypher', 'encypher-provenance'), className: 'encypher-provenance-panel' }, sidebarBody);
        return wp.element.createElement(wp.element.Fragment, null,
            wp.element.createElement(HeaderChip, { facts: facts, isPublished: isPublished, loading: loading, checking: verifying, failed: statusLoadFailed, onOpen: function () { openSidebar('outcome'); } }),
            prePublish(), sidebar);
    };

    registerPlugin('encypher-provenance-sidebar', {
        render: function () { return wp.element.createElement(StatusPanel); },
        icon: logo('sidebar', false)
    });
}());

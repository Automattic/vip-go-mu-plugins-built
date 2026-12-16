(function ($) {
    'use strict';

    var cfg = window.EncypherProvenanceClassic || {};
    var __ = wp.i18n.__;
    var sprintf = wp.i18n.sprintf;
    var POLL_INTERVAL = 3000;
    var PREVIEW_REDRAW_DELAY = 200;
    var PROVENANCE_STATES = ['not_signed', 'signing', 'signed', 'verified', 'edited', 'needs_attention', 'retracted'];
    var ASSURANCE_STATES = ['unknown', 'held', 'live_unverified', 'live_verified', 'operator_only', 'bypassed', 'failed', 'cancelled', 'superseded'];

    function exactState(value, allowed, fallback) {
        return allowed.indexOf(value) !== -1 ? value : fallback;
    }

    function normalize(response, media) {
        response = response && typeof response === 'object' ? response : {};
        var assurance = ! media
            && response.publication_assurance
            && typeof response.publication_assurance === 'object'
            ? response.publication_assurance
            : {};
        var projectionFailure = assurance.failure
            && typeof assurance.failure === 'object'
            && (assurance.failure.code || assurance.failure.message)
            ? assurance.failure
            : null;
        return {
            media: Boolean(media),
            provenance_state: exactState(media ? response.status : response.provenance_state, PROVENANCE_STATES, 'not_signed'),
            assurance_state: exactState(media ? 'unknown' : response.assurance_state, ASSURANCE_STATES, 'unknown'),
            display_state: exactState(media ? response.status : response.display_state, PROVENANCE_STATES, 'not_signed'),
            internal_state: media ? String(response.state || '') : String(assurance.internal_state || ''),
            severity: media ? 'none' : String(assurance.severity || 'none'),
            failure: media
                ? (response.error && typeof response.error === 'object' ? response.error : null)
                : (projectionFailure || (response.last_sign_error && typeof response.last_sign_error === 'object' ? response.last_sign_error : null)),
            receipt: ! media && assurance.receipt && typeof assurance.receipt === 'object' ? assurance.receipt : {},
            actions: media
                ? (response.actions && typeof response.actions === 'object' ? response.actions : {})
                : (assurance.actions && typeof assurance.actions === 'object' ? assurance.actions : {}),
            publication_generation: media ? '' : String(assurance.publication_generation || ''),
            publish_facts: ! media && assurance.publish_facts && typeof assurance.publish_facts === 'object'
                ? assurance.publish_facts
                : {},
            reader_check: ! media && assurance.reader_check && typeof assurance.reader_check === 'object'
                ? {
                    state: String(assurance.reader_check.state || ''),
                    pages_checked: Number(assurance.reader_check.pages_checked || 0),
                    pages_total: Number(assurance.reader_check.pages_total || 0)
                }
                : { state: '', pages_checked: 0, pages_total: 0 },
            signing_job: ! media && response.signing_job && typeof response.signing_job === 'object' && ! Array.isArray(response.signing_job)
                ? response.signing_job
                : {}
        };
    }

    /**
     * A passed public check of a paginated article on which no page carries
     * marks of its own: public, but no text was confirmed. The same rule as
     * PublicationAssurance::checked_no_page().
     */
    function checkedNoPage(state) {
        var check = state.reader_check || {};
        return check.state === 'passed' && Number(check.pages_total) >= 2 && Number(check.pages_checked) === 0;
    }

    function failureCopy(failure, media) {
        var code = String(failure && (failure.code || failure.error_code) || '').toLowerCase();
        if (media && code === 'media_signing_failed') {
            return __('This media item could not be signed. Review it, then retry signing.', 'encypher-provenance');
        }
        if (media && code === 'public_delivery_failed') {
            return __('This media item is signed, but the signed file could not be delivered.', 'encypher-provenance');
        }
        var copy = {
            publication_update_unrecorded: __('The saved update is incomplete. Cancel the held publication, then save your changes again. The earlier public version stays live.', 'encypher-provenance'),
            missing_configuration: __('This site is not connected. Connect this site, then retry signing.', 'encypher-provenance'),
            missing_api_key: __('This site is not connected. Connect this site, then retry signing.', 'encypher-provenance'),
            unsafe_api_base_url: __('This site connection needs attention. Open Setup, then retry signing.', 'encypher-provenance'),
            encypher_quota_exhausted: __('This site has used its signing allowance for this month. Publishing continues; new articles are signed once the allowance resets. Ask a site administrator to review the account.', 'encypher-provenance'),
            usage_limit_reached: __('This site has used its signing allowance for this month. Publishing continues; new articles are signed once the allowance resets. Ask a site administrator to review the account.', 'encypher-provenance'),
            encypher_check_unavailable: __('Encypher could not check the public article right now. The signing result is unchanged. Run the public check again.', 'encypher-provenance'),
            feature_not_available: __('This signing option is not enabled for this site. Ask a site administrator to review the account or choose an available option.', 'encypher-provenance'),
            encypher_not_entitled: __('This signing option is not enabled for this site. Ask a site administrator to review the account or choose an available option.', 'encypher-provenance'),
            cawg_not_authorized: __('The selected signing identity is not authorized for this site. Choose an available identity, then retry signing.', 'encypher-provenance'),
            signing_stalled: __('Signing has stopped making progress. Retry signing. If it stops again, open Technical details and contact support.', 'encypher-provenance'),
            identity_profile_catalog_stale: __('Signing identities need to be refreshed before an available identity can be chosen.', 'encypher-provenance'),
            identity_profile_unavailable: __('The selected signing identity is unavailable. Choose an available identity before signing.', 'encypher-provenance'),
            media_signing_failed: __('One or more article media items could not be signed. Review them in Media Library, then retry signing.', 'encypher-provenance'),
            encypher_signing_paused: __('Signing is paused, so the retry was not queued. Resume signing in Encypher settings, then try again.', 'encypher-provenance'),
            public_delivery_failed: __('The article is public, but its current public check did not pass. Run the public check again.', 'encypher-provenance')
        };
        return copy[code] || (media
            ? __('This media item could not be signed. Try again or contact your site administrator.', 'encypher-provenance')
            : __('Signing could not finish. Retry signing or contact your site administrator.', 'encypher-provenance'));
    }

    function connectionMissing(state) {
        var code = String(state.failure && (state.failure.code || state.failure.error_code) || '');
        return state.publish_facts.connected === false
            || ['missing_configuration', 'missing_api_key', 'unsafe_api_base_url'].indexOf(code) !== -1;
    }

    function publicDeliveryFailed(state) {
        var code = String(state.failure && (state.failure.code || state.failure.error_code) || '');
        return code === 'public_delivery_failed'
            || state.internal_state === 'public_delivery_failed'
            || state.publish_facts.public_delivery_state === 'failed';
    }

    function safeHttpUrl(value) {
        if (!value) return '';
        try {
            var parsed = new URL(String(value), (window.location && window.location.href) || document.baseURI || undefined);
            return ['http:', 'https:'].indexOf(parsed.protocol) !== -1 && !parsed.username && !parsed.password
                ? parsed.href
                : '';
        } catch (error) {
            return '';
        }
    }

    function policyNeedsSetup(state) {
        var facts = state && state.publish_facts && typeof state.publish_facts === 'object'
            ? state.publish_facts
            : {};
        if (facts.connected === false) return true;
        var keys = ['connected', 'applies', 'protected_publish_enabled', 'fail_open'];
        for (var index = 0; index < keys.length; index += 1) {
            if (typeof facts[keys[index]] !== 'boolean') return true;
        }
        return false;
    }

    function nextPublicationConsequence(state, postStatus) {
        var facts = state && state.publish_facts && typeof state.publish_facts === 'object'
            ? state.publish_facts
            : {};
        if (facts.connected === false) {
            if (facts.waiting_for_connection === true) {
                // A change held before the site was disconnected stays held.
                return facts.held_public_version && facts.held_public_version !== 'none'
                    ? __('This site is not connected, so this update is held until it is.', 'encypher-provenance')
                    : __('This site is not connected, so this article is held until it is.', 'encypher-provenance');
            }
            // Without a credential nothing is held, so the outcome is certain.
            return postStatus === 'publish'
                ? __('This site is not connected, so this update will publish unsigned.', 'encypher-provenance')
                : __('This site is not connected, so this article will publish unsigned.', 'encypher-provenance');
        }
        var keys = ['connected', 'applies', 'protected_publish_enabled', 'fail_open'];
        for (var index = 0; index < keys.length; index += 1) {
            if (typeof facts[keys[index]] !== 'boolean') {
                return __('We cannot confirm whether this site will wait for Encypher.', 'encypher-provenance');
            }
        }
        if (facts.signing_paused === true && facts.connected === true) {
            if (
                facts.protected_publish_enabled === true
                && facts.applies === true
                && facts.fail_open === false
            ) {
                // A protected publication is still held under a pause. A pause
                // is not permission to publish it unsigned.
                return postStatus === 'publish'
                    ? __('Signing is paused. The current public version stays live while these changes wait for signing to resume.', 'encypher-provenance')
                    : __('Signing is paused. The first publication stays private until signing resumes and succeeds.', 'encypher-provenance');
            }
            if (facts.applies === false) {
                return postStatus === 'publish'
                    ? __('Signing is paused. This update publishes now without new signing. Resuming signing does not sign it automatically.', 'encypher-provenance')
                    : __('Signing is paused. This publishes now without a signature. Resuming signing does not sign it automatically.', 'encypher-provenance');
            }
            if (facts.fail_open === true) {
                return postStatus === 'publish'
                    ? __('Signing is paused. This update publishes without waiting and without new signing. Resuming signing does not sign it automatically.', 'encypher-provenance')
                    : __('Signing is paused. This publishes without waiting and without a signature. Resuming signing does not sign it automatically.', 'encypher-provenance');
            }
        }
        if (facts.applies === false) {
            return __('Signing protection does not apply to this article.', 'encypher-provenance');
        }
        if (facts.fail_open === true) {
            return __('This article can publish without waiting for signing, including when signing fails.', 'encypher-provenance');
        }
        if (
            facts.protected_publish_enabled === true
            && facts.applies === true
            && facts.connected === true
            && facts.fail_open === false
        ) {
            return postStatus === 'publish'
                ? __('Your current public version stays live. These changes wait for signing.', 'encypher-provenance')
                : __('This article stays private until signing succeeds.', 'encypher-provenance');
        }
        return __('We cannot confirm whether this site will wait for Encypher.', 'encypher-provenance');
    }

    function signingPaused(state) {
        return !state.media && state.publish_facts.signing_paused === true;
    }

    /**
     * What publishing a held version without signing does next, said before
     * it is confirmed. The release route queues signing afterwards only when
     * the site can queue it, so a pause or a missing connection never reads
     * as later signing. Same sentences as the block editor.
     */
    function releaseCopy(state, postStatus) {
        var isPublished = postStatus === 'publish';
        if (state.publish_facts.connected === false) {
            return __('This site is not connected. Publish now without signing? It stays unsigned until this site is connected and it is signed from Encypher > Archive signing.', 'encypher-provenance');
        }
        if (signingPaused(state)) {
            return isPublished
                ? __('Signing is paused. Publish these changes now without signing? Signing is not queued for them, and resuming signing does not sign them automatically.', 'encypher-provenance')
                : __('Signing is paused. Publish now without signing? Signing is not queued for it, and resuming signing does not sign it automatically.', 'encypher-provenance');
        }
        return isPublished
            ? __('Publish these changes now without signing? WordPress asks for signing again afterwards, and they stay unsigned until signing succeeds.', 'encypher-provenance')
            : __('Publish now without signing? WordPress asks for signing again afterwards, and it stays unsigned until signing succeeds.', 'encypher-provenance');
    }

    /** What happens next to an article released unsigned with no signing queued. */
    function releaseFollowUp(state) {
        if (state.publish_facts.connected === false) {
            return __('It stays unsigned until this site is connected and it is signed from Encypher > Archive signing.', 'encypher-provenance');
        }
        return signingPaused(state)
            ? __('Signing is paused, so signing was not queued. Resuming signing does not sign it automatically.', 'encypher-provenance')
            : __('Signing was not queued. Sign it from Encypher > Archive signing.', 'encypher-provenance');
    }

    /**
     * The held-release control. Its reason field has no name, so it never
     * travels with the post form; the release goes only through the
     * generation-bound route.
     */
    function releaseSection(postId) {
        var inputId = 'encypher-classic-release-reason-' + String(postId);
        // Attributes go through .attr(): jQuery's creation-object form calls a
        // same-named plugin method instead (jQuery UI's autocomplete on the
        // post screen would throw), which would abort the box's redraw.
        var $form = $('<div>').attr({ class: 'encypher-classic-release-form', hidden: 'hidden' })
            .append($('<p>').attr('class', 'description encypher-classic-release-copy'))
            .append($('<label>').attr('for', inputId).text(__('Reason for publishing now', 'encypher-provenance')))
            .append($('<input>').attr({ type: 'text', id: inputId, class: 'widefat encypher-classic-release-reason', autocomplete: 'off' }))
            .append($('<p>').attr('class', 'description').text(__('Your name and reason are kept in the publication record.', 'encypher-provenance')))
            .append($('<p>')
                .append($('<button>').attr({ type: 'button', class: 'button button-primary encypher-classic-release-confirm', disabled: 'disabled' })
                    .text(__('Publish without signing', 'encypher-provenance')))
                .append(' ')
                .append($('<button>').attr({ type: 'button', class: 'button-link encypher-classic-release-close' })
                    .text(__('Keep waiting', 'encypher-provenance'))));
        return $('<div>').attr({ class: 'encypher-classic-release', hidden: 'hidden' })
            .append($('<button>').attr({ type: 'button', class: 'button button-secondary encypher-classic-release-open' })
                .text(__('Publish without signing', 'encypher-provenance')))
            .append($form);
    }

    function releaseReason($release) {
        var $reason = $release.find('.encypher-classic-release-reason');
        return typeof $reason.val === 'function' ? String($reason.val() || '').trim() : '';
    }

    /**
     * Offer the release exactly when the server says this user may release
     * the current held generation. The form stays open only for the
     * generation it was opened on; a newer held version closes it, so a
     * reason is never applied to a version the author did not see.
     */
    function renderRelease($container, state) {
        var canRelease = !state.media
            && state.actions.can_publish_without_protection === true
            && !!state.publication_generation;
        var $release = $container.find('.encypher-classic-release');
        if (canRelease && !$release.length && typeof $container.append === 'function') {
            $container.append(releaseSection($container.attr('data-post-id') || $container.data('post-id')));
            $release = $container.find('.encypher-classic-release');
        }
        if (typeof $release.attr !== 'function') return;
        var openFor = String($release.attr('data-open-generation') || '');
        var open = canRelease && openFor !== '' && openFor === state.publication_generation;
        $release
            .attr('data-generation', canRelease ? state.publication_generation : '')
            .attr('data-open-generation', open ? openFor : '');
        showClassicPart($release, canRelease);
        showClassicPart($release.find('.encypher-classic-release-open'), canRelease && !open);
        showClassicPart($release.find('.encypher-classic-release-form'), open);
        $release.find('.encypher-classic-release-copy').text(
            canRelease ? releaseCopy(state, String($container.attr('data-post-status') || '')) : ''
        );
        $release.find('.encypher-classic-release-open').prop('disabled', !canRelease);
        $release.find('.encypher-classic-release-confirm').prop('disabled', !open || releaseReason($release) === '');
    }

    /** An operation already admitted and running is not recalled by a pause. */
    function signingRunning(state) {
        return !!state.signing_job && state.signing_job.state === 'signing';
    }

    function signingPausedIdle(state) {
        return signingPaused(state) && !signingRunning(state);
    }

    function pausedAttribute(state) {
        var paused = state.publish_facts && state.publish_facts.signing_paused;
        return paused === true ? 'true' : (paused === false ? 'false' : 'unknown');
    }

    function phase(state) {
        if (publicDeliveryFailed(state)) return 'live_failed';
        if (state.severity === 'bypassed' || state.internal_state === 'emergency_unsigned') return 'bypassed';
        if (state.publish_facts.connected === false) return 'needs_setup';
        if (state.publish_facts.applies === false) return 'not_applicable';
        if (state.publish_facts.fail_open === true) return 'fail_open';
        if (
            state.publish_facts.protected_publish_enabled === true
            && state.publish_facts.applies === true
            && state.publish_facts.connected === true
            && state.publish_facts.fail_open === false
        ) return 'waits_for_signing';
        return 'unknown';
    }

    function signingLabel(state) {
        var labels = {
            not_signed: state.media ? __('Media not signed', 'encypher-provenance') : __('No signed record yet', 'encypher-provenance'),
            signing: state.media ? __('Waiting for signing', 'encypher-provenance') : __('Signing in progress', 'encypher-provenance'),
            signed: state.media ? __('Signed record available', 'encypher-provenance') : __('Signed record available', 'encypher-provenance'),
            verified: state.media ? __('Signed record available', 'encypher-provenance') : __('Signed record available', 'encypher-provenance'),
            edited: state.media ? __('File changed since signing', 'encypher-provenance') : __('Changes not signed yet', 'encypher-provenance'),
            needs_attention: state.media ? __('File signing needs attention', 'encypher-provenance') : __('Signing needs attention', 'encypher-provenance'),
            retracted: __('Retracted', 'encypher-provenance')
        };
        // Queued work under a pause is not in progress; an operation already
        // running when the pause began still is.
        if (!state.media && state.display_state === 'signing' && signingPausedIdle(state)) {
            return __('Signing paused; waiting to resume', 'encypher-provenance');
        }
        return labels[state.display_state] || labels.not_signed;
    }

    function publicationLabel(state) {
        if (state.media) return __('Not applicable', 'encypher-provenance');
        if (publicDeliveryFailed(state)) return __('Article is public; check failed', 'encypher-provenance');
        if (state.severity === 'bypassed' || state.internal_state === 'emergency_unsigned') {
            return __('Published without a signed record', 'encypher-provenance');
        }
        if (state.assurance_state === 'live_verified' && checkedNoPage(state)) {
            return __('Public; no page carries marks', 'encypher-provenance');
        }
        if (liveCheckStoppedUnanswered(state)) {
            return __('The public content check could not run', 'encypher-provenance');
        }
        if (state.assurance_state === 'held' && state.publish_facts.waiting_for_connection === true) {
            return __('Waiting for this site to be connected (new version not public)', 'encypher-provenance');
        }
        if (state.assurance_state === 'held' && signingPausedIdle(state)) {
            return __('Waiting for signing to resume (new version not public)', 'encypher-provenance');
        }
        var labels = {
            unknown: __('No publication result yet', 'encypher-provenance'),
            held: __('Waiting for signing (new version not public)', 'encypher-provenance'),
            live_unverified: __('Signed, checking public page', 'encypher-provenance'),
            live_verified: __('Signed and public (public check passed)', 'encypher-provenance'),
            operator_only: __('Signed, not publicly readable (editor-only record)', 'encypher-provenance'),
            bypassed: __('Published without a signed record', 'encypher-provenance'),
            failed: __('Signing needs attention', 'encypher-provenance'),
            cancelled: __('Publication cancelled (that version will not be released)', 'encypher-provenance'),
            superseded: __('Replaced by a newer version', 'encypher-provenance')
        };
        return labels[state.assurance_state] || labels.unknown;
    }

    function label(state) {
        return state.media ? signingLabel(state) : publicationLabel(state);
    }

    function operatorOnlyExplanation(state) {
        return state.assurance_state === 'operator_only'
            ? __('This signed version is available only to editors. No public page check runs for it.', 'encypher-provenance')
            : '';
    }

    /**
     * The verifier never answered and the automatic retries are spent: signed
     * and public, the check could not run, and nothing is still in progress.
     */
    function liveCheckStoppedUnanswered(state) {
        return state.internal_state === 'published_pending_live_verification'
            && !!state.reader_check
            && state.reader_check.state === 'unavailable';
    }

    function shouldPoll(state) {
        // The public-page check does not depend on signing, so it polls on its
        // own. Signing work that only waits for a pause to end cannot move: a
        // poll would loop without end. The tab-return read sees the pause lift.
        return (state.assurance_state === 'live_unverified' && !liveCheckStoppedUnanswered(state))
            || (!signingPausedIdle(state)
                && (state.provenance_state === 'signing'
                    || state.display_state === 'signing'
                    || state.assurance_state === 'held'));
    }

    function stateIconUrl(state) {
        var stateMarks = cfg.stateMarkUrls || {};
        if (
            publicDeliveryFailed(state)
            || state.severity === 'bypassed'
            || state.internal_state === 'emergency_unsigned'
            || state.assurance_state === 'failed'
            || state.display_state === 'needs_attention'
        ) {
            return stateMarks.error || '';
        }
        if (shouldPoll(state)) return cfg.loaderUrl || '';
        if (state.assurance_state === 'live_verified' && checkedNoPage(state)) {
            return stateMarks.unknown || '';
        }
        if (
            state.display_state === 'signed'
            || state.display_state === 'verified'
            || state.assurance_state === 'live_verified'
            || state.assurance_state === 'operator_only'
        ) {
            return stateMarks.success || '';
        }
        if (
            state.display_state === 'not_signed'
            || state.display_state === 'edited'
            || state.assurance_state === 'cancelled'
            || state.assurance_state === 'superseded'
        ) {
            return stateMarks.pending || '';
        }
        return stateMarks.unknown || '';
    }

    function updateStateIcon($container, state) {
        var $icon = $container.find('[data-encypher-state-icon]');
        if (!$icon.length) return;
        var url = stateIconUrl(state);
        if (!url) {
            if (typeof $icon.removeAttr === 'function') $icon.removeAttr('src');
            if (typeof $icon.prop === 'function') $icon.prop('hidden', true);
            return;
        }
        $icon.attr('src', url).prop('hidden', false);
    }


    function route(path) {
        return cfg.restUrl + path;
    }
    function fieldValue(id) {
        if (!document || typeof document.getElementById !== 'function') return '';
        var field = document.getElementById(id);
        return field && typeof field.value === 'string' ? field.value : '';
    }

    function classicContent() {
        if (window.tinyMCE && typeof window.tinyMCE.get === 'function') {
            var editor = window.tinyMCE.get('content');
            if (editor && typeof editor.getContent === 'function') return String(editor.getContent());
        }
        return fieldValue('content');
    }

    function classicPreviewDraft() {
        var draft = {
            content: classicContent(),
            title: fieldValue('title'),
            excerpt: fieldValue('excerpt') || fieldValue('post_excerpt'),
            meta: {}
        };
        var author = fieldValue('post_author_override') || fieldValue('post_author');
        if (/^\d+$/.test(author)) draft.author = Number(author);
        var identity = document && typeof document.getElementById === 'function'
            ? document.getElementById('encypher_identity_profile_id')
            : null;
        if (identity && typeof identity.value === 'string') {
            draft.meta._encypher_identity_profile_id = identity.value;
        }
        return draft;
    }

    function appendText(parent, tag, className, text) {
        var element = document.createElement(tag);
        if (className) element.className = className;
        element.textContent = text;
        parent.appendChild(element);
        return element;
    }

    function clearElement(element) {
        while (element && element.firstChild) element.removeChild(element.firstChild);
    }

    function classicPreviewKey(postId, draft) {
        // This draft has a fixed field order; unlike arbitrary metadata it
        // needs no recursive stable-key sorting.
        return JSON.stringify({ post_id: postId, draft: draft || classicPreviewDraft(), scope: 'article' });
    }

    function classicButton(label, className, action) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'button button-small ' + className;
        button.textContent = label;
        button.addEventListener('click', action);
        return button;
    }

    function permissionLabel(key) {
        return {
            ai_training: __('AI training', 'encypher-provenance'),
            ai_inference: __('AI inference / RAG', 'encypher-provenance'),
            data_mining: __('Data mining / indexing', 'encypher-provenance')
        }[key] || String(key || __('Permission', 'encypher-provenance')).replace(/[_-]+/g, ' ');
    }

    function permissionDecisionLabel(value) {
        var helper = window.EncypherEditorReview;
        return helper && typeof helper.permissionValueLabel === 'function'
            ? helper.permissionValueLabel(value)
            : __('Not specified', 'encypher-provenance');
    }

    function classicDisclosureScopeLabel(rawScope) {
        var scope = String(rawScope || '');
        if (scope.toLowerCase() === 'article') return __('Article', 'encypher-provenance');
        if (/^block:[^:]+(?::.*)?$/.test(scope)) return __('Article section', 'encypher-provenance');
        var asset = scope.match(/^asset:\d+(?::(.*))?$/);
        if (asset) {
            return asset[1] === 'source-record'
                ? __('Original file metadata', 'encypher-provenance')
                : __('Article media', 'encypher-provenance');
        }
        return __('Article provenance data', 'encypher-provenance');
    }

    function classicHandoffText(ui, handoff) {
        var articleUrl = safeHttpUrl(handoff.article_url);
        var responsibleRole = ui.responsibleRole || __('a WordPress site administrator', 'encypher-provenance');
        var lines = [
            __('Encypher publishing support summary', 'encypher-provenance'),
            __('Scope: whole article', 'encypher-provenance'),
            sprintf(/* translators: %s is the reason signing needs attention. */ __('Known blocker: %s', 'encypher-provenance'), ui.blocker || __('Encypher publishing needs attention.', 'encypher-provenance')),
            sprintf(/* translators: %s names the person or role responsible for resolving the issue. */ __('Responsible role: %s', 'encypher-provenance'), responsibleRole),
            sprintf(/* translators: %s describes what will happen when the article is published. */ __('Publish consequence: %s', 'encypher-provenance'), ui.consequence || __('Could not confirm', 'encypher-provenance'))
        ];
        if (articleUrl) lines.push(sprintf(/* translators: %s is the article URL. */ __('Article link: %s', 'encypher-provenance'), articleUrl));
        lines.push(__('This summary contains no article content, credentials, or diagnostic secrets.', 'encypher-provenance'));
        return Array.from(lines.join('\n')).slice(0, 2048).join('');
    }

    function renderClassicPreview(ui) {
        if (!ui || ui.redrawTimer) return;
        // An empty preview has no draft-dependent content. In particular,
        // status polling must not read TinyMCE merely to keep these controls.
        var currentKey = ui.data ? classicPreviewKey(ui.postId) : '';
        var renderKey = JSON.stringify([currentKey === ui.key, ui.key, ui.data, ui.loading, ui.capturing,
            ui.failed, ui.captureFailed, ui.rightsFailed, ui.blocker, ui.needsSetup, ui.consequence, ui.responsibleRole]);
        if (ui.renderKey === renderKey) return;
        ui.renderKey = renderKey;
        ui.renderedLoading = ui.loading;
        var fresh = ui.data && ui.key === currentKey;
        var preview = fresh ? ui.data : null;
        var renderLoading = function (body, text) {
            clearElement(body);
            appendText(body, 'p', 'description', text);
        };
        if (ui.loading) {
            renderLoading(ui.disclosureBody, __('Preparing a preview from the current unsaved article...', 'encypher-provenance'));
            renderLoading(ui.permissionBody, __('Checking current permission decisions...', 'encypher-provenance'));
            renderLoading(ui.handoffBody, __('Loading recovery options...', 'encypher-provenance'));
            return;
        }
        if (!fresh && ui.data) {
            [
                [ui.disclosureBody, false],
                [ui.permissionBody, true],
                [ui.handoffBody, false]
            ].forEach(function (entry) {
                clearElement(entry[0]);
                appendText(entry[0], 'p', 'description encypher-preview-stale', __('The article changed. Refresh before relying on this information.', 'encypher-provenance'));
                entry[0].appendChild(classicButton(__('Refresh', 'encypher-provenance'), 'encypher-classic-preview-refresh', function () {
                    loadClassicPreview(ui, entry[1]);
                }));
            });
            return;
        }

        clearElement(ui.disclosureBody);
        if (!preview || !preview.available) {
            appendText(ui.disclosureBody, 'p', 'description', ui.failed
                ? __('The public-information preview is unavailable. No article data was saved or signed.', 'encypher-provenance')
                : __('Public information cannot be previewed from the current server record.', 'encypher-provenance'));
        } else {
            appendText(ui.disclosureBody, 'p', 'description encypher-disclosure-boundary',
                __('This table covers supported provenance metadata for the article, blocks, and media. It is not a full privacy audit of article text, media bytes, signer certificates, or other WordPress data.', 'encypher-provenance'));
            var rows = document.createElement('ul');
            rows.className = 'encypher-disclosure-rows';
            preview.disclosure.rows.forEach(function (row) {
                var item = document.createElement('li');
                item.setAttribute('data-encypher-disclosure-scope', row.scope);
                item.setAttribute('data-encypher-included', row.included === null ? 'unknown' : String(row.included));
                item.setAttribute('data-encypher-shown', row.shown === null ? 'unknown' : String(row.shown));
                appendText(item, 'strong', '', sprintf(__('%1$s: %2$s', 'encypher-provenance'), classicDisclosureScopeLabel(row.scope), row.field));
                appendText(item, 'span', 'encypher-disclosure-value', row.value || __('No value', 'encypher-provenance'));
                appendText(item, 'span', 'encypher-disclosure-state', sprintf(
                    /* translators: %1$s and %2$s are Yes, No or Unknown for signed-record inclusion and reader-summary visibility. */ __('Included in signed record: %1$s. Shown in reader summary: %2$s.', 'encypher-provenance'),
                    row.included === null ? __('Unknown', 'encypher-provenance') : (row.included ? __('Yes', 'encypher-provenance') : __('No', 'encypher-provenance')),
                    row.shown === null ? __('Unknown', 'encypher-provenance') : (row.shown ? __('Yes', 'encypher-provenance') : __('No', 'encypher-provenance'))
                ));
                rows.appendChild(item);
            });
            ui.disclosureBody.appendChild(rows);
            preview.disclosure.warnings.forEach(function (warning) {
                appendText(ui.disclosureBody, 'p', 'description encypher-editorial-warning', warning);
            });
            appendText(ui.disclosureBody, 'p', 'description',
                __('Original files may already contain their own disclosed source records. Those source records stay separate from this site\'s declarations. Hiding a reader-summary field does not remove records that were already distributed.', 'encypher-provenance'));
            appendText(ui.disclosureBody, 'p', 'description encypher-editorial-warning',
                __('Changing these settings affects a future signed version only. Records already distributed cannot be taken back by editing this article.', 'encypher-provenance'));
        }
        appendText(ui.disclosureBody, 'p', 'description', __('Previewing does not save, publish, or sign the article.', 'encypher-provenance'));
        ui.disclosureBody.appendChild(classicButton(__('Refresh public information', 'encypher-provenance'), 'encypher-classic-preview-refresh', function () {
            loadClassicPreview(ui, false);
        }));

        clearElement(ui.permissionBody);
        appendText(ui.permissionBody, 'p', 'description', __('Scope: current article permission decisions.', 'encypher-provenance'));
        var review = preview ? preview.rights_review : null;
        var rightsRequested = review && review.reason !== 'not_requested';
        if (!rightsRequested) {
            appendText(ui.permissionBody, 'p', 'description',
                __('Open this review to check current permission decisions and review history.', 'encypher-provenance'));
        } else if (!review.available) {
            var currentKnown = review.current_permissions && Object.keys(review.current_permissions).length;
            var baselineKnown = review.reviewed_permissions && Object.keys(review.reviewed_permissions).length;
            appendText(ui.permissionBody, 'p', 'description', !currentKnown
                ? __('Current permission decisions are unavailable.', 'encypher-provenance')
                : (!baselineKnown
                    ? __('No earlier permission review is available, so permission changes cannot be compared.', 'encypher-provenance')
                    : __('The permission comparison is unavailable.', 'encypher-provenance')));
        } else {
            if (review.reviewed_at) appendText(ui.permissionBody, 'p', 'description', sprintf(/* translators: %s is the date and time of the earlier permission review. */ __('Compared with decisions reviewed on %s.', 'encypher-provenance'), review.reviewed_at));
            if (!review.changes.length) {
                appendText(ui.permissionBody, 'p', '', __('No permission changes were found since that review.', 'encypher-provenance'));
            } else {
                var changes = document.createElement('ul');
                changes.className = 'encypher-permission-changes';
                review.changes.forEach(function (change) {
                    var changeRow = document.createElement('li');
                    changeRow.setAttribute('data-encypher-permission', change.key);
                    appendText(changeRow, 'strong', '', permissionLabel(change.key));
                    appendText(changeRow, 'span', '', sprintf(/* translators: %s is the previous permission decision. */ __('Before: %s', 'encypher-provenance'), permissionDecisionLabel(change.before)));
                    appendText(changeRow, 'span', '', sprintf(/* translators: %s is the current permission decision. */ __('Now: %s', 'encypher-provenance'), permissionDecisionLabel(change.after)));
                    changes.appendChild(changeRow);
                });
                ui.permissionBody.appendChild(changes);
            }
        }
        appendText(ui.permissionBody, 'p', 'description',
            __('If this article is scheduled, Encypher uses the terms available when it signs.', 'encypher-provenance'));
        appendText(ui.permissionBody, 'p', 'description',
            __('This permission review is separate from the last-signed-version comparison below.', 'encypher-provenance'));
        if (preview && rightsRequested && preview.handoff.can_edit_article) {
            ui.permissionBody.appendChild(classicButton(__('Save current decisions for comparison', 'encypher-provenance'), 'encypher-classic-capture-rights-review', function () {
                captureClassicRightsReview(ui);
            }));
        }
        if (ui.captureFailed) {
            appendText(ui.permissionBody, 'p', 'description', __('The permission review was not saved. Your article and rights choices were not changed.', 'encypher-provenance'));
        }
        if (ui.rightsFailed) {
            appendText(ui.permissionBody, 'p', 'description',
                __('Current permission decisions could not be refreshed. The last known comparison, if any, remains shown.', 'encypher-provenance'));
        }
        ui.permissionBody.appendChild(classicButton(__('Refresh permission review', 'encypher-provenance'), 'encypher-classic-preview-refresh', function () {
            loadClassicPreview(ui, true);
        }));

        clearElement(ui.handoffBody);
        var handoff = preview ? preview.handoff : null;
        if (!handoff) {
            appendText(ui.handoffBody, 'p', 'description', __('Load the available recovery options for your role.', 'encypher-provenance'));
        } else if (handoff.can_manage_site) {
            appendText(ui.handoffBody, 'p', 'description',
                __('You can manage this WordPress site. Organization terms and rights policy still belong to an authorized organization rights manager.', 'encypher-provenance'));
            [['setup_url', __('Open site setup', 'encypher-provenance')], ['support_url', __('Open support', 'encypher-provenance')]].forEach(function (entry) {
                var url = safeHttpUrl(handoff[entry[0]]);
                if (!url) return;
                var link = document.createElement('a');
                link.className = 'button button-small';
                link.href = url;
                link.textContent = entry[1];
                ui.handoffBody.appendChild(link);
            });
        } else {
            appendText(ui.handoffBody, 'p', 'description',
                __('You cannot change site setup from this screen. Copy or download this short support summary and send it to the responsible person.', 'encypher-provenance'));
            var handoffText = classicHandoffText(ui, handoff);
            ui.handoffBody.appendChild(classicButton(__('Copy support summary', 'encypher-provenance'), 'encypher-classic-copy-handoff', function () {
                var write = typeof navigator !== 'undefined' && navigator.clipboard && navigator.clipboard.writeText
                    ? navigator.clipboard.writeText(handoffText)
                    : Promise.reject(new Error('clipboard_unavailable'));
                write.then(function () {
                    appendText(ui.handoffBody, 'p', 'description', __('Support summary copied. Nothing was sent automatically.', 'encypher-provenance'));
                }).catch(function () {
                    var field = null;
                    var previousFocus = document.activeElement;
                    var copied = false;
                    try {
                        field = document.createElement('textarea');
                        field.value = handoffText;
                        field.setAttribute('readonly', 'readonly');
                        field.style.position = 'fixed';
                        field.style.opacity = '0';
                        document.body.appendChild(field);
                        field.select();
                        copied = document.execCommand('copy');
                    } catch (error) {
                        copied = false;
                    } finally {
                        if (field && field.parentNode) field.parentNode.removeChild(field);
                        if (previousFocus && typeof previousFocus.focus === 'function') previousFocus.focus();
                    }
                    appendText(ui.handoffBody, 'p', 'description', copied
                        ? __('Support summary copied. Nothing was sent automatically.', 'encypher-provenance')
                        : __('Copy failed. Download the support summary instead.', 'encypher-provenance'));
                });
            }));
            ui.handoffBody.appendChild(classicButton(__('Download support summary', 'encypher-provenance'), 'encypher-classic-download-handoff', function () {
                var url = '';
                var link = null;
                try {
                    var blob = new Blob([handoffText], { type: 'text/plain;charset=utf-8' });
                    url = window.URL.createObjectURL(blob);
                    link = document.createElement('a');
                    link.href = url;
                    link.download = 'encypher-publishing-support-summary.txt';
                    document.body.appendChild(link);
                    link.click();
                    appendText(ui.handoffBody, 'p', 'description', __('Support summary downloaded to this device. Nothing was sent automatically.', 'encypher-provenance'));
                } catch (error) {
                    appendText(ui.handoffBody, 'p', 'description', __('Download failed. Copy the support summary instead.', 'encypher-provenance'));
                } finally {
                    if (link && link.parentNode) link.parentNode.removeChild(link);
                    if (url) window.setTimeout(function () { window.URL.revokeObjectURL(url); }, 0);
                }
            }));
        }
        var setupControl = ui.$container.find('.encypher-classic-setup-link');
        var authorizedSetupUrl = handoff && handoff.can_manage_site ? safeHttpUrl(handoff.setup_url) : '';
        if (authorizedSetupUrl) {
            setupControl.show().find('a').attr('href', authorizedSetupUrl);
        } else {
            // A site that needs setup keeps the server-rendered line, which
            // is already Connect or 'ask an administrator' by capability.
            setupControl.toggle(ui.needsSetup === true);
        }
        ui.handoffBody.appendChild(classicButton(handoff ? __('Refresh recovery options', 'encypher-provenance') : __('Load recovery options', 'encypher-provenance'), 'encypher-classic-preview-refresh', function () {
            loadClassicPreview(ui, false);
        }));
    }

    function loadClassicPreview(ui, includeRights) {
        if (!ui) return;
        if (ui.redrawTimer) {
            window.clearTimeout(ui.redrawTimer);
            ui.redrawTimer = null;
        }
        var requestRights = includeRights === true;
        if (ui.loading) {
            if (requestRights) ui.queuedRights = true;
            return;
        }
        var helper = window.EncypherEditorReview;
        if (!helper || typeof helper.normalizeEditorPreview !== 'function') return;
        ui.requestId += 1;
        var requestId = ui.requestId;
        var draft = classicPreviewDraft();
        var key = classicPreviewKey(ui.postId, draft);
        ui.loading = true;
        ui.failed = false;
        ui.rightsFailed = false;
        renderClassicPreview(ui);
        ui.request = $.ajax({
            url: route('editor-preview'),
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ post_id: ui.postId, draft: draft, include_rights: requestRights }),
            beforeSend: function (xhr) { xhr.setRequestHeader('X-WP-Nonce', cfg.nonce); }
        }).done(function (response) {
            if (requestId !== ui.requestId || key !== classicPreviewKey(ui.postId)) return;
            var normalized = helper.normalizeEditorPreview(response);
            var previousReview = ui.data && ui.key === key ? ui.data.rights_review : null;
            if (!requestRights
                && normalized.rights_review.reason === 'not_requested'
                && previousReview
                && previousReview.reason !== 'not_requested') {
                normalized.rights_review = previousReview;
            }
            ui.key = key;
            ui.data = normalized;
            ui.failed = false;
        }).fail(function () {
            if (requestId !== ui.requestId || key !== classicPreviewKey(ui.postId)) return;
            if (requestRights) {
                ui.rightsFailed = true;
                if (ui.data && ui.key === key) return;
            }
            ui.data = null;
            ui.failed = true;
        }).always(function () {
            if (requestId !== ui.requestId) return;
            ui.loading = false;
            ui.request = null;
            var queuedRights = ui.queuedRights === true
                || (!requestRights
                    && ui.permissionDetails
                    && ui.permissionDetails.open
                    && ui.data
                    && ui.data.rights_review
                    && ui.data.rights_review.reason === 'not_requested');
            ui.queuedRights = false;
            renderClassicPreview(ui);
            if (queuedRights && !requestRights) loadClassicPreview(ui, true);
        });
    }

    function captureClassicRightsReview(ui) {
        if (!ui || ui.capturing || ui.redrawTimer || !ui.data) return;
        ui.captureId += 1;
        var captureId = ui.captureId;
        var requestedPost = String(ui.postId);
        var requestedKey = classicPreviewKey(ui.postId);
        if (ui.key !== requestedKey) return;
        ui.capturing = true;
        ui.captureFailed = false;
        ui.captureRequest = $.ajax({
            url: route('editor-rights-review'),
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ post_id: ui.postId }),
            beforeSend: function (xhr) { xhr.setRequestHeader('X-WP-Nonce', cfg.nonce); }
        }).done(function (response) {
            if (captureId !== ui.captureId
                || requestedPost !== String(ui.postId)
                || requestedKey !== classicPreviewKey(ui.postId)
                || !ui.data
                || ui.key !== requestedKey) return;
            ui.data.rights_review = window.EncypherEditorReview.normalizeRightsReview(response);
            ui.captureFailed = false;
        }).fail(function () {
            if (captureId !== ui.captureId
                || requestedPost !== String(ui.postId)
                || requestedKey !== classicPreviewKey(ui.postId)) return;
            ui.captureFailed = true;
        }).always(function () {
            if (captureId !== ui.captureId) return;
            ui.capturing = false;
            ui.captureRequest = null;
            renderClassicPreview(ui);
        });
    }

    function initializeClassicPreview($container) {
        if (!document || typeof document.createElement !== 'function' || typeof $container.get !== 'function') return;
        var root = $container.get(0);
        if (!root || root._encypherPreview || $container.data('post-type') === 'attachment') return;
        var ui = {
            postId: Number($container.data('post-id') || 0),
            requestId: 0,
            captureId: 0,
            request: null,
            loading: false,
            failed: false,
            rightsFailed: false,
            queuedRights: false,
            captureFailed: false,
            key: '',
            $container: $container,
            blocker: '',
            consequence: '',
            responsibleRole: __('a WordPress site administrator', 'encypher-provenance')
        };
        var makeDetails = function (className, label, includeRights) {
            var details = document.createElement('details');
            details.className = className;
            appendText(details, 'summary', '', label);
            var body = document.createElement('div');
            body.className = className.split(' ')[0] + '__body';
            details.appendChild(body);
            details.addEventListener('toggle', function () {
                var review = ui.data && ui.data.rights_review;
                var needsRights = includeRights === true
                    && (!review || review.reason === 'not_requested');
                if (details.open
                    && ((!ui.data || ui.key !== classicPreviewKey(ui.postId)) || needsRights)) {
                    loadClassicPreview(ui, includeRights);
                }
            });
            return { details: details, body: body };
        };
        var disclosure = makeDetails('encypher-public-information encypher-classic-public-information', __('Review public information', 'encypher-provenance'), false);
        $container.find('.encypher-classic-setup-link').hide();
        var permission = makeDetails('encypher-permission-review encypher-classic-permission-review', __('Article permission review', 'encypher-provenance'), true);
        var handoff = makeDetails('encypher-blocker-handoff encypher-classic-blocker-handoff', __('Get help with this blocker', 'encypher-provenance'), false);
        handoff.details.hidden = true;
        ui.disclosureBody = disclosure.body;
        ui.permissionBody = permission.body;
        ui.handoffBody = handoff.body;
        ui.handoffDetails = handoff.details;
        ui.permissionDetails = permission.details;
        var credit = $container.find('.encypher-classic-credit-rights');
        var attention = $container.find('.encypher-classic-attention');
        if (typeof credit.get === 'function' && credit.get(0)) credit.get(0).appendChild(disclosure.details);
        if (typeof attention.get === 'function' && attention.get(0)) {
            attention.get(0).appendChild(permission.details);
            attention.get(0).appendChild(handoff.details);
        }
        root._encypherPreview = ui;
        var markPreviewStale = function () {
            ui.requestId += 1;
            ui.captureId += 1;
            if (ui.request && typeof ui.request.abort === 'function') ui.request.abort();
            if (ui.captureRequest && typeof ui.captureRequest.abort === 'function') ui.captureRequest.abort();
            ui.captureRequest = null;
            ui.request = null;
            ui.loading = false;
            ui.capturing = false;
            ui.queuedRights = false;
            if (ui.redrawTimer) window.clearTimeout(ui.redrawTimer);
            ui.redrawTimer = window.setTimeout(function () {
                ui.redrawTimer = null;
                // Nothing rendered from the draft means there is no key to
                // recompute and no DOM to replace.
                if (ui.data || ui.renderedLoading) renderClassicPreview(ui);
            }, PREVIEW_REDRAW_DELAY);
        };
        ['title', 'excerpt', 'post_excerpt', 'content', 'post_author', 'post_author_override', 'encypher_identity_profile_id'].forEach(function (id) {
            var field = document.getElementById(id);
            if (!field || typeof field.addEventListener !== 'function') return;
            field.addEventListener('input', markPreviewStale);
            field.addEventListener('change', markPreviewStale);
        });
        if (window.tinyMCE && typeof window.tinyMCE.get === 'function') {
            var visualEditor = window.tinyMCE.get('content');
            if (visualEditor && typeof visualEditor.on === 'function') {
                visualEditor.on('change input undo redo', markPreviewStale);
            }
        }
        renderClassicPreview(ui);
        if (typeof window.addEventListener === 'function') {
            window.addEventListener('pagehide', function () {
                if (ui.redrawTimer) window.clearTimeout(ui.redrawTimer);
                ui.redrawTimer = null;
                ui.requestId += 1;
                ui.captureId += 1;
                if (ui.request && typeof ui.request.abort === 'function') ui.request.abort();
                if (ui.captureRequest && typeof ui.captureRequest.abort === 'function') ui.captureRequest.abort();
                ui.captureRequest = null;
                ui.request = null;
            });
        }
    }

    function updateClassicHandoffContext($container, state, blocker, hasBlocker) {
        if (typeof $container.get !== 'function') return;
        var root = $container.get(0);
        var ui = root && root._encypherPreview;
        if (!ui) return;
        ui.blocker = blocker;
        ui.needsSetup = policyNeedsSetup(state);
        ui.handoffDetails.hidden = hasBlocker !== true;
        ui.consequence = nextPublicationConsequence(state, String($container.attr('data-post-status') || ''));
        var code = String(state.failure && (state.failure.code || state.failure.error_code) || '');
        ui.responsibleRole = ['identity_profile_catalog_stale', 'identity_profile_unavailable'].indexOf(code) !== -1
            ? __('an authorized organization rights manager, with a WordPress administrator if site changes are needed', 'encypher-provenance')
            : __('a WordPress site administrator', 'encypher-provenance');
        renderClassicPreview(ui);
    }

    function articleReview($container, response, state) {
        if (state.media) return;
        var $readiness = $container.find('.encypher-classic-readiness');
        var failureCode = String(state.failure && (state.failure.code || state.failure.error_code) || '');
        var mediaErrors = Array.isArray(response && response.sign_errors) ? response.sign_errors : [];
        if (state.publish_facts.connected === false) {
            // The outcome sentence and its one action already say this; the
            // attention section is hidden (setStatus), so it holds nothing.
            $readiness.text('');
        } else if (policyNeedsSetup(state)) {
            $readiness.text(__('Site connection and signing policy need attention.', 'encypher-provenance'));
        } else if (String($container.attr('data-identity-available') || '1') === '0') {
            $readiness.text(__('The saved signing identity is no longer available. Choose an authorized identity before signing.', 'encypher-provenance'));
        } else if (['identity_profile_catalog_stale', 'identity_profile_unavailable'].indexOf(failureCode) !== -1) {
            $readiness.text(__('The signing identity issue is reported above. Choose an available identity before signing.', 'encypher-provenance'));
        } else if (state.failure) {
            $readiness.text(__('A signing or public-check issue is reported above. Use the available action, then check again.', 'encypher-provenance'));
        } else if (mediaErrors.length) {
            $readiness.text(mediaErrors.length === 1
                ? __('1 article media item needs attention. Review it in Media Library before publishing.', 'encypher-provenance')
                : sprintf(
                    /* translators: %d is the number of article media items requiring attention. */ __('%d article media items need attention. Review them in Media Library before publishing.', 'encypher-provenance'),
                    mediaErrors.length
                ));
        } else if (state.display_state === 'needs_attention') {
            $readiness.text(__('A signing issue is reported above. Review it before publishing.', 'encypher-provenance'));
        } else {
            $readiness.text(__('No signing issues reported for this article.', 'encypher-provenance'));
        }
        updateClassicHandoffContext(
            $container,
            state,
            $readiness.text(),
            policyNeedsSetup(state)
                || String($container.attr('data-identity-available') || '1') === '0'
                || ['identity_profile_catalog_stale', 'identity_profile_unavailable'].indexOf(failureCode) !== -1
                || Boolean(state.failure)
                || mediaErrors.length > 0
                || state.display_state === 'needs_attention'
        );

        var reviewApi = window.EncypherEditorReview;
        var review = reviewApi && typeof reviewApi.normalizeEditorReview === 'function'
            ? reviewApi.normalizeEditorReview(response && response.editor_review)
            : { available: false, reason: 'review_helper_unavailable', reference: null };
        var $comparison = $container.find('.encypher-classic-comparison');
        var $technical = $container.find('.encypher-classic-comparison-technical');
        if (!review.available) {
            if (review.reason === 'no_committed_reference') {
                $comparison.text(__('Comparison available after the next successful signing.', 'encypher-provenance'));
            } else {
                $comparison.text(__('The saved comparison is unavailable, so changes cannot be confirmed.', 'encypher-provenance'));
            }
            $technical.text(sprintf(
                /* translators: %s is the status of the comparison with the signed version. */ __('Comparison status: %s', 'encypher-provenance'),
                review.reason || 'unknown'
            ));
            return;
        }
        var reference = review.reference;
        var changes = [];
        if (fieldValue('title') !== reference.title) changes.push(__('title', 'encypher-provenance'));
        var excerpt = fieldValue('excerpt') || fieldValue('post_excerpt');
        if (excerpt !== reference.excerpt) changes.push(__('excerpt', 'encypher-provenance'));
        if (classicContent() !== reference.content) changes.push(__('body', 'encypher-provenance'));
        $comparison.text(changes.length
            ? (changes.length === 1
                ? sprintf(
                    /* translators: %s is the name of the changed article field. */ __('1 article field changed: %s. The change is not in the last signed version.', 'encypher-provenance'),
                    changes[0]
                )
                : sprintf(
                    /* translators: %1$d is the number of changed article fields; %2$s lists their names. */ __('%1$d article fields changed: %2$s. These changes are not in the last signed version.', 'encypher-provenance'),
                    changes.length,
                    changes.join(', ')
                ))
            : __('No title, excerpt, or body changes found in this comparison.', 'encypher-provenance'));
        $technical.text(sprintf(
            /* translators: %1$s identifies the signed version; %2$s is when it was saved. */ __('Comparison reference: signed version %1$s, saved %2$s', 'encypher-provenance'),
            reference.generation,
            reference.signed_at
        ));
    }



    /**
     * Show or hide one part of the box. The server may render a part with
     * the hidden attribute, so the attribute and the display toggle move
     * together.
     */
    function showClassicPart($element, visible) {
        $element.prop('hidden', !visible).toggle(visible);
    }

    var classicStates = new Map();

    function setStatus($container, state, message, cls) {
        classicStates.set(String($container.data('post-id')), state);
        var failure = state.failure && typeof state.failure === 'object' ? state.failure : {};
        $container
            .attr('data-encypher-provenance-state', state.provenance_state)
            .attr('data-encypher-assurance-state', state.assurance_state)
            .attr('data-encypher-display-state', state.display_state)
            .attr('data-encypher-publish-phase', phase(state))
            .attr('data-generation', state.publication_generation || '')
            .attr('data-failure-code', failure.code || failure.error_code || '')
            .attr('data-correlation-id', failure.correlation_id || failure.request_id || '')
            .attr('data-encypher-signing-paused', pausedAttribute(state));
        $container.find('.status-value')
            .text(signingLabel(state))
            .attr('data-status', state.display_state)
            .attr('data-encypher-provenance-state', state.provenance_state)
            .attr('data-encypher-assurance-state', state.assurance_state)
            .attr('data-encypher-display-state', state.display_state);
        updateStateIcon($container, state);
        $container.find('.publication-status-value')
            .text(publicationLabel(state))
            .attr('data-encypher-assurance-state', state.assurance_state);
        $container.find('.publication-status-row').toggle(state.assurance_state !== 'unknown' && publicationLabel(state) !== signingLabel(state));
        $container.find('.encypher-classic-publish-consequence').text(
            nextPublicationConsequence(state, String($container.attr('data-post-status') || ''))
        );
        $container.find('.encypher-classic-setup-link').toggle(policyNeedsSetup(state));
        if (!state.media) {
            // A site that is not connected says so once, in the outcome
            // sentence, with one action: no attention section, no Not yet
            // signed row and no Refresh button (same rule as the block editor).
            var disconnected = state.publish_facts.connected === false;
            showClassicPart($container.find('.encypher-classic-attention'), !disconnected);
            showClassicPart($container.find('.encypher-classic-actions'), !disconnected);
            showClassicPart($container.find('.status-row'), !(disconnected && state.display_state === 'not_signed'));
        }
        $container.find('.encypher-classic-current-settings').prop(
            'open',
            String($container.attr('data-identity-available') || '1') === '0' || Boolean(state.failure)
        );
        var $msg = $container.find('.status-message');
        $msg.text(message || '').removeClass('error success');
        if (message && cls) $msg.addClass(cls);
        var receiptUrl = safeHttpUrl(state.receipt && state.receipt.url);
        if (receiptUrl) {
            $container.find('.verification-link').show().find('a').attr('href', receiptUrl).attr('rel', 'noopener noreferrer');
        } else {
            $container.find('.verification-link').hide();
        }
        var canRetry = !publicDeliveryFailed(state) && !connectionMissing(state) && state.actions.can_retry === true;
        $container.find('.encypher-provenance-retry')
            .text(state.display_state === 'not_signed'
                ? (state.media ? __('Sign media now', 'encypher-provenance') : __('Sign article now', 'encypher-provenance'))
                : (state.media ? __('Retry media signing', 'encypher-provenance') : __('Retry signing', 'encypher-provenance')))
            .prop('disabled', !canRetry)
            .toggle(canRetry);
        var $cancel = $container.find('.encypher-provenance-cancel');
        var $actions = $container.find('.encypher-classic-actions');
        var protectedCandidate = !publicDeliveryFailed(state)
            && state.publish_facts.protected_publish_enabled === true
            && state.publish_facts.applies === true
            && state.publish_facts.connected === true
            && state.publish_facts.fail_open === false;
        var canCancel = protectedCandidate
            && (state.assurance_state === 'held' || state.assurance_state === 'failed')
            && state.actions.can_cancel === true
            && state.publication_generation;
        if (canCancel && typeof $actions.append === 'function' && !$cancel.length) {
            $actions.append(
                $('<button>', { type: 'button', class: 'button-link-delete encypher-provenance-cancel' })
                    .text(__('Cancel held publication', 'encypher-provenance'))
            );
            $cancel = $container.find('.encypher-provenance-cancel');
        }
        if (canCancel && typeof $cancel.show === 'function') {
            $cancel.attr('data-generation', state.publication_generation).show().prop('disabled', false);
        } else if (typeof $cancel.hide === 'function') {
            $cancel.hide();
        }
        renderRelease($container, state);
    }

    var classicStatusSlots = new Map();

    function requestStatus($container, postId, announce, carriedMessage) {
        var postType = $container.data('post-type') || '';
        var endpoint = postType === 'attachment' ? 'media-status' : 'status';
        var query = postType === 'attachment' ? 'attachment_id=' : 'post_id=';
        var join = cfg.restUrl.indexOf('?') === -1 ? '?' : '&';
        // One slot per post: the newest read owns the box and the one poll
        // timer. An older read that answers late, or a poll it scheduled, is
        // dropped, so overlapping triggers cannot multiply polls or let a
        // stale answer overwrite a fresher one.
        var slotKey = postType + ':' + postId;
        var slot = classicStatusSlots.get(slotKey);
        if (!slot) {
            slot = { sequence: 0, request: null, timer: null };
            classicStatusSlots.set(slotKey, slot);
        }
        clearTimeout(slot.timer);
        slot.timer = null;
        var superseded = slot.request;
        var sequence = ++slot.sequence;
        var isCurrent = function () { return slot.sequence === sequence; };
        var request = $.ajax({
            url: route(endpoint) + join + query + postId,
            method: 'GET',
            beforeSend: function (xhr) {
                xhr.setRequestHeader('X-WP-Nonce', cfg.nonce);
            }
        });
        slot.request = request;
        if (superseded && typeof superseded.abort === 'function') superseded.abort();
        return request.done(function (response) {
            if (!isCurrent()) return;
            slot.request = null;
            var state = normalize(response, postType === 'attachment');
            var polling = shouldPoll(state);
            var failed = state.assurance_state === 'failed' || state.display_state === 'needs_attention';
            var operatorCopy = operatorOnlyExplanation(state);
            var carried = carriedMessage && !failed ? carriedMessage : '';
            var message = publicDeliveryFailed(state)
                ? __('The article is public, but its signed-record check failed. Check the public page again.', 'encypher-provenance')
                : (operatorCopy || (failed
                    ? failureCopy(state.failure, state.media)
                    : (carried || (announce && !polling ? label(state) : ''))));
            setStatus($container, state, message, message ? ((failed || carried) ? 'error' : (operatorCopy ? '' : 'success')) : '');
            articleReview($container, response, state);
            var reportUrl = safeHttpUrl(response.verification_url || response.manifest_url || (state.receipt && state.receipt.url) || '');
            if (reportUrl) {
                $container.find('.verification-link').show().find('a')
                    .attr('href', reportUrl)
                    .attr('rel', 'noopener noreferrer');
            }
            if (polling) {
                slot.timer = setTimeout(function () {
                    slot.timer = null;
                    requestStatus($container, postId, false);
                }, POLL_INTERVAL);
            }
        }).fail(function () {
            // A superseded read (aborted or answered late) never reports.
            if (!isCurrent()) return;
            slot.request = null;
            $container.find('.status-message')
                .text(__('Could not refresh Encypher status. Try again.', 'encypher-provenance'))
                .removeClass('success')
                .addClass('error');
            $container.find('.encypher-provenance-retry, .encypher-provenance-cancel').hide().prop('disabled', true);
            // Unknown eligibility offers no release either.
            showClassicPart($container.find('.encypher-classic-release'), false);
            $container.find('.encypher-classic-release-confirm, .encypher-classic-release-open').prop('disabled', true);
            if (postType !== 'attachment') {
                // The policy is unknown again, so the full box comes back,
                // including Refresh to try again.
                showClassicPart($container.find('.encypher-classic-attention'), true);
                showClassicPart($container.find('.encypher-classic-actions'), true);
                showClassicPart($container.find('.status-row'), true);
                $container.find('.encypher-classic-publish-consequence').text(
                    __('We cannot confirm whether this site will wait for Encypher.', 'encypher-provenance')
                );
                $container.find('.encypher-classic-setup-link').hide();
                $container.find('.encypher-classic-readiness').text(
                    __('Encypher status could not be refreshed, so signing issues cannot be confirmed.', 'encypher-provenance')
                );
                $container.find('.encypher-classic-comparison').text(
                    __('The saved comparison is unavailable, so changes cannot be confirmed.', 'encypher-provenance')
                );
                updateClassicHandoffContext(
                    $container,
                    normalize({}, false),
                    __('Encypher status could not be refreshed, so signing issues cannot be confirmed.', 'encypher-provenance'),
                    true
                );
                $container.find('.encypher-classic-comparison-technical').text(
                    __('Comparison status: status request failed', 'encypher-provenance')
                );
            }
        });
    }

    $(document).on('click', '.encypher-provenance-verify', function (event) {
        event.preventDefault();
        var $button = $(this);
        var $container = $button.closest('.encypher-provenance-classic');
        var postId = $button.data('post-id') || $container.data('post-id');
        $button.prop('disabled', true);
        requestStatus($container, postId, true).always(function () {
            $button.prop('disabled', false);
        });
    });

    $(document).on('click', '.encypher-provenance-retry', function (event) {
        if (event && typeof event.preventDefault === 'function') event.preventDefault();
        var $button = $(this);
        var $container = $button.closest('.encypher-provenance-classic');
        var postId = $button.data('post-id') || $container.data('post-id');
        var media = $container.data('post-type') === 'attachment';
        var previousState = classicStates.get(String(postId));
        // No queued or signing state is shown before the server answers. The
        // request may be refused, for instance by a pause, and a receipt
        // acknowledges the request, not a signing job.
        $button.prop('disabled', true);
        $.ajax({
            url: route('retry'),
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ post_id: postId }),
            beforeSend: function (xhr) {
                xhr.setRequestHeader('X-WP-Nonce', cfg.nonce);
            }
        }).done(function () {
            requestStatus($container, postId, true);
        }).fail(function (xhr) {
            var failure = xhr && xhr.responseJSON && typeof xhr.responseJSON === 'object' ? xhr.responseJSON : {};
            var message = failureCopy(failure, media);
            if (previousState) {
                setStatus($container, previousState, message, 'error');
            } else {
                $container.find('.status-message').text(message).addClass('error');
            }
            if (String(failure.code || '').toLowerCase() === 'encypher_signing_paused') {
                // The refusal states a pause this box may not have known.
                requestStatus($container, postId, false, message);
            }
        }).always(function () {
            $button.prop('disabled', false);
        });
    });

    $(document).on('click', '.encypher-provenance-cancel', function (event) {
        event.preventDefault();
        var $button = $(this);
        var $container = $button.closest('.encypher-provenance-classic');
        var postId = $button.data('post-id') || $container.data('post-id');
        var previousState = classicStates.get(String(postId));
        var generation = $button.data('generation')
            || $button.attr('data-generation')
            || $container.data('generation')
            || $container.attr('data-generation');
        if (!generation || (typeof window.confirm === 'function' && !window.confirm(
            __('Cancel this held publication? The candidate will not be published.', 'encypher-provenance')
        ))) return;
        $button.prop('disabled', true);
        $.ajax({
            url: route('publication/cancel'),
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ post_id: postId, generation: generation }),
            beforeSend: function (xhr) { xhr.setRequestHeader('X-WP-Nonce', cfg.nonce); }
        }).done(function () {
            requestStatus($container, postId, true);
        }).fail(function (xhr) {
            var failure = xhr && xhr.responseJSON && typeof xhr.responseJSON === 'object' ? xhr.responseJSON : {};
            if (failure.code === 'publication_cancel_restore_failed') {
                requestStatus($container, postId, false, __('The publication was cancelled and will not be released, but the earlier version could not be restored. Reload and review the post.', 'encypher-provenance'));
                return;
            }
            var message = __('The held publication could not be cancelled. Try again or contact your site administrator.', 'encypher-provenance');
            if (previousState) {
                setStatus($container, previousState, message, 'error');
            } else {
                $container.find('.status-message').text(message).addClass('error');
            }
        }).always(function () {
            $button.prop('disabled', false);
        });
    });

    function releaseContext(element) {
        var $release = $(element).closest('.encypher-classic-release');
        var $container = $release.closest('.encypher-provenance-classic');
        return { $release: $release, $container: $container, postId: $container.attr('data-post-id') || $container.data('post-id') };
    }

    $(document).on('click', '.encypher-classic-release-open', function (event) {
        event.preventDefault();
        var context = releaseContext(this);
        var state = classicStates.get(String(context.postId));
        var generation = String(context.$release.attr('data-generation') || '');
        if (!state || !generation) return;
        context.$release.attr('data-open-generation', generation);
        renderRelease(context.$container, state);
        context.$release.find('.encypher-classic-release-reason').trigger('focus');
    });

    $(document).on('click', '.encypher-classic-release-close', function (event) {
        event.preventDefault();
        var context = releaseContext(this);
        var state = classicStates.get(String(context.postId));
        context.$release.attr('data-open-generation', '');
        if (state) renderRelease(context.$container, state);
    });

    $(document).on('input', '.encypher-classic-release-reason', function () {
        var context = releaseContext(this);
        var open = String(context.$release.attr('data-open-generation') || '') !== '';
        context.$release.find('.encypher-classic-release-confirm').prop('disabled', !open || releaseReason(context.$release) === '');
    });

    // Enter in the reason field would submit the whole post form; the
    // release is confirmed only by its own button.
    $(document).on('keydown', '.encypher-classic-release-reason', function (event) {
        if (event.key === 'Enter' || event.keyCode === 13) event.preventDefault();
    });

    $(document).on('click', '.encypher-classic-release-confirm', function (event) {
        event.preventDefault();
        var $button = $(this);
        var context = releaseContext(this);
        var $container = context.$container;
        var postId = context.postId;
        var previousState = classicStates.get(String(postId));
        var generation = String(context.$release.attr('data-open-generation') || '');
        var reason = releaseReason(context.$release);
        if (!previousState || !generation || reason === '') return;
        $button.prop('disabled', true);
        $.ajax({
            url: route('publication/publish-without-protection'),
            method: 'POST',
            contentType: 'application/json',
            // The generation the form was opened on, not whatever the box reads now.
            data: JSON.stringify({ post_id: postId, generation: generation, reason: reason }),
            beforeSend: function (xhr) { xhr.setRequestHeader('X-WP-Nonce', cfg.nonce); }
        }).done(function (response) {
            context.$release.attr('data-open-generation', '');
            context.$release.find('.encypher-classic-release-reason').val('');
            var message = (response && response.sign_when_available === true
                ? __('Published without signing. Encypher will sign it when it is back.', 'encypher-provenance')
                : __('Published without signing.', 'encypher-provenance') + ' ' + releaseFollowUp(previousState))
                + ' ' + __('Reload this page before editing it again.', 'encypher-provenance');
            requestStatus($container, postId, false).done(function () {
                $container.find('.status-message').text(message).removeClass('error').addClass('success');
            });
        }).fail(function (xhr) {
            var failure = xhr && xhr.responseJSON && typeof xhr.responseJSON === 'object' ? xhr.responseJSON : {};
            var code = String(failure.code || '').toLowerCase();
            // A hold that moved on (released, cancelled or re-held elsewhere)
            // published nothing. Read the current state; the typed reason
            // stays in the field.
            if ([
                'publication_generation_mismatch',
                'publication_not_held',
                'publication_already_terminal',
                'publication_bypass_superseded'
            ].indexOf(code) !== -1) {
                var stale = __('This request did not publish the held version, because the publication changed since this screen loaded. Review its current status in this box.', 'encypher-provenance');
                requestStatus($container, postId, false).done(function () {
                    $container.find('.status-message').text(stale).removeClass('success').addClass('error');
                });
                return;
            }
            setStatus($container, previousState,
                __('WordPress could not publish without protection. Confirm that your organization allows this action, then try again.', 'encypher-provenance'),
                'error');
        });
    });

    $(function () {
        $('.encypher-provenance-classic').each(function () {
            var $container = $(this);
            updateStateIcon($container, {
                provenance_state: String($container.attr('data-encypher-provenance-state') || ''),
                display_state: String($container.attr('data-encypher-display-state') || 'not_signed'),
                assurance_state: String($container.attr('data-encypher-assurance-state') || 'unknown'),
                publish_facts: {}
            });
            initializeClassicPreview($container);
            var postId = $container.data('post-id');
            if (postId) requestStatus($container, postId, false);
        });
        // Returning to this tab is when an administrator's pause (or its
        // end) made in another session becomes visible. One read per box;
        // requestStatus fences it against any read already in flight.
        if (typeof document.addEventListener === 'function') {
            document.addEventListener('visibilitychange', function () {
                if (document.visibilityState !== 'visible') return;
                $('.encypher-provenance-classic').each(function () {
                    var $container = $(this);
                    var postId = $container.data('post-id');
                    if (postId) requestStatus($container, postId, false);
                });
            });
        }
    });

    window.EncypherClassicUX = {
        normalize: normalize,
        phase: phase,
        label: label,
        shouldPoll: shouldPoll,
        failureCopy: failureCopy
    };
}(jQuery));

/**
 * Reader-facing provenance surface: the verification dialog, the post badge,
 * and the optional media marks.
 *
 * ONE canonical verdict. The dialog reads `reader_verdict` off a completed
 * response and nothing else. It does not inspect `valid`, `tampered`,
 * `trust_level`, `ca_backed`, or `trusted_signer`, and it does not synthesize a
 * trust judgement from a signer name: a client that derives its own verdict is
 * a second precedence, and the badge, the dialog, and the admin screens
 * disagreeing about the same bytes is the defect this replaces.
 *
 * ONE request per reader action. A settled answer is cached per target and
 * re-opening the dialog re-renders it without a second call. There is no silent
 * automatic retry: a retry is a reader's decision, offered only when the failure
 * is actually retryable.
 */
(function () {
    'use strict';

    const config = window.EncypherProvenanceFrontend || {};

    /**
     * A boolean from the reader config. On a live page it arrives through
     * wp_localize_script, which turns a top-level PHP true into '1' and false
     * into ''; the Reader experience preview writes real JSON booleans. Both
     * forms read the same, and anything else is false. Twin of
     * localizedFlag() in editor-sidebar.js, which is a separate bundle;
     * change both together.
     */
    function localizedFlag(value) {
        return value === true || value === '1' || value === 1;
    }

    const modal = document.getElementById('encypher-c2pa-modal');
    if (!modal) {
        return;
    }

    const dialog = modal.querySelector('.encypher-c2pa-modal-content');
    const closeButton = modal.querySelector('.encypher-c2pa-modal-close');
    const overlay = modal.querySelector('.encypher-c2pa-modal-overlay');
    const loading = modal.querySelector('.encypher-c2pa-modal-loading');
    const result = modal.querySelector('.encypher-c2pa-modal-result');
    const title = modal.querySelector('#encypher-modal-title');
    const scope = modal.querySelector('.encypher-c2pa-modal-scope');
    let trigger = null;
    let readerScopeType = 'article';

    // The dialog is a fixed overlay covering the viewport, so focusing its
    // close button never needs a scroll. Asking for one anyway moved the page
    // under the reader, and in an embedded preview it dragged the surrounding
    // admin screen down to whichever frame opened last.
    const NO_SCROLL = { preventScroll: true };

    // -----------------------------------------------------------------------
    // Canonical reader verdict
    //
    // PHP localizes its own translated tables onto `config.verdicts` and
    // `config.reasons`, so the words the browser renders are the words the
    // server-rendered control used. The tables below are the fallback for a page
    // cached by an older build; they never override a localized table.
    // -----------------------------------------------------------------------

    const SCHEMA_VERSION = 1;

    /** Terminal reader states. Contract-frozen. */
    const STATES = ['trusted', 'valid_untrusted', 'excerpt_verified', 'excerpt_unconfirmed', 'changed', 'updated_unsigned', 'retracted', 'unavailable', 'not_present'];

    /** Local display states: a view, never an answer. */
    const LOCAL_STATES = ['checking', 'signed_unchecked'];

    /**
     * States whose check compared these bytes against a signature and found
     * they match. Only these carry the descriptive facts of the signed
     * version: a rejected or incomplete check has nothing to describe.
     */
    const VALIDATED_STATES = ['trusted', 'valid_untrusted', 'excerpt_verified'];

    const TRUST_VALUES = ['trusted', 'untrusted', 'unknown'];

    /**
     * API wire status to contract terminal state. `invalid` and `revoked` are
     * completed rejections, so they are neither `unavailable` (no check
     * completed) nor `not_present` (no record exists); they join `changed`, and
     * the raw wire status is kept so the sentence stays specific.
     *
     * The one exception is a withdrawn article signature: wire `revoked` with
     * reason code `DOC_REVOKED` is the publisher's own retraction and takes
     * the `retracted` state. `CERT_REVOKED` keeps the credential answer.
     *
     * `excerpt_verified` keeps its own state: it says a passage matches the
     * signed article, which is neither the whole-article answer `trusted` gives
     * nor the credential answer `valid_untrusted` gives. `excerpt_unconfirmed`
     * keeps its own state too: a marker from a signed article was found and
     * its words could not be checked, which `changed` would overstate as an
     * alteration.
     */
    const WIRE_STATUS_MAP = {
        verified_trusted: 'trusted',
        valid_untrusted: 'valid_untrusted',
        excerpt_verified: 'excerpt_verified',
        excerpt_unconfirmed: 'excerpt_unconfirmed',
        changed: 'changed',
        invalid: 'changed',
        revoked: 'changed',
        no_provenance: 'not_present',
        unavailable: 'unavailable'
    };

    /** The verifier reason code for a signature the publisher withdrew. */
    const RETRACTION_REASON_CODE = 'DOC_REVOKED';

    function isRetractionReason(reasonCode) {
        return String(reasonCode || '').trim().toUpperCase() === RETRACTION_REASON_CODE;
    }

    /** This plugin's own reader-visible REST failure codes. */
    const ERROR_CODE_MAP = {
        media_not_signed: { state: 'not_present', retryable: false },
        media_delivery_mismatch: { state: 'changed', retryable: false },
        provenance_not_current: { state: 'changed', retryable: false },
        provenance_update_pending: { state: 'updated_unsigned', retryable: false },
        provenance_not_signed: { state: 'not_present', retryable: false },
        // The page did not carry the signed article, so there was nothing on
        // it to check. Not a finding, and retrying the same view changes
        // nothing.
        provenance_delivery_unproven: { state: 'unavailable', retryable: false },
        media_delivery_unavailable: { state: 'unavailable', retryable: true },
        media_unreadable: { state: 'unavailable', retryable: false },
        signing_incomplete: { state: 'unavailable', retryable: false },
        public_media_checks_disabled: { state: 'unavailable', retryable: false },
        file_too_large: { state: 'unavailable', retryable: false },
        verify_media_bad_response: { state: 'unavailable', retryable: true },
        rest_invalid_param: { state: 'unavailable', retryable: false },
        invalid_post: { state: 'unavailable', retryable: false },
        invalid_post_status: { state: 'unavailable', retryable: false },
        rate_limited: { state: 'unavailable', retryable: true }
    };

    // Client-error statuses that report a temporary condition, mirrored from
    // ReaderVerdict::TRANSIENT_HTTP_STATUSES.
    const TRANSIENT_HTTP_STATUSES = [408, 425, 429];

    /**
     * The status mark for each state, matching the server table's glyphs. An
     * unavailable check takes the neutral mark: nothing was found wrong, and
     * the failure mark belongs to a completed check that rejected the content.
     */
    const STATE_MARK_KEYS = {
        trusted: 'success',
        valid_untrusted: 'pending',
        excerpt_verified: 'unknown',
        excerpt_unconfirmed: 'pending',
        changed: 'error',
        updated_unsigned: 'unknown',
        retracted: 'pending',
        unavailable: 'unknown',
        not_present: 'unknown',
        signed_unchecked: 'unknown'
    };

    const FALLBACK_VERDICTS = {
        trusted: {
            state: 'trusted',
            shortLabel: 'Matches the signed version',
            detailLabel: '',
            tone: 'positive',
            trusted: true,
            legacyClass: 'verified'
        },
        valid_untrusted: {
            state: 'valid_untrusted',
            shortLabel: 'Matches the signed version (credential not accepted)',
            detailLabel: 'The signing credential did not meet the verifier trust policy.',
            tone: 'caution',
            trusted: false,
            legacyClass: 'signed'
        },
        excerpt_verified: {
            state: 'excerpt_verified',
            shortLabel: 'This passage matches the signed article',
            detailLabel: 'The text checked here matches the article as it was signed. The rest of that article was not part of this check.',
            tone: 'info',
            trusted: false,
            legacyClass: 'signed'
        },
        excerpt_unconfirmed: {
            state: 'excerpt_unconfirmed',
            shortLabel: 'Signed marker found, wording not confirmed',
            detailLabel: 'This text carries a marker copied from a signed article, but its words could not be checked against that article. It may be a shortened quote, an edited quote, or different text with the marker attached.',
            tone: 'caution',
            trusted: false,
            legacyClass: 'verification_unavailable'
        },
        changed: {
            state: 'changed',
            shortLabel: 'Verification failed',
            detailLabel: 'The delivered content does not match the signed version.',
            tone: 'warning',
            trusted: false,
            legacyClass: 'changed_after_signing'
        },
        updated_unsigned: {
            state: 'updated_unsigned',
            shortLabel: 'Updated since it was signed',
            detailLabel: 'This article was updated after it was signed. The update has not been signed yet.',
            tone: 'info',
            trusted: false,
            legacyClass: 'signed'
        },
        retracted: {
            state: 'retracted',
            shortLabel: 'Retracted by the publisher',
            detailLabel: 'The publisher withdrew the signature for this article.',
            tone: 'caution',
            trusted: false,
            legacyClass: 'signed'
        },
        unavailable: {
            state: 'unavailable',
            shortLabel: 'Could not check right now',
            detailLabel: 'The check could not be completed right now.',
            tone: 'neutral',
            trusted: false,
            legacyClass: 'verification_unavailable'
        },
        not_present: {
            state: 'not_present',
            shortLabel: 'No verification record',
            detailLabel: 'No verification record was found.',
            tone: 'neutral',
            trusted: false,
            legacyClass: 'verification_unavailable'
        },
        checking: {
            state: 'checking',
            shortLabel: 'Checking...',
            detailLabel: 'Checking this content against its signed version.',
            tone: 'neutral',
            trusted: false,
            legacyClass: 'signed'
        },
        signed_unchecked: {
            state: 'signed_unchecked',
            shortLabel: 'Not checked',
            detailLabel: 'This content has a verification record. Open the details to check it now.',
            tone: 'info',
            trusted: false,
            legacyClass: 'signed'
        }
    };

    const FALLBACK_REASONS = {
        media_delivery_unavailable: 'This file has a verification record. The published file could not be fetched.',
        media_delivery_mismatch: 'The published file does not match the signed original, so its verification record does not cover these delivered bytes.',
        provenance_update_pending: 'This article was updated after it was signed. The update has not been signed yet.',
        provenance_not_signed: 'No verification record was found for this article.',
        provenance_not_current: 'This content does not match the signed version.',
        media_not_signed: 'No verification record was found for this file.',
        media_unreadable: 'This file could not be read.',
        signing_incomplete: 'The saved record does not cover every item in this content.',
        public_media_checks_disabled: 'Public media checks are switched off for this site. A site administrator can enable them under Encypher > Settings > Images and media > Allow public media checks.',
        file_too_large: 'This file exceeds the verification size limit.',
        rate_limited: 'Too many checks have run just now. Try again in a moment.',
        verify_media_bad_response: 'The verification service returned an unreadable response.',
        'wire:invalid': 'The verification record failed its checks.',
        'wire:revoked': 'The signing credential has been revoked.',
        doc_revoked: 'The publisher withdrew the signature for this article.'
    };

    const FALLBACK_LABELS = {
        retry: 'Retry verification',
        viewProvenance: 'View verification record',
        signedAt: 'Signed',
        checkedAt: 'Check recorded',
        rightsHeading: 'Usage rights',
        recordedTermsHeading: 'Recorded with this signed version',
        license: 'License',
        usageTerms: 'Usage terms',
        recordedTermsLink: 'Recorded terms',
        recordedRightsLink: 'Recorded rights reference',
        openRecordedTerms: 'Open recorded terms',
        openRecordedRights: 'Open recorded rights reference',
        historicalReferences: 'Historical references',
        copyrightHolder: 'Recorded rights holder',
        aiTraining: 'AI training',
        aiInference: 'AI inference',
        dataMining: 'Data mining',
        licenseRequired: 'Recorded as requiring a license',
        allowed: 'Recorded as allowed',
        notAllowed: 'Recorded as not allowed',
        notSpecified: 'Not specified in this version',
        licensingInquiryHeading: 'Licensing inquiry',
        recordedTermsNote: 'These terms were recorded with this signed version. They do not state what permission or license is available today.',
        licensingInquiryNote: 'This signed version recorded that at least one use required a license. Ask the publisher whether permission is available today; sending an inquiry does not grant permission.',
        licensingContact: 'Licensing contact',
        emailPublisher: 'Ask about current licensing',
        recordedContactNote: 'This contact address was recorded with this version and may have changed.',
        noLicensingDestination: 'No public licensing contact is provided in this record. Contact the publisher through its published contact details.',
        sourceType: 'Source type',
        ingredients: 'Built from',
        recordedAction: 'Recorded action',
        ingredient: 'Ingredient',
        verificationEvidence: 'Verification evidence',
        signedEditorialData: 'Signed editorial data',
        technicalDataUnavailable: 'Technical data could not be displayed.',
        editorialHeading: 'Article details',
        publisherDetailsNote: 'These details were supplied by the publisher.',
        sectionEditorialHeading: 'Section details',
        format: 'File format',
        aiCreatedLabel: 'Created with AI',
        aiAssistedLabel: 'Created with AI assistance',
        aiDeclaredPrefix: 'Declared by the publisher',
        aiSignedPrefix: 'Included in the signed record',
        draftPreviewFacts: 'Article details in this draft',
        headlines: 'Headline',
        by: 'By',
        descriptions: 'Description',
        credit_line: 'Credit',
        source: 'Source',
        howMadeHeading: 'How it was made',
        publisherDeclarationPrefix: 'Publisher declaration',
        publisherHumanCreated: 'Created by a person',
        publisherAiEdited: 'Edited with generative AI',
        publisherAiCreated: 'Created with generative AI',
        articleSubject: 'This article',
        sectionSubject: 'This section',
        pageSubject: 'The text on this page',
        imageSubject: 'This image',
        audioSubject: 'This audio',
        videoSubject: 'This video',
        untrustedResultSummary: '%s matches the version recorded when it was signed, but the signing credential was not accepted.',
        excerptResultSummary: '%s matches a passage of the signed article. The whole article was not checked.',
        unconfirmedResultSummary: '%s carries a marker from a signed article, but its words could not be checked against it.',
        changedResultSummary: '%s does not match the version recorded when it was signed.',
        updatedUnsignedResultSummary: '%s was updated after it was signed. The update has not been signed yet.',
        retractedResultSummary: '%s was retracted by the publisher, which withdrew its signature.',
        invalidResultSummary: '%s has a verification record, but it failed its checks.',
        revokedResultSummary: '%s was signed with a credential that has been revoked.',
        unavailableResultSummary: '%s could not be checked.',
        notPresentResultSummary: '%s has no verification record.',
        subjects: 'Subjects',
        genres: 'Genres',
        located: 'Location',
        language: 'Language',
        technicalDetails: 'Technical details',
        whatChecked: 'Verification details',
        sections: 'Article sections',
        sectionDetails: 'About section "%s"'
    };

    const FALLBACK_IDENTITY = {
        technicalHeading: 'Technical details',
        whatCheckedHeading: 'Verification details',
        undisclosedName: 'Identity not disclosed',
        signedByLabel: 'Signed by',
        actorLabel: 'Claimed identity',
        anchorLabel: 'Trust anchor',
        policyLabel: 'Trust policy',
        reasonLabel: 'Reason code',
        signerTrust: {
            trusted: { nameLabel: 'Asserted signer', trustLabel: 'Signing credential', trustValue: 'Accepted under the verifier policy', tone: 'positive' },
            untrusted: { nameLabel: 'Asserted signer', trustLabel: 'Signing credential', trustValue: 'Not accepted under the verifier policy', tone: 'caution' },
            unknown: { nameLabel: 'Asserted signer', trustLabel: 'Signing credential', trustValue: 'No policy result available', tone: 'neutral' }
        },
        actorTrust: {
            trusted: { nameLabel: 'Verified identity', trustLabel: 'Identity credential', trustValue: 'Verified', tone: 'positive' },
            untrusted: { nameLabel: 'Claimed identity', trustLabel: 'Identity credential', trustValue: 'Not verified', tone: 'caution' },
            unknown: { nameLabel: 'Claimed identity', trustLabel: 'Identity credential', trustValue: 'No verification result', tone: 'neutral' }
        },
        checks: {
            signatureLabel: 'Signature',
            contentMatchLabel: 'Content match',
            credentialLabel: 'Credential policy check',
            validSignature: 'Valid',
            invalidSignature: 'Invalid',
            signatureUnknown: 'Not established',
            noRecord: 'No record',
            checkIncomplete: 'Check not completed',
            contentMatches: 'Matches the signed version',
            contentMatchesExcerpt: 'The passage checked matches the signed article',
            contentUnconfirmed: 'Wording not confirmed against the signed article',
            contentChanged: 'Does not match the signed version',
            credentialAccepted: 'Accepted under the verifier policy',
            credentialRejected: 'Not accepted under the verifier policy',
            credentialUnknown: 'No policy result available'
        }
    };

    const FALLBACK_UI = {
        entryLabel: 'About this article',
        sectionEntry: 'About section "%s"',
        sectionEntryGeneric: 'About this section',
        articleScope: 'Scope: this article',
        sectionScope: 'Scope: section "%s"',
        sectionScopeGeneric: 'Scope: this section',
        pageScope: 'Scope: the part of this article on this page',
        imageEntry: 'About this image',
        audioEntry: 'About this audio',
        videoEntry: 'About this video',
        imageScope: 'Scope: this image',
        audioScope: 'Scope: this audio',
        videoScope: 'Scope: this video'
    };

    /**
     * Plain names for the C2PA actions a reader may be shown. The raw
     * identifier stays available in Technical details, where identifiers
     * belong; an unnamed action keeps its identifier rather than becoming a
     * vaguer word.
     */
    const FALLBACK_ACTION_NAMES = {
        'c2pa.created': 'Created',
        'c2pa.edited': 'Edited',
        'c2pa.published': 'Published',
        'c2pa.converted': 'Format converted',
        'c2pa.cropped': 'Cropped',
        'c2pa.resized': 'Resized',
        'c2pa.filtered': 'Filtered',
        'c2pa.placed': 'Placed into this work',
        'c2pa.opened': 'Opened',
        'c2pa.transcoded': 'Transcoded',
        'c2pa.repackaged': 'Repackaged'
    };

    /**
     * Declared digital source types that a reader-facing AI disclosure covers.
     *
     * PHP localizes this table onto `config.aiDeclarations` from the one
     * canonical mapper, so the browser, the page label and the public registry
     * answer "did the publisher declare generative AI" the same way. The table
     * below is the fallback for a page cached by an older build; it never
     * overrides a localized table.
     */
    const FALLBACK_AI_DECLARATIONS = {
        generative_ai_created: 'created',
        trainedAlgorithmicMedia: 'created',
        generative_ai_edited: 'assisted',
        compositeWithTrainedAlgorithmicMedia: 'assisted',
        algorithmicallyEnhanced: 'assisted',
        compositeSynthetic: 'assisted'
    };

    function verdictTable() {
        return (config.verdicts && typeof config.verdicts === 'object') ? config.verdicts : FALLBACK_VERDICTS;
    }

    function reasonTable() {
        return (config.reasons && typeof config.reasons === 'object') ? config.reasons : FALLBACK_REASONS;
    }

    function label(key) {
        const table = (config.labels && typeof config.labels === 'object') ? config.labels : {};
        return table[key] || FALLBACK_LABELS[key] || '';
    }

    /** Plain name for a recorded action, or the identifier when none exists. */
    function actionName(action) {
        const identifier = String(action || '');
        const table = (config.actionNames && typeof config.actionNames === 'object')
            ? config.actionNames
            : {};
        return table[identifier] || FALLBACK_ACTION_NAMES[identifier] || identifier;
    }

    function aiDeclarationTable() {
        return (config.aiDeclarations && typeof config.aiDeclarations === 'object')
            ? config.aiDeclarations
            : FALLBACK_AI_DECLARATIONS;
    }

    /**
     * The reader-visible AI disclosure for a declared source type, or '' when
     * the publisher turned the label off, declared no AI involvement, or made
     * no declaration at all. A missing declaration is never a denial.
     */
    function aiDisclosure(declaredSourceType) {
        if (!localizedFlag(config.aiDisclosureLabel)) {
            return '';
        }
        const declared = String(declaredSourceType || '').trim();
        const table = aiDeclarationTable();
        const kind = table[declared] || table[declared.split('/').pop()] || '';
        if (!kind) {
            return '';
        }
        return kind === 'created' ? label('aiCreatedLabel') : label('aiAssistedLabel');
    }

    function identityTable() {
        return (config.identity && typeof config.identity === 'object') ? config.identity : FALLBACK_IDENTITY;
    }

    function uiTable() {
        return (config.readerUi && typeof config.readerUi === 'object') ? config.readerUi : FALLBACK_UI;
    }

    function uiLabel(key) {
        const table = uiTable();
        return table[key] || FALLBACK_UI[key] || '';
    }

    /**
     * Canonical presentation for one reader state. An unrecognized state fails
     * closed to `unavailable` rather than rendering a raw state token.
     */
    function presentation(state) {
        const table = verdictTable();
        const entry = table[state] || FALLBACK_VERDICTS[state] || table.unavailable || FALLBACK_VERDICTS.unavailable;
        return {
            state: entry.state || state,
            shortLabel: entry.shortLabel,
            detailLabel: entry.detailLabel,
            tone: entry.tone || 'neutral',
            trusted: entry.trusted === true,
            legacyClass: entry.legacyClass || 'verification_unavailable'
        };
    }
    /** Presentation for a normalized verdict, including future-schema copy. */
    function presentationForVerdict(verdict) {
        const state = verdict ? String(verdict.status || 'unavailable') : 'unavailable';
        const view = presentation(state);
        if (verdict && state === 'unavailable' && verdict.reason_code === 'public_media_checks_disabled') {
            view.shortLabel = detailCopy(verdict);
        }
        if (verdict && verdict.fallback === true && state === 'valid_untrusted') {
            view.shortLabel = reasonTable()['fallback:valid_title'] || 'Valid signature';
            view.detailLabel = detailCopy(verdict);
            view.tone = 'info';
        }
        return view;
    }


    function stateMarkUrl(state) {
        if (state === 'checking') {
            return String(config.loaderUrl || config.markUrl || '');
        }
        const urls = (config.stateMarkUrls && typeof config.stateMarkUrls === 'object')
            ? config.stateMarkUrls
            : {};
        const key = STATE_MARK_KEYS[state] || 'unknown';
        return String(urls[key] || config.markUrl || '');
    }

    function controlMarkUrl(state) {
        return state === 'signed_unchecked'
            ? String(config.markUrl || '')
            : stateMarkUrl(state);
    }

    function isKnownState(state) {
        return STATES.indexOf(state) !== -1 || LOCAL_STATES.indexOf(state) !== -1;
    }

    /**
     * Read and validate `reader_verdict` off a decoded response body. Known
     * version-1 statuses use their defined mapping. Future schemas and unknown
     * statuses use only stable boolean facts and carry `fallback: true`.
     */
    function verdictFromPayload(payload) {
        if (!payload || typeof payload !== 'object') {
            return null;
        }

        const envelopes = [payload, payload.data, payload.details, payload.metadata];
        let verdict = null;
        for (const envelope of envelopes) {
            if (envelope && typeof envelope === 'object' &&
                envelope.reader_verdict && typeof envelope.reader_verdict === 'object') {
                verdict = envelope.reader_verdict;
                break;
            }
        }
        if (!verdict || !Number.isInteger(verdict.schema_version) || verdict.schema_version < 1) {
            return null;
        }
        const wireStatus = typeof verdict.status === 'string' ? verdict.status : '';
        if (verdict.schema_version > SCHEMA_VERSION ||
            !Object.prototype.hasOwnProperty.call(WIRE_STATUS_MAP, wireStatus)) {
            return fallbackVerdict(verdict);
        }

        const trust = typeof verdict.signer_trust === 'string' ? verdict.signer_trust : 'unknown';
        const reasonCode = typeof verdict.reason_code === 'string' ? verdict.reason_code : '';
        // A withdrawn article signature is the publisher's own act, not a
        // finding against the content and not a credential problem.
        const state = isRetractionReason(reasonCode) ? 'retracted' : WIRE_STATUS_MAP[wireStatus];

        return {
            status: state,
            wire_status: wireStatus,
            provenance_present: verdict.provenance_present === true,
            valid: verdict.valid === true,
            tampered: verdict.tampered === true,
            revoked: verdict.revoked === true,
            reason_code: reasonCode,
            signer_trust: TRUST_VALUES.indexOf(trust) === -1 ? 'unknown' : trust,
            trust_policy: typeof verdict.trust_policy === 'string' ? verdict.trust_policy : '',
            trust_anchor: typeof verdict.trust_anchor === 'string' ? verdict.trust_anchor : '',
            trust_validation_time: typeof verdict.trust_validation_time === 'string' ? verdict.trust_validation_time : '',
            retryable: verdict.retryable === true
        };
    }

    /** Reduce an unknown answer using stable facts only. */
    function fallbackVerdict(verdict) {
        const revoked = verdict.revoked === true;
        const tampered = verdict.tampered === true;
        const notPresent = verdict.provenance_present === false;
        const valid = verdict.valid === true;
        const notTampered = verdict.tampered === false;
        const reasonCode = typeof verdict.reason_code === 'string' ? verdict.reason_code : '';
        let state = 'unavailable';
        if (revoked && isRetractionReason(reasonCode)) {
            state = 'retracted';
        } else if (revoked || tampered) {
            state = 'changed';
        } else if (notPresent) {
            state = 'not_present';
        } else if (valid && notTampered) {
            state = 'valid_untrusted';
        }
        return {
            status: state,
            wire_status: revoked ? 'revoked' : '',
            provenance_present: verdict.provenance_present === true,
            valid: valid,
            tampered: tampered,
            revoked: revoked,
            reason_code: revoked && isRetractionReason(reasonCode) ? RETRACTION_REASON_CODE : '',
            signer_trust: 'unknown',
            trust_policy: '',
            trust_anchor: '',
            trust_validation_time: '',
            retryable: false,
            fallback: true
        };
    }

    /**
     * Build a verdict from one of this plugin's own REST error envelopes. A
     * local refusal is a fact about our request handling, not a guess at a
     * verification result. An unrecognized code is retryable after a dead
     * transport, a 5xx, or a transient 408, 425 or 429; any other 4xx is not.
     */
    function verdictFromError(errorCode, httpStatus, errorData) {
        const code = String(errorCode || '');
        const mapped = ERROR_CODE_MAP[code] || {
            state: 'unavailable',
            retryable: httpStatus === 0 || httpStatus >= 500 || TRANSIENT_HTTP_STATUSES.indexOf(httpStatus) !== -1
        };
        return {
            status: mapped.state,
            wire_status: '',
            provenance_present: false,
            valid: false,
            tampered: false,
            revoked: false,
            reason_code: code,
            signer_trust: 'unknown',
            trust_policy: '',
            trust_anchor: '',
            trust_validation_time: '',
            retryable: mapped.retryable === true && !(errorData && errorData.retryable === false)
        };
    }

    /**
     * The state- or reason-specific explanation shown inside Verification
     * details when the headline alone is not enough. Only `not_present` ever
     * states that no provenance record exists: telling a reader "no
     * verification claim has been made" during a delivery outage contradicted
     * the manifest the publisher could see in the admin screen.
     */
    function detailCopy(verdict) {
        const state = verdict ? String(verdict.status || 'unavailable') : 'unavailable';
        const reasons = reasonTable();
        const reasonKey = verdict ? String(verdict.reason_code || '').toLowerCase() : '';
        const wire = verdict ? String(verdict.wire_status || '') : '';
        if (verdict && verdict.fallback === true && state === 'valid_untrusted') {
            return reasons['fallback:valid']
                || 'The signature is valid. This version of the plugin cannot show every detail of Encypher\'s answer.';
        }

        if (reasonKey && reasons[reasonKey]) {
            return reasons[reasonKey];
        }
        // A retraction shares the wire status `revoked` with a revoked
        // credential. Falling through to the wire sentence would tell a reader
        // the credential was revoked, which is a different fact.
        if (wire && state !== 'retracted' && reasons['wire:' + wire]) {
            return reasons['wire:' + wire];
        }
        return presentation(state).detailLabel;
    }

    function resultSummary(verdict) {
        const state = verdict ? String(verdict.status || 'unavailable') : 'unavailable';
        if (verdict && verdict.fallback === true && state === 'valid_untrusted') {
            return detailCopy(verdict);
        }
        if (state === 'trusted') {
            return '';
        }
        const wire = verdict ? String(verdict.wire_status || '') : '';
        let summaryKey = 'unavailableResultSummary';
        if (state === 'retracted') {
            summaryKey = 'retractedResultSummary';
        } else if (wire === 'invalid') {
            summaryKey = 'invalidResultSummary';
        } else if (wire === 'revoked') {
            summaryKey = 'revokedResultSummary';
        } else if (state === 'valid_untrusted') {
            summaryKey = 'untrustedResultSummary';
        } else if (state === 'excerpt_verified') {
            summaryKey = 'excerptResultSummary';
        } else if (state === 'excerpt_unconfirmed') {
            summaryKey = 'unconfirmedResultSummary';
        } else if (state === 'changed') {
            summaryKey = 'changedResultSummary';
        } else if (state === 'updated_unsigned') {
            summaryKey = 'updatedUnsignedResultSummary';
        } else if (state === 'not_present') {
            summaryKey = 'notPresentResultSummary';
        }
        const subject = label(readerScopeType + 'Subject') || label('articleSubject');
        return label(summaryKey).split('%s').join(subject);
    }

    /**
     * Retry is offered ONLY for `unavailable`, and only when the failure is
     * retryable. A Retry button beside "changed after signing" or "no provenance
     * record" tells the reader a settled answer is provisional, and re-running
     * returns the same verdict.
     */
    function retryAllowed(verdict, transportFailed) {
        if (!verdict) {
            return transportFailed === true;
        }
        if (verdict.status !== 'unavailable') {
            return false;
        }
        return verdict.retryable === true;
    }

    // -----------------------------------------------------------------------
    // Dialog rendering
    // -----------------------------------------------------------------------

    function focusableElements() {
        return Array.from(dialog.querySelectorAll('a[href], button:not([disabled]), summary, [tabindex]:not([tabindex="-1"])'));
    }

    function setResultState(state, title, description) {
        const view = presentation(state);
        loading.hidden = true;
        result.hidden = false;
        result.replaceChildren();
        result.setAttribute('data-encypher-verdict', view.state);
        result.setAttribute('data-encypher-tone', view.tone);
        if (view.trusted) {
            result.setAttribute('data-encypher-trusted', '1');
        } else {
            result.removeAttribute('data-encypher-trusted');
        }

        const status = document.createElement('div');
        status.className = 'encypher-verification-state encypher-verification-state--' + view.state
            + ' encypher-verification-state--tone-' + view.tone;
        status.setAttribute('data-encypher-verdict', view.state);
        const headingRow = document.createElement('div');
        headingRow.className = 'encypher-verification-state__heading';
        const mark = document.createElement('img');
        mark.className = 'encypher-verification-state__mark';
        mark.setAttribute('src', stateMarkUrl(view.state));
        mark.setAttribute('alt', '');
        mark.setAttribute('aria-hidden', 'true');
        const heading = document.createElement('h3');
        heading.textContent = title;
        headingRow.append(mark, heading);
        status.append(headingRow);
        if (description) {
            const copy = document.createElement('p');
            copy.className = 'encypher-verification-state__detail';
            copy.textContent = description;
            status.append(copy);
        }
        result.append(status);
    }

    function technicalDisclosure() {
        let disclosure = result.querySelector('.encypher-verification-technical');
        if (!disclosure) {
            disclosure = document.createElement('details');
            disclosure.className = 'encypher-verification-technical';
            const summary = document.createElement('summary');
            summary.textContent = identityTable().technicalHeading || FALLBACK_IDENTITY.technicalHeading;
            const body = document.createElement('div');
            body.className = 'encypher-verification-technical__body';
            disclosure.append(summary, body);
            result.append(disclosure);
        }
        return disclosure.querySelector('.encypher-verification-technical__body');
    }

    function disclosureBody(name, summaryText) {
        const disclosure = document.createElement('details');
        disclosure.className = 'encypher-reader-disclosure encypher-reader-disclosure--' + name;
        disclosure.setAttribute('data-encypher-section', name);
        const summary = document.createElement('summary');
        summary.textContent = summaryText;
        const body = document.createElement('div');
        body.className = 'encypher-reader-disclosure__body';
        disclosure.append(summary, body);
        result.append(disclosure);
        return body;
    }

    function factList(name, container) {
        let list = result.querySelector('.encypher-verification-facts--' + name);
        if (!list) {
            list = document.createElement('dl');
            list.className = 'encypher-verification-facts encypher-verification-facts--' + name;
            list.setAttribute('data-encypher-facts', name);
            if (name === 'technical') {
                technicalDisclosure().append(list);
            } else {
                (container || result).append(list);
            }
        }
        return list;
    }

    function appendFactTo(list, labelText, value) {
        if (!value || !labelText) {
            return;
        }
        const term = document.createElement('dt');
        term.textContent = labelText;
        const detail = document.createElement('dd');
        detail.textContent = value;
        list.append(term, detail);
    }

    function appendFact(labelText, value, name, container) {
        if (!value || !labelText) {
            return;
        }
        appendFactTo(factList(name || 'primary', container), labelText, value);
    }

    function appendLinkedFact(labelText, value, name, container, linkText) {
        const safeUrl = safeHttpUrl(value);
        if (!safeUrl || !labelText || !linkText) return;
        const list = factList(name || 'primary', container);
        const term = document.createElement('dt');
        term.textContent = labelText;
        const detail = document.createElement('dd');
        const link = document.createElement('a');
        link.textContent = linkText;
        link.setAttribute('href', safeUrl);
        link.setAttribute('target', '_blank');
        link.setAttribute('rel', 'noopener noreferrer');
        detail.append(link);
        list.append(term, detail);
    }


    function appendRightsSubheading(text, container) {
        if (!text) return;
        const heading = document.createElement('h5');
        heading.className = 'encypher-rights-subheading';
        heading.textContent = text;
        container.append(heading);
    }

    function appendRightsNote(text, modifier, container) {
        if (!text) return;
        const note = document.createElement('p');
        note.className = 'encypher-rights-note' + (modifier ? ' encypher-rights-note--' + modifier : '');
        note.textContent = text;
        container.append(note);
    }

    /**
     * The href a reader may follow, or '' when the value is not a web address.
     *
     * `manifest_url` and the rights references arrive inside a verification
     * payload, so they are values the signer influenced rather than ones this
     * site wrote. An `a[href]` is the one place in this dialog where such a
     * value would be executed rather than displayed, so anything that is not an
     * absolute http or https URL is refused here and shown as text instead.
     * Exported as `readerLinkHref` on the reader API.
     */
    function safeHttpUrl(value) {
        if (!value) return '';
        const candidate = String(value);
        if (
            /[\u0000-\u001f\u007f]/.test(candidate)
            || /%0[ad]/i.test(candidate)
            || !/^https?:\/\//i.test(candidate.trim())
        ) {
            return '';
        }
        try {
            const parsed = new URL(candidate.trim());
            if ((parsed.protocol !== 'https:' && parsed.protocol !== 'http:')
                || !parsed.hostname || parsed.username || parsed.password) {
                return '';
            }
            return parsed.href;
        } catch (error) {
            return '';
        }
    }

    function safeEmail(value) {
        if (typeof value !== 'string' || /[\u0000-\u001f\u007f]/.test(value) || /%0[ad]/i.test(value)) {
            return '';
        }
        const email = value.trim();
        if (email.length > 254) return '';
        const separator = email.lastIndexOf('@');
        if (separator < 1 || separator > 64) return '';
        const local = email.slice(0, separator);
        const domain = email.slice(separator + 1);
        if (!/^[A-Za-z0-9.!#$'*+\/=_`{|}~-]+$/.test(local) || local.startsWith('.') || local.endsWith('.') || local.indexOf('..') !== -1) {
            return '';
        }
        const labels = domain.split('.');
        if (labels.length < 2 || labels.some(function (part) {
            return !/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/.test(part);
        })) {
            return '';
        }
        return email;
    }

    function appendLicensingEmail(email, contactWasRecorded, container) {
        const safe = safeEmail(email);
        if (!safe) return false;
        appendFact(label('licensingContact'), safe, 'licensing', container);
        if (contactWasRecorded) {
            appendRightsNote(label('recordedContactNote'), 'contact-source', container);
        }
        const link = document.createElement('a');
        link.className = 'encypher-licensing-inquiry__action';
        link.textContent = label('emailPublisher');
        link.setAttribute('href', 'mailto:' + encodeURIComponent(safe).replace('%40', '@'));
        container.append(link);
        return true;
    }

    function appendProvenanceLink(url, container) {
        if (!url) {
            return;
        }
        const href = safeHttpUrl(url);
        if (!href) {
            // Still disclose the value, as text, so a publisher can see what
            // the manifest carried.
            appendFact(label('viewProvenance'), String(url), 'primary', container);
            return;
        }
        const link = document.createElement('a');
        link.className = 'encypher-verification-link';
        link.textContent = label('viewProvenance');
        link.setAttribute('href', href);
        link.setAttribute('target', '_blank');
        link.setAttribute('rel', 'noopener noreferrer');
        container.append(link);
    }

    function appendRetryButton(postId, attachmentId, blockId) {
        const button = document.createElement('button');
        button.className = 'encypher-verification-retry';
        button.textContent = label('retry');
        button.setAttribute('type', 'button');
        button.addEventListener('click', function (event) {
            event.preventDefault();
            beginVerification(postId, attachmentId, blockId, true);
        });
        result.append(button);
    }

    function mediaUiKey(type, suffix) {
        return ['image', 'audio', 'video'].indexOf(type) !== -1
            ? type + suffix
            : '';
    }


    /**
     * Repaint every control bound to this target. Keep the action distinct from
     * the visible verdict so state remains legible without color or hover.
     */
    function updateControls(postId, attachmentId, blockId, state, verdict) {
        // A text section has no external badge of its own. Its dialog verdict
        // must never overwrite the article badge that opened the dialog. Media
        // checks legitimately carry both an attachment and a placement block.
        if (blockId && !attachmentId) {
            return;
        }
        const view = presentationForVerdict(verdict || { status: state });
        const selector = attachmentId
            ? '.encypher-c2pa-media-badge[data-attachment-id="' + attachmentId + '"]'
            : '.encypher-c2pa-badge[data-post-id="' + postId + '"]';
        const controls = document.querySelectorAll ? document.querySelectorAll(selector) : [];
        Array.prototype.forEach.call(controls, function (control) {
            control.classList.remove(
                'encypher-c2pa-badge-signed',
                'encypher-c2pa-badge-verified',
                'encypher-c2pa-badge-changed_after_signing',
                'encypher-c2pa-badge-verification_unavailable'
            );
            control.classList.add('encypher-c2pa-badge-' + view.legacyClass);
            control.setAttribute('data-encypher-verdict', view.state);
            control.setAttribute('data-encypher-tone', view.tone);
            if (view.trusted) {
                control.setAttribute('data-encypher-trusted', '1');
            } else {
                control.removeAttribute('data-encypher-trusted');
            }
            const mediaType = String(control.getAttribute('data-media-type') || '');
            const fallbackAction = mediaType
                ? uiLabel(mediaUiKey(mediaType, 'Entry'))
                : uiLabel('entryLabel');
            const action = control.getAttribute('data-encypher-entry-label') || fallbackAction;
            const accessibleLabel = view.state === 'signed_unchecked' ? action : action + '. ' + view.shortLabel;
            control.setAttribute('aria-label', accessibleLabel);
            control.setAttribute('title', accessibleLabel);
            const verdictNode = control.querySelector('.encypher-c2pa-control-verdict');
            if (verdictNode) {
                verdictNode.textContent = view.shortLabel;
                verdictNode.hidden = view.state === 'signed_unchecked';
            }
            const markNode = control.querySelector('.encypher-c2pa-badge__icon')
                || control.querySelector('.encypher-c2pa-media-badge__icon');
            if (markNode && !markNode.classList.contains('encypher-c2pa-badge__icon--brand')) {
                markNode.setAttribute('src', controlMarkUrl(view.state));
            }
        });
        if (attachmentId) scheduleOverlayReposition();
    }

    function payloadObject(payload, key) {
        const value = payload && typeof payload === 'object' ? payload[key] : null;
        return value && typeof value === 'object' ? value : {};
    }

    /**
     * Read CAWG named actors without turning them into publisher or creator
     * claims. Explicit trust_status is the only actor-trust input.
     */
    function namedActor(payload) {
        const details = payloadObject(payload, 'details');
        const candidates = [];
        [payload, details].forEach(function (source) {
            if (!source || typeof source !== 'object') return;
            if (Array.isArray(source.cawg_identities)) {
                source.cawg_identities.forEach(function (entry) {
                    if (entry && typeof entry === 'object') candidates.push(entry);
                });
            }
            if (source.cawg_identity && typeof source.cawg_identity === 'object') {
                candidates.push(source.cawg_identity);
            }
        });
        const usable = candidates.filter(function (entry) {
            return typeof entry.named_actor === 'string'
                && entry.named_actor.trim()
                && ['trusted', 'well_formed_untrusted', 'invalid'].indexOf(String(entry.trust_status || '')) !== -1;
        });
        return usable.find(function (entry) { return entry.trust_status === 'trusted'; }) || usable[0] || null;
    }

    /** The copy for a named actor's identity credential result. */
    function actorTrustCopy(actor) {
        const actorStates = identityTable().actorTrust || FALLBACK_IDENTITY.actorTrust;
        return actor.trust_status === 'trusted'
            ? (actorStates.trusted || FALLBACK_IDENTITY.actorTrust.trusted)
            : (actorStates.untrusted || FALLBACK_IDENTITY.actorTrust.untrusted);
    }

    /**
     * Who signed this version and when, directly under the result, so the
     * answer is never a bare badge. Only a validated verdict reaches here.
     *
     * The signer is named plainly only when the verifier accepted its
     * credential; otherwise the name is labelled as asserted, because an
     * unaccepted credential vouches for nothing but itself. The signer is
     * the credential that signed the record, never the photographer or
     * author, and the time is when it was signed, never when it was made. A
     * named actor keeps its own label, which says whether its identity was
     * verified. Each credential result is stated once, in Verification
     * details.
     */
    function appendSignedFacts(verdict, payload) {
        const list = document.createElement('dl');
        list.className = 'encypher-verification-facts encypher-verification-facts--identity';
        list.setAttribute('data-encypher-facts', 'identity');
        const identity = identityTable();
        const summary = payloadObject(payload, 'summary');
        const meta = payloadObject(payload, 'metadata');
        const trustStates = identity.signerTrust || FALLBACK_IDENTITY.signerTrust;
        const trust = trustStates[verdict.signer_trust] || trustStates.unknown;
        const accepted = verdict.signer_trust === 'trusted' && verdict.status !== 'valid_untrusted';
        const signerLabel = accepted
            ? (identity.signedByLabel || FALLBACK_IDENTITY.signedByLabel)
            : trust.nameLabel;
        const name = payload.signing_identity || payload.signer_name || payload.signer
            || summary.signer || meta.signer_name || '';
        appendFactTo(list, signerLabel, name || identity.undisclosedName);
        appendFactTo(list, label('signedAt'), formatDate(payload.signed_at || summary.signed_at || ''));
        const actor = namedActor(payload);
        if (actor) {
            appendFactTo(list, actorTrustCopy(actor).nameLabel, actor.named_actor.trim());
        }
        result.append(list);
    }

    function appendWhatChecked(verdict, identityPayload, checkedAt) {
        if (!verdict) return;
        const identity = identityTable();
        const checks = identity.checks || FALLBACK_IDENTITY.checks;
        const details = document.createElement('details');
        details.className = 'encypher-verification-checks';
        details.open = true;
        const summary = document.createElement('summary');
        summary.textContent = identity.whatCheckedHeading || label('whatChecked');
        const list = document.createElement('dl');
        list.className = 'encypher-verification-facts';
        const state = verdict.status;
        let signature = verdict.valid ? checks.validSignature : checks.signatureUnknown;
        if (verdict.wire_status === 'invalid') signature = checks.invalidSignature;
        if (state === 'not_present') signature = checks.noRecord;
        if (state === 'unavailable') signature = checks.checkIncomplete;
        const contentMatch = verdict.fallback === true
            ? checks.signatureUnknown
            : (state === 'excerpt_verified'
                ? (checks.contentMatchesExcerpt || FALLBACK_IDENTITY.checks.contentMatchesExcerpt)
                : state === 'excerpt_unconfirmed'
                ? (checks.contentUnconfirmed || FALLBACK_IDENTITY.checks.contentUnconfirmed)
                : (verdict.valid
                    ? checks.contentMatches
                    : (state === 'changed' && verdict.wire_status !== 'invalid' && verdict.wire_status !== 'revoked'
                        ? checks.contentChanged
                        : checks.signatureUnknown)));
        const credential = verdict.signer_trust === 'trusted'
            ? checks.credentialAccepted
            : (verdict.signer_trust === 'untrusted'
                ? checks.credentialRejected
                : checks.credentialUnknown);
        const rows = [
            [checks.signatureLabel, signature],
            [checks.contentMatchLabel, contentMatch],
            [checks.credentialLabel, credential]
        ];
        const actor = identityPayload ? namedActor(identityPayload) : null;
        if (actor) {
            const actorTrust = actorTrustCopy(actor);
            rows.push([actorTrust.trustLabel, actorTrust.trustValue]);
        }
        rows.forEach(function (row) {
            appendFactTo(list, row[0], row[1]);
        });
        appendFactTo(list, label('checkedAt'), formatDate(checkedAt));
        details.append(summary, list);
        const explanation = detailCopy(verdict);
        if (explanation) {
            const copy = document.createElement('p');
            copy.className = 'encypher-verification-checks__limit';
            copy.textContent = explanation;
            details.append(copy);
        }
        if (identityPayload) {
            appendChainFacts(identityPayload, details);
            appendProvenanceLink(payloadObject(identityPayload, 'metadata').manifest_url, details);
        }
        result.append(details);
    }

    function redactSecrets(value) {
        if (Array.isArray(value)) return value.map(redactSecrets);
        if (!value || typeof value !== 'object') return value;
        const secretKeys = ['api_key', 'access_token', 'refresh_token', 'authorization', 'password', 'private_key', 'secret', 'client_secret'];
        return Object.keys(value).reduce(function (clean, key) {
            clean[key] = secretKeys.indexOf(key.toLowerCase()) !== -1 ? '[redacted]' : redactSecrets(value[key]);
            return clean;
        }, {});
    }
    function appendTechnicalJson(headingText, value) {
        if (!value || typeof value !== 'object' || !Object.keys(value).length) return;
        const section = document.createElement('section');
        section.className = 'encypher-verification-technical__section';
        const heading = document.createElement('h4');
        heading.textContent = headingText;
        const evidence = document.createElement('pre');
        try {
            evidence.textContent = JSON.stringify(redactSecrets(value), null, 2);
        } catch (error) {
            evidence.textContent = label('technicalDataUnavailable');
        }
        section.append(heading, evidence);
        technicalDisclosure().append(section);
    }

    /**
     * Localize recorded calendar and clock fields without parsing them as an
     * instant. UTC is only an internal stable frame for Intl: it is never
     * displayed, and an explicit recorded offset is appended unchanged.
     */
    function formatDate(value) {
        if (!value || typeof value !== 'string') return '';

        const match = value.trim().match(
            /^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)?)?$/
        );
        if (!match) return '';

        const year = Number(match[1]);
        const month = Number(match[2]);
        const day = Number(match[3]);
        const hasTime = match[4] !== undefined;
        const hour = hasTime ? Number(match[4]) : 0;
        const minute = hasTime ? Number(match[5]) : 0;
        const hasSeconds = match[6] !== undefined;
        const second = hasSeconds ? Number(match[6]) : 0;
        const offset = match[7] || '';
        const leapYear = year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0);
        const daysInMonth = [31, leapYear ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

        if (
            year < 1
            || month < 1
            || month > 12
            || day < 1
            || day > daysInMonth[month - 1]
            || hour > 23
            || minute > 59
            || second > 59
        ) {
            return '';
        }

        const recordedFields = new Date(0);
        recordedFields.setUTCFullYear(year, month - 1, day);
        recordedFields.setUTCHours(hour, minute, second, 0);
        const options = {
            year: 'numeric',
            month: 'short',
            day: 'numeric',
            timeZone: 'UTC'
        };
        if (hasTime) {
            options.hour = 'numeric';
            options.minute = '2-digit';
            if (hasSeconds) options.second = '2-digit';
        }

        try {
            const localized = new Intl.DateTimeFormat(document.documentElement?.lang || undefined, options).format(recordedFields);
            return offset ? localized + ' ' + offset : localized;
        } catch (error) {
            return '';
        }
    }

    function activeManifest(payload) {
        const details = payloadObject(payload, 'details');
        const store = payloadObject(details, 'c2pa_manifest');
        const manifests = payloadObject(store, 'manifests');
        const active = String(store.active_manifest || '');
        return active && manifests[active] && typeof manifests[active] === 'object' ? manifests[active] : {};
    }

    /**
     * Rights returned for the validated signed version. Rights read out of an
     * unvalidated response are an unproven claim about how a work may be used,
     * which is worse than silence.
     */
    function appendRightsFacts(payload) {
        const rights = payloadObject(payload, 'rights');
        const embedded = payloadObject(rights, 'embedded');
        const embeddedRights = payloadObject(embedded, 'rights');
        const display = payloadObject(embeddedRights, 'display');
        const training = payloadObject(embedded, 'training_mining').use;
        const use = training && typeof training === 'object' ? training : {};
        const text = function () {
            for (let index = 0; index < arguments.length; index += 1) {
                if (typeof arguments[index] === 'string' && arguments[index].trim()) {
                    return arguments[index].trim();
                }
            }
            return '';
        };

        const license = text(rights.license_type, embeddedRights.license_type, display.license_type);
        const usage = text(rights.usage_terms, display.usage_terms, embeddedRights.usage_terms);
        const licenseReference = text(rights.license_url, display.license_url, embeddedRights.license_url);
        const resolutionReference = text(rights.resolution_url, embeddedRights.rights_resolution_url);
        const licenseUrl = safeHttpUrl(licenseReference);
        const resolutionUrl = safeHttpUrl(resolutionReference);
        const holderValue = rights.copyright_holder || display.copyright_holder || embeddedRights.copyright_holder || '';
        const holder = holderValue && typeof holderValue === 'object'
            ? text(holderValue.name)
            : text(holderValue);
        const publicContact = safeEmail(rights.contact_email);
        const recordedContact = safeEmail(text(display.contact_email, embeddedRights.contact_email));
        const inquiryEmail = publicContact || recordedContact;
        const contactWasRecorded = !publicContact && !!recordedContact;

        const permissions = [
            ['ai_training', 'aiTraining'],
            ['ai_inference', 'aiInference'],
            ['data_mining', 'dataMining']
        ].filter(function (pair) {
            return Object.prototype.hasOwnProperty.call(use, pair[0]);
        });
        const licenseRequired = permissions.some(function (pair) {
            return use[pair[0]] === 'license_required';
        });
        const hasRecordedTerms = !!(
            license
            || usage
            || licenseUrl
            || resolutionUrl
            || holder
            || permissions.length
        );

        if (!hasRecordedTerms && !licenseRequired) {
            return null;
        }

        const container = disclosureBody('reuse', label('rightsHeading'));
        if (hasRecordedTerms) {
            appendRightsSubheading(label('recordedTermsHeading'), container);
            appendRightsNote(label('recordedTermsNote'), 'recorded', container);
            appendFact(label('license'), license, 'rights', container);
            appendFact(label('usageTerms'), usage, 'rights', container);
            appendLinkedFact(
                label('recordedTermsLink'),
                licenseUrl,
                'rights',
                container,
                label('openRecordedTerms')
            );
            if (resolutionUrl && resolutionUrl !== licenseUrl) {
                appendLinkedFact(
                    label('recordedRightsLink'),
                    resolutionUrl,
                    'rights',
                    container,
                    label('openRecordedRights')
                );
            }
            appendFact(label('copyrightHolder'), holder, 'rights', container);
            permissions.forEach(function (pair) {
                const decision = use[pair[0]];
                const value = decision === 'license_required'
                    ? label('licenseRequired')
                    : (decision === true || decision === 'permitted'
                        ? label('allowed')
                        : (decision === false || decision === 'prohibited' ? label('notAllowed') : label('notSpecified')));
                appendFact(label(pair[1]), value, 'rights', container);
            });
        }

        if (licenseRequired) {
            appendRightsSubheading(label('licensingInquiryHeading'), container);
            appendRightsNote(label('licensingInquiryNote'), 'inquiry', container);
            if (!appendLicensingEmail(inquiryEmail, contactWasRecorded, container)) {
                appendRightsNote(label('noLicensingDestination'), 'unavailable', container);
            }
        }

        const historicalReferences = {};
        if (licenseUrl) historicalReferences.recorded_terms_url = licenseReference;
        if (resolutionUrl && resolutionUrl !== licenseUrl) {
            historicalReferences.recorded_rights_reference = resolutionReference;
        }
        return Object.keys(historicalReferences).length ? historicalReferences : null;
    }

    function editorialValue(field, value) {
        if (field === 'descriptions') {
            return String(Array.isArray(value) && value[0] && value[0].value || '');
        }
        if (Array.isArray(value)) {
            return value.map(function (item) {
                return item && typeof item === 'object'
                    ? String(item.name || item.value || '')
                    : String(item || '');
            }).filter(Boolean).join(', ');
        }
        return typeof value === 'string' ? value : '';
    }

    function sourceDeclarationValue(value) {
        const source = String(value || '').trim();
        const tail = source.split('/').pop();
        const declarations = {
            human_created: label('publisherHumanCreated'),
            digitalCreation: label('publisherHumanCreated'),
            generative_ai_edited: label('publisherAiEdited'),
            compositeWithTrainedAlgorithmicMedia: label('publisherAiEdited'),
            generative_ai_created: label('publisherAiCreated'),
            trainedAlgorithmicMedia: label('publisherAiCreated')
        };
        return declarations[source] || declarations[tail] || '';
    }

    function appendSourceDeclaration(declaration) {
        if (!declaration) return;
        const section = document.createElement('section');
        section.className = 'encypher-source-declaration';
        const heading = document.createElement('h4');
        heading.className = 'encypher-source-declaration__heading';
        heading.textContent = label('howMadeHeading');
        const copy = document.createElement('p');
        copy.className = 'encypher-source-declaration__text';
        copy.textContent = label('publisherDeclarationPrefix') + ': ' + declaration;
        section.append(heading, copy);
        result.append(section);
    }

    /**
     * The visible AI disclosure, under the check result so a reader meets it
     * without opening a disclosure.
     *
     * Two different statements, never merged into one. What the publisher
     * declares for the article on the page is a disclosure and is true the
     * moment the article is published. What the signed record carries is a
     * fact about a signature that already exists. Under publish-first they can
     * differ for a while, and a reader who is told only one of them would be
     * told either less or more than the evidence supports.
     *
     * A media check passes no current declaration: the publisher's
     * declaration describes the article, and only the file's own signed
     * record speaks for the file.
     */
    function appendAiDisclosure(signedSourceType, declaredSourceType) {
        const declared = aiDisclosure(declaredSourceType);
        const signed = aiDisclosure(signedSourceType);
        if (declared) {
            appendAiDisclosureLine('declared', label('aiDeclaredPrefix'), declared);
        }
        if (signed) {
            appendAiDisclosureLine('signed', label('aiSignedPrefix'), signed);
        }
    }

    function appendAiDisclosureLine(source, prefix, text) {
        const note = document.createElement('p');
        note.className = 'encypher-ai-disclosure';
        note.setAttribute('data-encypher-section', 'ai-disclosure');
        note.setAttribute('data-encypher-ai-source', source);
        note.textContent = prefix ? prefix + ': ' + text : text;
        result.append(note);
    }

    /**
     * The file format and recorded source type of a checked image, audio, or
     * video file. They describe the file rather than answer the check, so
     * they sit with the other technical facts. An AI source type is also
     * stated in plain words under the result wherever the publisher shows AI
     * labels.
     */
    function appendMediaTechnicalFacts(payload) {
        const summary = payloadObject(payload, 'summary');
        const format = String(summary.format || payload.format || '');
        const sourceType = String(summary.source_type || summary.source_type_uri || '');
        appendFact(label('format'), format, 'technical');
        appendFact(label('sourceType'), sourceType, 'technical');
    }

    function signedSectionBlockId(association, rootUri) {
        if (
            !association
            || typeof association !== 'object'
            || association.type !== 'component'
            || typeof association.uri !== 'string'
            || typeof rootUri !== 'string'
            || !rootUri
        ) {
            return '';
        }
        try {
            const base = document.baseURI
                || (window.location && window.location.href)
                || 'http://localhost/';
            const parsed = new URL(association.uri, base);
            const root = new URL(rootUri, base);
            if (!parsed.hash) {
                return '';
            }
            const blockId = decodeURIComponent(parsed.hash.slice(1));
            parsed.hash = '';
            root.hash = '';
            return parsed.href === root.href
                && blockId.length > 0
                && blockId.length <= 100
                && /^[A-Za-z0-9._:-]+$/.test(blockId)
                    ? blockId
                    : '';
        } catch (error) {
            return '';
        }
    }

    function signedSections(ninjs) {
        const associations = Array.isArray(ninjs.associations) ? ninjs.associations : [];
        const rootUri = typeof ninjs.uri === 'string' ? ninjs.uri : '';
        const owners = new Map();
        associations.forEach(function (association) {
            const blockId = signedSectionBlockId(association, rootUri);
            if (blockId) {
                owners.set(blockId, (owners.get(blockId) || 0) + 1);
            }
        });
        return associations.map(function (association) {
            const blockId = signedSectionBlockId(association, rootUri);
            const name = association && typeof association.name === 'string'
                ? association.name.trim()
                : '';
            return blockId
                && owners.get(blockId) === 1
                && name
                && Array.from(name).length <= 200
                    ? { blockId: blockId, name: name }
                    : null;
        }).filter(Boolean);
    }

    function controlTitleText(control) {
        const attachmentId = control ? control.getAttribute('data-attachment-id') : '';
        const mediaType = control ? String(control.getAttribute('data-media-type') || '') : '';
        if (attachmentId && mediaType) {
            return uiLabel(mediaUiKey(mediaType, 'Entry'));
        }
        const blockId = control ? control.getAttribute('data-block-id') : '';
        if (blockId) {
            const sectionName = String(control.getAttribute('data-scope-label') || '');
            return sectionName
                ? uiLabel('sectionEntry').split('%s').join(sectionName)
                : uiLabel('sectionEntryGeneric');
        }
        return uiLabel('entryLabel');
    }

    function controlScopeText(control) {
        const attachmentId = control ? control.getAttribute('data-attachment-id') : '';
        const mediaType = control ? String(control.getAttribute('data-media-type') || '') : '';
        if (attachmentId && mediaType) {
            return uiLabel(mediaUiKey(mediaType, 'Scope'));
        }
        const blockId = control ? control.getAttribute('data-block-id') : '';
        if (blockId) {
            const sectionName = String(control.getAttribute('data-scope-label') || '');
            return sectionName
                ? uiLabel('sectionScope').split('%s').join(sectionName)
                : uiLabel('sectionScopeGeneric');
        }
        if (controlPageScoped(control)) {
            return uiLabel('pageScope');
        }
        return uiLabel('articleScope');
    }

    /** Whether a control's article check can answer only for this page. */
    function controlPageScoped(control) {
        const postId = control ? control.getAttribute('data-post-id') : '';
        return !!postId && deliveryScope(postId) === 'page';
    }

    function setDialogScope(control) {
        const attachmentId = control ? control.getAttribute('data-attachment-id') : '';
        const mediaType = control ? String(control.getAttribute('data-media-type') || '') : '';
        const blockId = control ? control.getAttribute('data-block-id') : '';
        if (attachmentId && ['image', 'audio', 'video'].indexOf(mediaType) !== -1) {
            readerScopeType = mediaType;
        } else if (blockId) {
            readerScopeType = 'section';
        } else {
            readerScopeType = controlPageScoped(control) ? 'page' : 'article';
        }
        if (title) {
            title.textContent = controlTitleText(control);
        }
        if (scope) {
            scope.textContent = controlScopeText(control);
        }
    }

    function appendSignedSections(sections, postId, container) {
        const numericPostId = Number(postId);
        // One page of a paginated article is checked as a passage; a
        // section's own check would answer for the same page, not the section.
        if (!Number.isInteger(numericPostId) || numericPostId <= 0 || !sections.length
            || deliveryScope(numericPostId) === 'page') {
            return;
        }
        const sectionsContainer = document.createElement('div');
        sectionsContainer.className = 'encypher-editorial-sections';
        const heading = document.createElement('h4');
        heading.className = 'encypher-verification-section';
        heading.setAttribute('data-encypher-section', 'editorial-sections');
        heading.textContent = label('sections');
        const list = document.createElement('ul');
        sections.forEach(function (section) {
            const item = document.createElement('li');
            const button = document.createElement('button');
            const buttonLabel = label('sectionDetails').split('%s').join(section.name);
            button.className = 'encypher-editorial-section-button';
            button.textContent = buttonLabel;
            button.setAttribute('type', 'button');
            button.setAttribute('aria-label', buttonLabel);
            button.setAttribute('data-post-id', String(numericPostId));
            button.setAttribute('data-block-id', section.blockId);
            button.setAttribute('data-scope-label', section.name);
            button.addEventListener('click', function (event) {
                event.preventDefault();
                setDialogScope(button);
                // Rendering replaces the section trigger. Move focus to a
                // stable dialog control before removing the focused node.
                closeButton.focus(NO_SCROLL);
                beginVerification(numericPostId, null, section.blockId, false);
            });
            item.append(button);
            list.append(item);
        });
        sectionsContainer.append(heading, list);
        container.append(sectionsContainer);
    }

    /**
     * Reader metadata comes only from the server's confirmed signed-generation
     * projection. Unknown schemas, unbound snapshots, scopes, and fields render
     * nothing.
     */
    function appendEditorialFacts(payload, postId) {
        const editorial = payloadObject(payload, 'editorial');
        if (editorial.binding_confirmed !== true || Number(editorial.schema_version) !== 1) {
            return null;
        }
        const scope = payloadObject(editorial, 'scope');
        if (
            scope.type !== 'article'
            && !(
                scope.type === 'block'
                && typeof scope.block_id === 'string'
                && scope.block_id
                && typeof scope.name === 'string'
                && scope.name
            )
        ) {
            return null;
        }
        const summary = payloadObject(editorial, 'summary');
        const fields = [
            ['headlines', 'headlines'],
            ['by', 'by'],
            ['descriptions', 'descriptions'],
            ['credit_line', 'credit_line'],
            ['source', 'source'],
            ['subjects', 'subjects'],
            ['genres', 'genres'],
            ['located', 'located'],
            ['language', 'language']
        ];
        const values = fields.map(function (pair) {
            return [pair[1], editorialValue(pair[0], summary[pair[0]])];
        }).filter(function (pair) { return pair[1]; });
        const declaredSourceType = editorialValue('digital_source_type', summary.digital_source_type);
        const declaration = sourceDeclarationValue(declaredSourceType);
        const technical = payloadObject(editorial, 'technical');
        const ninjs = payloadObject(technical, 'ninjs');
        const sections = scope.type === 'article' ? signedSections(ninjs) : [];
        // Supplied only by the admin and editor previews, where the labels are
        // already localized by the server projection they came from.
        const previewFacts = (Array.isArray(editorial.preview_facts) ? editorial.preview_facts : [])
            .map(function (entry) {
                return entry && typeof entry === 'object'
                    ? [String(entry.label || ''), String(entry.value || '')]
                    : null;
            })
            .filter(function (pair) { return pair && pair[0] && pair[1]; });
        appendAiDisclosure(declaredSourceType, config.declaredSourceType);
        if (!declaration && !values.length && !sections.length && !previewFacts.length) {
            return Object.keys(ninjs).length ? ninjs : null;
        }
        appendSourceDeclaration(declaration);
        if (!values.length && !sections.length && !previewFacts.length) {
            return Object.keys(ninjs).length ? ninjs : null;
        }
        const container = disclosureBody(
            'credits',
            label(scope.type === 'block' ? 'sectionEditorialHeading' : 'editorialHeading')
        );
        const note = document.createElement('p');
        note.className = 'encypher-editorial-note';
        note.textContent = label('publisherDetailsNote');
        container.append(note);
        if (scope.type === 'block') {
            const scopeNode = document.createElement('p');
            scopeNode.className = 'encypher-editorial-scope';
            scopeNode.textContent = scope.name;
            container.append(scopeNode);
        }
        values.forEach(function (pair) {
            appendFact(label(pair[0]), pair[1], 'editorial', container);
        });
        previewFacts.forEach(function (pair) {
            appendFact(pair[0], pair[1], 'editorial', container);
        });
        appendSignedSections(sections, postId, container);
        return Object.keys(ninjs).length ? ninjs : null;
    }

    /**
     * Edit-chain facts: what was done to this asset and what it was built from.
     * Actions and ingredients come from the validated active manifest, so the
     * chain is only ever shown for a verdict that validated. Actions are named
     * in plain words; their raw identifiers stay in Technical details. A
     * media file's recorded source type is a Technical details fact, so it is
     * not repeated here.
     */
    function appendChainFacts(payload, container) {
        const summary = payloadObject(payload, 'summary');
        const manifest = activeManifest(payload);
        const actions = Array.isArray(summary.actions) ? summary.actions.filter(Boolean) : [];
        const ingredients = Array.isArray(manifest.ingredients) ? manifest.ingredients : [];
        const entries = [];
        actions.forEach(function (action) {
            entries.push({ label: label('recordedAction'), value: actionName(action) });
        });
        ingredients.forEach(function (entry) {
            if (!entry || typeof entry !== 'object' || !entry.title) return;
            const relationship = String(entry.relationship || '');
            entries.push({
                label: label('ingredient'),
                value: String(entry.title) + (relationship ? ' (' + relationship + ')' : '')
            });
        });
        if (!entries.length) {
            return;
        }
        const heading = document.createElement('h4');
        heading.className = 'encypher-verification-section';
        heading.setAttribute('data-encypher-section', 'chain');
        heading.textContent = label('chainHeading');
        container.append(heading);
        const timeline = document.createElement('ol');
        timeline.className = 'encypher-verification-timeline';
        entries.forEach(function (entry) {
            const item = document.createElement('li');
            const kind = document.createElement('strong');
            kind.textContent = entry.label;
            const value = document.createElement('span');
            value.textContent = entry.value;
            item.append(kind, value);
            timeline.append(item);
        });
        container.append(timeline);
    }

    /**
     * Render one settled verdict.
     *
     * `verdict` is the ONLY input to the headline, the state mark, the trust
     * wording, and whether Retry exists. `payload` supplies descriptive facts
     * and can never change the verdict.
     *
     * The order is the reader's: the result, then who signed and when, then
     * what the record discloses, then closed groups for verification evidence
     * and technical data.
     */
    function renderVerification(verdict, payload, postId, attachmentId, blockId, transportFailed) {
        const state = verdict ? verdict.status : 'unavailable';
        const view = presentationForVerdict(verdict);
        setResultState(state, view.shortLabel, resultSummary(verdict));
        updateControls(postId, attachmentId, blockId, state, verdict);
        const data = payload && typeof payload === 'object' ? payload : {};
        const summary = payloadObject(data, 'summary');
        const meta = payloadObject(data, 'metadata');
        const validated = !!verdict && VALIDATED_STATES.indexOf(state) !== -1;
        const described = validated && verdict.fallback !== true;
        let signedEditorial = null;
        let historicalReferences = null;
        let technicalEvidence = null;

        if (validated) {
            appendSignedFacts(verdict, data);
        }
        if (described) {
            if (attachmentId) {
                appendAiDisclosure(summary.source_type_uri || summary.source_type, '');
            } else {
                signedEditorial = appendEditorialFacts(data, postId);
            }
            historicalReferences = appendRightsFacts(data);
            const toolIdentity = data.tool_identity || summary.software_agent || summary.claim_generator
                || meta.tool_identity || meta.software_agent || meta.claim_generator || config.toolIdentity || '';
            const specVersion = data.spec_version || summary.spec_version || meta.spec_version || '';
            technicalEvidence = {
                tool: toolIdentity || undefined,
                standard: specVersion ? 'C2PA ' + specVersion : 'C2PA',
                document_id: meta.document_id || data.instance_id || undefined,
                trust_anchor: verdict.trust_anchor || undefined,
                trust_policy: verdict.trust_policy || undefined,
                trust_validation_time: verdict.trust_validation_time || undefined,
                manifest_url: safeHttpUrl(meta.manifest_url) || undefined,
                cached_result: data.cached === true ? true : undefined
            };
        } else if (verdict && verdict.reason_code) {
            technicalEvidence = {
                wire_status: verdict.wire_status || undefined,
                reason_code: verdict.reason_code
            };
        }

        if (retryAllowed(verdict, transportFailed)) {
            appendRetryButton(postId, attachmentId, blockId);
        }
        appendWhatChecked(verdict, validated ? data : null, data.verified_at);
        if (described && attachmentId) {
            appendMediaTechnicalFacts(data);
        }
        appendTechnicalJson(label('historicalReferences'), historicalReferences);
        appendTechnicalJson(label('verificationEvidence'), technicalEvidence);
        appendTechnicalJson(label('signedEditorialData'), signedEditorial);
    }

    // -----------------------------------------------------------------------
    // Request dedup
    //
    // One reader action is one request. A settled outcome is remembered per
    // target so re-opening the dialog repaints it without calling again, and
    // concurrent opens share the single in-flight promise. Only an explicit
    // Retry clears the memory.
    // -----------------------------------------------------------------------

    const inFlight = new Map();
    const settled = new Map();
    let requestCount = 0;
    let openToken = 0;

    function targetKey(postId, attachmentId, blockId) {
        return String(Number(postId) || 0)
            + ':' + String(Number(attachmentId) || 0)
            + ':' + String(blockId || '');
    }

    /**
     * One settled outcome from one HTTP answer. The reader path and the admin
     * preview share it, so the preview renders what a reader would get from the
     * same bytes rather than a second rendering of its own.
     */
    function outcomeFromResponse(ok, status, data) {
        if (ok) {
            return { verdict: verdictFromPayload(data), payload: data, transportFailed: false };
        }
        // A WordPress REST error envelope: { code, message, data }.
        return {
            verdict: verdictFromError(data && data.code, status, data && data.data),
            payload: data,
            transportFailed: false
        };
    }

    /**
     * Whether this document is a reader preview.
     *
     * Seeded answers are honored ONLY here. A published page that somehow
     * carried a `previewOutcomes` object, from a cached config, a third-party
     * filter, or an injected global, would otherwise show readers an answer
     * nobody checked. The flag is set by the Reader experience screen on the
     * sandboxed documents it builds and by nothing else.
     */
    function isPreviewDocument() {
        return localizedFlag(config.preview);
    }

    /**
     * Supplied outcomes, keyed by target. Only the admin and editor previews
     * set them, and when they are set nothing on the page may reach the
     * network: a preview that called /verify would write verification state and
     * spend the reader's check budget on a publisher looking at a sample.
     *
     * A target with no seed is answered, not fetched. The preview says what it
     * has; it never goes and finds out.
     */
    function previewOutcome(key) {
        const seeds = isPreviewDocument() ? config.previewOutcomes : null;
        const seed = seeds && typeof seeds === 'object' ? seeds[key] : null;
        if (seed && typeof seed === 'object' && seed.pending === true) {
            return { pending: true };
        }
        if (!seed || typeof seed !== 'object' || seed.transport_failed === true) {
            return { verdict: null, payload: null, transportFailed: true };
        }
        const status = Number(seed.http_status) || 0;
        return outcomeFromResponse(status >= 200 && status < 300, status, seed.body || {});
    }

    /**
     * The hidden live-delivery marker this page carries for one article, if
     * any. The render path emits it only when it placed a signature on this
     * page: the whole article's, or one page's slice of it.
     */
    function deliveryMarker(postId) {
        if (typeof document === 'undefined' || !document.querySelector) {
            return null;
        }
        const marker = document.querySelector(
            '.encypher-provenance-live[data-encypher-live-post="' + String(Number(postId)) + '"]'
        );
        return marker && marker.getAttribute ? marker : null;
    }

    /** The delivery token this page carries for one article, or ''. */
    function deliveryToken(postId) {
        const marker = deliveryMarker(postId);
        return marker ? String(marker.getAttribute('data-encypher-delivery') || '') : '';
    }

    /**
     * What this page's marks cover: 'page' on one page of a paginated
     * article, which carries only that page's sentences, else 'article'.
     */
    function deliveryScope(postId) {
        const marker = deliveryMarker(postId);
        return marker && marker.getAttribute('data-encypher-delivery-scope') === 'page' ? 'page' : 'article';
    }

    /**
     * The below-title control ships inert, because the headline renders
     * before the content filter knows whether this view carried the whole
     * signature. The page's delivery marker is that proof: present, the
     * control is revealed; absent, it is removed rather than offering a check
     * about an article this reader was not served in full.
     */
    function settlePendingControls() {
        if (typeof document === 'undefined' || !document.querySelectorAll) {
            return;
        }
        const pending = document.querySelectorAll('.encypher-control-pending');
        for (let i = 0; i < pending.length; i++) {
            const node = pending[i];
            const postId = node.getAttribute('data-encypher-control-post');
            if (deliveryToken(postId)) {
                node.removeAttribute('hidden');
                node.classList.remove('encypher-control-pending');
            } else if (node.parentNode) {
                node.parentNode.removeChild(node);
            }
        }
    }

    function performFetch(postId, attachmentId, blockId) {
        const endpoint = attachmentId ? 'verify-media' : 'verify';
        const body = attachmentId
            ? { post_id: Number(postId), attachment_id: Number(attachmentId) }
            : { post_id: Number(postId) };
        // A page-scoped check answers for this page's passage; the route
        // ignores a section there, so none is sent.
        if (blockId && deliveryScope(postId) !== 'page') {
            body.block_id = String(blockId);
        }
        // The page says what it carried of this article's signature. The
        // marker is emitted only when a signature was placed, so a paywalled
        // or truncated view sends nothing and the check route refuses rather
        // than answering about an article nobody showed.
        const delivery = deliveryToken(postId);
        if (delivery) {
            body.delivery = delivery;
        }

        requestCount += 1;

        // The preview flag, not the presence of seeds, is what decides this.
        // Keyed on the seeds, a preview document that carried none at all fell
        // through to the network, which is the one thing a preview must never
        // do.
        if (isPreviewDocument()) {
            const seeded = previewOutcome(targetKey(postId, attachmentId, blockId));
            if (seeded.pending === true) {
                return new Promise(function () {});
            }
            return Promise.resolve(seeded);
        }

        // Anonymous readers are served from full-page caches, where a REST
        // nonce is either absent or long expired. The public check routes do
        // not require one, so the header is sent only when the page really
        // carries a fresh nonce for a signed-in visitor.
        const headers = { 'Content-Type': 'application/json' };
        if (config.nonce) {
            headers['X-WP-Nonce'] = String(config.nonce);
        }

        return fetch(config.restUrl + endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: headers,
            body: JSON.stringify(body)
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                if (response.status === 202 && data && data.status === 'pending') {
                    return { pending: true, retryAfter: Math.min(10, Math.max(1, Number(data.retry_after) || 3)) };
                }
                return outcomeFromResponse(response.ok, response.status, data);
            });
        }).catch(function () {
            // The request never completed. Nothing was checked, and a manual
            // retry is the one case where re-running can plausibly differ.
            return { verdict: null, payload: null, transportFailed: true };
        });
    }

    function resolveVerification(postId, attachmentId, blockId, force) {
        const key = targetKey(postId, attachmentId, blockId);
        if (force) {
            settled.delete(key);
            inFlight.delete(key);
        } else if (settled.has(key)) {
            return Promise.resolve(settled.get(key));
        }
        if (inFlight.has(key)) {
            return inFlight.get(key);
        }

        const promise = performFetch(postId, attachmentId, blockId).then(function (outcome) {
            inFlight.delete(key);
            if (!outcome.pending) settled.set(key, outcome);
            return outcome;
        });
        inFlight.set(key, promise);
        return promise;
    }

    function beginVerification(postId, attachmentId, blockId, force) {
        openToken += 1;
        const token = openToken;
        const key = targetKey(postId, attachmentId, blockId);
        const cached = !force && settled.has(key);
        const targetChanged = result.getAttribute('data-encypher-target') !== key;

        // A cached answer for another target is still another target. Hide and
        // clear the old result before the promise turn so article, asset, and
        // section details never appear under the newly selected scope.
        if (!cached || targetChanged || force === true) {
            loading.hidden = false;
            result.hidden = true;
            result.replaceChildren();
            result.setAttribute('data-encypher-verdict', 'checking');
            if (!cached || force === true) {
                updateControls(postId, attachmentId, blockId, 'checking');
            }
        }

        var polls = 0;
        var resolve = function (refresh) {
            return resolveVerification(postId, attachmentId, blockId, refresh).then(function (outcome) {
                if (token !== openToken) return;
                if (outcome.pending && polls < 20) {
                    polls += 1;
                    return new Promise(function (done) {
                        window.setTimeout(function () {
                            if (token !== openToken) { done(); return; }
                            done(resolve(false));
                        }, outcome.retryAfter * 1000);
                    });
                }
                // A queued check that has not settled is retryable, not a
                // negative verification verdict. Do not cache it as a result.
                renderVerification(outcome.verdict, outcome.payload, postId, attachmentId, blockId,
                    outcome.pending === true || outcome.transportFailed);
                result.setAttribute('data-encypher-target', key);
            });
        };
        return resolve(force === true);
    }

    /**
     * Fetch the dialog's own images the first time a reader opens it.
     *
     * The Encypher lockup and the loader are 65 KB of uncompressed SVG
     * between them, and the dialog is hidden on every signed article page
     * until somebody asks for it. Rendered with a src they were fetched on
     * every view; the markup carries data-encypher-src instead.
     */
    function loadDialogImages() {
        var deferred = modal.querySelectorAll('img[data-encypher-src]');
        for (var i = 0; i < deferred.length; i++) {
            deferred[i].src = deferred[i].getAttribute('data-encypher-src');
            deferred[i].removeAttribute('data-encypher-src');
        }
    }

    /**
     * Open the dialog for one control.
     *
     * A reader's click moves focus into the dialog, which is the whole point
     * of a dialog. The admin gallery is different: it seeds forty of these at
     * once to photograph them, and nobody asked for any of them, so it opens
     * with `focus: false` and leaves the publisher's keyboard position alone.
     * preventScroll covers the rest, but not moving focus at all is the
     * honest answer for an opening nobody requested.
     *
     * @param {Element} control
     * @param {{focus?: boolean}} [options]
     */
    function openModal(control, options) {
        trigger = control;
        setDialogScope(control);
        loadDialogImages();
        modal.hidden = false;
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('encypher-c2pa-dialog-open');
        if (!options || options.focus !== false) {
            closeButton.focus(NO_SCROLL);
        }
        beginVerification(
            control.getAttribute('data-post-id'),
            control.getAttribute('data-attachment-id'),
            control.getAttribute('data-block-id'),
            false
        );
    }

    function closeModal() {
        // Discards the pending render, not the answer: the settled outcome
        // stays cached so re-opening does not re-request.
        openToken += 1;
        modal.hidden = true;
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('encypher-c2pa-dialog-open');
        if (trigger) {
            // Same reason the close button is focused without a scroll: the
            // control is where the reader already is, and inside a preview
            // frame a scroll request moves the admin screen around the frame.
            trigger.focus(NO_SCROLL);
        }
    }

    document.addEventListener('click', function (event) {
        const badge = event.target.closest('.encypher-c2pa-badge');
        if (!badge) {
            return;
        }
        event.preventDefault();
        openModal(badge);
    });

    closeButton.addEventListener('click', closeModal);
    overlay.addEventListener('click', closeModal);
    document.addEventListener('keydown', function (event) {
        if (modal.hidden) {
            return;
        }
        if (event.key === 'Escape') {
            event.preventDefault();
            closeModal();
            return;
        }
        if (event.key !== 'Tab') {
            return;
        }
        const elements = focusableElements();
        if (!elements.length) {
            event.preventDefault();
            dialog.focus();
            return;
        }
        const first = elements[0];
        const last = elements[elements.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });



    // -----------------------------------------------------------------------
    // Reader-facing media verification marks (enabled unless opted out).
    //
    // This client-side overlay never mutates article markup. The server ships
    // the exact delivery URL for each provenance-bearing attachment that STILL
    // has a resolvable claim. A mark appears only when the browser's selected
    // bytes came from that exact URL: attachment IDs, resized basenames, and
    // format variants are insufficient, because those renditions do not carry
    // the original's C2PA hard binding. The image is never reparented, so the
    // button creates no layout shift. Misses are silent and fail closed.
    // -----------------------------------------------------------------------

    const OVERLAY_INSET = 12;
    const OVERLAY_SIZE = 26;

    function normalizeDeliveryUrl(url) {
        if (!url) {
            return '';
        }
        try {
            const base = document.baseURI
                || (window.location && window.location.href)
                || 'http://localhost/';
            const parsed = new URL(String(url), base);
            parsed.hash = '';
            return parsed.href;
        } catch (error) {
            return '';
        }
    }

    /**
     * Delivery URL to attachment, for entries that pass both gates: a canonical
     * URL and a resolvable claim. An entry with no claim is dropped here rather
     * than marked and left to fail in the dialog.
     */
    function signedDeliveryMap() {
        const map = new Map();
        const list = Array.isArray(config.signedMedia) ? config.signedMedia : [];
        list.forEach(function (entry) {
            const url = normalizeDeliveryUrl(entry && entry.url);
            const attachmentId = Number(entry && entry.id);
            const type = String((entry && entry.type) || '').toLowerCase();
            const claim = String((entry && entry.claim) || '');
            if (url && claim && attachmentId > 0 && ['image', 'audio', 'video'].indexOf(type) !== -1) {
                map.set(url, {
                    id: attachmentId,
                    type: type,
                    claim: claim,
                    blockId: String(entry.block_id || '')
                });
            }
        });
        return map;
    }

    function signedDeliveryUrls() {
        return new Set(signedDeliveryMap().keys());
    }

    function mediaSourceUrls(media) {
        const urls = [];
        const selected = media.currentSrc || '';
        if (selected) {
            urls.push(selected);
        } else {
            const direct = (media.getAttribute ? media.getAttribute('src') : '') || media.src || '';
            if (direct) {
                urls.push(direct);
            }
        }
        const tag = String(media.tagName || '').toLowerCase();
        if (tag !== 'img' && media.querySelectorAll) {
            Array.prototype.forEach.call(media.querySelectorAll('source[src], source[data-src]'), function (source) {
                const src = source.getAttribute
                    ? source.getAttribute('src') || source.getAttribute('data-src')
                    : source.src;
                if (src) {
                    urls.push(src);
                }
            });
        }
        return urls;
    }

    function matchedSignedMedia(media, deliveryMap) {
        const tag = String(media.tagName || '').toLowerCase();
        const type = tag === 'img' ? 'image' : tag;
        for (const sourceUrl of mediaSourceUrls(media)) {
            const normalized = normalizeDeliveryUrl(sourceUrl);
            const match = deliveryMap.get(normalized);
            if (match && match.type === type) {
                return Object.assign({ url: normalized }, match);
            }
        }
        return null;
    }

    const overlayRepositioners = new Set();
    let overlayRafPending = false;
    const raf = window.requestAnimationFrame
        ? window.requestAnimationFrame.bind(window)
        : function (cb) { return window.setTimeout(cb, 16); };

    function scheduleOverlayReposition() {
        if (overlayRafPending) {
            return;
        }
        overlayRafPending = true;
        raf(function () {
            overlayRafPending = false;
            overlayRepositioners.forEach(function (fn) { fn(); });
        });
    }

    function positionOverlay(button, media) {
        if (!media.getBoundingClientRect) {
            return;
        }
        const rect = media.getBoundingClientRect();
        const sx = window.scrollX || window.pageXOffset || 0;
        const sy = window.scrollY || window.pageYOffset || 0;
        const viewportWidth = window.innerWidth
            || (document.documentElement && document.documentElement.clientWidth)
            || rect.right;
        button.style.maxWidth = Math.min(280, Math.max(48, rect.width), viewportWidth - 8) + 'px';
        const width = button.offsetWidth || OVERLAY_SIZE;
        const desiredLeft = rect.right + sx - width - OVERLAY_INSET;
        const viewportRight = sx + viewportWidth;
        const left = Math.max(sx, Math.min(desiredLeft, viewportRight - width));
        button.style.position = 'absolute';
        button.style.top = (rect.top + sy + OVERLAY_INSET) + 'px';
        button.style.left = left + 'px';
    }

    function buildOverlayIcon() {
        if (config.brandLogoUrl) {
            const logo = document.createElement('img');
            logo.className = 'encypher-c2pa-media-badge__logo';
            logo.setAttribute('src', String(config.brandLogoUrl));
            logo.setAttribute('alt', '');
            return logo;
        }
        const mark = document.createElement('img');
        mark.className = 'encypher-c2pa-media-badge__icon';
        mark.setAttribute('src', controlMarkUrl('signed_unchecked'));
        mark.setAttribute('alt', '');
        mark.setAttribute('aria-hidden', 'true');
        return mark;
    }

    const mediaOverlays = typeof WeakMap !== 'undefined' ? new WeakMap() : new Map();

    function attachOverlay(media, postId, match) {
        if (mediaOverlays.has(media)) {
            return;
        }

        const button = document.createElement('button');
        const actionLabel = uiLabel(mediaUiKey(match.type, 'Entry'));
        button.type = 'button';
        button.className = 'encypher-c2pa-media-badge';
        button.setAttribute('aria-label', actionLabel);
        button.setAttribute('title', actionLabel);
        button.setAttribute('data-encypher-entry-label', actionLabel);
        button.setAttribute('data-post-id', String(postId));
        button.setAttribute('data-attachment-id', String(match.id));
        if (match.blockId) {
            button.setAttribute('data-block-id', match.blockId);
        }
        button.setAttribute('data-media-type', match.type);
        // A saved record offers a check; it is not a warning or a verdict.
        button.setAttribute('data-encypher-verdict', 'signed_unchecked');
        button.appendChild(buildOverlayIcon());
        const verdict = document.createElement('span');
        verdict.className = 'encypher-c2pa-control-verdict';
        verdict.hidden = true;
        button.appendChild(verdict);
        button.addEventListener('click', function (event) {
            event.preventDefault();
            openModal(button);
        });

        if (document.body) {
            document.body.appendChild(button);
        }
        positionOverlay(button, media);

        let io = null;
        let ro = null;
        const reposition = function () {
            if (media.isConnected === false) {
                cleanup();
                return;
            }
            positionOverlay(button, media);
        };
        function cleanup() {
            overlayRepositioners.delete(reposition);
            if (io) { io.disconnect(); }
            if (ro) { ro.disconnect(); }
            if (button.parentNode) {
                button.parentNode.removeChild(button);
            }
            mediaOverlays.delete(media);
        }

        if (typeof IntersectionObserver !== 'undefined') {
            io = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    button.style.display = entry.isIntersecting ? '' : 'none';
                    if (entry.isIntersecting) {
                        positionOverlay(button, media);
                    }
                });
            }, { threshold: 0 });
            io.observe(media);
        }
        if (typeof ResizeObserver !== 'undefined') {
            ro = new ResizeObserver(reposition);
            ro.observe(media);
        }
        overlayRepositioners.add(reposition);
        mediaOverlays.set(media, { url: match.url, id: match.id, cleanup: cleanup });
    }

    function scanMedia() {
        if (!localizedFlag(config.mediaBadges)) {
            return 0;
        }
        const deliveryMap = signedDeliveryMap();
        if (!deliveryMap.size) {
            return 0;
        }
        const postId = config.postId;
        const mediaElements = document.querySelectorAll
            ? document.querySelectorAll('img, audio, video')
            : [];
        let count = 0;
        Array.prototype.forEach.call(mediaElements, function (media) {
            // Reader artwork is UI, even when a customer logo is also a signed
            // attachment. Scanning it would recursively create more controls.
            if (media.closest && media.closest('.encypher-c2pa-badge, .encypher-c2pa-media-badge, .encypher-c2pa-modal')) {
                return;
            }
            const match = matchedSignedMedia(media, deliveryMap);
            const existing = mediaOverlays.get(media);
            if (!match) {
                if (existing) {
                    existing.cleanup();
                }
                return;
            }
            if (existing && (existing.url !== match.url || existing.id !== match.id)) {
                existing.cleanup();
            }
            attachOverlay(media, postId, match);
            count++;
        });
        return count;
    }

    function initMediaOverlay() {
        if (!localizedFlag(config.mediaBadges) || !Array.isArray(config.signedMedia) || !config.signedMedia.length) {
            return;
        }
        scanMedia();
        if (window.addEventListener) {
            window.addEventListener('scroll', scheduleOverlayReposition, { passive: true });
            window.addEventListener('resize', scheduleOverlayReposition, { passive: true });
            document.addEventListener('load', function (event) {
                const tag = String((event.target && event.target.tagName) || '').toLowerCase();
                if (['img', 'audio', 'video'].indexOf(tag) !== -1) {
                    scanMedia();
                }
            }, true);
        }
        if (typeof MutationObserver !== 'undefined' && document.body) {
            const observer = new MutationObserver(function () { scanMedia(); });
            observer.observe(document.body, {
                childList: true,
                subtree: true,
                attributes: true,
                attributeFilter: ['src', 'srcset', 'data-src', 'data-srcset', 'data-lazy-src', 'data-lazy-srcset']
            });
        }
    }

    /**
     * Where the article column actually is, so the floating control can sit
     * inside it.
     *
     * The floating position used to be pinned to the window: 20 pixels in from
     * the right edge of the screen, outside the article and outside whatever
     * padding the theme gives it. Centring a band of the column's width on the
     * viewport is not enough either: a theme with a sidebar puts its text
     * column off centre, and a centred band lands across or beside it. So both
     * edges are measured and the band is placed over the column.
     *
     * The container is not the measurement. A block theme routinely makes its
     * post content full width and constrains the blocks inside it, so the
     * container reports the whole window while the text sits in a narrow
     * column. The widest ordinary text child is the column: widest, because a
     * classic article often opens with a captioned image in a div carrying its
     * own inline width, which measured on its own reports a column far narrower
     * than the prose beneath it.
     */
    const CONTENT_CONTAINER_SELECTORS = [
        '.wp-block-post-content',
        '.entry-content',
        '.encypher-preview-article',
        'article',
        'main'
    ];

    /** Children that are laid out as ordinary article text. */
    const TEXT_BLOCK_TAGS = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'dl', 'blockquote'];

    /** Children that are pulled out of the column or sized to their media. */
    const NON_COLUMN_CLASSES = [
        'alignfull',
        'alignwide',
        'alignleft',
        'alignright',
        'aligncenter',
        'alignnone',
        'wp-caption',
        'gallery'
    ];

    /** How many children to look at before settling for the container. */
    const COLUMN_SAMPLE_LIMIT = 12;

    function isColumnSample(child) {
        if (!child || typeof child.getBoundingClientRect !== 'function') {
            return false;
        }
        if (TEXT_BLOCK_TAGS.indexOf(String(child.tagName || '').toLowerCase()) === -1) {
            return false;
        }
        const classes = ' ' + String(child.className || '') + ' ';
        if (NON_COLUMN_CLASSES.some(function (name) { return classes.indexOf(name) !== -1; })) {
            return false;
        }
        // An explicit inline width is a figure or an embed sized to its media,
        // never the column.
        return !(child.style && child.style.width);
    }

    /** The container's own content box, padding excluded. */
    function containerColumnBox(container) {
        const rect = container.getBoundingClientRect();
        const style = typeof window.getComputedStyle === 'function'
            ? window.getComputedStyle(container)
            : null;
        const left = style ? parseFloat(style.paddingLeft) || 0 : 0;
        const right = style ? parseFloat(style.paddingRight) || 0 : 0;

        return { left: rect.left + left, width: Math.max(0, rect.width - left - right) };
    }

    /** The box of the widest ordinary text child, or the container's own. */
    function textColumnBox(container) {
        const children = container.children || [];
        let widest = null;
        for (let i = 0; i < children.length && i < COLUMN_SAMPLE_LIMIT; i++) {
            if (!isColumnSample(children[i])) {
                continue;
            }
            const rect = children[i].getBoundingClientRect();
            if (rect.width > 0 && (!widest || rect.width > widest.width)) {
                widest = { left: rect.left, width: rect.width };
            }
        }

        return widest || containerColumnBox(container);
    }

    /**
     * Publish the article column as CSS custom properties.
     *
     * @return {{left:number,width:number}|null} The measured box, or null.
     */
    function measureContentColumn() {
        const root = document.documentElement;
        if (!root || !root.style || typeof root.style.setProperty !== 'function') {
            return null;
        }
        const floating = document.querySelector('.encypher-c2pa-badge-floating');
        if (!floating) {
            return null;
        }
        for (let i = 0; i < CONTENT_CONTAINER_SELECTORS.length; i++) {
            const container = document.querySelector(CONTENT_CONTAINER_SELECTORS[i]);
            if (!container || typeof container.getBoundingClientRect !== 'function') {
                continue;
            }
            const box = textColumnBox(container);
            if (box && box.width > 0) {
                const left = Math.round(box.left);
                const width = Math.round(box.width);
                root.style.setProperty('--encypher-reader-content-left', left + 'px');
                root.style.setProperty('--encypher-reader-content-width', width + 'px');
                // The band is only placed over the column once both edges are
                // known. Until then the stylesheet keeps it centred, which is
                // right on the themes that centre their column and no worse
                // than the old window-edge position anywhere else.
                if (floating.classList && typeof floating.classList.add === 'function') {
                    floating.classList.add('encypher-c2pa-badge-floating--measured');
                }
                return { left: left, width: width };
            }
        }
        return null;
    }

    function initContentColumn() {
        measureContentColumn();
        if (typeof window.addEventListener !== 'function') {
            return;
        }
        // Web fonts and images settle after DOMContentLoaded and can move the
        // column, so the load event gets a second measurement.
        window.addEventListener('load', measureContentColumn);
        let resizeTimer = null;
        window.addEventListener('resize', function () {
            window.clearTimeout(resizeTimer);
            resizeTimer = window.setTimeout(measureContentColumn, 120);
        }, { passive: true });
    }

    window.EncypherProvenanceReader = {
        STATES: STATES,
        LOCAL_STATES: LOCAL_STATES,
        presentation: presentation,
        presentationForVerdict: presentationForVerdict,
        isKnownState: isKnownState,
        verdictFromPayload: verdictFromPayload,
        verdictFromError: verdictFromError,
        detailCopy: detailCopy,
        retryAllowed: retryAllowed,
        normalizeDeliveryUrl: normalizeDeliveryUrl,
        readerLinkHref: safeHttpUrl,
        signedDeliveryUrls: signedDeliveryUrls,
        scan: scanMedia,
        measureContentColumn: measureContentColumn,
        // The admin and editor previews open a named target directly instead of
        // synthesizing clicks, so a preview card is reproducible.
        open: openModal,
        close: closeModal,
        requestCount: function () { return requestCount; }
    };


    function init() {
        settlePendingControls();
        initMediaOverlay();
        initContentColumn();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

(function ($) {
    'use strict';

    // Connect sessions last as long as Encypher says, between a minute and
    // the hour a sign-up session can last. Fifteen minutes when it says
    // nothing, as every session did before the server named a lifetime.
    const CONNECT_MIN_SECONDS = 60;
    const CONNECT_MAX_SECONDS = 60 * 60;
    const CONNECT_DEFAULT_SECONDS = 15 * 60;
    const connectLifetimeMs = (expiresIn) => {
        const seconds = Number(expiresIn);
        if (! Number.isFinite(seconds) || seconds <= 0) {
            return CONNECT_DEFAULT_SECONDS * 1000;
        }
        return Math.min(CONNECT_MAX_SECONDS, Math.max(CONNECT_MIN_SECONDS, seconds)) * 1000;
    };
    const SUPPORT_DRAFT_TTL_MS = 48 * 60 * 60 * 1000;
    const SUPPORT_DRAFT_VERSION = 1;
    const SUPPORT_STORAGE_PREFIX = 'encypherSupportDraft:';
    const SUPPORT_LEGACY_STORAGE_KEY = 'encypherSupportDraft';
    const SUPPORT_UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
    const SUPPORT_REF_PATTERN = /^[a-f0-9]{64}$/;
    const SUPPORT_TOKEN_PATTERN = /^[A-Za-z0-9+/=]+\.[a-f0-9]{64}$/;
    const SUPPORT_TOKEN_MAX = 8192;
    const SUPPORT_TEXT_MAX = 20000;
    const SUPPORT_DEFAULT_CATEGORY = 'technical';
    const SUPPORT_CONTROLS = '#encypher-support-category, #encypher-support-subject, #encypher-support-message, #encypher-support-diagnostics, #encypher-support-clear-issue, #encypher-support-preview-refresh, #encypher-support-discard';
    const { __, sprintf, _n } = wp.i18n;

    const escapeHtml = (value) => String(value || '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');

    const notice = (type, message, assetUrl) => {
        const icon = assetUrl
            ? `<img class="encypher-status-icon" src="${escapeHtml(assetUrl)}" alt="" width="16" height="16" aria-hidden="true" /> `
            : '';
        return `<div class="notice notice-${type} inline"><p>${icon}${escapeHtml(message)}</p></div>`;
    };

    /**
     * The waiting notice. It always carries the approval page as a plain
     * link, because a browser that blocks the new tab would otherwise leave
     * the publisher with a code and nowhere to enter it.
     */
    const waitingNotice = (message, assetUrl, approvalUrl) => {
        const icon = assetUrl
            ? `<img class="encypher-status-icon" src="${escapeHtml(assetUrl)}" alt="" width="16" height="16" aria-hidden="true" /> `
            : '';
        const link = approvalUrl
            ? `<p><a class="encypher-oauth-approval-link" href="${escapeHtml(approvalUrl)}" target="_blank" rel="noopener noreferrer">${escapeHtml(__('Open Encypher to approve this site', 'encypher-provenance'))}</a></p>`
            : '';
        return `<div class="notice notice-info inline"><p>${icon}${escapeHtml(message)}</p>${link}</div>`;
    };

    /** The one extra parameter the dashboard reads to send a new reader to sign-up. */
    const SIGNUP_INTENT = 'signup';

    const EncypherSettings = {
        init() {
            this._startLabel = String($('#encypher-oauth-start-btn').text() || '').trim();
            this.bindEvents();
            this.syncTermsConsent();
            this.configureResponsiveDisclosures();
            this.resumePendingConnect();
            this.initSupport();
        },

        /**
         * The approval a publisher already started in the Encypher dashboard
         * outlives leaving this page. Resume it on load so the approval is
         * redeemed instead of stranded.
         */
        resumePendingConnect() {
            const pending = this.getData().pendingConnect;
            if (! pending || ! pending.active) {
                return;
            }
            const $status = $('#encypher-oauth-status');
            if (! $status.length) {
                return;
            }
            this._connectIntent = SIGNUP_INTENT === pending.intent ? SIGNUP_INTENT : '';
            $status.html(waitingNotice(
                this.waitingMessage(pending.deviceCode || '', this._connectIntent),
                this.getData().loaderUrl,
                this.approvalUrlFor(pending.connectUrl, this._connectIntent)
            ));
            this.beginConnectPolling(pending.expiresIn);
            this.applyConnectButtonState('waiting', __('Waiting for approval...', 'encypher-provenance'));
        },

        /**
         * The approval page as a string safe to open or link: https only,
         * never carrying credentials. Anything else is ''.
         */
        safeApprovalUrl(value) {
            let parsed;
            try {
                parsed = new URL(String(value || ''));
            } catch (error) {
                return '';
            }
            if (parsed.protocol !== 'https:' || parsed.username || parsed.password) {
                return '';
            }
            return parsed.toString();
        },

        /**
         * The one place the connect controls change.
         *
         * - busy: a start or a completion is in progress; nothing can start.
         * - waiting: an approval is pending; only Cancel is offered, so a
         *   second click cannot mint a second code.
         * - idle: the start actions follow the terms consent.
         * - expired: as idle, plus Start again with a new code.
         *
         * `label` replaces the Connect button text when given.
         */
        applyConnectButtonState(state, label) {
            this._connectState = state;
            const blocked = 'busy' === state || 'waiting' === state || ! this.connectConsentGiven();
            const $start = $('#encypher-oauth-start-btn').prop('disabled', blocked);
            if (undefined !== label) {
                $start.text(label);
            }
            $('#encypher-oauth-signup-btn').prop('disabled', blocked);
            $('#encypher-oauth-restart-btn').prop('hidden', 'expired' !== state).prop('disabled', blocked);
            $('#encypher-oauth-cancel-btn').prop('hidden', 'waiting' !== state);
        },

        /**
         * Where the page goes after a connection succeeds. The disconnected
         * notice describes a state that no longer exists, so its query arg
         * does not survive the reload.
         */
        connectedReturnUrl() {
            try {
                const url = new URL(window.location.href);
                url.searchParams.delete('encypher_disconnected');
                return url.toString();
            } catch (error) {
                return window.location.href;
            }
        },

        bindEvents() {
            $('#test-connection-btn').on('click', (event) => {
                event.preventDefault();
                this.testConnection();
            });

            $('#encypher-advanced-connect-btn').on('click', (event) => {
                event.preventDefault();
                this.quickConnect();
            });

            $('#encypher-tos-checkbox-connect').on('change', () => this.syncTermsConsent());

            $('#encypher-oauth-start-btn').on('click', (event) => {
                event.preventDefault();
                this.startOAuthConnect('');
            });

            // Same device-code flow; the dashboard sends a reader without an
            // account to sign-up with the code preserved.
            $('#encypher-oauth-signup-btn').on('click', (event) => {
                event.preventDefault();
                this.startOAuthConnect(SIGNUP_INTENT);
            });

            // An expired code is replaced by a fresh one on the path the
            // reader already chose.
            $('#encypher-oauth-restart-btn').on('click', (event) => {
                event.preventDefault();
                this.startOAuthConnect(this._connectIntent || '');
            });

            $('#encypher-oauth-cancel-btn').on('click', (event) => {
                event.preventDefault();
                this.cancelOAuthConnect();
            });

            $('#encypher-media-scan-btn').on('click', (event) => {
                event.preventDefault();
                this.startMediaScan();
            });

            $('#encypher-process-queue-btn').on('click', (event) => {
                event.preventDefault();
                this.processQueue();
            });

            $('#encypher-support-submit').on('click', (event) => {
                event.preventDefault();
                this.sendSupportRequest();
            });

            $('#encypher-support-diagnostics').on('change', () => this.onSupportConsentChange());
            $('#encypher-support-subject').on('input', () => this.persistSupportDraft());
            $('#encypher-support-message').on('input', () => this.persistSupportDraft());
            $('#encypher-support-category').on('change', () => this.persistSupportDraft());

            $('#encypher-support-preview-refresh').on('click', (event) => {
                event.preventDefault();
                this.requestSupportPreview();
            });

            $('#encypher-support-clear-issue').on('click', (event) => {
                event.preventDefault();
                this.selectSupportIssue('');
            });

            $('#encypher-support-discard').on('click', (event) => {
                event.preventDefault();
                this.discardSupportDraft();
            });

            $(document).on('click', '.encypher-report-issue', (event) => {
                event.preventDefault();
                this.reportIssue(event.currentTarget);
            });

            // Recovery actions are rendered into the status line on demand.
            $(document).on('click', '#encypher-support-new-draft', (event) => {
                event.preventDefault();
                this.startNewSupportDraft();
            });
            $(document).on('click', '#encypher-support-restore-unconfirmed', (event) => {
                event.preventDefault();
                this.restoreUnconfirmedSupportDraft();
            });
            $(document).on('click', '#encypher-support-send-new', (event) => {
                event.preventDefault();
                this.sendSupportAsNewRequest();
            });

            $(document).on('click', '.encypher-recent-failure-retry', (event) => {
                event.preventDefault();
                this.retryRecentFailure(event.currentTarget);
            });

            $('#encypher-retry-all-failures').on('click', (event) => {
                event.preventDefault();
                this.retryAll(
                    $('#encypher-retry-all-failures'),
                    $('#encypher-retry-all-status'),
                    '.encypher-recent-failures-card .encypher-recent-failure-retry:not(:disabled)'
                );
            });

            // The Status headline offers the same retry for every item it
            // named, so the publisher does not press five buttons in turn.
            $(document).on('click', '.encypher-focus-bulk-retry', (event) => {
                event.preventDefault();
                this.retryAll(
                    $(event.currentTarget),
                    $('#encypher-focus-action-status'),
                    '.encypher-attention-list .encypher-recent-failure-retry:not(:disabled)'
                );
            });

            $(document).on('click', 'a[href="#encypher-recent-failures-title"]', () => {
                const heading = document.getElementById('encypher-recent-failures-title');
                const disclosure = heading ? heading.closest('details') : null;
                if (disclosure) {
                    disclosure.open = true;
                }
            });


            $(document).on('submit', '.encypher-disconnect-form', (event) => {
                const prompt = event.currentTarget.getAttribute('data-encypher-confirm');
                if (prompt && !window.confirm(prompt)) {
                    event.preventDefault();
                }
            });
        },

        configureResponsiveDisclosures() {
            if (typeof window.matchMedia !== 'function' || typeof document.querySelectorAll !== 'function') {
                return;
            }
            const compact = window.matchMedia('(max-width: 782px)').matches;
            document.querySelectorAll('.encypher-responsive-disclosure, .encypher-coverage-actions-menu').forEach((details) => {
                details.open = !compact;
            });
        },

        getData() {
            return window.EncypherSettingsData || {};
        },

        setBrandedStatus($target, message, loading, state = 'unknown') {
            const data = this.getData();
            const assetUrl = loading ? data.loaderUrl : ((data.stateMarkUrls || {})[state] || data.markUrl);
            const $icon = $('<img>', {
                class: 'encypher-status-icon',
                src: assetUrl || '',
                alt: '',
                width: 16,
                height: 16,
                'aria-hidden': 'true',
            });
            $target.empty();
            if (assetUrl) $target.append($icon);
            $target.append(document.createTextNode(' ' + message));
        },

        // Every path that creates or rebinds a credential stays disabled until
        // terms are accepted, and the request only claims consent when a
        // consent box exists on the page and is ticked.
        syncTermsConsent() {
            this.applyConnectButtonState(this._connectState || 'idle');
        },

        connectConsentGiven() {
            return this.termsAccepted('#encypher-tos-checkbox-connect');
        },

        termsAccepted(selector) {
            const $box = $(selector);
            return $box.length > 0 && $box.is(':checked');
        },

        /**
         * Turn a REST failure into something a publisher can act on. The
         * machine code stays available for Technical details; it is never the
         * headline.
         */
        explainError(payload, fallback) {
            const data = (payload && payload.data) || {};
            const code = (payload && payload.code) || data.code || '';
            const technical = data.technical || payload?.message || data.message || '';
            const quotaAction = this.getData().quotaAction || {};

            let message;
            switch (code) {
                case 'encypher_quota_exhausted':
                case 'usage_limit_reached':
                    message = __('This site has used its signing allowance for this month. Publishing continues; new articles are signed once the allowance resets.', 'encypher-provenance');
                    if (data.reset_date) {
                        message += ' ' + sprintf(__('It resets on %s.', 'encypher-provenance'), data.reset_date);
                    }
                    break;
                case 'encypher_check_unavailable':
                    message = __('The check could not be completed, so nothing was concluded about this content. Its signed record is unchanged. Try again shortly.', 'encypher-provenance');
                    break;
                case 'encypher_no_api_key':
                case 'missing_configuration':
                    message = __('This site has no Encypher credential yet. Connect it on the Status screen, then try again.', 'encypher-provenance');
                    break;
                case 'account_scope_mismatch':
                    message = __('Encypher answered for a different organization than this site is connected to. Reconnect the site to the right workspace.', 'encypher-provenance');
                    break;
                case 'unsafe_api_base_url':
                case 'api_base_url_unsafe':
                    message = __('That endpoint is not approved for this connection. Production sites connect to api.encypher.com.', 'encypher-provenance');
                    break;
                case 'cloudflare_block':
                    message = __('Something between this site and Encypher blocked the request. Ask whoever runs your firewall or CDN to allow it, then try again.', 'encypher-provenance');
                    break;
                case 'rest_cookie_invalid_nonce':
                    message = __('Your session expired. Reload this page and try again.', 'encypher-provenance');
                    break;
                case 'rest_forbidden':
                    message = __('You do not have permission to change this setting. Contact a site administrator.', 'encypher-provenance');
                    break;
                default:
                    message = (payload && payload.message) || data.message || fallback;
                    break;
            }

            const isQuota = 'encypher_quota_exhausted' === code || 'usage_limit_reached' === code;
            return {
                code,
                message,
                technical: technical === message ? '' : technical,
                action: isQuota && quotaAction.url ? quotaAction : null,
            };
        },

        renderError($target, payload, fallback) {
            const explained = this.explainError(payload, fallback);
            const data = this.getData();
            const assetUrl = (data.stateMarkUrls || {}).error || data.markUrl;
            const icon = assetUrl
                ? `<img class="encypher-status-icon" src="${escapeHtml(assetUrl)}" alt="" width="16" height="16" aria-hidden="true" /> `
                : '';
            let html = `<div class="notice notice-error inline"><p>${icon}${escapeHtml(explained.message)}</p>`;
            if (explained.action) {
                html += `<p><a class="button" href="${escapeHtml(explained.action.url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(explained.action.label)}</a></p>`;
            }
            if (explained.technical) {
                html += `<details class="encypher-failure-technical"><summary>${escapeHtml(__('Technical details', 'encypher-provenance'))}</summary><p>${escapeHtml(explained.technical)}</p></details>`;
            }
            html += '</div>';
            $target.html(html);
            return explained;
        },

        /**
         * Start one device-code approval. `intent` is '' for an existing
         * account and 'signup' for a newsroom without one; both use the same
         * consented start, the same code and the same poll. The dashboard
         * reads intent=signup and opens sign-up with the code preserved.
         */
        async startOAuthConnect(intent = '') {
            const $status = $('#encypher-oauth-status');
            if (! this.connectConsentGiven()) {
                $status.html(notice('warning', __('Accept the Terms of Service and Privacy Policy before connecting.', 'encypher-provenance')));
                this.syncTermsConsent();
                return;
            }
            this._connectIntent = SIGNUP_INTENT === intent ? SIGNUP_INTENT : '';
            this.applyConnectButtonState('busy', __('Opening Encypher...', 'encypher-provenance'));
            $status.html(notice('info', __('Opening Encypher in a new tab. Approve this site there, then return here while this page checks for completion.', 'encypher-provenance'), this.getData().loaderUrl));

            try {
                const response = await fetch(wpApiSettings.root + 'encypher-provenance/v1/oauth/start', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-WP-Nonce': wpApiSettings.nonce,
                    },
                    // The path is stored with the session, so a reload keeps
                    // the sign-up page and wording.
                    body: JSON.stringify({ tos_accepted: true, intent: this._connectIntent }),
                });
                const payload = await response.json();
                const connectUrl = payload.data?.connect_url;
                const deviceCode = payload.data?.device_code;

                if (! response.ok || ! payload.success || ! connectUrl) {
                    throw new Error(payload.message || payload.data?.message || __('Unable to start the account connection.', 'encypher-provenance'));
                }
                const approvalUrl = this.approvalUrlFor(connectUrl, this._connectIntent);
                if ('' === approvalUrl) {
                    throw new Error(__('The connection approval URL was not valid.', 'encypher-provenance'));
                }

                window.open(approvalUrl, '_blank', 'noopener,noreferrer');
                $status.html(waitingNotice(this.waitingMessage(deviceCode, this._connectIntent), this.getData().loaderUrl, approvalUrl));
                this.beginConnectPolling(payload.data?.expires_in);
                this.applyConnectButtonState('waiting', __('Waiting for approval...', 'encypher-provenance'));
            } catch (error) {
                this.failConnect(error.message);
            }
        },

        /**
         * The page a publisher approves on: the server's approval page, with
         * intent=signup on the sign-up path. '' when it is not a safe link.
         */
        approvalUrlFor(connectUrl, intent) {
            const safe = this.safeApprovalUrl(connectUrl);
            if ('' === safe || SIGNUP_INTENT !== intent) {
                return safe;
            }
            const signupUrl = new URL(safe);
            signupUrl.searchParams.set('intent', SIGNUP_INTENT);
            return signupUrl.toString();
        },

        /** The waiting sentence for each path, naming the code when there is one. */
        waitingMessage(deviceCode, intent) {
            if (SIGNUP_INTENT === intent) {
                return deviceCode
                    ? sprintf(
                        /* translators: %s is the account connection approval code. */ __('Create your free account in the new tab, then approve code %s. You come back here to publish. This page updates itself once you do.', 'encypher-provenance'),
                        deviceCode
                    )
                    : __('Create your free account in the new tab, then approve this site. You come back here to publish. This page updates itself once you do.', 'encypher-provenance');
            }
            return deviceCode
                ? sprintf(
                    /* translators: %s is the account connection approval code. */ __('Approve code %s in the Encypher dashboard. This page updates itself once you do.', 'encypher-provenance'),
                    deviceCode
                )
                : __('Complete the connection in the new tab. This page will update automatically.', 'encypher-provenance');
        },

        beginConnectPolling(expiresIn) {
            this.stopConnectPolling();
            // Relative seconds from the server, so a browser clock that
            // disagrees with the server's cannot end the wait early or late.
            this._connectDeadline = Date.now() + connectLifetimeMs(expiresIn);
            this._connectPollTimer = window.setInterval(() => {
                // Past the session's lifetime the code has expired, whether
                // or not the server said so yet.
                if (Date.now() > this._connectDeadline) {
                    this.expireConnect();
                    return;
                }
                this.pollConnectStatus();
            }, 5000);
        },

        stopConnectPolling() {
            if (this._connectPollTimer) {
                window.clearInterval(this._connectPollTimer);
                this._connectPollTimer = null;
            }
        },

        async pollConnectStatus() {
            try {
                const response = await fetch(wpApiSettings.root + 'encypher-provenance/v1/oauth/poll', {
                    method: 'GET',
                    headers: { 'X-WP-Nonce': wpApiSettings.nonce },
                });
                const payload = await response.json();
                const data = payload.data || {};
                const status = payload.status || data.status || '';

                if ('expired' === status) {
                    this.expireConnect();
                    return;
                }
                if (['cancelled', 'failed'].includes(status)) {
                    this.failConnect(__('The connection did not complete. Nothing was changed. Retry or use Advanced connection.', 'encypher-provenance'));
                    return;
                }

                if (! response.ok || ! payload.success) {
                    throw new Error(payload.message || payload.data?.message || __('Connection check failed.', 'encypher-provenance'));
                }

                if ('completed' === status && data.connected === true) {
                    this.stopConnectPolling();
                    this.applyConnectButtonState('busy');
                    const completed = __('WordPress connected successfully.', 'encypher-provenance');
                    $('#encypher-oauth-status').html(notice('success', completed, (this.getData().stateMarkUrls || {}).success || this.getData().markUrl));
                    const nextUrl = this.connectedReturnUrl();
                    setTimeout(() => window.location.replace(nextUrl), 900);
                }
            } catch (error) {
                // A transient request failure may recover. The client deadline
                // still guarantees that polling reaches a terminal state.
            }
        },

        /**
         * An expired code is the ordinary end of a slow sign-up, not a
         * failure. The site is unchanged, and one click mints a fresh code on
         * the same path.
         */
        expireConnect() {
            this.stopConnectPolling();
            this.applyConnectButtonState('expired', this._startLabel || __('Connect Encypher', 'encypher-provenance'));
            $('#encypher-oauth-status').html(notice(
                'info',
                __('The connection code expired before this site was approved. Nothing was changed. Start again to get a fresh code.', 'encypher-provenance'),
                (this.getData().stateMarkUrls || {}).unknown || this.getData().markUrl
            ));
        },

        failConnect(message) {
            this.stopConnectPolling();
            const failure = message || __('We could not complete the connection.', 'encypher-provenance');
            this.applyConnectButtonState('idle', __('Retry connection', 'encypher-provenance'));
            $('#encypher-oauth-status').html(notice('warning', failure, (this.getData().stateMarkUrls || {}).pending || this.getData().markUrl));
        },

        async cancelOAuthConnect() {
            this.stopConnectPolling();
            try {
                await fetch(wpApiSettings.root + 'encypher-provenance/v1/oauth/cancel', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-WP-Nonce': wpApiSettings.nonce,
                    },
                });
            } catch (error) {
                // Local recovery is authoritative even if the cancel request fails.
            }

            const cancelled = __('Connection cancelled. This site is still not connected.', 'encypher-provenance');
            this.applyConnectButtonState('idle', __('Retry connection', 'encypher-provenance'));
            $('#encypher-oauth-status').html(notice('info', cancelled, (this.getData().stateMarkUrls || {}).unknown || this.getData().markUrl));
        },

        showOAuthConnectPanel() {
            const $target = $('#encypher-oauth-start-btn');
            if ($target.length) {
                const $details = $target.closest('details');
                if ($details.length) {
                    $details.prop('open', true);
                }
                $('html, body').animate({ scrollTop: $target.offset().top - 100 }, 300);
                $target.trigger('focus');
            }
        },

        routeGuidedReconnect(payload, $status) {
            const code = payload?.code || payload?.data?.code || '';
            const nextAction = payload?.next_action || payload?.data?.next_action || '';
            if (code !== 'guided_reconnect_required' && nextAction !== 'guided_reconnect') {
                return false;
            }
            const message = payload?.message
                || payload?.data?.message
                || __('This multisite needs a site-owned connection. Continue with guided reconnect.', 'encypher-provenance');
            this.setBrandedStatus($status.removeClass('is-success').addClass('is-error'), message, false, 'error');
            $('#encypher-oauth-status').html(notice(
                'info',
                __('Use the guided Encypher connection below. Your saved content settings have not changed.', 'encypher-provenance'),
                this.getData().markUrl
            ));
            this.showOAuthConnectPanel();
            return true;
        },


        async quickConnect() {
            const apiBaseUrl = ($('#api_base_url').val() || '').trim();
            const apiKey = ($('#api_key').val() || '').trim();
            const $button = $('#encypher-advanced-connect-btn');
            const $status = $('#encypher-api-key-status');

            if (! apiBaseUrl || ! apiKey) {
                $status.removeClass('is-success').addClass('is-error').text(__('Enter both an API key and endpoint to replace the connection.', 'encypher-provenance'));
                return;
            }

            $button.prop('disabled', true).text(__('Verifying...', 'encypher-provenance'));
            this.setBrandedStatus($status.removeClass('is-success is-error'), __('Checking connection...', 'encypher-provenance'), true);
            try {
                const response = await fetch(wpApiSettings.root + 'encypher-provenance/v1/quick-connect', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-WP-Nonce': wpApiSettings.nonce,
                    },
                    body: JSON.stringify({ api_base_url: apiBaseUrl, api_key: apiKey }),
                });
                const payload = await response.json();
                if (this.routeGuidedReconnect(payload, $status)) {
                    $button.prop('disabled', false).text(__('Verify and save connection', 'encypher-provenance'));
                    return;
                }
                if (! response.ok || ! payload.success) {
                    throw new Error(payload.message || payload.data?.message || __('Connection could not be verified.', 'encypher-provenance'));
                }

                this.setBrandedStatus($status.addClass('is-success'), __('Connection verified and saved.', 'encypher-provenance'), false, 'success');
                setTimeout(() => window.location.reload(), 900);
            } catch (error) {
                this.setBrandedStatus($status.addClass('is-error'), error.message, false, 'error');
                $button.prop('disabled', false).text(__('Verify and save connection', 'encypher-provenance'));
            }
        },

        async testConnection() {
            const $button = $('#test-connection-btn');
            const $state = $('#encypher-connection-health-state');
            const $status = $('#connection-status');
            const $result = $('#test-connection-result');
            $button.prop('disabled', true).text(__('Checking...', 'encypher-provenance'));
            this.setBrandedStatus($status, __('Checking the saved connection...', 'encypher-provenance'), true);

            try {
                const response = await fetch(wpApiSettings.root + 'encypher-provenance/v1/test-connection', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-WP-Nonce': wpApiSettings.nonce,
                    },
                    body: JSON.stringify({}),
                });
                const payload = await response.json();
                if (this.routeGuidedReconnect(payload, $status)) {
                    $state.text(__('Reconnect required', 'encypher-provenance'));
                    $result.text(__('Use the guided Encypher connection to bind this multisite.', 'encypher-provenance'));
                    $button.prop('disabled', false).text(__('Check API connection', 'encypher-provenance'));
                    return;
                }
                if (! response.ok || ! payload.success) {
                    this.renderError($status, payload, __('Connection check failed.', 'encypher-provenance'));
                    $state.text(__('Needs attention', 'encypher-provenance'));
                    $button.prop('disabled', false).text(__('Check API connection', 'encypher-provenance'));
                    return;
                }

                // The check just rewrote the stored connection state. Reload
                // so every status on this page comes from that one record
                // instead of drifting apart.
                $state.text(__('Healthy', 'encypher-provenance'));
                this.setBrandedStatus($status.removeClass('is-error').addClass('is-success'), __('Connection check passed. Refreshing this page.', 'encypher-provenance'), false, 'success');
                setTimeout(() => window.location.reload(), 600);
            } catch (error) {
                $state.text(__('Needs attention', 'encypher-provenance'));
                this.setBrandedStatus($status.removeClass('is-success').addClass('is-error'), error.message, false, 'error');
                $button.prop('disabled', false).text(__('Check API connection', 'encypher-provenance'));
            }
        },

        async startMediaScan() {
            const $button = $('#encypher-media-scan-btn');
            const $status = $('#encypher-media-scan-status');
            const originalLabel = $button.text();
            $button.prop('disabled', true).text(__('Starting...', 'encypher-provenance'));
            $status.removeClass('is-error is-success').text(__('Starting the media library scan...', 'encypher-provenance'));
            try {
                const response = await fetch(wpApiSettings.root + 'encypher-provenance/v1/media-scan/start', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-WP-Nonce': wpApiSettings.nonce,
                    },
                    body: JSON.stringify({}),
                });
                const payload = await response.json();
                if (! response.ok || ! payload.ok) {
                    throw new Error(payload.message || payload.data?.message || __('Could not start the media scan.', 'encypher-provenance'));
                }
                const state = payload.state || {};
                const empty = state.status === 'complete' && Number(state.total || 0) === 0;
                $status.addClass('is-success').text(empty
                    ? __('No media to scan. Reloading...', 'encypher-provenance')
                    : __('Scan started. Progress updates as it runs; reloading...', 'encypher-provenance'));
                setTimeout(() => window.location.reload(), 1200);
            } catch (error) {
                $status.addClass('is-error').text(error.message);
                $button.prop('disabled', false).text(originalLabel);
            }
        },

        async retryRecentFailure(button) {
            const $button = $(button);
            const $row = $button.closest('.encypher-recent-failure, .encypher-attention-item');
            const $status = $row.find('.encypher-recent-failure-status');
            const postId = Number($button.data('post-id') || 0);
            const actionUrl = String($button.data('action-url') || '');
            const actionType = String($button.data('action-type') || 'retry');
            if (! postId || ! actionUrl) {
                $status.addClass('is-error').text(__('This item cannot be retried from here.', 'encypher-provenance'));
                return false;
            }

            $button.prop('disabled', true);
            $status.removeClass('is-error is-success').text(__('Scheduling...', 'encypher-provenance'));
            try {
                const response = await fetch(actionUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-WP-Nonce': wpApiSettings.nonce,
                    },
                    body: JSON.stringify('retry_purge' === actionType
                        ? { attachment_id: postId }
                        : { post_id: postId }),
                });
                const payload = await response.json();
                if (! response.ok || (payload && payload.code)) {
                    const explained = this.explainError(payload, __('Retry could not be accepted.', 'encypher-provenance'));
                    $status.addClass('is-error').text(explained.message);
                    // A spent allowance cannot be retried away, so the row
                    // offers the action this site's membership allows.
                    $row.find('.encypher-recent-failure-quota-action').remove();
                    if (explained.action) {
                        $status.after($('<a>', {
                            class: 'button button-small encypher-recent-failure-quota-action',
                            href: explained.action.url,
                            target: '_blank',
                            rel: 'noopener noreferrer',
                            text: explained.action.label,
                        }));
                    }
                    $button.prop('disabled', false);
                    return false;
                }
                if ('retry_purge' === actionType) {
                    $row.attr('data-encypher-display-state', 'signed');
                    $status.addClass('is-success').text(__('Public delivery retry completed.', 'encypher-provenance'));
                    return true;
                }
                const outcome = String((payload && payload.status) || '');
                if (! ['queued', 'already_running', 'completed'].includes(outcome)) {
                    throw new Error(__('Retry returned an unknown outcome. Review the item before trying again.', 'encypher-provenance'));
                }
                $row.attr('data-encypher-display-state', 'completed' === outcome ? 'signed' : 'signing');
                let resultMessage = String($button.data('queued-message') || __('Signing queued. This issue remains open until signing succeeds.', 'encypher-provenance'));
                if ('already_running' === outcome) {
                    resultMessage = __('Signing is already running. This issue remains open until signing succeeds.', 'encypher-provenance');
                } else if ('completed' === outcome) {
                    resultMessage = __('Signing completed.', 'encypher-provenance');
                }
                $status.removeClass('is-error is-success');
                if ('completed' === outcome) {
                    $status.addClass('is-success');
                }
                $status.text(resultMessage);
                return true;
            } catch (error) {
                $status.addClass('is-error').text(error.message || __('Retry could not be queued.', 'encypher-provenance'));
                $button.prop('disabled', false);
                return false;
            }
        },

        async retryAll($button, $status, selector) {
            const retryButtons = Array.from(document.querySelectorAll(selector));
            if (! retryButtons.length) {
                $status.addClass('is-error').text(String($button.data('empty-message') || __('No eligible failures remain to retry.', 'encypher-provenance')));
                return;
            }

            $button.prop('disabled', true);
            $status.removeClass('is-error is-success').text(__('Scheduling retries...', 'encypher-provenance'));
            let scheduled = 0;
            for (const retryButton of retryButtons) {
                if (await this.retryRecentFailure(retryButton)) {
                    scheduled += 1;
                }
            }
            const failed = retryButtons.length - scheduled;
            if (failed > 0) {
                $status.addClass('is-error').text(sprintf(
                    /* translators: %1$s is the number of queued retries; %2$s is the number that could not be queued. */ __('Queued %1$s retries; %2$s could not be queued.', 'encypher-provenance'),
                    scheduled,
                    failed
                ));
                $button.prop('disabled', false);
                return;
            }
            $status.removeClass('is-error is-success').text(sprintf(
                String($button.data('accepted-message') || /* translators: %s is the number of accepted retries. */ _n('Accepted %s retry.', 'Accepted %s retries.', scheduled, 'encypher-provenance')),
                scheduled
            ));
        },

        supportUuid() {
            const cryptoApi = window.crypto;
            if (! cryptoApi || typeof cryptoApi.getRandomValues !== 'function') {
                throw new Error(__('This browser cannot create a secure support submission reference. Use dashboard support or email wp-support@encypher.com.', 'encypher-provenance'));
            }
            if (typeof cryptoApi.randomUUID === 'function') {
                return cryptoApi.randomUUID();
            }
            const bytes = new Uint8Array(16);
            cryptoApi.getRandomValues(bytes);
            bytes[6] = (bytes[6] & 0x0f) | 0x40;
            bytes[8] = (bytes[8] & 0x3f) | 0x80;
            const hex = Array.from(bytes, (value) => value.toString(16).padStart(2, '0')).join('');
            return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
        },

        async supportDraftFingerprint(draft) {
            const raw = JSON.stringify(draft);
            const cryptoApi = window.crypto;
            if (! cryptoApi || ! cryptoApi.subtle || typeof TextEncoder !== 'function') {
                let first = 2166136261;
                let second = 2246822507;
                for (let index = 0; index < raw.length; index += 1) {
                    const code = raw.charCodeAt(index);
                    first = Math.imul(first ^ code, 16777619);
                    second = Math.imul(second ^ code, 3266489909);
                }
                return `fallback:${raw.length}:${(first >>> 0).toString(16)}:${(second >>> 0).toString(16)}`;
            }
            const digest = await cryptoApi.subtle.digest('SHA-256', new TextEncoder().encode(raw));
            return Array.from(new Uint8Array(digest), (value) => value.toString(16).padStart(2, '0')).join('');
        },

        supportDraftExpired(submission) {
            const createdAt = Number(submission && submission.createdAt);
            return ! Number.isFinite(createdAt)
                || createdAt <= 0
                || Date.now() - createdAt >= SUPPORT_DRAFT_TTL_MS;
        },

        /** The localized blog, user and install scope, or '' when the page names none. */
        supportDraftScope() {
            const scope = String(this.getData().supportDraftScope || '');
            return SUPPORT_REF_PATTERN.test(scope) ? scope : '';
        },

        /**
         * This tab's session storage, when it works and the page names a
         * scope. Without either, the draft lives only as long as the page.
         */
        supportStorage() {
            if (undefined !== this._supportStorage) {
                return this._supportStorage;
            }
            this._supportStorage = null;
            if ('' === this.supportDraftScope()) {
                return null;
            }
            try {
                const storage = window.sessionStorage;
                const probe = SUPPORT_STORAGE_PREFIX + 'probe';
                storage.setItem(probe, '1');
                storage.removeItem(probe);
                this._supportStorage = storage;
            } catch (error) {
                this._supportStorage = null;
            }
            return this._supportStorage;
        },

        supportStorageKey() {
            return SUPPORT_STORAGE_PREFIX + this.supportDraftScope();
        },

        supportFields() {
            return {
                category: String($('#encypher-support-category').val() || SUPPORT_DEFAULT_CATEGORY),
                subject: String($('#encypher-support-subject').val() || ''),
                message: String($('#encypher-support-message').val() || ''),
            };
        },

        supportConsent() {
            return $('#encypher-support-diagnostics').is(':checked');
        },

        supportDraftHasContent() {
            const fields = this.supportFields();
            return '' !== fields.subject.trim()
                || '' !== fields.message.trim()
                || this.supportConsent()
                || '' !== (this._supportSelectedRef || '')
                || !! this._supportSubmission;
        },

        validSupportPreview(preview) {
            return !! preview
                && typeof preview === 'object'
                && typeof preview.token === 'string'
                && preview.token.length <= SUPPORT_TOKEN_MAX
                && SUPPORT_TOKEN_PATTERN.test(preview.token)
                && !! preview.diagnostics
                && typeof preview.diagnostics === 'object'
                && ! Array.isArray(preview.diagnostics)
                && typeof preview.selectedErrorRef === 'string'
                && ('' === preview.selectedErrorRef || SUPPORT_REF_PATTERN.test(preview.selectedErrorRef))
                && Number.isFinite(preview.expiresAt)
                && preview.expiresAt > 0;
        },

        supportPreviewExpired(preview) {
            return ! preview || Date.now() >= Number(preview.expiresAt);
        },

        validSupportSubmission(submission) {
            const request = submission && submission.request;
            if (
                ! request
                || typeof request !== 'object'
                || ! SUPPORT_UUID_PATTERN.test(String(submission.submissionId || ''))
                || ! Number.isFinite(submission.createdAt)
                || submission.createdAt <= 0
                || typeof submission.fingerprint !== 'string'
                || '' === submission.fingerprint
                || submission.fingerprint.length > 256
                || typeof request.category !== 'string'
                || typeof request.subject !== 'string'
                || typeof request.message !== 'string'
                || request.subject.length > SUPPORT_TEXT_MAX
                || request.message.length > SUPPORT_TEXT_MAX
                || typeof request.include_diagnostics !== 'boolean'
            ) {
                return false;
            }
            const hasToken = Object.prototype.hasOwnProperty.call(request, 'preview_token');
            if (request.include_diagnostics) {
                if (
                    ! hasToken
                    || typeof request.preview_token !== 'string'
                    || request.preview_token.length > SUPPORT_TOKEN_MAX
                    || ! SUPPORT_TOKEN_PATTERN.test(request.preview_token)
                ) {
                    return false;
                }
            } else if (hasToken) {
                return false;
            }
            return null === submission.preview || this.validSupportPreview(submission.preview);
        },

        validSupportDraftRecord(saved) {
            const fields = saved && saved.fields;
            return !! fields
                && SUPPORT_DRAFT_VERSION === saved.version
                && saved.scope === this.supportDraftScope()
                && Number.isFinite(saved.createdAt)
                && saved.createdAt > 0
                && typeof fields.category === 'string'
                && /^[a-z_]{1,40}$/.test(fields.category)
                && typeof fields.subject === 'string'
                && fields.subject.length <= SUPPORT_TEXT_MAX
                && typeof fields.message === 'string'
                && fields.message.length <= SUPPORT_TEXT_MAX
                && typeof saved.includeDiagnostics === 'boolean'
                && typeof saved.selectedErrorRef === 'string'
                && ('' === saved.selectedErrorRef || SUPPORT_REF_PATTERN.test(saved.selectedErrorRef))
                && (null === saved.preview || this.validSupportPreview(saved.preview))
                && (null === saved.submission || this.validSupportSubmission(saved.submission));
        },

        /** A detached copy, so later page changes cannot alter what was frozen. */
        copySupportPreview(preview) {
            return preview
                ? Object.freeze({
                    token: preview.token,
                    diagnostics: JSON.parse(JSON.stringify(preview.diagnostics)),
                    selectedErrorRef: preview.selectedErrorRef,
                    expiresAt: preview.expiresAt,
                })
                : null;
        },

        /**
         * The retry identity: the exact request first attempted under one
         * reference. It never changes; an edited draft gets a new one only on
         * an explicit choice.
         */
        freezeSupportSubmission(submission) {
            return Object.freeze({
                submissionId: String(submission.submissionId).toLowerCase(),
                createdAt: submission.createdAt,
                fingerprint: submission.fingerprint,
                request: Object.freeze(Object.assign({}, submission.request)),
                preview: this.copySupportPreview(submission.preview),
            });
        },

        initSupport() {
            if (! $('#encypher-support-submit').length) {
                return;
            }
            this.restoreSupportDraft();
        },

        /**
         * A preview may stay in storage only while it is current, or while it
         * is the one an unconfirmed, still-retryable send already used.
         */
        storableSupportPreview() {
            const preview = this._supportPreview;
            if (! preview) {
                return null;
            }
            if (! this.supportPreviewExpired(preview)) {
                return preview;
            }
            return this._supportSubmission && this._supportSubmission.request.preview_token === preview.token
                ? preview
                : null;
        },

        removeStoredSupportDraft() {
            const storage = this.supportStorage();
            if (! storage) {
                return;
            }
            try {
                storage.removeItem(this.supportStorageKey());
            } catch (error) {
                // Nothing further can be removed.
            }
        },

        /**
         * Write the whole draft to this tab's storage, scoped to this blog,
         * user and install, for at most 48 hours. Credentials and raw logs
         * are never part of it.
         */
        persistSupportDraft() {
            const storage = this.supportStorage();
            const submissionExpired = !! this._supportSubmission && this.supportDraftExpired(this._supportSubmission);
            if (storage && (this._supportExpiredDraft || submissionExpired)) {
                // Expired text stays on the page only, behind an explicit
                // new-draft action.
                this.removeStoredSupportDraft();
            } else if (storage) {
                try {
                    if (this.supportDraftHasContent()) {
                        if (! this._supportDraftCreatedAt || Date.now() - this._supportDraftCreatedAt >= SUPPORT_DRAFT_TTL_MS) {
                            this._supportDraftCreatedAt = Date.now();
                        }
                        storage.setItem(this.supportStorageKey(), JSON.stringify({
                            version: SUPPORT_DRAFT_VERSION,
                            scope: this.supportDraftScope(),
                            createdAt: this._supportDraftCreatedAt,
                            fields: this.supportFields(),
                            includeDiagnostics: this.supportConsent(),
                            selectedErrorRef: this._supportSelectedRef || '',
                            preview: this.storableSupportPreview(),
                            submission: this._supportSubmission || null,
                        }));
                    } else {
                        this._supportDraftCreatedAt = 0;
                        storage.removeItem(this.supportStorageKey());
                    }
                } catch (error) {
                    // Quota or privacy settings refused the write. The page
                    // keeps the draft and says a reload will lose it. The
                    // older record goes too, so a reload cannot bring back
                    // text or a reference this page has since moved past.
                    try {
                        storage.removeItem(this.supportStorageKey());
                    } catch (removeError) {
                        // Nothing further can be removed.
                    }
                    this._supportStorage = null;
                }
            }
            this.renderSupportDraftState();
        },

        restoreSupportDraft() {
            const storage = this.supportStorage();
            let restored = null;
            if (storage) {
                let saved = null;
                try {
                    // The earlier unscoped key carried no draft text and
                    // could follow another user in this tab.
                    storage.removeItem(SUPPORT_LEGACY_STORAGE_KEY);
                    saved = JSON.parse(storage.getItem(this.supportStorageKey()) || 'null');
                } catch (error) {
                    saved = null;
                }
                if (this.validSupportDraftRecord(saved)) {
                    restored = this.applySupportDraftRecord(saved);
                } else if (null !== saved) {
                    this.removeStoredSupportDraft();
                }
            }
            this.renderSupportSelection();
            this.renderSupportPreview();
            if (restored && restored.expired) {
                this.removeStoredSupportDraft();
                this.renderExpiredSupportDraft(restored.hadSubmission
                    ? __('An earlier send of this draft was not confirmed and is older than 48 hours. Check dashboard support history, then start a new support draft if no ticket exists.', 'encypher-provenance')
                    : __('This draft is older than 48 hours. Start a new support draft to send it.', 'encypher-provenance'));
            } else if (restored) {
                // Rewrites the record without any preview that has expired.
                this.persistSupportDraft();
                if (this._supportSubmission) {
                    if (JSON.stringify(this.supportRequestFromForm()) === JSON.stringify(this._supportSubmission.request)) {
                        this.setSupportStatus('', sprintf(
                            /* translators: %s is the support request reference retained for an idempotent retry. */ __('An earlier send of this draft was not confirmed. Press Send support request to retry it with the same reference (%s). Encypher matches the retry to the earlier send instead of creating a second ticket.', 'encypher-provenance'),
                            this._supportSubmission.submissionId
                        ));
                    } else {
                        this.renderChangedUnconfirmedDraft();
                    }
                }
            }
            this.renderSupportDraftState();
            return !! restored;
        },

        /** @return {{expired: boolean, hadSubmission: boolean}} */
        applySupportDraftRecord(saved) {
            // A frozen send carries its own 48-hour clock; the draft's older
            // start time must not retire a reference the server still matches.
            const expired = null !== saved.submission
                ? this.supportDraftExpired(saved.submission)
                : Date.now() - saved.createdAt >= SUPPORT_DRAFT_TTL_MS;
            $('#encypher-support-category').val(saved.fields.category);
            $('#encypher-support-subject').val(saved.fields.subject);
            $('#encypher-support-message').val(saved.fields.message);
            this.invalidateSupportPreview();
            if (expired) {
                // Old text may be edited on this page; old consent, selection,
                // preview and reference are not carried forward.
                $('#encypher-support-diagnostics').prop('checked', false);
                this._supportSelectedRef = '';
                this._supportSubmission = null;
                this._supportDraftCreatedAt = 0;
                this._supportExpiredDraft = true;
                this._supportRestored = 'expired';
                return { expired: true, hadSubmission: null !== saved.submission };
            }
            this._supportSubmission = saved.submission ? this.freezeSupportSubmission(saved.submission) : null;
            this._supportDraftCreatedAt = saved.createdAt;
            this._supportExpiredDraft = false;
            $('#encypher-support-diagnostics').prop('checked', saved.includeDiagnostics);
            this._supportSelectedRef = saved.selectedErrorRef;
            const candidate = saved.includeDiagnostics
                && saved.preview
                && saved.preview.selectedErrorRef === saved.selectedErrorRef
                ? saved.preview
                : null;
            this._supportPreview = this.copySupportPreview(candidate);
            this._supportPreview = this.storableSupportPreview();
            this._supportPreviewState = this._supportPreview ? 'ready' : (saved.includeDiagnostics ? 'stale' : 'none');
            this._supportRestored = 'restored';
            return { expired: false, hadSubmission: null !== saved.submission };
        },

        renderSupportDraftState() {
            const parts = [];
            if (! this.supportStorage()) {
                parts.push(__('This browser is not keeping a copy of this draft, so reloading or leaving the page loses it. Your text stays here while the page is open, and an unconfirmed send can still be retried from this page.', 'encypher-provenance'));
            } else if ('restored' === this._supportRestored) {
                parts.push(__('Your draft was restored from this browser tab.', 'encypher-provenance'));
            } else if ('expired' === this._supportRestored) {
                parts.push(__('This draft was older than 48 hours, so it was removed from this browser tab. Its text is shown here for editing only; start a new support draft to send it.', 'encypher-provenance'));
            }
            if (this._supportSubmission) {
                parts.push(sprintf(/* translators: %s is the unconfirmed support request reference. */ __('Unconfirmed send reference: %s.', 'encypher-provenance'), this._supportSubmission.submissionId));
            }
            $('#encypher-support-draft-status').text(parts.join(' '));
            $('#encypher-support-discard').prop('hidden', ! this.supportDraftHasContent());
        },

        renderSupportSelection() {
            const ref = this._supportSelectedRef || '';
            $('#encypher-support-selected-issue').prop('hidden', '' === ref);
            if ('' === ref) {
                $('#encypher-support-selected-issue-label').text('');
                return;
            }
            let label = '';
            if (typeof document.querySelector === 'function') {
                // The reference is validated hex, so it is safe in a selector.
                const source = document.querySelector(`.encypher-report-issue[data-support-error-ref="${ref}"]`);
                label = source ? String(source.getAttribute('data-support-error-label') || '') : '';
            }
            $('#encypher-support-selected-issue-label').text(label
                ? sprintf(/* translators: %1$s is the issue summary; %2$s is its shortened support reference. */ __('%1$s, reference %2$s', 'encypher-provenance'), label, ref.slice(0, 12))
                : sprintf(/* translators: %s is the shortened support issue reference. */ __('An issue no longer listed on this page, reference %s', 'encypher-provenance'), ref.slice(0, 12)));
        },

        /** The preview panel, always rendered as plain text. */
        renderSupportPreview() {
            const $wrap = $('#encypher-support-preview');
            const $body = $('#encypher-support-preview-body');
            const $status = $('#encypher-support-preview-status');
            const $refresh = $('#encypher-support-preview-refresh');
            $status.removeClass('is-error is-success');
            if (! this.supportConsent()) {
                $wrap.prop('hidden', true);
                $body.text('').prop('hidden', true);
                $status.text('');
                $refresh.prop('hidden', true);
                return;
            }
            $wrap.prop('hidden', false);
            const state = this._supportPreviewState || 'none';
            const preview = this._supportPreview;
            if ('ready' === state && preview) {
                $body.text(JSON.stringify(preview.diagnostics, null, 2)).prop('hidden', false);
                if (! this.supportPreviewExpired(preview)) {
                    $status.text(__('This is the complete diagnostic object this request sends. Nothing is sent until you press Send support request.', 'encypher-provenance'));
                    $refresh.prop('hidden', true);
                    return;
                }
                const retriesUnconfirmed = !! this._supportSubmission
                    && this._supportSubmission.request.preview_token === preview.token;
                $status.addClass('is-error').text(retriesUnconfirmed
                    ? __('This preview is older than its 48-hour limit. Retrying the earlier unconfirmed send reuses it unchanged; a new or edited request needs a fresh preview.', 'encypher-provenance')
                    : __('This preview is older than its 48-hour limit. Load a fresh preview before sending.', 'encypher-provenance'));
                $refresh.prop('hidden', false).text(__('Load a fresh preview', 'encypher-provenance'));
                return;
            }
            $body.text('').prop('hidden', true);
            if ('loading' === state) {
                $status.text(__('Collecting diagnostics on this site. Nothing is sent to Encypher.', 'encypher-provenance'));
                $refresh.prop('hidden', true);
                return;
            }
            if ('error' === state) {
                $status.addClass('is-error').text(this._supportPreviewError || __('The diagnostic preview could not be loaded.', 'encypher-provenance'));
                $refresh.prop('hidden', false).text(__('Try the preview again', 'encypher-provenance'));
                return;
            }
            $status.text(__('Load the diagnostics preview and review it before sending.', 'encypher-provenance'));
            $refresh.prop('hidden', false).text(__('Load diagnostics preview', 'encypher-provenance'));
        },

        setSupportStatus(tone, message, actionsHtml = '') {
            const $status = $('#encypher-support-status').removeClass('is-error is-success');
            if (tone) {
                $status.addClass(tone);
            }
            if (actionsHtml) {
                $status.html(escapeHtml(message) + ' ' + actionsHtml);
            } else {
                $status.text(message);
            }
        },

        supportActionButton(id, label) {
            return `<button type="button" class="button-link" id="${id}">${escapeHtml(label)}</button>`;
        },

        setSupportSending(sending) {
            this._supportSending = sending;
            $(SUPPORT_CONTROLS).prop('disabled', sending);
            $('#encypher-support-submit').prop('disabled', sending);
            $('.encypher-report-issue').prop('disabled', sending);
        },

        /** Any change of consent or selection retires the preview in flight. */
        invalidateSupportPreview() {
            this._supportPreviewSeq = (this._supportPreviewSeq || 0) + 1;
            this._supportPreview = null;
            this._supportPreviewState = 'none';
            this._supportPreviewError = '';
        },

        /**
         * Collect the diagnostic preview locally. Called only after the
         * publisher ticks the diagnostics box. A response that arrives after
         * the consent or selection changed is discarded.
         */
        async requestSupportPreview() {
            if (this._supportSending || ! this.supportConsent()) {
                this.renderSupportPreview();
                return false;
            }
            this.invalidateSupportPreview();
            const sequence = this._supportPreviewSeq;
            const ref = this._supportSelectedRef || '';
            this._supportPreviewState = 'loading';
            this.renderSupportPreview();
            this.persistSupportDraft();
            let outcome;
            try {
                const response = await fetch(wpApiSettings.root + 'encypher-provenance/v1/support/preview', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-WP-Nonce': wpApiSettings.nonce,
                    },
                    body: JSON.stringify('' === ref
                        ? { include_diagnostics: true }
                        : { include_diagnostics: true, selected_error_ref: ref }),
                });
                let payload = {};
                try {
                    payload = await response.json();
                } catch (error) {
                    payload = {};
                }
                if (response.ok && payload && true === payload.ok) {
                    const expiresAt = Number(payload.expires_at) > 0
                        ? Number(payload.expires_at) * 1000
                        : Date.now() + SUPPORT_DRAFT_TTL_MS;
                    const candidate = {
                        token: String(payload.preview_token || ''),
                        diagnostics: payload.diagnostics,
                        selectedErrorRef: ref,
                        expiresAt,
                    };
                    outcome = this.validSupportPreview(candidate)
                        ? { preview: this.copySupportPreview(candidate) }
                        : { error: __('The diagnostic preview was incomplete. Try the preview again, or send without diagnostics.', 'encypher-provenance') };
                } else {
                    outcome = { error: this.explainError(payload || {}, __('The diagnostic preview could not be loaded. Try again, or send without diagnostics.', 'encypher-provenance')).message };
                }
            } catch (error) {
                outcome = { error: __('The diagnostic preview could not be loaded. Try again, or send without diagnostics.', 'encypher-provenance') };
            }
            if (
                sequence !== this._supportPreviewSeq
                || ! this.supportConsent()
                || ref !== (this._supportSelectedRef || '')
            ) {
                return false;
            }
            if (outcome.preview) {
                this._supportPreview = outcome.preview;
                this._supportPreviewState = 'ready';
            } else {
                this._supportPreviewState = 'error';
                this._supportPreviewError = outcome.error;
            }
            this.renderSupportPreview();
            this.persistSupportDraft();
            return !! outcome.preview;
        },

        async onSupportConsentChange() {
            this.invalidateSupportPreview();
            if (this.supportConsent()) {
                return this.requestSupportPreview();
            }
            this.renderSupportPreview();
            this.persistSupportDraft();
            return false;
        },

        async selectSupportIssue(ref) {
            const normalized = SUPPORT_REF_PATTERN.test(String(ref || '')) ? String(ref) : '';
            if (this._supportSending) {
                return false;
            }
            if (normalized === (this._supportSelectedRef || '')) {
                this.renderSupportSelection();
                return true;
            }
            this._supportSelectedRef = normalized;
            this.invalidateSupportPreview();
            this.renderSupportSelection();
            if (this.supportConsent()) {
                await this.requestSupportPreview();
                return true;
            }
            this.renderSupportPreview();
            this.persistSupportDraft();
            return true;
        },

        /**
         * Report this issue: select the error and open the form. Nothing is
         * sent and diagnostics stay as the publisher left them. Only generic
         * text is prefilled, never the row's title, message or link.
         */
        async reportIssue(element) {
            const ref = String((element && typeof element.getAttribute === 'function' && element.getAttribute('data-support-error-ref')) || '').toLowerCase();
            if (! $('#encypher-support-submit').length) {
                this.focusSupportTarget('encypher-support-card', '#encypher-support-card .encypher-support-email');
                return false;
            }
            if (this._supportSending) {
                this.setSupportStatus('is-error', __('Wait for the current support request to finish.', 'encypher-provenance'));
                return false;
            }
            if (! SUPPORT_REF_PATTERN.test(ref)) {
                this.setSupportStatus('is-error', __('This issue cannot be attached to a report. Describe it in your own words below.', 'encypher-provenance'));
                this.focusSupportTarget('encypher-support-message', '#encypher-support-message');
                return false;
            }
            const $subject = $('#encypher-support-subject');
            const $message = $('#encypher-support-message');
            if ('' === String($subject.val() || '').trim()) {
                $subject.val(__('WordPress plugin issue report', 'encypher-provenance'));
            }
            if ('' === String($message.val() || '').trim()) {
                $message.val(__('I need help with an issue listed under Action-required recovery on the Status screen.', 'encypher-provenance'));
            }
            const selection = this.selectSupportIssue(ref);
            this.focusSupportTarget('encypher-support-message', '#encypher-support-message');
            await selection;
            this.persistSupportDraft();
            return true;
        },

        focusSupportTarget(scrollId, focusSelector) {
            if (typeof document.getElementById === 'function') {
                const target = document.getElementById(scrollId);
                if (target && typeof target.scrollIntoView === 'function') {
                    target.scrollIntoView({ block: 'center' });
                }
            }
            $(focusSelector).trigger('focus');
        },

        resetSupportForm() {
            $('#encypher-support-category').val(SUPPORT_DEFAULT_CATEGORY);
            $('#encypher-support-subject').val('');
            $('#encypher-support-message').val('');
            $('#encypher-support-diagnostics').prop('checked', false);
            this._supportSelectedRef = '';
            this._supportSubmission = null;
            this._supportRestored = '';
            this._supportExpiredDraft = false;
            this._supportDraftCreatedAt = 0;
            this.invalidateSupportPreview();
            this.removeStoredSupportDraft();
            this.renderSupportSelection();
            this.renderSupportPreview();
            this.renderSupportDraftState();
        },

        discardSupportDraft() {
            if (this._supportSending) {
                return false;
            }
            if (this._supportSubmission && ! window.confirm(__('An earlier send of this draft was not confirmed. If you discard it, a retry can no longer reuse its reference. Check dashboard support history first. Discard the draft?', 'encypher-provenance'))) {
                return false;
            }
            this.resetSupportForm();
            this.setSupportStatus('', __('Draft discarded.', 'encypher-provenance'));
            return true;
        },

        renderExpiredSupportDraft(message) {
            this.setSupportStatus(
                'is-error',
                message,
                this.supportActionButton('encypher-support-new-draft', __('Start a new support draft', 'encypher-provenance'))
            );
        },

        /** Explicit: retire the expired reference and keep the text for editing. */
        startNewSupportDraft() {
            if (this._supportSending) {
                return false;
            }
            this._supportSubmission = null;
            this._supportExpiredDraft = false;
            this._supportDraftCreatedAt = 0;
            this._supportRestored = '';
            if (this._supportPreview && this.supportPreviewExpired(this._supportPreview)) {
                this.invalidateSupportPreview();
                this._supportPreviewState = this.supportConsent() ? 'stale' : 'none';
            }
            this.renderSupportPreview();
            this.persistSupportDraft();
            this.setSupportStatus('', __('New draft ready. Check support history for the earlier ticket before you send it.', 'encypher-provenance'));
            return true;
        },

        renderChangedUnconfirmedDraft() {
            this.setSupportStatus(
                'is-error',
                __('You changed this draft after a send that was not confirmed, and that send may already have created a ticket. Restore the unconfirmed draft to retry it safely, or check dashboard support history and send this version as a new request.', 'encypher-provenance'),
                this.supportActionButton('encypher-support-restore-unconfirmed', __('Restore the unconfirmed draft', 'encypher-provenance'))
                    + ' ' + this.supportActionButton('encypher-support-send-new', __('Send as a new request', 'encypher-provenance'))
            );
        },

        restoreUnconfirmedSupportDraft() {
            const submission = this._supportSubmission;
            if (! submission || this._supportSending) {
                return false;
            }
            $('#encypher-support-category').val(submission.request.category);
            $('#encypher-support-subject').val(submission.request.subject);
            $('#encypher-support-message').val(submission.request.message);
            $('#encypher-support-diagnostics').prop('checked', submission.request.include_diagnostics);
            this.invalidateSupportPreview();
            if (submission.preview) {
                this._supportSelectedRef = submission.preview.selectedErrorRef;
                this._supportPreview = this.copySupportPreview(submission.preview);
                this._supportPreviewState = 'ready';
            }
            this.renderSupportSelection();
            this.renderSupportPreview();
            this.persistSupportDraft();
            this.setSupportStatus('', sprintf(
                /* translators: %s is the support request reference retained for an idempotent retry. */ __('The unconfirmed draft is restored. Press Send support request to retry it with the same reference (%s).', 'encypher-provenance'),
                submission.submissionId
            ));
            return true;
        },

        /**
         * Explicit: the edited draft becomes a new request with a new
         * reference. The choice covers this one press only, so a refused send
         * leaves no standing permission behind.
         */
        async sendSupportAsNewRequest() {
            if (this._supportSending) {
                return false;
            }
            this._supportConfirmNew = true;
            try {
                return await this.sendSupportRequest();
            } finally {
                this._supportConfirmNew = false;
            }
        },

        /** The request the form would send now. Consent off carries no token. */
        supportRequestFromForm() {
            const fields = this.supportFields();
            const includeDiagnostics = this.supportConsent();
            const request = {
                category: fields.category,
                subject: fields.subject.trim(),
                message: fields.message.trim(),
                include_diagnostics: includeDiagnostics,
            };
            if (includeDiagnostics) {
                request.preview_token = this._supportPreview ? this._supportPreview.token : '';
            }
            return request;
        },

        async sendSupportRequest() {
            if (this._supportSending) {
                return false;
            }
            // Claimed before the first await, so a second activation in the
            // same tick is refused and the form cannot change mid-build.
            this.setSupportSending(true);
            try {
                return await this.sendClaimedSupportRequest();
            } finally {
                this.setSupportSending(false);
            }
        },

        async sendClaimedSupportRequest() {
            if (this._supportExpiredDraft) {
                this.renderExpiredSupportDraft(__('This draft is older than 48 hours. Start a new support draft to send it.', 'encypher-provenance'));
                return false;
            }
            const includeDiagnostics = this.supportConsent();
            if (includeDiagnostics && 'loading' === this._supportPreviewState) {
                this.setSupportStatus('is-error', __('Wait for the diagnostics preview to finish loading, then review it before sending.', 'encypher-provenance'));
                return false;
            }
            const request = this.supportRequestFromForm();
            if (! request.subject || request.subject.length > 200) {
                this.setSupportStatus('is-error', __('Add a subject of 200 characters or fewer.', 'encypher-provenance'));
                return false;
            }
            if (request.message.length < 10 || request.message.length > 5000) {
                this.setSupportStatus('is-error', __('Describe the issue in 10 to 5,000 characters.', 'encypher-provenance'));
                return false;
            }
            const preview = this._supportPreview;
            const previewMatches = 'ready' === this._supportPreviewState
                && this.validSupportPreview(preview)
                && preview.selectedErrorRef === (this._supportSelectedRef || '');
            if (includeDiagnostics && ! previewMatches) {
                if ('error' !== this._supportPreviewState) {
                    this._supportPreviewState = 'stale';
                }
                this.renderSupportPreview();
                this.setSupportStatus('is-error', __('Review the diagnostics preview before sending, or clear Include redacted technical diagnostics.', 'encypher-provenance'));
                return false;
            }

            const fingerprint = await this.supportDraftFingerprint(request);
            let submission = this._supportSubmission;
            if (submission) {
                if (this.supportDraftExpired(submission)) {
                    this.renderExpiredSupportDraft(__('This support draft is older than 48 hours. Check dashboard support history before deliberately starting a new draft.', 'encypher-provenance'));
                    return false;
                }
                if (submission.fingerprint !== fingerprint) {
                    if (! this._supportConfirmNew) {
                        this.renderChangedUnconfirmedDraft();
                        return false;
                    }
                    submission = null;
                }
            }
            if (! submission) {
                // An unchanged retry may reuse its original preview past 48
                // hours; a new request may not.
                if (includeDiagnostics && this.supportPreviewExpired(preview)) {
                    this.renderSupportPreview();
                    this.setSupportStatus('is-error', __('The diagnostics preview is older than its 48-hour limit. Load a fresh preview before sending a new request.', 'encypher-provenance'));
                    return false;
                }
                let submissionId;
                try {
                    submissionId = this.supportUuid();
                } catch (error) {
                    this.setSupportStatus('is-error', error.message);
                    return false;
                }
                submission = this.freezeSupportSubmission({
                    submissionId,
                    createdAt: Date.now(),
                    fingerprint,
                    request,
                    preview: includeDiagnostics ? preview : null,
                });
                this._supportSubmission = submission;
            }
            // The reference is stored before the request leaves, so a reload
            // during an unanswered send retries under the same reference.
            this.persistSupportDraft();
            this.setSupportStatus('', __('Submitting support ticket...', 'encypher-provenance'));
            try {
                const response = await fetch(wpApiSettings.root + 'encypher-provenance/v1/support', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-WP-Nonce': wpApiSettings.nonce,
                    },
                    body: JSON.stringify(Object.assign({}, submission.request, { submission_id: submission.submissionId })),
                });
                let payload = {};
                try {
                    payload = await response.json();
                } catch (error) {
                    payload = {};
                }
                if (! response.ok || ! payload || true !== payload.ok || ! payload.ticket_id) {
                    const requestError = new Error((payload && (payload.message || payload.data?.message)) || __('The support ticket was not confirmed. Retry this unchanged draft within 48 hours or check dashboard support history before creating another.', 'encypher-provenance'));
                    requestError.code = String((payload && (payload.code || payload.data?.code)) || '');
                    requestError.fromServer = true;
                    throw requestError;
                }
                const ticket = ' ' + sprintf(/* translators: %s is the support request reference. */ __('Reference: %s.', 'encypher-provenance'), payload.ticket_id);
                const notificationStatus = String(payload.notification_status || 'unknown');
                const notificationMessages = {
                    sent: __('The ticket was saved and its email notification was sent.', 'encypher-provenance'),
                    pending: __('The ticket was saved. Email notification is pending.', 'encypher-provenance'),
                    failed: __('The ticket was saved, but email notification failed. Keep the ticket reference or email wp-support@encypher.com.', 'encypher-provenance'),
                    disabled: __('The ticket was saved. Email notification is disabled for this support route.', 'encypher-provenance'),
                    unknown: __('The ticket was saved. Email notification delivery is unknown.', 'encypher-provenance'),
                };
                const notificationMessage = notificationMessages[notificationStatus] || notificationMessages.unknown;
                let tone = '';
                if ('sent' === notificationStatus) {
                    tone = 'is-success';
                } else if (['failed', 'disabled', 'unknown'].includes(notificationStatus)) {
                    tone = 'is-error';
                }
                this.resetSupportForm();
                this.setSupportStatus(tone, notificationMessage + ticket);
                return true;
            } catch (error) {
                this.handleSupportSendError(error, submission);
                return false;
            }
        },

        handleSupportSendError(error, submission) {
            const code = String(error.code || '');
            if ('encypher_support_draft_expired' === code) {
                // The server's clock decides, so a browser clock running
                // behind cannot keep re-posting the expired reference.
                this._supportExpiredDraft = true;
                this._supportRestored = 'expired';
                this.persistSupportDraft();
                this.renderExpiredSupportDraft(error.message);
                return;
            }
            if ('encypher_support_preview_invalid' === code) {
                // WordPress refused the previewed snapshot. A fresh preview is
                // a changed draft, so sending it needs an explicit choice.
                this.invalidateSupportPreview();
                this._supportPreviewState = 'stale';
                this.renderSupportPreview();
                this.persistSupportDraft();
                this.setSupportStatus('is-error', error.message);
                return;
            }
            if ('encypher_support_replay_mismatch' === code) {
                this.setSupportStatus(
                    'is-error',
                    error.message,
                    this.supportActionButton('encypher-support-restore-unconfirmed', __('Restore the unconfirmed draft', 'encypher-provenance'))
                );
                return;
            }
            // A dropped connection says nothing about whether the ticket
            // exists, so it gets the unconfirmed wording, not the browser's.
            const explained = error.fromServer && error.message
                ? error.message
                : __('The support ticket was not confirmed. Retry this unchanged draft within 48 hours or check dashboard support history before creating another.', 'encypher-provenance');
            this.setSupportStatus('is-error', explained + ' ' + sprintf(/* translators: %s is the support request reference retained for retry. */ __('Reference kept for retry: %s.', 'encypher-provenance'), submission.submissionId));
        },

        async processQueue() {
            const $button = $('#encypher-process-queue-btn');
            const $status = $('#encypher-process-queue-status');
            $button.prop('disabled', true);
            $status.removeClass('is-error is-success').text(__('Processing queued work...', 'encypher-provenance'));
            try {
                const response = await fetch(wpApiSettings.root + 'encypher-provenance/v1/queue/run', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-WP-Nonce': wpApiSettings.nonce,
                    },
                    body: JSON.stringify({}),
                });
                const payload = await response.json();
                if (! response.ok || ! payload.ok) {
                    throw new Error(payload.message || payload.data?.message || __('Could not process the queue.', 'encypher-provenance'));
                }
                if (payload.signing_pass === 'paused' || payload.signing_pass === 'busy') {
                    $status.text(payload.signing_pass === 'paused'
                        ? __('Signing is paused. Resume signing in Settings before retrying.', 'encypher-provenance')
                        : __('Another signing pass is running. Try again after it finishes.', 'encypher-provenance'));
                    $button.prop('disabled', false);
                    return;
                }
                $status.addClass('is-success').text(__('Queue pass complete. Reloading...', 'encypher-provenance'));
                setTimeout(() => window.location.reload(), 1200);
            } catch (error) {
                $status.addClass('is-error').text(error.message);
                $button.prop('disabled', false);
            }
        },
    };

    $(document).ready(() => EncypherSettings.init());
})(jQuery);

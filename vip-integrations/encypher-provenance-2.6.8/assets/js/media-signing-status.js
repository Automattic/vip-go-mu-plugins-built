(function () {
    'use strict';

    var __ = wp.i18n.__;

    var POLL_INTERVAL_MS = 3000;
    var POLL_TIMEOUT_MS = 300000;
    var ACTIVE_STATES = ['queued', 'signing', 'retrying'];
    var records = {};
    var observer = null;

    var KNOWN_STATES = [
        'queued', 'signing', 'retrying', 'signed', 'source_verified',
        'source_untrusted', 'changed', 'delivery_pending', 'delivery_failed',
        'failed', 'expired', 'abandoned', 'source_unavailable', 'unavailable',
        'scanned_clean', 'unscanned'
    ];

    function rawState(response) {
        response = response || {};
        if (typeof response.state === 'string' && response.state) {
            return response.state;
        }
        if (typeof response.display_state === 'string' && response.display_state) {
            if (response.display_state === 'signed_by_you') return 'signed';
            if (response.display_state === 'source_c2pa') {
                var source = response.source && typeof response.source === 'object' ? response.source : {};
                if (source.valid === true) return 'source_verified';
                if (source.valid === false) return 'source_untrusted';
                return 'unavailable';
            }
            if (response.display_state === 'needs_attention') return 'failed';
            return response.display_state;
        }
        if (response.status === 'verified' || response.status === 'signed') return 'signed';
        if (response.status === 'needs_attention' || response.status === 'error' || response.error) return 'failed';
        return typeof response.status === 'string' && response.status ? response.status : 'unscanned';
    }

    function normalizedState(response) {
        var state = rawState(response);
        return KNOWN_STATES.indexOf(state) !== -1 ? state : 'unavailable';
    }

    function classify(response) {
        var state = normalizedState(response);
        if (state === 'signed') return 'signed_by_you';
        if (state === 'source_verified' || state === 'source_untrusted') return 'source_c2pa';
        if (state === 'failed' || state === 'expired' || state === 'abandoned') return 'needs_attention';
        return state;
    }

    function isActive(response) {
        var knownActive = ACTIVE_STATES.indexOf(normalizedState(response)) !== -1;
        if (response && typeof response.pollable === 'boolean') {
            return knownActive && response.pollable;
        }
        return knownActive;
    }

    function errorMessage(response) {
        if (!response || !response.error) return '';
        if (typeof response.error === 'string') return response.error;
        return typeof response.error.message === 'string' ? response.error.message : '';
    }

    function presentation(response) {
        var state = normalizedState(response);
        var result = {
            state: state,
            displayState: classify({ state: state }),
            active: isActive(response),
            className: 'none',
            label: __('File not checked yet', 'encypher-provenance'),
            tooltip: '',
            verdict: 'unavailable',
            trust: 'unknown',
            qualifier: '',
            iconKey: 'unknown'
        };
        if (ACTIVE_STATES.indexOf(state) !== -1) {
            result.className = state;
            result.label = __('Waiting for signing', 'encypher-provenance');
            result.verdict = 'checking';
            result.iconKey = 'loader';
        } else if (state === 'changed') {
            result.className = 'changed';
            result.label = __('File changed since its last check', 'encypher-provenance');
            result.tooltip = __('The current file no longer matches the recorded file identity.', 'encypher-provenance');
            result.verdict = 'changed';
            result.trust = 'untrusted';
            result.iconKey = 'error';
        } else if (state === 'delivery_pending') {
            result.className = 'delivery-pending';
            result.label = __('Signed file still being delivered', 'encypher-provenance');
            result.tooltip = __('This site has a signed file, but public delivery has not finished.', 'encypher-provenance');
            result.iconKey = 'pending';
        } else if (state === 'delivery_failed') {
            result.className = 'delivery-failed';
            result.label = __('Signed file could not be delivered', 'encypher-provenance');
            result.tooltip = errorMessage(response);
            result.iconKey = 'error';
        } else if (state === 'failed') {
            result.className = 'attention';
            result.label = __('File signing failed', 'encypher-provenance');
            result.tooltip = errorMessage(response);
            result.iconKey = 'error';
        } else if (state === 'expired' || state === 'abandoned') {
            result.className = 'attention';
            result.label = __('Signing did not finish', 'encypher-provenance');
            result.tooltip = errorMessage(response);
            result.iconKey = 'error';
        } else if (state === 'signed') {
            result.className = 'signed';
            result.label = __('Signed record available', 'encypher-provenance');
            result.tooltip = __('This site signed the file. This screen has not checked that signature.', 'encypher-provenance');
            result.verdict = 'signed_unchecked';
            result.qualifier = __('not checked here', 'encypher-provenance');
            result.iconKey = 'success';
        } else if (state === 'source_verified') {
            result.className = 'verified';
            result.label = __('Original file signed record verified', 'encypher-provenance');
            result.tooltip = __('The original file signature and asset binding verified. Its signer was not checked against a trust list.', 'encypher-provenance');
            result.verdict = 'valid_untrusted';
            result.qualifier = __('signer not checked', 'encypher-provenance');
            result.iconKey = 'success';
        } else if (state === 'source_untrusted') {
            result.className = 'detected';
            result.label = __('Original file could not be verified', 'encypher-provenance');
            result.tooltip = __('The original file carried a signed record, but its signature or asset binding could not be verified.', 'encypher-provenance');
            result.verdict = 'changed';
            result.trust = 'untrusted';
            result.qualifier = __('not verified', 'encypher-provenance');
            result.iconKey = 'error';
        } else if (state === 'source_unavailable' || state === 'unavailable') {
            result.className = 'unavailable';
            result.label = __('File check unavailable', 'encypher-provenance');
            result.tooltip = __('WordPress could not check the original file.', 'encypher-provenance');
        } else if (state === 'scanned_clean') {
            result.className = 'clean';
            result.label = __('No existing signed record found', 'encypher-provenance');
            result.verdict = 'not_present';
        }
        return result;
    }

    function stateIconUrl(view) {
        var config = window.EncypherMediaSigningConfig || {};
        if (view.iconKey === 'loader') return config.loaderUrl || '';
        return (config.stateMarkUrls || {})[view.iconKey] || '';
    }

    function updateStateIcon(node, view) {
        var icon = typeof node.querySelector === 'function'
            ? node.querySelector('[data-encypher-state-icon]')
            : null;
        if (!icon || typeof icon.setAttribute !== 'function') return;
        var url = stateIconUrl(view);
        if (!url) {
            icon.removeAttribute('src');
            icon.hidden = true;
            return;
        }
        icon.setAttribute('src', url);
        icon.hidden = false;
    }

    function setHidden(element, hidden) {
        if (!element) return;
        element.hidden = hidden;
        if (hidden && typeof element.setAttribute === 'function') {
            element.setAttribute('hidden', 'hidden');
        } else if (!hidden && typeof element.removeAttribute === 'function') {
            element.removeAttribute('hidden');
        }
    }

    function render(node, response) {
        if (!node || typeof node.setAttribute !== 'function') return classify(response);
        var view = presentation(response);
        node.setAttribute('data-state', view.state);
        node.setAttribute('data-status', view.displayState);
        node.setAttribute('data-active', view.active ? '1' : '0');
        node.setAttribute('data-encypher-verdict', view.verdict);
        node.setAttribute('data-encypher-media-trust', view.trust);

        var badge = typeof node.querySelector === 'function'
            ? node.querySelector('.encypher-c2pa-source')
            : null;
        if (badge && typeof badge.setAttribute === 'function') {
            badge.setAttribute('class', 'encypher-c2pa-source encypher-c2pa-source--' + view.className);
            if (view.tooltip) {
                badge.setAttribute('title', view.tooltip);
            } else {
                badge.removeAttribute('title');
            }
        }
        var label = typeof node.querySelector === 'function'
            ? node.querySelector('[data-encypher-media-status-label]')
            : null;
        (label || node).textContent = view.label;

        var qualifier = typeof node.querySelector === 'function'
            ? node.querySelector('[data-encypher-media-trust-label]')
            : null;
        if (qualifier && typeof qualifier.setAttribute === 'function') {
            qualifier.setAttribute('class', 'encypher-c2pa-source__trust encypher-c2pa-source__trust--' + view.trust);
            qualifier.setAttribute('data-encypher-media-trust', view.trust);
            qualifier.textContent = view.qualifier ? '(' + view.qualifier + ')' : '';
            setHidden(qualifier, !view.qualifier);
        }

        var refreshButton = typeof node.querySelector === 'function'
            ? node.querySelector('[data-encypher-status-refresh]')
            : null;
        var canRefresh = response
            && response.next_action
            && response.next_action.code === 'refresh_status';
        setHidden(refreshButton, !canRefresh);
        var historyNotice = typeof node.querySelector === 'function'
            ? node.querySelector('[data-encypher-status-history-notice]')
            : null;
        setHidden(historyNotice, !canRefresh);
        updateStateIcon(node, view);
        return view.displayState;
    }

    function attachmentId(node) {
        var value = node && typeof node.getAttribute === 'function'
            ? node.getAttribute('data-attachment-id') || ''
            : '';
        return /^\d+$/.test(value) && Number(value) > 0 ? value : '';
    }

    function clearTimer(record) {
        if (record && record.timer !== null) window.clearInterval(record.timer);
        if (record) record.timer = null;
    }

    function disposeRecord(record) {
        if (!record) return;
        clearTimer(record);
        record.inFlight = false;
        if (records[record.id] === record) delete records[record.id];
    }

    function stopRecord(record) {
        if (!record) return;
        record.nodes = [];
        record.subscribers = [];
        disposeRecord(record);
    }

    function liveNodes(record) {
        record.nodes = record.nodes.filter(function (candidate) {
            return typeof candidate.isConnected !== 'boolean' || candidate.isConnected;
        });
        return record.nodes;
    }

    function hasConsumers(record) {
        return liveNodes(record).length > 0 || record.subscribers.length > 0;
    }

    function stop(node) {
        if (!node) {
            Object.keys(records).forEach(function (id) { stopRecord(records[id]); });
            return;
        }
        var id = attachmentId(node);
        var record = id ? records[id] : null;
        if (!record) return;
        record.nodes = record.nodes.filter(function (candidate) { return candidate !== node; });
        if (!hasConsumers(record)) disposeRecord(record);
    }

    function statusPath(id) {
        return 'encypher-provenance/v1/media-status?attachment_id=' + encodeURIComponent(id);
    }

    function createRecord(id) {
        return {
            id: id,
            nodes: [],
            subscribers: [],
            startedAt: Date.now(),
            timer: null,
            inFlight: false,
            promise: null,
            lastStatus: null
        };
    }

    function notify(record, response) {
        record.subscribers.slice().forEach(function (subscriber) {
            try {
                subscriber(response);
            } catch (error) {
                window.setTimeout(function () { throw error; }, 0);
            }
        });
    }

    function settle(record, response) {
        record.inFlight = false;
        record.promise = null;
        liveNodes(record).forEach(function (candidate) { render(candidate, response); });
        notify(record, response);

        var wasActive = isActive(record.lastStatus);
        var active = isActive(response);
        record.lastStatus = response;
        if (active) {
            if (!wasActive) record.startedAt = Date.now();
            if (record.timer === null && records[record.id] === record) {
                record.timer = window.setInterval(function () { return check(record); }, POLL_INTERVAL_MS);
            }
        } else {
            clearTimer(record);
            if (!record.subscribers.length && liveNodes(record).length === 0) disposeRecord(record);
        }
        return normalizedState(response);
    }

    function unavailableStatus(code, message) {
        return {
            state: 'unavailable',
            display_state: 'unavailable',
            status: 'unavailable',
            active: false,
            pollable: false,
            eligible: false,
            error: { code: code, message: message },
            next_action: {
                code: 'refresh_status',
                label: __('Refresh status.', 'encypher-provenance')
            }
        };
    }

    function fail(record) {
        return settle(record, unavailableStatus(
            'status_request_failed',
            __('Could not check media signing status.', 'encypher-provenance')
        ));
    }

    function check(record) {
        if (!record || records[record.id] !== record || !hasConsumers(record)) return null;
        if (isActive(record.lastStatus) && Date.now() - record.startedAt >= POLL_TIMEOUT_MS) {
            settle(record, unavailableStatus(
                'status_poll_timeout',
                __('Media signing status could not be confirmed within five minutes.', 'encypher-provenance')
            ));
            return null;
        }
        if (record.inFlight) return record.promise;
        record.inFlight = true;
        record.promise = wp.apiFetch({ path: statusPath(record.id), method: 'GET' }).then(
            function (response) { return settle(record, response); },
            function () { return fail(record); }
        );
        return record.promise;
    }

    function start(node) {
        if (!node || !window.wp || !wp.apiFetch) return null;
        var id = attachmentId(node);
        if (!id) return null;

        var record = records[id] || createRecord(id);
        if (!records[id]) records[id] = record;
        if (record.nodes.indexOf(node) === -1) record.nodes.push(node);
        return check(record) || record;
    }

    function subscribe(attachmentIdValue, initialStatus, callback) {
        var id = String(attachmentIdValue || '');
        if (!/^\d+$/.test(id) || Number(id) <= 0 || typeof callback !== 'function' || !window.wp || !wp.apiFetch) {
            return function () {};
        }

        var record = records[id] || createRecord(id);
        if (!records[id]) records[id] = record;
        record.subscribers.push(callback);
        var seedStatus = record.lastStatus && typeof record.lastStatus === 'object'
            ? record.lastStatus
            : initialStatus;
        if (!record.lastStatus && initialStatus && typeof initialStatus === 'object') {
            record.lastStatus = initialStatus;
        }
        if (seedStatus && typeof seedStatus === 'object') callback(seedStatus);
        check(record);

        var subscribed = true;
        return function () {
            if (!subscribed) return;
            subscribed = false;
            record.subscribers = record.subscribers.filter(function (subscriber) {
                return subscriber !== callback;
            });
            if (!hasConsumers(record)) disposeRecord(record);
        };
    }

    function refresh(attachmentIdValue) {
        var id = String(attachmentIdValue || '');
        var record = /^\d+$/.test(id) ? records[id] : null;
        return record ? check(record) : null;
    }

    function refreshFromButton(button, statusNode) {
        if (!button || !statusNode) {
            return Promise.reject(new Error(__('Media status refresh is unavailable.', 'encypher-provenance')));
        }
        button.disabled = true;
        button.setAttribute('aria-disabled', 'true');
        button.setAttribute('aria-busy', 'true');
        button.textContent = __('Refreshing status...', 'encypher-provenance');
        var result = start(statusNode);
        var promise = result && typeof result.then === 'function'
            ? result
            : Promise.reject(new Error(__('Media status refresh is unavailable.', 'encypher-provenance')));
        return promise.then(function (response) {
            button.disabled = false;
            button.removeAttribute('aria-disabled');
            button.removeAttribute('aria-busy');
            button.textContent = __('Refresh status', 'encypher-provenance');
            return response;
        }, function (error) {
            button.disabled = false;
            button.removeAttribute('aria-disabled');
            button.removeAttribute('aria-busy');
            button.textContent = __('Refresh status', 'encypher-provenance');
            throw error;
        });
    }

    function retryPurge(button, statusNode) {
        if (!button || !window.wp || !wp.apiFetch) {
            return Promise.reject(new Error(__('Public delivery retry is unavailable.', 'encypher-provenance')));
        }
        var id = attachmentId(button);
        if (!id) return Promise.reject(new Error(__('Attachment ID is missing.', 'encypher-provenance')));

        button.disabled = true;
        button.setAttribute('aria-disabled', 'true');
        button.setAttribute('aria-busy', 'true');
        button.textContent = __('Retrying public delivery...', 'encypher-provenance');

        return wp.apiFetch({
            path: 'encypher-provenance/v1/media-purge',
            method: 'POST',
            data: { attachment_id: Number(id) }
        }).then(function (response) {
            var state = rawState(response);
            if (statusNode) render(statusNode, response);
            if (state !== 'signed') throw new Error(errorMessage(response) || __('Public delivery is not ready.', 'encypher-provenance'));
            button.removeAttribute('aria-busy');
            button.textContent = __('Public delivery restored', 'encypher-provenance');
            return response;
        }).catch(function (error) {
            button.disabled = false;
            button.removeAttribute('aria-disabled');
            button.removeAttribute('aria-busy');
            button.textContent = __('Retry public delivery', 'encypher-provenance');
            throw error;
        });
    }

    function matchingNodes(root, selector) {
        var nodes = root && typeof root.querySelectorAll === 'function'
            ? Array.prototype.slice.call(root.querySelectorAll(selector))
            : [];
        if (root && typeof root.matches === 'function' && root.matches(selector)) nodes.unshift(root);
        return nodes;
    }

    function bind(root) {
        if (!root) return;
        var nodes = matchingNodes(root, '[data-encypher-media-status][data-attachment-id]');
        for (var index = 0; index < nodes.length; index += 1) {
            var state = nodes[index].getAttribute('data-state') || nodes[index].getAttribute('data-status') || '';
            if (nodes[index].getAttribute('data-active') === '1' || ACTIVE_STATES.indexOf(state) !== -1) {
                start(nodes[index]);
            }
        }
        var retryNodes = matchingNodes(root, '[data-encypher-purge-retry][data-attachment-id]');
        for (var retryIndex = 0; retryIndex < retryNodes.length; retryIndex += 1) {
            if (retryNodes[retryIndex].getAttribute('data-encypher-retry-bound') === '1') continue;
            retryNodes[retryIndex].setAttribute('data-encypher-retry-bound', '1');
            retryNodes[retryIndex].addEventListener('click', function (event) {
                event.preventDefault();
                var id = attachmentId(this);
                var selector = '[data-encypher-media-status][data-attachment-id="' + id + '"]';
                var statusNode = id && typeof document.querySelector === 'function' ? document.querySelector(selector) : null;
                retryPurge(this, statusNode).catch(function () {});
            });
        }
        var refreshNodes = matchingNodes(root, '[data-encypher-status-refresh][data-attachment-id]');
        for (var refreshIndex = 0; refreshIndex < refreshNodes.length; refreshIndex += 1) {
            if (refreshNodes[refreshIndex].getAttribute('data-encypher-refresh-bound') === '1') continue;
            refreshNodes[refreshIndex].setAttribute('data-encypher-refresh-bound', '1');
            refreshNodes[refreshIndex].addEventListener('click', function (event) {
                event.preventDefault();
                var id = attachmentId(this);
                var selector = '[data-encypher-media-status][data-attachment-id="' + id + '"]';
                var statusNode = id && typeof document.querySelector === 'function' ? document.querySelector(selector) : null;
                refreshFromButton(this, statusNode).catch(function () {});
            });
        }
    }
    function init() {
        bind(document);
        if (typeof MutationObserver === 'function' && document.body) {
            observer = new MutationObserver(function (mutations) {
                mutations.forEach(function (mutation) {
                    Array.prototype.forEach.call(mutation.addedNodes || [], function (node) {
                        if (node && node.nodeType === 1) bind(node);
                    });
                });
            });
            observer.observe(document.body, { childList: true, subtree: true });
        }
    }

    function teardown() {
        stop();
        if (observer) observer.disconnect();
        observer = null;
    }

    window.EncypherMediaSigningStatus = {
        POLL_INTERVAL_MS: POLL_INTERVAL_MS,
        POLL_TIMEOUT_MS: POLL_TIMEOUT_MS,
        classify: classify,
        isActive: isActive,
        render: render,
        start: start,
        stop: stop,
        subscribe: subscribe,
        refresh: refresh,
        refreshFromButton: refreshFromButton,
        retryPurge: retryPurge,
        bind: bind,
        teardown: teardown
    };

    window.addEventListener && window.addEventListener('pagehide', teardown);
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

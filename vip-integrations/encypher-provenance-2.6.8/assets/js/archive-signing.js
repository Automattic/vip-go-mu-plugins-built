/**
 * Archive signing progress refresh.
 *
 * One request at a time, and none at all once the run stops. A screen left
 * open overnight must not become a slow poll against its own site.
 */
(function () {
    'use strict';

    var section = document.getElementById('encypher-archive-progress');
    if (!section || typeof window.wpApiSettings === 'undefined') {
        return;
    }

    var LIVE_STATES = ['running', 'waiting_allowance'];
    var INTERVAL = 10000;
    var inFlight = false;
    var timer = null;

    function field(name) {
        return section.querySelector('[data-encypher-archive-field="' + name + '"]');
    }

    function writeCount(name, value) {
        var node = field(name);
        if (node && typeof value === 'number') {
            node.textContent = String(value);
        }
    }

    function stop() {
        if (timer) {
            window.clearTimeout(timer);
            timer = null;
        }
    }

    function schedule() {
        stop();
        timer = window.setTimeout(poll, INTERVAL);
    }

    function poll() {
        if (inFlight) {
            return;
        }
        inFlight = true;
        window
            .fetch(window.wpApiSettings.root + 'encypher-provenance/v1/archive/progress', {
                credentials: 'same-origin',
                headers: { 'X-WP-Nonce': window.wpApiSettings.nonce }
            })
            .then(function (response) {
                return response.ok ? response.json() : null;
            })
            .then(function (data) {
                inFlight = false;
                if (!data) {
                    schedule();
                    return;
                }
                writeCount('signed', data.signed);
                writeCount('waiting', data.waiting);
                writeCount('remaining', data.remaining);
                writeCount('failed', data.failed);
                if (data.state !== section.getAttribute('data-encypher-archive-state')) {
                    // The run changed state. Reload so the controls, the
                    // allowance message and the history all match it.
                    window.location.reload();
                    return;
                }
                if (LIVE_STATES.indexOf(data.state) === -1) {
                    stop();
                    return;
                }
                schedule();
            })
            .catch(function () {
                inFlight = false;
                schedule();
            });
    }

    if (LIVE_STATES.indexOf(section.getAttribute('data-encypher-archive-state')) !== -1) {
        schedule();
    }
})();

/**
 * Per-asset rights display for Media Library attachment details.
 *
 * The server-rendered field is the entitlement boundary. This client only
 * presents the server catalog, preserves saved ids through outages, and labels
 * previews separately from immutable rights evidence applied at signing.
 */
(function () {
    'use strict';

    var __ = wp.i18n.__;
    var sprintf = wp.i18n.sprintf;

    var observer = null;

    function populateSelect(select, templates, currentValue) {
        if (!select) return;
        var value = currentValue !== undefined ? currentValue : select.value;
        var options = [{ value: '', label: __('Use organization default', 'encypher-provenance'), disabled: false }];
        var seen = {};
        (Array.isArray(templates) ? templates : []).forEach(function (template) {
            if (!template || !template.id || seen[template.id]) return;
            seen[template.id] = true;
            options.push({
                value: template.id,
                label: template.label || template.id,
                disabled: false
            });
        });
        if (value && !seen[value]) {
            options.push({
                value: value,
                label: value === 'custom'
                    ? __('Saved custom terms (read-only)', 'encypher-provenance')
                    : sprintf(__('%s (saved, read-only)', 'encypher-provenance'), value),
                disabled: true
            });
        }

        select.innerHTML = '';
        options.forEach(function (option) {
            var element = document.createElement('option');
            element.value = option.value;
            element.textContent = option.label;
            element.disabled = option.disabled;
            element.selected = option.value === value;
            select.appendChild(element);
        });
        select.value = value;
    }

    function appendRows(parent, rows) {
        if (!Array.isArray(rows) || !rows.length) return;
        var list = document.createElement('dl');
        list.className = 'encypher-rights-preview';
        rows.forEach(function (row) {
            if (!row || typeof row.label !== 'string' || typeof row.value !== 'string') return;
            var item = document.createElement('div');
            var term = document.createElement('dt');
            var value = document.createElement('dd');
            term.textContent = row.label + ':';
            value.textContent = row.value;
            item.appendChild(term);
            item.appendChild(value);
            list.appendChild(item);
        });
        parent.appendChild(list);
    }

    function renderCatalogDetails(container, state, templateId, refresh) {
        var details = container.querySelector('[data-encypher-catalog-preview]');
        if (!details) {
            details = document.createElement('div');
            details.className = 'encypher-attachment-rights__catalog-details';
            details.setAttribute('data-encypher-catalog-preview', '1');
            container.appendChild(details);
        } else {
            details.innerHTML = '';
        }

        state = state || {};
        var catalog = window.EncypherLicenseCatalog;
        if (state.available === false) {
            var unavailable = document.createElement('p');
            unavailable.className = 'description encypher-rights-catalog-status encypher-rights-catalog-status--unavailable';
            unavailable.textContent = __('Permission details are unknown while license templates are unavailable. The saved selection remains in effect.', 'encypher-provenance');
            details.appendChild(unavailable);
        } else {
            if (state.stale === true) {
                var stale = document.createElement('p');
                stale.className = 'description encypher-rights-catalog-status encypher-rights-catalog-status--stale';
                stale.textContent = __('Showing last known license templates. Signing resolves the latest authorized terms.', 'encypher-provenance');
                details.appendChild(stale);
            }
            var rows = templateId && catalog && typeof catalog.previewRows === 'function'
                ? catalog.previewRows(templateId)
                : [];
            if (!templateId && catalog && typeof catalog.organizationDefaultRows === 'function') {
                rows = catalog.organizationDefaultRows(state.organizationDefaults);
                if (!rows.length) {
                    var defaultsUnknown = document.createElement('p');
                    defaultsUnknown.className = 'description encypher-rights-catalog-status encypher-rights-catalog-status--unavailable';
                    defaultsUnknown.textContent = __('Organization default details are unavailable. Encypher will resolve the authorized default at signing.', 'encypher-provenance');
                    details.appendChild(defaultsUnknown);
                }
            }
            appendRows(details, rows);
        }

        var disclosure = document.createElement('p');
        disclosure.className = 'description';
        disclosure.textContent = __('Preview only. The signed asset records the latest terms Encypher applied at signing.', 'encypher-provenance');
        details.appendChild(disclosure);

        if (typeof refresh === 'function') {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'button-link encypher-refresh-license-catalog';
            button.textContent = state.available === false
                ? __('Retry license templates', 'encypher-provenance')
                : __('Refresh license templates', 'encypher-provenance');
            button.onclick = refresh;
            details.appendChild(button);
        }
    }

    function enhanceSigned(container, state) {
        var summary = container.querySelector('[data-encypher-signed-rights-summary]');
        if (!summary) return false;
        var templateId = container.getAttribute('data-encypher-signed-template') || '';
        var templates = state && Array.isArray(state.templates) ? state.templates : [];
        for (var index = 0; index < templates.length; index += 1) {
            if (templates[index] && templates[index].id === templateId) {
                summary.textContent = templates[index].label || templateId;
                break;
            }
        }
        return true;
    }

    function enhance(container, state) {
        if (!container) return;
        if (enhanceSigned(container, state)) return;
        var select = container.querySelector('.encypher-attachment-rights__template');
        if (!select) return;

        state = state || { available: false, stale: false, templates: [] };
        var selected = select.value;
        populateSelect(select, state.templates, selected);
        var currentState = state;

        function apply(next) {
            currentState = next || currentState;
            populateSelect(select, currentState.templates, select.value);
            renderCatalogDetails(container, currentState, select.value, refresh);
        }

        function refresh() {
            var catalog = window.EncypherLicenseCatalog;
            if (!catalog || typeof catalog.load !== 'function') return Promise.resolve(currentState);
            var catalogLoad = catalog.load(true);
            var defaultsLoad = typeof catalog.loadOrganizationDefaults === 'function'
                ? catalog.loadOrganizationDefaults(true)
                : Promise.resolve(null);
            return Promise.all([catalogLoad, defaultsLoad]).then(function (results) {
                var next = Object.assign({}, results[0] || {}, { organizationDefaults: results[1] });
                apply(next);
                return next;
            });
        }

        renderCatalogDetails(container, currentState, select.value, refresh);
        if (!select.__encypherMediaRightsBound && typeof select.addEventListener === 'function') {
            select.__encypherMediaRightsBound = true;
            select.addEventListener('change', function () {
                renderCatalogDetails(container, currentState, select.value, refresh);
            });
        }
    }

    function usageContextLabel(context) {
        if (context === 'featured_image') {
            return __('Featured image', 'encypher-provenance');
        }
        if (context === 'post_content') {
            return __('Stored post content', 'encypher-provenance');
        }
        return '';
    }

    function renderUsageResult(container, result) {
        var target = container && container.querySelector('[data-encypher-media-usage-result]');
        if (!target) return;
        target.innerHTML = '';
        target.hidden = false;

        if (!result || result.available !== true) {
            var unknown = document.createElement('p');
            unknown.className = 'notice notice-warning inline';
            unknown.textContent = __('Local usage is unknown because the inspection could not be completed.', 'encypher-provenance');
            target.appendChild(unknown);
            return;
        }

        var items = Array.isArray(result.items) ? result.items : [];
        if (!items.length) {
            var empty = document.createElement('p');
            empty.textContent = __('No accessible references were found in the inspected recent posts, known attachment parent, or their featured images.', 'encypher-provenance');
            target.appendChild(empty);
        } else {
            var list = document.createElement('ul');
            list.className = 'encypher-media-usage__list';
            items.forEach(function (item) {
                if (!item || typeof item.url !== 'string' || typeof item.title !== 'string') return;
                var row = document.createElement('li');
                var link = document.createElement('a');
                link.href = item.url;
                link.textContent = item.link_kind === 'edit'
                    ? sprintf(/* translators: %s is the item display name. */ __('Edit %s', 'encypher-provenance'), item.title)
                    : sprintf(/* translators: %s is the item display name. */ __('View %s', 'encypher-provenance'), item.title);
                row.appendChild(link);

                var details = [];
                if (typeof item.type_label === 'string' && item.type_label) {
                    details.push(item.type_label);
                }
                (Array.isArray(item.contexts) ? item.contexts : []).forEach(function (context) {
                    var label = usageContextLabel(context);
                    if (label) details.push(label);
                });
                if (details.length) {
                    var scope = document.createElement('span');
                    scope.className = 'description';
                    scope.textContent = ' - ' + details.join(', ');
                    row.appendChild(scope);
                }
                list.appendChild(row);
            });
            target.appendChild(list);
        }

        if (result.limit_reached === true) {
            var bounded = document.createElement('p');
            bounded.className = 'description';
            bounded.textContent = __('The local inspection limit was reached. More accessible references may exist.', 'encypher-provenance');
            target.appendChild(bounded);
        }

        var partial = document.createElement('p');
        partial.className = 'description';
        partial.textContent = __('Coverage is partial. Older posts, dynamic output, reusable content, and off-site use are not inspected.', 'encypher-provenance');
        target.appendChild(partial);
    }

    function loadUsage(container) {
        var button = container && container.querySelector('[data-encypher-media-usage-button]');
        var target = container && container.querySelector('[data-encypher-media-usage-result]');
        var config = window.EncypherMediaUsageConfig || {};
        var attachmentId = container ? container.getAttribute('data-attachment-id') : '';
        if (!button || !target || !attachmentId || !config.ajaxUrl || !config.nonce || typeof window.fetch !== 'function') {
            renderUsageResult(container, null);
            if (button) button.textContent = __('Retry local usage', 'encypher-provenance');
            return Promise.resolve(null);
        }

        var requestToken = (container.__encypherUsageRequestToken || 0) + 1;
        container.__encypherUsageRequestToken = requestToken;

        function isCurrent() {
            return container.__encypherUsageRequestToken === requestToken
                && container.getAttribute('data-attachment-id') === attachmentId;
        }

        button.disabled = true;
        target.hidden = false;
        target.textContent = __('Checking local usage...', 'encypher-provenance');
        var body = [
            'action=' + encodeURIComponent('encypher_media_usage'),
            'nonce=' + encodeURIComponent(config.nonce),
            'attachment_id=' + encodeURIComponent(attachmentId)
        ].join('&');

        return window.fetch(config.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body
        }).then(function (response) {
            if (!isCurrent()) return null;
            if (!response || !response.ok) throw new Error('request_failed');
            return response.json();
        }).then(function (payload) {
            if (!isCurrent()) return null;
            if (!payload) return null;
            if (payload.success !== true || !payload.data) throw new Error('invalid_response');
            renderUsageResult(container, payload.data);
            button.textContent = __('Refresh local usage', 'encypher-provenance');
            return payload.data;
        }).catch(function () {
            if (isCurrent()) {
                renderUsageResult(container, null);
                button.textContent = __('Retry local usage', 'encypher-provenance');
            }
            return null;
        }).then(function (result) {
            if (container.__encypherUsageRequestToken !== requestToken) return result;
            button.disabled = false;
            if (container.getAttribute('data-attachment-id') !== attachmentId) {
                target.innerHTML = '';
                target.textContent = '';
                target.hidden = true;
                button.textContent = __('Inspect local usage', 'encypher-provenance');
            }
            return result;
        });
    }

    function enhanceUsage(container) {
        if (!container) return;
        var button = container.querySelector('[data-encypher-media-usage-button]');
        if (!button || button.__encypherMediaUsageBound || typeof button.addEventListener !== 'function') return;
        button.__encypherMediaUsageBound = true;
        button.addEventListener('click', function () {
            return loadUsage(container);
        });
    }

    function enhanceAll(state, root) {
        root = root || document;
        if (!root || typeof root.querySelectorAll !== 'function') return;
        var rightsContainers = Array.prototype.slice.call(root.querySelectorAll('[data-encypher-attachment-rights]'));
        if (
            typeof root.matches === 'function'
            && root.matches('[data-encypher-attachment-rights]')
        ) {
            rightsContainers.unshift(root);
        }
        rightsContainers.forEach(function (container) { enhance(container, state); });

        var usageContainers = Array.prototype.slice.call(root.querySelectorAll('[data-encypher-media-usage]'));
        if (
            typeof root.matches === 'function'
            && root.matches('[data-encypher-media-usage]')
        ) {
            usageContainers.unshift(root);
        }
        usageContainers.forEach(enhanceUsage);
    }

    function currentState(catalog) {
        var state = catalog && typeof catalog.state === 'function' ? catalog.state() : null;
        var defaults = catalog && typeof catalog.organizationDefaultsState === 'function'
            ? catalog.organizationDefaultsState()
            : null;
        return Object.assign(
            { available: false, stale: false, templates: [] },
            state || {},
            { organizationDefaults: defaults }
        );
    }

    function boot() {
        var catalog = window.EncypherLicenseCatalog;
        var apply = function (state) { enhanceAll(state || currentState(catalog)); };
        if (catalog && typeof catalog.load === 'function') {
            var catalogLoad = catalog.load();
            var defaultsLoad = typeof catalog.loadOrganizationDefaults === 'function'
                ? catalog.loadOrganizationDefaults()
                : Promise.resolve(null);
            Promise.all([catalogLoad, defaultsLoad]).then(function (results) {
                apply(Object.assign({}, results[0] || {}, { organizationDefaults: results[1] }));
            }).catch(function () {
                apply(currentState(catalog));
            });
        } else {
            apply(currentState(catalog));
        }

        if (typeof MutationObserver === 'function' && document.body) {
            observer = new MutationObserver(function (mutations) {
                mutations.forEach(function (mutation) {
                    Array.prototype.forEach.call(mutation.addedNodes || [], function (node) {
                        if (node && node.nodeType === 1) enhanceAll(currentState(catalog), node);
                    });
                });
            });
            observer.observe(document.body, { childList: true, subtree: true });
        }
    }

    function teardown() {
        if (observer) observer.disconnect();
        observer = null;
    }

    window.EncypherMediaRights = {
        populateSelect: populateSelect,
        renderCatalogDetails: renderCatalogDetails,
        enhanceSigned: enhanceSigned,
        enhance: enhance,
        enhanceAll: enhanceAll,
        teardown: teardown,
        renderUsageResult: renderUsageResult,
        loadUsage: loadUsage,
        enhanceUsage: enhanceUsage
    };

    window.addEventListener && window.addEventListener('pagehide', teardown);
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();

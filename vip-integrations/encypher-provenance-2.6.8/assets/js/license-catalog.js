/**
 * Encypher License Catalog (thin client)
 *
 * The server is the rights authority. Normal loads share one request; explicit
 * refreshes supersede older requests. A transient failure keeps only the last
 * good catalog for this page and marks it stale. Saved template ids remain
 * selectable even when the catalog or entitlement projection is unavailable.
 * Unset content inherits the authoritative organization default at sign time.
 *
 * Local freeform authoring is intentionally not offered. A legacy `custom`
 * selection is included only when it is already saved, so opening an older
 * document cannot silently discard its existing terms.
 */
(function () {
    'use strict';

    var __ = wp.i18n.__;
    var sprintf = wp.i18n.sprintf;

    var CACHE = { promise: null, data: null, requestId: 0 };
    var DEFAULTS = { promise: null, data: null, requestId: 0 };

    function unavailableCatalog() {
        return { templates: [], available: false, stale: false, etag: '' };
    }

    function normalizeCatalog(resp) {
        var available = !!(resp && resp.available);
        return {
            templates: available && Array.isArray(resp.templates) ? resp.templates : [],
            available: available,
            stale: available && !!resp.stale,
            etag: resp && typeof resp.etag === 'string' ? resp.etag : '',
        };
    }

    function transient(error) {
        var data = error && error.data && typeof error.data === 'object' ? error.data : {};
        var raw = error && error.status !== undefined ? error.status : data.status;
        if (raw === undefined || raw === null || raw === '') {
            return true;
        }
        var status = Number(raw);
        return status === 429 || status >= 500;
    }

    function currentOutcome(cache, fallback) {
        return cache.promise || cache.data || fallback;
    }

    function load(refresh) {
        var force = refresh === true;
        if (!force && CACHE.promise) {
            return CACHE.promise;
        }
        var previous = CACHE.data;
        var requestId = ++CACHE.requestId;
        var request = wp.apiFetch({
            path: '/encypher-provenance/v1/license-catalog' + (force ? '?refresh=1' : '')
        }).then(function (resp) {
            var next = normalizeCatalog(resp);
            if (requestId !== CACHE.requestId) {
                return currentOutcome(CACHE, next);
            }
            CACHE.data = next;
            if (!next.available) {
                CACHE.promise = null;
            }
            return next;
        }).catch(function (error) {
            if (requestId !== CACHE.requestId) {
                return currentOutcome(CACHE, CACHE.data || unavailableCatalog());
            }
            var keep = transient(error)
                && previous
                && previous.available === true
                && Array.isArray(previous.templates);
            CACHE.data = keep
                ? Object.assign({}, previous, { available: true, stale: true })
                : unavailableCatalog();
            CACHE.promise = null;
            return CACHE.data;
        });
        CACHE.promise = request;
        return request;
    }

    function unavailableDefaults(resp) {
        return {
            available: false,
            permissions: {},
            profile_version: null,
            organization_name: resp && typeof resp.organization_name === 'string'
                ? resp.organization_name
                : '',
        };
    }

    function normalizeDefaults(resp) {
        var permissions = resp && resp.permissions && typeof resp.permissions === 'object'
            ? resp.permissions
            : {};
        var keys = ['ai_training', 'ai_inference', 'data_mining'];
        var decisions = ['permitted', 'prohibited', 'license_required'];
        if (!resp
            || resp.available !== true
            || resp.source !== 'authoritative_default_profile'
            || resp.stale !== false
            || !Number.isInteger(resp.profile_version)
            || resp.profile_version < 1
            || typeof resp.organization_name !== 'string'
            || !resp.organization_name.trim()
            || typeof resp.profile_id !== 'string'
            || !resp.profile_id
            || typeof resp.profile_version_id !== 'string'
            || !resp.profile_version_id
            || Object.keys(permissions).length !== keys.length
            || !keys.every(function (key) {
                return decisions.indexOf(permissions[key]) !== -1;
            })) {
            return unavailableDefaults(resp);
        }
        return {
            available: true,
            permissions: {
                ai_training: permissions.ai_training,
                ai_inference: permissions.ai_inference,
                data_mining: permissions.data_mining,
            },
            profile_version: resp.profile_version,
            organization_name: resp.organization_name.trim(),
            source: resp.source,
            stale: false,
            profile_id: resp.profile_id,
            profile_version_id: resp.profile_version_id,
        };
    }

    function loadOrganizationDefaults(refresh) {
        var force = refresh === true;
        if (!force && DEFAULTS.promise) {
            return DEFAULTS.promise;
        }
        var requestId = ++DEFAULTS.requestId;
        var request = wp.apiFetch({ path: '/encypher-provenance/v1/org-rights' })
            .then(function (resp) {
                var next = normalizeDefaults(resp);
                if (requestId !== DEFAULTS.requestId) {
                    return currentOutcome(DEFAULTS, next);
                }
                DEFAULTS.data = next;
                if (!next.available) {
                    DEFAULTS.promise = null;
                }
                return next;
            })
            .catch(function () {
                if (requestId !== DEFAULTS.requestId) {
                    return currentOutcome(DEFAULTS, DEFAULTS.data || unavailableDefaults());
                }
                DEFAULTS.data = unavailableDefaults(DEFAULTS.data);
                DEFAULTS.promise = null;
                return DEFAULTS.data;
            });
        DEFAULTS.promise = request;
        return request;
    }

    function state() {
        return CACHE.data;
    }

    function organizationDefaultsState() {
        return DEFAULTS.data;
    }

    function getEntry(id) {
        if (!CACHE.data || !id) {
            return null;
        }
        for (var i = 0; i < CACHE.data.templates.length; i++) {
            if (CACHE.data.templates[i].id === id) {
                return CACHE.data.templates[i];
            }
        }
        return null;
    }

    function decision(value) {
        if (value === true || value === 'permitted') return __('Allowed', 'encypher-provenance');
        if (value === false || value === 'prohibited') return __('Not allowed', 'encypher-provenance');
        if (value === 'license_required') return __('License required', 'encypher-provenance');
        return __('Not specified', 'encypher-provenance');
    }

    function organizationDefaultRows(value) {
        if (!value || value.available !== true) return [];
        return [
            { label: __('Organization', 'encypher-provenance'), value: value.organization_name },
            { label: __('Default profile', 'encypher-provenance'), value: sprintf(__('Version %d', 'encypher-provenance'), value.profile_version) },
            { label: __('AI training', 'encypher-provenance'), value: decision(value.permissions.ai_training) },
            { label: __('AI inference / RAG', 'encypher-provenance'), value: decision(value.permissions.ai_inference) },
            { label: __('Data mining / indexing', 'encypher-provenance'), value: decision(value.permissions.data_mining) },
        ];
    }

    function organizationDefaultTechnicalRows(value) {
        if (!value || value.available !== true) return [];
        return [
            { label: __('Profile ID', 'encypher-provenance'), value: value.profile_id },
            { label: __('Profile version ID', 'encypher-provenance'), value: value.profile_version_id },
        ];
    }

    function previewRows(id) {
        var entry = getEntry(id);
        if (!entry) return [];
        var fields = entry.fields && typeof entry.fields === 'object' ? entry.fields : {};
        var rows = [];
        if (typeof entry.description === 'string' && entry.description.trim()) {
            rows.push({ label: __('Summary', 'encypher-provenance'), value: entry.description.trim() });
        }
        if (typeof fields.type === 'string' && fields.type.trim()) {
            rows.push({ label: __('License', 'encypher-provenance'), value: fields.type.trim() });
        }
        if (typeof fields.usage_terms === 'string' && fields.usage_terms.trim()) {
            rows.push({ label: __('Usage terms', 'encypher-provenance'), value: fields.usage_terms.trim() });
        }
        if (typeof fields.url === 'string' && fields.url.trim()) {
            rows.push({ label: __('License terms', 'encypher-provenance'), value: fields.url.trim() });
        }
        var syndication = decision(fields.syndication_allowed);
        if (fields.syndication_allowed === true && fields.syndication_requires_license === true) {
            syndication = __('Allowed with a license', 'encypher-provenance');
        }
        rows.push({ label: __('Syndication', 'encypher-provenance'), value: syndication });
        rows.push({ label: __('AI training', 'encypher-provenance'), value: decision(fields.ai_training) });
        rows.push({ label: __('AI inference / RAG', 'encypher-provenance'), value: decision(fields.ai_inference) });
        rows.push({ label: __('Data mining / indexing', 'encypher-provenance'), value: decision(fields.data_mining) });
        return rows;
    }

    function previewTechnicalRows(id) {
        var entry = getEntry(id);
        if (!entry) {
            return id ? [{ label: __('Saved license ID', 'encypher-provenance'), value: String(id) }] : [];
        }
        var rows = [];
        if (Number.isInteger(entry.version) && entry.version > 0) {
            rows.push({ label: __('Schema version', 'encypher-provenance'), value: sprintf(__('Version %d', 'encypher-provenance'), entry.version) });
        }
        if (typeof entry.schema_version_id === 'string' && entry.schema_version_id) {
            rows.push({ label: __('Schema version ID', 'encypher-provenance'), value: entry.schema_version_id });
        }
        if (typeof entry.profile_version_id === 'string' && entry.profile_version_id) {
            rows.push({ label: __('Profile version ID', 'encypher-provenance'), value: entry.profile_version_id });
        }
        return rows;
    }

    function dashboardUrl(suffix) {
        var configured = window.EncypherProvenanceConfig
            && typeof window.EncypherProvenanceConfig.dashboardUrl === 'string'
            ? window.EncypherProvenanceConfig.dashboardUrl
            : '';
        var base = /^https:\/\/dashboard\.encypher\.com(?:\/|$)/.test(configured)
            ? configured.replace(/\/+$/, '')
            : 'https://dashboard.encypher.com';
        var clean = typeof suffix === 'string'
            ? suffix.replace(/^\/+/, '').replace(/[^A-Za-z0-9/_-]/g, '')
            : '';
        return clean ? base + '/' + clean : base + '/';
    }

    /**
     * `selectedId` preserves a saved selection absent from the current catalog.
     * It does not create a local custom-authoring path.
     */
    function comboboxOptions(includeInherit, selectedId) {
        var options = [];
        var seen = {};
        options.push(includeInherit
            ? { value: '', label: __('Inherit effective parent rights', 'encypher-provenance') }
            : { value: '', label: __('Use organization default', 'encypher-provenance') });
        if (CACHE.data && CACHE.data.templates) {
            CACHE.data.templates.forEach(function (entry) {
                if (!entry || !entry.id || seen[entry.id]) return;
                seen[entry.id] = true;
                options.push({ value: entry.id, label: entry.label || entry.id });
            });
        }
        if (selectedId === 'custom') {
            options.push({ value: 'custom', label: __('Saved custom terms (read-only)', 'encypher-provenance'), disabled: true });
        } else if (selectedId && !seen[selectedId]) {
            options.push({ value: selectedId, label: __('Saved license, details unavailable', 'encypher-provenance'), disabled: true });
        }
        return options;
    }

    window.EncypherLicenseCatalog = {
        load: load,
        state: state,
        getEntry: getEntry,
        comboboxOptions: comboboxOptions,
        previewRows: previewRows,
        previewTechnicalRows: previewTechnicalRows,
        dashboardUrl: dashboardUrl,
        loadOrganizationDefaults: loadOrganizationDefaults,
        organizationDefaultsState: organizationDefaultsState,
        organizationDefaultRows: organizationDefaultRows,
        organizationDefaultTechnicalRows: organizationDefaultTechnicalRows,
    };
})();

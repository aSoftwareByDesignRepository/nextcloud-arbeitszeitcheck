/**
 * Admin Settings JavaScript for arbeitszeitcheck app
 *
 * @copyright Copyright (c) 2024, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

(function() {
    'use strict';

    const Utils = window.ArbeitszeitCheckUtils || {};
    const Validation = window.ArbeitszeitCheckValidation || {};
    const Messaging = window.ArbeitszeitCheckMessaging || {};

    function buildApiUrl(path) {
        if (Utils.buildAppUrl) {
            return Utils.buildAppUrl(path);
        }
        if (Utils.resolveUrl) {
            return Utils.resolveUrl(path);
        }
        return path;
    }

    /** @type {{ clear: function(): void, getUserId: function(): string } | null} */
    let monthReopenPicker = null;

    /** Plural-aware translate (Nextcloud window.n replaces %n). */
    function n(singular, plural, count) {
        const c = Number.isFinite(Number(count)) ? Number(count) : 0;
        if (typeof window.n === 'function') {
            return window.n('arbeitszeitcheck', singular, plural, c);
        }
        return String(c === 1 ? singular : plural).replace('%n', String(c));
    }

    function setLiveMessage(liveRegion, message, type) {
        if (!liveRegion) {
            return;
        }
        liveRegion.textContent = message || '';
        liveRegion.classList.remove('admin-settings-live--error', 'admin-settings-live--success');
        if (type === 'error') {
            liveRegion.classList.add('admin-settings-live--error');
        } else if (type === 'success') {
            liveRegion.classList.add('admin-settings-live--success');
        }
        // Do not scrollIntoView: the live region can sit far from the control
        // that just saved. Scrolling yanks the admin away mid-workflow.
    }

    /**
     * Initialize settings page
     */
    function init() {
        bindEvents();
    }

    /**
     * Bind event listeners
     */
    function bindEvents() {
        const form = Utils.$('#admin-settings-form');
        if (form) {
            Utils.on(form, 'submit', handleFormSubmit);
        }
        const reopenBtn = Utils.$('#monthClosureReopenBtn');
        if (reopenBtn) {
            Utils.on(reopenBtn, 'click', handleMonthReopen);
        }
        // Real-time validation
        const numberInputs = Utils.$$('#admin-settings-form input[type="number"]');
        numberInputs.forEach(input => {
            Utils.on(input, 'blur', function() {
                validateField(this);
            });
        });

        initMonthReopenUserPicker();
        initAppAdminsPicker();
        initAccessModeToggle();
        initAccessUsersPicker();
        initAccessGroupsPicker();
        initProjectCheckAdminToggle();
        initOrganizationTimeCapture();
        initCountryRegionPicker();
        initBreakPolicyEditor();
        initAutoClockOutControls();
        initHalfDayCommonPreset();
    }


    function initHalfDayCommonPreset() {
        const btn = document.getElementById('half-day-common-preset');
        if (!btn) {
            return;
        }
        Utils.on(btn, 'click', function() {
            ['vacation', 'sick_leave', 'child_sick', 'personal_leave', 'special_leave'].forEach(function(type) {
                const box = document.getElementById('halfDayEnabled_' + type);
                if (box) {
                    box.checked = true;
                }
            });
        });
    }

    /**
     * Automatic clock-out: hour + scope only make sense while the feature is
     * on — progressive disclosure keeps them disabled and un-submitted
     * otherwise (stored values persist untouched).
     */
    function initAutoClockOutControls() {
        const toggle = document.getElementById('autoClockOutEnabled');
        const controls = document.getElementById('auto-clock-out-controls');
        if (!toggle || !controls) {
            return;
        }
        const apply = function() {
            const on = toggle.checked;
            controls.classList.toggle('auto-clock-out__controls--disabled', !on);
            controls.querySelectorAll('input, select, button').forEach(function(el) {
                el.disabled = !on;
            });
        };
        Utils.on(toggle, 'change', apply);
        controls.querySelectorAll('input').forEach(function(el) {
            Utils.on(el, 'input', function() {
                el.removeAttribute('aria-invalid');
                const errorEl = document.getElementById(el.name + '-error');
                if (errorEl) {
                    errorEl.hidden = true;
                    errorEl.textContent = '';
                }
            });
        });
        apply();
    }

    /**
     * Central break-policy editor (compliance section).
     *
     * Dynamic tier/window/exemption rows are un-named inputs collected into
     * JSON params on submit — serializeForm flattens FormData so named
     * row inputs would arrive unusable.
     */
    function initBreakPolicyEditor() {
        const editor = document.getElementById('azc-break-policy-editor');
        const dataEl = document.getElementById('azc-break-policy-data');
        if (!editor || !dataEl) {
            return;
        }
        let policy = {};
        try {
            policy = JSON.parse(dataEl.textContent || '{}') || {};
        } catch (e) {
            policy = {};
        }
        const t = (key, fallback) => (window.t ? window.t('arbeitszeitcheck', key) : (fallback || key));

        const rowTemplates = {
            tiers: document.getElementById('azc-bp-tier-row'),
            windows: document.getElementById('azc-bp-window-row'),
            exemptions: document.getElementById('azc-bp-exemption-row'),
        };
        const listFor = (kind) => editor.querySelector('[data-bp-list="' + kind + '"]');
        const emptyFor = (kind) => editor.querySelector('[data-bp-empty="' + kind + '"]');
        const fieldsetFor = (kind) => editor.querySelector('[data-bp-rows="' + kind + '"]');

        function addRow(kind, values) {
            const tpl = rowTemplates[kind];
            const list = listFor(kind);
            const fs = fieldsetFor(kind);
            if (!tpl || !list || !fs) {
                return;
            }
            if (list.querySelectorAll('.azc-policy-row').length >= parseInt(fs.getAttribute('data-bp-max') || '8', 10)) {
                return;
            }
            const node = tpl.content.firstElementChild.cloneNode(true);
            node.querySelectorAll('[data-bp-key]').forEach(function(input) {
                const key = input.getAttribute('data-bp-key');
                if (values && values[key] !== undefined && values[key] !== null) {
                    input.value = values[key];
                }
                Utils.on(input, 'input', updatePreview);
                Utils.on(input, 'change', updatePreview);
            });
            const removeBtn = node.querySelector('[data-bp-remove]');
            if (removeBtn) {
                Utils.on(removeBtn, 'click', function() {
                    node.remove();
                    syncEmpty(kind);
                    updatePreview();
                });
            }
            list.appendChild(node);
            syncEmpty(kind);
            updatePreview();
        }

        function syncEmpty(kind) {
            const list = listFor(kind);
            const empty = emptyFor(kind);
            const fs = fieldsetFor(kind);
            const count = list ? list.querySelectorAll('.azc-policy-row').length : 0;
            if (empty) {
                empty.hidden = count > 0;
            }
            const addBtn = fs ? fs.querySelector('[data-bp-add="' + kind + '"]') : null;
            const max = fs ? parseInt(fs.getAttribute('data-bp-max') || '8', 10) : 8;
            if (addBtn) {
                addBtn.disabled = count >= max;
            }
        }

        function collectRows(kind) {
            const list = listFor(kind);
            if (!list) {
                return [];
            }
            const rows = [];
            list.querySelectorAll('.azc-policy-row').forEach(function(row) {
                const item = {};
                row.querySelectorAll('[data-bp-key]').forEach(function(input) {
                    const key = input.getAttribute('data-bp-key');
                    const v = String(input.value || '').trim();
                    if (v !== '') {
                        item[key] = v;
                    }
                });
                rows.push(item);
            });
            return rows;
        }

        function updatePreview() {
            const preview = document.getElementById('azc-policy-preview');
            if (!preview) {
                return;
            }
            const enforced = !!(document.getElementById('breakPolicyEnforced') || {}).checked;
            const minBreak = String((document.getElementById('breakPolicyMinBreakMinutes') || {}).value || '').trim();
            const modeInput = document.querySelector('input[name="breakPolicyDeductionMode"]:checked');
            const deductionMode = modeInput ? modeInput.value : 'strict';
            const tiers = collectRows('tiers');
            const windows = collectRows('windows');
            const exemptions = collectRows('exemptions');
            const parts = [];
            if (enforced) {
                parts.push(t('Central rules are enforced for everyone.', 'Central rules are enforced for everyone.'));
            } else {
                parts.push(t('Statutory minimum breaks apply; central rules are not enforced.', 'Statutory minimum breaks apply; central rules are not enforced.'));
            }
            tiers.forEach(function(tier) {
                if (tier.afterHours && tier.breakMinutes) {
                    parts.push(
                        t('More than {h} h → at least {m} min break.', 'More than {h} h → at least {m} min break.')
                            .replace('{h}', tier.afterHours)
                            .replace('{m}', tier.breakMinutes)
                    );
                }
            });
            if (minBreak !== '') {
                parts.push(t('Only breaks of at least {m} min count.', 'Only breaks of at least {m} min count.').replace('{m}', minBreak));
            }
            if (deductionMode === 'cap_overhang') {
                parts.push(t('Automatic breaks record only the minutes beyond a threshold.', 'Automatic breaks record only the minutes beyond a threshold.'));
            }
            windows.forEach(function(w) {
                if (w.start && w.end) {
                    const label = w.mode === 'required'
                        ? t('Break must overlap {s}–{e}.', 'Break must overlap {s}–{e}.')
                        : t('Automatic breaks are placed inside {s}–{e}.', 'Automatic breaks are placed inside {s}–{e}.');
                    parts.push(label.replace('{s}', w.start).replace('{e}', w.end));
                }
            });
            if (exemptions.length > 0) {
                parts.push(n(
                    '%n presence exception period configured.',
                    '%n presence exception periods configured.',
                    exemptions.length
                ));
            }
            preview.textContent = parts.join(' ');
            preview.hidden = parts.length === 0;
        }

        ['tiers', 'windows', 'exemptions'].forEach(function(kind) {
            const list = (policy && policy[kind === 'exemptions' ? 'presence_exemptions' : kind]) || [];
            if (Array.isArray(list)) {
                list.forEach(function(item) { addRow(kind, item); });
            }
            const addBtn = editor.querySelector('[data-bp-add="' + kind + '"]');
            if (addBtn) {
                Utils.on(addBtn, 'click', function() {
                    addRow(kind, null);
                    const list2 = listFor(kind);
                    const rows = list2 ? list2.querySelectorAll('.azc-policy-row') : [];
                    const last = rows[rows.length - 1];
                    const firstInput = last ? last.querySelector('[data-bp-key]') : null;
                    if (firstInput) {
                        firstInput.focus();
                    }
                });
            }
            syncEmpty(kind);
        });

        const enforcedEl = document.getElementById('breakPolicyEnforced');
        if (enforcedEl) {
            Utils.on(enforcedEl, 'change', updatePreview);
        }
        const minBreakEl = document.getElementById('breakPolicyMinBreakMinutes');
        if (minBreakEl) {
            Utils.on(minBreakEl, 'input', updatePreview);
        }
        document.querySelectorAll('input[name="breakPolicyDeductionMode"]').forEach(function(el) {
            Utils.on(el, 'change', updatePreview);
        });
        updatePreview();
    }

    /**
     * Serialize the dynamic policy editor into JSON params. Called from
     * handleFormSubmit before the ajax call. Returns true when the editor
     * exists on this page.
     */
    function collectBreakPolicyFormData(form, formData) {
        const editor = form.querySelector('#azc-break-policy-editor');
        if (!editor) {
            ['breakPolicyEnforced', 'breakPolicyMinBreakMinutes', 'breakPolicyPaidCapMinutes', 'breakPolicyTiers',
                'breakPolicyWindows', 'presenceExemptions', 'breakPolicyConfirm', 'breakPolicyDeductionMode',
                'breakPolicyRevision'].forEach(function(k) {
                delete formData[k];
            });
            return false;
        }
        const collect = function(kind) {
            const list = editor.querySelector('[data-bp-list="' + kind + '"]');
            const rows = [];
            if (!list) {
                return rows;
            }
            list.querySelectorAll('.azc-policy-row').forEach(function(row) {
                const item = {};
                row.querySelectorAll('[data-bp-key]').forEach(function(input) {
                    const v = String(input.value || '').trim();
                    if (v !== '') {
                        item[input.getAttribute('data-bp-key')] = v;
                    }
                });
                rows.push(item);
            });
            return rows;
        };
        formData.breakPolicyEnforced = !!document.getElementById('breakPolicyEnforced')?.checked;
        const minBreak = String((document.getElementById('breakPolicyMinBreakMinutes') || {}).value || '').trim();
        formData.breakPolicyMinBreakMinutes = minBreak === '' ? null : minBreak;
        const paidCap = String((document.getElementById('breakPolicyPaidCapMinutes') || {}).value || '').trim();
        formData.breakPolicyPaidCapMinutes = paidCap === '' ? null : paidCap;
        const modeInput = document.querySelector('input[name="breakPolicyDeductionMode"]:checked');
        formData.breakPolicyDeductionMode = modeInput ? modeInput.value : 'strict';
        formData.breakPolicyTiers = JSON.stringify(collect('tiers'));
        formData.breakPolicyWindows = JSON.stringify(collect('windows'));
        formData.presenceExemptions = JSON.stringify(collect('exemptions'));
        const confirmBox = document.getElementById('azc-policy-confirm');
        const confirmInput = document.getElementById('breakPolicyConfirm');
        formData.breakPolicyConfirm = !!(confirmBox && !confirmBox.hidden && confirmInput && confirmInput.checked);
        // Optimistic lock: send the document revision this page rendered —
        // the server rejects with POLICY_CONFLICT when another save landed
        // in between instead of silently reverting it.
        const revisionInput = document.getElementById('breakPolicyRevision');
        formData.breakPolicyRevision = revisionInput ? revisionInput.value : '';
        return true;
    }

    /**
     * Show the inline confirm box for a CONFIRM_REQUIRED response and render
     * the server warnings. Focus moves to the box heading — no modal trap.
     */
    function showBreakPolicyConfirm(warnings, lead) {
        const box = document.getElementById('azc-policy-confirm');
        const list = document.getElementById('azc-policy-confirm-warnings');
        const leadEl = document.getElementById('azc-policy-confirm-lead');
        if (!box || !list) {
            return false;
        }
        list.textContent = '';
        (Array.isArray(warnings) ? warnings : []).forEach(function(w) {
            const li = document.createElement('li');
            li.textContent = String(w);
            list.appendChild(li);
        });
        if (leadEl && lead) {
            leadEl.textContent = String(lead);
        }
        box.hidden = false;
        const heading = document.getElementById('azc-break-policy-heading');
        if (heading && !heading.hasAttribute('tabindex')) {
            heading.setAttribute('tabindex', '-1');
        }
        if (heading) {
            heading.focus();
        }
        return true;
    }

    /**
     * Render a single server-side field error (`{field, error}` payloads)
     * into the field's inline .azc-field-error slot, mirroring the shared
     * aria-invalid contract. Falls back to the global error path when the
     * named field is not on this page.
     */
    function renderNamedFieldError(fieldName, message) {
        const input = document.getElementById(fieldName)
            || document.querySelector('[name="' + fieldName + '"]');
        if (!input) {
            return;
        }
        input.setAttribute('aria-invalid', 'true');
        const errorEl = document.getElementById(fieldName + '-error');
        if (errorEl) {
            errorEl.textContent = message;
            errorEl.hidden = false;
        }
        const describedBy = input.getAttribute('aria-describedby') || '';
        if (errorEl && !describedBy.includes(errorEl.id)) {
            input.setAttribute('aria-describedby', (describedBy ? describedBy + ' ' : '') + errorEl.id);
        }
        if (typeof input.focus === 'function') {
            input.focus();
        }
    }

    /**
     * Render field-level validation errors returned as
     * { fields: { 'breakPolicyWindows.0': 'VALIDATION_*', … } }.
     */
    function renderBreakPolicyFieldErrors(fields) {
        const editor = document.getElementById('azc-break-policy-editor');
        const box = document.getElementById('azc-policy-editor-error');
        if (!editor || !box || !fields) {
            return;
        }
        box.textContent = '';
        box.hidden = false;
        const t = (key, fallback) => (window.t ? window.t('arbeitszeitcheck', key) : (fallback || key));
        const codeLabels = {
            VALIDATION_BOOLEAN: t('Please choose on or off.', 'Please choose on or off.'),
            VALIDATION_RANGE: t('Value is outside the allowed range.', 'Value is outside the allowed range.'),
            VALIDATION_SHAPE: t('This value has an invalid format.', 'This value has an invalid format.'),
            VALIDATION_TOO_MANY: t('Too many entries — remove some rows.', 'Too many entries — remove some rows.'),
            VALIDATION_TIER: t('This rule is incomplete — fill both fields.', 'This rule is incomplete — fill both fields.'),
            VALIDATION_TIME: t('Please use the HH:MM time format.', 'Please use the HH:MM time format.'),
            VALIDATION_EMPTY_WINDOW: t('Start and end must differ.', 'Start and end must differ.'),
            VALIDATION_WINDOW_TOO_LONG: t('A break window may span at most 8 hours.', 'A break window may span at most 8 hours.'),
            VALIDATION_MODE: t('Please choose a valid mode.', 'Please choose a valid mode.'),
            VALIDATION_MINUTES: t('Please enter the minutes as a whole number.', 'Please enter the minutes as a whole number.'),
            VALIDATION_MINUTES_EXCEED_WINDOW: t('The required minutes are longer than the window itself.', 'The required minutes are longer than the window itself.'),
            VALIDATION_OVERLAP: t('These rows overlap — adjust the times.', 'These rows overlap — adjust the times.'),
            VALIDATION_VALUE: t('Please choose a valid value.', 'Please choose a valid value.'),
            VALIDATION_TIER_MONOTONE: t('Break rules must stay the same or get stricter as working time increases.', 'Break rules must stay the same or get stricter as working time increases.'),
        };
        const fieldLabels = {
            breakPolicyEnforced: t('Enforce central break rules', 'Enforce central break rules'),
            breakPolicyMinBreakMinutes: t('Minimum countable break', 'Minimum countable break'),
            breakPolicyPaidCapMinutes: t('Default paid break time', 'Default paid break time'),
            breakPolicyDeductionMode: t('Automatic break deduction', 'Automatic break deduction'),
            breakPolicyTiers: t('Break rules', 'Break rules'),
            breakPolicyWindows: t('Break windows', 'Break windows'),
            presenceExemptions: t('Presence exceptions', 'Presence exceptions'),
        };
        const messages = [];
        Object.keys(fields).forEach(function(name) {
            const base = name.split('.')[0];
            const idx = name.indexOf('.') !== -1 ? parseInt(name.split('.')[1], 10) : null;
            const label = fieldLabels[base] || base;
            const code = fields[name];
            const msg = (codeLabels[code] || code);
            const li = document.createElement('p');
            li.className = 'form-error';
            li.textContent = label + ': ' + msg;
            box.appendChild(li);
            messages.push(msg);
            // Mark the affected row inputs when an index is present.
            if (idx !== null && Number.isInteger(idx)) {
                const kind = base === 'breakPolicyTiers' ? 'tiers'
                    : base === 'breakPolicyWindows' ? 'windows'
                    : base === 'presenceExemptions' ? 'exemptions' : null;
                const list = kind ? editor.querySelector('[data-bp-list="' + kind + '"]') : null;
                const row = list ? list.querySelectorAll('.azc-policy-row')[idx] : null;
                if (row) {
                    row.querySelectorAll('[data-bp-key]').forEach(function(input) {
                        input.setAttribute('aria-invalid', 'true');
                        Utils.on(input, 'input', function() {
                            input.removeAttribute('aria-invalid');
                        }, { once: true });
                    });
                }
            } else if (base === 'breakPolicyMinBreakMinutes' || base === 'breakPolicyEnforced'
                || base === 'breakPolicyPaidCapMinutes') {
                const input = document.getElementById(base);
                if (input) {
                    input.setAttribute('aria-invalid', 'true');
                }
            } else if (base === 'breakPolicyDeductionMode') {
                document.querySelectorAll('input[name="breakPolicyDeductionMode"]').forEach(function(input) {
                    input.setAttribute('aria-invalid', 'true');
                    Utils.on(input, 'change', function() {
                        input.removeAttribute('aria-invalid');
                    }, { once: true });
                });
            }
        });
    }

    /**
     * Country → region picker (Country and region card).
     *
     * When the admin selects a different country, the region select is rebuilt
     * from the server-rendered JSON (#azc-region-data) and preset to that
     * country's default region. Nothing is saved until the form is submitted
     * (WCAG 3.2.2 — no change of context on input).
     */
    function initCountryRegionPicker() {
        const dataEl = document.getElementById('azc-region-data');
        const regionSelect = Utils.$('#germanState');
        const radios = Utils.$$('input[name="country"]');
        if (!dataEl || !regionSelect || radios.length === 0) {
            return;
        }

        let regionData;
        try {
            regionData = JSON.parse(dataEl.textContent || '{}');
        } catch (e) {
            return;
        }
        const regionsByCountry = regionData.regionsByCountry || {};
        const defaultByCountry = regionData.defaultRegionByCountry || {};
        const liveRegion = Utils.$('#country-region-live');
        const t = (text) => (window.t ? window.t('arbeitszeitcheck', text) : text);

        function rebuildRegions(country, preferredRegion) {
            const regions = regionsByCountry[country] || [];
            if (regions.length === 0) {
                return;
            }
            const target = regions.some(r => r.code === preferredRegion)
                ? preferredRegion
                : (defaultByCountry[country] || regions[0].code);
            regionSelect.textContent = '';
            regions.forEach(region => {
                const option = document.createElement('option');
                option.value = region.code;
                option.textContent = region.label;
                option.selected = region.code === target;
                regionSelect.appendChild(option);
            });
            regionSelect.value = target;
        }

        radios.forEach(radio => {
            Utils.on(radio, 'change', function() {
                if (!this.checked) {
                    return;
                }
                rebuildRegions(this.value, regionSelect.value);
                const weeklyGroup = Utils.$('#weekly-absolute-max-group');
                const weeklySelect = Utils.$('#weeklyAbsoluteMaxHours');
                const isCh = this.value === 'CH';
                if (weeklyGroup) {
                    weeklyGroup.hidden = !isCh;
                }
                if (weeklySelect) {
                    weeklySelect.disabled = !isCh;
                }
                const vacationCallout = Utils.$('#vacation-days-suggestion-callout');
                const vacationText = Utils.$('#vacation-days-suggestion-text');
                if (vacationCallout && vacationText) {
                    const key = 'data-suggestion-' + String(this.value).toLowerCase();
                    const suggestion = parseInt(vacationCallout.getAttribute(key) || '25', 10);
                    vacationCallout.setAttribute('data-current-suggestion', String(suggestion));
                    const template = t('When assigning working time models, the suggested default is %1$d vacation days per year for the selected country (Germany/Austria typically 25; Switzerland typically 20). Existing assignments are never changed automatically.');
                    vacationText.textContent = template.replace('%1$d', String(suggestion));
                }
                if (liveRegion) {
                    const selectedLabel = regionSelect.options[regionSelect.selectedIndex]
                        ? regionSelect.options[regionSelect.selectedIndex].textContent
                        : '';
                    liveRegion.textContent = t('Region list updated. Default region: %s')
                        .replace('%s', selectedLabel);
                }
            });
        });
    }

    function initOrganizationTimeCapture() {
        const clockEl = Utils.$('#clockStampingEnabled');
        const manualEl = Utils.$('#manualTimeEntryEnabled');
        const errorEl = Utils.$('#admin-time-capture-error');
        if (!clockEl || !manualEl || !errorEl) {
            return;
        }
        const badge = Utils.$('#admin-time-capture-status-badge');
        const status = Utils.$('#admin-time-capture-status-text');
        const t = (key, fallback) => (window.t ? window.t('arbeitszeitcheck', key) : fallback);

        function syncStatus() {
            const clockOn = !!clockEl.checked;
            const manualOn = !!manualEl.checked;
            if (badge) {
                if (clockOn && manualOn) {
                    badge.textContent = t('Both methods active', 'Both methods active');
                    badge.className = 'azc-badge azc-badge--info';
                } else if (clockOn) {
                    badge.textContent = t('Stamping only', 'Stamping only');
                    badge.className = 'azc-badge azc-badge--success';
                } else if (manualOn) {
                    badge.textContent = t('Manual entries only', 'Manual entries only');
                    badge.className = 'azc-badge azc-badge--warning';
                } else {
                    badge.textContent = t('No method selected', 'No method selected');
                    badge.className = 'azc-badge azc-badge--danger';
                }
            }
            if (status) {
                if (clockOn && manualOn) {
                    status.textContent = t(
                        'Employees can clock in/out on the dashboard and add manual time entries.',
                        'Employees can clock in/out on the dashboard and add manual time entries.'
                    );
                } else if (clockOn) {
                    status.textContent = t(
                        'Employees must use the punch clock. Manual time entries are hidden for everyone.',
                        'Employees must use the punch clock. Manual time entries are hidden for everyone.'
                    );
                } else if (manualOn) {
                    status.textContent = t(
                        'Employees add completed work blocks by date and time. The punch clock is hidden for everyone.',
                        'Employees add completed work blocks by date and time. The punch clock is hidden for everyone.'
                    );
                } else {
                    status.textContent = t(
                        'Select at least one method before saving.',
                        'Select at least one method before saving.'
                    );
                }
            }
        }

        const validate = () => {
            const ok = clockEl.checked || manualEl.checked;
            errorEl.hidden = ok;
            if (!ok) {
                errorEl.textContent = window.ArbeitszeitCheck?.l10n?.timeCaptureAtLeastOneOrg
                    || (window.t && window.t('arbeitszeitcheck', 'Enable clock in/out or manual time entries — at least one method is required for the organisation.'))
                    || 'Enable clock in/out or manual time entries — at least one method is required for the organisation.';
            }
            syncStatus();
            return ok;
        };
        Utils.on(clockEl, 'change', validate);
        Utils.on(manualEl, 'change', validate);
        syncStatus();
    }

    function initProjectCheckAdminToggle() {
        const toggle = Utils.$('#projectCheckIntegrationEnabled');
        if (!toggle) {
            return;
        }
        const badge = Utils.$('#projectcheck-admin-status-badge');
        const status = Utils.$('#projectcheck-admin-status-text');
        const t = (key, fallback) => (window.t ? window.t('arbeitszeitcheck', key) : fallback);

        function syncUi() {
            const on = !!toggle.checked;
            toggle.setAttribute('aria-checked', on ? 'true' : 'false');
            if (badge) {
                badge.textContent = on ? t('Connection on', 'Connection on') : t('Connection off', 'Connection off');
                badge.classList.toggle('azc-projectcheck-connection__badge--on', on);
                badge.classList.toggle('azc-projectcheck-connection__badge--off', !on);
            }
            if (status) {
                status.textContent = on
                    ? t('Employees can link time to customer projects.', 'Employees can link time to customer projects.')
                    : t('Project linking is disabled for everyone until you turn this on.', 'Project linking is disabled for everyone until you turn this on.');
            }
        }

        Utils.on(toggle, 'change', syncUi);
    }

    function initAppAdminsPicker() {
        const search = Utils.$('#appAdminUsersSearch');
        const list = Utils.$('#appAdminUsersList');
        const empty = Utils.$('#appAdminUsersEmpty');
        const countEl = Utils.$('#appAdminUsersCount');
        const l10n = window.ArbeitszeitCheck && window.ArbeitszeitCheck.l10n ? window.ArbeitszeitCheck.l10n : {};
        if (!search || !list) {
            return;
        }

        let items = Array.prototype.slice.call(list.querySelectorAll('.access-groups-item'));
        let checkboxes = Array.prototype.slice.call(list.querySelectorAll('input[name="appAdminUserIds[]"]'));

        function updateCount() {
            if (!countEl) {
                return;
            }
            checkboxes = Array.prototype.slice.call(list.querySelectorAll('input[name="appAdminUserIds[]"]'));
            const selectedCount = checkboxes.filter(function(box) { return box.checked; }).length;
            if (selectedCount === 0) {
                countEl.textContent = l10n.appAdminsAllAdmins || 'No app admins selected (all Nextcloud admins are allowed).';
                const summary = Utils.$('#azcAccessAdminsSummary');
                if (summary) {
                    summary.textContent = countEl.textContent;
                }
                return;
            }
            countEl.textContent = n('%n app admin selected', '%n app admins selected', selectedCount);
            const summary = Utils.$('#azcAccessAdminsSummary');
            if (summary) {
                summary.textContent = countEl.textContent;
            }
        }

        function applyFilter() {
            items = Array.prototype.slice.call(list.querySelectorAll('.access-groups-item'));
            const q = String(search.value || '').trim().toLowerCase();
            let visible = 0;
            items.forEach(function(item) {
                const haystack = String(item.getAttribute('data-app-admin-search') || '');
                const show = q === '' || haystack.indexOf(q) !== -1;
                item.hidden = !show;
                if (show) {
                    visible++;
                }
            });
            if (empty) {
                empty.hidden = visible !== 0;
            }
        }

        function ensureAdminOption(user) {
            const id = String(user.id || user.userId || '').trim();
            if (id === '') {
                return;
            }
            const existing = list.querySelector('input[name="appAdminUserIds[]"][value="' + CSS.escape(id) + '"]');
            if (existing) {
                existing.checked = true;
                updateCount();
                applyFilter();
                return;
            }
            const displayName = String(user.displayName || id);
            const label = document.createElement('label');
            label.className = 'access-groups-item';
            label.setAttribute('data-app-admin-search', (displayName + ' ' + id).toLowerCase());
            label.innerHTML = '<input type="checkbox" name="appAdminUserIds[]" value="" checked>'
                + '<span class="access-groups-item__label"></span>'
                + '<span class="access-groups-item__meta"></span>';
            label.querySelector('input').value = id;
            label.querySelector('.access-groups-item__label').textContent = displayName;
            label.querySelector('.access-groups-item__meta').textContent = id;
            list.appendChild(label);
            Utils.on(label.querySelector('input'), 'change', updateCount);
            updateCount();
            applyFilter();
        }

        Utils.on(search, 'input', applyFilter);
        checkboxes.forEach(function(box) {
            Utils.on(box, 'change', updateCount);
        });

        const PickerHost = window.ArbeitszeitCheck || {};
        const addSearch = Utils.$('#appAdminUsersAddSearch');
        const addList = Utils.$('#appAdminUsersAddList');
        if (typeof PickerHost.initAdminUserPicker === 'function' && addSearch && addList) {
            // Hidden field required by the shared picker; value is only used to detect picks.
            let hidden = Utils.$('#appAdminUsersAddHidden');
            if (!hidden) {
                hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.id = 'appAdminUsersAddHidden';
                addSearch.parentNode.appendChild(hidden);
            }
            PickerHost.initAdminUserPicker({
                hiddenSelector: '#appAdminUsersAddHidden',
                searchSelector: '#appAdminUsersAddSearch',
                listSelector: '#appAdminUsersAddList',
                wrapSelector: '#appAdminUsersAddPicker',
                searchUrl: PickerHost.adminUsersListUrl || '',
                onChange: function(uid, meta) {
                    if (!uid) {
                        return;
                    }
                    ensureAdminOption({
                        id: uid,
                        displayName: (meta && meta.displayName) ? meta.displayName : uid,
                    });
                    hidden.value = '';
                    addSearch.value = '';
                },
            });
        }

        updateCount();
        applyFilter();
    }

    function initAccessModeToggle() {
        const radios = Array.prototype.slice.call(document.querySelectorAll('input[name="accessRestrictionEnabled"]'));
        const panels = Array.prototype.slice.call(document.querySelectorAll('[data-azc-access-allowlists]'));
        const summaryPanels = Array.prototype.slice.call(document.querySelectorAll('[data-azc-access-summary-panel]'));
        const modeSummary = Utils.$('#azcAccessModeSummary');
        const resetSearches = [
            Utils.$('#accessAllowedUsersSearch'),
            Utils.$('#accessAllowedGroupsSearch'),
        ].filter(Boolean);
        if (radios.length === 0) {
            return;
        }

        function sync() {
            const checked = radios.find(function(r) { return r.checked; }) || null;
            const restricted = checked !== null && String(checked.value) === '1';
            if (modeSummary && checked) {
                const label = checked.closest('label');
                const titleEl = label ? label.querySelector('.azc-choice-card__title') : null;
                const hintEl = label ? label.querySelector('.azc-choice-card__hint') : null;
                if (titleEl && hintEl) {
                    modeSummary.textContent = titleEl.textContent.trim() + ' — ' + hintEl.textContent.trim();
                } else {
                    const text = label ? label.textContent : '';
                    modeSummary.textContent = String(text || '').trim();
                }
            }
            panels.forEach(function(panel) {
                panel.hidden = !restricted;
            });
            summaryPanels.forEach(function(panel) {
                panel.hidden = !restricted;
            });
            if (!restricted) {
                resetSearches.forEach(function(input) {
                    if (String(input.value || '') === '') {
                        return;
                    }
                    input.value = '';
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                });
            }
        }

        radios.forEach(function(radio) {
            Utils.on(radio, 'change', sync);
        });
        sync();
    }

    function initAccessUsersPicker() {
        const search = Utils.$('#accessAllowedUsersSearch');
        const list = Utils.$('#accessAllowedUsersList');
        const empty = Utils.$('#accessAllowedUsersEmpty');
        const countEl = Utils.$('#accessAllowedUsersCount');
        const l10n = window.ArbeitszeitCheck && window.ArbeitszeitCheck.l10n ? window.ArbeitszeitCheck.l10n : {};
        if (!search || !list) {
            return;
        }

        let items = Array.prototype.slice.call(list.querySelectorAll('.access-groups-item'));
        let checkboxes = Array.prototype.slice.call(list.querySelectorAll('input[name="accessAllowedUserIds[]"]'));

        function updateCount() {
            if (!countEl) {
                return;
            }
            checkboxes = Array.prototype.slice.call(list.querySelectorAll('input[name="accessAllowedUserIds[]"]'));
            const selectedCount = checkboxes.filter(function(box) { return box.checked; }).length;
            if (selectedCount === 0) {
                countEl.textContent = l10n.accessUsersNone || 'No individual users selected.';
                const summary = Utils.$('#azcAccessUsersSummary');
                if (summary) {
                    summary.textContent = countEl.textContent;
                }
                return;
            }
            countEl.textContent = n('%n user selected', '%n users selected', selectedCount);
            const summary = Utils.$('#azcAccessUsersSummary');
            if (summary) {
                summary.textContent = countEl.textContent;
            }
        }

        function applyFilter() {
            items = Array.prototype.slice.call(list.querySelectorAll('.access-groups-item'));
            const q = String(search.value || '').trim().toLowerCase();
            let visible = 0;
            items.forEach(function(item) {
                const haystack = String(item.getAttribute('data-access-user-search') || '');
                const show = q === '' || haystack.indexOf(q) !== -1;
                item.hidden = !show;
                if (show) {
                    visible++;
                }
            });
            if (empty) {
                empty.hidden = visible !== 0;
            }
        }

        function ensureUserOption(user) {
            const id = String(user.id || user.userId || '').trim();
            if (id === '') {
                return;
            }
            const existing = list.querySelector('input[name="accessAllowedUserIds[]"][value="' + CSS.escape(id) + '"]');
            if (existing) {
                existing.checked = true;
                updateCount();
                applyFilter();
                return;
            }
            const displayName = String(user.displayName || id);
            const label = document.createElement('label');
            label.className = 'access-groups-item';
            label.setAttribute('data-access-user-search', (displayName + ' ' + id).toLowerCase());
            label.innerHTML = '<input type="checkbox" name="accessAllowedUserIds[]" value="" checked>'
                + '<span class="access-groups-item__label"></span>'
                + '<span class="access-groups-item__meta"></span>';
            label.querySelector('input').value = id;
            label.querySelector('.access-groups-item__label').textContent = displayName;
            label.querySelector('.access-groups-item__meta').textContent = id;
            list.appendChild(label);
            Utils.on(label.querySelector('input'), 'change', updateCount);
            updateCount();
            applyFilter();
        }

        Utils.on(search, 'input', applyFilter);
        checkboxes.forEach(function(box) {
            Utils.on(box, 'change', updateCount);
        });

        const PickerHost = window.ArbeitszeitCheck || {};
        const addSearch = Utils.$('#accessAllowedUsersAddSearch');
        const addList = Utils.$('#accessAllowedUsersAddList');
        if (typeof PickerHost.initAdminUserPicker === 'function' && addSearch && addList) {
            let hidden = Utils.$('#accessAllowedUsersAddHidden');
            if (!hidden) {
                hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.id = 'accessAllowedUsersAddHidden';
                addSearch.parentNode.appendChild(hidden);
            }
            PickerHost.initAdminUserPicker({
                hiddenSelector: '#accessAllowedUsersAddHidden',
                searchSelector: '#accessAllowedUsersAddSearch',
                listSelector: '#accessAllowedUsersAddList',
                wrapSelector: '#accessAllowedUsersAddPicker',
                searchUrl: PickerHost.adminUsersListUrl || '',
                onChange: function(uid, meta) {
                    if (!uid) {
                        return;
                    }
                    ensureUserOption({
                        id: uid,
                        displayName: (meta && meta.displayName) ? meta.displayName : uid,
                    });
                    hidden.value = '';
                    addSearch.value = '';
                },
            });
        }

        updateCount();
        applyFilter();
    }

    function initAccessGroupsPicker() {
        const search = Utils.$('#accessAllowedGroupsSearch');
        const list = Utils.$('#accessAllowedGroupsList');
        const empty = Utils.$('#accessAllowedGroupsEmpty');
        const countEl = Utils.$('#accessAllowedGroupsCount');
        const l10n = window.ArbeitszeitCheck && window.ArbeitszeitCheck.l10n ? window.ArbeitszeitCheck.l10n : {};
        if (!search || !list) {
            return;
        }

        const items = Array.prototype.slice.call(list.querySelectorAll('.access-groups-item'));
        const checkboxes = Array.prototype.slice.call(list.querySelectorAll('input[name="accessAllowedGroups[]"]'));

        function updateCount() {
            if (!countEl) {
                return;
            }
            const selectedCount = checkboxes.filter(function(box) { return box.checked; }).length;
            if (selectedCount === 0) {
                countEl.textContent = l10n.accessGroupsNone || 'No groups selected.';
                const summary = Utils.$('#azcAccessGroupsSummary');
                if (summary) {
                    summary.textContent = countEl.textContent;
                }
                return;
            }
            countEl.textContent = n('%n group selected', '%n groups selected', selectedCount);
            const summary = Utils.$('#azcAccessGroupsSummary');
            if (summary) {
                summary.textContent = countEl.textContent;
            }
        }

        function applyFilter() {
            const q = String(search.value || '').trim().toLowerCase();
            let visible = 0;
            items.forEach(function(item) {
                const haystack = String(item.getAttribute('data-access-group-search') || '');
                const show = q === '' || haystack.indexOf(q) !== -1;
                item.hidden = !show;
                if (show) {
                    visible++;
                }
            });
            if (empty) {
                empty.hidden = visible !== 0;
            }
        }

        Utils.on(search, 'input', applyFilter);
        checkboxes.forEach(function(box) {
            Utils.on(box, 'change', updateCount);
        });

        updateCount();
        applyFilter();
    }

    /**
     * Handle form submission
     */
    let adminSettingsSaveInflight = false;
    async function handleFormSubmit(e) {
        e.preventDefault();
        if (adminSettingsSaveInflight) {
            return;
        }

        const form = e.target;
        const formData = Utils.serializeForm(form);
        const scope = String(form.getAttribute('data-settings-section') || formData.settings_section || 'all');
        formData.settings_section = scope;

        // Convert checkboxes to boolean only when the control exists on this page.
        // Missing fields must not be sent as false — that would wipe sibling sections.
        // FormData last-wins: a hidden 0 + checkbox 1 pair arrives as ['0','1'].
        function isChecked(v) {
            if (Array.isArray(v)) {
                v = v.length ? v[v.length - 1] : undefined;
            }
            return v === 'on' || v === '1' || v === 1 || v === true;
        }
        function hasField(name) {
            return !!form.querySelector('[name="' + name + '"], [name="' + name + '[]"]');
        }
        function setBoolIfPresent(name) {
            if (!hasField(name)) {
                delete formData[name];
                return;
            }
            formData[name] = isChecked(formData[name]);
        }
        [
            'autoComplianceCheck',
            'realtimeComplianceCheck',
            'complianceStrictMode',
            'enableViolationNotifications',
            'breakAutoFallbackEnabled',
            'exportMidnightSplitEnabled',
            'monthClosureEnabled',
            'statutoryAutoReseed',
            'timeEntryChangesRequireApproval',
            'manualTimeEntriesRequireApproval',
            'clockStampingEnabled',
            'manualTimeEntryEnabled',
            'projectCheckIntegrationEnabled',
            'autoClockOutEnabled',
        ].forEach(setBoolIfPresent);

        if (hasField('accessAllowedGroups[]') || hasField('accessAllowedGroups')) {
            const accessGroupsRaw = formData['accessAllowedGroups[]'];
            formData.accessAllowedGroups = accessGroupsRaw === undefined
                ? []
                : (Array.isArray(accessGroupsRaw) ? accessGroupsRaw : [accessGroupsRaw]);
            delete formData['accessAllowedGroups[]'];
        } else {
            delete formData['accessAllowedGroups[]'];
            delete formData.accessAllowedGroups;
        }
        if (hasField('accessAllowedUserIds[]') || hasField('accessAllowedUserIds')) {
            const accessUsersRaw = formData['accessAllowedUserIds[]'];
            formData.accessAllowedUserIds = accessUsersRaw === undefined
                ? []
                : (Array.isArray(accessUsersRaw) ? accessUsersRaw : [accessUsersRaw]);
            delete formData['accessAllowedUserIds[]'];
        } else {
            delete formData['accessAllowedUserIds[]'];
            delete formData.accessAllowedUserIds;
        }
        if (hasField('accessRestrictionEnabled')) {
            formData.accessRestrictionEnabled = String(formData.accessRestrictionEnabled || '0') === '1';
        } else {
            delete formData.accessRestrictionEnabled;
        }
        if (hasField('appAdminUserIds[]') || hasField('appAdminUserIds')) {
            const appAdminRaw = formData['appAdminUserIds[]'];
            formData.appAdminUserIds = appAdminRaw === undefined
                ? []
                : (Array.isArray(appAdminRaw) ? appAdminRaw : [appAdminRaw]);
            delete formData['appAdminUserIds[]'];
        } else {
            delete formData['appAdminUserIds[]'];
            delete formData.appAdminUserIds;
        }
        if (hasField('requireSubstituteTypes[]') || hasField('requireSubstituteTypes')) {
            const requireSubstituteRaw = formData['requireSubstituteTypes[]'];
            formData.requireSubstituteTypes = requireSubstituteRaw === undefined
                ? []
                : (Array.isArray(requireSubstituteRaw) ? requireSubstituteRaw : [requireSubstituteRaw]);
            delete formData['requireSubstituteTypes[]'];
        } else {
            delete formData['requireSubstituteTypes[]'];
            delete formData.requireSubstituteTypes;
        }
        if (hasField('halfDayEnabledTypes[]') || hasField('halfDayEnabledTypes')) {
            const halfDayRaw = formData['halfDayEnabledTypes[]'];
            formData.halfDayEnabledTypes = halfDayRaw === undefined
                ? []
                : (Array.isArray(halfDayRaw) ? halfDayRaw : [halfDayRaw]);
            delete formData['halfDayEnabledTypes[]'];
        } else {
            delete formData['halfDayEnabledTypes[]'];
            delete formData.halfDayEnabledTypes;
        }

        // Convert localized decimal numbers (use defaults on invalid/empty) — only if present.
        const parseLocalizedNumber = (v) => {
            if (v === undefined || v === null || String(v).trim() === '') {
                return Number.NaN;
            }
            const normalized = String(v).trim().replace(/\s+/g, '').replace(',', '.');
            const n = Number(normalized);
            return Number.isFinite(n) ? n : Number.NaN;
        };
        const num = (v, def) => {
            const n = parseLocalizedNumber(v);
            return Number.isFinite(n) ? n : def;
        };
        const int = (v, def) => { const n = parseInt(String(v), 10); return (Number.isInteger(n) ? n : def); };
        if (hasField('maxDailyHours')) {
            formData.maxDailyHours = num(formData.maxDailyHours, 10);
        } else {
            delete formData.maxDailyHours;
        }
        if (hasField('minRestPeriod')) {
            formData.minRestPeriod = num(formData.minRestPeriod, 11);
        } else {
            delete formData.minRestPeriod;
        }
        if (hasField('defaultWorkingHours')) {
            formData.defaultWorkingHours = num(formData.defaultWorkingHours, 8);
        } else {
            delete formData.defaultWorkingHours;
        }
        if (hasField('breakAutoFallbackMinutes')) {
            formData.breakAutoFallbackMinutes = int(formData.breakAutoFallbackMinutes, 180);
            if (formData.breakAutoFallbackMinutes < 15) {
                formData.breakAutoFallbackMinutes = 15;
            }
            if (formData.breakAutoFallbackMinutes > 720) {
                formData.breakAutoFallbackMinutes = 720;
            }
        } else {
            delete formData.breakAutoFallbackMinutes;
        }
        if (hasField('offlineStampMaxPastHours')) {
            formData.offlineStampMaxPastHours = int(formData.offlineStampMaxPastHours, 24);
        } else {
            delete formData.offlineStampMaxPastHours;
        }
        if (hasField('breakAutoFallbackFlexWindowStart')) {
            formData.breakAutoFallbackFlexWindowStart = int(formData.breakAutoFallbackFlexWindowStart, 11);
        } else {
            delete formData.breakAutoFallbackFlexWindowStart;
        }
        if (hasField('breakAutoFallbackFlexWindowEnd')) {
            formData.breakAutoFallbackFlexWindowEnd = int(formData.breakAutoFallbackFlexWindowEnd, 16);
        } else {
            delete formData.breakAutoFallbackFlexWindowEnd;
        }
        if (hasField('retentionPeriod')) {
            formData.retentionPeriod = int(formData.retentionPeriod, 2);
        } else {
            delete formData.retentionPeriod;
        }
        // Disabled (feature off) controls are absent from FormData — strip
        // them so a saved "off" never resets the stored hour/scope.
        if (hasField('autoClockOutHour') && formData.autoClockOutHour !== undefined) {
            formData.autoClockOutHour = int(formData.autoClockOutHour, 22);
        } else {
            delete formData.autoClockOutHour;
        }
        if (!hasField('autoClockOutScope') || formData.autoClockOutScope === undefined) {
            delete formData.autoClockOutScope;
        }
        const graceInput = Utils.$('#monthClosureGraceDaysAfterEom');
        if (graceInput) {
            formData.monthClosureGraceDaysAfterEom = int(graceInput.value, 0);
        } else {
            delete formData.monthClosureGraceDaysAfterEom;
        }
        // Only submit the Swiss weekly absolute max when country is CH — a
        // disabled select is omitted from FormData; also strip stale values.
        const nextCountryForWeekly = formData.country ? String(formData.country).toUpperCase() : 'DE';
        if (nextCountryForWeekly === 'CH' && formData.weeklyAbsoluteMaxHours !== undefined) {
            formData.weeklyAbsoluteMaxHours = int(formData.weeklyAbsoluteMaxHours, 45);
        } else {
            delete formData.weeklyAbsoluteMaxHours;
        }

        // Central break policy: dynamic rows serialize as JSON params.
        collectBreakPolicyFormData(form, formData);
        const policyErrorBox = document.getElementById('azc-policy-editor-error');
        if (policyErrorBox) {
            policyErrorBox.textContent = '';
            policyErrorBox.hidden = true;
        }

        const liveRegion = Utils.$('#admin-settings-live');
        const saveButton = Utils.$('#admin-settings-save');
        if (saveButton && (saveButton.disabled || saveButton.getAttribute('aria-busy') === 'true')) {
            return;
        }

        // Validate
        if (!validateForm(formData, liveRegion)) {
            return;
        }

        // E-8: country change (including “downgrade” AT/CH → DE) needs an explicit confirm.
        // Fail closed when confirmDialog is unavailable — never use window.confirm (§7.3).
        const initialCountry = (form.getAttribute('data-initial-country') || 'DE').toUpperCase();
        const nextCountry = formData.country ? String(formData.country).toUpperCase() : initialCountry;
        if (nextCountry !== initialCountry) {
            const Components = window.AzcComponents || window.ArbeitszeitCheckComponents;
            const t = (msg) => (window.t ? window.t('arbeitszeitcheck', msg) : msg);
            const message = [
                t('Working time rules will follow the newly selected country from now on.'),
                t('The default holiday region is reset when it does not belong to the new country. Existing holiday calendars of other countries stay in the database.'),
                t('Daily hour and rest limits you already set are kept. You can switch back to another country later the same way.'),
            ].join('\n\n');
            if (!Components || typeof Components.confirmDialog !== 'function') {
                setLiveMessage(
                    liveRegion,
                    t('Could not show the country-change confirmation. Please reload the page and try again.'),
                    'error'
                );
                return;
            }
            // Lock before await so a second Enter cannot start another confirm+save.
            adminSettingsSaveInflight = true;
            if (saveButton) {
                saveButton.disabled = true;
                saveButton.setAttribute('aria-busy', 'true');
            }
            const result = await Components.confirmDialog({
                title: t('Change working time country?'),
                message: message,
                confirmLabel: t('Change country'),
                cancelLabel: t('Cancel'),
                variant: 'info',
            });
            const accepted = result === true || !!(result && result.confirmed);
            if (!accepted) {
                adminSettingsSaveInflight = false;
                if (saveButton) {
                    saveButton.disabled = false;
                    saveButton.removeAttribute('aria-busy');
                }
                return;
            }
        } else {
            adminSettingsSaveInflight = true;
            if (saveButton) {
                saveButton.disabled = true;
                saveButton.setAttribute('aria-busy', 'true');
            }
        }
        setLiveMessage(liveRegion, '', null);

        // Shared failure branch: structured {success:false} payloads arrive via
        // onSuccess (HTTP 200) AND via onError's error.data (HTTP 4xx) —
        // Utils.ajax throws on !response.ok, so CONFIRM_REQUIRED / field
        // errors MUST be handled in both paths or the gate never renders.
        const handleFailurePayload = function(data) {
            const msg = (data && data.error) || window.ArbeitszeitCheck?.l10n?.failedToSaveSettings || (window.t ? window.t('arbeitszeitcheck', 'Failed to save settings') : 'Failed to save settings');
            if (data && data.code === 'CONFIRM_REQUIRED' && showBreakPolicyConfirm(data.warnings, data.error)) {
                // The save was REJECTED — nothing persisted. Say so plainly
                // (toast, not only the inline box) and bring the confirm
                // box into view: the radio still shows the selection, so
                // without this it looks saved until the next page load.
                Messaging.showError(msg);
                setLiveMessage(liveRegion, msg, 'error');
                const cBox = document.getElementById('azc-policy-confirm');
                if (cBox && typeof cBox.scrollIntoView === 'function') {
                    cBox.scrollIntoView({ block: 'center', behavior: 'smooth' });
                }
                return;
            }
            if (data && data.code === 'POLICY_CONFLICT') {
                // Stale revision — another save (this or another admin)
                // landed first. Reloading is the only honest way forward.
                const conflictMsg = msg || (window.t ? window.t('arbeitszeitcheck', 'The break rules were changed in the meantime. Reload the page and save again.') : 'Reload and save again.');
                Messaging.showError(conflictMsg);
                setLiveMessage(liveRegion, conflictMsg, 'error');
                return;
            }
            if (data && data.fields && typeof data.fields === 'object') {
                renderBreakPolicyFieldErrors(data.fields);
            }
            if (data && typeof data.field === 'string' && data.field !== '') {
                renderNamedFieldError(data.field, msg);
            }
            Messaging.showError(msg);
            setLiveMessage(liveRegion, msg, 'error');
        };
        const unlockSave = function() {
            adminSettingsSaveInflight = false;
            if (saveButton) {
                saveButton.disabled = false;
                saveButton.removeAttribute('aria-busy');
            }
        };

        // Submit (use server-generated URL for subpath compatibility). Busy
        // lock contention is retryable; a real CAS conflict is never retried
        // because that would overwrite the newer document the conflict warns about.
        const busyRetryCodes = {
            ADMIN_SETTINGS_BUSY: true,
            VAC_UNIT_MIGRATE_IN_PROGRESS: true,
        };
        const maxBusyRetries = 2;
        const busyRetryDelayMs = 700;
        const adminSettingsApiUrl = (window.ArbeitszeitCheck && window.ArbeitszeitCheck.adminSettingsApiUrl)
            || buildApiUrl('/apps/arbeitszeitcheck/api/admin/settings');
        const postSave = function(attempt) {
            Utils.ajax(adminSettingsApiUrl, {
            method: 'POST',
            data: formData,
            onSuccess: function(data) {
                unlockSave();
                if (data.success) {
                    const msg = data.message || window.ArbeitszeitCheck?.l10n?.settingsSavedSuccessfully || (window.t ? window.t('arbeitszeitcheck', 'Settings saved successfully') : 'Settings saved successfully');
                    Messaging.showSuccess(msg);
                    setLiveMessage(liveRegion, msg, 'success');
                    if (data.settings && data.settings.country) {
                        form.setAttribute('data-initial-country', String(data.settings.country).toUpperCase());
                    }
                    // Reset the policy inline-confirm after a successful save.
                    const confirmBox = document.getElementById('azc-policy-confirm');
                    const confirmInput = document.getElementById('breakPolicyConfirm');
                    if (confirmBox) { confirmBox.hidden = true; }
                    if (confirmInput) { confirmInput.checked = false; }
                    // Advance the CAS tokens so the next save from this page
                    // carries the fresh revisions, not the rendered ones.
                    const revInput = document.getElementById('breakPolicyRevision');
                    if (revInput && data.settings && data.settings.breakPolicy
                        && data.settings.breakPolicy.revision !== undefined) {
                        revInput.value = String(data.settings.breakPolicy.revision);
                    }
                    const adminRevInput = document.getElementById('adminSettingsRevision');
                    if (adminRevInput && data.settings && typeof data.settings.adminSettingsRevision === 'string') {
                        adminRevInput.value = data.settings.adminSettingsRevision;
                    }
                    const wfRevInput = form.querySelector('[name="workforcePolicyRevision"]');
                    if (wfRevInput && data.settings && data.settings.workforcePolicy
                        && data.settings.workforcePolicy.revision !== undefined) {
                        wfRevInput.value = String(data.settings.workforcePolicy.revision);
                    }
                } else {
                    handleFailurePayload(data);
                }
            },
            onError: function(error) {
                const code = (error && error.data && error.data.code)
                    || (error && error.code)
                    || '';
                if (busyRetryCodes[code] && attempt < maxBusyRetries) {
                    const retryMsg = window.ArbeitszeitCheck?.l10n?.settingsBusyRetrying
                        || (window.t ? window.t('arbeitszeitcheck', 'Still busy — trying again…') : 'Still busy — trying again…');
                    setLiveMessage(liveRegion, retryMsg, null);
                    window.setTimeout(function() {
                        postSave(attempt + 1);
                    }, busyRetryDelayMs * (attempt + 1));
                    return;
                }
                unlockSave();
                if (error && error.data && typeof error.data === 'object' && error.data.success === false) {
                    handleFailurePayload(error.data);
                    return;
                }
                const msg = window.ArbeitszeitCheck?.l10n?.errorSavingSettings || (window.t ? window.t('arbeitszeitcheck', 'An error occurred while saving settings') : 'An error occurred while saving settings');
                Messaging.showError(msg);
                setLiveMessage(liveRegion, msg, 'error');
            }
        });
        };
        postSave(0);
    }

    /**
     * Searchable user picker for month reopen (GET /api/admin/users?picker=1).
     */
    function initMonthReopenUserPicker() {
        const search = Utils.$('#monthClosureReopenUserSearch');
        const hidden = Utils.$('#monthClosureReopenUserId');
        const list = Utils.$('#monthClosureReopenUserListbox');
        // Single-topic settings pages (e.g. outlook-subscription) omit month-closure
        // controls — skip quietly instead of surfacing a misleading user-search error.
        if (!search || !hidden || !list) {
            return;
        }

        const initPicker = window.ArbeitszeitCheck && window.ArbeitszeitCheck.initAdminUserPicker;
        const baseUrl = window.ArbeitszeitCheck && window.ArbeitszeitCheck.adminUsersListUrl;
        const l10n = window.ArbeitszeitCheck && window.ArbeitszeitCheck.l10n ? window.ArbeitszeitCheck.l10n : {};
        if (typeof initPicker !== 'function' || !baseUrl) {
            Messaging && Messaging.showError && Messaging.showError(
                l10n.monthReopenSearchUnavailable || l10n.searchError || 'Employee search is unavailable. Reload the page.'
            );
            return;
        }
        monthReopenPicker = initPicker({
            hiddenSelector: '#monthClosureReopenUserId',
            searchSelector: '#monthClosureReopenUserSearch',
            listSelector: '#monthClosureReopenUserListbox',
            wrapSelector: '#month-reopen-picker',
            statusSelector: '#monthClosureReopenUserStatus',
            searchUrl: baseUrl,
            limit: 20,
            minQueryLength: 2,
            idPrefix: 'month-reopen-user',
            l10n: l10n,
        });
        if (!monthReopenPicker) {
            Messaging && Messaging.showError && Messaging.showError(
                l10n.monthReopenSearchUnavailable || l10n.searchError || 'Employee search is unavailable. Reload the page.'
            );
        }
    }

    /**
     * Admin: reopen a finalized calendar month for an employee (revision-safe closure).
     */
    async function handleMonthReopen() {
        const userEl = Utils.$('#monthClosureReopenUserId');
        const yearEl = Utils.$('#monthClosureReopenYear');
        const monthEl = Utils.$('#monthClosureReopenMonth');
        const reasonEl = Utils.$('#monthClosureReopenReason');
        const live = Utils.$('#monthClosureReopenLive');
        const btn = Utils.$('#monthClosureReopenBtn');
        const l10n = window.ArbeitszeitCheck && window.ArbeitszeitCheck.l10n ? window.ArbeitszeitCheck.l10n : {};
        const userId = (monthReopenPicker && typeof monthReopenPicker.getUserId === 'function')
            ? monthReopenPicker.getUserId()
            : (userEl && userEl.value ? String(userEl.value).trim() : '');
        const reason = reasonEl && reasonEl.value ? String(reasonEl.value).trim() : '';
        const year = yearEl ? parseInt(String(yearEl.value), 10) : NaN;
        const month = monthEl ? parseInt(String(monthEl.value), 10) : NaN;

        if (!userId || !reason || !Number.isInteger(year) || !Number.isInteger(month)) {
            Messaging.showError(l10n.monthReopenFillAll || 'Please select an employee, and enter year, month, and a reason.');
            return;
        }
        if (year < 1970 || year > 2100 || month < 1 || month > 12) {
            Messaging.showError(window.t ? window.t('arbeitszeitcheck', 'Invalid month') : 'Invalid month');
            return;
        }
        const confirmMsg = l10n.monthReopenConfirm || 'Reopen this finalized month?';
        const confirmed = await Utils.confirmDestructiveAction({
            title: l10n.monthReopenConfirmTitle || 'Reopen month',
            message: confirmMsg,
            confirmLabel: l10n.monthReopenConfirmAction || 'Reopen',
            variant: 'destructive',
        });
        if (!confirmed) {
            return;
        }
        const url = window.ArbeitszeitCheck && window.ArbeitszeitCheck.monthClosureReopenUrl;
        if (!url) {
            return;
        }
        if (btn) {
            btn.disabled = true;
        }
        if (live) {
            live.textContent = '';
        }
        Utils.ajax(url, {
            method: 'POST',
            data: { userId: userId, year: year, month: month, reason: reason },
            onSuccess: function (data) {
                if (data && data.success) {
                    const ok = l10n.monthReopenSuccess || 'Month reopened.';
                    Messaging.showSuccess(ok);
                    if (live) {
                        live.textContent = ok;
                    }
                    if (monthReopenPicker && typeof monthReopenPicker.clear === 'function') {
                        monthReopenPicker.clear();
                    } else {
                        const searchEl = Utils.$('#monthClosureReopenUserSearch');
                        if (userEl) {
                            userEl.value = '';
                        }
                        if (searchEl) {
                            searchEl.value = '';
                        }
                    }
                    if (reasonEl) {
                        reasonEl.value = '';
                    }
                } else {
                    Messaging.showError((data && data.error) ? data.error : 'Error');
                }
                if (btn) {
                    btn.disabled = false;
                }
            },
            onError: function (err) {
                const msg = (err && err.error) ? err.error : ((err && err.message) ? err.message : 'Error');
                Messaging.showError(msg);
                if (live) {
                    live.textContent = msg;
                }
                if (btn) {
                    btn.disabled = false;
                }
            }
        });
    }

    /**
     * Validate form data
     */
    function validateForm(data, liveRegion) {
        const fail = function (msg, focusId) {
            Messaging.showError(msg);
            setLiveMessage(liveRegion, msg, 'error');
            if (focusId) {
                const el = document.getElementById(focusId);
                if (el) {
                    el.focus();
                }
            }
            return false;
        };

        if (data.maxDailyHours !== undefined && (data.maxDailyHours < 1 || data.maxDailyHours > 24)) {
            return fail(
                window.ArbeitszeitCheck?.l10n?.maxDailyHoursRange || (window.t && window.t('arbeitszeitcheck', 'Maximum daily hours must be between 1 and 24')) || 'Maximum daily hours must be between 1 and 24',
                'maxDailyHours'
            );
        }

        if (data.minRestPeriod !== undefined && (data.minRestPeriod < 1 || data.minRestPeriod > 24)) {
            return fail(
                window.ArbeitszeitCheck?.l10n?.minRestPeriodRange || (window.t && window.t('arbeitszeitcheck', 'Minimum rest period must be between 1 and 24 hours')) || 'Minimum rest period must be between 1 and 24 hours',
                'minRestPeriod'
            );
        }

        if (data.defaultWorkingHours !== undefined && (data.defaultWorkingHours < 1 || data.defaultWorkingHours > 24)) {
            return fail(
                window.ArbeitszeitCheck?.l10n?.defaultWorkingHoursRange || (window.t && window.t('arbeitszeitcheck', 'Default working hours must be between 1 and 24')) || 'Default working hours must be between 1 and 24',
                'defaultWorkingHours'
            );
        }

        if (data.retentionPeriod !== undefined && (data.retentionPeriod < 1 || data.retentionPeriod > 10)) {
            return fail(
                window.ArbeitszeitCheck?.l10n?.retentionPeriodRange || (window.t && window.t('arbeitszeitcheck', 'Retention period must be between 1 and 10 years')) || 'Retention period must be between 1 and 10 years',
                'retentionPeriod'
            );
        }

        if (data.offlineStampMaxPastHours !== undefined && (data.offlineStampMaxPastHours < 24 || data.offlineStampMaxPastHours > 72)) {
            return fail(
                window.ArbeitszeitCheck?.l10n?.offlineStampMaxPastHoursRange || (window.t && window.t('arbeitszeitcheck', 'Offline stamp retention must be between 24 and 72 hours')) || 'Offline stamp retention must be between 24 and 72 hours',
                'offlineStampMaxPastHours'
            );
        }

        if (data.vacationCarryoverExpiryMonth !== undefined && (data.vacationCarryoverExpiryMonth < 1 || data.vacationCarryoverExpiryMonth > 12)) {
            return fail(
                window.ArbeitszeitCheck?.l10n?.carryoverMonthRange || (window.t && window.t('arbeitszeitcheck', 'Carryover expiry month must be between 1 and 12')) || 'Carryover expiry month must be between 1 and 12',
                'vacationCarryoverExpiryMonth'
            );
        }
        if (data.vacationCarryoverExpiryDay !== undefined && (data.vacationCarryoverExpiryDay < 1 || data.vacationCarryoverExpiryDay > 31)) {
            return fail(
                window.ArbeitszeitCheck?.l10n?.carryoverDayRange || (window.t && window.t('arbeitszeitcheck', 'Carryover expiry day must be between 1 and 31')) || 'Carryover expiry day must be between 1 and 31',
                'vacationCarryoverExpiryDay'
            );
        }

        if (data.monthClosureGraceDaysAfterEom !== undefined && (data.monthClosureGraceDaysAfterEom < 0 || data.monthClosureGraceDaysAfterEom > 90)) {
            return fail(
                window.ArbeitszeitCheck?.l10n?.monthClosureGraceDaysRange || (window.t && window.t('arbeitszeitcheck', 'Grace days after month end must be between 0 and 90')) || 'Grace days after month end must be between 0 and 90',
                'monthClosureGraceDaysAfterEom'
            );
        }

        if (data.clockStampingEnabled !== undefined || data.manualTimeEntryEnabled !== undefined) {
            if (!data.clockStampingEnabled && !data.manualTimeEntryEnabled) {
                return fail(
                    window.ArbeitszeitCheck?.l10n?.timeCaptureAtLeastOneOrg || (window.t && window.t('arbeitszeitcheck', 'Enable clock in/out or manual time entries — at least one method is required for the organisation.')) || 'Enable clock in/out or manual time entries — at least one method is required for the organisation.',
                    'clockStampingEnabled'
                );
            }
        }

        const capRaw = data.vacationCarryoverMaxDays;
        if (capRaw !== undefined && capRaw !== null && String(capRaw).trim() !== '') {
            const cap = parseFloat(String(capRaw).replace(',', '.'));
            if (!Number.isFinite(cap) || cap < 0 || cap > 366) {
                return fail(
                    window.ArbeitszeitCheck?.l10n?.maxCarryoverDaysRange || (window.t && window.t('arbeitszeitcheck', 'Maximum carryover days must be empty (unlimited) or between 0 and 366')) || 'Maximum carryover days must be empty (unlimited) or between 0 and 366',
                    'vacationCarryoverMaxDays'
                );
            }
        }

        return true;
    }

    /**
     * Validate individual field
     */
    function validateField(field) {
        const normalized = String(field.value || '').trim().replace(/\s+/g, '').replace(',', '.');
        const value = Number(normalized);
        const min = parseFloat(field.getAttribute('min'));
        const max = parseFloat(field.getAttribute('max'));

        if (isNaN(value) || value < min || value > max) {
            let msg = window.ArbeitszeitCheck?.l10n?.valueBetweenMinMax;
            if (msg) {
                msg = msg.replace('{min}', String(min)).replace('{max}', String(max));
            } else {
                msg = window.t ? window.t('arbeitszeitcheck', 'Value must be between {min} and {max}', {min: String(min), max: String(max)}) : 'Value must be between ' + min + ' and ' + max;
            }
            Validation.showFieldError(field, msg);
            return false;
        } else {
            Validation.clearFieldError(field);
            return true;
        }
    }

    // Initialize on DOM ready
    if (typeof window !== 'undefined') {
        window.__ArbeitszeitCheckAdminSettingsTestables = {
            handleMonthReopen: handleMonthReopen,
        };
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

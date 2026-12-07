(function () {
	'use strict';

	const Utils = window.ArbeitszeitCheckUtils || {};
	const Messaging = window.ArbeitszeitCheckMessaging || {};
	const state = {
		limit: 25,
		offset: 0,
		total: 0,
		lastFilters: null,
		loading: false,
		pendingReload: false,
		countBeforeLoad: '',
		dateLocale: window.ArbeitszeitCheck?.dateLocale || document.documentElement.lang || undefined,
	};

	function t(key, fallback, vars) {
		const bundle = window.ArbeitszeitCheck?.l10n || {};
		const value = bundle[key];
		if (value !== undefined && value !== '') {
			if (vars && typeof vars === 'object') {
				return String(value).replace(/\{(\w+)\}/g, (_, name) => (
					Object.prototype.hasOwnProperty.call(vars, name) ? String(vars[name]) : '{' + name + '}'
				));
			}
			return value;
		}
		const msgid = fallback || key;
		if (typeof window.t === 'function') {
			return window.t('arbeitszeitcheck', msgid, vars || {});
		}
		if (vars && typeof vars === 'object') {
			return String(msgid).replace(/\{(\w+)\}/g, (_, name) => (
				Object.prototype.hasOwnProperty.call(vars, name) ? String(vars[name]) : '{' + name + '}'
			));
		}
		return msgid;
	}

	/** Plural-aware translate (Nextcloud window.n replaces %n). */
	function n(singular, plural, count) {
		const c = Number.isFinite(Number(count)) ? Number(count) : 0;
		if (typeof window.n === 'function') {
			return window.n('arbeitszeitcheck', singular, plural, c);
		}
		return String(c === 1 ? singular : plural).replace('%n', String(c));
	}

	function formatHours(value) {
		if (value === null || value === undefined || value === '') {
			return '-';
		}
		const num = Number(value);
		if (Number.isNaN(num)) {
			return '-';
		}
		if (window.ArbeitszeitCheckUtils && typeof window.ArbeitszeitCheckUtils.formatHours === 'function') {
			return window.ArbeitszeitCheckUtils.formatHours(num);
		}
		return String(Math.round(num * 100) / 100);
	}

	function formatBreaks(entry) {
		if (Array.isArray(entry.breaks) && entry.breaks.length > 0) {
			return entry.breaks.map((b) => {
				const s = formatDateTime(b.start || b.start_time, 'time');
				const e = formatDateTime(b.end || b.end_time, 'time');
				return s + '–' + e;
			}).join(', ');
		}
		if (entry.breakStartTime && entry.breakEndTime) {
			return formatDateTime(entry.breakStartTime, 'time') + '–' + formatDateTime(entry.breakEndTime, 'time');
		}
		return formatHours(entry.breakDurationHours) + ' h';
	}

	function formatDateTime(iso, mode) {
		if (!iso) {
			return '-';
		}
		const api = window.ArbeitszeitCheckTime;
		if (api) {
			if (mode === 'date') {
				const ymd = String(iso).slice(0, 10);
				if (/^\d{4}-\d{2}-\d{2}$/.test(ymd)) {
					const parsed = api.parseYmd(ymd);
					return parsed ? api.formatDate(parsed) : '-';
				}
				return api.formatDate(iso) || '-';
			}
			return api.formatTime(iso) || '-';
		}
		if (Utils.formatTime && Utils.formatDate) {
			return mode === 'date'
				? (Utils.formatDate(iso, 'DD.MM.YYYY') || '-')
				: (Utils.formatTime(iso) || '-');
		}
		return '-';
	}

	function escapeHtml(value) {
		if (value === null || value === undefined) {
			return '';
		}
		const div = document.createElement('div');
		div.textContent = String(value);
		return div.innerHTML;
	}

	function setLoading(isLoading) {
		state.loading = isLoading;
		const results = document.querySelector('.manager-scope-page__results');
		if (results) {
			results.setAttribute('aria-busy', isLoading ? 'true' : 'false');
		}
		const submitBtn = document.getElementById('employee-time-entries-submit');
		const clearBtn = document.getElementById('employee-time-entries-clear');
		if (submitBtn) {
			submitBtn.disabled = isLoading;
			submitBtn.setAttribute('aria-disabled', isLoading ? 'true' : 'false');
		}
		if (clearBtn) {
			clearBtn.disabled = isLoading;
		}
		const countEl = document.getElementById('employee-time-entries-count');
		if (!countEl) {
			return;
		}
		if (isLoading) {
			state.countBeforeLoad = countEl.textContent;
			countEl.textContent = t('Loading...', 'Loading...');
		}
	}

	function clearFilterFieldErrors() {
		const form = document.getElementById('employee-time-entries-filter-form');
		if (!form) {
			return;
		}
		form.querySelectorAll('[aria-invalid="true"]').forEach((el) => {
			el.removeAttribute('aria-invalid');
		});
		const errorEl = document.getElementById('employee-time-entries-filter-error');
		setFilterErrorText(errorEl, '');
	}

	function setFilterErrorText(errorEl, message) {
		if (!errorEl) {
			return;
		}
		const inner = errorEl.querySelector('.azc-callout__text');
		if (inner) {
			inner.textContent = message;
		} else {
			errorEl.textContent = message;
		}
		errorEl.hidden = !message;
	}

	function setFilterError(message, focusId) {
		const errorEl = document.getElementById('employee-time-entries-filter-error');
		setFilterErrorText(errorEl, message);
		if (message && focusId) {
			const focusEl = document.getElementById(focusId);
			if (focusEl) {
				focusEl.setAttribute('aria-invalid', 'true');
				focusEl.focus();
			}
		}
	}

	function resolveLoadErrorFocus(error) {
		const fromHandler = window.ArbeitszeitCheck?.handleManagerListApiError?.(error, {
			picker: employeeFilterPicker,
			searchSelector: '#employee-filter-search',
			clearButtonSelector: '#employee-filter-clear',
			searchFocusId: 'employee-filter-search',
		});
		if (fromHandler) {
			return fromHandler;
		}
		if (error?.status === 400) {
			return 'start-date-filter';
		}
		return null;
	}

	function europeanToYmd(value) {
		if (!value || !/^\d{2}\.\d{2}\.\d{4}$/.test(value)) {
			return '';
		}
		const parts = String(value).split('.');
		return parts[2] + '-' + parts[1] + '-' + parts[0];
	}

	function parseEuropeanDate(value) {
		if (!value || !/^\d{2}\.\d{2}\.\d{4}$/.test(value)) {
			return null;
		}
		const parts = String(value).split('.');
		const date = new Date(
			parseInt(parts[2], 10),
			parseInt(parts[1], 10) - 1,
			parseInt(parts[0], 10)
		);
		if (
			date.getFullYear() !== parseInt(parts[2], 10)
			|| date.getMonth() !== parseInt(parts[1], 10) - 1
			|| date.getDate() !== parseInt(parts[0], 10)
		) {
			return null;
		}
		return date;
	}

	function validateFilters(filters) {
		clearFilterFieldErrors();
		const employeeCheck = window.ArbeitszeitCheck?.validateManagerFilterEmployeeSelection?.(
			employeeFilterPicker,
			'#employee-filter-search',
			'#employee-filter-id'
		);
		if (employeeCheck && !employeeCheck.valid) {
			setFilterError(employeeCheck.message, employeeCheck.focusId);
			return { valid: false };
		}
		if (!filters.startDate || !filters.endDate) {
			const message = t('Please select start and end date.', 'Please select start and end date.');
			setFilterError(message, !filters.startDate ? 'start-date-filter' : 'end-date-filter');
			return { valid: false };
		}
		const startParsed = parseEuropeanDate(filters.startDate);
		const endParsed = parseEuropeanDate(filters.endDate);
		if (!startParsed || !endParsed) {
			const message = t(
				'Invalid date format. Please use dd.mm.yyyy (e.g., 15.01.2024).',
				'Invalid date format. Please use dd.mm.yyyy (e.g., 15.01.2024).'
			);
			setFilterError(message, !startParsed ? 'start-date-filter' : 'end-date-filter');
			return { valid: false };
		}
		if (startParsed > endParsed) {
			const message = t(
				'Invalid date range. The start date must be before the end date.',
				'Invalid date range. The start date must be before the end date.'
			);
			setFilterError(message, 'start-date-filter');
			return { valid: false };
		}
		const dp = window.ArbeitszeitCheckDatepicker;
		const toISO = dp && typeof dp.convertEuropeanToISO === 'function'
			? dp.convertEuropeanToISO
			: europeanToYmd;
		const startISO = toISO(filters.startDate);
		const endISO = toISO(filters.endDate);
		if (!/^\d{4}-\d{2}-\d{2}$/.test(startISO) || !/^\d{4}-\d{2}-\d{2}$/.test(endISO)) {
			const message = t(
				'Invalid date range. Please use valid dates in YYYY-MM-DD format.',
				'Invalid date range. Please use valid dates in YYYY-MM-DD format.'
			);
			setFilterError(message, 'start-date-filter');
			return { valid: false };
		}
		const maxDays = Number(window.ArbeitszeitCheck?.maxManagerListDateRangeDays) || 365;
		const spanDays = Math.round((endParsed.getTime() - startParsed.getTime()) / 86400000) + 1;
		if (spanDays > maxDays) {
			const message = t('dateRangeTooLong', 'Date range must not exceed %d days. Please narrow the range.')
				.replace('%d', String(maxDays));
			setFilterError(message, 'start-date-filter');
			return { valid: false };
		}
		return { valid: true, startISO, endISO };
	}

	function setResultsPanel(options) {
		const emptyEl = document.getElementById('employee-time-entries-empty');
		const tableWrap = document.getElementById('employee-time-entries-table-wrap');
		const body = document.getElementById('employee-time-entries-body');
		if (!emptyEl || !tableWrap) {
			return;
		}
		const title = options?.title || '';
		const text = options?.text || '';
		const showTable = options?.showTable === true;

		if (showTable) {
			emptyEl.classList.add('visually-hidden');
			tableWrap.classList.remove('visually-hidden');
			return;
		}

		emptyEl.classList.remove('visually-hidden');
		tableWrap.classList.add('visually-hidden');
		const pagerNav = document.getElementById('employee-time-entries-pager');
		if (pagerNav) {
			pagerNav.hidden = true;
		}
		if (body) {
			body.innerHTML = '';
		}
		const titleEl = emptyEl.querySelector('.azc-empty-state__title')
			|| emptyEl.querySelector('.empty-state__title');
		const desc = emptyEl.querySelector('.azc-empty-state__text')
			|| emptyEl.querySelector('.empty-state__description');
		if (titleEl && title) {
			titleEl.textContent = title;
		}
		if (desc) {
			desc.textContent = text;
		}
	}

	function setEmpty(title, text) {
		setResultsPanel({
			title: title || t('Select filters first', 'Select filters first'),
			text: text || t('Choose a date range to load entries.', 'Choose a date range to load entries.'),
		});
	}

	function setLoadingResultsPanel() {
		setResultsPanel({
			title: t('Loading results…', 'Loading results…'),
			text: t('Loading...', 'Loading...'),
		});
	}

	function workLocationCellHtml(location) {
		const builtin = {
			home: t('workLocationHome', 'Home office'),
			external: t('workLocationExternal', 'External appointment'),
			office: t('workLocationOffice', 'Office'),
		};
		const catalog = window.ArbeitszeitCheckWorkLocationCatalog;
		const label = typeof location === 'string' && location !== ''
			? (catalog ? catalog.labelFor(location, builtin[location] || null) : (builtin[location] || location))
			: '';
		if (location === 'home') {
			return `<span class="badge badge--info azc-work-location-badge">${escapeHtml(label)}</span>`;
		}
		if (location === 'external') {
			return `<span class="badge badge--neutral azc-work-location-badge">${escapeHtml(label)}</span>`;
		}
		if (typeof location === 'string' && location !== '') {
			// office + catalog-defined codes: plain label (raw code for unknown).
			return `<span class="text-muted">${escapeHtml(label)}</span>`;
		}
		return `<span class="text-muted" aria-label="${escapeHtml(t('workLocationUnspecified', 'Not specified'))}">—</span>`;
	}

	function timeEntryStatusLabel(status) {
		switch (status) {
			case 'active':
				return t('timeEntryStatusActive', 'Clocked In');
			case 'break':
				return t('timeEntryStatusBreak', 'On Break');
			case 'paused':
				return t('timeEntryStatusPaused', 'Paused');
			case 'completed':
				return t('timeEntryStatusCompleted', 'Completed');
			case 'pending_approval':
				return t('timeEntryStatusPendingApproval', 'Pending Approval');
			case 'rejected':
				return t('timeEntryStatusRejected', 'Rejected');
			default:
				return '';
		}
	}

	function statusBadgeHtml(status) {
		const label = timeEntryStatusLabel(status) || status || '-';
		const variant = Utils.badgeVariantForTimeEntryStatus
			? Utils.badgeVariantForTimeEntryStatus(status)
			: 'secondary';
		if (Utils.renderBadgeHtml) {
			return Utils.renderBadgeHtml(label, variant);
		}
		return `<span class="badge badge--${escapeHtml(variant)}">${escapeHtml(label)}</span>`;
	}

	/**
	 * Marker for sessions the system closed at the planned end of day —
	 * managers must see at a glance that the end was not stamped by the
	 * employee. Unknown endedReason values render nothing (never the raw key).
	 */
	function autoClockOutBadgeHtml(endedReason) {
		if (endedReason !== 'auto_planned_end') {
			return '';
		}
		const title = t('Automatically clocked out at the scheduled end of day — please review', 'Automatically clocked out at the scheduled end of day — please review');
		const label = t('Automatic', 'Automatic');
		return ` <span class="badge badge--info azc-auto-clockout-badge" title="${escapeHtml(title)}" aria-label="${escapeHtml(title)}">${escapeHtml(label)}</span>`;
	}

	function renderEntries(entries) {
		const body = document.getElementById('employee-time-entries-body');
		const emptyEl = document.getElementById('employee-time-entries-empty');
		const tableWrap = document.getElementById('employee-time-entries-table-wrap');
		if (!body || !emptyEl || !tableWrap) {
			return;
		}

		if (!entries.length) {
			setResultsPanel({
				title: t('No matching time entries', 'No matching time entries'),
				text: t('No entries found for the selected filters.', 'No entries found for the selected filters.'),
			});
			body.innerHTML = '';
			return;
		}

		body.innerHTML = entries.map((entry) => {
			const canCorrect = entry.status === 'completed';
			const canClockOut = ['active', 'break', 'paused'].indexOf(entry.status) !== -1;
			const summaryPayload = {
				userId: entry.userId || null,
				projectCheckProjectId: entry.projectCheckProjectId || null,
				status: entry.status || null,
				startTime: entry.displayStartTime || entry.startTime || null,
				endTime: entry.displayEndTime || entry.endTime || null,
				breaks: entry.displayBreaks || entry.breaks || null,
				minBreakMinutes: entry.minBreakMinutes,
				workLocation: entry.workLocation || null,
			};
			const summaryJson = Utils.encodeAttributeJson(summaryPayload);
			const correctButton = canCorrect
				? `<button type="button" class="azc-btn azc-btn--secondary azc-icon-btn btn-manager-correct" data-entry-id="${escapeHtml(String(entry.id))}" data-entry-updated="${escapeHtml(entry.updatedAt || '')}" data-entry-summary="${summaryJson}" aria-label="${escapeHtml(t('Correct time entry', 'Correct time entry'))}" title="${escapeHtml(t('Correct', 'Correct'))}">${(window.AzcCatalog && window.AzcCatalog.render) ? window.AzcCatalog.render('edit') : ''}</button>`
				: '';
			const clockOutButton = canClockOut
				? `<button type="button" class="azc-btn azc-btn--secondary btn-manager-clockout" data-entry-id="${escapeHtml(String(entry.id))}" data-entry-updated="${escapeHtml(entry.updatedAt || '')}" data-entry-summary="${summaryJson}" data-suggested-clockout="${escapeHtml(entry.suggestedClockOut || '')}">${escapeHtml(t('clockOutSession', 'Clock out'))}</button>`
				: '';
			const actionCell = (correctButton || clockOutButton)
				? correctButton + clockOutButton
				: '<span class="text-muted">–</span>';
			const td = (label, html, cls = '') => Utils.responsiveTd
				? Utils.responsiveTd(label, html, cls)
				: `<td${cls ? ` class="${cls}"` : ''}>${html}</td>`;
			return [
				'<tr>',
				td(t('Name', 'Name'), escapeHtml(entry.displayName || entry.userId || '-')),
				td(t('Date', 'Date'), escapeHtml(formatDateTime(entry.startTime, 'date'))),
				td(t('Start', 'Start'), escapeHtml(formatDateTime(entry.startTime, 'time'))),
				td(t('End', 'End'), escapeHtml(formatDateTime(entry.endTime, 'time'))),
				td(t('Working Hours', 'Working Hours'), escapeHtml(
					// Counted basis wins when the server emits it (spec B) —
					// the clamp is accounting-only; the raw stamp stays in the
					// Start column.
					formatHours(entry.counted_paid_duration_hours != null ? entry.counted_paid_duration_hours : (entry.paidDurationHours != null ? entry.paidDurationHours : entry.workingDurationHours))
					+ (entry.clamped === true && entry.counted_start
						? ` (${t('counted from', 'counted from')} ${formatDateTime(entry.counted_start, 'time')})`
						: '')
					+ (Number(entry.paidBreakSeconds || 0) >= 30
						? ` (${t('net', 'net')} ${formatHours(entry.workingDurationHours)} · ${t('paid break', 'paid break')} ${Math.round(Number(entry.paidBreakSeconds) / 60)}m)`
						: '')
				)),
				td(t('Break', 'Break'), escapeHtml(formatBreaks(entry))),
				td(t('Status', 'Status'), statusBadgeHtml(entry.status) + autoClockOutBadgeHtml(entry.endedReason)),
				td(t('Location', 'Location'), workLocationCellHtml(entry.workLocation)),
				td(t('Description', 'Description'), escapeHtml(entry.description || t('No description', 'No description')), 'description-cell'),
				td(t('Actions', 'Actions'), `<div class="azc-table-actions" role="group" aria-label="${escapeHtml(t('Actions', 'Actions'))}">${actionCell}</div>`, 'actions-cell'),
				'</tr>',
			].join('');
		}).join('');

		setResultsPanel({ showTable: true });
	}

	function updatePagination() {
		// Design-system table pager (remote mode): the pack paints total,
		// size select and the numbered page list from server truth.
		const nav = document.getElementById('employee-time-entries-pager');
		const pager = window.AzcTablePager;
		if (!nav || !pager || typeof pager.update !== 'function') {
			return;
		}
		pager.update(nav, {
			page: Math.floor(state.offset / state.limit) + 1,
			pages: Math.max(1, Math.ceil(state.total / state.limit)),
			total: state.total,
			perPage: state.limit,
		});
	}

	function updateCount() {
		const countEl = document.getElementById('employee-time-entries-count');
		if (!countEl) {
			return;
		}
		if (state.total <= 0 && !state.lastFilters) {
			countEl.textContent = '';
			state.countBeforeLoad = '';
			return;
		}
		const text = n('1 entry', '%n entries', state.total);
		countEl.textContent = text;
		state.countBeforeLoad = text;
	}

	let employeeFilterPicker = null;

	function syncEmployeeFilterPicker(employees) {
		if (!employeeFilterPicker || !Array.isArray(employees)) {
			return;
		}
		const selectedId = employeeFilterPicker.getUserId();
		if (!selectedId) {
			return;
		}
		const match = employees.find((employee) => employee.userId === selectedId);
		if (match) {
			employeeFilterPicker.setSelection(match.userId, match.displayName || match.userId);
		}
	}

	function initEmployeeFilterPicker() {
		const initPicker = window.ArbeitszeitCheck?.initManagerScopedEmployeePicker;
		if (!initPicker || !document.getElementById('employee-filter-search')) {
			return;
		}
		employeeFilterPicker = initPicker({
			hiddenSelector: '#employee-filter-id',
			searchSelector: '#employee-filter-search',
			listSelector: '#employee-filter-listbox',
			wrapSelector: '#employee-filter-wrap',
			statusSelector: '#employee-filter-status',
			clearButtonSelector: '#employee-filter-clear',
			idPrefix: 'employee-filter',
			allowAll: true,
		});
	}

	function readFiltersFromForm() {
		const form = document.getElementById('employee-time-entries-filter-form');
		if (!form) {
			return null;
		}
		const formData = new FormData(form);
		const startEl = document.getElementById('start-date-filter');
		const endEl = document.getElementById('end-date-filter');
		const hiddenEl = document.getElementById('employee-filter-id');
		return {
			employeeId: String(formData.get('employee_id') || hiddenEl?.value || '').trim(),
			startDate: String(formData.get('start_date') || startEl?.value || '').trim(),
			endDate: String(formData.get('end_date') || endEl?.value || '').trim(),
			status: String(formData.get('status') || '').trim(),
		};
	}

	function buildQuery(filters, isoDates) {
		const startISO = isoDates?.startISO || europeanToYmd(filters.startDate);
		const endISO = isoDates?.endISO || europeanToYmd(filters.endDate);
		const params = new URLSearchParams();
		params.set('startDate', startISO);
		params.set('endDate', endISO);
		params.set('limit', String(state.limit));
		params.set('offset', String(state.offset));
		if (filters.employeeId) {
			params.set('employeeId', filters.employeeId);
		}
		if (filters.status) {
			params.set('status', filters.status);
		}
		return params.toString();
	}

	function loadEntries() {
		if (typeof Utils.ajax !== 'function') {
			const message = t('Could not load employee time entries.', 'Could not load employee time entries.');
			setFilterError(message);
			Messaging?.showError?.(message);
			setEmpty(t('Check your filters', 'Check your filters'), message);
			return;
		}

		const filters = readFiltersFromForm();
		if (!filters) {
			return;
		}

		const validation = validateFilters(filters);
		if (!validation.valid) {
			state.lastFilters = null;
			const message = document.getElementById('employee-time-entries-filter-error')
				?.querySelector('.azc-callout__text')?.textContent
				|| t('Choose a date range to load entries.', 'Choose a date range to load entries.');
			setEmpty(t('Check your filters', 'Check your filters'), message);
			updateCount();
			updatePagination();
			return;
		}

		if (state.loading) {
			// Queue the newest intent instead of dropping it: an in-flight
			// auto-load must not swallow a submitted filter change.
			state.pendingReload = true;
			return;
		}

		state.lastFilters = filters;
		setLoading(true);
		setLoadingResultsPanel();
		const query = buildQuery(filters, validation);
		const ajaxPromise = Utils.ajax(`/apps/arbeitszeitcheck/api/manager/employee-time-entries?${query}`, {
			method: 'GET',
			onSuccess: (data) => {
				try {
					if (!data || data.success === false) {
						const message = data?.error || t('Could not load employee time entries.', 'Could not load employee time entries.');
						setFilterError(message);
						Messaging?.showError?.(message);
						setEmpty(t('Check your filters', 'Check your filters'), message);
						state.total = 0;
						updateCount();
						updatePagination();
						return;
					}

					if (data.requiresFilters) {
						const message = t('Please select start and end date.', 'Please select start and end date.');
						setFilterError(
							message,
							!filters.startDate ? 'start-date-filter' : 'end-date-filter'
						);
						state.lastFilters = null;
						state.total = 0;
						setEmpty(t('Check your filters', 'Check your filters'), message);
						updateCount();
						updatePagination();
						return;
					}

					clearFilterFieldErrors();
					state.total = Number(data.total || 0);
					const entries = Array.isArray(data.entries) ? data.entries : [];
					if (entries.length === 0 && state.total > 0 && state.offset >= state.total) {
						// Deep-linked or shrunken result set: the requested page
						// no longer exists — clamp to the last real page and
						// refetch through the queue (state.loading is still set).
						state.offset = Math.max(0, (Math.ceil(state.total / state.limit) - 1) * state.limit);
						state.pendingReload = true;
						return;
					}
					syncEmployeeFilterPicker(Array.isArray(data.employees) ? data.employees : []);
					renderEntries(entries);
					updateCount();
					state.countBeforeLoad = document.getElementById('employee-time-entries-count')?.textContent || '';
					updatePagination();
				} catch (err) {
					state.total = 0;
					const message = err?.message || t('Could not load employee time entries.', 'Could not load employee time entries.');
					setFilterError(message);
					Messaging?.showError?.(message);
					setEmpty(t('Check your filters', 'Check your filters'), message);
					updateCount();
					updatePagination();
				}
			},
			onError: (error) => {
				state.total = 0;
				const message = error?.error || error?.message || t('Could not load employee time entries.', 'Could not load employee time entries.');
				const focusId = resolveLoadErrorFocus(error);
				setFilterError(message, focusId);
				Messaging?.showError?.(message);
				setEmpty(t('Check your filters', 'Check your filters'), message);
				updateCount();
				updatePagination();
			},
		});
		const finishLoad = () => {
			setLoading(false);
			if (state.pendingReload) {
				state.pendingReload = false;
				loadEntries();
			}
		};
		if (ajaxPromise && typeof ajaxPromise.finally === 'function') {
			ajaxPromise.finally(finishLoad);
		} else {
			finishLoad();
		}
	}

	function bindPagination() {
		// Remote-mode table pager: the host owns the limit/offset fetch,
		// the pack paints total, size select and pages via update().
		const nav = document.getElementById('employee-time-entries-pager');
		if (!nav) {
			return;
		}
		const pagerSizes = (window.AzcTablePager && Array.isArray(window.AzcTablePager.SIZES))
			? window.AzcTablePager.SIZES
			: [10, 25, 50, 100];
		const urlParams = new URLSearchParams(window.location.search);
		const urlSize = Number(urlParams.get('te_per_page'));
		if (pagerSizes.includes(urlSize)) {
			state.limit = urlSize;
		}
		const urlPage = Number(urlParams.get('te_page'));
		if (Number.isInteger(urlPage) && urlPage > 1) {
			state.offset = (urlPage - 1) * state.limit;
		}
		nav.__goTo = (page, size) => {
			if (state.loading) {
				return;
			}
			if (pagerSizes.includes(Number(size))) {
				state.limit = Number(size);
			}
			state.offset = Math.max(0, (Math.max(1, Number(page) || 1) - 1) * state.limit);
			loadEntries();
		};
	}

	function bindForm() {
		const form = document.getElementById('employee-time-entries-filter-form');
		const clearBtn = document.getElementById('employee-time-entries-clear');
		if (!form || !clearBtn) {
			return;
		}

		form.addEventListener('submit', (event) => {
			event.preventDefault();
			state.offset = 0;
			loadEntries();
		});

		clearBtn.addEventListener('click', () => {
			if (state.loading) {
				return;
			}
			form.reset();
			clearFilterFieldErrors();
			setDefaultDateRange(true);
			const searchEl = document.getElementById('employee-filter-search');
			if (searchEl) {
				searchEl.focus();
			}
			state.offset = 0;
			state.lastFilters = null;
			state.countBeforeLoad = '';
			if (employeeFilterPicker) {
				employeeFilterPicker.clear();
			}
			// Reset returns to the auto-loaded default view — same content
			// as the initial page state.
			loadEntries();
		});

		form.querySelectorAll('#start-date-filter, #end-date-filter').forEach((input) => {
			input.addEventListener('change', clearFilterFieldErrors);
		});
	}

	function toEuropeanDateString(date) {
		const day = String(date.getDate()).padStart(2, '0');
		const month = String(date.getMonth() + 1).padStart(2, '0');
		const year = date.getFullYear();
		return `${day}.${month}.${year}`;
	}

	function setDefaultDateRange(force) {
		const startInput = document.getElementById('start-date-filter');
		const endInput = document.getElementById('end-date-filter');
		if (!startInput || !endInput) {
			return;
		}

		if (!force && (startInput.value || endInput.value)) {
			return;
		}

		const api = window.ArbeitszeitCheckTime;
		if (api) {
			const endYmd = api.todayYmd();
			const endParsed = api.parseYmd(endYmd);
			if (endParsed) {
				const startParsed = new Date(endParsed);
				startParsed.setMonth(startParsed.getMonth() - 1);
				startInput.value = Utils.formatDate
					? Utils.formatDate(startParsed, 'DD.MM.YYYY')
					: toEuropeanDateString(startParsed);
				endInput.value = Utils.formatDate
					? Utils.formatDate(endParsed, 'DD.MM.YYYY')
					: toEuropeanDateString(endParsed);
				return;
			}
		}
		const today = new Date();
		const oneMonthAgo = new Date(today);
		oneMonthAgo.setMonth(oneMonthAgo.getMonth() - 1);
		startInput.value = toEuropeanDateString(oneMonthAgo);
		endInput.value = toEuropeanDateString(today);
	}



	function isoDatePart(iso) {
		return typeof iso === 'string' && iso.length >= 10 ? iso.slice(0, 10) : '';
	}

	function isoTimePart(iso) {
		return typeof iso === 'string' && iso.length >= 16 ? iso.slice(11, 16) : '';
	}

	function nowDateTimeParts() {
		const now = new Date();
		const pad = (v) => String(v).padStart(2, '0');
		return {
			date: now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate()),
			time: pad(now.getHours()) + ':' + pad(now.getMinutes()),
		};
	}

	function openClockOutDialog(button) {
		if (!Utils.ajax) {
			Messaging?.showError?.(t('clockOutFailed', 'The session could not be closed.'));
			return;
		}
		const MgrCorrection = window.ArbeitszeitCheckManagerCorrection;
		const entryId = button.getAttribute('data-entry-id');
		const updatedAt = button.getAttribute('data-entry-updated') || '';
		const summary = MgrCorrection ? MgrCorrection.parseEntrySummary(button.getAttribute('data-entry-summary')) : null;
		if (!entryId || !summary) {
			Messaging?.showError?.(t('correctionErrorLoadEntry', 'Could not load the stored times for this entry. Please reload the page and try again.'));
			return;
		}
		if (!updatedAt) {
			Messaging?.showError?.(t('clockOutMissingVersion', 'The current entry version is missing. Reload the list and try again.'));
			return;
		}
		const suggested = button.getAttribute('data-suggested-clockout') || '';
		const nowParts = nowDateTimeParts();
		const suggestedPast = suggested && new Date(suggested).getTime() <= Date.now();
		const initialDate = suggestedPast ? isoDatePart(suggested) : (isoDatePart(summary.startTime) === nowParts.date ? nowParts.date : (isoDatePart(summary.startTime) || nowParts.date));
		const initialTime = suggestedPast ? isoTimePart(suggested) : nowParts.time;
		const Datepicker = window.ArbeitszeitCheckDatepicker;
		const isoToEuropean = (iso) => (Datepicker && typeof Datepicker.convertISOToEuropean === 'function')
			? Datepicker.convertISOToEuropean(iso)
			: (iso && /^\d{4}-\d{2}-\d{2}$/.test(iso) ? iso.split('-').reverse().join('.') : '');
		const europeanToIso = (value) => {
			const raw = String(value || '').trim();
			if (Datepicker && typeof Datepicker.convertEuropeanToISO === 'function') {
				return Datepicker.convertEuropeanToISO(raw);
			}
			if (/^\d{4}-\d{2}-\d{2}$/.test(raw)) {
				return raw;
			}
			const match = raw.match(/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/);
			return match ? `${match[3]}-${match[2].padStart(2, '0')}-${match[1].padStart(2, '0')}` : '';
		};
		const modalId = 'manager-clockout-entry-' + entryId;
		document.getElementById(modalId)?.remove();
		const esc = (v) => Utils.escapeHtml ? Utils.escapeHtml(String(v ?? '')) : String(v ?? '');
		const employee = button.closest('tr')?.querySelector('td')?.textContent || summary.userId || '';
		const dateLabel = formatDateTime(summary.startTime, 'date');
		const statusLabel = timeEntryStatusLabel(summary.status);
		const metadataRow = (label, value) => {
			const text = String(value ?? '').trim();
			return text !== '' ? `<dt>${esc(label)}</dt><dd>${esc(text)}</dd>` : '';
		};
		const suggestionNote = suggestedPast
			? t('clockOutSuggestedEnd', 'The end time is a suggestion. Correct it if it does not match the real end of work.')
			: t('clockOutNoSuggestedEnd', 'No reliable end-time suggestion is available. Enter the real end of work.');
		const titleId = modalId + '-title';
		const dialog = document.createElement('dialog');
		dialog.id = modalId;
		dialog.className = 'azc-dialog modal--md manager-clockout-dialog';
		dialog.setAttribute('aria-labelledby', titleId);
		dialog.innerHTML = [
			`<h2 id="${esc(titleId)}" class="azc-dialog__title">${esc(t('clockOutSessionTitle', 'Clock out open session'))}</h2>`,
			'<div class="azc-dialog__body">',
			`<p class="form-help">${esc(t('clockOutSessionIntro', 'Close the forgotten session at the truthful end time. The employee is notified and the reason is written to the audit log.'))}</p>`,
			`<p class="form-help">${esc(suggestionNote)}</p>`,
			'<dl class="manager-clockout-dialog__meta">',
			metadataRow(t('clockOutEmployee', 'Employee'), employee),
			metadataRow(t('Date', 'Date'), dateLabel),
			metadataRow(t('clockOutStatus', 'Status'), statusLabel),
			'</dl>',
			`<div class="azc-filter-field"><label class="azc-filter-field__label" for="mgr-clockout-date-${esc(entryId)}">${esc(t('clockOutDate', 'End date'))}</label><div class="azc-filter-field__control"><input id="mgr-clockout-date-${esc(entryId)}" class="form-input datepicker-input" type="text" value="${esc(isoToEuropean(initialDate))}" inputmode="numeric" autocomplete="off" spellcheck="false" pattern="\\d{2}\\.\\d{2}\\.\\d{4}" placeholder="${esc(t('dd.mm.yyyy', 'dd.mm.yyyy'))}" required></div></div>`,
			`<div class="azc-filter-field"><span class="azc-filter-field__label" id="mgr-clockout-time-label-${esc(entryId)}">${esc(t('clockOutTime', 'End time'))}</span><div class="azc-filter-field__control"><div class="azc-timepicker" data-azc-timepicker data-required="1" data-label-id="mgr-clockout-time-label-${esc(entryId)}" data-hour-label="${esc(t('endHour', 'End hour'))}" data-minute-label="${esc(t('endMinute', 'End minute'))}" data-open-label="${esc(t('chooseEndTime', 'Choose end time'))}" data-hours-label="${esc(t('timeHours', 'Hours'))}" data-minutes-label="${esc(t('timeMinutes', 'Minutes'))}" data-done-label="${esc(t('timeDone', 'Done'))}" data-not-set-label="${esc(t('timeNotSet', 'Not set'))}"><input type="hidden" id="mgr-clockout-time-${esc(entryId)}" value="${esc(initialTime)}" required></div></div></div>`,
			`<div class="manager-clockout-preview" id="mgr-clockout-preview-${esc(entryId)}" aria-live="polite"></div>`,
			`<div class="azc-filter-field"><label class="azc-filter-field__label" for="mgr-clockout-reason-${esc(entryId)}">${esc(t('clockOutReason', 'Reason (min. 10 characters)'))}</label><div class="azc-filter-field__control"><textarea id="mgr-clockout-reason-${esc(entryId)}" class="form-input" rows="4" minlength="10" maxlength="2000" required></textarea><p class="azc-field-error" id="mgr-clockout-error-${esc(entryId)}" role="alert" hidden></p></div></div>`,
			'</div>',
			'<footer class="azc-dialog__actions">',
			`<button type="button" class="azc-btn azc-btn--secondary btn-mgr-clockout-cancel">${esc(t('Cancel', 'Cancel'))}</button>`,
			`<button type="button" class="azc-btn azc-btn--primary btn-mgr-clockout-submit">${esc(t('clockOutSubmit', 'Clock out session'))}</button>`,
			'</footer>',
		].join('');
		document.body.appendChild(dialog);

		const cancelBtn = dialog.querySelector('.btn-mgr-clockout-cancel');
		const submitBtn = dialog.querySelector('.btn-mgr-clockout-submit');
		const errorEl = dialog.querySelector('#mgr-clockout-error-' + entryId);
		const previewEl = dialog.querySelector('#mgr-clockout-preview-' + entryId);
		const dateEl = dialog.querySelector('#mgr-clockout-date-' + entryId);
		const timeEl = dialog.querySelector('#mgr-clockout-time-' + entryId);
		const reasonEl = dialog.querySelector('#mgr-clockout-reason-' + entryId);
		if (Datepicker && typeof Datepicker.initializeDatepicker === 'function' && dateEl) {
			Datepicker.initializeDatepicker(dateEl, { openOnFocus: false });
		}
		if (window.ArbeitszeitCheckTimePicker && typeof window.ArbeitszeitCheckTimePicker.initInRoot === 'function') {
			window.ArbeitszeitCheckTimePicker.initInRoot(dialog);
		}
		let previewSequence = 0;
		let previewTimer = null;
		let previewValid = false;

		const formatHours = (hours) => {
			if (!Number.isFinite(hours)) {
				return '—';
			}
			return hours.toFixed(2) + ' h';
		};
		const closeDialog = () => {
			if (previewTimer) {
				clearTimeout(previewTimer);
			}
			previewSequence += 1;
			if (dialog.open) {
				if (typeof dialog.close === 'function') {
					dialog.close();
				} else {
					dialog.removeAttribute('open');
				}
			}
			dialog.remove();
		};
		const dateIsoValue = () => europeanToIso(dateEl?.value || '');
		const localEndIso = () => `${dateIsoValue()}T${timeEl.value}:00`;
		const renderClientPreview = () => {
			previewValid = false;
			if (!previewEl || !dateEl.value || !timeEl.value) {
				if (previewEl) {
					previewEl.textContent = t('clockOutPreviewWaiting', 'Enter an end date and time to check the consequences.');
				}
				return false;
			}
			const start = new Date(summary.startTime);
			const end = new Date(localEndIso());
			if (!Number.isFinite(start.getTime()) || !Number.isFinite(end.getTime()) || end.getTime() <= start.getTime()) {
				previewEl.innerHTML = `<div class="azc-callout azc-callout--warning">${esc(t('clockOutPreviewInvalid', 'The end must be after the start of the session.'))}</div>`;
				return false;
			}
			const grossHours = (end.getTime() - start.getTime()) / 3600000;
			let breakHours = 0;
			if (Array.isArray(summary.breaks)) {
				summary.breaks.forEach((breakPart) => {
					const bs = new Date(breakPart.start || '');
					const be = new Date(breakPart.end || '');
					if (Number.isFinite(bs.getTime()) && Number.isFinite(be.getTime()) && be > bs) {
						breakHours += (be.getTime() - bs.getTime()) / 3600000;
					}
				});
			}
			const netHours = Math.max(0, grossHours - breakHours);
			const padDate = (n) => String(n).padStart(2, '0');
			const startLocalDate = `${start.getFullYear()}-${padDate(start.getMonth() + 1)}-${padDate(start.getDate())}`;
			const crossesMidnight = startLocalDate !== dateIsoValue();
			const midnightWarning = crossesMidnight
				? `<p class="form-help"><strong>${esc(t('clockOutCrossesMidnight', 'This close crosses midnight. Check the date carefully.'))}</strong></p>`
				: '';
			previewEl.innerHTML = [
				'<div class="azc-callout azc-callout--info">',
				`<p><strong>${esc(t('clockOutPreviewTitle', 'Consequence preview'))}</strong></p>`,
				`<p data-clockout-duration>${esc(t('clockOutPreviewDuration', 'Duration before automatic break adjustments: {gross} gross, {net} counted after recorded breaks.').replace('{gross}', formatHours(grossHours)).replace('{net}', formatHours(netHours)))}</p>`,
				midnightWarning,
				`<p class="form-help" data-clockout-server-state>${esc(t('clockOutPreviewChecking', 'Checking server-side constraints…'))}</p>`,
				'</div>',
			].join('');
			return true;
		};
		const refreshServerPreview = () => {
			const sequence = ++previewSequence;
			if (!renderClientPreview()) {
				return;
			}
			Utils.ajax('/apps/arbeitszeitcheck/api/manager/time-entries/' + entryId + '/clock-out', {
				method: 'POST',
				data: {
					endTime: localEndIso(),
					dryRun: '1',
					expectedUpdatedAt: updatedAt,
				},
				onSuccess: (data) => {
					if (sequence !== previewSequence || !document.body.contains(dialog)) {
						return;
					}
					if (data && data.success && data.preview) {
						previewValid = true;
						const durationEl = previewEl.querySelector('[data-clockout-duration]');
						if (durationEl) {
							durationEl.textContent = t('clockOutPreviewDuration', 'Duration before automatic break adjustments: {gross} gross, {net} counted after recorded breaks.')
								.replace('{gross}', formatHours(Number(data.preview.gross_hours)))
								.replace('{net}', formatHours(Number(data.preview.net_before_automatic_break_hours)));
						}
						const stateEl = previewEl.querySelector('[data-clockout-server-state]');
						if (stateEl) {
							stateEl.textContent = t('clockOutPreviewServerOk', 'Server check passed. Automatic break rules may still adjust the final counted duration.');
						}
						if (data.preview.crosses_midnight && !previewEl.textContent.includes(t('clockOutCrossesMidnight', 'This close crosses midnight. Check the date carefully.'))) {
							const warning = document.createElement('p');
							warning.className = 'form-help';
							const strong = document.createElement('strong');
							strong.textContent = t('clockOutCrossesMidnight', 'This close crosses midnight. Check the date carefully.');
							warning.appendChild(strong);
							previewEl.querySelector('.azc-callout')?.appendChild(warning);
						}
					} else {
						const stateEl = previewEl.querySelector('[data-clockout-server-state]');
						if (stateEl) {
							stateEl.textContent = (data && data.error) || t('clockOutFailed', 'The session could not be closed.');
						}
					}
				},
				onError: (err) => {
					if (sequence !== previewSequence || !document.body.contains(dialog)) {
						return;
					}
					const stateEl = previewEl.querySelector('[data-clockout-server-state]');
					if (stateEl) {
						stateEl.textContent = err?.error || err?.data?.error || t('clockOutFailed', 'The session could not be closed.');
					}
				},
			});
		};
		const schedulePreview = () => {
			previewValid = false;
			if (previewTimer) {
				clearTimeout(previewTimer);
			}
			previewTimer = setTimeout(refreshServerPreview, 350);
		};

		cancelBtn?.addEventListener('click', closeDialog);
		dialog.addEventListener('keydown', (event) => {
			if (event.key === 'Escape') {
				event.preventDefault();
				event.stopPropagation();
				closeDialog();
			}
		});
		dialog.addEventListener('cancel', () => {
			previewSequence += 1;
		});
		dateEl?.addEventListener('input', schedulePreview);
		timeEl?.addEventListener('input', schedulePreview);
		dateEl?.addEventListener('change', schedulePreview);
		timeEl?.addEventListener('change', schedulePreview);

		submitBtn?.addEventListener('click', () => {
			const date = dateIsoValue();
			const time = timeEl?.value || '';
			const reason = (reasonEl?.value || '').trim();
			if (!date || !time || reason.length < 10 || reason.length > 2000) {
				if (errorEl) {
					errorEl.textContent = t('clockOutInvalid', 'Please enter date, time, and a reason of at least 10 characters.');
					errorEl.hidden = false;
				}
				return;
			}
			if (!previewValid) {
				if (errorEl) {
					errorEl.textContent = t('clockOutPreviewRequired', 'Wait until the consequence preview has passed the server check.');
					errorEl.hidden = false;
				}
				schedulePreview();
				return;
			}
			if (errorEl) {
				errorEl.hidden = true;
			}
			submitBtn.disabled = true;
			submitBtn.setAttribute('aria-busy', 'true');
			Utils.ajax('/apps/arbeitszeitcheck/api/manager/time-entries/' + entryId + '/clock-out', {
				method: 'POST',
				data: {
					date,
					endTime: localEndIso(),
					reason,
					expectedUpdatedAt: updatedAt,
				},
				onSuccess: (data) => {
					if (data && data.success) {
						closeDialog();
						Messaging?.showSuccess?.(data.message || t('clockOutSuccess', 'Session closed. The employee was notified.'));
						document.dispatchEvent(new CustomEvent('arbeitszeitcheck:manager-entry-corrected'));
					} else {
						previewValid = false;
						Messaging?.showError?.((data && data.error) || t('clockOutFailed', 'The session could not be closed.'));
					}
				},
				onError: (err) => {
					const code = err?.data?.error_code;
					if (code === 'entry_modified' || code === 'missing_expected_updated_at') {
						closeDialog();
						document.dispatchEvent(new CustomEvent('arbeitszeitcheck:manager-entry-corrected'));
					}
					previewValid = false;
					Messaging?.showError?.(err?.error || err?.data?.error || t('clockOutFailed', 'The session could not be closed.'));
				},
			}).finally(() => {
				if (document.body.contains(dialog)) {
					submitBtn.disabled = false;
					submitBtn.removeAttribute('aria-busy');
				}
			});
		});
		if (typeof dialog.showModal === 'function') {
			dialog.showModal();
		} else {
			dialog.setAttribute('open', 'open');
		}
		dialog.querySelector('.azc-timepicker__section[data-section="hour"]')?.focus();
		schedulePreview();
	}

	function initManagerCorrectDelegation() {
		const body = document.getElementById('employee-time-entries-body');
		if (!body || body.dataset.managerCorrectBound === '1') {
			return;
		}
		body.dataset.managerCorrectBound = '1';
		body.addEventListener('click', (event) => {
			const btn = event.target.closest('.btn-manager-correct');
			if (!btn || !body.contains(btn)) {
				return;
			}
			const MgrCorrection = window.ArbeitszeitCheckManagerCorrection;
			const id = btn.getAttribute('data-entry-id');
			const updatedAt = btn.getAttribute('data-entry-updated') || '';
			const summary = MgrCorrection
				? MgrCorrection.parseEntrySummary(btn.getAttribute('data-entry-summary'))
				: null;
			if (!id || !MgrCorrection) {
				return;
			}
			if (!summary) {
				const message = t(
					'correctionErrorLoadEntry',
					'Could not load the stored times for this entry. Please reload the page and try again.'
				);
				Messaging?.showError?.(message);
				return;
			}
			MgrCorrection.open(id, updatedAt, summary);
		});
		body.addEventListener('click', (event) => {
			const btn = event.target.closest('.btn-manager-clockout');
			if (!btn || !body.contains(btn)) {
				return;
			}
			openClockOutDialog(btn);
		});
	}


	function init() {
		if (window.ArbeitszeitCheckWorkLocationCatalog) {
			window.ArbeitszeitCheckWorkLocationCatalog.prefetch();
		}
		initEmployeeFilterPicker();
		initManagerCorrectDelegation();
		setDefaultDateRange(false);
		bindForm();
		bindPagination();
		updatePagination();
		document.addEventListener('arbeitszeitcheck:manager-entry-corrected', loadEntries);
		document.addEventListener('arbeitszeitcheck:manager-entry-created', loadEntries);
		// Default range (last month) is prefilled — load it without
		// requiring a first explicit Show click.
		loadEntries();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();

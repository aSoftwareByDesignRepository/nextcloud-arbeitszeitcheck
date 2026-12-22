/**
 * Team planning page (FM-05): month grid of team absences + vacation wishes.
 * Data: GET /api/team-planning/absences — server already whitelists fields
 * per scope; this view only renders what it is given.
 */

(function () {
	'use strict';

	function t(msgid) {
		return typeof window !== 'undefined' && typeof window.t === 'function'
			? window.t('arbeitszeitcheck', msgid)
			: msgid;
	}

	function escapeHtml(s) {
		return String(s == null ? '' : s)
			.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;').replace(/'/g, '&#039;');
	}

	function ymd(date) {
		const m = String(date.getMonth() + 1).padStart(2, '0');
		const d = String(date.getDate()).padStart(2, '0');
		return date.getFullYear() + '-' + m + '-' + d;
	}

	function parseYmd(s) {
		const p = String(s || '').slice(0, 10).split('-');
		return p.length === 3 ? new Date(+p[0], +p[1] - 1, +p[2]) : null;
	}

	const root = document.getElementById('tp-root');
	if (!root || root.dataset.enabled !== '1') {
		return;
	}

	const apiUrl = root.dataset.apiUrl;
	const gridEl = document.getElementById('tp-grid');
	const cardsEl = document.getElementById('tp-cards');
	const emptyEl = document.getElementById('tp-empty');
	const pagerEl = document.getElementById('tp-pager');
	const statusEl = document.getElementById('tp-status');
	const monthLabelEl = document.getElementById('tp-month-label');
	const personField = document.getElementById('tp-filter-person-field');
	const personInput = document.getElementById('tp-filter-person');
	const statusInput = document.getElementById('tp-filter-status');
	const typeInput = document.getElementById('tp-filter-type');

	const state = {
		month: new Date(),
		rows: [],
		page: 1,
		hasMore: false,
		scope: 'none',
		loading: false,
	};
	state.month.setDate(1);

	const MONTHS = [
		t('January'), t('February'), t('March'), t('April'), t('May'), t('June'),
		t('July'), t('August'), t('September'), t('October'), t('November'), t('December'),
	];

	function monthRange() {
		const first = new Date(state.month.getFullYear(), state.month.getMonth(), 1);
		const last = new Date(state.month.getFullYear(), state.month.getMonth() + 1, 0);
		return [ymd(first), ymd(last)];
	}

	function setStatus(msg) {
		if (statusEl) statusEl.textContent = msg || '';
	}

	async function load(page) {
		if (state.loading) return;
		state.loading = true;
		gridEl.setAttribute('aria-busy', 'true');
		const [from, to] = monthRange();
		const url = apiUrl + '?from=' + from + '&to=' + to + '&page=' + page;
		const res = await window.AzcApi.fetch(url);
		state.loading = false;
		gridEl.setAttribute('aria-busy', 'false');
		if (!res.ok) {
			setStatus(res.error || t('Could not load the team calendar.'));
			gridEl.innerHTML = '<div class="calendar-error" role="alert"><p>' + escapeHtml(res.error || t('Could not load the team calendar.')) + '</p></div>';
			return;
		}
		const data = res.data || {};
		state.scope = data.scope || 'none';
		state.hasMore = data.hasMore === true;
		state.page = data.page || page;
		const batch = Array.isArray(data.absences) ? data.absences : [];
		state.rows = page === 1 ? batch : state.rows.concat(batch);
		render();
	}

	/**
	 * Type filter options come from the rows the server already whitelisted:
	 * manager rows carry the real type label, peer rows only the privacy label.
	 * Deriving the options from the payload means the filter can never reveal a
	 * type the caller is not allowed to see.
	 */
	function syncTypeOptions() {
		if (!typeInput) return;
		const current = typeInput.value;
		const labels = [];
		state.rows.forEach((row) => {
			const label = String(row.typeLabel || '');
			if (label && labels.indexOf(label) === -1) labels.push(label);
		});
		const existing = Array.prototype.slice.call(typeInput.options, 1).map((o) => o.value);
		if (existing.length !== labels.length || existing.some((v, i) => v !== labels[i])) {
			while (typeInput.options.length > 1) typeInput.remove(1);
			labels.forEach((label) => {
				const opt = document.createElement('option');
				opt.value = label;
				opt.textContent = label;
				typeInput.appendChild(opt);
			});
		}
		if (labels.indexOf(current) !== -1) typeInput.value = current;
	}

	function passesFilters(row) {
		const person = (personInput && personInput.value || '').trim().toLowerCase();
		if (person && String(row.displayName || '').toLowerCase().indexOf(person) === -1) {
			return false;
		}
		const statusClass = statusInput ? statusInput.value : '';
		if (statusClass && row.statusClass !== statusClass) {
			return false;
		}
		const typeLabel = typeInput ? typeInput.value : '';
		if (typeLabel && String(row.typeLabel || '') !== typeLabel) {
			return false;
		}
		return true;
	}

	function statusLabel(statusClass) {
		if (statusClass === 'approved') return t('Approved');
		if (statusClass === 'pending') return t('Requested');
		if (statusClass === 'planned') return t('Vacation wish');
		return statusClass;
	}

	function render() {
		monthLabelEl.textContent = MONTHS[state.month.getMonth()] + ' ' + state.month.getFullYear();
		syncTypeOptions();

		const rows = state.rows.filter(passesFilters);
		const isPeer = state.scope === 'peer';
		if (personField) {
			// Peer scope shows displayName only — name filter still applies.
			personField.hidden = false;
		}

		if (rows.length === 0) {
			gridEl.innerHTML = '';
			cardsEl.innerHTML = '';
			emptyEl.hidden = false;
			pagerEl.hidden = true;
			setStatus(t('No absences or vacation wishes in this month.'));
			return;
		}
		emptyEl.hidden = true;
		pagerEl.hidden = !state.hasMore;

		// Group by person, preserving server order (already userId,startDate,id).
		const people = [];
		const byPerson = new Map();
		rows.forEach((row) => {
			const key = isPeer ? String(row.displayName) : String(row.userId || row.displayName);
			if (!byPerson.has(key)) {
				byPerson.set(key, []);
				people.push({ key, name: String(row.displayName || row.userId || '') });
			}
			byPerson.get(key).push(row);
		});

		const daysInMonth = new Date(state.month.getFullYear(), state.month.getMonth() + 1, 0).getDate();
		const todayYmd = ymd(new Date());
		const monthStart = new Date(state.month.getFullYear(), state.month.getMonth(), 1);
		const monthEnd = new Date(state.month.getFullYear(), state.month.getMonth() + 1, 0);

		let html = '<table class="tp-grid__table" role="grid" aria-readonly="true" aria-labelledby="tp-grid-title"><thead><tr role="row">';
		html += '<th class="tp-grid__person-head" scope="col" role="columnheader" tabindex="-1">' + escapeHtml(t('Person')) + '</th>';
		for (let d = 1; d <= daysInMonth; d++) {
			const dayDate = new Date(state.month.getFullYear(), state.month.getMonth(), d);
			const weekend = dayDate.getDay() === 0 || dayDate.getDay() === 6;
			html += '<th class="tp-grid__day' + (weekend ? ' tp-grid__day--weekend' : '') + (ymd(dayDate) === todayYmd ? ' tp-grid__day--today' : '') + '" scope="col" role="columnheader" tabindex="-1" aria-label="' + escapeHtml(ymd(dayDate)) + '">' + d + '</th>';
		}
		html += '</tr></thead><tbody>';

		people.forEach((person) => {
			html += '<tr role="row"><th class="tp-grid__person" scope="row" role="rowheader" tabindex="-1">' + escapeHtml(person.name) + '</th>';
			// day -> list of rows covering it
			const cover = new Map();
			byPerson.get(person.key).forEach((row) => {
				const start = parseYmd(row.startDate);
				const end = parseYmd(row.endDate);
				if (!start || !end) return;
				const from = start < monthStart ? monthStart : start;
				const to = end > monthEnd ? monthEnd : end;
				for (let d = new Date(from); d <= to; d.setDate(d.getDate() + 1)) {
					const k = d.getDate();
					if (!cover.has(k)) cover.set(k, []);
					cover.get(k).push(row);
				}
			});
			for (let d = 1; d <= daysInMonth; d++) {
				const dayRows = cover.get(d) || [];
				if (dayRows.length === 0) {
					html += '<td class="tp-grid__cell" role="gridcell" tabindex="-1"></td>';
					continue;
				}
				html += '<td class="tp-grid__cell" role="gridcell" tabindex="-1">';
				dayRows.slice(0, 2).forEach((row) => {
					const cls = 'tp-chip--' + (row.statusClass === 'approved' || row.statusClass === 'pending' || row.statusClass === 'planned' ? row.statusClass : 'pending');
					const title = person.name + ': ' + row.typeLabel + ', ' + statusLabel(row.statusClass) + ', ' + row.startDate + ' – ' + row.endDate;
					html += '<span class="tp-chip ' + cls + '" title="' + escapeHtml(title) + '" aria-label="' + escapeHtml(title) + '"></span>';
				});
				if (dayRows.length > 2) {
					html += '<span class="tp-chip-more" title="' + escapeHtml(t('More entries on this day')) + '">+' + (dayRows.length - 2) + '</span>';
				}
				html += '</td>';
			}
			html += '</tr>';
		});
		html += '</tbody></table>';
		gridEl.innerHTML = html;
		wireGridNav();

		// Mobile card list (CSS shows it <768px, grid hides).
		let cards = '';
		people.forEach((person) => {
			cards += '<section class="azc-card tp-card" aria-label="' + escapeHtml(person.name) + '">';
			cards += '<h4 class="tp-card__name">' + escapeHtml(person.name) + '</h4><ul class="tp-card__list">';
			byPerson.get(person.key).forEach((row) => {
				const cls = 'tp-chip--' + (row.statusClass === 'approved' || row.statusClass === 'pending' || row.statusClass === 'planned' ? row.statusClass : 'pending');
				cards += '<li class="tp-card__item"><span class="tp-chip ' + cls + '" aria-hidden="true"></span>'
					+ '<span class="tp-card__dates">' + escapeHtml(row.startDate) + ' – ' + escapeHtml(row.endDate) + '</span>'
					+ '<span class="tp-card__type">' + escapeHtml(row.typeLabel) + '</span>'
					+ '<span class="badge badge--' + (row.statusClass === 'approved' ? 'success' : row.statusClass === 'planned' ? 'secondary' : 'warning') + '">' + escapeHtml(statusLabel(row.statusClass)) + '</span></li>';
			});
			cards += '</ul></section>';
		});
		cardsEl.innerHTML = cards;

		setStatus(t('Team calendar updated.'));
	}

	// Roving tabindex (WAI-ARIA grid pattern): one tab stop, arrows + Home/End
	// move across headers and day cells. Cells announce via their labels.
	function wireGridNav() {
		const table = gridEl.querySelector('.tp-grid__table');
		if (!table) return;
		const first = table.querySelector('th, td');
		if (first) first.setAttribute('tabindex', '0');
		table.addEventListener('keydown', function (e) {
			const cell = e.target.closest('th, td');
			if (!cell || !table.contains(cell)) return;
			const row = cell.parentElement;
			const rowCells = row.children;
			const tableRows = table.querySelectorAll('tr');
			const r = Array.prototype.indexOf.call(tableRows, row);
			const c = Array.prototype.indexOf.call(rowCells, cell);
			let nr = r;
			let nc = c;
			if (e.key === 'ArrowRight') nc = c + 1;
			else if (e.key === 'ArrowLeft') nc = c - 1;
			else if (e.key === 'ArrowDown') nr = r + 1;
			else if (e.key === 'ArrowUp') nr = r - 1;
			else if (e.key === 'Home') nc = 0;
			else if (e.key === 'End') nc = rowCells.length - 1;
			else return;
			e.preventDefault();
			if (nr < 0 || nr >= tableRows.length) return;
			const targetCells = tableRows[nr].children;
			if (nc < 0 || nc >= targetCells.length) return;
			const next = targetCells[nc];
			cell.setAttribute('tabindex', '-1');
			next.setAttribute('tabindex', '0');
			next.focus();
		});
	}

	document.getElementById('tp-prev-month').addEventListener('click', function () {
		state.month.setMonth(state.month.getMonth() - 1);
		state.page = 1;
		load(1);
	});
	document.getElementById('tp-next-month').addEventListener('click', function () {
		state.month.setMonth(state.month.getMonth() + 1);
		state.page = 1;
		load(1);
	});
	document.getElementById('tp-load-more').addEventListener('click', function () {
		load(state.page + 1);
	});
	document.getElementById('tp-filter-reset').addEventListener('click', function () {
		if (personInput) personInput.value = '';
		if (statusInput) statusInput.value = '';
		if (typeInput) typeInput.value = '';
		render();
	});
	if (personInput) personInput.addEventListener('input', render);
	if (statusInput) statusInput.addEventListener('change', render);
	if (typeInput) typeInput.addEventListener('change', render);

	load(1);
})();

/**
 * Urlaubswünsche card (FM-06): create / submit ("Request now") / delete.
 * Server enforces flag, limits and ownership — this layer only wires the
 * controls and reloads so the card + calendar stay consistent.
 *
 * Submit and delete go through one native <dialog> confirmation (D8): focus
 * is trapped, Escape closes, and focus returns to the triggering button.
 * When the org requires a substitute for vacation, the submit dialog offers
 * the team-member picker so the conversion cannot dead-end on a server error
 * (D9).
 */

(function () {
	'use strict';

	function t(msgid) {
		return typeof window !== 'undefined' && typeof window.t === 'function'
			? window.t('arbeitszeitcheck', msgid)
			: msgid;
	}

	const card = document.getElementById('azc-wishes');
	if (!card || !window.AzcApi) {
		return;
	}
	const apiBase = card.dataset.apiBase;
	if (!apiBase) {
		return;
	}

	const errorEl = document.getElementById('azc-wish-error');
	function showError(msg) {
		if (errorEl) {
			errorEl.textContent = msg;
			errorEl.hidden = !msg;
		}
	}

	async function run(action, fn) {
		showError('');
		const res = await fn();
		if (!res.ok) {
			showError(res.error || t('Something went wrong. Please try again.'));
			return;
		}
		// Reload so the wishes card, absence list and stats stay in sync.
		window.location.reload();
	}

	/* ── Confirmation dialog (submit / delete) ─────────────────────── */
	const dlg = document.getElementById('azc-wish-confirm');
	const dlgTitle = document.getElementById('azc-wish-confirm-title');
	const dlgBody = document.getElementById('azc-wish-confirm-body');
	const dlgOk = document.getElementById('azc-wish-confirm-ok');
	const dlgCancel = document.getElementById('azc-wish-confirm-cancel');
	const subField = document.getElementById('azc-wish-substitute-field');
	const subSelect = document.getElementById('azc-wish-substitute');
	const subError = document.getElementById('azc-wish-substitute-error');
	const subStatus = document.getElementById('azc-wish-substitute-status');
	const substituteRequired = card.dataset.substituteRequired === '1';
	const colleaguesUrl = card.dataset.colleaguesUrl || '';
	let pending = null;
	let colleaguesLoaded = false;

	function fillSubstituteOptions(users) {
		if (!subSelect) return;
		const currentUserId = (window.ArbeitszeitCheck && window.ArbeitszeitCheck.currentUserId) || '';
		(users || []).forEach(function (u) {
			if (!u || !u.userId || u.userId === currentUserId) return;
			const opt = document.createElement('option');
			opt.value = u.userId;
			opt.textContent = u.displayName || u.display_name || u.userId;
			subSelect.appendChild(opt);
		});
	}

	function loadColleagues() {
		if (colleaguesLoaded || !colleaguesUrl || !subSelect) return;
		colleaguesLoaded = true;
		if (subStatus) subStatus.textContent = t('Loading team members…');
		const requestToken = (typeof OC !== 'undefined' && OC.requestToken)
			? OC.requestToken
			: ((document.querySelector('head') && document.querySelector('head').getAttribute('data-requesttoken')) || '');
		fetch(colleaguesUrl, {
			headers: { requesttoken: requestToken },
			credentials: 'same-origin',
		})
			.then(function (r) {
				return r.ok ? r.json().catch(function () { return null; }) : null;
			})
			.then(function (data) {
				if (subStatus) subStatus.textContent = '';
				fillSubstituteOptions((data && Array.isArray(data.users)) ? data.users : []);
				if (subSelect.options.length <= 1 && subStatus) {
					subStatus.textContent = t('No team members found. Add yourself to a team or group to select a substitute.');
				}
			})
			.catch(function () {
				colleaguesLoaded = false;
				if (subStatus) subStatus.textContent = t('Could not load team members. Please try again.');
			});
	}

	function openDialog(mode, btn) {
		pending = {
			mode: mode,
			id: btn.getAttribute('data-wish-id'),
			expected: btn.getAttribute('data-wish-updated') || '',
		};
		const range = btn.getAttribute('data-wish-range') || '';
		if (dlgTitle) dlgTitle.textContent = mode === 'delete' ? t('Delete this vacation wish') : t('Request now');
		if (dlgBody) dlgBody.textContent = range;
		if (dlgOk) {
			dlgOk.textContent = mode === 'delete' ? t('Delete') : t('Submit');
			dlgOk.classList.toggle('azc-btn--danger', mode === 'delete');
			dlgOk.classList.toggle('azc-btn--primary', mode !== 'delete');
		}
		if (subError) subError.hidden = true;
		if (mode === 'submit' && substituteRequired) {
			if (subField) subField.hidden = false;
			loadColleagues();
		} else {
			if (subField) subField.hidden = true;
			if (subSelect) subSelect.value = '';
		}
		if (!dlg) {
			const p = pending;
			pending = null;
			return perform(p);
		}
		if (typeof dlg.showModal === 'function') {
			dlg.showModal();
		} else {
			dlg.setAttribute('open', 'open');
		}
		// Native dialogs focus the first focusable child; send focus to the
		// decision control (picker first when it is visible).
		if (substituteRequired && mode === 'submit' && subSelect) subSelect.focus();
		else if (dlgOk) dlgOk.focus();
	}

	function closeDialog() {
		pending = null;
		if (!dlg) return;
		if (typeof dlg.close === 'function') {
			dlg.close();
		} else {
			dlg.removeAttribute('open');
		}
	}

	function perform(p) {
		if (p.mode === 'submit') {
			const body = { expectedUpdatedAt: p.expected };
			if (substituteRequired && subSelect && subSelect.value) {
				body.substitute_user_id = subSelect.value;
			}
			run('submit', () => window.AzcApi.fetch(apiBase + '/' + encodeURIComponent(p.id) + '/submit', {
				method: 'POST',
				json: body,
			}));
		} else {
			run('delete', () => window.AzcApi.fetch(apiBase + '/' + encodeURIComponent(p.id), {
				method: 'DELETE',
			}));
		}
	}

	function confirmPending() {
		if (!pending) return;
		if (pending.mode === 'submit' && substituteRequired && (!subSelect || !subSelect.value)) {
			if (subError) subError.hidden = false;
			if (subSelect) subSelect.focus();
			return;
		}
		const p = pending;
		closeDialog();
		perform(p);
	}

	if (dlgOk) dlgOk.addEventListener('click', confirmPending);
	if (dlgCancel) dlgCancel.addEventListener('click', closeDialog);
	if (dlg) dlg.addEventListener('close', function () { pending = null; });

	/* ── Create form ───────────────────────────────────────────────── */
	const form = document.getElementById('azc-wish-form');
	if (form) {
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			const start = document.getElementById('wish-start-date').value;
			const end = document.getElementById('wish-end-date').value;
			const note = document.getElementById('wish-note').value;
			if (!start || !end) {
				showError(t('Please pick a start and end date.'));
				return;
			}
			if (end < start) {
				showError(t('Start date cannot be after end date.'));
				return;
			}
			run('create', () => window.AzcApi.fetch(apiBase, {
				method: 'POST',
				json: { start_date: start, end_date: end, note: note || undefined },
			}));
		});
	}

	card.querySelectorAll('.azc-wish-submit').forEach(function (btn) {
		btn.addEventListener('click', function () { openDialog('submit', btn); });
	});

	card.querySelectorAll('.azc-wish-delete').forEach(function (btn) {
		btn.addEventListener('click', function () { openDialog('delete', btn); });
	});
})();

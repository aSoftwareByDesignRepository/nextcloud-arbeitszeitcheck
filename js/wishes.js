/**
 * Urlaubswünsche card (FM-06): create / submit ("Request now") / delete.
 * Server enforces flag, limits and ownership — this layer only wires the
 * controls and reloads so the card + calendar stay consistent.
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
		btn.addEventListener('click', function () {
			const id = btn.getAttribute('data-wish-id');
			// CAS token: server compares byte-identically against the row's
			// updatedAt — a 409 means the wish changed since render.
			const expected = btn.getAttribute('data-wish-updated') || '';
			run('submit', () => window.AzcApi.fetch(apiBase + '/' + encodeURIComponent(id) + '/submit', {
				method: 'POST',
				json: { expectedUpdatedAt: expected },
			}));
		});
	});

	card.querySelectorAll('.azc-wish-delete').forEach(function (btn) {
		btn.addEventListener('click', function () {
			const id = btn.getAttribute('data-wish-id');
			run('delete', () => window.AzcApi.fetch(apiBase + '/' + encodeURIComponent(id), {
				method: 'DELETE',
			}));
		});
	});
})();

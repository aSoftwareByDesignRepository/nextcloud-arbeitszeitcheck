/**
 * @vitest-environment jsdom
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'

const ajax = vi.fn()
const closeModal = vi.fn()

function stageDom() {
	document.body.innerHTML = `
		<section id="filter-section" style="display: none"></section>
		<form id="employee-list-filter-form"><input id="user-search" value="" /><p id="user-search-error" hidden></p></form>
		<div id="admin-users-bulk-bar" hidden>
			<span id="admin-users-bulk-count"></span>
			<button type="button" id="admin-users-bulk-apply">Apply</button>
			<button type="button" id="admin-users-bulk-clear">Clear</button>
		</div>
		<table><tbody id="users-tbody">
			<tr><td><input type="checkbox" class="admin-users-row-select" value="e2e_manager"></td></tr>
		</tbody></table>
		<input type="checkbox" id="users-select-all">
		<div id="admin-users-bulk-result" hidden></div>
		<div id="employee-list-hidden-banner" hidden><p class="admin-users-hidden-banner__text"><span class="admin-users-hidden-banner__prefix"></span></p></div>
		<div id="employee-list-truncated-banner" hidden></div>
		<p id="users-pagination-text"></p>
		<nav id="users-pager" hidden></nav>
		<button id="users-page-prev"></button>
		<button id="users-page-next"></button>
		<a id="export-users-csv" href="#"></a>
	`
}

beforeEach(() => {
	ajax.mockReset()
	closeModal.mockReset()
	stageDom()
	window.ArbeitszeitCheckUtils = {
		$: (sel) => document.querySelector(sel),
		on: (el, ev, fn) => el.addEventListener(ev, fn),
		ajax,
		escapeHtml: (value) => String(value),
		resolveUrl: (path) => path,
	}
	window.ArbeitszeitCheckComponents = {
		createModal(options) {
			const modal = document.createElement('div')
			modal.id = options.id
			modal.innerHTML = `<div class="modal-body">${options.content}</div>`
			document.body.appendChild(modal)
			return modal
		},
		openModal() {},
		closeModal,
	}
	window.ArbeitszeitCheck = {
		l10n: {},
		adminUsersConfig: {
			pageSize: 50,
			minSearchLength: 2,
			initialOffset: 0,
			initialTotal: 1,
			initialShown: 1,
			accessFilter: 'all',
			defaultFilter: 'all',
			adminTeamsUrl: '/apps/arbeitszeitcheck/admin/teams',
		},
	}
})

describe('admin users bulk-apply modal', () => {
	it('wires the Cancel button to close the modal', async () => {
		ajax.mockImplementation((url, opts) => {
			if (String(url).includes('/api/admin/working-time-models')) {
				opts.onSuccess({ models: [{ id: 5, name: 'Full time' }] })
			}
		})
		await import('./admin-users.js?bulkcancel=1')
		document.querySelector('.admin-users-row-select').checked = true
		document.querySelector('.admin-users-row-select').dispatchEvent(new Event('change'))
		document.getElementById('admin-users-bulk-apply').click()

		const modal = document.getElementById('modal-admin-users-bulk')
		expect(modal).not.toBeNull()
		const cancelBtn = modal.querySelector('[data-action="close-modal"]')
		expect(cancelBtn).not.toBeNull()
		cancelBtn.click()
		expect(closeModal).toHaveBeenCalledTimes(1)
		expect(closeModal).toHaveBeenCalledWith(modal)
	})
})

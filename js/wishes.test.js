/**
 * @vitest-environment jsdom
 *
 * D8/D9: wish submit + delete go through one native dialog confirmation, and
 * the submit dialog offers the substitute picker (with an inline pre-submit
 * error) when the org requires a substitute for vacation.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'

const UPDATED = '2026-12-01T10:00:00+00:00'

function stageDom() {
	document.body.innerHTML = `
		<section class="azc-card azc-wishes" id="azc-wishes"
			data-api-base="/apps/arbeitszeitcheck/api/wishes"
			data-substitute-required="1"
			data-colleagues-url="/apps/arbeitszeitcheck/api/colleagues">
			<p id="azc-wish-error" hidden></p>
			<ul class="azc-wishes__list">
				<li class="azc-wishes__item" data-wish-id="7">
					<button type="button" class="azc-wish-submit"
						data-wish-id="7" data-wish-updated="${UPDATED}"
						data-wish-range="01.07.2027 – 14.07.2027">Request now</button>
					<button type="button" class="azc-wish-delete"
						data-wish-id="7" data-wish-range="01.07.2027 – 14.07.2027">Delete</button>
				</li>
			</ul>
			<form id="azc-wish-form" novalidate>
				<input type="date" id="wish-start-date">
				<input type="date" id="wish-end-date">
				<input type="text" id="wish-note">
			</form>
		</section>
		<dialog id="azc-wish-confirm">
			<h2 id="azc-wish-confirm-title"></h2>
			<p id="azc-wish-confirm-body"></p>
			<div id="azc-wish-substitute-field" hidden>
				<select id="azc-wish-substitute"><option value="">No substitute</option></select>
				<p id="azc-wish-substitute-status"></p>
				<p id="azc-wish-substitute-error" hidden></p>
			</div>
			<button type="button" id="azc-wish-confirm-cancel">Cancel</button>
			<button type="button" id="azc-wish-confirm-ok">Confirm</button>
		</dialog>
	`
	if (typeof HTMLDialogElement !== 'undefined' && !HTMLDialogElement.prototype.showModal) {
		HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', 'open') }
		HTMLDialogElement.prototype.close = function () {
			this.removeAttribute('open')
			this.dispatchEvent(new Event('close'))
		}
	}
}

function flush() {
	return new Promise((resolve) => setTimeout(resolve, 0))
}

let apiFetch

beforeEach(() => {
	vi.resetModules()
	stageDom()
	delete window.location
	window.location = { reload: vi.fn() }
	window.ArbeitszeitCheck = { currentUserId: 'me' }
	apiFetch = vi.fn(() => Promise.resolve({ ok: true }))
	window.AzcApi = { fetch: apiFetch }
	global.fetch = vi.fn((url) => {
		if (String(url).includes('/api/colleagues')) {
			return Promise.resolve({
				ok: true,
				json: () => Promise.resolve({
					users: [
						{ userId: 'sub1', displayName: 'Sub One' },
						{ userId: 'me', displayName: 'Myself' },
					],
				}),
			})
		}
		return Promise.resolve({ ok: true })
	})
})

async function boot() {
	await import('./wishes.js')
	await flush()
}

describe('vacation wish dialog', () => {
	it('confirms delete through the native dialog before calling the API', async () => {
		await boot()
		document.querySelector('.azc-wish-delete').click()

		const dlg = document.getElementById('azc-wish-confirm')
		expect(dlg.hasAttribute('open')).toBe(true)
		expect(document.getElementById('azc-wish-confirm-title').textContent).toBe('Delete this vacation wish')
		expect(document.getElementById('azc-wish-confirm-body').textContent).toContain('01.07.2027')
		expect(apiFetch).not.toHaveBeenCalled()

		document.getElementById('azc-wish-confirm-ok').click()
		expect(apiFetch).toHaveBeenCalledWith('/apps/arbeitszeitcheck/api/wishes/7', { method: 'DELETE' })
	})

	it('offers the substitute picker for a submit when the type requires one', async () => {
		await boot()
		document.querySelector('.azc-wish-submit').click()
		await flush()

		expect(document.getElementById('azc-wish-confirm-title').textContent).toBe('Request now')
		expect(document.getElementById('azc-wish-substitute-field').hidden).toBe(false)
		const options = Array.from(document.getElementById('azc-wish-substitute').options).map((o) => o.value)
		expect(options).toEqual(['', 'sub1'])
	})

	it('blocks submit with an inline error when no substitute is selected', async () => {
		await boot()
		document.querySelector('.azc-wish-submit').click()
		await flush()
		document.getElementById('azc-wish-confirm-ok').click()

		expect(document.getElementById('azc-wish-substitute-error').hidden).toBe(false)
		expect(document.getElementById('azc-wish-confirm').hasAttribute('open')).toBe(true)
		expect(apiFetch).not.toHaveBeenCalled()
	})

	it('submits with the CAS token and the chosen substitute', async () => {
		await boot()
		document.querySelector('.azc-wish-submit').click()
		await flush()
		document.getElementById('azc-wish-substitute').value = 'sub1'
		document.getElementById('azc-wish-confirm-ok').click()

		expect(apiFetch).toHaveBeenCalledWith('/apps/arbeitszeitcheck/api/wishes/7/submit', {
			method: 'POST',
			json: { expectedUpdatedAt: UPDATED, substitute_user_id: 'sub1' },
		})
	})

	it('cancel closes the dialog without any API call', async () => {
		await boot()
		document.querySelector('.azc-wish-delete').click()
		document.getElementById('azc-wish-confirm-cancel').click()

		expect(document.getElementById('azc-wish-confirm').hasAttribute('open')).toBe(false)
		expect(apiFetch).not.toHaveBeenCalled()
	})
})

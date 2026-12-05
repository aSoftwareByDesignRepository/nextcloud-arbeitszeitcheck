import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

/**
 * Mutation guard: opaque proxy/HTML 400 bodies must never surface as raw HTML
 * or a bare "400" to end users (Tobias Kolberg / Kolberg Consulting report).
 */

describe('AzcApi mapApiError transport hygiene', () => {
	const longRestMessage = 'Mindestens 11 Stunden Ruhezeit zwischen Schichten erforderlich (ArbZG §5). Ihre letzte Schicht endete am 04.12.2026 um 23:30. Sie können nach 05.12.2026 10:30 wieder einstempeln (in 0.5 Stunden). Für eine kurze Unterbrechung in derselben Sitzung nutzen Sie Pause statt Ausstempeln. Vormittags- und Nachmittagsblöcke am selben Kalendertag (geteilte Arbeitszeit) sind erlaubt, wenn der vorherige Block nicht über Mitternacht lief. Dieses gesetzliche Minimum gilt immer — es lässt sich in den Einstellungen nicht ausschalten.'

	beforeEach(async () => {
		vi.resetModules()
		delete globalThis.window.AzcApi
		globalThis.window.OC = { requestToken: 'tok', L10N: {} }
		globalThis.window.t = (_app, msgid) => msgid
		await import('./api.js')
	})

	afterEach(() => {
		vi.restoreAllMocks()
		vi.unstubAllGlobals()
		delete globalThis.window.AzcApi
		delete globalThis.window.t
	})

	it('flags HTML, bare status codes, and guest-box noise as unsafe', () => {
		const api = window.AzcApi
		expect(api.isUnsafeApiErrorText('400')).toBe(true)
		expect(api.isUnsafeApiErrorText('HTTP 400 Bad Request')).toBe(true)
		expect(api.isUnsafeApiErrorText('<html><body class="guest-box">400</body></html>')).toBe(true)
		expect(api.isUnsafeApiErrorText('')).toBe(true)
		expect(api.isUnsafeApiErrorText('You cannot clock in on the selected project.')).toBe(false)
	})

	it('maps HTML 400 body to localized HTTP transport fallback', () => {
		const api = window.AzcApi
		const html = '<html><body class="body-login"><div class="empty-content">400</div></body></html>'
		const msg = api.mapApiError(html, 400)
		expect(msg).toContain('HTTP 400')
		expect(msg).not.toContain('<html')
		expect(msg).not.toBe('400')
	})

	it('still returns real business-rule JSON messages', () => {
		const api = window.AzcApi
		const msg = api.mapApiError({
			success: false,
			error: 'User is already clocked in',
			error_code: 'already_clocked_in',
		}, 400)
		expect(msg).toBe('User is already clocked in')
	})

	it('returns long structured business-rule JSON messages verbatim', () => {
		const api = window.AzcApi
		expect(longRestMessage.length).toBeGreaterThan(500)
		const msg = api.mapApiError({
			success: false,
			error: longRestMessage,
			message: longRestMessage,
			error_code: 'rest_period_required',
		}, 400)
		expect(msg).toBe(longRestMessage)
	})

	it('fetch surfaces the same long business-rule message to desklet clients', async () => {
		const api = window.AzcApi
		const payload = {
			success: false,
			error: longRestMessage,
			message: longRestMessage,
			error_code: 'rest_period_required',
		}
		vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
			ok: false,
			status: 400,
			headers: {
				get: (name) => String(name).toLowerCase() === 'content-type' ? 'application/json' : null,
			},
			json: async () => payload,
		}))

		const result = await api.fetch('/apps/arbeitszeitcheck/api/dashboard-widget/clock/in', {
			method: 'POST',
			json: {},
			silent: true,
		})

		expect(result.ok).toBe(false)
		expect(result.status).toBe(400)
		expect(result.error).toBe(longRestMessage)
	})

	it('does not surface overlong raw transport text as a user message', () => {
		const api = window.AzcApi
		const msg = api.mapApiError(`proxy noise ${'x'.repeat(600)}`, 400)
		expect(msg).toContain('HTTP 400')
		expect(msg).not.toContain('proxy noise')
	})

	it('still rejects HTML-looking structured error payloads', () => {
		const api = window.AzcApi
		const msg = api.mapApiError({
			success: false,
			error: '<html><body class="guest-box">400</body></html>',
		}, 400)
		expect(msg).toContain('HTTP 400')
		expect(msg).not.toContain('<html')
	})
})

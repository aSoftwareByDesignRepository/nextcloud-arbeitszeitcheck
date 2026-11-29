/**
 * Fetch-fallback URL normalisation in the admin user picker.
 *
 * When ArbeitszeitCheckUtils is absent the picker fetches searchUrl raw.
 * A bare '/apps/…' path 404s on Nextcloud installs without URL rewriting
 * (shared hosting), so the fetch branch must route through OC.generateUrl.
 * @vitest-environment jsdom
 */
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { afterEach, describe, expect, it, vi } from 'vitest'

const root = join(dirname(fileURLToPath(import.meta.url)), '../..')
const jsPath = join(root, 'js/common/admin-user-picker.js')

function mountPicker(searchUrl) {
	document.body.innerHTML = `
		<div id="wrap">
			<input type="hidden" id="uid">
			<input id="search" type="text">
			<div id="list" role="listbox"></div>
			<span id="status"></span>
		</div>`
	delete window.ArbeitszeitCheckUtils
	delete window.ArbeitszeitCheck
	const code = readFileSync(jsPath, 'utf8')
	// eslint-disable-next-line no-new-func
	new Function('window', 'document', code)(window, document)
	return window.ArbeitszeitCheck.initAdminUserPicker({
		hiddenSelector: '#uid',
		searchSelector: '#search',
		listSelector: '#list',
		wrapSelector: '#wrap',
		statusSelector: '#status',
		searchUrl,
		minQueryLength: 2,
	})
}

function stubFetch() {
	const spy = vi.fn().mockResolvedValue({
		json: () => Promise.resolve({ success: true, users: [] }),
	})
	vi.stubGlobal('fetch', spy)
	return spy
}

async function triggerSearch() {
	const search = document.getElementById('search')
	search.value = 'ab'
	search.dispatchEvent(new window.Event('input', { bubbles: true }))
	await vi.advanceTimersByTimeAsync(400)
}

describe('admin-user-picker fetch fallback (no Utils)', () => {
	afterEach(() => {
		vi.useRealTimers()
		vi.unstubAllGlobals()
		document.body.innerHTML = ''
	})

	it('normalises a bare /apps/ searchUrl through OC.generateUrl', async () => {
		vi.useFakeTimers()
		vi.stubGlobal('OC', {
			requestToken: 'tok',
			generateUrl: (u) => '/index.php' + u,
		})
		const fetchSpy = stubFetch()
		mountPicker('/apps/arbeitszeitcheck/api/admin/users')

		await triggerSearch()

		expect(fetchSpy).toHaveBeenCalledTimes(1)
		const calledUrl = fetchSpy.mock.calls[0][0]
		expect(calledUrl.startsWith('/index.php/apps/arbeitszeitcheck/api/admin/users')).toBe(true)
		expect(calledUrl).toContain('search=ab')
	})

	it('leaves an already-prefixed /index.php URL untouched', async () => {
		vi.useFakeTimers()
		vi.stubGlobal('OC', {
			requestToken: 'tok',
			generateUrl: (u) => '/index.php' + u,
		})
		const fetchSpy = stubFetch()
		mountPicker('/index.php/apps/arbeitszeitcheck/api/admin/users')

		await triggerSearch()

		expect(fetchSpy).toHaveBeenCalledTimes(1)
		expect(fetchSpy.mock.calls[0][0].startsWith('/index.php/index.php/')).toBe(false)
		expect(fetchSpy.mock.calls[0][0].startsWith('/index.php/apps/arbeitszeitcheck/api/admin/users')).toBe(true)
	})
})

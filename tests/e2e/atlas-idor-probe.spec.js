import { test, expect } from '@playwright/test'
import { login } from './helpers/auth.js'
import { getRequestToken } from './helpers/api.js'

const BASE = '/index.php/apps/arbeitszeitcheck'

// ATLAS Lens-2 probe: real IDOR/authz checks as e2e_employee.
// Other-user objects must collapse to uniform 404 (no existence oracle).
// Admin/manager surfaces must deny (403/404).

test.describe('IDOR + role-boundary probes as e2e_employee', () => {
	let headers
	test.beforeEach(async ({ page }) => {
		await page.goto('/')
		await login(page, { username: process.env.NC_EMPLOYEE_USER, password: process.env.NC_EMPLOYEE_PASS })
		headers = { requesttoken: await getRequestToken(page), 'Content-Type': 'application/json' }
	})

	test('control: own absence is readable', async ({ page }) => {
		// Resolve a real own absence at runtime — a hardcoded id rots the
		// moment fixture data is reset, and a 404 here silently masks the
		// regression the negative probes are anchored against.
		const list = await page.request.get(`${BASE}/api/absences`, { headers })
		expect(list.status()).toBe(200)
		const own = (await list.json()).absences ?? []
		expect(own.length, 'e2e_employee must own at least one absence').toBeGreaterThan(0)
		const r = await page.request.get(`${BASE}/api/absences/${own[0].id}`, { headers })
		expect(r.status()).toBe(200)
	})

	// API reads follow the NoCSRFRequired convention
	// (documentation/arbeitszeitcheck/bugs/20261021-work-locations-catalog-get-412-no-requesttoken.md):
	// a stale token must never mask the authz answer behind 412. Mobile clients
	// authenticate with app passwords and carry no session CSRF token at all.
	// Regression witness for the outliers fixed 2026-12-23: absence apiShow,
	// time-entry show, manager people-overview.
	test('stale CSRF token never masks a read behind 412', async ({ page }) => {
		const stale = { requesttoken: 'stale-token', 'Content-Type': 'application/json' }
		const list = await page.request.get(`${BASE}/api/absences`, { headers: stale })
		expect(list.status()).toBe(200)
		const own = (await list.json()).absences ?? []
		expect(own.length, 'e2e_employee must own at least one absence').toBeGreaterThan(0)
		const detail = await page.request.get(`${BASE}/api/absences/${own[0].id}`, { headers: stale })
		expect(detail.status(), 'absence detail GET must be CSRF-exempt like its siblings').toBe(200)
		const mgr = await page.request.get(`${BASE}/api/manager/people-overview`, { headers: stale })
		expect([403, 404], `people-overview must deny, not 412 (got ${mgr.status()})`).toContain(mgr.status())
	})

	test('other-user absence reads/decides/deletes collapse to uniform 404', async ({ page }) => {
		for (const [method, url] of [
			['GET', `${BASE}/api/absences/4769`],
			['POST', `${BASE}/api/absences/4769/approve`],
			['DELETE', `${BASE}/api/absences/4769`],
			['GET', `${BASE}/absences/4769`], // page route
		]) {
			const r = await page.request.fetch(`${BASE.slice(0)}${''}` === '' ? url.replace('/index.php', '') : url, {
				method,
				headers,
				data: method === 'GET' ? undefined : {},
			})
			console.log(`${method} ${url} -> ${r.status()}`)
			expect([404], `expected uniform 404 for ${method} ${url}, got ${r.status()} body=${(await r.text()).slice(0, 200)}`).toContain(r.status())
		}
	})

	test('other-user time entry read collapses to 404', async ({ page }) => {
		const r = await page.request.get(`${BASE}/api/time-entries/9430`, { headers })
		console.log(`GET api/time-entries/9430 -> ${r.status()}`)
		expect([404]).toContain(r.status())
	})

	test('admin + manager surfaces deny employee', async ({ page }) => {
		for (const [method, url] of [
			['GET', `${BASE}/api/admin/absence-types`],
			['GET', `${BASE}/api/admin/teams`],
			['GET', `${BASE}/api/manager/people-overview`],
			['GET', `${BASE}/api/manager/revision-pdf/users`],
		]) {
			const r = await page.request.fetch(url, { method, headers })
			console.log(`${method} ${url} -> ${r.status()}`)
			expect([403, 404], `expected denial for ${url}, got ${r.status()} body=${(await r.text()).slice(0, 200)}`).toContain(r.status())
		}
	})
})

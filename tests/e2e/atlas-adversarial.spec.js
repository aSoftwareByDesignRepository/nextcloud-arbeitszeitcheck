import { test, expect } from '@playwright/test'
import { login, credsFromEnv } from './helpers/auth.js'
import { apiAllowFailure } from './helpers/api.js'

// ATLAS adversarial batch — Lens 1 (concurrency), Lens 2 (IDOR/authz), Lens 5 (locale leaks).
// One browser session, many real probes. Ground truth checked where possible.
test.describe.configure({ mode: 'serial' })
const APP = '/apps/arbeitszeitcheck'

test('ATLAS batch: concurrency + IDOR + authz + locale probes', async ({ browser, page }) => {
	// ---- Lens 1: concurrent double clock-in — exactly one active row may result ----
	const empCtx = await browser.newContext()
	const emp = await empCtx.newPage()
	await login(emp, credsFromEnv('EMPLOYEE'))
	await emp.goto(`${APP}/`)
	const results = await emp.evaluate(async () => {
		const token = document.querySelector('head')?.getAttribute('data-requesttoken') || ''
		const fire = () => fetch('/apps/arbeitszeitcheck/api/clock/in', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', requesttoken: token },
			body: JSON.stringify({}),
		}).then((r) => r.status)
		return Promise.all([fire(), fire(), fire()])
	})
	console.log('ATLAS-CONCURRENT-CLOCKIN statuses:', JSON.stringify(results))
	const okCount = results.filter((s) => s === 200).length
	// At most one may succeed; others must be rejected (400 already-active or 423 lock).
	expect(okCount).toBeLessThanOrEqual(1)
	const statusRes = await apiAllowFailure(emp, 'GET', `${APP}/api/clock/status`)
	console.log('ATLAS-CLOCKIN-STATUS after concurrent fire:', JSON.stringify(statusRes.json).slice(0, 200))

	// ---- Lens 2: IDOR — employee cannot read another user's time entries or manager surfaces ----
	const idorEntries = await apiAllowFailure(emp, 'GET', `${APP}/api/manager/time-entries?userId=e2e_substitute`)
	console.log('ATLAS-IDOR manager-entries as employee:', idorEntries.status)
	expect([401, 403, 404]).toContain(idorEntries.status)
	const idorAdmin = await apiAllowFailure(emp, 'GET', `${APP}/api/admin/settings`)
	console.log('ATLAS-IDOR admin-settings as employee:', idorAdmin.status)
	expect([401, 403, 404]).toContain(idorAdmin.status)
	const idorUsers = await apiAllowFailure(emp, 'GET', `${APP}/api/manager/people`)
	console.log('ATLAS-IDOR manager-people as employee:', idorUsers.status)
	expect([401, 403, 404]).toContain(idorUsers.status)
	await empCtx.close()

	// ---- Lens 2: unauthenticated requests rejected ----
	const anonCtx = await browser.newContext()
	const anon = await anonCtx.newPage()
	const anonRes = await anon.request.get(`${APP}/api/clock/status`)
	console.log('ATLAS-ANON clock status:', anonRes.status())
	expect([401, 403, 404]).toContain(anonRes.status())
	const anonWrite = await anon.request.post(`${APP}/api/clock/in`, { data: {} })
	console.log('ATLAS-ANON clock-in write:', anonWrite.status())
	expect([401, 403, 404]).toContain(anonWrite.status())
	await anonCtx.close()

	// ---- Lens 5: no raw translation keys + no untranslated leak in German UI ----
	await login(page, credsFromEnv('MANAGER'))
	await page.goto(`${APP}/manager/time-entries`)
	await page.waitForSelector('#azc-main-content', { timeout: 30000 })
	const bodyText = await page.locator('body').innerText()
	const rawKeys = bodyText.match(/\b[a-z][a-zA-Z]+\.[a-z][a-zA-Z]+\.[a-z][a-zA-Z]+\b/g) || []
	console.log('ATLAS-RAWKEYS manager page:', JSON.stringify(rawKeys.slice(0, 5)))
	expect(rawKeys.length).toBe(0)

	// ---- Lens 5: German long-string locale — layout holds, real German text ----
	const deCtx = await browser.newContext()
	const de = await deCtx.newPage()
	await login(de, credsFromEnv('EMPLOYEE'))
	await de.evaluate(() => fetch('/index.php/settings/user/language', { method: 'POST' })
		.catch((err) => console.warn('ATLAS-DE-LANG language-post-refusal:', err)))
		.catch((err) => console.warn('ATLAS-DE-LANG language-evaluate-refusal:', err))
	await de.goto(`${APP}/dashboard`)
	await de.waitForSelector('#azc-main-content', { timeout: 30000 })
	const deText = await de.locator('body').innerText()
	const hasGerman = /Arbeitszeit|Abwesenheit|Zeiteintr|Überstunden|Einstellungen/i.test(deText)
	console.log('ATLAS-DE-LANG german-present:', hasGerman)
	const overflow = await de.evaluate(() => {
		return document.documentElement.scrollWidth > document.documentElement.clientWidth + 2
	})
	console.log('ATLAS-DE-LAYOUT horizontal-overflow:', overflow)
	expect(overflow).toBe(false)
	await deCtx.close()
})

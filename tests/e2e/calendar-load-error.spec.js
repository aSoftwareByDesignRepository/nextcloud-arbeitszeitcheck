// @ts-check
import { test, expect } from '@playwright/test'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { login, credsFromEnv, hasCreds, gotoApp } from './helpers/auth.js'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const PROOFS = process.env.AZC_CALENDAR_ERROR_PROOF_DIR
	? path.resolve(process.env.AZC_CALENDAR_ERROR_PROOF_DIR)
	: path.resolve(
		__dirname,
		'../../../../../.cursor/atlas-farm-v3/artifacts/arbeitszeitcheck/proofs/calendar-load-error',
	)
const APP = '/apps/arbeitszeitcheck'

function fulfillTimeEntries(page, status) {
	return page.route('**/api/time-entries**', async (route) => {
		await route.fulfill({
			status,
			contentType: 'application/json',
			body: JSON.stringify({ success: false, error: 'probe transport detail' }),
		})
	})
}

async function probeRenderedFailure(page, status, viewport, label) {
	await page.unroute('**/api/time-entries**').catch(() => {})
	await fulfillTimeEntries(page, status)
	await page.setViewportSize(viewport)
	await gotoApp(page, `${APP}/calendar`)

	const error = page.locator('.calendar-error')
	await error.waitFor({ state: 'visible', timeout: 30_000 })
	const copy = (await error.textContent())?.replace(/\s+/g, ' ').trim() || ''
	expect(copy).not.toMatch(/HTTP error|status:\s*\d+|Calendar data request failed/i)
	if (status === 412) {
		expect(copy).toContain('Your session has expired. Please refresh the page and try again.')
	} else {
		expect(copy).toContain('An unexpected error occurred. Please try again. If the problem continues, contact your administrator.')
	}

	fs.mkdirSync(PROOFS, { recursive: true })
	const shot = path.join(PROOFS, `calendar-${label}-${status}-${viewport.width}x${viewport.height}.png`)
	await page.screenshot({ path: shot, fullPage: false })
	const probe = await page.evaluate(() => {
		const el = document.querySelector('.calendar-error')
		if (!(el instanceof HTMLElement)) return { found: false }
		const rect = el.getBoundingClientRect()
		const style = getComputedStyle(el)
		return {
			found: true,
			text: el.textContent?.replace(/\s+/g, ' ').trim() || '',
			role: el.getAttribute('role'),
			rect: { x: rect.x, y: rect.y, width: rect.width, height: rect.height },
			fontSize: style.fontSize,
		}
	})
	expect(probe.found).toBe(true)
	expect(probe.rect.width).toBeGreaterThan(0)
	fs.writeFileSync(
		path.join(PROOFS, `calendar-${label}-${status}-${viewport.width}x${viewport.height}.probe.json`),
		`${JSON.stringify(probe, null, 2)}\n`,
	)
}

test.describe('calendar load failure rendered copy', () => {
	test.skip(!hasCreds('EMPLOYEE'), 'Requires NC_EMPLOYEE_* creds')

	test.beforeEach(async ({ page }) => {
		await login(page, credsFromEnv('EMPLOYEE'))
	})

	test('stale-session failure renders localized refresh guidance at desktop and mobile widths', async ({ page }) => {
		for (const viewport of [
			{ width: 1280, height: 900 },
			{ width: 390, height: 844 },
		]) {
			await probeRenderedFailure(page, 412, viewport, 'stale-session')
		}
	})

	test('server failure renders retry and administrator guidance at desktop and mobile widths', async ({ page }) => {
		for (const viewport of [
			{ width: 1280, height: 900 },
			{ width: 390, height: 844 },
		]) {
			await probeRenderedFailure(page, 500, viewport, 'server-failure')
		}
	})
})

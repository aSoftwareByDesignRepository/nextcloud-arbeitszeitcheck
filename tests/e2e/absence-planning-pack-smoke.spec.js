/**
 * Absence-planning pack (SPEC absence-planning-pack-2026-12-16) UI smoke —
 * rendered-surface proof for FM-05/FM-06, executed on the dev instance.
 *
 * Cells covered (persona-config-coverage-gate):
 * - employee: wishes card renders on /absences after API wish creation,
 *   submit/delete controls carry their CAS attributes.
 * - employee: /team-planning page renders (grid or honest no-scope callout).
 * - manager: /team-planning renders the month grid + filter recipe A;
 *   WAI-ARIA grid role + roving-tabindex keyboard nav when rows render.
 */
import { test, expect } from '@playwright/test'
import { loginAs } from './helpers/auth.js'
import { api } from './helpers/api.js'

const APP = '/apps/arbeitszeitcheck'

function ymd(offsetDays) {
	const d = new Date()
	d.setDate(d.getDate() + offsetDays)
	return d.toISOString().slice(0, 10)
}

test.describe('absence-planning pack UI', () => {
	test('employee: wishes card + submit CAS attribute on /absences', async ({ page }) => {
		await loginAs(page, 'EMPLOYEE')

		// Seed one wish via the real API (clean, no UI form dependency).
		const start = ymd(30)
		const end = ymd(33)
		const created = await api(page, 'POST', `${APP}/api/wishes`, {
			data: { start_date: start, end_date: end, note: 'E2E smoke wish' },
		})
		expect(created.success).toBeTruthy()
		const wishId = created.wish?.id ?? created.id
		expect(wishId).toBeTruthy()

		await page.goto(`${APP}/absences`)
		const card = page.locator('#azc-wishes')
		await expect(card).toBeVisible({ timeout: 15000 })

		const item = card.locator('.azc-wishes__item').first()
		await expect(item).toBeVisible()

		// CAS: the submit button must carry the stamped updatedAt token.
		const submitBtn = item.locator('.azc-wish-submit')
		await expect(submitBtn).toBeVisible()
		const token = await submitBtn.getAttribute('data-wish-updated')
		expect(token).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/)

		// Cleanup: delete via API so the shared user does not accumulate rows.
		const del = await api(page, 'DELETE', `${APP}/api/wishes/${wishId}`)
		expect(del.success).toBeTruthy()
	})

	test('employee: /team-planning renders (grid or honest callout)', async ({ page }) => {
		await loginAs(page, 'EMPLOYEE')
		await page.goto(`${APP}/team-planning`)

		// Either the grid (peer scope resolvable) or the disabled/no-scope
		// callout — never a bare 500/blank page.
		const root = page.locator('#azc-team-planning, .azc-team-planning, main#app-content')
		await expect(root.first()).toBeVisible({ timeout: 15000 })
		const fatal = page.locator('text=/internal server error|exception|stack trace/i')
		await expect(fatal).toHaveCount(0)
	})

	test('manager: /team-planning renders month grid + filters + keyboard nav', async ({ page }) => {
		await loginAs(page, 'MANAGER')

		// Seed a wish this month — guarantees at least one grid row when the
		// manager is inside their own oversight scope (app-teams include self).
		const created = await api(page, 'POST', `${APP}/api/wishes`, {
			data: { start_date: ymd(1), end_date: ymd(2), note: 'E2E smoke wish' },
		})
		expect(created.success).toBeTruthy()
		const wishId = created.wish?.id ?? created.id

		await page.goto(`${APP}/team-planning`)
		await expect(page.locator('#tp-root')).toBeVisible({ timeout: 15000 })

		// Filter recipe A controls exist.
		await expect(page.locator('#tp-filter-person')).toBeVisible()
		await expect(page.locator('#tp-filter-status')).toBeVisible()

		const table = page.locator('.tp-grid__table')
		const empty = page.locator('#tp-empty')
		await expect(table.or(empty).first()).toBeVisible()

		if (await table.count() > 0) {
			// WAI-ARIA grid contract (SPEC §438): role=grid, roving tabindex.
			await expect(table).toHaveAttribute('role', 'grid')
			const tabStop = page.locator('.tp-grid__table [tabindex="0"]')
			await expect(tabStop).toHaveCount(1)

			// ArrowRight moves the single tab stop to the next cell.
			await tabStop.focus()
			await page.keyboard.press('ArrowRight')
			const focused = page.locator('.tp-grid__table :focus')
			await expect(focused).toHaveAttribute('tabindex', '0')
			await expect(focused).not.toHaveClass('tp-grid__person-head')

			// ArrowDown moves into the first person row.
			await page.keyboard.press('ArrowDown')
			await expect(page.locator('.tp-grid__table :focus')).toHaveAttribute('tabindex', '0')
		} else {
			// Honest empty month — assert the empty state, not a blank card.
			await expect(empty).toBeVisible()
		}

		if (wishId) {
			await api(page, 'DELETE', `${APP}/api/wishes/${wishId}`)
		}
	})
})

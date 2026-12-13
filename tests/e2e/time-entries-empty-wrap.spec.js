// @ts-check
import { test, expect } from '@playwright/test'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { login, credsFromEnv, hasCreds, gotoApp } from './helpers/auth.js'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const PROOFS = process.env.AZC_TIME_EMPTY_PROOF_DIR
	? path.resolve(process.env.AZC_TIME_EMPTY_PROOF_DIR)
	: path.resolve(
		__dirname,
		'../../../../../.cursor/atlas-farm-v3/artifacts/arbeitszeitcheck/proofs/time-entries-empty-wrap',
	)

test.describe('Time entries empty-state wrapping', () => {
	test.skip(!hasCreds('EMPLOYEE'), 'Requires NC_EMPLOYEE_* creds')

	test('desktop empty-state copy wraps inside its table cell without clipping', async ({ page }) => {
		await page.setViewportSize({ width: 1280, height: 800 })
		await login(page, credsFromEnv('EMPLOYEE'))
		// A far-past filter is a read-only deterministic empty result set even on
		// the shared fixture account. It exercises the same td.azc-table-empty /
		// .azc-empty-state cascade as the first-run empty state.
		await gotoApp(page, '/apps/arbeitszeitcheck/time-entries?start_date=1900-01-01&end_date=1900-01-02')

		const emptyCell = page.locator('#time-entries-table td.azc-table-empty')
		await emptyCell.waitFor({ state: 'visible', timeout: 30_000 })
		const emptyText = emptyCell.locator('.azc-empty-state__text').first()
		await expect(emptyText).toBeVisible()

		const probe = await page.evaluate(() => {
			const cell = document.querySelector('#time-entries-table td.azc-table-empty')
			const text = cell?.querySelector('.azc-empty-state__text')
			if (!(cell instanceof HTMLElement) || !(text instanceof HTMLElement)) {
				return { found: false }
			}
			const cellStyle = getComputedStyle(cell)
			const textStyle = getComputedStyle(text)
			const cellRect = cell.getBoundingClientRect()
			const textRect = text.getBoundingClientRect()
			const lineHeight = Number.parseFloat(textStyle.lineHeight) || 1
			return {
				found: true,
				cellWhiteSpace: cellStyle.whiteSpace,
				textWhiteSpace: textStyle.whiteSpace,
				cellOverflowWrap: cellStyle.overflowWrap,
				textOverflowWrap: textStyle.overflowWrap,
				cellClientWidth: cell.clientWidth,
				cellScrollWidth: cell.scrollWidth,
				textClientWidth: text.clientWidth,
				textScrollWidth: text.scrollWidth,
				cellRect: { left: cellRect.left, right: cellRect.right, width: cellRect.width },
				textRect: { left: textRect.left, right: textRect.right, width: textRect.width, height: textRect.height },
				lineHeight,
				wrappedLineCountEstimate: textRect.height / lineHeight,
			}
		})

		expect(probe.found, 'empty-state cell/text missing').toBe(true)
		expect(probe.cellWhiteSpace, JSON.stringify(probe)).toBe('normal')
		expect(probe.textWhiteSpace, JSON.stringify(probe)).toBe('normal')
		expect(
			probe.textScrollWidth,
			`empty-state copy overflows its own box: ${JSON.stringify(probe)}`,
		).toBeLessThanOrEqual(probe.textClientWidth + 1)
		expect(
			probe.cellScrollWidth,
			`empty-state cell horizontally clips content: ${JSON.stringify(probe)}`,
		).toBeLessThanOrEqual(probe.cellClientWidth + 1)
		expect(
			probe.textRect.right,
			`empty-state copy crosses the cell edge: ${JSON.stringify(probe)}`,
		).toBeLessThanOrEqual(probe.cellRect.right + 1)
		expect(
			probe.wrappedLineCountEstimate,
			`long instructional copy must wrap to multiple lines at 1280px: ${JSON.stringify(probe)}`,
		).toBeGreaterThan(1.2)

		fs.mkdirSync(PROOFS, { recursive: true })
		await emptyCell.scrollIntoViewIfNeeded()
		await page.waitForTimeout(150)
		await page.screenshot({
			path: path.join(PROOFS, 'azc-time-entries-empty-wrap-1280.png'),
			fullPage: false,
		})
		await emptyCell.screenshot({
			path: path.join(PROOFS, 'azc-time-entries-empty-copy-wrap-zoom.png'),
		})
		fs.writeFileSync(
			path.join(PROOFS, 'azc-time-entries-empty-wrap-probe.json'),
			`${JSON.stringify(probe, null, 2)}
`,
		)
	})
})

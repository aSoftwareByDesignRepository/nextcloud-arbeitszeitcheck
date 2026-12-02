// @ts-check
/**
 * Rendered geometry oracle for responsive table cards and adjacent table
 * actions. The fixture uses the production table/card/badge/action classes on
 * real app surfaces; assertions measure DOM geometry at the farm widths.
 */
import { test, expect } from '@playwright/test'
import fs from 'node:fs'
import path from 'node:path'
import { loginAs, gotoApp } from './helpers/auth.js'

const APP = '/apps/arbeitszeitcheck'
const WIDTHS = [320, 375, 768, 1024, 1280]
const SURFACES = [
	{ id: 'employee_time_entries', role: 'EMPLOYEE', route: `${APP}/time-entries` },
	{ id: 'manager_time_entries', role: 'MANAGER', route: `${APP}/manager/time-entries` },
]

const LONG_WORD = 'Ueberstundenausgleichsregelungsarbeitszeitmodellzuschlagspruefung'
const LONG_BADGE = 'Layered vacation resolution requires manual manager review'

async function mountFixture(page) {
	await page.evaluate(({ longWord, longBadge }) => {
		document.querySelector('#atlas-table-geometry-fixture')?.remove()
		const host = document.querySelector('#app-content') || document.body
		const wrap = document.createElement('section')
		wrap.id = 'atlas-table-geometry-fixture'
		wrap.innerHTML = `
			<div class="table-container">
				<table class="table table--hover azc-table--responsive">
					<thead><tr><th>Description</th><th>Status</th><th>Actions</th></tr></thead>
					<tbody><tr>
						<td data-label="Description" class="description-cell"><span class="geometry-copy">${longWord} ${longWord}</span></td>
						<td data-label="Status"><span class="azc-badge azc-badge--warning geometry-badge">${longBadge}</span></td>
						<td data-label="Actions" class="actions-cell"><div class="azc-table-actions"><button type="button" class="btn geometry-action">Review entry</button><button type="button" class="btn geometry-action">Approve correction</button></div></td>
					</tr></tbody>
				</table>
			</div>`
		host.prepend(wrap)
	}, { longWord: LONG_WORD, longBadge: LONG_BADGE })
}

async function measure(page) {
	return page.evaluate(() => {
		const rectOf = (el) => {
			const r = el.getBoundingClientRect()
			return { left: r.left, right: r.right, top: r.top, bottom: r.bottom, width: r.width, height: r.height }
		}
		const fixture = document.querySelector('#atlas-table-geometry-fixture')
		const container = fixture?.querySelector('.table-container')
		const table = fixture?.querySelector('table')
		const row = fixture?.querySelector('tbody tr')
		const cells = [...(fixture?.querySelectorAll('tbody td') || [])]
		const copy = fixture?.querySelector('.geometry-copy')
		const badge = fixture?.querySelector('.geometry-badge')
		const actions = fixture?.querySelector('.azc-table-actions')
		const buttons = [...(fixture?.querySelectorAll('.geometry-action') || [])]
		const cardStyle = cells[0] ? getComputedStyle(cells[0]) : null
		const badgeStyle = badge ? getComputedStyle(badge) : null
		return {
			viewport: { width: window.innerWidth, height: window.innerHeight },
			documentScrollWidth: document.documentElement.scrollWidth,
			fixture: fixture ? rectOf(fixture) : null,
			container: container ? rectOf(container) : null,
			table: table ? rectOf(table) : null,
			row: row ? { ...rectOf(row), display: getComputedStyle(row).display } : null,
			cells: cells.map((el) => ({ cls: el.className, ...rectOf(el), display: getComputedStyle(el).display })),
			copy: copy ? { ...rectOf(copy), overflowWrap: getComputedStyle(copy).overflowWrap } : null,
			badge: badge ? { ...rectOf(badge), whiteSpace: badgeStyle?.whiteSpace, overflowWrap: badgeStyle?.overflowWrap } : null,
			actions: actions ? rectOf(actions) : null,
			buttons: buttons.map((el) => rectOf(el)),
			cardCss: cardStyle ? {
				display: cardStyle.display,
				minWidth: cardStyle.minWidth,
				maxWidth: cardStyle.maxWidth,
				whiteSpace: cardStyle.whiteSpace,
				overflowWrap: cardStyle.overflowWrap,
				flexWrap: cardStyle.flexWrap,
			} : null,
		}
	})
}

function assertGeometry(m, surfaceId) {
	const mobile = m.viewport.width < 769
	const containerRight = m.container.right
	const tolerance = 1.5
	for (const cell of m.cells) {
		expect(cell.right, `${surfaceId} ${m.viewport.width}px cell overflows container`).toBeLessThanOrEqual(containerRight + tolerance)
		expect(cell.width, `${surfaceId} ${m.viewport.width}px cell wider than container`).toBeLessThanOrEqual(m.container.width + tolerance)
	}
	for (const [name, box] of Object.entries({ badge: m.badge, actions: m.actions })) {
		expect(box, `${surfaceId} missing ${name}`).toBeTruthy()
		expect(box.right, `${surfaceId} ${m.viewport.width}px ${name} overflows container`).toBeLessThanOrEqual(containerRight + tolerance)
		expect(box.width, `${surfaceId} ${m.viewport.width}px ${name} wider than container`).toBeLessThanOrEqual(m.container.width + tolerance)
	}
	if (mobile) {
		expect(m.copy.right, `${surfaceId} ${m.viewport.width}px copy overflows container`).toBeLessThanOrEqual(containerRight + tolerance)
		expect(m.copy.width, `${surfaceId} ${m.viewport.width}px copy wider than container`).toBeLessThanOrEqual(m.container.width + tolerance)
	}
	for (const button of m.buttons) {
		expect(button.right, `${surfaceId} ${m.viewport.width}px action overflows container`).toBeLessThanOrEqual(containerRight + tolerance)
		expect(button.width, `${surfaceId} ${m.viewport.width}px action invisible`).toBeGreaterThan(20)
	}
	if (mobile) {
		expect(m.row.display).toBe('block')
		expect(m.cardCss.flexWrap).toBe('wrap')
		expect(m.cardCss.minWidth).toBe('0px')
		expect(m.cardCss.whiteSpace).toBe('normal')
		expect(m.cardCss.overflowWrap).toBe('break-word')
		expect(m.badge.whiteSpace).toBe('normal')
		expect(m.badge.overflowWrap).toBe('break-word')
	}
}

for (const surface of SURFACES) {
	test.describe(`responsive table geometry ${surface.id}`, () => {
		for (const width of WIDTHS) {
			test(`${surface.id} at ${width}px`, async ({ page }, testInfo) => {
				await page.setViewportSize({ width, height: 900 })
				await loginAs(page, surface.role)
				await gotoApp(page, surface.route)
				await mountFixture(page)
				await expect(page.locator('#atlas-table-geometry-fixture .geometry-action').first()).toBeVisible()
				const metrics = await measure(page)
				assertGeometry(metrics, surface.id)

				const outDir = process.env.ATLAS_GEOMETRY_PROOF_DIR
				if (outDir) {
					fs.mkdirSync(outDir, { recursive: true })
					const stem = `${surface.id}-${width}px`
					fs.writeFileSync(path.join(outDir, `${stem}.json`), JSON.stringify({ surface: surface.id, width, metrics }, null, 2))
					await page.screenshot({ path: path.join(outDir, `${stem}.png`), fullPage: true })
				}
			})
		}
	})
}

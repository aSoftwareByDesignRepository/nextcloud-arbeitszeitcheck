// @ts-check
import { test, expect } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { randomUUID } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { login, credsFromEnv, hasCreds, gotoApp } from './helpers/auth.js'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const COMPOSE_CWD = path.resolve(__dirname, '../../..')
const PROOFS = process.env.AZC_ATTENTION_PROOF_DIR
	? path.resolve(process.env.AZC_ATTENTION_PROOF_DIR)
	: path.resolve(
		__dirname,
		'../../../../../.cursor/atlas-farm-v3/artifacts/arbeitszeitcheck/proofs/dashboard-attention-visually-hidden',
	)
const APP = '/apps/arbeitszeitcheck'
const EMP = process.env.NC_EMPLOYEE_USER || 'e2e_employee'
const REF = `azcattvis-${process.pid}-${randomUUID()}`

function dbExec(sql) {
	try {
		execFileSync('docker', [
			'compose', 'exec', '-T', 'mariadb', 'mariadb',
			'-u', 'nextcloud', '-pnextcloud_password', 'nextcloud', '-e', sql,
		], { cwd: COMPOSE_CWD, encoding: 'utf8', timeout: 60_000 })
		return true
	} catch {
		return false
	}
}

function dbScalar(sql) {
	try {
		const out = execFileSync('docker', [
			'compose', 'exec', '-T', 'mariadb', 'mariadb', '--skip-column-names',
			'-u', 'nextcloud', '-pnextcloud_password', 'nextcloud', '-e', sql,
		], { cwd: COMPOSE_CWD, encoding: 'utf8', timeout: 60_000 })
		return String(out).trim()
	} catch {
		return null
	}
}

function ocrText(imagePath) {
	try {
		return execFileSync('tesseract', [imagePath, 'stdout'], {
			encoding: 'utf8',
			timeout: 30_000,
			stdio: ['ignore', 'pipe', 'ignore'],
		})
	} catch {
		return null
	}
}

async function accessibilityMatches(page, needle) {
	const client = await page.context().newCDPSession(page)
	try {
		await client.send('Accessibility.enable')
		const tree = await client.send('Accessibility.getFullAXTree')
		const nodes = Array.isArray(tree.nodes) ? tree.nodes : []
		return nodes
			.filter((node) => [node.name?.value, node.value?.value, node.description?.value]
				.some((value) => String(value || '').includes(needle)))
			.map((node) => ({
				role: node.role?.value || '',
				name: node.name?.value || '',
				value: node.value?.value || '',
				description: node.description?.value || '',
			}))
	} finally {
		await client.detach().catch(() => {})
	}
}

test.describe('Dashboard attention visually-hidden context', () => {
	test.skip(!hasCreds('EMPLOYEE'), 'Requires NC_EMPLOYEE_* creds')
	test.skip(
		!dbExec("DELETE FROM oc_at_ext_stamp WHERE source_ref LIKE 'azcattvis-%'"),
		'dev DB unreachable (docker compose mariadb)',
	)

	test('machine kind is not painted but stays accessibility-present', async ({ page }) => {
		const startTs = Math.floor(Date.now() / 1000) - 4 * 3600
		expect(dbExec(
			`INSERT INTO oc_at_ext_stamp
				(user_id, kind, start_ts, end_ts, source_app, source_ref, status, created_at)
				VALUES ('${EMP}', 'segment', ${startTs}, ${startTs + 3600},
				'tourcheck', '${REF}', 'pending', NOW())`,
		), 'seed insert failed').toBe(true)
		expect(
			dbScalar(`SELECT COUNT(*) FROM oc_at_ext_stamp WHERE source_ref='${REF}'`),
			'seeded stamp did not persist',
		).toBe('1')

		try {
			await page.setViewportSize({ width: 1280, height: 900 })
			await login(page, credsFromEnv('EMPLOYEE'))
			await gotoApp(page, `${APP}/dashboard`)

			const attention = page.locator('#azc-attention')
			await attention.waitFor({ state: 'visible', timeout: 30_000 })
			const kind = attention.locator('.azc-attention__kind').first()
			await expect(kind).toHaveText('draft_confirm')

			const hiddenSnapshot = await page.evaluate(() => [...document.querySelectorAll('#azc-attention-status, #azc-attention .azc-visually-hidden')]
				.map((el, index) => {
					const cs = getComputedStyle(el)
					const rect = el.getBoundingClientRect()
					return {
						index,
						className: el.className,
						text: el.textContent || '',
						position: cs.position,
						width: cs.width,
						height: cs.height,
						margin: cs.margin,
						padding: cs.padding,
						borderWidth: cs.borderWidth,
						overflow: cs.overflow,
						clipPath: cs.clipPath,
						whiteSpace: cs.whiteSpace,
						display: cs.display,
						visibility: cs.visibility,
						ariaHidden: el.getAttribute('aria-hidden'),
						hiddenProperty: el.hidden,
						rect: {
							width: rect.width,
							height: rect.height,
							x: rect.x,
							y: rect.y,
						},
					}
				}))
			expect(hiddenSnapshot.length, 'attention live region and item kind must use the utility').toBeGreaterThanOrEqual(2)

			for (const item of hiddenSnapshot) {
				expect(item.position, JSON.stringify(item)).toBe('absolute')
				expect(item.width, JSON.stringify(item)).toBe('1px')
				expect(item.height, JSON.stringify(item)).toBe('1px')
				expect(item.margin, JSON.stringify(item)).toBe('-1px')
				expect(item.padding, JSON.stringify(item)).toBe('0px')
				expect(item.borderWidth, JSON.stringify(item)).toBe('0px')
				expect(item.overflow, JSON.stringify(item)).toBe('hidden')
				expect(['inset(50%)', 'inset(50% 50% 50% 50%)'], JSON.stringify(item)).toContain(item.clipPath)
				expect(item.whiteSpace, JSON.stringify(item)).toBe('nowrap')
				expect(item.rect.width, JSON.stringify(item)).toBeLessThanOrEqual(1)
				expect(item.rect.height, JSON.stringify(item)).toBeLessThanOrEqual(1)
				expect(item.display, JSON.stringify(item)).not.toBe('none')
				expect(item.visibility, JSON.stringify(item)).not.toBe('hidden')
				expect(item.visibility, JSON.stringify(item)).not.toBe('collapse')
				expect(item.ariaHidden, JSON.stringify(item)).not.toBe('true')
				expect(item.hiddenProperty, JSON.stringify(item)).toBe(false)
			}

			const markerSnapshot = await page.evaluate(() => {
				const list = document.querySelector('#azc-attention .azc-attention__list')
				const item = document.querySelector('#azc-attention .azc-attention__item')
				const link = document.querySelector('#azc-attention .azc-attention__link')
				const count = document.querySelector('#azc-attention .azc-attention__count')
				if (!(list instanceof HTMLElement) || !(item instanceof HTMLElement) || !(link instanceof HTMLElement) || !(count instanceof HTMLElement)) {
					return { found: false }
				}
				const listStyle = getComputedStyle(list)
				const itemStyle = getComputedStyle(item)
				const markerStyle = getComputedStyle(item, '::marker')
				const itemRect = item.getBoundingClientRect()
				const linkRect = link.getBoundingClientRect()
				const countRect = count.getBoundingClientRect()
				return {
					found: true,
					listDisplay: listStyle.display,
					listListStyleType: listStyle.listStyleType,
					itemDisplay: itemStyle.display,
					itemListStyleType: itemStyle.listStyleType,
					itemListStylePosition: itemStyle.listStylePosition,
					markerContent: markerStyle.content,
					itemRect: { left: itemRect.left, right: itemRect.right },
					linkRect: { left: linkRect.left, right: linkRect.right },
					countRect: { left: countRect.left, right: countRect.right },
				}
			})
			expect(markerSnapshot.found, 'attention list/item/link/count missing').toBe(true)
			expect(markerSnapshot.listListStyleType, JSON.stringify(markerSnapshot)).toBe('none')
			expect(markerSnapshot.itemListStyleType, JSON.stringify(markerSnapshot)).toBe('none')
			expect(['none', '""', "''"], JSON.stringify(markerSnapshot)).toContain(markerSnapshot.markerContent)

			const axMatches = await accessibilityMatches(page, 'draft_confirm')
			expect(axMatches.length, `draft_confirm must remain in the accessibility tree: ${JSON.stringify(axMatches)}`).toBeGreaterThan(0)

			const teacherProbe = await page.evaluate(() => {
				const callout = document.querySelector('#attention-teacher')
				const header = callout?.querySelector('.azc-hint__header')
				const title = callout?.querySelector('.azc-hint__title')
				const dismiss = callout?.querySelector('[data-hint-dismiss="attention-teacher"]')
				const icon = callout?.querySelector('.azc-hint__icon svg')
				if (!(callout instanceof HTMLElement) || !(header instanceof HTMLElement) || !(title instanceof HTMLElement) || !(dismiss instanceof HTMLElement) || !(icon instanceof SVGElement)) {
					return { found: false }
				}
				const cr = callout.getBoundingClientRect()
				const hr = header.getBoundingClientRect()
				const dr = dismiss.getBoundingClientRect()
				const ir = icon.getBoundingClientRect()
				return {
					found: true,
					role: callout.getAttribute('role'),
					labelledby: callout.getAttribute('aria-labelledby'),
					titleText: title.textContent || '',
					calloutRect: { x: cr.x, y: cr.y, width: cr.width, height: cr.height },
					headerRect: { x: hr.x, y: hr.y, width: hr.width, height: hr.height },
					dismissRect: { x: dr.x, y: dr.y, width: dr.width, height: dr.height },
					iconRect: { x: ir.x, y: ir.y, width: ir.width, height: ir.height },
					dismissInsideHeader: dr.left >= hr.left && dr.right <= hr.right + 1 && dr.top >= hr.top - 8 && dr.bottom <= hr.bottom + 8,
					dismissInsideCallout: dr.left >= cr.left && dr.right <= cr.right + 1 && dr.top >= cr.top - 1 && dr.bottom <= cr.bottom + 1,
					trailingGap: hr.right - dr.right,
				}
			})
			expect(teacherProbe.found, 'attention teacher shared callout recipe missing').toBe(true)
			expect(teacherProbe.role).toBe('note')
			expect(teacherProbe.labelledby).toBe('attention-teacher-title')
			expect(teacherProbe.titleText).toBe('How it works')
			expect(teacherProbe.dismissInsideHeader, JSON.stringify(teacherProbe)).toBe(true)
			expect(teacherProbe.dismissInsideCallout, JSON.stringify(teacherProbe)).toBe(true)
			expect(teacherProbe.iconRect.width, JSON.stringify(teacherProbe)).toBeGreaterThan(0)
			expect(teacherProbe.iconRect.height, JSON.stringify(teacherProbe)).toBeGreaterThan(0)
			expect(teacherProbe.trailingGap, JSON.stringify(teacherProbe)).toBeGreaterThanOrEqual(20)
			expect(teacherProbe.trailingGap, JSON.stringify(teacherProbe)).toBeLessThanOrEqual(28)

			fs.mkdirSync(PROOFS, { recursive: true })
			await attention.scrollIntoViewIfNeeded()
			await page.waitForTimeout(150)
			const viewportShot = path.join(PROOFS, 'dashboard-attention-kind-viewport.png')
			const cardShot = path.join(PROOFS, 'dashboard-attention-kind-card.png')
			await page.screenshot({ path: viewportShot, fullPage: false })
			await attention.screenshot({ path: cardShot })
			await attention.locator('.azc-attention__list').screenshot({
				path: path.join(PROOFS, 'dashboard-attention-kind-left-zoom.png'),
			})
			await attention.locator('#attention-teacher').screenshot({
				path: path.join(PROOFS, 'dashboard-attention-teacher-callout-zoom.png'),
			})
			const viewportOcr = ocrText(viewportShot)
			const cardOcr = ocrText(cardShot)
			const scan = {
				hiddenSnapshot,
				teacherProbe,
				markerSnapshot,
				accessibilityMatches: axMatches,
				viewportOcrHasDraftConfirm: viewportOcr === null ? null : /draft[_\s-]?confirm/i.test(viewportOcr),
				cardOcrHasDraftConfirm: cardOcr === null ? null : /draft[_\s-]?confirm/i.test(cardOcr),
				ocrAvailable: viewportOcr !== null,
			}
			fs.writeFileSync(
				path.join(PROOFS, 'dashboard-attention-kind-scan.json'),
				`${JSON.stringify(scan, null, 2)}\n`,
			)
			expect(scan.viewportOcrHasDraftConfirm, 'OCR visibly reads draft_confirm in the viewport capture').not.toBe(true)
			expect(scan.cardOcrHasDraftConfirm, 'OCR visibly reads draft_confirm in the attention-card capture').not.toBe(true)
		} finally {
			dbExec(`DELETE FROM oc_at_ext_stamp WHERE source_ref='${REF}'`)
		}
	})
})

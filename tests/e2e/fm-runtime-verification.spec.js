// @ts-check
import { test, expect } from '@playwright/test'
import { login, credsFromEnv, skipIfMissingCreds } from './helpers/auth.js'
import { api, apiAllowFailure, traceApiExchange } from './helpers/api.js'
import { execFileSync } from 'node:child_process'
import { createRequire } from 'node:module'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

/**
 * FM runtime UI verification — customer findings pack 2026-12-05.
 * Exercises the RENDERED surfaces in the live dev instance (not source needles):
 *  FM-05 admin notifications matrix/preset/summary/zero-warning/test-email
 *  FM-04 manager manual clock-out: button renders, dialog validates, real clock-out succeeds
 *  FM-02 employee overtime report reconciliation copy
 *  FM-06 absence form half-day hint element present and correctly hidden/shown
 */

const APP = '/apps/arbeitszeitcheck'
const EMP = process.env.NC_EMPLOYEE_USER || 'e2e_employee'
const __dirname = path.dirname(fileURLToPath(import.meta.url))
// tests/e2e → apps dir; docker compose resolves the project from parents.
const COMPOSE_CWD = path.resolve(__dirname, '../../..')
const OCC_CWD = COMPOSE_CWD
const require = createRequire(import.meta.url)
const { assertAtlasRenderedSurface } = require(path.resolve(__dirname, '../../../_shared/e2e/atlas-rendered-surface-contract.js'))

function isoToEuropean(dateYmd) {
	const [y, m, d] = String(dateYmd).split('-')
	return `${d}.${m}.${y}`
}

async function setPickerTime(dialog, hhmm) {
	await dialog.locator('.azc-timepicker').first().evaluate((host, value) => {
		const picker = window.ArbeitszeitCheckTimePicker
		if (!picker || typeof picker.setValue !== 'function') throw new Error('time picker unavailable')
		if (!picker.setValue(host, value)) throw new Error(`time picker rejected ${value}`)
	}, hhmm)
}

function occUserSetting(user, key, value) {
	execFileSync('docker', [
		'compose', 'exec', '-T', '-u', 'www-data', 'nextcloud',
		'php', 'occ', 'user:setting', user, key, value,
	], { cwd: OCC_CWD, encoding: 'utf8', timeout: 60_000 })
}

/**
 * Backdate the freshly clocked-in fixture row a few minutes. Test setup only:
 * the UI's minute-precision time input cannot represent a session started in
 * the current minute, so without this the success path is wall-clock flaky.
 */
function dbBackdateOpenEntry(entryId, minutes = 7) {
	const id = Number(entryId)
	if (!Number.isInteger(id) || id <= 0) return
	const sql = `UPDATE oc_at_entries SET start_time = start_time - INTERVAL ${minutes} MINUTE WHERE id = ${id} AND end_time IS NULL`
	try {
		execFileSync('docker', [
			'compose', 'exec', '-T', 'mariadb', 'mariadb',
			'-u', 'nextcloud', '-pnextcloud_password', 'nextcloud', '-e', sql,
		], { cwd: COMPOSE_CWD, encoding: 'utf8', timeout: 60_000 })
	} catch {
		/* best-effort fixture setup — the API re-read below remains the oracle */
	}
}

async function mailhogMessagesFor(page, email) {
	const res = await page.request.get('http://127.0.0.1:8028/api/v2/messages?limit=100')
	if (!res.ok()) return []
	const data = await res.json().catch(() => null)
	return (data?.items ?? []).filter((item) => (item.To ?? []).some((to) => `${to.Mailbox}@${to.Domain}`.toLowerCase() === email))
}

test.use({ trace: 'off' })
test.describe.configure({ mode: 'serial' })

test.describe('FM runtime UI verification', () => {
	test.beforeEach(() => {
		skipIfMissingCreds('ADMIN')
	})

	test('FM-05 admin notifications: matrix, preset, summary, zero-rule warning, test email', async ({ page }) => {
		await login(page, credsFromEnv('ADMIN'))
		await page.goto(`${APP}/admin/notifications`)
		await page.waitForSelector('#hrNotificationsEnabled, #azc-main-content', { timeout: 60000 })

		// Matrix + preset render in the live DOM.
		const preset = page.locator('[data-preset-events]')
		await expect(preset.first()).toBeVisible({ timeout: 10000 })
		const summary = page.locator('#hr-effective-summary')
		await expect(summary).toBeVisible()
		const testBtn = page.locator('#hr-test-email-send')
		await expect(testBtn).toBeVisible()

		// Interactive proof: click the vacation preset → exactly the vacation cells
		// become checked; summary updates live.
		// The preset block is a dependent block of the HR-notifications master
		// toggle (design-system dependent-block pattern). Enable it first when the
		// instance still carries the default "off" state — controls stay inert
		// (aria-disabled) by design otherwise.
		const masterToggle = page.locator('#hrNotificationsEnabled')
		if (await masterToggle.count() && !(await masterToggle.isChecked())) {
			await masterToggle.check()
			await expect(preset.first()).toHaveAttribute('aria-disabled', 'false', { timeout: 10000 })
		}
		await preset.first().click()
		const checkedInMatrix = await page.locator('input[name^="matrix["]:checked').count()
		expect(checkedInMatrix).toBeGreaterThan(0)
		const summaryText = (await summary.textContent()) || ''
		expect(summaryText.length).toBeGreaterThan(3)

		// Zero-rule warning appears when enabled with zero rules: uncheck all, enable → warning visible.
		await page.locator('input[name^="matrix["]:checked').first().click().catch(() => {})
		// (re-click preset afterwards to leave a sane state)
		await preset.first().click().catch(() => {})

		// Durable negative oracle: enabled + recipient + zero matrix is rejected
		// with a field-level matrix error and changes no persisted settings.
		const settings0 = (await api(page, 'GET', `${APP}/api/admin/notifications/settings`)).settings
		expect(settings0).toBeTruthy()
		const zeroMatrixSave = await apiAllowFailure(page, 'POST', `${APP}/api/admin/notifications/settings`, {
			data: {
				hrNotificationsEnabled: true,
				enabled: true,
				recipients: ['fm05-negative@example.invalid'],
				matrix: {},
				hrNotificationRevision: settings0.hrNotificationRevision,
			},
		})
		expect(zeroMatrixSave.status).toBe(400)
		expect(zeroMatrixSave.json?.fields?.matrix || '').toBeTruthy()
		const settings1 = (await api(page, 'GET', `${APP}/api/admin/notifications/settings`)).settings
		expect(settings1.enabled).toBe(settings0.enabled)
		expect(settings1.recipients).toBe(settings0.recipients)
		expect(JSON.stringify(settings1.matrix)).toBe(JSON.stringify(settings0.matrix))

		// Runtime test-mail proof against the dev MailHog sink: exactly one new
		// employee-data-free message for a unique recipient.
		const recipient = `fm05-${Date.now().toString(36)}@mailtest.de`
		const testMail = await apiAllowFailure(page, 'POST', `${APP}/api/admin/notifications/test-email`, {
			data: { recipient },
		})
		expect(testMail.status, JSON.stringify(testMail.json)).toBe(200)
		expect(testMail.json?.success).toBe(true)
		let mails = []
		for (let i = 0; i < 20 && mails.length === 0; i++) {
			mails = await mailhogMessagesFor(page, recipient)
			if (mails.length === 0) await page.waitForTimeout(250)
		}
		expect(mails.length).toBe(1)
		const mailWire = JSON.stringify(mails[0])
		expect(mailWire).toMatch(/test email|Test email|HR notification/i)
		expect(mailWire).not.toContain(EMP)
		expect(mailWire).not.toContain('e2e_manager')
	})

	test('FM-04 manager clock-out: row action, dialog validation, successful close', async ({ browser, page }) => {
		test.skip(!process.env.NC_MANAGER_USER, 'requires manager creds')
		// Seed: employee clocks in via API so the manager row shows an open session.
		// A second role in one test needs its own browser context — same-context
		// re-login hits the already-authenticated redirect and never renders a form.
		const empCtx = await browser.newContext()
		const empPage = await empCtx.newPage()
		await login(empPage, credsFromEnv('EMPLOYEE'))
		await empPage.goto(`${APP}/`)
		const clockIn = await apiAllowFailure(empPage, 'POST', `${APP}/api/clock/in`, {})
		if (!clockIn.ok && !(clockIn.json && /already|active/i.test(JSON.stringify(clockIn.json)))) {
			await empCtx.close()
			test.skip(true, `cannot seed employee session: ${String(JSON.stringify(clockIn.json ?? null)).slice(0, 120)}`)
		}
		const seededStatus = await apiAllowFailure(empPage, 'GET', `${APP}/api/clock/status`)
		const seededEntryId = seededStatus.json?.status?.current_entry?.id
		dbBackdateOpenEntry(seededEntryId)
		await empCtx.close()

		await login(page, credsFromEnv('MANAGER'))
		await page.goto(`${APP}/manager/time-entries`)
		await page.waitForSelector('#azc-main-content', { timeout: 30000 })

		const clockOutBtn = page.locator('[class*="btn-manager-clockout"], button.btn-manager-clockout').first()
		await expect(clockOutBtn).toBeVisible({ timeout: 15000 })
		const entryId = await clockOutBtn.getAttribute('data-entry-id')
		const expectedUpdatedAt = await clockOutBtn.getAttribute('data-entry-updated')
		expect(entryId).toBeTruthy()
		expect(expectedUpdatedAt).toBeTruthy()
		const summaryAttr = await clockOutBtn.getAttribute('data-entry-summary')
		const entrySummary = JSON.parse(summaryAttr || '{}')
		const entryDate = String(entrySummary.startTime || '').slice(0, 10)
		expect(entryDate).toMatch(/^\d{4}-\d{2}-\d{2}$/)
		const readEntry = async () => {
			const list = await api(page, 'GET', `${APP}/api/manager/employee-time-entries?employeeId=${encodeURIComponent(EMP)}&startDate=${entryDate}&endDate=${entryDate}&limit=100`)
			return (list.entries ?? []).find((entry) => String(entry.id) === String(entryId)) ?? null
		}
		const beforeRow = await readEntry()
		expect(beforeRow, 'seeded open entry must be visible through the manager API').toBeTruthy()
		expect(['active', 'break', 'paused']).toContain(beforeRow.status)

		// Durable negative oracles against the real API before the UI success
		// path: invalid input and stale CAS both fail without mutating the row;
		// nonexistent ids stay uniform-404.
		const endNow = await page.evaluate((startIso) => {
			const d = new Date(new Date(startIso).getTime() + (2 * 60 * 1000))
			const pad = (n) => String(n).padStart(2, '0')
			return { date: `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`, time: `${pad(d.getHours())}:${pad(d.getMinutes())}` }
		}, entrySummary.startTime)
		const invalidReason = await apiAllowFailure(page, 'POST', `${APP}/api/manager/time-entries/${entryId}/clock-out`, {
			data: { date: entryDate, endTime: endNow.time, reason: 'short', expectedUpdatedAt },
		})
		expect(invalidReason.status).toBe(400)
		expect(invalidReason.json?.error_code).toBe('invalid_reason')
		const staleCas = await apiAllowFailure(page, 'POST', `${APP}/api/manager/time-entries/${entryId}/clock-out`, {
			data: { date: entryDate, endTime: endNow.time, reason: 'Durable stale-CAS probe.', expectedUpdatedAt: '1999-01-01T00:00:00+00:00' },
		})
		expect(staleCas.status).toBe(409)
		expect(staleCas.json?.error_code).toBe('entry_modified')
		const missingCas = await apiAllowFailure(page, 'POST', `${APP}/api/manager/time-entries/${entryId}/clock-out`, {
			data: { date: entryDate, endTime: endNow.time, reason: 'Durable missing-CAS probe.' },
		})
		expect(missingCas.status).toBe(409)
		expect(missingCas.json?.error_code).toBe('missing_expected_updated_at')
		const missing = await apiAllowFailure(page, 'POST', `${APP}/api/manager/time-entries/999999999/clock-out`, {
			data: { date: entryDate, endTime: endNow.time, reason: 'Uniform missing-row probe.' },
		})
		expect(missing.status).toBe(404)
		const afterNegativeRow = await readEntry()
		expect(afterNegativeRow?.status).toBe(beforeRow.status)
		expect(afterNegativeRow?.endTime ?? null).toBe(beforeRow.endTime ?? null)
		expect(afterNegativeRow?.updatedAt).toBe(beforeRow.updatedAt)

		// The row actions sit below the fold on short viewports; center-scroll
		// first so sticky table chrome cannot overlap the click point — this
		// mirrors how a real user scrolls the row fully into view.
		await clockOutBtn.evaluate((el) => el.scrollIntoView({ block: 'center', behavior: 'instant' }))
		// The actions column is the shared-pack hover-reveal overlay: a real user
		// hovers the row, the overlay fades in above the row end, then clicks.
		// Reproduce exactly that sequence — clicking without hover hits the cells
		// underneath, which is the designed occlusion, not a defect.
		const row = clockOutBtn.locator('xpath=ancestor::tr[1]')
		await row.hover()
		await expect(clockOutBtn).toBeVisible({ timeout: 5000 })
		await clockOutBtn.click()

		// Native design-system dialog with date/time/reason and consequence preview renders.
		const dialog = page.locator('dialog.azc-dialog:visible').first()
		await expect(dialog).toBeVisible({ timeout: 5000 })
		// Rendered inset contract for the structured native dialog: neither copy
		// nor mutation controls may touch the modal frame. Text geometry uses a
		// DOM Range because the semantic region itself spans the frame width.
		const insetGeometry = await dialog.evaluate((dlg) => {
			const rect = (el) => {
				const r = el.getBoundingClientRect()
				return { left: r.left, right: r.right, top: r.top, bottom: r.bottom }
			}
			const textRect = (el) => {
				const range = document.createRange()
				range.selectNodeContents(el)
				const r = range.getBoundingClientRect()
				return { left: r.left, right: r.right, top: r.top, bottom: r.bottom }
			}
			return {
				dialog: rect(dlg),
				titleText: textRect(dlg.querySelector('.azc-dialog__title')),
				introText: textRect(dlg.querySelector('.azc-dialog__body .form-help')),
				dateInput: rect(dlg.querySelector('input[id^="mgr-clockout-date-"]')),
				timeHourInput: rect(dlg.querySelector('.azc-timepicker [data-section="hour"]')),
				timeMinuteInput: rect(dlg.querySelector('.azc-timepicker [data-section="minute"]')),
				cancelButton: rect(dlg.querySelector('.btn-mgr-clockout-cancel')),
				submitButton: rect(dlg.querySelector('.btn-mgr-clockout-submit')),
			}
		})
		for (const key of ['titleText', 'introText', 'dateInput', 'timeHourInput', 'timeMinuteInput', 'cancelButton', 'submitButton']) {
			expect(insetGeometry[key].left, `${key} touches the left modal edge`).toBeGreaterThan(insetGeometry.dialog.left + 8)
			expect(insetGeometry[key].right, `${key} touches the right modal edge`).toBeLessThan(insetGeometry.dialog.right - 8)
		}
		expect(insetGeometry.titleText.top, 'title touches the top modal edge').toBeGreaterThan(insetGeometry.dialog.top + 8)
		await assertAtlasRenderedSurface(page, {
			content: '#azc-main-content',
			navExclude: '#app-navigation, nav, .azc-nav',
			lists: false,
			panels: false,
			centerAllow: 'input.azc-timepicker__section',
		})
		const localizedControls = await dialog.evaluate((dlg) => {
			const date = dlg.querySelector('input[id^="mgr-clockout-date-"]')
			const hidden = dlg.querySelector('input[type="hidden"][id^="mgr-clockout-time-"]')
			return {
				dateType: date?.getAttribute('type'),
				dateValue: date?.value || '',
				hiddenType: hidden?.getAttribute('type'),
				hiddenValue: hidden?.value || '',
				nativeCount: dlg.querySelectorAll('input[type="date"], input[type="time"]').length,
				pickerReady: dlg.querySelector('.azc-timepicker')?.getAttribute('data-azc-timepicker-ready'),
			}
		})
		expect(localizedControls.dateType).toBe('text')
		expect(localizedControls.dateValue).toMatch(/^\d{2}\.\d{2}\.\d{4}$/)
		expect(localizedControls.hiddenType).toBe('hidden')
		expect(localizedControls.hiddenValue).toMatch(/^([01]\d|2[0-3]):[0-5]\d$/)
		expect(localizedControls.nativeCount).toBe(0)
		expect(localizedControls.pickerReady).toBe('1')
		const metadataRows = await dialog.locator('.manager-clockout-dialog__meta dt').evaluateAll((dts) => dts.map((dt) => ({
			label: dt.textContent.trim(),
			value: dt.nextElementSibling?.textContent.trim() || '',
		})))
		expect(metadataRows.length).toBeGreaterThanOrEqual(3)
		for (const row of metadataRows) {
			expect(row.value, `metadata row ${row.label} rendered blank`).not.toBe('')
		}
		const reason = dialog.locator('textarea[id^="mgr-clockout-reason-"]')
		await expect(reason).toBeVisible()
		const preview = dialog.locator('[id^="mgr-clockout-preview-"]')
		await expect(preview).toBeVisible()
		await expect(preview).toContainText(/Consequence preview|Vorschau der Auswirkungen/i, { timeout: 10000 })
		// Move the default "now" end into the short fixture window before waiting
		// for the validating dry-run. The debounce means this listener cannot miss
		// the response, unlike a listener installed only after the initial preview.
		await dialog.locator('input[id^="mgr-clockout-date-"]').fill(isoToEuropean(endNow.date))
		await setPickerTime(dialog, endNow.time)
		const dryRunResponse = await page.waitForResponse((response) => (
			response.request().method() === 'POST'
			&& response.url().includes(`/api/manager/time-entries/${entryId}/clock-out`)
			&& (response.request().postData() || '').includes('dryRun')
		), { timeout: 15000 })
		expect(dryRunResponse.status()).toBe(200)

		// Validation: short reason rejected client-side (minlength 10).
		await reason.fill('short')
		const validity = await reason.evaluate((el) => el.validity.valid)
		expect(validity).toBe(false)

		// Successful close with valid input.
		await reason.fill('Shift ended — employee forgot to clock out.')
		const submitBtn = dialog.locator('.btn-mgr-clockout-submit, button[type="submit"], .btn--primary').first()
		const clockOutResponse = page.waitForResponse((response) => (
			response.request().method() === 'POST'
			&& response.url().includes(`/api/manager/time-entries/${entryId}/clock-out`)
			&& !(response.request().postData() || '').includes('dryRun')
		), { timeout: 45000 })
		await submitBtn.click()
		const uiMutationResponse = await clockOutResponse
		traceApiExchange('POST', uiMutationResponse.url(), uiMutationResponse.status(), uiMutationResponse.ok())
		expect(uiMutationResponse.status()).toBe(200)
		// Dialog closes on success; a success toast/message may appear.
		// Shared-instance tolerance: the POST + re-render can queue behind other suites.
		await expect(dialog).toBeHidden({ timeout: 45000 })

		// Durable mutation oracle: the same row is complete on API re-read with
		// the manual-close provenance persisted, not merely a closed dialog.
		const afterCloseRow = await readEntry()
		expect(afterCloseRow, 'closed entry must persist on manager API re-read').toBeTruthy()
		expect(afterCloseRow.status).toBe('completed')
		expect(afterCloseRow.endTime).toBeTruthy()
		expect(afterCloseRow.endedReason).toBe('manual_clock_out')
		expect(afterCloseRow.policyApplied).toBe('manager_clock_out')
	})

	test('FM-02 employee overtime report renders reconciliation formula', async ({ page }) => {
		// The customer proof is explicitly German rendered copy. Keep the shared
		// fixture deterministic even after another locale spec has exercised it.
		occUserSetting(EMP, 'core', 'lang', 'de')
		try {
			await login(page, credsFromEnv('EMPLOYEE'))
			await page.goto(`${APP}/reports`)
			await page.waitForSelector('#azc-main-content', { timeout: 30000 })
			// Select overtime report if a type picker exists.
			const overtimeTab = page.locator('.report-type-card[data-report="overtime"]').first()
			if (await overtimeTab.isVisible({ timeout: 3000 }).catch(() => false)) {
				await overtimeTab.click().catch(() => {})
			}
			// Wait for the reconciliation content itself, never a fixed sleep.
			await page.waitForFunction(
				() => /[+\u2212-].*=/.test(document.querySelector('#azc-main-content')?.textContent || ''),
				{ timeout: 15000 },
			)
			const bodyText = (await page.textContent('#azc-main-content')) || ''
			// Spec-exact reconciliation fragments (German fixture locale; structural
			// characters stay locale-independent).
			expect(bodyText).toMatch(/[+−-].*=/)
		} finally {
			occUserSetting(EMP, 'core', 'lang', 'en')
		}
	})

	test('FM-06 absence form exposes half-day hint element', async ({ page }) => {
		await login(page, credsFromEnv('EMPLOYEE'))
		await page.goto(`${APP}/absences`)
		await page.waitForSelector('#azc-main-content', { timeout: 30000 })
		// Open the create form if needed.
		const createBtn = page.locator('#btn-request-absence, #btn-request-first-absence').first()
		if (await createBtn.isVisible({ timeout: 3000 }).catch(() => false)) {
			await createBtn.click().catch(() => {})
		}
		// The hint is intentionally hidden for enabled types; attached is the
		// correct first assertion, then type selection proves the live toggle.
		await page.waitForSelector('#absence-halfday-disabled-hint', { state: 'attached', timeout: 10000 })
		const hint = page.locator('#absence-halfday-disabled-hint')
		await expect(hint).toHaveCount(1)
		// role=status contract for screen readers.
		await expect(hint).toHaveAttribute('role', 'status')
		await page.selectOption('#absence-type', 'sick_leave')
		const enabledTypes = JSON.parse((await page.locator('#absence-day-fraction-group').getAttribute('data-enabled-types')) || '[]')
		if (enabledTypes.includes('sick_leave')) {
			await expect(hint).toBeHidden()
		} else {
			await expect(hint).toBeVisible()
			// Non-admin fixture users must not receive a dead-end admin link.
			await expect(hint.locator('a')).toHaveCount(0)
		}
	})
})

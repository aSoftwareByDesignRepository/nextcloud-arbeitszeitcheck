import { test, expect } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { login, credsFromEnv } from './helpers/auth.js'
import { api, apiAllowFailure } from './helpers/api.js'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const COMPOSE_CWD = path.resolve(__dirname, '../../..')

/**
 * All SQL teardown runs through one helper — docker exec is best-effort
 * (the harness may be down) but the statements themselves are unconditional:
 * a refused product-API restore can never leak fixture state silently.
 */
function dbExec(sql) {
	try {
		return execFileSync('docker', [
			'compose', 'exec', '-T', 'mariadb', 'mariadb',
			'-u', 'nextcloud', '-pnextcloud_password', 'nextcloud', '-e', sql,
		], { cwd: COMPOSE_CWD, encoding: 'utf8', timeout: 60_000 })
	} catch { /* best-effort */ }
	return ''
}

/**
 * Deterministic cleanup for this spec's custom absence type — the API
 * DELETE can refuse (catalog locked / usage), leaking active rows that
 * poison AbsenceTypeCatalogTest.
 */
function dbDeleteGateWarningTypes() {
	dbExec(`DELETE FROM oc_at_custom_absence WHERE label LIKE 'E2E Gate Warning%'`)
}

/**
 * Tombstone backstop for the minted E2E rule — the deactivate POST can
 * legitimately refuse ('locked' 409 while the reconcile seeder holds the
 * holiday-catalog lock) and a swallowed refusal would leak an ACTIVE
 * 'E2E Annual Company Day' rule producing company-holiday instances on
 * every NW Aug-15 for every sibling spec.
 */
function dbDeactivateE2EHolidayRule() {
	dbExec(`UPDATE oc_at_holiday_rules SET active=0 WHERE state='NW' AND rule_key='d:08-15' AND scope='company'`)
}

/** Skip rows on the minted rule must not survive teardown either. */
function dbDeleteE2EHolidayRuleSkips() {
	dbExec(`DELETE s FROM oc_at_holiday_rule_skips s INNER JOIN oc_at_holiday_rules r ON s.rule_id = r.id WHERE r.state='NW' AND r.rule_key='d:08-15' AND r.scope='company'`)
}

const GATE_KEYS = ['leave_soll_effects', 'paid_absence_planned_hours_credit']

/**
 * Raw appconfig snapshot of the two credit gates (null = row absent), read
 * BEFORE the test flips them — teardown restores verbatim, never a guess.
 */
function dbReadNotificationGateBaseline() {
	const keys = GATE_KEYS.map((k) => `'${k}'`).join(',')
	const out = dbExec(`SELECT configkey, configvalue FROM oc_appconfig WHERE appid='arbeitszeitcheck' AND configkey IN (${keys})`)
	const baseline = {}
	for (const line of String(out || '').split('\n')) {
		const [k, v] = line.split('\t')
		if (GATE_KEYS.includes(k)) {
			baseline[k] = v ?? ''
		}
	}
	for (const k of GATE_KEYS) {
		if (!(k in baseline)) {
			baseline[k] = null
		}
	}
	return baseline
}

function dbRestoreNotificationGates(baseline) {
	for (const k of GATE_KEYS) {
		if (baseline[k] === null || baseline[k] === undefined) {
			dbExec(`DELETE FROM oc_appconfig WHERE appid='arbeitszeitcheck' AND configkey='${k}'`)
		} else {
			const v = String(baseline[k]).replace(/'/g, "''")
			dbExec(`INSERT INTO oc_appconfig (appid, configkey, configvalue) VALUES ('arbeitszeitcheck','${k}','${v}') ON DUPLICATE KEY UPDATE configvalue='${v}'`)
		}
	}
}

const STATE = 'NW'
const RULE_NAME = 'E2E Annual Company Day'
const RULE_KEY = 'd:08-15'
const RULE_MONTH = 8
const RULE_DAY = 15

async function listStateHolidays(page, year) {
	const res = await api(page, 'GET', `/apps/arbeitszeitcheck/api/admin/state-holidays?state=${STATE}&year=${year}`)
	expect(res.success).toBe(true)
	return res
}

function ruleInstance(res, ruleId, ymd) {
	return (res.holidays || []).find((h) => h.recurring === true && h.rule_id === ruleId && h.date === ymd)
}

/**
 * Rule rows are never deleted (stop = deactivate, stays auditable) — a rule
 * left over from an earlier run or created by the same (state, rule_key,
 * scope) tuple must be reused, not re-created. Reactivate it so the test
 * always starts from a producing rule.
 */
async function ensureRule(page, startYear) {
	const created = await apiAllowFailure(page, 'POST', '/apps/arbeitszeitcheck/api/admin/holiday-rules', {
		data: {
			state: STATE,
			name: RULE_NAME,
			kind: 'full',
			scope: 'company',
			anchor: 'date',
			month: RULE_MONTH,
			day: RULE_DAY,
			startYear,
		},
	})
	if (created.ok && created.json?.success === true) {
		return created.json.rule
	}
	// 409 dedup → reuse the existing rule for this anchor.
	const list = await listStateHolidays(page, startYear)
	const existing = (list.rules || []).find((r) => r.rule_key === RULE_KEY && r.scope === 'company')
	test.skip(!existing, 'Anchor date is covered by a persisted row, not a reusable rule')
	const reactivated = await api(page, 'POST', `/apps/arbeitszeitcheck/api/admin/holiday-rules/${existing.id}/active`, {
		data: { active: true },
	})
	expect(reactivated.success).toBe(true)
	// Normalize the reused row — a leftover may carry another name/start year.
	const updated = await api(page, 'PUT', `/apps/arbeitszeitcheck/api/admin/holiday-rules/${existing.id}`, {
		data: { name: RULE_NAME, startYear: Math.min(startYear, existing.start_year ?? startYear) },
	})
	expect(updated.success).toBe(true)
	return updated.rule
}

test.describe('Admin recurring holiday rules (AC-B9)', () => {
	test.skip(!process.env.NC_ADMIN_USER, 'Requires NC_ADMIN_USER / NC_ADMIN_PASS')

	test('create rule → years merge → skip → restore → stop; duplicate rejected', async ({ page }) => {
		await login(page, credsFromEnv('ADMIN'))

		const startYear = 2098
		const nextYear = startYear + 1
		const ymdStart = `${startYear}-08-15`
		const ymdNext = `${nextYear}-08-15`
		let ruleId = null

		try {
			const rule = await ensureRule(page, startYear)
			ruleId = rule.id
			expect(rule.rule_key).toBe(RULE_KEY)
			expect(rule.active).toBe(true)

			// Duplicate anchor+scope in the same state → 409 dedup (AC-B7).
			// Name is no differentiator — EC-B10.
			const dup = await apiAllowFailure(page, 'POST', '/apps/arbeitszeitcheck/api/admin/holiday-rules', {
				data: {
					state: STATE,
					name: 'E2E Annual Company Day (other name)',
					kind: 'full',
					scope: 'company',
					anchor: 'date',
					month: RULE_MONTH,
					day: RULE_DAY,
					startYear: startYear,
				},
			})
			expect(dup.status).toBe(409)
			expect(dup.json.reason).toBe('holiday_rule_exists')

			// The instance merges into the start year AND the following year
			// (read-time expansion — AC-B1, no persisted row needed).
			const listStart = await listStateHolidays(page, startYear)
			const instStart = ruleInstance(listStart, ruleId, ymdStart)
			expect(instStart, 'rule instance in start year').toBeTruthy()
			expect(instStart.id).toBeNull()
			expect(instStart.name).toBe(RULE_NAME)

			const listNext = await listStateHolidays(page, nextYear)
			expect(ruleInstance(listNext, ruleId, ymdNext), 'rule instance in next year').toBeTruthy()

			// Employee API carries the merged instance (additive wire keys only).
			const cal = await api(page, 'GET', `/apps/arbeitszeitcheck/api/holidays?start=${nextYear}-08-10&end=${nextYear}-08-20`)
			const calInst = (cal.holidays || []).find((h) => h.date === ymdNext && h.rule_id === ruleId)
			expect(calInst, 'employee API sees next-year instance').toBeTruthy()

			// Skip only the next year — AC-B3: instance gone there, start year kept.
			const skipped = await api(page, 'POST', `/apps/arbeitszeitcheck/api/admin/holiday-rules/${ruleId}/skips`, {
				data: { year: nextYear },
			})
			expect(skipped.success).toBe(true)

			const afterSkip = await listStateHolidays(page, nextYear)
			expect(ruleInstance(afterSkip, ruleId, ymdNext), 'skipped year has no instance').toBeUndefined()
			const ruleEntry = (afterSkip.rules || []).find((r) => r.id === ruleId)
			expect(ruleEntry, 'rule still listed for the year').toBeTruthy()
			expect(ruleEntry.skipped_years).toContain(nextYear)

			const listStartAfterSkip = await listStateHolidays(page, startYear)
			expect(ruleInstance(listStartAfterSkip, ruleId, ymdStart), 'start year unaffected by skip').toBeTruthy()

			// Undo the skip — the instance reappears (AC-B3 undo).
			const restored = await api(page, 'DELETE', `/apps/arbeitszeitcheck/api/admin/holiday-rules/${ruleId}/skips/${nextYear}`)
			expect(restored.success).toBe(true)
			const afterRestore = await listStateHolidays(page, nextYear)
			expect(ruleInstance(afterRestore, ruleId, ymdNext), 'instance back after restore').toBeTruthy()

			// Stop the series — no instance in any year anymore.
			const stopped = await api(page, 'POST', `/apps/arbeitszeitcheck/api/admin/holiday-rules/${ruleId}/active`, {
				data: { active: false },
			})
			expect(stopped.success).toBe(true)
			expect(stopped.rule.active).toBe(false)

			const listStartStopped = await listStateHolidays(page, startYear)
			expect(ruleInstance(listStartStopped, ruleId, ymdStart), 'stopped rule produces nothing').toBeUndefined()
			const listNextStopped = await listStateHolidays(page, nextYear)
			expect(ruleInstance(listNextStopped, ruleId, ymdNext), 'stopped rule produces nothing (next year)').toBeUndefined()
		} finally {
			if (ruleId !== null) {
				// API-first, then unconditional SQL backstops — a refused call
				// (e.g. 'locked' 409 under the reconcile lock) can never leak an
				// active rule or a stale skip into sibling runs.
				const skipRes = await apiAllowFailure(page, 'DELETE', `/apps/arbeitszeitcheck/api/admin/holiday-rules/${ruleId}/skips/${nextYear}`)
				if (!skipRes.ok || skipRes.json?.success !== true) {
					console.warn(`[e2e] skip restore refused (${skipRes.status}) — SQL backstop covers`)
				}
				const deact = await apiAllowFailure(page, 'POST', `/apps/arbeitszeitcheck/api/admin/holiday-rules/${ruleId}/active`, {
					data: { active: false },
				})
				if (!deact.ok || deact.json?.success !== true) {
					console.warn(`[e2e] rule deactivate refused (${deact.status}) — SQL backstop covers`)
				}
				dbDeleteE2EHolidayRuleSkips()
				dbDeactivateE2EHolidayRule()
			}
		}
	})

	test('admin UI shows the ↻ badge and the year-vs-series native dialog', async ({ page }) => {
		await login(page, credsFromEnv('ADMIN'))

		const currentYear = new Date().getFullYear()
		const ymd = `${currentYear}-08-15`
		let ruleId = null

		try {
			const rule = await ensureRule(page, currentYear)
			ruleId = rule.id

			await page.goto('/apps/arbeitszeitcheck/admin/holidays')
			await page.waitForSelector('#holiday-state-select')
			await page.selectOption('#holiday-state-select', STATE)
			await page.selectOption('#holiday-year-select', String(currentYear))

			const row = page.locator(`#holiday-tbody tr[data-rule-id="${ruleId}"]`)
			await expect(row).toBeVisible()
			await expect(row.locator('.admin-holidays-badge--rule')).toBeVisible()

			// Rule-edit dialog: open → Escape cancels without mutation →
			// reopen → rename → Save → durable re-read proves the PUT landed.
			const editBtn = row.locator('button[aria-label]').first()
			await editBtn.focus()
			await page.keyboard.press('Enter')
			const editDialog = page.locator('dialog.azc-dialog[open]')
			await expect(editDialog).toBeVisible()
			await expect(editDialog.locator('#azc-rule-edit-name')).toHaveValue(RULE_NAME)
			await page.keyboard.press('Escape')
			await expect(editDialog).toHaveCount(0)
			let rulesNow = (await listStateHolidays(page, currentYear)).rules || []
			expect(rulesNow.find((r) => r.id === ruleId)?.name, 'Escape left the name unchanged').toBe(RULE_NAME)

			await editBtn.focus()
			await page.keyboard.press('Enter')
			const editDialog2 = page.locator('dialog.azc-dialog[open]')
			await expect(editDialog2).toBeVisible()
			const renamed = `${RULE_NAME} (renamed)`
			await editDialog2.locator('#azc-rule-edit-name').fill(renamed)
			await editDialog2.locator('button.azc-btn--primary').click()
			await expect(editDialog2).toHaveCount(0)
			rulesNow = (await listStateHolidays(page, currentYear)).rules || []
			expect(rulesNow.find((r) => r.id === ruleId)?.name, 'PUT persisted the rename').toBe(renamed)

			// Keyboard path (NN-04, a11y): focus the remove action, Enter opens a
			// native <dialog> — no window.confirm anywhere in the flow.
			const removeBtn = row.locator('button[aria-label]')
			await removeBtn.last().focus()
			await page.keyboard.press('Enter')

			const dialog = page.locator('dialog.azc-dialog[open]')
			await expect(dialog).toBeVisible()
			await expect(dialog.getByText('Every year (stop the rule)')).toBeVisible()

			// Escape dismisses the dialog without mutating anything.
			await page.keyboard.press('Escape')
			await expect(dialog).toHaveCount(0)
			const afterEscape = await listStateHolidays(page, currentYear)
			expect(ruleInstance(afterEscape, ruleId, ymd), 'Escape did not mutate').toBeTruthy()

			// Reopen and choose "Only {year}" via keyboard — row turns muted skipped.
			await removeBtn.last().focus()
			await page.keyboard.press('Enter')
			const dialog2 = page.locator('dialog.azc-dialog[open]')
			await expect(dialog2).toBeVisible()
			await dialog2.getByText(`Only ${currentYear}`).focus()
			await page.keyboard.press('Enter')

			await expect(page.locator(`#holiday-tbody tr[data-rule-id="${ruleId}"].admin-holidays-row--skipped`)).toBeVisible()

			// Restore the year via API so the finally cleanup sees a clean state.
			await api(page, 'DELETE', `/apps/arbeitszeitcheck/api/admin/holiday-rules/${ruleId}/skips/${currentYear}`)
		} finally {
			if (ruleId !== null) {
				const skipRes = await apiAllowFailure(page, 'DELETE', `/apps/arbeitszeitcheck/api/admin/holiday-rules/${ruleId}/skips/${currentYear}`)
				if (!skipRes.ok || skipRes.json?.success !== true) {
					console.warn(`[e2e] skip restore refused (${skipRes.status}) — SQL backstop covers`)
				}
				const deact = await apiAllowFailure(page, 'POST', `/apps/arbeitszeitcheck/api/admin/holiday-rules/${ruleId}/active`, {
					data: { active: false },
				})
				if (!deact.ok || deact.json?.success !== true) {
					console.warn(`[e2e] rule deactivate refused (${deact.status}) — SQL backstop covers`)
				}
				dbDeleteE2EHolidayRuleSkips()
				dbDeactivateE2EHolidayRule()
			}
		}
	})
})

test.describe('Absence-type paid-gate warning (A-R4)', () => {
	test.skip(!process.env.NC_ADMIN_USER, 'Requires NC_ADMIN_USER / NC_ADMIN_PASS')

	test('warning tracks the leave-effects gate — the sick credit does not cover custom types', async ({ page }) => {
		await login(page, credsFromEnv('ADMIN'))

		const before = await api(page, 'GET', '/apps/arbeitszeitcheck/api/admin/notifications/settings')
		expect(before.success).toBe(true)
		const beforeSettings = before.settings || {}
		const orig = {
			leaveSollEffectsEnabled: beforeSettings.leaveSollEffectsEnabled === true,
			paidAbsencePlannedHoursCreditEnabled: beforeSettings.paidAbsencePlannedHoursCreditEnabled === true,
		}
		// The gate keys alone never populate updatedSettings (400 "No valid
		// settings") — the real form always posts the bank family alongside.
		// Echo the current bank values so the write is a no-op for them.
		const bankEcho = {
			overtimeBankEnabled: beforeSettings.overtimeBankEnabled === true,
			overtimeBankMaxHours: Number(beforeSettings.overtimeBankMaxHours ?? 100),
		}
		// Raw appconfig baseline of the two gates — captured BEFORE flipping so
		// teardown restores verbatim rows, never a hardcoded value.
		const gateBaseline = dbReadNotificationGateBaseline()
		let typeId = null

		try {
			const created = await api(page, 'POST', '/apps/arbeitszeitcheck/api/admin/absence-types', {
				data: {
					code: `custom_e2e_gate_${Date.now()}`,
					label: 'E2E Gate Warning Type',
					sollCredit: true,
					active: true,
				},
			})
			expect(created.type).toBeTruthy()
			typeId = created.type.id

			await api(page, 'POST', '/apps/arbeitszeitcheck/api/admin/notifications/settings', {
				data: {
					...bankEcho,
					leaveSollEffectsEnabled: false,
					paidAbsencePlannedHoursCreditEnabled: false,
				},
			})

			await page.goto('/apps/arbeitszeitcheck/admin/absence-types')
			await page.waitForSelector('#cat-tbody')

			const warning = page.locator('#cat-paid-gate-warning')
			await expect(warning).toBeVisible()
			await expect(page.locator(`#cat-tbody tr[data-soll-credit="1"]`)).not.toHaveCount(0)

			// The sick-leave credit alone does NOT silence the warning: custom
			// soll_credit types bind to the leave-effects gate only (gate
			// matrix, FM-01). This leg is the regression guard for the stale
			// "either gate" claim that survived the 1.13.5 gate rework.
			await api(page, 'POST', '/apps/arbeitszeitcheck/api/admin/notifications/settings', {
				data: { ...bankEcho, leaveSollEffectsEnabled: false, paidAbsencePlannedHoursCreditEnabled: true },
			})
			await page.reload()
			await page.waitForSelector('#cat-tbody')
			await expect(page.locator('#cat-paid-gate-warning')).toBeVisible()

			// Only re-opening the leave gate silences it.
			await api(page, 'POST', '/apps/arbeitszeitcheck/api/admin/notifications/settings', {
				data: { ...bankEcho, leaveSollEffectsEnabled: true },
			})
			await page.reload()
			await page.waitForSelector('#cat-tbody')
			await expect(page.locator('#cat-paid-gate-warning')).toBeHidden()
		} finally {
			const problems = []
			// The restore must carry the live CAS revision: a POST without
			// generalNotificationRevision silently bypasses the conflict check
			// and reverts any concurrent gate change last-writer-wins.
			const cur = await apiAllowFailure(page, 'GET', '/apps/arbeitszeitcheck/api/admin/notifications/settings')
			const rev = cur.ok ? cur.json?.settings?.generalNotificationRevision : null
			if (rev === null || rev === undefined) {
				problems.push(`notifications/settings revision unreadable (GET ${cur.status})`)
			} else {
				const restored = await apiAllowFailure(page, 'POST', '/apps/arbeitszeitcheck/api/admin/notifications/settings', {
					data: { ...bankEcho, ...orig, generalNotificationRevision: rev },
				})
				if (!restored.ok || restored.json?.success !== true) {
					problems.push(`notifications/settings restore refused (${restored.status}${restored.json?.code ? ` ${restored.json.code}` : ''})`)
				}
			}
			// Deterministic SQL backstop restores the captured rows verbatim —
			// a refusal above can never leave the gates flipped for siblings.
			dbRestoreNotificationGates(gateBaseline)
			if (typeId !== null) {
				const del = await apiAllowFailure(page, 'DELETE', `/apps/arbeitszeitcheck/api/admin/absence-types/${typeId}`)
				if (!del.ok || del.json?.success !== true) {
					console.warn(`[e2e] absence-type delete refused (${del.status}) — SQL remnant cleanup covers`)
				}
			}
			dbDeleteGateWarningTypes()
			expect(problems, 'notification-gate restore must not be refused silently').toEqual([])
		}
	})
})

// @ts-check
/**
 * Residual endpoint-specific write oracles that do not fit a larger journey.
 * Every leg invokes the exact API write and independently rereads the durable
 * flag, row, or externally visible preview effect.
 */
import { test, expect } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { loginAs } from './helpers/auth.js'
import { api } from './helpers/api.js'
import {
	ownerRole,
	shift,
	runningVacation,
	managerRow,
	serverToday,
} from './helpers/absence-mutation-fixtures.js'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const COMPOSE_CWD = path.resolve(__dirname, '../../..')
const APP = '/apps/arbeitszeitcheck'
const UNIQ = `wr${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`

function sql(statement) {
	return execFileSync('docker', [
		'compose', 'exec', '-T', 'mariadb', 'mariadb',
		'-u', 'nextcloud', '-pnextcloud_password', 'nextcloud', '-e', statement,
	], { cwd: COMPOSE_CWD, encoding: 'utf8', timeout: 60_000 })
}

function sqlScalar(query) {
	return execFileSync('docker', [
		'compose', 'exec', '-T', 'mariadb', 'mariadb', '--skip-column-names',
		'-u', 'nextcloud', '-pnextcloud_password', 'nextcloud', '-e', query,
	], { cwd: COMPOSE_CWD, encoding: 'utf8', timeout: 60_000 }).trim()
}

const splitSchedule = {
	version: 2,
	days: {
		mon: { work: true, blocks: [{ start: '06:00', end: '10:00' }, { start: '13:30', end: '16:30' }], breaks: [] },
		tue: { work: false, blocks: [], breaks: [] },
		wed: { work: false, blocks: [], breaks: [] },
		thu: { work: false, blocks: [], breaks: [] },
		fri: { work: false, blocks: [], breaks: [] },
		sat: { work: false, blocks: [], breaks: [] },
		sun: { work: false, blocks: [], breaks: [] },
	},
	split_service: {
		automatic_split: true,
		split_when_clock_out_after: '16:00',
		interruption_counts_as_break: true,
	},
}

test.describe('residual exact write oracles', () => {
	test.skip(!process.env.NC_ADMIN_USER, 'Requires NC_ADMIN_USER')

	test('feature enables persist through independent read surfaces', async ({ page }) => {
		await loginAs(page, 'ADMIN')
		await page.goto(`${APP}/admin/settings`)

		const se = await api(page, 'POST', `${APP}/api/admin/special-entitlements/enable`, {
			data: { acknowledgeRollbackWarning: true },
		})
		expect(se.special_entitlements_enabled).toBe(true)
		const types = await api(page, 'GET', `${APP}/api/admin/special-entitlement-types`)
		expect(types.success).toBe(true)
		expect(Array.isArray(types.items)).toBe(true)

		await api(page, 'POST', `${APP}/api/admin/business-trips/rollout/enable`, {
			data: { acknowledgeRollbackWarning: true },
		})
		const credit = await api(page, 'POST', `${APP}/api/admin/business-trips/credit/enable`, {
			data: { acknowledgeRollbackWarning: true },
		})
		expect(credit.business_trip_credit_enabled).toBe(true)
		const rollout = await api(page, 'GET', `${APP}/api/admin/business-trips/rollout`)
		expect(rollout.flags?.business_trip_credit_enabled).toBe(true)
	})

	test('compliance resolve persists resolved attribution through violation re-read', async ({ page }) => {
		await loginAs(page, 'ADMIN')
		await page.goto(`${APP}/compliance`)
		const marker = `atlas-resolve-${UNIQ}`
		sql(`INSERT INTO oc_at_violations
			(user_id, violation_type, description, date, time_entry_id, severity, resolved, created_at)
			VALUES ('e2e_employee', 'missing_break', '${marker}', CURDATE(), NULL, 'warning', 0, NOW())`)
		const id = Number(sqlScalar(`SELECT id FROM oc_at_violations WHERE description='${marker}' ORDER BY id DESC LIMIT 1`))
		expect(id).toBeGreaterThan(0)
		try {
			const resolved = await api(page, 'POST', `${APP}/api/compliance/violations/${id}/resolve`, { data: {} })
			expect(resolved.success).toBe(true)
			const reread = await api(page, 'GET', `${APP}/api/compliance/violations/${id}`)
			expect(reread.violation?.resolved ?? reread.resolved).toBe(true)
			expect(String(reread.violation?.resolvedBy ?? reread.resolvedBy ?? '')).not.toBe('')
		} finally {
			sql(`DELETE FROM oc_at_violations WHERE id=${id}`)
		}
	})

	test('special entitlement closePeriod persists closed status through period re-read', async ({ page }) => {
		await loginAs(page, 'ADMIN')
		await page.goto(`${APP}/admin/settings`)
		const tag = UNIQ.replace(/[^a-z0-9]/g, '').slice(0, 18)
		sql(`INSERT INTO oc_at_se_type
			(code, public_label, absence_type_code, unit, period_type, allow_negative,
			 employee_may_see_confidential_label, active, version, created_by, updated_by, created_at, updated_at)
			VALUES ('seclose${tag}', 'Atlas close oracle', 'absclose${tag}', 'days', 'calendar_year', 0, 0, 1, 1, 'atlas', 'atlas', NOW(), NOW())`)
		const typeId = Number(sqlScalar(`SELECT id FROM oc_at_se_type WHERE code='seclose${tag}'`))
		const periodKey = `pc${tag}`.slice(0, 16)
		let periodId = 0
		let snapshotId = 0
		try {
			sql(`INSERT INTO oc_at_entitlement_snapshots
				(user_id, period_key, as_of_date, effective_entitlement_days, source, calculation_trace_json,
				 computed_at, computed_by, entitlement_type_id, algorithm_version, period_start, period_end, unit, effective_amount)
				VALUES ('e2e_employee', '${periodKey}', '2020-12-31', 0, 'special_entitlement', '{}',
				 NOW(), 'atlas', ${typeId}, '1', '2020-01-01', '2020-12-31', 'days', 0)`)
			snapshotId = Number(sqlScalar(`SELECT id FROM oc_at_entitlement_snapshots WHERE period_key='${periodKey}' ORDER BY id DESC LIMIT 1`))
			sql(`INSERT INTO oc_at_se_period
				(entitlement_type_id, user_id, period_start, period_end, computed_amount, unit,
				 computation_snapshot_id, status, revision)
				VALUES (${typeId}, 'e2e_employee', '2020-01-01', '2020-12-31', 0, 'days',
				 ${snapshotId}, 'open', 1)`)
			periodId = Number(sqlScalar(`SELECT id FROM oc_at_se_period WHERE entitlement_type_id=${typeId} AND user_id='e2e_employee' AND period_start='2020-01-01' ORDER BY id DESC LIMIT 1`))
			expect(periodId).toBeGreaterThan(0)

			const closed = await api(page, 'POST', `${APP}/api/admin/special-entitlement-periods/${periodId}/close`, {
				data: { revision: 1 },
			})
			expect(closed.item?.status).toBe('closed')
			const detail = await api(page, 'GET', `${APP}/api/admin/special-entitlement-periods/${periodId}`)
			expect(detail.item?.status ?? detail.period?.status).toBe('closed')
			expect(sqlScalar(`SELECT status FROM oc_at_se_period WHERE id=${periodId}`)).toBe('closed')
		} finally {
			if (periodId) sql(`DELETE FROM oc_at_se_period WHERE id=${periodId}`)
			if (snapshotId) sql(`DELETE FROM oc_at_entitlement_snapshots WHERE id=${snapshotId}`)
			if (typeId) sql(`DELETE FROM oc_at_se_type WHERE id=${typeId}`)
		}
	})

	test('manager shorten persists the shortened end date through manager re-read', async ({ page }) => {
		test.skip(!process.env.NC_MANAGER_USER, 'Requires NC_MANAGER_USER')
		// Use the employee account, not the shared substitute fixture owner:
		// correction/cancel probes saturate the substitute's current week while
		// the employee calendar is currently free around server today.
		const userId = process.env.NC_EMPLOYEE_USER
		await loginAs(page, 'MANAGER')
		await page.goto(`${APP}/manager`)
		const absence = await runningVacation(page, userId)
		const before = await managerRow(page, userId, absence.id)
		expect(before?.status).toBe('approved')
		const today = await serverToday(page)
		const newEnd = shift(absence.endDate, -1)
		const shortened = await api(page, 'POST', `${APP}/api/manager/employee-absences/${absence.id}/shorten`, {
			data: {
				end_date: newEnd,
				expectedUpdatedAt: before.updatedAt,
				reason: `atlas manager shorten ${UNIQ}`,
			},
		})
		expect(shortened.success).toBe(true)
		const after = await managerRow(page, userId, absence.id)
		expect(after.endDate).toBe(newEnd)
		// Keep the shared calendar repeatable: once the durable reread above is
		// proven, cancel the disposable fixture instead of leaving a multi-day
		// running residue row behind.
		await api(page, 'POST', `${APP}/api/manager/employee-absences/${absence.id}/cancel`, {
			data: {
				expectedUpdatedAt: after.updatedAt,
				reason: `atlas manager shorten cleanup ${UNIQ}`,
			},
		})
	})

	test('split preview returns computed rows without persisting a model', async ({ page }) => {
		await loginAs(page, 'ADMIN')
		await page.goto(`${APP}/admin/settings`)
		const before = await api(page, 'GET', `${APP}/api/admin/working-time-models`)
		const beforeCount = (before.models ?? before.items ?? []).length
		const preview = await api(page, 'POST', `${APP}/api/admin/working-time-models/split-preview`, {
			data: { weekday_schedule: splitSchedule },
		})
		expect(preview.success).toBe(true)
		expect(preview.rows?.map((row) => row.key)).toEqual(['at_cutoff', 'just_after', 'planned_day'])
		expect(preview.cliffDeltaSeconds).toBeGreaterThanOrEqual(0)
		const after = await api(page, 'GET', `${APP}/api/admin/working-time-models`)
		expect((after.models ?? after.items ?? []).length).toBe(beforeCount)
	})
})

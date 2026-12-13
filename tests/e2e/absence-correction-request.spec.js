// @ts-check
/**
 * Completed-absence correction mutation oracle: every write is re-read through
 * the owner/manager absence list before the next command uses its CAS token.
 */
import { test, expect } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { login, credsFromEnv } from './helpers/auth.js'
import { api } from './helpers/api.js'
import {
	ownerRole,
	seedEndedVacation,
	ownerAbsence,
	managerRow,
} from './helpers/absence-mutation-fixtures.js'

const APP = '/apps/arbeitszeitcheck'
const __dirname = path.dirname(fileURLToPath(import.meta.url))
const COMPOSE_CWD = path.resolve(__dirname, '../../..')
const POLICY_KEY = 'workforce_policy_json'
const REV_KEY = 'workforce_policy_revision'
const key = () => crypto.randomUUID()

function occ(args) {
	return execFileSync('docker', [
		'compose', 'exec', '-T', '-u', 'www-data', 'nextcloud', 'php', 'occ', ...args,
	], { cwd: COMPOSE_CWD, encoding: 'utf8', timeout: 60_000 })
}

function occConfigGet(key) {
	try {
		return occ(['config:app:get', 'arbeitszeitcheck', key])
			.split('\n').map((l) => l.trim()).filter((l) => l !== '').pop() ?? ''
	} catch {
		return ''
	}
}

function occConfigSet(key, value) {
	occ(['config:app:set', 'arbeitszeitcheck', key, `--value=${value}`])
}

async function seedCompleted(mgr, emp, userId) {
	const seeded = await seedEndedVacation(mgr, userId)
	if (seeded.status !== 'approved') {
		await api(mgr, 'POST', `${APP}/api/manager/absences/${seeded.id}/approve`, { data: {} })
	}
	const owner = await ownerAbsence(emp, seeded.id)
	expect(owner?.status).toBe('approved')
	return owner
}

async function requestCorrection(emp, absence, label) {
	return api(emp, 'POST', `${APP}/api/absences/${absence.id}/correction-request`, {
		data: {
			expectedUpdatedAt: absence.updatedAt,
			reason: `atlas correction ${label}`,
			operationKey: key(label),
		},
	})
}

test.describe('Completed absence correction write oracles', () => {
	let prevPolicy = ''
	let prevRev = ''

	test.beforeAll(() => {
		prevPolicy = occConfigGet(POLICY_KEY)
		prevRev = occConfigGet(REV_KEY)
		const doc = prevPolicy ? JSON.parse(prevPolicy) : {}
		doc.pastCancellation = {
			...(typeof doc.pastCancellation === 'object' && doc.pastCancellation !== null ? doc.pastCancellation : {}),
			enabled: true,
			employeeRequests: true,
			scopedManagerApproval: true,
		}
		occConfigSet(POLICY_KEY, JSON.stringify(doc))
		occConfigSet(REV_KEY, String(Number(occConfigGet(REV_KEY) || '0') + 1))
	})

	test.afterAll(() => {
		if (prevPolicy === '') {
			occ(['config:app:delete', 'arbeitszeitcheck', POLICY_KEY])
		} else {
			occConfigSet(POLICY_KEY, prevPolicy)
		}
		if (prevRev === '') {
			occ(['config:app:delete', 'arbeitszeitcheck', REV_KEY])
		} else {
			occConfigSet(REV_KEY, prevRev)
		}
	})

	test.skip(
		!process.env.NC_MANAGER_USER || (!process.env.NC_SUBSTITUTE_USER && !process.env.NC_EMPLOYEE_USER),
		'Requires NC_MANAGER_USER/NC_MANAGER_PASS + NC_SUBSTITUTE_USER or NC_EMPLOYEE_USER creds',
	)

	test('request, withdraw, approve, decline, and direct correct persist independently', async ({ browser }) => {
		test.setTimeout(240000)
		const role = ownerRole()
		const userId = process.env[`NC_${role}_USER`]
		const mgr = await browser.newPage()
		const emp = await browser.newPage()
		await login(mgr, credsFromEnv('MANAGER'))
		await mgr.goto(`${APP}/manager`)
		await login(emp, credsFromEnv(role))
		await emp.goto(`${APP}/absences`)

		// request + withdraw: flags persist, then clear, with fresh CAS each time.
		const a1 = await seedCompleted(mgr, emp, userId)
		const req1 = await requestCorrection(emp, a1, 'request-withdraw')
		expect(req1.absence.cancelRequested).toBe(true)
		const pending1 = await ownerAbsence(emp, a1.id)
		expect(pending1.cancelRequested).toBe(true)
		expect(pending1.cancelRequestReason).toContain('atlas correction request-withdraw')
		const withdrawn = await api(emp, 'POST', `${APP}/api/absences/${a1.id}/correction-request/withdraw`, {
			data: { expectedUpdatedAt: pending1.updatedAt, operationKey: key('withdraw') },
		})
		expect(withdrawn.absence.cancelRequested).toBe(false)
		const clear1 = await ownerAbsence(emp, a1.id)
		expect(clear1.cancelRequested).toBe(false)
		expect(clear1.status).toBe('approved')

		// request + manager approve: the completed row becomes cancelled.
		const req2 = await requestCorrection(emp, clear1, 'request-approve')
		expect(req2.absence.cancelRequested).toBe(true)
		const row2 = await managerRow(mgr, userId, a1.id, a1.startDate)
		expect(row2.cancelRequested).toBe(true)
		const approved = await api(mgr, 'POST', `${APP}/api/manager/employee-absences/${a1.id}/correction-request/approve`, {
			data: { expectedUpdatedAt: row2.updatedAt, operationKey: key('approve') },
		})
		expect(approved.absence.status).toBe('cancelled')
		const afterApprove = await managerRow(mgr, userId, a1.id, a1.startDate)
		expect(afterApprove.status).toBe('cancelled')
		expect(afterApprove.cancelRequested).toBe(false)

		// request + manager decline: flags clear while the approved row survives.
		const a2 = await seedCompleted(mgr, emp, userId)
		const req3 = await requestCorrection(emp, a2, 'request-decline')
		expect(req3.absence.cancelRequested).toBe(true)
		const row3 = await managerRow(mgr, userId, a2.id, a2.startDate)
		const declined = await api(mgr, 'POST', `${APP}/api/manager/employee-absences/${a2.id}/correction-request/decline`, {
			data: { expectedUpdatedAt: row3.updatedAt, comment: 'atlas decline', operationKey: key('decline') },
		})
		expect(declined.absence.status).toBe('approved')
		const afterDecline = await managerRow(mgr, userId, a2.id, a2.startDate)
		expect(afterDecline.status).toBe('approved')
		expect(afterDecline.cancelRequested).toBe(false)

		// Direct manager correction: no request round-trip, completed row cancelled.
		const a3 = await seedCompleted(mgr, emp, userId)
		const direct = await api(mgr, 'POST', `${APP}/api/manager/employee-absences/${a3.id}/correct`, {
			data: {
				expectedUpdatedAt: a3.updatedAt,
				reason: 'atlas direct correction',
				operationKey: key('direct-correct'),
			},
		})
		expect(direct.absence.status).toBe('cancelled')
		const afterDirect = await managerRow(mgr, userId, a3.id, a3.startDate)
		expect(afterDirect.status).toBe('cancelled')

		await emp.close()
		await mgr.close()
	})
})

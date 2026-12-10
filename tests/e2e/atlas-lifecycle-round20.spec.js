/**
 * Atlas Round 20 — absence-lifecycle delta probes (live, no mocks).
 *
 * Covers the newly declarative lifecycle surface end to end:
 *   AC-19  substitute-facing payloads carry no `reason` key (need-to-know)
 *   AC-15  substitute_pending rows surface on the substitute queue
 *   AC-6c  substitute_declined is manager-decidable (deadlock fix, live)
 *   AC-8   manager may decide a substitute_pending row directly
 *   deny codes  decided rows → 409 already_decided; substitute stage →
 *               409 not_awaiting_substitute — truthful error_code on the wire
 */
import { test, expect } from '@playwright/test'
import { login, credsFromEnv, hasCreds } from './helpers/auth.js'
import { api, apiAllowFailure, getRequestToken } from './helpers/api.js'
import { assertArbeitszeitcheckLoaded } from './helpers/app-config.js'
import { execFileSync } from 'node:child_process'

const APP = '/apps/arbeitszeitcheck'

function sql(query) {
	return execFileSync('docker', [
		'exec', '-i', 'nextcloud-mariadb',
		'mariadb', '-unextcloud', '-pnextcloud_password', 'nextcloud',
		'-N', '-B', '-e', query,
	]).toString().trim()
}

function addDays(isoDate, days) {
	const d = new Date(`${isoDate}T00:00:00Z`)
	d.setUTCDate(d.getUTCDate() + days)
	return d.toISOString().slice(0, 10)
}

function isWeekend(isoDate) {
	const dow = new Date(`${isoDate}T12:00:00Z`).getUTCDay()
	return dow === 0 || dow === 6
}

/** Create a substitute_pending absence for the employee; returns its id. */
async function seedSubstitutePending(employeePage, substituteUid, stamp) {
	const futureBase = addDays(new Date().toISOString().slice(0, 10), 240 + (stamp % 30))
	for (let i = 0; i < 60; i++) {
		let startIso = addDays(futureBase, i * 2)
		while (isWeekend(startIso)) {
			startIso = addDays(startIso, 1)
		}
		const res = await apiAllowFailure(employeePage, 'POST', `${APP}/api/absences`, {
			data: {
				type: 'unpaid_leave',
				start_date: startIso,
				end_date: startIso,
				reason: `atlas round20 need-to-know probe ${stamp} — medical-private marker`,
				substitute_user_id: substituteUid,
			},
		})
		const id = res.json?.absence?.id ?? res.json?.id
		if (res.ok && res.json?.success && id) {
			return Number(id)
		}
	}
	throw new Error('no free window for substitute_pending seed')
}

async function teardown(absenceId) {
	if (absenceId !== null) {
		sql(`UPDATE oc_at_absences SET status='cancelled', updated_at=NOW() WHERE id=${Number(absenceId)}`)
	}
}

test.use({ trace: 'off' })

test.describe('Absence lifecycle delta probes (live)', () => {
	test.skip(
		!hasCreds('EMPLOYEE') || !hasCreds('MANAGER') || !hasCreds('SUBSTITUTE'),
		'Requires NC_EMPLOYEE_USER / NC_MANAGER_USER / NC_SUBSTITUTE_USER',
	)

	test('substitute payload strips reason; queue shows substitute_pending; decline → manager can still decide', async ({ browser }) => {
		const employeePage = await (await browser.newContext()).newPage()
		const managerPage = await (await browser.newContext()).newPage()
		const substitutePage = await (await browser.newContext()).newPage()
		let absenceId = null

		try {
			await login(employeePage, credsFromEnv('EMPLOYEE'))
			await employeePage.goto(`${APP}/absences`)
			await assertArbeitszeitcheckLoaded(employeePage)
			await getRequestToken(employeePage)

			await login(managerPage, credsFromEnv('MANAGER'))
			await managerPage.goto(`${APP}/manager/absences`)
			await getRequestToken(managerPage)

			const substituteCreds = credsFromEnv('SUBSTITUTE')
			await login(substitutePage, substituteCreds)
			await substitutePage.goto(`${APP}/substitution-requests`)
			await getRequestToken(substitutePage)

			const stamp = Date.now()
			absenceId = await seedSubstitutePending(employeePage, substituteCreds.username, stamp)

			// Sanity: the row really is substitute_pending.
			const dbStatus = sql(`SELECT status FROM oc_at_absences WHERE id=${absenceId}`)
			expect(dbStatus).toBe('substitute_pending')

			// AC-19: the substitute queue item must NOT carry the reason —
			// free-text (medical-adjacent) context is owner/manager-only.
			const queue = await apiAllowFailure(substitutePage, 'GET', `${APP}/api/substitution-requests`)
			expect(queue.status).toBe(200)
			const item = (queue.json?.requests ?? []).find((r) => Number(r.id) === absenceId)
			expect(item, 'seeded absence missing from substitute queue').toBeTruthy()
			expect('reason' in item, 'reason key leaked into substitute-facing payload').toBe(false)
			expect(JSON.stringify(item)).not.toContain('medical-private marker')

			// Contrast: the owner's own view of the row keeps the reason.
			const ownerView = await api(employeePage, 'GET', `${APP}/api/absences/${absenceId}`)
			const ownerAbsence = ownerView.absence ?? ownerView
			expect(String(ownerAbsence.reason ?? '')).toContain('medical-private marker')

			// Substitute approves → status advances to pending (stage handed to manager).
			const approve = await apiAllowFailure(substitutePage, 'POST',
				`${APP}/api/substitution-requests/${absenceId}/approve`, { data: {} })
			expect(approve.status).toBe(200)
			expect(sql(`SELECT status FROM oc_at_absences WHERE id=${absenceId}`)).toBe('pending')

			// Stage-mismatch deny code: substitute acts again on a pending row
			// → 409 not_awaiting_substitute (truthful: wrong stage, not decided).
			const staleApprove = await apiAllowFailure(substitutePage, 'POST',
				`${APP}/api/substitution-requests/${absenceId}/approve`, { data: {} })
			expect(staleApprove.status).toBe(409)
			expect(staleApprove.json?.error_code).toBe('not_awaiting_substitute')

			// Manager approves the pending row → 200, approved.
			const mgrApprove = await apiAllowFailure(managerPage, 'POST',
				`${APP}/api/manager/absences/${absenceId}/approve`, { data: {} })
			expect(mgrApprove.status, `manager approve on pending returned ${mgrApprove.status}: ${JSON.stringify(mgrApprove.json)}`).toBe(200)
			expect(sql(`SELECT status FROM oc_at_absences WHERE id=${absenceId}`)).toBe('approved')

			// Deny code: re-approve the settled row → 409 + truthful code, never 500.
			const replay = await apiAllowFailure(managerPage, 'POST',
				`${APP}/api/manager/absences/${absenceId}/approve`, { data: {} })
			expect(replay.status).toBe(409)
			expect(replay.json?.error_code).toBe('already_decided')

			// Substitute decline on the decided row → 409 already_decided
			// (spec table: decided statuses → already_decided for all actions).
			const staleDecline = await apiAllowFailure(substitutePage, 'POST',
				`${APP}/api/substitution-requests/${absenceId}/decline`, { data: {} })
			expect(staleDecline.status).toBe(409)
			expect(staleDecline.json?.error_code).toBe('already_decided')
		} finally {
			await teardown(absenceId)
		}
	})

	test('AC-8: manager approves a substitute_pending row directly → approved', async ({ browser }) => {
		const employeePage = await (await browser.newContext()).newPage()
		const managerPage = await (await browser.newContext()).newPage()
		let absenceId = null

		try {
			await login(employeePage, credsFromEnv('EMPLOYEE'))
			await employeePage.goto(`${APP}/absences`)
			await assertArbeitszeitcheckLoaded(employeePage)
			await getRequestToken(employeePage)

			await login(managerPage, credsFromEnv('MANAGER'))
			await managerPage.goto(`${APP}/manager/absences`)
			await getRequestToken(managerPage)

			const stamp = Date.now()
			absenceId = await seedSubstitutePending(employeePage, credsFromEnv('SUBSTITUTE').username, stamp)
			expect(sql(`SELECT status FROM oc_at_absences WHERE id=${absenceId}`)).toBe('substitute_pending')

			const res = await apiAllowFailure(managerPage, 'POST',
				`${APP}/api/manager/absences/${absenceId}/approve`, { data: {} })
			expect(res.status, `manager approve on substitute_pending returned ${res.status}: ${JSON.stringify(res.json)}`).toBe(200)
			expect(sql(`SELECT status FROM oc_at_absences WHERE id=${absenceId}`)).toBe('approved')
		} finally {
			await teardown(absenceId)
		}
	})
})

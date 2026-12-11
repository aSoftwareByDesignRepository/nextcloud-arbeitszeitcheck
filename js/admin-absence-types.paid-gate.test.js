/**
 * @vitest-environment jsdom
 *
 * Paid-gate warning matrix (A-R4): a custom "Counts as paid absence" type
 * binds to the leave-effects gate ONLY — the sick-leave credit does not
 * cover custom types (AbsenceTypeCatalog::gateRequirement, FM-01 spec
 * absence-lifecycle-truth).
 *
 * Regression guard for the stale OR-gate semantics that survived the
 * 1.13.5 gate rework: the warning must stay visible while leave effects
 * are off, even if the sick opt-in is on — that combination is exactly
 * the misconfiguration the warning exists to surface.
 */

import { beforeAll, describe, expect, it } from 'vitest'

/** @type {typeof window.__ArbeitszeitCheckAdminAbsenceTypesTestables} */
let t

beforeAll(async () => {
	window.ArbeitszeitCheckUtils = {
		$: (sel) => document.querySelector(sel),
		on: (el, ev, fn) => el.addEventListener(ev, fn),
		$$: () => [],
	}
	window.OC = { generateUrl: (u) => u, requestToken: 'test' }
	await import('./admin-absence-types.js')
	t = window.__ArbeitszeitCheckAdminAbsenceTypesTestables
})

describe('paidGateWarningVisible (A-R4)', () => {
	it('warns while leave effects are off and a paid type exists', () => {
		expect(t.paidGateWarningVisible({ leaveSollEffectsEnabled: false }, 1)).toBe(true)
	})

	it('still warns when only the sick-leave credit is on — it does not cover custom types', () => {
		// The critical leg: OR-gate semantics would hide the warning here,
		// telling the admin the type is live while the server never credits it.
		expect(t.paidGateWarningVisible(
			{ leaveSollEffectsEnabled: false, paidAbsenceCreditEnabled: true }, 1,
		)).toBe(true)
	})

	it('hides once leave effects are on, and when no paid type exists', () => {
		expect(t.paidGateWarningVisible({ leaveSollEffectsEnabled: true }, 1)).toBe(false)
		expect(t.paidGateWarningVisible({ leaveSollEffectsEnabled: false }, 0)).toBe(false)
		expect(t.paidGateWarningVisible({}, 0)).toBe(false)
	})
})

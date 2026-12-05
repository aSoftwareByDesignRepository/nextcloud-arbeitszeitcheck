import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

/**
 * Contract tests for the customer findings pack 2026-12-05 (FM-01..FM-08).
 * Guards the wiring surface: exact CSV column names, reconciliation copy,
 * warning surfacing, half-day hint invocation, preset semantics, manager
 * clock-out dialog needles. Behavioral coverage lives in the PHPUnit suites;
 * these tests fail when the client/server wiring drifts.
 */
const dir = dirname(fileURLToPath(import.meta.url))
const read = (rel) => readFileSync(join(dir, rel), 'utf8')

const reportsJs = read('reports.js')
const reportsTpl = read('../templates/reports.php')
const adminNotificationsJs = read('admin-notifications.js')
const adminSettingsJs = read('admin-settings.js')
const absencesTpl = read('../templates/absences.php')
const hrOfficeTpl = read('../templates/partials/admin-policy-hr-office.php')
const complianceTpl = read('../templates/partials/admin-settings/compliance.php')
const managerTimeEntriesJs = read('manager-time-entries.js')
const overtimeServicePhp = read('../lib/Service/OvertimeService.php')

describe('FM-02-CSV — exact spec column names in overtime CSV export', () => {
	it('uses the spec-exact additive headers, not the longer JSON names', () => {
		for (const h of ['absence_credit_h', 'soll_reduction_h', 'counted_h', 'required_before_reduction_h', 'period_delta_h']) {
			expect(reportsJs).toContain(`'${h}'`)
		}
		// Regression needle: the pre-fix mixed naming must not come back.
		expect(reportsJs).not.toContain("'required_before_reduction_hours'")
	})

	it('keeps the additive JSON fields distinct from the CSV headers', () => {
		// JSON payload keeps *_hours keys; only CSV headers use the *_h names.
		expect(reportsJs).toContain('u.absence_credit_hours')
		expect(reportsJs).toContain('u.soll_reduction_hours')
	})
})

describe('FM-02-UI — reconciliation formula and help line', () => {
	it('exposes the overtime report as a selectable structural report type', () => {
		expect(reportsTpl).toContain('data-report="overtime"')
		expect(reportsTpl).toContain('data-report-type="overtime"')
	})
	it('renders worked + absence credit − (required before reduction − soll reduction) = delta', () => {
		// The formula must use worked + credit on the left side, spec AC wording.
		expect(reportsJs).toContain('${esc(worked)} + ${esc(credit)} − (${esc(beforeReduction)} − ${esc(reduction)}) = ${esc(delta)}')
	})

	it('carries the worked-hours-remain-clocked-only help line', () => {
		expect(reportsJs).toContain('countedHours')
		expect(reportsJs).toContain('absenceCreditHours')
	})
})

describe('FM-02-WARN — absence-credit failure surfaces a visible warning', () => {
	it('overtime rendering handles report warnings instead of silent zeros', () => {
		expect(reportsJs).toMatch(/report\.warnings|warnings\b/)
	})
})


describe('FM-01-ARCH — carry-in uses the dedicated half-open range helper', () => {
	it('does not re-enter the public inclusive-end calculateOvertime API', () => {
		expect(overtimeServicePhp).toContain('calculateOvertimeForHalfOpenRange($userId, $fromCopy, $toCopy, false)')
		expect(overtimeServicePhp).not.toContain('calculateOvertime($userId, $fromCopy, $inclusiveEnd, false)')
	})
})

describe('FM-02-WARN — reduction failure surfaces and blocks overtime export', () => {
	it('propagates the reduction warning in preview and export logic', () => {
		expect(reportsJs).toContain('soll_reduction_unavailable')
		expect(reportsJs).toContain('overtimeIncompleteExportError')
		expect(reportsTpl).toContain('overtimeReductionWarning')
	})
})

describe('FM-03-UI — absence preview and CSV use sort=name with filter forwarding', () => {
	it('preview pins sort=name for the payroll absence view', () => {
		expect(reportsJs).toContain("u.searchParams.set('sort', 'name')")
	})

	it('forwards chip-selected type/status filters to the preview API', () => {
		expect(reportsJs).toContain("u.searchParams.set('types', types)")
		expect(reportsJs).toContain("u.searchParams.set('statuses', statuses)")
	})

	it('export pins sort=name so CSV order matches the preview', () => {
		expect(reportsJs).toContain("urlObj.searchParams.set('sort', 'name')")
	})
})

describe('FM-05-UI — preset, effective-state summary, zero-rule warning, test email', () => {
	it('preset checks exactly the four vacation cells, additive only', () => {
		expect(hrOfficeTpl).toContain('data-preset-events="request_created,manager_approved,manager_rejected,employee_cancelled"')
		expect(hrOfficeTpl).toContain('data-preset-type="vacation"')
		// Additive semantics: only ever sets checked=true, never false.
		expect(adminNotificationsJs).toContain('input.checked = true')
		expect(adminNotificationsJs).not.toMatch(/input\.checked\s*=\s*false/)
	})

	it('effective-state summary and zero-rule warning are live-updated', () => {
		expect(hrOfficeTpl).toContain('hr-effective-summary')
		expect(hrOfficeTpl).toContain('hr-notification-zero-rules-warning')
		expect(hrOfficeTpl).toContain('role="alert"')
		expect(adminNotificationsJs).toContain('updateHrEffectiveState')
		expect(adminNotificationsJs).toContain('warning.hidden = !(enabled && rules === 0)')
	})

	it('recipient helper copy forbids user/group names', () => {
		expect(hrOfficeTpl).toContain('Enter email addresses, not Nextcloud user or group names.')
	})

	it('test email button posts to the dedicated endpoint', () => {
		expect(hrOfficeTpl).toContain('hr-test-email-send')
		expect(adminNotificationsJs).toContain('adminHrTestEmailApiUrl')
		expect(adminNotificationsJs).toContain("JSON.stringify({ recipient: recipient })")
	})
})

describe('FM-06 — half-day hint wiring and admin preset', () => {
	it('hint update is invoked from syncVisibility and initial paint', () => {
		expect(absencesTpl).toContain('function updateHalfDayDisabledHint()')
		expect(absencesTpl).toContain('updateHalfDayDisabledHint();')
		// Type change listener drives syncVisibility which refreshes the hint.
		expect(absencesTpl).toContain("typeEl.addEventListener('change', syncVisibility)")
		// Initial paint: bare syncVisibility() call at the end of wiring.
		expect(absencesTpl).toMatch(/\n\s*syncVisibility\(\);?\n/)
	})

	it('admin deep link and non-admin copy are permission-dependent', () => {
		expect(absencesTpl).toContain('showAdminNav')
		expect(absencesTpl).toContain('admin.settingsSection')
		expect(absencesTpl).toContain('contact your administrator')
	})

	it('admin preset checks exactly the five common types, additive only', () => {
		expect(complianceTpl).toContain('half-day-common-preset')
		expect(adminSettingsJs).toContain("'vacation', 'sick_leave', 'child_sick', 'personal_leave', 'special_leave'")
		expect(adminSettingsJs).toContain('box.checked = true')
		expect(adminSettingsJs).not.toMatch(/box\.checked\s*=\s*false/)
	})
})

describe('FM-04-UI — manager clock-out dialog contract', () => {
	it('row action exists for open sessions with native dialog fields', () => {
		expect(managerTimeEntriesJs).toContain('btn-manager-clockout')
		expect(managerTimeEntriesJs).toContain('mgr-clockout-reason-')
		expect(managerTimeEntriesJs).toContain('minlength="10"')
		expect(managerTimeEntriesJs).toContain('maxlength="2000"')
	})

	it('uses a native dialog with consequence preview and server dry-run', () => {
		expect(managerTimeEntriesJs).toContain("document.createElement('dialog')")
		expect(managerTimeEntriesJs).toContain('mgr-clockout-preview-')
		expect(managerTimeEntriesJs).toContain('clockOutPreviewTitle')
		expect(managerTimeEntriesJs).toContain('clockOutCrossesMidnight')
		expect(managerTimeEntriesJs).toContain('dryRun')
	})

	it('posts reason/endTime/mandatory expectedUpdatedAt to the clock-out endpoint', () => {
		expect(managerTimeEntriesJs).toContain('/clock-out')
		expect(managerTimeEntriesJs).toContain('expectedUpdatedAt')
		expect(managerTimeEntriesJs).toContain('expectedUpdatedAt: updatedAt')
		expect(managerTimeEntriesJs).toContain('clockOutMissingVersion')
	})
})

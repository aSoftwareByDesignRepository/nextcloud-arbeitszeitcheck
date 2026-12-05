/**
 * @vitest-environment jsdom
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

function isoFromEuropean(value) {
	const [d, m, y] = String(value).split('.')
	return `${y}-${m}-${d}`
}

function stageReportsDom() {
	document.body.innerHTML = `
		<form id="report-scope-form">
			<input type="radio" name="report_scope" value="manager_team" checked>
			<input type="radio" id="scope-manager-single-team" name="report_scope" value="manager_single_team">
			<select id="manager-team-select" name="manager_team_id" disabled><option value="">team</option></select>
		</form>
		<div class="report-types-grid" role="radiogroup">
			<button type="button" class="report-type-card btn-select-report" data-report="monthly" data-label-select="Select" data-label-selected="Selected"><span class="report-type-card__action-label">Select</span></button>
			<button type="button" class="report-type-card btn-select-report" data-report="overtime" data-label-select="Select" data-label-selected="Selected"><span class="report-type-card__action-label">Select</span></button>
			<button type="button" class="report-type-card btn-select-report" data-report="absence" data-label-select="Select" data-label-selected="Selected"><span class="report-type-card__action-label">Select</span></button>
		</div>
		<section id="report-parameters" hidden></section>
		<form id="report-form">
			<input type="hidden" id="report-type" value="">
			<input type="hidden" id="report-scope" value="">
			<input type="hidden" id="report-team-users" value="">
			<input id="start-date" value="">
			<input id="end-date" value="">
			<select id="format"><option value="csv" selected>csv</option><option value="json">json</option></select>
			<select id="report-team-variant"><option value="time_entries" selected>time</option><option value="summary">summary</option></select>
			<select id="report-export-layout"><option value="long" selected>long</option></select>
			<button type="button" id="btn-preview-report">Preview</button>
			<button type="submit" id="btn-generate-report">Generate</button>
		</form>
		<div id="report-team-variant-group"></div>
		<div id="report-export-layout-group"></div>
		<div id="report-absence-filters-group"></div>
		<section id="report-preview" hidden>
			<h3 id="report-preview-heading" tabindex="-1">Preview</h3>
			<div id="report-preview-live"></div>
			<div id="report-preview-content"></div>
		</section>
	`
}

function teamReportPayload(overrides = {}) {
	return {
		success: true,
		report: {
			type: 'team',
			period: { start: '2026-02-01', end: '2026-02-28' },
			bank_enabled: false,
			warnings: [],
			members: [{
				user_id: 'e2e_employee',
				display_name: 'Employee Example',
				total_hours: 42,
				absence_credit_hours: 2,
				absence_credit_error: false,
				soll_reduction_hours: 1,
				soll_reduction_error: false,
				counted_hours: 44,
				required_hours_before_reduction: 41,
				period_delta_hours: 3,
				required_hours: 40,
				required_hours_basis: 'fixed',
				overtime_hours: 3,
				cumulative_balance: 12.5,
				effective_balance: 12.5,
				bank_enabled: false,
				banked_hours: null,
				payout_eligible_hours: null,
			}],
			...overrides,
		},
	}
}

function jsonResponse(payload) {
	return Promise.resolve({
		ok: true,
		status: 200,
		text: () => Promise.resolve(JSON.stringify(payload)),
		json: () => Promise.resolve(payload),
	})
}

async function flush(turns = 8) {
	for (let i = 0; i < turns; i++) {
		await new Promise((resolve) => setTimeout(resolve, 0))
	}
}

describe('reports overtime team-scope download', () => {
	const originalDocumentAddEventListener = document.addEventListener
	let blobParts = []
	let anchorClicks = null
	let anchorHrefs = []
	let teamReportUrls = []
	let domReadyHandler = null

	beforeEach(() => {
		vi.resetModules()
		blobParts = []
		teamReportUrls = []
		anchorHrefs = []
		domReadyHandler = null
		document.addEventListener = vi.fn((type, handler, ...args) => {
			if (type === 'DOMContentLoaded') {
				domReadyHandler = handler
				return
			}
			return originalDocumentAddEventListener.call(document, type, handler, ...args)
		})
		stageReportsDom()
		anchorClicks = vi.spyOn(window.HTMLAnchorElement.prototype, 'click').mockImplementation(function () { anchorHrefs.push(this.href) })
		window.HTMLElement.prototype.scrollIntoView = vi.fn()
		window.ArbeitszeitCheckDatepicker = { convertEuropeanToISO: isoFromEuropean }
		window.ArbeitszeitCheckCsv = { cell: (value) => value == null ? '' : String(value) }
		window.URL.createObjectURL = vi.fn(() => 'blob:overtime')
		window.URL.revokeObjectURL = vi.fn()
		vi.stubGlobal('Blob', class {
			constructor(parts, options) {
				this.parts = parts
				this.options = options
				blobParts.push(parts.join(''))
			}
		})
		window.ArbeitszeitCheck = {
			page: 'reports',
			canAccessReports: true,
			isAdmin: false,
			isManager: true,
			apiUrl: {
				team: '/apps/arbeitszeitcheck/api/reports/team',
				overtime: '/apps/arbeitszeitcheck/api/reports/overtime',
				absence: '/apps/arbeitszeitcheck/api/reports/absence',
			},
			exportUrl: {
				absences: '/apps/arbeitszeitcheck/export/absences',
				compliance: '/apps/arbeitszeitcheck/export/compliance',
			},
			l10n: {
				teamDownloadWorkingTimeOnly: 'Team download is not available for this export type. Choose a supported export type or adjust the report scope.',
				overtimeIncompleteExportError: 'The overtime calculation is incomplete because absence data could not be loaded. The export is blocked to prevent incorrect payroll data.',
			},
		}
	})

	afterEach(() => {
		document.addEventListener = originalDocumentAddEventListener
		anchorClicks.mockRestore()
		vi.unstubAllGlobals()
	})

	async function boot(payload, reportType = 'overtime') {
		window.fetch = vi.fn((url) => {
			if (String(url).includes('/api/manager/teams')) {
				return jsonResponse({ success: true, teams: [] })
			}
			if (String(url).includes('/api/reports/team')) {
				teamReportUrls.push(String(url))
				return jsonResponse(payload)
			}
			if (String(url).includes('/api/reports/absence')) {
				return jsonResponse(payload)
			}
			return jsonResponse({ success: false, error: `unexpected fetch ${url}` })
		})
		await import('./reports.js')
		expect(domReadyHandler).toBeTypeOf('function')
		domReadyHandler()
		await flush()
		document.querySelector(`.report-type-card[data-report="${reportType}"]`).click()
		document.getElementById('report-form').requestSubmit()
		await flush(12)
	}

	it('downloads a truthful CSV for a complete team overtime preview instead of hitting the generic team gate', async () => {
		await boot(teamReportPayload())

		expect(teamReportUrls.length).toBeGreaterThan(0)
		expect(teamReportUrls.every((url) => new URL(url, window.location.origin).searchParams.get('includeOvertimeDetails') === '1')).toBe(true)
		expect(blobParts.length).toBe(1)
		expect(anchorClicks).toHaveBeenCalledTimes(1)
		expect(blobParts[0]).toContain('user_id;display_name;worked_h;required_h')
		expect(blobParts[0]).toContain('e2e_employee;Employee Example;42;40;3;0;12.5')
		expect(blobParts[0]).toContain('fixed')
		expect(document.querySelector('#report-preview-content .report-error')).toBeNull()
		expect(document.getElementById('report-preview-content').textContent).not.toContain('Switch to personal scope')
	})

	it('still exports a truthful header-only CSV for an empty team overtime report', async () => {
		await boot(teamReportPayload({ members: [] }))

		expect(blobParts.length).toBe(1)
		expect(anchorClicks).toHaveBeenCalledTimes(1)
		expect(blobParts[0]).toContain('user_id;display_name;worked_h;required_h')
		expect(blobParts[0]).not.toContain('e2e_employee')
		expect(document.querySelector('#report-preview-content .report-error')).toBeNull()
	})

	it('keeps incomplete team overtime data blocked before download with the payroll-specific error', async () => {
		await boot(teamReportPayload({
			warnings: ['soll_reduction_unavailable'],
			members: [{
				...teamReportPayload().report.members[0],
				soll_reduction_error: true,
			}],
		}))

		expect(blobParts.length).toBe(0)
		expect(anchorClicks).not.toHaveBeenCalled()
		const error = document.querySelector('#report-preview-content .report-error')
		expect(error).not.toBeNull()
		expect(error.textContent).toContain('overtime calculation is incomplete')
		expect(error.textContent).not.toContain('Switch to personal scope')
	})

	it('keeps scoped absence exports on their dedicated manager-scope path instead of the overtime team gate', async () => {
		await boot({
			success: true,
			report: {
				type: 'absence',
				period: { start: '2026-02-01', end: '2026-02-28' },
				total_absences: 0,
				absences_by_type: {},
				absences_by_status: {},
				details: [],
			},
		}, 'absence')

		expect(blobParts.length).toBe(0)
		expect(anchorClicks).toHaveBeenCalled()
		expect(anchorHrefs.length).toBeGreaterThan(0)
		const exportUrls = anchorHrefs.map((href) => new URL(href, window.location.origin))
		expect(exportUrls.every((url) => url.pathname === '/apps/arbeitszeitcheck/export/absences')).toBe(true)
		expect(exportUrls.every((url) => url.searchParams.get('scope') === 'managed')).toBe(true)
		expect(document.querySelector('#report-preview-content .report-error')).toBeNull()
	})
})

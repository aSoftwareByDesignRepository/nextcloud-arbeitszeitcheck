/**
 * @vitest-environment jsdom
 *
 * FM-05 team-planning filters: the type filter is derived from the payload the
 * caller is allowed to see (manager type labels vs. peer privacy labels), so it
 * can never enumerate a hidden type; person/status/type filters compose and the
 * reset clears all three.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'

function ymd(date) {
	const m = String(date.getMonth() + 1).padStart(2, '0')
	const d = String(date.getDate()).padStart(2, '0')
	return date.getFullYear() + '-' + m + '-' + d
}

function today() {
	const d = new Date()
	d.setHours(0, 0, 0, 0)
	return d
}

function stageDom() {
	document.body.innerHTML = `
		<div id="tp-root" data-enabled="1" data-api-url="/apps/arbeitszeitcheck/api/team-planning/absences">
			<button type="button" id="tp-prev-month"></button>
			<span id="tp-month-label"></span>
			<button type="button" id="tp-next-month"></button>
			<div id="tp-filter-person-field">
				<input type="search" id="tp-filter-person">
			</div>
			<select id="tp-filter-status">
				<option value="">All statuses</option>
				<option value="approved">Approved</option>
				<option value="pending">Requested</option>
				<option value="planned">Vacation wishes</option>
			</select>
			<select id="tp-filter-type"><option value="">All types</option></select>
			<button type="button" id="tp-filter-reset"></button>
			<p id="tp-status"></p>
			<div id="tp-grid"></div>
			<div id="tp-cards"></div>
			<div id="tp-empty" hidden></div>
			<div id="tp-pager" hidden><button type="button" id="tp-load-more"></button></div>
		</div>
	`
}

const TODAY = ymd(today())
const TOMORROW = ymd(new Date(today().getTime() + 86400000))

const MANAGER_ROWS = [
	{
		id: 1, userId: 'alice', displayName: 'Alice A', type: 'vacation', typeLabel: 'Vacation',
		startDate: TODAY, endDate: TOMORROW, days: 2, status: 'approved', statusClass: 'approved',
	},
	{
		id: 2, userId: 'bob', displayName: 'Bob B', type: 'sick_leave', typeLabel: 'Sick leave',
		startDate: TODAY, endDate: TOMORROW, days: 2, status: 'pending', statusClass: 'pending',
	},
]

async function boot(rows) {
	window.AzcApi = {
		fetch: vi.fn(() => Promise.resolve({
			ok: true,
			data: { scope: 'manager', absences: rows, page: 1, hasMore: false },
		})),
	}
	await import('./team-planning.js')
	await new Promise((resolve) => setTimeout(resolve, 0))
}

function typeOptions() {
	return Array.from(document.getElementById('tp-filter-type').options).map((o) => o.value)
}

function gridRows() {
	return Array.from(document.querySelectorAll('#tp-grid tbody tr'))
}

beforeEach(() => {
	vi.resetModules()
	stageDom()
})

describe('team planning filters', () => {
	it('derives type options from the whitelisted payload only', async () => {
		await boot(MANAGER_ROWS)
		expect(typeOptions()).toEqual(['', 'Vacation', 'Sick leave'])
	})

	it('narrows the grid by type and composes with the status filter', async () => {
		await boot(MANAGER_ROWS)
		expect(gridRows().length).toBe(2)

		const typeInput = document.getElementById('tp-filter-type')
		typeInput.value = 'Vacation'
		typeInput.dispatchEvent(new Event('change'))
		expect(gridRows().length).toBe(1)
		expect(gridRows()[0].textContent).toContain('Alice A')

		const statusInput = document.getElementById('tp-filter-status')
		statusInput.value = 'pending'
		statusInput.dispatchEvent(new Event('change'))
		expect(gridRows().length).toBe(0)

		document.getElementById('tp-filter-reset').click()
		expect(typeInput.value).toBe('')
		expect(statusInput.value).toBe('')
		expect(gridRows().length).toBe(2)
	})

	it('never offers a type the peer payload does not expose', async () => {
		window.AzcApi = {
			fetch: vi.fn(() => Promise.resolve({
				ok: true,
				data: {
					scope: 'peer',
					absences: [
						{
							displayName: 'Peer One', startDate: TODAY, endDate: TOMORROW,
							statusClass: 'approved', typeLabel: 'Absence',
						},
					],
					page: 1,
					hasMore: false,
				},
			})),
		}
		await import('./team-planning.js')
		await new Promise((resolve) => setTimeout(resolve, 0))
		expect(typeOptions()).toEqual(['', 'Absence'])
	})
})

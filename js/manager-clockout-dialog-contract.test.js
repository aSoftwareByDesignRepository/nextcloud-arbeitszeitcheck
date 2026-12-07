import { describe, expect, it } from 'vitest'
import fs from 'node:fs'
import path from 'node:path'

const css = fs.readFileSync(path.resolve(process.cwd(), 'css/app.css'), 'utf8')
const managerTimeEntriesJs = fs.readFileSync(path.resolve(process.cwd(), 'js/manager-time-entries.js'), 'utf8')

function cssRule(selector) {
	const needle = `${selector} {`
	const start = css.indexOf(needle)
	expect(start, `missing CSS rule for ${selector}`).toBeGreaterThanOrEqual(0)
	const bodyStart = start + needle.length
	const end = css.indexOf('\n}', bodyStart)
	expect(end, `unterminated CSS rule for ${selector}`).toBeGreaterThan(bodyStart)
	return css.slice(bodyStart, end)
}

describe('manager clock-out structured dialog layout contract', () => {
	it('keeps structured dialog content inside canonical spacing-token insets', () => {
		const title = cssRule('dialog.azc-dialog:has(> .azc-dialog__body) > .azc-dialog__title')
		expect(title).toContain('padding: var(--azc-space-5) var(--azc-space-5) 0;')

		const body = cssRule('dialog.azc-dialog .azc-dialog__body')
		expect(body).toContain('padding: var(--azc-space-4) var(--azc-space-5) var(--azc-space-5);')
		expect(body).not.toMatch(/padding:\s*0(?:\s|;)/)

		const actions = cssRule('dialog.azc-dialog:has(.azc-dialog__body) .azc-dialog__actions')
		expect(actions).toContain('padding: var(--azc-space-4) var(--azc-space-5);')
		expect(actions).not.toMatch(/padding:\s*0(?:\s|;)/)
	})

	it('keeps canonical nonzero insets on small screens', () => {
		const mediaStart = css.indexOf('@media (max-width: 480px) {', css.indexOf('dialog.azc-dialog:has(.azc-dialog__body) .azc-dialog__actions'))
		expect(mediaStart).toBeGreaterThanOrEqual(0)
		const media = css.slice(mediaStart, css.indexOf('\n}\n\n/* === app-feedback', mediaStart))
		expect(media).toContain('padding: var(--azc-space-4) var(--azc-space-4) 0;')
		expect(media).toContain('padding: var(--azc-space-3) var(--azc-space-4) var(--azc-space-4);')
	})
})


describe('manager clock-out r90 regression contracts', () => {
	it('resets body-mounted metadata definition rows away from the NC core dt pin', () => {
		const list = cssRule('dialog.azc-dialog .manager-clockout-dialog__meta')
		expect(list).toContain('display: grid;')
		expect(list).toContain('grid-template-columns: minmax(7rem, max-content) minmax(0, 1fr);')

		const resetNeedle = 'dialog.azc-dialog .manager-clockout-dialog__meta dt,\ndialog.azc-dialog .manager-clockout-dialog__meta dd {'
		const resetStart = css.indexOf(resetNeedle)
		expect(resetStart, 'missing dt/dd core-reset rule').toBeGreaterThanOrEqual(0)
		const reset = css.slice(resetStart, css.indexOf('\n}', resetStart))
		expect(reset).toContain('display: block;')
		expect(reset).toContain('width: auto;')
		expect(reset).toContain('text-align: start;')
		expect(reset).toContain('white-space: normal;')
	})

	it('scopes canonical callout layout and semantic accents to native azc dialogs', () => {
		expect(css).toContain(':is(.modal-backdrop, dialog.azc-dialog) .azc-callout {')
		const notificationCss = fs.readFileSync(path.resolve(process.cwd(), 'css/common/notification-surfaces.css'), 'utf8')
		expect(notificationCss).toContain(':is(.modal-backdrop, dialog.azc-dialog) .azc-callout--info')
		expect(notificationCss).toContain(':is(.modal-backdrop, dialog.azc-dialog) .azc-callout--warning')
		expect(notificationCss).toContain('border-left-width: 5px;')
	})

	it('uses localized picker controls for end date/time and keeps the canonical hidden time', () => {
		expect(managerTimeEntriesJs).toContain('class="form-input datepicker-input" type="text"')
		expect(managerTimeEntriesJs).toContain('class="azc-timepicker" data-azc-timepicker')
		expect(managerTimeEntriesJs).toContain('window.ArbeitszeitCheckTimePicker.initInRoot(dialog)')
		expect(managerTimeEntriesJs).toContain('convertISOToEuropean')
		expect(managerTimeEntriesJs).toContain('convertEuropeanToISO')
		expect(managerTimeEntriesJs).not.toContain('mgr-clockout-date-${esc(entryId)}" class="form-input" type="date"')
		expect(managerTimeEntriesJs).not.toContain('mgr-clockout-time-${esc(entryId)}" class="form-input" type="time"')
		expect(managerTimeEntriesJs).toContain('<input type="hidden" id="mgr-clockout-time-${esc(entryId)}"')
	})
})

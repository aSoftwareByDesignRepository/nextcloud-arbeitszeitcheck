import { describe, expect, it } from 'vitest'
import fs from 'node:fs'
import path from 'node:path'

const css = fs.readFileSync(path.resolve(process.cwd(), 'css/app.css'), 'utf8')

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

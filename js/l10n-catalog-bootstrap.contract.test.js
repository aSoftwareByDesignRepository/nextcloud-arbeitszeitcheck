import { describe, expect, it } from 'vitest'
import fs from 'node:fs'
import path from 'node:path'
import vm from 'node:vm'

const appRoot = process.cwd()
const l10nDir = path.join(appRoot, 'l10n')
const bootSource = fs.readFileSync(path.join(appRoot, 'js/common/l10n-boot.js'), 'utf8')
const jsFiles = fs.readdirSync(l10nDir).filter((file) => file.endsWith('.js')).sort()
const jsonFiles = fs.readdirSync(l10nDir).filter((file) => file.endsWith('.json')).sort()

function executeLocaleMirror(file) {
	const registrations = []
	const sandbox = {
		OC: {
			L10N: {
				register: (...args) => registrations.push(args),
			},
		},
		setInterval: () => 1,
		clearInterval: () => {},
		console,
	}
	sandbox.window = sandbox
	sandbox.globalThis = sandbox
	const context = vm.createContext(sandbox)
	new vm.Script(bootSource, { filename: 'js/common/l10n-boot.js' }).runInContext(context)

	const filename = path.join(l10nDir, file)
	const source = fs.readFileSync(filename, 'utf8')
	new vm.Script(source, { filename: `l10n/${file}` }).runInContext(context)
	return registrations
}

describe('shipped l10n JavaScript catalog mirrors', () => {
	it('ships exactly one JavaScript mirror for every JSON catalog', () => {
		expect(jsFiles.map((file) => file.replace(/\.js$/, ''))).toEqual(
			jsonFiles.map((file) => file.replace(/\.json$/, '')),
		)
	})

	for (const file of jsFiles) {
		it(`${file} parses and registers its catalog payload`, () => {
			const locale = file.replace(/\.js$/, '')
			const catalog = JSON.parse(fs.readFileSync(path.join(l10nDir, `${locale}.json`), 'utf8'))
			const registrations = executeLocaleMirror(file)

			expect(registrations).toHaveLength(1)
			const [appId, payload, ...extraArgs] = registrations[0]
			expect(appId).toBe('arbeitszeitcheck')
			expect(payload).toEqual(catalog.translations)
			expect(extraArgs).toEqual([])
			expect(typeof catalog.pluralForm).toBe('string')
			expect(catalog.pluralForm).toMatch(/^nplurals=\d+; plural=/)
		})
	}
})

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
// @spec openspec/specs/app-manifest/spec.md
import { describe, expect, it } from 'vitest'

function readJson(path) {
	return JSON.parse(readFileSync(resolve(__dirname, '../..', path), 'utf8'))
}

describe('app-manifest: no template scaffold', () => {
	it('the main navigation has no Examples entry and no /examples route', () => {
		const manifest = readJson('src/manifest.json')
		const menu = manifest.menu.map((entry) =>
			`${entry.id} ${entry.route ?? ''} ${entry.label ?? ''}`.toLowerCase(),
		)
		expect(menu.filter((entry) => entry.includes('example'))).toEqual([])
		const routes = manifest.pages.map((page) => page.route)
		expect(routes.filter((route) => /^\/examples?(\/|$)/.test(route))).toEqual(
			[],
		)
	})

	it('the hermiq register carries no example schema', () => {
		const schemas = Object.keys(
			readJson('lib/Settings/hermiq_register.json').components.schemas,
		)
		expect(schemas.map((slug) => slug.toLowerCase())).not.toContain('example')
	})
})

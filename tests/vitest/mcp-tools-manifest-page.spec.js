/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The MCP tools page is a manifest index page over hermiq's tools endpoint
 * (hermiq#3008), not a routed custom component. Everything the old page
 * offered stays reachable: the tool list with its name, description and
 * providing app, its empty text, and the link to the custom tools page.
 *
 * @spec openspec/changes/declarative-pages/specs/manifest-driven-pages/spec.md
 */

import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..')
const manifest = JSON.parse(readFileSync(resolve(root, 'src/manifest.json'), 'utf8'))
const routes = readFileSync(resolve(root, 'appinfo/routes.php'), 'utf8')
const customComponents = readFileSync(
	resolve(root, 'src/customComponents.js'),
	'utf8',
)

const page = manifest.pages.find((candidate) => candidate.id === 'McpTools')

describe('the MCP tools page', () => {
	it('is an index page on /mcp-tools, not a custom component', () => {
		expect(page.route).toBe('/mcp-tools')
		expect(page.type).toBe('index')
		expect(page.component).toBeUndefined()
		expect(customComponents).not.toMatch(/\bMcpTools\b/)
	})

	it('reads its rows from the agents tools endpoint the route table serves', () => {
		expect(page.config.entitySource).toBe('endpoint')
		expect(page.config.sourceConfig).toEqual({
			url: '/apps/hermiq/api/agents/tools',
			rowsPath: 'results',
		})
		expect(routes).toContain("'url' => '/api/agents/tools', 'verb' => 'GET'")
	})

	it('lists each tool by name with its description and providing app, read-only', () => {
		expect(page.config.columns.map((column) => column.key)).toEqual([
			'name',
			'description',
			'app',
		])
		expect(page.config.rowKey).toBe('name')
		expect(page.config.showAdd).toBe(false)
		expect(page.config.selectable).toBe(false)
		expect(page.config.emptyText).toBe('No MCP tools available')
	})

	it('still links to the custom tools page, which is a manifest page', () => {
		const action = page.config.headerActions.find(
			(candidate) => candidate.id === 'add-custom-tool',
		)
		expect(action).toMatchObject({ handler: 'navigate', route: 'CustomTools' })
		expect(
			manifest.pages.some((candidate) => candidate.id === 'CustomTools'),
		).toBe(true)
	})
})

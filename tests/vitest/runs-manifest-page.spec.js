/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 *
 * The Runs page is a manifest index page over the run list endpoint (hermiq#3280),
 * not a routed custom component. Every function the old page offered stays reachable:
 * the agent, status and schedule filters, comparing two selected runs and comparing
 * flow runs.
 *
 * @spec openspec/changes/declarative-pages-mixed-2-runs/specs/manifest-driven-pages/spec.md
 */

import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..')
const manifest = JSON.parse(readFileSync(resolve(root, 'src/manifest.json'), 'utf8'))
const routes = readFileSync(resolve(root, 'appinfo/routes.php'), 'utf8')
const registry = readFileSync(resolve(root, 'src/customComponents.js'), 'utf8')
const page = manifest.pages.find((p) => p.id === 'Runs')

describe('the Runs page (declarative-pages-mixed-2-runs)', () => {
	it('is an index page over the runs endpoint the route table serves, not a custom page', () => {
		expect(page.type).toBe('index')
		expect(page.component).toBeUndefined()
		expect(page.config.entitySource).toBe('endpoint')
		expect(page.config.sourceConfig.url).toBe('/apps/hermiq/api/runs')
		expect(routes).toContain("'url' => '/api/runs', 'verb' => 'GET'")
		expect(page.config.showAdd).toBe(false)
	})

	it('keeps the agent, status and schedule filters as server parameters', () => {
		const fields = page.config.sourceConfig.searchFields
		expect(fields.agentId.param).toBe('agentId')
		expect(fields.status.param).toBe('status')
		expect(fields.schedule.param).toBe('schedule')
	})

	it('keeps comparing two selected runs and comparing flow runs reachable', () => {
		expect(page.slots['mass-actions']).toBe('RunCompareMassAction')
		expect(registry).toContain('RunCompareMassAction,')
		const flow = page.config.headerActions.find((a) => a.id === 'compare-flow-runs')
		expect(flow.route).toBe('FlowRunCompare')
		expect(manifest.pages.some((p) => p.id === 'FlowRunCompare')).toBe(true)
	})

	it('shows the seven columns of the old table', () => {
		expect(page.config.columns.map((c) => c.label)).toEqual(['When', 'Agent', 'Status', 'Trigger', 'Duration', 'AI provider', 'Summary'])
	})
})

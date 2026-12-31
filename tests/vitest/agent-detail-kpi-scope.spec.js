/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The four KPI tiles on an agent's detail page read the analytics endpoint for
 * this agent only: each one passes the page's own object id as `agentId`, so
 * none of them shows the tenant-wide totals of the RunAnalytics dashboard.
 *
 * @spec openspec/specs/manifest-driven-pages/spec.md
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const manifest = JSON.parse(
	readFileSync(resolve(process.cwd(), 'src/manifest.json'), 'utf8'),
)
const detailPage = manifest.pages.find((page) => page.id === 'AgentDetail')
const widgets = detailPage.config.widgets
const kpiTiles = widgets.filter((widget) => widget.id.startsWith('agent-kpi-'))

describe('agent detail KPI tiles', () => {
	it('declares the four KPI tiles on the agent detail page', () => {
		expect(kpiTiles.map((tile) => tile.id).sort()).toEqual([
			'agent-kpi-avg-latency',
			'agent-kpi-success-rate',
			'agent-kpi-tokens',
			'agent-kpi-total-runs',
		])
		expect(kpiTiles.every((tile) => tile.type === 'stat')).toBe(true)
	})

	it('scopes every tile to the current agent through the analytics endpoint', () => {
		for (const tile of kpiTiles) {
			const source = tile.content.endpointSource
			expect(source.url, tile.id).toBe('/apps/hermiq/api/analytics')
			expect(source.params, tile.id).toEqual({ agentId: '@objectId' })
		}
	})

	it('reads a distinct figure from the response for each tile', () => {
		const fields = kpiTiles.map((tile) => tile.content.valueField).sort()
		expect(fields).toEqual([
			'latency.avgSeconds',
			'successRate',
			'tokens.total',
			'totalRuns',
		])
	})

	it('places every tile in the layout', () => {
		const placed = detailPage.config.layout.map((item) => item.widgetId)
		for (const tile of kpiTiles) {
			expect(placed, tile.id).toContain(tile.id)
		}
	})
})

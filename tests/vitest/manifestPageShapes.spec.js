/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The agent detail page is a detail-type widget grid with a sized cell for every
 * widget, the eval dataset list carries no run controls, and the retired custom
 * AgentDetail page left no registry entry or view file behind.
 *
 * @spec openspec/specs/manifest-driven-pages/spec.md
 */

import * as fs from 'fs'
import * as path from 'path'
import { describe, expect, it } from 'vitest'

const root = path.resolve(__dirname, '../..')
const { pages } = JSON.parse(
	fs.readFileSync(path.join(root, 'src/manifest.json'), 'utf8'),
)
const page = (id) => pages.find((candidate) => candidate.id === id)

describe('the agent detail page', () => {
	const detail = page('AgentDetail')

	it('is a detail page over the hermiq agent schema on /agents/:id', () => {
		expect(detail.type).toBe('detail')
		expect(detail.route).toBe('/agents/:id')
		expect(detail.config.register).toBe('hermiq')
		expect(detail.config.schema).toBe('agent')
	})

	it('places every widget once, each with a whole positive width and height', () => {
		const { layout, widgets } = detail.config
		const placed = layout.map((cell) => cell.widgetId)

		expect([...placed].sort()).toEqual(widgets.map((widget) => widget.id).sort())
		for (const cell of layout) {
			expect(Number.isInteger(cell.gridWidth) && cell.gridWidth > 0).toBe(true)
			expect(Number.isInteger(cell.gridHeight) && cell.gridHeight > 0).toBe(
				true,
			)
			expect(cell.gridX + cell.gridWidth).toBeLessThanOrEqual(12)
		}
	})
})

describe('the eval dataset pages', () => {
	it('lists datasets as a plain index with no run or agent-picker column or action', () => {
		const list = page('EvalDatasets')
		const { columns, headerActions } = list.config
		const words = JSON.stringify([columns, headerActions]).toLowerCase()

		expect(list.type).toBe('index')
		expect(columns.map((column) => column.key)).toEqual(['name', 'description'])
		expect(words).not.toMatch(/run|agent/)
	})

	it('keeps the run controls on the dataset detail page', () => {
		const detail = page('EvalDatasetDetail')

		expect(detail.type).toBe('detail')
		expect(detail.config.widgets.map((widget) => widget.id)).toContain(
			'eval-run-panel',
		)
	})
})

describe('the retired custom AgentDetail page', () => {
	it('has no custom component entry and no view file', () => {
		const registered = fs.readFileSync(
			path.join(root, 'src/customComponents.js'),
			'utf8',
		)

		expect(registered).not.toMatch(/\bAgentDetail\b\s*[:,]/)
		expect(registered).not.toMatch(/AgentDetail\.vue/)
		expect(fs.existsSync(path.join(root, 'src/views/AgentDetail.vue'))).toBe(
			false,
		)
	})
})

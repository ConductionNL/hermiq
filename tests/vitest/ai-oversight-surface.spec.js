/*!
 * SPDX-License-Identifier: EUPL-1.2
 * Copyright (C) 2026 Conduction B.V.
 *
 * The AI oversight surface is a read-only log of advisory approvals: every
 * count and the log itself filter on sourceType advisory, and the detail page
 * of one decision offers no edit, delete or lifecycle action.
 */

import { describe, expect, it } from 'vitest'
import manifest from '../../src/manifest.json'

const page = (id) => manifest.pages.find((candidate) => candidate.id === id)

describe('AI oversight pages', () => {
	const list = page('AiOversight')
	const detail = page('AiOversightDetail')

	it('shows only advisory records, with the three decision counts', () => {
		const widgets = list.config.widgets
		const counts = widgets.filter((widget) => widget.type === 'stats-block')
		expect(
			counts.map((widget) => widget.dataSource.filters.status).sort(),
		).toEqual(['approved', 'denied', 'overridden'])
		for (const widget of counts) {
			expect(widget.dataSource.schema).toBe('approval')
			expect(widget.dataSource.filters.sourceType).toBe('advisory')
		}

		const log = widgets.find((widget) => widget.id === 'aio-log')
		expect(log.content.source.schema).toBe('approval')
		expect(log.content.source.filter).toEqual({ sourceType: 'advisory' })
	})

	it('never counts a pending gating approval', () => {
		const statuses = list.config.widgets
			.filter((widget) => widget.type === 'stats-block')
			.map((widget) => widget.dataSource.filters.status)
		expect(statuses).not.toContain('pending')
	})

	it('offers no edit, delete or lifecycle action on one decision', () => {
		const text = JSON.stringify({
			...detail,
			config: { ...detail.config, _note: undefined },
		})
		expect(detail.type).toBe('detail')
		for (const key of [
			'lifecycleActions',
			'headerActions',
			'actions',
			'rowActions',
			'deleteAction',
			'editAction',
		]) {
			expect(detail.config).not.toHaveProperty(key)
			expect(detail).not.toHaveProperty(key)
		}
		expect(text).not.toMatch(/lifecycleActions|"delete"|"edit"/)
	})
})

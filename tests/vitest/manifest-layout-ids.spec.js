/*!
 * SPDX-License-Identifier: EUPL-1.2
 * Copyright (C) 2026 Conduction B.V.
 *
 * Every grid item of a page has its own id. The grid keys its cells and finds
 * their GridStack nodes by that id, so two items sharing one swap their places
 * (AgentDetail drew agent-tool-activity over agent-core when its condition
 * answered after mount, because it shared id 11 with agent-eval-baseline).
 */

import { describe, expect, it } from 'vitest'
import manifest from '../../src/manifest.json'

/**
 * The layout lists of a page config that hold grid items.
 *
 * @param {object} config A page config.
 * @return {Array<[string, Array<object>]>} Name and items of each list.
 */
function gridLists(config) {
	return ['layout', 'band']
		.filter((key) => Array.isArray(config?.[key]))
		.map((key) => [key, config[key]])
}

describe('manifest grid layouts', () => {
	const cases = []
	for (const page of manifest.pages || []) {
		for (const [key, items] of gridLists(page.config)) {
			cases.push([`${page.id} ${key}`, items])
		}
	}

	it('has at least one page layout to check', () => {
		expect(cases.length).toBeGreaterThan(0)
	})

	it.each(cases)('%s has no duplicate item ids', (_name, items) => {
		const ids = items
			.filter((item) => item && typeof item === 'object' && 'id' in item)
			.map((item) => String(item.id))
		const duplicates = ids.filter((id, index) => ids.indexOf(id) !== index)
		expect(duplicates).toEqual([])
	})
})

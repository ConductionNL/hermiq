/*!
 * SPDX-License-Identifier: EUPL-1.2
 * Copyright (C) 2026 Conduction B.V.
 *
 * The Agent templates gallery was folded into the Store: no menu item and no
 * route carries the old name, and the Store page is reachable from the menu.
 */

import { describe, expect, it } from 'vitest'
import manifest from '../../src/manifest.json'

describe('the Store replaces the Agent templates gallery', () => {
	it('has no Agent templates menu item and no /agent-templates route', () => {
		for (const item of manifest.menu) {
			expect(String(item.label).toLowerCase()).not.toBe('agent templates')
			expect(String(item.route ?? '')).not.toMatch(
				/agenttemplategallery|agent-templates/i,
			)
		}
		for (const page of manifest.pages) {
			expect(page.id).not.toBe('AgentTemplateGallery')
			expect(page.route).not.toMatch(/agent-templates/)
		}
	})

	it('reaches the Store page from the menu', () => {
		const page = manifest.pages.find((candidate) => candidate.id === 'Store')
		expect(page.route).toBe('/store')
		expect(manifest.menu.some((item) => item.route === 'Store')).toBe(true)
		expect(page.slots['below-header']).toBe('agent-template-github-store')
	})
})

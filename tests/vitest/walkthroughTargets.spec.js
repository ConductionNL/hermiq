/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

/**
 * Every walkthrough step points at something the manifest still has.
 *
 * CnWalkthrough falls back to a centred card when a target is missing, so a menu
 * change can break the tour without any failure. This checks each step's target
 * and route against the menu and pages in src/manifest.json.
 */
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

const manifest = JSON.parse(
	readFileSync(join(__dirname, '..', '..', 'src/manifest.json'), 'utf8'),
)

const menuIds = new Set()
function walk(items) {
	for (const item of items || []) {
		menuIds.add(item.id)
		walk(item.children)
	}
}
walk(manifest.menu)

const pageIds = new Set(manifest.pages.map((page) => page.id))
const steps = manifest.walkthrough.tours.flatMap((tour) =>
	tour.steps.map((step) => ({ tour: tour.id, ...step })),
)
function forKind(pick) {
	return steps.filter(pick).map((step) => [`${step.tour}/${step.id}`, step])
}

describe('walkthrough targets', () => {
	it('has steps to check', () => {
		expect(steps.length).toBeGreaterThan(0)
	})

	it.each(forKind((step) => step.target?.kind === 'nav-item'))(
		'step %s points at a menu entry that exists',
		(_id, step) => {
			expect(
				menuIds.has(step.target.ref),
				`menu has no entry "${step.target.ref}"`,
			).toBe(true)
		},
	)

	it.each(forKind((step) => step.target?.kind === 'page'))(
		'step %s points at a page that exists',
		(_id, step) => {
			expect(
				pageIds.has(step.target.ref),
				`no page "${step.target.ref}"`,
			).toBe(true)
		},
	)

	it.each(forKind((step) => step.advanceOn?.type === 'route-match'))(
		'step %s advances on a route the app has',
		(_id, step) => {
			expect(
				pageIds.has(step.advanceOn.route),
				`no page "${step.advanceOn.route}"`,
			).toBe(true)
		},
	)
})

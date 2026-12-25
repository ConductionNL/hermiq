/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The AI feature register on the admin page says, per feature, where the
 * provider it will use runs (ai-feature-governance). The rows are compared with
 * the residency overview the page reads, so every registered feature has to be
 * on screen with a stated residency, never a blank and never a guess.
 */

import { expect, test } from '@playwright/test'
import { dismissTour, harvestToken, jsonHeaders } from './_fixtures.ts'

const PAGE = '/index.php/settings/admin/hermiq'

/** The on-screen label for each residency the overview can return. */
const LABELS: Record<string, string> = {
	'on-premise': 'On premise',
	eu: 'In the EU',
	'outside-eu': 'Outside the EU',
	undeclared: 'Not stated',
}

test.describe('the AI feature register', () => {
	// @e2e ai-feature-governance::what-leaves-the-building-is-readable-in-one-place
	test('each feature shows the residency of the provider it will use', async ({
		page,
	}) => {
		const token = await harvestToken(page)
		const res = await page.request.get(
			'/index.php/apps/hermiq/api/ai-features/residency',
			{
				headers: jsonHeaders(token),
			},
		)
		expect(res.status()).toBe(200)
		const overview = ((await res.json()).results ?? []) as Array<
			Record<string, string>
		>
		// A fresh install registers hermiq's own features; an empty register would
		// make the per-row assertions below vacuous.
		expect(overview.length).toBeGreaterThan(0)

		await page.goto(PAGE, { waitUntil: 'domcontentloaded' })
		await dismissTour(page)
		const register = page.locator('.ai-feature-register').first()
		await expect(register).toBeVisible({ timeout: 30_000 })
		await register.scrollIntoViewIfNeeded()
		await expect(register.getByText('Runs on').first()).toBeVisible()

		const residencies = register.locator('.ai-feature-register__residency')
		await expect(residencies).toHaveCount(overview.length)
		const shown = (await residencies.allTextContents()).map((s) => s.trim())
		for (const text of shown) {
			expect(Object.values(LABELS)).toContain(text)
		}
		// The screen says what the overview says, feature by feature.
		expect([...shown].sort()).toEqual(
			overview.map((row) => LABELS[row.residency]).sort(),
		)
	})
})

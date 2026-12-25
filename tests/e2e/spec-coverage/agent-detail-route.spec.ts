/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The agent list opens an agent's detail page, and an agent id that does not
 * exist shows the not-found state (manifest-driven-pages).
 *
 * The agent is seeded through the API under TEST_PREFIX and removed afterwards.
 */

import type { SeededObject } from './_fixtures.ts'

import { expect, test } from '@playwright/test'
import { randomUUID } from 'node:crypto'
import {
	appRoot,
	collectHermiqConsoleErrors,
	deleteObject,
	dismissTour,
	harvestToken,
	seedAgent,
	TEST_PREFIX,
} from './_fixtures.ts'

let token = ''
let agent: SeededObject

test.describe('the agent detail route', () => {
	test.describe.configure({ mode: 'serial' })

	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		agent = await seedAgent(page.request, token, {
			name: `${TEST_PREFIX}-detail-route`,
		})
		await page.close()
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		if (agent?.id) {
			await deleteObject(page.request, token, 'agent', agent.id)
		}
		await page.close()
	})

	// @e2e manifest-driven-pages::opening-an-agent-from-the-list
	test('a row in the agent list opens that agent', async ({ page }) => {
		const errors = collectHermiqConsoleErrors(page)
		const root = await appRoot(page)
		await page.goto(`${root}/agents`, { waitUntil: 'domcontentloaded' })
		await dismissTour(page)

		const row = page.getByRole('row').filter({ hasText: agent.name })
		await expect(row).toBeVisible({ timeout: 30_000 })
		// The whole row is a link; its overlay anchor takes the click.
		await row.getByTestId('cn-row-link').click()

		await expect(page).toHaveURL(new RegExp(`/agents/${agent.id}(\\?|$)`), {
			timeout: 15_000,
		})
		await expect(page.locator('.cn-detail-page')).toBeVisible({
			timeout: 30_000,
		})
		await expect(page.getByText(agent.name).first()).toBeVisible()
		await expect(page.getByTestId('cn-detail-page-not-found')).toHaveCount(0)
		expect(errors, 'no hermiq error on the detail page').toEqual([])
	})

	// @e2e manifest-driven-pages::a-missing-or-inaccessible-agent-still-shows-a-graceful-empty-state
	test('an agent id that does not exist shows the not-found state', async ({
		page,
	}) => {
		const failures: string[] = []
		page.on('pageerror', (error) => failures.push(error.message))
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${randomUUID()}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)

		await expect(page.getByTestId('cn-detail-page-not-found')).toBeVisible({
			timeout: 30_000,
		})
		expect(failures, 'the page throws no unhandled error').toEqual([])
	})
})

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Two agent-management-ui scenarios: the catalogue lists an agent the user can
 * reach, and a fact added from the agent detail page's Memory section lands in
 * the entry list without leaving the page (and survives a reload).
 *
 * The agent is seeded through the API under TEST_PREFIX and removed afterwards.
 */

import type { Page } from '@playwright/test'
import type { SeededObject } from './_fixtures.ts'

import { expect, test } from '@playwright/test'
import {
	appRoot,
	deleteObject,
	dismissTour,
	harvestToken,
	seedAgent,
	TEST_PREFIX,
} from './_fixtures.ts'

/**
 * The detail grid mounts its widgets lazily as they scroll into view, so wheel
 * down until the memory panel exists.
 *
 * @param page The Playwright page, on `/agents/{id}`.
 */
async function scrollToMemoryPanel(page: Page): Promise<void> {
	const panel = page.locator('.agent-memory-panel')
	for (let i = 0; i < 15 && (await panel.count()) === 0; i++) {
		await page.mouse.wheel(0, 700)
		await page.waitForTimeout(500)
	}
}

let token = ''
let agent: SeededObject

test.describe('agent catalogue and in-place memory', () => {
	test.describe.configure({ mode: 'serial' })

	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		agent = await seedAgent(page.request, token, {
			name: `${TEST_PREFIX}-memory-catalog`,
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

	// @e2e agent-management-ui::open-the-agent-catalog
	test('the catalogue lists an agent the user can reach', async ({ page }) => {
		const root = await appRoot(page)
		await page.goto(`${root}/agents`, { waitUntil: 'domcontentloaded' })
		await dismissTour(page)

		const row = page.getByRole('row').filter({ hasText: agent.name })
		await expect(row).toBeVisible({ timeout: 30_000 })
		await row.getByTestId('cn-row-link').click()
		await expect(page).toHaveURL(new RegExp(`/agents/${agent.id}`))
	})

	// @e2e agent-management-ui::add-a-memory-fact-from-the-detail-page
	test('a fact added from the detail page appears in the entry list and persists', async ({
		page,
	}) => {
		const root = await appRoot(page)
		const fact = `${TEST_PREFIX} the planning desk closes at five`
		await page.goto(`${root}/agents/${agent.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)

		await scrollToMemoryPanel(page)
		const panel = page.locator('.agent-memory-panel')
		await expect(panel).toBeVisible({ timeout: 30_000 })
		await panel.scrollIntoViewIfNeeded()
		await expect(panel.getByText(fact)).toHaveCount(0)

		const url = page.url()
		await panel.getByLabel('Add a fact the agent should remember').fill(fact)
		await panel.getByRole('button', { name: 'Add fact' }).click()

		await expect(panel.getByText(fact)).toBeVisible({ timeout: 15_000 })
		expect(page.url(), 'no navigation happened').toBe(url)
		await expect(
			panel.getByLabel('Add a fact the agent should remember'),
		).toHaveValue('')

		await page.reload({ waitUntil: 'domcontentloaded' })
		await dismissTour(page)
		await scrollToMemoryPanel(page)
		await expect(
			page.locator('.agent-memory-panel').getByText(fact),
		).toBeVisible({
			timeout: 30_000,
		})
	})
})

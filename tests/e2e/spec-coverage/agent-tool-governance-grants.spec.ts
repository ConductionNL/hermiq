/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * manifest-driven-pages, the agent-tool-governance widget: the agent's owner
 * changes a tool grant and saves it; the change persists on the agent and is
 * still shown after a reload.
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
	jsonHeaders,
	OR_API,
	seedAgent,
	TEST_PREFIX,
} from './_fixtures.ts'

const SEEDED = ['hermiq.listFiles']

/**
 * Scroll the tool-governance cell into view: the grid renders below-the-fold widgets lazily.
 *
 * @param page The Playwright page, on `/agents/{id}`.
 * @return void
 */
async function showGrants(page: Page): Promise<void> {
	await page
		.locator('.grid-stack-item[gs-id="9"]')
		.scrollIntoViewIfNeeded({ timeout: 30_000 })
	await expect(page.getByText('Tool grants').first()).toBeVisible({
		timeout: 30_000,
	})
}

let token = ''
let agent: SeededObject

test.describe('the tool-governance widget', () => {
	test.describe.configure({ mode: 'serial' })

	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		// A single-writer database (sqlite) can answer 503 "busy" to the first write; retry the seed.
		await expect(async () => {
			agent = await seedAgent(page.request, token, {
				name: `${TEST_PREFIX}-grants-owner`,
				tools: SEEDED,
			})
		}).toPass({ timeout: 30_000 })
		await page.close()
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		if (agent?.id) {
			await deleteObject(page.request, token, 'agent', agent.id)
		}
		await page.close()
	})

	// @e2e manifest-driven-pages::owner-edits-a-tool-grant
	test('the owner grants one more tool, saves, and the grant is stored and shown after reload', async ({
		page,
	}) => {
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${agent.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)
		await showGrants(page)

		const save = page.getByRole('button', { name: 'Save', exact: true })
		await expect(save).toBeDisabled()
		await expect(
			page.getByText('Only the agent’s owner can change its grants.'),
		).toHaveCount(0)

		// The cluster that holds the seeded grant opens by itself; tick a cell the seed did not grant.
		const ungranted = page
			.getByRole('checkbox', { name: /^Grant / })
			.and(page.locator(':not(:checked)'))
			.first()
		await expect(ungranted).toBeAttached({ timeout: 15_000 })
		const grantLabel = (await ungranted.getAttribute('aria-label')) ?? ''
		expect(grantLabel).not.toBe('')
		await ungranted.check({ force: true })
		await expect(save).toBeEnabled()

		const written = page.waitForResponse(
			(res) =>
				res.url().includes(`/api/agents/${agent.id}/tool-grants`)
				&& res.request().method() === 'PUT',
		)
		await save.click()
		expect((await written).status()).toBe(200)

		const stored = await page.request.get(
			`${OR_API}/objects/hermiq/agent/${agent.id}`,
			{ headers: jsonHeaders(token) },
		)
		const grants = (await stored.json()).tools as string[]
		expect(grants, 'the earlier grant survives').toContain(SEEDED[0])
		expect(grants.length, 'exactly one grant was added').toBe(SEEDED.length + 1)

		// After a reload the widget shows the saved set: nothing to save, and the added cell is ticked.
		await page.reload()
		await dismissTour(page)
		await showGrants(page)
		await expect(
			page.getByRole('checkbox', { name: grantLabel, checked: true }),
		).toBeVisible({ timeout: 15_000 })
		await expect(
			page.getByRole('button', { name: 'Save', exact: true }),
		).toBeDisabled()
	})
})

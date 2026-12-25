/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Version history on an agent's detail page (manifest-driven-pages): with two
 * versions selected, "Compare selected" opens the diff from inside the
 * version-history dialog itself.
 *
 * The agent is seeded through the API under TEST_PREFIX, updated once so it
 * has two versions, and removed afterwards.
 */

import type { SeededObject } from './_fixtures.ts'

import { expect, test } from '@playwright/test'
import {
	appRoot,
	deleteObject,
	dismissTour,
	harvestToken,
	jsonHeaders,
	OR_API,
	runHeaderAction,
	seedAgent,
	TEST_PREFIX,
} from './_fixtures.ts'

const BEFORE = `${TEST_PREFIX} answers questions about permits`
const AFTER = `${TEST_PREFIX} answers questions about permits and parking`

let token = ''
let agent: SeededObject

test.describe('comparing two versions of an agent', () => {
	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		agent = await seedAgent(page.request, token, {
			name: `${TEST_PREFIX}-versions`,
			description: BEFORE,
		})
		const res = await page.request.put(
			`${OR_API}/objects/hermiq/agent/${agent.id}`,
			{
				headers: jsonHeaders(token),
				data: { name: agent.name, description: AFTER },
			},
		)
		expect(res.ok(), `update agent HTTP ${res.status()}`).toBeTruthy()
		await page.close()
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		if (agent?.id) {
			await deleteObject(page.request, token, 'agent', agent.id)
		}
		await page.close()
	})

	// @e2e manifest-driven-pages::version-historys-compare-flow-is-self-contained
	test('Compare selected opens the diff from within the version-history dialog', async ({
		page,
	}) => {
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${agent.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)

		await runHeaderAction(page, 'version-history')
		const history = page.locator('.agent-version-history-dialog')
		await expect(history).toBeVisible({ timeout: 20_000 })
		const rows = history.locator('.agent-version-history-dialog__row')
		await expect(rows).toHaveCount(2, { timeout: 20_000 })

		const compare = page.getByRole('button', { name: 'Compare selected' })
		await expect(compare).toBeDisabled()
		await rows.nth(0).getByRole('checkbox').check({ force: true })
		await rows.nth(1).getByRole('checkbox').check({ force: true })
		await expect(compare).toBeEnabled()
		await compare.click()

		// The diff opens while the history dialog is still mounted: it is the
		// history dialog's own child, not a sibling the page has to provide.
		const diff = page.locator('.agent-version-diff-dialog')
		await expect(diff).toBeVisible({ timeout: 20_000 })
		await expect(history).toBeAttached()
		// It loaded the pair it was handed: a field list or the explicit no-difference state,
		// never the error note. (What an update's audit entry records as changed is the diff
		// endpoint's business, not this scenario's.)
		await expect(
			diff.locator(
				'.agent-version-diff-dialog__list, .agent-version-diff-dialog__empty',
			),
		).toBeVisible({ timeout: 20_000 })
	})
})

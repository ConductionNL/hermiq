/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * One agent form for both ways in (manifest-driven-pages): the agent list's
 * create action opens AgentFormModal empty and saving puts the new agent in
 * the list; the detail page's "Edit agent" header action opens the SAME form,
 * pre-filled with that agent. The evaluation dataset list is a flat index with
 * no per-row run controls; those live on the dataset's own page.
 *
 * Agents and datasets are seeded through the API under TEST_PREFIX and removed afterwards.
 */

import type { Locator, Page } from '@playwright/test'
import type { SeededObject } from './_fixtures.ts'

import { expect, test } from '@playwright/test'
import {
	appRoot,
	cleanupFamily,
	deleteObject,
	dismissTour,
	harvestToken,
	openAgentForm,
	seedAgent,
	seedObject,
	TEST_PREFIX,
} from './_fixtures.ts'

let token = ''
let agent: SeededObject

/**
 * The agent form's dialog, by its heading.
 *
 * @param page    The Playwright page.
 * @param heading 'Create agent' or 'Edit agent'.
 * @return The dialog locator.
 */
function agentDialog(page: Page, heading: string): Locator {
	return page.getByRole('dialog', { name: heading })
}

test.describe('the agent form serves both create and edit', () => {
	test.describe.configure({ mode: 'serial' })

	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		agent = await seedAgent(page.request, token, {
			name: `${TEST_PREFIX}-edit-form`,
			description: `${TEST_PREFIX} described agent`,
		})
		await page.close()
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		if (agent?.id) {
			await deleteObject(page.request, token, 'agent', agent.id)
		}
		await cleanupFamily(page.request, token, 'agent')
		await page.close()
	})

	// @e2e manifest-driven-pages::creating-an-agent-from-the-list
	test('the list opens an empty agent form and a saved agent appears in the list', async ({
		page,
	}) => {
		const root = await appRoot(page)
		await page.goto(`${root}/agents`, { waitUntil: 'domcontentloaded' })
		await dismissTour(page)

		const index = page.getByTestId('cn-index-page')
		await expect(index).toBeVisible({ timeout: 30_000 })
		await index
			.getByRole('button', { name: /add|new|create/i })
			.first()
			.click()

		const dialog = agentDialog(page, 'Create agent')
		await expect(dialog).toBeVisible({ timeout: 20_000 })
		await expect(dialog.locator('.agent-form')).toBeVisible()
		const name = dialog.getByRole('textbox', { name: 'Name', exact: true })
		// Create mode: nothing pre-filled.
		await expect(name).toHaveValue('')

		const created = `${TEST_PREFIX}-created-from-list`
		await name.fill(created)
		await dialog.getByRole('button', { name: 'Save', exact: true }).click()
		await expect(dialog).toBeHidden({ timeout: 30_000 })

		// The list now carries the new agent, without a manual reload.
		await expect(page.getByRole('row').filter({ hasText: created })).toBeVisible(
			{ timeout: 30_000 },
		)
	})

	// @e2e manifest-driven-pages::edit-agent-reuses-the-create-flow-modal
	test('Edit agent on the detail page opens the same form, pre-filled with this agent', async ({
		page,
	}) => {
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${agent.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)

		const form = await openAgentForm(page)
		const dialog = agentDialog(page, 'Edit agent')
		await expect(dialog).toBeVisible()
		await expect(dialog.locator('.agent-form')).toHaveCount(1)
		await expect(
			form.getByRole('textbox', { name: 'Name', exact: true }),
		).toHaveValue(agent.name)
		await expect(
			form.getByRole('textbox', { name: 'Description', exact: true }),
		).toHaveValue(`${TEST_PREFIX} described agent`)
	})

	// @e2e manifest-driven-pages::the-dataset-list-has-no-per-row-run-controls
	test('the dataset list has no agent picker or Run control; the dataset page has both', async ({
		page,
	}) => {
		const dataset = await seedObject(page.request, token, 'evaldataset', {
			name: `${TEST_PREFIX}-dataset-list`,
			description: 'Seeded by tests/e2e/spec-coverage (safe to delete)',
		})
		try {
			const root = await appRoot(page)
			await page.goto(`${root}/evals`, { waitUntil: 'domcontentloaded' })
			await dismissTour(page)

			const index = page.getByTestId('cn-index-page')
			await expect(index).toBeVisible({ timeout: 30_000 })
			const row = page.getByRole('row').filter({ hasText: dataset.name })
			await expect(row).toBeVisible({ timeout: 30_000 })

			// Nothing to run from the list: no picker and no Run control anywhere on it.
			// The header's actions sit in an overflow menu: open it so a Run entry there counts too.
			const menu = page
				.getByTestId('cn-index-page')
				.locator('.action-item__menutoggle')
				.first()
			if (await menu.isVisible()) {
				await menu.click()
			}
			await expect(page.getByRole('combobox', { name: /agent/i })).toHaveCount(
				0,
			)
			await expect(
				page.getByRole('button', { name: 'Run', exact: true }),
			).toHaveCount(0)
			await expect(
				page.getByRole('menuitem', { name: 'Run', exact: true }),
			).toHaveCount(0)
			await expect(row.getByRole('button', { name: /^run\b/i })).toHaveCount(0)
			await expect(page.locator('.eval-run-panel-widget')).toHaveCount(0)
			await page.keyboard.press('Escape')

			// Those controls live on the dataset's own page.
			await row.getByTestId('cn-row-link').click()
			await expect(page).toHaveURL(new RegExp(`/evals/${dataset.id}(\\?|$)`), {
				timeout: 15_000,
			})
			const panel = page.locator('.eval-run-panel-widget')
			await expect(panel).toBeVisible({ timeout: 30_000 })
			await expect(
				panel.getByRole('combobox', { name: /agent/i }),
			).toBeVisible()
			await expect(
				panel.getByRole('button', { name: 'Run', exact: true }),
			).toBeVisible()
		} finally {
			await deleteObject(page.request, token, 'evaldataset', dataset.id)
		}
	})
})

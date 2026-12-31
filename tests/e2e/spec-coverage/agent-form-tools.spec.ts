/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tools are edited through the Edit-agent form, not on the detail page's data
 * widget (manifest-driven-pages): the form's "Enabled tools" picker offers the
 * live tool catalogue, and a tool picked there is saved on the agent and shown
 * as selected when the form is opened again.
 *
 * The agent is seeded through the API under TEST_PREFIX and removed afterwards.
 */

import type { APIRequestContext } from '@playwright/test'
import type { SeededObject } from './_fixtures.ts'

import { expect, test } from '@playwright/test'
import {
	appRoot,
	deleteObject,
	dismissTour,
	harvestToken,
	jsonHeaders,
	openAgentForm,
	OR_API,
	seedAgent,
	TEST_PREFIX,
} from './_fixtures.ts'

/** A read tool OpenRegister always contributes to the catalogue. */
const TOOL = 'get_register'

let token = ''
let agent: SeededObject

/**
 * The agent's stored tools, as JSON text (a list or the app/subject/action structure).
 *
 * @param req   The request context.
 * @param token The request token.
 * @param id    The agent id.
 * @return The stored `tools` value serialised.
 */
async function storedTools(
	req: APIRequestContext,
	token: string,
	id: string,
): Promise<string> {
	const res = await req.get(`${OR_API}/objects/hermiq/agent/${id}`, {
		headers: jsonHeaders(token),
	})
	expect(res.ok(), `read agent HTTP ${res.status()}`).toBeTruthy()
	const body = await res.json()
	return JSON.stringify(body.tools ?? body.object?.tools ?? [])
}

test.describe("editing an agent's tools", () => {
	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		agent = await seedAgent(page.request, token, {
			name: `${TEST_PREFIX}-tools-form`,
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

	// @e2e manifest-driven-pages::editing-tools-uses-the-existing-edit-agent-modal
	test('a tool picked from the live catalogue in Edit agent is saved on the agent', async ({
		page,
	}) => {
		expect(await storedTools(page.request, token, agent.id)).not.toContain(TOOL)
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${agent.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)

		const form = await openAgentForm(page)
		const picker = form.getByRole('combobox', { name: 'Enabled tools' })
		await picker.click()
		await picker.fill(TOOL)
		const option = page.locator('.vs__dropdown-option', {
			hasText: `openregister | ${TOOL} | read`,
		})
		await expect(option).toBeVisible({ timeout: 20_000 })
		await option.click()
		await page.keyboard.press('Escape')

		await page
			.getByRole('dialog', { name: 'Edit agent' })
			.getByRole('button', { name: 'Save', exact: true })
			.click()
		await expect(page.locator('.agent-form')).toHaveCount(0, { timeout: 20_000 })

		await expect
			.poll(() => storedTools(page.request, token, agent.id), {
				timeout: 15_000,
			})
			.toContain(TOOL)

		await page.reload()
		await dismissTour(page)
		const reopened = await openAgentForm(page)
		await expect(
			reopened.locator('.vs__selected', { hasText: TOOL }),
		).toBeVisible({ timeout: 20_000 })
	})
})

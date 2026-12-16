/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * agent-management-ui, the delegation allowlist in the agent form: the picker
 * offers the visible catalogue without the agent being edited, the chosen
 * agent is stored by its id and the others stay out, and a new agent starts
 * with an empty allowlist.
 *
 * Agents are seeded through the API under TEST_PREFIX and removed afterwards.
 */

import type { APIRequestContext } from '@playwright/test'
import type { SeededObject } from './_fixtures.ts'

import { expect, test } from '@playwright/test'
import {
	appRoot,
	cleanupFamily,
	deleteObject,
	dismissTour,
	harvestToken,
	jsonHeaders,
	openAgentForm,
	OR_API,
	seedAgent,
	TEST_PREFIX,
} from './_fixtures.ts'

let token = ''
let agentA: SeededObject
let agentB: SeededObject
let agentC: SeededObject

/**
 * The stored delegation allowlist of one agent.
 *
 * @param req   The request context.
 * @param id    The agent id.
 * @return The stored list (empty when the field is absent).
 */
async function storedAllowlist(
	req: APIRequestContext,
	id: string,
): Promise<string[]> {
	const res = await req.get(`${OR_API}/objects/hermiq/agent/${id}`, {
		headers: jsonHeaders(token),
	})
	expect(res.ok(), `read agent HTTP ${res.status()}`).toBeTruthy()
	const body = await res.json()
	return (body.delegationAllowlist
		?? body.object?.delegationAllowlist
		?? []) as string[]
}

test.describe('the delegation allowlist in the agent form', () => {
	test.describe.configure({ mode: 'serial' })

	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		await expect(async () => {
			agentA = await seedAgent(page.request, token, {
				name: `${TEST_PREFIX}-deleg-a`,
			})
			agentB = await seedAgent(page.request, token, {
				name: `${TEST_PREFIX}-deleg-b`,
			})
			agentC = await seedAgent(page.request, token, {
				name: `${TEST_PREFIX}-deleg-c`,
			})
		}).toPass({ timeout: 30_000 })
		await page.close()
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		for (const a of [agentA, agentB, agentC]) {
			if (a?.id) {
				await deleteObject(page.request, token, 'agent', a.id)
			}
		}
		await cleanupFamily(page.request, token, 'agent')
		await page.close()
	})

	// @e2e agent-management-ui::an-agent-cannot-select-itself-in-its-own-allowlist
	test('the picker offers the other agents but never the agent being edited', async ({
		page,
	}) => {
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${agentA.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)
		const form = await openAgentForm(page)
		const picker = form.getByRole('combobox', { name: 'Delegation allowlist' })
		await picker.click()
		await expect(
			page.locator('.vs__dropdown-option', { hasText: agentB.name }),
		).toBeVisible({ timeout: 20_000 })
		await expect(
			page.locator('.vs__dropdown-option', { hasText: agentC.name }),
		).toBeVisible()
		await expect(
			page.locator('.vs__dropdown-option', { hasText: agentA.name }),
		).toHaveCount(0)
	})

	// @e2e agent-management-ui::configure-an-agent-s-delegation-allowlist
	test('selecting agent B and saving stores only B on agent A', async ({
		page,
	}) => {
		expect(await storedAllowlist(page.request, agentA.id)).toEqual([])
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${agentA.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)
		const form = await openAgentForm(page)
		const picker = form.getByRole('combobox', { name: 'Delegation allowlist' })
		await picker.click()
		await picker.fill(agentB.name)
		await page.locator('.vs__dropdown-option', { hasText: agentB.name }).click()
		await page.keyboard.press('Escape')
		await page
			.getByRole('dialog', { name: 'Edit agent' })
			.getByRole('button', { name: 'Save', exact: true })
			.click()
		await expect(page.locator('.agent-form')).toHaveCount(0, { timeout: 20_000 })

		await expect
			.poll(() => storedAllowlist(page.request, agentA.id), {
				timeout: 15_000,
			})
			.toEqual([agentB.id])
		expect(await storedAllowlist(page.request, agentA.id)).not.toContain(
			agentC.id,
		)
	})

	// @e2e agent-management-ui::a-newly-created-agent-cannot-delegate-until-configured
	test('an agent created with the allowlist left empty is stored with an empty allowlist', async ({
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
		const dialog = page.getByRole('dialog', { name: 'Create agent' })
		await expect(dialog).toBeVisible({ timeout: 20_000 })
		const field = dialog.locator('.agent-form__field').filter({
			has: page.getByRole('combobox', { name: 'Delegation allowlist' }),
		})
		await expect(field).toHaveCount(1)
		await expect(field.locator('.vs__selected')).toHaveCount(0)
		const name = `${TEST_PREFIX}-deleg-new`
		await dialog.getByRole('textbox', { name: 'Name', exact: true }).fill(name)
		await dialog.getByRole('button', { name: 'Save', exact: true }).click()
		await expect(dialog).toBeHidden({ timeout: 30_000 })
		await expect(page.getByRole('row').filter({ hasText: name })).toBeVisible({
			timeout: 30_000,
		})

		const res = await page.request.get(
			`${OR_API}/objects/hermiq/agent?_search=${encodeURIComponent(name)}`,
			{
				headers: jsonHeaders(token),
			},
		)
		expect(res.ok()).toBeTruthy()
		const results = (await res.json()).results ?? []
		const created = results.find((r: { name?: string }) => r.name === name)
		expect(created, 'the created agent is stored').toBeTruthy()
		expect(created.delegationAllowlist ?? []).toEqual([])
	})
})

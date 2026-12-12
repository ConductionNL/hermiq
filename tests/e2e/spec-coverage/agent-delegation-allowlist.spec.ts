/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec-coverage e2e: the delegation allowlist on the agent form.
 *
 * Three agents A, B and C. On A's edit form the delegation-allowlist picker
 * offers B and C but never A itself. Choosing B and saving stores A's
 * `delegationAllowlist` as exactly B's uuid in OpenRegister; C stays out.
 *
 * Every seeded object carries the e2espec- family prefix and is removed in
 * afterAll.
 */

import { expect, test } from '@playwright/test'
import {
	appRoot,
	cleanupFamily,
	dismissTour,
	harvestToken,
	jsonHeaders,
	OR_API,
	openAgentForm,
	seedAgent,
	TEST_PREFIX,
} from './_fixtures.ts'

test.describe('agent delegation allowlist: the agent form picks who an agent may delegate to', () => {
	let token = ''

	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		await page.close()
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		await cleanupFamily(page.request, token)
		await page.close()
	})

	// @e2e agent-management-ui::configure-an-agents-delegation-allowlist
	// @e2e agent-management-ui::an-agent-cannot-select-itself-in-its-own-allowlist
	test('the owner allows A to delegate to B only, and A is never offered to itself', async ({
		page,
	}) => {
		test.setTimeout(120_000)
		const family = `${TEST_PREFIX}-deleg`
		const a = await seedAgent(page.request, token, { name: `${family}-alpha` })
		const b = await seedAgent(page.request, token, { name: `${family}-bravo` })
		const c = await seedAgent(page.request, token, { name: `${family}-charlie` })

		const root = await appRoot(page)
		await page.goto(`${root}/agents/${a.id}`)
		await dismissTour(page)
		const form = await openAgentForm(page)

		const picker = form
			.locator('.agent-form__field')
			.filter({ hasText: 'Delegation allowlist' })
		const input = picker.getByRole('combobox')
		await input.scrollIntoViewIfNeeded()
		await input.click()
		await input.fill(family)

		const options = page.locator('.vs__dropdown-option')
		await expect(options.filter({ hasText: `${family}-bravo` })).toHaveCount(1, { timeout: 20_000 })
		await expect(options.filter({ hasText: `${family}-charlie` })).toHaveCount(1)
		await expect(options.filter({ hasText: `${family}-alpha` }), 'the agent is not offered as its own target').toHaveCount(0)

		await options.filter({ hasText: `${family}-bravo` }).click()
		await expect(picker.locator('.vs__selected', { hasText: `${family}-bravo` })).toBeVisible()
		await input.press('Escape')

		const dialog = page.getByRole('dialog', { name: 'Edit agent' })
		await dialog.getByRole('button', { name: 'Save', exact: true }).click()
		await expect(dialog).toBeHidden({ timeout: 20_000 })

		await expect
			.poll(async () => {
				const stored = await (
					await page.request.get(`${OR_API}/objects/hermiq/agent/${a.id}`, {
						headers: jsonHeaders(token),
					})
				).json()
				return stored.delegationAllowlist
			}, { timeout: 15_000 })
			.toEqual([b.id])

		const stored = await (
			await page.request.get(`${OR_API}/objects/hermiq/agent/${a.id}`, {
				headers: jsonHeaders(token),
			})
		).json()
		expect(stored.delegationAllowlist, 'C stays out until it is added').not.toContain(c.id)
	})
})

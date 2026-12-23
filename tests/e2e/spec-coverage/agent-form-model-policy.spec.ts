/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The agent form offers only what the organisation's model policy allows
 * (agent-management-ui, "Create and configure an agent").
 *
 * What is real and what is not:
 *  - The agent form, its Provider and Model pickers and the agent seeded
 *    through the OpenRegister objects API are real.
 *  - The effective policy the form reads (GET /api/model-policy/effective) is
 *    answered by page.route: a real write would change the instance-wide
 *    default policy for every other suite on the same instance.
 *
 * Left out:
 *  - agent-management-ui::saving-an-out-of-policy-provider-model-is-rejected.
 *    The server does not refuse it today: AgentEnsembleGuardListener checks
 *    only the ensemble's reference models, and the agent's own provider and
 *    model are checked at run time (ChatDriverGates), not on save. A test for
 *    the scenario as written would be red against the product; it is reported
 *    to the coordinator as a gap instead of being weakened.
 *
 * Scenario traceability (gate-19):
 * @e2e agent-management-ui::model-and-provider-choices-are-filtered-to-the-organisations-policy
 *
 * @spec openspec/specs/agent-management-ui/spec.md
 */

import type { Page, Route } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	appRoot,
	cleanupFamily,
	dismissTour,
	harvestToken,
	openAgentForm,
	seedAgent,
	TEST_PREFIX,
} from './_fixtures.ts'

/** The effective policy the agent form reads. */
const POLICY_EFFECTIVE = /\/apps\/hermiq\/api\/model-policy\/effective(\?.*)?$/

let token = ''

test.describe('agent form: choices follow the model policy', () => {
	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		await page.close()
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		await cleanupFamily(page.request, token, 'agent')
		await page.close()
	})

	/**
	 * Answer the effective policy with the given allowed providers.
	 *
	 * @param page    The Playwright page.
	 * @param allowed The policy's allowed providers and their models.
	 */
	async function answerPolicy(
		page: Page,
		allowed: Array<{ provider: string; models: string[] }>,
	): Promise<void> {
		await page.route(POLICY_EFFECTIVE, async (route: Route) => {
			await route.fulfill({
				json: {
					source: 'organisation',
					allowed,
					defaultModel: null,
					requireNoTraining: false,
					fallbackChain: [],
				},
			})
		})
	}

	// @e2e agent-management-ui::model-and-provider-choices-are-filtered-to-the-organisations-policy
	test('a policy that allows only ollama offers only ollama, and its models', async ({
		page,
	}) => {
		const agent = await seedAgent(page.request, token, {
			name: `${TEST_PREFIX}-policy-filter`,
			provider: 'ollama',
			model: 'qwen2.5',
		})
		await answerPolicy(page, [
			{ provider: 'ollama', models: ['qwen2.5', 'llama3.1'] },
		])
		await page.goto(`${await appRoot(page)}/agents/${agent.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)
		const form = await openAgentForm(page)

		// Provider: one option, the allowed one. A vendor outside the policy is
		// not merely greyed out, it is absent.
		await form.getByLabel('Provider', { exact: true }).click()
		const list = page.locator('.vs__dropdown-menu:visible')
		const providers = list.getByRole('option')
		await expect(providers).toHaveCount(1)
		await expect(providers.first()).toHaveText(/ollama/i)
		await expect(list.getByRole('option', { name: /anthropic/i })).toHaveCount(0)
		await expect(list.getByRole('option', { name: /openai/i })).toHaveCount(0)
		await page.keyboard.press('Escape')

		// Model: a picker, not a free-text box, filled from the policy's models
		// for the chosen provider.
		const model = form.getByLabel('Model', { exact: true })
		await expect(model).toHaveAttribute('role', 'combobox')
		await model.click()
		const models = page.locator('.vs__dropdown-menu:visible').getByRole('option')
		await expect(models).toHaveCount(2)
		await expect(models.filter({ hasText: 'llama3.1' })).toHaveCount(1)
		await expect(models.filter({ hasText: 'qwen2.5' })).toHaveCount(1)
	})
})

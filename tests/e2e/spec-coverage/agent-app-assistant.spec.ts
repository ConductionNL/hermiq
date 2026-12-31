/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * agent-management-ui, an agent tied to a built app: the owner chooses the app on
 * the agent form and it is stored (the agent page does not name it yet), and a second assistant for an app
 * that already has one is refused with the reason on screen.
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
let tied: SeededObject
let first: SeededObject
let second: SeededObject
// An app the instance lists in the picker (a typed, unlisted slug stores no value).
const APP = 'files'
const OTHER = `subs${Date.now().toString(36)}`

/**
 * One stored agent.
 *
 * @param req The request context.
 * @param id  The agent id.
 * @return The stored agent data.
 */
async function stored(
	req: APIRequestContext,
	id: string,
): Promise<Record<string, unknown>> {
	const res = await req.get(`${OR_API}/objects/hermiq/agent/${id}`, {
		headers: jsonHeaders(token),
	})
	expect(res.ok(), `read agent HTTP ${res.status()}`).toBeTruthy()
	const body = await res.json()
	return (body.object ?? body) as Record<string, unknown>
}

test.describe('an agent tied to a built app', () => {
	test.describe.configure({ mode: 'serial' })

	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		await expect(async () => {
			tied = await seedAgent(page.request, token, {
				name: `${TEST_PREFIX}-app-tied`,
			})
			first = await seedAgent(page.request, token, {
				name: `${TEST_PREFIX}-app-first`,
				applicationSlug: OTHER,
				appAssistantFor: OTHER,
			})
			second = await seedAgent(page.request, token, {
				name: `${TEST_PREFIX}-app-second`,
				applicationSlug: OTHER,
			})
		}).toPass({ timeout: 30_000 })
		await page.close()
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		for (const a of [tied, first, second]) {
			if (a?.id) {
				await deleteObject(page.request, token, 'agent', a.id)
			}
		}
		await cleanupFamily(page.request, token, 'agent')
		await page.close()
	})

	// Not tagged: the scenario's THEN (the agent page shows "App: <slug>") is not rendered by the page yet.
	test('choosing an app on the agent form stores that app slug on the agent', async ({
		page,
	}) => {
		expect((await stored(page.request, tied.id)).applicationSlug ?? '').toBe('')
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${tied.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)
		const form = await openAgentForm(page)
		const picker = form.getByRole('combobox', { name: 'App this agent serves' })
		await picker.click()
		await picker.fill(APP)
		await page.locator('.vs__dropdown-option', { hasText: APP }).first().click()
		await expect(form.locator('.vs__selected', { hasText: APP })).toBeVisible()
		await page
			.getByRole('dialog', { name: 'Edit agent' })
			.getByRole('button', { name: 'Save', exact: true })
			.click()
		await expect(page.locator('.agent-form')).toHaveCount(0, { timeout: 20_000 })
		await expect
			.poll(
				async () => (await stored(page.request, tied.id)).applicationSlug,
				{ timeout: 15_000 },
			)
			.toBe(APP)
	})

	// @e2e agent-management-ui::a-second-assistant-for-the-same-app-is-refused
	test('marking a second agent as the app assistant is refused with the reason', async ({
		page,
	}) => {
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${second.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)
		const form = await openAgentForm(page)
		await form.getByText("Answer in this app's assistant").click()
		await page
			.getByRole('dialog', { name: 'Edit agent' })
			.getByRole('button', { name: 'Save', exact: true })
			.click()
		await expect(
			page.getByText('Another agent already answers in this app').first(),
		).toBeVisible({ timeout: 20_000 })
		expect((await stored(page.request, second.id)).appAssistantFor ?? '').toBe(
			'',
		)
		expect((await stored(page.request, first.id)).appAssistantFor).toBe(OTHER)
	})
})

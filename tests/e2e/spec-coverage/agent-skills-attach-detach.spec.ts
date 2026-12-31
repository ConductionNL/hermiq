/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The skills widget on an agent's detail page (manifest-driven-pages): a
 * catalogue skill not yet on the agent is attached from the picker and shows
 * in the installed list, and detaching it takes it out again. Both are
 * checked on screen AND on the stored agent's `skillInstalls`.
 *
 * The agent and the skill are seeded through the API under TEST_PREFIX and
 * removed afterwards.
 */

import type { APIRequestContext, Locator, Page } from '@playwright/test'
import type { SeededObject } from './_fixtures.ts'

import { expect, test } from '@playwright/test'
import {
	appRoot,
	cleanupFamily,
	deleteObject,
	dismissTour,
	harvestToken,
	jsonHeaders,
	OR_API,
	seedAgent,
	seedObject,
	TEST_PREFIX,
} from './_fixtures.ts'

let token = ''
let agent: SeededObject
let skill: SeededObject

/**
 * The agent's stored skillInstalls.
 *
 * @param req   The request context.
 * @param token The request token.
 * @param id    The agent id.
 * @return The installed skill ids.
 */
async function storedInstalls(
	req: APIRequestContext,
	token: string,
	id: string,
): Promise<string[]> {
	const res = await req.get(`${OR_API}/objects/hermiq/agent/${id}`, {
		headers: jsonHeaders(token),
	})
	expect(res.ok(), `read agent HTTP ${res.status()}`).toBeTruthy()
	const body = await res.json()
	const installs = body.skillInstalls ?? body.object?.skillInstalls ?? []
	return Array.isArray(installs) ? installs.map(String) : []
}

/**
 * The skills widget on the detail page.
 *
 * @param page The Playwright page, on `/agents/{id}`.
 * @return The widget locator, scrolled into view.
 */
async function skillsWidget(page: Page): Promise<Locator> {
	const widget = page.locator('.agent-skills-widget')
	await expect(widget).toBeVisible({ timeout: 30_000 })
	await widget.scrollIntoViewIfNeeded()
	return widget
}

test.describe('attaching and detaching a skill on the agent page', () => {
	// One seeded agent per worker; the detach test installs its own skill first.
	test.describe.configure({ mode: 'default' })

	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		agent = await seedAgent(page.request, token, {
			name: `${TEST_PREFIX}-skills-widget`,
		})
		skill = await seedObject(page.request, token, 'agentskill', {
			name: `${TEST_PREFIX}-attachable-skill`,
			description: 'Seeded by tests/e2e/spec-coverage (safe to delete)',
			body: 'Seeded skill body.',
			state: 'active',
		})
		await page.close()
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		if (agent?.id) {
			await deleteObject(page.request, token, 'agent', agent.id)
		}
		await cleanupFamily(page.request, token, 'agentskill')
		await page.close()
	})

	// @e2e manifest-driven-pages::attaching-a-catalogue-skill
	// @e2e agent-management-ui::attach-a-skill-from-the-detail-page
	test('a catalogue skill is attached from the picker and listed as installed', async ({
		page,
	}) => {
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${agent.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)

		const widget = await skillsWidget(page)
		await expect(
			widget.locator('.agent-skills-widget__name', { hasText: skill.name }),
		).toHaveCount(0)

		const picker = widget.getByRole('combobox', { name: 'Attach a skill' })
		await picker.click()
		await picker.fill(skill.name)
		await page.locator('.vs__dropdown-option', { hasText: skill.name }).click()
		await widget.getByRole('button', { name: 'Attach', exact: true }).click()

		await expect(
			widget.locator('.agent-skills-widget__item', { hasText: skill.name }),
		).toBeVisible({ timeout: 20_000 })
		await expect
			.poll(() => storedInstalls(page.request, token, agent.id), {
				timeout: 15_000,
			})
			.toContain(skill.id)
	})

	// @e2e manifest-driven-pages::detaching-an-installed-skill
	// @e2e agent-management-ui::detach-a-skill-from-the-detail-page
	test('detaching the installed skill removes it from the list and from the agent', async ({
		page,
	}) => {
		// Installed through the API, so this test does not lean on the attach test.
		if (
			!(await storedInstalls(page.request, token, agent.id)).includes(skill.id)
		) {
			const res = await page.request.post(
				`/index.php/apps/hermiq/api/skills/${skill.id}/install`,
				{
					headers: jsonHeaders(token),
					data: { agentId: agent.id },
				},
			)
			expect(res.ok(), `install HTTP ${res.status()}`).toBeTruthy()
		}
		expect(await storedInstalls(page.request, token, agent.id)).toContain(
			skill.id,
		)
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${agent.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)

		const widget = await skillsWidget(page)
		const item = widget.locator('.agent-skills-widget__item', {
			hasText: skill.name,
		})
		await expect(item).toBeVisible({ timeout: 20_000 })
		await item.getByRole('button', { name: 'Detach skill' }).click()

		await expect(item).toHaveCount(0, { timeout: 20_000 })
		await expect
			.poll(() => storedInstalls(page.request, token, agent.id), {
				timeout: 15_000,
			})
			.not.toContain(skill.id)
	})
})

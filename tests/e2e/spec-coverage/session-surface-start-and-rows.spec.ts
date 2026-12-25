/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec-coverage e2e: the start-a-session surface and the session list rows of
 * the Chat page (session-surface): the new-session control always changes
 * something visible, the empty state invites starting a session with its agent
 * cards fully in view, and a row names its agent and time, or the time alone
 * once the agent is gone.
 *
 * No model is needed: sessions are started through the session API and never
 * answered. Every seeded session and agent carries the e2espec- family prefix;
 * sessions are deleted permanently and agents removed in afterAll.
 *
 * Run against a running Nextcloud with Hermiq + OpenRegister installed:
 *
 *     NEXTCLOUD_URL=http://nextcloud.local NC_USER=admin NC_PASS=admin \
 *       npx playwright test -c tests/e2e/spec-coverage session-surface-start-and-rows
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	appRoot,
	cleanupFamily,
	deleteObject,
	dismissTour,
	harvestToken,
	jsonHeaders,
	seedAgent,
	TEST_PREFIX,
} from './_fixtures.ts'

const API = '/index.php/apps/hermiq/api'

let token = ''
let agentId = ''
const agentName = `${TEST_PREFIX}-surface-agent`
const created: string[] = []

/**
 * Start a session of the signed-in person and remember it for cleanup.
 *
 * @param req     The request context.
 * @param title   The session title.
 * @param forAgent The agent id the session belongs to.
 * @return The session uuid.
 */
async function startSession(
	req: APIRequestContext,
	title: string,
	forAgent: string,
): Promise<string> {
	const res = await req.post(`${API}/sessions`, {
		headers: jsonHeaders(token),
		data: { agentId: forAgent, title },
	})
	expect(res.status(), `start session ${title}`).toBe(201)
	const uuid = String((await res.json()).uuid ?? '')
	expect(uuid).not.toEqual('')
	created.push(uuid)
	return uuid
}

/**
 * Open the Chat page with the first-run overlay out of the way.
 *
 * @param page The page.
 * @return Nothing.
 */
async function openChat(page: Page): Promise<void> {
	await page.goto(`${await appRoot(page)}/chat`)
	await dismissTour(page)
}

/**
 * The session list row whose title is the given text.
 *
 * @param page  The page.
 * @param title The session title.
 * @return The row locator.
 */
function row(page: Page, title: string) {
	return page.getByTestId('chat-session-row').filter({ hasText: title })
}

test.describe('session-surface: the start surface and the session rows', () => {
	test.describe.configure({ mode: 'serial' })

	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		agentId = (
			await seedAgent(page.request, token, {
				name: agentName,
				prompt: 'Answer questions about planning advice.',
			})
		).id
		await page.close()
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		for (const uuid of created) {
			await page.request
				.delete(`${API}/sessions/${uuid}/permanent`, {
					headers: jsonHeaders(token),
				})
				.catch(() => null)
		}
		await cleanupFamily(page.request, token, 'agent')
		await page.close()
	})

	// @e2e session-surface::no-session-selected
	test('with no session selected the thread column invites starting one', async ({
		page,
	}) => {
		await openChat(page)

		const surface = page.getByTestId('chat-start-surface')
		await expect(surface).toBeVisible()
		await expect(
			surface.getByRole('heading', { name: 'Start a session' }),
		).toBeVisible()
		await expect(
			surface.getByText('Select an agent to begin chatting with your data.'),
		).toBeVisible()
		// The empty state sits above the agent cards, not instead of a bare grid.
		const headingBox = await surface
			.getByRole('heading', { name: 'Start a session' })
			.boundingBox()
		const gridBox = await surface.locator('.agent-selector__grid').boundingBox()
		expect(headingBox, 'the heading is laid out').not.toBeNull()
		expect(gridBox, 'the agent cards are laid out').not.toBeNull()
		expect(headingBox!.y).toBeLessThan(gridBox!.y)
	})

	// @e2e session-surface::agent-cards-are-fully-visible
	test('the first row of agent cards is not clipped by the scroll container', async ({
		page,
	}) => {
		await openChat(page)

		const surface = page.getByTestId('chat-start-surface')
		await expect(surface).toBeVisible()
		const firstCard = surface.locator('.agent-selector__card').first()
		await expect(firstCard).toBeVisible()

		const clip = await page.evaluate(() => {
			const start = document.querySelector(
				'[data-testid="chat-start-surface"]',
			) as HTMLElement
			const card = start.querySelector('.agent-selector__card') as HTMLElement
			// The nearest ancestor that scrolls is the one that could clip the card.
			let scroller: HTMLElement | null = start.parentElement
			while (scroller) {
				const overflowY = getComputedStyle(scroller).overflowY
				if (overflowY === 'auto' || overflowY === 'scroll') {
					break
				}
				scroller = scroller.parentElement
			}
			const container = (
				scroller ?? document.documentElement
			).getBoundingClientRect()
			const box = card.getBoundingClientRect()
			return { cardTop: box.top, containerTop: container.top }
		})
		expect(
			clip.cardTop,
			'the card top is at or below the top of its scroll container',
		).toBeGreaterThanOrEqual(clip.containerTop)
	})

	// @e2e session-surface::no-session-is-open
	test('the new-session control with none open moves focus to the first agent card', async ({
		page,
	}) => {
		await openChat(page)
		await expect(page.getByTestId('chat-start-surface')).toBeVisible()

		await page.getByRole('button', { name: 'New session' }).click()

		const focused = page.locator(
			'[data-testid="chat-start-surface"] .agent-selector__card button:focus, '
				+ '[data-testid="chat-start-surface"] .agent-selector button:focus',
		)
		await expect(focused.first()).toBeVisible()
	})

	// @e2e session-surface::reading-the-session-list
	test('a row shows the agent name followed by the time', async ({ page }) => {
		const title = `${TEST_PREFIX}-surface-known`
		await startSession(page.request, title, agentId)

		await openChat(page)

		const meta = row(page, title).locator('.chat-page__row-meta')
		await expect(meta).toBeVisible()
		await expect(meta).toContainText(`${agentName} · `)
		// Something follows the separator: a time, not a bare agent name.
		const text = (await meta.innerText()).trim()
		expect(text.length).toBeGreaterThan(`${agentName} · `.length)
		await expect(row(page, title).locator('.chat-page__row-icon')).toBeVisible()
	})

	// @e2e session-surface::a-session-is-open
	test('with a session open the new-session control closes the thread', async ({
		page,
	}) => {
		const title = `${TEST_PREFIX}-surface-open`
		await startSession(page.request, title, agentId)

		await openChat(page)
		await row(page, title).click()
		await expect(page.getByTestId('chat-start-surface')).toHaveCount(0)

		await page.getByRole('button', { name: 'New session' }).click()

		await expect(page.getByTestId('chat-start-surface')).toBeVisible()
		await expect(
			page.getByRole('heading', { name: 'Start a session' }),
		).toBeVisible()
	})

	// @e2e session-surface::the-agent-has-been-deleted
	test('a row whose agent is gone shows the time alone', async ({ page }) => {
		const orphanAgent = await seedAgent(page.request, token, {
			name: `${TEST_PREFIX}-surface-doomed`,
			prompt: 'Short-lived agent.',
		})
		const title = `${TEST_PREFIX}-surface-orphan`
		await startSession(page.request, title, orphanAgent.id)
		expect(
			await deleteObject(page.request, token, 'agent', orphanAgent.id),
			'the agent is deleted',
		).toBeLessThan(300)

		await openChat(page)

		const meta = row(page, title).locator('.chat-page__row-meta')
		await expect(meta).toBeVisible()
		const text = (await meta.innerText()).trim()
		expect(text, 'the meta line carries a time').not.toEqual('')
		expect(text, 'no separator without an agent name').not.toContain('·')
		expect(text, 'no agent id the user cannot read').not.toContain(
			orphanAgent.id,
		)
		expect(text).not.toContain('doomed')
	})
})

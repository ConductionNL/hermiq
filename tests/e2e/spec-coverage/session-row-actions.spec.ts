/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec-coverage e2e: the action menu on a session row of the Chat page
 * (session-surface): the owner of a session is offered Continue, Archive
 * session and Delete session on the Active tab, and Restore session in place
 * of Archive session on the Archive tab.
 *
 * No model is needed: sessions are started and archived through the session
 * API and never answered. Every seeded session and agent carries the e2espec-
 * family prefix; sessions are deleted permanently and agents removed in
 * afterAll.
 *
 * Run against a running Nextcloud with Hermiq + OpenRegister installed:
 *
 *     NEXTCLOUD_URL=http://nextcloud.local NC_USER=admin NC_PASS=admin \
 *       npx playwright test -c tests/e2e/spec-coverage session-row-actions
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	appRoot,
	cleanupFamily,
	dismissTour,
	harvestToken,
	jsonHeaders,
	seedAgent,
	TEST_PREFIX,
} from './_fixtures.ts'

const API = '/index.php/apps/hermiq/api'

let token = ''
let agentId = ''
const created: string[] = []

/**
 * Start a session of the signed-in person and remember it for cleanup.
 *
 * @param page  The page (for its request context).
 * @param title The session title.
 * @return The session uuid.
 */
async function startSession(page: Page, title: string): Promise<string> {
	const res = await page.request.post(`${API}/sessions`, {
		headers: jsonHeaders(token),
		data: { agentId, title },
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

test.describe('session-surface: the session row action menu', () => {
	test.describe.configure({ mode: 'serial' })

	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		agentId = (
			await seedAgent(page.request, token, {
				name: `${TEST_PREFIX}-actions-agent`,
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

	// @e2e session-surface::acting-on-an-own-session
	test('the owner of a session is offered Continue, Archive session and Delete session', async ({
		page,
	}) => {
		const title = `${TEST_PREFIX}-actions-own`
		await startSession(page, title)

		await openChat(page)
		const rowBox = page.locator('.chat-page__row').filter({ hasText: title })
		await expect(rowBox).toBeVisible()
		await rowBox.getByRole('button', { name: 'Session actions' }).click()

		await expect(page.getByRole('menuitem', { name: 'Continue' })).toBeVisible()
		await expect(
			page.getByRole('menuitem', { name: 'Archive session' }),
		).toBeVisible()
		await expect(
			page.getByRole('menuitem', { name: 'Delete session' }),
		).toBeVisible()
		// Archive is the Active tab's action; Restore belongs to the Archive tab.
		await expect(
			page.getByRole('menuitem', { name: 'Restore session' }),
		).toHaveCount(0)
	})

	// @e2e session-surface::acting-on-an-archived-session
	test('on the Archive tab Restore session replaces Archive session', async ({
		page,
	}) => {
		const title = `${TEST_PREFIX}-actions-archived`
		const uuid = await startSession(page, title)
		const res = await page.request.post(`${API}/sessions/bulk`, {
			headers: jsonHeaders(token),
			data: { action: 'archive', uuids: [uuid] },
		})
		expect(res.status()).toBe(200)

		await openChat(page)
		await page
			.locator('.chat-page__tabs')
			.getByText('Archive', { exact: true })
			.click()
		const rowBox = page.locator('.chat-page__row').filter({ hasText: title })
		await expect(rowBox).toBeVisible()
		await rowBox.getByRole('button', { name: 'Session actions' }).click()

		await expect(
			page.getByRole('menuitem', { name: 'Restore session' }),
		).toBeVisible()
		await expect(
			page.getByRole('menuitem', { name: 'Archive session' }),
		).toHaveCount(0)
		await expect(
			page.getByRole('menuitem', { name: 'Delete session' }),
		).toBeVisible()
	})
})

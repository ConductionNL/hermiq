/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The webhook trigger panel on an agent's detail page (agent-management-ui):
 * the owner creates a webhook and sees its secret once, rotates it and sees the
 * new secret once with an updated Rotated time, and revokes it, after which the
 * public trigger endpoint refuses the secret that worked a moment before.
 *
 * The agent is seeded through the API under TEST_PREFIX and removed afterwards.
 */

import type { Locator, Page } from '@playwright/test'
import type { SeededObject } from './_fixtures.ts'

import { expect, request as playwrightRequest, test } from '@playwright/test'
import { BASE_URL } from '../base-url.ts'
import {
	appRoot,
	deleteObject,
	dismissTour,
	harvestToken,
	seedAgent,
	TEST_PREFIX,
} from './_fixtures.ts'

let token = ''
let agent: SeededObject

/**
 * The webhook section of the run-operations widget, by its heading.
 *
 * @param page The Playwright page, on `/agents/{id}`.
 * @return The section locator, scrolled into view.
 */
async function webhookPanel(page: Page): Promise<Locator> {
	const panel = page
		.locator('.agent-run-ops-widget__section')
		.filter({ has: page.getByRole('heading', { name: 'Webhook trigger' }) })
	await expect(panel).toBeVisible({ timeout: 30_000 })
	await panel.scrollIntoViewIfNeeded()
	return panel
}

/**
 * The value shown next to a label in the panel's description list.
 *
 * @param panel The webhook panel.
 * @param label The `dt` text.
 * @return The matching `dd` locator.
 */
function metaValue(panel: Locator, label: string): Locator {
	return panel
		.locator('dl > div')
		.filter({ has: panel.page().locator('dt', { hasText: label }) })
		.locator('dd')
}

/**
 * Read the one-time secret from the reveal dialog and close it with Done.
 *
 * @param page The Playwright page.
 * @return The plaintext secret the dialog showed.
 */
async function takeRevealedSecret(page: Page): Promise<string> {
	const dialog = page.getByRole('dialog', { name: 'Webhook secret' })
	await expect(dialog).toBeVisible({ timeout: 20_000 })
	await expect(dialog.getByText('This secret is shown only once.')).toBeVisible()
	await expect(
		dialog.getByRole('button', { name: 'Copy to clipboard' }),
	).toBeVisible()
	const secret = await dialog.getByLabel('Secret').inputValue()
	expect(secret.length, 'the dialog shows a real secret').toBeGreaterThan(16)
	await dialog.getByRole('button', { name: 'Done' }).click()
	await expect(dialog).toBeHidden({ timeout: 10_000 })
	return secret
}

/**
 * Call the public trigger endpoint the way an outside system would: no session.
 *
 * @param secret The value for the X-Hermiq-Webhook-Secret header.
 * @return The HTTP status.
 */
async function callTrigger(secret: string): Promise<number> {
	const outside = await playwrightRequest.newContext({
		baseURL: BASE_URL,
		storageState: { cookies: [], origins: [] },
	})
	try {
		const response = await outside.post(
			`/index.php/apps/hermiq/api/agents/${agent.id}/webhook`,
			{
				headers: {
					'X-Hermiq-Webhook-Secret': secret,
					'Content-Type': 'application/json',
				},
				data: { from: TEST_PREFIX },
			},
		)
		return response.status()
	} finally {
		await outside.dispose()
	}
}

test.describe('the webhook trigger panel on the agent detail page', () => {
	test.describe.configure({ mode: 'serial' })

	let firstSecret = ''
	let rotatedSecret = ''

	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		agent = await seedAgent(page.request, token, {
			name: `${TEST_PREFIX}-webhook-panel`,
		})
		await page.close()
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		if (agent?.id) {
			await page.request
				.delete(
					`/index.php/apps/hermiq/api/agents/${agent.id}/webhook-secret`,
					{
						headers: { requesttoken: token, 'OCS-APIREQUEST': 'true' },
					},
				)
				.catch(() => undefined)
			await deleteObject(page.request, token, 'agent', agent.id)
		}
		await page.close()
	})

	test.beforeEach(async ({ page }) => {
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${agent.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)
	})

	// @e2e agent-management-ui::creating-a-webhook-from-the-agent-detail-page
	test('the owner creates a webhook and sees the secret once, then only its prefix', async ({
		page,
	}) => {
		const panel = await webhookPanel(page)
		await expect(panel.getByText('No webhook configured yet.')).toBeVisible()

		await panel.getByRole('button', { name: 'Create webhook' }).click()
		firstSecret = await takeRevealedSecret(page)

		await expect(metaValue(panel, 'Status')).toHaveText('Enabled', {
			timeout: 15_000,
		})
		const shownSecret = (await metaValue(panel, 'Secret').innerText()).trim()
		expect(shownSecret.endsWith('…'), 'the panel masks the secret').toBe(true)
		const prefix = shownSecret.slice(0, -1)
		expect(prefix.length).toBeGreaterThan(0)
		expect(
			firstSecret.startsWith(prefix),
			'the prefix is the start of the revealed secret',
		).toBe(true)
		expect(prefix.length, 'never the full secret').toBeLessThan(
			firstSecret.length,
		)
		await expect(panel.getByText(firstSecret)).toHaveCount(0)
		await expect(
			panel.getByRole('button', { name: 'Create webhook' }),
		).toHaveCount(0)

		// After a reload the page still shows the webhook, never the secret.
		await page.reload({ waitUntil: 'domcontentloaded' })
		await dismissTour(page)
		const again = await webhookPanel(page)
		await expect(metaValue(again, 'Status')).toHaveText('Enabled', {
			timeout: 15_000,
		})
		await expect(page.getByText(firstSecret)).toHaveCount(0)
	})

	// @e2e agent-management-ui::rotating-a-webhook-secret-from-the-agent-detail-page
	test('the owner rotates the secret, sees the new one once, and the Rotated time is set', async ({
		page,
	}) => {
		const panel = await webhookPanel(page)
		await expect(metaValue(panel, 'Status')).toHaveText('Enabled', {
			timeout: 15_000,
		})
		const rotatedBefore = (await metaValue(panel, 'Rotated').innerText()).trim()

		await panel.getByRole('button', { name: 'Rotate secret' }).click()
		rotatedSecret = await takeRevealedSecret(page)
		expect(rotatedSecret, 'rotation gives a new secret').not.toBe(firstSecret)

		await expect(metaValue(panel, 'Rotated')).not.toHaveText(rotatedBefore, {
			timeout: 15_000,
		})
		await expect(metaValue(panel, 'Rotated')).toHaveText(/\d/)
		const shownSecret = (await metaValue(panel, 'Secret').innerText()).trim()
		expect(
			rotatedSecret.startsWith(shownSecret.slice(0, -1)),
			'the prefix follows the new secret',
		).toBe(true)

		// The new secret is accepted by the trigger endpoint; the old one no longer is.
		expect(
			await callTrigger(firstSecret),
			'the rotated-away secret is refused',
		).toBe(401)
		expect(
			await callTrigger(rotatedSecret),
			'the new secret is accepted',
		).not.toBe(401)
	})

	// @e2e agent-management-ui::revoking-a-webhook-from-the-agent-detail-page
	test('the owner revokes the webhook, the panel shows it disabled and the trigger refuses it', async ({
		page,
	}) => {
		const panel = await webhookPanel(page)
		await expect(metaValue(panel, 'Status')).toHaveText('Enabled', {
			timeout: 15_000,
		})

		await panel.getByRole('button', { name: 'Revoke' }).click()

		await expect(metaValue(panel, 'Status')).toHaveText('Disabled', {
			timeout: 15_000,
		})
		await expect(panel.getByRole('button', { name: 'Revoke' })).toHaveCount(0)

		await page.reload({ waitUntil: 'domcontentloaded' })
		await dismissTour(page)
		await expect(metaValue(await webhookPanel(page), 'Status')).toHaveText(
			'Disabled',
			{ timeout: 15_000 },
		)

		expect(
			await callTrigger(rotatedSecret),
			'a revoked webhook refuses its secret',
		).toBe(401)
	})
})

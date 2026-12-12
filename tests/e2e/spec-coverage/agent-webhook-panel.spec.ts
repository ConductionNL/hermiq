/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec-coverage e2e: the webhook trigger panel on the agent detail page.
 *
 * The owner creates a webhook on an agent that has none: the secret is shown
 * once in the copy-once dialog, and afterwards the panel shows the webhook
 * enabled with only a masked prefix. Rotating shows a new secret in the same
 * dialog and fills the Rotated date. The trigger endpoint accepts the new
 * secret; after Revoke the panel shows the webhook disabled and the same call
 * is refused.
 *
 * Every seeded object carries the e2espec- family prefix and is removed in
 * afterAll.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	appRoot,
	cleanupFamily,
	dismissTour,
	harvestToken,
	seedAgent,
	TEST_PREFIX,
} from './_fixtures.ts'

const API = '/index.php/apps/hermiq/api'

/**
 * Scroll every grid cell into view: detail widgets mount on intersection.
 *
 * @param page The Playwright page.
 */
async function revealGrid(page: Page): Promise<void> {
	const cells = page.locator('.grid-stack-item')
	await expect(cells.first()).toBeAttached({ timeout: 30_000 })
	for (let i = 0; i < (await cells.count()); i++) {
		await cells.nth(i).scrollIntoViewIfNeeded()
	}
}

/**
 * Read the secret shown in the copy-once dialog and close it with Done.
 *
 * @param page The Playwright page.
 * @return The plaintext secret the dialog showed.
 */
async function readSecretAndClose(page: Page): Promise<string> {
	const dialog = page.getByRole('dialog', { name: 'Webhook secret' })
	await expect(dialog).toBeVisible({ timeout: 15_000 })
	await expect(dialog).toContainText('This secret is shown only once.')
	const field = dialog.getByLabel('Secret')
	await expect(field).not.toHaveValue('', { timeout: 15_000 })
	const secret = await field.inputValue()
	await dialog.getByRole('button', { name: 'Done', exact: true }).click()
	await expect(dialog).toBeHidden()
	return secret
}

test.describe('agent webhook panel: create, rotate and revoke from the agent page', () => {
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

	// @e2e agent-management-ui::creating-a-webhook-from-the-agent-detail-page
	// @e2e agent-management-ui::rotating-a-webhook-secret-from-the-agent-detail-page
	// @e2e agent-management-ui::revoking-a-webhook-from-the-agent-detail-page
	test('the owner creates, rotates and revokes the webhook, and a revoked webhook is refused', async ({
		page,
	}) => {
		test.setTimeout(180_000)
		const agent = await seedAgent(page.request, token, {
			name: `${TEST_PREFIX}-webhook`,
		})
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${agent.id}`)
		await dismissTour(page)
		await revealGrid(page)

		const panel = page
			.locator('.agent-run-ops-widget__section')
			.filter({ has: page.getByRole('heading', { name: 'Webhook trigger' }) })
		await panel.scrollIntoViewIfNeeded()
		await expect(panel).toContainText('No webhook configured yet.', { timeout: 30_000 })

		// Create: the secret once, then enabled with a masked prefix only.
		await panel.getByRole('button', { name: 'Create webhook' }).click()
		const first = await readSecretAndClose(page)
		expect(first.length, 'a real secret was shown').toBeGreaterThan(16)
		await expect(panel).toContainText('Enabled')
		await expect(panel).not.toContainText('No webhook configured yet.')
		const prefix = (await panel.locator('dt', { hasText: 'Secret' }).locator('xpath=following-sibling::dd').textContent())?.trim() ?? ''
		expect(prefix.endsWith('…'), 'the secret is masked').toBe(true)
		expect(first.startsWith(prefix.slice(0, -1)), 'the prefix is the start of the secret').toBe(true)
		expect(prefix.length, 'the panel never shows the full secret').toBeLessThan(first.length)
		await expect(page.locator('body')).not.toContainText(first)

		// Rotate: a new secret in the same dialog, and the Rotated date filled.
		const rotated = panel.locator('dt', { hasText: 'Rotated' }).locator('xpath=following-sibling::dd')
		const rotatedBefore = ((await rotated.textContent()) ?? '').trim()
		await panel.getByRole('button', { name: 'Rotate secret' }).click()
		const second = await readSecretAndClose(page)
		expect(second, 'rotation shows a new secret').not.toBe(first)
		await expect(rotated).not.toHaveText(rotatedBefore)
		await expect(page.locator('body')).not.toContainText(second)

		// The trigger accepts the current secret and refuses the old one.
		const trigger = (secret: string) =>
			page.request.post(`${API}/agents/${agent.id}/webhook`, {
				headers: { 'X-Hermiq-Webhook-Secret': secret, 'Content-Type': 'application/json' },
				data: { source: 'e2e' },
			})
		expect((await trigger(second)).status(), 'the current secret is accepted').toBe(202)
		expect((await trigger(first)).status(), 'the rotated-away secret is refused').toBe(401)

		// Revoke: the panel says disabled and the trigger refuses the call.
		await panel.getByRole('button', { name: 'Revoke' }).click()
		await expect(panel).toContainText('Disabled', { timeout: 15_000 })
		await expect(panel.getByRole('button', { name: 'Revoke' })).toHaveCount(0)
		expect((await trigger(second)).status(), 'a revoked webhook is refused').toBe(401)
	})
})

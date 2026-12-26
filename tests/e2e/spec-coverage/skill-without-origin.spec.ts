/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A skill written by hand, with no canonical source URL, is still a valid skill:
 * the Add Skill form saves it, the catalogue lists it, and its detail page says
 * it was authored here instead of showing an empty or broken Source.
 *
 * Run against a running Nextcloud with Hermiq + OpenRegister installed:
 *
 *     NEXTCLOUD_URL=http://localhost:8080 npx playwright test \
 *       -c tests/e2e/spec-coverage/playwright.config.ts skill-without-origin
 *
 * Scenario traceability (gate-19):
 * @e2e skills-marketplace::a-skill-without-an-origin-is-still-valid
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'

/**
 * Close the first-run setup wizard, which mounts after an async status fetch.
 *
 * @param page The Playwright page.
 */
async function dismissOnboarding(page: Page): Promise<void> {
	const modal = page.locator('[data-testid="cn-modal"]')
	for (let attempt = 0; attempt < 6; attempt++) {
		if (!(await modal.isVisible().catch(() => false))) {
			await page.waitForTimeout(600)
			if (!(await modal.isVisible().catch(() => false))) {
				break
			}
		}
		await modal
			.first()
			.getByRole('button', { name: 'Close' })
			.click({ timeout: 2_000 })
			.catch(() => {})
		await page.keyboard.press('Escape').catch(() => {})
		await page.waitForTimeout(700)
	}
}

const NAME = `e2e-no-origin-${Date.now()}`

test('a hand-written skill with no source URL saves, lists and shows it was authored here', async ({
	page,
}) => {
	await page.goto('/apps/hermiq/skills', { waitUntil: 'domcontentloaded' })
	await dismissOnboarding(page)

	await page.getByRole('button', { name: 'Add Skill' }).click()
	const dialog = page.getByRole('dialog')
	await dialog.getByLabel('Name', { exact: true }).fill(NAME)
	await dialog
		.getByLabel('Description')
		.fill('A skill written by hand with no origin.')
	await dialog.getByLabel('Skill body markdown editor').fill('Say hello.')
	await dialog.getByRole('button', { name: 'Save' }).click()

	// The write succeeded: the dialog closes and the skill is in the catalogue.
	await expect(dialog).toBeHidden()
	const row = page.getByRole('row').filter({ hasText: NAME })
	await expect(row).toBeVisible()

	// Its detail page reports the missing origin instead of an empty Source.
	await row.getByTestId('cn-row-link').click()
	await expect(
		page.getByText('Authored here, not installed from a bundle'),
	).toBeVisible()
	// A skill nobody taught anything shows no learnings notice.
	await expect(
		page.getByText('Local learnings are ahead of the source'),
	).toHaveCount(0)
})

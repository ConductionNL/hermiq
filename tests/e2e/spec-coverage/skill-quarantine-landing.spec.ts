/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Skills installed through the quarantine gate never land active: a locally
 * authored skill (source "local") and a skill whose source value is unknown
 * (which falls back to "hub") both appear on the Skills page as quarantined,
 * with their honest source, and their detail page says they await review.
 *
 * Run against a running Nextcloud with Hermiq + OpenRegister installed:
 *
 *     NEXTCLOUD_URL=http://localhost:8080 npx playwright test \
 *       -c tests/e2e/spec-coverage/playwright.config.ts skill-quarantine-landing
 *
 * Scenario traceability (gate-19):
 * @e2e skills-marketplace::a-chat-authored-skill-lands-quarantined-with-local-provenance
 * @e2e skills-marketplace::an-unknown-source-value-still-defaults-safely
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'

/**
 * Close every modal that mounts on first visit (setup wizard, support dialog).
 *
 * @param page The Playwright page.
 */
async function dismissOnboarding(page: Page): Promise<void> {
	const modal = page.locator('[data-testid="cn-modal"]')
	for (let attempt = 0; attempt < 8; attempt++) {
		await page.waitForTimeout(600)
		if (
			!(await modal
				.first()
				.isVisible()
				.catch(() => false))
		) {
			break
		}
		await page.keyboard.press('Escape').catch(() => {})
		await page.waitForTimeout(500)
	}
}

/**
 * Install a one-skill package through the quarantine route the chat "Save as
 * skill" seam uses, with the given source value.
 *
 * @param page   The authenticated page.
 * @param name   The unique skill name.
 * @param source The source value to send.
 * @return The HTTP status and the created skill.
 */
async function installFromSource(page: Page, name: string, source: string) {
	return await page.evaluate(
		async ({ skillName, src }) => {
			const pkg = `---\nname: ${skillName}\ndescription: Quarantine landing fixture.\n---\n# ${skillName}\n\nSay hello.\n`
			const res = await fetch(
				'/index.php/apps/hermiq/api/skills/install-from-source',
				{
					method: 'POST',
					headers: {
						'Content-Type': 'application/json',
						'OCS-APIREQUEST': 'true',
						requesttoken: (window as any).OC.requestToken,
					},
					body: JSON.stringify({ package: pkg, source: src }),
				},
			)
			return { status: res.status, skill: await res.json().catch(() => null) }
		},
		{ skillName: name, src: source },
	)
}

/**
 * Open the Skills page, install a skill through the gate and return its row.
 *
 * @param page   The Playwright page.
 * @param name   The unique skill name.
 * @param source The source value to send.
 */
async function landSkill(page: Page, name: string, source: string): Promise<void> {
	await page.goto('/apps/hermiq/skills', { waitUntil: 'domcontentloaded' })
	await dismissOnboarding(page)
	const installed = await installFromSource(page, name, source)
	expect(installed.status).toBeLessThan(300)
	await page.reload({ waitUntil: 'domcontentloaded' })
	await dismissOnboarding(page)
}

// @e2e skills-marketplace::a-chat-authored-skill-lands-quarantined-with-local-provenance
test('a locally authored skill lands quarantined with local provenance', async ({
	page,
}) => {
	const name = `e2e-chatsaved-${Date.now()}`
	await landSkill(page, name, 'local')

	const row = page.getByRole('row').filter({ hasText: name })
	await expect(row).toBeVisible()
	await expect(row).toContainText('quarantined')
	await expect(row).toContainText('local')
	await expect(row).not.toContainText('active')

	await row.getByTestId('cn-row-link').click()
	await expect(page.getByText('Quarantined: awaiting review')).toBeVisible()
	await expect(page.getByText('Awaiting review', { exact: true })).toBeVisible()
})

// @e2e skills-marketplace::an-unknown-source-value-still-defaults-safely
test('an unknown source value falls back to hub and still lands quarantined', async ({
	page,
}) => {
	const name = `e2e-unknown-${Date.now()}`
	await landSkill(page, name, 'somewhere-else')

	const row = page.getByRole('row').filter({ hasText: name })
	await expect(row).toBeVisible()
	await expect(row).toContainText('quarantined')
	await expect(row).toContainText('hub')
	await expect(row).not.toContainText('somewhere-else')
})

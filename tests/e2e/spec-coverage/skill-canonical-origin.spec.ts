/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A skill's canonical origin (`https://<host>/<owner>/<repo>/skills/<bundleName>`)
 * is stored and returned unchanged by the skills API, and the skill's detail page
 * shows exactly that URL as its source.
 *
 * Run against a running Nextcloud with Hermiq + OpenRegister installed:
 *
 *     NEXTCLOUD_URL=http://localhost:8080 npx playwright test \
 *       -c tests/e2e/spec-coverage/playwright.config.ts skill-canonical-origin
 *
 * Scenario traceability (gate-19):
 * @e2e skills-marketplace::the-schema-accepts-a-canonical-source-url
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

const SOURCE = 'https://github.com/ConductionNL/buildiq-hydra/skills/example-skill'

test('a canonical source URL is stored, returned unchanged and shown on the detail page', async ({
	page,
}) => {
	const name = `e2e-canonical-${Date.now()}`
	await page.goto('/apps/hermiq/skills', { waitUntil: 'domcontentloaded' })
	await dismissOnboarding(page)

	await page.getByRole('button', { name: 'Add Skill' }).click()
	const dialog = page.getByRole('dialog')
	await dialog.getByLabel('Name', { exact: true }).fill(name)
	await dialog.getByLabel('Description').fill('Canonical origin fixture.')
	await dialog.getByLabel('Skill body markdown editor').fill('Say hello.')
	await dialog.getByRole('button', { name: 'Save' }).click()
	await expect(dialog).toBeHidden()

	// Write the origin, then read the skill back through the API.
	const stored = await page.evaluate(
		async ({ skillName, sourceUrl }) => {
			const headers = {
				'Content-Type': 'application/json',
				'OCS-APIREQUEST': 'true',
				requesttoken: (window as any).OC.requestToken,
			}
			const list = await (
				await fetch('/index.php/apps/hermiq/api/skills?_limit=1000', {
					headers,
				})
			).json()
			const skill = (list.results ?? list).find(
				(row: any) => row.name === skillName,
			)
			const put = await fetch(
				`/index.php/apps/hermiq/api/skills/${skill.id}`,
				{
					method: 'PUT',
					headers,
					body: JSON.stringify({ ...skill, sourceUrl }),
				},
			)
			const again = await (
				await fetch('/index.php/apps/hermiq/api/skills?_limit=1000', {
					headers,
				})
			).json()
			const back = (again.results ?? again).find(
				(row: any) => row.name === skillName,
			)
			return { status: put.status, sourceUrl: back?.sourceUrl }
		},
		{ skillName: name, sourceUrl: SOURCE },
	)
	expect(stored.status).toBe(200)
	expect(stored.sourceUrl).toBe(SOURCE)

	await page.reload({ waitUntil: 'domcontentloaded' })
	await dismissOnboarding(page)
	await page
		.getByRole('row')
		.filter({ hasText: name })
		.getByTestId('cn-row-link')
		.click()
	await expect(page.getByRole('link', { name: SOURCE })).toBeVisible()
})

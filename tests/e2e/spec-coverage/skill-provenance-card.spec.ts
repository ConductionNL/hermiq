/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The provenance card on a skill's detail page (skills-marketplace): the
 * quarantine state and its reason, where an installed skill came from and when
 * it was last refreshed, and the learnings-ahead notice (shown only when the
 * learnings clock is ahead of the source clock).
 *
 * Each test creates its own skill through the Add Skill form, then sets the
 * provenance fields through the skills API, then opens the detail page.
 *
 *     PLAYWRIGHT_BASE_URL=http://localhost:8095 \
 *       npx playwright test -c tests/e2e/spec-coverage/playwright.config.ts skill-provenance-card
 *
 * Scenario traceability (gate-19):
 * @e2e skills-marketplace::a-quarantined-skill-shows-its-state-and-the-reason
 * @e2e skills-marketplace::an-installed-skill-shows-where-it-came-from-and-when-it-was-refreshed
 * @e2e skills-marketplace::the-learnings-notice-appears-only-when-learnings-are-ahead-of-the-source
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
 * Create a skill through the Add Skill form and open its detail page, after
 * setting the given provenance fields through the skills API.
 *
 * @param page   The Playwright page.
 * @param name   The unique skill name.
 * @param fields Provenance fields to write before the detail page opens.
 */
async function openSkillWith(
	page: Page,
	name: string,
	fields: Record<string, string>,
): Promise<void> {
	await page.goto('/apps/hermiq/skills', { waitUntil: 'domcontentloaded' })
	await dismissOnboarding(page)

	await page.getByRole('button', { name: 'Add Skill' }).click()
	const dialog = page.getByRole('dialog')
	await dialog.getByLabel('Name', { exact: true }).fill(name)
	await dialog.getByLabel('Description').fill('Provenance card fixture.')
	await dialog.getByLabel('Skill body markdown editor').fill('Say hello.')
	await dialog.getByRole('button', { name: 'Save' }).click()
	await expect(dialog).toBeHidden()

	const id = await page.evaluate(async (skillName) => {
		const res = await fetch('/index.php/apps/hermiq/api/skills?_limit=1000', {
			headers: {
				'OCS-APIREQUEST': 'true',
				requesttoken: (window as any).OC.requestToken,
			},
		})
		const body = await res.json()
		const rows = body.results ?? body
		return rows.find((row: any) => row.name === skillName) ?? null
	}, name)
	expect(id).not.toBeNull()

	const put = await page.evaluate(
		async ({ skillId, data }) => {
			const res = await fetch(`/index.php/apps/hermiq/api/skills/${skillId}`, {
				method: 'PUT',
				headers: {
					'Content-Type': 'application/json',
					'OCS-APIREQUEST': 'true',
					requesttoken: (window as any).OC.requestToken,
				},
				body: JSON.stringify(data),
			})
			return res.status
		},
		{ skillId: id.id, data: { ...id, ...fields } },
	)
	expect(put).toBe(200)

	await page.reload({ waitUntil: 'domcontentloaded' })
	await dismissOnboarding(page)
	const row = page.getByRole('row').filter({ hasText: name })
	await expect(row).toBeVisible()
	await row.getByTestId('cn-row-link').click()
}

test('a quarantined skill shows it is awaiting review and the recorded reason', async ({
	page,
}) => {
	const reason = 'Content changed after approval: please review the new body.'
	await openSkillWith(page, `e2e-quarantined-${Date.now()}`, {
		state: 'quarantined',
		quarantineReason: reason,
	})

	await expect(page.getByText('Awaiting review', { exact: true })).toBeVisible()
	await expect(page.getByText(reason)).toBeVisible()
	await expect(page.getByText('Quarantined: awaiting review')).toBeVisible()
})

test('an installed skill shows its source URL and when it was last refreshed', async ({
	page,
}) => {
	const source = 'https://github.com/example-org/example-skills'
	await openSkillWith(page, `e2e-installed-${Date.now()}`, {
		sourceUrl: source,
		sourceUpdatedAt: '2026-03-04T10:00:00+00:00',
	})

	await expect(page.getByRole('link', { name: source })).toBeVisible()
	await expect(
		page.getByText('Authored here, not installed from a bundle'),
	).toHaveCount(0)
	const refreshed = page.locator('.skill-provenance__fact', {
		hasText: 'Last updated from source',
	})
	await expect(refreshed).toContainText('2026')
	await expect(refreshed).not.toContainText('—')
})

test('the learnings notice shows only when learnings are ahead of the source', async ({
	page,
}) => {
	await openSkillWith(page, `e2e-ahead-${Date.now()}`, {
		sourceUrl: 'https://github.com/example-org/example-skills',
		sourceUpdatedAt: '2026-03-01T10:00:00+00:00',
		lastAcceptedVersionAt: '2026-03-09T10:00:00+00:00',
	})
	await expect(
		page.getByText('Local learnings are ahead of the source'),
	).toBeVisible()

	await openSkillWith(page, `e2e-level-${Date.now()}`, {
		sourceUrl: 'https://github.com/example-org/example-skills',
		sourceUpdatedAt: '2026-03-09T10:00:00+00:00',
		lastAcceptedVersionAt: '2026-03-01T10:00:00+00:00',
	})
	await expect(page.getByText('Last updated from source')).toBeVisible()
	await expect(
		page.getByText('Local learnings are ahead of the source'),
	).toHaveCount(0)
})

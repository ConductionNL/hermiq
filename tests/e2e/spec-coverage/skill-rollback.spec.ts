/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Skill rollback e2e (skill-self-improvement): on a skill with two body edits, the
 * version history's "Roll back" on the first version restores that version's body
 * as a brand-new current version, leaves the earlier history entries in place, and
 * does not touch the non-versioned fields (state).
 *
 *     NEXTCLOUD_URL=http://localhost:8080 NC_USER=admin NC_PASS=admin \
 *       npx playwright test -c tests/e2e/spec-coverage/playwright.config.ts skill-rollback
 */

import { expect, test } from '@playwright/test'
import {
	deleteObject,
	dismissTour,
	harvestToken,
	jsonHeaders,
	OR_API,
	seedObject,
	TEST_PREFIX,
} from './_fixtures.ts'

const BODY_V1 = 'Rollback target body, first version.'
const BODY_V2 = 'Rollback second body, edited once.'
const BODY_V3 = 'Rollback third body, edited twice.'

test.describe('skill rollback (skill-self-improvement)', () => {
	let token = ''
	let skillId = ''

	test.beforeEach(async ({ page }) => {
		token = await harvestToken(page)
	})

	test.afterEach(async ({ page }) => {
		if (skillId !== '') {
			await deleteObject(page.request, token, 'agentskill', skillId)
			skillId = ''
		}
	})

	// @e2e openspec/specs/skill-self-improvement/spec.md#rolling-back-restores-content-as-a-new-version
	// @e2e openspec/specs/skill-self-improvement/spec.md#rollback-leaves-non-versioned-fields-alone
	test('rolling back to an older version restores its body as a new version and keeps the history and the state', async ({
		page,
	}) => {
		const seeded = await seedObject(page.request, token, 'agentskill', {
			name: `${TEST_PREFIX}-rollback-skill`,
			description: 'Seeded by tests/e2e/spec-coverage (safe to delete)',
			frontmatter: '{}',
			body: BODY_V1,
			state: 'active',
		})
		skillId = seeded.id

		// Two further body edits make three versions; the state change in the
		// middle must survive the rollback (not a versioned field).
		for (const patch of [{ body: BODY_V2 }, { body: BODY_V3, state: 'stale' }]) {
			const res = await page.request.patch(
				`${OR_API}/objects/hermiq/agentskill/${skillId}`,
				{ headers: jsonHeaders(token), data: patch },
			)
			expect(
				res.ok(),
				`patch ${JSON.stringify(patch)} HTTP ${res.status()}`,
			).toBeTruthy()
		}

		await page.goto(`/index.php/apps/hermiq/skills/${skillId}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)
		const cells = page.locator('.grid-stack-item')
		await expect(cells.nth(5)).toBeAttached({ timeout: 30_000 })
		for (let i = 0; i < (await cells.count()); i++) {
			await cells.nth(i).scrollIntoViewIfNeeded()
		}

		await expect(page.getByText('Version history').first()).toBeVisible({
			timeout: 30_000,
		})
		const rows = page.locator('.skill-version-history__row')
		await expect(rows).toHaveCount(3, { timeout: 30_000 })
		const mains = page.locator('.skill-version-history__row-main')
		const clean = (l: string[]) => l.map((t) => t.replace(/current/, '').trim())
		const before = clean(await mains.allInnerTexts())

		// Oldest version = last row; roll back to it.
		await rows.last().getByRole('button', { name: 'Roll back' }).click()

		// A brand-new version is recorded: four rows, the oldest three unchanged.
		await expect(rows).toHaveCount(4, { timeout: 30_000 })
		const after = clean(await mains.allInnerTexts())
		expect(after.slice(1)).toEqual(before)
		await expect(rows.first().getByText('current')).toBeVisible()

		// The skill's content is version one's body again, state kept as it was.
		const res = await page.request.get(
			`${OR_API}/objects/hermiq/agentskill/${skillId}`,
			{ headers: jsonHeaders(token) },
		)
		const skill = await res.json()
		expect(skill.body).toBe(BODY_V1)
		expect(skill.state).toBe('stale')
	})
})

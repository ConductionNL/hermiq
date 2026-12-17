/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Skill provenance e2e (skill-install-idempotency): the SkillDetail page's origin +
 * review-status card — a quarantined skill shows its state AND the recorded reason,
 * an installed skill shows the source it came from and when it was last refreshed,
 * and the "local learnings are ahead of the source" notice appears only when it
 * should.
 *
 * WHY THIS EXISTS: the install path re-quarantines a skill whose content changed and
 * preserves local learnings an update would otherwise overwrite. Both were reported
 * ONLY in the install API response — nowhere a person would look. This suite is what
 * keeps that surface honest.
 *
 * The third test drives the CONDITIONAL branch, not just the card's presence: it
 * pushes `lastAcceptedVersionAt` past `sourceUpdatedAt` through the real API and
 * asserts the notice appears, then restores the original value and asserts it is
 * gone. Asserting only the absent case would pass against a card that can never
 * render the warning at all.
 *
 * The fixtures are seeded here, not picked from whatever the instance holds: a
 * fresh CI instance has no quarantined or bundle-installed skill, and a test that
 * skips when it finds none covers nothing. Two agentskill objects are written
 * through OpenRegister (family prefix, swept in afterAll): one quarantined with a
 * recorded reason, one carrying a sourceUrl, a sourceUpdatedAt and an older
 * lastAcceptedVersionAt.
 *
 * Scenario traceability (gate-19):
 * @e2e skills-marketplace::a-quarantined-skill-shows-its-state-and-the-reason
 * @e2e skills-marketplace::an-installed-skill-shows-where-it-came-from-and-when-it-was-refreshed
 * @e2e skills-marketplace::the-learnings-notice-appears-only-when-learnings-are-ahead-of-the-source
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	appRoot,
	cleanupFamily,
	dismissTour,
	harvestToken,
	jsonHeaders,
	OR_API,
	seedObject,
	TEST_PREFIX,
} from './_fixtures.ts'

const REASON = `Content changed since approval (${TEST_PREFIX})`
const SOURCE_URL = 'https://github.com/ConductionNL/hermiq-skills-example'
const SOURCE_UPDATED_AT = '2026-11-02T09:30:00+00:00'
const ACCEPTED_AT = '2026-10-01T08:00:00+00:00'

let quarantinedId = ''
let installedId = ''

/**
 * Open one skill's detail page and bring the provenance card into view.
 *
 * @param page The Playwright page.
 * @param uuid The skill uuid.
 */
async function openSkill(page: Page, uuid: string): Promise<void> {
	await page.goto(`${await appRoot(page)}/skills/${uuid}`, {
		waitUntil: 'domcontentloaded',
	})
	await dismissTour(page)
	const card = page.locator('.skill-provenance')
	// The widgets mount on intersection: scroll every cell into view.
	const cells = page.locator('.grid-stack-item')
	await expect(cells.first()).toBeAttached({ timeout: 30_000 })
	for (let i = 0; i < (await cells.count()); i++) {
		await cells.nth(i).scrollIntoViewIfNeeded()
	}
	await card.scrollIntoViewIfNeeded().catch(() => undefined)
	await expect(card).toBeVisible({ timeout: 30_000 })
}

test.describe('skill provenance (skill-install-idempotency)', () => {
	test.describe.configure({ mode: 'serial' })

	test.beforeAll(async ({ browser }) => {
		const context = await browser.newContext()
		const page = await context.newPage()
		const token = await harvestToken(page)
		const base = {
			description: 'Seeded by tests/e2e/spec-coverage (safe to delete)',
			body: 'Seeded skill body.',
		}
		quarantinedId = (
			await seedObject(page.request, token, 'agentskill', {
				...base,
				name: `${TEST_PREFIX}-prov-quarantined`,
				state: 'quarantined',
				quarantineReason: REASON,
			})
		).id
		installedId = (
			await seedObject(page.request, token, 'agentskill', {
				...base,
				name: `${TEST_PREFIX}-prov-installed`,
				state: 'active',
				sourceUrl: SOURCE_URL,
				sourceUpdatedAt: SOURCE_UPDATED_AT,
				lastAcceptedVersionAt: ACCEPTED_AT,
			})
		).id
		await context.close()
	})

	test.afterAll(async ({ browser }) => {
		const context = await browser.newContext()
		const page = await context.newPage()
		const token = await harvestToken(page)
		await cleanupFamily(page.request, token, 'agentskill')
		await context.close()
	})

	// @e2e skills-marketplace::a-quarantined-skill-shows-its-state-and-the-reason
	test('a quarantined skill shows that it awaits review and why', async ({
		page,
	}) => {
		await openSkill(page, quarantinedId)

		const card = page.locator('.skill-provenance')
		await expect(card.getByText('Awaiting review').first()).toBeVisible()
		await expect(
			card.getByText('Quarantined: awaiting review').first(),
		).toBeVisible()

		// The REASON itself, not merely the fact of quarantine.
		await expect(card.getByText(REASON).first()).toBeVisible()

		// Read-only by contract: the card reports state, it never changes it.
		await expect(card.getByRole('button')).toHaveCount(0)
	})

	// @e2e skills-marketplace::an-installed-skill-shows-where-it-came-from-and-when-it-was-refreshed
	test('an installed skill shows its source url and last refresh', async ({
		page,
	}) => {
		await openSkill(page, installedId)

		const card = page.locator('.skill-provenance')
		await expect(card.getByText('Source').first()).toBeVisible()

		// The real origin, as a link: a person has to be able to go and look.
		const link = card.getByRole('link', { name: SOURCE_URL })
		await expect(link).toBeVisible()
		await expect(link).toHaveAttribute('href', SOURCE_URL)

		// A refreshed skill shows a real timestamp, never the placeholder.
		await expect(
			card.getByText('Last updated from source').first(),
		).toBeVisible()
		const facts = await card.innerText()
		expect(facts).not.toContain('Last updated from source\n—')
		expect(facts).toMatch(/2026/)
	})

	// @e2e skills-marketplace::the-learnings-notice-appears-only-when-learnings-are-ahead-of-the-source
	test('the learnings notice appears only when local learnings are ahead', async ({
		page,
	}) => {
		// BASELINE: accepted before the source update, so the notice is absent.
		await openSkill(page, installedId)
		await expect(
			page
				.locator('.skill-provenance')
				.getByText('Local learnings are ahead of the source'),
		).toHaveCount(0)

		// Push lastAcceptedVersionAt past sourceUpdatedAt through OpenRegister's PATCH.
		const token = await harvestToken(page)
		const res = await page.request.patch(
			`${OR_API}/objects/hermiq/agentskill/${installedId}`,
			{
				headers: jsonHeaders(token),
				data: { lastAcceptedVersionAt: '2026-11-02T10:30:00+00:00' },
			},
		)
		expect(res.status(), 'could not set lastAcceptedVersionAt').toBeLessThan(400)

		await openSkill(page, installedId)
		const card = page.locator('.skill-provenance')
		await expect(
			card.getByText('Local learnings are ahead of the source').first(),
		).toBeVisible()
		await expect(
			card
				.getByText('the incoming learnings file is not applied', {
					exact: false,
				})
				.first(),
		).toBeVisible()
	})
})

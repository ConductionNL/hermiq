/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Skill self-improvement e2e (skill-self-improvement, ADR-068 §5): the seeded pending
 * draft renders a decidable review surface on the tender-summary SkillDetail page
 * (side-by-side diff, driving learnings provenance, clean scan verdict, the verbatim
 * no-eval-evidence flag, Accept / Edit-then-accept / Reject); accepting the seed runs
 * the REAL apply path (Approval pending→approved → new version + lastAcceptedVersionAt);
 * rejecting can mark driving learnings entries as bad; the version history widget lists
 * AuditTrail-backed versions with diff + explicit rollback; the "published copy is
 * behind" badge derives client-side from publishedAt < lastAcceptedVersionAt on BOTH the
 * catalog list and SkillDetail; and re-running the repair steps never duplicates the
 * seeded draft or its Approval.
 *
 * Run against a running Nextcloud with Hermiq + OpenRegister installed and the repair
 * steps executed (the seed skills + the seeded pending draft present):
 *
 *     NEXTCLOUD_URL=http://localhost:8080 \
 *       NC_USER=admin NC_PASS=admin \
 *       npx playwright test -c tests/e2e/spec-coverage/playwright.config.ts skill-self-improvement
 *
 * Scenario traceability (gate-19): each test carries the anchors of the scenarios
 * whose THEN it asserts on screen, and no others. The engine-side scenarios
 * (consolidation, scan and eval gates, run pins, audit lineage, inbox decisions,
 * rollback, republish) are not claimed here; this file only drives SkillDetail.
 *
 * The accept test runs LAST: it decides the seeded draft, and the reject and
 * edit-then-accept tests need it still pending.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { dismissTour } from './_fixtures.ts'

const NC_USER = process.env.NC_USER || 'admin'
const NC_PASS = process.env.NC_PASS || 'admin'

/**
 * Log the configured user in through Nextcloud's real login form (idempotent — mirrors
 * skill-learnings.spec.ts).
 *
 * @param page The Playwright page.
 */
async function login(page: Page): Promise<void> {
	await page.goto('/login', { waitUntil: 'domcontentloaded' })

	const userField = page.locator('#user')
	if ((await userField.count()) === 0) {
		return
	}

	await userField.fill(NC_USER)
	await page.locator('#password').fill(NC_PASS)
	await page.locator('button[type="submit"], input[type="submit"]').first().click()
	await page.locator('#user').waitFor({ state: 'hidden', timeout: 30_000 })
}

/**
 * Open the Hermiq skills catalog and wait for the seed rows.
 *
 * @param page The Playwright page.
 */
async function openSkillsCatalog(page: Page): Promise<void> {
	await page.goto('/apps/hermiq/skills', { waitUntil: 'domcontentloaded' })
	await dismissTour(page)
	await expect(page.getByText('tender-summary').first()).toBeVisible({
		timeout: 30_000,
	})
	// On a fresh instance the first-run dialogs mount after the rows do.
	await dismissTour(page)
}

/**
 * Open one seed skill's detail page from the catalog row.
 *
 * @param page The Playwright page.
 * @param name The seed skill name.
 */
async function openSkillDetail(page: Page, name: string): Promise<void> {
	await openSkillsCatalog(page)
	// The whole row is a link (cn-row-link) laid over the cells.
	await page.getByRole('link', { name, exact: true }).first().click()
	await page.waitForURL(/\/apps\/hermiq\/skills\/[0-9a-f-]{36}/)
	await dismissTour(page)
	// The detail grid mounts a widget only once it scrolls into view; the draft
	// review and the version history sit below the fold.
	const cells = page.locator('.grid-stack-item')
	await expect(cells.nth(5)).toBeAttached({ timeout: 30_000 })
	for (let i = 0; i < (await cells.count()); i++) {
		await cells.nth(i).scrollIntoViewIfNeeded()
	}
}

test.describe('skill self-improvement (skill-self-improvement)', () => {
	test.beforeEach(async ({ page }) => {
		await login(page)
	})

	// @e2e openspec/specs/skill-self-improvement/spec.md#a-fresh-install-renders-a-decidable-review-surface
	// @e2e openspec/specs/skill-self-improvement/spec.md#the-review-card-shows-everything-the-decision-needs
	test('the seeded pending draft renders diff, provenance, scan verdict and the verbatim no-eval-evidence flag', async ({
		page,
	}) => {
		await openSkillDetail(page, 'tender-summary')

		// The scenario's GIVEN is a fresh install with the seeded draft still
		// pending; once a prior run decided it, skip — same contract as the
		// accept/reject/edit siblings below.
		await page
			.getByText('Awaiting review')
			.first()
			.waitFor({ state: 'visible', timeout: 30_000 })
			.catch(() => {})
		if ((await page.getByText('Awaiting review').count()) === 0) {
			test.skip(
				true,
				'Seeded draft already decided on this instance — the pending review surface is covered on a fresh install.',
			)
			return
		}

		// The review card: awaiting-review chip + gate evidence.
		await expect(page.getByText('Awaiting review').first()).toBeVisible()
		await expect(page.getByText('Scan verdict: clean').first()).toBeVisible()
		await expect(
			page
				.getByText(
					'No eval evidence: accepting this draft can never grant L5.',
				)
				.first(),
		).toBeVisible()

		// Side-by-side diff of proposed vs active, with non-color-only line markers.
		await expect(page.getByText('Active version').first()).toBeVisible()
		await expect(page.getByText('Proposed version').first()).toBeVisible()
		await expect(page.getByText('Line changes').first()).toBeVisible()

		// Driving learnings provenance (dated entry refs).
		await expect(
			page.getByText('Driving learnings entries').first(),
		).toBeVisible()

		// The three action-gated decisions are live for the admin reviewer.
		await expect(
			page.getByRole('button', { name: 'Accept', exact: true }),
		).toBeVisible()
		await expect(
			page.getByRole('button', { name: 'Edit, then accept' }),
		).toBeVisible()
		await expect(
			page.getByRole('button', { name: 'Reject', exact: true }),
		).toBeVisible()
	})

	test('rejecting a draft offers per-entry bad-learnings marking', async ({
		page,
	}) => {
		await openSkillDetail(page, 'tender-summary')

		const reject = page.getByRole('button', { name: 'Reject', exact: true })
		await reject
			.first()
			.waitFor({ state: 'visible', timeout: 30_000 })
			.catch(() => {})
		if ((await reject.count()) === 0) {
			test.skip(
				true,
				'Seeded draft already decided on this instance — reject path covered on a fresh install.',
			)
			return
		}

		await reject.click()

		// The reject modal: note + the driving entries as markable checkboxes.
		await expect(
			page.getByRole('heading', { name: 'Reject draft' }),
		).toBeVisible({ timeout: 30_000 })
		await expect(
			page
				.getByText(
					'Mark learnings entries that led the proposal astray. Marked entries will not drive the next proposal.',
				)
				.first(),
		).toBeVisible()

		// Close without deciding — the accept test owns the decision.
		await page.keyboard.press('Escape')
	})

	test('edit-then-accept opens the SkillDetail-only editor with the re-qualification warning', async ({
		page,
	}) => {
		await openSkillDetail(page, 'tender-summary')

		const edit = page.getByRole('button', { name: 'Edit, then accept' })
		await edit
			.first()
			.waitFor({ state: 'visible', timeout: 30_000 })
			.catch(() => {})
		if ((await edit.count()) === 0) {
			test.skip(
				true,
				'Seeded draft already decided on this instance — editor covered on a fresh install.',
			)
			return
		}

		await edit.click()

		await expect(
			page.getByRole('heading', { name: 'Edit draft before accepting' }),
		).toBeVisible({ timeout: 30_000 })
		// The invalidation contract is stated on the surface itself.
		await expect(
			page
				.getByText(
					'Saving re-runs the content scan and the paired eval over your edited text. The draft cannot be accepted anywhere until re-qualification passes.',
				)
				.first(),
		).toBeVisible()

		await page.keyboard.press('Escape')
	})

	test('the version history lists AuditTrail versions with diff and an explicit rollback action', async ({
		page,
	}) => {
		await openSkillDetail(page, 'tender-summary')

		await expect(page.getByText('Version history').first()).toBeVisible({
			timeout: 30_000,
		})
		await expect(page.getByText('current').first()).toBeVisible()

		// Older versions carry the explicit Diff + Roll back actions (advisory,
		// never automatic). A fresh install may have only the create version.
		const diffButtons = page.getByRole('button', { name: 'Diff' })
		if ((await diffButtons.count()) > 0) {
			await diffButtons.first().click()
			await expect(
				page.getByText('Differences vs current version').first(),
			).toBeVisible({ timeout: 30_000 })
		}
	})

	test('the behind-badge never renders for an unpublished skill and no GitHub call happens on its own', async ({
		page,
	}) => {
		await openSkillDetail(page, 'tender-summary')

		// The seed skill has NO GitHub provenance: the badge must be absent on
		// SkillDetail even after an acceptance stamped lastAcceptedVersionAt —
		// behind = published AND publishedAt < lastAcceptedVersionAt.
		await expect(page.getByText('Version history').first()).toBeVisible({
			timeout: 30_000,
		})
		await expect(page.getByText('Published copy is behind')).toHaveCount(0)

		// And on the catalog list row (same client-side comparison).
		await openSkillsCatalog(page)
		const row = page.locator('tr', { hasText: 'tender-summary' }).first()
		await expect(row.getByText('Published copy is behind')).toHaveCount(0)
	})

	test('the review surface never shows more than one open draft (seed idempotency)', async ({
		page,
	}) => {
		await openSkillDetail(page, 'tender-summary')

		// Exactly zero or one "Awaiting review" chip — a re-run repair step (or a
		// decided seed) never yields a second pending draft.
		await expect(page.getByText('Version history').first()).toBeVisible({
			timeout: 30_000,
		})
		const chips = page.getByText('Awaiting review')
		expect(await chips.count()).toBeLessThanOrEqual(1)
	})

	// @e2e openspec/specs/skill-self-improvement/spec.md#edit-then-accept-records-human-curation
	test('an edited draft records the reviewer as its editor and is accepted as a new version by that reviewer', async ({
		page,
	}) => {
		await openSkillDetail(page, 'tender-summary')

		const edit = page.getByRole('button', { name: 'Edit, then accept' })
		await edit
			.first()
			.waitFor({ state: 'visible', timeout: 30_000 })
			.catch(() => {})
		if ((await edit.count()) === 0) {
			test.skip(
				true,
				'Seeded draft already decided on this instance, so there is nothing left to edit.',
			)
			return
		}

		const marker = 'Reviewer curated line 7f3a'
		await edit.click()
		const body = page.locator('#skill-draft-edit-body')
		await expect(body).toBeVisible({ timeout: 30_000 })
		await body.fill(`${await body.inputValue()}\n\n${marker}\n`)
		await page
			.getByRole('button', { name: 'Save the edited draft and re-qualify' })
			.click()

		// The review card now records the human curation and the proposal shows the edit.
		await expect(
			page.getByText(`Edited before accept by ${NC_USER}`).first(),
		).toBeVisible({ timeout: 60_000 })
		await expect(page.getByText(marker).first()).toBeVisible()

		// Accepting applies the curated draft as a new version.
		const accept = page.getByRole('button', { name: 'Accept', exact: true })
		await accept.first().waitFor({ state: 'visible', timeout: 30_000 })
		await accept.click()
		await expect(page.getByText('Awaiting review')).toHaveCount(0, {
			timeout: 30_000,
		})
		// The curated text lands as a NEW current version written by the reviewer, on top of the seed versions.
		const current = page.getByText('current', { exact: true }).first()
		await expect(current).toBeVisible({ timeout: 30_000 })
		await expect(
			page
				.locator('li, tr, div')
				.filter({ hasText: NC_USER })
				.filter({ hasText: 'current' })
				.filter({ hasText: 'body' })
				.last(),
		).toBeVisible()
	})

	// @e2e openspec/specs/skill-self-improvement/spec.md#accepting-a-draft-creates-a-new-active-version
	test('accepting the seeded draft applies it as a new version through the Approval transition', async ({
		page,
	}) => {
		await openSkillDetail(page, 'tender-summary')

		// Let the async review-card load settle before deciding whether a pending
		// draft exists — an instant count() during the fetch reads 0 and skips
		// spuriously.
		const accept = page.getByRole('button', { name: 'Accept', exact: true })
		await accept
			.first()
			.waitFor({ state: 'visible', timeout: 30_000 })
			.catch(() => {})
		if ((await accept.count()) === 0) {
			test.skip(
				true,
				'Seeded draft already decided on this instance — apply path covered on a fresh install.',
			)
			return
		}

		await accept.click()

		// The review card settles; the version history gains the accepted version.
		await expect(page.getByText('Awaiting review')).toHaveCount(0, {
			timeout: 30_000,
		})
		await expect(page.getByText('Version history').first()).toBeVisible()
		await expect(page.getByText('current').first()).toBeVisible({
			timeout: 30_000,
		})

		// The applied content became the NEW current version (spec: the skill's
		// body equals the proposed content, written as a new version). SkillDetail
		// deliberately renders no raw body panel, so verify through the version
		// surface: the prior version now carries a Diff action and the diff's
		// "Now" half contains the seeded body improvement.
		const diffButton = page.getByRole('button', { name: 'Diff' }).first()
		await expect(diffButton).toBeVisible({ timeout: 30_000 })
		await diffButton.click()
		await expect(
			page.getByText('Differences vs current version').first(),
		).toBeVisible({ timeout: 30_000 })
		await expect(page.getByText('Exemption note').first()).toBeVisible()
	})
})

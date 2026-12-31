/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec-coverage e2e: the reviewer's Approvals inbox (human-approval-gate):
 * a pending approval routed to the signed-in reviewer is listed with its
 * agent, prompt and requested time and offers Approve and Deny, one routed to
 * someone else is not listed, and denying one with a reason takes it out of
 * the inbox and stores the denial with the reason and the decider.
 *
 * No model is needed: the approvals are stored through the OpenRegister
 * object API as pending rows, and a denial never runs the gated agent.
 * Every seeded object carries the e2espec- family prefix and is removed in
 * afterAll.
 *
 * Run against a running Nextcloud with Hermiq + OpenRegister installed:
 *
 *     NEXTCLOUD_URL=http://nextcloud.local NC_USER=admin NC_PASS=admin \
 *       npx playwright test -c tests/e2e/spec-coverage approvals-reviewer-inbox
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	appRoot,
	cleanupFamily,
	deleteObject,
	dismissTour,
	harvestToken,
	jsonHeaders,
	OR_API,
	seedAgent,
	seedObject,
	TEST_PREFIX,
} from './_fixtures.ts'

const REVIEWER = process.env.NC_USER || 'admin'

let token = ''
let agentName = ''
const approvals: string[] = []

/**
 * Seed one pending approval, as the schedule gate stores it.
 *
 * @param page     The page (for its request context).
 * @param agentId  The gated agent.
 * @param prompt   The prompt the run would send.
 * @param reviewer The user the approval is routed to.
 * @return The approval id.
 */
async function seedApproval(
	page: Page,
	agentId: string,
	prompt: string,
	reviewer: string,
): Promise<string> {
	const approval = await seedObject(page.request, token, 'approval', {
		name: `${TEST_PREFIX}-approval`,
		status: 'pending',
		sourceType: 'schedule',
		agentId,
		prompt,
		requestedAt: new Date().toISOString(),
		reviewer,
		reviewerType: 'user',
	})
	approvals.push(approval.id)
	return approval.id
}

/**
 * Open the Approvals inbox with the first-run overlay out of the way.
 *
 * @param page The page.
 * @return Nothing.
 */
async function openInbox(page: Page): Promise<void> {
	await page.goto(`${await appRoot(page)}/approvals`)
	await dismissTour(page)
}

/**
 * The inbox row whose prompt is the given text.
 *
 * @param page   The page.
 * @param prompt The prompt text.
 * @return The row locator.
 */
function row(page: Page, prompt: string) {
	return page.getByRole('row').filter({ hasText: prompt })
}

test.describe('human-approval-gate: the reviewer inbox', () => {
	test.describe.configure({ mode: 'serial' })

	let agentId = ''

	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		agentName = `${TEST_PREFIX}-gated-agent`
		agentId = (
			await seedAgent(page.request, token, {
				name: agentName,
				prompt: 'Send the weekly digest.',
			})
		).id
		await page.close()
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		for (const id of approvals) {
			await deleteObject(page.request, token, 'approval', id)
		}
		await cleanupFamily(page.request, token, 'agent')
		await page.close()
	})

	// @e2e human-approval-gate::a-reviewer-sees-their-pending-approvals
	test('the inbox lists the approvals routed to the reviewer and none routed to someone else', async ({
		page,
	}) => {
		const mine = `${TEST_PREFIX} digest for the reviewer`
		const theirs = `${TEST_PREFIX} digest for somebody else`
		await seedApproval(page, agentId, mine, REVIEWER)
		await seedApproval(page, agentId, theirs, `${TEST_PREFIX}-other-reviewer`)

		await openInbox(page)

		const own = row(page, mine)
		await expect(own).toBeVisible()
		await expect(own).toContainText(agentName)
		await expect(own.getByRole('button', { name: 'Approve run' })).toBeVisible()
		await expect(own.getByRole('button', { name: 'Deny run' })).toBeVisible()
		// The requested time is shown, not an empty cell.
		const cells = own.getByRole('cell')
		await expect(cells.nth(3)).not.toHaveText('')
		await expect(row(page, theirs)).toHaveCount(0)
	})

	// @e2e human-approval-gate::the-reviewer-denies-a-pending-approval
	test('denying with a reason takes the approval out of the inbox and stores the denial', async ({
		page,
	}) => {
		const prompt = `${TEST_PREFIX} digest to deny`
		const id = await seedApproval(page, agentId, prompt, REVIEWER)

		await openInbox(page)
		const own = row(page, prompt)
		await expect(own).toBeVisible()

		await own.getByRole('button', { name: 'Deny run' }).click()
		const dialog = page.getByRole('dialog')
		await expect(dialog).toBeVisible()
		await dialog.getByLabel('Reason (optional)').fill('Not this week')
		await dialog.getByRole('button', { name: 'Deny', exact: true }).click()

		await expect(row(page, prompt)).toHaveCount(0)

		const res = await page.request.get(
			`${OR_API}/objects/hermiq/approval/${id}`,
			{
				headers: jsonHeaders(token),
			},
		)
		expect(res.ok(), `read approval HTTP ${res.status()}`).toBeTruthy()
		const body = await res.json()
		const stored = body.object ?? body
		expect(stored.status).toBe('denied')
		expect(stored.reason).toBe('Not this week')
		expect(stored.decidedBy, 'the decider is recorded').toBeTruthy()
		expect(stored.decidedAt, 'the decision time is recorded').toBeTruthy()
	})
})

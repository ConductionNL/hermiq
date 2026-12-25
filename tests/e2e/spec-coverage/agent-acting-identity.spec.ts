/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * agent-acting-identity-picker, in a browser (gate 19).
 *
 * Covers, on the agent's edit page:
 *
 * - an administrator gives an agent its own service account: the agent form's
 *   "On whose behalf the agent works" choice stores the picked user in
 *   `actingUser`, and reopening the form shows it selected;
 * - going back to the person who uses it stores an empty `actingUser`;
 * - the option is disabled for a viewer without `agent.set-acting-user`: a
 *   non-admin owner signs in and finds the service account choice disabled,
 *   with the sentence that an administrator sets it;
 * - a departed service account shows a warning: the named account is disabled
 *   after it was set, and the administrator sees it still selected with the
 *   warning that runs are refused.
 *
 * The second scenario's last line, the next scheduled run running as the
 * schedule's owner, needs a real dispatch and is asserted by the scheduler's
 * unit tests; this file checks the stored field that decides it. The two API
 * refusals (an owner without the action, a disabled account) are writes to the
 * objects API with no page in between and stay with AgentActingUserGuardListenerTest.
 *
 * The config supplies `use.storageState`, so the suite starts signed in as the
 * administrator. Every seeded agent and the throwaway users are removed in afterAll.
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	appRoot,
	cleanupFamily,
	createSecondUser,
	deleteSecondUser,
	dismissTour,
	harvestToken,
	jsonHeaders,
	openAgentForm,
	OR_API,
	seedAgent,
	TEST_PREFIX,
} from './_fixtures.ts'

/**
 * The stored `actingUser` of an agent, read back from OpenRegister.
 *
 * @param req   The request context.
 * @param token The CSRF request-token.
 * @param id    The agent id.
 * @return The stored value, '' when unset.
 */
async function storedActingUser(
	req: APIRequestContext,
	token: string,
	id: string,
): Promise<string> {
	const res = await req.get(`${OR_API}/objects/hermiq/agent/${id}`, {
		headers: jsonHeaders(token),
	})
	expect(res.status()).toBe(200)
	const body = await res.json()
	return typeof body.actingUser === 'string' ? body.actingUser : ''
}

/**
 * Save the open agent form.
 *
 * @param page The page with the agent form open.
 * @return void
 */
async function saveAgentForm(page: Page): Promise<void> {
	await page
		.getByRole('dialog', { name: 'Edit agent' })
		.getByRole('button', { name: 'Save', exact: true })
		.click()
	await expect(page.locator('.agent-form')).toHaveCount(0, { timeout: 20_000 })
}

test.describe('agent-acting-identity-picker: whose rights the agent works with', () => {
	let token = ''
	let account = { uid: '', password: '' }
	const extraUsers: string[] = []

	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		account = await createSecondUser(page.request, token, 'service')
		await page.close()
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		await cleanupFamily(page.request, token, 'agent')
		await deleteSecondUser(page.request, token, account.uid)
		for (const uid of extraUsers) {
			await deleteSecondUser(page.request, token, uid)
		}
		await page.close()
	})

	// @e2e agent-identity::an-administrator-gives-an-agent-its-own-service-account
	test('an administrator gives an agent its own service account', async ({
		page,
	}) => {
		const agent = await seedAgent(page.request, token, {
			name: `${TEST_PREFIX}-triage`,
		})
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${agent.id}`)
		await dismissTour(page)

		const form = await openAgentForm(page)
		const acting = form.getByTestId('agent-form-acting')
		await acting.getByText('As its own service account').click()
		const picker = form.getByTestId('agent-form-acting-user')
		await picker.locator('input').fill(account.uid)
		await page.locator('.vs__dropdown-option', { hasText: account.uid }).click()
		await saveAgentForm(page)

		expect(await storedActingUser(page.request, token, agent.id)).toBe(
			account.uid,
		)

		await page.reload()
		await dismissTour(page)
		const reopened = await openAgentForm(page)
		await expect(
			reopened.getByTestId('agent-form-acting').getByRole('radio', {
				name: 'As its own service account',
			}),
		).toBeChecked()
		await expect(reopened.getByTestId('agent-form-acting-user')).toContainText(
			account.uid,
		)
		await expect(
			reopened.getByTestId('agent-form-acting-unresolved'),
		).toHaveCount(0)
	})

	// @e2e agent-identity::going-back-to-the-person-who-uses-it
	test('going back to the person who uses it clears the account', async ({
		page,
	}) => {
		const agent = await seedAgent(page.request, token, {
			name: `${TEST_PREFIX}-back-to-person`,
			actingUser: account.uid,
		})
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${agent.id}`)
		await dismissTour(page)

		const form = await openAgentForm(page)
		const acting = form.getByTestId('agent-form-acting')
		await expect(
			acting.getByRole('radio', { name: 'As its own service account' }),
		).toBeChecked()
		await acting.getByText('On behalf of the person who uses it').click()
		await expect(form.getByTestId('agent-form-acting-user')).toHaveCount(0)
		await saveAgentForm(page)

		expect(await storedActingUser(page.request, token, agent.id)).toBe('')
	})

	// @e2e agent-identity::the-option-is-disabled-for-a-viewer-without-the-action
	test('an owner without the action finds the service account option disabled', async ({
		page,
		browser,
	}) => {
		test.setTimeout(180_000)
		const owner = await createSecondUser(page.request, token, 'owner')
		extraUsers.push(owner.uid)
		const context = await browser.newContext({
			storageState: { cookies: [], origins: [] },
		})
		const own = await context.newPage()
		try {
			// The owner creates the agent through hermiq's own API, so it is theirs.
			const created = await own.request.post(
				'/index.php/apps/hermiq/api/agents',
				{
					headers: {
						'OCS-APIRequest': 'true',
						Authorization: `Basic ${Buffer.from(`${owner.uid}:${owner.password}`).toString('base64')}`,
					},
					data: { name: `${TEST_PREFIX}-owned`, prompt: 'mine' },
				},
			)
			expect(created.status()).toBe(201)
			const agent = await created.json()
			expect(agent.owner).toBe(owner.uid)

			await own.goto('/login', { waitUntil: 'domcontentloaded' })
			await own.locator('#user').fill(owner.uid)
			await own.locator('#password').fill(owner.password)
			await own
				.locator('button[type="submit"], input[type="submit"]')
				.first()
				.click()
			await own.locator('#user').waitFor({ state: 'hidden', timeout: 30_000 })

			const root = await appRoot(own)
			await own.goto(`${root}/agents/${agent.id}`)
			// A first visit as this new account opens the support dialog and the
			// set-up wizard (the wizard can mount again after a cancel); clear
			// whichever is open, then open the form, until the form is up.
			const support = own.locator('[data-testid-modal="cn-support-dialog"]')
			const form = own.locator('.agent-form')
			await expect(async () => {
				if (
					await support
						.first()
						.isVisible()
						.catch(() => false)
				) {
					await own.keyboard.press('Escape')
				}
				await dismissTour(own)
				const menu = own
					.getByTestId('cn-detail-page-actions')
					.locator('.action-item__menutoggle')
				await menu.click({ timeout: 5_000 })
				await own
					.getByTestId('cn-action-edit-agent')
					.click({ timeout: 5_000 })
				await expect(form).toBeVisible({ timeout: 10_000 })
			}).toPass({ timeout: 90_000 })
			const acting = form.getByTestId('agent-form-acting')
			await expect(
				acting.getByRole('radio', {
					name: 'On behalf of the person who uses it',
				}),
			).toBeChecked()
			await expect(
				acting.getByRole('radio', { name: 'As its own service account' }),
			).toBeDisabled()
			await expect(
				form.getByTestId('agent-form-acting-admin-only'),
			).toHaveText('An administrator sets the account an agent works with.')
		} finally {
			await context.close()
		}
	})

	// @e2e agent-identity::a-departed-service-account-shows-a-warning
	test('a departed service account stays selected with a warning', async ({
		page,
	}) => {
		const departed = await createSecondUser(page.request, token, 'departed')
		extraUsers.push(departed.uid)
		const agent = await seedAgent(page.request, token, {
			name: `${TEST_PREFIX}-departed`,
			actingUser: departed.uid,
		})
		const disabled = await page.request.put(
			`/ocs/v1.php/cloud/users/${departed.uid}/disable?format=json`,
			{ headers: { ...jsonHeaders(token), 'OCS-APIRequest': 'true' } },
		)
		expect((await disabled.json()).ocs.meta.statuscode).toBe(100)

		const root = await appRoot(page)
		await page.goto(`${root}/agents/${agent.id}`)
		await dismissTour(page)
		const form = await openAgentForm(page)
		await expect(
			form.getByTestId('agent-form-acting').getByRole('radio', {
				name: 'As its own service account',
			}),
		).toBeChecked()
		await expect(form.getByTestId('agent-form-acting-user')).toContainText(
			departed.uid,
		)
		const warning = form.getByTestId('agent-form-acting-unresolved')
		await expect(warning).toBeVisible()
		await expect(warning).toContainText(
			`The account ${departed.uid} no longer exists or is disabled`,
		)
		await expect(warning).toContainText('Runs are refused')
	})
})

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec-coverage e2e: who can use an agent, and the AgentCatalog columns
 * (agents-sharing-and-catalog-columns).
 *
 * The admin shares a seeded agent with a throwaway group through the agent
 * form, a second user in that group then gets the agent from /api/agents and
 * a second user outside it gets 404; a colleague creates their own private
 * agent that an outsider cannot read; the catalog shows the five columns.
 * Every seeded object, the user and the group are removed in afterAll.
 *
 * Run against a running Nextcloud with Hermiq + OpenRegister installed:
 *
 *     NEXTCLOUD_URL=http://localhost:8080 NC_USER=admin NC_PASS=admin \
 *       npx playwright test --project=chromium agents-sharing-and-catalog-columns
 *
 * Covers openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns (REQ-AGSHARE-001 to -003).
 */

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
	seedAgent,
	TEST_PREFIX,
} from './_fixtures.ts'

const API = '/index.php/apps/hermiq/api'
const GROUP = `${TEST_PREFIX}-planning`

test.describe('agents-sharing-and-catalog-columns: the AgentCatalog and the sharing choice', () => {
	let token = ''
	let member = { uid: '', password: '' }

	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		const headers = { ...jsonHeaders(token), 'OCS-APIRequest': 'true' }
		await page.request.post('/ocs/v1.php/cloud/groups?format=json', {
			headers,
			data: { groupid: GROUP },
		})
		member = await createSecondUser(page.request, token, 'member')
		await page.request.post(
			`/ocs/v1.php/cloud/users/${member.uid}/groups?format=json`,
			{ headers, data: { groupid: GROUP } },
		)
		await page.close()
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		await cleanupFamily(page.request, token)
		await deleteSecondUser(page.request, token, member.uid)
		await page.request.delete(`/ocs/v1.php/cloud/groups/${GROUP}?format=json`, {
			headers: { ...jsonHeaders(token), 'OCS-APIRequest': 'true' },
		})
		await page.close()
	})

	// @e2e agent-management-ui::a-team-lead-shares-an-agent-with-the-planning-desk
	// @e2e agent-management-ui::a-member-of-a-shared-group-opens-the-agent
	test('an agent shared with a group reaches its members', async ({
		page,
		browser,
	}) => {
		const agent = await seedAgent(page.request, token, {
			name: `${TEST_PREFIX}-planning-helper`,
			isPrivate: true,
		})
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${agent.id}`)
		await dismissTour(page)
		await openAgentForm(page)
		await page
			.getByTestId('agent-form-sharing')
			.getByText('People and groups I choose')
			.click()
		const groups = page.getByTestId('agent-form-sharing-groups')
		await groups.locator('input').fill(GROUP)
		// NcSelect appends its listbox to <body>, outside the aria-modal dialog,
		// so the option is not in the accessibility tree a role query reads.
		await page.locator('.vs__dropdown-option', { hasText: GROUP }).click()
		await page
			.getByRole('dialog', { name: 'Edit agent' })
			.getByRole('button', { name: 'Save', exact: true })
			.click()

		const context = await browser.newContext({
			storageState: { cookies: [], origins: [] },
			httpCredentials: {
				username: member.uid,
				password: member.password,
				send: 'always',
			},
		})
		const shown = await context.request.get(`${API}/agents/${agent.id}`, {
			headers: { 'OCS-APIRequest': 'true' },
		})
		expect(shown.status()).toBe(200)
		expect((await shown.json()).sharing).toBe('people-and-groups')
		await context.close()
	})

	// @e2e agent-management-ui::someone-outside-the-group-cannot-confirm-the-agent-exists
	test('someone outside the group gets 404', async ({ page, browser }) => {
		const agent = await seedAgent(page.request, token, {
			name: `${TEST_PREFIX}-private`,
			isPrivate: true,
			groups: ['admin-only-group-that-the-user-is-not-in'],
		})
		const outsider = await createSecondUser(page.request, token, 'outsider')
		const context = await browser.newContext({
			storageState: { cookies: [], origins: [] },
			httpCredentials: {
				username: outsider.uid,
				password: outsider.password,
				send: 'always',
			},
		})
		const shown = await context.request.get(`${API}/agents/${agent.id}`, {
			headers: { 'OCS-APIRequest': 'true' },
		})
		expect(shown.status()).toBe(404)
		await context.close()
		await deleteSecondUser(page.request, token, outsider.uid)
	})

	// @e2e agent-management-ui::create-an-agent
	test('a colleague creates their own agent and an outsider cannot read it', async ({
		page,
		browser,
	}) => {
		const author = await createSecondUser(page.request, token, 'author')
		const outsider = await createSecondUser(page.request, token, 'stranger')
		const as = (user) =>
			browser.newContext({
				storageState: { cookies: [], origins: [] },
				httpCredentials: {
					username: user.uid,
					password: user.password,
					send: 'always',
				},
			})

		const authorContext = await as(author)
		const created = await authorContext.request.post(`${API}/agents`, {
			headers: { 'OCS-APIRequest': 'true' },
			data: { name: `${TEST_PREFIX}-author-own`, prompt: 'mine' },
		})
		expect(created.status()).toBe(201)
		const agent = await created.json()
		expect(agent.owner).toBe(author.uid)
		expect(agent.isPrivate).toBe(true)
		const own = await authorContext.request.get(`${API}/agents/${agent.id}`, {
			headers: { 'OCS-APIRequest': 'true' },
		})
		expect(own.status()).toBe(200)
		await authorContext.close()

		const outsiderContext = await as(outsider)
		const shown = await outsiderContext.request.get(
			`${API}/agents/${agent.id}`,
			{
				headers: { 'OCS-APIRequest': 'true' },
			},
		)
		expect(shown.status()).toBe(404)
		const direct = await outsiderContext.request.get(
			`/index.php/apps/openregister/api/objects/hermiq/agent/${agent.id}`,
			{ headers: { 'OCS-APIRequest': 'true' } },
		)
		expect(direct.ok()).toBeFalsy()
		await outsiderContext.close()

		await deleteSecondUser(page.request, token, outsider.uid)
		await deleteSecondUser(page.request, token, author.uid)
	})

	// @e2e agent-management-ui::a-case-handler-looks-for-an-agent-to-use
	// @e2e agent-management-ui::a-new-agent-is-private
	test('the AgentCatalog shows owner, who can use it and status', async ({
		page,
	}) => {
		await seedAgent(page.request, token, {
			name: `${TEST_PREFIX}-catalog`,
			isPrivate: true,
		})
		const root = await appRoot(page)
		await page.goto(`${root}/agents`)
		await dismissTour(page)
		for (const column of [
			'Name',
			'Owner',
			'Who can use it',
			'Status',
			'Model',
		]) {
			await expect(
				page.getByRole('columnheader', { name: column }),
			).toBeVisible()
		}
		const row = page.getByRole('row', {
			name: new RegExp(`${TEST_PREFIX}-catalog`),
		})
		await expect(row).toContainText('Only the owner')
		await expect(row).toContainText('On')
	})
	// @e2e agent-management-ui::an-organisation-admin-reviews-all-agents
	test("an organisation admin lists a colleague's private agent without its prompt", async ({
		page,
		browser,
	}) => {
		const colleague = await createSecondUser(page.request, token, 'colleague')
		const context = await browser.newContext({
			storageState: { cookies: [], origins: [] },
			httpCredentials: {
				username: colleague.uid,
				password: colleague.password,
				send: 'always',
			},
		})
		const created = await context.request.post(
			'/index.php/apps/openregister/api/objects/hermiq/agent',
			{
				headers: { 'OCS-APIRequest': 'true' },
				data: {
					name: `${TEST_PREFIX}-colleague-private`,
					isPrivate: true,
					prompt: 'secret',
				},
			},
		)
		expect(created.ok()).toBeTruthy()
		await context.close()

		const list = await (
			await page.request.get(`${API}/agents?_limit=200`, {
				headers: { 'OCS-APIRequest': 'true' },
			})
		).json()
		const row = list.results.find(
			(agent) => agent.name === `${TEST_PREFIX}-colleague-private`,
		)
		expect(row).toBeTruthy()
		expect(row.visibleBecause).toBe('organisation admin')
		expect(row.prompt).toBeUndefined()

		// The agent page: name, status and sharing show, the prompt and the
		// tool widgets do not (REQ-AGSHARE-004, the page half).
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${row.id}`)
		await dismissTour(page)
		await expect(
			page.getByText(`${TEST_PREFIX}-colleague-private`).first(),
		).toBeVisible()
		await expect(page.getByText('Only the owner').first()).toBeVisible()
		await expect(page.getByText('Configuration').first()).toBeVisible()
		await expect(page.getByText('Instructions', { exact: true })).toHaveCount(0)
		await expect(page.getByText('Tool grants', { exact: true })).toHaveCount(0)
		await expect(page.getByText('secret', { exact: true })).toHaveCount(0)
		await deleteSecondUser(page.request, token, colleague.uid)
	})
})

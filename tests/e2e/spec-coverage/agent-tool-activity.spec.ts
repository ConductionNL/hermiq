/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tool activity on an agent's page (agent-tool-governance, "Per-agent tool
 * invocation oversight surface"): the EU AI Act art.12/14 table an operator
 * audits, and the misuse mark they can put on one call.
 *
 * The invocations are real, not stubbed: the test opens an MCP session on
 * OpenRegister's own endpoint as the admin and calls the schema-derived tool
 * `hermiq.agent.search`, which writes the per-invocation `mcp.search` audit
 * entry the oversight view reads. The agent it then opens is owned by the
 * same admin, which is how the view correlates calls with an agent (the MCP
 * audit entry records the session user, see ToolInvocationLog). A second
 * agent, opened before any call can be correlated with it, is NOT used for
 * the empty state: every admin-owned agent shares the admin's calls. The
 * empty state is driven with an agent whose owner is a second user who never
 * called a tool.
 *
 * Not claimed here: agent-tool-governance::an-operator-marks-a-tool-call-as-misuse.
 * On this page the Tool activity widget is shown through an endpoint
 * `visibleWhen`, and when that answer arrives after the grid has mounted the
 * cell is drawn 130px wide on top of the Configuration card (its gs-x/gs-y go
 * to the Eval baseline cell), so its Mark and Export buttons sit under another
 * card's header and cannot be clicked. Forcing the click would hide that. The
 * mark test comes back when the grid places late-shown cells correctly.
 *
 * Scenario traceability (gate-19):
 * @e2e agent-tool-governance::an-operator-reviews-an-agents-tool-activity
 * @e2e agent-tool-governance::an-agent-has-no-recorded-invocations
 */

import type { APIRequestContext, Page } from '@playwright/test'
import type { SecondUser } from './_fixtures.ts'

import { expect, test } from '@playwright/test'
import { BASE_URL } from '../base-url.ts'
import {
	appRoot,
	cleanupFamily,
	createSecondUser,
	deleteSecondUser,
	dismissTour,
	harvestToken,
	OR_API,
	seedAgent,
	TEST_PREFIX,
} from './_fixtures.ts'

const NC_USER = process.env.NC_USER || 'admin'
const NC_PASS = process.env.NC_PASS || 'admin'

let agentId = ''
let quietAgentId = ''
let secondUser: SecondUser | null = null

/**
 * Call one MCP tool on OpenRegister's endpoint as the admin, in a fresh session.
 *
 * @param request   A request context.
 * @param tool      The tool id.
 * @param arguments_ The tool arguments.
 */
async function callTool(
	request: APIRequestContext,
	tool: string,
	arguments_: Record<string, unknown>,
): Promise<void> {
	const headers = {
		Authorization: `Basic ${Buffer.from(`${NC_USER}:${NC_PASS}`).toString('base64')}`,
		'OCS-APIRequest': 'true',
		'Content-Type': 'application/json',
		Accept: 'application/json, text/event-stream',
	}
	const init = await request.post(`${OR_API}/mcp`, {
		headers,
		data: {
			jsonrpc: '2.0',
			id: 1,
			method: 'initialize',
			params: {
				protocolVersion: '2025-03-26',
				capabilities: {},
				clientInfo: { name: 'hermiq-e2e', version: '1' },
			},
		},
	})
	expect(init.ok(), `MCP initialize HTTP ${init.status()}`).toBeTruthy()
	const session = init.headers()['mcp-session-id']
	expect(session, 'MCP initialize must hand out a session id').toBeTruthy()
	const call = await request.post(`${OR_API}/mcp`, {
		headers: { ...headers, 'Mcp-Session-Id': session },
		data: {
			jsonrpc: '2.0',
			id: 2,
			method: 'tools/call',
			params: { name: tool, arguments: arguments_ },
		},
	})
	const body = await call.json()
	expect(
		body.error,
		`tools/call ${tool}: ${JSON.stringify(body.error)}`,
	).toBeUndefined()
}

/**
 * Open an agent's page and bring the Tool activity widget into view.
 *
 * @param page The page.
 * @param uuid The agent uuid.
 * @return The widget's section.
 */
async function openToolActivity(page: Page, uuid: string) {
	await page.goto(`${await appRoot(page)}/agents/${uuid}`, {
		waitUntil: 'domcontentloaded',
	})
	await dismissTour(page)
	// The widgets mount on intersection: scroll every cell into view.
	const cells = page.locator('.grid-stack-item')
	await expect(cells.first()).toBeAttached({ timeout: 30_000 })
	for (let i = 0; i < (await cells.count()); i++) {
		await cells.nth(i).scrollIntoViewIfNeeded()
	}
	const section = page.locator('section.tool-oversight')
	await section.scrollIntoViewIfNeeded().catch(() => undefined)
	await expect(section).toBeVisible({ timeout: 30_000 })
	await expect(section.locator('.tool-oversight__loading')).toHaveCount(0, {
		timeout: 30_000,
	})
	return section
}

/**
 * The oversight rows the view is drawn from.
 *
 * @param page  The page (authenticated).
 * @param uuid  The agent uuid.
 * @return The endpoint's body.
 */
async function invocations(
	page: Page,
	uuid: string,
): Promise<{ rows: Array<{ at: string; callId: string }> }> {
	const response = await page.request.get(
		`/index.php/apps/hermiq/api/agents/${uuid}/tool-invocations`,
	)
	expect(response.ok(), `tool-invocations HTTP ${response.status()}`).toBeTruthy()
	return response.json()
}

test.describe('agent tool activity (agent-tool-governance)', () => {
	test.describe.configure({ mode: 'serial' })

	test.beforeAll(async ({ browser, playwright }) => {
		const context = await browser.newContext()
		const page = await context.newPage()
		const token = await harvestToken(page)
		agentId = (
			await seedAgent(page.request, token, {
				name: `${TEST_PREFIX}-tool-activity`,
			})
		).id
		// Two real derived-tool calls, the second one newest.
		await callTool(page.request, 'hermiq.agent.search', {
			_search: `${TEST_PREFIX}-first`,
		})
		await callTool(page.request, 'hermiq.agent.search', {
			_search: `${TEST_PREFIX}-second`,
		})

		// An agent owned by a user who never called a tool.
		secondUser = await createSecondUser(page.request, token, 'quiet-owner')
		// Created by that user, so it is theirs: an owner in the payload is not honoured.
		// A context of its own: the admin's session cookie would win over the basic auth.
		const asSecond = await playwright.request.newContext({
			baseURL: BASE_URL,
			storageState: { cookies: [], origins: [] },
		})
		const quiet = await asSecond.post(`${OR_API}/objects/hermiq/agent`, {
			headers: {
				Authorization: `Basic ${Buffer.from(`${secondUser.uid}:${secondUser.password}`).toString('base64')}`,
				'OCS-APIRequest': 'true',
				'Content-Type': 'application/json',
				Accept: 'application/json',
			},
			data: {
				name: `${TEST_PREFIX}-quiet`,
				description: 'Seeded by tests/e2e/spec-coverage (safe to delete)',
			},
		})
		expect([200, 201], `create quiet agent HTTP ${quiet.status()}`).toContain(
			quiet.status(),
		)
		const quietBody = await quiet.json()
		quietAgentId = String(quietBody.id ?? quietBody['@self']?.id ?? '')
		await asSecond.dispose()
		await context.close()
	})

	test.afterAll(async ({ browser }) => {
		const context = await browser.newContext()
		const page = await context.newPage()
		const token = await harvestToken(page)
		await cleanupFamily(page.request, token, 'agent')
		if (secondUser !== null) {
			await deleteSecondUser(page.request, token, secondUser.uid)
		}
		await context.close()
	})

	// @e2e agent-tool-governance::an-operator-reviews-an-agents-tool-activity
	test('the tool activity lists the recorded calls newest first, with their detail and an export', async ({
		page,
	}) => {
		const section = await openToolActivity(page, agentId)

		const headers = (await section.locator('thead th').allTextContents()).map(
			(h) => h.trim(),
		)
		expect(headers).toEqual([
			'When',
			'Tool',
			'Acting identity',
			'Arguments (digest)',
			'Result',
			'Data touched',
			'Oversight',
		])

		const rows = section.locator('tbody tr')
		expect(await rows.count()).toBeGreaterThanOrEqual(2)
		const first = rows.nth(0).locator('td')
		await expect(first.nth(1)).toHaveText('hermiq.agent.search')
		await expect(first.nth(2)).toHaveText(NC_USER)
		await expect(first.nth(3).locator('code')).toHaveText(/^[0-9a-f]{6,}/)

		// Newest first: the two calls' digests differ and the second call is on top.
		const digests = await rows.locator('td:nth-child(4) code').allTextContents()
		expect(digests[0]).not.toEqual(digests[1])

		// Each row's moment is not later than the row above it.
		const data = await invocations(page, agentId)
		const moments = (data.rows as Array<{ at: string }>).map((r) =>
			Date.parse(r.at),
		)
		expect(moments.length).toEqual(await rows.count())
		for (let i = 1; i < moments.length; i++) {
			expect(moments[i]).toBeLessThanOrEqual(moments[i - 1])
		}

		// The export is offered and hands over the same rows.
		const csv = section.getByRole('button', { name: 'Export CSV' })
		await expect(csv).toBeEnabled()
		await expect(
			section.getByRole('button', { name: 'Export JSON' }),
		).toBeEnabled()
		// What the button downloads (ToolInvocationTable.exportAs): the same rows as CSV.
		// The click itself is not driven: see the note on the misuse mark in the header.
		const exported = await page.request.get(
			`/index.php/apps/hermiq/api/agents/${agentId}/tool-invocations?format=csv`,
		)
		expect(exported.headers()['content-disposition']).toContain('attachment')
		const lines = (await exported.text()).trim().split('\n')
		expect(lines[0]).toBe(
			'at,toolId,actingUser,paramsDigest,resultSummary,dataTouched',
		)
		expect(lines.length - 1).toEqual(moments.length)
		expect(lines[1]).toContain('hermiq.agent.search')
	})

	// @e2e agent-tool-governance::an-agent-has-no-recorded-invocations
	test('an agent that never called a tool shows the empty state and no rows', async ({
		browser,
	}) => {
		// The agent is private to its owner, who opens it in a session of their own.
		const context = await browser.newContext({
			storageState: { cookies: [], origins: [] },
		})
		const page = await context.newPage()
		try {
			await page.goto('/login', { waitUntil: 'domcontentloaded' })
			await page.locator('#user').fill(secondUser!.uid)
			await page.locator('#password').fill(secondUser!.password)
			await page
				.locator('button[type="submit"], input[type="submit"]')
				.first()
				.click()
			await page.locator('#user').waitFor({ state: 'hidden', timeout: 30_000 })

			// The endpoint has nothing for this agent, and the view invents nothing.
			expect((await invocations(page, quietAgentId)).rows).toEqual([])
			const section = await openToolActivity(page, quietAgentId)
			await expect(
				section.getByText('No invocations recorded yet'),
			).toBeVisible()
			await expect(section.locator('tbody tr')).toHaveCount(0)
			await expect(
				section.getByRole('button', { name: 'Export CSV' }),
			).toBeDisabled()
		} finally {
			await context.close()
		}
	})
})

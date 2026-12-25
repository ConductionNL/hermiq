/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Hermiq's flow page draws a branching flow on the SHARED canvas and saves it
 * back unchanged.
 *
 * nextcloud-vue change flow-editor-fleet-completion, task 3.6: hermiq's own
 * builder is gone (task 3.5), so its flow page is nextcloud-vue's CnFlowDetail.
 * The shared canvas has its own browser tests in nextcloud-vue; what only this
 * app can prove is that ITS route, ITS manifest page and ITS sidebar hand a
 * stored flow to that canvas and get the same document back:
 *
 *   - a step with `onError: "branch"` draws two exits, its normal exit and
 *     "On error" (the branch port);
 *   - every line carries its stored `title` as a label chip;
 *   - the error line is drawn as the error line (`fromExit: "error"`);
 *   - pressing Save writes back the same nodes and the same lines: types,
 *     branch setting, exits and titles;
 *   - the flow list (task 2.4) offers its "New flow" create action, which is
 *     CnIndexPage's built-in add since the list became a manifest index page.
 *
 * Run against a running Nextcloud with Hermiq + OpenRegister installed:
 *
 *     NEXTCLOUD_URL=http://localhost:8080 \
 *       NC_USER=admin NC_PASS=admin \
 *       npx playwright test tests/e2e/flow-canvas-round-trip.spec.ts --project chromium
 *
 * @spec openspec/specs/flow-canvas/spec.md
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'

const NC_USER = process.env.NC_USER || 'admin'
const NC_PASS = process.env.NC_PASS || 'admin'

/** A run-scoped suffix so a re-run never collides with its own leftovers. */
const STAMP = `e2e${Date.now().toString(36)}`

/** The flow this spec creates, removed in afterAll. */
let flowId: string | undefined

/** The lines of the fixture, as stored. */
const EDGES = [
	{ id: 'a', from: 't1', to: 's1', title: 'Start the work' },
	{ id: 'b', from: 's1', to: 'done', title: 'All fields set' },
	{ id: 'c', from: 's1', to: 'failed', fromExit: 'error', title: 'When it fails' },
]

/**
 * Authenticated API helper.
 *
 * @param request The Playwright request context.
 * @param method  HTTP method.
 * @param path    Path below the instance root.
 * @param data    Optional JSON body.
 *
 * @return The parsed body, or null when the response was not JSON.
 */
async function api(
	request: APIRequestContext,
	method: 'GET' | 'POST' | 'DELETE',
	path: string,
	data?: unknown,
): Promise<Record<string, unknown> | null> {
	const response = await request.fetch(path, {
		method,
		headers: {
			'OCS-APIRequest': 'true',
			'Content-Type': 'application/json',
			Authorization:
				'Basic ' + Buffer.from(`${NC_USER}:${NC_PASS}`).toString('base64'),
		},
		data: data === undefined ? undefined : JSON.stringify(data),
	})

	try {
		return (await response.json()) as Record<string, unknown>
	} catch {
		return null
	}
}

/**
 * Dismiss the setup wizard / walkthrough overlays, which mount after first
 * paint and steal clicks.
 *
 * @param page The Playwright page.
 *
 * @return void
 */
async function dismissOnboarding(page: Page): Promise<void> {
	const modal = page.locator('[data-testid="cn-modal"]')
	for (let attempt = 0; attempt < 5; attempt++) {
		if ((await modal.isVisible().catch(() => false)) === false) {
			return
		}

		await modal
			.first()
			.getByRole('button', { name: 'Close' })
			.click({ timeout: 2_000 })
			.catch(() => {})
		await page.keyboard.press('Escape').catch(() => {})
		await page.waitForTimeout(600)
	}
}

/**
 * The parts of a stored flow a round trip must keep, in a stable order.
 *
 * @param flow The flow as the API returns it.
 *
 * @return The nodes (id, type, onError) and lines (from, to, exit, title).
 */
function shape(flow: Record<string, unknown> | null): Record<string, unknown> {
	const nodes = ((flow?.nodes ?? []) as Array<Record<string, unknown>>)
		.map((node) => ({
			id: node.id,
			type: node.type,
			onError: node.onError ?? null,
		}))
		.sort((left, right) => String(left.id).localeCompare(String(right.id)))
	const edges = ((flow?.edges ?? []) as Array<Record<string, unknown>>)
		.map((edge) => ({
			from: edge.from ?? edge.source,
			to: edge.to ?? edge.target,
			fromExit: edge.fromExit ?? null,
			title: edge.title ?? edge.label ?? '',
		}))
		.sort((left, right) =>
			`${left.from}>${left.to}`.localeCompare(`${right.from}>${right.to}`),
		)

	return { nodes, edges }
}

test.describe('hermiq flow page: a branching flow on the shared canvas', () => {
	test.describe.configure({ mode: 'serial' })

	test.beforeAll(async ({ playwright }) => {
		const request = await playwright.request.newContext({
			baseURL: process.env.NEXTCLOUD_URL || 'http://localhost:8080',
		})

		const flow = await api(request, 'POST', '/apps/openregister/api/flows', {
			name: `flow-canvas-${STAMP}`,
			description: 'A branching flow drawn on the shared canvas',
			app: 'hermiq',
			enabled: true,
			executionMode: 'async',
			nodes: [
				{
					id: 't1',
					type: 'openregister.trigger-manual',
					name: 'Start',
					config: {},
				},
				{
					id: 's1',
					type: 'openregister.set-fields',
					name: 'Prepare',
					onError: 'branch',
					config: { fields: { status: 'prepared' } },
				},
				{ id: 'done', type: 'openregister.end', name: 'Done', config: {} },
				{
					id: 'failed',
					type: 'openregister.end',
					name: 'Failed',
					config: {},
				},
			],
			edges: EDGES,
		})
		flowId = (flow?.uuid ?? flow?.id) as string

		expect(flowId, 'fixture flow was not created').toBeTruthy()
		await request.dispose()
	})

	test.afterAll(async ({ playwright }) => {
		if (!flowId) {
			return
		}
		const request = await playwright.request.newContext({
			baseURL: process.env.NEXTCLOUD_URL || 'http://localhost:8080',
		})
		await api(request, 'DELETE', `/apps/openregister/api/flows/${flowId}`)
		await request.dispose()
	})

	test('the stored flow keeps its branch and line titles', async ({ request }) => {
		// Guard: if the API itself dropped `onError` or `title`, the canvas
		// assertions below would fail for a reason that is not the canvas's.
		const stored = shape(
			await api(request, 'GET', `/apps/openregister/api/flows/${flowId}`),
		)
		const step = (stored.nodes as Array<Record<string, unknown>>).find(
			(node) => node.id === 's1',
		)
		expect(step?.onError).toBe('branch')
		expect(
			(stored.edges as Array<Record<string, unknown>>).map(
				(edge) => edge.title,
			),
		).toEqual(expect.arrayContaining(EDGES.map((edge) => edge.title)))
	})

	test('the canvas draws the branch port, the error line and every title', async ({
		page,
	}) => {
		await page.goto(`/apps/hermiq/flows/${flowId}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissOnboarding(page)

		await expect(page.locator('.cn-flow-node')).toHaveCount(4, {
			timeout: 30_000,
		})
		await expect(page.locator('.vue-flow__edge')).toHaveCount(3)

		// The branching step: its normal exit and its "On error" exit. Vue Flow
		// re-emits a handle's id as `data-handleid`, side-suffixed.
		const prepare = page.locator('.cn-flow-node').filter({ hasText: 'Prepare' })
		const exits = await prepare
			.locator('.cn-flow-node__handle--source')
			.evaluateAll((handles) =>
				handles.map((handle) => handle.getAttribute('data-handleid') ?? ''),
			)
		expect(exits.some((id) => id.startsWith('error'))).toBe(true)
		expect(exits.some((id) => id.startsWith('out'))).toBe(true)

		// A step without `onError: "branch"` keeps the one default exit.
		const start = page.locator('.cn-flow-node').filter({ hasText: 'Start' })
		const startExits = await start
			.locator('.cn-flow-node__handle--source')
			.evaluateAll((handles) =>
				handles.map((handle) => handle.getAttribute('data-handleid') ?? ''),
			)
		expect(startExits.some((id) => id.startsWith('error'))).toBe(false)

		// Every stored title is a label chip on its line.
		for (const edge of EDGES) {
			await expect(
				page.locator('.cn-flow-edge__label').filter({ hasText: edge.title }),
			).toHaveCount(1)
		}

		// The error line is drawn as the error line, not as the normal path.
		await expect(page.locator('.cn-flow-edge--error')).toHaveCount(1)
	})

	test('pressing Save writes the same flow back', async ({ page, request }) => {
		const before = shape(
			await api(request, 'GET', `/apps/openregister/api/flows/${flowId}`),
		)

		await page.goto(`/apps/hermiq/flows/${flowId}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissOnboarding(page)
		await expect(page.locator('.cn-flow-node')).toHaveCount(4, {
			timeout: 30_000,
		})

		const save = page
			.locator('.cn-flow-detail__toolbar')
			.getByRole('button', { name: 'Save' })
		await expect(save).toBeEnabled({ timeout: 30_000 })
		await dismissOnboarding(page)
		const saved = page.waitForResponse(
			(response) =>
				// The store writes through the versioned route, /api/v1/flows/{id}.
				response.url().includes(`/flows/${flowId}`)
				&& ['PUT', 'PATCH', 'POST'].includes(response.request().method()),
		)
		await save.click()
		expect((await saved).ok(), 'the save was refused').toBe(true)

		const after = shape(
			await api(request, 'GET', `/apps/openregister/api/flows/${flowId}`),
		)
		expect(after, 'saving from the canvas changed the stored flow').toEqual(
			before,
		)
	})

	test('the flow list offers New flow', async ({ page }) => {
		await page.goto('/apps/hermiq/flows', { waitUntil: 'domcontentloaded' })
		await dismissOnboarding(page)

		await expect(page.getByText('New flow', { exact: true })).toBeVisible({
			timeout: 30_000,
		})
	})
})

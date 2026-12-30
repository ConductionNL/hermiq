/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The ports a stored flow is drawn with (flow-canvas): a start has no in-port,
 * an end has no out-port, and the gate scenarios are not asserted here yet.
 *
 * @spec openspec/specs/flow-canvas/spec.md
 *
 * Every flow is created through OpenRegister's flow API with a TEST_PREFIX name
 * and deleted in afterAll.
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { dismissTour, TEST_PREFIX } from './_fixtures.ts'

const NC_USER = process.env.NC_USER || 'admin'
const NC_PASS = process.env.NC_PASS || 'admin'

const FLOWS = '/apps/openregister/api/flows'

const HEADERS = {
	'OCS-APIRequest': 'true',
	'Content-Type': 'application/json',
	Authorization:
		'Basic ' + Buffer.from(`${NC_USER}:${NC_PASS}`).toString('base64'),
}

/** Flows created by this file, removed in afterAll. */
const created: string[] = []

interface FlowNode {
	id: string
	type: string
	config?: Record<string, unknown>
	position?: { x: number; y: number }
}

interface FlowEdge {
	id: string
	from: string
	to: string
	fromExit?: string
}

/**
 * Store a flow through OpenRegister's API.
 *
 * @param request The Playwright request context.
 * @param name    A suffix for the flow's name.
 * @param nodes   The steps.
 * @param edges   The connections.
 * @return The new flow's id.
 */
async function createFlow(
	request: APIRequestContext,
	name: string,
	nodes: FlowNode[],
	edges: FlowEdge[],
): Promise<string> {
	const response = await request.post(FLOWS, {
		headers: HEADERS,
		data: JSON.stringify({
			name: `${TEST_PREFIX}-${name}`,
			app: 'hermiq',
			enabled: true,
			executionMode: 'async',
			nodes: nodes.map((node) => ({ config: {}, ...node })),
			edges,
		}),
	})
	expect(response.ok(), `the fixture flow ${name} was refused`).toBe(true)
	const body = (await response.json()) as Record<string, unknown>
	const id = String(body.uuid ?? body.id ?? '')
	expect(id, `the fixture flow ${name} has no id`).not.toBe('')
	created.push(id)

	return id
}

/**
 * Open a flow on hermiq's flow page and wait for the canvas.
 *
 * @param page  The Playwright page.
 * @param id    The flow id.
 * @param nodes How many step cards the canvas must draw.
 * @return void
 */
async function openFlow(page: Page, id: string, nodes: number): Promise<void> {
	await page.goto(`/apps/hermiq/flows/${id}`, { waitUntil: 'domcontentloaded' })
	await expect(page.locator('.cn-flow-detail__toolbar')).toBeVisible({
		timeout: 60_000,
	})
	await dismissTour(page)
	await expect(page.locator('.cn-flow-node')).toHaveCount(nodes, {
		timeout: 30_000,
	})
}

/**
 * The handles of one kind on one node.
 *
 * @param page The Playwright page.
 * @param id   The node id.
 * @param kind Which side: the in-port is the target, the out-port the source.
 * @return The locator for those handles.
 */
function ports(page: Page, id: string, kind: 'target' | 'source') {
	return page.locator(
		`.vue-flow__node[data-id="${id}"] .cn-flow-node__handle--${kind}`,
	)
}

test.describe('flow-canvas: the ports a flow is drawn with', () => {
	test.describe.configure({ mode: 'serial' })

	test.afterAll(async ({ playwright }) => {
		const request = await playwright.request.newContext({
			baseURL: process.env.NEXTCLOUD_URL || 'http://localhost:8080',
		})
		for (const id of created) {
			await request
				.delete(`${FLOWS}/${id}`, { headers: HEADERS })
				.catch(() => undefined)
		}
		await request.dispose()
	})

	// Covers the start and the terminal-step-type half of the scenario "The
	// ends of the flow are identifiable without colour". The `exit: true` half
	// is not asserted: the canvas still draws an out-port, flagged orphan, on a
	// step marked that way (see the story's progress comment).
	test('a start has no in-port and a terminal step has no out-port', async ({
		page,
		request,
	}) => {
		const nodes: FlowNode[] = [
			{
				id: 'start',
				type: 'openregister.trigger-manual',
				position: { x: 0, y: 0 },
			},
			{ id: 'endA', type: 'openregister.end', position: { x: 300, y: 160 } },
			{ id: 'endB', type: 'openregister.end', position: { x: 300, y: 320 } },
		]
		const edges: FlowEdge[] = [
			{ id: 'e2', from: 'start', to: 'endA' },
			{ id: 'e3', from: 'start', to: 'endB' },
		]
		const id = await createFlow(request, 'ports-ends', nodes, edges)
		await openFlow(page, id, 3)

		await expect(ports(page, 'start', 'target')).toHaveCount(0)
		await expect(ports(page, 'start', 'source').first()).toBeAttached()
		for (const sink of ['endA', 'endB']) {
			await expect(
				ports(page, sink, 'source'),
				`${sink} has an out-port`,
			).toHaveCount(0)
			await expect(
				ports(page, sink, 'target').first(),
				`${sink} has no in-port`,
			).toBeAttached()
		}
	})
})

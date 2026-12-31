/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * How the flow page draws a step that has no type (flow-authoring): it is
 * called out as a warning, not drawn as an ordinary card.
 *
 * @spec openspec/specs/flow-authoring/spec.md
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

test.describe('flow-authoring: a node with no step type', () => {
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

	// @e2e flow-authoring::a-node-with-no-step-type-is-called-out
	test('a node with no step type carries the unknown-step warning, a typed one does not', async ({
		page,
		request,
	}) => {
		const nodes: FlowNode[] = [
			{
				id: 'start',
				type: 'openregister.trigger-manual',
				position: { x: 0, y: 0 },
			},
			{ id: 'blank', type: '', position: { x: 300, y: 0 } },
		]
		const id = await createFlow(request, 'untyped', nodes, [
			{ id: 'e1', from: 'start', to: 'blank' },
		])
		await openFlow(page, id, 2)

		const blank = page.locator('.vue-flow__node[data-id="blank"] .cn-flow-node')
		const start = page.locator('.vue-flow__node[data-id="start"] .cn-flow-node')
		// The card carries a warning chip and an unknown-step marker, which an
		// ordinary card does not.
		await expect(blank.locator('.cn-flow-detail__node-warning')).toContainText(
			'Unknown step',
		)
		await expect(blank.locator('.cn-flow-detail__node--unknown')).toHaveCount(1)
		await expect(start.locator('.cn-flow-detail__node-warning')).toHaveCount(0)
		await expect(start.locator('.cn-flow-detail__node--unknown')).toHaveCount(0)
	})
})

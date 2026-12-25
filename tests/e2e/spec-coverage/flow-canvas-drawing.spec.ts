/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * How hermiq's flow page DRAWS a stored flow (flow-canvas).
 *
 * The canvas is nextcloud-vue's shared CnFlowDetail; what this file proves is
 * what an author sees on hermiq's own route, /apps/hermiq/flows/:id: the step
 * name on every card, a line's own title and nothing else, the missing-trigger
 * banner, and the keyboard routes to a step's actions and a label's position.
 *
 * Every flow is created through OpenRegister's flow API with a TEST_PREFIX name
 * and deleted in afterAll.
 */

import type { APIRequestContext, Locator, Page } from '@playwright/test'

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
	title?: string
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
 * The step card of one node.
 *
 * @param page The Playwright page.
 * @param id   The node id.
 * @return The card.
 */
function card(page: Page, id: string): Locator {
	return page.locator(`.vue-flow__node[data-id="${id}"] .cn-flow-node`)
}

/**
 * Where a label sits along the horizontal line between two cards, as a
 * fraction of the gap between them.
 *
 * @param page   The Playwright page.
 * @param label  The label chip.
 * @param from   The source node id.
 * @param to     The target node id.
 * @return The fraction, 0 at the source's right edge and 1 at the target's left.
 */
async function labelFraction(
	page: Page,
	label: Locator,
	from: string,
	to: string,
): Promise<number> {
	const source = await card(page, from).boundingBox()
	const target = await card(page, to).boundingBox()
	const chip = await label.boundingBox()
	if (source === null || target === null || chip === null) {
		throw new Error('a card or the label is not on screen')
	}
	const start = source.x + source.width
	const end = target.x

	return (chip.x + chip.width / 2 - start) / (end - start)
}

/** A straight chain of 16 typed steps: the shape a migrated flow has. */
const CHAIN: FlowNode[] = [
	{ id: 'n00', type: 'openregister.trigger-manual' },
	...Array.from({ length: 14 }, (_, index) => ({
		id: `n${String(index + 1).padStart(2, '0')}`,
		type:
			index % 2 === 0 ? 'openregister.set-fields' : 'openregister.audit-trail',
		config: index % 2 === 0 ? { fields: { step: String(index + 1) } } : {},
	})),
	{ id: 'n15', type: 'openregister.end' },
].map((node, index) => ({
	...node,
	position: { x: (index % 4) * 260, y: Math.floor(index / 4) * 160 },
}))

/** The old place names, now the titles of the lines between the steps. */
const PLACES = ['Received', 'Checked', 'Stored']

test.describe('flow-canvas: what the canvas draws', () => {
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

	// @e2e flow-canvas::a-migrated-flow-shows-what-each-node-does
	test('every card of a 16-step flow names its step, none says No step type', async ({
		page,
		request,
	}) => {
		const edges = CHAIN.slice(1).map((node, index) => ({
			id: `e${index}`,
			from: CHAIN[index].id,
			to: node.id,
		}))
		const id = await createFlow(request, 'migrated', CHAIN, edges)
		await openFlow(page, id, 16)

		const names: Record<string, string> = {
			'openregister.trigger-manual': 'When someone runs it',
			'openregister.set-fields': 'Edit fields',
			'openregister.audit-trail': 'Write to the audit trail',
			'openregister.end': 'End',
		}
		const catalog = (await (
			await request.get('/apps/openregister/api/flow/node-catalog', {
				headers: HEADERS,
			})
		).json()) as { results: Array<{ id: string; displayName: string }> }
		for (const entry of catalog.results) {
			if (entry.id in names) {
				names[entry.id] = entry.displayName
			}
		}

		for (const node of CHAIN) {
			await expect(card(page, node.id), `card ${node.id}`).toContainText(
				names[node.type],
			)
			// The card leads with the step, never with the node id.
			await expect(
				card(page, node.id).locator('.cn-flow-node__body'),
			).not.toContainText(node.id)
		}
		await expect(page.locator('.vue-flow')).not.toContainText('No step type')
	})

	// @e2e flow-canvas::the-place-labels-survive-as-line-labels
	// @e2e flow-canvas::a-connection-with-no-title-draws-no-chip
	test('a line shows its own title, and a line without one draws no chip', async ({
		page,
		request,
	}) => {
		const id = await createFlow(
			request,
			'places',
			[
				{
					id: 't1',
					type: 'openregister.trigger-manual',
					position: { x: 0, y: 0 },
				},
				{
					id: 's1',
					type: 'openregister.set-fields',
					config: { fields: { a: '1' } },
					position: { x: 260, y: 0 },
				},
				{
					id: 's2',
					type: 'openregister.set-fields',
					config: { fields: { b: '2' } },
					position: { x: 520, y: 0 },
				},
				{
					id: 's3',
					type: 'openregister.audit-trail',
					position: { x: 780, y: 0 },
				},
				{ id: 'e1', type: 'openregister.end', position: { x: 1040, y: 0 } },
			],
			[
				{ id: 'a', from: 't1', to: 's1', title: PLACES[0] },
				{ id: 'b', from: 's1', to: 's2', title: PLACES[1] },
				{ id: 'c', from: 's2', to: 's3', title: '' },
				{ id: 'd', from: 's3', to: 'e1', title: PLACES[2] },
			],
		)
		await openFlow(page, id, 5)
		await expect(page.locator('.vue-flow__edge')).toHaveCount(4)

		// The place names are on the lines, one chip each.
		for (const place of PLACES) {
			await expect(
				page.locator('.cn-flow-edge__label').filter({ hasText: place }),
			).toHaveCount(1)
		}
		await expect(page.locator('.vue-flow')).not.toContainText('No step type')

		// Four lines, three titles: the untitled one draws nothing, not an
		// empty chip.
		await expect(page.locator('.cn-flow-edge__label')).toHaveCount(3)
		for (const chip of await page.locator('.cn-flow-edge__label').all()) {
			expect((await chip.innerText()).trim()).not.toBe('')
		}
	})

	// @e2e flow-canvas::a-flow-with-no-trigger-says-so
	test('a flow without a trigger shows an error banner and still saves', async ({
		page,
		request,
	}) => {
		const id = await createFlow(
			request,
			'no-trigger',
			[
				{
					id: 's1',
					type: 'openregister.set-fields',
					config: { fields: { a: '1' } },
					position: { x: 0, y: 0 },
				},
				{ id: 'e1', type: 'openregister.end', position: { x: 260, y: 0 } },
			],
			[{ id: 'a', from: 's1', to: 'e1', title: 'Done' }],
		)
		await openFlow(page, id, 2)

		const banner = page.locator('.cn-flow-canvas-messages__text').filter({
			hasText: 'This flow has no trigger, so nothing will start it.',
		})
		await expect(banner).toBeVisible()
		// An ERROR, announced as one, not a warning.
		await expect(page.getByTestId('flow-messages-alert')).toContainText('Error')
		// It names the trigger only: the flow has its end.
		await expect(
			page
				.locator('.cn-flow-canvas-messages__text')
				.filter({ hasText: 'no end step' }),
		).toHaveCount(0)

		const save = page
			.locator('.cn-flow-detail__toolbar')
			.getByRole('button', { name: 'Save' })
		await expect(save).toBeEnabled()
		const saved = page.waitForResponse(
			(response) =>
				response.url().includes(`/flows/${id}`)
				&& ['PUT', 'PATCH', 'POST'].includes(response.request().method()),
		)
		await save.click()
		expect((await saved).ok(), 'the save was refused').toBe(true)
	})

	// @e2e flow-canvas::an-empty-flow-is-not-nagged
	test('an empty flow shows no missing-ends banner', async ({ page, request }) => {
		const empty = await createFlow(request, 'empty', [], [])
		// The control: the same page on a flow that IS missing both ends says
		// so, so the absence below is not a banner that never renders.
		const stepOnly = await createFlow(
			request,
			'step-only',
			[
				{
					id: 's1',
					type: 'openregister.set-fields',
					config: { fields: { a: '1' } },
				},
			],
			[],
		)

		await openFlow(page, stepOnly, 1)
		await expect(
			page.locator('.cn-flow-canvas-messages__text').filter({
				hasText:
					'This flow has no trigger and no end step, so it cannot start or finish.',
			}),
		).toBeVisible()

		await page.goto(`/apps/hermiq/flows/${empty}`, {
			waitUntil: 'domcontentloaded',
		})
		await expect(page.locator('.cn-flow-detail__toolbar')).toBeVisible({
			timeout: 60_000,
		})
		await dismissTour(page)
		await expect(page.getByRole('button', { name: 'Add a step' })).toBeVisible()
		await expect(page.locator('.cn-flow-node')).toHaveCount(0)
		await expect(
			page
				.locator('.cn-flow-canvas-messages__text')
				.filter({ hasText: /This flow has no (trigger|end step)/ }),
		).toHaveCount(0)
	})

	// @e2e flow-canvas::every-context-action-has-a-keyboard-route
	test('edit, copy and delete of a selected step are reachable from the keyboard', async ({
		page,
		request,
	}) => {
		const id = await createFlow(
			request,
			'keyboard-actions',
			[
				{
					id: 't1',
					type: 'openregister.trigger-manual',
					position: { x: 0, y: 0 },
				},
				{
					id: 's1',
					type: 'openregister.set-fields',
					config: { fields: { a: '1' } },
					position: { x: 260, y: 0 },
				},
				{ id: 'e1', type: 'openregister.end', position: { x: 520, y: 0 } },
			],
			[
				{ id: 'a', from: 't1', to: 's1', title: 'In' },
				{ id: 'b', from: 's1', to: 'e1', title: 'Out' },
			],
		)
		await openFlow(page, id, 3)

		// Shift+F10 on the focused step opens its menu with all three actions.
		await card(page, 's1').focus()
		await page.keyboard.press('Shift+F10')
		const menu = page.getByRole('menuitem')
		await expect(menu.filter({ hasText: 'Edit' })).toBeVisible()
		await expect(menu.filter({ hasText: 'Copy' })).toBeVisible()
		await expect(menu.filter({ hasText: 'Delete' })).toBeVisible()
		await page.keyboard.press('Escape')
		await expect(menu).toHaveCount(0)

		// Enter opens the step's editor.
		await card(page, 's1').focus()
		await page.keyboard.press('Enter')
		const editor = page.getByRole('dialog').filter({ hasText: 'Edit fields' })
		await expect(editor).toBeVisible()
		await page.keyboard.press('Escape')
		await expect(editor).toHaveCount(0)

		// Delete removes it, with the lines that touched it.
		await card(page, 's1').focus()
		await page.keyboard.press('Delete')
		await expect(page.locator('.cn-flow-node')).toHaveCount(2)
		await expect(card(page, 's1')).toHaveCount(0)
		await expect(page.locator('.vue-flow__edge')).toHaveCount(0)
	})

	// @e2e flow-canvas::an-unreachable-node-is-still-placed
	test('auto-sort places a step no line reaches where it can be seen', async ({
		page,
		request,
	}) => {
		const id = await createFlow(
			request,
			'unreachable',
			[
				{
					id: 't1',
					type: 'openregister.trigger-manual',
					position: { x: 0, y: 0 },
				},
				{
					id: 's1',
					type: 'openregister.set-fields',
					config: { fields: { a: '1' } },
					position: { x: 260, y: 0 },
				},
				{ id: 'e1', type: 'openregister.end', position: { x: 520, y: 0 } },
				// Nothing reaches it, and it starts out hidden under the trigger.
				{
					id: 'u1',
					type: 'openregister.audit-trail',
					position: { x: 0, y: 0 },
				},
			],
			[
				{ id: 'a', from: 't1', to: 's1', title: 'In' },
				{ id: 'b', from: 's1', to: 'e1', title: 'Out' },
			],
		)
		await openFlow(page, id, 4)

		await page
			.getByRole('button', { name: 'Arrange steps automatically' })
			.click()
		// The canvas's own control: the toolbar's second row is now under the
		// "unsaved changes" notice.
		await page
			.locator(
				'.cn-graph-canvas__control[aria-label="Fit the whole flow in view"]',
			)
			.click()

		const pane = (await page.locator('.vue-flow').boundingBox())!
		const boxes: Record<
			string,
			{ x: number; y: number; width: number; height: number }
		> = {}
		await expect
			.poll(async () => {
				for (const node of ['t1', 's1', 'e1', 'u1']) {
					boxes[node] = (await card(page, node).boundingBox())!
				}
				return boxes.u1.x !== boxes.t1.x || boxes.u1.y !== boxes.t1.y
			})
			.toBe(true)

		// Still on the canvas, inside the visible pane.
		await expect(card(page, 'u1')).toBeVisible()
		const u1 = boxes.u1
		expect(u1.x).toBeGreaterThanOrEqual(pane.x)
		expect(u1.y).toBeGreaterThanOrEqual(pane.y)
		expect(u1.x + u1.width).toBeLessThanOrEqual(pane.x + pane.width)
		expect(u1.y + u1.height).toBeLessThanOrEqual(pane.y + pane.height)

		// And not stacked on any other step.
		for (const other of ['t1', 's1', 'e1']) {
			const box = boxes[other]
			const overlaps =
				u1.x < box.x + box.width
				&& box.x < u1.x + u1.width
				&& u1.y < box.y + box.height
				&& box.y < u1.y + u1.height
			expect(overlaps, `u1 lies on top of ${other}`).toBe(false)
		}
	})

	// @e2e flow-canvas::the-keyboard-moves-a-label
	// @e2e flow-canvas::a-label-keeps-its-place-on-the-line-not-on-the-screen
	test('the arrow keys slide a label along its line, and the place survives zoom and auto-sort', async ({
		page,
		request,
	}) => {
		const id = await createFlow(
			request,
			'label-place',
			[
				{
					id: 't1',
					type: 'openregister.trigger-manual',
					position: { x: 0, y: 0 },
				},
				// Far apart, so auto-sort changes the length of the line.
				{ id: 'e1', type: 'openregister.end', position: { x: 900, y: 0 } },
			],
			[{ id: 'a', from: 't1', to: 'e1', title: 'Hand over' }],
		)
		await openFlow(page, id, 2)

		const label = page
			.locator('.cn-flow-edge__label')
			.filter({ hasText: 'Hand over' })
		const before = await label.boundingBox()
		const startFraction = await labelFraction(page, label, 't1', 'e1')

		// No pointer: focus and arrow keys only.
		await label.focus()
		for (let press = 0; press < 4; press++) {
			await page.keyboard.press('ArrowLeft')
		}
		const moved = await label.boundingBox()
		expect(moved!.x, 'ArrowLeft did not move the label').toBeLessThan(
			before!.x - 5,
		)
		// Along its own (horizontal) line, not off it.
		expect(Math.abs(moved!.y - before!.y)).toBeLessThan(2)
		const fraction = await labelFraction(page, label, 't1', 'e1')
		expect(fraction).toBeLessThan(startFraction - 0.1)
		// Clamped away from the source: never on top of the card.
		expect(fraction).toBeGreaterThan(0)

		// ArrowRight brings it back the other way.
		await page.keyboard.press('ArrowRight')
		expect((await label.boundingBox())!.x).toBeGreaterThan(moved!.x)
		const kept = await labelFraction(page, label, 't1', 'e1')

		// Zoom: the label stays the same share of the way along.
		// The canvas's own zoom control: once the flow is dirty, the
		// "unsaved changes" notice sits over the toolbar's second row.
		const zoomIn = page.locator(
			'.cn-graph-canvas__control[aria-label="Zoom in"]',
		)
		await zoomIn.click()
		await zoomIn.click()
		await expect
			.poll(() => labelFraction(page, label, 't1', 'e1'))
			.toBeCloseTo(kept, 1)

		// Auto-sort shortens the line; the fraction still holds.
		const gapBefore =
			(await card(page, 'e1').boundingBox())!.x
			- (await card(page, 't1').boundingBox())!.x
		// From the keyboard, for the same reason as above.
		await page
			.getByRole('button', { name: 'Arrange steps automatically' })
			.focus()
		await page.keyboard.press('Enter')
		await expect
			.poll(
				async () =>
					(await card(page, 'e1').boundingBox())!.x
					- (await card(page, 't1').boundingBox())!.x,
			)
			.not.toBeCloseTo(gapBefore, 0)
		await expect
			.poll(() => labelFraction(page, label, 't1', 'e1'))
			.toBeCloseTo(kept, 1)
	})
})

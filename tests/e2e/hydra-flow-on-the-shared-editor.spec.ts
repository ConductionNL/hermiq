/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A hydra flow on hermiq's flow surface: it renders on the shared editor and
 * comes back from Save unchanged.
 *
 * hermiq's own builder is gone; `/flows/:id` is nextcloud-vue's `flow` page
 * type. The flows that run on a schedule (dispatch, sequencer, reaper) are the
 * reason the switch was gated, so this pins the one that carries the most:
 * the bundled sequencer, with routes that name their branch (`output`), titled
 * edges and terminal steps in one document.
 *
 * Authored through the API from the bundled file, so the test does not depend
 * on the seed's organisation scope, and deleted afterwards.
 *
 *     NEXTCLOUD_URL=http://localhost:8080 NC_USER=admin NC_PASS=admin \
 *       npx playwright test tests/e2e/hydra-flow-on-the-shared-editor.spec.ts
 *
 * @spec openspec/specs/flow-canvas/spec.md
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

import { expect, test } from '@playwright/test'

import { BASE_URL } from './base-url.ts'

const NC_USER = process.env.NC_USER || 'admin'
const NC_PASS = process.env.NC_PASS || 'admin'
const STAMP = `e2e${Date.now().toString(36)}`

type FlowNode = { id: string; type?: string; config?: Record<string, unknown> }
type FlowEdge = { id?: string; from: unknown; to: unknown; title?: string; output?: string }
type FlowDoc = { name: string; description?: string; nodes: FlowNode[]; edges: FlowEdge[] }

const here = dirname(fileURLToPath(import.meta.url))
const bundled = JSON.parse(
	readFileSync(resolve(here, '../../lib/Settings/flows/hydra-sequencer.flow.json'), 'utf8'),
) as FlowDoc

let flowId: string | undefined

/**
 * Authenticated JSON call against the instance.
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
			Authorization: 'Basic ' + Buffer.from(`${NC_USER}:${NC_PASS}`).toString('base64'),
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
 * The parts of a flow that make it run: every node's type and config, every
 * edge's ends, branch and title. Sorted, so order alone is not a difference.
 *
 * @param flow A stored or bundled flow.
 *
 * @return A comparable picture of the graph.
 */
function graphOf(flow: { nodes?: FlowNode[]; edges?: FlowEdge[] }): { nodes: string[]; edges: string[] } {
	const list = (v: unknown): string[] => (Array.isArray(v) ? v.map(String) : [String(v)])
	return {
		nodes: (flow.nodes ?? [])
			.map((n) => JSON.stringify([n.id, n.type ?? null, n.config ?? {}]))
			.sort(),
		edges: (flow.edges ?? [])
			.map((e) => JSON.stringify([list(e.from), list(e.to), e.output ?? null, e.title ?? null]))
			.sort(),
	}
}

/**
 * Close the first-run dialogs that can mount after first paint.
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
		await modal.first().getByRole('button', { name: 'Close' }).click({ timeout: 2_000 }).catch(() => {})
		await page.keyboard.press('Escape').catch(() => {})
		await page.waitForTimeout(600)
	}
}

test.describe('hermiq: a hydra flow on the shared flow editor', () => {
	test.describe.configure({ mode: 'serial' })

	test.beforeEach(async ({ page }) => {
		// The support dialog records its dismissal in localStorage; a fresh
		// context sees it every run, centred over the canvas.
		await page.addInitScript(() => {
			const read = Storage.prototype.getItem
			Storage.prototype.getItem = function (key: string) {
				if (typeof key === 'string' && key.startsWith('cn-support-dialog-shown')) {
					return '1'
				}
				return read.call(this, key)
			}
		})
	})

	test.beforeAll(async ({ playwright }) => {
		const request = await playwright.request.newContext({ baseURL: BASE_URL })
		const created = await api(request, 'POST', '/apps/openregister/api/flows', {
			name: `${bundled.name} ${STAMP}`,
			description: bundled.description,
			app: 'hermiq',
			trigger: 'manual',
			enabled: false,
			nodes: bundled.nodes,
			edges: bundled.edges,
		})
		flowId = (created?.uuid ?? created?.id) as string | undefined
		expect(flowId, `the bundled sequencer was not accepted: ${JSON.stringify(created).slice(0, 300)}`).toBeTruthy()
		await request.dispose()
	})

	test.afterAll(async ({ playwright }) => {
		if (!flowId) {
			return
		}
		const request = await playwright.request.newContext({ baseURL: BASE_URL })
		await api(request, 'DELETE', `/apps/openregister/api/flows/${flowId}`)
		await request.dispose()
	})

	test('the stored flow is the bundled graph', async ({ request }) => {
		const stored = await api(request, 'GET', `/apps/openregister/api/flows/${flowId}`)
		expect(graphOf(stored as FlowDoc)).toEqual(graphOf(bundled))
	})

	test('it renders on the shared editor with its steps and edge titles', async ({ page }) => {
		await page.goto(`/apps/hermiq/flows/${flowId}`, { waitUntil: 'domcontentloaded' })
		await dismissOnboarding(page)

		const toolbar = page.locator('.cn-flow-detail__toolbar')
		await expect(toolbar, 'the shared editor toolbar is missing').toBeVisible({ timeout: 30_000 })

		// Every step is drawn: a route with named branches, the terminal steps.
		await expect(page.locator('.cn-flow-node')).toHaveCount(bundled.nodes.length, { timeout: 30_000 })

		// Edge titles are drawn as label chips. A few with distinct words.
		for (const title of ['scoped', 'listed', 'idle']) {
			await expect(
				page.getByText(title, { exact: true }).first(),
				`edge title "${title}" is not drawn`,
			).toBeVisible()
		}
	})

	test('Save on the shared editor leaves the graph unchanged', async ({ page, request }) => {
		const before = graphOf((await api(request, 'GET', `/apps/openregister/api/flows/${flowId}`)) as FlowDoc)

		await page.goto(`/apps/hermiq/flows/${flowId}`, { waitUntil: 'domcontentloaded' })
		await dismissOnboarding(page)
		const save = page.locator('.cn-flow-detail__toolbar').getByRole('button', { name: 'Save' })
		await expect(save).toBeEnabled({ timeout: 30_000 })

		const saved = page.waitForResponse(
			(r) => r.url().includes(`/api/flows/${flowId}`) && ['PUT', 'PATCH', 'POST'].includes(r.request().method()),
			{ timeout: 30_000 },
		)
		await save.click()
		const response = await saved
		expect(response.ok(), `save answered ${response.status()}`).toBeTruthy()

		const after = graphOf((await api(request, 'GET', `/apps/openregister/api/flows/${flowId}`)) as FlowDoc)
		expect(after.nodes, 'a save changed a step').toEqual(before.nodes)
		expect(after.edges, 'a save changed an edge, its branch or its title').toEqual(before.edges)
	})
})

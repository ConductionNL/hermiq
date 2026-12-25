/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * manifest-driven-pages, agent detail page:
 *  - visiting /agents/:id renders the manifest's widget grid, each widget in
 *    its declared gridWidth x gridHeight cell;
 *  - a scalar field of the Configuration data widget is edited in place and
 *    the change is persisted on the agent.
 *
 * The agent is seeded through the API under TEST_PREFIX and removed afterwards.
 */

import type { SeededObject } from './_fixtures.ts'

import { expect, test } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import {
	appRoot,
	deleteObject,
	dismissTour,
	harvestToken,
	jsonHeaders,
	OR_API,
	seedAgent,
	TEST_PREFIX,
} from './_fixtures.ts'

interface LayoutItem {
	id: string
	gridWidth: number
	gridHeight: number
}

/** The detail page's declared layout, read from the app manifest. */
const manifest = JSON.parse(
	readFileSync(join(__dirname, '..', '..', '..', 'src', 'manifest.json'), 'utf8'),
)
const LAYOUT: LayoutItem[] = manifest.pages.find(
	(p: { route?: string }) => p.route === '/agents/:id',
).config.layout

/** Pixel height of one grid row (nextcloud-vue's detail grid cell height). */
const ROW_PX = 80

let token = ''
let agent: SeededObject

test.describe('the agent detail page', () => {
	test.describe.configure({ mode: 'serial' })

	test.beforeAll(async ({ browser }) => {
		const page = await browser.newPage()
		token = await harvestToken(page)
		// A single-writer database (sqlite) can answer 503 "busy" to the first write; retry the seed.
		await expect(async () => {
			agent = await seedAgent(page.request, token, {
				name: `${TEST_PREFIX}-grid-edit`,
				description: 'before inline edit',
			})
		}).toPass({ timeout: 30_000 })
		await page.close()
	})

	test.afterAll(async ({ browser }) => {
		const page = await browser.newPage()
		if (agent?.id) {
			await deleteObject(page.request, token, 'agent', agent.id)
		}
		await page.close()
	})

	// @e2e manifest-driven-pages::visiting-an-agents-detail-route-renders-the-grid
	test('every widget of the manifest layout fills exactly its declared grid cell', async ({
		page,
	}) => {
		await page.setViewportSize({ width: 1920, height: 1080 })
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${agent.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)
		await expect(page.locator('.cn-detail-page')).toBeVisible({
			timeout: 30_000,
		})
		await expect(page.locator('.grid-stack-item')).toHaveCount(LAYOUT.length, {
			timeout: 30_000,
		})

		const cells = await page.locator('.grid-stack-item').evaluateAll((els) =>
			els.map((el) => {
				const box = el.getBoundingClientRect()
				return {
					id: el.getAttribute('gs-id'),
					width: box.width,
					height: box.height,
				}
			}),
		)
		const gridWidth = Math.max(...cells.map((c) => c.width))
		expect(gridWidth).toBeGreaterThan(0)

		for (const item of LAYOUT) {
			const cell = cells.find((c) => c.id === item.id)
			expect(cell, `layout widget ${item.id} is rendered`).toBeTruthy()
			// Height is exactly gridHeight rows; width is gridWidth of 12 columns (the widest cell is 12 wide).
			expect(Math.round(cell!.height), `widget ${item.id} height`).toBe(
				item.gridHeight * ROW_PX,
			)
			expect(
				Math.abs(cell!.width - (gridWidth * item.gridWidth) / 12),
				`widget ${item.id} width`,
			).toBeLessThan(2)
		}
	})

	// @e2e manifest-driven-pages::editing-a-scalar-field-in-place
	// @e2e agent-management-ui::edit-a-config-field-inline-from-the-detail-view
	test('a scalar field edited in place is saved on the agent and tools is not in that widget', async ({
		page,
	}) => {
		const root = await appRoot(page)
		await page.goto(`${root}/agents/${agent.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await dismissTour(page)

		const core = page.locator('.cn-widget-wrapper', {
			has: page.getByRole('heading', { name: 'Configuration' }),
		})
		await expect(core).toBeVisible({ timeout: 30_000 })
		await expect(
			core.locator('.cn-object-data-widget__label', { hasText: /^Tools$/i }),
		).toHaveCount(0)

		const cell = core.locator('.cn-object-data-widget__cell', {
			has: page.locator('.cn-object-data-widget__label', {
				hasText: /^Description$/,
			}),
		})
		await cell.locator('.cn-object-data-widget__value--editable').click()
		const input = cell.locator('textarea, input').first()
		await expect(input).toBeVisible({ timeout: 10_000 })
		await input.fill('edited in place')
		await cell.getByRole('button', { name: 'Save' }).click()

		await expect
			.poll(
				async () => {
					const res = await page.request.get(
						`${OR_API}/objects/hermiq/agent/${agent.id}`,
						{ headers: jsonHeaders(token) },
					)
					const body = await res.json()
					return body.description ?? body.object?.description
				},
				{ timeout: 20_000 },
			)
			.toBe('edited in place')
		await expect(cell.locator('.cn-object-data-widget__value')).toContainText(
			'edited in place',
		)
	})
})

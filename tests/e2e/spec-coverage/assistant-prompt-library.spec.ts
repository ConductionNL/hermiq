/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The prompt library and the retention report on the admin page, driven in the
 * browser (ai-feature-admin-surface, run-audit-log).
 *
 * The prompts are seeded through the app's own save route (the same call the
 * library's toggle makes), under the e2espec- family prefix so the afterAll
 * sweep removes them; every assertion is then made on the rendered admin page.
 * The test that disables every prompt restores, per prompt, the ones that were
 * enabled before it ran, so the shipped library is left as it was found.
 */

import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import {
	dismissTour,
	harvestToken,
	jsonHeaders,
	OR_API,
	TEST_PREFIX,
} from './_fixtures.ts'

const PAGE = '/index.php/settings/admin/hermiq'
const PROMPTS = '/index.php/apps/hermiq/api/assistant-prompts'

interface Prompt {
	id: string
	label: string
	enabled?: boolean
	order?: number
}

/**
 * Save one prompt through the app's route, returning what was stored.
 *
 * @param page    An authenticated page.
 * @param token   The CSRF request-token.
 * @param id      The prompt id, or '' to create one.
 * @param payload The fields to write.
 * @return The stored prompt.
 */
async function savePrompt(
	page: Page,
	token: string,
	id: string,
	payload: Record<string, unknown>,
): Promise<Prompt> {
	const url = id === '' ? PROMPTS : `${PROMPTS}/${id}`
	const res =
		id === ''
			? await page.request.post(url, {
					headers: jsonHeaders(token),
					data: payload,
				})
			: await page.request.put(url, {
					headers: jsonHeaders(token),
					data: payload,
				})
	expect(res.status(), `saving a prompt answered ${res.status()}`).toBe(200)
	return (await res.json()) as Prompt
}

/**
 * Read the whole library through the app's route.
 *
 * @param page  An authenticated page.
 * @param token The CSRF request-token.
 * @return Every prompt, in the order the server returns them.
 */
async function listPrompts(page: Page, token: string): Promise<Prompt[]> {
	const res = await page.request.get(PROMPTS, { headers: jsonHeaders(token) })
	expect(res.status()).toBe(200)
	return ((await res.json()).results ?? []) as Prompt[]
}

/**
 * Open the admin page on the Assistants tab and wait for the library.
 *
 * @param page The page.
 */
async function openLibrary(page: Page): Promise<void> {
	await page.goto(`${PAGE}#assistants`, { waitUntil: 'domcontentloaded' })
	await dismissTour(page)
	await expect(page.locator('.prompt-library__list').first()).toBeVisible({
		timeout: 30_000,
	})
}

/**
 * The labels on screen, in the order they are drawn.
 *
 * @param page The page.
 * @return The trimmed labels.
 */
async function labelsOnScreen(page: Page): Promise<string[]> {
	return (await page.locator('.prompt-library__label').allInnerTexts()).map((l) =>
		l.trim(),
	)
}

test.describe('the prompt library on the admin page', () => {
	test.describe.configure({ mode: 'serial' })

	const created: string[] = []

	test.afterAll(async ({ browser }) => {
		const context = await browser.newContext()
		const page = await context.newPage()
		const token = await harvestToken(page)
		for (const id of created) {
			await page.request
				.delete(`${OR_API}/objects/hermiq/agentassistantprompt/${id}`, {
					headers: jsonHeaders(token),
				})
				.catch(() => null)
		}
		await context.close()
	})

	// @e2e ai-feature-admin-surface::order-is-the-administrators
	test('the prompts appear in the administrator order, unsorted, and a reorder shows', async ({
		page,
	}) => {
		const token = await harvestToken(page)
		// Labels whose alphabetical order is the reverse of the administrator's.
		const zulu = `${TEST_PREFIX} Zulu`
		const mike = `${TEST_PREFIX} Mike`
		const alfa = `${TEST_PREFIX} Alfa`
		for (const [label, order] of [
			[zulu, 90001],
			[mike, 90002],
			[alfa, 90003],
		] as const) {
			const stored = await savePrompt(page, token, '', {
				label,
				prompt: `Say ${label}.`,
				order,
				enabled: true,
			})
			created.push(stored.id)
		}

		await openLibrary(page)
		const ours = (await labelsOnScreen(page)).filter((l) =>
			l.startsWith(TEST_PREFIX),
		)
		expect(ours).toEqual([zulu, mike, alfa])

		// The administrator moves Alfa to the front of the three; the page follows.
		await savePrompt(page, token, created[2], { order: 90000 })
		await page.reload({ waitUntil: 'domcontentloaded' })
		await dismissTour(page)
		await expect(page.locator('.prompt-library__list').first()).toBeVisible({
			timeout: 30_000,
		})
		const reordered = (await labelsOnScreen(page)).filter((l) =>
			l.startsWith(TEST_PREFIX),
		)
		expect(reordered).toEqual([alfa, zulu, mike])
	})

	// @e2e ai-feature-admin-surface::coming-back-is-deliberate
	test('after disabling every prompt, coming back is one prompt at a time', async ({
		page,
	}) => {
		const token = await harvestToken(page)
		if (created.length === 0) {
			const stored = await savePrompt(page, token, '', {
				label: `${TEST_PREFIX} Solo`,
				prompt: 'Say solo.',
				order: 90010,
				enabled: true,
			})
			created.push(stored.id)
		}
		const enabledBefore = (await listPrompts(page, token))
			.filter((p) => p.enabled !== false)
			.map((p) => p.id)

		try {
			await openLibrary(page)
			await page.getByRole('button', { name: 'Disable every prompt' }).click()

			// Every row is now switched off and offers its own Enable.
			const items = page.locator('.prompt-library__item')
			const count = await items.count()
			expect(count).toBeGreaterThan(0)
			await expect(
				page.locator('.prompt-library__item--disabled'),
			).toHaveCount(count)
			await expect(
				items.getByRole('button', { name: 'Enable', exact: true }),
			).toHaveCount(count)

			// There is no act that switches everything back on.
			await expect(
				page.getByRole('button', { name: /enable (every|all)/i }),
			).toHaveCount(0)

			// Re-enabling one prompt brings back that one only.
			const first = page
				.locator('.prompt-library__item', {
					hasText:
						(await labelsOnScreen(page)).find((l) =>
							l.startsWith(TEST_PREFIX),
						) ?? '',
				})
				.first()
			await first.getByRole('button', { name: 'Enable', exact: true }).click()
			await expect(first).not.toHaveClass(/prompt-library__item--disabled/)
			await expect(
				first.getByRole('button', { name: 'Disable', exact: true }),
			).toBeVisible()
			await expect(
				page.locator('.prompt-library__item--disabled'),
			).toHaveCount(count - 1)
		} finally {
			for (const id of enabledBefore) {
				await savePrompt(page, token, id, { enabled: true })
			}
		}
	})
})

test.describe('the retention report on the admin page', () => {
	// @e2e run-audit-log::a-job-that-has-never-run-is-visible-as-such
	test('an instance where retention never ran says so, not a run of zero', async ({
		page,
	}) => {
		const token = await harvestToken(page)
		const read = await page.request.get(
			'/index.php/apps/hermiq/api/settings/run-retention',
			{
				headers: jsonHeaders(token),
			},
		)
		expect(read.status()).toBe(200)
		const lastCleanup = (await read.json()).lastCleanup ?? {}
		test.skip(lastCleanup.ran === true, 'retention already ran on this instance')

		await page.goto(`${PAGE}#runs`, { waitUntil: 'domcontentloaded' })
		await dismissTour(page)
		const report = page.locator('.run-retention__report').first()
		await expect(report).toBeVisible({ timeout: 30_000 })
		await expect(report).toContainText(
			'Retention has not run yet on this instance',
		)
		await expect(report).not.toContainText('removed')
	})
})

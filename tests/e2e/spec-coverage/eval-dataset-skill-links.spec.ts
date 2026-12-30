/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * How an eval dataset links skills (agent-evals): the link is a plain object
 * write.
 *
 * @spec openspec/specs/agent-evals/spec.md
 *
 * The skill and dataset are created through OpenRegister with a
 * TEST_PREFIX name and deleted in afterAll.
 */

import { expect, test } from '@playwright/test'
import {
	deleteObject,
	harvestToken,
	jsonHeaders,
	OR_API,
	seedObject,
	TEST_PREFIX,
} from './_fixtures.ts'

test.describe('agent-evals: skills linked to a dataset', () => {
	test.describe.configure({ mode: 'serial' })

	let token = ''
	const seeded: Array<{ schema: string; id: string }> = []

	test.afterAll(async ({ playwright }) => {
		const request = await playwright.request.newContext({
			baseURL: process.env.NEXTCLOUD_URL || 'http://localhost:8080',
			storageState: './tests/e2e/.auth/admin.json',
		})
		for (const { schema, id } of seeded.reverse()) {
			await deleteObject(request, token, schema, id)
		}
		await request.dispose()
	})

	// @e2e agent-evals::linking-a-skill-is-a-plain-object-write
	test('setting skillRefs on a dataset persists it, and clearing it empties it', async ({
		page,
	}) => {
		token = await harvestToken(page)
		const skill = await seedObject(page.request, token, 'agentskill', {
			name: `${TEST_PREFIX}-linked-skill`,
		})
		seeded.push({ schema: 'agentskill', id: skill.id })
		const dataset = await seedObject(page.request, token, 'evaldataset', {
			name: `${TEST_PREFIX}-linked`,
			cases: [],
		})
		seeded.push({ schema: 'evaldataset', id: dataset.id })

		const url = `${OR_API}/objects/hermiq/evaldataset/${dataset.id}`
		const stored = async (): Promise<unknown> => {
			const response = await page.request.get(url, {
				headers: jsonHeaders(token),
			})
			expect(response.ok()).toBe(true)

			// OpenRegister leaves an empty list out of the stored object.
			return (
				((await response.json()) as { skillRefs?: unknown }).skillRefs ?? []
			)
		}

		const link = await page.request.put(url, {
			headers: jsonHeaders(token),
			data: {
				name: `${TEST_PREFIX}-linked`,
				cases: [],
				skillRefs: [skill.id],
			},
		})
		expect(link.ok(), 'linking the skill must be accepted').toBe(true)
		expect(await stored()).toEqual([skill.id])

		const unlink = await page.request.put(url, {
			headers: jsonHeaders(token),
			data: { name: `${TEST_PREFIX}-linked`, cases: [], skillRefs: [] },
		})
		expect(unlink.ok(), 'unlinking the skill must be accepted').toBe(true)
		expect(await stored()).toEqual([])
	})
})

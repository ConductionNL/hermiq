/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Publishing a skill to a hub stays behind the server-side authorization gate.
 *
 * @spec openspec/specs/skills-marketplace/spec.md
 *
 * A person without the `skill.publish-hub` action asks the publish route to send
 * a skill to a hub. The route refuses with 403. The second
 * account is created for the test and removed in afterAll.
 */

import { expect, test } from '@playwright/test'
import {
	createSecondUser,
	deleteObject,
	deleteSecondUser,
	harvestToken,
	seedObject,
	TEST_PREFIX,
} from './_fixtures.ts'

const SKILLS = '/index.php/apps/hermiq/api/skills'

test.describe('skills-marketplace: publishing a skill to a hub', () => {
	test.describe.configure({ mode: 'serial' })

	let token = ''
	let memberUid = ''
	let skillId = ''

	test.afterAll(async ({ playwright }) => {
		if (memberUid === '' && skillId === '') {
			return
		}
		const request = await playwright.request.newContext({
			baseURL: process.env.NEXTCLOUD_URL || 'http://localhost:8080',
			storageState: './tests/e2e/.auth/admin.json',
		})
		if (skillId !== '') {
			await deleteObject(request, token, 'agentskill', skillId)
		}
		if (memberUid !== '') {
			await deleteSecondUser(request, token, memberUid)
		}
		await request.dispose()
	})

	// @e2e skills-marketplace::a-non-admin-tenant-member-attempts-to-publish-a-skill
	test('a caller without the publish action is refused by the publish route', async ({
		page,
		playwright,
	}) => {
		token = await harvestToken(page)
		const skill = await seedObject(page.request, token, 'agentskill', {
			name: `${TEST_PREFIX}-skill`,
		})
		skillId = skill.id
		const member = await createSecondUser(page.request, token, 'publisher')
		memberUid = member.uid

		const own = await playwright.request.newContext({
			storageState: { cookies: [], origins: [] },
			baseURL: process.env.NEXTCLOUD_URL || 'http://localhost:8080',
			extraHTTPHeaders: {
				'OCS-APIRequest': 'true',
				Accept: 'application/json',
				Authorization:
					'Basic '
					+ Buffer.from(`${member.uid}:${member.password}`).toString(
						'base64',
					),
			},
		})
		try {
			const refused = await own.post(`${SKILLS}/${skillId}/publish`, {
				data: {},
			})
			expect(refused.status()).toBe(403)

			// Naming a hub does not get past the gate either.
			const forced = await own.post(`${SKILLS}/${skillId}/publish`, {
				data: { hubId: 'default' },
			})
			expect(forced.status()).toBe(403)
		} finally {
			await own.dispose()
		}
	})
})

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Approving a quarantined agent template stays behind the server-side
 * authorization gate.
 *
 * @spec openspec/specs/manifest-driven-pages/spec.md
 *
 * A person without the `agenttemplate.approve-quarantined` action asks the
 * approve route to release a template. The route refuses with 403. The second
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

const APPROVE = '/index.php/apps/hermiq/api/agent-templates'

test.describe('manifest-driven-pages: approving a quarantined template', () => {
	test.describe.configure({ mode: 'serial' })

	let token = ''
	let memberUid = ''
	let templateId = ''

	test.afterAll(async ({ playwright }) => {
		if (memberUid === '' && templateId === '') {
			return
		}
		const request = await playwright.request.newContext({
			baseURL: process.env.NEXTCLOUD_URL || 'http://localhost:8080',
			storageState: './tests/e2e/.auth/admin.json',
		})
		if (templateId !== '') {
			await deleteObject(request, token, 'agentTemplate', templateId)
		}
		if (memberUid !== '') {
			await deleteSecondUser(request, token, memberUid)
		}
		await request.dispose()
	})

	// @e2e manifest-driven-pages::approving-a-quarantined-template-still-enforces-the-server-side-authorization-gate
	test('a caller without the approve action is refused by the approve route', async ({
		page,
		playwright,
	}) => {
		token = await harvestToken(page)
		const template = await seedObject(page.request, token, 'agentTemplate', {
			name: `${TEST_PREFIX}-quarantined-template`,
		})
		templateId = template.id
		const member = await createSecondUser(page.request, token, 'approver')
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
			const refused = await own.post(`${APPROVE}/${templateId}/approve`, {
				data: {},
			})
			expect(refused.status()).toBe(403)

			// Forcing past a dangerous scan verdict is gated the same way.
			const forced = await own.post(`${APPROVE}/${templateId}/approve`, {
				data: { force: true },
			})
			expect(forced.status()).toBe(403)
		} finally {
			await own.dispose()
		}
	})
})

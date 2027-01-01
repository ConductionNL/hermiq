/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * Where the guardrail policy is administered: a page of the nav's settings
 * section, never on Tenant ops, so the policy exists in exactly one place.
 *
 * @spec openspec/specs/inapp-settings-section/spec.md#scenario-guardrail-policy-is-administered-from-settings-not-tenant-ops
 */

import * as fs from 'fs'
import * as path from 'path'
import { describe, expect, it, vi } from 'vitest'

vi.mock('@conduction/nextcloud-vue', async () => ({
	CnDataTable: { name: 'CnDataTable', render: () => null },
	CnDialog: (await import('./stubs/nextcloud-vue.js')).CnDialog,
}))

const { default: manifest } = await import('../../src/manifest.json')
const { default: TenantOps } = await import('../../src/views/TenantOps.vue')

const menuEntry = (id) => manifest.menu.find((entry) => entry.id === id)
const page = (id) => manifest.pages.find((p) => p.id === id)

describe('the guardrail policy placement', () => {
	it('is a menu entry of the settings section, reaching its own page', () => {
		const entry = menuEntry('GuardrailPolicy')
		expect(entry.section).toBe('settings')
		expect(page(entry.route)).toMatchObject({
			type: 'custom',
			component: 'GuardrailPolicySettings',
		})
	})

	it('is registered as a page component the manifest can render', () => {
		const registry = fs.readFileSync(
			path.resolve(__dirname, '../../src/customComponents.js'),
			'utf8',
		)
		expect(registry).toMatch(/^\tGuardrailPolicySettings,$/m)
	})

	it('is not on Tenant ops, which registers no guardrail policy component', () => {
		const registered = Object.keys(TenantOps.components ?? {})
		expect(registered.filter((name) => /guardrailpolicy/i.test(name))).toEqual(
			[],
		)
	})
})

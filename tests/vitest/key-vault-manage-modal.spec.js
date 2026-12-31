// @vitest-environment jsdom
/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The key vault's manage dialog opens the shared credential manager for the
 * organisation, for Hermiq: the organisation credential surface of
 * agent-credentials.
 *
 * @spec openspec/specs/agent-credentials/spec.md#requirement-personal-and-organisation-credential-management-surfaces
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

vi.mock('@conduction/nextcloud-vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		CnDialog: defineComponent({
			name: 'CnDialog',
			props: {
				open: { type: Boolean, default: false },
				name: { type: String, default: '' },
			},
			emits: ['closing'],
			setup(props, { slots }) {
				return () =>
					props.open
						? h('div', { class: 'dialog-stub' }, slots.default?.())
						: null
			},
		}),
		CnCredentials: defineComponent({
			name: 'CnCredentials',
			props: ['scope', 'appId', 'appName', 'appCredentials'],
			setup() {
				return () => h('div', { class: 'credentials-stub' })
			},
		}),
	}
})

const { default: KeyVaultManageModal } =
	await import('../../src/modals/KeyVaultManageModal.vue')

const t = (app, text) => text

describe('KeyVaultManageModal', () => {
	it('opens the credential manager for the organisation, for Hermiq, with its declared providers', () => {
		const declared = [{ provider: 'openai', reason: 'Answers in chat' }]
		const w = mount(KeyVaultManageModal, {
			props: { show: true, appCredentials: declared },
			global: { mocks: { t } },
		})

		const manager = w.findComponent({ name: 'CnCredentials' })
		expect(manager.exists()).toBe(true)
		expect(manager.props('scope')).toBe('organisation')
		expect(manager.props('appId')).toBe('hermiq')
		expect(manager.props('appName')).toBe('Hermiq')
		expect(manager.props('appCredentials')).toEqual(declared)
	})

	it('shows nothing while closed, and says close when the dialog closes', async () => {
		const closed = mount(KeyVaultManageModal, { global: { mocks: { t } } })
		expect(closed.findComponent({ name: 'CnCredentials' }).exists()).toBe(false)

		const open = mount(KeyVaultManageModal, {
			props: { show: true },
			global: { mocks: { t } },
		})
		await open.findComponent({ name: 'CnDialog' }).vm.$emit('closing')
		expect(open.emitted('close')).toHaveLength(1)
	})
})

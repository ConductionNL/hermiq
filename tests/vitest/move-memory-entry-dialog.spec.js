/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * memory-project-scopes: the dialog that asks which project a shared fact moves
 * to. It lists the agent's projects by name, cannot confirm without a choice or
 * while the request runs, and reports the chosen project key or a close.
 *
 * @spec openspec/specs/agent-memory/spec.md#requirement-an-owner-sees-and-moves-entries-between-layers-req-pmem-004
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import MoveMemoryEntryDialog from '../../src/dialogs/MoveMemoryEntryDialog.vue'

const PROJECTS = [
	{ projectKey: 'wonen', projectName: 'Wonen' },
	{ projectKey: 'zorg' },
]

/**
 * Mount the dialog.
 *
 * @param {object} props The props besides the text.
 * @return {object} The wrapper.
 */
function dialog(props = {}) {
	return mount(MoveMemoryEntryDialog, {
		props: { text: 'Prefers email.', projects: PROJECTS, ...props },
		global: { mocks: { t: (app, text) => text } },
	})
}

/**
 * The two stand-in buttons: Cancel and Move.
 *
 * @param {object} wrapper The wrapper.
 * @return {{cancel: object, move: object}} The buttons.
 */
function buttons(wrapper) {
	const [cancel, move] = wrapper.findAllComponents({ name: 'NcButton' })
	return { cancel, move }
}

describe('MoveMemoryEntryDialog', () => {
	it('shows the fact that moves', () => {
		expect(dialog().text()).toContain('Prefers email.')
	})

	it('offers each project by name, or by key when it has no name', () => {
		expect(dialog().vm.options).toEqual([
			{ label: 'Wonen', value: 'wonen' },
			{ label: 'zorg', value: 'zorg' },
		])
	})

	it('offers nothing when the agent has no projects', () => {
		expect(dialog({ projects: [] }).vm.options).toEqual([])
	})

	it('cannot confirm before a project is chosen', () => {
		const { move } = buttons(dialog())

		expect(move.attributes('data-disabled')).toBe('true')
	})

	it('cannot confirm or cancel while the request runs', async () => {
		const wrapper = dialog({ busy: true })
		await wrapper.setData({ target: { label: 'Wonen', value: 'wonen' } })

		const { cancel, move } = buttons(wrapper)
		expect(move.attributes('data-disabled')).toBe('true')
		expect(cancel.attributes('data-disabled')).toBe('true')
	})

	it('confirms with the chosen project key', async () => {
		const wrapper = dialog()
		await wrapper.setData({ target: { label: 'Wonen', value: 'wonen' } })
		const { move } = buttons(wrapper)

		expect(move.attributes('data-disabled')).toBe('false')
		move.vm.$emit('click')

		expect(wrapper.emitted('confirm')).toEqual([['wonen']])
	})

	it('closes on Cancel and when the dialog is dismissed', () => {
		const wrapper = dialog()

		buttons(wrapper).cancel.vm.$emit('click')
		wrapper.findComponent({ name: 'CnDialog' }).vm.$emit('update:open', false)

		expect(wrapper.emitted('close')).toHaveLength(2)
		expect(wrapper.emitted('confirm')).toBeUndefined()
	})
})

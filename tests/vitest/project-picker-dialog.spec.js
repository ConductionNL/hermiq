/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * memory-project-scopes: the dialog that asks which project a new session works
 * in. It lists the agent's projects, "New project" with a name, and "No
 * project", and reports the choice or a close.
 *
 * @spec openspec/specs/agent-memory/spec.md#requirement-an-agent-has-one-shared-memory-and-a-memory-per-project-req-pmem-001
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import ProjectPickerDialog from '../../src/dialogs/ProjectPickerDialog.vue'

const PROJECTS = [
	{ projectKey: 'wonen', projectName: 'Wonen' },
	{ projectKey: 'zorg' },
]

/**
 * Mount the dialog.
 *
 * @param {object} props The props.
 * @return {object} The wrapper.
 */
function dialog(props = { projects: PROJECTS }) {
	return mount(ProjectPickerDialog, {
		props,
		global: { mocks: { t: (app, text) => text } },
	})
}

/**
 * The Start button.
 *
 * @param {object} wrapper The wrapper.
 * @return {object} The button.
 */
function startButton(wrapper) {
	return wrapper.findAllComponents({ name: 'NcButton' })[1]
}

describe('ProjectPickerDialog', () => {
	it('lists each project by name or key, then New project and No project', () => {
		const choices = dialog().findAllComponents({ name: 'NcCheckboxRadioSwitch' })

		expect(choices.map((choice) => choice.text())).toEqual([
			'Wonen',
			'zorg',
			'New project',
			'No project',
		])
	})

	it('starts without a project by default and reports null', () => {
		const wrapper = dialog()

		startButton(wrapper).vm.$emit('click')

		expect(wrapper.vm.choice).toBe('__none__')
		expect(wrapper.emitted('start')).toEqual([[null]])
	})

	it('reports the chosen existing project', async () => {
		const wrapper = dialog()
		await wrapper.setData({ choice: 'wonen' })

		startButton(wrapper).vm.$emit('click')

		expect(wrapper.emitted('start')).toEqual([[{ projectKey: 'wonen' }]])
	})

	it('asks for a name for a new project, and cannot start without one', async () => {
		const wrapper = dialog()
		expect(wrapper.findComponent({ name: 'NcTextField' }).exists()).toBe(false)

		await wrapper.setData({ choice: '__new__' })

		expect(wrapper.findComponent({ name: 'NcTextField' }).exists()).toBe(true)
		expect(wrapper.vm.canStart).toBe(false)
		expect(startButton(wrapper).attributes('data-disabled')).toBe('true')
		wrapper.vm.start()
		expect(wrapper.emitted('start')).toBeUndefined()

		await wrapper.setData({ newName: '   ' })
		expect(wrapper.vm.canStart).toBe(false)
	})

	it('reports a new project by its trimmed name', async () => {
		const wrapper = dialog()
		await wrapper.setData({ choice: '__new__', newName: ' Verhuizing ' })

		expect(wrapper.vm.canStart).toBe(true)
		wrapper.vm.start()

		expect(wrapper.emitted('start')).toEqual([[{ projectName: 'Verhuizing' }]])
	})

	it('offers only the two fixed choices when the agent has no projects', () => {
		const choices = dialog({}).findAllComponents({
			name: 'NcCheckboxRadioSwitch',
		})

		expect(choices.map((choice) => choice.text())).toEqual([
			'New project',
			'No project',
		])
	})

	it('closes on Cancel and when the dialog is dismissed', () => {
		const wrapper = dialog()

		wrapper.findAllComponents({ name: 'NcButton' })[0].vm.$emit('click')
		wrapper.findComponent({ name: 'CnDialog' }).vm.$emit('update:open', false)

		expect(wrapper.emitted('close')).toHaveLength(2)
	})
})

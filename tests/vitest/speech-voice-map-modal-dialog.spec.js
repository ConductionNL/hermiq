/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * chat-translate-a-recording: the voice dialog as rendered. It lists one row per
 * language, adds and removes rows, saves only complete rows, shows the parent's
 * error, and disables everything while saving.
 *
 * @spec openspec/changes/archive/2026-12-06-chat-translate-a-recording/tasks.md#task-4-the-voice-map-in-admin-settings
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import SpeechVoiceMapModal from '../../src/modals/SpeechVoiceMapModal.vue'

/**
 * Mount the dialog closed, then open it so the rows are made from the stored map.
 *
 * @param {object} props The props besides `show`.
 * @return {Promise<object>} The wrapper.
 */
async function openDialog(props = {}) {
	const wrapper = mount(SpeechVoiceMapModal, {
		props: { show: false, ...props },
		global: { mocks: { t: (app, text) => text } },
	})
	await wrapper.setProps({ show: true })
	return wrapper
}

// The stand-in buttons show every attribute as data-<name>, so a test id is data-data-testid.

describe('SpeechVoiceMapModal as rendered', () => {
	it('shows one row per stored language', async () => {
		const wrapper = await openDialog({ voices: { nl: 'Fenna', fr: 'ff_siwis' } })

		expect(wrapper.findAll('[data-testid="voice-map-row"]')).toHaveLength(2)
	})

	it('adds an empty row and removes a row', async () => {
		const wrapper = await openDialog({ voices: { nl: 'Fenna' } })
		const buttons = () => wrapper.findAllComponents({ name: 'NcButton' })

		const add = buttons().find(
			(b) => b.attributes('data-data-testid') === 'voice-map-add',
		)
		add.vm.$emit('click')
		await wrapper.vm.$nextTick()
		expect(wrapper.vm.rows).toEqual([
			{ language: 'nl', voice: 'Fenna' },
			{ language: '', voice: '' },
		])

		const remove = buttons().find(
			(b) => b.attributes('data-variant') === 'tertiary',
		)
		remove.vm.$emit('click')
		await wrapper.vm.$nextTick()
		expect(wrapper.vm.rows).toEqual([{ language: '', voice: '' }])
	})

	it('saves only the complete rows, trimmed', async () => {
		const wrapper = await openDialog({ voices: { nl: 'Fenna' } })
		wrapper.vm.rows.push(
			{ language: ' fr ', voice: ' ff_siwis ' },
			{ language: 'de', voice: '' },
			{ language: '', voice: 'x' },
		)

		const save = wrapper
			.findAllComponents({ name: 'NcButton' })
			.find((b) => b.attributes('data-data-testid') === 'voice-map-save')
		save.vm.$emit('click')

		expect(wrapper.emitted('save')).toEqual([[{ nl: 'Fenna', fr: 'ff_siwis' }]])
	})

	it("shows the parent's error", async () => {
		const wrapper = await openDialog({ voices: {}, error: 'Unknown voice.' })

		expect(wrapper.findComponent({ name: 'NcNoteCard' }).exists()).toBe(true)
		expect(wrapper.text()).toContain('Unknown voice.')
	})

	it('has no error card without an error', async () => {
		const wrapper = await openDialog({ voices: {} })

		expect(wrapper.findComponent({ name: 'NcNoteCard' }).exists()).toBe(false)
	})

	it('disables the add and save buttons while saving', async () => {
		const wrapper = await openDialog({ voices: { nl: 'Fenna' }, saving: true })
		const buttons = wrapper.findAllComponents({ name: 'NcButton' })

		for (const testId of ['voice-map-add', 'voice-map-save']) {
			const button = buttons.find(
				(b) => b.attributes('data-data-testid') === testId,
			)
			expect(button.attributes('data-disabled')).toBe('true')
		}
	})

	it('closes without saving on Cancel', async () => {
		const wrapper = await openDialog({ voices: {} })
		const cancel = wrapper
			.findAllComponents({ name: 'NcButton' })
			.find((b) => b.text() === 'Cancel')

		cancel.vm.$emit('click')

		expect(wrapper.emitted('close')).toHaveLength(1)
		expect(wrapper.emitted('save')).toBeUndefined()
	})
})

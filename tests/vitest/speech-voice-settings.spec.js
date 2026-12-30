/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * chat-translate-a-recording: the admin list of which voice speaks a translated
 * recording in each language. It loads the stored map, lists it sorted, and
 * saves an edit from the voice dialog; a refusal stays in the dialog.
 *
 * @spec openspec/changes/archive/2026-12-06-chat-translate-a-recording/tasks.md#task-4-the-voice-map-in-admin-settings
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const getSpeechVoices = vi.fn()
const saveSpeechVoices = vi.fn()
vi.mock('../../src/api/speech.js', () => ({
	getSpeechVoices: (...args) => getSpeechVoices(...args),
	saveSpeechVoices: (...args) => saveSpeechVoices(...args),
}))

vi.stubGlobal('t', (app, text) => text)

const { default: SpeechVoiceSettings } =
	await import('../../src/components/settings/SpeechVoiceSettings.vue')

/**
 * Mount the settings with the voice dialog stubbed, and wait for the load.
 *
 * @return {Promise<object>} The wrapper.
 */
async function settings() {
	const wrapper = mount(SpeechVoiceSettings, {
		global: {
			stubs: { SpeechVoiceMapModal: true },
			mocks: { t: (app, text) => text },
		},
	})
	await flushPromises()
	return wrapper
}

describe('SpeechVoiceSettings', () => {
	beforeEach(() => {
		getSpeechVoices.mockReset()
		saveSpeechVoices.mockReset()
	})

	it('says no voices are set when the map is empty', async () => {
		getSpeechVoices.mockResolvedValue({})

		const wrapper = await settings()

		expect(wrapper.vm.entries).toEqual([])
		expect(wrapper.find('.speech-voices__empty').exists()).toBe(true)
		expect(wrapper.find('.speech-voices__list').exists()).toBe(false)
		expect(wrapper.vm.loading).toBe(false)
	})

	it('lists the stored voices sorted by language', async () => {
		getSpeechVoices.mockResolvedValue({ nl: 'Fenna', en: 'Alloy', de: 'Katja' })

		const wrapper = await settings()

		expect(wrapper.vm.entries).toEqual([
			['de', 'Katja'],
			['en', 'Alloy'],
			['nl', 'Fenna'],
		])
		expect(
			wrapper.findAll('.speech-voices__list li').map((li) => li.text()),
		).toEqual(['de: Katja', 'en: Alloy', 'nl: Fenna'])
	})

	it('shows an error when the voices cannot be loaded', async () => {
		getSpeechVoices.mockRejectedValue(new Error('boom'))

		const wrapper = await settings()

		expect(wrapper.vm.loadError).toBe('The voices could not be loaded.')
		expect(wrapper.vm.loading).toBe(false)
	})

	it('stores the edited map and closes the dialog', async () => {
		getSpeechVoices.mockResolvedValue({})
		saveSpeechVoices.mockResolvedValue({ nl: 'Fenna' })
		const wrapper = await settings()
		wrapper.vm.open = true

		await wrapper.vm.save({ nl: 'Fenna' })

		expect(saveSpeechVoices).toHaveBeenCalledWith({ nl: 'Fenna' })
		expect(wrapper.vm.voices).toEqual({ nl: 'Fenna' })
		expect(wrapper.vm.open).toBe(false)
		expect(wrapper.vm.saving).toBe(false)
		expect(wrapper.vm.saveError).toBe('')
	})

	it("keeps the dialog open and shows the server's reason for a refusal", async () => {
		getSpeechVoices.mockResolvedValue({ en: 'Alloy' })
		saveSpeechVoices.mockRejectedValue({
			response: { data: { error: 'Unknown voice.' } },
		})
		const wrapper = await settings()
		wrapper.vm.open = true

		await wrapper.vm.save({ en: 'Nobody' })

		expect(wrapper.vm.saveError).toBe('Unknown voice.')
		expect(wrapper.vm.open).toBe(true)
		expect(wrapper.vm.voices).toEqual({ en: 'Alloy' })
	})

	it('falls back to a plain message when the refusal has no reason', async () => {
		getSpeechVoices.mockResolvedValue({})
		saveSpeechVoices.mockRejectedValue(new Error('network'))
		const wrapper = await settings()

		await wrapper.vm.save({ en: 'x' })

		expect(wrapper.vm.saveError).toBe('The voices could not be saved.')
	})
})

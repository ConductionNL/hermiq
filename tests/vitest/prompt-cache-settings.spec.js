/*!
 * SPDX-License-Identifier: EUPL-1.2
 * Copyright (C) 2026 Conduction B.V.
 *
 * The Cache card on the General tab (src/components/settings/PromptCacheSettings.vue,
 * board HmAdmin, admin-settings-tabs 1.4): it shows the stored prompt-cache
 * switch and retention from the settings the page already read, and saves only
 * those two fields through the merge-PATCH.
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'

vi.mock('../../src/api/llm.js', () => ({ patchLlmSettings: vi.fn() }))

const api = await import('../../src/api/llm.js')
const { default: PromptCacheSettings, promptCacheValues } =
	await import('../../src/components/settings/PromptCacheSettings.vue')

const t = (app, text) => text

const NcButton = defineComponent({
	name: 'NcButton',
	props: { disabled: { type: Boolean, default: false } },
	emits: ['click'],
	setup(props, { slots, emit }) {
		return () =>
			h(
				'button',
				{ disabled: props.disabled, onClick: () => emit('click') },
				slots.default?.(),
			)
	},
})

const NcCheckboxRadioSwitch = defineComponent({
	name: 'NcCheckboxRadioSwitch',
	props: {
		modelValue: { type: Boolean, default: false },
		disabled: { type: Boolean, default: false },
	},
	emits: ['update:modelValue'],
	setup(props, { slots }) {
		return () =>
			h(
				'label',
				{ class: 'switch', 'data-on': String(props.modelValue) },
				slots.default?.(),
			)
	},
})

const NcSelect = defineComponent({
	name: 'NcSelect',
	props: {
		modelValue: { type: String, default: '' },
		options: { type: Array, default: () => [] },
		disabled: { type: Boolean, default: false },
	},
	emits: ['update:modelValue'],
	setup(props) {
		return () =>
			h('div', {
				class: 'select',
				'data-value': props.modelValue,
				'data-disabled': String(props.disabled),
			})
	},
})

const NcNoteCard = defineComponent({
	name: 'NcNoteCard',
	setup(props, { slots }) {
		return () => h('div', { class: 'note' }, slots.default?.())
	},
})

/**
 * Mount the card over a stored Anthropic block.
 *
 * @param {object|null} anthropicConfig The stored block.
 * @return {object} The wrapper.
 */
function card(anthropicConfig) {
	return mount(PromptCacheSettings, {
		props: { anthropicConfig },
		global: {
			mocks: { t },
			stubs: { NcButton, NcCheckboxRadioSwitch, NcSelect, NcNoteCard },
		},
	})
}

const save = (w) => w.find('button')

beforeEach(() => {
	api.patchLlmSettings.mockReset()
})

describe('promptCacheValues', () => {
	it('reads caching as on unless it is exactly false, and an unknown retention as five minutes', () => {
		expect(promptCacheValues(null)).toEqual({ promptCaching: true, ttl: '5m' })
		expect(
			promptCacheValues({ promptCaching: false, promptCacheTtl: '1h' }),
		).toEqual({ promptCaching: false, ttl: '1h' })
		expect(promptCacheValues({ promptCacheTtl: '2d' })).toEqual({
			promptCaching: true,
			ttl: '5m',
		})
	})
})

describe('PromptCacheSettings', () => {
	it('shows the stored values and has nothing to save until one changes', async () => {
		const w = card({ promptCaching: true, promptCacheTtl: '1h' })

		expect(w.find('.switch').attributes('data-on')).toBe('true')
		expect(w.find('.select').attributes('data-value')).toBe('1h')
		expect(save(w).attributes('disabled')).toBeDefined()

		w.findComponent(NcSelect).vm.$emit('update:modelValue', '5m')
		await flushPromises()
		expect(save(w).attributes('disabled')).toBeUndefined()
	})

	// @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#2-live
	it("puts Save cache in the card's actions row, last in the card, as board HmAdmin draws it bottom right", () => {
		const w = card(null)
		const actions = w.find('[data-testid="prompt-cache-actions"]')

		expect(actions.exists()).toBe(true)
		expect(actions.find('[data-testid="prompt-cache-save"]').exists()).toBe(true)
		expect(w.element.lastElementChild).toBe(actions.element)
	})

	it("takes the values when the page's settings read arrives after mount", async () => {
		const w = card(null)
		await w.setProps({
			anthropicConfig: { promptCaching: false, promptCacheTtl: '5m' },
		})

		expect(w.find('.switch').attributes('data-on')).toBe('false')
		expect(w.find('.select').attributes('data-disabled')).toBe('true')
	})

	it('saves only the two cache fields and shows what the server stored', async () => {
		api.patchLlmSettings.mockResolvedValueOnce({
			success: true,
			config: {
				anthropicConfig: {
					promptCaching: false,
					promptCacheTtl: '5m',
					credentialId: 'x',
				},
			},
		})
		const w = card({ promptCaching: true, promptCacheTtl: '5m' })

		w.findComponent(NcCheckboxRadioSwitch).vm.$emit('update:modelValue', false)
		await flushPromises()
		await save(w).trigger('click')
		await flushPromises()

		expect(api.patchLlmSettings).toHaveBeenCalledWith({
			anthropicConfig: { promptCaching: false, promptCacheTtl: '5m' },
		})
		expect(w.emitted('saved')[0][0]).toEqual({ promptCaching: false, ttl: '5m' })
		expect(save(w).attributes('disabled')).toBeDefined()
	})

	it("shows the server's message when the save fails", async () => {
		api.patchLlmSettings.mockRejectedValueOnce({
			response: { data: { error: 'Failed to save LLM configuration' } },
		})
		const w = card({ promptCaching: true, promptCacheTtl: '5m' })

		w.findComponent(NcSelect).vm.$emit('update:modelValue', '1h')
		await flushPromises()
		await save(w).trigger('click')
		await flushPromises()

		expect(w.find('.note').text()).toBe('Failed to save LLM configuration')
	})

	// @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#2-live
	it("draws the providers hint under the switch's own label, as board HmAdmin does", () => {
		const w = mount(PromptCacheSettings, {
			props: { llmConfig: null },
			global: {
				mocks: { t },
				stubs: { NcButton, NcCheckboxRadioSwitch, NcSelect, NcNoteCard },
			},
		})

		expect(
			w.find('.switch [data-testid="prompt-cache-switch-hint"]').exists(),
		).toBe(true)
	})
})

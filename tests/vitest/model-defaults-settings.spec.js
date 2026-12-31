/*!
 * SPDX-License-Identifier: EUPL-1.2
 * Copyright (C) 2026 Conduction B.V.
 *
 * The "Fallback and multiple models" card on the General tab
 * (src/components/settings/ModelDefaultsSettings.vue, board HmAdmin,
 * admin-settings-tabs 1.8): it offers the connected providers with their stored
 * model, shows the stored `modelDefaults`, and saves only that block through the
 * merge-PATCH.
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'

vi.mock('../../src/api/llm.js', () => ({ patchLlmSettings: vi.fn() }))

const api = await import('../../src/api/llm.js')
const { default: ModelDefaultsSettings } =
	await import('../../src/components/settings/ModelDefaultsSettings.vue')
const { modelDefaultsPayload, modelDefaultsValues, modelOptions, pairId, pairOf } =
	await import('../../src/components/settings/modelDefaults.js')

function t(app, text, vars = {}) {
	return text.replace(/\{(\w+)\}/g, (m, k) => (k in vars ? String(vars[k]) : m))
}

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
		modelValue: { type: [String, Number, Array], default: '' },
		options: { type: Array, default: () => [] },
		disabled: { type: Boolean, default: false },
		multiple: { type: Boolean, default: false },
		selectable: { type: Function, default: () => true },
	},
	emits: ['update:modelValue'],
	setup(props) {
		return () =>
			h('div', { class: 'select', 'data-disabled': String(props.disabled) })
	},
})

const NcTextField = defineComponent({
	name: 'NcTextField',
	props: {
		modelValue: { type: [String, Number], default: '' },
		type: { type: String, default: 'text' },
		min: { type: Number, default: undefined },
		max: { type: Number, default: undefined },
		disabled: { type: Boolean, default: false },
	},
	emits: ['update:modelValue'],
	setup(props) {
		return () =>
			h('input', {
				class: 'text-field',
				type: props.type,
				value: props.modelValue,
			})
	},
})

const NcNoteCard = defineComponent({
	name: 'NcNoteCard',
	setup(props, { slots }) {
		return () => h('div', { class: 'note' }, slots.default?.())
	},
})

const CONFIG = {
	chatProvider: 'anthropic',
	anthropicConfig: { chatModel: 'claude-opus-4-8' },
	ollamaConfig: { url: 'http://ollama.intern:11434', chatModel: 'llama3.3:70b' },
	openaiConfig: { credentialId: 'c-1', chatModel: null, model: null },
	modelDefaults: {
		fallbackChain: [{ provider: 'ollama', model: 'llama3.3:70b' }],
		attemptsBeforeSwitch: 2,
		ensembleAllowed: true,
		referenceModels: [
			{ provider: 'anthropic', model: 'claude-opus-4-8' },
			{ provider: 'fireworks', model: 'gone' },
		],
		mergeModel: { provider: 'anthropic', model: 'claude-opus-4-8' },
	},
}

/**
 * Mount the card over a stored configuration.
 *
 * @param {object|null} llmConfig The stored configuration.
 * @return {object} The wrapper.
 */
function card(llmConfig) {
	return mount(ModelDefaultsSettings, {
		props: { llmConfig },
		global: {
			mocks: { t },
			stubs: {
				NcButton,
				NcCheckboxRadioSwitch,
				NcSelect,
				NcNoteCard,
				NcTextField,
			},
		},
	})
}

function select(w, id) {
	return w
		.findAllComponents(NcSelect)
		.find((s) => s.attributes('data-testid') === id)
}
const attempts = (w) => w.findComponent(NcTextField)
const save = (w) => w.find('button')

beforeEach(() => {
	api.patchLlmSettings.mockReset()
})

describe('modelDefaults helpers', () => {
	it('reads the stored block with defaults for anything missing or malformed', () => {
		expect(modelDefaultsValues(null)).toEqual({
			fallback: [],
			attempts: 1,
			ensembleAllowed: true,
			references: [],
			merge: '',
		})
		expect(
			modelDefaultsValues({
				modelDefaults: {
					fallbackChain: 'x',
					attemptsBeforeSwitch: 7,
					ensembleAllowed: false,
					mergeModel: { provider: '' },
				},
			}),
		).toEqual({
			fallback: [],
			attempts: 1,
			ensembleAllowed: false,
			references: [],
			merge: '',
		})
		expect(modelDefaultsValues(CONFIG)).toEqual({
			fallback: ['ollama|llama3.3:70b'],
			attempts: 2,
			ensembleAllowed: true,
			references: ['anthropic|claude-opus-4-8', 'fireworks|gone'],
			merge: 'anthropic|claude-opus-4-8',
		})
	})

	it('offers each connected provider with its stored model, Nextcloud AI, and stored pairs that are no longer offered', () => {
		expect(modelOptions(CONFIG, t)).toEqual([
			{
				id: 'anthropic|claude-opus-4-8',
				label: 'Anthropic (Claude): claude-opus-4-8',
			},
			{ id: 'ollama|llama3.3:70b', label: 'Ollama (local): llama3.3:70b' },
			{ id: 'nextcloud|', label: 'Nextcloud AI' },
			{ id: 'fireworks|gone', label: 'Fireworks AI: gone' },
		])
	})

	it('turns ids into pairs and back, and builds the saved block', () => {
		expect(
			pairOf(pairId({ provider: 'openai-compatible', model: 'a|b' })),
		).toEqual({ provider: 'openai-compatible', model: 'a|b' })
		expect(pairOf('nextcloud')).toEqual({ provider: 'nextcloud', model: '' })
		expect(
			modelDefaultsPayload({
				fallback: ['ollama|q', 'nextcloud|'],
				attempts: 3,
				ensembleAllowed: false,
				references: [],
				merge: '',
			}),
		).toEqual({
			fallbackChain: [
				{ provider: 'ollama', model: 'q' },
				{ provider: 'nextcloud', model: '' },
			],
			attemptsBeforeSwitch: 3,
			ensembleAllowed: false,
			referenceModels: [],
			mergeModel: { provider: '', model: '' },
		})
	})
})

describe('ModelDefaultsSettings', () => {
	it('shows the stored values and saves nothing until something changes', () => {
		const w = card(CONFIG)

		expect(select(w, 'model-defaults-fallback').props('modelValue')).toEqual([
			'ollama|llama3.3:70b',
		])
		expect(attempts(w).props('modelValue')).toBe('2')
		expect(select(w, 'model-defaults-references').props('modelValue')).toEqual([
			'anthropic|claude-opus-4-8',
			'fireworks|gone',
		])
		expect(select(w, 'model-defaults-merge').props('options')[0]).toEqual({
			id: '',
			label: "The agent's own model",
		})
		expect(w.find('.switch').attributes('data-on')).toBe('true')
		expect(save(w).attributes('disabled')).toBeDefined()
	})

	// @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#2-live
	it("puts Save fallback in the card's actions row, last in the card, as board HmAdmin draws it bottom right", () => {
		const w = card(CONFIG)
		const actions = w.find('[data-testid="model-defaults-actions"]')

		expect(actions.exists()).toBe(true)
		expect(actions.find('[data-testid="model-defaults-save"]').exists()).toBe(
			true,
		)
		expect(w.element.lastElementChild).toBe(actions.element)
	})

	// @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#2-live
	it('draws a visible label above each select, tied to its input, as board HmAdmin does', () => {
		const w = card(CONFIG)
		const labels = w.findAll('label.model-defaults__label')

		expect(labels.map((l) => l.text())).toEqual([
			'On an outage, switch to',
			'After this many failed attempts',
			'Models',
			'Merge answers with',
		])
		for (const [i, id] of [
			'model-defaults-fallback',
			'model-defaults-references',
			'model-defaults-merge',
		].entries()) {
			const s = select(w, id)
			const label = labels[[0, 2, 3][i]]
			expect(s.attributes('inputid')).toBe(label.attributes('for'))
			expect(s.attributes('arialabelcombobox')).toBe(label.text())
		}
		expect(attempts(w).attributes('id')).toBe(labels[1].attributes('for'))
	})

	// @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#2-live
	it('takes the attempts as a number field, as board HmAdmin draws it, and clamps it to 1 to 3', async () => {
		const w = card(CONFIG)

		expect(attempts(w).props('type')).toBe('number')
		expect(attempts(w).props('min')).toBe(1)
		expect(attempts(w).props('max')).toBe(3)
		await attempts(w).vm.$emit('update:modelValue', '9')
		expect(attempts(w).props('modelValue')).toBe('3')
		await attempts(w).vm.$emit('update:modelValue', '0')
		expect(attempts(w).props('modelValue')).toBe('1')
		await attempts(w).vm.$emit('update:modelValue', '')
		expect(attempts(w).props('modelValue')).toBe('1')
	})

	// @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#2-live
	it("draws the several-models hint under the switch's own label, as board HmAdmin does", () => {
		const w = card(CONFIG)
		const hint = w.find('.switch [data-testid="model-defaults-ensemble-hint"]')

		expect(hint.exists()).toBe(true)
		expect(hint.text()).toBe(
			'For agents that switch it on themselves. Costs more tokens.',
		)
	})

	it('caps the fallbacks at four and the models at three', () => {
		const w = card({
			...CONFIG,
			modelDefaults: {
				fallbackChain: [1, 2, 3, 4].map((n) => ({
					provider: 'ollama',
					model: `m${n}`,
				})),
			},
		})

		expect(select(w, 'model-defaults-fallback').props('selectable')()).toBe(
			false,
		)
		expect(select(w, 'model-defaults-references').props('selectable')()).toBe(
			true,
		)
	})

	it('disables the model selects while several models are switched off', () => {
		const w = card({ ...CONFIG, modelDefaults: { ensembleAllowed: false } })

		expect(select(w, 'model-defaults-references').props('disabled')).toBe(true)
		expect(select(w, 'model-defaults-merge').props('disabled')).toBe(true)
		expect(select(w, 'model-defaults-fallback').props('disabled')).toBe(false)
	})

	it('saves only modelDefaults and shows what the server stored', async () => {
		api.patchLlmSettings.mockResolvedValue({
			config: {
				modelDefaults: {
					fallbackChain: [{ provider: 'nextcloud', model: '' }],
					attemptsBeforeSwitch: 3,
				},
			},
		})
		const w = card(CONFIG)

		await select(w, 'model-defaults-fallback').vm.$emit('update:modelValue', [
			'nextcloud|',
		])
		await attempts(w).vm.$emit('update:modelValue', '3')
		expect(save(w).attributes('disabled')).toBeUndefined()
		await save(w).trigger('click')
		await flushPromises()

		expect(api.patchLlmSettings).toHaveBeenCalledWith({
			modelDefaults: {
				fallbackChain: [{ provider: 'nextcloud', model: '' }],
				attemptsBeforeSwitch: 3,
				ensembleAllowed: true,
				referenceModels: [
					{ provider: 'anthropic', model: 'claude-opus-4-8' },
					{ provider: 'fireworks', model: 'gone' },
				],
				mergeModel: { provider: 'anthropic', model: 'claude-opus-4-8' },
			},
		})
		expect(w.emitted('saved')[0][0]).toEqual({
			fallback: ['nextcloud|'],
			attempts: 3,
			ensembleAllowed: true,
			references: [],
			merge: '',
		})
		expect(save(w).attributes('disabled')).toBeDefined()
	})

	it("shows the server's refusal", async () => {
		api.patchLlmSettings.mockRejectedValue({
			response: {
				data: {
					error: 'A fallback names a provider that is not connected.',
				},
			},
		})
		const w = card(CONFIG)

		await attempts(w).vm.$emit('update:modelValue', '1')
		await save(w).trigger('click')
		await flushPromises()

		expect(w.find('.note').text()).toBe(
			'A fallback names a provider that is not connected.',
		)
	})

	it("shows the stored values once the page's settings read arrives", async () => {
		const w = card(null)
		await w.setProps({ llmConfig: CONFIG })

		expect(attempts(w).props('modelValue')).toBe('2')
	})
})

/*!
 * SPDX-License-Identifier: EUPL-1.2
 * Copyright (C) 2026 Conduction B.V.
 *
 * The Key vault card on the General tab (src/components/settings/KeyVaultSettings.vue,
 * board HmAdmin, admin-settings-tabs 1.9): one row per organisation credential from
 * OpenRegister with where Hermiq uses it, Rotate sending the new secret to
 * OpenRegister's vault, and Add key opening the library's credential manager.
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), put: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))
vi.mock('@conduction/nextcloud-vue', async () => ({
	CnDialog: (await import('./stubs/nextcloud-vue.js')).CnDialog,
	CnCredentials: {
		name: 'CnCredentials',
		props: ['scope', 'appId', 'appName', 'appCredentials'],
		render: () => null,
	},
}))

const { default: axios } = await import('@nextcloud/axios')
const {
	vaultRows,
	usedByText,
	providerTitle,
	lastChanged,
	loadVaultRows,
	rotateSecret,
} = await import('../../src/components/settings/keyVault.js')
const { default: KeyVaultSettings } =
	await import('../../src/components/settings/KeyVaultSettings.vue')

function t(app, text, vars = {}) {
	return text.replace(/\{(\w+)\}/g, (_, key) =>
		key in vars ? vars[key] : `{${key}}`,
	)
}
function n(app, one, many, count) {
	return (count === 1 ? one : many).replace('%n', String(count))
}

const NcButton = defineComponent({
	name: 'NcButton',
	props: {
		disabled: { type: Boolean, default: false },
		variant: { type: String, default: '' },
	},
	emits: ['click'],
	setup(props, { slots, emit, attrs }) {
		return () =>
			h(
				'button',
				{ ...attrs, disabled: props.disabled, onClick: () => emit('click') },
				slots.default?.(),
			)
	},
})

const CnDialog = defineComponent({
	name: 'CnDialog',
	props: {
		open: { type: Boolean, default: false },
		name: { type: String, default: '' },
	},
	emits: ['closing'],
	setup(props, { slots }) {
		return () =>
			props.open
				? h('div', { class: 'modal', 'data-name': props.name }, [
						slots.default?.(),
						slots.actions?.(),
					])
				: null
	},
})

const NcPasswordField = defineComponent({
	name: 'NcPasswordField',
	props: { modelValue: { type: String, default: '' } },
	emits: ['update:modelValue'],
	setup(props, { emit, attrs }) {
		return () =>
			h('input', {
				...attrs,
				value: props.modelValue,
				onInput: (e) => emit('update:modelValue', e.target.value),
			})
	},
})

function passthrough(name) {
	return defineComponent({
		name,
		setup:
			(props, { slots }) =>
			() =>
				h('div', { class: name }, slots.default?.()),
	})
}

const STUBS = {
	NcButton,
	CnDialog,
	NcPasswordField,
	NcNoteCard: passthrough('NcNoteCard'),
	NcLoadingIcon: passthrough('NcLoadingIcon'),
}

const CREDENTIALS = [
	{
		id: 'k-org',
		name: 'vllm-regio',
		provider: 'openai',
		scope: 'organisation',
		'@self': { updated: '2026-09-30T10:00:00+00:00' },
	},
	{
		id: 'k-inst',
		name: 'mistral-zuiddrecht',
		provider: 'mistral',
		scope: 'organisation',
		'@self': { updated: '2026-09-01T10:00:00+00:00' },
	},
	{
		id: 'k-org',
		name: 'vllm-regio (again)',
		provider: 'openai',
		scope: 'organisation',
	},
	{ id: '', name: 'no id' },
]
const USAGE = {
	'k-inst': { instance: ['openai'], agents: 14 },
	'k-org': { instance: [], agents: 2 },
}

/**
 * Answer the two reads the card makes.
 *
 * @param {object} usage The usage answer, or an Error to fail it.
 * @return {void}
 */
function answer(usage = { usage: USAGE }) {
	axios.get.mockImplementation((url) => {
		if (url.includes('/key-vault/usage')) {
			return usage instanceof Error
				? Promise.reject(usage)
				: Promise.resolve({ data: usage })
		}
		return Promise.resolve({ data: { results: CREDENTIALS } })
	})
}

/**
 * Mount the card.
 *
 * @return {Promise<object>} The wrapper.
 */
async function mountCard() {
	const w = mount(KeyVaultSettings, {
		props: { appCredentials: [{ provider: 'openai' }] },
		global: { mocks: { t, n }, stubs: STUBS },
	})
	await flushPromises()
	return w
}

beforeEach(() => {
	vi.clearAllMocks()
})

describe('keyVault rows', () => {
	it('lists each credential once, the instance keys first, with its usage', () => {
		const rows = vaultRows(CREDENTIALS, USAGE)
		expect(rows.map((r) => [r.id, r.name, r.appliesTo, r.agents])).toEqual([
			['k-inst', 'mistral-zuiddrecht', 'instance', 14],
			['k-org', 'vllm-regio', 'organisation', 2],
		])
		expect(rows[0].instance).toEqual(['openai'])
		expect(rows[1].changed).toBe('2026-09-30T10:00:00+00:00')
	})

	it('reads a credential without usage as unused and a non-organisation one as personal', () => {
		expect(vaultRows([{ id: 'x', provider: 'github' }], null)).toEqual([
			{
				id: 'x',
				name: 'x',
				provider: 'github',
				appliesTo: 'personal',
				instance: [],
				agents: 0,
				changed: '',
			},
		])
		expect(vaultRows(null, {})).toEqual([])
	})

	it('says what uses a key', () => {
		expect(usedByText({ instance: ['openai'], agents: 14 }, t, n)).toBe(
			"the instance's provider, 14 agents",
		)
		expect(usedByText({ instance: [], agents: 1 }, t, n)).toBe('1 agent')
		expect(usedByText({ instance: [], agents: 0 }, t, n)).toBe('not used')
	})

	it('names providers and falls back to the identifier', () => {
		expect(providerTitle('mistral')).toBe('Mistral AI')
		expect(providerTitle('acme')).toBe('acme')
		expect(providerTitle(undefined)).toBe('')
	})

	it('takes the last change from the metadata', () => {
		expect(lastChanged({ '@self': { created: 'c' } })).toBe('c')
		expect(lastChanged({ updated: 'u' })).toBe('u')
		expect(lastChanged(null)).toBe('')
	})

	it('reads the organisation list only, and keeps the rows when the usage read fails', async () => {
		answer(new Error('500'))
		const rows = await loadVaultRows()
		expect(axios.get).toHaveBeenCalledWith(
			'/apps/openregister/api/credentials',
			{ params: { scope: 'organisation' } },
		)
		expect(axios.get).toHaveBeenCalledTimes(2)
		expect(rows.map((r) => [r.id, r.agents])).toEqual([
			['k-inst', 0],
			['k-org', 0],
		])
	})

	it('rotates through OpenRegister with the secret only', async () => {
		axios.put.mockResolvedValue({ data: {} })
		await rotateSecret('k/1', 'sk-new')
		expect(axios.put).toHaveBeenCalledWith(
			'/apps/openregister/api/credentials/k%2F1',
			{ secret: 'sk-new' },
		)
	})
})

describe('KeyVaultSettings', () => {
	it("draws the board's table", async () => {
		answer()
		const w = await mountCard()
		const headers = w.findAll('th').map((th) => th.text())
		expect(headers).toEqual([
			'Key',
			'Provider',
			'Applies to',
			'Used by',
			'Last rotated',
			'Actions',
		])
		const cells = w.findAll('[data-testid="key-vault-row"]').map((tr) =>
			tr
				.findAll('td')
				.slice(0, 4)
				.map((td) => td.text()),
		)
		expect(cells).toEqual([
			[
				'mistral-zuiddrecht',
				'Mistral AI',
				'Instance',
				"the instance's provider, 14 agents",
			],
			['vllm-regio', 'OpenAI', 'Organisation', '2 agents'],
		])
		expect(w.find('[data-testid="key-vault-add"]').exists()).toBe(true)
	})

	it('says so when the vault is empty, and when OpenRegister cannot be read', async () => {
		axios.get.mockResolvedValue({ data: { results: [], usage: {} } })
		let w = await mountCard()
		expect(w.find('[data-testid="key-vault-empty"]').exists()).toBe(true)

		axios.get.mockRejectedValue(new Error('down'))
		w = await mountCard()
		expect(w.find('.NcNoteCard').text()).toContain('could not be read here')
		expect(w.find('[data-testid="key-vault-table"]').exists()).toBe(false)
	})

	it('rotates a key and reads the rows again', async () => {
		answer()
		axios.put.mockResolvedValue({ data: {} })
		const w = await mountCard()

		await w.findAll('[data-testid="key-vault-rotate"]')[1].trigger('click')
		expect(w.find('.modal').attributes('data-name')).toContain(
			'Rotate vllm-regio',
		)
		const save = () => w.find('[data-testid="key-rotate-save"]')
		expect(save().attributes('disabled')).toBeDefined()

		await w.find('[data-testid="key-rotate-secret"]').setValue('  sk-new  ')
		await save().trigger('click')
		await flushPromises()

		expect(axios.put).toHaveBeenCalledWith(
			'/apps/openregister/api/credentials/k-org',
			{ secret: 'sk-new' },
		)
		expect(w.find('.modal').exists()).toBe(false)
		// Two reads on mount, two after the rotation.
		expect(axios.get).toHaveBeenCalledTimes(4)
	})

	it("shows OpenRegister's refusal and keeps the dialog open", async () => {
		answer()
		axios.put.mockRejectedValue({ response: { data: { message: 'Forbidden' } } })
		const w = await mountCard()

		await w.findAll('[data-testid="key-vault-rotate"]')[0].trigger('click')
		await w.find('[data-testid="key-rotate-secret"]').setValue('sk-new')
		await w.find('[data-testid="key-rotate-save"]').trigger('click')
		await flushPromises()

		expect(w.find('.modal').text()).toContain('Forbidden')
	})

	it('opens the credential manager on Add key and reads the rows again when it closes', async () => {
		answer()
		const w = await mountCard()
		expect(w.findComponent({ name: 'CnCredentials' }).exists()).toBe(false)

		await w.find('[data-testid="key-vault-add"]').trigger('click')
		const manager = w.findComponent({ name: 'CnCredentials' })
		expect(manager.props()).toEqual({
			scope: 'organisation',
			appId: 'hermiq',
			appName: 'Hermiq',
			appCredentials: [{ provider: 'openai' }],
		})

		w.findComponent({ name: 'KeyVaultManageModal' }).vm.$emit('close')
		await flushPromises()
		expect(w.findComponent({ name: 'CnCredentials' }).exists()).toBe(false)
		expect(axios.get).toHaveBeenCalledTimes(4)
	})
})

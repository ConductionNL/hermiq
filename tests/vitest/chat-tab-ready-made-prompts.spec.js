/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The record chat offers the library's ready-made prompts: picking one puts its
 * text in the message box without sending, and the buttons keep the order the
 * library returned.
 *
 * @spec openspec/specs/ai-feature-admin-surface/spec.md#requirement-the-record-chat-offers-the-ready-made-prompts-for-its-record-type-req-rcprompt-001
 */

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'token-1' }))
vi.mock('../../src/utils/readyMadePrompts.js', async (importOriginal) => ({
	...(await importOriginal()),
	loadReadyMadePrompts: vi.fn(),
}))

const { loadReadyMadePrompts } = await import('../../src/utils/readyMadePrompts.js')
const { default: CnAgentChatTab } =
	await import('../../src/components/CnAgentChatTab/CnAgentChatTab.vue')

const t = (app, text) => text

/**
 * Mount the chat on a case with a library that returns the given prompts.
 *
 * @param {Array<object>} prompts What the library returns for the record type.
 * @return {Promise<object>} The wrapper.
 */
async function mountOnCase(prompts) {
	loadReadyMadePrompts.mockResolvedValue(prompts)
	const w = mount(CnAgentChatTab, {
		props: { objectType: 'case', schema: 'case', objectId: 'c-1' },
		global: { mocks: { t } },
	})
	await flushPromises()
	return w
}

/**
 * The prompt buttons, in the order they render.
 *
 * @param {object} w The wrapper.
 * @return {Array<object>} The button wrappers.
 */
function promptButtons(w) {
	return w
		.find('[data-testid="cn-agent-chat-tab-prompts"]')
		.findAllComponents({ name: 'NcButton' })
}

beforeEach(() => {
	vi.stubGlobal(
		'fetch',
		vi.fn(async () => ({ ok: false, status: 404, json: async () => ({}) })),
	)
})

afterEach(() => {
	vi.unstubAllGlobals()
	vi.clearAllMocks()
})

describe('the record chat ready-made prompts', () => {
	it('puts the picked prompt in the message box and sends nothing', async () => {
		const w = await mountOnCase([
			{ id: 'p1', label: 'Summarise this case', prompt: 'Summarise this case in five lines.' },
		])
		const callsBeforePick = fetch.mock.calls.length

		promptButtons(w)[0].vm.$emit('click')
		await flushPromises()

		expect(loadReadyMadePrompts).toHaveBeenCalledWith('case')
		expect(w.vm.draft).toBe('Summarise this case in five lines.')
		expect(w.vm.messages).toEqual([])
		expect(fetch.mock.calls.length).toBe(callsBeforePick)
	})

	it('adds a picked prompt on a new line under what the person already typed', async () => {
		const w = await mountOnCase([
			{ id: 'p1', label: 'Summarise', prompt: 'Summarise this case.' },
		])
		w.vm.draft = 'Context first.  '

		promptButtons(w)[0].vm.$emit('click')

		expect(w.vm.draft).toBe('Context first.\nSummarise this case.')
	})

	it('offers the prompts in the order the library returned them, unsorted', async () => {
		const w = await mountOnCase([
			{ id: 'p3', label: 'Zeta first', prompt: 'z' },
			{ id: 'p1', label: 'Alpha second', prompt: 'a' },
			{ id: 'p2', label: 'Mid third', prompt: 'm' },
		])

		expect(promptButtons(w).map((b) => b.text())).toEqual([
			'Zeta first',
			'Alpha second',
			'Mid third',
		])
	})

	it('offers no prompt group when the library has none for the record type', async () => {
		const w = await mountOnCase([])

		expect(w.find('[data-testid="cn-agent-chat-tab-prompts"]').exists()).toBe(false)
	})
})

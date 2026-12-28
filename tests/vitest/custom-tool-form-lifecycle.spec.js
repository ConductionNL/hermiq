/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The custom tool editor over its lifetime (tools-custom-tools-without-code):
 * opening it starts a clean form and loads the flows, another tool replaces the
 * form, a failed flow list leaves the choice empty, and a failed "Try it" shows
 * why.
 *
 * @spec openspec/specs/custom-tools/spec.md#requirement-an-organisation-admin-can-define-a-custom-tool-without-code-req-custool-001
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({
	createCustomTool: vi.fn(),
	updateCustomTool: vi.fn(),
	tryCustomTool: vi.fn(),
	listFlows: vi.fn(),
}))
vi.mock('../../src/api/customTools.js', async (importOriginal) => ({
	...(await importOriginal()),
	createCustomTool: api.createCustomTool,
	updateCustomTool: api.updateCustomTool,
	tryCustomTool: api.tryCustomTool,
}))
vi.mock('../../src/api/flowRuns.js', () => ({
	listFlows: (...args) => api.listFlows(...args),
}))

const { default: CustomToolFormModal } =
	await import('../../src/modals/CustomToolFormModal.vue')

const FIRST = {
	id: 'tool-1',
	slug: 'first',
	name: 'First tool',
	description: 'Does the first thing.',
	inputSchema: {
		type: 'object',
		properties: { adres: { type: 'string' } },
		required: [],
	},
	changesData: 'no',
	target: { type: 'flow', flowId: 'flow-42' },
	enabled: true,
}
const SECOND = { ...FIRST, id: 'tool-2', slug: 'second', name: 'Second tool' }

/**
 * Mount the editor, open or closed, without waiting for anything.
 *
 * @param {object} props The props.
 * @return {object} The wrapper.
 */
function editor(props) {
	return mount(CustomToolFormModal, {
		props,
		global: {
			mocks: {
				t: (app, text) => text,
				n: (app, s, p, c) => (c === 1 ? s : p),
			},
		},
	})
}

beforeEach(() => {
	for (const fn of Object.values(api)) {
		fn.mockReset()
	}
	api.listFlows.mockResolvedValue([{ uuid: 'flow-42', name: 'Vergunningcheck' }])
})

describe('CustomToolFormModal lifetime', () => {
	it('loads the flows when it is mounted open', async () => {
		const wrapper = editor({ show: true, item: FIRST })
		await flushPromises()

		expect(api.listFlows).toHaveBeenCalledTimes(1)
		expect(wrapper.vm.flowOptions).toEqual([
			{ value: 'flow-42', label: 'Vergunningcheck' },
		])
		expect(wrapper.vm.flowsLoading).toBe(false)
	})

	it('does not load the flows while it is closed, and does when it opens, with a clean form', async () => {
		const wrapper = editor({ show: false, item: FIRST })
		await flushPromises()
		expect(api.listFlows).not.toHaveBeenCalled()

		wrapper.vm.form.name = 'Typed over'
		wrapper.vm.samples = { adres: 'Markt 3' }
		wrapper.vm.answer = 'old answer'
		wrapper.vm.error = 'old error'
		await wrapper.setProps({ show: true })
		await flushPromises()

		expect(api.listFlows).toHaveBeenCalledTimes(1)
		expect(wrapper.vm.form.name).toBe('First tool')
		expect(wrapper.vm.samples).toEqual({})
		expect(wrapper.vm.answer).toBe('')
		expect(wrapper.vm.error).toBe('')
	})

	it('fills the form again when another tool is edited', async () => {
		const wrapper = editor({ show: true, item: FIRST })
		await flushPromises()

		await wrapper.setProps({ item: SECOND })

		expect(wrapper.vm.form.name).toBe('Second tool')
		expect(wrapper.vm.form.slug).toBe('second')
	})

	it('leaves the flow choice empty when the flows cannot be loaded, keeping the stored flow', async () => {
		api.listFlows.mockRejectedValue(new Error('offline'))

		const wrapper = editor({ show: true, item: FIRST })
		await flushPromises()

		expect(wrapper.vm.flows).toEqual([])
		expect(wrapper.vm.flowsLoading).toBe(false)
		expect(wrapper.vm.flowOptions).toEqual([
			{ value: 'flow-42', label: 'flow-42' },
		])
	})

	it("shows the server's reason when Try it fails, and the fallback without one", async () => {
		const wrapper = editor({ show: true, item: FIRST })
		await flushPromises()

		api.tryCustomTool.mockRejectedValueOnce({
			response: { data: { error: 'The flow is disabled.' } },
		})
		await wrapper.vm.tryIt()
		expect(wrapper.vm.answer).toBe('The flow is disabled.')
		expect(wrapper.vm.trying).toBe(false)

		api.tryCustomTool.mockRejectedValueOnce({})
		await wrapper.vm.tryIt()
		expect(wrapper.vm.answer).toBe('The tool could not be run.')
	})

	it('shows the answer of a successful Try it as indented JSON', async () => {
		api.tryCustomTool.mockResolvedValue({ result: 'ok' })
		const wrapper = editor({ show: true, item: FIRST })
		await flushPromises()

		await wrapper.vm.tryIt()

		expect(api.tryCustomTool).toHaveBeenCalledWith('tool-1', {})
		expect(wrapper.vm.answer).toBe(JSON.stringify({ result: 'ok' }, null, 2))
	})
})

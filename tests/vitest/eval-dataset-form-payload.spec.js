/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The eval dataset form writes one `evaldataset` object whose cases carry only
 * the fields their expectation type needs, through the shared object store.
 *
 * @spec openspec/specs/agent-evals/spec.md#scenario-owner-creates-a-dataset-with-cases
 * @spec openspec/specs/agent-evals/spec.md#scenario-case-expectation-types
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@conduction/nextcloud-vue', async () => ({
	CnDialog: (await import('./stubs/nextcloud-vue.js')).CnDialog,
}))

const store = {
	registerObjectType: vi.fn(),
	saveObject: vi.fn(),
	errors: {},
}
vi.mock('../../src/store/store.js', () => ({
	useEvalDatasetStore: () => store,
}))

const { default: EvalDatasetFormModal } =
	await import('../../src/modals/EvalDatasetFormModal.vue')

/**
 * Mount the modal without rendering, around one prop set.
 *
 * @param {object} props The props.
 * @return {Promise<object>} The wrapper.
 */
async function modal(props = {}) {
	const wrapper = mount(
		{ ...EvalDatasetFormModal, render: () => null },
		{
			props: { show: false, ...props },
			global: { mocks: { t: (app, text) => text } },
		},
	)
	await flushPromises()
	wrapper.vm.resetForm()
	return wrapper
}

beforeEach(() => {
	vi.clearAllMocks()
	store.saveObject.mockResolvedValue({ id: 'ds-1' })
})

describe('EvalDatasetFormModal', () => {
	it('registers the evaldataset type in the hermiq register', async () => {
		await modal()

		expect(store.registerObjectType).toHaveBeenCalledWith(
			'evaldataset',
			'evaldataset',
			'hermiq',
		)
	})

	it('saves a named dataset with several cases as one evaldataset object', async () => {
		const w = await modal()
		w.vm.form.name = 'Greeting checks'
		w.vm.form.cases = [
			{ ...w.vm.blankCase(), prompt: 'Say hello', expectedSubstring: 'hello' },
			{ ...w.vm.blankCase(), prompt: 'Say bye', expectedSubstring: 'bye' },
		]

		await w.vm.save()

		expect(store.saveObject).toHaveBeenCalledTimes(1)
		const [type, payload] = store.saveObject.mock.calls[0]
		expect(type).toBe('evaldataset')
		expect(payload.name).toBe('Greeting checks')
		expect(payload.cases.map((c) => c.prompt)).toEqual(['Say hello', 'Say bye'])
	})

	it('keeps the deterministic field of contains and notContains cases only', async () => {
		const w = await modal()
		w.vm.form.cases = [
			{
				...w.vm.blankCase(),
				prompt: 'p1',
				expectationType: 'contains',
				expectedSubstring: 'yes',
				jsonPath: 'stale',
				rubric: 'stale',
			},
			{
				...w.vm.blankCase(),
				prompt: 'p2',
				expectationType: 'notContains',
				expectedSubstring: 'no',
			},
		]

		expect(w.vm.buildPayload().cases).toEqual([
			{ prompt: 'p1', expectationType: 'contains', expectedSubstring: 'yes' },
			{ prompt: 'p2', expectationType: 'notContains', expectedSubstring: 'no' },
		])
	})

	it('keeps the path and expected value of a jsonPathEquals case only', async () => {
		const w = await modal()
		w.vm.form.cases = [
			{
				...w.vm.blankCase(),
				prompt: 'p',
				expectationType: 'jsonPathEquals',
				jsonPath: '$.status',
				expectedValue: 'ok',
				expectedSubstring: 'stale',
			},
		]

		expect(w.vm.buildPayload().cases).toEqual([
			{
				prompt: 'p',
				expectationType: 'jsonPathEquals',
				jsonPath: '$.status',
				expectedValue: 'ok',
			},
		])
	})

	it('keeps the rubric of a rubric case and drops the other expectation fields', async () => {
		const w = await modal()
		w.vm.form.cases = [
			{
				...w.vm.blankCase(),
				prompt: 'p',
				expectationType: 'rubric',
				rubric: 'Polite and short',
				expectedSubstring: 'stale',
				jsonPath: 'stale',
			},
		]

		expect(w.vm.buildPayload().cases).toEqual([
			{ prompt: 'p', expectationType: 'rubric', rubric: 'Polite and short' },
		])
	})

	it('keeps the id and the stored fields of the dataset being edited', async () => {
		const w = await modal({
			dataset: {
				id: 'ds-9',
				name: 'Old name',
				owner: 'alice',
				'@self': { id: 'x' },
				cases: [{ prompt: 'p', expectationType: 'contains', expectedSubstring: 's' }],
			},
		})
		w.vm.form.name = 'New name'

		const payload = w.vm.buildPayload()

		expect(payload.id).toBe('ds-9')
		expect(payload.owner).toBe('alice')
		expect(payload.name).toBe('New name')
		expect(payload).not.toHaveProperty('@self')
	})

	it('always keeps one case in the form', async () => {
		const w = await modal()

		w.vm.removeCase(0)

		expect(w.vm.form.cases).toHaveLength(1)
		expect(w.vm.form.cases[0].expectationType).toBe('contains')
	})
})

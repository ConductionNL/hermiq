/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * agent-schedule: the admin setting that limits how many scheduled runs go at
 * once. It shows the limits the server answers, enables Save only for a changed
 * limit, saves both limits as numbers, and shows the server's reason for a
 * refusal.
 *
 * @spec openspec/specs/agent-schedule/spec.md#requirement-an-administrator-limits-how-many-runs-go-at-once-req-prun-003
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const getRunConcurrency = vi.fn()
const setRunConcurrency = vi.fn()
vi.mock('../../src/api/runConcurrency.js', () => ({
	getRunConcurrency: (...args) => getRunConcurrency(...args),
	setRunConcurrency: (...args) => setRunConcurrency(...args),
}))

const { default: RunConcurrencySettings } =
	await import('../../src/components/settings/RunConcurrencySettings.vue')

const LIMITS = { maxParallel: 6, maxParallelPerOrganisation: 3, maximum: 32 }

/**
 * Mount the setting and wait for it to read the limits.
 *
 * @return {Promise<object>} The wrapper.
 */
async function setting() {
	const wrapper = mount(RunConcurrencySettings, {
		global: { mocks: { t: (app, text) => text } },
	})
	await flushPromises()
	return wrapper
}

/**
 * The stand-in Save button.
 *
 * @param {object} wrapper The wrapper.
 * @return {object} The button.
 */
function saveButton(wrapper) {
	return wrapper.findComponent({ name: 'NcButton' })
}

beforeEach(() => {
	getRunConcurrency.mockReset()
	setRunConcurrency.mockReset()
	getRunConcurrency.mockResolvedValue(LIMITS)
})

describe('RunConcurrencySettings', () => {
	it('shows the limits the server answers and the highest allowed value', async () => {
		const wrapper = await setting()

		expect(wrapper.vm.maxParallel).toBe('6')
		expect(wrapper.vm.maxParallelPerOrganisation).toBe('3')
		expect(wrapper.vm.maximum).toBe(32)
		expect(wrapper.vm.loading).toBe(false)
	})

	it('keeps Save disabled until a limit is changed, and again once it is stored', async () => {
		const wrapper = await setting()
		expect(wrapper.vm.changed).toBe(false)
		expect(saveButton(wrapper).attributes('data-disabled')).toBe('true')

		wrapper.vm.maxParallelPerOrganisation = '2'
		await wrapper.vm.$nextTick()
		expect(wrapper.vm.changed).toBe(true)
		expect(saveButton(wrapper).attributes('data-disabled')).toBe('false')
	})

	it('saves both limits as numbers and shows what the server stored', async () => {
		setRunConcurrency.mockResolvedValue({
			maxParallel: 8,
			maxParallelPerOrganisation: 4,
			maximum: 32,
		})
		const wrapper = await setting()
		wrapper.vm.maxParallel = '8'
		wrapper.vm.maxParallelPerOrganisation = '4'

		await wrapper.vm.save()

		expect(setRunConcurrency).toHaveBeenCalledWith(8, 4)
		expect(wrapper.vm.stored).toEqual({
			maxParallel: '8',
			maxParallelPerOrganisation: '4',
		})
		expect(wrapper.vm.changed).toBe(false)
		expect(wrapper.vm.busy).toBe(false)
		expect(wrapper.vm.error).toBe('')
	})

	it("shows the server's reason when a limit is refused, and keeps what was typed", async () => {
		setRunConcurrency.mockRejectedValue({
			response: {
				data: {
					error: 'The organisation limit cannot be above the instance limit.',
				},
			},
		})
		const wrapper = await setting()
		wrapper.vm.maxParallelPerOrganisation = '9'

		await wrapper.vm.save()

		expect(wrapper.vm.error).toBe(
			'The organisation limit cannot be above the instance limit.',
		)
		expect(wrapper.vm.maxParallelPerOrganisation).toBe('9')
		expect(wrapper.vm.changed).toBe(true)
		expect(wrapper.findComponent({ name: 'NcNoteCard' }).exists()).toBe(true)
	})

	it('shows an error when the limits cannot be read', async () => {
		getRunConcurrency.mockRejectedValue(new Error('offline'))

		const wrapper = await setting()

		expect(wrapper.vm.error).toBe('offline')
		expect(wrapper.vm.loading).toBe(false)
		expect(wrapper.vm.maxParallel).toBe('4')
	})
})

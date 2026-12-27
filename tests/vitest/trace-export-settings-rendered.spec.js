/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The trace export setting as rendered: the destination notice the server adds,
 * the username field only for the basic scheme, and the error card.
 *
 * @spec openspec/specs/trace-export/spec.md
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const getTraceExport = vi.fn()
const setTraceExport = vi.fn()
vi.mock('../../src/api/traceExport.js', () => ({
	getTraceExport: (...args) => getTraceExport(...args),
	setTraceExport: (...args) => setTraceExport(...args),
}))

const { default: TraceExportSettings } =
	await import('../../src/components/settings/TraceExportSettings.vue')

const STORED = {
	settings: {
		enabled: true,
		endpoint: 'https://langfuse.example.nl',
		authScheme: 'basic',
		username: 'pk-1',
		sources: ['runs'],
	},
	destinationNotice: 'Traces leave the EU.',
}

/**
 * Mount the setting and wait for it to read the stored settings.
 *
 * @return {Promise<object>} The wrapper.
 */
async function setting() {
	const wrapper = mount(TraceExportSettings, {
		global: { mocks: { t: (app, text) => text } },
	})
	await flushPromises()
	return wrapper
}

beforeEach(() => {
	getTraceExport.mockReset()
	setTraceExport.mockReset()
	getTraceExport.mockResolvedValue(STORED)
})

describe('TraceExportSettings as rendered', () => {
	it('adds the destination notice to the fixed audit-trail note', async () => {
		const wrapper = await setting()

		const notices = wrapper.findAll('.trace-export__notice').map((p) => p.text())
		expect(notices[0]).toBe('Traces leave the EU.')
		expect(notices).toHaveLength(2)
	})

	it('shows only the fixed note when the server gives no destination notice', async () => {
		getTraceExport.mockResolvedValue({ settings: {}, destinationNotice: '' })

		const wrapper = await setting()

		expect(wrapper.findAll('.trace-export__notice')).toHaveLength(1)
	})

	it('asks for a username only with the basic scheme', async () => {
		const wrapper = await setting()
		const fields = () =>
			wrapper.findAllComponents({ name: 'NcTextField' }).length

		const withBasic = fields()
		await wrapper.setData({ form: { ...wrapper.vm.form, authScheme: 'bearer' } })

		expect(fields()).toBe(withBasic - 1)
	})

	it('shows the error card when the settings cannot be read', async () => {
		getTraceExport.mockRejectedValue(new Error('offline'))

		const wrapper = await setting()

		expect(wrapper.findComponent({ name: 'NcNoteCard' }).exists()).toBe(true)
		expect(wrapper.text()).toContain('offline')
	})

	it('has no error card when the settings load', async () => {
		const wrapper = await setting()

		expect(wrapper.findComponent({ name: 'NcNoteCard' }).exists()).toBe(false)
	})
})

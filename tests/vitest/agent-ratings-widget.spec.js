/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The agent page's ratings widget: the share rated helpful with its counts,
 * and the latest thumbs-down comments with their date.
 *
 * @spec openspec/specs/run-analytics/spec.md#requirement-an-agent-owner-sees-how-answers-were-rated-req-fbstat-001
 */

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'

vi.mock('../../src/api/analytics.js', () => ({
	getAnalytics: vi.fn(),
	listLowRatings: vi.fn(),
}))

const { getAnalytics, listLowRatings } = await import('../../src/api/analytics.js')
const { default: AgentRatingsWidget } =
	await import('../../src/widgets/AgentRatingsWidget.vue')

function translate(app, text, vars = {}) {
	return text.replace(/\{(\w+)\}/g, (match, key) =>
		key in vars ? String(vars[key]) : match,
	)
}

/**
 * Mount the widget on the page of "Permit helper".
 *
 * @return {Promise<object>} The wrapper.
 */
async function widget() {
	const wrapper = mount(AgentRatingsWidget, {
		global: {
			stubs: { NcLoadingIcon: true, NcNoteCard: true },
			mocks: { t: translate, $route: { params: { id: 'permit-helper' } } },
		},
	})
	await flushPromises()
	return wrapper
}

afterEach(() => {
	vi.clearAllMocks()
})

describe('AgentRatingsWidget', () => {
	it('shows the share rated helpful with the thumbs up and down', async () => {
		getAnalytics.mockResolvedValue({
			feedback: { positive: 3, negative: 1, helpfulRate: 0.75 },
		})
		listLowRatings.mockResolvedValue([])

		const tile = (await widget()).find('[data-testid="agent-ratings-tile"]')

		expect(getAnalytics).toHaveBeenCalledWith('permit-helper')
		expect(tile.text()).toContain('Rated helpful')
		expect(tile.text()).toContain('75%')
		expect(tile.text()).toContain('3 up, 1 down')
	})

	it('lists the latest thumbs-down comments with their date, never the rater', async () => {
		const date = '2026-12-20T09:30:00+00:00'
		getAnalytics.mockResolvedValue({
			feedback: { positive: 3, negative: 1, helpfulRate: 0.75 },
		})
		listLowRatings.mockResolvedValue([
			{ comment: 'Gave the old opening hours', date, user: 'alice' },
		])

		const items = (await widget()).findAll('.agent-ratings__item')

		expect(listLowRatings).toHaveBeenCalledWith('permit-helper')
		expect(items).toHaveLength(1)
		expect(items[0].find('.agent-ratings__comment').text()).toBe(
			'Gave the old opening hours',
		)
		expect(items[0].find('.agent-ratings__date').text()).toBe(
			new Date(date).toLocaleString(),
		)
		expect(items[0].text()).not.toContain('alice')
	})

	it('says so when nobody rated yet', async () => {
		getAnalytics.mockResolvedValue({
			feedback: { positive: 0, negative: 0, helpfulRate: null },
		})
		listLowRatings.mockResolvedValue([])

		const wrapper = await widget()

		expect(wrapper.find('[data-testid="agent-ratings-tile"]').text()).toContain(
			'No ratings yet',
		)
		expect(wrapper.text()).toContain('No thumbs down with a comment yet.')
	})
})

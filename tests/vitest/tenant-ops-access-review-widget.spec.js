/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The access review of the Tenant ops page as its own widget: the review rows
 * and columns, Mark reviewed, Reassign and the load refusal, with the API doubled.
 *
 * @spec openspec/changes/declarative-pages-mixed-2-tenant-ops/specs/manifest-driven-pages/spec.md
 */

import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const toasts = []
vi.mock('@nextcloud/dialogs', () => ({
	showError: (m) => toasts.push(['error', m]),
	showSuccess: (m) => toasts.push(['success', m]),
}))
vi.mock('@conduction/nextcloud-vue', () => ({
	CnDataTable: { name: 'CnDataTable', render: () => null },
}))
vi.mock('../../src/api/tenantOps.js', () => ({
	attestReviewed: vi.fn(),
	getAccessReview: vi.fn(),
	reassignAgent: vi.fn(),
}))

const ops = await import('../../src/api/tenantOps.js')
const { default: Widget } =
	await import('../../src/views/TenantOpsAccessReviewWidget.vue')

/**
 * Translate as the identity, filling {placeholders}.
 *
 * @param {string} app The app id.
 * @param {string} text The text.
 * @param {object} vars The placeholders.
 * @return {string} The filled text.
 */
function t(app, text, vars = {}) {
	return text.replace(/\{(\w+)\}/g, (m, k) => (k in vars ? String(vars[k]) : m))
}
globalThis.t = t

beforeEach(() => {
	toasts.length = 0
	vi.clearAllMocks()
	ops.getAccessReview.mockResolvedValue({ agents: [{ uuid: 'u1', name: 'Bot' }] })
})

/**
 * Mount the widget and let its load settle.
 *
 * @return {Promise<object>} The wrapper.
 */
async function mountOps() {
	const w = shallowMount(Widget, { global: { mocks: { t } } })
	await flushPromises()
	return w
}

describe('TenantOpsAccessReviewWidget', () => {
	it('loads the agents and a draft per agent', async () => {
		const w = await mountOps()
		expect(w.vm.reviewAgents).toEqual([{ uuid: 'u1', name: 'Bot' }])
		expect(w.vm.reassignDrafts).toEqual({ u1: '' })
	})

	it('shows the load error from the server, the exception, or a fallback', async () => {
		ops.getAccessReview.mockRejectedValueOnce({})
		const w = await mountOps()
		expect(w.vm.reviewError).toBe('Unknown error')
		expect(w.vm.reviewLoading).toBe(false)
	})

	it('lays out the review rows', async () => {
		ops.getAccessReview.mockResolvedValueOnce({
			agents: [
				{
					uuid: 'u1',
					tools: ['a', 'b'],
					enableRag: true,
					reassignmentFlag: true,
				},
				{
					uuid: 'u2',
					name: 'Two',
					owner: 'o',
					actingUser: 'x',
					lastRunAt: '2026-01-01T00:00:00Z',
					reviewedAt: '2026-02-01T00:00:00Z',
					reviewedBy: 'admin',
					enableRag: true,
					ragSearchMode: 'hybrid',
				},
			],
		})
		const w = await mountOps()
		const [one, two] = w.vm.reviewRows
		expect(one).toMatchObject({
			name: 'u1',
			owner: '—',
			actingUser: '—',
			lastRunAt: 'Never',
			capabilities: 'a, b — RAG (default)',
			reviewState: 'Not yet reviewed',
			reassignmentFlag: true,
		})
		expect(two.capabilities).toBe('No tools — RAG (hybrid)')
		expect(two.reviewState).toMatch(/\(admin\)$/)
		expect(two.reassignmentFlag).toBe(false)
		expect(w.vm.capabilitySummary({})).toBe('No tools')
		expect(w.vm.capabilitySummary({ tools: ['mail.send'] })).toBe('mail.send')
		expect(w.vm.reviewColumns.map((c) => c.key)).toEqual([
			'name',
			'owner',
			'actingUser',
			'lastRunAt',
			'capabilities',
			'reviewState',
			'reassignmentFlag',
		])
	})

	it('attests a review and reloads, or shows the refusal', async () => {
		const w = await mountOps()
		await w.vm.markReviewed({ uuid: 'u1' })
		expect(ops.attestReviewed).toHaveBeenCalledWith('u1')
		expect(toasts).toContainEqual(['success', 'Agent marked as reviewed.'])
		ops.attestReviewed.mockRejectedValueOnce({
			response: { data: { error: 'Not yours' } },
		})
		await w.vm.markReviewed({ uuid: 'u1' })
		ops.attestReviewed.mockRejectedValueOnce({})
		await w.vm.markReviewed({ uuid: 'u1' })
		expect(toasts.slice(-2)).toEqual([
			['error', 'Not yours'],
			['error', 'Could not record the review.'],
		])
		expect(w.vm.reviewBusyUuid).toBe('')
	})

	it('reassigns only to a named user, clearing the draft afterwards', async () => {
		const w = await mountOps()
		w.vm.reassignDrafts.u1 = '  '
		await w.vm.reassign({ uuid: 'u1' })
		expect(ops.reassignAgent).not.toHaveBeenCalled()
		w.vm.reassignDrafts.u1 = ' bob '
		await w.vm.reassign({ uuid: 'u1' })
		expect(ops.reassignAgent).toHaveBeenCalledWith('u1', 'bob')
		expect(w.vm.reassignDrafts.u1).toBe('')
		w.vm.reassignDrafts.u1 = 'eve'
		ops.reassignAgent.mockRejectedValueOnce({})
		await w.vm.reassign({ uuid: 'u1' })
		expect(toasts.at(-1)).toEqual(['error', 'Could not reassign the agent.'])
		w.vm.reassignDrafts.u1 = 'eve'
		ops.reassignAgent.mockRejectedValueOnce({
			response: { data: { error: 'Unknown user' } },
		})
		await w.vm.reassign({ uuid: 'u1' })
		expect(toasts.at(-1)).toEqual(['error', 'Unknown user'])
	})
})

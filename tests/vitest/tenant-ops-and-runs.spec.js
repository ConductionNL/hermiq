/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The tenant operations page (budgets, model policies, access review) and the
 * run list (filters, paging, comparison selection, labels), mounted with their
 * API doubled.
 */

import { state } from '@nextcloud/initial-state'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const toasts = []
vi.mock('@nextcloud/dialogs', () => ({
	showError: (m) => toasts.push(['error', m]),
	showSuccess: (m) => toasts.push(['success', m]),
}))
vi.mock('@conduction/nextcloud-vue', async () => ({
	CnDialog: (await import('./stubs/nextcloud-vue.js')).CnDialog,
	CnDataTable: { name: 'CnDataTable', render: () => null },
}))
vi.mock('../../src/api/budgets.js', () => ({
	deleteBudget: vi.fn(),
	getBudgetStatus: vi.fn(),
	listBudgets: vi.fn(),
}))
vi.mock('../../src/api/modelPolicy.js', () => ({
	listModelPoliciesWithDataUse: vi.fn(),
	updateModelPolicy: vi.fn(),
}))
vi.mock('../../src/api/tenantOps.js', () => ({
	attestReviewed: vi.fn(),
	getAccessReview: vi.fn(),
	reassignAgent: vi.fn(),
}))
const store = { registerObjectType: vi.fn(), fetchCollection: vi.fn() }
vi.mock('../../src/store/store.js', () => ({ useAgentStore: () => store }))

const budgets = await import('../../src/api/budgets.js')
const policy = await import('../../src/api/modelPolicy.js')
const ops = await import('../../src/api/tenantOps.js')
const { default: TenantOps } = await import('../../src/views/TenantOps.vue')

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
	for (const key of Object.keys(state)) {
		delete state[key]
	}
	budgets.listBudgets.mockResolvedValue([
		{ id: 'b1', agentId: 'a1' },
		{ id: 'b2' },
	])
	budgets.getBudgetStatus.mockImplementation(async (org, agentId) => {
		if (agentId === '') {
			throw new Error('no status')
		}
		return { tokens: { used: 10, limit: 100, percent: 10 } }
	})
	policy.listModelPoliciesWithDataUse.mockResolvedValue({
		policies: [{ id: 'p1' }],
		dataUse: { openai: 'no-training' },
	})
	ops.getAccessReview.mockResolvedValue({ agents: [{ uuid: 'u1', name: 'Bot' }] })
})

/**
 * Mount the tenant page as a manager of the given organisations.
 *
 * @param {Array} organisations The managed organisations.
 * @param {boolean} canManage Whether the viewer may manage.
 * @return {Promise<object>} The wrapper.
 */
async function mountOps(
	organisations = [{ id: 'org1', label: 'Org one' }, { id: 'org2' }],
	canManage = true,
) {
	state.managed_organisations = organisations
	state.can_manage_killswitch = canManage
	const w = shallowMount(TenantOps, { global: { mocks: { t } } })
	await flushPromises()
	return w
}

describe('TenantOps loading', () => {
	it('loads review, budgets with their status, and policies for a manager', async () => {
		const w = await mountOps()
		expect(w.vm.selectedOrg).toBe('org1')
		expect(budgets.listBudgets).toHaveBeenCalledWith('org1')
		expect(w.vm.budgets).toEqual([
			{
				id: 'b1',
				agentId: 'a1',
				status: { tokens: { used: 10, limit: 100, percent: 10 } },
			},
			{ id: 'b2', status: null },
		])
		expect(w.vm.modelPolicies).toEqual([{ id: 'p1' }])
		expect(w.vm.reviewAgents).toEqual([{ uuid: 'u1', name: 'Bot' }])
		expect(w.vm.reassignDrafts).toEqual({ u1: '' })
		expect(w.vm.orgOptions).toEqual([
			{ label: 'Org one', value: 'org1' },
			{ label: 'org2', value: 'org2' },
		])
		expect(w.vm.orgOption).toEqual({ label: 'Org one', value: 'org1' })
	})

	it('loads nothing for a viewer who may not manage, and copes with a non-list of organisations', async () => {
		const w = await mountOps('nope', false)
		expect(w.vm.organisations).toEqual([])
		expect(budgets.listBudgets).not.toHaveBeenCalled()
		expect(ops.getAccessReview).not.toHaveBeenCalled()
		expect(policy.listModelPoliciesWithDataUse).not.toHaveBeenCalled()
	})

	it('reloads budgets for another organisation, and none without one', async () => {
		const w = await mountOps()
		w.vm.orgOption = { value: 'org2' }
		await flushPromises()
		expect(budgets.listBudgets).toHaveBeenLastCalledWith('org2')
		w.vm.orgOption = null
		await flushPromises()
		expect(w.vm.budgets).toEqual([])
	})

	it('shows load errors from the server, the exception, or a fallback', async () => {
		budgets.listBudgets.mockRejectedValueOnce({
			response: { data: { error: 'Budget store down' } },
		})
		policy.listModelPoliciesWithDataUse.mockRejectedValueOnce(
			new Error('Policies down'),
		)
		ops.getAccessReview.mockRejectedValueOnce({})
		const w = await mountOps()
		expect(w.vm.budgetError).toBe('Budget store down')
		expect(w.vm.policyError).toBe('Policies down')
		expect(w.vm.reviewError).toBe('Unknown error')
		expect(w.vm.reviewLoading).toBe(false)
	})
})

describe('TenantOps budgets', () => {
	it('labels usage, limits and the absence of a limit', async () => {
		const w = await mountOps()
		expect(
			w.vm.budgetUsageLabel({
				status: { tokens: { used: 5, limit: 50, percent: 10 } },
			}),
		).toBe('5 / 50 tokens (10%)')
		expect(w.vm.budgetUsageLabel({ tokenLimit: 900 })).toBe('Limit: 900 tokens')
		expect(w.vm.budgetUsageLabel({ eurLimit: 20 })).toBe('Limit: €20')
		expect(w.vm.budgetUsageLabel({ status: { tokens: {} } })).toBe(
			'No limit configured',
		)
	})

	it('opens the form for a new or an existing budget and reloads after a save', async () => {
		const w = await mountOps()
		w.vm.openEditBudget({ id: 'b1' })
		expect([w.vm.editingBudget, w.vm.showBudgetForm]).toEqual([
			{ id: 'b1' },
			true,
		])
		w.vm.openCreateBudget()
		expect(w.vm.editingBudget).toBeNull()
		budgets.listBudgets.mockClear()
		await w.vm.onBudgetSaved()
		expect(budgets.listBudgets).toHaveBeenCalledTimes(1)
	})

	it('deletes a budget, or says it could not', async () => {
		const w = await mountOps()
		await w.vm.removeBudget({ id: 'b1' })
		expect(budgets.deleteBudget).toHaveBeenCalledWith('b1')
		expect(toasts).toContainEqual(['success', 'Budget deleted.'])
		budgets.deleteBudget.mockRejectedValueOnce(new Error('x'))
		await w.vm.removeBudget({ id: 'b1' })
		expect(toasts).toContainEqual(['error', 'Could not delete the budget.'])
	})
})

describe('TenantOps model policies', () => {
	it('summarises a policy, failing closed when nothing is allowed', async () => {
		const w = await mountOps()
		expect(w.vm.policySummary({})).toBe('No providers allowed (fail closed).')
		expect(
			w.vm.policySummary({
				allowed: [
					{ provider: 'openai', models: ['gpt-a', 'gpt-b'] },
					{ provider: 'local' },
				],
				defaultModel: 'gpt-a',
				requireNoTraining: true,
			}),
		).toBe(
			'openai: gpt-a, gpt-b · local — default: gpt-a · only providers that never train on our data',
		)
	})

	it('edits a policy as text, and closes the editor on a second toggle', async () => {
		const w = await mountOps()
		const p = {
			id: 'p1',
			allowed: [
				{ provider: 'openai', models: ['m1'] },
				{ provider: 'mistral', models: [] },
			],
			defaultModel: 'm1',
		}
		w.vm.togglePolicyEdit(p)
		expect(w.vm.policyDraft).toEqual({
			allowedText: 'openai: m1\nmistral',
			defaultModel: 'm1',
			requireNoTraining: false,
			fallbacks: [],
		})
		expect(w.vm.editingPolicyId).toBe('p1')
		expect(w.vm.refusedProviders).toEqual(['mistral'])
		w.vm.togglePolicyEdit(p)
		expect(w.vm.editingPolicyId).toBeNull()
		w.vm.togglePolicyEdit({ id: 'p2' })
		expect(w.vm.policyDraft.allowedText).toBe('')
	})

	it('saves the parsed allowlist and reloads', async () => {
		const w = await mountOps()
		w.vm.policyDraft = {
			allowedText: ' openai: a, b ,\n\nlocal\n',
			defaultModel: '',
			requireNoTraining: true,
			fallbacks: [
				{ provider: ' local ', model: 'm' },
				{ provider: '', model: '' },
			],
		}
		policy.listModelPoliciesWithDataUse.mockClear()
		await w.vm.savePolicy({ id: 'p1' })
		expect(policy.updateModelPolicy).toHaveBeenCalledWith('p1', {
			allowed: [
				{ provider: 'openai', models: ['a', 'b'] },
				{ provider: 'local', models: [] },
			],
			defaultModel: null,
			requireNoTraining: true,
			fallbackChain: [{ provider: 'local', model: 'm' }],
		})
		expect(policy.listModelPoliciesWithDataUse).toHaveBeenCalledTimes(1)
		expect(w.vm.policySaving).toBe(false)
	})

	it('shows why a policy could not be saved', async () => {
		const w = await mountOps()
		policy.updateModelPolicy.mockRejectedValueOnce({
			response: { data: { error: 'Invalid model' } },
		})
		await w.vm.savePolicy({ id: 'p1' })
		policy.updateModelPolicy.mockRejectedValueOnce({})
		await w.vm.savePolicy({ id: 'p1' })
		expect(toasts).toEqual([
			['error', 'Invalid model'],
			['error', 'Could not save the model policy.'],
		])
	})

	it('edits the fallback chain in order and shows a refused entry', async () => {
		const w = await mountOps()
		const stored = {
			id: 'p1',
			allowed: [{ provider: 'ollama' }],
			fallbackChain: [{ provider: 'ollama', model: 'a' }],
		}
		w.vm.modelPolicies = [stored]
		w.vm.togglePolicyEdit(stored)
		w.vm.addDraftFallback()
		w.vm.policyDraft.fallbacks[1].provider = 'openai'
		w.vm.policyDraft.fallbacks[1].model = 'gpt'
		w.vm.moveDraftFallback(1, -1)
		expect(w.vm.policyDraft.fallbacks.map((row) => row.provider)).toEqual([
			'openai',
			'ollama',
		])

		policy.updateModelPolicy.mockRejectedValueOnce({
			response: {
				data: { error: 'This fallback is not allowed by the model policy.' },
			},
		})
		await w.vm.savePolicy({ id: 'p1' })
		expect(policy.updateModelPolicy).toHaveBeenLastCalledWith(
			'p1',
			expect.objectContaining({
				fallbackChain: [
					{ provider: 'openai', model: 'gpt' },
					{ provider: 'ollama', model: 'a' },
				],
			}),
		)
		expect(w.vm.policyRefusal).toBe(
			'This fallback is not allowed by the model policy.',
		)
		await w.vm.$nextTick()
		expect(
			w
				.findAllComponents({ name: 'NcNoteCard' })
				.some((card) => card.attributes('type') === 'error'),
		).toBe(true)

		w.vm.removeDraftFallback(0)
		expect(w.vm.policyDraft.fallbacks).toEqual([
			{ provider: 'ollama', model: 'a' },
		])
		expect(
			w.vm.policySummary({
				allowed: [{ provider: 'ollama' }],
				fallbackChain: [{ provider: 'ollama', model: 'a' }],
			}),
		).toContain('fallbacks: ollama/a')
	})
})

describe('TenantOps access review', () => {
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

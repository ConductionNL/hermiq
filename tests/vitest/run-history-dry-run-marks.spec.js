/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The run history marks a dry-run or replay entry as such and shows the
 * redacted arguments of a would-have-called step.
 *
 * @spec openspec/specs/agent-management-ui/spec.md#requirement-run-history-view-mvp
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('@nextcloud/event-bus', () => ({
	emit: vi.fn(),
	subscribe: vi.fn(),
	unsubscribe: vi.fn(),
}))
vi.mock('../../src/api/agents.js', () => ({
	getRunTrace: vi.fn(),
	listRuns: vi.fn(),
	replayRun: vi.fn(),
	runScheduleNow: vi.fn(),
}))
const scheduleStore = { registerObjectType: vi.fn(), fetchCollection: vi.fn() }
vi.mock('../../src/store/store.js', () => ({
	useScheduleStore: () => scheduleStore,
}))

const agents = await import('../../src/api/agents.js')
const { default: History } =
	await import('../../src/widgets/AgentRunHistoryWidget.vue')

const t = (app, text) => text

/**
 * Mount the run history for agent a1 and let it load.
 *
 * @return {Promise<object>} The wrapper.
 */
async function mountHistory() {
	const w = mount(History, {
		global: {
			mocks: {
				t,
				$route: { params: { id: 'a1' } },
				$router: { push: vi.fn() },
			},
			stubs: { Replay: true },
		},
	})
	await flushPromises()
	return w
}

beforeEach(() => {
	vi.clearAllMocks()
	scheduleStore.fetchCollection.mockResolvedValue([{ id: 's1', agentId: 'a1' }])
})

describe('the run history marks', () => {
	it('marks a dry run and a replay, and leaves a real run unmarked', async () => {
		agents.listRuns.mockResolvedValue([
			{ id: 'r1', status: 'ok' },
			{ id: 'r2', status: 'ok', dryRun: true },
			{ id: 'r3', status: 'ok', dryRun: true, replayOf: 'r1' },
		])
		const w = await mountHistory()
		const rows = w.findAll('tbody tr')
		expect(rows[0].find('[data-testid="run-mark"]').exists()).toBe(false)
		expect(rows[1].find('[data-testid="run-mark"]').text()).toBe('Dry run')
		expect(rows[2].find('[data-testid="run-mark"]').text()).toBe('Replay')
	})
})

describe('the arguments of a would-have-called step', () => {
	beforeEach(() => {
		agents.listRuns.mockResolvedValue([{ id: 'r1', status: 'ok', dryRun: true }])
	})

	it('shows them next to the step name, and only on that outcome', async () => {
		agents.getRunTrace.mockResolvedValueOnce({
			steps: [
				{
					seq: 1,
					type: 'tool',
					name: 'send_mail',
					outcome: 'would-have-called',
					arguments: { to: '[redacted]', subject: 'Hello' },
				},
				{
					seq: 2,
					type: 'tool',
					name: 'search',
					outcome: 'ok',
					arguments: { q: 'x' },
				},
			],
		})
		const w = await mountHistory()
		await w
			.findAllComponents({ name: 'NcButton' })
			.find((b) => b.text().includes('Details'))
			.vm.$emit('click')
		await flushPromises()
		const shown = w.findAll('[data-testid="step-arguments"]')
		expect(shown).toHaveLength(1)
		expect(shown[0].text()).toBe('{"to":"[redacted]","subject":"Hello"}')
	})

	it('shows nothing for a would-have-called step without arguments', () => {
		const vm = mount(History, {
			global: {
				mocks: { t, $route: { params: { id: 'a1' } } },
				stubs: { Replay: true },
			},
		}).vm
		expect(vm.stepArguments({ outcome: 'would-have-called' })).toBe('')
		expect(
			vm.stepArguments({ outcome: 'would-have-called', arguments: null }),
		).toBe('')
	})
})

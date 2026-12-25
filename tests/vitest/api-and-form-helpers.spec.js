/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The small shared helpers the API modules, the chat page and the settings
 * blocks build on: list envelopes, the goal line, the retrieval tier read,
 * the run-concurrency calls, the settings-call mixin, the reset-on-open and
 * agent-modal mixins and the organisation picker.
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const axiosGet = vi.fn()
const axiosPut = vi.fn()

vi.mock('@nextcloud/axios', () => ({
	default: {
		get: (...args) => axiosGet(...args),
		put: (...args) => axiosPut(...args),
	},
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => '/index.php' + path }))

const { listOrResults, listOrNestedResults, githubSearchParams } =
	await import('../../src/api/listEnvelope.js')
const { goalLine } = await import('../../src/views/chatGoalLine.js')
const { getRetrievalTier } = await import('../../src/api/retrievalTier.js')
const { getRunConcurrency, setRunConcurrency } =
	await import('../../src/api/runConcurrency.js')
const { settingsCall } =
	await import('../../src/components/settings/settingsCall.js')
const { resetOnOpen } = await import('../../src/modals/resetOnOpen.js')
const { agentModalTarget, loadWhenShown } =
	await import('../../src/dialogs/agentModalTarget.js')
const { organisationPicker } = await import('../../src/utils/organisationPicker.js')

beforeEach(() => {
	axiosGet.mockReset()
	axiosPut.mockReset()
})

describe('listEnvelope', () => {
	it('reads a bare list, a results envelope and nothing else', () => {
		expect(listOrResults([1, 2])).toEqual([1, 2])
		expect(listOrResults({ results: [3] })).toEqual([3])
		expect(listOrResults({ results: 'x' })).toEqual([])
		expect(listOrResults(null)).toEqual([])
		expect(listOrResults(undefined)).toEqual([])
	})

	it("also reads OpenRegister's nested data.results envelope", () => {
		expect(listOrNestedResults([1])).toEqual([1])
		expect(listOrNestedResults({ results: [2] })).toEqual([2])
		expect(listOrNestedResults({ data: { results: [3] } })).toEqual([3])
		expect(listOrNestedResults({ data: { results: 'x' } })).toEqual([])
		expect(listOrNestedResults(null)).toEqual([])
	})

	it('puts only the given search term and credential in the query', () => {
		expect(githubSearchParams('', null)).toEqual({})
		expect(githubSearchParams('repo', null)).toEqual({ q: 'repo' })
		expect(githubSearchParams('', 'c1')).toEqual({ credentialId: 'c1' })
		expect(githubSearchParams('repo', 'c1')).toEqual({
			q: 'repo',
			credentialId: 'c1',
		})
	})
})

describe('goalLine', () => {
	it('is empty without a goal', () => {
		expect(goalLine(null)).toBe('')
		expect(goalLine(undefined)).toBe('')
	})

	it('says how an ended goal ended', () => {
		expect(goalLine({ status: 'stopped', statement: 'ship' })).toBe(
			'Goal stopped: ship',
		)
		expect(goalLine({ status: 'reached', statement: 'ship' })).toBe(
			'Goal reached: ship',
		)
		expect(goalLine({ status: 'exhausted', statement: 'ship' })).toBe(
			'Turn limit used: ship',
		)
	})

	it('describes an active goal with its turns, blocked flag and last check', () => {
		expect(
			goalLine({
				status: 'active',
				statement: 'ship',
				turnsUsed: 2,
				maxTurns: 5,
			}),
		).toBe('Goal: ship, turn 2 of 5')
		expect(
			goalLine({
				status: 'active',
				statement: 'ship',
				turnsUsed: 3,
				maxTurns: 5,
				blocked: true,
				lastCheckResult: { summary: 'tests red' },
			}),
		).toBe('Goal: ship, turn 3 of 5, blocked, last check: tests red')
	})

	it('falls back to zero turns of ten and an empty statement', () => {
		expect(goalLine({ status: 'active' })).toBe('Goal: , turn 0 of 10')
	})
})

describe('getRetrievalTier', () => {
	it('returns the tier of the settings read-out', async () => {
		axiosGet.mockResolvedValue({
			data: { retrievalTier: { tier: 'hybrid', reason: 'ok' } },
		})
		expect(await getRetrievalTier()).toEqual({ tier: 'hybrid', reason: 'ok' })
		expect(axiosGet).toHaveBeenCalledWith('/index.php/apps/hermiq/api/settings')
	})

	it('is null when the tier is missing, malformed or the read fails', async () => {
		axiosGet.mockResolvedValue({ data: {} })
		expect(await getRetrievalTier()).toBeNull()
		axiosGet.mockResolvedValue({ data: { retrievalTier: { tier: 3 } } })
		expect(await getRetrievalTier()).toBeNull()
		axiosGet.mockResolvedValue({ data: null })
		expect(await getRetrievalTier()).toBeNull()
		axiosGet.mockRejectedValue(new Error('down'))
		expect(await getRetrievalTier()).toBeNull()
	})
})

describe('run concurrency', () => {
	it('reads the limits in force', async () => {
		const limits = { maxParallel: 4, maxParallelPerOrganisation: 2, maximum: 16 }
		axiosGet.mockResolvedValue({ data: limits })
		expect(await getRunConcurrency()).toEqual(limits)
		expect(axiosGet).toHaveBeenCalledWith(
			'/index.php/apps/hermiq/api/settings/run-concurrency',
		)
	})

	it('stores new limits and returns what the server answers', async () => {
		const limits = { maxParallel: 6, maxParallelPerOrganisation: 3, maximum: 16 }
		axiosPut.mockResolvedValue({ data: limits })
		expect(await setRunConcurrency(6, 3)).toEqual(limits)
		expect(axiosPut).toHaveBeenCalledWith(
			'/index.php/apps/hermiq/api/settings/run-concurrency',
			{ maxParallel: 6, maxParallelPerOrganisation: 3 },
		)
	})
})

describe('settingsCall mixin', () => {
	/**
	 * A stand-in component: the mixin's state and methods bound to one object.
	 *
	 * @return {object} The component.
	 */
	function component() {
		const c = { ...settingsCall.data(), load: vi.fn(), t: (app, text) => text }
		for (const [name, fn] of Object.entries(settingsCall.methods)) {
			c[name] = fn.bind(c)
		}
		return c
	}

	it('starts loading, idle and without an error, and loads on create', () => {
		const c = component()
		expect(c).toMatchObject({ loading: true, busy: false, error: '' })
		settingsCall.created.call(c)
		expect(c.load).toHaveBeenCalledTimes(1)
	})

	it('raises the flag during the call and drops it afterwards', async () => {
		const c = component()
		c.error = 'old'
		let during
		await c.withFlag('busy', async () => {
			during = { busy: c.busy, error: c.error }
		})
		expect(during).toEqual({ busy: true, error: '' })
		expect(c.busy).toBe(false)
	})

	it('shows a failure in place and still drops the flag', async () => {
		const c = component()
		await c.withFlag('loading', async () => {
			throw Object.assign(new Error('boom'), {
				response: { data: { error: 'server says no' } },
			})
		})
		expect(c.error).toBe('server says no')
		expect(c.loading).toBe(false)
	})

	it('words an error by server message, then error message, then a default', () => {
		const c = component()
		expect(
			c.messageFor({ response: { data: { error: 'a' } }, message: 'b' }),
		).toBe('a')
		expect(c.messageFor({ message: 'b' })).toBe('b')
		expect(c.messageFor({})).toBe('Unknown error')
		expect(c.messageFor(null)).toBe('Unknown error')
	})
})

describe('dialog mixins', () => {
	it('resets the form only when the dialog opens', () => {
		const c = { resetForm: vi.fn() }
		resetOnOpen.watch.show.call(c, false)
		expect(c.resetForm).not.toHaveBeenCalled()
		resetOnOpen.watch.show.call(c, true)
		expect(c.resetForm).toHaveBeenCalledTimes(1)
		expect(resetOnOpen.props.show.default).toBe(false)
	})

	it('resolves the agent from the prop, else the route, else empty', () => {
		const resolve = agentModalTarget.computed.resolvedAgentId
		expect(
			resolve.call({ agentId: 'a1', $route: { params: { id: 'r1' } } }),
		).toBe('a1')
		expect(resolve.call({ agentId: '', $route: { params: { id: 'r1' } } })).toBe(
			'r1',
		)
		expect(resolve.call({ agentId: '', $route: { params: {} } })).toBe('')
		expect(resolve.call({ agentId: '' })).toBe('')
	})

	it('loads each time the dialog is shown, also when mounted open', () => {
		const watcher = loadWhenShown.watch.show
		expect(watcher.immediate).toBe(true)
		const c = { load: vi.fn() }
		watcher.handler.call(c, false)
		expect(c.load).not.toHaveBeenCalled()
		watcher.handler.call(c, true)
		expect(c.load).toHaveBeenCalledTimes(1)
	})
})

describe('organisationPicker', () => {
	/**
	 * A stand-in component for the picker's computed properties.
	 *
	 * @param {Array<object>} organisations The organisations.
	 * @param {string} selectedOrg The selected id.
	 * @return {object} The component.
	 */
	function component(organisations, selectedOrg) {
		const mixin = organisationPicker('reload')
		const c = { organisations, selectedOrg, reload: vi.fn() }
		Object.defineProperty(c, 'orgOptions', {
			get: mixin.computed.orgOptions.bind(c),
		})
		Object.defineProperty(c, 'orgOption', {
			get: mixin.computed.orgOption.get.bind(c),
			set: mixin.computed.orgOption.set.bind(c),
		})
		return c
	}

	const orgs = [{ id: 'o1', label: 'One' }, { id: 'o2' }]

	it('offers the organisations by label, falling back to the id', () => {
		expect(component(orgs, 'o1').orgOptions).toEqual([
			{ label: 'One', value: 'o1' },
			{ label: 'o2', value: 'o2' },
		])
	})

	it('selects the chosen organisation, else the first', () => {
		expect(component(orgs, 'o2').orgOption).toEqual({ label: 'o2', value: 'o2' })
		expect(component(orgs, 'nope').orgOption).toEqual({
			label: 'One',
			value: 'o1',
		})
		expect(component([], '').orgOption).toBeUndefined()
	})

	it('stores the chosen id and reloads, also when the selection is cleared', () => {
		const c = component(orgs, 'o1')
		c.orgOption = { label: 'o2', value: 'o2' }
		expect(c.selectedOrg).toBe('o2')
		expect(c.reload).toHaveBeenCalledTimes(1)
		c.orgOption = null
		expect(c.selectedOrg).toBe('')
		expect(c.reload).toHaveBeenCalledTimes(2)
	})
})

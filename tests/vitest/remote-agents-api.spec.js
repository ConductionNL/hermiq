/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The remote agents API helper (flows-hand-off-and-wait): the routes it calls,
 * what it sends, and how it reads the lists back.
 *
 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/remote-agents/spec.md#requirement-an-admin-registers-a-remote-agent-through-an-integriq-source-req-a2a-001
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const axios = vi.hoisted(() => ({
	get: vi.fn(),
	post: vi.fn(),
	put: vi.fn(),
	delete: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => ({ default: axios }))

const {
	deleteRemoteAgent,
	listIntegriqSources,
	listRemoteAgents,
	registerRemoteAgent,
	updateRemoteAgent,
} = await import('../../src/api/remoteAgents.js')

beforeEach(() => {
	for (const fn of Object.values(axios)) {
		fn.mockReset()
	}
})

describe('remote agents API', () => {
	it('lists the registered remote agents, and an empty list for an unexpected answer', async () => {
		axios.get.mockResolvedValueOnce({
			data: { results: [{ id: 'a' }, { id: 'b' }] },
		})
		expect(await listRemoteAgents()).toEqual([{ id: 'a' }, { id: 'b' }])
		expect(axios.get).toHaveBeenCalledWith(
			'/index.php/apps/hermiq/api/remote-agents',
		)

		axios.get.mockResolvedValueOnce({ data: { results: 'nope' } })
		expect(await listRemoteAgents()).toEqual([])
		axios.get.mockResolvedValueOnce({ data: null })
		expect(await listRemoteAgents()).toEqual([])
	})

	it('registers a remote agent by posting the fields and returns the stored one', async () => {
		const fields = {
			name: 'Intake',
			slug: 'intake',
			description: 'Takes requests',
			source: 'src-1',
		}
		axios.post.mockResolvedValue({ data: { id: 'a', enabled: false } })

		expect(await registerRemoteAgent(fields)).toEqual({
			id: 'a',
			enabled: false,
		})
		expect(axios.post).toHaveBeenCalledWith(
			'/index.php/apps/hermiq/api/remote-agents',
			fields,
		)
	})

	it('updates a remote agent at its own address, with the id escaped', async () => {
		axios.put.mockResolvedValue({ data: { id: 'a/b', enabled: true } })

		expect(await updateRemoteAgent('a/b', { enabled: true })).toEqual({
			id: 'a/b',
			enabled: true,
		})
		expect(axios.put).toHaveBeenCalledWith(
			'/index.php/apps/hermiq/api/remote-agents/a%2Fb',
			{ enabled: true },
		)
	})

	it('removes a remote agent at its own address', async () => {
		axios.delete.mockResolvedValue({})

		await deleteRemoteAgent('a b')

		expect(axios.delete).toHaveBeenCalledWith(
			'/index.php/apps/hermiq/api/remote-agents/a%20b',
		)
	})

	it('lists the integriq sources by id and name, asking for up to 200', async () => {
		axios.get.mockResolvedValue({
			data: {
				results: [
					{ id: 's1', name: 'Zaaksysteem' },
					{ '@self': { id: 's2' }, title: 'Archief' },
					{ uuid: 's3' },
					{ name: 'No id' },
				],
			},
		})

		expect(await listIntegriqSources()).toEqual([
			{ id: 's1', label: 'Zaaksysteem' },
			{ id: 's2', label: 'Archief' },
			{ id: 's3', label: 's3' },
		])
		expect(axios.get).toHaveBeenCalledWith(
			'/index.php/apps/openregister/api/objects/integriq/source',
			{
				params: { _limit: 200 },
			},
		)
	})

	it('lists no integriq sources when the answer has no results', async () => {
		axios.get.mockResolvedValue({ data: {} })

		expect(await listIntegriqSources()).toEqual([])
	})
})

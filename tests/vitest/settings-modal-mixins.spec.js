/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * What the settings dialogs share: reloading when opened, reading the broker
 * credentials and listing the GitHub ones as choices.
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const axiosGet = vi.fn()

vi.mock('@nextcloud/axios', () => ({
	default: { get: (...args) => axiosGet(...args) },
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => '/index.php' + path }))

const { reloadOnOpen, brokerCredentials, githubCredentialChoices } =
	await import('../../src/modals/settingsModalMixins.js')

beforeEach(() => {
	axiosGet.mockReset()
})

describe('reloadOnOpen', () => {
	it('loads when the dialog becomes visible, not when it closes', () => {
		const c = { load: vi.fn() }
		reloadOnOpen.watch.show.call(c, false)
		expect(c.load).not.toHaveBeenCalled()
		reloadOnOpen.watch.show.call(c, true)
		expect(c.load).toHaveBeenCalledTimes(1)
	})

	it('loads on mount only when it is mounted already open', () => {
		const closed = { show: false, load: vi.fn() }
		reloadOnOpen.mounted.call(closed)
		expect(closed.load).not.toHaveBeenCalled()
		const open = { show: true, load: vi.fn() }
		reloadOnOpen.mounted.call(open)
		expect(open.load).toHaveBeenCalledTimes(1)
	})
})

describe('brokerCredentials', () => {
	it('reads the credentials and drops the loading flag', async () => {
		axiosGet.mockResolvedValue({ data: { results: [{ id: 'a' }] } })
		const c = { credentials: [], loadingCredentials: false }
		await brokerCredentials.methods.fetchCredentials.call(c)
		expect(axiosGet).toHaveBeenCalledWith(
			'/index.php/apps/openregister/api/credentials',
		)
		expect(c.credentials).toEqual([{ id: 'a' }])
		expect(c.loadingCredentials).toBe(false)
	})

	it('raises the loading flag while it reads', async () => {
		let during
		const c = { credentials: [], loadingCredentials: false }
		axiosGet.mockImplementation(async () => {
			during = c.loadingCredentials
			return { data: {} }
		})
		await brokerCredentials.methods.fetchCredentials.call(c)
		expect(during).toBe(true)
		expect(c.credentials).toEqual([])
	})

	it('leaves an empty list when the read fails', async () => {
		axiosGet.mockImplementation(async () => {
			throw new Error('down')
		})
		const c = { credentials: [{ id: 'old' }], loadingCredentials: false }
		await brokerCredentials.methods.fetchCredentials.call(c)
		expect(c.credentials).toEqual([])
		expect(c.loadingCredentials).toBe(false)
	})
})

describe('githubCredentialChoices', () => {
	it('offers only GitHub credentials, labelled by name else id', () => {
		const c = {
			credentials: [
				{ id: '1', provider: 'github', name: 'Deploy' },
				{ id: '2', provider: 'github' },
				{ id: '3', provider: 'gitlab', name: 'Other' },
			],
		}
		expect(githubCredentialChoices.computed.githubCredentials.call(c)).toEqual([
			{ label: 'Deploy', value: '1' },
			{ label: '2', value: '2' },
		])
	})
})

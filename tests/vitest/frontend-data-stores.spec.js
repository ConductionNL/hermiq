/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The two Pinia stores the frontend reads data through: the generic OpenRegister
 * object store (configure, register a type, fetch) and the settings store (load,
 * save, failure). Each scenario of frontend-data-stores that is about their own
 * behaviour is asserted here, against a stubbed fetch.
 *
 * @spec openspec/specs/frontend-data-stores/spec.md
 */

import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'tok-123' }))

const { useObjectStore } = await import('../../src/store/modules/object.js')
const { useSettingsStore } = await import('../../src/store/modules/settings.js')

/**
 * A fetch stand-in that answers once and records the call.
 *
 * @param {object} answer The answer: ok flag and JSON body, or an error to reject with.
 * @return {Array} The recorded [url, options] calls.
 */
function stubFetch(answer) {
	const calls = []
	vi.stubGlobal('fetch', async (url, options) => {
		calls.push([url, options])
		if (answer.reject) {
			throw answer.reject
		}
		return { ok: answer.ok, json: async () => answer.body }
	})
	return calls
}

beforeEach(() => {
	setActivePinia(createPinia())
	vi.spyOn(console, 'warn').mockImplementation(() => {})
	vi.spyOn(console, 'error').mockImplementation(() => {})
})

afterEach(() => {
	vi.unstubAllGlobals()
	vi.restoreAllMocks()
})

describe('object store', () => {
	it('Store is configured at boot: configure() keeps both base URLs', () => {
		const store = useObjectStore()
		expect(store.baseUrl).toBe('')
		store.configure({
			baseUrl: '/apps/openregister/api/objects',
			schemaBaseUrl: '/apps/openregister/api/schemas',
		})
		expect(store.baseUrl).toBe('/apps/openregister/api/objects')
		expect(store.schemaBaseUrl).toBe('/apps/openregister/api/schemas')
	})

	it('A type is registered: it is recorded and its list starts empty', () => {
		const store = useObjectStore()
		store.registerObjectType('item', 'schema-1', 'register-1')
		expect(store.objectTypes.item).toEqual({
			schema: 'schema-1',
			register: 'register-1',
		})
		expect(store.objects.item).toEqual([])
	})

	it('Fetching an unregistered type warns and returns an empty list without a request', async () => {
		const calls = stubFetch({ ok: true, body: [] })
		const store = useObjectStore()
		store.configure({ baseUrl: '/api/objects', schemaBaseUrl: '/api/schemas' })

		expect(await store.fetchObjects('item')).toEqual([])
		expect(console.warn).toHaveBeenCalledWith(expect.stringContaining('"item"'))
		expect(calls).toEqual([])
	})

	it('Successful fetch carries register, schema and params, sends the request token and keeps the results', async () => {
		const calls = stubFetch({
			ok: true,
			body: { results: [{ id: 'a' }, { id: 'b' }] },
		})
		const store = useObjectStore()
		store.configure({ baseUrl: '/api/objects', schemaBaseUrl: '/api/schemas' })
		store.registerObjectType('item', 'schema-1', 'register-1')

		const result = await store.fetchObjects('item', { limit: 10 })

		const url = new URL(calls[0][0])
		expect(url.searchParams.get('register')).toBe('register-1')
		expect(url.searchParams.get('schema')).toBe('schema-1')
		expect(url.searchParams.get('limit')).toBe('10')
		expect(calls[0][1].headers.requesttoken).toBe('tok-123')
		expect(result).toEqual([{ id: 'a' }, { id: 'b' }])
		expect(store.objects.item).toEqual([{ id: 'a' }, { id: 'b' }])
		expect(store.loading.item).toBe(false)
	})

	it('Network failure logs, returns an empty list and clears loading', async () => {
		stubFetch({ reject: new Error('offline') })
		const store = useObjectStore()
		store.configure({ baseUrl: '/api/objects', schemaBaseUrl: '/api/schemas' })
		store.registerObjectType('item', 'schema-1', 'register-1')

		expect(await store.fetchObjects('item')).toEqual([])
		expect(console.error).toHaveBeenCalled()
		expect(store.loading.item).toBe(false)

		stubFetch({ ok: false, body: {} })
		expect(await store.fetchObjects('item')).toEqual([])
		expect(store.loading.item).toBe(false)
	})
})

describe('settings store', () => {
	it('Settings load stores the object and sets hasOpenRegisters and isAdmin from it', async () => {
		const calls = stubFetch({
			ok: true,
			body: { openregisters: true, isAdmin: true, register: 'hermiq' },
		})
		const store = useSettingsStore()

		const data = await store.fetchSettings()

		expect(calls[0][0]).toBe('/index.php/apps/hermiq/api/settings')
		expect(calls[0][1].headers.requesttoken).toBe('tok-123')
		expect(data).toEqual({
			openregisters: true,
			isAdmin: true,
			register: 'hermiq',
		})
		expect(store.settings).toEqual(data)
		expect(store.hasOpenRegisters).toBe(true)
		expect(store.isAdmin).toBe(true)
		expect(store.loading).toBe(false)
	})

	it('Settings save posts the payload as JSON with the request token and replaces the local settings', async () => {
		const calls = stubFetch({ ok: true, body: { register: 'x', isAdmin: true } })
		const store = useSettingsStore()

		const data = await store.saveSettings({ register: 'x' })

		expect(calls[0][0]).toBe('/index.php/apps/hermiq/api/settings')
		expect(calls[0][1].method).toBe('POST')
		expect(calls[0][1].headers['Content-Type']).toBe('application/json')
		expect(calls[0][1].headers.requesttoken).toBe('tok-123')
		expect(JSON.parse(calls[0][1].body)).toEqual({ register: 'x' })
		expect(data).toEqual({ register: 'x', isAdmin: true })
		expect(store.settings).toEqual(data)
	})

	it('A failing settings request logs, returns null and resets loading', async () => {
		const store = useSettingsStore()

		stubFetch({ reject: new Error('offline') })
		expect(await store.fetchSettings()).toBeNull()
		expect(store.loading).toBe(false)

		stubFetch({ ok: false, body: {} })
		expect(await store.saveSettings({ register: 'x' })).toBeNull()
		expect(store.loading).toBe(false)
		expect(console.error).toHaveBeenCalled()
	})
})

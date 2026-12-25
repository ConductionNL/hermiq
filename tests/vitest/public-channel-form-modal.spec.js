/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * PublicChannelFormModal: the heading, the agent picker bridge, the embed
 * snippets, what opening resets and loads, and what a save validates, stores,
 * announces or refuses.
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const agentStore = { registerObjectType: vi.fn(), fetchCollection: vi.fn() }
const channelStore = { registerObjectType: vi.fn(), saveObject: vi.fn(), errors: {} }

vi.mock('../../src/store/store.js', () => ({
	useAgentStore: () => agentStore,
	usePublicChannelStore: () => channelStore,
}))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (path) => '/index.php' + path,
	generateFilePath: (app, dir, file) => `/apps/${app}/${dir}/${file}`,
}))
vi.mock('@nextcloud/event-bus', () => ({ emit: vi.fn() }))

const { default: Modal } =
	await import('../../src/modals/PublicChannelFormModal.vue')
const { formDialogSlot } = await import('../../src/modals/formDialogSlot.js')
const { channelForm } = await import('../../src/utils/publicChannel.js')

/**
 * The modal's data, computed values and bound methods (its mixin's too) in one context.
 *
 * @param {object} state What the test sets on top of the initial data.
 * @return {object} The context.
 */
function context(state = {}) {
	const ctx = {
		item: null,
		show: false,
		refresh: null,
		close: null,
		$emit: vi.fn(),
		t: (app, text) => text,
		...state,
	}
	Object.assign(ctx, Modal.data.call(ctx), state)
	for (const [name, fn] of Object.entries({
		...formDialogSlot.methods,
		...Modal.methods,
	})) {
		ctx[name] = fn.bind(ctx)
	}
	for (const [name, def] of Object.entries(Modal.computed)) {
		Object.defineProperty(ctx, name, {
			get: (def.get || def).bind(ctx),
			set: def.set ? def.set.bind(ctx) : undefined,
			configurable: true,
		})
	}
	return ctx
}

beforeEach(() => {
	agentStore.registerObjectType.mockReset()
	agentStore.fetchCollection.mockReset()
	channelStore.registerObjectType.mockReset()
	channelStore.saveObject.mockReset()
	channelStore.errors = {}
})

describe('PublicChannelFormModal', () => {
	it('is headed new or edit by whether it has an item', () => {
		expect(context().heading).toBe('New public chat channel')
		expect(context({ item: { uuid: 'c1' } }).heading).toBe(
			'Edit public chat channel',
		)
	})

	it("bridges the picked agent option to the form's agent id", () => {
		const ctx = context()
		ctx.agents = [{ id: 'a1', uuid: 'a1', name: 'Helper', tools: ['x'] }]
		ctx.agentOption = { id: 'a1' }
		expect(ctx.form.agentId).toBe('a1')
		ctx.agentOption = null
		expect(ctx.form.agentId).toBe('')
		expect(ctx.agentOption).toBeNull()
	})

	it('has no embed snippets before a channel exists, nor for an app channel', () => {
		expect(context().snippets).toBeNull()
		expect(
			context({ item: { kind: 'app', channelToken: 'apptoken123456789012' } })
				.snippets,
		).toBeNull()
	})

	it('builds embed snippets for a saved public channel, preferring the one just saved', () => {
		const ctx = context({
			item: { kind: 'website', channelToken: 'oldtoken1234567890' },
		})
		const stored = ctx.snippets
		expect(JSON.stringify(stored)).toContain('oldtoken1234567890')
		ctx.saved = { kind: 'website', channelToken: 'freshtoken123456789' }
		const fresh = JSON.stringify(ctx.snippets)
		expect(fresh).toContain('freshtoken123456789')
		expect(fresh).not.toContain('oldtoken1234567890')
	})

	it('resets the form and loads the agents when it opens, and does nothing when it closes', () => {
		const ctx = context({ item: null })
		ctx.fetchAgents = vi.fn()
		ctx.problems = ['old']
		ctx.saved = { x: 1 }
		Modal.watch.show.call(ctx, false)
		expect(ctx.fetchAgents).not.toHaveBeenCalled()
		expect(ctx.problems).toEqual(['old'])
		Modal.watch.show.call(ctx, true)
		expect(ctx.problems).toEqual([])
		expect(ctx.saved).toBeNull()
		expect(ctx.form).toEqual(channelForm(null))
		expect(ctx.fetchAgents).toHaveBeenCalledTimes(1)
	})

	it('loads the agents on mount only when mounted open', () => {
		const closed = context({ show: false })
		closed.fetchAgents = vi.fn()
		Modal.mounted.call(closed)
		expect(closed.fetchAgents).not.toHaveBeenCalled()
		const open = context({ show: true })
		open.fetchAgents = vi.fn()
		Modal.mounted.call(open)
		expect(open.fetchAgents).toHaveBeenCalledTimes(1)
	})

	it('fetches the agents behind the loading flag', async () => {
		agentStore.fetchCollection.mockResolvedValue([{ id: 'a1' }])
		const ctx = context()
		await ctx.fetchAgents()
		expect(agentStore.registerObjectType).toHaveBeenCalledWith(
			'agent',
			'agent',
			'hermiq',
		)
		expect(ctx.agents).toEqual([{ id: 'a1' }])
		expect(ctx.loadingAgents).toBe(false)
	})

	it('keeps an empty list when the agents are not a list or cannot be read', async () => {
		const ctx = context()
		agentStore.fetchCollection.mockResolvedValue(null)
		await ctx.fetchAgents()
		expect(ctx.agents).toEqual([])
		agentStore.fetchCollection.mockImplementation(async () => {
			throw new Error('down')
		})
		await ctx.fetchAgents()
		expect(ctx.agents).toEqual([])
		expect(ctx.loadingAgents).toBe(false)
	})

	it('refuses to save an invalid form and shows its problems', async () => {
		const ctx = context()
		await ctx.save()
		expect(ctx.problems.length).toBeGreaterThan(0)
		expect(channelStore.saveObject).not.toHaveBeenCalled()
		expect(ctx.saving).toBe(false)
	})

	describe('with a valid form', () => {
		/**
		 * A context whose form passes validation.
		 *
		 * @return {object} The context.
		 */
		function valid() {
			const ctx = context()
			ctx.form = {
				...ctx.form,
				agentId: 'a1',
				name: 'Site chat',
				origins: 'https://example.com',
				kind: 'public',
			}
			ctx.announceSaved = vi.fn()
			ctx.handleClose = vi.fn()
			return ctx
		}

		it('stores a public channel, announces it and keeps the dialog open for the embed code', async () => {
			const ctx = valid()
			ctx.problems = []
			const saved = { kind: 'website', channelToken: 'tok' }
			channelStore.saveObject.mockResolvedValue(saved)
			await ctx.save()
			expect(ctx.problems).toEqual([])
			expect(channelStore.registerObjectType).toHaveBeenCalledWith(
				'agentpublicchannel',
				'agentpublicchannel',
				'hermiq',
			)
			expect(ctx.announceSaved).toHaveBeenCalledWith(saved)
			expect(ctx.handleClose).not.toHaveBeenCalled()
			expect(ctx.saved).toBe(saved)
			expect(ctx.saving).toBe(false)
		})

		it('closes after saving an app channel, which has no embed code', async () => {
			const ctx = valid()
			channelStore.saveObject.mockResolvedValue({ kind: 'app' })
			await ctx.save()
			expect(ctx.problems).toEqual([])
			expect(ctx.announceSaved).toHaveBeenCalledTimes(1)
			expect(ctx.handleClose).toHaveBeenCalledTimes(1)
			expect(ctx.saved).toBeNull()
		})

		it("shows the store's message when the server does not accept the channel", async () => {
			const ctx = valid()
			channelStore.saveObject.mockResolvedValue(null)
			channelStore.errors = {
				agentpublicchannel: { message: 'Origin refused' },
			}
			await ctx.save()
			expect(ctx.problems).toEqual(['Origin refused'])
			expect(ctx.announceSaved).not.toHaveBeenCalled()
			expect(ctx.saving).toBe(false)
		})

		it('falls back to a generic message without a store error', async () => {
			const ctx = valid()
			channelStore.saveObject.mockResolvedValue(null)
			await ctx.save()
			expect(ctx.problems).toEqual(['The server did not accept the channel.'])
		})
	})
})

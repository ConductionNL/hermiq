/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * A row of the chat page's session list: what its meta line says and which actions the
 * owner, a participant and the Archive tab each offer.
 *
 * @spec openspec/specs/session-surface/spec.md
 */

import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@conduction/nextcloud-vue', async () => ({
	CnDialog: (await import('./stubs/nextcloud-vue.js')).CnDialog,
	SAFE_MARKDOWN_DOMPURIFY_CONFIG: {},
	CnIconPicker: { name: 'CnIconPicker', render: () => null },
	CnMarkdownEditor: { name: 'CnMarkdownEditor', render: () => null },
	fromOpenGemeenten: () => [],
	createObjectStore: () => () => ({}),
}))
vi.mock('@nextcloud/auth', () => ({
	getCurrentUser: () => ({ uid: 'me', displayName: 'Me' }),
	getRequestToken: () => 't',
}))
vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
	showSuccess: vi.fn(),
	getFilePickerBuilder: () => ({}),
}))

const store = {
	registerObjectType: vi.fn(),
	fetchCollection: vi.fn(async () => [{ uuid: 'a1', name: 'Helper' }]),
	fetchObject: vi.fn(async () => ({
		uuid: 'a1',
		name: 'Helper',
		views: ['v1'],
		tools: ['t1'],
	})),
	errors: {},
}
vi.mock('../../src/store/store.js', () => ({ useAgentStore: () => store }))
vi.mock('../../src/api/agents.js', () => ({ checkAgentDraft: vi.fn() }))
vi.mock('../../src/api/speech.js', () => ({
	speechCapabilities: vi.fn(async () => ({ available: true })),
}))
vi.mock('../../src/api/chat.js', async (orig) => {
	const real = await orig()
	return {
		ChatStreamError: real.ChatStreamError,
		answerStartFields: vi.fn(),
		archiveSession: vi.fn(async () => ({})),
		bulkSessions: vi.fn(async () => []),
		createSession: vi.fn(),
		getImageAvailability: vi.fn(async () => true),
		getSession: vi.fn(async (uuid) => ({ uuid, title: 'Fresh' })),
		getSessionGoal: vi.fn(async () => null),
		listMessages: vi.fn(async () => ({ results: [], total: 0 })),
		listSessions: vi.fn(),
		restoreSession: vi.fn(async () => ({})),
		sendChatMessage: vi.fn(async () => ({})),
		sendMessageFeedback: vi.fn(async () => ({})),
		stopGoal: vi.fn(),
		streamChatMessage: vi.fn(),
		uploadChatAttachment: vi.fn(),
		warmChat: vi.fn(async () => false),
	}
})

const api = await import('../../src/api/chat.js')
const { default: Chat } = await import('../../src/views/Chat.vue')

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

/**
 * Pick the singular or plural form, filling %n.
 *
 * @param {string} app The app id.
 * @param {string} singular The singular form.
 * @param {string} plural The plural form.
 * @param {number} count The count.
 * @return {string} The filled text.
 */
function n(app, singular, plural, count) {
	return (count === 1 ? singular : plural).replace('%n', String(count))
}

/**
 * Mount the page on the given tab and read, per row, the actions its menu offers.
 *
 * @param {boolean} archived Open the Archive tab.
 * @param {Array<object>} sessions The sessions the list answers with.
 * @return {Promise<Array<Array<string>>>} The action labels of each row, in order.
 */
async function menusOf(archived, sessions) {
	api.listSessions.mockImplementation(async (query) => ({
		results: query.archived === archived ? sessions : [],
		total: sessions.length,
		truncated: false,
	}))
	const wrapper = shallowMount(Chat, {
		global: {
			mocks: { t, n },
			components: {
				NcActions: { render: () => null },
				NcActionButton: { render: () => null },
			},
			renderStubDefaultSlot: true,
		},
	})
	await flushPromises()
	if (archived) {
		await wrapper.vm.setArchiveTab(true)
		await flushPromises()
	}
	return wrapper
		.findAll('.chat-page__row')
		.map((row) =>
			row
				.findAll('nc-action-button-stub')
				.map((button) => button.text().replace(/\s+/g, ' ').trim()),
		)
}

/**
 * Mount the page on the Active tab and read each row's origin icon, title and meta line.
 *
 * @param {Array<object>} sessions The sessions the list answers with.
 * @return {Promise<Array<object>>} Per row: the icon tag, the title and the meta text.
 */
async function rowsOf(sessions) {
	api.listSessions.mockImplementation(async (query) => ({
		results: query.archived ? [] : sessions,
		total: sessions.length,
		truncated: false,
	}))
	const wrapper = shallowMount(Chat, {
		global: {
			mocks: { t, n },
			components: {
				NcActions: { render: () => null },
				NcActionButton: { render: () => null },
			},
		},
	})
	await flushPromises()
	return wrapper.findAll('.chat-page__row').map((row) => ({
		icon: row.find('.chat-page__row-icon').element.firstElementChild.tagName,
		title: row.find('strong').text(),
		meta: row.find('.chat-page__row-meta').text(),
	}))
}

/**
 * Mount the page with no sessions and let its opening loads settle.
 *
 * @param {boolean} [attach] Attach the page to the document, so focus is real.
 * @return {Promise<object>} The wrapper.
 */
async function mountPage(attach = false) {
	api.listSessions.mockImplementation(async () => ({
		results: [],
		total: 0,
		truncated: false,
	}))
	const wrapper = shallowMount(Chat, {
		attachTo: attach ? document.body : undefined,
		global: {
			mocks: { t, n },
			components: {
				NcActions: { render: () => null },
				NcActionButton: { render: () => null },
			},
			renderStubDefaultSlot: true,
		},
	})
	await flushPromises()
	return wrapper
}

beforeEach(() => {
	vi.clearAllMocks()
	store.errors = {}
})

describe('the session row action menu (session-surface)', () => {
	// @spec openspec/specs/session-surface/spec.md#scenario-acting-on-an-own-session
	it('offers Continue, Archive session and Delete session to the owner of an active session', async () => {
		const [owner] = await menusOf(false, [{ uuid: 's1', title: 'WOZ' }])

		expect(owner).toContain('Continue')
		expect(owner).toContain('Archive session')
		expect(owner).toContain('Delete session')
		expect(owner).not.toContain('Restore session')
	})

	// @spec openspec/specs/session-surface/spec.md#scenario-acting-on-an-archived-session
	it('offers Restore session in place of Archive session on the Archive tab', async () => {
		const [archivedRow] = await menusOf(true, [
			{ uuid: 'a1', title: 'Old test' },
		])

		expect(archivedRow).toContain('Restore session')
		expect(archivedRow).not.toContain('Archive session')
	})

	// @spec openspec/specs/session-surface/spec.md#scenario-a-participant-opens-the-menu
	it('offers a participant Continue only, with no Archive, Restore or Delete', async () => {
		const [participant] = await menusOf(false, [
			{ uuid: 's3', title: 'Shared', role: 'participant' },
		])

		expect(participant).toContain('Continue')
		expect(participant).not.toContain('Archive session')
		expect(participant).not.toContain('Restore session')
		expect(participant).not.toContain('Delete session')
	})

	// @spec openspec/specs/session-surface/spec.md#scenario-reading-the-session-list
	it('shows the origin icon, the title and the agent name followed by the time on a row', async () => {
		const [row] = await rowsOf([
			{
				uuid: 's1',
				title: 'WOZ',
				agentId: 'a1',
				updated: new Date(Date.now() - 10000).toISOString(),
			},
		])

		expect(row.icon).toBe('CREATION-STUB')
		expect(row.title).toBe('WOZ')
		expect(row.meta).toBe('Helper \u00b7 Just now')
	})

	// @spec openspec/specs/session-surface/spec.md#scenario-the-agent-has-been-deleted
	it("shows only the time when the row's agent is not in the loaded agent list", async () => {
		const [row] = await rowsOf([
			{
				uuid: 's2',
				title: 'Budget',
				agentId: 'gone',
				updated: new Date(Date.now() - 10000).toISOString(),
			},
		])

		expect(row.meta).toBe('Just now')
	})

	// @spec openspec/specs/session-surface/spec.md#scenario-no-session-selected
	it('shows the Start a session empty state while no session is selected, and not once one is', async () => {
		const wrapper = await mountPage()

		const surface = wrapper.find('[data-testid="chat-start-surface"]')
		expect(surface.exists()).toBe(true)
		expect(surface.find('h3').text()).toBe('Start a session')

		wrapper.vm.activeSession = { uuid: 's1', title: 'WOZ' }
		await flushPromises()
		expect(wrapper.find('[data-testid="chat-start-surface"]').exists()).toBe(
			false,
		)
	})

	// @spec openspec/specs/session-surface/spec.md#scenario-no-session-is-open
	it('moves focus to the first agent card and scrolls to the top when New session is used with no session open', async () => {
		const wrapper = await mountPage(true)
		const surface = wrapper.find('.chat-page__empty').element
		const card = document.createElement('button')
		card.className = 'agent-selector__card-button'
		const wrap = document.createElement('div')
		wrap.className = 'agent-selector__card'
		wrap.appendChild(card)
		surface.appendChild(wrap)
		surface.scrollTop = 120

		wrapper.vm.newSession()
		await flushPromises()

		expect(surface.scrollTop).toBe(0)
		expect(document.activeElement).toBe(card)
		wrapper.unmount()
	})
})

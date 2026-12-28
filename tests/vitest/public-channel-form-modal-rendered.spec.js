/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * PublicChannelFormModal as rendered (delivery-public-web-chat): which fields a
 * website channel and an app channel show, the hint when no agent without tools
 * exists, the problems card, and the embed snippets with a Done button once a
 * website channel is saved.
 *
 * @spec openspec/changes/delivery-public-web-chat/specs/public-chat-channel/spec.md#requirement-an-organisation-admin-declares-a-public-chat-channel-req-pubchat-001
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const agentStore = {
	registerObjectType: vi.fn(),
	fetchCollection: vi.fn(),
}
const channelStore = {
	registerObjectType: vi.fn(),
	saveObject: vi.fn(),
	errors: {},
}

vi.mock('../../src/store/store.js', () => ({
	useAgentStore: () => agentStore,
	usePublicChannelStore: () => channelStore,
}))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (path) => '/index.php' + path,
	generateFilePath: (app, dir, file) => `/apps/${app}/${dir}/${file}`,
}))
vi.mock('@nextcloud/event-bus', () => ({ emit: vi.fn() }))

const TOKEN = 'abcdefghijklmnop1234'

const { default: Modal } =
	await import('../../src/modals/PublicChannelFormModal.vue')

/**
 * Mount the dialog open and wait for the agent list.
 *
 * @param {object} props The props besides `show`.
 * @return {Promise<object>} The wrapper.
 */
async function dialog(props = {}) {
	const wrapper = mount(Modal, {
		props: { show: true, item: null, ...props },
		global: { mocks: { t: (app, text) => text } },
	})
	await flushPromises()
	return wrapper
}

/**
 * The labels of the stand-in fields of one kind.
 *
 * @param {object} wrapper The wrapper.
 * @param {string} tag The stand-in tag, such as `nc-textarea`.
 * @return {string[]} Their labels.
 */
function labels(wrapper, tag) {
	return wrapper.findAll(tag).map((field) => field.attributes('data-label'))
}

beforeEach(() => {
	agentStore.fetchCollection.mockReset()
	agentStore.fetchCollection.mockResolvedValue([])
	agentStore.registerObjectType.mockReset()
	channelStore.saveObject.mockReset()
})

describe('PublicChannelFormModal as rendered', () => {
	it('shows the origins for a website channel and no channel key', async () => {
		const wrapper = await dialog()

		expect(wrapper.vm.form.kind).toBe('website')
		expect(labels(wrapper, 'nc-textarea')).toContain(
			'Allowed origins, one per line',
		)
		expect(labels(wrapper, 'nc-textfield')).not.toContain('Channel key')
	})

	it('shows the channel key instead of the origins for an app channel', async () => {
		const wrapper = await dialog({
			item: { kind: 'app', channelKey: 'app:portaliq:wonen' },
		})

		expect(labels(wrapper, 'nc-textfield')).toContain('Channel key')
		expect(labels(wrapper, 'nc-textarea')).not.toContain(
			'Allowed origins, one per line',
		)
	})

	it('hints that no agent without tools exists when there is none', async () => {
		const wrapper = await dialog()

		expect(wrapper.text()).toContain('No agent without tools exists yet.')
	})

	it('has no embed snippets or Done button for an unsaved channel', async () => {
		const wrapper = await dialog()

		expect(wrapper.vm.snippets).toBeNull()
		expect(wrapper.find('#public-channel-script').exists()).toBe(false)
		expect(wrapper.find('.public-channel-form__actions').exists()).toBe(true)
	})

	it('lists the problems of a refused save in an error card', async () => {
		const wrapper = await dialog()
		await wrapper.setData({
			problems: ['Pick an agent.', 'Give the channel a name.'],
		})

		const items = wrapper.findAll('li').map((li) => li.text())
		expect(items).toEqual(['Pick an agent.', 'Give the channel a name.'])
	})

	it('shows the script and iframe snippets and a Done button once a website channel is saved', async () => {
		const wrapper = await dialog()
		await wrapper.setData({ saved: { kind: 'website', channelToken: TOKEN } })

		expect(wrapper.find('#public-channel-script').element.value).toContain(TOKEN)
		expect(wrapper.find('#public-channel-iframe').element.value).toContain(
			`/index.php/apps/hermiq/public/${TOKEN}`,
		)
		expect(labels(wrapper, 'nc-textfield')).toEqual([])
		expect(wrapper.text()).toContain('Done')
	})

	it('shows no snippets for a token that is not well formed', async () => {
		const wrapper = await dialog()
		await wrapper.setData({ saved: { kind: 'website', channelToken: 'short' } })

		expect(wrapper.vm.snippets).toBeNull()
	})

	it('shows no snippets after saving an app channel', async () => {
		const wrapper = await dialog()
		await wrapper.setData({ saved: { kind: 'app', channelKey: 'app:x' } })

		expect(wrapper.find('#public-channel-script').exists()).toBe(false)
	})
})

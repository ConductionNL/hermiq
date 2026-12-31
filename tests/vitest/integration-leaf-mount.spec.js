/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * src/integration-leaf.js: the agent leaf registered with the integration
 * registry, and its mount/unmount hand-off that roots a Vue 3 app per host
 * element, picking the chat or the run widget by surface.
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { beforeAll, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'

const registered = []

vi.mock('@conduction/nextcloud-vue/dist/esm/integrations/registry.js', () => ({
	registerIntegration: (descriptor) => registered.push(descriptor),
}))

vi.mock('../../src/components/CnAgentChatTab/CnAgentChatTab.vue', () => ({
	default: {
		name: 'CnAgentChatTab',
		inheritAttrs: false,
		render() {
			return h('div', {
				class: 'chat',
				'data-props': JSON.stringify(this.$attrs),
			})
		},
	},
}))

vi.mock('../../src/components/CnAgentRunsWidget/CnAgentRunsWidget.vue', () => ({
	default: {
		name: 'CnAgentRunsWidget',
		inheritAttrs: false,
		render() {
			return h('div', {
				class: 'runs',
				'data-props': JSON.stringify(this.$attrs),
			})
		},
	},
}))

/**
 * A fresh host-owned element attached to the document.
 *
 * @return {HTMLElement} The element.
 */
function hostElement() {
	const el = document.createElement('div')
	document.body.appendChild(el)
	return el
}

describe('agent integration leaf', () => {
	let leaf

	beforeAll(async () => {
		await import('../../src/integration-leaf.js')
		leaf = registered[0]
	})

	it('registers exactly one mount-mode descriptor for the agent leaf', async () => {
		expect(registered).toHaveLength(1)
		expect(leaf).toMatchObject({
			id: 'hermiq-agent',
			label: 'Agent',
			appName: 'Hermiq',
			icon: 'Creation',
			requiredApp: 'hermiq',
			order: 60,
			group: 'workflow',
			referenceType: 'hermiq-agent',
			surfaces: [
				'user-dashboard',
				'app-dashboard',
				'detail-page',
				'single-entity',
			],
			renderMode: 'mount',
			defaultSize: { w: 4, h: 4 },
		})
		expect(typeof leaf.mount).toBe('function')
		expect(typeof leaf.unmount).toBe('function')
		expect(leaf).not.toHaveProperty('tab')
		expect(leaf).not.toHaveProperty('widget')
	})

	it('renders the chat on the single-entity surface with the forwarded props', async () => {
		const el = hostElement()

		await leaf.mount(el, {
			surface: 'single-entity',
			register: 'r1',
			schema: 's1',
			objectId: 'o1',
		})

		const chat = el.querySelector('.chat')
		expect(chat).not.toBeNull()
		expect(el.querySelector('.runs')).toBeNull()
		expect(JSON.parse(chat.getAttribute('data-props'))).toEqual({
			surface: 'single-entity',
			register: 'r1',
			schema: 's1',
			objectId: 'o1',
		})
		leaf.unmount(el)
	})

	it.each(['detail-page', 'app-dashboard', 'user-dashboard'])(
		'renders the run widget on %s',
		async (surface) => {
			const el = hostElement()

			await leaf.mount(el, { surface, objectId: 'o2' })

			expect(el.querySelector('.runs')).not.toBeNull()
			expect(el.querySelector('.chat')).toBeNull()
			leaf.unmount(el)
		},
	)

	it('falls back to the chat without props', async () => {
		const el = hostElement()

		await leaf.mount(el)

		expect(
			JSON.parse(el.querySelector('.chat').getAttribute('data-props')),
		).toEqual({})
		leaf.unmount(el)
	})

	it('mounts once per element and ignores a missing element', async () => {
		const el = hostElement()

		await leaf.mount(el, { surface: 'single-entity', objectId: 'first' })
		await leaf.mount(el, { surface: 'detail-page', objectId: 'second' })

		expect(el.querySelectorAll('.chat')).toHaveLength(1)
		expect(el.querySelector('.runs')).toBeNull()
		expect(
			JSON.parse(el.querySelector('.chat').getAttribute('data-props'))
				.objectId,
		).toBe('first')
		await expect(leaf.mount(null, {})).resolves.toBeUndefined()
		await expect(leaf.mount(undefined, {})).resolves.toBeUndefined()
		leaf.unmount(el)
	})

	it('keeps separate instances for separate elements', async () => {
		const a = hostElement()
		const b = hostElement()

		await leaf.mount(a, { surface: 'single-entity' })
		await leaf.mount(b, { surface: 'detail-page' })
		leaf.unmount(a)

		expect(a.innerHTML).toBe('')
		expect(b.querySelector('.runs')).not.toBeNull()
		leaf.unmount(b)
	})

	it('unmount empties the element and allows a fresh mount', async () => {
		const el = hostElement()

		await leaf.mount(el, { surface: 'single-entity' })
		leaf.unmount(el)

		expect(el.innerHTML).toBe('')

		await leaf.mount(el, { surface: 'detail-page' })
		expect(el.querySelector('.runs')).not.toBeNull()
		leaf.unmount(el)
	})

	it('ignores unmounting an unknown element or unmounting twice', async () => {
		const el = hostElement()
		await leaf.mount(el, { surface: 'single-entity' })
		leaf.unmount(el)

		expect(() => leaf.unmount(el)).not.toThrow()
		expect(() => leaf.unmount(hostElement())).not.toThrow()
	})

	it('drops a mount whose element was unmounted before the parts arrived', async () => {
		const el = hostElement()

		const pending = leaf.mount(el, { surface: 'single-entity' })
		leaf.unmount(el)
		await pending

		expect(el.innerHTML).toBe('')
		await leaf.mount(el, { surface: 'detail-page' })
		expect(el.querySelector('.runs')).not.toBeNull()
		leaf.unmount(el)
	})

	it('keeps Vue and the leaf components out of the every-page bundle', () => {
		const source = readFileSync(
			resolve(__dirname, '../../src/integration-leaf.js'),
			'utf8',
		)

		expect(source).not.toMatch(/^import .* from 'vue'/m)
		expect(source).not.toMatch(/^import .*\.vue'/m)
		expect(source).toMatch(
			/webpackChunkName: "agent-leaf-parts" \*\/ '\.\/integration-leaf-parts\.js'/,
		)
	})
})

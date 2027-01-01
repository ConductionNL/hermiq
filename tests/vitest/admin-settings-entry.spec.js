/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * src/settings.js, the admin settings entry point: it waits for the app's
 * translations (the promise @nextcloud/l10n 4 returns), then mounts AdminRoot
 * into #hermiq-settings with t/n global and the app's pinia installed. A
 * catalogue that cannot load still mounts the page.
 */

import { getActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'

const loaded = []

/**
 * Let pending promise callbacks run.
 *
 * @return {Promise<void>}
 */
const flushPromises = () => new Promise((resolve) => setTimeout(resolve, 0))

vi.mock('@nextcloud/l10n', () => ({
	loadTranslations: (app, ...rest) => new Promise((resolve, reject) => {
		loaded.push({ app, rest, resolve, reject })
	}),
	translate: (app, text) => `t:${app}:${text}`,
	translatePlural: (app, singular, plural, count) =>
		`n:${app}:${count === 1 ? singular : plural}`,
}))

vi.mock('../../src/views/AdminRoot.vue', () => ({
	default: {
		name: 'AdminRoot',
		render() {
			return h('div', { class: 'admin-root' }, [
				this.t('hermiq', 'Settings'),
				'|',
				this.n('hermiq', 'agent', 'agents', 2),
				'|',
				getActivePinia() !== undefined ? 'pinia' : 'no-pinia',
			])
		},
	},
}))

describe('admin settings entry point', () => {
	beforeEach(() => {
		vi.resetModules()
		loaded.length = 0
		document.body.innerHTML = '<div id="hermiq-settings"></div>'
	})

	it('mounts AdminRoot only after the hermiq translations are loaded', async () => {
		await import('../../src/settings.js')

		expect(loaded).toHaveLength(1)
		expect(loaded[0].app).toBe('hermiq')
		expect(loaded[0].rest).toEqual([])
		expect(document.querySelector('.admin-root')).toBeNull()

		loaded[0].resolve()
		await flushPromises()

		const root = document.querySelector('.admin-root')
		expect(root).not.toBeNull()
		expect(root.textContent).toBe('t:hermiq:Settings|n:hermiq:agents|pinia')
	})

	it('still mounts AdminRoot when the translations cannot load', async () => {
		await import('../../src/settings.js')

		loaded[0].reject(new Error('404'))
		await flushPromises()

		expect(document.querySelector('.admin-root')).not.toBeNull()
	})
})

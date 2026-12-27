/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Where Hermiq mounts the shared credential surface: a personal one in the
 * app's own settings, an organisation one behind the admin Key vault card.
 * The add wizard, the one-time secret and the admin guard on organisation
 * writes are nextcloud-vue's CnCredentials and OpenRegister's broker.
 *
 * @spec openspec/specs/agent-credentials/spec.md
 */

import fs from 'fs'
import path from 'path'
import { describe, expect, it } from 'vitest'

const ROOT = path.resolve(__dirname, '../..')
const read = (...parts) => fs.readFileSync(path.join(ROOT, ...parts), 'utf8')

/**
 * Every CnCredentials tag in a component's template, with its attributes.
 *
 * @param {string} source The single-file component.
 * @return {Array<string>} The attribute text of each tag.
 */
function credentialMounts(source) {
	return [...source.matchAll(/<CnCredentials\b([^>]*)\/?>/g)].map((m) => m[1])
}

describe('the credential surfaces', () => {
	it('mounts a personal surface for hermiq, with its declared credentials, in the app settings', () => {
		const mounts = credentialMounts(read('src', 'App.vue'))
		expect(mounts).toHaveLength(1)
		expect(mounts[0]).toMatch(/\bscope="personal"/)
		expect(mounts[0]).toMatch(/\bappId="hermiq"/)
		expect(mounts[0]).toMatch(/:appCredentials="appCredentials"/)
	})

	it('mounts an organisation surface, and only that, behind the Key vault card', () => {
		const mounts = credentialMounts(read('src', 'modals', 'KeyVaultManageModal.vue'))
		expect(mounts).toHaveLength(1)
		expect(mounts[0]).toMatch(/\bscope="organisation"/)
		expect(credentialMounts(read('src', 'views', 'AdminRoot.vue'))).toEqual([])
	})

	it('declares the subscription credential for no scope that would share it', () => {
		const declared = JSON.parse(read('src', 'credentials.json'))
		const cli = declared.filter((entry) => entry.provider === 'anthropic-cli')
		expect(cli).toHaveLength(1)
		expect(cli[0].scopes).toEqual([])
		expect(cli[0].reason).toMatch(/Personal use only/)
	})
})

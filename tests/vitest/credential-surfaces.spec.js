/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Where Hermiq mounts the personal credential surface, and how it declares
 * the subscription credential. The add wizard and the one-time secret are
 * nextcloud-vue's CnCredentials and OpenRegister's broker; the organisation
 * surface is tests/vitest/key-vault-manage-modal.spec.js.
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

	it('declares the subscription credential for no scope that would share it', () => {
		const declared = JSON.parse(read('src', 'credentials.json'))
		const cli = declared.filter((entry) => entry.provider === 'anthropic-cli')
		expect(cli).toHaveLength(1)
		expect(cli[0].scopes).toEqual([])
		expect(cli[0].reason).toMatch(/Personal use only/)
	})
})

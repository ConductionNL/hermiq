// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// The rows of the General tab's Key vault card (board HmAdmin, admin-settings-tabs 1.9):
// the active organisation's broker credentials as OpenRegister lists them, with where
// Hermiq uses each. Pure functions, so the card and its
// tests share one reading of the API shapes.

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

/** OpenRegister's credential API; it answers metadata only, never a secret. */
export const CREDENTIALS_PATH = '/apps/openregister/api/credentials'

/** Hermiq's admin read of where each credential is used (uuids and counts only). */
export const USAGE_PATH = '/apps/hermiq/api/settings/key-vault/usage'

/** Display names for the providers Hermiq connects to; anything else shows its identifier. */
const PROVIDER_TITLES = {
	openai: 'OpenAI',
	anthropic: 'Anthropic',
	'anthropic-cli': 'Anthropic, subscription',
	fireworks: 'Fireworks AI',
	mistral: 'Mistral AI',
	azure: 'Azure OpenAI',
	langfuse: 'Langfuse',
	github: 'GitHub',
}

/**
 * The display name of a broker provider.
 *
 * @param {string} provider The provider identifier.
 * @return {string} The name.
 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.9
 */
export function providerTitle(provider) {
	const id = String(provider || '')
	return PROVIDER_TITLES[id] || id
}

/**
 * When a credential last changed, as an ISO string, or '' when unknown. OpenRegister
 * keeps the metadata time on `@self.updated`; a rotation saves the credential.
 *
 * @param {object} credential The credential as OpenRegister lists it.
 * @return {string} The time.
 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.9
 */
export function lastChanged(credential) {
	const self = (credential && credential['@self']) || {}
	return String(self.updated || credential?.updated || self.created || '')
}

/**
 * The card's rows: one per credential (listed once),
 * the ones the instance uses first, then by name.
 *
 * @param {Array<object>} credentials The credentials OpenRegister lists.
 * @param {object} usage `{<uuid>: {instance: string[], agents: number}}` from Hermiq.
 * @return {Array<{id: string, name: string, provider: string, appliesTo: string, instance: string[], agents: number, changed: string}>} The rows.
 * @spec openspec/changes/admin-settings-tabs/specs/admin-settings-page/spec.md#requirement-general-draws-the-key-vault-req-ast-002
 */
export function vaultRows(credentials, usage) {
	const seen = new Set()
	const rows = []
	for (const credential of Array.isArray(credentials) ? credentials : []) {
		const id = String(credential?.id || '')
		if (id === '' || seen.has(id)) {
			continue
		}
		seen.add(id)
		const used = (usage && usage[id]) || {}
		const instance = Array.isArray(used.instance) ? used.instance : []
		let appliesTo = 'personal'
		if (instance.length > 0) {
			appliesTo = 'instance'
		} else if (credential.scope === 'organisation') {
			appliesTo = 'organisation'
		}
		rows.push({
			id,
			name: String(credential.name || id),
			provider: String(credential.provider || ''),
			appliesTo,
			instance,
			agents: Number(used.agents) || 0,
			changed: lastChanged(credential),
		})
	}
	return rows.sort((a, b) => {
		if ((a.appliesTo === 'instance') !== (b.appliesTo === 'instance')) {
			return a.appliesTo === 'instance' ? -1 : 1
		}
		return a.name.localeCompare(b.name)
	})
}

/**
 * The "Used by" text of a row.
 *
 * @param {{instance: string[], agents: number}} row The row.
 * @param {(app: string, text: string) => string} t The translate function.
 * @param {(app: string, one: string, many: string, count: number) => string} n The plural translate function.
 * @return {string} The text.
 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.9
 */
export function usedByText(row, t, n) {
	const parts = []
	if (row.instance.length > 0) {
		parts.push(t('hermiq', 'the instance\'s provider'))
	}
	if (row.agents > 0) {
		parts.push(n('hermiq', '%n agent', '%n agents', row.agents))
	}
	return parts.length > 0 ? parts.join(', ') : t('hermiq', 'not used')
}

/**
 * Read the rows: the active organisation's credentials from OpenRegister and Hermiq's
 * usage, in parallel. Personal keys stay in the app's own Credentials section; this
 * admin page shows no personal-scope surface. A failed usage read leaves the counts
 * empty; a failed credential list fails the read.
 *
 * @return {Promise<Array<object>>} The rows.
 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.9
 */
export async function loadVaultRows() {
	const [organisation, usage] = await Promise.all([
		axios.get(generateUrl(CREDENTIALS_PATH), { params: { scope: 'organisation' } }),
		axios.get(generateUrl(USAGE_PATH)).catch(() => ({ data: { usage: {} } })),
	])
	return vaultRows(organisation?.data?.results || [], usage?.data?.usage || {})
}

/**
 * Rotate a credential's secret in OpenRegister's vault. The secret travels once,
 * to OpenRegister, and is never kept in the card.
 *
 * @param {string} id The credential uuid.
 * @param {string} secret The new secret.
 * @return {Promise<void>}
 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.9
 */
export async function rotateSecret(id, secret) {
	await axios.put(generateUrl(`${CREDENTIALS_PATH}/${encodeURIComponent(id)}`), { secret })
}

/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The rows of General's "AI providers" card, as board HmAdmin draws them:
 * one row per provider Hermiq has a connection for, its models, its key and
 * its API mode on one line, and whether it is the default or only connected.
 * Read from the stored LLM configuration the page already loads, so the card
 * costs no request of its own.
 */

/** Every provider in the order the card lists them after the default. */
const PROVIDER_ORDER = [
	'openai',
	'anthropic',
	'openai-compatible',
	'fireworks',
	'ollama',
	'nextcloud',
]

/** The provider Hermiq runs on when no hermiq-specific one is saved. */
export const DEFAULT_PROVIDER = 'nextcloud'

/**
 * The stored block of one provider, or an empty object.
 *
 * @param {object} config The stored (masked) LLM configuration.
 * @param {string} provider The provider id.
 * @return {object} The block.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.5
 */
function blockOf(config, provider) {
	const key =
		provider === 'openai-compatible'
			? 'openaiCompatibleConfig'
			: `${provider}Config`
	const block = config && config[key]
	return block && typeof block === 'object' ? block : {}
}

/**
 * A trimmed string, '' for anything absent.
 *
 * @param {unknown} value The stored value.
 * @return {string} The text.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.5
 */
function text(value) {
	return typeof value === 'string' ? value.trim() : ''
}

/**
 * Whether the admin connected a provider: a key, a model or an address of
 * its own is stored. Ollama's address has a default, so only a model counts
 * there. Nextcloud AI is always connected: it needs nothing in Hermiq.
 *
 * @param {object} config The stored (masked) LLM configuration.
 * @param {string} provider The provider id.
 * @return {boolean} True when the card lists it.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.5
 */
export function isConnected(config, provider) {
	const block = blockOf(config, provider)
	switch (provider) {
		case 'nextcloud':
			return true
		case 'ollama':
			return text(block.chatModel) !== ''
		case 'fireworks':
			return text(block.credentialId) !== '' || text(block.chatModel) !== ''
		case 'openai-compatible':
			return text(block.baseUrl) !== '' || text(block.label) !== ''
		default:
			return (
				text(block.credentialId) !== ''
				|| text(block.chatModel) !== ''
				|| text(block.baseUrl) !== ''
				|| text(block.model) !== ''
			)
	}
}

/**
 * The provider's name as the card shows it. An OpenAI-compatible endpoint is
 * named by the label the admin gave it.
 *
 * @param {object} config The stored (masked) LLM configuration.
 * @param {string} provider The provider id.
 * @param {(app: string, text: string, vars?: object) => string} t The translate function.
 * @return {string} The name.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.5
 */
export function providerName(config, provider, t) {
	const names = {
		openai: 'OpenAI',
		anthropic: 'Anthropic (Claude)',
		fireworks: 'Fireworks AI',
		ollama: t('hermiq', 'Ollama (local)'),
		nextcloud: t('hermiq', 'Nextcloud AI'),
		'openai-compatible': t('hermiq', 'OpenAI-compatible endpoint'),
	}
	if (provider === 'openai-compatible') {
		const label = text(blockOf(config, provider).label)
		if (label !== '') {
			return t('hermiq', '{label} (OpenAI-compatible)', { label })
		}
	}
	return names[provider] || provider
}

/**
 * How a provider is reached: its key, its sign-in or its address.
 *
 * @param {string} provider The provider id.
 * @param {object} block The provider's stored block.
 * @param {(app: string, text: string, vars?: object) => string} t The translate function.
 * @return {Array<string>} The parts, in the order the line shows them.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.5
 */
function reachParts(provider, block, t) {
	const keyed = text(block.credentialId) !== ''
	if (provider === 'anthropic' && block.authMode === 'oauth') {
		const parts = [t('hermiq', 'signed in with a subscription, no key')]
		if (block.executionMode === 'cli') {
			parts.push(
				t('hermiq', 'through the claude command line in its own container'),
			)
		}
		return parts
	}
	if (provider === 'ollama') {
		return [text(block.url), t('hermiq', 'no key')].filter((part) => part !== '')
	}
	if (provider === 'openai-compatible' || provider === 'openai') {
		const url = text(block.baseUrl)
		const key = keyed
			? t('hermiq', 'key from the key vault')
			: t('hermiq', 'no key')
		return url !== '' ? [url, key] : [key]
	}
	return [
		keyed ? t('hermiq', 'key from the key vault') : t('hermiq', 'no key yet'),
	]
}

/**
 * The API a provider is called through, where the admin can choose it.
 *
 * @param {string} provider The provider id.
 * @param {object} block The provider's stored block.
 * @param {(app: string, text: string, vars?: object) => string} t The translate function.
 * @return {string} The mode, or '' where there is no choice.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.5
 */
function apiModeOf(provider, block, t) {
	if (provider === 'openai' || provider === 'openai-compatible') {
		return block.apiMode === 'responses'
			? t('hermiq', 'Responses API')
			: t('hermiq', 'Chat completions')
	}
	if (provider === 'fireworks' || provider === 'ollama') {
		return t('hermiq', 'Chat completions')
	}
	return ''
}

/**
 * The one line under a provider's name: models, key or address, API mode,
 * joined by a middle dot as the board draws it.
 *
 * @param {object} config The stored (masked) LLM configuration.
 * @param {string} provider The provider id.
 * @param {(app: string, text: string, vars?: object) => string} t The translate function.
 * @return {string} The line.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.5
 */
export function providerDetail(config, provider, t) {
	if (provider === 'nextcloud') {
		return [
			t('hermiq', 'The models set up under Artificial intelligence'),
			t('hermiq', 'no key needed, managed in Nextcloud'),
		].join(' · ')
	}
	const block = blockOf(config, provider)
	const model = text(block.chatModel) || text(block.model)
	return [
		model !== '' ? model : t('hermiq', 'default model'),
		...reachParts(provider, block, t),
		apiModeOf(provider, block, t),
	]
		.filter((part) => part !== '')
		.join(' · ')
}

/**
 * The card's rows: the default first, then every other connected provider.
 * A saved provider Hermiq no longer knows still shows, under its own id, so
 * the admin sees what runs.
 *
 * @param {object|null} config The stored (masked) LLM configuration.
 * @param {(app: string, text: string, vars?: object) => string} t The translate function.
 * @return {Array<{id: string, name: string, detail: string, isDefault: boolean, status: string}>} The rows.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.5
 */
export function providerRows(config, t) {
	const stored = config || {}
	const chosen = text(stored.chatProvider) || DEFAULT_PROVIDER
	const others = PROVIDER_ORDER.filter(
		(id) => id !== chosen && isConnected(stored, id),
	)
	return [chosen, ...others].map((id) => ({
		id,
		name: providerName(stored, id, t),
		detail: providerDetail(stored, id, t),
		isDefault: id === chosen,
		status: id === chosen ? t('hermiq', 'Default') : t('hermiq', 'Connected'),
	}))
}

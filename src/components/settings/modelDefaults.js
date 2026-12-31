/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The values of General's "Fallback and multiple models" card (board HmAdmin,
 * admin-settings-tabs 1.8): the instance's `hermiq.llm.modelDefaults` as the
 * card shows them, the provider and model pairs it offers (one per connected
 * provider, with the model stored for it), and the block the card saves.
 */

import { isConnected, providerName } from '../../views/adminProviderRows.js'

/** Every provider the card can offer, in the order the provider rows list them. */
const PROVIDERS = [
	'openai',
	'anthropic',
	'openai-compatible',
	'fireworks',
	'ollama',
	'nextcloud',
]

/** The most fallbacks and reference models the server accepts. */
export const MAX_FALLBACKS = 4
export const MAX_REFERENCES = 3

/** The attempts before switching the server accepts. */
export const ATTEMPTS = [1, 2, 3]

/**
 * The id of a provider and model pair, as the selects hold it.
 *
 * @param {{provider: string, model: string}} pair The pair.
 * @return {string} The id.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.8
 */
export function pairId(pair) {
	return `${pair.provider}|${pair.model || ''}`
}

/**
 * The pair an id names.
 *
 * @param {string} id The id.
 * @return {{provider: string, model: string}} The pair.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.8
 */
export function pairOf(id) {
	const at = id.indexOf('|')
	return at < 0
		? { provider: id, model: '' }
		: { provider: id.slice(0, at), model: id.slice(at + 1) }
}

/**
 * The model stored for a connected provider, '' when it has none.
 *
 * @param {object} config The stored (masked) LLM configuration.
 * @param {string} provider The provider id.
 * @return {string} The model.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.8
 */
function storedModel(config, provider) {
	const key =
		provider === 'openai-compatible'
			? 'openaiCompatibleConfig'
			: `${provider}Config`
	const block = (config && config[key]) || {}
	const model =
		typeof block.chatModel === 'string' && block.chatModel.trim() !== ''
			? block.chatModel
			: block.model
	return typeof model === 'string' ? model.trim() : ''
}

/**
 * A select option for a pair.
 *
 * @param {object} config The stored configuration.
 * @param {{provider: string, model: string}} pair The pair.
 * @param {(app: string, text: string, vars?: object) => string} t The translate function.
 * @return {{id: string, label: string}} The option.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.8
 */
function optionOf(config, pair, t) {
	const name = providerName(config, pair.provider, t)
	return { id: pairId(pair), label: pair.model ? `${name}: ${pair.model}` : name }
}

/**
 * The stored block, each field read as its default when it is missing or malformed.
 *
 * @param {object|null} config The stored (masked) LLM configuration.
 * @return {{fallback: Array<string>, attempts: number, ensembleAllowed: boolean, references: Array<string>, merge: string}} The values.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.8
 */
export function modelDefaultsValues(config) {
	const block = (config && config.modelDefaults) || {}
	const ids = (list) =>
		Array.isArray(list)
			? list
					.filter(
						(pair) =>
							pair
							&& typeof pair.provider === 'string'
							&& pair.provider !== '',
					)
					.map(pairId)
			: []
	const merge =
		block.mergeModel
		&& typeof block.mergeModel.provider === 'string'
		&& block.mergeModel.provider !== ''
			? pairId(block.mergeModel)
			: ''
	return {
		fallback: ids(block.fallbackChain).slice(0, MAX_FALLBACKS),
		attempts: ATTEMPTS.includes(block.attemptsBeforeSwitch)
			? block.attemptsBeforeSwitch
			: 1,
		ensembleAllowed: block.ensembleAllowed !== false,
		references: ids(block.referenceModels).slice(0, MAX_REFERENCES),
		merge,
	}
}

/**
 * The pairs the card offers: each connected provider with the model stored for
 * it (Nextcloud AI needs none), plus any stored pair that is no longer among
 * them, so the admin sees what is saved.
 *
 * @param {object|null} config The stored (masked) LLM configuration.
 * @param {(app: string, text: string, vars?: object) => string} t The translate function.
 * @return {Array<{id: string, label: string}>} The options.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.8
 */
export function modelOptions(config, t) {
	const stored = config || {}
	const options = []
	for (const provider of PROVIDERS) {
		if (!isConnected(stored, provider)) {
			continue
		}
		const model = provider === 'nextcloud' ? '' : storedModel(stored, provider)
		if (provider !== 'nextcloud' && model === '') {
			continue
		}
		options.push(optionOf(stored, { provider, model }, t))
	}
	const values = modelDefaultsValues(stored)
	for (const id of [...values.fallback, ...values.references, values.merge]) {
		if (id !== '' && !options.some((option) => option.id === id)) {
			options.push(optionOf(stored, pairOf(id), t))
		}
	}
	return options
}

/**
 * The `modelDefaults` block the card saves.
 *
 * @param {{fallback: Array<string>, attempts: number, ensembleAllowed: boolean, references: Array<string>, merge: string}} values The card's values.
 * @return {object} The block.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.8
 */
export function modelDefaultsPayload(values) {
	return {
		fallbackChain: values.fallback.slice(0, MAX_FALLBACKS).map(pairOf),
		attemptsBeforeSwitch: values.attempts,
		ensembleAllowed: values.ensembleAllowed,
		referenceModels: values.references.slice(0, MAX_REFERENCES).map(pairOf),
		mergeModel:
			values.merge === '' ? { provider: '', model: '' } : pairOf(values.merge),
	}
}

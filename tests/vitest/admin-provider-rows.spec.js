/*
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The rows of General's AI providers card (admin-settings-tabs 1.5, board
 * HmBeheer): which providers are listed, in which order, and the one line
 * under each name.
 */

import { describe, expect, it } from 'vitest'
import {
	isConnected,
	providerDetail,
	providerName,
	providerRows,
} from '../../src/views/adminProviderRows.js'

/**
 * Translate as the identity, filling {placeholders}.
 *
 * @param {string} app The app id.
 * @param {string} text The text.
 * @param {object} vars The placeholders.
 * @return {string} The filled text.
 */
function t (app, text, vars = {}) {
  return text.replace(/\{(\w+)\}/g, (m, k) => (k in vars ? String(vars[k]) : m))
}

/** The stored defaults of a fresh instance (LlmSettingsHandler::DEFAULT_CONFIG). */
const FRESH = {
	chatProvider: null,
	openaiConfig: {
		credentialId: '',
		model: null,
		chatModel: null,
		baseUrl: '',
		apiMode: 'chat_completions',
	},
	ollamaConfig: { url: 'http://localhost:11434', model: null, chatModel: null },
	fireworksConfig: {
		credentialId: '',
		chatModel: null,
		baseUrl: 'https://api.fireworks.ai/inference/v1',
	},
	anthropicConfig: {
		credentialId: '',
		chatModel: null,
		authMode: 'api_key',
		executionMode: 'http',
	},
	openaiCompatibleConfig: {
		label: '',
		baseUrl: '',
		chatModel: null,
		credentialId: '',
		apiMode: 'chat_completions',
	},
}

describe('providerRows', () => {
	it('lists only Nextcloud AI, as the default, on a fresh instance', () => {
		expect(providerRows(FRESH, t)).toEqual([
			{
				id: 'nextcloud',
				name: 'Nextcloud AI',
				detail: 'The models set up under Artificial intelligence · no key needed, managed in Nextcloud',
				isDefault: true,
				status: 'Default',
			},
		])
		expect(providerRows(null, t).map((r) => r.id)).toEqual(['nextcloud'])
	})

	it('puts the default first and lists every other connected provider as connected', () => {
		const config = {
			...FRESH,
			chatProvider: 'openai-compatible',
			openaiCompatibleConfig: {
				label: 'vLLM Rekencentrum',
				baseUrl: 'https://llm.example.nl/v1',
				chatModel: 'mixtral',
				credentialId: 'c1',
				apiMode: 'chat_completions',
			},
			ollamaConfig: {
				url: 'http://ollama.intern:11434',
				chatModel: 'llama3.3',
			},
			anthropicConfig: {
				credentialId: 'c2',
				chatModel: 'claude-sonnet',
				authMode: 'oauth',
				executionMode: 'cli',
			},
			openaiConfig: {
				credentialId: 'c3',
				chatModel: 'gpt-4.1',
				baseUrl: '',
				apiMode: 'responses',
			},
		}
		const rows = providerRows(config, t)

		expect(rows.map((r) => [r.id, r.status])).toEqual([
			['openai-compatible', 'Default'],
			['openai', 'Connected'],
			['anthropic', 'Connected'],
			['ollama', 'Connected'],
			['nextcloud', 'Connected'],
		])
		expect(rows.map((r) => r.name)).toEqual([
			'vLLM Rekencentrum (OpenAI-compatible)',
			'OpenAI',
			'Anthropic (Claude)',
			'Ollama (local)',
			'Nextcloud AI',
		])
		expect(rows.map((r) => r.detail)).toEqual([
			'mixtral · https://llm.example.nl/v1 · key from the key vault · Chat completions',
			'gpt-4.1 · key from the key vault · Responses API',
			'claude-sonnet · signed in with a subscription, no key · through the claude command line in its own container',
			'llama3.3 · http://ollama.intern:11434 · no key · Chat completions',
			'The models set up under Artificial intelligence · no key needed, managed in Nextcloud',
		])
	})

	it('still shows a saved provider Hermiq does not know, so the admin sees what runs', () => {
		const rows = providerRows({ chatProvider: 'mistral' }, t)

		expect(rows[0]).toMatchObject({
			id: 'mistral',
			name: 'mistral',
			isDefault: true,
			detail: 'default model · no key yet',
		})
		expect(rows.map((r) => r.id)).toEqual(['mistral', 'nextcloud'])
	})
})

describe('isConnected', () => {
	it.each([
		['nextcloud', {}, true],
		// Ollama's address has a default, so only a model counts.
		['ollama', { ollamaConfig: { url: 'http://localhost:11434' } }, false],
		['ollama', { ollamaConfig: { chatModel: 'qwen2.5' } }, true],
		['openai-compatible', { openaiCompatibleConfig: { chatModel: 'm' } }, false],
		[
			'openai-compatible',
			{ openaiCompatibleConfig: { baseUrl: 'https://gw/v1' } },
			true,
		],
		[
			'fireworks',
			{
				fireworksConfig: {
					baseUrl: 'https://api.fireworks.ai/inference/v1',
				},
			},
			false,
		],
		['fireworks', { fireworksConfig: { chatModel: 'fw-1' } }, true],
		['fireworks', { fireworksConfig: { credentialId: '  ' } }, false],
		['anthropic', { anthropicConfig: { credentialId: 'c' } }, true],
		['openai', { openaiConfig: { model: 'gpt' } }, true],
		['openai', {}, false],
	])('%s with %j is connected: %s', (provider, config, expected) => {
		expect(isConnected(config, provider)).toBe(expected)
	})
})

describe('providerName and providerDetail', () => {
	it('names an OpenAI-compatible endpoint by its kind without a label', () => {
		expect(
			providerName(
				{ openaiCompatibleConfig: { label: '  ' } },
				'openai-compatible',
				t,
			),
		).toBe('OpenAI-compatible endpoint')
	})

	it('says when a keyed provider has no key yet and uses the default model', () => {
		expect(providerDetail({ fireworksConfig: {} }, 'fireworks', t)).toBe(
			'default model · no key yet · Chat completions',
		)
		expect(
			providerDetail(
				{ openaiConfig: { baseUrl: 'http://10.0.0.5/v1' } },
				'openai',
				t,
			),
		).toBe('default model · http://10.0.0.5/v1 · no key · Chat completions')
		expect(
			providerDetail(
				{
					anthropicConfig: {
						credentialId: 'c',
						chatModel: 'claude-x',
						authMode: 'api_key',
					},
				},
				'anthropic',
				t,
			),
		).toBe('claude-x · key from the key vault')
	})
})

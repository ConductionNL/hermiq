/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The form helpers of the LLM provider dialog, the guardrail policy page and
 * the GitHub publish dialog, and the trace-export API calls.
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const axiosGet = vi.fn()
const axiosPut = vi.fn()

vi.mock('@nextcloud/axios', () => ({
	default: {
		get: (...args) => axiosGet(...args),
		put: (...args) => axiosPut(...args),
	},
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => '/index.php' + path }))

const { applyStoredConfig, configKeyOf, apiPathOf, optionWithValue } =
	await import('../../src/modals/llmProviderForm.js')
const { filtersFromDraft, parseToolPolicy, draftFromPolicy, policySummary } =
	await import('../../src/views/guardrailPolicyForm.js')
const { getTraceExport, setTraceExport } =
	await import('../../src/api/traceExport.js')
const { githubPublishForm } = await import('../../src/modals/githubPublishForm.js')

beforeEach(() => {
	axiosGet.mockReset()
	axiosPut.mockReset()
})

/**
 * An empty provider form with every section applyStoredConfig writes to.
 *
 * @return {object} The form.
 */
function emptyForm() {
	return {
		openaiConfig: {},
		openaiCompatibleConfig: {},
		ollamaConfig: {},
		fireworksConfig: {},
		anthropicConfig: {},
	}
}

describe('llmProviderForm', () => {
	it('fills every stored field with its fallback from an empty config', () => {
		const form = emptyForm()
		applyStoredConfig(form, {})
		expect(form.openaiConfig).toEqual({
			chatModel: '',
			credentialId: '',
			baseUrl: '',
			ownNetwork: false,
			apiMode: 'chat_completions',
		})
		expect(form.anthropicConfig.authMode).toBe('api_key')
		expect(form.ollamaConfig.url).toBe('')
		expect(form.fireworksConfig.chatModel).toBe('')
		expect(form.openaiCompatibleConfig.label).toBe('')
	})

	it('takes the stored values over the fallbacks', () => {
		const form = emptyForm()
		applyStoredConfig(form, {
			openaiConfig: {
				chatModel: 'gpt',
				ownNetwork: true,
				apiMode: 'responses',
			},
			ollamaConfig: { url: 'http://ollama:11434' },
			anthropicConfig: { authMode: 'oauth' },
		})
		expect(form.openaiConfig).toMatchObject({
			chatModel: 'gpt',
			ownNetwork: true,
			apiMode: 'responses',
		})
		expect(form.ollamaConfig.url).toBe('http://ollama:11434')
		expect(form.anthropicConfig.authMode).toBe('oauth')
	})

	it('keeps prompt caching on unless it is stored as exactly false', () => {
		const on = emptyForm()
		applyStoredConfig(on, {})
		expect(on.anthropicConfig.promptCaching).toBe(true)
		const stillOn = emptyForm()
		applyStoredConfig(stillOn, { anthropicConfig: { promptCaching: true } })
		expect(stillOn.anthropicConfig.promptCaching).toBe(true)
		const off = emptyForm()
		applyStoredConfig(off, { anthropicConfig: { promptCaching: false } })
		expect(off.anthropicConfig.promptCaching).toBe(false)
	})

	it('names the config key of a provider', () => {
		expect(configKeyOf('openai')).toBe('openaiConfig')
		expect(configKeyOf('openai-compatible')).toBe('openaiCompatibleConfig')
		expect(configKeyOf('ollama')).toBe('ollamaConfig')
	})

	it('reduces a base URL to its path', () => {
		expect(apiPathOf('https://api.example.com/v1/')).toBe('/v1/')
		expect(apiPathOf('  https://api.example.com  ')).toBe('/')
		expect(apiPathOf('/v1')).toBe('/v1')
		expect(apiPathOf('v1')).toBe('/v1')
		expect(apiPathOf('')).toBe('')
		expect(apiPathOf(null)).toBe('')
		expect(apiPathOf(undefined)).toBe('')
	})

	it('finds the option with a value, else null', () => {
		const options = [{ value: 'a' }, { value: 'b' }]
		expect(optionWithValue(options, 'b')).toBe(options[1])
		expect(optionWithValue(options, 'c')).toBeNull()
	})
})

describe('guardrailPolicyForm', () => {
	it('builds the filters of a draft', () => {
		expect(
			filtersFromDraft({
				inputPiiAction: 'block',
				inputPromptInjectionAction: 'warn',
				outputPiiAction: 'redact',
			}),
		).toEqual({
			inputFilters: { piiAction: 'block', promptInjectionAction: 'warn' },
			outputFilters: { piiAction: 'redact' },
		})
	})

	it('parses tool rules line by line, defaulting the classification to auto', () => {
		expect(
			parseToolPolicy('search: read\n\n  write : approve \nmail\n:orphan\n'),
		).toEqual([
			{ toolId: 'search', classification: 'read' },
			{ toolId: 'write', classification: 'approve' },
			{ toolId: 'mail', classification: 'auto' },
		])
		expect(parseToolPolicy('')).toEqual([])
	})

	it('makes a draft of a policy, with off for anything unset', () => {
		expect(draftFromPolicy({})).toEqual({
			inputPiiAction: 'off',
			inputPromptInjectionAction: 'off',
			outputPiiAction: 'off',
			toolPolicyText: '',
		})
		expect(
			draftFromPolicy({
				inputFilters: { piiAction: 'block', promptInjectionAction: 'warn' },
				outputFilters: { piiAction: 'redact' },
				toolPolicy: [
					{ toolId: 'a', classification: 'read' },
					{ toolId: 'b', classification: 'auto' },
				],
			}),
		).toEqual({
			inputPiiAction: 'block',
			inputPromptInjectionAction: 'warn',
			outputPiiAction: 'redact',
			toolPolicyText: 'a: read\nb: auto',
		})
	})

	it('ignores a tool policy that is not a list', () => {
		expect(draftFromPolicy({ toolPolicy: 'x' }).toolPolicyText).toBe('')
	})

	it('round-trips a tool policy through its text', () => {
		const rules = [{ toolId: 'a', classification: 'read' }]
		expect(
			parseToolPolicy(draftFromPolicy({ toolPolicy: rules }).toolPolicyText),
		).toEqual(rules)
	})

	it('summarises a policy, counting tool rules and flagging a disabled one', () => {
		expect(policySummary({})).toBe(
			'Input: PII off, prompt injection off · Output: PII off',
		)
		const policy = {
			inputFilters: { piiAction: 'block', promptInjectionAction: 'warn' },
			outputFilters: { piiAction: 'redact' },
			toolPolicy: [{ toolId: 'a', classification: 'read' }],
		}
		expect(policySummary(policy)).toBe(
			'Input: PII block, prompt injection warn · Output: PII redact · 1 tool rules',
		)
		expect(policySummary({ ...policy, enabled: false })).toBe(
			'Disabled — Input: PII block, prompt injection warn · Output: PII redact · 1 tool rules',
		)
	})
})

describe('trace export', () => {
	it('reads the settings', async () => {
		axiosGet.mockResolvedValue({ data: { endpoint: 'https://otel' } })
		expect(await getTraceExport()).toEqual({ endpoint: 'https://otel' })
		expect(axiosGet).toHaveBeenCalledWith(
			'/index.php/apps/hermiq/api/settings/trace-export',
		)
	})

	it('stores the settings and returns the answer', async () => {
		axiosPut.mockResolvedValue({ data: { saved: true } })
		expect(await setTraceExport({ endpoint: 'x' })).toEqual({ saved: true })
		expect(axiosPut).toHaveBeenCalledWith(
			'/index.php/apps/hermiq/api/settings/trace-export',
			{ endpoint: 'x' },
		)
	})
})

describe('githubPublishForm', () => {
	/**
	 * A stand-in component for the publish form's own state and methods.
	 *
	 * @param {object} overrides What the test sets on the component.
	 * @return {object} The component.
	 */
	function component(overrides = {}) {
		const c = {
			t: (app, text) => text,
			$emit: vi.fn(),
			publishToGithub: vi.fn(),
			fetchCredentials: vi.fn(),
			...overrides,
		}
		Object.assign(c, githubPublishForm.data.call(c))
		Object.assign(c, overrides)
		c.doPublish = githubPublishForm.methods.doPublish.bind(c)
		for (const name of ['canPublish', 'visibilityOptions']) {
			Object.defineProperty(c, name, {
				get: githubPublishForm.computed[name].bind(c),
			})
		}
		return c
	}

	it('fetches the credentials when mounted', () => {
		const c = component()
		githubPublishForm.mounted.call(c)
		expect(c.fetchCredentials).toHaveBeenCalledTimes(1)
	})

	it('can publish only with an owner, a repository and a credential', () => {
		const c = component()
		expect(c.canPublish).toBe(false)
		c.form.owner = ' me '
		c.form.repo = '   '
		c.credential = { value: 'c1' }
		expect(c.canPublish).toBe(false)
		c.form.repo = 'repo'
		expect(c.canPublish).toBe(true)
		c.credential = null
		expect(c.canPublish).toBe(false)
	})

	it('offers private and public, private first', () => {
		expect(component().visibilityOptions.map((o) => o.value)).toEqual([
			'private',
			'public',
		])
	})

	it('publishes the trimmed names and emits the repository URL', async () => {
		const c = component()
		c.form.owner = ' me '
		c.form.repo = ' repo '
		c.visibility = { value: 'public' }
		c.credential = { value: 'c1' }
		c.publishToGithub.mockResolvedValue({
			repoUrl: 'https://github.com/me/repo',
		})
		await c.doPublish()
		expect(c.publishToGithub).toHaveBeenCalledWith({
			owner: 'me',
			repo: 'repo',
			visibility: 'public',
			credentialId: 'c1',
		})
		expect(c.$emit).toHaveBeenCalledWith(
			'published',
			'https://github.com/me/repo',
		)
		expect(c.publishing).toBe(false)
		expect(c.publishError).toBe('')
	})

	it('falls back to private and shows a failure in place', async () => {
		const c = component()
		c.visibility = null
		c.publishToGithub.mockRejectedValue(new Error('rate limited'))
		await c.doPublish()
		expect(c.publishToGithub.mock.calls[0][0].visibility).toBe('private')
		expect(c.publishError).toBe('rate limited')
		expect(c.$emit).not.toHaveBeenCalled()
		expect(c.publishing).toBe(false)
	})
})

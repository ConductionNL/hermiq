/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The admin settings panel: the six tabs of board HmAdmin and the sections
 * each holds, the current AI provider and search backend it reads on mount,
 * the two configuration modals it opens, and the Key vault card for the
 * organisation's credentials.
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@conduction/nextcloud-vue', async () => {
	const { h } = await import('vue')
	return {
		CnDialog: (await import('./stubs/nextcloud-vue.js')).CnDialog,
		// The shell draws every tab's slot in a <section data-tab>, so a test can
		// see which tab holds which section. Like the real shell, the first tab
		// shows the default slot (below the version card), not a `tab-<first>` slot.
		CnAdminSettingsShell: {
			name: 'CnAdminSettingsShell',
			props: {
				appId: String,
				appName: String,
				title: String,
				breadcrumbs: Array,
				breadcrumbNote: String,
				docUrl: String,
				look: String,
				showUpdateButton: Boolean,
				showReimport: Boolean,
				tabs: Array,
				tabsVariant: String,
				tabInFragment: Boolean,
				lazyTabs: Boolean,
			},
			emits: ['tab-change'],
			render() {
				return h(
					'div',
					this.tabs.map((tab, index) =>
						h(
							'section',
							{ 'data-tab': tab.id },
							(index === 0
								? this.$slots.default
								: this.$slots[`tab-${tab.id}`])?.() ?? [],
						),
					),
				)
			},
		},
	}
})
vi.mock('../../src/components/settings/CodeSandboxSettings.vue', () => ({
	default: { name: 'CodeSandboxSettings', render: () => null },
}))
vi.mock('../../src/components/settings/AssistantPromptLibrary.vue', () => ({
	default: { name: 'AssistantPromptLibrary', render: () => null },
}))
vi.mock('../../src/components/settings/IntakeSettings.vue', () => ({
	default: { name: 'IntakeSettings', render: () => null },
}))
vi.mock('../../src/components/settings/KeyVaultSettings.vue', () => ({
	default: {
		name: 'KeyVaultSettings',
		props: ['appCredentials'],
		render: () => null,
	},
}))
vi.mock('../../src/components/settings/ModelDefaultsSettings.vue', () => ({
	default: {
		name: 'ModelDefaultsSettings',
		props: ['llmConfig'],
		render: () => null,
	},
}))
vi.mock('../../src/components/settings/PromptCacheSettings.vue', () => ({
	default: {
		name: 'PromptCacheSettings',
		props: ['anthropicConfig'],
		render: () => null,
	},
}))
vi.mock('../../src/components/settings/RemoteAgents.vue', () => ({
	default: { name: 'RemoteAgents', render: () => null },
}))
vi.mock('../../src/components/settings/ReportGroupingSettings.vue', () => ({
	default: { name: 'ReportGroupingSettings', render: () => null },
}))
vi.mock('../../src/components/settings/RunConcurrencySettings.vue', () => ({
	default: { name: 'RunConcurrencySettings', render: () => null },
}))
vi.mock('../../src/components/settings/RunRetentionSettings.vue', () => ({
	default: { name: 'RunRetentionSettings', render: () => null },
}))
vi.mock('../../src/components/settings/SpeechVoiceSettings.vue', () => ({
	default: { name: 'SpeechVoiceSettings', render: () => null },
}))
vi.mock('../../src/components/settings/ComputerTargets.vue', () => ({
	default: { name: 'ComputerTargets', render: () => null },
}))
vi.mock('../../src/components/settings/TalkBridgeSettings.vue', () => ({
	default: { name: 'TalkBridgeSettings', render: () => null },
}))
vi.mock('../../src/components/settings/ValidatedTagSettings.vue', () => ({
	default: { name: 'ValidatedTagSettings', render: () => null },
}))
vi.mock('../../src/modals/LlmProviderModal.vue', () => ({
	default: {
		name: 'LlmProviderModal',
		props: ['show', 'provider'],
		emits: ['close', 'saved'],
		render: () => null,
	},
}))
vi.mock('../../src/modals/BackupSettingsModal.vue', () => ({
	default: {
		name: 'BackupSettingsModal',
		props: ['show', 'settings'],
		emits: ['close', 'saved'],
		render: () => null,
	},
}))
vi.mock('../../src/modals/RestoreDialog.vue', () => ({
	default: {
		name: 'RestoreDialog',
		props: ['show'],
		emits: ['close'],
		render: () => null,
	},
}))
vi.mock('../../src/modals/WebResearchSettingsModal.vue', () => ({
	default: {
		name: 'WebResearchSettingsModal',
		props: ['show'],
		emits: ['close', 'saved'],
		render: () => null,
	},
}))
vi.mock('../../src/views/AiFeatureRegister.vue', () => ({
	default: { name: 'AiFeatureRegister', render: () => null },
}))
vi.mock('../../src/api/llm.js', () => ({ getLlmSettings: vi.fn() }))
vi.mock('../../src/api/webResearch.js', () => ({ getWebResearchSettings: vi.fn() }))
vi.mock('../../src/api/backup.js', () => ({
	getBackupSettings: vi.fn(),
	backupNow: vi.fn(),
}))

const llm = await import('../../src/api/llm.js')
const webResearch = await import('../../src/api/webResearch.js')
const backup = await import('../../src/api/backup.js')
const { default: manifest } = await import('../../src/manifest.json')
const {
	default: AdminRoot,
	adminBreadcrumbs,
	adminTabs,
} = await import('../../src/views/AdminRoot.vue')

/**
 * Translate as the identity, filling {placeholders}.
 *
 * @param {string} app The app id.
 * @param {string} text The text.
 * @param {object} vars The placeholders.
 * @return {string} The filled text.
 */
function t(app, text, vars = {}) {
	return text.replace(/\{(\w+)\}/g, (m, k) => (k in vars ? String(vars[k]) : m))
}

const CHILDREN = [
	'AiFeatureRegister',
	'AssistantPromptLibrary',
	'BackupSettingsModal',
	'CodeSandboxSettings',
	'IntakeSettings',
	'KeyVaultSettings',
	'LlmProviderModal',
	'ModelDefaultsSettings',
	'PromptCacheSettings',
	'RemoteAgents',
	'ReportGroupingSettings',
	'RunConcurrencySettings',
	'RestoreDialog',
	'RunRetentionSettings',
	'SpeechVoiceSettings',
	'ComputerTargets',
	'TalkBridgeSettings',
	'ValidatedTagSettings',
	'WebResearchSettingsModal',
]

/**
 * Mount the panel with its child sections stubbed and let it load.
 *
 * @return {Promise<object>} The wrapper.
 */
async function mountPanel() {
	const w = mount(AdminRoot, { global: { mocks: { t } } })
	await openTabs(w, 'research', 'backups')
	return w
}

/**
 * Open tabs the way the shell reports it: one `tab-change` per tab.
 *
 * @param {object} w The wrapper.
 * @param {...string} ids The tabs to open, in order.
 * @return {Promise<void>}
 */
async function openTabs(w, ...ids) {
	for (const id of ids) {
		w.findComponent({ name: 'CnAdminSettingsShell' }).vm.$emit('tab-change', id)
	}
	await flushPromises()
}

/**
 * The two "current" labels: the default row of the AI providers card and the
 * search backend.
 *
 * @param {object} w The wrapper.
 * @return {Array<string>} The labels.
 */
function current(w) {
	const rows = w.findAll('.hermiq-admin-settings__provider-row')
	const chosen = rows.find((row) =>
		row.find('.hermiq-admin-settings__provider-status--default').exists(),
	)
	return [
		chosen ? chosen.find('.hermiq-admin-settings__provider-name').text() : null,
		...w.findAll('.hermiq-admin-settings__provider strong').map((s) => s.text()),
	]
}

beforeEach(() => {
	vi.clearAllMocks()
	backup.getBackupSettings.mockResolvedValue({
		enabled: false,
		folder: 'Hermiq backups',
		hour: 2,
		keep: 14,
		includeSessions: false,
		ownerUid: '',
	})
})

describe('AdminRoot', () => {
	// admin-settings-tabs 2.2: General reads only what General shows; a tab's
	// own settings are read the first time that tab opens, and only then.
	it('reads web research and backup settings only when their tab opens, once', async () => {
		llm.getLlmSettings.mockResolvedValue({ chatProvider: 'openai' })
		webResearch.getWebResearchSettings.mockResolvedValue({
			searchProvider: 'searxng',
		})

		const w = mount(AdminRoot, { global: { mocks: { t } } })
		await flushPromises()

		expect(llm.getLlmSettings).toHaveBeenCalledTimes(1)
		expect(webResearch.getWebResearchSettings).not.toHaveBeenCalled()
		expect(backup.getBackupSettings).not.toHaveBeenCalled()

		await openTabs(w, 'runs', 'research', 'general', 'research')
		expect(webResearch.getWebResearchSettings).toHaveBeenCalledTimes(1)
		expect(backup.getBackupSettings).not.toHaveBeenCalled()
		expect(current(w)).toEqual(['OpenAI', 'SearXNG (self-hosted)'])

		await openTabs(w, 'backups', 'backups')
		expect(backup.getBackupSettings).toHaveBeenCalledTimes(1)
		expect(llm.getLlmSettings).toHaveBeenCalledTimes(1)
	})

	it.each([
		['openai', 'searxng', ['OpenAI', 'SearXNG (self-hosted)']],
		['nextcloud', 'generic-json', ['Nextcloud AI', 'Generic JSON search API']],
		['mistral', 'brave', ['mistral', 'brave']],
		// No hermiq provider saved: Nextcloud AI is the default (use-nextcloud-ai-settings).
		['', undefined, ['Nextcloud AI', 'Not configured']],
	])(
		'names provider %p and search backend %p',
		async (chatProvider, searchProvider, labels) => {
			llm.getLlmSettings.mockResolvedValue({ chatProvider })
			webResearch.getWebResearchSettings.mockResolvedValue({ searchProvider })

			const w = await mountPanel()

			expect(llm.getLlmSettings).toHaveBeenCalledTimes(1)
			expect(webResearch.getWebResearchSettings).toHaveBeenCalledTimes(1)
			expect(current(w)).toEqual(labels)
		},
	)

	it('names an OpenAI-compatible endpoint by its label, and by its kind without one', async () => {
		llm.getLlmSettings.mockResolvedValue({
			chatProvider: 'openai-compatible',
			openaiCompatibleConfig: { label: ' vLLM Rekencentrum ' },
		})
		webResearch.getWebResearchSettings.mockResolvedValue({})
		expect(current(await mountPanel())[0]).toBe(
			'vLLM Rekencentrum (OpenAI-compatible)',
		)

		llm.getLlmSettings.mockResolvedValue({
			chatProvider: 'openai-compatible',
			openaiCompatibleConfig: {},
		})
		expect(current(await mountPanel())[0]).toBe('OpenAI-compatible endpoint')
	})

	it('reads the configuration again after a save, so the card shows the saved default', async () => {
		llm.getLlmSettings.mockResolvedValue({
			chatProvider: 'ollama',
			ollamaConfig: { chatModel: 'qwen2.5' },
		})
		webResearch.getWebResearchSettings.mockResolvedValue({})
		const w = await mountPanel()
		const modal = w.findComponent({ name: 'LlmProviderModal' })

		llm.getLlmSettings.mockResolvedValue({
			chatProvider: 'openai-compatible',
			openaiCompatibleConfig: {
				label: 'vLLM Rekencentrum',
				baseUrl: 'https://llm.example.nl/v1',
			},
			ollamaConfig: { chatModel: 'qwen2.5' },
		})
		await modal.vm.$emit('saved', 'openai-compatible', 'vLLM Rekencentrum')
		await flushPromises()
		expect(current(w)[0]).toBe('vLLM Rekencentrum (OpenAI-compatible)')
		// The earlier default stays on the card as a connected provider.
		expect(
			w
				.findAll('.hermiq-admin-settings__provider-row')
				.map((r) => r.attributes('data-provider')),
		).toEqual(['openai-compatible', 'ollama', 'nextcloud'])
		expect(llm.getLlmSettings).toHaveBeenCalledTimes(2)
	})

	it('falls back to Nextcloud AI and no search backend when the settings cannot be read', async () => {
		llm.getLlmSettings.mockRejectedValue(new Error('down'))
		webResearch.getWebResearchSettings.mockRejectedValue(new Error('down'))

		const w = await mountPanel()

		expect(current(w)).toEqual(['Nextcloud AI', 'Not configured'])
	})

	it('opens the provider modal on a row with Edit, and empty with Add provider (admin-settings-tabs 1.5)', async () => {
		llm.getLlmSettings.mockResolvedValue({
			chatProvider: 'openai',
			openaiConfig: { credentialId: 'c1', chatModel: 'gpt-4.1' },
		})
		webResearch.getWebResearchSettings.mockResolvedValue({})
		const w = await mountPanel()
		const modal = () => w.findComponent({ name: 'LlmProviderModal' })
		const button = (label) =>
			w.findAllComponents({ name: 'NcButton' }).find((b) => b.text() === label)

		expect(modal().props('show')).toBe(false)
		const rows = w.findAll('.hermiq-admin-settings__provider-row')
		expect(rows.map((r) => r.attributes('data-provider'))).toEqual([
			'openai',
			'nextcloud',
		])
		expect(rows[0].text()).toContain(
			'gpt-4.1 · key from the key vault · Chat completions',
		)
		expect(rows[0].text()).toContain('Default')
		expect(rows[1].text()).toContain('Connected')

		await rows[1].findComponent({ name: 'NcButton' }).vm.$emit('click')
		expect(modal().props()).toMatchObject({ show: true, provider: 'nextcloud' })
		await modal().vm.$emit('close')
		expect(modal().props('show')).toBe(false)

		await button('Add provider').vm.$emit('click')
		expect(modal().props()).toMatchObject({ show: true, provider: '' })

		llm.getLlmSettings.mockResolvedValue({
			chatProvider: 'ollama',
			ollamaConfig: { chatModel: 'llama3.3' },
		})
		await modal().vm.$emit('saved', 'ollama')
		await modal().vm.$emit('close')
		await flushPromises()
		expect(modal().props('show')).toBe(false)
		expect(current(w)[0]).toBe('Ollama (local)')
	})

	it('opens the web research modal and shows what it saved, or nothing', async () => {
		llm.getLlmSettings.mockResolvedValue({})
		webResearch.getWebResearchSettings.mockResolvedValue({
			searchProvider: 'searxng',
		})
		const w = await mountPanel()
		const modal = () => w.findComponent({ name: 'WebResearchSettingsModal' })

		await w
			.findAllComponents({ name: 'NcButton' })
			.find((b) => b.text().includes('Configure web research'))
			.vm.$emit('click')
		expect(modal().props('show')).toBe(true)

		await modal().vm.$emit('saved', 'generic-json')
		expect(current(w)[1]).toBe('Generic JSON search API')
		await modal().vm.$emit('saved', '')
		expect(current(w)[1]).toBe('Not configured')
		await modal().vm.$emit('close')
		expect(modal().props('show')).toBe(false)
	})

	it('hosts every section and manages organisation credentials for the app', async () => {
		llm.getLlmSettings.mockResolvedValue({})
		webResearch.getWebResearchSettings.mockResolvedValue({})
		const w = await mountPanel()

		expect(
			w.findAll('nc-settingssection').map((s) => s.attributes('data-name')),
		).toEqual([
			'AI providers',
			'Key vault',
			'Fallback and multiple models',
			'Cache',
			'AI features',
			'Assistant prompts',
			'Conversational intake',
			'Validated documents',
			'Report grouping',
			'Voices for translated recordings',
			'Scheduled runs in parallel',
			'AI run retention',
			'Trace export',
			'Code sandbox',
			'Computer targets',
			'Web research',
			'Talk chat bridge',
			'Remote agents',
			'Backups',
		])
		// The Key vault card keeps the anchor the connection registry links to.
		expect(
			w
				.find('[data-id="section-organisation-credentials"]')
				.attributes('data-name'),
		).toBe('Key vault')
		for (const name of CHILDREN) {
			expect(w.findComponent({ name }).exists(), name).toBe(true)
		}
		expect(
			w.findComponent({ name: 'KeyVaultSettings' }).props('appCredentials'),
		).toEqual(manifest.credentials || [])
		// The credential manager opens from the card's Add key, not on the page.
		expect(w.findComponent({ name: 'CnCredentials' }).exists()).toBe(false)
	})

	describe('tabs (admin-settings-tabs)', () => {
		it('lists the six tabs of board HmAdmin in its order', () => {
			expect(adminTabs(t)).toEqual([
				{ id: 'general', label: 'General' },
				{ id: 'assistants', label: 'Assistants' },
				{ id: 'runs', label: 'Runs' },
				{ id: 'research', label: 'Web research' },
				{ id: 'integrations', label: 'Integrations' },
				{ id: 'backups', label: 'Backups' },
			])
		})

		it('draws the page in the board look with its Documentation button, underline tabs, the tab in the fragment and only the open tab', async () => {
			llm.getLlmSettings.mockResolvedValue({})
			webResearch.getWebResearchSettings.mockResolvedValue({})
			const shell = (await mountPanel()).findComponent({
				name: 'CnAdminSettingsShell',
			})

			expect(shell.props()).toEqual({
				appId: 'hermiq',
				appName: 'Hermiq',
				title: 'Hermiq',
				breadcrumbs: [
					{
						label: 'Administration settings',
						href: '/index.php/settings/admin',
					},
					{ label: 'Hermiq' },
					// mountPanel opens Web research, then Backups.
					{ label: 'Backups' },
				],
				breadcrumbNote:
					'applies to the whole instance; agents, skills and runs live in the app itself',
				docUrl: 'https://hermiq.conduction.nl/docs/intro',
				look: 'board',
				showUpdateButton: false,
				showReimport: false,
				tabs: adminTabs(t),
				tabsVariant: 'underline',
				tabInFragment: true,
				lazyTabs: true,
			})
		})

		it('names the open tab last in the header path, as board HmAdmin draws it (admin-settings-tabs 2.2)', async () => {
			llm.getLlmSettings.mockResolvedValue({})
			webResearch.getWebResearchSettings.mockResolvedValue({})
			backup.getBackupSettings.mockResolvedValue({ enabled: false })
			const shell = (await mountPanel()).findComponent({
				name: 'CnAdminSettingsShell',
			})

			shell.vm.$emit('tab-change', 'runs')
			await flushPromises()

			expect(shell.props('breadcrumbs').map((crumb) => crumb.label)).toEqual([
				'Administration settings',
				'Hermiq',
				'Runs',
			])
		})

		it('builds the path from the tabs, falling back to the first tab for an unknown id', () => {
			const tabs = adminTabs(t)
			expect(adminBreadcrumbs(t, tabs, 'backups', '/admin')).toEqual([
				{ label: 'Administration settings', href: '/admin' },
				{ label: 'Hermiq' },
				{ label: 'Backups' },
			])
			expect(adminBreadcrumbs(t, tabs, 'nope', '/admin')[2]).toEqual({
				label: 'General',
			})
			expect(adminBreadcrumbs(t, [], 'general', '/admin')).toHaveLength(2)
		})

		it('hands the Cache card the stored Anthropic block from the one settings read (admin-settings-tabs 1.4)', async () => {
			llm.getLlmSettings.mockResolvedValue({
				anthropicConfig: { promptCaching: false, promptCacheTtl: '1h' },
			})
			webResearch.getWebResearchSettings.mockResolvedValue({})
			const w = await mountPanel()

			expect(
				w
					.find('section[data-tab="general"]')
					.findComponent({ name: 'PromptCacheSettings' })
					.exists(),
			).toBe(true)
			expect(
				w
					.findComponent({ name: 'PromptCacheSettings' })
					.props('anthropicConfig'),
			).toEqual({ promptCaching: false, promptCacheTtl: '1h' })
			expect(llm.getLlmSettings).toHaveBeenCalledTimes(1)
		})

		it('hands the Fallback card the stored configuration from the one settings read (admin-settings-tabs 1.8)', async () => {
			const config = {
				chatProvider: 'ollama',
				modelDefaults: { attemptsBeforeSwitch: 2 },
			}
			llm.getLlmSettings.mockResolvedValue(config)
			webResearch.getWebResearchSettings.mockResolvedValue({})
			const w = await mountPanel()

			expect(
				w
					.find('section[data-tab="general"]')
					.findComponent({ name: 'ModelDefaultsSettings' })
					.props('llmConfig'),
			).toEqual(config)
			expect(llm.getLlmSettings).toHaveBeenCalledTimes(1)
		})

		it('puts every section on its tab', async () => {
			llm.getLlmSettings.mockResolvedValue({})
			webResearch.getWebResearchSettings.mockResolvedValue({})
			const w = await mountPanel()
			const onTab = (id) =>
				w
					.findAll(`section[data-tab="${id}"] nc-settingssection`)
					.map((s) => s.attributes('data-name'))

			expect(onTab('general')).toEqual([
				'AI providers',
				'Key vault',
				'Fallback and multiple models',
				'Cache',
				'AI features',
			])
			expect(
				w
					.find(
						'section[data-tab="general"] [data-id="section-organisation-credentials"]',
					)
					.exists(),
			).toBe(true)
			expect(onTab('assistants')).toEqual([
				'Assistant prompts',
				'Conversational intake',
				'Validated documents',
				'Report grouping',
				'Voices for translated recordings',
			])
			expect(onTab('runs')).toEqual([
				'Scheduled runs in parallel',
				'AI run retention',
				'Trace export',
				'Code sandbox',
				'Computer targets',
			])
			expect(onTab('research')).toEqual(['Web research'])
			expect(onTab('integrations')).toEqual([
				'Talk chat bridge',
				'Remote agents',
			])
			expect(onTab('backups')).toEqual(['Backups'])
		})

		it('puts General in the default slot, so the version card heads it (board HmAdmin)', async () => {
			llm.getLlmSettings.mockResolvedValue({})
			webResearch.getWebResearchSettings.mockResolvedValue({})
			const w = await mountPanel()
			const slots = w.findComponent({ name: 'CnAdminSettingsShell' }).vm.$slots

			expect(typeof slots.default).toBe('function')
			expect(slots['tab-general']).toBeUndefined()
		})
	})

	describe('backups (operations-backup-and-restore)', () => {
		/**
		 * The "Back up now" button.
		 *
		 * @param {object} w The wrapper.
		 * @return {object} The button.
		 */
		const backUpNow = (w) =>
			w
				.findAllComponents({ name: 'NcButton' })
				.find(
					(b) =>
						b.text().includes('Back up now')
						|| b.text().includes('Backup queued'),
				)

		it('opens the restore dialog and closes it again', async () => {
			llm.getLlmSettings.mockResolvedValue({})
			webResearch.getWebResearchSettings.mockResolvedValue({})
			const w = await mountPanel()
			const dialog = () => w.findComponent({ name: 'RestoreDialog' })

			expect(dialog().props('show')).toBe(false)
			await w
				.findAllComponents({ name: 'NcButton' })
				.find((b) => b.attributes('data-data-testid') === 'restore-open')
				.vm.$emit('click')
			expect(dialog().props('show')).toBe(true)
			await dialog().vm.$emit('close')
			expect(dialog().props('show')).toBe(false)
		})

		it('says backups are off and offers no backup before settings are saved', async () => {
			llm.getLlmSettings.mockResolvedValue({})
			webResearch.getWebResearchSettings.mockResolvedValue({})
			const w = await mountPanel()

			expect(backup.getBackupSettings).toHaveBeenCalledTimes(1)
			expect(w.find('[data-testid="backup-summary"]').text()).toBe(
				'Nightly backups are off.',
			)
			expect(backUpNow(w).vm.$attrs.disabled).toBe(true)
		})

		it('summarises the schedule and queues a backup now', async () => {
			llm.getLlmSettings.mockResolvedValue({})
			webResearch.getWebResearchSettings.mockResolvedValue({})
			backup.getBackupSettings.mockResolvedValue({
				enabled: true,
				folder: 'Back-ups',
				hour: 3,
				keep: 7,
				includeSessions: false,
				ownerUid: 'admin',
			})
			backup.backupNow.mockResolvedValue({ queued: true })
			const w = await mountPanel()

			expect(w.find('[data-testid="backup-summary"]').text()).toBe(
				'Every night at 03:00 into "Back-ups", keeping 7 per organisation.',
			)
			await backUpNow(w).vm.$emit('click')
			await flushPromises()
			expect(backup.backupNow).toHaveBeenCalledTimes(1)
			expect(backUpNow(w).text()).toBe('Backup queued')
			expect(backUpNow(w).vm.$attrs.disabled).toBe(true)
		})

		it('opens the backup modal with the stored settings and shows what it saved', async () => {
			llm.getLlmSettings.mockResolvedValue({})
			webResearch.getWebResearchSettings.mockResolvedValue({})
			const w = await mountPanel()
			const modal = () => w.findComponent({ name: 'BackupSettingsModal' })

			expect(modal().props('show')).toBe(false)
			await w
				.findAllComponents({ name: 'NcButton' })
				.find((b) => b.text().includes('Configure backups'))
				.vm.$emit('click')
			expect(modal().props('show')).toBe(true)
			expect(modal().props('settings').folder).toBe('Hermiq backups')

			await modal().vm.$emit('saved', {
				enabled: true,
				folder: 'X',
				hour: 23,
				keep: 1,
				includeSessions: true,
				ownerUid: 'admin',
			})
			expect(w.find('[data-testid="backup-summary"]').text()).toBe(
				'Every night at 23:00 into "X", keeping 1 per organisation.',
			)
			expect(backUpNow(w).vm.$attrs.disabled).toBe(false)
		})

		it('reads a failure to load the settings as off', async () => {
			llm.getLlmSettings.mockResolvedValue({})
			webResearch.getWebResearchSettings.mockResolvedValue({})
			backup.getBackupSettings.mockRejectedValue(new Error('403'))
			const w = await mountPanel()

			expect(w.find('[data-testid="backup-summary"]').text()).toBe(
				'Nightly backups are off.',
			)
		})
	})
})

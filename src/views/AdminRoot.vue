<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
 Nextcloud admin app-settings panel.

 One CnAdminSettingsShell in the board look with six tabs (admin-settings-tabs,
 board HmAdmin): General, Assistants, Runs, Web research, Integrations and
 Backups. The open tab is the URL fragment and only the open tab is mounted;
 the data the sections show is read once on mount, whichever tab is open.

 Mounted into `#hermiq-settings` by `src/settings.js` (which
 itself is loaded from `templates/settings/admin.php` via
 `Util::addScript`). This is the panel users reach via Nextcloud's
 "Administration settings" → "Hermiq".

 It carries the "before the app boots" wiring that the manifest-driven
 SPA cannot. The AI provider section explains that Hermiq uses Nextcloud's
 own AI settings (use-nextcloud-ai-settings), links there, and shows per
 task type whether a Nextcloud provider is ready. Choosing a direct
 provider instead stays possible; that picker lives in
 src/modals/LlmProviderModal.vue (modal-isolation gate).

 Also hosts the web-research backend configuration (web-research-tool):
 the pluggable search endpoint/provider shape and the web.fetch
 egress-governance knobs. That picker lives in
 src/modals/WebResearchSettingsModal.vue (modal-isolation gate).

 Also hosts the AI-feature governance register (ai-features-to-admin): the
 EU AI Act risk-classification + DPO-acknowledgement gate that must be
 satisfied before a feature may be enabled instance-wide. Relocated here
 from the in-app nav (`/ai-features`) because it is design-time,
 instance-level governance, not a day-to-day operator page.
 AiFeatureRegister.vue itself is unmodified — only its mount point moves;
 it still reads `is_admin` / `opencatalogi_available` via
 `loadState('hermiq', …)`, now provided by this class's `getForm()`
 instead of DashboardController.

 Also hosts the remote agents (flows-hand-off-and-wait D5): agents on other
 servers reached through an integriq source, in
 src/components/settings/RemoteAgents.vue.

 Also hosts the validated tag (memory-retrieval-scope D2): which restricted
 Nextcloud system tag marks a document as validated, in
 src/components/settings/ValidatedTagSettings.vue.

 Also hosts organisation-scope credential management (agent-credentials): the
 Key vault card (src/components/settings/KeyVaultSettings.vue, board HmAdmin)
 lists the org-wide broker credentials with Rotate, and its Add key opens the
 shared, already-tested `CnCredentials` component mounted `scope="organisation"`,
 where an admin manages the FULL allowed-app list for each org-wide broker
 credential. Personal-scope credentials stay exactly where they already are
 (the app's own in-app "Credentials" settings section, src/App.vue) — this
 admin panel never reintroduces a personal-scope surface.
-->
<template>
	<!-- The shared admin settings shell in the board look, with the tab strip
	     board HmAdmin draws (admin-settings-tabs): the version card heads the
	     first tab, so General's sections sit in the shell's default slot (drawn
	     below the card; a `tab-general` slot would draw above it), every other
	     tab's sections render in its own slot, only the open tab is mounted,
	     and the open tab is the URL fragment (`#runs`). -->
	<CnAdminSettingsShell
		class="hermiq-admin-settings"
		appId="hermiq"
		:appName="t('hermiq', 'Hermiq')"
		:title="t('hermiq', 'Hermiq')"
		:breadcrumbs="breadcrumbs"
		:breadcrumbNote="
			t(
				'hermiq',
				'applies to the whole instance; agents, skills and runs live in the app itself',
			)
		"
		docUrl="https://hermiq.conduction.nl/docs/intro"
		look="board"
		:showUpdateButton="false"
		:showReimport="false"
		:tabs="tabs"
		tabsVariant="underline"
		tabInFragment
		lazyTabs
		@tabChange="onTabChange">
		<template #default>
			<!-- Board HmAdmin's "AI providers" card: one row per connected
			     provider, the default marked, Edit per row and Add provider. -->
			<NcSettingsSection
				id="section-ai-provider"
				class="hermiq-admin-settings__wide"
				:name="t('hermiq', 'AI providers')"
				:description="
					t(
						'hermiq',
						'Commercial providers, a local model, any OpenAI-compatible address, Nextcloud\'s own task processing or a subscription. Agents choose from these; the model policy per organisation limits the choice.',
					)
				">
				<ul
					class="hermiq-admin-settings__providers"
					data-testid="hermiq-provider-rows">
					<li
						v-for="row in providerRows"
						:key="row.id"
						class="hermiq-admin-settings__provider-row"
						:data-provider="row.id">
						<div class="hermiq-admin-settings__provider-text">
							<strong class="hermiq-admin-settings__provider-name">{{
								row.name
							}}</strong>
							<span class="hermiq-admin-settings__provider-detail">{{
								row.detail
							}}</span>
						</div>
						<span
							class="hermiq-admin-settings__provider-status"
							:class="{
								'hermiq-admin-settings__provider-status--default':
									row.isDefault,
							}"
							>{{ row.status }}</span
						>
						<NcButton
							variant="secondary"
							:aria-label="
								t('hermiq', 'Edit {provider}', {
									provider: row.name,
								})
							"
							@click="openProvider(row.id)">
							{{ t('hermiq', 'Edit') }}
						</NcButton>
					</li>
				</ul>

				<ul
					v-if="usesNextcloudAi"
					class="hermiq-admin-settings__task-types"
					data-testid="hermiq-nextcloud-ai-status">
					<li
						v-for="row in taskTypeRows"
						:key="row.key"
						class="hermiq-admin-settings__task-type">
						<span class="hermiq-admin-settings__provider-label"
							>{{ row.label }}:</span
						>
						<strong v-if="row.available">{{
							t('hermiq', 'Ready: {provider}', {
								provider: row.provider,
							})
						}}</strong>
						<strong v-else>{{ t('hermiq', 'No provider') }}</strong>
					</li>
				</ul>

				<NcNoteCard v-if="nextcloudAiMissing" type="warning">
					{{ nextcloudAi.adminMessage }}
				</NcNoteCard>

				<div
					v-if="retrievalTier"
					class="hermiq-admin-settings__provider"
					data-testid="retrieval-tier">
					<span class="hermiq-admin-settings__provider-label"
						>{{ t('hermiq', 'Semantic search') }}:</span
					>
					<strong>{{ retrievalTierLabel }}</strong>
				</div>

				<div class="hermiq-admin-settings__actions">
					<NcButton variant="secondary" @click="openProvider('')">
						<template #icon>
							<Plus :size="20" />
						</template>
						{{ t('hermiq', 'Add provider') }}
					</NcButton>
					<NcButton
						v-if="nextcloudAi.settingsUrl"
						variant="tertiary"
						:href="nextcloudAi.settingsUrl">
						<template #icon>
							<OpenInNew :size="20" />
						</template>
						{{ t('hermiq', 'Open Artificial intelligence settings') }}
					</NcButton>
				</div>

				<LlmProviderModal
					:show="showModal"
					:provider="modalProvider"
					@close="showModal = false"
					@saved="onSaved" />
			</NcSettingsSection>

			<!-- Board HmAdmin's Key vault card: the broker credentials as a table with
			     Rotate (admin-settings-tabs 1.9); Add key opens CnCredentials. -->
			<NcSettingsSection
				id="section-organisation-credentials"
				class="hermiq-admin-settings__wide"
				:name="t('hermiq', 'Key vault')"
				:description="
					t(
						'hermiq',
						'Model keys are kept here centrally and encrypted, not in an agent. An agent gets a key only during a run.',
					)
				">
				<KeyVaultSettings
					:appCredentials="(manifest && manifest.credentials) || []" />
			</NcSettingsSection>

			<!-- Board HmAdmin's "Fallback and multiple models" card: the
			     instance's model defaults (admin-settings-tabs 1.8). -->
			<NcSettingsSection
				id="section-model-defaults"
				class="hermiq-admin-settings__wide"
				:name="t('hermiq', 'Fallback and multiple models')"
				:description="
					t(
						'hermiq',
						'What happens when a provider fails, and whether several models give one answer together.',
					)
				">
				<ModelDefaultsSettings :llmConfig="llmConfig" />
			</NcSettingsSection>

			<!-- Board HmAdmin's Cache card: the prompt cache at the provider. -->
			<NcSettingsSection
				id="section-cache"
				class="hermiq-admin-settings__wide"
				:name="t('hermiq', 'Cache')"
				:description="
					t(
						'hermiq',
						'Repeated parts of a prompt, such as long instructions and contexts, are kept by the provider for a short while. That saves cost and waiting time.',
					)
				">
				<PromptCacheSettings :anthropicConfig="anthropicConfig" />
			</NcSettingsSection>

			<!-- The register's table spans the full row, like the board's wide tables. -->
			<NcSettingsSection
				class="hermiq-admin-settings__wide"
				:name="t('hermiq', 'AI features')"
				:description="
					t(
						'hermiq',
						'Review the EU AI Act risk classification of each AI feature and acknowledge it as DPO before it may be enabled instance-wide.',
					)
				">
				<AiFeatureRegister />
			</NcSettingsSection>
		</template>

		<template #tab-assistants>
			<NcSettingsSection
				:name="t('hermiq', 'Assistant prompts')"
				:description="
					t(
						'hermiq',
						'The prompts the assistant offers on a record, with the exact text that is sent to the model. Read them here when you need to explain an answer, and switch them off in one act when you need to stop giving any.',
					)
				">
				<AssistantPromptLibrary />
			</NcSettingsSection>

			<NcSettingsSection
				:name="t('hermiq', 'Conversational intake')"
				:description="
					t(
						'hermiq',
						'How certain the intake has to be before it files a request on somebody’s behalf. Under this, the conversation goes to a person instead, carrying everything that was said.',
					)
				">
				<IntakeSettings />
			</NcSettingsSection>

			<NcSettingsSection
				id="section-validated-documents"
				:name="t('hermiq', 'Validated documents')"
				:description="
					t(
						'hermiq',
						'The Nextcloud tag that marks a document as validated. An agent set to answer only from validated documents searches only files carrying it, and declines without asking the model when none of them matches.',
					)
				">
				<ValidatedTagSettings />
			</NcSettingsSection>

			<NcSettingsSection
				:name="t('hermiq', 'Report grouping')"
				:description="
					t(
						'hermiq',
						'Where the line falls between one event and two. Two hundred meldingen about one street-wide power cut should read as one item with a count, and a report that only looks alike should not disappear into it.',
					)
				">
				<ReportGroupingSettings />
			</NcSettingsSection>

			<NcSettingsSection
				:name="t('hermiq', 'Voices for translated recordings')"
				:description="
					t(
						'hermiq',
						'The voice that speaks a translated recording in each language. A language without a voice gets a written translation only.',
					)
				">
				<SpeechVoiceSettings />
			</NcSettingsSection>
		</template>

		<template #tab-runs>
			<NcSettingsSection
				:name="t('hermiq', 'Scheduled runs in parallel')"
				:description="
					t(
						'hermiq',
						'How many scheduled agent runs go at once. The schedule tick hands each due run to a background worker, and each run still runs once. The limit per organisation keeps one organisation\'s nightly agents from holding every worker.',
					)
				">
				<RunConcurrencySettings />
			</NcSettingsSection>

			<NcSettingsSection
				:name="t('hermiq', 'AI run retention')"
				:description="
					t(
						'hermiq',
						'How long the record of an AI run is kept. Each run is written with the retention that applied at the time, so changing this does not move a promise already made. A daily job removes what a run recorded once it expires, and leaves the audit entry itself in place.',
					)
				">
				<RunRetentionSettings />
			</NcSettingsSection>

			<NcSettingsSection
				id="section-trace-export"
				:name="t('hermiq', 'Trace export')"
				:description="
					t(
						'hermiq',
						'Send run and chat traces over OpenTelemetry (OTLP) to a tool such as Langfuse, Grafana Tempo or Jaeger. The export runs in the background and never slows a run.',
					)
				">
				<TraceExportSettings />
			</NcSettingsSection>

			<NcSettingsSection
				:name="t('hermiq', 'Code sandbox')"
				:description="
					t(
						'hermiq',
						'Where the code an agent or a flow runs is executed: in the sandbox app on this server, or at a hosted sandbox provider reached through integriq.',
					)
				">
				<CodeSandboxSettings />
			</NcSettingsSection>

			<NcSettingsSection
				:name="t('hermiq', 'Computer targets')"
				:description="
					t(
						'hermiq',
						'The machines an agent may operate, each reached only through an integriq source whose key stays in the credential broker. A machine is off until you switch it on, and every action on it still needs a person\'s approval.',
					)
				">
				<ComputerTargets />
			</NcSettingsSection>
		</template>

		<template #tab-research>
			<NcSettingsSection
				id="section-web-research"
				:name="t('hermiq', 'Web research')"
				:description="
					t(
						'hermiq',
						'Configure the web-search backend and the web.fetch allowlist/denylist that hermiq.webSearch/hermiq.webFetch run behind.',
					)
				">
				<div class="hermiq-admin-settings__provider">
					<span class="hermiq-admin-settings__provider-label"
						>{{ t('hermiq', 'Search backend') }}:</span
					>
					<strong>{{ currentSearchProviderLabel }}</strong>
				</div>
				<NcButton variant="primary" @click="showWebResearchModal = true">
					<template #icon>
						<Cog :size="20" />
					</template>
					{{ t('hermiq', 'Configure web research') }}
				</NcButton>

				<WebResearchSettingsModal
					:show="showWebResearchModal"
					@close="showWebResearchModal = false"
					@saved="onWebResearchSaved" />
			</NcSettingsSection>
		</template>

		<template #tab-integrations>
			<NcSettingsSection
				:name="t('hermiq', 'Talk chat bridge')"
				:description="
					t(
						'hermiq',
						'Let people converse with an agent from a Nextcloud Talk conversation, including the Talk mobile apps. A conversation only becomes active when a Talk moderator enables the Hermiq bot in it AND an opted-in agent is bound to it here.',
					)
				">
				<TalkBridgeSettings />
			</NcSettingsSection>

			<NcSettingsSection
				id="section-remote-agents"
				:name="t('hermiq', 'Remote agents')"
				:description="
					t(
						'hermiq',
						'Agents on other servers that a local agent may hand work to and wait for. Each is reached through an integriq source, which holds the address and the credential; Hermiq keeps only the agent card it fetched.',
					)
				">
				<RemoteAgents />
			</NcSettingsSection>
		</template>

		<template #tab-backups>
			<NcSettingsSection
				id="section-backups"
				:name="t('hermiq', 'Backups')"
				:description="
					t(
						'hermiq',
						'Back up every organisation\'s hermiq data into a folder in your Files every night: agents, skills, memories, schedules, policies and the other hermiq objects, one file per organisation. Only an administrator sees this section.',
					)
				">
				<p
					class="hermiq-admin-settings__provider"
					data-testid="backup-summary">
					{{ backupSummary }}
				</p>
				<NcButton variant="primary" @click="showBackupModal = true">
					<template #icon>
						<Cog :size="20" />
					</template>
					{{ t('hermiq', 'Configure backups') }}
				</NcButton>
				<NcButton
					:disabled="!backup || !backup.ownerUid || backupQueued"
					@click="onBackupNow">
					{{
						backupQueued
							? t('hermiq', 'Backup queued')
							: t('hermiq', 'Back up now')
					}}
				</NcButton>
				<NcButton
					data-testid="restore-open"
					@click="showRestoreDialog = true">
					{{ t('hermiq', 'Restore') }}
				</NcButton>

				<BackupSettingsModal
					:show="showBackupModal"
					:settings="backup"
					@close="showBackupModal = false"
					@saved="backup = $event" />
				<RestoreDialog
					:show="showRestoreDialog"
					@close="showRestoreDialog = false" />
			</NcSettingsSection>
		</template>
	</CnAdminSettingsShell>
</template>

<script>
import { CnAdminSettingsShell } from '@conduction/nextcloud-vue'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcNoteCard, NcSettingsSection } from '@nextcloud/vue'
import Cog from 'vue-material-design-icons/Cog.vue'
import OpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import AssistantPromptLibrary from '../components/settings/AssistantPromptLibrary.vue'
import CodeSandboxSettings from '../components/settings/CodeSandboxSettings.vue'
import ComputerTargets from '../components/settings/ComputerTargets.vue'
import IntakeSettings from '../components/settings/IntakeSettings.vue'
import KeyVaultSettings from '../components/settings/KeyVaultSettings.vue'
import ModelDefaultsSettings from '../components/settings/ModelDefaultsSettings.vue'
import PromptCacheSettings from '../components/settings/PromptCacheSettings.vue'
import RemoteAgents from '../components/settings/RemoteAgents.vue'
import ReportGroupingSettings from '../components/settings/ReportGroupingSettings.vue'
import RunConcurrencySettings from '../components/settings/RunConcurrencySettings.vue'
import RunRetentionSettings from '../components/settings/RunRetentionSettings.vue'
import SpeechVoiceSettings from '../components/settings/SpeechVoiceSettings.vue'
import TalkBridgeSettings from '../components/settings/TalkBridgeSettings.vue'
import TraceExportSettings from '../components/settings/TraceExportSettings.vue'
import ValidatedTagSettings from '../components/settings/ValidatedTagSettings.vue'
import BackupSettingsModal from '../modals/BackupSettingsModal.vue'
import LlmProviderModal from '../modals/LlmProviderModal.vue'
import RestoreDialog from '../modals/RestoreDialog.vue'
import WebResearchSettingsModal from '../modals/WebResearchSettingsModal.vue'
import AiFeatureRegister from './AiFeatureRegister.vue'
import { backupNow, getBackupSettings } from '../api/backup.js'
import { getLlmSettings } from '../api/llm.js'
import { getRetrievalTier } from '../api/retrievalTier.js'
import { getWebResearchSettings } from '../api/webResearch.js'
import manifest from '../manifest.json'
import { providerRows } from './adminProviderRows.js'

const SEARCH_PROVIDER_LABELS = {
	searxng: 'SearXNG (self-hosted)',
	'generic-json': 'Generic JSON search API',
}

/**
 * What the admin reads about the retrieval tier.
 *
 * @param {{tier: string, reason: string}|null} tier The tier from the settings read-out.
 * @param {(app: string, text: string) => string} t The translate function.
 * @return {string} The label.
 * @spec openspec/changes/archive/2026-11-28-vector-rag/tasks.md#task-4-1
 */
export function retrievalTierLabel(tier, t) {
	if (tier && tier.tier === 'vector-live') {
		return t('hermiq', 'Vector search through Open Register')
	}
	if (tier && tier.reason === 'no-embedding-backend') {
		return t(
			'hermiq',
			'Keyword search: Open Register has no embedding provider configured',
		)
	}
	return t('hermiq', 'Keyword search: this Open Register has no vector search')
}

/**
 * The admin page's tabs, in the order board HmAdmin draws them, with the
 * sections each holds. Ids are the address (`#runs`); keep them once shipped.
 *
 * @param {(app: string, text: string) => string} t The translate function.
 * @return {Array<{id: string, label: string}>} The tabs for CnAdminSettingsShell.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.1
 */
export function adminTabs(t) {
	return [
		// Version card (the shell), AI providers, AI features, key vault, fallback, cache.
		{ id: 'general', label: t('hermiq', 'General') },
		// Assistant prompts, conversational intake, validated documents, report grouping, voices.
		{ id: 'assistants', label: t('hermiq', 'Assistants') },
		// Scheduled runs in parallel, run retention, trace export, code sandbox, computer targets.
		{ id: 'runs', label: t('hermiq', 'Runs') },
		{ id: 'research', label: t('hermiq', 'Web research') },
		// Talk chat bridge, remote agents.
		{ id: 'integrations', label: t('hermiq', 'Integrations') },
		{ id: 'backups', label: t('hermiq', 'Backups') },
	]
}

/**
 * The path board HmAdmin draws under the page title: Administration
 * settings (a link to Nextcloud's admin settings), the app, the open tab.
 *
 * @param {(app: string, text: string) => string} t The translate function.
 * @param {Array<{id: string, label: string}>} tabs The page's tabs.
 * @param {string} openTab The id of the open tab; an unknown id names the first tab.
 * @param {string} adminUrl The address of Nextcloud's admin settings.
 * @return {Array<{label: string, href?: string}>} The crumbs for CnAdminSettingsShell.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-2.2
 */
export function adminBreadcrumbs(t, tabs, openTab, adminUrl) {
	const tab = tabs.find((candidate) => candidate.id === openTab) || tabs[0]
	return [
		{ label: t('hermiq', 'Administration settings'), href: adminUrl },
		{ label: t('hermiq', 'Hermiq') },
		...(tab ? [{ label: tab.label }] : []),
	]
}

export default {
	name: 'AdminRoot',
	components: {
		AiFeatureRegister,
		AssistantPromptLibrary,
		BackupSettingsModal,
		CnAdminSettingsShell,
		Cog,
		LlmProviderModal,
		RestoreDialog,
		NcButton,
		NcNoteCard,
		OpenInNew,
		Plus,
		ModelDefaultsSettings,
		PromptCacheSettings,
		CodeSandboxSettings,
		IntakeSettings,
		KeyVaultSettings,
		NcSettingsSection,
		RemoteAgents,
		ReportGroupingSettings,
		RunRetentionSettings,
		SpeechVoiceSettings,
		RunConcurrencySettings,
		ComputerTargets,
		TalkBridgeSettings,
		TraceExportSettings,
		ValidatedTagSettings,
		WebResearchSettingsModal,
	},

	data() {
		return {
			showModal: false,
			chatProvider: null,
			// The stored (masked) LLM configuration, for the AI providers card (admin-settings-tabs 1.5).
			llmConfig: null,
			// The provider the modal opens on: a row's id, or '' for Add provider.
			modalProvider: '',
			// The stored Anthropic block, for the Cache card (admin-settings-tabs 1.4).
			anthropicConfig: null,
			// Nextcloud AI readiness per task type hermiq consumes, the admin
			// message and the link to Nextcloud's AI settings
			// (use-nextcloud-ai-settings).
			nextcloudAi: { taskTypes: {}, adminMessage: '', settingsUrl: '' },
			showWebResearchModal: false,
			searchProvider: null,
			// operations-backup-and-restore: the stored backup settings, null until read.
			backup: null,
			showBackupModal: false,
			showRestoreDialog: false,
			backupQueued: false,
			// admin-settings-tabs 2.2: the tabs whose own settings have been read.
			tabsRead: [],
			// admin-settings-tabs 2.2: the open tab, named last in the header's path.
			openTab: 'general',
			// Which tier semantic and hybrid RAG run on (vector-rag), read-only.
			retrievalTier: null,
			// The app's own manifest.json — read-only, for CnCredentials'
			// "what {app} uses" informational list (agent-credentials).
			manifest,
		}
	},

	computed: {
		/**
		 * The tab strip of board HmAdmin.
		 *
		 * @return {Array<{id: string, label: string}>} The tabs.
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.1
		 */
		tabs() {
			return adminTabs(this.t)
		},

		/**
		 * The header's path, as board HmAdmin draws it.
		 *
		 * @return {Array<{label: string, href?: string}>} The crumbs.
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-2.2
		 */
		breadcrumbs() {
			return adminBreadcrumbs(
				this.t,
				this.tabs,
				this.openTab,
				generateUrl('/settings/admin'),
			)
		},

		/**
		 * One line on the backup: off, or when, where and how many are kept.
		 *
		 * @return {string} The line.
		 * @spec openspec/specs/backup-restore/spec.md#requirement-an-administrator-can-back-up-an-organisations-hermiq-data-to-files-on-a-schedule-req-bkup-001
		 */
		backupSummary() {
			if (!this.backup || !this.backup.enabled) {
				return this.t('hermiq', 'Nightly backups are off.')
			}
			return this.t(
				'hermiq',
				'Every night at {hour}:00 into "{folder}", keeping {keep} per organisation.',
				{
					hour: String(this.backup.hour).padStart(2, '0'),
					folder: this.backup.folder,
					keep: this.backup.keep,
				},
			)
		},

		/**
		 * The AI providers card's rows, as board HmAdmin draws them: the
		 * default first, then every other connected provider.
		 *
		 * @return {Array<object>} Rows of { id, name, detail, isDefault, status }.
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.5
		 */
		providerRows() {
			return providerRows(
				this.llmConfig || { chatProvider: this.chatProvider },
				this.t,
			)
		},

		/**
		 * Whether hermiq runs on Nextcloud AI: no hermiq-specific provider is
		 * saved, or `nextcloud` is.
		 *
		 * @return {boolean} True on Nextcloud AI.
		 *
		 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-5-1
		 */
		usesNextcloudAi() {
			return !this.chatProvider || this.chatProvider === 'nextcloud'
		},

		/**
		 * One row per task type hermiq consumes, with its readiness.
		 *
		 * @return {Array<object>} Rows of { key, label, available, provider }.
		 *
		 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-5-1
		 */
		taskTypeRows() {
			const labels = {
				chat: this.t('hermiq', 'Chat'),
				chatWithTools: this.t('hermiq', 'Chat with tools'),
				text: this.t('hermiq', 'Plain text'),
			}
			const types = this.nextcloudAi.taskTypes || {}
			return Object.keys(labels).map((key) => ({
				key,
				label: labels[key],
				available: Boolean(types[key] && types[key].available),
				provider: (types[key] && types[key].provider) || '',
			}))
		},

		/**
		 * Whether a task type hermiq needs has no Nextcloud provider.
		 *
		 * @return {boolean} True when the admin message should show.
		 *
		 * @spec openspec/changes/archive/2026-11-20-use-nextcloud-ai-settings/tasks.md#task-5-1
		 */
		nextcloudAiMissing() {
			return (
				this.usesNextcloudAi
				&& this.taskTypeRows.some((row) => !row.available)
			)
		},

		/**
		 * Human-readable name of the current search backend, or a "not configured" hint.
		 *
		 * @return {string} The label.
		 *
		 * @spec exclude Trivial computed display helper; no behavioural spec.
		 */
		currentSearchProviderLabel() {
			if (!this.searchProvider) {
				return this.t('hermiq', 'Not configured')
			}
			return SEARCH_PROVIDER_LABELS[this.searchProvider] || this.searchProvider
		},

		/**
		 * The retrieval tier as the admin reads it.
		 *
		 * @return {string} The label.
		 * @spec openspec/changes/archive/2026-11-28-vector-rag/tasks.md#task-4-1
		 */
		retrievalTierLabel() {
			return retrievalTierLabel(this.retrievalTier, this.t)
		},
	},

	/**
	 * @spec openspec/changes/taskprocessing-consume-ui/tasks.md#task-2-3
	 */
	mounted() {
		this.refresh()
		this.refreshRetrievalTier()
	},

	methods: {
		/**
		 * Read a tab's own settings the first time that tab opens, so General
		 * reads only what General shows (admin-settings-tabs 2.2, the settings
		 * floor), and remember the open tab for the header's path. The shell
		 * emits `tab-change` on mount too when the address
		 * opens another tab (`#research`, `#backups`).
		 *
		 * @param {string} id The tab that opened.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-2.2
		 */
		onTabChange(id) {
			this.openTab = id
			const readers = {
				research: this.refreshWebResearch,
				backups: this.refreshBackup,
			}
			if (!readers[id] || this.tabsRead.includes(id)) {
				return
			}
			this.tabsRead.push(id)
			readers[id]()
		},

		/**
		 * Read the backup settings; a failure leaves the section saying backups are off.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/backup-restore/spec.md#requirement-an-administrator-can-back-up-an-organisations-hermiq-data-to-files-on-a-schedule-req-bkup-001
		 */
		async refreshBackup() {
			try {
				this.backup = await getBackupSettings()
			} catch {
				this.backup = null
			}
		},

		/**
		 * Queue a backup now.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/backup-restore/spec.md#requirement-an-administrator-can-back-up-an-organisations-hermiq-data-to-files-on-a-schedule-req-bkup-001
		 */
		async onBackupNow() {
			try {
				await backupNow()
				this.backupQueued = true
			} catch {
				this.backupQueued = false
			}
		},

		/**
		 * Fetch the current provider selection for display.
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/changes/taskprocessing-consume-ui/tasks.md#task-2-3
		 * @spec openspec/changes/models-provider-connections/specs/llm-provider-connections/spec.md#requirement-an-admin-can-connect-an-openai-compatible-endpoint-by-name-req-pconn-001
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.4
		 */
		async refresh() {
			try {
				const config = await getLlmSettings()
				this.chatProvider = config.chatProvider || null
				this.llmConfig = config
				this.anthropicConfig = config.anthropicConfig || null
				if (config.nextcloudAi) {
					this.nextcloudAi = config.nextcloudAi
				}
			} catch (e) {
				this.chatProvider = null
			}
		},

		/**
		 * Open the provider dialog on one provider's row, or empty for Add provider.
		 *
		 * @param {string} provider The row's provider id, or '' to add one.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.5
		 */
		openProvider(provider) {
			this.modalProvider = provider
			this.showModal = true
		},

		/**
		 * Handle a save from the modal: read the stored configuration again, so
		 * the card shows the saved provider's row and which one is the default.
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/changes/taskprocessing-consume-ui/tasks.md#task-2-3
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.5
		 */
		async onSaved() {
			await this.refresh()
		},

		/**
		 * Fetch the current search-backend selection for display.
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/changes/archive/2026-07-14-web-research-tool/tasks.md#task-8-admin-settings-ui-for-the-web-research-backend
		 */
		async refreshWebResearch() {
			try {
				const config = await getWebResearchSettings()
				this.searchProvider = config.searchProvider || null
			} catch (e) {
				this.searchProvider = null
			}
		},

		/**
		 * Load which retrieval tier is live; a failed read shows nothing.
		 *
		 * @spec openspec/changes/archive/2026-11-28-vector-rag/tasks.md#task-4-1
		 */
		async refreshRetrievalTier() {
			this.retrievalTier = await getRetrievalTier()
		},

		/**
		 * Handle a save from the web-research modal: reflect the new provider immediately.
		 *
		 * @param {string} provider The newly-selected search provider.
		 * @return {void}
		 *
		 * @spec openspec/changes/archive/2026-07-14-web-research-tool/tasks.md#task-8-admin-settings-ui-for-the-web-research-backend
		 */
		onWebResearchSaved(provider) {
			this.searchProvider = provider || null
		},
	},
}
</script>

<style scoped>
.hermiq-admin-settings__provider {
	display: flex;
	align-items: center;
	gap: 8px;
	margin-bottom: 12px;
}

.hermiq-admin-settings__provider-label {
	color: var(--color-text-maxcontrast);
}

.hermiq-admin-settings__task-types {
	margin-bottom: 12px;
}

.hermiq-admin-settings__task-type {
	display: flex;
	gap: 8px;
}

.hermiq-admin-settings__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin: 12px 0;
}

/* Board HmAdmin's provider rows: name over its line, Edit, then the status. */
/* @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#2-live
   Board HmAdmin draws the providers as one bordered list, each row inset 12px. */
.hermiq-admin-settings__providers {
	margin: 0 0 12px;
	padding: 0;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 8px);
	list-style: none;
}

.hermiq-admin-settings__provider-row {
	display: flex;
	align-items: center;
	gap: 12px;
	padding: 10px 12px;
	border-bottom: 1px solid var(--color-border);
}

.hermiq-admin-settings__provider-row:last-child {
	border-bottom: none;
}

.hermiq-admin-settings__provider-name {
	font-size: 15px;
	font-weight: 600;
	/* HmAdmin: the name sits on an 18px line above its detail line. */
	line-height: 18px;
}

.hermiq-admin-settings__provider-text {
	display: flex;
	flex: 1 1 auto;
	flex-direction: column;
	min-width: 0;
}

.hermiq-admin-settings__provider-detail {
	font-size: 13px;
	line-height: 1.45;
	color: var(--color-text-maxcontrast);
	overflow-wrap: anywhere;
}

.hermiq-admin-settings__provider-status {
	flex: none;
	padding: 2px 8px;
	font-size: 13px;
	font-weight: 600;
	border-radius: var(--border-radius-pill);
	background-color: var(--color-background-dark);
	white-space: nowrap;
}

.hermiq-admin-settings__provider-status--default {
	background-color: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}

/* @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#2-live */
.hermiq-admin-settings__wide {
	grid-column: 1 / -1;
	min-width: 0;
}
</style>

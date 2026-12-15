<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  AgentMemoryPanel — one agent's long-term Memory management surface
  (agent-capability-detail-surface).

  Extracted from AgentMemory.vue so the same panel renders both on the standalone
  Memory nav page and in-place on the agent detail page — one implementation, no
  duplicated markup. Given an `agentId`, it loads the agent's Memory and offers the
  char-budget bar, the needsConsolidation nudge with a manual Consolidate action, an
  add-a-fact input, and the entry list. All reads/writes go through the tenant-scoped
  MemoryController endpoints (src/api/memory.js).

  @spec openspec/specs/agent-management-ui/spec.md#requirement-agent-detail-manages-memory-in-place-mvp
-->
<template>
	<div class="agent-memory-panel">
		<NcNoteCard v-if="error" type="error" :heading="t('hermiq', 'Memory error')">
			{{ error }}
		</NcNoteCard>

		<div v-if="loading" class="agent-memory-panel__loading">
			<NcLoadingIcon :size="32" />
		</div>

		<template v-else-if="agentId">
			<!-- Char-budget bar + consolidation nudge -->
			<section class="agent-memory-panel__budget">
				<div class="agent-memory-panel__budget-head">
					<span class="agent-memory-panel__budget-label">{{
						t('hermiq', 'Memory budget')
					}}</span>
					<span class="agent-memory-panel__budget-count"
						>{{ charCount }} / {{ charBudget }}
						{{ t('hermiq', 'characters') }}</span
					>
				</div>
				<div
					class="agent-memory-panel__budget-bar"
					:class="{
						'agent-memory-panel__budget-bar--over':
							memory.needsConsolidation,
					}">
					<div
						class="agent-memory-panel__budget-fill"
						:style="{ width: budgetPct + '%' }" />
				</div>
				<div
					v-if="memory.needsConsolidation"
					class="agent-memory-panel__nudge">
					<AlertIcon :size="18" class="agent-memory-panel__nudge-icon" />
					<span>{{
						t(
							'hermiq',
							'Over budget: consolidation suggested. No entries were dropped.',
						)
					}}</span>
					<NcButton
						variant="secondary"
						:disabled="busy"
						:aria-label="t('hermiq', 'Consolidate memory')"
						@click="consolidate">
						<template v-if="busy" #icon>
							<NcLoadingIcon :size="18" />
						</template>
						{{ t('hermiq', 'Consolidate') }}
					</NcButton>
				</div>
			</section>

			<!-- Add a fact -->
			<section class="agent-memory-panel__add">
				<NcTextField
					v-model="newEntry"
					:label="t('hermiq', 'Add a fact the agent should remember')"
					:disabled="busy"
					@keydown.enter="addFact" />
				<NcButton
					variant="primary"
					:disabled="busy || !newEntry.trim()"
					:aria-label="t('hermiq', 'Add fact')"
					@click="addFact">
					{{ t('hermiq', 'Remember') }}
				</NcButton>
			</section>

			<!-- Memory entries -->
			<section class="agent-memory-panel__section">
				<h3 class="agent-memory-panel__subhead">
					{{ t('hermiq', 'Memory entries') }} ({{ activeEntries.length }})
				</h3>
				<NcCheckboxRadioSwitch
					v-if="forgottenCount > 0"
					v-model="showForgotten"
					type="switch">
					{{
						n(
							'hermiq',
							'Show %n forgotten fact',
							'Show %n forgotten facts',
							forgottenCount,
						)
					}}
				</NcCheckboxRadioSwitch>
				<NcEmptyContent
					v-if="visibleEntries.length === 0"
					:name="t('hermiq', 'No memory yet')"
					:description="
						t('hermiq', 'Facts the agent remembers will appear here.')
					">
					<template #icon>
						<BrainIcon :size="20" />
					</template>
				</NcEmptyContent>
				<ul v-else class="agent-memory-panel__entries">
					<li
						v-for="(entry, i) in visibleEntries"
						:key="entry.id || i"
						class="agent-memory-panel__entry"
						:class="{
							'agent-memory-panel__entry--forgotten':
								isForgotten(entry),
						}">
						<template v-if="editingId && editingId === entry.id">
							<NcTextField
								v-model="editText"
								class="agent-memory-panel__edit"
								:label="t('hermiq', 'Corrected fact')"
								:disabled="busy"
								@keydown.enter="saveCorrection(entry)" />
							<NcButton
								variant="primary"
								:disabled="busy || !editText.trim()"
								@click="saveCorrection(entry)">
								{{ t('hermiq', 'Save') }}
							</NcButton>
							<NcButton
								variant="tertiary"
								:disabled="busy"
								@click="cancelCorrection">
								{{ t('hermiq', 'Cancel') }}
							</NcButton>
						</template>
						<template v-else>
							<span class="agent-memory-panel__entry-text">{{
								entry.text
							}}</span>
							<span
								v-if="isForgotten(entry)"
								class="agent-memory-panel__entry-forgotten"
								:title="
									t(
										'hermiq',
										'Forgotten facts are left out of recall and kept for the history.',
									)
								">
								<EyeOffIcon :size="14" />
								{{ t('hermiq', 'Forgotten') }}
							</span>
							<span class="agent-memory-panel__entry-date">{{
								/**
								 * @spec openspec/specs/agent-management-ui/spec.md#requirement-agent-detail-manages-memory-in-place-mvp
								 */
								formatDate(entry.createdAt)
							}}</span>
							<span
								v-if="entry.id && !isForgotten(entry)"
								class="agent-memory-panel__entry-actions">
								<NcButton
									variant="tertiary"
									:disabled="busy"
									:aria-label="t('hermiq', 'Correct this fact')"
									@click="startCorrection(entry)">
									{{ t('hermiq', 'Correct') }}
								</NcButton>
								<NcButton
									variant="tertiary"
									:disabled="busy"
									:aria-label="t('hermiq', 'Forget this fact')"
									@click="forgetTarget = entry">
									{{ t('hermiq', 'Forget') }}
								</NcButton>
								<NcButton
									v-if="project"
									variant="tertiary"
									:disabled="busy"
									data-testid="memory-move-to-shared"
									@click="moveEntry(entry, '')">
									{{ t('hermiq', 'Move to shared') }}
								</NcButton>
								<NcButton
									v-else-if="projects.length > 0"
									variant="tertiary"
									:disabled="busy"
									data-testid="memory-move-to-project"
									@click="moveTarget = entry">
									{{ t('hermiq', 'Move to project…') }}
								</NcButton>
							</span>
						</template>
					</li>
				</ul>
				<ForgetMemoryDialog
					v-if="forgetTarget"
					:text="forgetTarget.text"
					:busy="busy"
					@close="forgetTarget = null"
					@confirm="confirmForget" />
				<MoveMemoryEntryDialog
					v-if="moveTarget"
					:text="moveTarget.text"
					:projects="projects"
					:busy="busy"
					@close="moveTarget = null"
					@confirm="(to) => moveEntry(moveTarget, to)" />
			</section>
		</template>
	</div>
</template>

<script>
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcEmptyContent,
	NcLoadingIcon,
	NcNoteCard,
	NcTextField,
} from '@nextcloud/vue'
import AlertIcon from 'vue-material-design-icons/AlertOutline.vue'
import BrainIcon from 'vue-material-design-icons/Brain.vue'
import EyeOffIcon from 'vue-material-design-icons/EyeOffOutline.vue'
import ForgetMemoryDialog from '../dialogs/ForgetMemoryDialog.vue'
import MoveMemoryEntryDialog from '../dialogs/MoveMemoryEntryDialog.vue'
import {
	addMemory,
	consolidateMemory,
	correctMemoryEntry,
	forgetMemoryEntry,
	getMemory,
	moveMemoryEntry,
} from '../api/memory.js'
import { BUSY_FIELDS, busyAction } from '../utils/busyAction.js'
import { errorMessage } from '../utils/errorMessage.js'

export default {
	name: 'AgentMemoryPanel',

	components: {
		AlertIcon,
		BrainIcon,
		EyeOffIcon,
		ForgetMemoryDialog,
		MoveMemoryEntryDialog,
		NcButton,
		NcCheckboxRadioSwitch,
		NcEmptyContent,
		NcLoadingIcon,
		NcNoteCard,
		NcTextField,
	},

	props: {
		/** The agent UUID whose memory this panel manages. */
		agentId: {
			type: String,
			default: '',
		},

		/**
		 * The project whose memory this panel shows (memory-project-scopes);
		 * '' for the shared memory.
		 */
		project: {
			type: String,
			default: '',
		},

		/** The agent's projects, the targets of "Move to project…". */
		projects: {
			type: Array,
			default: () => [],
		},
	},

	emits: ['moved'],

	data() {
		return {
			memory: { entries: [], charBudget: 8000, needsConsolidation: false },
			newEntry: '',
			loading: false,
			busy: false,
			error: '',
			showForgotten: false,
			editingId: '',
			editText: '',
			forgetTarget: null,
			moveTarget: null,
		}
	},

	computed: {
		/**
		 * The current memory entries.
		 *
		 * @return {Array<object>} The entry list.
		 * @spec openspec/specs/agent-management-ui/spec.md#requirement-agent-detail-manages-memory-in-place-mvp
		 */
		entries() {
			return Array.isArray(this.memory.entries) ? this.memory.entries : []
		},

		/**
		 * The entries the agent still uses.
		 *
		 * @return {Array<object>} The entries without a deletedAt.
		 * @spec openspec/specs/agent-memory/spec.md#requirement-an-owner-can-make-an-agent-forget-a-fact-req-memedit-002
		 */
		activeEntries() {
			return this.entries.filter((e) => !this.isForgotten(e))
		},

		/**
		 * How many entries were forgotten.
		 *
		 * @return {number} The count.
		 * @spec openspec/specs/agent-memory/spec.md#requirement-an-owner-can-make-an-agent-forget-a-fact-req-memedit-002
		 */
		forgottenCount() {
			return this.entries.length - this.activeEntries.length
		},

		/**
		 * The entries the list shows: forgotten ones only when asked for.
		 *
		 * @return {Array<object>} The visible entries.
		 * @spec openspec/specs/agent-memory/spec.md#requirement-an-owner-can-make-an-agent-forget-a-fact-req-memedit-002
		 */
		visibleEntries() {
			return this.showForgotten ? this.entries : this.activeEntries
		},

		/**
		 * The total character count across NON-FORGOTTEN entry texts — mirrors the
		 * backend's needsConsolidation calculation (agent-memory-tools), which
		 * excludes soft-deleted entries from the budget.
		 *
		 * @return {number} The summed length.
		 * @spec openspec/specs/agent-management-ui/spec.md#requirement-agent-detail-manages-memory-in-place-mvp
		 */
		charCount() {
			return this.entries
				.filter((e) => !this.isForgotten(e))
				.reduce((sum, e) => sum + String(e.text || '').length, 0)
		},

		/**
		 * The configured character budget.
		 *
		 * @return {number} The budget.
		 * @spec openspec/specs/agent-management-ui/spec.md#requirement-agent-detail-manages-memory-in-place-mvp
		 */
		charBudget() {
			return Number(this.memory.charBudget) || 8000
		},

		/**
		 * The budget-bar fill percentage (capped at 100).
		 *
		 * @return {number} The percentage.
		 * @spec openspec/specs/agent-management-ui/spec.md#requirement-agent-detail-manages-memory-in-place-mvp
		 */
		budgetPct() {
			if (this.charBudget <= 0) {
				return 0
			}
			return Math.min(
				100,
				Math.round((this.charCount / this.charBudget) * 100),
			)
		},
	},

	watch: {
		/**
		 * Reload the entries when the shown layer (shared or a project) changes.
		 *
		 * @spec openspec/specs/agent-memory/spec.md#requirement-an-owner-sees-and-moves-entries-between-layers-req-pmem-004
		 */
		project() {
			this.load()
		},

		agentId: {
			immediate: true,
			/**
			 * @spec openspec/specs/agent-management-ui/spec.md#requirement-agent-detail-manages-memory-in-place-mvp
			 */
			handler() {
				this.load()
			},
		},
	},

	methods: {
		/**
		 * Load the agent's memory.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/agent-management-ui/spec.md#requirement-agent-detail-manages-memory-in-place-mvp
		 */
		async load() {
			if (!this.agentId) {
				this.memory = {
					entries: [],
					charBudget: 8000,
					needsConsolidation: false,
				}
				return
			}
			this.loading = true
			this.error = ''
			try {
				const memory = await getMemory(this.agentId, ...this.layerArgs())
				this.memory = memory || {
					entries: [],
					charBudget: 8000,
					needsConsolidation: false,
				}
			} catch (e) {
				this.error = errorMessage(e, this.t('hermiq', 'Unknown error'))
			} finally {
				this.loading = false
			}
		},

		/**
		 * Append a fact to the agent's memory.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/agent-management-ui/spec.md#requirement-agent-detail-manages-memory-in-place-mvp
		 */
		async addFact() {
			const text = this.newEntry.trim()
			if (!text || !this.agentId) {
				return
			}
			await busyAction(this, BUSY_FIELDS)(
				async () => {
					this.memory = await addMemory(this.agentId, text)
					this.newEntry = ''
				},
				() => this.t('hermiq', 'Unknown error'),
			)
		},

		/**
		 * Consolidate the agent's memory (server de-duplicates when no strategy supplied).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/agent-management-ui/spec.md#requirement-agent-detail-manages-memory-in-place-mvp
		 */
		async consolidate() {
			if (!this.agentId) {
				return
			}
			await busyAction(this, BUSY_FIELDS)(
				async () => {
					this.memory = await consolidateMemory(this.agentId)
				},
				() => this.t('hermiq', 'Unknown error'),
			)
		},

		/**
		 * Open the inline correction field for one entry.
		 *
		 * @param {object} entry The entry to correct.
		 * @return {void}
		 * @spec openspec/specs/agent-memory/spec.md#requirement-an-owner-can-correct-a-remembered-fact-req-memedit-001
		 */
		startCorrection(entry) {
			this.editingId = entry.id
			this.editText = entry.text
		},

		/**
		 * Close the correction field without saving.
		 *
		 * @return {void}
		 * @spec openspec/specs/agent-memory/spec.md#requirement-an-owner-can-correct-a-remembered-fact-req-memedit-001
		 */
		cancelCorrection() {
			this.editingId = ''
			this.editText = ''
		},

		/**
		 * Save the corrected text of one entry.
		 *
		 * @param {object} entry The entry being corrected.
		 * @return {Promise<void>}
		 * @spec openspec/specs/agent-memory/spec.md#requirement-an-owner-can-correct-a-remembered-fact-req-memedit-001
		 */
		async saveCorrection(entry) {
			const text = this.editText.trim()
			if (!text || !this.agentId) {
				return
			}
			await busyAction(this, BUSY_FIELDS)(
				async () => {
					this.memory = await correctMemoryEntry(
						this.agentId,
						entry.id,
						text,
						...this.layerArgs(),
					)
					this.cancelCorrection()
				},
				() => this.t('hermiq', 'Unknown error'),
			)
		},

		/**
		 * Forget the entry the confirmation dialog was opened for.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/agent-memory/spec.md#requirement-an-owner-can-make-an-agent-forget-a-fact-req-memedit-002
		 */
		async confirmForget() {
			if (!this.forgetTarget || !this.agentId) {
				return
			}
			await busyAction(this, BUSY_FIELDS)(
				async () => {
					this.memory = await forgetMemoryEntry(
						this.agentId,
						this.forgetTarget.id,
						...this.layerArgs(),
					)
					this.forgetTarget = null
				},
				() => this.t('hermiq', 'Unknown error'),
			)
		},

		/**
		 * The trailing project argument of the memory API calls: none for the
		 * shared memory, so those calls stay exactly as they were.
		 *
		 * @return {Array<string>} `[]` or `[project]`.
		 * @spec openspec/specs/agent-memory/spec.md#requirement-an-owner-sees-and-moves-entries-between-layers-req-pmem-004
		 */
		layerArgs() {
			return this.project ? [this.project] : []
		},

		/**
		 * Move one entry to the shared memory (`to` '') or to a project. The
		 * entry leaves this layer; the panel reloads it and tells the page.
		 *
		 * @param {object} entry The entry to move.
		 * @param {string} to The target project key, or '' for the shared memory.
		 * @return {Promise<void>}
		 * @spec openspec/specs/agent-memory/spec.md#requirement-an-owner-sees-and-moves-entries-between-layers-req-pmem-004
		 */
		async moveEntry(entry, to) {
			if (!entry?.id || !this.agentId || (to || '') === this.project) {
				return
			}
			await busyAction(this, BUSY_FIELDS)(
				async () => {
					await moveMemoryEntry(
						this.agentId,
						entry.id,
						this.project,
						to || '',
					)
					this.moveTarget = null
					this.memory = await getMemory(this.agentId, ...this.layerArgs())
					this.$emit('moved', { entryId: entry.id, to: to || '' })
				},
				() => this.t('hermiq', 'Unknown error'),
			)
		},

		/**
		 * Human-friendly timestamp.
		 *
		 * @param {string} value The ISO timestamp.
		 * @return {string} The formatted date, or a dash.
		 * @spec openspec/specs/agent-management-ui/spec.md#requirement-agent-detail-manages-memory-in-place-mvp
		 */
		formatDate(value) {
			if (!value) {
				return '—'
			}
			const date = new Date(value)
			if (Number.isNaN(date.getTime())) {
				return String(value)
			}
			return date.toLocaleString()
		},

		/**
		 * Whether an entry was soft-deleted by hermiq.forgetMemory (agent-memory-tools)
		 * — entries appended before that change carry no `deletedAt` at all.
		 *
		 * @param {object} entry The memory/profile entry.
		 * @return {boolean} True when the entry has been forgotten.
		 */
		isForgotten(entry) {
			return Boolean(entry && entry.deletedAt)
		},
	},
}
</script>

<style scoped>
.agent-memory-panel__loading {
	display: flex;
	justify-content: center;
	padding: 48px 0;
}

.agent-memory-panel__budget {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 8px);
	padding: 12px 16px;
	margin-bottom: 16px;
}

.agent-memory-panel__budget-head {
	display: flex;
	justify-content: space-between;
	margin-bottom: 8px;
	font-weight: 600;
}

.agent-memory-panel__budget-count {
	color: var(--color-text-maxcontrast);
	font-weight: normal;
}

.agent-memory-panel__budget-bar {
	height: 8px;
	background: var(--color-background-dark);
	border-radius: 4px;
	overflow: hidden;
}

.agent-memory-panel__budget-fill {
	height: 100%;
	background: var(--color-primary-element);
	transition: width 0.3s ease;
}

.agent-memory-panel__budget-bar--over .agent-memory-panel__budget-fill {
	background: var(--color-error);
}

.agent-memory-panel__nudge {
	display: flex;
	align-items: center;
	gap: 8px;
	margin-top: 10px;
	color: var(--color-error);
}

.agent-memory-panel__nudge-icon {
	flex: 0 0 auto;
}

.agent-memory-panel__nudge .button-vue {
	margin-inline-start: auto;
}

.agent-memory-panel__add {
	display: flex;
	align-items: flex-end;
	gap: 8px;
	margin-bottom: 20px;
}

.agent-memory-panel__add .input-field {
	flex: 1 1 auto;
}

.agent-memory-panel__section {
	margin-bottom: 8px;
}

.agent-memory-panel__subhead {
	font-size: 16px;
	font-weight: 600;
	margin: 0 0 8px;
}

/*
 * The entry list grows with everything the agent remembers (up to the char
 * budget, which is thousands of characters), so it scrolls inside the widget
 * rather than pushing the widget past its grid cell (ADR-062).
 */
.agent-memory-panel__entries {
	list-style: none;
	margin: 0;
	padding: 0;
	max-height: 240px;
	overflow-y: auto;
}

.agent-memory-panel__entry {
	display: flex;
	align-items: baseline;
	gap: 12px;
	padding: 8px 12px;
	border-bottom: 1px solid var(--color-border);
}

.agent-memory-panel__entry-actions {
	display: flex;
	flex: 0 0 auto;
	gap: 4px;
}

.agent-memory-panel__edit {
	flex: 1 1 auto;
}

.agent-memory-panel__entry-text {
	flex: 1 1 auto;
}

.agent-memory-panel__entry--forgotten .agent-memory-panel__entry-text {
	text-decoration: line-through;
	color: var(--color-text-maxcontrast);
}

.agent-memory-panel__entry-forgotten {
	display: flex;
	align-items: center;
	gap: 4px;
	font-size: 12px;
	font-weight: 600;
	color: var(--color-text-maxcontrast);
	white-space: nowrap;
}

.agent-memory-panel__entry-date {
	color: var(--color-text-maxcontrast);
	font-size: 12px;
	white-space: nowrap;
}

/* WCAG 2.2 AA 2.3.3: honour the OS-level "reduce motion" setting. The bar still
   changes width — only the animation between widths is dropped, so no
   information is lost. */
@media (prefers-reduced-motion: reduce) {
	.agent-memory-panel__budget-fill {
		transition: none;
	}
}
</style>

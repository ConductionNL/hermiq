<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  ModelDefaultsSettings: the "Fallback and several models" card on the General
  tab (board HmAdmin, admin-settings-tabs 1.8). Where a turn goes when its
  provider fails and after how many attempts, whether several models may answer
  together, which models answer by default and which one merges.

  The values are the instance's `hermiq.llm.modelDefaults`: an organisation's
  own model policy and an agent's own ensemble take precedence. The card reads
  them from the settings AdminRoot already loaded, offers only connected
  providers with their stored model, and saves only `modelDefaults` with the
  merge-PATCH; the server checks every pair again.

  All strings via t(); server data comes from the admin-gated API.

  @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.8
-->
<template>
	<div class="model-defaults">
		<NcNoteCard
			v-if="error"
			type="error"
			:heading="t('hermiq', 'Fallback error')">
			{{ error }}
		</NcNoteCard>

		<div class="model-defaults__pair">
			<div class="model-defaults__field">
				<label class="model-defaults__label" for="hermiq-model-defaults-fallback">{{ t('hermiq', 'On failure, switch to') }}</label>
				<NcSelect
					v-model="fallback"
					:options="options"
					:reduce="(option) => option.id"
					label="label"
					multiple
					:selectable="() => fallback.length < maxFallbacks"
					inputId="hermiq-model-defaults-fallback"
					labelOutside
					:ariaLabelCombobox="t('hermiq', 'On failure, switch to')"
					:placeholder="t('hermiq', 'No fallback')"
					:disabled="busy"
					data-testid="model-defaults-fallback" />
			</div>
			<div class="model-defaults__field">
				<label class="model-defaults__label" for="hermiq-model-defaults-attempts">{{ t('hermiq', 'After this many failed attempts') }}</label>
				<NcSelect
					v-model="attempts"
					:options="attemptOptions"
					:reduce="(option) => option.id"
					label="label"
					:clearable="false"
					inputId="hermiq-model-defaults-attempts"
					labelOutside
					:ariaLabelCombobox="t('hermiq', 'After this many failed attempts')"
					:disabled="busy"
					data-testid="model-defaults-attempts" />
			</div>
		</div>
		<p class="model-defaults__hint">
			{{ t('hermiq', 'Used for organisations whose model policy names no fallback of its own.') }}
		</p>

		<NcCheckboxRadioSwitch
			v-model="ensembleAllowed"
			type="switch"
			:disabled="busy"
			data-testid="model-defaults-ensemble">
			{{ t('hermiq', 'Let several models answer at once') }}
		</NcCheckboxRadioSwitch>
		<p class="model-defaults__hint">
			{{ t('hermiq', 'For agents that switch it on themselves. Costs more tokens.') }}
		</p>

		<div class="model-defaults__pair">
			<div class="model-defaults__field">
				<label class="model-defaults__label" for="hermiq-model-defaults-references">{{ t('hermiq', 'Models') }}</label>
				<NcSelect
					v-model="references"
					:options="options"
					:reduce="(option) => option.id"
					label="label"
					multiple
					:selectable="() => references.length < maxReferences"
					inputId="hermiq-model-defaults-references"
					labelOutside
					:ariaLabelCombobox="t('hermiq', 'Models')"
					:placeholder="t('hermiq', 'The agent picks its own')"
					:disabled="busy || !ensembleAllowed"
					data-testid="model-defaults-references" />
			</div>
			<div class="model-defaults__field">
				<label class="model-defaults__label" for="hermiq-model-defaults-merge">{{ t('hermiq', 'Merge the answers with') }}</label>
				<NcSelect
					v-model="merge"
					:options="mergeOptions"
					:reduce="(option) => option.id"
					label="label"
					:clearable="false"
					inputId="hermiq-model-defaults-merge"
					labelOutside
					:ariaLabelCombobox="t('hermiq', 'Merge the answers with')"
					:disabled="busy || !ensembleAllowed"
					data-testid="model-defaults-merge" />
			</div>
		</div>

		<!-- Board HmAdmin puts the card's save button at its bottom right. -->
		<div class="model-defaults__actions" data-testid="model-defaults-actions">
			<NcButton
				variant="primary"
				:disabled="busy || !changed"
				data-testid="model-defaults-save"
				@click="save">
				{{ t('hermiq', 'Save fallback') }}
			</NcButton>
		</div>
	</div>
</template>

<script>
import { NcButton, NcCheckboxRadioSwitch, NcNoteCard, NcSelect } from '@nextcloud/vue'
import { patchLlmSettings } from '../../api/llm.js'
import {
	ATTEMPTS,
	MAX_FALLBACKS,
	MAX_REFERENCES,
	modelDefaultsPayload,
	modelDefaultsValues,
	modelOptions,
} from './modelDefaults.js'

export default {
	name: 'ModelDefaultsSettings',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcNoteCard,
		NcSelect,
	},

	props: {
		/** The stored LLM configuration, from the settings the page already read. */
		llmConfig: {
			type: Object,
			default: null,
		},
	},

	emits: ['saved'],

	data() {
		const values = modelDefaultsValues(this.llmConfig)
		return {
			...values,
			stored: values,
			maxFallbacks: MAX_FALLBACKS,
			maxReferences: MAX_REFERENCES,
			busy: false,
			error: '',
		}
	},

	computed: {
		/**
		 * The provider and model pairs on offer.
		 *
		 * @return {Array<{id: string, label: string}>} The options.
		 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.8
		 */
		options() {
			return modelOptions(this.llmConfig, this.t)
		},

		/**
		 * The merging choices: the agent's own model, or one of the pairs.
		 *
		 * @return {Array<{id: string, label: string}>} The options.
		 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.8
		 */
		mergeOptions() {
			return [{ id: '', label: this.t('hermiq', 'The agent\'s own model') }, ...this.options]
		},

		/**
		 * The attempt counts.
		 *
		 * @return {Array<{id: number, label: string}>} The options.
		 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.8
		 */
		attemptOptions() {
			return ATTEMPTS.map((count) => ({ id: count, label: String(count) }))
		},

		/**
		 * Whether the card differs from what is stored.
		 *
		 * @return {boolean} True when there is something to save.
		 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.8
		 */
		changed() {
			return JSON.stringify(this.current()) !== JSON.stringify(this.stored)
		},
	},

	watch: {
		/**
		 * Show the stored values once the page's settings read arrives.
		 *
		 * @param {object|null} config The stored configuration.
		 * @return {void}
		 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.8
		 */
		llmConfig(config) {
			this.apply(modelDefaultsValues(config))
		},
	},

	methods: {
		/**
		 * The card's values.
		 *
		 * @return {{fallback: Array<string>, attempts: number, ensembleAllowed: boolean, references: Array<string>, merge: string}} The values.
		 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.8
		 */
		current() {
			return {
				fallback: this.fallback,
				attempts: this.attempts,
				ensembleAllowed: this.ensembleAllowed,
				references: this.references,
				merge: this.merge,
			}
		},

		/**
		 * Show and remember stored values.
		 *
		 * @param {object} values The values.
		 * @return {void}
		 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.8
		 */
		apply(values) {
			this.fallback = values.fallback
			this.attempts = values.attempts
			this.ensembleAllowed = values.ensembleAllowed
			this.references = values.references
			this.merge = values.merge
			this.stored = values
		},

		/**
		 * Save the block; only `modelDefaults` travels, the merge keeps the rest
		 * of the provider configuration. The server's message shows on failure.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.8
		 * @spec openspec/changes/admin-settings-tabs/specs/tenant-model-policy/spec.md#requirement-the-instance-names-a-default-fallback-chain-req-mfail-006
		 */
		async save() {
			this.busy = true
			this.error = ''
			try {
				const result = await patchLlmSettings({ modelDefaults: modelDefaultsPayload(this.current()) })
				const values = modelDefaultsValues(result?.config)
				this.apply(values)
				this.$emit('saved', values)
			} catch (e) {
				this.error = e?.response?.data?.error || this.t('hermiq', 'The fallback settings could not be saved.')
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
/* @spec openspec/changes/admin-settings-tabs/tasks.md#2-live
   Board HmAdmin draws each pair as two equal columns across the card. */
.model-defaults__pair {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
	align-items: end;
	gap: 12px;
	margin: 8px 0;
}

.model-defaults__pair > * {
	min-width: 0;
	width: 100%;
}

.model-defaults__field {
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.model-defaults__label {
	font-weight: 600;
}

.model-defaults__hint {
	margin: 4px 0 12px;
	font-size: 13px;
	color: var(--color-text-maxcontrast);
}

/* @spec openspec/changes/admin-settings-tabs/tasks.md#2-live
   Board HmAdmin draws the save button at the card's bottom right. */
.model-defaults__actions {
	display: flex;
	justify-content: flex-end;
	margin-top: 12px;
}
</style>

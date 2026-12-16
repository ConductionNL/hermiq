<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  ModelDefaultsSettings: the "Fallback and multiple models" card on the General
  tab (board HmAdmin, admin-settings-tabs 1.8). Where a turn goes when its
  provider fails and after how many attempts, whether several models may answer
  together, which models answer by default and which one merges.

  The values are the instance's `hermiq.llm.modelDefaults`: an organisation's
  own model policy and an agent's own ensemble take precedence. The card reads
  them from the settings AdminRoot already loaded, offers only connected
  providers with their stored model, and saves only `modelDefaults` with the
  merge-PATCH; the server checks every pair again.

  All strings via t(); server data comes from the admin-gated API.

  @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.8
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
				<label
					class="model-defaults__label"
					for="hermiq-model-defaults-fallback"
					>{{ t('hermiq', 'On an outage, switch to') }}</label
				>
				<NcSelect
					v-model="fallback"
					:options="options"
					:reduce="(option) => option.id"
					label="label"
					multiple
					:selectable="() => fallback.length < maxFallbacks"
					inputId="hermiq-model-defaults-fallback"
					labelOutside
					:ariaLabelCombobox="t('hermiq', 'On an outage, switch to')"
					:placeholder="t('hermiq', 'No fallback')"
					:disabled="busy"
					data-testid="model-defaults-fallback" />
			</div>
			<div class="model-defaults__field">
				<label
					class="model-defaults__label"
					for="hermiq-model-defaults-attempts"
					>{{ t('hermiq', 'After this many failed attempts') }}</label
				>
				<NcTextField
					id="hermiq-model-defaults-attempts"
					:modelValue="String(attempts)"
					type="number"
					:min="1"
					:max="maxAttempts"
					inputmode="numeric"
					labelOutside
					:disabled="busy"
					data-testid="model-defaults-attempts"
					@update:modelValue="setAttempts" />
			</div>
		</div>
		<p class="model-defaults__hint">
			{{
				t(
					'hermiq',
					'Used for organisations whose model policy names no fallback of its own.',
				)
			}}
		</p>

		<NcCheckboxRadioSwitch
			v-model="ensembleAllowed"
			type="switch"
			:disabled="busy"
			data-testid="model-defaults-ensemble">
			<!-- Board HmAdmin draws the hint under the switch's own label. -->
			<span class="model-defaults__switch-text">
				<span class="model-defaults__switch-label">{{
					t('hermiq', 'Let several models answer at once')
				}}</span>
				<span
					class="model-defaults__switch-hint"
					data-testid="model-defaults-ensemble-hint"
					>{{
						t(
							'hermiq',
							'For agents that switch it on themselves. Costs more tokens.',
						)
					}}</span
				>
			</span>
		</NcCheckboxRadioSwitch>

		<div class="model-defaults__pair">
			<div class="model-defaults__field">
				<label
					class="model-defaults__label"
					for="hermiq-model-defaults-references"
					>{{ t('hermiq', 'Models') }}</label
				>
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
				<label
					class="model-defaults__label"
					for="hermiq-model-defaults-merge"
					>{{ t('hermiq', 'Merge answers with') }}</label
				>
				<NcSelect
					v-model="merge"
					:options="mergeOptions"
					:reduce="(option) => option.id"
					label="label"
					:clearable="false"
					inputId="hermiq-model-defaults-merge"
					labelOutside
					:ariaLabelCombobox="t('hermiq', 'Merge answers with')"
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
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcNoteCard,
	NcSelect,
	NcTextField,
} from '@nextcloud/vue'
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
		NcTextField,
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
			maxAttempts: Math.max(...ATTEMPTS),
			busy: false,
			error: '',
		}
	},

	computed: {
		/**
		 * The provider and model pairs on offer.
		 *
		 * @return {Array<{id: string, label: string}>} The options.
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.8
		 */
		options() {
			return modelOptions(this.llmConfig, this.t)
		},

		/**
		 * The merging choices: the agent's own model, or one of the pairs.
		 *
		 * @return {Array<{id: string, label: string}>} The options.
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.8
		 */
		mergeOptions() {
			return [
				{ id: '', label: this.t('hermiq', "The agent's own model") },
				...this.options,
			]
		},

		/**
		 * Whether the card differs from what is stored.
		 *
		 * @return {boolean} True when there is something to save.
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.8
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
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.8
		 */
		llmConfig(config) {
			this.apply(modelDefaultsValues(config))
		},
	},

	methods: {
		/**
		 * Take a typed attempt count; anything outside 1 to the maximum is
		 * clamped, so the card never holds a count the server refuses.
		 *
		 * @param {string|number} value The typed value.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.8
		 */
		setAttempts(value) {
			const count = Number.parseInt(value, 10)
			if (Number.isNaN(count)) {
				return
			}
			this.attempts = Math.min(this.maxAttempts, Math.max(1, count))
		},

		/**
		 * The card's values.
		 *
		 * @return {{fallback: Array<string>, attempts: number, ensembleAllowed: boolean, references: Array<string>, merge: string}} The values.
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.8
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
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.8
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
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.8
		 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-the-instance-names-a-default-fallback-chain-req-mfail-006
		 */
		async save() {
			this.busy = true
			this.error = ''
			try {
				const result = await patchLlmSettings({
					modelDefaults: modelDefaultsPayload(this.current()),
				})
				const values = modelDefaultsValues(result?.config)
				this.apply(values)
				this.$emit('saved', values)
			} catch (e) {
				this.error =
					e?.response?.data?.error
					|| this.t('hermiq', 'The fallback settings could not be saved.')
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
/* @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#2-live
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

/* @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#2-live
   Board HmAdmin: the switch's label 15/500 with its hint 13 under it, 2 px apart. */
.model-defaults__switch-text {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.model-defaults__switch-label {
	font-size: 15px;
	font-weight: 500;
}

.model-defaults__switch-hint {
	font-size: 13px;
	line-height: 1.45;
	color: var(--color-text-maxcontrast);
}

.model-defaults__hint {
	margin: 4px 0 12px;
	font-size: 13px;
	color: var(--color-text-maxcontrast);
}

/* @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#2-live
   Board HmAdmin draws the save button at the card's bottom right. */
.model-defaults__actions {
	display: flex;
	justify-content: flex-end;
	margin-top: 12px;
}
</style>

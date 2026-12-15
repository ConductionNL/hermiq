<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  PromptCacheSettings: the Cache card on the General tab (board HmAdmin,
  admin-settings-tabs). Whether hermiq marks the stable start of a request for
  the provider's prompt cache, and how long the provider keeps it.

  The values are the instance's own `anthropicConfig.promptCaching` and
  `promptCacheTtl` (models-prompt-and-answer-cache); the card reads them from
  the settings AdminRoot already loaded, so General makes no extra request, and
  saves them with the same merge-PATCH the provider window uses. The answer
  cache for identical questions is an agent setting, so the card points there.

  All strings via t(); server data comes from the admin-gated API.

  @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.4
-->
<template>
	<div class="prompt-cache">
		<NcNoteCard v-if="error" type="error" :heading="t('hermiq', 'Cache error')">
			{{ error }}
		</NcNoteCard>

		<NcCheckboxRadioSwitch
			v-model="promptCaching"
			type="switch"
			:disabled="busy"
			data-testid="prompt-cache-switch">
			<!-- Board HmAdmin draws the hint under the switch's own label. -->
			<span class="prompt-cache__switch-text">
				<span class="prompt-cache__switch-label">{{
					t('hermiq', 'Cache prompt parts at the provider automatically')
				}}</span>
				<span
					class="prompt-cache__switch-hint"
					data-testid="prompt-cache-switch-hint"
					>{{
						t('hermiq', 'At providers that support it: Anthropic.')
					}}</span
				>
			</span>
		</NcCheckboxRadioSwitch>

		<div class="prompt-cache__row">
			<NcSelect
				v-model="ttl"
				:options="ttlOptions"
				:reduce="(option) => option.id"
				label="label"
				:clearable="false"
				:inputLabel="t('hermiq', 'Keep at the provider')"
				:disabled="busy || !promptCaching"
				data-testid="prompt-cache-ttl" />
		</div>

		<p class="prompt-cache__hint">
			{{
				t(
					'hermiq',
					"The answer cache for identical questions is switched on per agent, in the agent's settings, and only for agents without personal data in their context.",
				)
			}}
		</p>

		<!-- Board HmAdmin puts the card's save button at its bottom right. -->
		<div class="prompt-cache__actions" data-testid="prompt-cache-actions">
			<NcButton
				variant="primary"
				:disabled="busy || !changed"
				data-testid="prompt-cache-save"
				@click="save">
				{{ t('hermiq', 'Save cache') }}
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
} from '@nextcloud/vue'
import { patchLlmSettings } from '../../api/llm.js'

/** The retention windows the provider offers; the server accepts exactly these. */
export const PROMPT_CACHE_TTLS = ['5m', '1h']

/**
 * The stored values as the card shows them: caching is on unless it is exactly
 * false, and an unknown retention reads as the default five minutes.
 *
 * @param {object|null|undefined} anthropicConfig The stored `anthropicConfig`.
 * @return {{promptCaching: boolean, ttl: string}} The values.
 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.4
 */
export function promptCacheValues(anthropicConfig) {
	const config = anthropicConfig || {}
	const ttl = PROMPT_CACHE_TTLS.includes(config.promptCacheTtl)
		? config.promptCacheTtl
		: '5m'
	return { promptCaching: config.promptCaching !== false, ttl }
}

export default {
	name: 'PromptCacheSettings',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcNoteCard,
		NcSelect,
	},

	props: {
		/** The stored `anthropicConfig`, from the settings the page already read. */
		anthropicConfig: {
			type: Object,
			default: null,
		},
	},

	emits: ['saved'],

	data() {
		const values = promptCacheValues(this.anthropicConfig)
		return {
			promptCaching: values.promptCaching,
			ttl: values.ttl,
			stored: values,
			busy: false,
			error: '',
		}
	},

	computed: {
		/**
		 * The retention choices.
		 *
		 * @return {Array<{id: string, label: string}>} The options.
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.4
		 */
		ttlOptions() {
			return [
				{ id: '5m', label: this.t('hermiq', '5 minutes') },
				{ id: '1h', label: this.t('hermiq', '1 hour') },
			]
		},

		/**
		 * Whether the card differs from what is stored.
		 *
		 * @return {boolean} True when there is something to save.
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.4
		 */
		changed() {
			return (
				this.promptCaching !== this.stored.promptCaching
				|| this.ttl !== this.stored.ttl
			)
		},
	},

	watch: {
		/**
		 * Show the stored values once the page's settings read arrives.
		 *
		 * @param {object|null} config The stored `anthropicConfig`.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.4
		 */
		anthropicConfig(config) {
			this.apply(promptCacheValues(config))
		},
	},

	methods: {
		/**
		 * Show and remember stored values.
		 *
		 * @param {{promptCaching: boolean, ttl: string}} values The values.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.4
		 */
		apply(values) {
			this.promptCaching = values.promptCaching
			this.ttl = values.ttl
			this.stored = values
		},

		/**
		 * Save both values; only these two fields travel, the merge keeps the rest
		 * of the provider configuration. The server's message shows on failure.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.4
		 * @spec openspec/changes/models-prompt-and-answer-cache/specs/provider-prompt-caching/spec.md
		 */
		async save() {
			this.busy = true
			this.error = ''
			try {
				const result = await patchLlmSettings({
					anthropicConfig: {
						promptCaching: this.promptCaching,
						promptCacheTtl: this.ttl,
					},
				})
				const values = promptCacheValues(result?.config?.anthropicConfig)
				this.apply(values)
				this.$emit('saved', values)
			} catch (e) {
				this.error =
					e?.response?.data?.error
					|| this.t('hermiq', 'The cache settings could not be saved.')
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
/* @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#2-live
   Board HmAdmin draws the Keep at the provider select 560 px wide. */
.prompt-cache__row {
	max-width: 560px;
	margin: 8px 0;
}

.prompt-cache__row :deep(.v-select.select) {
	width: 100%;
	max-width: none;
}

.prompt-cache__switch-text {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.prompt-cache__switch-label {
	font-size: 15px;
	font-weight: 500;
}

.prompt-cache__switch-hint {
	font-size: 13px;
	line-height: 1.45;
	color: var(--color-text-maxcontrast);
}

.prompt-cache__hint {
	margin: 4px 0 12px;
	font-size: 13px;
	color: var(--color-text-maxcontrast);
}

/* @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#2-live
   Board HmAdmin draws the save button at the card's bottom right. */
.prompt-cache__actions {
	display: flex;
	justify-content: flex-end;
	margin-top: 12px;
}
</style>

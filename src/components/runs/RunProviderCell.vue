<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2027 Conduction B.V. -->
<!--
  The Runs index page's AI provider cell: the provider that answered with its declared
  data use, every attempt when a fallback was taken, and who received the prompt when
  more than one provider did. Mounted as the `column-providerDisclosure` slot.

  @spec openspec/changes/declarative-pages-mixed-2-runs/specs/manifest-driven-pages/spec.md
  @spec openspec/specs/tenant-model-policy/spec.md#requirement-every-attempt-is-on-the-run-record-req-mfail-005
-->
<template>
	<div class="hermiq-run-provider">
		<template v-if="row.providerDisclosure && row.providerDisclosure.provider">
			{{ row.providerDisclosure.provider }}
			<span
				class="hermiq-run-provider__meta"
				:title="row.providerDisclosure.termsReference">
				{{ dataUseLabel(row.providerDisclosure.dataUse) }}
			</span>
		</template>
		<span v-else>—</span>
		<ol
			v-if="row.providerAttempts && row.providerAttempts.length > 1"
			class="hermiq-run-provider__attempts">
			<li v-for="(attempt, index) in row.providerAttempts" :key="index">
				{{ attempt.provider }} {{ attempt.model }}: {{ attemptLabel(attempt) }}
			</li>
		</ol>
		<span
			v-if="row.receivedBy && row.receivedBy.length > 1"
			class="hermiq-run-provider__meta">
			{{ t('hermiq', 'Received the prompt: {providers}', { providers: receivedByList(row.receivedBy) }) }}
		</span>
	</div>
</template>

<script>
import { attemptOutcome, receivedByList } from '../../utils/providerAttempts.js'

const ATTEMPT_LABELS = {
	answered: () => t('hermiq', 'answered'),
	rate_limit: () => t('hermiq', 'rate limited'),
	server: () => t('hermiq', 'server error'),
	timeout: () => t('hermiq', 'timed out'),
	connection: () => t('hermiq', 'could not be reached'),
	cooling: () => t('hermiq', 'cooling down, skipped'),
}

const DATA_USE_LABELS = {
	'zero-retention': () => t('hermiq', 'Keeps nothing it is sent'),
	'no-training': () => t('hermiq', 'Never trains on your data'),
	'may-train': () => t('hermiq', 'May train on your data'),
}

export default {
	name: 'RunProviderCell',
	// The slot also passes `value`; the row carries everything this cell shows.
	inheritAttrs: false,
	props: {
		/** The run row. */
		row: { type: Object, required: true },
	},

	methods: {
		receivedByList,

		/**
		 * One attempt's outcome in words: "rate limited", "answered", "skipped: residency".
		 *
		 * @param {object} attempt The recorded attempt.
		 * @return {string} The label.
		 */
		attemptLabel(attempt) {
			const outcome = attemptOutcome(attempt)
			if (outcome === 'skipped') {
				return t('hermiq', 'skipped: {step}', { step: attempt.reason || '' })
			}
			return (ATTEMPT_LABELS[outcome] ?? (() => t('hermiq', 'failed')))()
		},

		/**
		 * What the provider declares it does with the data it is sent.
		 *
		 * @param {string} dataUse The declared data use.
		 * @return {string} The label.
		 */
		dataUseLabel(dataUse) {
			return (DATA_USE_LABELS[dataUse] ?? (() => t('hermiq', 'Not declared')))()
		},
	},
}
</script>

<style scoped>
.hermiq-run-provider__meta {
	display: block;
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

.hermiq-run-provider__attempts {
	margin: 4px 0 0 16px;
	font-size: 0.9em;
}
</style>

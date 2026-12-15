<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  ToolInvocationTable — the per-agent EU AI Act art.12/14 oversight view
  (agent-tool-governance-and-disclosure).

  Lists the agent's recorded MCP tool invocations (newest first) read from OpenRegister's
  hash-chained AuditTrail: when, which tool, who acted, the arguments DIGEST (the audit
  entry never stores raw argument values — showing the SHA-256 digest is honest; inventing
  decoded values would not be), the structured result summary, and which objects were
  touched. Carries the retention note and a CSV/JSON export.

  Two honesty guarantees the spec is explicit about:
  - An agent with NO recorded invocations renders an empty state — never a fabricated row.
  - When OpenRegister has not yet written the richer per-invocation MCP audit shape, the
    endpoint degrades to the coarser run-audit entries and sets available/source; this view
    then shows a REDUCED-DETAIL indicator rather than implying the detail is simply absent.

  @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-7
  @spec openspec/specs/agent-tool-governance/spec.md#requirement-per-agent-tool-invocation-oversight-surface-ai-act-art1214
-->
<template>
	<section class="tool-oversight">
		<h3 class="tool-oversight__title">
			{{ t('hermiq', 'Tool activity (oversight)') }}
		</h3>

		<NcNoteCard
			v-if="error"
			type="error"
			:heading="t('hermiq', 'Could not load tool activity')">
			{{ error }}
		</NcNoteCard>

		<div v-if="loading" class="tool-oversight__loading">
			<NcLoadingIcon :size="32" />
		</div>

		<template v-else-if="data">
			<NcNoteCard v-if="!data.available" type="warning">
				{{
					t(
						'hermiq',
						'Reduced detail: OpenRegister has not recorded per-invocation MCP audit entries on this instance yet, so this view falls back to the coarser run audit log. Tool ids, argument digests and touched objects are not available for these rows.',
					)
				}}
			</NcNoteCard>

			<div class="tool-oversight__meta">
				<p class="tool-oversight__retention">
					{{ retentionLabel }}
				</p>
				<div class="tool-oversight__exports">
					<NcButton
						variant="tertiary"
						:disabled="!data.rows.length"
						@click="exportAs('csv')">
						<template #icon>
							<Download :size="20" />
						</template>
						{{ t('hermiq', 'Export CSV') }}
					</NcButton>
					<NcButton
						variant="tertiary"
						:disabled="!data.rows.length"
						@click="exportAs('json')">
						<template #icon>
							<Download :size="20" />
						</template>
						{{ t('hermiq', 'Export JSON') }}
					</NcButton>
				</div>
			</div>

			<NcEmptyContent
				v-if="!data.rows.length"
				:name="t('hermiq', 'No invocations recorded yet')"
				:description="
					t(
						'hermiq',
						'This agent has not invoked any tool yet. Rows appear here once it does.',
					)
				">
				<template #icon>
					<History :size="20" />
				</template>
			</NcEmptyContent>

			<!--
				An audit trail grows without bound, so its height cannot be a
				function of any gridHeight: a busy agent's rows pushed this widget
				past its cell and over the widgets below it. Bounded scroll region,
				sticky header, all rows still present.
			-->
			<div v-else class="tool-oversight__table-wrap">
				<table class="tool-oversight__table">
					<thead>
						<tr>
							<th scope="col">
								{{ t('hermiq', 'When') }}
							</th>
							<th scope="col">
								{{ t('hermiq', 'Tool') }}
							</th>
							<th scope="col">
								{{ t('hermiq', 'Acting identity') }}
							</th>
							<th scope="col">
								{{ t('hermiq', 'Arguments (digest)') }}
							</th>
							<th scope="col">
								{{ t('hermiq', 'Result') }}
							</th>
							<th scope="col">
								{{ t('hermiq', 'Data touched') }}
							</th>
							<th scope="col">
								{{ t('hermiq', 'Oversight') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr
							v-for="(row, index) in data.rows"
							:key="`${row.at}-${index}`">
							<td>{{ formatDate(row.at) }}</td>
							<td>
								<span v-if="row.toolId" class="tool-oversight__id">{{
									row.toolId
								}}</span>
								<span v-else class="tool-oversight__unavailable">{{
									t('hermiq', 'not recorded')
								}}</span>
							</td>
							<td>{{ row.actingUser || '—' }}</td>
							<td>
								<code
									v-if="row.paramsDigest"
									class="tool-oversight__digest"
									>{{ shortDigest(row.paramsDigest) }}</code
								>
								<span v-else class="tool-oversight__unavailable">{{
									t('hermiq', 'not recorded')
								}}</span>
							</td>
							<td>
								<span :class="resultClass(row)">{{
									/**
									 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-7
									 */
									resultLabel(row)
								}}</span>
							</td>
							<td>
								<span
									v-if="row.dataTouched && row.dataTouched.length"
									>{{ row.dataTouched.join(', ') }}</span
								>
								<span v-else>—</span>
							</td>
							<td>
								<template v-if="row.mark">
									<span
										class="tool-oversight__badge tool-oversight__badge--misuse"
										>{{ t('hermiq', 'Misuse') }}</span
									>
									<span class="tool-oversight__mark-by">{{
										markedByLabel(row.mark)
									}}</span>
								</template>
								<NcButton
									v-else-if="row.callId"
									variant="tertiary"
									class="tool-oversight__mark"
									@click="openMark(row)">
									{{ t('hermiq', 'Mark') }}
								</NcButton>
								<span v-else>—</span>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
		</template>

		<ToolCallMarkModal
			:show="markRow !== null"
			:agentId="agentId"
			:row="markRow"
			@marked="applyMark"
			@close="markRow = null" />
	</section>
</template>

<script>
import { NcButton, NcEmptyContent, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import Download from 'vue-material-design-icons/Download.vue'
import History from 'vue-material-design-icons/History.vue'
import ToolCallMarkModal from '../modals/ToolCallMarkModal.vue'
import {
	getToolInvocations,
	toolInvocationsExportUrl,
} from '../api/toolOversight.js'

/**
 * The result labels in order of precedence: the first rule whose test holds names the result.
 *
 * @type {Array<[function(object): boolean, function(object, function(string, string, object=): string, function(string, string, string, number, object=): string): string]>}
 */
const RESULT_LABELS = [
	[(summary) => Boolean(summary.isError), (summary, t) => t('hermiq', 'Error')],
	[(summary) => Boolean(summary.status), (summary) => String(summary.status)],
	[
		(summary) => typeof summary.count === 'number',
		(summary, t, n) =>
			n('hermiq', '{count} result', '{count} results', summary.count, {
				count: summary.count,
			}),
	],
	[
		(summary) => Boolean(summary.id),
		(summary, t) => t('hermiq', 'Object {id}', { id: summary.id }),
	],
]

export default {
	name: 'ToolInvocationTable',

	components: {
		Download,
		History,
		NcButton,
		NcEmptyContent,
		NcLoadingIcon,
		NcNoteCard,
		ToolCallMarkModal,
	},

	props: {
		/** The agent UUID whose invocations are shown. */
		agentId: {
			type: String,
			required: true,
		},
	},

	data() {
		return {
			data: null,
			loading: true,
			error: '',
			/** The row the Mark modal is open for, or null. */
			markRow: null,
		}
	},

	computed: {
		/**
		 * The retention note, straight from the endpoint (never invented client-side —
		 * retention is inherited from OpenRegister's AuditTrail policy).
		 *
		 * `escape: false` because this string is rendered through Vue's `{{ }}` text
		 * interpolation, which already escapes. Without it the value is escaped TWICE
		 * and the user reads the raw entity — the endpoint's "OpenRegister's AuditTrail
		 * policy" rendered literally as "OpenRegister&#39;s AuditTrail policy".
		 *
		 * @return {string} The retention label.
		 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-7
		 */
		retentionLabel() {
			return this.t(
				'hermiq',
				'Retention: {retention}',
				{ retention: this.data.retention },
				undefined,
				{ escape: false },
			)
		},
	},

	watch: {
		agentId: {
			/**
			 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-7
			 */
			handler() {
				this.load()
			},

			immediate: true,
		},
	},

	methods: {
		/**
		 * Load this agent's oversight rows.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-7
		 */
		async load() {
			this.loading = true
			this.error = ''
			try {
				this.data = await getToolInvocations(this.agentId)
			} catch (error) {
				this.error =
					(error.response
						&& error.response.data
						&& error.response.data.error)
					|| error.message
			} finally {
				this.loading = false
			}
		},

		/**
		 * Download the rows in the given format via the export endpoint.
		 *
		 * @param {string} format Either 'csv' or 'json'.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-7
		 */
		exportAs(format) {
			window.location.href = toolInvocationsExportUrl(this.agentId, format)
		},

		/**
		 * Format an ISO 8601 timestamp for display.
		 *
		 * @param {string} value The ISO timestamp.
		 * @return {string} The formatted date, or an em dash.
		 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-7
		 */
		formatDate(value) {
			if (!value) {
				return '—'
			}
			return new Date(value).toLocaleString()
		},

		/**
		 * Shorten a SHA-256 hex digest for display (the full value is in the export).
		 *
		 * @param {string} digest The full digest.
		 * @return {string} The shortened digest.
		 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-7
		 */
		shortDigest(digest) {
			return digest.length > 12 ? `${digest.slice(0, 12)}…` : digest
		},

		/**
		 * A row's result label (never colour-only — the text carries the meaning).
		 *
		 * @param {object} row The oversight row.
		 * @return {string} The result label.
		 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-7
		 */
		resultLabel(row) {
			const summary = row.resultSummary
			if (!summary) {
				return '—'
			}
			const rule = RESULT_LABELS.find(([applies]) => applies(summary))
			return rule ? rule[1](summary, this.t, this.n) : this.t('hermiq', 'OK')
		},

		/**
		 * Who marked a call and when, beside its "Misuse" label.
		 *
		 * @param {object} mark The row's mark: { markedBy, markedAt }.
		 * @return {string} The label.
		 * @spec openspec/changes/verify-row-scenarios/specs/agent-tool-governance/spec.md#scenario-an-operator-marks-a-tool-call-as-misuse
		 */
		markedByLabel(mark) {
			return this.t('hermiq', 'by {operator} on {date}', {
				operator: mark.markedBy || '—',
				date: this.formatDate(mark.markedAt),
			})
		},

		/**
		 * Open the Mark modal for one row.
		 *
		 * @param {object} row The oversight row.
		 * @return {void}
		 * @spec openspec/changes/verify-row-scenarios/specs/agent-tool-governance/spec.md#scenario-an-operator-marks-a-tool-call-as-misuse
		 */
		openMark(row) {
			this.markRow = row
		},

		/**
		 * Show a recorded mark on its row, without reloading the activity.
		 *
		 * @param {object} mark The mark the server recorded: { callId, label, reason, markedBy, markedAt }.
		 * @return {void}
		 * @spec openspec/changes/verify-row-scenarios/specs/agent-tool-governance/spec.md#scenario-an-operator-marks-a-tool-call-as-misuse
		 */
		applyMark(mark) {
			const row =
				this.data
				&& this.data.rows.find(
					(candidate) => candidate.callId === mark.callId,
				)
			if (row) {
				row.mark = mark
			}
		},

		/**
		 * The result cell's class.
		 *
		 * @param {object} row The oversight row.
		 * @return {string} The class.
		 * @spec openspec/changes/archive/2026-07-13-agent-tool-governance-and-disclosure/tasks.md#task-7
		 */
		resultClass(row) {
			const isError = !!(row.resultSummary && row.resultSummary.isError)
			return isError
				? 'tool-oversight__badge tool-oversight__badge--error'
				: 'tool-oversight__badge tool-oversight__badge--ok'
		},
	},
}
</script>

<style scoped>
.tool-oversight {
	margin-block: 24px;
}

.tool-oversight__title {
	margin-block-end: 8px;
}

.tool-oversight__meta {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 8px;
	margin-block-end: 12px;
}

.tool-oversight__retention {
	color: var(--color-text-maxcontrast);
	margin: 0;
}

.tool-oversight__exports {
	display: flex;
	gap: 8px;
}

.tool-oversight__loading {
	display: flex;
	justify-content: center;
	padding: 24px;
}

/* The audit trail is unbounded — it scrolls inside the widget (ADR-062). */
.tool-oversight__table-wrap {
	max-height: 260px;
	overflow-y: auto;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 8px);
}

.tool-oversight__table {
	width: 100%;
	border-collapse: collapse;
}

.tool-oversight__table th,
.tool-oversight__table td {
	text-align: start;
	padding: 8px;
	border-block-end: 1px solid var(--color-border);
	vertical-align: top;
}

/* Sticky header — the column meaning must survive scrolling the rows. */
.tool-oversight__table thead th {
	position: sticky;
	inset-block-start: 0;
	z-index: 1;
	background-color: var(--color-main-background);
}

.tool-oversight__id,
.tool-oversight__digest {
	font-family: monospace;
}

.tool-oversight__unavailable {
	color: var(--color-text-maxcontrast);
	font-style: italic;
}

.tool-oversight__badge {
	display: inline-block;
	padding: 2px 8px;
	border-radius: var(--border-radius-pill);
	font-size: 0.85em;
	white-space: nowrap;
}

.tool-oversight__badge--ok {
	background-color: var(--color-background-dark);
	color: var(--color-main-text);
}

.tool-oversight__badge--misuse {
	background-color: var(--color-warning);
	color: var(--color-warning-text, var(--color-main-text));
}

.tool-oversight__mark-by {
	display: block;
	margin-block-start: 4px;
	color: var(--color-text-maxcontrast);
	font-size: 0.85em;
}

.tool-oversight__badge--error {
	background-color: var(--color-error);
	color: var(--color-primary-text);
}
</style>

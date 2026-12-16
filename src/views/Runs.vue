<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  Runs — the cross-agent run list.

  🔴 WHY THIS PAGE EXISTS. Hermiq's headline promise is that an agent runs on a
  schedule, and until now the failures that promise produces had nowhere to be read.
  The dashboard showed a success rate and a runs-by-agent chart; the agent detail page
  showed one agent's history. Neither could answer the question an operator actually
  asks at nine in the morning: what ran last night, and what went wrong.

  It also makes flow-triggered runs visible for the first time. `agent-run` audit
  entries hang on the object that triggered the flow, which routinely lives in another
  register, so no schedule-scoped list could ever match one. The dashboard KPIs counted
  them (same service) while every list denied they existed.

  A plain nav page, NOT a dashboard (dashboard-antipattern gate). The `?schedule=`
  query narrows the list to one schedule, which is where run-history and Talk delivery
  links now point: both used to build `/apps/hermiq/schedules/<uuid>`, a route the
  manifest never declared, so they answered 200 with the app shell and dropped the
  reader on the dashboard.

  Every NcSelect carries an inputLabel (ADR-004, WCAG 2.1 AA).

  @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
-->
<template>
	<div class="hermiq-runs">
		<div class="hermiq-runs__header">
			<h2 class="hermiq-runs__heading">
				{{ t('hermiq', 'Runs') }}
			</h2>

			<div class="hermiq-runs__filters">
				<NcSelect
					v-model="agentFilter"
					class="hermiq-runs__filter"
					:inputLabel="t('hermiq', 'Agent')"
					:options="agentOptions"
					:placeholder="t('hermiq', 'Every agent')"
					label="label"
					trackBy="value" />
				<NcSelect
					v-model="statusFilter"
					class="hermiq-runs__filter"
					:inputLabel="t('hermiq', 'Status')"
					:options="statusOptions"
					:placeholder="t('hermiq', 'Every status')"
					label="label"
					trackBy="value" />
				<NcButton :disabled="loading" @click="reload">
					{{ t('hermiq', 'Refresh') }}
				</NcButton>
				<NcButton
					v-if="selected.length === 2"
					variant="primary"
					@click="openComparison">
					{{ t('hermiq', 'Compare') }}
				</NcButton>
				<NcButton @click="openFlowComparison">
					{{ t('hermiq', 'Compare flow runs') }}
				</NcButton>
			</div>
		</div>

		<NcNoteCard v-if="selectionRefused" type="warning">
			{{ t('hermiq', 'Choose two runs to compare.') }}
		</NcNoteCard>

		<NcNoteCard
			v-if="scheduleFilter"
			type="info"
			:heading="t('hermiq', 'Showing one schedule')">
			{{
				t(
					'hermiq',
					'You followed a link to a single schedule. Clear the filter to see every run.',
				)
			}}
			<NcButton class="hermiq-runs__clear" @click="clearScheduleFilter">
				{{ t('hermiq', 'Show every run') }}
			</NcButton>
		</NcNoteCard>

		<NcNoteCard
			v-if="error"
			type="error"
			:heading="t('hermiq', 'Could not load runs')">
			{{ error }}
		</NcNoteCard>

		<div v-if="loading" class="hermiq-runs__loading">
			<NcLoadingIcon :size="32" />
		</div>

		<NcEmptyContent
			v-else-if="visibleRuns.length === 0"
			:name="t('hermiq', 'No runs yet')"
			:description="
				t(
					'hermiq',
					'Runs appear here once an agent has run, on a schedule or from a flow.',
				)
			">
			<template #icon>
				<HistoryIcon :size="20" />
			</template>
		</NcEmptyContent>

		<template v-else>
			<table class="hermiq-runs__table">
				<thead>
					<tr>
						<th scope="col">
							<span class="hidden-visually">{{
								t('hermiq', 'Compare')
							}}</span>
						</th>
						<th scope="col">{{ t('hermiq', 'When') }}</th>
						<th scope="col">{{ t('hermiq', 'Agent') }}</th>
						<th scope="col">{{ t('hermiq', 'Status') }}</th>
						<th scope="col">{{ t('hermiq', 'Trigger') }}</th>
						<th scope="col">{{ t('hermiq', 'Duration') }}</th>
						<th scope="col">{{ t('hermiq', 'AI provider') }}</th>
						<th scope="col">{{ t('hermiq', 'Summary') }}</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="run in visibleRuns" :key="run.id">
						<td>
							<input
								type="checkbox"
								:checked="selected.includes(run.id)"
								:aria-label="t('hermiq', 'Compare this run')"
								@change="toggleCompare(run.id)" />
						</td>
						<td>{{ formatWhen(run.created) }}</td>
						<td>
							<router-link
								v-if="run.agentId"
								:to="`/agents/${run.agentId}`">
								{{ run.agentName }}
							</router-link>
							<span v-else>{{ run.agentName }}</span>
						</td>
						<td>
							<span
								class="hermiq-runs__status"
								:class="`hermiq-runs__status--${statusTone(run.status)}`">
								{{ run.status }}
							</span>
						</td>
						<td>{{ triggerLabel(run.trigger) }}</td>
						<td>{{ formatDuration(run.durationMs) }}</td>
						<td>
							<template
								v-if="
									run.providerDisclosure
									&& run.providerDisclosure.provider
								">
								{{ run.providerDisclosure.provider }}
								<span
									class="hermiq-runs__data-use"
									:title="run.providerDisclosure.termsReference">
									{{
										dataUseLabel(run.providerDisclosure.dataUse)
									}}
								</span>
							</template>
							<span v-else>—</span>
							<ol
								v-if="
									run.providerAttempts
									&& run.providerAttempts.length > 1
								"
								class="hermiq-runs__attempts">
								<li
									v-for="(attempt, index) in run.providerAttempts"
									:key="index">
									{{ attempt.provider }} {{ attempt.model }}:
									{{ attemptLabel(attempt) }}
								</li>
							</ol>
							<span
								v-if="run.receivedBy && run.receivedBy.length > 1"
								class="hermiq-runs__data-use">
								{{
									t('hermiq', 'Received the prompt: {providers}', {
										providers: receivedByLabel(run.receivedBy),
									})
								}}
							</span>
						</td>
						<td class="hermiq-runs__summary">
							{{ run.summary || '—' }}
							<div
								v-if="cacheLine(run.usage)"
								class="hermiq-runs__cache">
								{{ cacheLine(run.usage) }}
							</div>
							<ul
								v-if="
									run.computerActions && run.computerActions.length
								"
								class="hermiq-runs__computer"
								data-testid="run-computer-actions">
								<li
									v-for="(action, index) in run.computerActions"
									:key="index">
									{{ computerLine(action) }}
									<span
										v-if="action.approvalId"
										class="hermiq-runs__computer-meta">
										{{
											t('hermiq', 'Approval {id}', {
												id: action.approvalId,
											})
										}}
									</span>
									<span
										v-if="action.screenshot"
										class="hermiq-runs__computer-meta">
										{{
											t(
												'hermiq',
												'Screen {hash}, {bytes} bytes, not kept',
												{
													hash: String(
														action.screenshot.sha256
															|| '',
													).slice(0, 12),
													bytes: String(
														action.screenshot.bytes ?? 0,
													),
												},
											)
										}}
									</span>
								</li>
							</ul>
							<ul
								v-if="run.codeRuns && run.codeRuns.length"
								class="hermiq-runs__code"
								data-testid="run-code-runs">
								<li
									v-for="(codeRun, index) in run.codeRuns"
									:key="`code-${index}`">
									{{ codeRunLine(codeRun) }}
									<pre
										class="hermiq-runs__code-block"
										:aria-label="t('hermiq', 'Code that ran')"
										data-testid="run-code-source"
										>{{ codeRun.code }}</pre>
									<span
										v-if="codeRun.outputWithheld"
										class="hermiq-runs__computer-meta">
										{{
											t(
												'hermiq',
												'Output not kept: no redaction was available',
											)
										}}
									</span>
									<template
										v-for="output in codeRunOutputs(codeRun)"
										:key="output.stream">
										<span class="hermiq-runs__computer-meta">
											{{
												output.stream === 'stdout'
													? t('hermiq', 'Output')
													: t('hermiq', 'Error output')
											}}
										</span>
										<pre
											class="hermiq-runs__code-block"
											:data-testid="`run-code-${output.stream}`"
											>{{ output.text }}</pre>
										<span
											v-if="output.truncated"
											class="hermiq-runs__computer-meta">
											{{
												t('hermiq', 'Cut to the first 4 KB')
											}}
										</span>
									</template>
								</li>
							</ul>
						</td>
					</tr>
				</tbody>
			</table>

			<div class="hermiq-runs__pager">
				<NcButton :disabled="offset === 0 || loading" @click="previousPage">
					{{ t('hermiq', 'Previous') }}
				</NcButton>
				<span class="hermiq-runs__range">{{ rangeLabel }}</span>
				<NcButton :disabled="!hasNextPage || loading" @click="nextPage">
					{{ t('hermiq', 'Next') }}
				</NcButton>
			</div>
		</template>
	</div>
</template>

<script>
import {
	NcButton,
	NcEmptyContent,
	NcLoadingIcon,
	NcNoteCard,
	NcSelect,
} from '@nextcloud/vue'
import HistoryIcon from 'vue-material-design-icons/History.vue'
import { listRuns } from '../api/analytics.js'
import { useAgentStore } from '../store/store.js'
import { codeRunOutcome, codeRunOutputs } from '../utils/codeRuns.js'
import { attemptOutcome, receivedByList } from '../utils/providerAttempts.js'
import { toggleSelection } from '../utils/runCompare.js'
import { cacheShare } from '../utils/runUsage.js'
import { agentPickerOptions } from '../widgets/evalRunLabels.js'

/** Page size. The server clamps anything above 200. */
const PAGE_SIZE = 50

export default {
	name: 'RunList',

	components: {
		HistoryIcon,
		NcButton,
		NcEmptyContent,
		NcLoadingIcon,
		NcNoteCard,
		NcSelect,
	},

	data() {
		return {
			runs: [],
			total: 0,
			offset: 0,
			loading: true,
			error: '',
			agents: [],
			agentFilter: null,
			statusFilter: null,
			// Set from `?schedule=` when a run-history or Talk delivery link is
			// followed. Filtered client-side: the endpoint is agent-scoped by
			// design (it must also cover flow runs, which have no schedule), so
			// narrowing to one schedule is a view concern, not a query one.
			scheduleFilter: '',
			// Runs ticked for a comparison (observability-compare-two-runs).
			// Kept by id, so a tick survives paging and filtering.
			selected: [],
			selectionRefused: false,
		}
	},

	computed: {
		/**
		 * The agents as NcSelect options.
		 *
		 * @return {Array<object>} The { label, value } options.
		 *
		 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
		 */
		agentOptions() {
			return agentPickerOptions(this.agents)
		},

		/**
		 * The statuses present in the loaded page, offered as filters.
		 *
		 * Derived from the data rather than hard-coded: the run writers record
		 * their own status strings, and a hard-coded list silently omits any
		 * status added later.
		 *
		 * @return {Array<object>} The { label, value } options.
		 *
		 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
		 */
		statusOptions() {
			const seen = [...new Set(this.runs.map((run) => run.status))]
			return seen.filter(Boolean).map((status) => ({
				label: status,
				value: status,
			}))
		},

		/**
		 * The rows to render, after the client-side schedule narrowing.
		 *
		 * @return {Array<object>} The visible runs.
		 *
		 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
		 */
		visibleRuns() {
			if (!this.scheduleFilter) {
				return this.runs
			}
			return this.runs.filter((run) => run.objectId === this.scheduleFilter)
		},

		/**
		 * Whether a further page exists on the server.
		 *
		 * @return {boolean} True when more rows follow this page.
		 */
		hasNextPage() {
			return this.offset + PAGE_SIZE < this.total
		},

		/**
		 * "1 to 50 of 340", so the pager says what it is showing.
		 *
		 * @return {string} The range label.
		 *
		 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
		 */
		rangeLabel() {
			if (this.total === 0) {
				return ''
			}
			const first = this.offset + 1
			const last = Math.min(this.offset + this.runs.length, this.total)
			return t('hermiq', '{first} to {last} of {total}', {
				first,
				last,
				total: this.total,
			})
		},
	},

	watch: {
		/**
		 * Reload from the first page when the agent filter changes.
		 *
		 * The offset resets deliberately: keeping it would land the reader on
		 * page four of a list that may now be one page long.
		 *
		 * @return {void}
		 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
		 */
		agentFilter() {
			this.offset = 0
			this.load()
		},

		/**
		 * Reload from the first page when the status filter changes.
		 *
		 * @return {void}
		 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
		 */
		statusFilter() {
			this.offset = 0
			this.load()
		},
	},

	/**
	 * Register the agent object type, read the schedule narrowing off the query,
	 * and load the first page.
	 *
	 * The `?schedule=` value is read here rather than watched: it arrives from a
	 * delivered link, so it is set once on arrival and changed only by the reader
	 * clearing it.
	 *
	 * @return {void}
	 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
	 */
	created() {
		this.agentStore = useAgentStore()
		this.agentStore.registerObjectType('agent', 'agent', 'hermiq')
		this.scheduleFilter = String(this.$route?.query?.schedule || '')
		// "Compare with…" on an agent's run history arrives with that run ticked.
		const compareWith = String(this.$route?.query?.compareWith || '')
		this.selected = compareWith ? [compareWith] : []
		this.loadAgents()
		this.load()
	},

	methods: {
		/**
		 * One recorded computer action in words: the action, the machine and its point,
		 * text or keys (REQ-COMPUTER-004).
		 *
		 * @param {{target?: string, action?: string, x?: number, y?: number, text?: string, keys?: string}} action The recorded action.
		 * @return {string} The line.
		 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-the-run-records-actions-and-never-stores-screenshots-req-computer-004
		 */
		computerLine(action) {
			const entry = action || {}
			const target = String(entry.target || '')
			const lines = {
				__proto__: null,
				screenshot: () =>
					this.t('hermiq', 'Screenshot of {target}', { target }),

				type: () =>
					this.t('hermiq', 'Typed "{text}" on {target}', {
						text: String(entry.text || ''),
						target,
					}),

				key: () =>
					this.t('hermiq', 'Pressed {keys} on {target}', {
						keys: String(entry.keys || ''),
						target,
					}),
			}
			const line = lines[entry.action]
			if (line !== undefined) {
				return line()
			}
			return this.t('hermiq', 'Clicked at {x}, {y} on {target}', {
				x: String(entry.x ?? ''),
				y: String(entry.y ?? ''),
				target,
			})
		},

		/**
		 * One recorded code run in words: the language and how it ended (REQ-SANDBOX-005).
		 *
		 * @param {object} codeRun One entry of the run row's `codeRuns`.
		 * @return {string} The line.
		 * @spec openspec/specs/code-sandbox/spec.md#requirement-every-code-run-is-on-the-run-record-redacted-and-capped-req-sandbox-005
		 */
		codeRunLine(codeRun) {
			const language = String((codeRun && codeRun.language) || 'code')
			const outcome = codeRunOutcome(codeRun)
			const lines = {
				__proto__: null,
				timedOut: () =>
					this.t('hermiq', 'Ran {language}: timed out', { language }),

				exit: () =>
					this.t('hermiq', 'Ran {language}: exit code {code}', {
						language,
						code: String(outcome.exitCode),
					}),

				error: () =>
					this.t('hermiq', 'Ran {language}: failed ({error})', {
						language,
						error: outcome.error,
					}),
			}
			const line = lines[outcome.kind]
			if (line !== undefined) {
				return line()
			}
			return this.t('hermiq', 'Ran {language}', { language })
		},

		/**
		 * The recorded output streams of a code run worth showing.
		 *
		 * @param {object} codeRun One entry of the run row's `codeRuns`.
		 * @return {Array<{stream: string, text: string, truncated: boolean}>} The streams.
		 * @spec openspec/specs/code-sandbox/spec.md#requirement-every-code-run-is-on-the-run-record-redacted-and-capped-req-sandbox-005
		 */
		codeRunOutputs(codeRun) {
			return codeRunOutputs(codeRun)
		},

		/**
		 * Tick or untick a run for the comparison; a third tick is refused.
		 *
		 * @param {string} runId The run.
		 * @return {void}
		 *
		 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-a-person-can-compare-any-two-runs-they-may-see-req-rcmp-001
		 */
		toggleCompare(runId) {
			const next = toggleSelection(this.selected, runId)
			this.selected = next.selected
			this.selectionRefused = next.refused
		},

		/**
		 * Open the comparison of the two ticked runs.
		 *
		 * @return {void}
		 *
		 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-a-person-can-compare-any-two-runs-they-may-see-req-rcmp-001
		 */
		openComparison() {
			const [left, right] = this.selected
			this.$router
				.push({ path: '/runs/compare', query: { left, right } })
				.catch(() => {})
		},

		/**
		 * Open the flow run comparison.
		 *
		 * @return {void}
		 *
		 * @spec openspec/specs/run-replay-and-dry-run/spec.md#requirement-a-person-can-compare-two-runs-of-a-flow-node-by-node-req-rcmp-003
		 */
		openFlowComparison() {
			this.$router.push({ path: '/flow-runs/compare' }).catch(() => {})
		},

		/**
		 * Load one page of runs.
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
		 */
		async load() {
			this.loading = true
			this.error = ''
			try {
				const payload = await listRuns({
					agentId: this.agentFilter?.value || '',
					status: this.statusFilter?.value || '',
					limit: PAGE_SIZE,
					offset: this.offset,
				})
				this.runs = payload.results || []
				this.total = payload.total || 0
			} catch (e) {
				this.error = e?.response?.data?.error || e.message
				this.runs = []
				this.total = 0
			} finally {
				this.loading = false
			}
		},

		/**
		 * Load the agent list for the filter.
		 *
		 * A failure here leaves the filter empty and is not surfaced: the run list
		 * is the page, and it renders without the filter.
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
		 */
		async loadAgents() {
			try {
				this.agents = await this.agentStore.fetchCollection('agent')
			} catch {
				this.agents = []
			}
		},

		/**
		 * Reload the current page.
		 *
		 * @return {void}
		 *
		 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
		 */
		reload() {
			this.load()
		},

		/**
		 * Drop the schedule narrowing and show every run.
		 *
		 * @return {void}
		 *
		 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
		 */
		clearScheduleFilter() {
			this.scheduleFilter = ''
			this.$router.replace({ query: {} }).catch(() => {})
		},

		/**
		 * Go to the previous page.
		 *
		 * @return {void}
		 *
		 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
		 */
		previousPage() {
			this.offset = Math.max(0, this.offset - PAGE_SIZE)
			this.load()
		},

		/**
		 * Go to the next page.
		 *
		 * @return {void}
		 *
		 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
		 */
		nextPage() {
			this.offset += PAGE_SIZE
			this.load()
		},

		/**
		 * Format a run's timestamp for the list.
		 *
		 * @param {string|null} iso The ISO timestamp.
		 * @return {string} The formatted time, or a dash.
		 *
		 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
		 */
		formatWhen(iso) {
			if (!iso) {
				return '—'
			}
			const date = new Date(iso)
			if (Number.isNaN(date.getTime())) {
				return '—'
			}
			return date.toLocaleString()
		},

		/**
		 * Format a duration in ms as seconds.
		 *
		 * @param {number|null} ms The duration in milliseconds.
		 * @return {string} The formatted duration, or a dash.
		 *
		 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
		 */
		formatDuration(ms) {
			if (ms === null || ms === undefined || Number.isNaN(Number(ms))) {
				return '—'
			}
			return t('hermiq', '{seconds}s', {
				seconds: (Number(ms) / 1000).toFixed(1),
			})
		},

		/**
		 * The human label for a run's channel.
		 *
		 * @param {string} trigger Either 'schedule' or 'flow'.
		 * @return {string} The label.
		 *
		 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
		 */
		triggerLabel(trigger) {
			return trigger === 'flow' ? t('hermiq', 'Flow') : t('hermiq', 'Schedule')
		},

		/**
		 * One attempt's outcome in words: "rate limited", "answered", "skipped: residency".
		 *
		 * @param {object} attempt The recorded attempt.
		 * @return {string} The label.
		 *
		 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-every-attempt-is-on-the-run-record-req-mfail-005
		 */
		attemptLabel(attempt) {
			switch (attemptOutcome(attempt)) {
				case 'answered':
					return t('hermiq', 'answered')
				case 'rate_limit':
					return t('hermiq', 'rate limited')
				case 'server':
					return t('hermiq', 'server error')
				case 'timeout':
					return t('hermiq', 'timed out')
				case 'connection':
					return t('hermiq', 'could not be reached')
				case 'cooling':
					return t('hermiq', 'cooling down, skipped')
				case 'skipped':
					return t('hermiq', 'skipped: {step}', {
						step: attempt.reason || '',
					})
				default:
					return t('hermiq', 'failed')
			}
		},

		/**
		 * The providers and models that were sent the prompt, in words.
		 *
		 * @param {Array<object>} receivedBy The recorded list.
		 * @return {string} "anthropic claude-opus-4-8, ollama qwen2.5"
		 *
		 * @spec openspec/specs/tenant-model-policy/spec.md#requirement-every-attempt-is-on-the-run-record-req-mfail-005
		 */
		receivedByLabel(receivedBy) {
			return receivedByList(receivedBy)
		},

		/**
		 * The line saying how many input tokens came from the provider's prompt cache, or ''.
		 *
		 * @param {object|Array|undefined} usage The run row's recorded token counts.
		 * @return {string} The line, or '' when the run read nothing from the cache.
		 *
		 * @spec openspec/changes/models-prompt-and-answer-cache/tasks.md#task-3
		 */
		cacheLine(usage) {
			const share = cacheShare(usage)
			if (share === null) {
				return ''
			}

			return t(
				'hermiq',
				'{cached} of {total} input tokens from the provider’s cache',
				{
					cached: share.cached.toLocaleString(),
					total: share.total.toLocaleString(),
				},
			)
		},

		/**
		 * The plain label for the data-use term a run recorded, as it stood then.
		 *
		 * @param {string} dataUse The recorded term.
		 * @return {string} The label.
		 *
		 * @spec openspec/specs/provider-data-use/spec.md#requirement-every-run-records-the-data-use-term-in-force-req-notrain-003
		 */
		dataUseLabel(dataUse) {
			switch (dataUse) {
				case 'zero-retention':
					return t('hermiq', 'Keeps nothing it is sent')
				case 'no-training':
					return t('hermiq', 'Never trains on your data')
				case 'may-train':
					return t('hermiq', 'May train on your data')
				default:
					return t('hermiq', 'Not declared')
			}
		},

		/**
		 * Map a run status onto one of three tones.
		 *
		 * Anything not recognised is neutral rather than an error: a status this
		 * page has not been taught is not the same as a failed run.
		 *
		 * @param {string} status The recorded status.
		 * @return {string} One of 'ok', 'error' or 'neutral'.
		 *
		 * @spec openspec/specs/run-analytics/spec.md#requirement-a-cross-agent-run-list-on-the-same-tenant-boundary-as-the-metrics
		 */
		statusTone(status) {
			if (status === 'ok') {
				return 'ok'
			}
			if (['error', 'failed', 'dead_letter'].includes(status)) {
				return 'error'
			}
			return 'neutral'
		},
	},
}
</script>

<style scoped>
.hermiq-runs {
	padding: 16px;
}

.hermiq-runs__header {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	justify-content: space-between;
	gap: 12px;
	margin-bottom: 12px;
}

.hermiq-runs__heading {
	margin: 0;
}

.hermiq-runs__filters {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: 8px;
}

.hermiq-runs__filter {
	min-width: 200px;
}

.hermiq-runs__clear {
	margin-top: 8px;
}

.hermiq-runs__loading {
	display: flex;
	justify-content: center;
	padding: 32px;
}

/* The table scrolls inside its own container so the page body never scrolls
   sideways on a narrow window. */
.hermiq-runs__table {
	display: block;
	overflow-x: auto;
	width: 100%;
	border-collapse: collapse;
}

.hermiq-runs__table th,
.hermiq-runs__table td {
	text-align: start;
	padding: 8px 12px;
	border-bottom: 1px solid var(--color-border);
	white-space: nowrap;
}

.hermiq-runs__data-use {
	display: block;
	color: var(--color-text-maxcontrast);
}

.hermiq-runs__attempts {
	margin: 4px 0 0;
	padding-inline-start: 16px;
	color: var(--color-text-maxcontrast);
}

.hermiq-runs__summary {
	white-space: normal;
	max-width: 40ch;
}

.hermiq-runs__cache {
	margin-top: 4px;
	color: var(--color-text-maxcontrast);
	font-size: var(--font-size-small, 13px);
}

.hermiq-runs__status--ok {
	color: var(--color-success);
}

.hermiq-runs__status--error {
	color: var(--color-error);
}

.hermiq-runs__status--neutral {
	color: var(--color-text-maxcontrast);
}

.hermiq-runs__pager {
	display: flex;
	align-items: center;
	justify-content: center;
	gap: 12px;
	margin-top: 16px;
}

.hermiq-runs__range {
	color: var(--color-text-maxcontrast);
}

.hermiq-runs__computer {
	margin: 4px 0 0;
	padding-inline-start: 16px;
	list-style: disc;
}

.hermiq-runs__code {
	margin: 4px 0 0;
	padding-inline-start: 16px;
	list-style: disc;
}

.hermiq-runs__code-block {
	max-height: 12em;
	margin: 2px 0;
	padding: 4px 8px;
	overflow: auto;
	border-radius: var(--border-radius);
	background-color: var(--color-background-dark);
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.9em;
	white-space: pre-wrap;
	overflow-wrap: anywhere;
}

.hermiq-runs__computer-meta {
	display: block;
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}
</style>

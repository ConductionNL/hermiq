<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  EvalRunPanelWidget — one eval dataset's agent-picker + Run action + run
  history as a `type:"custom"` content widget on the `EvalDatasetDetail` page
  (manifest-driven-pages).

  `EvalDatasets.vue` today renders one card per dataset with an embedded runs
  sub-table and an inline agent-picker + Run button per card — a nested, not
  flat, shape that `type:"index"` cannot express directly (design.md
  Decision 8). The outer list becomes `type:"index"` (name/description
  columns only — no per-row run controls); this widget hosts the actual
  per-dataset run management on the new detail page. "Run" has no OR-object
  equivalent (the one bespoke `src/api/evals.js` action; every other eval
  path is object CRUD), so it stays a custom widget rather than a declarative
  `object-op`. Self-fetches the dataset id from `$route.params.id`.

  skill-evals adds the PAIRED BASELINE toggle — enabled only when the dataset
  has linked skills (`skillRefs`), with the mode-dependent cost note (~2x in
  joint mode, (N+1)x in per-skill mode, per the SELECTED agent's
  evalBaselineMode) — and the paired-run rendering: with vs without pass
  rates side by side, per-skill baseline delta (sign + text, never
  color-only), and expandable per-case results for both halves so failing
  cases are distinguishable in each.

  @spec openspec/specs/manifest-driven-pages/spec.md#requirement-evaldatasets-renders-as-an-index-type-list-page-with-per-dataset-run-management-on-a-new-evaldatasetdetail-page
  @spec openspec/specs/agent-evals/spec.md#requirement-the-evaldataset-detail-surface-manages-skill-links-and-paired-runs
-->
<template>
	<div class="eval-run-panel-widget">
		<NcNoteCard
			v-if="error"
			type="error"
			:heading="t('hermiq', 'Evaluations error')">
			{{ error }}
		</NcNoteCard>

		<NcNoteCard
			v-if="isTemplate"
			type="info"
			:heading="t('hermiq', 'This test set is a template')">
			{{
				t(
					'hermiq',
					'A template cannot be changed or run. Pick one of your agents and choose "Use for this agent" to get a copy you can edit and run.',
				)
			}}
		</NcNoteCard>

		<div class="eval-run-panel-widget__controls">
			<NcSelect
				v-model="selectedAgent"
				class="eval-run-panel-widget__agent-picker"
				:inputLabel="t('hermiq', 'Agent')"
				:options="agentOptions"
				label="label"
				trackBy="value"
				:placeholder="t('hermiq', 'Select an agent')" />
			<NcButton
				v-if="isTemplate"
				variant="primary"
				:disabled="copying || !selectedAgent"
				@click="useForAgent">
				<template v-if="copying" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ t('hermiq', 'Use for this agent') }}
			</NcButton>
			<NcButton
				v-else
				variant="primary"
				:disabled="running || !selectedAgent"
				@click="run">
				<template v-if="running" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ t('hermiq', 'Run') }}
			</NcButton>
		</div>

		<div v-if="!isTemplate" class="eval-run-panel-widget__baseline">
			<NcCheckboxRadioSwitch
				v-model="baseline"
				type="switch"
				:disabled="!hasLinkedSkills">
				{{ t('hermiq', 'Paired baseline (with vs without skills)') }}
			</NcCheckboxRadioSwitch>
			<p v-if="!hasLinkedSkills" class="eval-run-panel-widget__hint">
				{{
					t(
						'hermiq',
						'Link a skill to this dataset to enable paired baseline runs.',
					)
				}}
			</p>
			<p v-else-if="baseline" class="eval-run-panel-widget__hint">
				{{ costNote }}
			</p>
		</div>

		<section v-if="!isTemplate" class="eval-run-panel-widget__schedules">
			<h3 class="eval-run-panel-widget__schedules-title">
				{{ t('hermiq', 'Run on a schedule') }}
			</h3>
			<ul
				v-if="schedules.length > 0"
				class="eval-run-panel-widget__schedule-list">
				<li
					v-for="schedule in schedules"
					:key="schedule.id"
					class="eval-run-panel-widget__schedule">
					<strong>{{ agentName(schedule.agentId) }}</strong>
					<span>{{ scheduleFrequencyLabel(schedule.cronExpr) }}</span>
					<span>{{ scheduleStateLabel(schedule) }}</span>
					<NcButton variant="tertiary" @click="openScheduleForm(schedule)">
						{{ t('hermiq', 'Change') }}
					</NcButton>
				</li>
			</ul>
			<p v-else class="eval-run-panel-widget__hint">
				{{ t('hermiq', 'This dataset does not run on a schedule yet.') }}
			</p>
			<NcButton variant="secondary" @click="openScheduleForm(null)">
				{{ t('hermiq', 'Add a schedule') }}
			</NcButton>
			<EvalScheduleFormModal
				v-if="scheduleForm.open"
				:agentOptions="agentOptions"
				:schedule="scheduleForm.schedule"
				:busy="scheduleForm.busy"
				@save="saveSchedule"
				@close="scheduleForm.open = false" />
		</section>

		<div v-if="runs.length > 0" class="eval-run-panel-widget__runs">
			<table class="eval-run-panel-widget__table">
				<thead>
					<tr>
						<th scope="col">{{ t('hermiq', 'When') }}</th>
						<th scope="col">{{ t('hermiq', 'Pass rate') }}</th>
						<th scope="col">{{ t('hermiq', 'Baseline') }}</th>
						<th scope="col">{{ t('hermiq', 'Regression gate') }}</th>
						<th scope="col">{{ t('hermiq', 'Status') }}</th>
						<th scope="col">
							<span class="hidden-visually">{{
								t('hermiq', 'Details')
							}}</span>
						</th>
					</tr>
				</thead>
				<tbody>
					<template v-for="runRow in runs" :key="runRow.id || runRow.uuid">
						<tr>
							<td>{{ formatDate(runRow.startedAt) }}</td>
							<td>{{ passRateLabel(runRow.passRate) }}</td>
							<td>
								<span v-if="runRow.baselineMode">
									{{ baselineCellLabel(runRow) }}
								</span>
								<span v-else>—</span>
							</td>
							<td>
								<span
									class="eval-run-panel-widget__badge"
									:class="[
										/**
										 * @spec openspec/specs/agent-evals/spec.md#requirement-the-evaldataset-detail-surface-manages-skill-links-and-paired-runs
										 */
										regressionBadgeClass(
											runRow.regressionGateResult,
										),
									]">
									{{
										regressionLabel(runRow.regressionGateResult)
									}}
								</span>
							</td>
							<td>{{ statusLabel(runRow.status) }}</td>
							<td>
								<NcButton
									v-if="hasDetails(runRow)"
									variant="tertiary"
									:aria-label="t('hermiq', 'Toggle run details')"
									@click="
										toggleExpanded(runRow.id || runRow.uuid)
									">
									{{
										expandedRunId === (runRow.id || runRow.uuid)
											? t('hermiq', 'Hide details')
											: t('hermiq', 'Details')
									}}
								</NcButton>
							</td>
						</tr>
						<tr v-if="expandedRunId === (runRow.id || runRow.uuid)">
							<td colspan="6" class="eval-run-panel-widget__details">
								<template v-if="!runRow.baselineMode">
									<h4 class="eval-run-panel-widget__details-title">
										{{ t('hermiq', 'Cases') }}
									</h4>
									<ol class="eval-run-panel-widget__case-list">
										<EvalCaseResultItem
											v-for="caseResult in runRow.results
											|| []"
											:key="'c' + caseResult.caseIndex"
											:caseResult="caseResult" />
									</ol>
								</template>
								<template v-else>
									<h4 class="eval-run-panel-widget__details-title">
										{{ pairedModeLabel(runRow.attributionMode) }}
									</h4>
									<table
										class="eval-run-panel-widget__table eval-run-panel-widget__skill-table">
										<thead>
											<tr>
												<th scope="col">
													{{ t('hermiq', 'Skill') }}
												</th>
												<th scope="col">
													{{ t('hermiq', 'With skill') }}
												</th>
												<th scope="col">
													{{
														t('hermiq', 'Without skill')
													}}
												</th>
												<th scope="col">
													{{
														t('hermiq', 'Baseline delta')
													}}
												</th>
											</tr>
										</thead>
										<tbody>
											<tr
												v-for="entry in runRow.skillResults
												|| []"
												:key="entry.skillId">
												<td>
													{{ skillName(entry.skillId) }}
												</td>
												<td>
													{{
														/**
														 * @spec openspec/specs/agent-evals/spec.md#requirement-the-evaldataset-detail-surface-manages-skill-links-and-paired-runs
														 */
														passRateLabel(
															entry.passRateWith,
														)
													}}
												</td>
												<td>
													{{
														passRateLabel(
															entry.passRateWithout,
														)
													}}
												</td>
												<td>
													{{
														deltaLabel(
															entry.baselineDelta,
														)
													}}
												</td>
											</tr>
										</tbody>
									</table>
									<div class="eval-run-panel-widget__halves">
										<div class="eval-run-panel-widget__half">
											<h5>
												{{
													t(
														'hermiq',
														'With skills, per case',
													)
												}}
											</h5>
											<ol
												class="eval-run-panel-widget__case-list">
												<EvalCaseResultItem
													v-for="caseResult in runRow.results
													|| []"
													:key="'w' + caseResult.caseIndex"
													:caseResult="caseResult" />
											</ol>
										</div>
										<div
											v-for="half in withoutHalves(runRow)"
											:key="half.key"
											class="eval-run-panel-widget__half">
											<h5>{{ half.title }}</h5>
											<ol
												class="eval-run-panel-widget__case-list">
												<EvalCaseResultItem
													v-for="caseResult in half.results"
													:key="
														half.key
														+ caseResult.caseIndex
													"
													:caseResult="caseResult" />
											</ol>
										</div>
									</div>
								</template>
							</td>
						</tr>
					</template>
				</tbody>
			</table>
		</div>
		<p v-else-if="!isTemplate" class="eval-run-panel-widget__empty-hint">
			{{ t('hermiq', 'No runs yet. Pick an agent and run this dataset.') }}
		</p>
	</div>
</template>

<script>
import { showError, showSuccess } from '@nextcloud/dialogs'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcLoadingIcon,
	NcNoteCard,
	NcSelect,
} from '@nextcloud/vue'
import EvalScheduleFormModal from '../modals/EvalScheduleFormModal.vue'
import EvalCaseResultItem from './EvalCaseResultItem.vue'
import {
	listEvalSchedules,
	runEval,
	saveEvalSchedule,
	useEvalTemplate,
} from '../api/evals.js'
import { listSkills } from '../api/skills.js'
import {
	useAgentStore,
	useEvalDatasetStore,
	useEvalRunStore,
} from '../store/store.js'
import { frequencyLabel } from '../utils/evalSchedules.js'
import {
	agentBaselineMode,
	agentPickerOptions,
	asList,
	baselineCostNote,
	deltaLabel,
	formatDate,
	latestDatasetRuns,
	loadErrorMessage,
	passRateLabel,
} from './evalRunLabels.js'

export default {
	name: 'EvalRunPanelWidget',

	components: {
		EvalCaseResultItem,
		EvalScheduleFormModal,
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcNoteCard,
		NcSelect,
	},

	data() {
		return {
			agents: [],
			runs: [],
			skills: [],
			dataset: null,
			selectedAgent: null,
			baseline: false,
			running: false,
			copying: false,
			schedules: [],
			scheduleForm: { open: false, schedule: null, busy: false },
			expandedRunId: null,
			error: '',
		}
	},

	computed: {
		/**
		 * This dataset's uuid from the route param.
		 *
		 * @return {string} The dataset uuid.
		 * @spec openspec/specs/agent-evals/spec.md#requirement-the-evaldataset-detail-surface-manages-skill-links-and-paired-runs
		 */
		datasetId() {
			return this.$route.params.id
		},

		/**
		 * The caller's agents as NcSelect options.
		 *
		 * @return {Array<object>} The { label, value } options.
		 * @spec openspec/specs/agent-evals/spec.md#requirement-the-evaldataset-detail-surface-manages-skill-links-and-paired-runs
		 */
		agentOptions() {
			return agentPickerOptions(this.agents)
		},

		/**
		 * The dataset's linked skill uuids (skillRefs).
		 *
		 * @spec openspec/specs/agent-evals/spec.md#requirement-the-evaldataset-detail-surface-manages-skill-links-and-paired-runs
		 * @return {Array<string>} The linked skill uuids.
		 */
		linkedSkillIds() {
			const refs = this.dataset?.skillRefs
			return Array.isArray(refs)
				? refs.filter((ref) => typeof ref === 'string' && ref !== '')
				: []
		},

		/**
		 * Whether the dataset has linked skills (the paired toggle's enable gate).
		 *
		 * @return {boolean} True when skillRefs is non-empty.
		 */
		hasLinkedSkills() {
			return this.linkedSkillIds.length > 0
		},

		/**
		 * Whether this dataset is a seeded, read-only template.
		 *
		 * @return {boolean} True for a template.
		 * @spec openspec/changes/archive/2026-11-24-reuse-scheduled-bias-evals/specs/agent-evals/spec.md#requirement-a-ready-made-bias-test-set-can-be-used-for-an-agent-req-biaseval-002
		 */
		isTemplate() {
			return this.dataset?.template === true
		},

		/**
		 * The selected agent's evalBaselineMode ('joint' unless explicitly 'per-skill').
		 *
		 * @spec openspec/specs/agent-evals/spec.md#requirement-every-half-of-a-paired-run-counts-toward-the-same-budgets-and-gates
		 * @return {string} joint|per-skill.
		 */
		selectedAgentMode() {
			return agentBaselineMode(this.agents, this.selectedAgent?.value)
		},

		/**
		 * The mode-dependent cost note for the paired toggle (~2x joint, (N+1)x
		 * per-skill for N linked skills, per the selected agent's evalBaselineMode).
		 *
		 * @spec openspec/specs/agent-evals/spec.md#requirement-every-half-of-a-paired-run-counts-toward-the-same-budgets-and-gates
		 * @return {string} The translated cost note.
		 */
		costNote() {
			return baselineCostNote(
				this.selectedAgentMode,
				this.linkedSkillIds.length + 1,
			)
		},
	},

	/**
	 * Register the object stores and kick off the initial load.
	 *
	 * @spec exclude framework lifecycle hook — only wires stores and delegates to load()
	 */
	created() {
		this.agentStore = useAgentStore()
		this.agentStore.registerObjectType('agent', 'agent', 'hermiq')
		this.runStore = useEvalRunStore()
		this.runStore.registerObjectType('evalrun', 'evalrun', 'hermiq')
		this.datasetStore = useEvalDatasetStore()
		this.datasetStore.registerObjectType('evaldataset', 'evaldataset', 'hermiq')
		this.load()
		this.loadSchedules()
	},

	methods: {
		deltaLabel,
		formatDate,
		passRateLabel,

		/**
		 * Load the caller's agents, this dataset (for its skillRefs), the skill
		 * catalogue (for names), and this dataset's prior runs.
		 *
		 * @spec openspec/specs/agent-evals/spec.md#requirement-the-evaldataset-detail-surface-manages-skill-links-and-paired-runs
		 * @return {Promise<void>}
		 */
		async load() {
			this.error = ''
			try {
				const [agents, runs, dataset, skills] = await this.fetchPanelData()
				this.agents = asList(agents)
				this.dataset = dataset || null
				this.skills = asList(skills)
				this.runs = latestDatasetRuns(asList(runs), this.datasetId)
			} catch (e) {
				this.error = loadErrorMessage(e, this.t('hermiq', 'Unknown error'))
			}
		},

		/**
		 * Fetch the caller's agents and runs, this dataset and the skill catalogue
		 * together; a failed read answers empty.
		 *
		 * @spec openspec/specs/agent-evals/spec.md#requirement-the-evaldataset-detail-surface-manages-skill-links-and-paired-runs
		 * @return {Promise<Array>} agents, runs, dataset, skills.
		 */
		fetchPanelData() {
			return Promise.all([
				this.agentStore.fetchCollection('agent').catch(() => []),
				this.runStore.fetchCollection('evalrun').catch(() => []),
				this.datasetStore
					.fetchObject('evaldataset', this.datasetId)
					.catch(() => null),
				listSkills().catch(() => []),
			])
		},

		/**
		 * Run this dataset against the selected agent (paired when toggled).
		 *
		 * @spec openspec/specs/agent-evals/spec.md#requirement-the-evaldataset-detail-surface-manages-skill-links-and-paired-runs
		 * @return {Promise<void>}
		 */
		async run() {
			if (!this.selectedAgent) {
				return
			}
			this.running = true
			try {
				const outcome = await runEval(
					this.datasetId,
					this.selectedAgent.value,
					{
						baseline: this.baseline && this.hasLinkedSkills,
					},
				)
				showSuccess(
					this.t('hermiq', 'Eval run complete: {rate} passed.', {
						rate: this.passRateLabel(outcome.passRate),
					}),
				)
				await this.load()
			} catch (e) {
				showError(
					e?.response?.data?.error
						|| this.t('hermiq', 'The eval run failed.'),
				)
			} finally {
				this.running = false
			}
		},

		/**
		 * Load this dataset's schedules; none when the read fails (a template has none).
		 *
		 * @spec openspec/changes/archive/2026-11-24-reuse-scheduled-bias-evals/specs/agent-evals/spec.md#requirement-a-dataset-can-run-against-an-agent-on-a-schedule-req-biaseval-003
		 * @return {Promise<void>}
		 */
		async loadSchedules() {
			try {
				this.schedules = await listEvalSchedules(this.datasetId)
			} catch {
				this.schedules = []
			}
		},

		/**
		 * Open the schedule form, for a new schedule or to change one.
		 *
		 * @spec openspec/changes/archive/2026-11-24-reuse-scheduled-bias-evals/specs/agent-evals/spec.md#requirement-a-dataset-can-run-against-an-agent-on-a-schedule-req-biaseval-003
		 * @param {object|null} schedule The schedule to change, or null.
		 * @return {void}
		 */
		openScheduleForm(schedule) {
			this.scheduleForm = { open: true, schedule, busy: false }
		},

		/**
		 * Save the schedule from the form and show it with its next run.
		 *
		 * @spec openspec/changes/archive/2026-11-24-reuse-scheduled-bias-evals/specs/agent-evals/spec.md#requirement-a-dataset-can-run-against-an-agent-on-a-schedule-req-biaseval-003
		 * @param {object} body The request body from the form.
		 * @return {Promise<void>}
		 */
		async saveSchedule(body) {
			this.scheduleForm.busy = true
			try {
				await saveEvalSchedule(
					this.datasetId,
					body,
					this.scheduleForm.schedule?.id || '',
				)
				this.scheduleForm = { open: false, schedule: null, busy: false }
				showSuccess(this.t('hermiq', 'Schedule saved.'))
				await this.loadSchedules()
			} catch (e) {
				this.scheduleForm.busy = false
				showError(
					e?.response?.data?.error
						|| this.t('hermiq', 'The schedule could not be saved.'),
				)
			}
		},

		/**
		 * An agent's name for the schedule list.
		 *
		 * @spec openspec/changes/archive/2026-11-24-reuse-scheduled-bias-evals/specs/agent-evals/spec.md#requirement-a-dataset-can-run-against-an-agent-on-a-schedule-req-biaseval-003
		 * @param {string} agentId The agent's uuid.
		 * @return {string} The name, or the uuid when the agent is not among the caller's.
		 */
		agentName(agentId) {
			const option = this.agentOptions.find((entry) => entry.value === agentId)
			return option ? option.label : agentId
		},

		/**
		 * How a schedule's frequency reads.
		 *
		 * @spec openspec/changes/archive/2026-11-24-reuse-scheduled-bias-evals/specs/agent-evals/spec.md#requirement-a-dataset-can-run-against-an-agent-on-a-schedule-req-biaseval-003
		 * @param {string} cronExpr The stored cron expression.
		 * @return {string} The label.
		 */
		scheduleFrequencyLabel(cronExpr) {
			return frequencyLabel((...args) => this.t(...args), cronExpr)
		},

		/**
		 * A schedule's next run, or that it is off.
		 *
		 * @spec openspec/changes/archive/2026-11-24-reuse-scheduled-bias-evals/specs/agent-evals/spec.md#requirement-a-dataset-can-run-against-an-agent-on-a-schedule-req-biaseval-003
		 * @param {object} schedule The schedule.
		 * @return {string} The label.
		 */
		scheduleStateLabel(schedule) {
			if (!schedule.enabled) {
				return this.t('hermiq', 'Off')
			}
			return this.t('hermiq', 'Next run: {date}', {
				date: this.formatDate(schedule.nextRun),
			})
		},

		/**
		 * Copy this template for the selected agent and open the copy.
		 *
		 * @spec openspec/changes/archive/2026-11-24-reuse-scheduled-bias-evals/specs/agent-evals/spec.md#requirement-a-ready-made-bias-test-set-can-be-used-for-an-agent-req-biaseval-002
		 * @return {Promise<void>}
		 */
		async useForAgent() {
			if (!this.selectedAgent) {
				return
			}
			this.copying = true
			try {
				const copy = await useEvalTemplate(
					this.datasetId,
					this.selectedAgent.value,
				)
				showSuccess(
					this.t(
						'hermiq',
						'Copied as "{name}". You can now edit and run it.',
						{ name: copy.name },
					),
				)
				this.$router.push({
					name: 'EvalDatasetDetail',
					params: { id: String(copy.id) },
				})
			} catch (e) {
				showError(
					e?.response?.data?.error
						|| this.t('hermiq', 'The test set could not be copied.'),
				)
			} finally {
				this.copying = false
			}
		},

		/**
		 * Toggle the expanded paired-run details row.
		 *
		 * @spec openspec/specs/agent-evals/spec.md#requirement-the-evaldataset-detail-surface-manages-skill-links-and-paired-runs
		 * @param {string} runId The run's object id.
		 * @return {void}
		 */
		toggleExpanded(runId) {
			this.expandedRunId = this.expandedRunId === runId ? null : runId
		},

		/**
		 * The without-half blocks to render for a paired run: the shared joint
		 * without-half, or (per-skill mode) one block per skillResults entry.
		 *
		 * @spec openspec/specs/agent-evals/spec.md#requirement-the-evaldataset-detail-surface-manages-skill-links-and-paired-runs
		 * @param {object} runRow The paired EvalRun.
		 * @return {Array<object>} { key, title, results } blocks.
		 */
		withoutHalves(runRow) {
			if (runRow.attributionMode === 'per-skill') {
				return (runRow.skillResults || []).map((entry) => ({
					key: 'wo-' + entry.skillId,
					title: this.t('hermiq', 'Without {skill}, per case', {
						skill: this.skillName(entry.skillId),
					}),
					results: entry.baselineResults || [],
				}))
			}
			return [
				{
					key: 'wo-joint',
					title: this.t('hermiq', 'Without skills, per case'),
					results: runRow.baselineResults || [],
				},
			]
		},

		/**
		 * Resolve a skill uuid to its catalogue name (falls back to the uuid).
		 *
		 * @spec exclude pure display lookup — maps a uuid to a name with uuid fallback, no behaviour of its own
		 * @param {string} skillId The skill uuid.
		 * @return {string} The display name.
		 */
		skillName(skillId) {
			const match = this.skills.find(
				(skill) => (skill.uuid || skill.id) === skillId,
			)
			return (match && match.name) || skillId
		},

		/**
		 * The baseline column label for a paired run row (joint pass rate, or the
		 * per-skill marker when there is no single without-half).
		 *
		 * @spec openspec/specs/agent-evals/spec.md#requirement-the-evaldataset-detail-surface-manages-skill-links-and-paired-runs
		 * @param {object} runRow The paired EvalRun.
		 * @return {string} The label.
		 */
		baselineCellLabel(runRow) {
			if (runRow.attributionMode === 'per-skill') {
				return this.t('hermiq', 'per-skill')
			}
			return this.passRateLabel(runRow.baselinePassRate)
		},

		/**
		 * The paired-details heading for an attribution mode.
		 *
		 * @spec exclude presentational heading text for the paired-details block, no logic beyond label choice
		 * @param {string} mode joint|per-skill.
		 * @return {string} The heading.
		 */
		pairedModeLabel(mode) {
			if (mode === 'per-skill') {
				return this.t('hermiq', 'Paired baseline: per-skill marginals')
			}
			return this.t(
				'hermiq',
				'Paired baseline: joint contribution of the linked set',
			)
		},

		/**
		 * Whether a run has per-case results to expand: a paired run, or any run that recorded cases.
		 *
		 * @spec openspec/specs/agent-evals/spec.md#requirement-ui-surfaces-per-case-results-and-pass-rate-trend
		 * @param {object} runRow The run.
		 * @return {boolean} True when the Details toggle shows.
		 */
		hasDetails(runRow) {
			return Boolean(runRow.baselineMode) || (runRow.results || []).length > 0
		},

		/**
		 * Localised regression-gate label.
		 *
		 * @param {string} result The gate result.
		 * @return {string} The label.
		 * @spec openspec/specs/agent-evals/spec.md#requirement-the-evaldataset-detail-surface-manages-skill-links-and-paired-runs
		 */
		regressionLabel(result) {
			if (result === 'failed') {
				return this.t('hermiq', 'Regressed')
			}
			if (result === 'passed') {
				return this.t('hermiq', 'No regression')
			}
			return this.t('hermiq', 'First run')
		},

		/**
		 * Badge class for a regression-gate result (never colour-only — text
		 * distinct too).
		 *
		 * @param {string} result The gate result.
		 * @return {string} The badge modifier class.
		 * @spec openspec/specs/agent-evals/spec.md#requirement-the-evaldataset-detail-surface-manages-skill-links-and-paired-runs
		 */
		regressionBadgeClass(result) {
			if (result === 'failed') {
				return 'eval-run-panel-widget__badge--error'
			}
			if (result === 'passed') {
				return 'eval-run-panel-widget__badge--ok'
			}
			return 'eval-run-panel-widget__badge--neutral'
		},

		/**
		 * Localised run-status label.
		 *
		 * @param {string} status The run status.
		 * @return {string} The label.
		 * @spec openspec/specs/agent-evals/spec.md#requirement-the-evaldataset-detail-surface-manages-skill-links-and-paired-runs
		 */
		statusLabel(status) {
			const labels = {
				completed: this.t('hermiq', 'Completed'),
				failed: this.t('hermiq', 'Failed'),
				blocked_killswitch: this.t('hermiq', 'Blocked (kill switch)'),
				blocked_budget: this.t('hermiq', 'Blocked (budget)'),
			}
			return labels[status] || status
		},
	},
}
</script>

<style scoped>
.eval-run-panel-widget__controls {
	display: flex;
	align-items: flex-end;
	gap: 8px;
	margin-bottom: 8px;
}

.eval-run-panel-widget__agent-picker {
	min-width: 240px;
}

.eval-run-panel-widget__baseline {
	margin-bottom: 16px;
}

.eval-run-panel-widget__table {
	width: 100%;
	border-collapse: collapse;
}

.eval-run-panel-widget__table th,
.eval-run-panel-widget__table td {
	text-align: start;
	padding: 6px 8px;
	border-bottom: 1px solid var(--color-border);
	font-size: 13px;
}

.eval-run-panel-widget__badge {
	display: inline-block;
	padding: 1px 8px;
	border-radius: var(--border-radius-pill);
	font-size: 12px;
}

.eval-run-panel-widget__badge--ok {
	background: var(--color-success);
	color: var(--color-primary-text);
}

.eval-run-panel-widget__badge--error {
	background: var(--color-error);
	color: var(--color-primary-text);
}

.eval-run-panel-widget__badge--neutral {
	background: var(--color-background-dark);
}

.eval-run-panel-widget__details {
	background: var(--color-background-hover);
}

.eval-run-panel-widget__details-title {
	margin: 8px 0 4px;
	font-size: 14px;
	font-weight: 600;
}

.eval-run-panel-widget__skill-table {
	margin-bottom: 8px;
}

.eval-run-panel-widget__halves {
	display: flex;
	flex-wrap: wrap;
	gap: 16px;
	margin-bottom: 8px;
}

.eval-run-panel-widget__half {
	flex: 1 1 260px;
	min-width: 240px;
}

.eval-run-panel-widget__half h5 {
	margin: 4px 0;
	font-weight: 600;
}

.eval-run-panel-widget__case-list {
	margin: 0;
	padding-inline-start: 20px;
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}

.eval-run-panel-widget__hint,
.eval-run-panel-widget__empty-hint {
	margin: 4px 0 0;
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}

.eval-run-panel-widget__schedules {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 8px;
	margin-block: 12px;
}

.eval-run-panel-widget__schedules-title {
	margin: 0;
}

.eval-run-panel-widget__schedule-list {
	list-style: none;
	margin: 0;
	padding: 0;
	width: 100%;
}

.eval-run-panel-widget__schedule {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 12px;
}
</style>

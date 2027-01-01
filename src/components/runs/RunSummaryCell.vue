<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2027 Conduction B.V. -->
<!--
  The Runs index page's summary cell: the run's summary, the share of input tokens the
  provider's cache served, the computer-use actions and the code that ran with its
  outcome and output. Mounted as the `column-summary` slot; moved from Runs.vue.

  @spec openspec/changes/declarative-pages-mixed-2-runs/specs/manifest-driven-pages/spec.md
-->
<template>
	<div class="hermiq-run-summary hermiq-run-summary__summary">
		{{ row.summary || '—' }}
		<div
			v-if="cacheLine(row.usage)"
			class="hermiq-run-summary__cache">
			{{ cacheLine(row.usage) }}
		</div>
		<ul
			v-if="
				row.computerActions && row.computerActions.length
			"
			class="hermiq-run-summary__computer"
			data-testid="run-computer-actions">
			<li
				v-for="(action, index) in row.computerActions"
				:key="index">
				{{ computerLine(action) }}
				<span
					v-if="action.approvalId"
					class="hermiq-run-summary__computer-meta">
					{{
						t('hermiq', 'Approval {id}', {
							id: action.approvalId,
						})
					}}
				</span>
				<span
					v-if="action.screenshot"
					class="hermiq-run-summary__computer-meta">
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
			v-if="row.codeRuns && row.codeRuns.length"
			class="hermiq-run-summary__code"
			data-testid="run-code-runs">
			<li
				v-for="(codeRun, index) in row.codeRuns"
				:key="`code-${index}`">
				{{ codeRunLine(codeRun) }}
				<pre
					class="hermiq-run-summary__code-block"
					:aria-label="t('hermiq', 'Code that ran')"
					data-testid="run-code-source"
					>{{ codeRun.code }}</pre>
				<span
					v-if="codeRun.outputWithheld"
					class="hermiq-run-summary__computer-meta">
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
					<span class="hermiq-run-summary__computer-meta">
						{{
							output.stream === 'stdout'
								? t('hermiq', 'Output')
								: t('hermiq', 'Error output')
						}}
					</span>
					<pre
						class="hermiq-run-summary__code-block"
						:data-testid="`run-code-${output.stream}`"
						>{{ output.text }}</pre>
					<span
						v-if="output.truncated"
						class="hermiq-run-summary__computer-meta">
						{{
							t('hermiq', 'Cut to the first 4 KB')
						}}
					</span>
				</template>
			</li>
		</ul>
	</div>
</template>

<script>
import { codeRunOutcome, codeRunOutputs } from '../../utils/codeRuns.js'
import { cacheShare } from '../../utils/runUsage.js'

export default {
	name: 'RunSummaryCell',
	// The slot also passes `value`; the row carries everything this cell shows.
	inheritAttrs: false,
	props: {
		/** The run row. */
		row: { type: Object, required: true },
	},

	methods: {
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

		codeRunOutputs(codeRun) {
			return codeRunOutputs(codeRun)
		},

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
	},
}
</script>

<style scoped>
.hermiq-run-summary__summary {
	white-space: normal;
	max-width: 40ch;
}

.hermiq-run-summary__cache {
	margin-top: 4px;
	color: var(--color-text-maxcontrast);
	font-size: var(--font-size-small, 13px);
}

.hermiq-run-summary__computer {
	margin: 4px 0 0;
	padding-inline-start: 16px;
	list-style: disc;
}

.hermiq-run-summary__code {
	margin: 4px 0 0;
	padding-inline-start: 16px;
	list-style: disc;
}

.hermiq-run-summary__code-block {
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

.hermiq-run-summary__computer-meta {
	display: block;
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}
</style>

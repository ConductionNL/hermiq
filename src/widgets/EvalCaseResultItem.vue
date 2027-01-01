<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  EvalCaseResultItem — one per-case line of an eval run: passed or failed as
  text (never colour alone) plus the start of the prompt. A failing case also
  shows the agent's actual output and why it failed (the error message or the
  judge's rationale), so the operator needs no raw run object.

  @spec openspec/specs/agent-evals/spec.md#requirement-ui-surfaces-per-case-results-and-pass-rate-trend
-->
<template>
	<li
		class="eval-case-result"
		:class="{ 'eval-case-result--failed': !caseResult.passed }">
		{{ outcomeLabel }}
		<dl v-if="!caseResult.passed" class="eval-case-result__details">
			<template v-if="caseResult.actualOutput">
				<dt>{{ t('hermiq', 'Actual output') }}</dt>
				<dd>
					<pre class="eval-case-result__output">{{
						caseResult.actualOutput
					}}</pre>
				</dd>
			</template>
			<template v-if="reason">
				<dt>{{ reasonTitle }}</dt>
				<dd>{{ reason }}</dd>
			</template>
		</dl>
	</li>
</template>

<script>
export default {
	name: 'EvalCaseResultItem',

	props: {
		/**
		 * One entry of an EvalRun's `results` (or `baselineResults`).
		 *
		 * @type {{ passed: boolean, prompt?: string, actualOutput?: string, errorMessage?: string, judgeRationale?: string }}
		 */
		caseResult: {
			type: Object,
			required: true,
		},
	},

	computed: {
		/**
		 * Pass or fail as text, then the start of the prompt.
		 *
		 * @return {string} The line.
		 * @spec openspec/specs/agent-evals/spec.md#requirement-ui-surfaces-per-case-results-and-pass-rate-trend
		 */
		outcomeLabel() {
			const outcome = this.caseResult.passed
				? this.t('hermiq', 'passed')
				: this.t('hermiq', 'failed')
			const prompt = String(this.caseResult.prompt || '')
			const short = prompt.length > 60 ? prompt.slice(0, 60) + '…' : prompt
			return `${outcome} — ${short}`
		},

		/**
		 * Why the case failed: the error message, else the judge's rationale.
		 *
		 * @return {string} The reason, '' when none was recorded.
		 * @spec openspec/specs/agent-evals/spec.md#requirement-ui-surfaces-per-case-results-and-pass-rate-trend
		 */
		reason() {
			return String(
				this.caseResult.errorMessage || this.caseResult.judgeRationale || '',
			)
		},

		/**
		 * The label for the reason.
		 *
		 * @return {string} The label.
		 * @spec openspec/specs/agent-evals/spec.md#requirement-ui-surfaces-per-case-results-and-pass-rate-trend
		 */
		reasonTitle() {
			return this.caseResult.errorMessage
				? this.t('hermiq', 'Error')
				: this.t('hermiq', 'Judge rationale')
		},
	},
}
</script>

<style scoped>
.eval-case-result--failed {
	box-shadow: inset 3px 0 0 0 var(--color-error);
	padding-inline-start: 8px;
}

.eval-case-result__details {
	margin: 4px 0 8px;
}

.eval-case-result__details dt {
	font-weight: bold;
}

.eval-case-result__details dd {
	margin: 0 0 4px;
}

.eval-case-result__output {
	margin: 0;
	white-space: pre-wrap;
	overflow-wrap: anywhere;
}
</style>

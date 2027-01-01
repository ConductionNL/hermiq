<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2027 Conduction B.V. -->
<!--
  The Runs index page's mass action: with exactly two runs selected, open them side
  by side on the RunCompare page (?left=&right=). A reader sent here from an agent's
  run history (`/runs?compareWith=<run>`) already chose one run, so one selected run
  is enough then. Mounted in CnIndexPage's `mass-actions` slot through the page's
  `slots` map.

  @spec openspec/changes/declarative-pages-mixed-2-runs/specs/manifest-driven-pages/spec.md
-->
<template>
	<NcButton
		v-if="pair.length === 2"
		variant="primary"
		data-testid="runs-compare-selected"
		@click="compare">
		{{ t('hermiq', 'Compare') }}
	</NcButton>
</template>

<script>
import { NcButton } from '@nextcloud/vue'

export default {
	name: 'RunCompareMassAction',
	components: { NcButton },
	props: {
		/** How many runs are selected. */
		count: { type: Number, default: 0 },
		/** The ids of the selected runs. */
		selectedIds: { type: Array, default: () => [] },
	},

	computed: {
		/**
		 * The two runs to compare: the two selected, or the run from the link and the one selected.
		 *
		 * @return {Array<string>} Two run ids, or fewer when there is no pair.
		 */
		pair() {
			if (this.count === 2) {
				return this.selectedIds.slice(0, 2)
			}
			const compareWith = String(this.$route?.query?.compareWith || '')
			if (this.count === 1 && compareWith !== '' && this.selectedIds[0] !== compareWith) {
				return [compareWith, this.selectedIds[0]]
			}
			return []
		},
	},

	methods: {
		/**
		 * Open the two selected runs on the comparison page.
		 *
		 * @return {void}
		 */
		compare() {
			const [left, right] = this.pair
			this.$router.push({ path: '/runs/compare', query: { left, right } }).catch(() => {})
		},
	},
}
</script>

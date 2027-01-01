<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2027 Conduction B.V. -->
<!--
  The Runs index page's mass action: with exactly two runs selected, open them side
  by side on the RunCompare page (?left=&right=). Mounted in CnIndexPage's
  `mass-actions` slot through the page's `slots` map.

  @spec openspec/changes/declarative-pages-mixed-2-runs/specs/manifest-driven-pages/spec.md
-->
<template>
	<NcButton
		v-if="count === 2"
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

	methods: {
		/**
		 * Open the two selected runs on the comparison page.
		 *
		 * @return {void}
		 */
		compare() {
			const [left, right] = this.selectedIds
			this.$router.push({ path: '/runs/compare', query: { left, right } }).catch(() => {})
		},
	},
}
</script>

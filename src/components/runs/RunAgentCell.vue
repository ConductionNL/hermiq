<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2027 Conduction B.V. -->
<!--
  The Runs index page's agent cell: the agent's name, linked to its detail page when the
  run names the agent. Mounted as the `column-agentName` slot.

  @spec openspec/changes/declarative-pages-mixed-2-runs/specs/manifest-driven-pages/spec.md
-->
<template>
	<router-link v-if="row.agentId" :to="`/agents/${row.agentId}`">
		{{ row.agentName }}
	</router-link>
	<span v-else>{{ row.agentName }}</span>
</template>

<script>
export default {
	name: 'RunAgentCell',
	// The slot also passes `value`; the row carries everything this cell shows.
	inheritAttrs: false,
	props: {
		/** The run row. */
		row: { type: Object, required: true },
	},
}
</script>

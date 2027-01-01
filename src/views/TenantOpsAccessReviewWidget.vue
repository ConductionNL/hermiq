<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  TenantOpsAccessReviewWidget: the periodic access review of the Tenant ops
  page (agent-lifecycle-governance). Every agent in the organisation with its
  owner, acting user, last run and capability summary, a "Mark reviewed"
  attestation, and a "Reassign" action for agents flagged after offboarding.

  @spec openspec/changes/archive/2026-09-06-multi-tenant-ops/tasks.md#task-3-2
  @spec openspec/changes/declarative-pages-mixed-2-tenant-ops/specs/manifest-driven-pages/spec.md
-->
<template>
	<section class="tenant-ops-review" data-testid="tenant-ops-access-review">
		<h3 class="tenant-ops-review__subhead">
			{{ t('hermiq', 'Access review') }}
		</h3>
		<p class="tenant-ops-review__note">
			{{
				t(
					'hermiq',
					'Review who owns each agent and what it can do. Marking an agent reviewed records your user id and the current time, auditably.',
				)
			}}
		</p>

		<NcNoteCard
			v-if="reviewError"
			type="error"
			:heading="t('hermiq', 'Access review error')">
			{{ reviewError }}
		</NcNoteCard>

		<CnDataTable
			:columns="reviewColumns"
			:rows="reviewRows"
			:loading="reviewLoading"
			rowKey="uuid"
			:emptyText="t('hermiq', 'No agents yet.')">
			<template #column-reassignmentFlag="{ row }">
				<span
					v-if="row.reassignmentFlag"
					class="tenant-ops-review__card-warn">
					{{ t('hermiq', 'Flagged for reassignment') }}
				</span>
				<span v-else>—</span>
			</template>
			<template #row-actions="{ row }">
				<div class="tenant-ops-review__review-actions">
					<NcButton
						variant="tertiary"
						:disabled="reviewBusyUuid === row.uuid"
						@click="markReviewed(row)">
						{{ t('hermiq', 'Mark reviewed') }}
					</NcButton>
					<template v-if="row.reassignmentFlag">
						<NcTextField
							v-model="reassignDrafts[row.uuid]"
							class="tenant-ops-review__reassign-input"
							:inputLabel="t('hermiq', 'New acting user id')"
							:placeholder="
								t('hermiq', 'New acting user id')
							" />
						<NcButton
							variant="secondary"
							:disabled="
								!reassignDrafts[row.uuid]
								|| reviewBusyUuid === row.uuid
							"
							@click="reassign(row)">
							{{ t('hermiq', 'Reassign') }}
						</NcButton>
					</template>
				</div>
			</template>
		</CnDataTable>
	</section>
</template>

<script>
import { CnDataTable } from '@conduction/nextcloud-vue'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { NcButton, NcNoteCard, NcTextField } from '@nextcloud/vue'
import { attestReviewed, getAccessReview, reassignAgent } from '../api/tenantOps.js'
import { dateOrDash } from '../utils/displayDate.js'

export default {
	name: 'TenantOpsAccessReviewWidget',

	components: { CnDataTable, NcButton, NcNoteCard, NcTextField },

	data() {
		return {
			reviewAgents: [],
			reviewLoading: false,
			reviewError: '',
			reviewBusyUuid: '',
			reassignDrafts: {},
		}
	},

	computed: {
		/**
		 * Column definitions for the access-review CnDataTable.
		 *
		 * @return {Array<object>} CnDataTable column descriptors.
		 * @spec openspec/changes/archive/2026-09-06-multi-tenant-ops/tasks.md#task-3-2
		 */
		reviewColumns() {
			return [
				{ key: 'name', label: this.t('hermiq', 'Agent') },
				{ key: 'owner', label: this.t('hermiq', 'Owner') },
				{ key: 'actingUser', label: this.t('hermiq', 'Acting user') },
				{ key: 'lastRunAt', label: this.t('hermiq', 'Last run') },
				{ key: 'capabilities', label: this.t('hermiq', 'Capabilities') },
				{ key: 'reviewState', label: this.t('hermiq', 'Reviewed') },
				{ key: 'reassignmentFlag', label: this.t('hermiq', 'Status') },
			]
		},

		/**
		 * Agents projected onto flat rows for the access-review table.
		 *
		 * @return {Array<object>} The table rows.
		 * @spec openspec/changes/archive/2026-09-06-multi-tenant-ops/tasks.md#task-3-2
		 */
		reviewRows() {
			return this.reviewAgents.map((agent) => ({
				uuid: agent.uuid,
				name: agent.name || agent.uuid,
				owner: agent.owner || '—',
				actingUser: agent.actingUser || '—',
				lastRunAt: agent.lastRunAt
					? this.formatDate(agent.lastRunAt)
					: this.t('hermiq', 'Never'),
				capabilities: this.capabilitySummary(agent),
				reviewState: agent.reviewedAt
					? `${this.formatDate(agent.reviewedAt)} (${agent.reviewedBy})`
					: this.t('hermiq', 'Not yet reviewed'),
				reassignmentFlag: agent.reassignmentFlag === true,
			}))
		},
	},

	created() {
		this.loadAccessReview()
	},

	methods: {
		formatDate: dateOrDash,

		/**
		 * One-line capability summary for an access-review row: the tool
		 * allowlist plus whether RAG is enabled (agent-lifecycle-governance).
		 *
		 * @param {object} agent The access-review agent entry.
		 * @return {string} The summary line.
		 * @spec openspec/changes/archive/2026-09-06-multi-tenant-ops/tasks.md#task-3-2
		 */
		capabilitySummary(agent) {
			const tools = Array.isArray(agent.tools) ? agent.tools : []
			const toolsLabel =
				tools.length > 0 ? tools.join(', ') : this.t('hermiq', 'No tools')
			if (!agent.enableRag) {
				return toolsLabel
			}
			const mode = agent.ragSearchMode || this.t('hermiq', 'default')
			return `${toolsLabel} — ${this.t('hermiq', 'RAG')} (${mode})`
		},

		/**
		 * Load the organisation's periodic access-review list (agent-lifecycle-governance).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-09-06-multi-tenant-ops/tasks.md#task-3-2
		 */
		async loadAccessReview() {
			this.reviewLoading = true
			this.reviewError = ''
			try {
				const data = await getAccessReview()
				this.reviewAgents = Array.isArray(data.agents) ? data.agents : []
				this.reviewAgents.forEach((agent) => {
					if (!(agent.uuid in this.reassignDrafts)) {
						this.reassignDrafts[agent.uuid] = ''
					}
				})
			} catch (e) {
				this.reviewError =
					e?.response?.data?.error
					|| e?.message
					|| this.t('hermiq', 'Unknown error')
			} finally {
				this.reviewLoading = false
			}
		},

		/**
		 * Attest that an agent has been reviewed.
		 *
		 * @param {object} row The access-review row.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-09-06-multi-tenant-ops/tasks.md#task-3-2
		 */
		async markReviewed(row) {
			this.reviewBusyUuid = row.uuid
			try {
				await attestReviewed(row.uuid)
				showSuccess(this.t('hermiq', 'Agent marked as reviewed.'))
				await this.loadAccessReview()
			} catch (e) {
				showError(
					e?.response?.data?.error
						|| this.t('hermiq', 'Could not record the review.'),
				)
			} finally {
				this.reviewBusyUuid = ''
			}
		},

		/**
		 * Reassign a flagged agent's acting user to the drafted target user id.
		 *
		 * @param {object} row The access-review row.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-09-06-multi-tenant-ops/tasks.md#task-3-2
		 */
		async reassign(row) {
			const target = (this.reassignDrafts[row.uuid] || '').trim()
			if (!target) {
				return
			}
			this.reviewBusyUuid = row.uuid
			try {
				await reassignAgent(row.uuid, target)
				showSuccess(this.t('hermiq', 'Agent reassigned.'))
				this.reassignDrafts[row.uuid] = ''
				await this.loadAccessReview()
			} catch (e) {
				showError(
					e?.response?.data?.error
						|| this.t('hermiq', 'Could not reassign the agent.'),
				)
			} finally {
				this.reviewBusyUuid = ''
			}
		},
	},
}
</script>

<style scoped>
.tenant-ops-review__review-actions {
	display: flex;
	align-items: center;
	gap: 8px;
	flex-wrap: wrap;
}

.tenant-ops-review__reassign-input {
	max-width: 180px;
}

.tenant-ops-review__card-warn {
	color: var(--color-warning);
	font-weight: 600;
}

.tenant-ops-review__note {
	color: var(--color-text-maxcontrast);
	font-size: 13px;
	margin: 4px 0 12px;
}

.tenant-ops-review__subhead {
	font-size: 16px;
	font-weight: 600;
	margin: 0 0 8px;
}
</style>

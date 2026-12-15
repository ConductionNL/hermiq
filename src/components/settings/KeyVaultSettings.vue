<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  KeyVaultSettings: the Key vault card on the General tab (board HmAdmin,
  admin-settings-tabs 1.9). One row per broker credential of the active
  organisation in OpenRegister (no personal keys on the admin page): the key, its provider,
  what it applies to, what in Hermiq uses it, when it last changed, and Rotate.
  Add key opens the library's credential manager.

  Names and providers come from OpenRegister's credential API, which answers
  metadata only; Hermiq adds uuids and counts (where each key is used). No
  secret ever reaches this card, and a rotation sends the new one straight to
  OpenRegister's vault.

  All strings via t(); server data comes from admin-gated APIs.

  @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.9
-->
<template>
	<div class="key-vault">
		<NcNoteCard v-if="error" type="warning" :heading="t('hermiq', 'Key vault')">
			{{ error }}
		</NcNoteCard>

		<NcLoadingIcon v-if="loading" :size="24" />

		<p
			v-else-if="rows.length === 0 && !error"
			class="key-vault__empty"
			data-testid="key-vault-empty">
			{{ t('hermiq', 'No keys in the vault yet.') }}
		</p>

		<table
			v-else-if="rows.length > 0"
			class="key-vault__table"
			data-testid="key-vault-table">
			<thead>
				<tr>
					<th scope="col">
						{{ t('hermiq', 'Key') }}
					</th>
					<th scope="col">
						{{ t('hermiq', 'Provider') }}
					</th>
					<th scope="col">
						{{ t('hermiq', 'Applies to') }}
					</th>
					<th scope="col">
						{{ t('hermiq', 'Used by') }}
					</th>
					<th scope="col">
						{{ t('hermiq', 'Last rotated') }}
					</th>
					<th scope="col">
						{{ t('hermiq', 'Actions') }}
					</th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="row in rows" :key="row.id" data-testid="key-vault-row">
					<td class="key-vault__name">
						<strong>{{ row.name }}</strong>
					</td>
					<td>{{ providerLabel(row.provider) }}</td>
					<td>{{ appliesToLabel(row.appliesTo) }}</td>
					<td>{{ usedBy(row) }}</td>
					<td>{{ changedLabel(row.changed) }}</td>
					<td>
						<NcButton
							:aria-label="
								t('hermiq', 'Rotate {name}', { name: row.name })
							"
							data-testid="key-vault-rotate"
							@click="openRotate(row)">
							{{ t('hermiq', 'Rotate') }}
						</NcButton>
					</td>
				</tr>
			</tbody>
		</table>

		<NcButton data-testid="key-vault-add" @click="showManage = true">
			<template #icon>
				<Plus :size="20" />
			</template>
			{{ t('hermiq', 'Add key') }}
		</NcButton>

		<KeyRotateModal
			:show="rotating !== null"
			:keyId="rotating ? rotating.id : ''"
			:keyName="rotating ? rotating.name : ''"
			@close="rotating = null"
			@rotated="load" />
		<KeyVaultManageModal
			:show="showManage"
			:appCredentials="appCredentials"
			@close="onManageClosed" />
	</div>
</template>

<script>
import { NcButton, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import KeyRotateModal from '../../modals/KeyRotateModal.vue'
import KeyVaultManageModal from '../../modals/KeyVaultManageModal.vue'
import { loadVaultRows, providerTitle, usedByText } from './keyVault.js'

export default {
	name: 'KeyVaultSettings',

	components: {
		KeyRotateModal,
		KeyVaultManageModal,
		NcButton,
		NcLoadingIcon,
		NcNoteCard,
		Plus,
	},

	props: {
		/** The manifest's `credentials[]`, handed to the credential manager. */
		appCredentials: {
			type: Array,
			default: () => [],
		},
	},

	data() {
		return {
			rows: [],
			loading: true,
			error: '',
			rotating: null,
			showManage: false,
		}
	},

	mounted() {
		this.load()
	},

	methods: {
		/**
		 * Read the rows; a failure shows OpenRegister as the source.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.9
		 */
		async load() {
			this.loading = true
			this.error = ''
			try {
				this.rows = await loadVaultRows()
			} catch {
				this.rows = []
				this.error = this.t(
					'hermiq',
					'The keys are kept by OpenRegister and could not be read here.',
				)
			} finally {
				this.loading = false
			}
		},

		/**
		 * Open Rotate for a row.
		 *
		 * @param {object} row The row.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.9
		 */
		openRotate(row) {
			this.rotating = row
		},

		/**
		 * Close the manager and read the rows again, since a key may have been added or removed.
		 *
		 * @return {void}
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.9
		 */
		onManageClosed() {
			this.showManage = false
			this.load()
		},

		/**
		 * The provider column.
		 *
		 * @param {string} provider The provider identifier.
		 * @return {string} The name.
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.9
		 */
		providerLabel(provider) {
			return providerTitle(provider)
		},

		/**
		 * The "Applies to" column.
		 *
		 * @param {string} appliesTo instance | organisation | personal.
		 * @return {string} The label.
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.9
		 */
		appliesToLabel(appliesTo) {
			if (appliesTo === 'instance') {
				return this.t('hermiq', 'Instance')
			}
			if (appliesTo === 'organisation') {
				return this.t('hermiq', 'Organisation')
			}
			return this.t('hermiq', 'Personal')
		},

		/**
		 * The "Used by" column.
		 *
		 * @param {object} row The row.
		 * @return {string} The text.
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.9
		 */
		usedBy(row) {
			return usedByText(row, this.t, this.n)
		},

		/**
		 * The "Last rotated" column: a short date, or a dash when unknown.
		 *
		 * @param {string} changed An ISO time.
		 * @return {string} The date.
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.9
		 */
		changedLabel(changed) {
			const date = changed ? new Date(changed) : null
			if (date === null || Number.isNaN(date.getTime())) {
				return '–'
			}
			return date.toLocaleDateString(undefined, {
				day: 'numeric',
				month: 'short',
				year: 'numeric',
			})
		},
	},
}
</script>

<style scoped>
.key-vault__name strong {
	/* HmAdmin draws the key name semibold, not bold. */
	font-weight: 600;
}

.key-vault {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 12px;
}

.key-vault__empty {
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.key-vault__table {
	width: 100%;
	border-collapse: collapse;
}

.key-vault__table th,
.key-vault__table td {
	padding: 8px 12px 8px 0;
	text-align: start;
	border-bottom: 1px solid var(--color-border);
}

.key-vault__table th {
	color: var(--color-text-maxcontrast);
	font-weight: normal;
}
</style>

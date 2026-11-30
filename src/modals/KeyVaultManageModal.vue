<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  KeyVaultManageModal: "Add key" on the General tab's Key vault card (board
  HmAdmin, admin-settings-tabs 1.9). It opens nextcloud-vue's CnCredentials for
  the organisation, which holds the add wizard (provider, name, secret, the apps
  that may use it) and the share and delete actions, so the card stays the
  board's table and the management stays the library's.

  @spec openspec/changes/admin-settings-tabs/tasks.md#task-1.9
-->
<template>
	<NcModal
		:show="show"
		size="large"
		:name="t('hermiq', 'Key vault')"
		@close="$emit('close')">
		<div class="key-vault-manage">
			<h2 class="key-vault-manage__title">
				{{ t('hermiq', 'Key vault') }}
			</h2>
			<CnCredentials
				scope="organisation"
				appId="hermiq"
				:appName="t('hermiq', 'Hermiq')"
				:appCredentials="appCredentials" />
		</div>
	</NcModal>
</template>

<script>
import { CnCredentials } from '@conduction/nextcloud-vue'
import { NcModal } from '@nextcloud/vue'

export default {
	name: 'KeyVaultManageModal',

	components: {
		CnCredentials,
		NcModal,
	},

	props: {
		/** Whether the modal is open. */
		show: {
			type: Boolean,
			default: false,
		},

		/** The manifest's `credentials[]`: the providers Hermiq reaches through the broker. */
		appCredentials: {
			type: Array,
			default: () => [],
		},
	},

	emits: ['close'],
}
</script>

<style scoped>
.key-vault-manage {
	padding: 20px;
}

.key-vault-manage__title {
	margin: 0 0 12px;
	font-size: 20px;
}
</style>

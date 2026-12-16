<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  KeyRotateModal: Rotate on a row of the General tab's Key vault card (board
  HmAdmin, admin-settings-tabs 1.9). The new secret goes once to OpenRegister's
  vault (PUT /api/credentials/{id} with `secret`); OpenRegister checks that the
  admin may manage the credential. The field is emptied on close, so the secret
  is never kept in the page.

  @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.9
-->
<template>
	<CnDialog
		:open="show"
		size="small"
		:name="t('hermiq', 'Rotate {name}', { name: keyName })"
		@closing="close">
		<div class="key-rotate">
			<p class="key-rotate__hint">
				{{
					t(
						'hermiq',
						'Paste the new secret from the provider. It is stored encrypted in the key vault and replaces the old one for every agent and provider that uses this key.',
					)
				}}
			</p>

			<NcNoteCard v-if="error" type="error">
				{{ error }}
			</NcNoteCard>

			<NcPasswordField
				v-model="secret"
				:label="t('hermiq', 'New secret')"
				:disabled="busy"
				autocomplete="new-password"
				data-testid="key-rotate-secret" />
		</div>
		<template #actions>
			<NcButton :disabled="busy" @click="close">
				{{ t('hermiq', 'Cancel') }}
			</NcButton>
			<NcButton
				variant="primary"
				:disabled="busy || secret.trim() === ''"
				data-testid="key-rotate-save"
				@click="save">
				{{ t('hermiq', 'Rotate') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import { NcButton, NcNoteCard, NcPasswordField } from '@nextcloud/vue'
import { rotateSecret } from '../components/settings/keyVault.js'

export default {
	name: 'KeyRotateModal',

	components: {
		NcButton,
		CnDialog,
		NcNoteCard,
		NcPasswordField,
	},

	props: {
		/** Whether the modal is open. */
		show: {
			type: Boolean,
			default: false,
		},

		/** The credential uuid to rotate. */
		keyId: {
			type: String,
			default: '',
		},

		/** The credential's name, for the title. */
		keyName: {
			type: String,
			default: '',
		},
	},

	emits: ['close', 'rotated'],

	data() {
		return {
			secret: '',
			busy: false,
			error: '',
		}
	},

	methods: {
		/**
		 * Close and forget what was typed.
		 *
		 * @return {void}
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.9
		 */
		close() {
			this.secret = ''
			this.error = ''
			this.$emit('close')
		},

		/**
		 * Send the new secret to OpenRegister's vault; OpenRegister's message shows on failure.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-12-06-admin-settings-tabs/tasks.md#task-1.9
		 */
		async save() {
			this.busy = true
			this.error = ''
			try {
				await rotateSecret(this.keyId, this.secret.trim())
				this.secret = ''
				this.$emit('rotated', this.keyId)
				this.$emit('close')
			} catch (e) {
				this.error =
					e?.response?.data?.message
					|| this.t('hermiq', 'The key could not be rotated.')
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.key-rotate {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 20px;
}

.key-rotate__hint {
	margin: 0;
	color: var(--color-text-maxcontrast);
}
</style>

<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  SessionRenameModal — rename a chat session (agent-engine-port
  task 5.1; OR rendered this inline in ChatIndex.vue, hermiq's modal-isolation
  gate requires an own file).

  Persists via PATCH /apps/hermiq/api/sessions/{uuid} (only `title` is
  writable server-side) and emits `saved` with the updated session.
-->
<template>
	<CnDialog
		:open="show"
		size="small"
		:name="t('hermiq', 'Rename session')"
		@closing="$emit('close')">
		<div class="session-rename">
			<NcNoteCard v-if="error" type="error">
				{{ error }}
			</NcNoteCard>

			<NcTextField
				v-model="title"
				:label="t('hermiq', 'Session title')"
				:placeholder="t('hermiq', 'New session')" />
		</div>
		<template #actions>
			<NcButton :disabled="saving" @click="$emit('close')">
				{{ t('hermiq', 'Cancel') }}
			</NcButton>
			<NcButton
				variant="primary"
				:disabled="saving || !title.trim()"
				@click="save">
				<template v-if="saving" #icon>
					<NcLoadingIcon :size="20" />
				</template>
				{{ t('hermiq', 'Save') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import {
	NcButton,
	NcLoadingIcon,
	NcNoteCard,
	NcTextField,
} from '@nextcloud/vue'
import { renameSession } from '../api/chat.js'

export default {
	name: 'SessionRenameModal',

	components: {
		NcButton,
		NcLoadingIcon,
		CnDialog,
		NcNoteCard,
		NcTextField,
	},

	props: {
		/** Whether the modal is visible. */
		show: {
			type: Boolean,
			default: false,
		},

		/** The session being renamed. */
		session: {
			type: Object,
			default: null,
		},
	},

	emits: ['close', 'saved'],

	data() {
		return {
			title: '',
			saving: false,
			error: '',
		}
	},

	watch: {
		/**
		 * Clear a previous error when the modal opens.
		 *
		 * @param {boolean} open Whether the modal is now shown.
		 * @spec openspec/specs/session-surface/spec.md#requirement-the-application-must-use-one-word-for-a-session
		 */
		show(open) {
			if (open) {
				this.error = ''
				this.title = this.session?.title || ''
			}
		},
	},

	methods: {
		/**
		 * Persist the new title and notify the parent.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/session-surface/spec.md#requirement-the-application-must-use-one-word-for-a-session
		 */
		async save() {
			if (!this.session?.uuid || !this.title.trim()) {
				return
			}
			this.saving = true
			this.error = ''
			try {
				const updated = await renameSession(
					this.session.uuid,
					this.title.trim(),
				)
				this.$emit('saved', updated)
				this.$emit('close')
			} catch (e) {
				this.error =
					e?.response?.data?.message
					|| e?.message
					|| this.t('hermiq', 'Unknown error')
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.session-rename {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 20px;
}
</style>

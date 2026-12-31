/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * A form dialog's save step: run the save, emit `saved` and `close` on success,
 * keep the dialog open with the error otherwise. The component provides the
 * `saving` and `error` data fields.
 */

import { errorMessage } from '../utils/errorMessage.js'

export const saveAndClose = {
	methods: {
		/**
		 * Run one save and close the dialog when it succeeded.
		 *
		 * @param {() => Promise<object|null>} work Returns (a promise of) the saved object; `null` means it was refused.
		 * @param {() => string} [refused] Returns the message for a `null` result; omit when `work` throws instead.
		 * @return {Promise<void>}
		 * @spec exclude Shared save plumbing of the form dialogs; each dialog's spec covers its save.
		 */
		async saveAndClose(work, refused) {
			this.saving = true
			this.error = ''
			try {
				const saved = await work()
				if (saved === null && refused) {
					this.error = refused()
					return
				}
				this.$emit('saved', saved)
				this.$emit('close')
			} catch (e) {
				this.error = errorMessage(e, this.t('hermiq', 'Unknown error'))
			} finally {
				this.saving = false
			}
		},
	},
}

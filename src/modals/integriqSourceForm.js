/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The form state the computer target and remote agent modals share: a
 * `form.source` chosen from the integriq sources, read through the
 * component's own `fetchSources()`, and a save that shows its refusal in
 * place. The component provides `form`, `canSave`, `fetchSources()` and
 * `saveForm()`, and may override `saveErrorOf(e)`. A successful save emits
 * `saved` with the result, then `close`.
 */

import { errorMessage } from '../utils/errorMessage.js'

export const integriqSourceForm = {
	data() {
		return {
			sources: [],
			loadingSources: false,
			saving: false,
			error: '',
		}
	},

	computed: {
		/**
		 * The chosen source as a select option, kept in step with `form.source`.
		 *
		 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-an-admin-registers-a-machine-reached-only-through-integriq-req-computer-001
		 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/remote-agents/spec.md#requirement-an-admin-registers-a-remote-agent-through-an-integriq-source-req-a2a-001
		 */
		selectedSource: {
			/**
			 * The option whose id is `form.source`.
			 *
			 * @return {object|null} The option, or null when none is chosen.
			 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-an-admin-registers-a-machine-reached-only-through-integriq-req-computer-001
			 */
			get() {
				return (
					this.sources.find((source) => source.id === this.form.source)
					?? null
				)
			},

			/**
			 * Store the chosen option's id as the source.
			 *
			 * @param {object|null} option The chosen option.
			 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-an-admin-registers-a-machine-reached-only-through-integriq-req-computer-001
			 */
			set(option) {
				this.form.source = option?.id ?? ''
			},
		},
	},

	methods: {
		/**
		 * Read the integriq sources to choose from.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-an-admin-registers-a-machine-reached-only-through-integriq-req-computer-001
		 */
		async loadSources() {
			this.loadingSources = true
			try {
				this.sources = await this.fetchSources()
			} catch (e) {
				this.error = errorMessage(
					e,
					this.t('hermiq', 'The integriq sources could not be read.'),
				)
			} finally {
				this.loadingSources = false
			}
		},

		/**
		 * The message to show for a refused save.
		 *
		 * @param {unknown} e The error the save threw.
		 * @return {string} The message.
		 * @spec exclude Default refusal text; the component may override it.
		 */
		saveErrorOf(e) {
			return errorMessage(e, this.t('hermiq', 'Unknown error'))
		},

		/**
		 * Save the form and hand the result to the parent.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/tools-browser-and-computer-use/specs/computer-use/spec.md#requirement-an-admin-registers-a-machine-reached-only-through-integriq-req-computer-001
		 * @spec openspec/changes/archive/2026-11-25-flows-hand-off-and-wait/specs/remote-agents/spec.md#requirement-an-admin-registers-a-remote-agent-through-an-integriq-source-req-a2a-001
		 */
		async submit() {
			if (!this.canSave) {
				return
			}
			this.saving = true
			this.error = ''
			try {
				const saved = await this.saveForm()
				this.$emit('saved', saved)
				this.$emit('close')
			} catch (e) {
				this.error = this.saveErrorOf(e)
			} finally {
				this.saving = false
			}
		},
	},
}

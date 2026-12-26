<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  GithubPublishDialog — the one "Publish to GitHub" dialog behind
  AgentTemplatePublishModal and SkillGithubPublishModal. Those two wrappers
  supply the dialog title, the repository placeholder and the `publish`
  function for their own guarded endpoint; this component owns the form
  (owner, repository, visibility, broker credential) through the shared
  githubPublishForm mixin. The GitHub token never reaches Hermiq.

  Emits `close` and `published` (with the created repository URL).

  @spec openspec/specs/agent-template-github-store/spec.md#requirement-the-system-must-let-a-template-owner-publish-it-to-a-new-tagged-github-repository
  @spec openspec/specs/skills-marketplace/spec.md#requirement-a-skill-can-be-published-to-a-tagged-github-repository-as-the-primary-path
-->
<template>
	<CnDialog :name="title" @closing="$emit('close')">
		<div class="github-publish-dialog">
			<NcNoteCard v-if="publishError" type="error">
				{{ publishError }}
			</NcNoteCard>
			<NcTextField
				v-model="form.owner"
				:label="t('hermiq', 'Owner')"
				:placeholder="t('hermiq', 'e.g. acme-council')" />
			<NcTextField
				v-model="form.repo"
				:label="t('hermiq', 'Repository name')"
				:placeholder="repoPlaceholder" />
			<NcSelect
				v-model="visibility"
				:options="visibilityOptions"
				:inputLabel="t('hermiq', 'Visibility')"
				:clearable="false"
				label="label"
				trackBy="value" />
			<NcSelect
				v-model="credential"
				:options="githubCredentials"
				:inputLabel="t('hermiq', 'GitHub credential')"
				:loading="loadingCredentials"
				:placeholder="t('hermiq', 'Select a credential')"
				label="label" />
			<p
				v-if="!loadingCredentials && githubCredentials.length === 0"
				class="github-publish-dialog__hint">
				{{
					t(
						'hermiq',
						'No GitHub credential yet. Add a personal one under your Personal settings, or ask an organisation admin to add one under the Hermiq admin settings, then reopen this dialog.',
					)
				}}
			</p>
			<NcButton
				variant="primary"
				:disabled="publishing || !canPublish"
				@click="doPublish">
				{{
					publishing ? t('hermiq', 'Publishing…') : t('hermiq', 'Publish')
				}}
			</NcButton>
		</div>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import { NcButton, NcNoteCard, NcSelect, NcTextField } from '@nextcloud/vue'
import { githubPublishForm } from './githubPublishForm.js'

export default {
	name: 'GithubPublishDialog',

	components: {
		NcButton,
		CnDialog,
		NcNoteCard,
		NcSelect,
		NcTextField,
	},

	mixins: [githubPublishForm],

	props: {
		/** The dialog title, already translated. */
		title: {
			type: String,
			required: true,
		},

		/** The repository name placeholder, already translated. */
		repoPlaceholder: {
			type: String,
			required: true,
		},

		/**
		 * Sends `{ owner, repo, visibility, credentialId }` to the caller's
		 * guarded publish endpoint and resolves to its result (with `repoUrl`).
		 */
		publish: {
			type: Function,
			required: true,
		},
	},

	emits: ['close', 'published'],

	methods: {
		/**
		 * The githubPublishForm hook: delegate to the caller's endpoint.
		 *
		 * @param {object} payload The owner, repo, visibility and credentialId.
		 * @return {Promise<object>} The endpoint's result, with `repoUrl`.
		 */
		publishToGithub(payload) {
			return this.publish(payload)
		},
	},
}
</script>

<style scoped>
.github-publish-dialog {
	padding: 20px;
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.github-publish-dialog__hint {
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
	margin: -4px 0 0;
}
</style>

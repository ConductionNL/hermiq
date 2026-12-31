<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  SkillGithubPublishModal — the "Publish to GitHub" form opened from the
  Skills catalog row actions (hermiq-github-store). Own file per the
  modal-isolation rule; imported by SkillRowActions.vue.

  A form (owner/repo/visibility/credential) that calls the guarded
  `github/publish` endpoint — the PRIMARY skill-publish path. A broker
  `credentialId` is required; the GitHub token never reaches Hermiq —
  the form is GithubPublishDialog, shared with AgentTemplatePublishModal. Emits
  `published` with the endpoint's `repoUrl` so the parent shows the notice
  and refreshes the list.

  @spec openspec/specs/skills-marketplace/spec.md#requirement-a-skill-can-be-published-to-a-tagged-github-repository-as-the-primary-path
-->
<template>
	<GithubPublishDialog
		:title="t('hermiq', 'Publish skill to GitHub')"
		:repoPlaceholder="t('hermiq', 'e.g. demo-skill')"
		:publish="publishToGithub"
		@close="$emit('close')"
		@published="$emit('published', $event)" />
</template>

<script>
import GithubPublishDialog from './GithubPublishDialog.vue'
import { publishSkillToGithub } from '../api/skills.js'

export default {
	name: 'SkillGithubPublishModal',

	components: {
		GithubPublishDialog,
	},

	props: {
		/** The skill uuid the publish applies to. */
		skillId: {
			type: String,
			required: true,
		},
	},

	emits: ['close', 'published'],

	methods: {
		/**
		 * Publish this skill to a new GitHub repository tagged
		 * `topic:hermiq-skill` (hermiq-github-store — the primary publish
		 * path). A broker `github` credential is required — the GitHub token
		 * never reaches Hermiq.
		 *
		 * @spec openspec/specs/skills-marketplace/spec.md#requirement-a-skill-can-be-published-to-a-tagged-github-repository-as-the-primary-path
		 *
		 * @param {object} payload The owner, repo, visibility and credentialId.
		 * @return {Promise<object>} The endpoint's result, with `repoUrl`.
		 */
		publishToGithub(payload) {
			return publishSkillToGithub(this.skillId, payload)
		},
	},
}
</script>

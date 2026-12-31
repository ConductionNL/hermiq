<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  AgentTemplatePublishModal — the "Publish to GitHub" form for an active
  AgentTemplate. Own file per the modal-isolation rule (gate-13); imported by
  AgentTemplateRowActions.vue, where it used to be written inline.

  The form itself (and the credential picker) is GithubPublishDialog, shared
  with SkillGithubPublishModal; this wrapper supplies the title, placeholder
  and the template's publish call. A broker `credentialId` is required and the GitHub token never
  reaches Hermiq — the publish call goes to the guarded `publish-github`
  endpoint, which resolves the credential through OpenRegister's broker.

  Emits `published` with the created repository URL so the parent can show the
  notice and refresh the list; the parent owns both, because both outlive this
  component.

  @spec openspec/specs/agent-template-github-store/spec.md#requirement-the-system-must-let-a-template-owner-publish-it-to-a-new-tagged-github-repository
-->
<template>
	<GithubPublishDialog
		:title="t('hermiq', 'Publish to GitHub')"
		:repoPlaceholder="t('hermiq', 'e.g. morning-briefing-template')"
		:publish="publishToGithub"
		@close="$emit('close')"
		@published="$emit('published', $event)" />
</template>

<script>
import GithubPublishDialog from './GithubPublishDialog.vue'
import { publishAgentTemplateToGithub } from '../api/agentTemplates.js'

export default {
	name: 'AgentTemplatePublishModal',

	components: {
		GithubPublishDialog,
	},

	props: {
		/** The uuid of the template being published. */
		templateId: {
			type: String,
			required: true,
		},
	},

	emits: ['close', 'published'],

	methods: {
		/**
		 * Publish this template to a new GitHub repository tagged
		 * `topic:hermiq-agent-template`. A broker `github` credential is
		 * required — the GitHub token never reaches Hermiq.
		 *
		 * @spec openspec/specs/agent-template-github-store/spec.md#requirement-the-system-must-let-a-template-owner-publish-it-to-a-new-tagged-github-repository
		 *
		 * @param {object} payload The owner, repo, visibility and credentialId.
		 * @return {Promise<object>} The endpoint's result, with `repoUrl`.
		 */
		publishToGithub(payload) {
			return publishAgentTemplateToGithub(this.templateId, payload)
		},
	},
}
</script>

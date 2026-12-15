<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- Copyright (C) 2026 Conduction B.V. -->

<!--
  AgentFormModal — create or edit an agent (agent-management-ui, extended by
  agent-engine-port, sub-agent-delegation).

  Own file per ADR-004 modal-isolation. Since agent-engine-schemas an Agent is
  a plain OR object in the hermiq register, so the modal persists via the
  createObjectStore agent store (src/store/store.js), not a bespoke resource
  helper (agent-engine-port task 5.2). On edit the existing agent payload is
  merged under the form fields so schema fields this form does not surface
  (views, quotas, …) survive the PUT.

  Fields cover what the ported engine actually reads (OR EditAgent parity where
  it matters): identity (name, description, icon), LLM config (provider, model,
  prompt, temperature, maxTokens), the tool whitelist (empty = every tool
  allowed, ADR-035), the delegation allowlist (empty = may delegate to no one,
  sub-agent-delegation default-deny), and RAG settings (enableRag,
  ragNumSources, searchFiles, searchObjects). Every NcSelect carries an
  `inputLabel` for the nc-input-labels accessibility gate (WCAG 2.1 AA).

  The people and group pickers (sharing, service account, file owners) keep
  their option list inside the dialog (`appendToBody` false). Appended to
  the page body, the list sat outside the modal's focus trap and outside its
  aria-modal subtree, so screen readers could not reach the options and the
  keyboard lost them (WCAG 2.2 AA 2.1.1, 4.1.2).

  Icon (agent-icon-picker): a Material Design Icon name (e.g. "Creation"),
  picked via the shared `CnIconPicker` in searchable+clearable mode (the full
  MDI range via @mdi/js, not the small curated dashboard-widget icon set) —
  matching the Agent schema's `icon` property description. Empty clears back
  to the default agent icon.

  @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
  @spec openspec/changes/archive/2026-09-06-agent-engine-port/tasks.md#task-5-2
  @spec openspec/changes/archive/2026-09-06-agent-management-ui/specs/agent-management-ui/spec.md
  @spec openspec/specs/agent-management-ui/spec.md#requirement-agent-detail-manages-the-delegation-allowlist-in-place-mvp
  @spec openspec/specs/retrieval-scope/spec.md#requirement-an-owner-can-limit-file-retrieval-by-owner-file-name-and-modified-date-req-rscope-001
  @spec openspec/specs/retrieval-scope/spec.md#requirement-an-agent-in-validated-mode-refuses-without-asking-the-model-when-nothing-validated-matches-req-rscope-003
-->
<template>
	<CnDialog :open="show" size="normal" :name="heading" @closing="handleClose">
		<div class="agent-form">
			<NcNoteCard
				v-if="error"
				type="error"
				:heading="t('hermiq', 'Could not save agent')">
				{{ error }}
			</NcNoteCard>

			<!-- 🔴 THE FIELDS DO NOT EXIST UNTIL THE AGENT THEY EDIT DOES.
			     On AgentDetail's "Edit agent" action there is no `agent` prop, so
			     the modal self-fetches from the route id — and it was rendering the
			     editable, BLANK form for the whole of that round trip. Two things
			     went wrong in that window, both silently:

			       1. Anything the user changed was thrown away. `resetForm()` runs
			          when the fetch resolves and REPLACES `this.form` wholesale, so
			          a picker set a moment earlier reverted with no message. Caught
			          by speech-services.spec.ts, which set Dictation to "On this
			          instance", saved, and read back `auto` — a wrong stored value,
			          which reads as a broken save path and was not one. Measured:
			          waiting 5s before touching the picker made the same steps
			          store `local` every time.
			       2. An existing agent showed empty fields, so the form said the
			          agent had no name for as long as the fetch took.

			     Rendering nothing until it is seeded fixes both. Create mode is
			     unaffected: with no route id `loadRouteAgent()` returns without
			     awaiting anything, so the flag is never true long enough to see. -->
			<div v-if="loadingAgent" class="agent-form__loading">
				<NcLoadingIcon :size="32" />
				<p>{{ t('hermiq', 'Loading the agent…') }}</p>
			</div>

			<template v-else>
				<!-- agents-plain-language-builder: the draft check's findings for the schedule. -->
				<NcNoteCard
					v-for="(finding, index) in draftFindingsFor('schedule')"
					:key="`schedule-${index}`"
					type="warning"
					data-testid="agent-form-finding-schedule">
					{{ findingText(finding) }}
				</NcNoteCard>
				<!-- Vue 3 / @nextcloud/vue 9: v-model (modelValue) — the old Vue-2
			     `:value.sync` modifier is silently IGNORED by the Vue 3 compiler,
			     leaving a one-way binding: typing never reached form.name and the
			     Save button stayed disabled forever. -->
				<NcTextField
					v-model="form.name"
					:label="t('hermiq', 'Name')"
					:placeholder="t('hermiq', 'Morning briefing')"
					required />

				<NcTextField
					v-model="form.description"
					:label="t('hermiq', 'Description')"
					:placeholder="t('hermiq', 'What does this agent do?')" />

				<!-- Who can use this agent (agents-sharing-and-catalog-columns): three
			     choices over isPrivate, invitedUsers and groups. -->
				<fieldset class="agent-form__field" data-testid="agent-form-sharing">
					<legend>{{ t('hermiq', 'Who can use this agent') }}</legend>
					<NcCheckboxRadioSwitch
						v-model="form.sharing"
						type="radio"
						name="agent-sharing"
						value="only-me">
						{{ t('hermiq', 'Only me') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch
						v-model="form.sharing"
						type="radio"
						name="agent-sharing"
						value="people-and-groups">
						{{ t('hermiq', 'People and groups I choose') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch
						v-model="form.sharing"
						type="radio"
						name="agent-sharing"
						value="organisation">
						{{ t('hermiq', 'Everyone in my organisation') }}
					</NcCheckboxRadioSwitch>
					<template v-if="form.sharing === 'people-and-groups'">
						<NcSelect
							v-model="form.invitedUsers"
							data-testid="agent-form-sharing-people"
							:appendToBody="false"
							:inputLabel="t('hermiq', 'People')"
							:options="peopleOptions"
							:multiple="true"
							:filterable="false"
							label="label"
							trackBy="value"
							@search="onSearchPeople" />
						<NcSelect
							v-model="form.groups"
							data-testid="agent-form-sharing-groups"
							:appendToBody="false"
							:inputLabel="t('hermiq', 'Groups')"
							:options="groupOptions"
							:multiple="true"
							:filterable="false"
							label="label"
							trackBy="value"
							@search="onSearchGroups" />
						<p
							v-for="(finding, index) in draftFindingsFor('groups')"
							:key="`groups-${index}`"
							class="agent-form__finding"
							data-testid="agent-form-finding-groups">
							{{ findingText(finding) }}
						</p>
					</template>
				</fieldset>

				<!-- Whose rights the agent works with (agent-acting-identity-picker):
			     two choices over the one field actingUser. Naming an account needs
			     agent.set-acting-user; the server refuses the write without it, the
			     page only says so up front. -->
				<fieldset class="agent-form__field" data-testid="agent-form-acting">
					<legend>
						{{ t('hermiq', 'On whose behalf the agent works') }}
					</legend>
					<NcCheckboxRadioSwitch
						v-model="form.actingChoice"
						type="radio"
						name="agent-acting"
						value="person">
						{{ t('hermiq', 'On behalf of the person who uses it') }}
					</NcCheckboxRadioSwitch>
					<p class="agent-form__hint">
						{{ t('hermiq', 'Sees only what that person may see.') }}
					</p>
					<NcCheckboxRadioSwitch
						v-model="form.actingChoice"
						type="radio"
						name="agent-acting"
						value="service-account"
						:disabled="!canSetActingUser">
						{{ t('hermiq', 'As its own service account') }}
					</NcCheckboxRadioSwitch>
					<p class="agent-form__hint">
						{{
							t(
								'hermiq',
								'For schedules with nobody behind the screen.',
							)
						}}
					</p>
					<p
						v-if="!canSetActingUser"
						class="agent-form__hint"
						data-testid="agent-form-acting-admin-only">
						{{
							t(
								'hermiq',
								'An administrator sets the account an agent works with.',
							)
						}}
					</p>
					<template v-if="form.actingChoice === 'service-account'">
						<NcSelect
							v-model="form.actingUser"
							data-testid="agent-form-acting-user"
							:appendToBody="false"
							:inputLabel="t('hermiq', 'Service account')"
							:options="actingUserOptions"
							:filterable="false"
							:disabled="!canSetActingUser"
							label="label"
							trackBy="value"
							@search="onSearchActingUsers" />
						<p
							v-if="actingUserUnresolved"
							class="agent-form__finding"
							role="alert"
							data-testid="agent-form-acting-unresolved">
							{{
								t(
									'hermiq',
									'The account {user} no longer exists or is disabled. Runs are refused until you choose another account or let the agent work on behalf of the person who uses it.',
									{ user: actingUserStatus.actingUser },
								)
							}}
						</p>
					</template>
				</fieldset>

				<!-- Icon (agent-icon-picker): a Material Design Icon name shown for this
			     agent in lists and on its detail page. Searchable over the full MDI
			     range (not the small curated dashboard set) since agent icons are
			     free-form (e.g. "Creation"); clearable — empty means the default
			     agent icon. -->
				<div class="agent-form__field">
					<label class="agent-form__icon-label">{{
						t('hermiq', 'Icon')
					}}</label>
					<!--
					BOTH sources. The picker offered MDI alone because this
					passed no `catalogues` at all — the library deliberately
					bundles no icon pack, so a consumer that names none gets the
					one it can lazy-load. OpenGemeenten is the set a Dutch
					municipal agent is actually named from ("Paspoort",
					"Afvalcontainer"), and it is CC0.
				-->
					<CnIconPicker
						v-model="form.icon"
						searchable
						clearable
						:sources="['mdi', 'opengemeenten']"
						:catalogues="iconCatalogues" />
				</div>

				<!-- Provider/Model are policy-filtered pickers (tenant-model-policy):
			     only the caller's effective policy's providers are offered, and the
			     model list is scoped to the chosen provider. An empty models list on
			     the policy means "any model" → free entry. -->
				<div class="agent-form__field">
					<NcSelect
						v-model="providerOption"
						:inputLabel="t('hermiq', 'Provider')"
						:options="providerOptions"
						:clearable="false"
						label="label"
						trackBy="value" />
				</div>

				<!--
				A DROPDOWN even with no tenant policy. The list is the policy's
				when one exists and the provider's known models otherwise —
				previously that second case was an empty text box, so an author
				had to type "claude-opus-4-8" from memory with nothing on screen
				saying what the provider serves.

				`taggable` because a provider ships new models faster than this
				app is released: an unlisted model is typed and accepted, so the
				list can never become the reason a new model cannot be used.
			-->
				<div class="agent-form__field">
					<NcSelect
						v-model="modelOption"
						:inputLabel="t('hermiq', 'Model')"
						:options="modelOptions"
						:clearable="false"
						:taggable="true"
						:createOption="(value) => ({ label: value, value })"
						label="label"
						trackBy="value" />
					<p class="agent-form__hint">
						{{ modelHint }}
					</p>
					<p
						v-for="(finding, index) in draftFindingsFor('model')"
						:key="`model-${index}`"
						class="agent-form__finding"
						data-testid="agent-form-finding-model">
						{{ findingText(finding) }}
					</p>
				</div>

				<!-- Several models per answer (models-several-models-per-turn): the
			     reference models are offered from the same policy-filtered lists as
			     the agent's own model; the server refuses one the policy does not
			     allow, and that refusal shows as the form's error. -->
				<EnsembleEditor
					v-model="form.ensemble"
					:providerOptions="providerOptions"
					:modelsFor="ensembleModelsFor" />

				<!-- The agent's own key per provider (operations-a-credential-per-agent).
			     Only a reference is stored; the broker keeps the secret. When the
			     pinned key cannot be used, the turn stops rather than use another. -->
				<fieldset class="agent-form__credentials">
					<legend>{{ t('hermiq', 'Credentials') }}</legend>
					<div
						v-for="provider in pinnableProviders"
						:key="provider"
						class="agent-form__field">
						<NcSelect
							:modelValue="pinOption(provider)"
							:options="pinOptions(provider)"
							:inputLabel="
								t('hermiq', 'Credential for {provider}', {
									provider,
								})
							"
							:placeholder="t('hermiq', 'The organisation default')"
							label="label"
							trackBy="value"
							@update:modelValue="pin(provider, $event)" />
					</div>
					<p class="agent-form__hint">
						{{
							t(
								'hermiq',
								'A credential chosen here is used for this agent only. If it cannot be used for a run, the run stops and says why; it never falls back to another key.',
							)
						}}
					</p>
				</fieldset>

				<NcTextArea
					ref="promptInput"
					v-model="form.prompt"
					:label="t('hermiq', 'System prompt')"
					:placeholder="t('hermiq', 'You are a helpful assistant…')"
					resize="vertical" />

				<!-- agents-instruction-variables: placeholders, a preview and the questions before a conversation. -->
				<PromptPlaceholderTools
					:agentId="effectiveAgent?.id || effectiveAgent?.uuid || ''"
					:prompt="form.prompt"
					:startFields="form.startFields"
					@insert="insertPlaceholderAtCursor" />
				<StartFieldsEditor v-model="form.startFields" />

				<div class="agent-form__row">
					<NcTextField
						v-model="form.temperature"
						data-testid="agent-form-temperature"
						type="number"
						min="0"
						max="2"
						step="0.1"
						:label="t('hermiq', 'Temperature (0–2)')"
						:error="!temperatureValid"
						:helperText="
							temperatureValid
								? ''
								: t(
										'hermiq',
										'The temperature must be between 0 and 2.',
									)
						"
						placeholder="0.7" />
					<NcTextField
						v-model="form.maxTokens"
						type="number"
						:label="t('hermiq', 'Max tokens per response')"
						placeholder="2048" />
				</div>

				<!-- agents-bound-to-their-app: the app this agent serves, and whether it
			     answers in that app's assistant (an organisation admin decides). -->
				<div class="agent-form__field">
					<NcSelect
						v-model="form.applicationSlug"
						data-testid="agent-form-app"
						:inputLabel="t('hermiq', 'App this agent serves')"
						:options="appChoices"
						:taggable="true"
						label="label"
						trackBy="value"
						:placeholder="t('hermiq', 'Only in Hermiq')" />
					<p class="agent-form__hint">
						{{
							t(
								'hermiq',
								"In that app, the assistant can answer with this agent and search the app's own data.",
							)
						}}
					</p>
				</div>
				<div
					v-if="isEdit() && appSlugOf(form.applicationSlug) !== ''"
					class="agent-form__field">
					<NcCheckboxRadioSwitch
						v-model="form.appAssistant"
						data-testid="agent-form-app-assistant"
						type="switch">
						{{ t('hermiq', "Answer in this app's assistant") }}
					</NcCheckboxRadioSwitch>
					<p class="agent-form__hint">
						{{
							t(
								'hermiq',
								'An admin of the organisation chooses this. One agent answers per app.',
							)
						}}
					</p>
				</div>

				<NcTextField
					v-model="form.maxToolCalls"
					data-testid="agent-form-max-tool-calls"
					type="number"
					min="1"
					max="100"
					:label="t('hermiq', 'Maximum tool calls per answer')"
					:helperText="
						t(
							'hermiq',
							'The agent stops after this many tool calls in one answer.',
						)
					"
					placeholder="10" />

				<!-- chat-how-an-answer-came-about D3: the owner chooses whether the model's
				     reasoning is asked for and shown next to the answer. -->
				<div class="agent-form__field">
					<NcCheckboxRadioSwitch
						v-model="form.showReasoning"
						type="switch"
						data-testid="agent-form-show-reasoning"
						:disabled="!reasoningAvailable">
						{{ t('hermiq', "Show the model's reasoning") }}
					</NcCheckboxRadioSwitch>
					<p
						class="agent-form__hint"
						data-testid="agent-form-show-reasoning-hint">
						{{
							reasoningAvailable
								? t(
										'hermiq',
										"The answer shows the model's own reasoning next to it. Reasoning costs tokens.",
									)
								: t(
										'hermiq',
										'This provider does not return reasoning',
									)
						}}
					</p>
				</div>

				<div class="agent-form__field">
					<NcSelect
						v-model="form.tools"
						:inputLabel="t('hermiq', 'Enabled tools')"
						:options="toolOptions"
						:loading="toolsLoading"
						:multiple="true"
						:closeOnSelect="false"
						label="label"
						trackBy="value"
						:placeholder="
							t('hermiq', 'Select tools the agent may use')
						" />
					<p class="agent-form__hint">
						{{
							t('hermiq', 'Leave empty to allow every available tool.')
						}}
					</p>
					<p
						v-for="(finding, index) in draftFindingsFor('tools')"
						:key="`tools-${index}`"
						class="agent-form__finding"
						data-testid="agent-form-finding-tools">
						{{ findingText(finding) }}
					</p>
				</div>

				<!-- sub-agent-delegation: which OTHER agents (same organisation) this
			     agent's own turns may hand a bounded sub-task to via
			     hermiq.delegateAgent. Defaults to none (default-deny); the agent
			     being edited is never offered as its own delegation target. -->
				<div class="agent-form__field">
					<NcSelect
						v-model="form.delegationAllowlist"
						:inputLabel="t('hermiq', 'Delegation allowlist')"
						:options="delegationAllowlistOptions"
						:loading="agentCatalogLoading"
						:multiple="true"
						:closeOnSelect="false"
						label="label"
						trackBy="value"
						:placeholder="
							t('hermiq', 'Select agents this agent may delegate to')
						" />
					<p class="agent-form__hint">
						{{
							t(
								'hermiq',
								'Leave empty to disallow delegation entirely (default).',
							)
						}}
					</p>
				</div>

				<!-- memory-knowledge-bases: the knowledge bases this agent searches per
			     question. Each person only gets passages from documents they may read. -->
				<div class="agent-form__field">
					<NcSelect
						v-model="form.knowledgeBaseRefs"
						:inputLabel="t('hermiq', 'Knowledge bases')"
						:options="knowledgeBaseOptions"
						:loading="knowledgeBasesLoading"
						:multiple="true"
						:keepOpen="true"
						label="label"
						trackBy="value"
						:placeholder="
							t('hermiq', 'Select knowledge bases this agent searches')
						" />
					<p class="agent-form__hint">
						{{
							t(
								'hermiq',
								'The agent searches these on every question. Each person only gets answers from documents they may read.',
							)
						}}
					</p>
				</div>

				<div class="agent-form__field">
					<!-- v9 NcCheckboxRadioSwitch is modelValue-based; the old
				     :checked/@update:checked pair no longer round-trips. -->
					<NcCheckboxRadioSwitch v-model="form.enableRag">
						{{ t('hermiq', 'Ground responses in your data (RAG)') }}
					</NcCheckboxRadioSwitch>
				</div>

				<template v-if="form.enableRag">
					<div class="agent-form__row">
						<NcCheckboxRadioSwitch v-model="form.searchObjects">
							{{ t('hermiq', 'Search in objects') }}
						</NcCheckboxRadioSwitch>
						<NcCheckboxRadioSwitch v-model="form.searchFiles">
							{{ t('hermiq', 'Search in files') }}
						</NcCheckboxRadioSwitch>
					</div>
					<NcTextField
						v-model="form.ragNumSources"
						type="number"
						:label="t('hermiq', 'Number of RAG sources')"
						placeholder="5" />

					<!-- File filters (memory-retrieval-scope D1): resolved per turn
					     through Nextcloud's file search as the person asking. -->
					<fieldset
						v-if="form.searchFiles"
						class="agent-form__field"
						data-testid="agent-form-file-filters">
						<legend>
							{{ t('hermiq', 'Which files the agent searches') }}
						</legend>
						<NcSelect
							v-model="form.fileOwnerUsers"
							data-testid="agent-form-file-owner-users"
							:appendToBody="false"
							:inputLabel="t('hermiq', 'Files owned by these people')"
							:options="peopleOptions"
							:multiple="true"
							:filterable="false"
							label="label"
							trackBy="value"
							@search="onSearchPeople" />
						<NcSelect
							v-model="form.fileOwnerGroups"
							data-testid="agent-form-file-owner-groups"
							:appendToBody="false"
							:inputLabel="
								t('hermiq', 'Files owned by members of these groups')
							"
							:options="groupOptions"
							:multiple="true"
							:filterable="false"
							label="label"
							trackBy="value"
							@search="onSearchGroups" />
						<NcTextField
							v-model="form.fileNamePattern"
							data-testid="agent-form-file-name-pattern"
							:label="t('hermiq', 'File name contains')"
							:helperText="
								t(
									'hermiq',
									'Use * for any text, for example besluit*.pdf.',
								)
							" />
						<div class="agent-form__row">
							<NcTextField
								v-model="form.fileModifiedAfter"
								type="date"
								data-testid="agent-form-file-modified-after"
								:label="t('hermiq', 'Modified on or after')" />
							<NcTextField
								v-model="form.fileModifiedBefore"
								type="date"
								data-testid="agent-form-file-modified-before"
								:label="t('hermiq', 'Modified before')" />
						</div>
						<p class="agent-form__hint">
							{{
								t(
									'hermiq',
									'Leave empty to search every file the person asking can read. Filters that match no file mean no file is searched.',
								)
							}}
						</p>
					</fieldset>

					<!-- Validated mode (memory-retrieval-scope D3): enforced by the
					     engine, not asked of the model. -->
					<div class="agent-form__field">
						<NcCheckboxRadioSwitch
							v-model="form.answerOnlyFromValidated"
							data-testid="agent-form-validated-mode">
							{{ t('hermiq', 'Answer only from validated documents') }}
						</NcCheckboxRadioSwitch>
						<p class="agent-form__hint">
							{{
								t(
									'hermiq',
									'Searches only files carrying the validated tag, no objects and no tools. When no validated passage is close enough, the agent gives the message below and the model is not asked.',
								)
							}}
						</p>
					</div>
					<template v-if="form.answerOnlyFromValidated">
						<NcTextField
							v-model="form.ragMinSimilarity"
							type="number"
							data-testid="agent-form-min-similarity"
							:label="t('hermiq', 'Minimum similarity (0 to 1)')"
							:placeholder="String(defaultMinSimilarity)" />
						<NcTextArea
							v-model="form.abstentionMessage"
							data-testid="agent-form-abstention-message"
							:label="
								t(
									'hermiq',
									'Answer when no validated document matches',
								)
							"
							:placeholder="
								t(
									'hermiq',
									'I cannot answer this from the validated documents. Contact the Klantcontactcentrum for help.',
								)
							" />
					</template>
				</template>

				<!-- Answer cache (models-prompt-and-answer-cache): opt-in, for turns without tools. -->
				<div class="agent-form__field">
					<NcCheckboxRadioSwitch v-model="form.answerCacheEnabled">
						{{ t('hermiq', 'Reuse answers to repeated questions') }}
					</NcCheckboxRadioSwitch>
					<p class="agent-form__hint">
						{{
							t(
								'hermiq',
								'Only for questions this agent answers without tools. Someone in your organisation who asks exactly the same gets the stored answer without a model call, marked as answered from cache.',
							)
						}}
					</p>
				</div>
				<template v-if="form.answerCacheEnabled">
					<NcTextField
						v-model="form.answerCacheDays"
						type="number"
						min="1"
						max="30"
						:label="t('hermiq', 'Keep answers for (days)')" />
					<div class="agent-form__field">
						<NcSelect
							v-model="answerCacheSimilarityOption"
							:options="answerCacheSimilarityOptions"
							:clearable="false"
							:disabled="!vectorSearchAvailable"
							label="label"
							:inputLabel="t('hermiq', 'Similar questions')" />
						<p v-if="!vectorSearchAvailable" class="agent-form__hint">
							{{
								t(
									'hermiq',
									'Similar questions are not matched: OpenRegister has no vector search here.',
								)
							}}
						</p>
						<p v-else-if="form.enableRag" class="agent-form__hint">
							{{
								t(
									'hermiq',
									'Questions of anyone in the organisation can only be matched while the agent does not search your data.',
								)
							}}
						</p>
					</div>
				</template>

				<!--
			  Speech (speech-services). The engine choice is a PRIVACY choice, so
			  the options say where the audio goes rather than naming an API —
			  the person configuring an agent for a case file cannot be expected
			  to know that "browser" means Google's servers in Chrome.
			-->
				<div class="agent-form__field">
					<NcSelect
						v-model="voiceInputEngineOption"
						:options="voiceEngineOptions"
						:clearable="false"
						label="label"
						:inputLabel="t('hermiq', 'Dictation (speech to text)')" />
					<p class="agent-form__hint">
						{{
							t(
								'hermiq',
								'Where this agent’s dictated audio is transcribed. “On this instance” never leaves the server and is slower; “browser” is instant and, in most browsers, sends the audio to the browser vendor.',
							)
						}}
					</p>
				</div>

				<div class="agent-form__field">
					<NcSelect
						v-model="voiceOutputEngineOption"
						:options="voiceEngineOptions"
						:clearable="false"
						label="label"
						:inputLabel="
							t('hermiq', 'Spoken replies (text to speech)')
						" />
				</div>

				<div class="agent-form__field">
					<NcTextField
						v-model="form.voiceSilenceTimeout"
						type="number"
						:label="
							t('hermiq', 'Silence before the microphone closes (ms)')
						"
						placeholder="2500" />
					<p class="agent-form__hint">
						{{
							t(
								'hermiq',
								'How long a pause may last before dictation stops. The text stays in the message box: dictation never sends by itself. 0 keeps the microphone open until you stop it.',
							)
						}}
					</p>
				</div>

				<div class="agent-form__field">
					<NcCheckboxRadioSwitch v-model="form.voiceConversationEnabled">
						{{ t('hermiq', 'Allow speaking with this agent') }}
					</NcCheckboxRadioSwitch>
					<p class="agent-form__hint">
						{{
							t(
								'hermiq',
								'Adds a hands-free control beside the microphone: your turn is sent when you stop speaking and the reply is spoken back. Off by default, because auto-sending on a pause can post a half-finished thought.',
							)
						}}
					</p>
				</div>
			</template>
		</div>
		<template #actions>
			<NcButton :disabled="saving" @click="handleClose">
				{{ t('hermiq', 'Cancel') }}
			</NcButton>
			<NcButton
				variant="primary"
				:disabled="saving || loadingAgent || !form.name"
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
import { CnDialog, CnIconPicker, fromOpenGemeenten } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { generateUrl } from '@nextcloud/router'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcLoadingIcon,
	NcNoteCard,
	NcSelect,
	NcTextArea,
	NcTextField,
} from '@nextcloud/vue'
import EnsembleEditor from '../components/EnsembleEditor.vue'
import PromptPlaceholderTools from '../components/PromptPlaceholderTools.vue'
import StartFieldsEditor from '../components/StartFieldsEditor.vue'
import { getActingUserStatus } from '../api/actingUser.js'
import { listTools, setAppAssistant } from '../api/agents.js'
import { searchGroups, searchUsers } from '../api/chat.js'
import { getEffectiveModelPolicy } from '../api/modelPolicy.js'
import { updateToolGrants } from '../api/toolOversight.js'
import { flattenGrants } from '../api/toolTaxonomy.js'
import { OPEN_GEMEENTEN_ICONS } from '../icons/openGemeentenIcons.js'
import { KNOWN_MODELS, knownModelsFor } from '../llm/knownModels.js'
import { useAgentStore, useKnowledgeBaseStore } from '../store/store.js'
import {
	actingChoiceOf,
	actingUserField,
	actingUserOf,
} from '../utils/agentActingUser.js'
import { answersInItsApp, appOptions, appSlugOf } from '../utils/agentApp.js'
import {
	credentialOptions,
	PINNABLE_PROVIDERS,
	setPin,
} from '../utils/agentCredentials.js'
import {
	ensembleOf,
	ensemblePayload,
	sendsEnsemble,
} from '../utils/agentEnsemble.js'
import { sharingFields, sharingOf } from '../utils/agentSharing.js'
import { temperatureInRange } from '../utils/agentTemperature.js'
import {
	answerCacheFields,
	answerCachePayload,
	organisationScopeAllowed,
} from '../utils/answerCache.js'
import { providerReturnsReasoning } from '../utils/contextUsage.js'
import { insertPlaceholder, startFieldsOf } from '../utils/instructionVariables.js'
import {
	DEFAULT_MIN_SIMILARITY,
	retrievalScopeFields,
	retrievalScopePayload,
} from '../utils/retrievalScope.js'
import { formDialogSlot } from './formDialogSlot.js'

/**
 * A copy of the stored agent to spread into a save, without OpenRegister's `@self`.
 *
 * @param {object|null} agent The stored agent, or nothing on a create.
 * @return {object} The copy.
 */
function editableCopy(agent) {
	const base = agent ? { ...agent } : {}
	delete base['@self']
	return base
}

/**
 * The payload's knowledge search and voice fields.
 *
 * @param {object} form The form.
 * @return {object} The fields.
 */
function searchAndVoicePayload(form) {
	return {
		answerCache: answerCachePayload(form),
		enableRag: form.enableRag,
		searchObjects: form.searchObjects,
		searchFiles: form.searchFiles,

		// The pickers hold `{value, label}` objects; the schema holds
		// the value. Sending the object would store `[object Object]`
		// and the agent would read as an unrecognised engine — which
		// normalises to `auto`, i.e. an agent pinned to the private
		// engine would quietly become one that may use the browser's.
		// The form now holds the value itself, and the pickers convert
		// through `voiceInputEngineOption` / `voiceOutputEngineOption`.
		voiceInputEngine: form.voiceInputEngine || 'auto',
		voiceOutputEngine: form.voiceOutputEngine || 'auto',

		voiceConversationEnabled: form.voiceConversationEnabled,
	}
}

/**
 * The values of a picker's `{label, value}` options.
 *
 * @param {Array<{value: string}>|null} options The options, or nothing.
 * @return {Array<string>} The values.
 */
function optionValues(options) {
	return (options || []).map((option) => option.value)
}

/**
 * A number typed into a form field, when it is filled in and valid.
 *
 * @param {string|number|null} raw The field's value.
 * @param {Function} isValid Tells a usable number from the rest.
 * @return {number|undefined} The number, or undefined to leave the key out.
 */
function typedNumber(raw, isValid) {
	const value = Number(raw)
	return raw !== '' && isValid(value) ? value : undefined
}

/**
 * Copy the fields that have a value onto the target.
 *
 * @param {object} target The object to write on.
 * @param {object} fields The fields; an undefined one is skipped.
 * @return {void}
 */
function assignDefined(target, fields) {
	for (const [key, value] of Object.entries(fields)) {
		if (value !== undefined) {
			target[key] = value
		}
	}
}

/**
 * The payload's voice timeout and model tuning numbers.
 *
 * @param {object} form The form.
 * @return {object} The fields; a blank or invalid one is undefined.
 */
function tuningFields(form) {
	return {
		voiceSilenceTimeout: typedNumber(
			form.voiceSilenceTimeout,
			(value) => Number.isInteger(value) && value >= 0,
		),
		temperature: typedNumber(form.temperature, (value) => !Number.isNaN(value)),
		maxTokens: typedNumber(form.maxTokens, Number.isInteger),
	}
}

/**
 * The payload's tool call limit, kept within 1 to 100, and its source count.
 *
 * @param {object} form The form.
 * @return {object} The fields; a blank or invalid one is undefined.
 */
function limitFields(form) {
	const maxToolCalls = typedNumber(form.maxToolCalls, Number.isInteger)
	return {
		maxToolCalls:
			maxToolCalls === undefined
				? undefined
				: Math.min(100, Math.max(1, maxToolCalls)),
		ragNumSources: typedNumber(form.ragNumSources, Number.isInteger),
	}
}

/**
 * The form fields that describe the agent and its model.
 *
 * @param {object} source The stored agent or draft.
 * @return {object} The fields.
 */
function describingFields(source) {
	const text = Object.fromEntries(
		['name', 'description', 'icon', 'provider', 'model', 'prompt'].map((key) => [
			key,
			source[key] || '',
		]),
	)
	return {
		...text,
		startFields: startFieldsOf(source),
		temperature: source.temperature ?? '',
		maxTokens: source.maxTokens ?? '',
		maxToolCalls: source.maxToolCalls ?? 10,
		ensemble: ensembleOf(source.ensemble),
		showReasoning: source.showReasoning === true,
	}
}

/**
 * Stored ids as picker options.
 *
 * @param {Array<string>|*} ids The stored list.
 * @return {Array<{label: string, value: string}>} The options.
 */
function idOptions(ids) {
	return (Array.isArray(ids) ? ids : []).map((id) => ({ label: id, value: id }))
}

/**
 * The form fields that say which app the agent belongs to and who can use it.
 *
 * @param {object} source The stored agent or draft.
 * @return {object} The fields.
 */
function accessFields(source) {
	const slug = appSlugOf(source.applicationSlug)
	return {
		applicationSlug: slug ? { label: slug, value: slug } : null,
		appAssistant: answersInItsApp(source),
		sharing: sharingOf(source),
		invitedUsers: idOptions(source.invitedUsers),
		groups: idOptions(source.groups),
		actingChoice: actingChoiceOf(source),
		actingUser:
			idOptions(actingUserOf(source) ? [actingUserOf(source)] : [])[0] || null,
	}
}

/**
 * The form fields for knowledge search and voice.
 *
 * @param {object} source The stored agent or draft.
 * @return {object} The fields.
 */
function searchAndVoiceFields(source) {
	return {
		...answerCacheFields(source),
		enableRag: source.enableRag === true,
		searchObjects: source.searchObjects !== false,
		searchFiles: source.searchFiles !== false,
		ragNumSources: source.ragNumSources ?? '',
		voiceInputEngine: source.voiceInputEngine || 'auto',
		voiceOutputEngine: source.voiceOutputEngine || 'auto',

		// '' rather than 2500: an empty field means "unset, use the
		// default", and pre-filling the default would silently write it
		// onto every agent that is edited for an unrelated reason.
		voiceSilenceTimeout: source.voiceSilenceTimeout ?? '',
		voiceConversationEnabled: source.voiceConversationEnabled === true,
		credentialIds: { ...(source.credentialIds || {}) },
	}
}

/**
 * The stored `tools` value to carry forward on an edit, as the list the schema declares.
 *
 * A list is kept verbatim. The grant structure an earlier build stored is carried
 * as its grant strings, the same ones the grant matrix saves: the schema refuses
 * an object, and an empty list would revoke every grant.
 *
 * @param {Array|object|null|undefined} tools The stored value: a list, the grant structure, or nothing.
 * @return {Array} The grants to write back.
 */
function storedTools(tools) {
	if (Array.isArray(tools)) {
		return tools
	}

	return flattenGrants(tools)
}

/**
 * Whether a stored `tools` value is one of the two shapes grants are stored in.
 *
 * @param {*} tools The stored value.
 * @return {boolean} True for a list or the grant structure.
 */
function holdsGrantList(tools) {
	return Array.isArray(tools) || (typeof tools === 'object' && tools !== null)
}

/**
 * Whether two grant lists hold the same grants, in any order.
 *
 * @param {Array<string>} one A grant list.
 * @param {Array<string>} other Another grant list.
 * @return {boolean} True when both hold the same grants.
 */
function sameGrants(one, other) {
	const left = [...new Set(one)].sort()
	const right = [...new Set(other)].sort()
	return (
		left.length === right.length
		&& left.every((grant, index) => grant === right[index])
	)
}

export default {
	name: 'AgentFormModal',

	components: {
		CnIconPicker,
		EnsembleEditor,
		PromptPlaceholderTools,
		StartFieldsEditor,
		NcButton,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		CnDialog,
		NcNoteCard,
		NcSelect,
		NcTextArea,
		NcTextField,
	},

	mixins: [formDialogSlot],

	props: {
		/** Whether the modal is visible. */
		show: {
			type: Boolean,
			default: false,
		},

		/** The agent being edited, or null when creating. */
		agent: {
			type: Object,
			default: null,
		},

		/**
		 * A checked agent draft from chat (agents-plain-language-builder): the
		 * form opens filled with it in create mode, so saving creates a new agent.
		 */
		draft: {
			type: Object,
			default: null,
		},

		/** The draft check's findings by field: `{model: [{message, suggestion}], ...}`. */
		draftFindings: {
			type: Object,
			default: () => ({}),
		},
	},

	emits: ['close', 'saved'],

	data() {
		return {
			form: this.blankForm(),
			// The broker credentials the owner may pin (operations-a-credential-per-agent).
			credentials: [],
			pinnableProviders: PINNABLE_PROVIDERS,
			toolOptions: [],
			toolsLoading: false,
			// The grant ids the form was seeded with, to tell an edit from none.
			readGrants: [],
			// Agents-sharing-and-catalog-columns: search results for the pickers.
			peopleOptions: [],
			groupOptions: [],
			// Memory-retrieval-scope: the floor shown when the agent sets none.
			defaultMinSimilarity: DEFAULT_MIN_SIMILARITY,
			// agent-acting-identity-picker: whether the viewer may name an
			// account (initial state from the action matrix; the server guard
			// decides either way), the account picker's search results, and the
			// server's answer on whether the stored account still resolves.
			canSetActingUser:
				loadState('hermiq', 'can_set_acting_user', false) === true,

			actingUserOptions: [],
			actingUserStatus: null,
			saving: false,
			error: '',
			// Effective model policy (tenant-model-policy); null until loaded.
			policy: null,
			// sub-agent-delegation: the caller's visible agent catalog, used to
			// populate the delegation-allowlist picker and resolve its selected
			// ids to human-readable names.
			agentCatalog: [],
			agentCatalogLoading: false,
			// memory-knowledge-bases: the knowledge bases the picker offers.
			knowledgeBases: [],
			knowledgeBasesLoading: false,
			// manifest-driven-pages: when opened as the registry `agent-form`
			// open-modal target from AgentDetail's "Edit agent" header action,
			// no `agent` prop is available (open-modal action props are static
			// JSON, not resolved against the current object) — self-fetched
			// here from the route's `:id` param instead. Stays null on
			// AgentCatalog's "Create agent" route (no `:id` param), so create
			// mode is unaffected.
			routeAgent: null,
			// True while `loadRouteAgent()` is in flight. Gates the fields (see
			// the template): the form is not editable until it holds the agent it
			// is editing, because `resetForm()` replaces `this.form` when the
			// fetch lands and would discard anything entered first.
			loadingAgent: false,
		}
	},

	computed: {
		/**
		 * Whether the typed temperature may be saved (blank, or 0 to 2).
		 *
		 * @return {boolean}
		 * @spec openspec/specs/agent-management-ui/spec.md#REQ-SPCOV-002
		 */
		temperatureValid() {
			return temperatureInRange(this.form.temperature)
		},

		/**
		 * Whether the agent's provider returns reasoning; an agent on the app's
		 * default provider is not refused here, since that provider is not known.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/answer-transparency/spec.md#requirement-the-models-reasoning-is-shown-only-when-the-owner-allows-it-and-the-provider-returns-it-req-atrn-003
		 */
		reasoningAvailable() {
			return (
				!this.form.provider || providerReturnsReasoning(this.form.provider)
			)
		},

		/**
		 * Whether OpenRegister offers vector search here, as the page state says
		 * (`vector_search_available`). Without it similar questions are not
		 * matched and the choice is off.
		 *
		 * @return {boolean} True when the vector facade can answer.
		 * @spec openspec/changes/models-prompt-and-answer-cache/tasks.md#task-6
		 */
		vectorSearchAvailable() {
			return loadState('hermiq', 'vector_search_available', false) === true
		},

		/**
		 * The answer cache's similarity choices; organisation scope only with retrieval off.
		 *
		 * @return {Array<{value: string, label: string, $isDisabled?: boolean}>} The options.
		 * @spec openspec/changes/models-prompt-and-answer-cache/tasks.md#task-4
		 */
		answerCacheSimilarityOptions() {
			return [
				{ value: 'off', label: t('hermiq', 'Exact repeats only') },
				{
					value: 'user',
					label: t('hermiq', 'Similar questions of the same person'),
				},
				{
					value: 'organisation',
					label: t(
						'hermiq',
						'Similar questions of anyone in the organisation',
					),

					$isDisabled: !organisationScopeAllowed(this.form),
				},
			]
		},

		/**
		 * The similarity picker's selection over the plain value the form stores.
		 *
		 * @spec openspec/changes/models-prompt-and-answer-cache/tasks.md#task-4
		 */
		answerCacheSimilarityOption: {
			/**
			 * @return {{value: string, label: string}} The selected option.
			 * @spec openspec/changes/models-prompt-and-answer-cache/tasks.md#task-4
			 */
			get() {
				return (
					this.answerCacheSimilarityOptions.find(
						(option) => option.value === this.form.answerCacheSimilarity,
					) || this.answerCacheSimilarityOptions[0]
				)
			},

			/**
			 * @param {{value: string}|null} option The picked choice.
			 * @return {void}
			 * @spec openspec/changes/models-prompt-and-answer-cache/tasks.md#task-4
			 */
			set(option) {
				this.form.answerCacheSimilarity = option ? option.value : 'off'
			},
		},

		/**
		 * Whether the stored service account no longer resolves, while it is
		 * still the one chosen: the server's answer, never a guess here.
		 *
		 * @return {boolean} True when the warning shows.
		 * @spec openspec/specs/agent-identity/spec.md#requirement-the-edit-page-shows-a-declared-account-that-no-longer-resolves-req-agid-003
		 */
		actingUserUnresolved() {
			const status = this.actingUserStatus
			if (
				!status
				|| status.resolves !== false
				|| this.form.actingChoice !== 'service-account'
			) {
				return false
			}
			return (
				actingUserField(this.form.actingChoice, this.form.actingUser)
					.actingUser === status.actingUser
			)
		},

		/**
		 * The dictation-engine picker's selection, as the option object NcSelect
		 * wants, over the plain value the form stores.
		 *
		 * @return {{value: string, label: string}} The selected option.
		 * @spec openspec/specs/speech-services/spec.md#requirement-speech-policy-is-per-agent
		 */
		voiceInputEngineOption: {
			/**
			 * @return {{value: string, label: string}} The selected option.
			 * @spec openspec/specs/speech-services/spec.md#requirement-speech-policy-is-per-agent
			 */
			get() {
				return this.optionForEngine(this.form.voiceInputEngine)
			},

			/**
			 * @param {{value: string}|null} option The picked engine.
			 *
			 * @return {void}
			 * @spec openspec/specs/speech-services/spec.md#requirement-speech-policy-is-per-agent
			 */
			set(option) {
				this.form.voiceInputEngine = option ? option.value : 'auto'
			},
		},

		/**
		 * The same for the spoken-replies engine.
		 *
		 * @return {{value: string, label: string}} The selected option.
		 * @spec openspec/specs/speech-services/spec.md#requirement-speech-policy-is-per-agent
		 */
		voiceOutputEngineOption: {
			/**
			 * @return {{value: string, label: string}} The selected option.
			 * @spec openspec/specs/speech-services/spec.md#requirement-speech-policy-is-per-agent
			 */
			get() {
				return this.optionForEngine(this.form.voiceOutputEngine)
			},

			/**
			 * @param {{value: string}|null} option The picked engine.
			 *
			 * @return {void}
			 * @spec openspec/specs/speech-services/spec.md#requirement-speech-policy-is-per-agent
			 */
			set(option) {
				this.form.voiceOutputEngine = option ? option.value : 'auto'
			},
		},

		/**
		 * The speech-engine choices, labelled by WHERE THE AUDIO GOES.
		 *
		 * 🔴 Not "Browser / Local / Auto". The person configuring an agent for a
		 * case file has no way to know that the browser's speech API streams the
		 * microphone to Google in Chrome and to Apple in Safari — it is called
		 * "browser", which reads as "on this device". A label that hides the
		 * destination makes the privacy decision impossible to take, so the
		 * destination IS the label.
		 *
		 * @return {Array<{value: string, label: string}>} The options.
		 * @spec openspec/specs/speech-services/spec.md#requirement-speech-policy-is-per-agent
		 */
		voiceEngineOptions() {
			return [
				{
					value: 'auto',
					label: t('hermiq', 'Automatic: fastest available'),
				},
				{
					value: 'browser',
					label: t(
						'hermiq',
						'Browser: instant, audio goes to the browser vendor',
					),
				},
				{
					value: 'local',
					label: t('hermiq', 'On this instance: private, slower'),
				},
				{
					value: 'off',
					label: t('hermiq', 'Off: no speech for this agent'),
				},
			]
		},

		/**
		 * The icon sources this form offers.
		 *
		 * MDI is absent from the map on purpose: the picker lazy-loads
		 * `@mdi/js` itself when the `mdi` source is enabled and no catalogue is
		 * supplied, so listing it here would load the whole set eagerly for a
		 * dialog that is usually opened to type a name.
		 *
		 * @return {object} The catalogues, by source key.
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		iconCatalogues() {
			return { opengemeenten: fromOpenGemeenten(OPEN_GEMEENTEN_ICONS) }
		},

		/**
		 * The agent being edited — the explicit `agent` prop wins (tests /
		 * direct usage), then the `item` prop (agent-form-slot: CnIndexPage's
		 * `#form-dialog` scoped slot — the row being edited, or null in create
		 * mode), then the route-fetched agent (the registry `agent-form`
		 * open-modal path used by AgentDetail's "Edit agent" action, which
		 * supplies no `agent`/`item` prop).
		 *
		 * @return {object|null} The effective agent, or null when creating.
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		effectiveAgent() {
			return this.agent || this.item || this.routeAgent
		},

		/**
		 * Modal heading — differs for create vs edit.
		 *
		 * @return {string} The localised heading.
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		heading() {
			return this.effectiveAgent
				? this.t('hermiq', 'Edit agent')
				: this.t('hermiq', 'Create agent')
		},

		/**
		 * The effective policy's providers as NcSelect options.
		 *
		 * @return {Array<object>} The { label, value } options.
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		providerOptions() {
			const allowed = this.policy?.allowed || []
			if (allowed.length > 0) {
				return allowed.map((entry) => ({
					label: entry.provider,
					value: entry.provider,
				}))
			}

			// No policy is the normal state of a fresh instance, and an empty
			// provider list left the picker with nothing to choose — the agent
			// could not name a provider at all until someone wrote a policy.
			return Object.keys(KNOWN_MODELS).map((provider) => ({
				label: provider,
				value: provider,
			}))
		},

		/**
		 * Two-way bridge between form.provider and the NcSelect option object.
		 */
		providerOption: {
			/**
			 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
			 */
			get() {
				return (
					this.providerOptions.find(
						(option) => option.value === this.form.provider,
					) || null
				)
			},

			/**
			 * @param {{value: string, label: string}|null} option The picked provider, or null when cleared.
			 *
			 * @return {void}
			 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
			 */
			set(option) {
				this.form.provider = option ? option.value : ''
				// Changing provider invalidates a model outside its allowlist.
				if (
					this.allowedModelsForProvider.length > 0
					&& !this.allowedModelsForProvider.includes(this.form.model)
				) {
					this.form.model =
						this.policy?.defaultModel
						&& this.allowedModelsForProvider.includes(
							this.policy.defaultModel,
						)
							? this.policy.defaultModel
							: this.allowedModelsForProvider[0] || ''
				}
			},
		},

		/**
		 * The chosen provider's allowed models ([] means "any model" → free entry).
		 *
		 * @return {Array<string>} The allowed model ids.
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		allowedModelsForProvider() {
			const allowed = this.policy?.allowed || []
			const entry = allowed.find(
				(candidate) => candidate.provider === this.form.provider,
			)
			return Array.isArray(entry?.models) ? entry.models : []
		},

		/**
		 * The allowed models as NcSelect options.
		 *
		 * @return {Array<object>} The { label, value } options.
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		modelOptions() {
			return this.offeredModels.map((model) => ({
				label: model,
				value: model,
			}))
		},

		/**
		 * The models to offer: the POLICY's when it names any, else the
		 * provider's known ones.
		 *
		 * A policy is a constraint and wins where it exists. The known list is
		 * only a starting point for an instance that has never written one.
		 *
		 * @return {Array<string>} The model ids.
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		offeredModels() {
			if (this.allowedModelsForProvider.length > 0) {
				return this.allowedModelsForProvider
			}

			return knownModelsFor(this.form.provider)
		},

		/**
		 * Where this model list came from, and where the KEY comes from.
		 *
		 * The key question is asked constantly and answered nowhere: this form
		 * has no credential field because an agent never carries one. Every
		 * call is resolved at RUN time through OpenRegister's credential
		 * broker — the caller's personal credential first, then the
		 * organisation's — so the agent names a provider and the broker finds
		 * the key. Saying so here is cheaper than the support question.
		 *
		 * @return {string} The hint.
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		modelHint() {
			const source =
				this.allowedModelsForProvider.length > 0
					? this.t(
							'hermiq',
							"Models allowed by your organisation's policy.",
						)
					: this.t(
							'hermiq',
							'Known models for this provider. Type any other model to use it.',
						)

			return (
				source
				+ ' '
				+ this.t(
					'hermiq',
					"The API key is not set here: it is resolved when the agent runs, from your personal credential or your organisation's, under Settings → Agent credentials.",
				)
			)
		},

		/**
		 * Two-way bridge between form.model and the NcSelect option object.
		 */
		modelOption: {
			get() {
				return (
					this.modelOptions.find(
						(option) => option.value === this.form.model,
					) || null
				)
			},

			set(option) {
				this.form.model = option ? option.value : ''
			},
		},

		/**
		 * The caller's visible agent catalog as delegation-allowlist NcSelect
		 * options, EXCLUDING the agent currently being edited (sub-agent-delegation:
		 * an agent may never delegate to itself).
		 *
		 * @return {Array<object>} The { label, value } options.
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		/**
		 * The apps the agent can serve (agents-bound-to-their-app).
		 *
		 * @return {Array<object>} The { label, value } options.
		 * @spec openspec/specs/agent-management-ui/spec.md#requirement-an-agent-owner-ties-an-agent-to-the-app-it-serves-req-appag-001
		 */
		appChoices() {
			return appOptions(
				window.OC?.appswebroots,
				appSlugOf(this.form.applicationSlug),
			)
		},

		/**
		 * The visible knowledge bases as picker options.
		 *
		 * @return {Array<object>} The { label, value } options.
		 * @spec openspec/specs/knowledge-bases/spec.md#requirement-an-agent-answers-from-its-attached-knowledge-bases-req-kb-002
		 */
		knowledgeBaseOptions() {
			return this.mapKnowledgeBaseRefsToOptions(
				this.knowledgeBases.map(
					(knowledgeBase) => knowledgeBase.uuid || knowledgeBase.id,
				),
			)
		},

		delegationAllowlistOptions() {
			const editingId =
				this.effectiveAgent?.uuid || this.effectiveAgent?.id || null
			return this.agentCatalog
				.filter(
					(candidate) => (candidate.uuid || candidate.id) !== editingId,
				)
				.map((candidate) => ({
					label: candidate.name || candidate.uuid || candidate.id,
					value: candidate.uuid || candidate.id,
				}))
		},
	},

	watch: {
		// `immediate: true`: when opened via the registry `agent-form`
		// open-modal action, CnAppRoot mounts this component FRESH with
		// `show` already `true` (from the action's static `props: {show:
		// true}`) — a plain watcher only fires on a CHANGE, so it would
		// never run for that mount path without `immediate`.
		show: {
			immediate: true,
			/**
			 * @param {boolean} open Whether the modal is now open.
			 *
			 * @return {Promise<void>}
			 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
			 */
			async handler(open) {
				if (!open) {
					return
				}
				// Held across the fetch AND the reseed, released only once
				// `resetForm()` has run. Releasing it before that would reopen
				// the window this flag exists to close.
				this.loadingAgent = true
				try {
					await this.loadRouteAgent()
					this.resetForm()
				} finally {
					this.loadingAgent = false
				}
				this.loadActingUserStatus()
				this.loadTools()
				this.loadPolicy()
				this.loadCredentials()
				this.loadAgentCatalog()
				this.loadKnowledgeBases()
			},
		},
	},

	/**
	 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
	 */
	created() {
		this.store = useAgentStore()
		this.store.registerObjectType('agent', 'agent', 'hermiq')
	},

	methods: {
		/**
		 * Load the broker credentials the owner may pin. A failed read leaves the
		 * pickers empty; the agent still saves and resolves as before.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/agent-credentials/spec.md#requirement-an-agent-can-carry-its-own-credential-per-provider-req-agcred-001
		 */
		async loadCredentials() {
			try {
				const { data } = await axios.get(
					generateUrl('/apps/openregister/api/credentials'),
				)
				this.credentials = data?.results || []
			} catch {
				this.credentials = []
			}
		},

		/**
		 * The credentials the owner may pin for one provider.
		 *
		 * @param {string} provider The provider.
		 * @return {Array<object>} The options.
		 * @spec openspec/specs/agent-credentials/spec.md#requirement-an-agent-can-carry-its-own-credential-per-provider-req-agcred-001
		 */
		pinOptions(provider) {
			return credentialOptions(this.credentials, provider)
		},

		/**
		 * The pinned credential for one provider, as its option.
		 *
		 * @param {string} provider The provider.
		 * @return {object|null} The option, or null when nothing is pinned.
		 * @spec openspec/specs/agent-credentials/spec.md#requirement-an-agent-can-carry-its-own-credential-per-provider-req-agcred-001
		 */
		pinOption(provider) {
			const id = this.form.credentialIds?.[provider]
			if (!id) {
				return null
			}
			return (
				this.pinOptions(provider).find((option) => option.value === id) || {
					label: id,
					value: id,
				}
			)
		},

		/**
		 * Pin or clear one provider's credential.
		 *
		 * @param {string} provider The provider.
		 * @param {object|null} option The chosen option, or null to clear.
		 * @return {void}
		 * @spec openspec/specs/agent-credentials/spec.md#requirement-an-agent-can-carry-its-own-credential-per-provider-req-agcred-001
		 */
		pin(provider, option) {
			this.form.credentialIds = setPin(
				this.form.credentialIds,
				provider,
				option?.value || null,
			)
		},

		/**
		 * When no `agent` prop is supplied (the registry `agent-form`
		 * open-modal path), self-fetch the agent from the route's `:id` param
		 * — present on AgentDetail's "Edit agent" action, absent on
		 * AgentCatalog's "Create agent" action (leaving `routeAgent` null, so
		 * create mode proceeds unaffected). Uses a fresh `useAgentStore()`
		 * call (idempotent — the same Pinia singleton `created()` also uses)
		 * rather than `this.store`, since this can run before `created()` due
		 * to the `show` watcher's `immediate: true`.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		async loadRouteAgent() {
			this.routeAgent = null
			if (this.agent) {
				return
			}
			const routeAgentId = this.$route?.params?.id
			if (!routeAgentId) {
				return
			}
			const store = useAgentStore()
			store.registerObjectType('agent', 'agent', 'hermiq')
			this.routeAgent = await store
				.fetchObject('agent', routeAgentId)
				.catch(() => null)
		},

		/**
		 * An empty agent form.
		 *
		 * @return {object} The blank form model.
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		blankForm() {
			return {
				name: '',
				description: '',
				icon: '',
				provider: '',
				model: '',
				prompt: '',
				startFields: [],
				temperature: '',
				maxTokens: '',
				maxToolCalls: 10,
				showReasoning: false,
				applicationSlug: null,
				appAssistant: false,
				sharing: 'only-me',
				invitedUsers: [],
				groups: [],
				actingChoice: 'person',
				actingUser: null,
				tools: [],
				delegationAllowlist: [],
				knowledgeBaseRefs: [],
				...answerCacheFields({}),
				enableRag: false,
				searchObjects: true,
				searchFiles: true,
				ragNumSources: '',
				voiceInputEngine: 'auto',
				voiceOutputEngine: 'auto',
				voiceSilenceTimeout: '',
				voiceConversationEnabled: false,
				credentialIds: {},
				ensemble: ensembleOf(undefined),
				...retrievalScopeFields({}),
			}
		},

		/**
		 * 🔴 DELIBERATELY GONE: a `voiceEngineOption(value)` helper that resolved
		 * the picker's `{value, label}` object by reading the `voiceEngineOptions`
		 * COMPUTED — and `blankForm()` called it from `data()`.
		 *
		 * Vue initialises `data` BEFORE computeds, so `this.voiceEngineOptions`
		 * was undefined there and `.find()` threw while the component was being
		 * created. The modal never mounted, and neither did the page holding it:
		 * two e2e specs failed on the agents index — `AgentCatalog mounts at
		 * /agents` — with no mention of a modal anywhere in the failure.
		 *
		 * The form now stores the VALUE and the pickers bind through get/set
		 * computeds, which is the same shape `providerOption` above already uses.
		 * Nothing in `data()` reaches for a computed any more.
		 */

		/**
		 * The picker option for a stored engine value.
		 *
		 * ⚠️ A METHOD, NOT A COMPUTED, and only ever called from computeds and
		 * the template — never from `data()`. See the note above for what
		 * happened the last time this resolution ran too early.
		 *
		 * @param {string} value The stored value (`auto`, `browser`, `local`, `off`).
		 *
		 * @return {{value: string, label: string}} The matching option, or the first.
		 * @spec openspec/specs/speech-services/spec.md#requirement-speech-policy-is-per-agent
		 */
		optionForEngine(value) {
			const options = this.voiceEngineOptions

			return options.find((option) => option.value === value) || options[0]
		},

		/**
		 * Offer the accounts matching the typed text for the service account
		 * (agent-acting-identity-picker). Nextcloud's user search offers
		 * enabled accounts only.
		 *
		 * @param {string} search The typed text.
		 * @return {Promise<void>}
		 * @spec openspec/specs/agent-identity/spec.md#requirement-the-agent-edit-page-sets-whose-rights-the-agent-works-with-req-agid-001
		 */
		async onSearchActingUsers(search) {
			if (!search) {
				return
			}
			try {
				this.actingUserOptions = (await searchUsers(search)).map((user) => ({
					label: user.uid,
					value: user.uid,
				}))
			} catch {
				this.actingUserOptions = []
			}
		},

		/**
		 * Ask the server whether the stored service account still resolves, for
		 * an agent that names one (agent-acting-identity-picker REQ-AGID-003). An
		 * unanswered question shows no warning: the run's own refusal stays.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/agent-identity/spec.md#requirement-the-edit-page-shows-a-declared-account-that-no-longer-resolves-req-agid-003
		 */
		async loadActingUserStatus() {
			this.actingUserStatus = null
			const agent = this.effectiveAgent
			if (!agent || !agent.id || actingUserOf(agent) === '') {
				return
			}
			try {
				this.actingUserStatus = await getActingUserStatus(agent.id)
			} catch {
				this.actingUserStatus = null
			}
		},

		/**
		 * Offer the users matching the typed text (agents-sharing-and-catalog-columns).
		 *
		 * @param {string} search The typed text.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-an-agent-owner-decides-who-can-use-the-agent-req-agshare-001
		 */
		async onSearchPeople(search) {
			if (!search) {
				return
			}
			try {
				this.peopleOptions = (await searchUsers(search)).map((user) => ({
					label: user.displayName,
					value: user.uid,
				}))
			} catch {
				this.peopleOptions = []
			}
		},

		/**
		 * Offer the groups matching the typed text (agents-sharing-and-catalog-columns).
		 *
		 * @param {string} search The typed text.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-an-agent-owner-decides-who-can-use-the-agent-req-agshare-001
		 */
		async onSearchGroups(search) {
			if (!search) {
				return
			}
			try {
				this.groupOptions = (await searchGroups(search)).map((group) => ({
					label: group.displayName,
					value: group.gid,
				}))
			} catch {
				this.groupOptions = []
			}
		},

		/**
		 * Seed the form from `effectiveAgent` (edit) or blank (create).
		 *
		 * @return {void}
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		resetForm() {
			this.error = ''
			// agents-plain-language-builder: a draft fills the form in create mode.
			const source = this.effectiveAgent || this.draft
			if (!source) {
				this.form = this.blankForm()
				this.readGrants = []
				return
			}
			// Both stored shapes: a list, or the app → subject → action structure.
			const tools = flattenGrants(source.tools)
			this.readGrants = [...tools]
			const delegationAllowlist = Array.isArray(source.delegationAllowlist)
				? source.delegationAllowlist
				: []
			this.form = {
				...describingFields(source),
				...accessFields(source),
				tools: tools.map((tool) => ({ label: tool, value: tool })),
				delegationAllowlist:
					this.mapDelegationAllowlistToOptions(delegationAllowlist),

				knowledgeBaseRefs: this.mapKnowledgeBaseRefsToOptions(
					Array.isArray(source.knowledgeBaseRefs)
						? source.knowledgeBaseRefs
						: [],
				),

				...searchAndVoiceFields(source),
				...retrievalScopeFields(source),
			}
		},

		/**
		 * Load the tool catalogue for the enabled-tools picker (Hermiq's
		 * facade-backed /api/agents/tools endpoint).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		async loadTools() {
			this.toolsLoading = true
			try {
				const tools = await listTools()

				// `App | tool | right` — the three things an author actually
				// chooses on. The label used to be the raw function id plus its
				// whole description, so a list of 98 read as
				// "cms_create_page — Create a new page with title and…", which
				// says neither which app is being granted access nor what the
				// tool DOES to the data.
				//
				// The app and the right come from the ENGINE
				// (`ToolRegistryFacade::describeTools()`), never from parsing
				// the id here: only the registry knows which app contributed a
				// tool, and a mapping invented in this file would be a second
				// answer free to drift from it.
				this.toolOptions = tools.map((tool) => {
					// The VALUE is unchanged — an agent still references a tool
					// by the same id it always did, so existing agents keep
					// their grants.
					const value = tool.id || tool.name || tool.key || String(tool)
					const parts = [tool.app, tool.tool, tool.right].filter(Boolean)

					return {
						label:
							parts.length === 3
								? parts.join(' | ')
								: tool.name || value,
						value,
						description: tool.description || '',
					}
				})
			} catch (e) {
				// Non-fatal: the picker just stays empty; the agent can still be saved.
				this.toolOptions = []
			} finally {
				this.toolsLoading = false
			}
		},

		/**
		 * Load the caller's effective model policy for the pickers
		 * (tenant-model-policy). Non-fatal: with no policy loaded the form keeps
		 * free entry and the server still enforces at run time.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		async loadPolicy() {
			this.policy = await getEffectiveModelPolicy().catch(() => null)
		},

		/**
		 * Load the caller's visible agent catalog for the delegation-allowlist
		 * picker (sub-agent-delegation). Non-fatal: with no catalog loaded the
		 * picker just stays empty; the agent can still be saved with whatever
		 * was already selected. Once loaded, re-derives the already-selected
		 * options' labels so an edit form opened before the catalog arrived
		 * still shows human names, not bare ids.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		async loadAgentCatalog() {
			this.agentCatalogLoading = true
			try {
				const agents = await this.store.fetchCollection('agent')
				this.agentCatalog = Array.isArray(agents) ? agents : []
			} catch (e) {
				this.agentCatalog = []
			} finally {
				this.agentCatalogLoading = false
			}
			if (this.show) {
				this.form.delegationAllowlist = this.mapDelegationAllowlistToOptions(
					(this.form.delegationAllowlist || []).map(
						(option) => option.value,
					),
				)
			}
		},

		/**
		 * Load the visible knowledge bases for the picker, then re-resolve the
		 * selected ones' names.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/knowledge-bases/spec.md#requirement-an-agent-answers-from-its-attached-knowledge-bases-req-kb-002
		 */
		async loadKnowledgeBases() {
			this.knowledgeBasesLoading = true
			try {
				const store = useKnowledgeBaseStore()
				store.registerObjectType(
					'agentknowledgebase',
					'agentknowledgebase',
					'hermiq',
				)
				const found = await store.fetchCollection('agentknowledgebase')
				this.knowledgeBases = Array.isArray(found) ? found : []
			} catch {
				this.knowledgeBases = []
			} finally {
				this.knowledgeBasesLoading = false
			}
			if (this.show) {
				this.form.knowledgeBaseRefs = this.mapKnowledgeBaseRefsToOptions(
					(this.form.knowledgeBaseRefs || []).map(
						(option) => option.value,
					),
				)
			}
		},

		/**
		 * Map knowledge base uuids to NcSelect options, named from the loaded
		 * knowledge bases when available (the uuid before they arrive).
		 *
		 * @param {Array<string>} ids The knowledge base uuids.
		 * @return {Array<object>} The { label, value } options.
		 * @spec openspec/specs/knowledge-bases/spec.md#requirement-an-agent-answers-from-its-attached-knowledge-bases-req-kb-002
		 */
		mapKnowledgeBaseRefsToOptions(ids) {
			return (ids || []).map((id) => {
				const match = this.knowledgeBases.find(
					(candidate) => (candidate.uuid || candidate.id) === id,
				)
				return { label: match?.name || id, value: id }
			})
		},

		/**
		 * Map delegation-allowlist agent ids to NcSelect options, resolving each
		 * id's human name from the loaded agent catalog when available (falls
		 * back to the bare id before the catalog has loaded).
		 *
		 * @param {Array<string>} ids The selected agent ids.
		 * @return {Array<object>} The { label, value } options.
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		mapDelegationAllowlistToOptions(ids) {
			return (ids || []).map((id) => {
				const match = this.agentCatalog.find(
					(candidate) => (candidate.uuid || candidate.id) === id,
				)
				return { label: match?.name || id, value: id }
			})
		},

		/**
		 * The models offered for one reference model's provider: the policy's
		 * allowed models when it names any, the provider's known ones otherwise.
		 *
		 * @param {string} provider The reference model's provider.
		 * @return {Array<string>} The model ids.
		 * @spec openspec/specs/model-ensemble/spec.md#requirement-an-agent-owner-can-switch-on-ensemble-answers-req-mens-001
		 */
		ensembleModelsFor(provider) {
			const entry = (this.policy?.allowed || []).find(
				(candidate) => candidate.provider === provider,
			)
			if (Array.isArray(entry?.models) && entry.models.length > 0) {
				return entry.models
			}
			return knownModelsFor(provider)
		},

		/**
		 * Whether the current provider/model pair violates the loaded policy
		 * (client-side mirror of the ProviderFactory enforcement).
		 *
		 * @return {boolean} True when the pair is out of policy.
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		violatesPolicy() {
			const allowed = this.policy?.allowed
			if (
				!Array.isArray(allowed)
				|| allowed.length === 0
				|| !this.form.provider
			) {
				return false
			}
			const entry = allowed.find(
				(candidate) => candidate.provider === this.form.provider,
			)
			if (!entry) {
				return true
			}
			return (
				entry.models.length > 0
				&& !!this.form.model
				&& !entry.models.includes(this.form.model)
			)
		},

		/**
		 * The draft check's findings for one field.
		 *
		 * @param {string} field The field.
		 * @return {Array<{message: string, suggestion: string}>}
		 * @spec openspec/changes/archive/2026-11-24-agents-plain-language-builder/specs/agent-management-ui/spec.md#requirement-a-draft-opens-in-the-full-agent-form-after-a-check-req-agbuild-002
		 */
		draftFindingsFor(field) {
			return this.draftFindings?.[field] || []
		},

		/**
		 * A finding as one line, with its suggestion when there is one.
		 *
		 * @param {{message: string, suggestion: string}} finding The finding.
		 * @return {string}
		 * @spec openspec/changes/archive/2026-11-24-agents-plain-language-builder/specs/agent-management-ui/spec.md#requirement-a-draft-opens-in-the-full-agent-form-after-a-check-req-agbuild-002
		 */
		findingText(finding) {
			if (!finding.suggestion) {
				return finding.message
			}
			return this.t('hermiq', '{message} Try {suggestion}.', {
				message: finding.message,
				suggestion: finding.suggestion,
			})
		},

		/**
		 * Put a placeholder in the instructions at the cursor
		 * (agents-instruction-variables).
		 *
		 * @param {string} token The placeholder.
		 * @return {void}
		 * @spec openspec/specs/agent-management-ui/spec.md#requirement-placeholders-in-an-agents-instructions-are-filled-in-per-turn-req-agvar-001
		 */
		insertPlaceholderAtCursor(token) {
			const area = this.$refs.promptInput?.$el?.querySelector('textarea')
			const { text, cursor } = insertPlaceholder(
				this.form.prompt,
				token,
				area?.selectionStart,
				area?.selectionEnd,
			)
			this.form.prompt = text
			this.$nextTick(() => {
				if (area) {
					area.focus()
					area.setSelectionRange(cursor, cursor)
				}
			})
		},

		/**
		 * Build the save payload. On edit, spread the existing agent payload
		 * first so schema fields this form does not surface survive the PUT
		 * (the generic objects path replaces the payload wholesale); `@self`
		 * metadata is stripped so it is never written back.
		 *
		 * 🔴 `tools` is deliberately NOT taken from the form on an EDIT
		 * (agent-capability-reach Task 6). A grant list is an authorization
		 * boundary, and this payload goes to the generic OpenRegister objects
		 * endpoint — the path a reproduced IDOR used to rewrite another user's
		 * agent grants. Changes to it go through the owner-guarded, audited
		 * tool-grants endpoint in `save()` instead, which is what makes that
		 * endpoint the single write path its docblock claims to be.
		 *
		 * The STORED value is still carried forward verbatim, in either shape, rather than omitted:
		 * `saveObject` is PUT-semantic and nulls anything absent, so dropping
		 * the key would clear every grant the agent has for as long as it takes
		 * the follow-up call to land — and permanently if that call failed.
		 *
		 * On CREATE the selection rides along, because the creator is the owner
		 * by definition and there is no prior object to escalate against.
		 *
		 * @return {object} The agent payload for saveObject().
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		buildPayload() {
			const base = editableCopy(this.effectiveAgent)

			const payload = {
				...base,
				...this.formFields(base),
			}

			this.applyOptionalFields(payload)

			// The ensemble is sent when it is on, or when the agent had one, so
			// an agent that never used it is saved without the field.
			if (sendsEnsemble(this.form.ensemble, base.ensemble)) {
				payload.ensemble = ensemblePayload(this.form.ensemble)
			} else {
				delete payload.ensemble
			}

			// Preserve the object id on edit so saveObject issues a PUT.
			if (this.effectiveAgent && this.effectiveAgent.id) {
				payload.id = this.effectiveAgent.id
			}
			return payload
		},

		/**
		 * The fields the form owns, for the payload. On an edit the stored tools are
		 * carried forward verbatim; on a create the selected grants ride along.
		 *
		 * @param {object} base The editable copy of the stored agent.
		 * @return {object} The form's fields, in the payload's order.
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		formFields(base) {
			return {
				name: this.form.name,
				description: this.form.description,
				icon: this.form.icon || '',
				provider: this.form.provider,
				model: this.form.model,
				prompt: this.form.prompt,
				// Only well-formed questions are saved (the register refuses the rest).
				startFields: startFieldsOf({ startFields: this.form.startFields }),
				tools: this.isEdit()
					? storedTools(base.tools)
					: this.selectedGrants(),

				delegationAllowlist: optionValues(this.form.delegationAllowlist),
				knowledgeBaseRefs: optionValues(this.form.knowledgeBaseRefs),

				applicationSlug: appSlugOf(this.form.applicationSlug),

				...searchAndVoicePayload(this.form),
				credentialIds: this.form.credentialIds,
			}
		},

		/**
		 * Add the tuning, sharing and limit fields the form sets, in that order.
		 *
		 * @param {object} payload The payload being built.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		applyOptionalFields(payload) {
			assignDefined(payload, tuningFields(this.form))
			Object.assign(
				payload,
				sharingFields(
					this.form.sharing,
					optionValues(this.form.invitedUsers),
					optionValues(this.form.groups),
				),
			)
			assignDefined(payload, limitFields(this.form))
			assignDefined(
				payload,
				retrievalScopePayload(this.form, editableCopy(this.effectiveAgent)),
			)
			Object.assign(
				payload,
				actingUserField(this.form.actingChoice, this.form.actingUser),
			)
			// chat-how-an-answer-came-about D3: always sent, so switching it off is saved.
			payload.showReasoning = this.form.showReasoning === true
		},

		appSlugOf,

		/**
		 * Whether this modal is editing an existing agent (as opposed to creating one).
		 *
		 * @return {boolean} True when an agent id is already assigned.
		 */
		isEdit() {
			return !!(this.effectiveAgent && this.effectiveAgent.id)
		},

		/**
		 * The grant list the user has selected, as plain strings.
		 *
		 * @return {Array<string>} The selected tool grant entries.
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 */
		selectedGrants() {
			return (this.form.tools || []).map((tool) => tool.value)
		},

		/**
		 * Whether the selection differs from the grants the form was seeded with.
		 *
		 * @return {boolean} True when a grant was added or removed.
		 * @spec openspec/specs/structured-tool-grants/spec.md#scenario-an-untouched-save-loses-nothing
		 */
		grantsChanged() {
			return !sameGrants(this.selectedGrants(), this.readGrants)
		},

		/**
		 * The agent's `tools` as stored now, to write back on an edit save.
		 *
		 * The form opened with a copy of the grants, and the grant matrix in
		 * another tab can change them meanwhile. Writing the copy back would
		 * undo that change, so the stored value is read again here. When it
		 * moved and this form changed the grants too, the save stops instead
		 * of choosing between the two.
		 *
		 * @return {Promise<Array|null>} The grants to write back, or null (with `error` set) to stop the save.
		 * @spec openspec/specs/structured-tool-grants/spec.md#scenario-an-untouched-save-loses-nothing
		 */
		async currentStoredTools() {
			// The read that seeded a routed form, so an admin who may read the
			// object through OpenRegister reads the same list here. Hermiq's own
			// agent endpoint gives such an admin a row without `tools`.
			const current = await this.store.fetchObject(
				'agent',
				this.effectiveAgent.id,
			)
			const stored = current?.tools
			if (
				!current
				|| (!holdsGrantList(stored) && this.readGrants.length > 0)
			) {
				this.error = this.t(
					'hermiq',
					"Could not read the agent's current tool grants, so nothing was saved. Try again.",
				)
				return null
			}

			const movedElsewhere = !sameGrants(
				flattenGrants(stored),
				this.readGrants,
			)
			if (movedElsewhere && this.grantsChanged()) {
				this.error = this.t(
					'hermiq',
					'The tool grants of this agent were changed elsewhere after you opened this form, so nothing was saved. Close the form and open it again to see the current grants.',
				)
				return null
			}

			return storedTools(stored)
		},

		/**
		 * Persist the agent via the createObjectStore and notify the parent.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-09-06-agent-management-ui/tasks.md#task-4-1
		 * @spec openspec/specs/agent-management-ui/spec.md#REQ-SPCOV-002
		 */
		async save() {
			if (!this.temperatureValid) {
				this.error = this.t(
					'hermiq',
					'The temperature must be between 0 and 2.',
				)
				return
			}
			if (this.violatesPolicy()) {
				this.error = this.t(
					'hermiq',
					"The chosen provider/model is not allowed by your organisation's model policy.",
				)
				return
			}
			this.saving = true
			this.error = ''
			try {
				const wasEdit = this.isEdit()
				const payload = this.buildPayload()
				if (wasEdit) {
					const tools = await this.currentStoredTools()
					if (tools === null) {
						return
					}
					payload.tools = tools
				}
				const saved = await this.store.saveObject('agent', payload)
				if (saved === null) {
					this.error =
						this.store.errors?.agent?.message
						|| this.t('hermiq', 'Could not save agent')
					return
				}

				// Grants change through the owner-guarded, audited endpoint —
				// never through the object write above. Only on edit: a create
				// already carried the selection, and the creator is the owner.
				if (wasEdit) {
					const agentId =
						saved?.['@self']?.id || saved?.id || this.effectiveAgent?.id
					try {
						if (this.grantsChanged()) {
							await updateToolGrants(agentId, this.selectedGrants())
						}
					} catch (grantError) {
						// The agent itself saved. Say so, rather than letting a
						// refused grant write read as "nothing was saved" — the
						// two have very different next steps for the user.
						this.error = this.t(
							'hermiq',
							"The agent was saved, but its tool grants were not updated. Only the agent's owner may change them.",
						)
						return
					}

					// The assistant flag has its own endpoint: an organisation
					// admin decides it, one agent per app (agents-bound-to-their-app).
					if (
						this.form.appAssistant
						!== answersInItsApp(this.effectiveAgent || {})
					) {
						try {
							await setAppAssistant(agentId, this.form.appAssistant)
						} catch (assistantError) {
							this.error =
								assistantError?.response?.data?.error
								|| this.t(
									'hermiq',
									"The agent was saved, but it was not made this app's assistant.",
								)
							return
						}
					}
				}

				this.announceSaved(saved)
				this.handleClose()
			} catch (e) {
				this.error = e?.message || this.t('hermiq', 'Unknown error')
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.agent-form__finding {
	margin: 4px 0 0;
	color: var(--color-warning-text);
}

.agent-form__credentials {
	border: none;
	margin: 0;
	padding: 0;
}

.agent-form {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 20px;
}

.agent-form__field {
	display: flex;
	flex-direction: column;
}

.agent-form__row {
	display: flex;
	gap: 12px;
}

.agent-form__row > * {
	flex: 1;
}

.agent-form__hint {
	margin: 4px 0 0;
	font-size: 13px;
	color: var(--color-text-maxcontrast);
}

.agent-form__icon-label {
	font-weight: bold;
	margin-bottom: 4px;
}

.agent-form__loading {
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	gap: 12px;
	/* Roughly the height the seeded form occupies, so the modal does not jump
	   its own size the moment the fields appear. */
	min-height: 240px;
	color: var(--color-text-maxcontrast);
}
</style>

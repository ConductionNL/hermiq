// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// Shared reads over skill objects: the picker rows for a list of skill uuids,
// and whether a skill's published GitHub copy is behind its accepted version.

/**
 * Skill uuids as `{label, value}` rows, named from the catalogue (falls back to the uuid).
 *
 * @param {Array<string>} uuids The skill uuids.
 * @param {Array<object>} skills The skill catalogue.
 * @return {Array<object>} The `{label, value}` rows.
 * @spec openspec/specs/manifest-driven-pages/spec.md#requirement-a-skills-attach-or-detach-custom-widget-manages-the-agents-skill-installs
 */
export function skillOptions(uuids, skills) {
	return uuids.map((uuid) => {
		const match = skills.find((skill) => (skill.uuid || skill.id) === uuid)
		return { label: (match && match.name) || uuid, value: uuid }
	})
}

/**
 * Whether a skill's published GitHub copy is older than its last accepted version.
 *
 * @param {object|null|undefined} skill The skill object.
 * @return {boolean} True when a republish is due.
 * @spec openspec/specs/skill-self-improvement/spec.md#requirement-an-accepted-version-behind-the-published-copy-raises-an-explicit-republish-signal
 */
export function publishedCopyBehind(skill) {
	const publishedAt = skill?.publishedAt
	const acceptedAt = skill?.lastAcceptedVersionAt
	if (!skill?.githubRepo || !publishedAt || !acceptedAt) {
		return false
	}
	const published = new Date(publishedAt).getTime()
	const accepted = new Date(acceptedAt).getTime()
	return (
		Number.isFinite(published)
		&& Number.isFinite(accepted)
		&& accepted > published
	)
}

/**
 * The seven skill-maturity level names, level 1 first.
 *
 * @param {(app: string, text: string) => string} t The component's translate function.
 * @return {Array<string>} The translated names.
 * @spec openspec/specs/skill-maturity/spec.md#requirement-the-catalog-ui-surfaces-maturity-dots-a-detail-scorecard-and-a-qualify-action
 */
export function maturityLevelNames(t) {
	return [
		t('hermiq', 'Anatomy'),
		t('hermiq', 'Triggering'),
		t('hermiq', 'Patterns'),
		t('hermiq', 'Personalization'),
		t('hermiq', 'Measurement'),
		t('hermiq', 'Self-Improvement'),
		t('hermiq', 'AI Workforce'),
	]
}

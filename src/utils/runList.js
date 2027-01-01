// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2027 Conduction B.V.
//
// Cell formatters for the Runs index page (declarative-pages-mixed-2-runs): when a
// run happened, how long it took, what started it and which AI provider answered.
// Registered on CnAppRoot beside the schedule list's formatters.

/**
 * The run list's cell formatters.
 *
 * @param {(app: string, text: string, vars?: object) => string} t The translate function.
 * @return {object} Formatters by name, each `(value, row) => string`.
 *
 * @spec openspec/changes/declarative-pages-mixed-2-runs/specs/manifest-driven-pages/spec.md
 */
export function runListFormatters(t) {
	return {
		runWhen: (value) => {
			const date = value ? new Date(value) : null
			if (date === null || Number.isNaN(date.getTime())) {
				return '—'
			}
			return date.toLocaleString()
		},
		runDuration: (value) => {
			if (value === null || value === undefined || value === '' || Number.isNaN(Number(value))) {
				return '—'
			}
			return t('hermiq', '{seconds}s', { seconds: (Number(value) / 1000).toFixed(1) })
		},
		runTrigger: (value) =>
			value === 'flow' ? t('hermiq', 'Flow') : t('hermiq', 'Schedule'),
		runProvider: (value, row) => {
			const provider = row?.providerDisclosure?.provider
			return provider ? String(provider) : '—'
		},
	}
}

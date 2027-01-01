// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2027 Conduction B.V.
import { describe, expect, it } from 'vitest'
import { runListFormatters } from '../../src/utils/runList.js'

const t = (_app, text, vars = {}) => text.replace(/\{(\w+)\}/g, (_m, key) => String(vars[key]))
const f = runListFormatters(t)

describe('run list formatters (declarative-pages-mixed-2-runs)', () => {
	it('shows a dash for a missing or unreadable time and a local time otherwise', () => {
		expect(f.runWhen(null)).toBe('—')
		expect(f.runWhen('not a date')).toBe('—')
		expect(f.runWhen('2027-01-01T09:00:00Z')).toBe(new Date('2027-01-01T09:00:00Z').toLocaleString())
	})

	it('shows the duration in seconds with one decimal', () => {
		expect(f.runDuration(1234)).toBe('1.2s')
		expect(f.runDuration(null)).toBe('—')
	})

	it('names the channel that started the run', () => {
		expect(f.runTrigger('flow')).toBe('Flow')
		expect(f.runTrigger('schedule')).toBe('Schedule')
	})

	it('names the provider from the disclosure, or a dash', () => {
		expect(f.runProvider(undefined, { providerDisclosure: { provider: 'mistral' } })).toBe('mistral')
		expect(f.runProvider(undefined, {})).toBe('—')
	})
})

// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2027 Conduction B.V.
import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import RunProviderCell from '../../src/components/runs/RunProviderCell.vue'

const t = (_app, text, vars = {}) => text.replace(/\{(\w+)\}/g, (_m, key) => String(vars[key]))
globalThis.t = t

function render(row) {
	return mount(RunProviderCell, { props: { row }, global: { mocks: { t } } }).text()
}

describe('RunProviderCell (declarative-pages-mixed-2-runs)', () => {
	it('names the provider and what it declares it does with the data', () => {
		const text = render({ providerDisclosure: { provider: 'mistral', dataUse: 'no-training' } })
		expect(text).toContain('mistral')
		expect(text).toContain('Never trains on your data')
	})

	it('lists every attempt when a fallback was taken', () => {
		const text = render({
			providerDisclosure: { provider: 'ollama', dataUse: 'zero-retention' },
			providerAttempts: [
				{ provider: 'mistral', model: 'large', outcome: 'rate_limit' },
				{ provider: 'ollama', model: 'llama', outcome: 'answered' },
			],
		})
		expect(text).toContain('mistral large')
		expect(text).toContain('ollama llama')
	})

	it('shows a dash without a provider', () => {
		expect(render({})).toBe('—')
	})
})

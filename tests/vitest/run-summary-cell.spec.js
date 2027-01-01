// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2027 Conduction B.V.
import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import RunSummaryCell from '../../src/components/runs/RunSummaryCell.vue'

const t = (_app, text, vars = {}) => text.replace(/\{(\w+)\}/g, (_m, key) => String(vars[key]))

function mounted(row) {
	return mount(RunSummaryCell, { props: { row }, global: { mocks: { t } } })
}

describe('RunSummaryCell (declarative-pages-mixed-2-runs)', () => {
	it('shows the summary, or a dash without one', () => {
		expect(mounted({ summary: 'Wrote the weekly report' }).text()).toContain('Wrote the weekly report')
		expect(mounted({}).text()).toBe('—')
	})

	it('lists the computer actions of the run', () => {
		const wrapper = mounted({ summary: 'x', computerActions: [{ action: 'screenshot', target: 'desktop' }] })
		expect(wrapper.find('[data-testid="run-computer-actions"]').text()).toContain('Screenshot of desktop')
	})

	it('shows the code that ran', () => {
		const wrapper = mounted({ summary: 'x', codeRuns: [{ language: 'python', code: 'print(1)', exitCode: 0 }] })
		expect(wrapper.find('[data-testid="run-code-source"]').text()).toBe('print(1)')
		expect(wrapper.find('[data-testid="run-code-runs"]').text()).toContain('Ran python')
	})
})

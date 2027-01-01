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

	it("lists the computer actions a run recorded, with the approval and the screen's hash, never an image", () => {
		const row = {
			id: 'r9',
			agentId: 'a1',
			agentName: 'Samenvatter',
			status: 'ok',
			summary: 'Formulier opgeslagen',
			computerActions: [
				{
					target: 'Werkplek 03',
					action: 'screenshot',
					screenshot: { sha256: 'abcdef0123456789', bytes: 2048 },
				},
				{
					target: 'Werkplek 03',
					action: 'click',
					x: 412,
					y: 230,
					approvalId: 'ap-1',
				},
				{
					target: 'Werkplek 03',
					action: 'type',
					text: '[redacted]',
				},
				{ target: 'Werkplek 03', action: 'key', keys: 'ctrl+s' },
			],
		}
		const w = mounted(row)

		const items = w
			.findAll('[data-testid="run-computer-actions"] li')
			.map((li) => li.text().replace(/\s+/g, ' '))
		expect(items).toEqual([
			'Screenshot of Werkplek 03 Screen abcdef012345, 2048 bytes, not kept',
			'Clicked at 412, 230 on Werkplek 03 Approval ap-1',
			'Typed "[redacted]" on Werkplek 03',
			'Pressed ctrl+s on Werkplek 03',
		])
		expect(w.find('[data-testid="run-computer-actions"] img').exists()).toBe(
			false,
		)
	})
	it('shows the code a run ran and its recorded outputs, as the record kept them', () => {
		const row = {
			id: 'r10',
			agentId: 'a1',
			agentName: 'Rekenaar',
			status: 'ok',
			summary: 'Berekend',
			codeRuns: [
				{
					language: 'python',
					code: 'print(1 + 1)',
					exitCode: 0,
					stdout: 'mail *** 2',
					stdoutTruncated: true,
					stderr: '',
					stderrTruncated: false,
				},
				{
					language: 'python',
					code: 'while True: pass',
					timedOut: true,
					outputWithheld: true,
				},
			],
		}
		const w = mounted(row)

		const items = w.findAll('[data-testid="run-code-runs"] > li')
		expect(items).toHaveLength(2)
		expect(items[0].text()).toContain('Ran python: exit code 0')
		expect(items[0].find('[data-testid="run-code-source"]').text()).toBe(
			'print(1 + 1)',
		)
		expect(items[0].find('[data-testid="run-code-stdout"]').text()).toBe(
			'mail *** 2',
		)
		expect(items[0].find('[data-testid="run-code-stderr"]').exists()).toBe(false)
		expect(items[0].text()).toContain('Cut to the first 4 KB')
		expect(items[1].text()).toContain('Ran python: timed out')
		expect(items[1].text()).toContain(
			'Output not kept: no redaction was available',
		)
		expect(items[1].find('[data-testid="run-code-stdout"]').exists()).toBe(false)
	})
	it('shows no code list for a run that ran no code', () => {
		expect(mounted({ summary: 'x' }).find('[data-testid="run-code-runs"]').exists()).toBe(false)
	})
})

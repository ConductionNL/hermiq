/*!
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * GuardrailPolicyFields: which option a stored action shows and what a pick,
 * a cleared select and a tool-policy edit report to the parent.
 */

import { describe, expect, it, vi } from 'vitest'

const { default: GuardrailPolicyFields } =
	await import('../../src/components/GuardrailPolicyFields.vue')

const options = [
	{ label: 'Off', value: 'off' },
	{ label: 'Block', value: 'block' },
]

/**
 * The component's methods bound to a context that records what it emits.
 *
 * @return {object} The context.
 */
function context() {
	const c = { $emit: vi.fn() }
	for (const [name, fn] of Object.entries(GuardrailPolicyFields.methods)) {
		c[name] = fn.bind(c)
	}
	return c
}

describe('GuardrailPolicyFields', () => {
	it('shows the option of a stored action, else the first option', () => {
		const c = context()
		expect(c.actionOption('block', options)).toBe(options[1])
		expect(c.actionOption('unknown', options)).toBe(options[0])
		expect(c.actionOption(undefined, options)).toBe(options[0])
	})

	it('reports a picked action as a field and its value', () => {
		const c = context()
		c.pick('inputPiiAction', options[1])
		expect(c.$emit).toHaveBeenCalledWith('change', {
			field: 'inputPiiAction',
			value: 'block',
		})
	})

	it('treats a cleared select as off', () => {
		const c = context()
		c.pick('outputPiiAction', null)
		expect(c.$emit).toHaveBeenCalledWith('change', {
			field: 'outputPiiAction',
			value: 'off',
		})
	})

	it('requires the draft and both option lists, and emits change', () => {
		const { props, emits } = GuardrailPolicyFields
		expect(props.draft.required).toBe(true)
		expect(props.piiOptions.required).toBe(true)
		expect(props.injectionOptions.required).toBe(true)
		expect(emits).toEqual(['change'])
	})
})

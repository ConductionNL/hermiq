// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// declarative-pages (hermiq#3008): the Guardrail policy pages are manifest
// config. Each function the old GuardrailPolicySettings page offered is
// asserted here against the manifest: list the policies, open one, edit its
// filters, tool policy and enabled state, and the no-rights refusal.

import { describe, expect, it } from 'vitest'
import routes from '../../appinfo/routes.php?raw'
import manifest from '../../src/manifest.json'

const page = (id) => manifest.pages.find((candidate) => candidate.id === id)

describe('the Guardrail policy pages', () => {
	it('list the policies the caller may see, from the guardrail policies endpoint', () => {
		const list = page('GuardrailPolicy')
		expect(list).toMatchObject({ route: '/guardrail-policy', type: 'index' })
		expect(list.config).toMatchObject({
			entitySource: 'endpoint',
			sourceConfig: { url: '/apps/hermiq/api/guardrail-policies', rowsPath: 'policies' },
			rowKey: 'id',
			rowRoute: 'GuardrailPolicyDetail',
		})
		expect(list.config.columns.map((column) => column.key)).toEqual(['organisation', 'source', 'enabled'])
	})

	it('open one policy in a form page that loads and saves it through its own address', () => {
		const form = page('GuardrailPolicyDetail')
		expect(form).toMatchObject({ route: '/guardrail-policy/:id', type: 'form' })
		expect(form.config).toMatchObject({
			loadEndpoint: '/apps/hermiq/api/guardrail-policies/:id',
			recordPath: 'policy',
			submitEndpoint: '/apps/hermiq/api/guardrail-policies/{id}',
			submitMethod: 'PUT',
		})
		expect(routes).toMatch(/guardrailPolicy#show', 'url' => '\/api\/guardrail-policies\/\{policyId\}', 'verb' => 'GET'/)
		expect(routes).toMatch(/guardrailPolicy#update/)
	})

	it('edit the filters, the tool policy and the enabled state', () => {
		const fields = page('GuardrailPolicyDetail').config.fields
		expect(fields.map((field) => field.key)).toEqual([
			'enabled', 'inputPiiAction', 'promptInjectionAction', 'outputPiiAction', 'toolPolicy',
		])
		expect(fields.find((field) => field.key === 'inputPiiAction').enum).toEqual(['off', 'redact', 'block'])
		expect(fields.find((field) => field.key === 'promptInjectionAction').enum).toEqual(['off', 'block'])
		expect(fields.find((field) => field.key === 'toolPolicy').widget).toBe('sub-objects')
	})

	it('say who may administer a policy when the caller may not', () => {
		expect(page('GuardrailPolicyDetail').config.refusedText).toBe(
			'Guardrail policy administration is available to organisation owners and instance admins.',
		)
	})

	it('create a policy for an organisation the caller governs that has none yet', () => {
		expect(page('GuardrailPolicy').config.headerActions).toEqual([
			expect.objectContaining({ handler: 'navigate', route: 'GuardrailPolicyNew' }),
		])
		const create = page('GuardrailPolicyNew')
		expect(create).toMatchObject({ route: '/guardrail-policy/new', type: 'form' })
		expect(create.config).toMatchObject({
			mode: 'create',
			submitEndpoint: '/apps/hermiq/api/guardrail-policies',
			submitMethod: 'POST',
		})
		expect(create.config.fields[0]).toMatchObject({
			key: 'organisation',
			type: 'enum',
			required: true,
			optionsEndpoint: '/apps/hermiq/api/guardrail-policies/organisations',
			optionsPath: 'organisations',
			optionValue: 'id',
			optionLabel: 'label',
		})
		expect(create.config.fields.map((field) => field.key)).toEqual([
			'organisation', 'enabled', 'inputPiiAction', 'promptInjectionAction', 'outputPiiAction',
		])
		expect(routes).toMatch(/guardrailPolicy#organisations', 'url' => '\/api\/guardrail-policies\/organisations', 'verb' => 'GET'/)
		expect(routes).toMatch(/guardrailPolicy#create', 'url' => '\/api\/guardrail-policies', 'verb' => 'POST'/)
		// The literal path is registered before the {policyId} matcher.
		expect(routes.indexOf('guardrailPolicy#organisations')).toBeLessThan(routes.indexOf('guardrailPolicy#show'))
		// The create page comes before the /:id page, so "new" is never read as an id.
		const ids = manifest.pages.map((candidate) => candidate.id)
		expect(ids.indexOf('GuardrailPolicyNew')).toBeLessThan(ids.indexOf('GuardrailPolicyDetail'))
	})

	it('render through no custom component', () => {
		expect(page('GuardrailPolicy').component).toBeUndefined()
		expect(page('GuardrailPolicyDetail').component).toBeUndefined()
		expect(page('GuardrailPolicyNew').component).toBeUndefined()
	})
})

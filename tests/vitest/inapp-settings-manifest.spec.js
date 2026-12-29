/*!
 * SPDX-License-Identifier: EUPL-1.2
 * Copyright (C) 2026 Conduction B.V.
 *
 * The settings foldout holds Guardrail policy, Algorithm register, MCP tools and
 * Compliance, and the Algorithm register lists high-risk features only
 * (openspec/specs/inapp-settings-section/spec.md).
 */

import { describe, expect, it } from 'vitest'
import manifest from '../../src/manifest.json'

const menuEntry = (id) => manifest.menu.find((entry) => entry.id === id)
const page = (id) => manifest.pages.find((candidate) => candidate.id === id)

describe('settings foldout in the manifest', () => {
	it.each(['GuardrailPolicy', 'AlgorithmRegister', 'McpTools', 'Compliance'])(
		'%s is an entry in the settings foldout, not a top-level item',
		(id) => {
			expect(menuEntry(id)?.section).toBe('settings')
		},
	)

	it('keeps the MCP tools route and page', () => {
		expect(menuEntry('McpTools').route).toBe('McpTools')
		expect(page('McpTools').route).toBe('/mcp-tools')
	})

	it('gives every foldout entry its own place in the order', () => {
		const orders = manifest.menu
			.filter((entry) => entry.section === 'settings')
			.map((entry) => entry.order)
		expect(new Set(orders).size).toBe(orders.length)
	})
})

describe('Algorithm register page', () => {
	it('lists only high-risk AI features', () => {
		const config = page('AlgorithmRegister').config
		expect(config.schema).toBe('agentaifeature')
		expect(config.filter).toEqual({ riskCategory: 'high' })
	})
})

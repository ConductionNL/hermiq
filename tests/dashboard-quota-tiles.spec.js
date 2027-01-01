#!/usr/bin/env node
// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// dashboard-quota-tiles.spec.js: the Dashboard shows the organisation's quota
// as two declarative stat tiles, and Tenant ops no longer shows it.
//
// Usage: node tests/dashboard-quota-tiles.spec.js
//
// @spec openspec/specs/dashboard-org-widgets/spec.md#requirement-the-dashboard-quota-widget-must-be-registered-as-a-manifest-driven-custom-widget-not-bespoke-page-markup
// @spec openspec/specs/dashboard-org-widgets/spec.md#requirement-tenant-ops-must-no-longer-display-organisation-quota-usage

'use strict'

const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const test = require('node:test')

const ROOT = path.join(__dirname, '..')
const manifest = JSON.parse(
	fs.readFileSync(path.join(ROOT, 'src', 'manifest.json'), 'utf8'),
)
const QUOTA_URL = '/apps/hermiq/api/tenant-ops/quota'

/**
 * @param {unknown} node Any part of the manifest.
 * @param {object[]} found Collected stat widgets that read the quota endpoint.
 * @return {object[]} The widgets.
 */
function quotaTiles(node, found = []) {
	if (Array.isArray(node)) {
		node.forEach((entry) => quotaTiles(entry, found))
	} else if (node && typeof node === 'object') {
		if (
			node.type === 'stat'
			&& node.content
			&& node.content.endpointSource
			&& node.content.endpointSource.url === QUOTA_URL
		) {
			found.push(node)
		}
		Object.values(node).forEach((value) => quotaTiles(value, found))
	}
	return found
}

const dashboard = manifest.pages.find((page) => page.id === 'Dashboard')
const tiles = quotaTiles(dashboard)

test('the Dashboard declares a quota tile for schedules and one for agents in use', () => {
	assert.ok(dashboard, 'the manifest has a Dashboard page')
	assert.deepEqual(tiles.map((tile) => tile.id).sort(), [
		'quota-agents',
		'quota-schedules',
	])
})

test('each quota tile reads its count and its limit from the quota endpoint', () => {
	const byId = Object.fromEntries(tiles.map((tile) => [tile.id, tile.content]))
	assert.equal(byId['quota-schedules'].valueField, 'schedules.count')
	assert.equal(byId['quota-schedules'].limitField, 'schedules.limit')
	assert.equal(byId['quota-agents'].valueField, 'agents.count')
	assert.equal(byId['quota-agents'].limitField, 'agents.limit')
})

test('a quota tile never hardcodes a limit: the limit comes from a field', () => {
	for (const tile of tiles) {
		assert.equal(typeof tile.content.limitField, 'string')
		assert.equal(tile.content.limit, undefined)
	}
})

test('the page lays out both quota tiles in its grid', () => {
	const layout = JSON.stringify(dashboard.config.layout || [])
	assert.ok(layout.includes('quota-schedules'), 'quota-schedules is in the layout')
	assert.ok(layout.includes('quota-agents'), 'quota-agents is in the layout')
})

test('the registry holds no quota widget and the bespoke component is gone', () => {
	const registry = fs.readFileSync(path.join(ROOT, 'src', 'registry.js'), 'utf8')
	assert.equal(
		/QuotaStatWidget|quota-usage/i.test(
			registry.replace(/\/\*[\s\S]*?\*\//g, ''),
		),
		false,
	)
	assert.equal(
		fs.existsSync(
			path.join(ROOT, 'src', 'views', 'widgets', 'QuotaStatWidget.vue'),
		),
		false,
	)
})

test('Tenant ops shows no quota usage section', () => {
	const view = fs.readFileSync(
		path.join(ROOT, 'src', 'views', 'TenantOps.vue'),
		'utf8',
	)
	const code = view
		.replace(/<!--[\s\S]*?-->/g, '')
		.replace(/\/\*[\s\S]*?\*\//g, '')
		.replace(/^\s*\/\/.*$/gm, '')
	assert.equal(/Quota usage/i.test(code), false)
	assert.equal(/tenant-ops\/quota/.test(code), false)
})

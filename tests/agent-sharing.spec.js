#!/usr/bin/env node
// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// agent-sharing.spec.js: the three sharing choices of the agent form and the
// three stored fields they write (agents-sharing-and-catalog-columns).
//
// Usage:
//   node tests/agent-sharing.spec.js
//
// @spec openspec/changes/archive/2026-12-05-agents-sharing-and-catalog-columns/specs/agent-management-ui/spec.md#requirement-an-agent-owner-decides-who-can-use-the-agent-req-agshare-001

'use strict'

const assert = require('assert')
const path = require('path')
const { pathToFileURL } = require('url')

const ROOT = path.resolve(__dirname, '..')

;(async () => {
	const { sharingOf, sharingFields } = await import(
		pathToFileURL(path.join(ROOT, 'src/utils/agentSharing.js')).href
	)
	const failures = []
	const check = (name, fn) => {
		try {
			fn()
			console.log(`ok - ${name}`)
		} catch (e) {
			failures.push(name)
			console.log(`not ok - ${name}\n  ${e.message}`)
		}
	}

	check(
		'a new or unset agent reads as only me when private, organisation otherwise',
		() => {
			assert.strictEqual(sharingOf({ isPrivate: true }), 'only-me')
			assert.strictEqual(sharingOf({}), 'organisation')
			assert.strictEqual(
				sharingOf({ isPrivate: true, groups: ['planning-desk'] }),
				'people-and-groups',
			)
		},
	)

	check('only me clears the people and the groups', () => {
		assert.deepStrictEqual(
			sharingFields('only-me', ['carol'], ['planning-desk']),
			{ isPrivate: true, invitedUsers: [], groups: [] },
		)
	})

	check('people and groups stores both lists, private', () => {
		assert.deepStrictEqual(
			sharingFields('people-and-groups', ['carol'], ['planning-desk']),
			{ isPrivate: true, invitedUsers: ['carol'], groups: ['planning-desk'] },
		)
	})

	check('everyone in the organisation keeps the lists and opens the agent', () => {
		assert.deepStrictEqual(sharingFields('organisation', ['carol'], []), {
			isPrivate: false,
			invitedUsers: ['carol'],
			groups: [],
		})
	})

	// REQ-AGSHARE-004, the page half: an organisation admin on a private agent
	// they cannot otherwise use sees name, owner, status and sharing, never the
	// prompt or the tools. The gate is hermiq's own GET /api/agents/{id}, which
	// answers that admin the reduced row carrying visibleBecause.
	const manifest = require(path.join(ROOT, 'src/manifest.json'))
	const detail = manifest.pages.find((page) => page.id === 'AgentDetail').config
	const widget = (id) => detail.widgets.find((w) => w.id === id)
	const gate = {
		endpoint: '/apps/hermiq/api/agents/@objectId',
		field: 'visibleBecause',
		op: 'empty',
	}

	check('the agent page shows owner, status and sharing', () => {
		const core = widget('agent-core').content
		assert.ok(core.include.includes('active'))
		assert.ok(core.include.includes('isPrivate'))
		assert.strictEqual(core.overrides.active.formatter, 'agentStatus')
		assert.strictEqual(core.overrides.isPrivate.formatter, 'agentSharing')
		assert.match(detail.headerMeta, /\{@self\.owner\|user\}/)
	})

	check('the prompt sits only in a card the reduced row hides', () => {
		assert.ok(!widget('agent-core').content.include.includes('prompt'))
		assert.deepStrictEqual(widget('agent-prompt').content.include, ['prompt'])
		assert.deepStrictEqual(widget('agent-prompt').visibleWhen, gate)
		assert.ok(detail.layout.some((entry) => entry.widgetId === 'agent-prompt'))
	})

	check('the tool grants and the tool activity follow the same gate', () => {
		assert.deepStrictEqual(widget('agent-tool-governance').visibleWhen, gate)
		assert.deepStrictEqual(widget('agent-tool-activity').visibleWhen, gate)
	})

	if (failures.length > 0) {
		process.exit(1)
	}
})()

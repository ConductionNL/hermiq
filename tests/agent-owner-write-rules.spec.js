#!/usr/bin/env node
// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// agent-owner-write-rules.spec.js: the Agent schema keeps writes with the
// owner, keeps the read path open for shared agents, and starts every new agent
// with an empty delegation allowlist.
//
// Usage:
//   node tests/agent-owner-write-rules.spec.js
//
// @spec openspec/specs/agent-management-ui/spec.md#requirement-only-an-agents-owner-may-change-it

'use strict'

const assert = require('assert')
const fs = require('fs')
const path = require('path')

const ROOT = path.resolve(__dirname, '..')
const register = JSON.parse(
	fs.readFileSync(path.join(ROOT, 'lib/Settings/hermiq_register.json'), 'utf8'),
)
const agent = register.components.schemas.Agent
const authorization = agent.authorization || {}

const failures = []
function check(name, fn) {
	try {
		fn()
		console.log(`ok - ${name}`)
	} catch (e) {
		failures.push(name)
		console.log(`not ok - ${name}\n  ${e.message}`)
	}
}

// Whether a rule hands the action to everybody signed in.
function opensToEveryone(rules) {
	return (rules || []).some((rule) =>
		typeof rule === 'string'
			? rule === 'authenticated' || rule === 'public'
			: (rule.group === 'authenticated' || rule.group === 'public')
				&& !rule.match,
	)
}

check(
	'a non-owner cannot rewrite an agent: update and delete are not opened to everyone',
	() => {
		assert.strictEqual(opensToEveryone(authorization.update), false)
		assert.strictEqual(opensToEveryone(authorization.delete), false)
	},
)

check(
	'a non-owner cannot repoint an agent: no rule matches on a field a user can set',
	() => {
		for (const action of ['update', 'delete']) {
			for (const rule of authorization[action] || []) {
				assert.strictEqual(
					typeof rule === 'string' || rule.match === undefined,
					true,
					`${action} must not depend on a matched field`,
				)
			}
		}
	},
)

check(
	'a non-owner who may see an agent still sees it: read keeps the sharing fields',
	() => {
		const matches = (authorization.read || []).map((rule) =>
			JSON.stringify(rule.match || {}),
		)
		for (const field of ['isPrivate', 'invitedUsers', 'groups']) {
			assert.ok(
				matches.some((m) => m.includes(`"${field}"`)),
				`read must still admit by ${field}`,
			)
		}
	},
)

check(
	'any signed-in user may create an agent, so the owner is whoever creates it',
	() => {
		assert.deepStrictEqual(authorization.create, ['authenticated'])
	},
)

check(
	'a newly created agent cannot delegate: the allowlist defaults to empty',
	() => {
		const property = agent.properties.delegationAllowlist
		assert.strictEqual(property.type, 'array')
		assert.deepStrictEqual(property.default, [])
		assert.strictEqual(property.items.format, 'uuid')
	},
)

if (failures.length > 0) {
	console.error(`\n${failures.length} failed`)
	process.exit(1)
}
console.log('\nall passed')

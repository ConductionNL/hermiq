#!/usr/bin/env node
// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// regression-project.spec.js: the default Playwright project runs real specs.
//
// Usage: node tests/regression-project.spec.js
//
// @spec openspec/specs/testing-strategy/spec.md#requirement-the-default-playwright-regression-project-must-run-at-least-one-real-spec

'use strict'

const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const test = require('node:test')

const ROOT = path.join(__dirname, '..')
const config = fs.readFileSync(path.join(ROOT, 'playwright.config.ts'), 'utf8')
const specs = fs
	.readdirSync(path.join(ROOT, 'tests', 'e2e'))
	.filter((file) => file.endsWith('.spec.ts'))

/**
 * @param {string} file A spec file name under tests/e2e.
 * @return {boolean} Whether the file asserts something (an `expect(` call).
 */
function asserts(file) {
	return /\bexpect\(/.test(
		fs.readFileSync(path.join(ROOT, 'tests', 'e2e', file), 'utf8'),
	)
}

test('the default project is named chromium and only skips the documentation screenshots', () => {
	assert.match(config, /name:\s*'chromium'/)
	const ignore = config
		.slice(config.indexOf("name: 'chromium'"))
		.match(/testIgnore:\s*\[([^\]]*)\]/)
	assert.ok(ignore, 'the chromium project declares a testIgnore list')
	assert.deepEqual(ignore[1].match(/'[^']+'/g), ["'**/docs-screenshots.spec.ts'"])
})

test('at least one spec the default project runs makes assertions', () => {
	const run = specs.filter((file) => file !== 'docs-screenshots.spec.ts')
	assert.ok(run.length > 0, 'the default project matches spec files')
	assert.ok(run.some(asserts), 'one of them asserts something')
})

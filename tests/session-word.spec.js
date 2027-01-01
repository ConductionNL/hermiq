#!/usr/bin/env node
// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// session-word.spec.js: the session surface (the Chat page and its session
// modals) says "session", never "conversation", in its source and in the
// English and Dutch strings it renders (session-surface).
//
// Usage:
//   node tests/session-word.spec.js
//
// @spec openspec/specs/session-surface/spec.md#requirement-the-application-must-use-one-word-for-a-session

'use strict'

const assert = require('assert')
const fs = require('fs')
const path = require('path')

const ROOT = path.resolve(__dirname, '..')

/** The session surface: the Chat page and its session modals. */
const SURFACE = [
	'src/views/Chat.vue',
	...fs
		.readdirSync(path.join(ROOT, 'src/modals'))
		.filter((name) => /^Session\w*Modal\.vue$/.test(name))
		.map((name) => `src/modals/${name}`),
]

/**
 * The exceptions the requirement allows on a line that names "conversation":
 * the conversational-authoring spec name and a spec or change path (its anchor
 * repeats an older requirement title).
 */
const ALLOWED_LINE = [/hermiq-skill-conversational-authoring/, /@spec openspec\//]

/**
 * Every source string the files translate.
 *
 * @param {string} source The file contents.
 * @return {string[]} The first arguments of t('hermiq', ...) and n('hermiq', ...).
 */
function translatedStrings(source) {
	const found = []
	const re =
		/\bn?t\(\s*'hermiq',\s*'((?:[^'\\]|\\.)*)'(?:,\s*'((?:[^'\\]|\\.)*)')?/g
	let m
	while ((m = re.exec(source)) !== null) {
		found.push(m[1].replace(/\\'/g, "'"))
		if (m[2] !== undefined) {
			found.push(m[2].replace(/\\'/g, "'"))
		}
	}
	return found
}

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

const sources = SURFACE.map((file) => [
	file,
	fs.readFileSync(path.join(ROOT, file), 'utf8'),
])
const strings = sources.flatMap(([, source]) => translatedStrings(source))

check('the surface has its page and its rename and delete modals', () => {
	assert.ok(SURFACE.includes('src/modals/SessionRenameModal.vue'))
	assert.ok(SURFACE.includes('src/modals/SessionDeleteModal.vue'))
	assert.ok(strings.length > 50, `only ${strings.length} strings found`)
})

check('a grep for "conversation" finds only the allowed names', () => {
	const hits = []
	for (const [file, source] of sources) {
		source.split('\n').forEach((line, i) => {
			if (
				/conversation/i.test(line)
				&& !ALLOWED_LINE.some((re) => re.test(line))
			) {
				hits.push(`${file}:${i + 1}: ${line.trim()}`)
			}
		})
	}
	assert.deepStrictEqual(hits, [])
})

check('no English string on the surface says "conversation"', () => {
	assert.deepStrictEqual(
		strings.filter((s) => /conversation/i.test(s)),
		[],
	)
})

check(
	'no Dutch string on the surface says "conversation", except for a Talk room',
	() => {
		const nl = JSON.parse(
			fs.readFileSync(path.join(ROOT, 'l10n/nl.json'), 'utf8'),
		).translations
		const bad = strings.filter((key) => {
			const value = nl[key]
			if (typeof value !== 'string' || !/gesprek|conversatie/i.test(value)) {
				return false
			}
			// Talk calls a room a "gesprek"; the requirement keeps Talk's own word.
			return !/\bTalk\b/.test(key)
		})
		assert.deepStrictEqual(bad, [])
	},
)

if (failures.length > 0) {
	console.log(`\n${failures.length} failing`)
	process.exit(1)
}
console.log('\nall passing')

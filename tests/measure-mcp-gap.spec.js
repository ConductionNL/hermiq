#!/usr/bin/env node
// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// measure-mcp-gap.spec.js — the persistent-llm-process measurement reads the
// gap it is meant to read, and does not call a pool that never hit faster.
//
// Usage:
//   node tests/measure-mcp-gap.spec.js
//
// Exit codes:
//   0 — every assertion holds.
//   1 — one or more assertions failed.
//
// @spec openspec/changes/persistent-llm-process/tasks.md#3-measure

'use strict'

const assert = require('assert')
const {
	parseLine,
	measure,
	summarise,
	compare,
	main,
} = require('../scripts/measure-mcp-gap.js')

const failures = []

/**
 * Run one named check and record its failure instead of stopping.
 *
 * @param {string} name What the check proves.
 * @param {function(): void} fn The assertions.
 */
function check(name, fn) {
	try {
		fn()
		console.log(`ok   ${name}`)
	} catch (e) {
		failures.push(name)
		console.log(`FAIL ${name}\n     ${e.message}`)
	}
}

/**
 * One access log line in the LogFormat the script's header asks for.
 *
 * @param {string} time Time of day with milliseconds, e.g. 12:00:01.250.
 * @param {string} method HTTP method.
 * @param {string} path Request path.
 * @return {string} The line.
 */
function line(time, method, path) {
	return `127.0.0.1 - admin [26/Dec/2026:${time} +0100] "${method} ${path} HTTP/1.1" 200 42`
}

const SEND = '/index.php/apps/hermiq/api/chat/send'
const MCP = '/apps/hermiq/api/mcp/run'

const COLD = [
	line('12:00:00.000', 'POST', SEND),
	line('12:00:00.100', 'GET', '/apps/hermiq/api/chat/history'),
	line('12:00:04.200', 'POST', MCP),
	line('12:00:04.900', 'POST', MCP),
	line('12:01:00.000', 'POST', SEND),
	line('12:01:04.000', 'POST', MCP),
	line('12:02:00.000', 'POST', SEND),
	line('12:02:04.400', 'POST', MCP),
].join('\n')

const POOLED = [
	line('13:00:00.000', 'POST', SEND),
	line('13:00:00.300', 'POST', MCP),
	line('13:01:00.000', 'POST', SEND),
	line('13:01:00.500', 'POST', MCP),
	line('13:02:00.000', 'POST', SEND),
	line('13:02:00.400', 'POST', MCP),
].join('\n')

check('a line yields its UTC start time with milliseconds', () => {
	const r = parseLine(line('12:00:01.250', 'POST', SEND))
	assert.strictEqual(r.at, Date.UTC(2026, 11, 26, 11, 0, 1, 250))
	assert.strictEqual(r.method, 'POST')
	assert.strictEqual(r.path, SEND)
	assert.strictEqual(r.precise, true)
})

check('a line without a request is skipped', () => {
	assert.strictEqual(
		parseLine('AH00558: apache2: Could not reliably determine'),
		null,
	)
})

check('each turn is paired with its first MCP request only', () => {
	assert.deepStrictEqual(measure(COLD).gaps, [4200, 4000, 4400])
})

check('a turn with no MCP request before the next turn counts as unmatched', () => {
	const r = measure(
		[
			line('12:00:00.000', 'POST', SEND),
			line('12:00:10.000', 'POST', SEND),
			line('12:00:11.000', 'POST', MCP),
		].join('\n'),
	)
	assert.deepStrictEqual(r.gaps, [1000])
	assert.strictEqual(r.unmatched, 1)
})

check(
	'an MCP request before any turn is ignored, and a trailing turn is unmatched',
	() => {
		const r = measure(
			[
				line('11:59:59.000', 'POST', MCP),
				line('12:00:00.000', 'POST', SEND),
			].join('\n'),
		)
		assert.deepStrictEqual(r.gaps, [])
		assert.strictEqual(r.unmatched, 1)
	},
)

check('whole-second times are counted as imprecise', () => {
	const text = [
		'127.0.0.1 - - [26/Dec/2026:12:00:00 +0000] "POST /apps/hermiq/api/chat/send HTTP/1.1" 200 1',
		'127.0.0.1 - - [26/Dec/2026:12:00:04 +0000] "POST /apps/hermiq/api/mcp/run HTTP/1.1" 200 1',
	].join('\n')
	const r = measure(text)
	assert.deepStrictEqual(r.gaps, [4000])
	assert.strictEqual(r.imprecise, 1)
})

check('the summary gives median and p90 by nearest rank', () => {
	const s = summarise({ gaps: [4200, 4000, 4400], unmatched: 0, imprecise: 0 })
	assert.deepStrictEqual(
		[s.turns, s.median, s.p90, s.min, s.max],
		[3, 4200, 4400, 4000, 4400],
	)
})

check('a pool that hit and saved time is reported faster', () => {
	const c = compare(summarise(measure(COLD)), summarise(measure(POOLED)), {
		hitRate: 0.67,
	})
	assert.strictEqual(c.verdict, 'faster')
	assert.strictEqual(c.savedMs, 3800)
})

check('a zero hit rate is never reported as an improvement', () => {
	const c = compare(summarise(measure(COLD)), summarise(measure(POOLED)), {
		hitRate: 0,
	})
	assert.strictEqual(c.verdict, 'pool-never-hit')
})

check('without the pool answer the difference is not attributed to the pool', () => {
	assert.strictEqual(
		compare(summarise(measure(COLD)), summarise(measure(POOLED)), null).verdict,
		'hit-rate-unknown',
	)
})

check('a pooled run that is not faster says so', () => {
	assert.strictEqual(
		compare(summarise(measure(POOLED)), summarise(measure(COLD)), { hitRate: 1 })
			.verdict,
		'not-faster',
	)
})

check('the command line compares two logs and prints the verdict', () => {
	const files = {
		'cold.log': COLD,
		'pooled.log': POOLED,
		'pool.json': JSON.stringify({
			hits: 2,
			spawns: 1,
			cold: 0,
			fallbacks: 0,
			hitRate: 0,
		}),
	}
	const r = main(
		['--before', 'cold.log', '--after', 'pooled.log', '--pool', 'pool.json'],
		(f) => files[f],
	)
	assert.strictEqual(r.code, 0)
	assert.match(
		r.out,
		/median gap 4200 ms -> 400 ms \(3800 ms saved, 10% of before\)/,
	)
	assert.match(r.out, /pool never hit/)
})

check('the command line refuses an empty log and bad arguments', () => {
	assert.strictEqual(main(['empty.log'], () => '').code, 1)
	assert.strictEqual(main(['--before', 'a.log'], () => '').code, 2)
})

if (failures.length > 0) {
	console.log(`\n${failures.length} check(s) failed`)
	process.exit(1)
}
console.log('\nall checks passed')

#!/usr/bin/env node
// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// measure-mcp-gap.js — the persistent-llm-process acceptance measurement.
//
// It reads an Apache access log and measures, for every chat turn, the gap
// from the start of `POST /apps/hermiq/api/chat/send` to the start of the
// first `POST /apps/hermiq/api/mcp/run` after it: the interval a pooled CLI
// process is meant to collapse (design D4, tasks.md section 3). It never
// times `claude --version`, which skips the work being measured.
//
// The log needs request START times with millisecond precision. Apache's
// default %t has whole seconds only, so set, for the measurement:
//
//   LogFormat "%h %l %u [%{%d/%b/%Y:%H:%M:%S}t.%{msec_frac}t %{%z}t] \"%r\" %>s %b" hermiq_gap
//
// Run the same prompt on the same instance once with the pool off (before)
// and once with it on (after), on a quiet machine, one turn at a time: turns
// are paired with the next MCP request, so concurrent users mix up the pairs.
//
// Usage:
//   node scripts/measure-mcp-gap.js <access.log>
//   node scripts/measure-mcp-gap.js --before <cold.log> --after <pooled.log> [--pool <pool.json>]
//
// <pool.json> is the runner's `GET /pool` answer saved after the "after" run.
// With a hit rate of 0 the report says the pool never hit and does not call
// any difference an improvement (tasks.md: a zero hit rate cannot be reported
// as a latency improvement).
//
// Exit codes: 0 report written, 1 nothing to measure, 2 bad arguments.
//
// @spec openspec/changes/persistent-llm-process/tasks.md#3-measure

'use strict'

const fs = require('fs')

const TURN = /^\/(?:index\.php\/)?apps\/hermiq\/api\/chat\/send(?:\?|$)/
const MCP = /^\/(?:index\.php\/)?apps\/hermiq\/api\/mcp\/run(?:\?|$)/
const MONTHS = {
	Jan: 0,
	Feb: 1,
	Mar: 2,
	Apr: 3,
	May: 4,
	Jun: 5,
	Jul: 6,
	Aug: 7,
	Sep: 8,
	Oct: 9,
	Nov: 10,
	Dec: 11,
}
const LINE =
	/\[(\d{2})\/(\w{3})\/(\d{4}):(\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))? ([+-])(\d{2})(\d{2})\] "(\S+) (\S+)[^"]*"/

/**
 * Parse one access log line into its start time and request.
 *
 * @param {string} line One log line.
 * @return {{at: number, method: string, path: string, precise: boolean}|null} Null when the line is not a request.
 */
function parseLine(line) {
	const m = LINE.exec(line)
	if (m === null || !(m[2] in MONTHS)) {
		return null
	}
	const fraction = m[7] === undefined ? 0 : Number((m[7] + '000').slice(0, 3))
	const offset = (Number(m[9]) * 60 + Number(m[10])) * (m[8] === '-' ? -1 : 1)
	const utc = Date.UTC(
		Number(m[3]),
		MONTHS[m[2]],
		Number(m[1]),
		Number(m[4]),
		Number(m[5]),
		Number(m[6]),
		fraction,
	)
	return {
		at: utc - offset * 60000,
		method: m[11],
		path: m[12],
		precise: m[7] !== undefined,
	}
}

/**
 * Pair every chat turn with the first MCP request that starts after it and
 * before the next turn.
 *
 * @param {string} text The access log.
 * @return {{gaps: number[], unmatched: number, imprecise: number}} Gaps in milliseconds.
 */
function measure(text) {
	const requests = text
		.split('\n')
		.map(parseLine)
		.filter((r) => r !== null && r.method === 'POST')
	requests.sort((a, b) => a.at - b.at)
	const gaps = []
	let unmatched = 0
	let imprecise = 0
	let open = null
	for (const r of requests) {
		if (TURN.test(r.path)) {
			if (open !== null) {
				unmatched += 1
			}
			open = r
			continue
		}
		if (open !== null && MCP.test(r.path)) {
			gaps.push(r.at - open.at)
			imprecise += open.precise && r.precise ? 0 : 1
			open = null
		}
	}
	return { gaps, unmatched: unmatched + (open === null ? 0 : 1), imprecise }
}

/**
 * The value at a fraction of the sorted gaps (nearest rank).
 *
 * @param {number[]} sorted Ascending gaps.
 * @param {number} q Fraction between 0 and 1.
 * @return {number} The gap at that rank.
 */
function quantile(sorted, q) {
	return sorted[Math.max(0, Math.ceil(q * sorted.length) - 1)]
}

/**
 * Summarise one run's gaps.
 *
 * @param {{gaps: number[], unmatched: number, imprecise: number}} run The measured run.
 * @return {{turns: number, unmatched: number, imprecise: number, median: number|null, p90: number|null, min: number|null, max: number|null}} The summary.
 */
function summarise(run) {
	const sorted = [...run.gaps].sort((a, b) => a - b)
	const empty = sorted.length === 0
	return {
		turns: sorted.length,
		unmatched: run.unmatched,
		imprecise: run.imprecise,
		median: empty ? null : quantile(sorted, 0.5),
		p90: empty ? null : quantile(sorted, 0.9),
		min: empty ? null : sorted[0],
		max: empty ? null : sorted[sorted.length - 1],
	}
}

/**
 * Compare a cold run with a pooled run, honest about a pool that never hit.
 *
 * @param {object} before Summary of the run without the pool.
 * @param {object} after Summary of the run with the pool.
 * @param {{hitRate?: number}|null} pool The runner's GET /pool answer, if saved.
 * @return {{verdict: string, savedMs: number|null, ratio: number|null}} The comparison.
 */
function compare(before, after, pool) {
	if (before.median === null || after.median === null) {
		return { verdict: 'no-data', savedMs: null, ratio: null }
	}
	const savedMs = before.median - after.median
	const ratio = after.median / before.median
	if (pool !== null && Number(pool.hitRate) === 0) {
		return { verdict: 'pool-never-hit', savedMs, ratio }
	}
	if (pool === null) {
		return { verdict: 'hit-rate-unknown', savedMs, ratio }
	}
	return { verdict: savedMs > 0 ? 'faster' : 'not-faster', savedMs, ratio }
}

const VERDICTS = {
	'no-data':
		'One of the runs has no measured turn, so there is nothing to compare.',
	'pool-never-hit':
		'The pool never hit (hit rate 0), so this difference is not a pooling result and is not an improvement.',
	'hit-rate-unknown':
		'No GET /pool answer was given, so this difference cannot be attributed to the pool.',
	faster: 'Pooled turns reach their first MCP request sooner.',
	'not-faster':
		'Pooled turns do not reach their first MCP request sooner. Report this as it is.',
}

/**
 * Render a summary as text lines.
 *
 * @param {string} label Run name.
 * @param {object} s Summary.
 * @return {string[]} Lines.
 */
function renderSummary(label, s) {
	const lines = [
		`${label}: ${s.turns} turns measured, ${s.unmatched} without an MCP request`,
	]
	if (s.median !== null) {
		lines.push(
			`  median ${s.median} ms, p90 ${s.p90} ms, min ${s.min} ms, max ${s.max} ms`,
		)
	}
	if (s.imprecise > 0) {
		lines.push(
			`  ${s.imprecise} pairs have whole-second times only; set the LogFormat in this script's header`,
		)
	}
	return lines
}

/**
 * Run the command line.
 *
 * @param {string[]} argv Arguments after the script name.
 * @param {function(string): string} read Reads a file.
 * @return {{code: number, out: string}} Exit code and report.
 */
function main(argv, read) {
	const args = {}
	const rest = []
	for (let i = 0; i < argv.length; i++) {
		if (
			['--before', '--after', '--pool'].includes(argv[i])
			&& i + 1 < argv.length
		) {
			args[argv[i].slice(2)] = argv[++i]
		} else {
			rest.push(argv[i])
		}
	}
	if (rest.length === 1 && args.before === undefined && args.after === undefined) {
		const s = summarise(measure(read(rest[0])))
		return {
			code: s.turns === 0 ? 1 : 0,
			out: renderSummary('run', s).join('\n') + '\n',
		}
	}
	if (rest.length !== 0 || args.before === undefined || args.after === undefined) {
		return {
			code: 2,
			out: 'usage: measure-mcp-gap.js <log> | --before <log> --after <log> [--pool <pool.json>]\n',
		}
	}
	const before = summarise(measure(read(args.before)))
	const after = summarise(measure(read(args.after)))
	const pool = args.pool === undefined ? null : JSON.parse(read(args.pool))
	const c = compare(before, after, pool)
	const lines = [
		...renderSummary('before (cold)', before),
		...renderSummary('after (pooled)', after),
	]
	if (pool !== null) {
		lines.push(
			`pool: hit rate ${Number(pool.hitRate)}, hits ${pool.hits ?? '?'}, spawns ${pool.spawns ?? '?'}, cold ${pool.cold ?? '?'}, fallbacks ${pool.fallbacks ?? '?'}`,
		)
	}
	if (c.savedMs !== null) {
		lines.push(
			`median gap ${before.median} ms -> ${after.median} ms (${c.savedMs} ms saved, ${Math.round(c.ratio * 100)}% of before)`,
		)
	}
	lines.push(VERDICTS[c.verdict])
	return { code: c.verdict === 'no-data' ? 1 : 0, out: lines.join('\n') + '\n' }
}

if (require.main === module) {
	const result = main(process.argv.slice(2), (file) =>
		fs.readFileSync(file, 'utf8'),
	)
	process.stdout.write(result.out)
	process.exit(result.code)
}

module.exports = { parseLine, measure, summarise, compare, main }

/**
 * Unit tests for the pooled CLI processes (persistent-llm-process): the pool key
 * isolates conversations, a hit is sent only the new messages, a non-extension
 * spawns fresh, every failure before an answer falls back cold and is counted, a
 * repeated 401 reaps, a grant change reaps at once, and each turn's token is
 * handed to the relay for that turn only.
 *
 * Run: `node --test test/pool.test.js`.
 *
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @copyright 2026 Conduction B.V.
 *
 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
 */

'use strict'

const test = require('node:test')
const assert = require('node:assert')
const { EventEmitter } = require('events')
const { PassThrough } = require('stream')

const { createPool, newMessagesAfter } = require('../src/pool')

const KEY_A = 'a'.repeat(64)
const KEY_B = 'b'.repeat(64)
const AGENT = 'c'.repeat(64)

/**
 * A fake stream-json CLI: records each frame and answers by a script.
 *
 * @param {Function} answer `(frame, child) => void`: writes lines to child.stdout.
 * @returns {object} The fake child.
 */
function fakeChild(answer) {
	const child = new EventEmitter()
	child.frames = []
	child.killed = false
	child.stdout = new PassThrough()
	child.stdin = new PassThrough()
	child.stdin.on('data', (chunk) => {
		for (const raw of chunk
			.toString('utf8')
			.split('\n')
			.filter((l) => l !== '')) {
			const frame = JSON.parse(raw)
			child.frames.push(frame)
			setImmediate(() => answer(frame, child))
		}
	})
	child.kill = () => {
		child.killed = true
		setImmediate(() => child.emit('close', null))
	}
	return child
}

/**
 * Write one NDJSON line to a fake child's stdout.
 *
 * @param {object} child The fake child.
 * @param {object} line The line.
 * @returns {void}
 */
function emit(child, line) {
	child.stdout.write(`${JSON.stringify(line)}\n`)
}

/**
 * A pool over fakes, with everything it did recorded.
 *
 * @param {object} [overrides] `{answer, options, spawnFails}`.
 * @returns {object} `{pool, spawned, cold, relay}`.
 */
function harness(overrides = {}) {
	const spawned = []
	const cold = []
	const relay = {
		events: [],
		start: async () => 1,
		register: () => ({
			id: `r${spawned.length}`,
			secret: 's',
			proxyUrl: 'p',
			mcpUrl: 'm',
		}),
		beginTurn: (id, turn) =>
			relay.events.push(['begin', id, turn.runToken, turn.mcpServer]),
		endTurn: (id) => relay.events.push(['end', id]),
		unregister: (id) => relay.events.push(['unregister', id]),
	}
	const answer =
		overrides.answer
		|| ((frame, child) =>
			emit(child, {
				type: 'result',
				result: `answer ${child.frames.length}`,
				usage: { output_tokens: 1 },
			}))
	const pool = createPool(
		{
			spawnProcess: async (turn) => {
				if (overrides.spawnFails) {
					throw new Error('spawn refused')
				}
				const child = fakeChild(answer)
				spawned.push({ turn, child })
				return child
			},
			coldRun: async (turn) => {
				cold.push(turn)
				return { text: 'cold answer', toolCalls: [], usage: {} }
			},
			relay,
			buildPrompt: (messages) =>
				messages
					.map((m) => `${m.role.toUpperCase()}: ${m.content}`)
					.join('\n\n'),
			flatten: (content) => String(content || ''),
			parseResult: (line) => ({
				text: line.result,
				toolCalls: [],
				usage: line.usage || {},
			}),
		},
		{ reapIntervalMs: 0, ...(overrides.options || {}) },
	)
	return { pool, spawned, cold, relay }
}

const STREAMING = { bin: 'claude', streamArgs: () => [] }

/**
 * A keyed turn.
 *
 * @param {Array<object>} messages The history.
 * @param {object} [extra] Extra fields.
 * @returns {object} The turn.
 */
function turn(messages, extra = {}) {
	return {
		provider: STREAMING,
		model: 'm',
		messages,
		credentialEnv: { CLAUDE_CODE_OAUTH_TOKEN: 'sub' },
		mcpConfig: {
			mcpServers: {
				hermiq: {
					type: 'http',
					url: 'https://nc/mcp',
					headers: { Authorization: 'Bearer T1' },
				},
			},
		},
		runToken: 'T1',
		poolKey: KEY_A,
		poolAgent: AGENT,
		poolLifetimeSeconds: 600,
		...extra,
	}
}

const U1 = { role: 'user', content: 'first question' }
const A1 = { role: 'assistant', content: 'answer 1' }
const U2 = { role: 'user', content: 'second question' }

test('a turn without a pool key, or for a provider without stream-json, takes the cold path', async () => {
	const { pool, spawned, cold } = harness()
	const unkeyed = await pool.dispatch(turn([U1], { poolKey: undefined }))
	const oneShot = await pool.dispatch(turn([U1], { provider: { bin: 'codex' } }))
	assert.deepStrictEqual([unkeyed.pool, oneShot.pool], ['cold', 'cold'])
	assert.strictEqual(spawned.length, 0)
	assert.strictEqual(cold.length, 2)
})

test('the first keyed turn spawns a process and writes its whole history as one frame', async () => {
	const { pool, spawned } = harness()
	const result = await pool.dispatch(turn([U1]))
	assert.deepStrictEqual([result.text, result.pool], ['answer 1', 'spawn'])
	assert.strictEqual(spawned.length, 1)
	assert.deepStrictEqual(spawned[0].child.frames, [
		{
			type: 'user',
			message: {
				role: 'user',
				content: [{ type: 'text', text: 'USER: first question' }],
			},
		},
	])
})

test("a pooled hit is sent only the messages after the process's last turn", async () => {
	const { pool, spawned } = harness()
	await pool.dispatch(turn([U1]))
	const result = await pool.dispatch(turn([U1, A1, U2], { runToken: 'T2' }))
	assert.deepStrictEqual([result.text, result.pool], ['answer 2', 'hit'])
	assert.strictEqual(spawned.length, 1)
	assert.strictEqual(
		spawned[0].child.frames[1].message.content[0].text,
		'USER: second question',
	)
	assert.strictEqual(pool.snapshot().hits, 1)
})

test('an edited history is not a strict extension: the process is discarded and a fresh one spawned', async () => {
	const { pool, spawned } = harness()
	await pool.dispatch(turn([U1]))
	const edited = { role: 'user', content: 'first question, edited' }
	const result = await pool.dispatch(turn([edited, A1, U2]))
	assert.strictEqual(result.pool, 'spawn')
	assert.strictEqual(spawned.length, 2)
	assert.strictEqual(spawned[0].child.killed, true)
	assert.strictEqual(pool.snapshot().reaped.diverged, 1)
	// The fresh process is given the whole history, never a tail.
	assert.match(
		spawned[1].child.frames[0].message.content[0].text,
		/^USER: first question, edited\n\nASSISTANT: answer 1\n\nUSER: second question$/,
	)
})

test('a regenerated answer (the same history, no new message) spawns fresh', async () => {
	const { pool, spawned } = harness()
	await pool.dispatch(turn([U1]))
	await pool.dispatch(turn([U1]))
	assert.strictEqual(spawned.length, 2)
})

test("another conversation never reaches the first conversation's process", async () => {
	const { pool, spawned } = harness()
	await pool.dispatch(turn([U1]))
	const other = await pool.dispatch(turn([U1, A1, U2], { poolKey: KEY_B }))
	assert.strictEqual(other.pool, 'spawn')
	assert.strictEqual(spawned.length, 2)
	assert.strictEqual(spawned[1].child.frames.length, 1)
	assert.match(
		spawned[1].child.frames[0].message.content[0].text,
		/^USER: first question/,
	)
	assert.strictEqual(
		spawned[0].child.frames.length,
		1,
		'The first process saw nothing of the second conversation.',
	)
})

test("a distinctive token of one conversation never reaches another conversation's process or answer", async () => {
	const TOKEN = 'zq7-umbrella-4f19c2e8-marmot'
	const { pool, spawned } = harness({
		answer: (frame, child) => {
			const text = JSON.stringify(frame)
			emit(child, {
				type: 'result',
				result: text.includes(TOKEN) ? `echo ${TOKEN}` : 'no secret here',
				usage: { output_tokens: 1 },
			})
		},
	})
	const first = await pool.dispatch(
		turn([{ role: 'user', content: `remember ${TOKEN}` }]),
	)
	assert.match(first.text, new RegExp(TOKEN))
	const second = await pool.dispatch(
		turn([U1, A1, U2], { poolKey: KEY_B, runToken: 'T2' }),
	)
	assert.strictEqual(
		second.pool,
		'spawn',
		'The second conversation gets its own process.',
	)
	assert.strictEqual(spawned.length, 2)
	assert.ok(
		!JSON.stringify(spawned[1].child.frames).includes(TOKEN),
		'No frame written to the second process carries the first conversation token.',
	)
	assert.ok(
		!second.text.includes(TOKEN),
		'The second answer does not contain the first conversation token.',
	)
})

test('a changed posture or credential is a different process', async () => {
	const { pool, spawned } = harness()
	await pool.dispatch(turn([U1]))
	await pool.dispatch(turn([U1, A1, U2], { mcpConfig: undefined }))
	await pool.dispatch(
		turn([U1, A1, U2, { role: 'assistant', content: 'answer 1' }, U2], {
			mcpConfig: undefined,
			credentialEnv: { CLAUDE_CODE_OAUTH_TOKEN: 'rotated' },
		}),
	)
	assert.strictEqual(spawned.length, 3)
})

test('each turn hands the relay its own token and MCP server for the turn only', async () => {
	const { pool, relay } = harness()
	await pool.dispatch(turn([U1]))
	await pool.dispatch(
		turn([U1, A1, U2], {
			runToken: 'T2',
			mcpConfig: {
				mcpServers: {
					hermiq: {
						type: 'http',
						url: 'https://nc/mcp',
						headers: { Authorization: 'Bearer T2' },
					},
				},
			},
		}),
	)
	assert.deepStrictEqual(
		relay.events.map((e) => e.slice(0, 3)),
		[
			['begin', 'r0', 'T1'],
			['end', 'r0'],
			['begin', 'r0', 'T2'],
			['end', 'r0'],
		],
	)
	assert.deepStrictEqual(relay.events[2][3].headers, {
		Authorization: 'Bearer T2',
	})
})

test('a busy process is never queued behind: the turn runs cold', async () => {
	let release
	const { pool, cold } = harness({
		answer: (frame, child) => {
			release = () => emit(child, { type: 'result', result: 'late' })
		},
	})
	const first = pool.dispatch(turn([U1]))
	await new Promise((resolve) => setImmediate(resolve))
	await new Promise((resolve) => setImmediate(resolve))
	const second = await pool.dispatch(turn([U1, A1, U2]))
	assert.strictEqual(second.pool, 'cold')
	assert.strictEqual(cold.length, 1)
	release()
	assert.strictEqual((await first).text, 'late')
})

test('a process that dies before answering falls back cold, and the fallback is counted', async () => {
	const { pool, cold } = harness({
		answer: (frame, child) => child.emit('close', 1),
	})
	const result = await pool.dispatch(turn([U1]))
	assert.deepStrictEqual([result.text, result.pool], ['cold answer', 'fallback'])
	assert.strictEqual(cold.length, 1)
	assert.strictEqual(pool.snapshot().fallbacks, 1)
	assert.strictEqual(pool.size(), 0)
})

test('a spawn that fails falls back cold', async () => {
	const { pool, cold } = harness({ spawnFails: true })
	const result = await pool.dispatch(turn([U1]))
	assert.strictEqual(result.pool, 'fallback')
	assert.strictEqual(cold.length, 1)
})

test('repeated api_retry 401s reap the process at once instead of waiting minutes', async () => {
	const { pool, spawned, cold } = harness({
		answer: (frame, child) => {
			emit(child, {
				type: 'system',
				subtype: 'api_retry',
				attempt: 1,
				error_status: 401,
			})
			emit(child, {
				type: 'system',
				subtype: 'api_retry',
				attempt: 2,
				error_status: 401,
			})
		},
	})
	await assert.rejects(pool.dispatch(turn([U1])), /401/)
	assert.strictEqual(spawned[0].child.killed, true)
	assert.strictEqual(pool.snapshot().reaped.auth, 1)
	assert.strictEqual(
		cold.length,
		0,
		'A failed credential is not retried cold: it would fail the same way.',
	)
})

test('an error result is surfaced, not repeated cold', async () => {
	const { pool, cold } = harness({
		answer: (frame, child) =>
			emit(child, { type: 'result', is_error: true, result: 'boom' }),
	})
	await assert.rejects(pool.dispatch(turn([U1])), /boom/)
	assert.strictEqual(cold.length, 0)
})

test('a grant change reaps every process of that agent at once, not at idle reap', async () => {
	const { pool, spawned } = harness()
	await pool.dispatch(turn([U1]))
	await pool.dispatch(turn([U1], { poolKey: KEY_B, poolAgent: 'd'.repeat(64) }))
	assert.strictEqual(pool.invalidateAgent(AGENT), 1)
	assert.strictEqual(spawned[0].child.killed, true)
	assert.strictEqual(spawned[1].child.killed, false)
	const next = await pool.dispatch(turn([U1, A1, U2]))
	assert.strictEqual(next.pool, 'spawn')
	assert.strictEqual(pool.invalidateAgent(''), 0)
})

test('the pool is bounded: a full pool of busy processes sends the next turn cold', async () => {
	const { pool, cold } = harness({
		answer: () => {},
		options: { maxProcesses: 1 },
	})
	pool.dispatch(turn([U1]))
	await new Promise((resolve) => setImmediate(resolve))
	const result = await pool.dispatch(turn([U1], { poolKey: KEY_B }))
	assert.strictEqual(result.pool, 'cold')
	assert.strictEqual(cold.length, 1)
	pool.shutdown()
})

test('a full pool with an idle process evicts the least recently used one', async () => {
	const { pool, spawned } = harness({ options: { maxProcesses: 1 } })
	await pool.dispatch(turn([U1]))
	const result = await pool.dispatch(turn([U1], { poolKey: KEY_B }))
	assert.strictEqual(result.pool, 'spawn')
	assert.strictEqual(spawned[0].child.killed, true)
})

test('idle and expired processes are reaped', async () => {
	let clock = 0
	const { pool } = harness({ options: { idleMs: 1000, now: () => clock } })
	await pool.dispatch(turn([U1]))
	await pool.dispatch(turn([U1], { poolKey: KEY_B, poolLifetimeSeconds: 5 }))
	clock = 999
	pool.reapIdle()
	assert.strictEqual(pool.size(), 2)
	clock = 1000
	pool.reapIdle()
	assert.strictEqual(pool.size(), 0)
	assert.strictEqual(pool.snapshot().reaped.idle, 2)
})

test('a process past its lifetime takes no further turn', async () => {
	let clock = 0
	const { pool, spawned } = harness({ options: { now: () => clock } })
	await pool.dispatch(turn([U1], { poolLifetimeSeconds: 10 }))
	clock = 10000
	const result = await pool.dispatch(
		turn([U1, A1, U2], { poolLifetimeSeconds: 10 }),
	)
	assert.strictEqual(result.pool, 'spawn')
	assert.strictEqual(spawned.length, 2)
	assert.strictEqual(pool.snapshot().reaped.expired, 1)
})

test('a warm-up starts the process, holds its token only until init, and the first turn is a hit', async () => {
	const { pool, spawned, relay } = harness()
	const warmed = await pool.dispatch(turn([], { warmOnly: true }))
	assert.deepStrictEqual(warmed, { warmed: true, pool: 'spawn' })
	assert.deepStrictEqual(
		relay.events.map((e) => e.slice(0, 3)),
		[['begin', 'r0', 'T1']],
	)
	emit(spawned[0].child, { type: 'system', subtype: 'init' })
	await new Promise((resolve) => setImmediate(resolve))
	assert.deepStrictEqual(relay.events[1], ['end', 'r0'])

	const first = await pool.dispatch(turn([U1], { runToken: 'T2' }))
	assert.strictEqual(first.pool, 'hit')
	assert.strictEqual(spawned.length, 1)
	assert.strictEqual(
		spawned[0].child.frames[0].message.content[0].text,
		'USER: first question',
	)
})

test('a pool that never hits reads a zero hit rate', async () => {
	const { pool } = harness()
	assert.strictEqual(pool.snapshot().hitRate, 0)
	await pool.dispatch(turn([U1], { poolKey: undefined }))
	await pool.dispatch(turn([U1]))
	assert.deepStrictEqual(
		[
			pool.snapshot().hitRate,
			pool.snapshot().hits,
			pool.snapshot().spawns,
			pool.snapshot().cold,
		],
		[0, 0, 1, 1],
	)
	await pool.dispatch(turn([U1, A1, U2]))
	assert.strictEqual(pool.snapshot().hitRate, 1 / 3)
})

test('newMessagesAfter accepts only a strict extension', () => {
	const flatten = (c) => String(c)
	const { messageDigest } = require('../src/pool')
	const seen = [U1].map((m) => messageDigest(m, flatten))
	assert.deepStrictEqual(newMessagesAfter(seen, [U1, U2], flatten), [U2])
	assert.strictEqual(newMessagesAfter(seen, [U1], flatten), null)
	assert.strictEqual(newMessagesAfter(seen, [U2, U2], flatten), null)
	assert.strictEqual(newMessagesAfter(seen, undefined, flatten), null)
})

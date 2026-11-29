/**
 * Process-pool tests for hermiq-llm-runner (persistent-llm-process).
 *
 * Drives the real run() -> pool -> relay path against a stream-json stub CLI
 * (test/stub-cli/claude-stream), a fake governed MCP endpoint and a fake egress
 * proxy, and asserts the spec's guarantees:
 *
 *   - a second turn of one key is a HIT on the same process and gets only the
 *     newest message; the hit is counted;
 *   - a second user, or a second conversation, never reaches the first one's
 *     process, and cannot see its canary;
 *   - an unattributable turn (no pool key) takes the cold path;
 *   - each turn's tool call and egress tunnel carry THAT turn's run token, the
 *     pooled process never holds one, and between turns the relay refuses;
 *   - a grant change reaps the agent's stale process before the next turn;
 *   - a crash, a repeated 401, a failed MCP server and a full pool all fall
 *     back to the cold path, and every fallback is recorded.
 *
 * Run: `node --test test/pool.test.js`.
 *
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @copyright 2026 Conduction B.V.
 */

'use strict'

const test = require('node:test')
const assert = require('node:assert')
const fs = require('fs')
const http = require('http')
const net = require('net')
const os = require('os')
const path = require('path')

const STUB = path.join(__dirname, 'stub-cli', 'claude-stream')
fs.chmodSync(STUB, 0o755)
const RECORD = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'pool-test-')), 'record.jsonl')

const seenMcpAuth = []
const seenEgressAuth = []
let mcpServer
let egressServer
let runner
let pool
let PROVIDERS

/**
 * A free loopback port.
 *
 * @returns {Promise<number>} The port.
 */
function freePort() {
	return new Promise((resolve) => {
		const s = net.createServer()
		s.listen(0, '127.0.0.1', () => {
			const { port } = s.address()
			s.close(() => resolve(port))
		})
	})
}

test.before(async () => {
	mcpServer = http.createServer((req, res) => {
		if (req.method !== 'HEAD') {
			seenMcpAuth.push(req.headers.authorization)
		}
		req.resume()
		res.end('{"ok":true}')
	})
	await new Promise((r) => mcpServer.listen(0, '127.0.0.1', r))

	const egressPort = await freePort()
	egressServer = net.createServer((sock) => {
		sock.once('data', (chunk) => {
			const match = /Proxy-Authorization: Basic (\S+)/.exec(chunk.toString())
			seenEgressAuth.push(match ? Buffer.from(match[1], 'base64').toString() : '')
			sock.write('HTTP/1.1 200 Connection Established\r\n\r\n')
		})
		sock.on('error', () => {})
	})
	await new Promise((r) => egressServer.listen(egressPort, '127.0.0.1', r))

	process.env.EGRESS_PROXY_AUTHORITY = `127.0.0.1:${egressPort}`
	process.env.RUNNER_POOL_MAX = '3'
	process.env.STUB_RECORD = RECORD
	process.env.RUNNER_PASSTHROUGH_ENV = 'STUB_RECORD'
	runner = require('../src/runner')
	pool = require('../src/pool')
	PROVIDERS = require('../src/providers').PROVIDERS
})

test.after(() => {
	pool.drainAll(() => {})
	mcpServer.close()
	egressServer.close()
})

test.beforeEach(() => {
	pool.drainAll(() => {})
	pool.resetStats()
	seenMcpAuth.length = 0
	seenEgressAuth.length = 0
	fs.writeFileSync(RECORD, '')
})

const provider = () => ({ ...PROVIDERS.anthropic, bin: STUB })

/**
 * A governed MCP config for the fake endpoint, carrying a run token.
 *
 * @param {string} token The run token.
 * @returns {object} The config.
 */
function mcp(token) {
	return {
		mcpServers: {
			hermiq: {
				type: 'http',
				url: `http://127.0.0.1:${mcpServer.address().port}/apps/hermiq/api/mcp/run`,
				headers: { Authorization: `Bearer ${token}` },
			},
		},
	}
}

/**
 * Run one turn.
 *
 * @param {object} over Fields of the turn to set.
 * @returns {Promise<object>} The result.
 */
function turn(over) {
	return runner.run({
		provider: provider(),
		model: '',
		messages: [{ role: 'user', content: over.text || 'hello' }],
		credentialEnv: { CLAUDE_CODE_OAUTH_TOKEN: 'sk-ant-oat01-test' },
		poolLifetimeSeconds: 60,
		poolGroup: 'group-alice-agent1',
		poolGrants: 'grants-v1',
		...over,
	})
}

const KEY_ALICE = 'a'.repeat(64)
const KEY_BOB = 'b'.repeat(64)

test('a second turn of one key is a hit on the same process with only the newest message', async () => {
	const first = await turn({ poolKey: KEY_ALICE, text: 'one' })
	const second = await runner.run({
		provider: provider(),
		messages: [
			{ role: 'user', content: 'one' },
			{ role: 'assistant', content: 'reply' },
			{ role: 'user', content: 'two' },
		],
		poolKey: KEY_ALICE,
		poolGroup: 'group-alice-agent1',
		poolGrants: 'grants-v1',
		poolLifetimeSeconds: 60,
	})
	const pid = (r) => /PID:(\d+)/.exec(r.text)[1]
	assert.match(first.text, /^ECHO:USER: one\|SEEN:\|/)
	assert.match(second.text, /^ECHO:two\|SEEN:USER: one\|/)
	assert.strictEqual(pid(first), pid(second))
	assert.strictEqual(second.usage.pooled, true)
	const stats = pool.stats()
	assert.strictEqual(stats.hits, 1)
	assert.strictEqual(stats.coldStarts, 1)
	assert.strictEqual(stats.live, 1)
})

test('another user never reaches the first user\'s process nor its canary', async () => {
	await turn({ poolKey: KEY_ALICE, text: 'CANARY-7f3e9q-zebra' })
	const bob = await turn({ poolKey: KEY_BOB, poolGroup: 'group-bob-agent1', text: 'what did I say?' })
	assert.doesNotMatch(bob.text, /CANARY-7f3e9q-zebra/)
	assert.strictEqual(pool.stats().live, 2)
})

test('an unattributable turn takes the cold path and never touches the pool', async () => {
	const result = await turn({ poolKey: undefined, text: 'plain' })
	assert.match(result.text, /^COLD:USER: plain/)
	assert.strictEqual(pool.stats().live, 0)
	assert.strictEqual(pool.stats().attempts, 0)
	assert.strictEqual(runner.poolable({ poolKey: 'short', provider: provider() }), false)
})

test('each turn\'s tool call carries that turn\'s token and the process holds none', async () => {
	const one = await turn({ poolKey: KEY_ALICE, text: 'CALLTOOL', mcpConfig: mcp('run-token-ONE'), runToken: 'run-token-ONE' })
	const two = await turn({ poolKey: KEY_ALICE, text: 'CALLTOOL', mcpConfig: mcp('run-token-TWO'), runToken: 'run-token-TWO' })
	assert.match(one.text, /^200:/)
	assert.match(two.text, /^200:/)
	assert.deepStrictEqual(seenMcpAuth, ['Bearer run-token-ONE', 'Bearer run-token-TWO'])

	const records = fs.readFileSync(RECORD, 'utf8').trim().split('\n').map((l) => JSON.parse(l))
	assert.strictEqual(records.length, 1, 'one process served both turns')
	const raw = JSON.stringify(records[0])
	assert.doesNotMatch(raw, /run-token-ONE|run-token-TWO/, 'no run token in argv, env or MCP config')
	assert.ok(records[0].argv.includes('--strict-mcp-config'))
	assert.ok(records[0].argv.includes('--disallowedTools'))
	assert.ok(records[0].argv.includes('stream-json'))
})

test('between turns the relay refuses: no token outlives its turn', async () => {
	await turn({ poolKey: KEY_ALICE, text: 'hi', mcpConfig: mcp('run-token-ONE'), runToken: 'run-token-ONE' })
	const record = JSON.parse(fs.readFileSync(RECORD, 'utf8').trim().split('\n')[0])
	const server = record.mcpConfig.mcpServers.hermiq
	const status = await new Promise((resolve) => {
		const req = http.request(server.url, { method: 'POST', headers: server.headers }, (res) => {
			res.resume()
			resolve(res.statusCode)
		})
		req.end('{}')
	})
	assert.strictEqual(status, 503)
	assert.deepStrictEqual(seenMcpAuth, [])
})

test('each turn\'s egress tunnel carries that turn\'s token', async () => {
	const one = await turn({ poolKey: KEY_ALICE, text: 'CONNECT', runToken: 'egress-ONE' })
	const two = await turn({ poolKey: KEY_ALICE, text: 'CONNECT', runToken: 'egress-TWO' })
	assert.match(one.text, /200/)
	assert.match(two.text, /200/)
	assert.deepStrictEqual(seenEgressAuth, ['run:egress-ONE', 'run:egress-TWO'])
	const record = JSON.parse(fs.readFileSync(RECORD, 'utf8').trim().split('\n')[0])
	assert.match(record.env.HTTPS_PROXY, /^http:\/\/run:[0-9a-f]{64}@127\.0\.0\.1:\d+$/)
})

test('a grant change reaps the agent\'s stale process before the next turn', async () => {
	const before = await turn({ poolKey: KEY_ALICE, text: 'one' })
	const otherKey = 'c'.repeat(64)
	const after = await turn({ poolKey: otherKey, poolGrants: 'grants-v2', text: 'two' })
	const pid = (r) => /PID:(\d+)/.exec(r.text)[1]
	assert.notStrictEqual(pid(before), pid(after))
	assert.strictEqual(pool.stats().live, 1)
	assert.strictEqual(pool.stats().reaped, 1)
})

test('a crashed process falls back to the cold path and is recorded', async () => {
	await turn({ poolKey: KEY_ALICE, text: 'warm up' })
	const result = await turn({ poolKey: KEY_ALICE, text: 'CRASH' })
	assert.match(result.text, /^COLD:/)
	const stats = pool.stats()
	assert.strictEqual(stats.fallbacks, 1)
	assert.strictEqual(stats.live, 0)
})

test('a repeated 401 retry is terminal for the process', async () => {
	const result = await turn({ poolKey: KEY_ALICE, text: 'AUTH401' })
	assert.match(result.text, /^COLD:/)
	assert.strictEqual(pool.stats().fallbackReasons['api_retry 401'], 1)
	assert.strictEqual(pool.stats().live, 0)
})

test('a governed process whose MCP server failed is never used', async () => {
	const result = await turn({ poolKey: KEY_ALICE, text: 'NOMCP', mcpConfig: mcp('t1'), runToken: 't1' })
	assert.match(result.text, /^COLD:/)
	assert.strictEqual(pool.stats().fallbackReasons['mcp not connected'], 1)
})

test('a full pool falls back instead of queueing', async () => {
	for (const k of ['d', 'e', 'f']) {
		await turn({ poolKey: k.repeat(64), poolGroup: `g-${k}`, text: 'x' })
	}
	const result = await turn({ poolKey: 'g'.repeat(64), poolGroup: 'g-g', text: 'x' })
	assert.match(result.text, /^COLD:/)
	assert.strictEqual(pool.stats().fallbackReasons.full, 1)
})

test('a warm-up starts the process without a turn and the first turn is a hit', async () => {
	const warm = await runner.run({
		provider: provider(),
		messages: [],
		poolKey: KEY_ALICE,
		poolGroup: 'group-alice-agent1',
		poolGrants: 'grants-v1',
		poolLifetimeSeconds: 60,
		warmOnly: true,
	})
	assert.deepStrictEqual(warm.usage.warm, { warmed: true, reason: 'started' })
	const first = await turn({ poolKey: KEY_ALICE, text: 'hi' })
	assert.match(first.text, /^ECHO:USER: hi\|SEEN:\|/)
	assert.strictEqual(pool.stats().hits, 1)
})

test('with no pooled turn the hit rate reads zero', () => {
	assert.strictEqual(pool.stats().hitRate, 0)
})

test('a warmed process adopts the first turn\'s grants, then a change reaps it', async () => {
	await runner.run({
		provider: provider(),
		messages: [],
		poolKey: KEY_ALICE,
		poolGroup: 'group-alice-agent1',
		poolLifetimeSeconds: 60,
		warmOnly: true,
	})
	const first = await turn({ poolKey: KEY_ALICE, poolGrants: 'grants-v1', text: 'one' })
	assert.strictEqual(pool.stats().hits, 1)
	const again = await turn({ poolKey: KEY_ALICE, poolGrants: 'grants-v2', text: 'two' })
	const pid = (r) => /PID:(\d+)/.exec(r.text)[1]
	assert.notStrictEqual(pid(first), pid(again))
	assert.match(again.text, /^ECHO:USER: two\|SEEN:\|/, 'the new process starts clean')
})

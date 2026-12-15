/**
 * The pooled path end to end against the stub `claude` (persistent-llm-process):
 * two turns of one conversation are served by ONE stream-json process, the second
 * sent only its new message; the process's environment and MCP config carry the
 * relay's loopback addresses and never a run token; another conversation gets its
 * own process.
 *
 * Run: `node --test test/runner.pool.test.js`.
 *
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @copyright 2026 Conduction B.V.
 *
 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
 */

'use strict'

const test = require('node:test')
const assert = require('node:assert')
const fs = require('fs')
const os = require('os')
const path = require('path')

const STUB_DIR = path.join(__dirname, 'stub-cli')
const LOG = path.join(
	fs.mkdtempSync(path.join(os.tmpdir(), 'pool-stub-')),
	'stub.log',
)
process.env.RUNNER_STUB_LOG = LOG
process.env.RUNNER_ANTHROPIC_BIN = path.join(STUB_DIR, 'claude')
process.env.RUNNER_POOL_REAP_MS = '60000'
process.env.RUNNER_PASSTHROUGH_ENV = 'RUNNER_STUB_LOG'
fs.chmodSync(process.env.RUNNER_ANTHROPIC_BIN, 0o755)

const { dispatch, pool, relay, relayMcpConfig } = require('../src/runner')
const { getProvider } = require('../src/providers')

const KEY_1 = '1'.repeat(64)
const KEY_2 = '2'.repeat(64)

/**
 * A pooled text turn.
 *
 * @param {string} poolKey The pool key.
 * @param {Array<object>} messages The history.
 * @param {string} runToken The turn's token.
 * @returns {object} The turn.
 */
function turn(poolKey, messages, runToken) {
	return {
		provider: getProvider('anthropic'),
		model: 'claude-sonnet',
		messages,
		credentialEnv: { CLAUDE_CODE_OAUTH_TOKEN: 'oat-STUB-SUBSCRIPTION-0000' },
		runToken,
		poolKey,
		poolLifetimeSeconds: 600,
	}
}

test.after(async () => {
	pool.shutdown()
	await relay.stop()
})

test('two turns of one conversation share one stream-json process; the second sends only its new message', async () => {
	const u1 = { role: 'user', content: 'What is the canary word?' }
	const first = await dispatch(turn(KEY_1, [u1], 'RUN-TOKEN-ONE'))
	assert.strictEqual(first.pool, 'spawn')
	assert.match(first.text, /^stub pooled turn 1 pid \d+$/)

	const a1 = { role: 'assistant', content: first.text }
	const u2 = { role: 'user', content: 'And now?' }
	const second = await dispatch(turn(KEY_1, [u1, a1, u2], 'RUN-TOKEN-TWO'))
	assert.strictEqual(second.pool, 'hit')
	assert.match(second.text, /^stub pooled turn 2 pid \d+$/)
	assert.strictEqual(
		second.text.split(' pid ')[1],
		first.text.split(' pid ')[1],
		'The same process answered.',
	)

	const log = fs.readFileSync(LOG, 'utf8')
	assert.strictEqual((log.match(/INVOKED claude stream-json/g) || []).length, 1)
	const frames = log.split('\n').filter((l) => l.startsWith('FRAME '))
	assert.match(frames[0], /USER: What is the canary word\?/)
	assert.doesNotMatch(
		frames[1],
		/canary/,
		'A pooled hit is not re-sent the earlier turns.',
	)
	assert.match(frames[1], /USER: And now\?/)
	assert.match(
		log,
		/ARGV: -p --input-format stream-json --output-format stream-json --verbose --model claude-sonnet/,
	)
	assert.doesNotMatch(log, /RUN-TOKEN/, 'The process never sees a run token.')
	assert.match(log, /PROXY: http:\/\/[0-9a-f]+:[0-9a-f]{64}@127\.0\.0\.1:\d+/)
	assert.doesNotMatch(
		log,
		/oat-STUB-SUBSCRIPTION/,
		'The credential stays in the environment, out of every log line.',
	)
})

test('another conversation is served by its own process', async () => {
	const other = await dispatch(
		turn(KEY_2, [{ role: 'user', content: 'Hello' }], 'RUN-TOKEN-THREE'),
	)
	assert.strictEqual(other.pool, 'spawn')
	const log = fs.readFileSync(LOG, 'utf8')
	assert.strictEqual((log.match(/INVOKED claude stream-json/g) || []).length, 2)
	assert.strictEqual(pool.snapshot().live, 2)
})

test('a governed process is given the relay as its MCP server, with its own secret and no run token', () => {
	const config = relayMcpConfig(
		{
			mcpServers: {
				hermiq: {
					type: 'http',
					url: 'https://cloud.example/apps/hermiq/mcp/run',
					headers: {
						Authorization: 'Bearer RUN-TOKEN',
						'OCS-APIRequest': 'true',
					},
				},
			},
		},
		{
			id: 'abc',
			secret: 'f'.repeat(64),
			mcpUrl: 'http://127.0.0.1:5000/mcp/abc',
		},
	)
	assert.deepStrictEqual(config, {
		mcpServers: {
			hermiq: {
				type: 'http',
				url: 'http://127.0.0.1:5000/mcp/abc',
				headers: { Authorization: `Bearer ${'f'.repeat(64)}` },
			},
		},
	})
})

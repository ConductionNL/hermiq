/**
 * Persistent CLI process pool (persistent-llm-process).
 *
 * A `-p` one-shot pays process start plus session init on EVERY turn: ~4 s of
 * the ~5 s harness cost measured end to end (design, Context). A process kept
 * alive between turns pays it once. Ported from the 17 Aug pool (rescue branch
 * docs/llm-latency-measured) and changed to the 29 Nov D0.1 decision, option (a).
 *
 * ## What keeps this honest
 *
 * **The cold path is always correct.** Every failure here (no key, no free
 * slot, an unhealthy process, a dispatch error, a timeout) resolves to null and
 * is recorded, so the caller spawns a one-shot exactly as before. Pooling may
 * always decline; it is never a new way for a turn to fail (design D3).
 *
 * **Never across users, never across conversations.** The key Hermiq sends is
 * derived from the conversation, the agent, the acting user, the model and the
 * agent's grants. A stream-json process REMEMBERS its turns (measured 17 Aug: a
 * second turn recalled a canary with no history re-sent), so a key any wider
 * than one conversation would carry one conversation into another (spec: no
 * state between turns), and one wider than one user would route a turn through
 * another user's credential (design D1).
 *
 * **No run token is held by the process.** Each pooled process talks to the
 * world only through its own relay (relay.js), armed with the CURRENT turn's
 * token and disarmed at turn end. The token is minted and consumed per run, as
 * for a one-shot (D0.1 option (a)). The process is still recycled at
 * `poolLifetimeSeconds`, which Hermiq keeps within the run token lifetime.
 *
 * **A grant change invalidates at once.** Every turn names its agent group and
 * its grants fingerprint; a pooled process of that group started under other
 * grants is reaped before the turn is served, not at idle (design D2).
 *
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @copyright 2026 Conduction B.V.
 */

'use strict'

const { spawn } = require('child_process')
const fs = require('fs')

const { createRelay } = require('./relay')

/** Most processes held at once, across all keys (design: bounds are configuration). */
const MAX_PROCESSES = Number(process.env.RUNNER_POOL_MAX || '8')

/** Idle time after which a process is reaped even if its lifetime remains. */
const IDLE_REAP_MS = Number(process.env.RUNNER_POOL_IDLE_MS || '120000')

/**
 * Ceiling on one pooled turn before the process is declared unhealthy. Stays
 * above Hermiq's own dispatch budget, so the pool never reaps a process that is
 * merely working on a long turn.
 */
const TURN_TIMEOUT_MS = Number(process.env.RUNNER_POOL_TURN_TIMEOUT_MS || '330000')

/** How many `api_retry` 401 events make a process terminal (design D0.2). */
const AUTH_RETRY_LIMIT = 2

/** key -> entry */
const processes = new Map()

const counters = { hits: 0, coldStarts: 0, fallbacks: 0, warmed: 0, reaped: 0 }
const fallbackReasons = {}
const lastFallbacks = []

/**
 * Record that a turn fell back to the cold path, and why (design D3: a pool that
 * silently never hits must be distinguishable from one that works).
 *
 * @param {string} reason Short reason.
 * @param {Function} log Logger.
 * @param {string} key Pool key.
 * @returns {null} Always null, so callers can `return fallback(...)`.
 */
function fallback(reason, log, key) {
	counters.fallbacks += 1
	fallbackReasons[reason] = (fallbackReasons[reason] || 0) + 1
	lastFallbacks.push({ at: new Date().toISOString(), reason })
	if (lastFallbacks.length > 20) {
		lastFallbacks.shift()
	}
	log('warn', `pool fallback key=${String(key || '').slice(0, 12)} reason=${reason}`)
	return null
}

/**
 * The pool's counters for `/pool-stats`. The hit rate is hits over pooled
 * attempts; with no hits it reads 0, never a latency improvement.
 *
 * @returns {object} Counters, rate and occupancy.
 */
function stats() {
	const attempts = counters.hits + counters.coldStarts + counters.fallbacks
	return {
		...counters,
		attempts,
		hitRate: attempts === 0 ? 0 : counters.hits / attempts,
		fallbackReasons: { ...fallbackReasons },
		lastFallbacks: [...lastFallbacks],
		live: processes.size,
		max: MAX_PROCESSES,
	}
}

/**
 * Frame a user message for `--input-format stream-json`.
 *
 * @param {string} text The message text.
 * @returns {string} Newline-terminated JSON frame.
 */
function userFrame(text) {
	return `${JSON.stringify({
		type: 'user',
		message: { role: 'user', content: [{ type: 'text', text }] },
	})}\n`
}

/**
 * Terminate and forget a pooled process, its relay and its home.
 *
 * @param {string} key Pool key.
 * @param {string} reason Why (logged).
 * @param {Function} log Logger.
 * @returns {void}
 */
function reap(key, reason, log) {
	const entry = processes.get(key)
	if (!entry) {
		return
	}
	processes.delete(key)
	counters.reaped += 1
	try {
		entry.child.kill('SIGKILL')
	} catch {
		// Already gone.
	}
	entry.relay.close()
	try {
		fs.rmSync(entry.home, { recursive: true, force: true })
	} catch {
		// The container's tmp goes with it.
	}
	log('info', `pool reaped key=${key.slice(0, 12)} reason=${reason}`)
}

/**
 * Reap anything idle, expired or dead, so a stale entry is never handed out.
 *
 * @param {Function} log Logger.
 * @returns {void}
 */
function sweep(log) {
	const now = Date.now()
	for (const [key, entry] of [...processes.entries()]) {
		if (entry.child.exitCode !== null || entry.child.signalCode !== null) {
			reap(key, 'process exited', log)
			continue
		}
		if (now >= entry.expiresAt) {
			reap(key, 'lifetime reached', log)
			continue
		}
		if (!entry.busy && now - entry.lastUsedAt > IDLE_REAP_MS) {
			reap(key, 'idle', log)
		}
	}
}

/**
 * Reap every pooled process of the same agent group whose grants differ from
 * the turn's: a revoked tool must not stay reachable in a warm process (D2).
 *
 * @param {string} group The turn's agent group.
 * @param {string} grants The turn's grants fingerprint.
 * @param {Function} log Logger.
 * @returns {number} How many were reaped.
 */
function invalidateStaleGrants(group, grants, log) {
	if (!group) {
		return 0
	}
	let reaped = 0
	for (const [key, entry] of [...processes.entries()]) {
		// A warmed process has no fingerprint yet; its first turn gives it one.
		if (entry.group === group && entry.grants !== '' && entry.grants !== grants) {
			reap(key, 'grants changed', log)
			reaped += 1
		}
	}
	return reaped
}

/**
 * Handle one line of the process's stream-json output.
 *
 * @param {object} entry The pooled entry.
 * @param {object} evt The parsed event.
 * @param {Function} log Logger.
 * @returns {void}
 */
function onEvent(entry, evt, log) {
	if (evt.type === 'system' && evt.subtype === 'init') {
		entry.mcpServers = Array.isArray(evt.mcp_servers) ? evt.mcp_servers : []
		return
	}
	// An auth failure does NOT kill the CLI: it backs off toward ten retries
	// while looking alive (design D0.2). Repeated 401s are terminal here.
	if (evt.type === 'system' && evt.subtype === 'api_retry') {
		if (String(evt.error_status ?? evt.status) === '401') {
			entry.authRetries += 1
			if (entry.authRetries >= AUTH_RETRY_LIMIT) {
				settle(entry, new Error('api_retry 401'))
				reap(entry.key, 'api_retry 401', log)
			}
		}
		return
	}
	if (evt.type === 'result') {
		settle(entry, null, evt)
	}
}

/**
 * Hand the current turn its outcome, once.
 *
 * @param {object} entry The pooled entry.
 * @param {Error|null} err The failure, if any.
 * @param {object} [evt] The result event.
 * @returns {void}
 */
function settle(entry, err, evt) {
	const cb = entry.onResult
	entry.onResult = null
	if (cb) {
		cb(err, evt)
	}
}

/**
 * Give up on a process that could not be started: close its relay, log why.
 *
 * @param {object} relay The relay.
 * @param {object} o The start options.
 * @param {Error} err The failure.
 * @returns {null} Always null.
 */
function abandon(relay, o, err) {
	relay.close()
	o.log('warn', `pool spawn failed key=${o.key.slice(0, 12)}: ${err.message}`)
	return null
}

/**
 * A new pool entry, before its process exists.
 *
 * @param {object} o The start options.
 * @param {object} relay The entry's relay.
 * @param {string} home The process's home directory.
 * @returns {object} The entry.
 */
function newEntry(o, relay, home) {
	const now = Date.now()
	return {
		key: o.key,
		group: o.group || '',
		grants: o.grants || '',
		governed: o.mcpConfig !== null && o.mcpConfig !== undefined,
		relay,
		home,
		child: null,
		createdAt: now,
		lastUsedAt: now,
		expiresAt: now + o.lifetimeMs,
		turns: 0,
		buffer: '',
		busy: false,
		authRetries: 0,
		mcpServers: null,
		onResult: null,
	}
}

/**
 * Read the process's stream-json events and forget it when it ends.
 *
 * @param {object} entry The pooled entry.
 * @param {Function} log Logger.
 * @returns {void}
 */
function supervise(entry, log) {
	entry.child.stdout.on('data', (chunk) => {
		entry.buffer += chunk.toString('utf8')
		const lines = entry.buffer.split('\n')
		entry.buffer = lines.pop() || ''
		for (const line of lines) {
			let evt = null
			try {
				evt = JSON.parse(line)
			} catch {
				continue
			}
			onEvent(entry, evt, log)
		}
	})
	// Provider noise; never logged, since it may echo input.
	entry.child.stderr.on('data', () => {})
	entry.child.on('close', () => {
		settle(entry, new Error('pooled process exited mid-turn'))
		if (processes.get(entry.key) === entry) {
			reap(entry.key, 'process exited', log)
		}
	})
	entry.child.on('error', () => {})
	entry.child.stdin.on('error', () => {})
}

/**
 * Start a pooled process for `o.key`, behind its own relay.
 *
 * @param {object} o Spawn options (see dispatch).
 * @returns {Promise<object|null>} The entry, or null when it could not start.
 */
async function start(o) {
	const relay = createRelay({ mcpConfig: o.mcpConfig, egressAuthority: o.egressAuthority || '', log: o.log })
	try {
		await relay.start()
	} catch (err) {
		return abandon(relay, o, err)
	}

	let launched
	try {
		launched = o.launch({ mcpConfig: relay.childMcpConfig(), proxyEnv: relay.childProxyEnv() })
	} catch (err) {
		return abandon(relay, o, err)
	}

	const entry = newEntry(o, relay, launched.home)
	// The relay is armed BEFORE the process exists: the CLI handshakes with its
	// MCP server at startup, and a refused handshake would leave it tool-less.
	relay.beginTurn(o.runToken)
	try {
		entry.child = spawn(o.bin, launched.args, { cwd: launched.home, env: launched.env, stdio: ['pipe', 'pipe', 'pipe'] })
	} catch (err) {
		return abandon(relay, o, err)
	}
	supervise(entry, o.log)

	processes.set(o.key, entry)
	o.log('info', `pool started key=${o.key.slice(0, 12)} lifetime=${Math.round(o.lifetimeMs / 1000)}s live=${processes.size}`)
	return entry
}

/**
 * Whether a governed process reported its MCP server as not connected, which
 * would make every later turn silently tool-less.
 *
 * @param {object} entry The pooled entry.
 * @returns {boolean} True when the process must not be used.
 */
function lostItsTools(entry) {
	if (!entry.governed || !Array.isArray(entry.mcpServers)) {
		return false
	}
	return entry.mcpServers.some((s) => s && s.status && s.status !== 'connected')
}

/**
 * Run one frame on an entry under the turn timeout.
 *
 * @param {object} entry The pooled entry.
 * @param {string} text The user text.
 * @param {Function} log Logger.
 * @returns {Promise<{evt?: object, error?: Error}>} The outcome.
 */
function runFrame(entry, text, log) {
	return new Promise((resolve) => {
		const timer = setTimeout(() => {
			entry.onResult = null
			reap(entry.key, 'turn timeout', log)
			resolve({ error: new Error('pooled turn timed out') })
		}, TURN_TIMEOUT_MS)
		entry.onResult = (err, evt) => {
			clearTimeout(timer)
			resolve(err ? { error: err } : { evt })
		}
		try {
			entry.child.stdin.write(userFrame(text))
		} catch (err) {
			clearTimeout(timer)
			entry.onResult = null
			reap(entry.key, 'stdin write failed', log)
			resolve({ error: err })
		}
	})
}

/**
 * Serve one turn from a pooled process, starting one when the key has none.
 *
 * Resolves to null whenever the pool declines; the caller then takes the cold
 * path. Never rejects for a pooling reason.
 *
 * @param {object} o Options.
 * @param {string} o.key Pool key (conversation, agent, user, model, grants).
 * @param {string} [o.group] Agent group (agent and user) for grant invalidation.
 * @param {string} [o.grants] Grants fingerprint.
 * @param {string} o.bin CLI binary.
 * @param {Function} o.launch `({mcpConfig, proxyEnv}) => {args, env, home}` for a new process.
 * @param {object|null} o.mcpConfig The turn's governed MCP config (real URL and token).
 * @param {string} o.runToken The turn's run token, armed for this turn only.
 * @param {string} [o.egressAuthority] Egress proxy `host:port`.
 * @param {string} o.prompt Full flattened history, for a new process.
 * @param {string} o.latestMessage The newest user message, for a hit.
 * @param {number} o.lifetimeMs How long the process may live.
 * @param {Function} o.log Logger.
 * @returns {Promise<object|null>} `{text, pooled, turns, usage}` or null.
 */
async function dispatch(o) {
	if (!o.key) {
		return null
	}
	const acquired = await acquire(o)
	if (acquired === null) {
		return null
	}
	const { entry, coldStart } = acquired

	// A new process knows nothing, so it gets the full history; a warm one holds
	// every prior turn of THIS conversation, so it gets only the newest message.
	const text = entry.turns === 0 ? o.prompt : o.latestMessage
	if (!text) {
		return fallback('no message', o.log, o.key)
	}

	const startedAt = Date.now()
	const outcome = await serve(entry, o, text)
	const problem = outcomeProblem(entry, outcome)
	if (problem !== null) {
		reap(o.key, problem, o.log)
		return fallback(problem, o.log, o.key)
	}
	return answer(entry, outcome.evt, { coldStart, startedAt, log: o.log })
}

/**
 * The live entry for a turn, started when the key has none, or null (recorded)
 * when the pool declines.
 *
 * @param {object} o The dispatch options.
 * @returns {Promise<{entry: object, coldStart: boolean}|null>} The entry.
 */
async function acquire(o) {
	const { key, log } = o
	sweep(log)
	invalidateStaleGrants(o.group, o.grants, log)

	let entry = processes.get(key)
	const reason = entry ? unusable(entry, o) : null
	if (reason === 'busy') {
		// Two turns of one conversation at once: never serialise them silently.
		return fallback('busy', log, key)
	}
	if (reason !== null) {
		reap(key, reason, log)
		entry = undefined
	}
	if (entry) {
		return { entry, coldStart: false }
	}
	if (processes.size >= MAX_PROCESSES) {
		// Pool exhaustion never queues (spec: does not queue indefinitely).
		return fallback('full', log, key)
	}
	entry = await start(o)
	return entry ? { entry, coldStart: true } : fallback('spawn failed', log, key)
}

/**
 * Why an existing entry cannot serve this turn, or null when it can.
 *
 * @param {object} entry The pooled entry.
 * @param {object} o The dispatch options.
 * @returns {string|null} The reason.
 */
function unusable(entry, o) {
	if (entry.governed !== (o.mcpConfig !== null && o.mcpConfig !== undefined)) {
		return 'posture changed'
	}
	if (entry.busy) {
		return 'busy'
	}
	return lostItsTools(entry) ? 'mcp not connected' : null
}

/**
 * Run one turn on an entry with the relay armed for that turn only.
 *
 * @param {object} entry The pooled entry.
 * @param {object} o The dispatch options.
 * @param {string} text The user text.
 * @returns {Promise<{evt?: object, error?: Error}>} The outcome.
 */
async function serve(entry, o, text) {
	if (entry.grants === '') {
		entry.grants = o.grants || ''
	}
	entry.busy = true
	entry.authRetries = 0
	entry.relay.beginTurn(o.runToken)
	const outcome = await runFrame(entry, text, o.log)
	entry.relay.endTurn()
	entry.busy = false
	return outcome
}

/**
 * Why a turn's outcome must not be handed back, or null when it may.
 *
 * @param {object} entry The pooled entry.
 * @param {{evt?: object, error?: Error}} outcome The outcome.
 * @returns {string|null} The reason.
 */
function outcomeProblem(entry, outcome) {
	if (outcome.error) {
		return outcome.error.message
	}
	if (lostItsTools(entry)) {
		// Its answer was produced without Hermiq's tools: never hand that back.
		return 'mcp not connected'
	}
	const evt = outcome.evt
	if (evt.is_error === true || typeof evt.result !== 'string' || evt.result === '') {
		return 'no answer'
	}
	return null
}

/**
 * Count a served turn and shape its answer.
 *
 * @param {object} entry The pooled entry.
 * @param {object} evt The result event.
 * @param {{coldStart: boolean, startedAt: number, log: Function}} meta How it was served.
 * @returns {object} `{text, pooled, turns, usage}`.
 */
function answer(entry, evt, { coldStart, startedAt, log }) {
	// A warmed process serving its first turn is a hit: its init was pre-paid.
	const pooled = !coldStart
	entry.lastUsedAt = Date.now()
	entry.turns += 1
	counters[pooled ? 'hits' : 'coldStarts'] += 1
	log('info', `pool ${pooled ? 'HIT' : 'COLD'} key=${entry.key.slice(0, 12)} turn=${entry.turns} in=${Date.now() - startedAt}ms`)
	return {
		text: evt.result,
		pooled,
		turns: entry.turns,
		usage: { ...(evt.usage || {}), cliDurationMs: evt.duration_ms, cliApiMs: evt.duration_api_ms, pooled },
	}
}

/**
 * Start a process for `o.key` WITHOUT running a turn on it (warm-start).
 *
 * No user frame is sent, so a warm-up costs process start only: no inference.
 * The relay is armed with the warm-up's own token so the CLI's startup MCP
 * handshake succeeds; the first real turn replaces it with its own.
 *
 * @param {object} o Same options as {@link dispatch}, without messages.
 * @returns {Promise<{warmed: boolean, reason: string}>} What happened.
 */
async function warm(o) {
	const { key, log } = o
	if (!key) {
		return { warmed: false, reason: 'no key' }
	}
	sweep(log)
	invalidateStaleGrants(o.group, o.grants, log)
	if (processes.has(key)) {
		return { warmed: false, reason: 'already warm' }
	}
	if (processes.size >= MAX_PROCESSES) {
		return { warmed: false, reason: 'pool full' }
	}
	const entry = await start(o)
	if (!entry) {
		return { warmed: false, reason: 'spawn failed' }
	}
	counters.warmed += 1
	return { warmed: true, reason: 'started' }
}

/**
 * Reap every pooled process (shutdown, tests).
 *
 * @param {Function} log Logger.
 * @returns {number} How many were reaped.
 */
function drainAll(log) {
	const n = processes.size
	for (const key of [...processes.keys()]) {
		reap(key, 'drained', log)
	}
	return n
}

/**
 * Reset the counters (tests only).
 *
 * @returns {void}
 */
function resetStats() {
	for (const name of Object.keys(counters)) {
		counters[name] = 0
	}
	for (const name of Object.keys(fallbackReasons)) {
		delete fallbackReasons[name]
	}
	lastFallbacks.length = 0
}

const reaper = setInterval(() => sweep(() => {}), Math.max(1000, Math.min(IDLE_REAP_MS, 30000)))
reaper.unref()

module.exports = { dispatch, warm, stats, drainAll, sweep, resetStats, invalidateStaleGrants, userFrame }

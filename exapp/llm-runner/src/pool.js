/**
 * The pool of long-lived `claude` processes (persistent-llm-process).
 *
 * A pooled turn is served by a CLI started with `--input-format stream-json
 * --output-format stream-json` that survives the turn, so the ~4 s session init
 * and the MCP handshake are paid once per conversation instead of once per turn
 * (design D0).
 *
 * Decided 29 Nov 2026 (FINISH-ORDER.md DECISIONS):
 *   - the pool key is (conversation, agent, user, model), hashed by Hermiq; this
 *     module never sees the identifiers;
 *   - a pooled hit is sent ONLY the messages after the process's last turn; a
 *     history that is not a strict extension of what the process has seen
 *     (edit, regenerate, delete) discards the process and spawns a fresh one;
 *   - every turn brings a fresh run token: the relay (relay.js) presents it on
 *     the process's MCP and egress connections for the length of the turn only.
 *
 * Every path that cannot be served warm falls back to the cold one-shot spawn
 * (runner.js run()), and the outcome of every keyed turn is counted, so a pool
 * that never hits shows a zero hit rate instead of looking like it works (D3).
 *
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @copyright 2026 Conduction B.V.
 *
 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md
 */

'use strict'

const crypto = require('crypto')

// How many live processes the pool holds at most; a turn beyond it takes the cold path.
const DEFAULT_MAX_PROCESSES = Number(process.env.RUNNER_POOL_MAX || '8')
// How long an idle process is kept before it is reaped.
const DEFAULT_IDLE_MS = Number(process.env.RUNNER_POOL_IDLE_MS || '300000')
// How often idle and expired processes are reaped.
const DEFAULT_REAP_INTERVAL_MS = Number(process.env.RUNNER_POOL_REAP_MS || '15000')
// The repeated `api_retry` 401s after which a process is reaped (design D0.2): the
// CLI backs off for minutes toward ten attempts and never dies on its own.
const AUTH_RETRY_LIMIT = 2

/**
 * A digest of one history message, as the process has seen it.
 *
 * @param {object} message `{role, content}`.
 * @param {Function} flatten Content flattener.
 * @returns {string} The digest.
 */
function messageDigest(message, flatten) {
	const role = String((message && message.role) || 'user').toLowerCase()
	return crypto
		.createHash('sha256')
		.update(`${role}\n${flatten(message && message.content)}`)
		.digest('hex')
}

/**
 * The messages after what a process has already seen, or null when the history
 * is not a strict extension of it.
 *
 * @param {Array<string>} seen The digests the process has seen, in order.
 * @param {Array<object>} messages The turn's full history.
 * @param {Function} flatten Content flattener.
 * @returns {Array<object>|null} The new messages (at least one), or null.
 */
function newMessagesAfter(seen, messages, flatten) {
	if (!Array.isArray(messages) || messages.length <= seen.length) {
		return null
	}
	for (let i = 0; i < seen.length; i += 1) {
		if (messageDigest(messages[i], flatten) !== seen[i]) {
			return null
		}
	}
	return messages.slice(seen.length)
}

/**
 * Create a pool.
 *
 * @param {object} deps Dependencies.
 * @param {Function} deps.spawnProcess `(turn, registration) => child`: starts a stream-json CLI.
 * @param {Function} deps.coldRun `(turn) => Promise<result>`: the one-shot path.
 * @param {object} deps.relay The relay (relay.js).
 * @param {Function} deps.buildPrompt `(messages) => string`.
 * @param {Function} deps.flatten Content flattener.
 * @param {Function} deps.parseResult `(resultLine) => {text, toolCalls, usage}`.
 * @param {Function} [deps.log] `(level, message)`.
 * @param {object} [options] `{maxProcesses, idleMs, reapIntervalMs, turnTimeoutMs, now}`.
 * @returns {object} The pool.
 */
function createPool(deps, options = {}) {
	const { maxProcesses, idleMs, turnTimeoutMs, now } = poolSettings(options)
	const log = deps.log || (() => {})
	const entries = new Map()
	const stats = {
		hits: 0,
		spawns: 0,
		cold: 0,
		fallbacks: 0,
		reaped: {
			idle: 0,
			expired: 0,
			auth: 0,
			invalidated: 0,
			unhealthy: 0,
			diverged: 0,
			full: 0,
		},
	}
	let reaper = null

	/**
	 * Serve one turn: warm, freshly pooled, or cold.
	 *
	 * @param {object} turn The runner turn: provider, model, messages, credentialEnv, mcpConfig,
	 *        runToken, poolKey, poolAgent, poolLifetimeSeconds, warmOnly.
	 * @returns {Promise<object>} `{text, toolCalls, usage, pool}`; a warm-up resolves `{warmed, pool}`.
	 */
	async function dispatch(turn) {
		if (!poolable(turn)) {
			return cold(turn, 'cold')
		}

		const entry = entries.get(turn.poolKey)
		return entry ? routeTo(entry, turn) : spawnPooled(turn)
	}

	/**
	 * Route a turn whose conversation already has a process: reuse it, go cold
	 * while it is busy, or replace it when it no longer fits.
	 *
	 * @param {object} entry The conversation's pool entry.
	 * @param {object} turn The turn.
	 * @returns {Promise<object>} The result.
	 */
	function routeTo(entry, turn) {
		if (entry.busy) {
			// Never queue behind a busy process: the cold path is always correct.
			return cold(turn, 'cold')
		}
		if (usable(entry) && sameStartup(entry, turn)) {
			return reuse(entry, turn)
		}
		reap(entry, usable(entry) ? 'diverged' : 'expired')
		return spawnPooled(turn)
	}

	/**
	 * Serve a turn on its conversation's live process when the history extends what
	 * the process has seen; otherwise discard the process and spawn a fresh one.
	 *
	 * @param {object} entry The live, idle pool entry started for this turn's shape.
	 * @param {object} turn The turn.
	 * @returns {Promise<object>} The result.
	 */
	function reuse(entry, turn) {
		const fresh = newMessagesAfter(entry.seen, turn.messages, deps.flatten)
		if (fresh !== null) {
			return serveOn(entry, turn, fresh, 'hit')
		}
		if (turn.warmOnly) {
			// The conversation's process is already warm: nothing to start.
			return Promise.resolve({ warmed: false, pool: 'hit' })
		}
		reap(entry, 'diverged')
		return spawnPooled(turn)
	}

	/**
	 * Whether a turn may use the pool at all.
	 *
	 * @param {object} turn The turn.
	 * @returns {boolean} True when it carries a pool key for a stream-json provider.
	 */
	function poolable(turn) {
		return (
			typeof turn.poolKey === 'string'
			&& /^[0-9a-f]{64}$/.test(turn.poolKey)
			&& Boolean(turn.provider && turn.provider.streamArgs)
		)
	}

	/**
	 * Whether a process may take another turn: alive, healthy and inside its lifetime.
	 *
	 * @param {object} entry The pool entry.
	 * @returns {boolean} True when usable.
	 */
	function usable(entry) {
		return !entry.dead && now() < entry.expiresAt
	}

	/**
	 * Whether a turn needs exactly the process this entry was started as: the same
	 * posture (governed or not) and the same credential, both fixed at startup.
	 *
	 * @param {object} entry The pool entry.
	 * @param {object} turn The turn.
	 * @returns {boolean} True when the process fits the turn.
	 */
	function sameStartup(entry, turn) {
		return entry.startup === startupDigest(turn)
	}

	/**
	 * Run a turn cold, counting it.
	 *
	 * @param {object} turn The turn.
	 * @param {string} outcome `cold` or `fallback`.
	 * @returns {Promise<object>} The result.
	 */
	async function cold(turn, outcome) {
		if (turn.warmOnly) {
			return { warmed: false, pool: outcome }
		}
		stats[outcome === 'fallback' ? 'fallbacks' : 'cold'] += 1
		const result = await deps.coldRun(turn)
		return { ...result, pool: outcome }
	}

	/**
	 * Start a pooled process for a turn and serve the turn's whole history on it.
	 *
	 * @param {object} turn The turn.
	 * @returns {Promise<object>} The result.
	 */
	async function spawnPooled(turn) {
		if (entries.size >= maxProcesses && !evictIdle()) {
			stats.reaped.full += 1
			return cold(turn, 'cold')
		}

		let entry
		try {
			entry = await startEntry(turn)
		} catch (err) {
			log('warn', `pool spawn failed, cold path: ${err.message}`)
			return cold(turn, 'fallback')
		}
		stats.spawns += 1

		if (turn.warmOnly) {
			// The warm-up's own token covers the startup handshake; the first
			// real turn replaces it with its own.
			deps.relay.beginTurn(entry.relayId, relayTurn(turn))
			entry.warmToken = true
			return { warmed: true, pool: 'spawn' }
		}

		return serveOn(entry, turn, turn.messages, 'spawn')
	}

	/**
	 * Write a turn to a process and await its result line.
	 *
	 * @param {object} entry The pool entry.
	 * @param {object} turn The turn.
	 * @param {Array<object>} messages The messages to write.
	 * @param {string} outcome `hit` or `spawn`.
	 * @returns {Promise<object>} The result.
	 */
	async function serveOn(entry, turn, messages, outcome) {
		entry.busy = true
		entry.warmToken = false
		deps.relay.beginTurn(entry.relayId, relayTurn(turn))
		try {
			const result = await writeTurn(entry, deps.buildPrompt(messages))
			entry.seen = turn.messages
				.map((m) => messageDigest(m, deps.flatten))
				.concat([
					messageDigest(
						{ role: 'assistant', content: result.text },
						deps.flatten,
					),
				])
			entry.lastUsedAt = now()
			if (outcome === 'hit') {
				stats.hits += 1
			}
			return { ...result, pool: outcome }
		} catch (err) {
			reap(entry, err.reapReason || 'unhealthy')
			if (err.answered === true) {
				// The process produced a terminal answer (an error result, a timeout):
				// repeating the turn cold would run it twice. Surface it.
				throw err
			}
			log(
				'warn',
				`pooled dispatch failed before an answer, cold path: ${err.message}`,
			)
			return cold(turn, 'fallback')
		} finally {
			deps.relay.endTurn(entry.relayId)
			entry.busy = false
		}
	}

	/**
	 * Write one user frame and resolve with the turn's `result` line.
	 *
	 * @param {object} entry The pool entry.
	 * @param {string} text The frame's text.
	 * @returns {Promise<object>} The parsed result.
	 */
	function writeTurn(entry, text) {
		return new Promise((resolve, reject) => {
			const fail = (message, extra = {}) => {
				cleanupTurn()
				reject(Object.assign(new Error(message), extra))
			}
			const timer = setTimeout(
				() => fail('pooled CLI turn timed out', { answered: true }),
				turnTimeoutMs,
			)
			const onLine = (line) => {
				if (isAuthRetry(line)) {
					entry.authRetries += 1
					if (entry.authRetries >= AUTH_RETRY_LIMIT) {
						fail('pooled CLI keeps failing authentication (401)', {
							reapReason: 'auth',
							answered: true,
						})
					}
					return
				}
				if (line.type === 'result') {
					cleanupTurn()
					settleResult(line, resolve, reject)
				}
			}
			const onExit = () => fail('pooled CLI exited before answering')
			const cleanupTurn = () => {
				clearTimeout(timer)
				entry.onLine = null
				entry.onExit = null
			}
			entry.authRetries = 0
			entry.onLine = onLine
			entry.onExit = onExit
			try {
				entry.child.stdin.write(
					`${JSON.stringify({
						type: 'user',
						message: { role: 'user', content: [{ type: 'text', text }] },
					})}\n`,
				)
			} catch (err) {
				fail(`could not write to the pooled CLI: ${err.message}`)
			}
		})
	}

	/**
	 * Settle a turn from its `result` line: the parsed answer, or the error result.
	 *
	 * @param {object} line The result line.
	 * @param {Function} resolve Resolves the turn.
	 * @param {Function} reject Rejects the turn.
	 * @returns {void}
	 */
	function settleResult(line, resolve, reject) {
		if (line.is_error === true) {
			const detail = String(line.result || line.subtype || '').slice(0, 300)
			reject(
				Object.assign(new Error(`CLI result is an error: ${detail}`), {
					answered: true,
				}),
			)
			return
		}
		try {
			resolve(deps.parseResult(line))
		} catch (err) {
			reject(Object.assign(err, { answered: true }))
		}
	}

	/**
	 * Start a process and register it under the turn's key.
	 *
	 * @param {object} turn The turn.
	 * @returns {Promise<object>} The entry.
	 */
	async function startEntry(turn) {
		await deps.relay.start()
		const registration = deps.relay.register()
		const child = await deps.spawnProcess(turn, registration)
		const lifetimeMs =
			Math.max(1, Number(turn.poolLifetimeSeconds) || 600) * 1000
		const entry = {
			key: turn.poolKey,
			agent: typeof turn.poolAgent === 'string' ? turn.poolAgent : '',
			startup: startupDigest(turn),
			child,
			relayId: registration.id,
			seen: [],
			busy: false,
			dead: false,
			warmToken: false,
			authRetries: 0,
			spawnedAt: now(),
			lastUsedAt: now(),
			expiresAt: now() + lifetimeMs,
			onLine: null,
			onExit: null,
		}
		watchChild(entry)
		entries.set(entry.key, entry)
		ensureReaper()
		return entry
	}

	/**
	 * Read the process's NDJSON stdout and notice its exit.
	 *
	 * @param {object} entry The pool entry.
	 * @returns {void}
	 */
	function watchChild(entry) {
		const reader = { buffered: '' }
		entry.child.stdout.on('data', (chunk) => {
			for (const line of readLines(reader, chunk)) {
				onChildLine(entry, line)
			}
		})
		entry.child.stdin.on('error', () => {})
		entry.child.on('error', () => markDead(entry))
		entry.child.on('close', () => markDead(entry))
	}

	/**
	 * Hand one stdout line of a process to its turn, ending a warm-up's authority at init.
	 *
	 * @param {object} entry The pool entry.
	 * @param {object} line The parsed line.
	 * @returns {void}
	 */
	function onChildLine(entry, line) {
		if (entry.warmToken && line.type === 'system' && line.subtype === 'init') {
			// The warm-up's handshake is done: it holds no authority any more.
			deps.relay.endTurn(entry.relayId)
			entry.warmToken = false
		}
		if (entry.onLine) {
			entry.onLine(line)
		}
	}

	/**
	 * Note that a process has gone, and fail its turn if it had one.
	 *
	 * @param {object} entry The pool entry.
	 * @returns {void}
	 */
	function markDead(entry) {
		if (entry.dead) {
			return
		}
		entry.dead = true
		if (entry.onExit) {
			entry.onExit()
		}
		forget(entry)
	}

	/**
	 * Kill a process and count why.
	 *
	 * @param {object} entry The pool entry.
	 * @param {string} reason A key of `stats.reaped`.
	 * @returns {void}
	 */
	function reap(entry, reason) {
		stats.reaped[reason] = (stats.reaped[reason] || 0) + 1
		forget(entry)
		if (!entry.dead) {
			entry.dead = true
			try {
				entry.child.kill('SIGKILL')
			} catch (e) {
				// Already gone.
			}
		}
		// A turn still waiting on the reaped process ends now (and falls back
		// cold), never on its own timeout.
		if (entry.onExit) {
			entry.onExit()
		}
	}

	/**
	 * Drop an entry from the pool and the relay.
	 *
	 * @param {object} entry The pool entry.
	 * @returns {void}
	 */
	function forget(entry) {
		if (entries.get(entry.key) === entry) {
			entries.delete(entry.key)
		}
		deps.relay.unregister(entry.relayId)
	}

	/**
	 * Reap the least recently used idle process to make room; false when every process is busy.
	 *
	 * @returns {boolean} True when a slot was freed.
	 */
	function evictIdle() {
		const idle = [...entries.values()]
			.filter((entry) => !entry.busy)
			.sort((a, b) => a.lastUsedAt - b.lastUsedAt)
		if (idle.length === 0) {
			return false
		}
		reap(idle[0], 'idle')
		return true
	}

	/**
	 * Reap every idle process past its idle time or its lifetime.
	 *
	 * @returns {void}
	 */
	function reapIdle() {
		const t = now()
		for (const entry of [...entries.values()]) {
			if (entry.busy) {
				continue
			}
			if (t >= entry.expiresAt) {
				reap(entry, 'expired')
			} else if (t - entry.lastUsedAt >= idleMs) {
				reap(entry, 'idle')
			}
		}
	}

	/**
	 * Start the periodic reaper (unref'd so it never keeps the runner alive).
	 *
	 * @returns {void}
	 */
	function ensureReaper() {
		if (reaper !== null || options.reapIntervalMs === 0) {
			return
		}
		reaper = setInterval(
			reapIdle,
			options.reapIntervalMs || DEFAULT_REAP_INTERVAL_MS,
		)
		reaper.unref()
	}

	/**
	 * Reap every process of an agent at once, busy or not (a grant change, design D2).
	 *
	 * @param {string} agent The agent's pool tag (a hash Hermiq sends as `poolAgent`).
	 * @returns {number} How many processes were reaped.
	 */
	function invalidateAgent(agent) {
		let count = 0
		if (typeof agent !== 'string' || agent === '') {
			return count
		}
		for (const entry of [...entries.values()]) {
			if (entry.agent === agent) {
				reap(entry, 'invalidated')
				count += 1
			}
		}
		return count
	}

	/**
	 * The pool's counters and hit rate. A pool that never hits reads 0.
	 *
	 * @returns {object} The stats.
	 */
	function snapshot() {
		const keyed = stats.hits + stats.spawns + stats.cold + stats.fallbacks
		return {
			...stats,
			reaped: { ...stats.reaped },
			live: entries.size,
			hitRate: keyed === 0 ? 0 : stats.hits / keyed,
		}
	}

	/**
	 * Reap every process and stop the reaper.
	 *
	 * @returns {void}
	 */
	function shutdown() {
		for (const entry of [...entries.values()]) {
			reap(entry, 'idle')
		}
		if (reaper !== null) {
			clearInterval(reaper)
			reaper = null
		}
	}

	return {
		dispatch,
		invalidateAgent,
		snapshot,
		reapIdle,
		shutdown,
		size: () => entries.size,
	}
}

/**
 * The pool's settings, from its options or the runner's environment defaults.
 *
 * @param {object} options `{maxProcesses, idleMs, turnTimeoutMs, now}`.
 * @returns {object} The settings.
 */
function poolSettings(options) {
	return {
		maxProcesses: options.maxProcesses || DEFAULT_MAX_PROCESSES,
		idleMs: options.idleMs || DEFAULT_IDLE_MS,
		turnTimeoutMs: options.turnTimeoutMs || 120000,
		now: options.now || (() => Date.now()),
	}
}

/**
 * Whether a stdout line is the CLI retrying after a 401 (design D0.2).
 *
 * @param {object} line The parsed line.
 * @returns {boolean} True for an `api_retry` with `error_status: 401`.
 */
function isAuthRetry(line) {
	return (
		line.type === 'system'
		&& line.subtype === 'api_retry'
		&& Number(line.error_status) === 401
	)
}

/**
 * The complete JSON lines a chunk of NDJSON stdout finishes; the rest stays buffered.
 *
 * @param {object} reader `{buffered}`: the partial line carried between chunks.
 * @param {Buffer} chunk The chunk.
 * @returns {Array<object>} The parsed lines (unparsable and empty lines are skipped).
 */
function readLines(reader, chunk) {
	const parts = (reader.buffered + chunk.toString('utf8')).split('\n')
	reader.buffered = parts.pop()
	const lines = []
	for (const raw of parts) {
		try {
			lines.push(JSON.parse(raw))
		} catch (e) {
			// Not a JSON line (blank or noise): skipped.
		}
	}
	return lines
}

/**
 * What a process is fixed to at startup: its model, its posture (governed or not)
 * and its credential. Digested, so the credential is never held in clear here.
 *
 * @param {object} turn The turn.
 * @returns {string} The digest.
 */
function startupDigest(turn) {
	const governed = Boolean(turn.mcpConfig && typeof turn.mcpConfig === 'object')
	return crypto
		.createHash('sha256')
		.update(
			JSON.stringify([
				String(turn.model || ''),
				governed,
				turn.credentialEnv || {},
			]),
		)
		.digest('hex')
}

/**
 * The relay authority of a turn: its run token and its MCP server entry.
 *
 * @param {object} turn The turn.
 * @returns {object} `{runToken, mcpServer}`.
 */
function relayTurn(turn) {
	const servers = (turn.mcpConfig && turn.mcpConfig.mcpServers) || {}
	const first = Object.values(servers)[0] || null
	return { runToken: turn.runToken || '', mcpServer: first }
}

module.exports = { createPool, newMessagesAfter, messageDigest }

/**
 * CLI runner for the hermiq-llm-runner ExApp.
 *
 * Executes exactly ONE vendor LLM turn per call by spawning the matching CLI in
 * non-interactive/print mode. Hard rules enforced here:
 *
 *   - The provider credential is injected via the child process ENVIRONMENT
 *     ONLY. It is never placed on argv and never written to a log line.
 *   - Only credential env vars the provider adapter allowlists are forwarded;
 *     the caller cannot smuggle arbitrary env (PATH, LD_PRELOAD, ...) through
 *     `credentialEnv`.
 *   - The child runs in a throwaway temp scratch dir; it is given no host or
 *     Nextcloud paths and no tools to execute.
 *   - The assembled prompt is passed on STDIN (not argv), keeping large prompts
 *     off the process table.
 *
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @copyright 2026 Conduction B.V.
 */

'use strict'

const { spawn } = require('child_process')
const fs = require('fs')
const http = require('http')
const https = require('https')
const os = require('os')
const path = require('path')

const pool = require('./pool')
const { proxyEnvFor } = require('./proxyEnv')

const DEFAULT_TIMEOUT_MS = Number(process.env.RUNNER_TIMEOUT_MS || '120000')
const MAX_OUTPUT_BYTES = Number(
	process.env.RUNNER_MAX_OUTPUT_BYTES || String(8 * 1024 * 1024),
)

// Non-credential env var NAMES the runner forwards from its own environment to
// the CLI child. Values here carry NO secrets. Defaults cover the standard proxy
// vars; extend via env.
const DEFAULT_PASSTHROUGH_ENV =
	'HTTPS_PROXY,HTTP_PROXY,NO_PROXY,https_proxy,http_proxy,no_proxy'
const PASSTHROUGH_ENV = (
	process.env.RUNNER_PASSTHROUGH_ENV || DEFAULT_PASSTHROUGH_ENV
)
	.split(',')
	.map((s) => s.trim())
	.filter((s) => s !== '')

// The governed egress proxy's base authority (`host:port`), e.g. `egress-proxy:3128`.
// When set, the runner builds a PER-RUN proxy URL carrying the run token, so the
// proxy can ask Hermiq's PDP "may THIS run reach that host?" rather than applying a
// static allowlist of its own. Unset ⇒ no proxy URL is injected and the standard
// passthrough vars (if any) apply unchanged — the Option A iptables jail.
const EGRESS_PROXY_AUTHORITY = (process.env.EGRESS_PROXY_AUTHORITY || '').trim()

/**
 * Build the per-run proxy env for the CLI child.
 *
 * The run token goes in the URL's userinfo (`http://run:<token>@host:port`) because
 * that is the one channel every HTTP client already forwards to a proxy as
 * `Proxy-Authorization`, with no client-side support needed. It lives in the child's
 * ENVIRONMENT only — never on argv (the process table is world-readable) and never
 * in a log line.
 *
 * Returns an empty object when either half is missing: without a proxy authority
 * there is nothing to point at, and without a token the proxy would deny anyway.
 *
 * @param {string} runToken The per-run token minted by Hermiq.
 * @returns {object} Env map to merge into the child's environment.
 */
function buildEgressProxyEnv(runToken) {
	return proxyEnvFor(EGRESS_PROXY_AUTHORITY, runToken)
}

/**
 * Build the single prompt string handed to a print-mode CLI from the assembled
 * turn. The system prompt (if any) is prepended; message history is flattened
 * in order. Content that is an array of blocks is reduced to its text parts.
 *
 * @param {Array<object>} messages Ordered message history ({role, content}).
 * @returns {string} The flattened prompt.
 */
function buildPrompt(messages) {
	const lines = []
	for (const message of messages || []) {
		const role = (message.role || 'user').toUpperCase()
		const content = normaliseContent(message.content)
		if (content !== '') {
			lines.push(`${role}: ${content}`)
		}
	}
	return lines.join('\n\n')
}

/**
 * Reduce a message `content` (string or array of blocks) to plain text.
 *
 * @param {string|Array} content The message content.
 * @returns {string} Flattened text.
 */
function normaliseContent(content) {
	if (typeof content === 'string') {
		return content
	}
	if (Array.isArray(content)) {
		return content
			.map(
				(block) =>
					(typeof block === 'string' ? block : block && block.text) || '',
			)
			.filter((t) => t !== '')
			.join('\n')
	}
	return ''
}

/**
 * Select only the credential env vars this provider permits from the caller's
 * `credentialEnv`. Anything not on the allowlist is dropped silently.
 *
 * @param {object} provider The provider adapter.
 * @param {object} credentialEnv Caller-supplied credential map.
 * @returns {object} A sanitised env map with only allowlisted keys.
 */
function selectCredentialEnv(provider, credentialEnv) {
	const selected = {}
	if (!credentialEnv || typeof credentialEnv !== 'object') {
		return selected
	}
	for (const key of provider.credentialKeys) {
		if (typeof credentialEnv[key] === 'string' && credentialEnv[key] !== '') {
			selected[key] = credentialEnv[key]
		}
	}
	return selected
}

/**
 * Assert the governed-MCP lockdown flags are present on the assembled argv before
 * the CLI is spawned. A governed turn (one carrying an mcpConfig) MUST include
 * `--tools ""` and `--strict-mcp-config`, or the boundary is gone — the runner
 * refuses to spawn rather than run an ungoverned CLI with a live token in its
 * config file (cli-runner-governed-mcp-and-egress). Throws with the missing flag.
 *
 * @param {Array<string>} args The assembled CLI argv.
 * @returns {void}
 */
function assertGovernedArgs(args) {
	// The built-ins must be denied, so the model can only act through Hermiq's
	// governed MCP tools. NOTE: this deliberately asserts `--disallowedTools` and
	// NOT `--tools ""` — `--tools` excludes MCP tools as well, which would leave a
	// governed turn with no tools at all (verified against the real CLI).
	const disallowedIdx = args.indexOf('--disallowedTools')
	if (disallowedIdx === -1 || !args[disallowedIdx + 1]) {
		throw new Error(
			'refusing to spawn: governed turn is missing `--disallowedTools <builtins>`',
		)
	}
	// Belt-and-braces: a regression back to `--tools` would silently strip the MCP
	// tools this turn depends on, so refuse it outright rather than run tool-less.
	if (args.includes('--tools')) {
		throw new Error(
			'refusing to spawn: `--tools` excludes MCP tools; use `--disallowedTools`',
		)
	}
	if (!args.includes('--strict-mcp-config')) {
		throw new Error(
			'refusing to spawn: governed turn is missing `--strict-mcp-config`',
		)
	}
	if (!args.includes('--mcp-config')) {
		throw new Error('refusing to spawn: governed turn is missing `--mcp-config`')
	}
}

/**
 * How long the governed-MCP reachability preflight waits for a response.
 *
 * It was 4000 ms, on the reasoning that this is a same-instance call and anything
 * slower is a misconfiguration rather than load. Measured 2026-09-18 on a real
 * demo instance, that reasoning was wrong in the direction that costs the most:
 * `status.php`, a route with no throttling and almost no work, answered in
 * 4878 ms. A Nextcloud under any load at all takes seconds, and the penalty for
 * being impatient is a REFUSED governed turn carrying a message that blames the
 * operator's `mcp_run_base_url` for a setting that was correct.
 *
 * 15 s is chosen so a genuinely unreachable endpoint still fails well inside the
 * CLI timeout, while a merely slow instance is allowed to answer.
 *
 * @type {number}
 */
const MCP_PREFLIGHT_TIMEOUT_MS = Number(
	process.env.RUNNER_MCP_PREFLIGHT_TIMEOUT_MS || '15000',
)

/**
 * Prove the governed MCP endpoint is actually reachable from INSIDE this
 * container before spawning the CLI.
 *
 * WHY THIS EXISTS (measured 2026-08-15, cost hours to diagnose)
 * ------------------------------------------------------------
 * `buildGovernedMcpConfig()` resolves the endpoint with
 * `linkToRouteAbsolute()`, which returns the URL Nextcloud publishes to
 * BROWSERS. On a stock dev instance that is `http://localhost:8080`, and inside
 * this container `localhost` is the container itself. The CLI then fails to
 * connect to the MCP server and — this is the whole problem — carries on:
 * `tools/list` never returns Hermiq's tools, the model reports "I don't have
 * that tool", and the run exits 0 with an empty stderr. Every layer looks
 * healthy. The observed symptom was a model confidently describing its own
 * built-in CLI tools while every Hermiq tool was silently absent.
 *
 * That is the same failure mode `assertGovernedArgs()` already refuses for a
 * wrong flag, arriving through a different door. A governed turn that cannot
 * reach its governance is not a degraded turn, it is an UNGOVERNED one, so it
 * is refused here rather than run.
 *
 * ANY HTTP response counts as reachable — including 401/403/405. What is under
 * test is whether a connection can be established at all, not whether this run
 * is authorised. Only DNS failure, connection refusal and timeout are treated as
 * unreachable.
 *
 * THE PROBE CARRIES THE RUN TOKEN, and that is not incidental. It used to go out
 * deliberately unauthenticated, and Hermiq's MCP endpoint answers an unverifiable
 * bearer token by calling `IThrottler::registerAttempt('hermiq_run_token', …)`.
 * Nextcloud then delays that IP's answers, further with each attempt. So every
 * governed turn poisoned its own next preflight, against the very counter that
 * protects run tokens. Measured 2026-09-18 on the live instance, three
 * consecutive probes took 8443 ms, 15926 ms and 9603 ms against a 4000 ms
 * timeout, while an unthrottled route on the same instance answered in 4878 ms.
 * The preflight was manufacturing the unreachability it exists to detect.
 *
 * The token is already in hand: it is in the MCP config this function reads. An
 * authorized probe registers nothing, so the check stops degrading the thing it
 * measures.
 *
 * @param {object} mcpConfig The governed `{mcpServers: {...}}` config.
 * @returns {Promise<void>} Resolves when reachable; rejects with an actionable message.
 */
function assertMcpEndpointReachable(mcpConfig) {
	const servers = (mcpConfig && mcpConfig.mcpServers) || {}
	const targets = Object.values(servers)
		.map((s) => ({
			url: s && typeof s.url === 'string' ? s.url : '',
			// The server entry's own headers, which carry the run token. An entry
			// without them is still probed; it simply probes unauthenticated.
			headers: (s && typeof s.headers === 'object' && s.headers) || {},
		}))
		.filter((t) => t.url !== '')

	if (targets.length === 0) {
		return Promise.resolve()
	}

	return Promise.all(targets.map((t) => probeUrl(t.url, t.headers))).then(
		() => undefined,
	)
}

/**
 * Open one connection to `url` and resolve if the server answers at all.
 *
 * @param {string} url The endpoint to probe.
 * @param {object} [headers] Headers from the server entry, carrying the run token.
 * @returns {Promise<void>} Resolves when the host answers; rejects otherwise.
 */
function probeUrl(url, headers) {
	return new Promise((resolve, reject) => {
		let parsed
		try {
			parsed = new URL(url)
		} catch {
			reject(
				new Error(
					`refusing to spawn: governed MCP endpoint "${url}" is not a valid URL`,
				),
			)
			return
		}

		const transport = parsed.protocol === 'https:' ? https : http
		const req = transport.request(
			url,
			{
				method: 'HEAD',
				timeout: MCP_PREFLIGHT_TIMEOUT_MS,
				headers: headers || {},
			},
			(res) => {
				res.resume()
				resolve()
			},
		)

		req.on('timeout', () => {
			req.destroy(
				new Error(
					`governed MCP endpoint ${url} did not answer within ${MCP_PREFLIGHT_TIMEOUT_MS}ms`,
				),
			)
		})

		req.on('error', (err) => {
			reject(
				new Error(
					`refusing to spawn: the governed MCP endpoint ${url} is unreachable from the `
						+ `runner container (${err.message}). The CLI would have started WITHOUT Hermiq's `
						+ "tools and answered as if they did not exist. This is usually Nextcloud's "
						+ 'published URL not resolving inside the container — set the `mcp_run_base_url` '
						+ 'app config to the container-facing origin (e.g. http://nextcloud).',
				),
			)
		})

		req.end()
	})
}

/**
 * Run one LLM turn through the given provider's CLI.
 *
 * @param {object} turn The turn (named `args` below).
 * @param {object} args.provider The resolved provider adapter.
 * @param {string} args.model Model id (may be empty).
 * @param {Array<object>} args.messages Assembled message history.
 * @param {object} args.credentialEnv Credential env map (allowlisted keys only).
 * @param {object} [args.mcpConfig] Governed MCP server config ({mcpServers:{...}}). When
 *        present the turn is GOVERNED: the config (which carries the per-run bearer token)
 *        is written to a 0600 file in the scratch dir, its path is passed via
 *        `--mcp-config`, and the CLI is locked down with `--tools "" --strict-mcp-config`.
 *        Never placed inline on argv. Absent ⇒ the unchanged text-only turn.
 * @param {string} [args.runToken] The per-run token. Used to build the CLI's proxy env
 *        so the governed egress proxy can identify the run to Hermiq's PDP. Sent on
 *        every turn, governed or not — the proxy is the container's only route out.
 * @param {string} [args.poolKey] The pooled process's key (conversation, agent, user, model,
 *        grants). Absent ⇒ the cold path, always (persistent-llm-process).
 * @param {string} [args.poolGroup] The agent group (agent and user) for grant invalidation.
 * @param {string} [args.poolGrants] The agent's grants fingerprint.
 * @param {number} [args.poolLifetimeSeconds] How long a pooled process may live.
 * @param {boolean} [args.warmOnly] Start the pooled process without running a turn.
 * @returns {Promise<{text: string, toolCalls: Array, usage: object}>} Result.
 *
 * @spec openspec/changes/persistent-llm-process/specs/llm-runtime-latency/spec.md#requirement-pooling-must-not-be-able-to-fail-a-turn-that-would-otherwise-succeed
 */
function run(turn) {
	const cold = () => spawnTurn(turn)

	// A governed turn proves it can REACH its governance before it spawns. See
	// assertMcpEndpointReachable() — an unreachable endpoint produces a run that
	// looks successful and is silently tool-less, which is worse than a refusal.
	// The pool does not change that: a pooled process reaches the same endpoint
	// through its relay, so the preflight gates both paths.
	const preflight = turn.mcpConfig && typeof turn.mcpConfig === 'object'
		? assertMcpEndpointReachable(turn.mcpConfig)
		: Promise.resolve()

	return preflight.then(() => {
		if (!poolable(turn)) {
			if (turn.warmOnly === true) {
				return { text: '', toolCalls: [], usage: { warm: { warmed: false, reason: 'not poolable' } } }
			}
			return cold()
		}
		if (turn.warmOnly === true) {
			// Start the process and answer at once: the caller pre-pays the init
			// while the user types; nothing is asked of the model.
			return pool
				.warm(poolOptions(turn))
				.catch((err) => ({ warmed: false, reason: err.message }))
				.then((verdict) => ({ text: '', toolCalls: [], usage: { warm: verdict } }))
		}
		return pool
			.dispatch(poolOptions(turn))
			.catch((err) => {
				poolLog('warn', `pool dispatch threw: ${err.message} -- falling back`)
				return null
			})
			.then((res) => (res ? { text: res.text, toolCalls: [], usage: res.usage } : cold()))
	})
}

/**
 * Whether a turn may be served by the process pool.
 *
 * Only an adapter with a stream-json mode pools, and only a turn that names its
 * pool key. A turn without one (no conversation, no agent, no user: an
 * unattributable turn) always takes the cold path (spec: never routed to a pool).
 *
 * @param {object} turn The turn.
 * @returns {boolean} True when the pool may serve it.
 */
function poolable(turn) {
	return typeof turn.poolKey === 'string'
		&& /^[A-Za-z0-9_-]{16,128}$/.test(turn.poolKey)
		&& turn.provider
		&& turn.provider.streamJson === true
		&& process.env.RUNNER_POOL_DISABLED !== '1'
}

/**
 * The pool options of a turn: how to launch its process, and the turn's own
 * token, which only the relay ever holds.
 *
 * @param {object} turn The turn.
 * @returns {object} Options for pool.dispatch()/pool.warm().
 */
function poolOptions(turn) {
	const seconds = Number(turn.poolLifetimeSeconds)
	return {
		key: turn.poolKey,
		group: typeof turn.poolGroup === 'string' ? turn.poolGroup : '',
		grants: typeof turn.poolGrants === 'string' ? turn.poolGrants : '',
		bin: turn.provider.bin,
		mcpConfig: turn.mcpConfig && typeof turn.mcpConfig === 'object' ? turn.mcpConfig : null,
		runToken: typeof turn.runToken === 'string' ? turn.runToken : '',
		egressAuthority: EGRESS_PROXY_AUTHORITY,
		prompt: buildPrompt(turn.messages),
		latestMessage: latestUserText(turn.messages || []),
		lifetimeMs: seconds > 0 ? seconds * 1000 : 600000,
		log: poolLog,
		launch: (relayed) => launchPooled(turn, relayed),
	}
}

/**
 * Build the argv, environment and home of a pooled process.
 *
 * The process is given the RELAY's MCP config and proxy environment, never the
 * turn's: no run token reaches its file, its argv or its environment. Its argv
 * carries the same lockdown as a one-shot and is refused without it.
 *
 * @param {object} turn The turn.
 * @param {{mcpConfig: object|null, proxyEnv: object}} relayed What the relay hands the process.
 * @returns {{args: Array<string>, env: object, home: string}} The launch.
 */
function launchPooled(turn, relayed) {
	const home = fs.mkdtempSync(path.join(os.tmpdir(), 'llm-pool-'))
	try {
		const mcpConfigPath = writeMcpConfig(relayed.mcpConfig, home)
		const args = turn.provider.args(turn.model, { mcpConfigPath, streamJson: true })
		refuseUngoverned(args, mcpConfigPath)
		const env = {
			...turnEnv({ provider: turn.provider, credentialEnv: turn.credentialEnv, runToken: '' }, home),
			...relayed.proxyEnv,
		}
		return { args, env, home }
	} catch (err) {
		cleanup(home)
		throw err
	}
}

/**
 * Pool logger. The pool reports occupancy and reap reasons, never content or tokens.
 *
 * @param {string} level Log level.
 * @param {string} message The message.
 * @returns {void}
 */
function poolLog(level, message) {
	// eslint-disable-next-line no-console
	console.log(`[hermiq-llm-runner] ${level}: ${message}`)
}

/**
 * The newest user message as plain text: all a warm process needs, since it
 * already holds every earlier turn of its conversation.
 *
 * @param {Array<object>} messages Ordered history.
 * @returns {string} The last user message's text, or ''.
 */
function latestUserText(messages) {
	for (let i = messages.length - 1; i >= 0; i -= 1) {
		const message = messages[i]
		if (message && message.role === 'user') {
			return normaliseContent(message.content)
		}
	}
	return ''
}

/**
 * Spawn the provider CLI for one turn. The unchanged body of `run()`; split out
 * so the governed preflight can gate it without nesting the whole executor.
 *
 * @param {object} args Same arguments as {@link run}.
 * @returns {Promise<{text: string, toolCalls: Array, usage: object}>} Result.
 */
function spawnTurn(turn) {
	return new Promise((resolve, reject) => {
		const prompt = buildPrompt(turn.messages)

		// Throwaway scratch dir — the only filesystem the child is pointed at.
		const scratch = fs.mkdtempSync(path.join(os.tmpdir(), 'llm-runner-'))
		const settle = { scratch, provider: turn.provider, resolve, reject }
		const mcpConfigPath = writeMcpConfig(turn.mcpConfig, scratch)
		writeAuthFiles(turn.provider, turn.credentialEnv, scratch)
		const args = turn.provider.args(turn.model, { mcpConfigPath })

		// A governed turn MUST carry the lockdown flags, or the boundary is gone —
		// refuse to spawn rather than run an ungoverned CLI holding a live token.
		try {
			refuseUngoverned(args, mcpConfigPath)
		} catch (err) {
			cleanup(scratch)
			reject(err)
			return
		}

		let child
		try {
			debugArgv({ bin: turn.provider.bin, args, mcpConfigPath })
			child = spawn(turn.provider.bin, args, {
				cwd: scratch,
				env: turnEnv(turn, scratch),
				stdio: ['pipe', 'pipe', 'pipe'],
			})
		} catch (err) {
			cleanup(scratch)
			reject(new Error(`failed to spawn CLI: ${err.message}`))
			return
		}

		superviseChild(child, settle)

		// Deliver the prompt on STDIN so it never lands on the process table.
		child.stdin.write(prompt)
		child.stdin.end()
	})
}

/**
 * Write a governed turn's MCP config into the scratch tree.
 *
 * The config carries a live bearer token, so it goes to a 0600 file — never an
 * inline argv string, which would put the token on the process table. It is
 * removed with the scratch dir by cleanup() in every exit path.
 *
 * @param {object} [mcpConfig] The MCP config, when the turn is governed.
 * @param {string} scratch The scratch dir.
 * @returns {string|null} The file's path, or null for an ungoverned turn.
 */
function writeMcpConfig(mcpConfig, scratch) {
	if (!mcpConfig || typeof mcpConfig !== 'object') {
		return null
	}
	const mcpConfigPath = path.join(scratch, 'mcp.json')
	fs.writeFileSync(mcpConfigPath, JSON.stringify(mcpConfig), { mode: 0o600 })
	fs.chmodSync(mcpConfigPath, 0o600)
	return mcpConfigPath
}

/**
 * Write the credentials a provider reads from a FILE into the scratch home.
 *
 * A signed-in ChatGPT subscription is the Codex CLI's own auth file
 * (models-provider-connections D5): it goes to a 0600 file inside the throwaway
 * home, never into the environment, and is removed with the scratch dir.
 *
 * @param {object} provider The provider adapter; `authFiles` maps a credential key to a home-relative path.
 * @param {object} credentialEnv Caller-supplied credential map.
 * @param {string} scratch The scratch dir (the child's HOME).
 * @returns {Array<string>} The files written.
 */
function writeAuthFiles(provider, credentialEnv, scratch) {
	const written = []
	if (!provider.authFiles || !credentialEnv || typeof credentialEnv !== 'object') {
		return written
	}
	for (const [key, relative] of Object.entries(provider.authFiles)) {
		const value = credentialEnv[key]
		if (typeof value !== 'string' || value === '') {
			continue
		}
		const file = path.join(scratch, relative)
		fs.mkdirSync(path.dirname(file), { recursive: true, mode: 0o700 })
		fs.writeFileSync(file, value, { mode: 0o600 })
		fs.chmodSync(file, 0o600)
		written.push(file)
	}
	return written
}

/**
 * Refuse the argv of a governed turn that lacks the lockdown flags.
 *
 * @param {Array<string>} args The CLI arguments.
 * @param {string|null} mcpConfigPath The MCP config file; null for an ungoverned turn.
 * @returns {void}
 */
function refuseUngoverned(args, mcpConfigPath) {
	if (mcpConfigPath !== null) {
		assertGovernedArgs(args)
	}
}

/**
 * The child's environment: minimal and sanitised.
 *
 * PATH/HOME stay so the binary resolves; the provider credential(s) are added,
 * and NOTHING the caller supplied beyond that. Allowlisted non-credential env
 * (proxy config, test hooks) is forwarded. The per-run proxy URL is assigned
 * AFTER the passthrough, so a stray static HTTPS_PROXY in the container's own
 * env can never shadow the run-scoped one — that would send the CLI out through
 * a proxy with no run identity, which the PDP denies, and it would read as "the
 * provider is down".
 *
 * @param {object} turn `{provider, credentialEnv, runToken}`.
 * @param {string} scratch The scratch dir, HOME and TMPDIR of the child.
 * @returns {object} The environment.
 */
function turnEnv({ provider, credentialEnv, runToken }, scratch) {
	const childEnv = {
		PATH: process.env.PATH,
		HOME: scratch,
		TMPDIR: scratch,
		LANG: process.env.LANG || 'C.UTF-8',
	}
	for (const name of PASSTHROUGH_ENV) {
		if (typeof process.env[name] === 'string') {
			childEnv[name] = process.env[name]
		}
	}
	return {
		...childEnv,
		...buildEgressProxyEnv(runToken),
		...selectCredentialEnv(provider, credentialEnv),
	}
}

/**
 * Print the argv and the redacted MCP config when RUNNER_DEBUG_ARGV is 1.
 *
 * @param {object} spawnArgs `{bin, args, mcpConfigPath}`.
 * @returns {void}
 */
function debugArgv({ bin, args, mcpConfigPath }) {
	if (process.env.RUNNER_DEBUG_ARGV !== '1') {
		return
	}
	// eslint-disable-next-line no-console
	console.log(`[hermiq-llm-runner] DEBUG argv: ${bin} ${JSON.stringify(args)}`)
	if (mcpConfigPath !== null) {
		const raw = fs.readFileSync(mcpConfigPath, 'utf8')
		// Redact the bearer token before logging.
		// eslint-disable-next-line no-console
		console.log(
			`[hermiq-llm-runner] DEBUG mcp.json: ${raw.replace(/Bearer [^"]+/g, 'Bearer <redacted>')}`,
		)
	}
}

/**
 * Collect the child's output under the size and time limits and settle the turn when it ends.
 *
 * @param {ChildProcess} child The CLI process.
 * @param {object} settle `{scratch, provider, resolve, reject}`.
 * @returns {void}
 */
function superviseChild(child, settle) {
	const output = {
		child,
		stdout: Buffer.alloc(0),
		stderr: Buffer.alloc(0),
		overflow: false,
		settled: false,
	}
	output.timer = setTimeout(killIfRunning, DEFAULT_TIMEOUT_MS, output)
	child.stdout.on('data', (chunk) => appendStdout(output, chunk))
	child.stderr.on('data', (chunk) => {
		output.stderr = Buffer.concat([output.stderr, chunk])
	})
	child.on('error', (err) => {
		endOutput(output)
		cleanup(settle.scratch)
		settle.reject(new Error(`CLI process error: ${err.message}`))
	})
	child.on('close', (code) => {
		endOutput(output)
		settleTurn(code, { output, settle })
	})
}

/**
 * Kill a child that is still running when the turn's time is up.
 *
 * @param {object} output The turn's output state.
 * @returns {void}
 */
function killIfRunning(output) {
	if (!output.settled) {
		output.child.kill('SIGKILL')
	}
}

/**
 * Add a chunk of stdout, or kill the child when the output would exceed the limit.
 *
 * @param {object} output The turn's output state.
 * @param {Buffer} chunk The chunk.
 * @returns {void}
 */
function appendStdout(output, chunk) {
	if (output.stdout.length + chunk.length > MAX_OUTPUT_BYTES) {
		output.overflow = true
		output.child.kill('SIGKILL')
		return
	}
	output.stdout = Buffer.concat([output.stdout, chunk])
}

/**
 * Mark the child as ended and stop its timer.
 *
 * @param {object} output The turn's output state.
 * @returns {void}
 */
function endOutput(output) {
	output.settled = true
	clearTimeout(output.timer)
}

/**
 * Settle the turn once the child has exited: its parsed output, or why there is none.
 *
 * @param {number|null} code The exit code.
 * @param {object} turnEnd `{output, settle}`.
 * @returns {void}
 */
function settleTurn(code, { output, settle }) {
	debugExit(code, output)
	cleanup(settle.scratch)
	if (output.overflow) {
		settle.reject(new Error('CLI output exceeded the maximum size'))
		return
	}
	if (code !== 0) {
		// stderr may carry provider errors; it must not carry the token
		// (the token is never on argv/stdin, only env), so this is safe
		// to surface as a bounded, redacted message.
		settle.reject(
			new Error(
				`CLI exited with code ${code}: ${redact(output.stderr.toString('utf8'))}`,
			),
		)
		return
	}
	try {
		settle.resolve(settle.provider.parse(output.stdout.toString('utf8')))
	} catch (err) {
		settle.reject(new Error(`failed to parse CLI output: ${err.message}`))
	}
}

/**
 * Print the exit code and the redacted stderr when RUNNER_DEBUG_ARGV is 1.
 *
 * @param {number|null} code The exit code.
 * @param {object} output The turn's output state.
 * @returns {void}
 */
function debugExit(code, output) {
	if (process.env.RUNNER_DEBUG_ARGV !== '1') {
		return
	}
	const err = redact(output.stderr.toString('utf8')).trim()
	// eslint-disable-next-line no-console
	console.log(
		`[hermiq-llm-runner] DEBUG exit=${code} stderr=${err.slice(0, 900) || '(empty)'}`,
	)
}

/**
 * Best-effort redaction of anything that looks like a bearer token / API key
 * from an error string before it is surfaced or logged.
 *
 * @param {string} text The text to redact.
 * @returns {string} Redacted text.
 */
function redact(text) {
	return (text || '')
		.replace(
			/\b(sk-[A-Za-z0-9_-]{8,}|xai-[A-Za-z0-9_-]{8,}|oat[_-][A-Za-z0-9_-]{8,})\b/g,
			'[REDACTED]',
		)
		.slice(0, 2000)
}

/**
 * Remove a scratch directory, ignoring errors.
 *
 * @param {string} dir The directory to remove.
 * @returns {void}
 */
function cleanup(dir) {
	try {
		fs.rmSync(dir, { recursive: true, force: true })
	} catch (e) {
		// Non-fatal — the OS reaps tmp eventually.
	}
}

module.exports = {
	run,
	poolable,
	latestUserText,
	buildPrompt,
	selectCredentialEnv,
	redact,
	assertGovernedArgs,
	assertMcpEndpointReachable,
	buildEgressProxyEnv,
	writeAuthFiles,
}

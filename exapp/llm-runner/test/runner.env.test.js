/**
 * The CLI child's proxy environment and its time limit.
 *
 * Both read configuration at module load, so each test loads `runner.js`
 * afresh under the environment it needs.
 *
 * Run: `node --test test/runner.env.test.js`.
 *
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @copyright 2026 Conduction B.V.
 */

'use strict'

const test = require('node:test')
const assert = require('node:assert')
const fs = require('fs')
const os = require('os')
const path = require('path')

/**
 * Load `runner.js` under the given environment.
 *
 * @param {object} env Variables to set before the load.
 * @returns {object} The module.
 */
function loadRunner(env) {
	const runnerPath = require.resolve('../src/runner')
	delete require.cache[runnerPath]
	Object.assign(process.env, env)
	return require('../src/runner')
}

/**
 * A provider whose CLI is the given shell script.
 *
 * @param {string} dir Where to write the script.
 * @param {string} body The script body.
 * @returns {object} The provider.
 */
function stubProvider(dir, body) {
	const bin = path.join(dir, 'cli.sh')
	fs.writeFileSync(bin, `#!/bin/sh\n${body}\n`, { mode: 0o755 })
	return {
		bin,
		credentialKeys: [],
		args: () => [],
		parse: (text) => ({ text }),
	}
}

test('a passed-through HTTPS_PROXY never shadows the per-run proxy', async () => {
	// The container's own HTTPS_PROXY has no run identity, and the PDP refuses
	// a request without one. Even when an operator lists HTTPS_PROXY in the
	// passthrough, the child must get the run-scoped URL.
	const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'runner-env-'))
	const saved = { ...process.env }
	try {
		const { run } = loadRunner({
			RUNNER_PASSTHROUGH_ENV: 'HTTPS_PROXY',
			HTTPS_PROXY: 'http://static-proxy.invalid:3128',
			EGRESS_PROXY_AUTHORITY: 'egress.invalid:3128',
			RUNNER_TIMEOUT_MS: '60000',
		})
		const result = await run({
			provider: stubProvider(dir, 'cat >/dev/null\nprintf %s "$HTTPS_PROXY"'),
			model: 'm',
			messages: [{ role: 'user', content: 'hi' }],
			runToken: 'run-token-1',
		})

		assert.strictEqual(result.text, 'http://run:run-token-1@egress.invalid:3128')
	} finally {
		process.env = saved
		fs.rmSync(dir, { recursive: true, force: true })
	}
})

test('a CLI that outlives the time limit is killed and the turn rejected', async () => {
	const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'runner-env-'))
	const pidFile = path.join(dir, 'pid')
	const saved = { ...process.env }
	try {
		const { run } = loadRunner({ RUNNER_TIMEOUT_MS: '200' })
		const started = Date.now()
		await assert.rejects(
			run({
				// `exec` so the sleeping process IS the child the runner kills.
				provider: stubProvider(dir, `echo $$ > ${pidFile}\nexec sleep 30`),
				model: 'm',
				messages: [{ role: 'user', content: 'hi' }],
			}),
			/CLI exited with code null/,
		)
		assert.ok(
			Date.now() - started < 10000,
			'the turn ended long before the CLI would have',
		)

		const pid = Number(fs.readFileSync(pidFile, 'utf8'))
		assert.throws(
			() => process.kill(pid, 0),
			{ code: 'ESRCH' },
			'the CLI process is gone',
		)
	} finally {
		process.env = saved
		fs.rmSync(dir, { recursive: true, force: true })
	}
})

// @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-the-workspace-is-not-the-cli-childs-home
test("the CLI child's home and temp directory are its throwaway scratch", async () => {
	const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'runner-env-'))
	const saved = { ...process.env }
	try {
		const { run } = loadRunner({ RUNNER_TIMEOUT_MS: '60000' })
		const result = await run({
			provider: stubProvider(
				dir,
				'cat >/dev/null\nprintf "%s|%s|%s" "$HOME" "$TMPDIR" "$PWD"',
			),
			model: 'm',
			messages: [{ role: 'user', content: 'hi' }],
		})
		const [home, tmp, cwd] = result.text.split('|')

		assert.strictEqual(
			home,
			cwd,
			'HOME is the working directory the runner made',
		)
		assert.strictEqual(tmp, cwd, 'TMPDIR is that same directory')
		assert.match(
			path.basename(cwd),
			/^llm-runner-/,
			'it is the per-call scratch, not a workspace',
		)
	} finally {
		process.env = saved
		fs.rmSync(dir, { recursive: true, force: true })
	}
})

// @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-the-runner-stays-stateless-per-call
test('the scratch directory is gone after a turn that succeeds and after one that fails', async () => {
	const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'runner-env-'))
	const saved = { ...process.env }
	try {
		const { run } = loadRunner({ RUNNER_TIMEOUT_MS: '60000' })
		const ok = await run({
			provider: stubProvider(dir, 'cat >/dev/null\nprintf %s "$PWD"'),
			model: 'm',
			messages: [{ role: 'user', content: 'hi' }],
		})
		assert.strictEqual(
			fs.existsSync(ok.text),
			false,
			'removed after a good turn',
		)

		const pwdFile = path.join(dir, 'pwd')
		await assert.rejects(
			run({
				provider: stubProvider(dir, `printf %s "$PWD" > ${pwdFile}\nexit 3`),
				model: 'm',
				messages: [{ role: 'user', content: 'hi' }],
			}),
		)
		assert.strictEqual(
			fs.existsSync(fs.readFileSync(pwdFile, 'utf8')),
			false,
			'removed after a failing turn',
		)
	} finally {
		process.env = saved
		fs.rmSync(dir, { recursive: true, force: true })
	}
})

// @spec openspec/specs/agent-workspace-git-tools/spec.md#scenario-the-forge-credential-is-absent-from-the-models-container
test("a forge credential in the runner's own environment never reaches the CLI child", async () => {
	const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'runner-env-'))
	const saved = { ...process.env }
	try {
		const { run } = loadRunner({
			RUNNER_TIMEOUT_MS: '60000',
			HERMIQ_FORGE_TOKEN: 'forge-secret-9f3a',
			GITHUB_TOKEN: 'forge-secret-9f3a',
		})
		const result = await run({
			provider: stubProvider(
				dir,
				'cat >/dev/null\nenv\nprintf "ARGV:%s\\n" "$0" "$@"\nprintf "CWD:%s\\n" "$PWD"',
			),
			model: 'm',
			messages: [{ role: 'user', content: 'hi' }],
		})

		assert.ok(
			result.text.includes('PATH='),
			'the stub did print its environment',
		)
		assert.strictEqual(result.text.includes('forge-secret-9f3a'), false)
	} finally {
		process.env = saved
		fs.rmSync(dir, { recursive: true, force: true })
	}
})

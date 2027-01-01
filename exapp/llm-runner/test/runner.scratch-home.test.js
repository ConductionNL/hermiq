/**
 * The CLI child's home, temp directory and working directory are one throwaway
 * scratch per call, and that scratch is gone when the call ends.
 *
 * Run: `node --test test/runner.scratch-home.test.js`.
 *
 * @spec openspec/specs/agent-workspace-git-tools/spec.md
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
 * Load `runner.js` afresh under the given environment.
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

/**
 * The scratch directories the runner has left in the temp directory.
 *
 * @returns {string[]} Their names.
 */
function scratchDirs() {
	return fs
		.readdirSync(os.tmpdir())
		.filter((name) => name.startsWith('llm-runner-'))
}

test('the child home, temp directory and working directory are one scratch, apart from any workspace', async () => {
	const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'runner-home-'))
	const saved = { ...process.env }
	try {
		const { run } = loadRunner({ RUNNER_TIMEOUT_MS: '60000' })
		const result = await run({
			provider: stubProvider(
				dir,
				'cat >/dev/null\nprintf "%s\\n%s\\n%s" "$HOME" "$TMPDIR" "$(pwd -P)"',
			),
			model: 'm',
			messages: [{ role: 'user', content: 'hi' }],
		})
		const [home, tmp, cwd] = result.text.split('\n')

		assert.strictEqual(home, tmp, 'HOME and TMPDIR are the same directory')
		assert.strictEqual(
			path.join(fs.realpathSync(os.tmpdir()), path.basename(home)),
			cwd,
			'the working directory is that directory',
		)
		assert.ok(
			path.basename(home).startsWith('llm-runner-'),
			'it is the per-call scratch',
		)
		assert.notStrictEqual(home, saved.HOME, 'it is not the host home')
		assert.ok(
			!home.startsWith(process.cwd()) && !process.cwd().startsWith(home),
			'it neither is nor contains the runner working tree',
		)
	} finally {
		process.env = saved
		fs.rmSync(dir, { recursive: true, force: true })
	}
})

test('the scratch is removed after a turn that succeeds, one that fails and one that times out', async () => {
	const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'runner-home-'))
	const saved = { ...process.env }
	try {
		const before = scratchDirs()
		const { run } = loadRunner({ RUNNER_TIMEOUT_MS: '300' })
		const turn = (body) => ({
			provider: stubProvider(dir, body),
			model: 'm',
			messages: [{ role: 'user', content: 'hi' }],
		})

		await run(turn('cat >/dev/null\ntouch "$HOME/left-behind"\nprintf ok'))
		await assert.rejects(
			run(turn('cat >/dev/null\ntouch "$HOME/left-behind"\nexit 2')),
		)
		await assert.rejects(run(turn('touch "$HOME/left-behind"\nexec sleep 30')))

		assert.deepStrictEqual(
			scratchDirs().filter((name) => !before.includes(name)),
			[],
			'no scratch survives a turn',
		)
	} finally {
		process.env = saved
		fs.rmSync(dir, { recursive: true, force: true })
	}
})
